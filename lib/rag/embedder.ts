// Open-source embedding pipeline running locally with @xenova/transformers (384 dimensions for every supported profile)
import os from 'node:os';
import path from 'node:path';
import { embeddingProfile, markEmbeddingModel } from './embedding-profile';
import { useBundledModels } from './bundled-models';

let extractorPromise: Promise<any> | null = null;

async function getExtractor() {
  if (!extractorPromise) {
    extractorPromise = (async () => {
      try {
        const { pipeline, env } = await import('@xenova/transformers');
        // Configure local caching
        useBundledModels(env);
        env.useBrowserCache = false;
        // The package's own folder is read-only on serverless hosts; the temp folder is the one place a download can be kept.
        if (process.env.VERCEL || process.env.AWS_LAMBDA_FUNCTION_NAME) {
          env.cacheDir = path.join(os.tmpdir(), 'transformers-cache');
        }
        
        const modelName = embeddingProfile().model;
        console.log(`[Embedder] Initializing local embedding pipeline with ${modelName}...`);
        
        return await pipeline('feature-extraction', modelName, {
          quantized: true,
        });
      } catch (err) {
        console.error('[Embedder] Failed to initialize @xenova/transformers pipeline:', err);
        markEmbeddingModel(false);
        return null;
      }
    })();
  }
  return extractorPromise;
}

/** True when the real model loaded. When it did not, embeddings are placeholders and must never be stored as if they were real. */
export async function localEmbeddingsReady(): Promise<boolean> {
  return Boolean(await getExtractor());
}

const embeddingCache = new Map<string, number[]>();

export type EmbeddingKind = 'query' | 'passage';

/**
 * Generate a 384-dimensional embedding vector for a single text.
 * 'query' is a question being searched with; 'passage' is text being stored. Models such as e5 need to be told which.
 * 100% free, local, open-source.
 */
export async function generateEmbedding(text: string, kind: EmbeddingKind = 'query'): Promise<number[]> {
  const clean = text.replace(/\n+/g, ' ').trim();
  if (!clean) {
    return new Array(384).fill(0);
  }

  const profile = embeddingProfile();
  const input = (kind === 'query' ? profile.queryPrefix : profile.passagePrefix) + clean;
  const cacheKey = `${profile.id}|${kind}|${clean}`;

  // Check in-memory cache first (0ms latency)
  if (embeddingCache.has(cacheKey)) {
    return embeddingCache.get(cacheKey)!;
  }

  try {
    const extractor = await getExtractor();
    if (extractor) {
      const output = await extractor(input, {
        pooling: 'mean',
        normalize: true,
      });
      const vec = Array.from(output.data) as number[];
      if (embeddingCache.size > 500) {
        const firstKey = embeddingCache.keys().next().value;
        if (firstKey) embeddingCache.delete(firstKey);
      }
      embeddingCache.set(cacheKey, vec);
      markEmbeddingModel(true);
      return vec;
    }
  } catch (error) {
    console.error('[Embedder] Error generating real embedding:', error);
  }

  // Resilient fallback: deterministic pseudo-vector (384 dims) if local runtime is initializing or fails.
  // It is stored under the placeholder tag (see vectorTag), never as if the model had made it.
  markEmbeddingModel(false);
  return fallbackEmbedding(clean, 384);
}

// Bulk embedding uses the same CPU that serves the website, so it goes one passage at a time, across all requests, with
// a short rest after each. EMBEDDING_REST_RATIO is the rest as a share of the time the passage took (0 turns it off).
const REST_MAX_PER_PASSAGE_MS = 500;
// Ceiling on the rest added to one call, so a large upload or sync does not run into its request timeout.
const REST_MAX_PER_CALL_MS = 15_000;

function restRatio(): number {
  const raw = process.env.EMBEDDING_REST_RATIO;
  const n = raw === undefined || raw === '' ? 0.5 : Number(raw);
  return Number.isFinite(n) && n > 0 ? n : 0;
}

let bulkLane: Promise<unknown> = Promise.resolve();

function inBulkLane<T>(task: () => Promise<T>): Promise<T> {
  const run = bulkLane.then(task, task);
  bulkLane = run.catch(() => undefined);
  return run;
}

/**
 * Generate embeddings for multiple text chunks, gently: see above. Pass `rest: false` only when a visitor is waiting
 * for the answer.
 */
export async function generateEmbeddingsBatch(
  texts: string[],
  kind: EmbeddingKind = 'passage',
  { rest = true }: { rest?: boolean } = {}
): Promise<number[][]> {
  const results: number[][] = [];
  const ratio = rest ? restRatio() : 0;
  let restLeft = REST_MAX_PER_CALL_MS;

  for (const text of texts) {
    if (!rest) {
      results.push(await generateEmbedding(text, kind));
      continue;
    }
    results.push(
      await inBulkLane(async () => {
        const started = performance.now();
        const vector = await generateEmbedding(text, kind);
        const pause = Math.min((performance.now() - started) * ratio, REST_MAX_PER_PASSAGE_MS, restLeft);
        if (pause >= 1) {
          restLeft -= pause;
          await new Promise((resolve) => setTimeout(resolve, pause));
        }
        return vector;
      })
    );
  }

  return results;
}

/**
 * Fallback deterministic embedding generator (384 dimensions)
 */
function fallbackEmbedding(text: string, dimensions: number = 384): number[] {
  const vector = new Array(dimensions).fill(0);
  let hash = 0;
  for (let i = 0; i < text.length; i++) {
    const char = text.charCodeAt(i);
    hash = (hash << 5) - hash + char;
    hash |= 0;
    const idx = Math.abs(hash) % dimensions;
    vector[idx] += 1;
  }
  
  // Normalize vector
  const magnitude = Math.sqrt(vector.reduce((sum, val) => sum + val * val, 0)) || 1;
  return vector.map((val) => val / magnitude);
}
