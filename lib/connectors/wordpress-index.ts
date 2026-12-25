import crypto from 'crypto';
import { Database, type KnowledgeSourceData } from '@/lib/db';
import { chunkProfileId, embeddingProfile } from '@/lib/rag/embedding-profile';
import { formatWordPressItem } from './wordpress-format';

/**
 * Lets the WordPress sync routes leave an item alone when nothing about it changed. Embedding runs on this server's CPU,
 * and the plugin sends every item again on each scrape and on every save.
 */

/**
 * Fingerprint of what gets indexed for an item. The modification date is left out: WordPress moves it on every save,
 * including saves that change nothing a visitor could ask about.
 */
export function wordpressContentHash(item: any, batchType: string): string {
  const stable = formatWordPressItem({ ...item, dateModified: undefined }, batchType);
  return crypto.createHash('sha256').update(`${item?.title || ''}\n${stable}`).digest('hex');
}

/**
 * How many passages the item already has, when they are complete, made from the same content and by the current
 * embedding model. Returns 0 when it has to be indexed again.
 */
export async function unchangedChunkCount(source: KnowledgeSourceData | undefined, contentHash: string): Promise<number> {
  if (!source || source.status !== 'ready' || !source.chunkCount) return 0;
  const chunks = await Database.getChunksBySource(source.id);
  const profileId = embeddingProfile().id;
  const same =
    chunks.length === source.chunkCount &&
    chunks.every((c) => c.metadata?.contentHash === contentHash && chunkProfileId(c.metadata) === profileId);
  return same ? chunks.length : 0;
}
