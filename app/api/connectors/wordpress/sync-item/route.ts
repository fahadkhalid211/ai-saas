import { NextRequest, NextResponse } from 'next/server';
import { Database } from '@/lib/db';
import { chunkDocument } from '@/lib/rag/chunker';
import { generateEmbeddingsBatch } from '@/lib/rag/embedder';
import { clearRetrievalCache } from '@/lib/rag/cache';
import { enforceRateLimit } from '@/lib/security/rate-limit';
import { authorizeConnectorCall, presentedConnectorKey } from '@/lib/connectors/wordpress-auth';
import { wordpressKnowledgeBlock } from '@/lib/connectors/wordpress-quota';
import { formatWordPressItem, normalizeBatchType } from '@/lib/connectors/wordpress-format';
import { unchangedChunkCount, wordpressContentHash } from '@/lib/connectors/wordpress-index';

export const dynamic = 'force-dynamic';

export async function OPTIONS() {
  return new NextResponse(null, {
    status: 200,
    headers: {
      'Access-Control-Allow-Origin': '*',
      'Access-Control-Allow-Methods': 'POST, OPTIONS',
      'Access-Control-Allow-Headers': 'Content-Type, Authorization, X-Crescelo-Key, X-Crescelo-Secret',
    },
  });
}

export async function POST(req: NextRequest) {
  try {
    const rateLimit = enforceRateLimit(req, 'wp-sync-item', { windowMs: 60 * 1000, max: 60 });
    if (rateLimit.errorResponse) return rateLimit.errorResponse;

    const body = await req.json().catch(() => ({}));
    const { assistantId, action = 'update', item } = body;
    // Any WordPress post type slug (custom post types included), 'products' or 'documents'.
    const batchType = normalizeBatchType(body.batchType ?? 'products');

    if (!batchType) {
      return NextResponse.json(
        { success: false, error: 'batchType must be a WordPress post type slug, "products" or "documents".' },
        { status: 400, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    if (!assistantId || !item || !item.id) {
      return NextResponse.json(
        { success: false, error: 'assistantId and item.id are required' },
        { status: 400, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    const assistant = await Database.getAssistantById(assistantId);
    if (!assistant) {
      return NextResponse.json(
        { success: false, error: 'Assistant not found' },
        { status: 404, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    // The assistant's connector key is required. An assistant with no key rejects the call (fail closed).
    const auth = authorizeConnectorCall(assistant, presentedConnectorKey(req));
    if (!auth.ok) {
      return NextResponse.json(
        { success: false, error: auth.error },
        { status: auth.status, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    const itemIdentifier = `[WP:${batchType}:${item.id}]`;
    const existingSources = await Database.getKnowledgeSources(assistantId);
    const matchedSource = existingSources.find((s) => s.title.startsWith(itemIdentifier));

    // Handle Deletion
    if (action === 'delete') {
      if (matchedSource) {
        await Database.deleteChunksBySource(matchedSource.id);
        await Database.deleteKnowledgeSource(matchedSource.id);
        clearRetrievalCache(assistantId);
      }
      return NextResponse.json(
        { success: true, action: 'deleted', id: item.id },
        { status: 200, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    const blocked = await wordpressKnowledgeBlock(assistant, Buffer.byteLength(JSON.stringify(item), 'utf-8'));
    if (blocked) {
      return NextResponse.json(
        { success: false, storageLimitReached: blocked.status === 403, error: blocked.error },
        { status: blocked.status, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    // Same content as last time (saving a post in WordPress sends it even if nothing changed): keep what is indexed.
    const contentHash = wordpressContentHash(item, batchType);
    const kept = await unchangedChunkCount(matchedSource, contentHash);
    if (kept > 0) {
      return NextResponse.json(
        { success: true, action: 'unchanged', id: item.id, chunks: kept },
        { status: 200, headers: { 'Access-Control-Allow-Origin': '*' } }
      );
    }

    // Handle Update / Insert
    if (matchedSource) {
      await Database.deleteChunksBySource(matchedSource.id);
      await Database.deleteKnowledgeSource(matchedSource.id);
    }

    const itemTitle = `${itemIdentifier} ${item.title || 'Untitled'}`;
    const cleanMarkdown = formatWordPressItem(item, batchType);

    if (!cleanMarkdown.trim()) {
      return NextResponse.json({ success: true, message: 'Item empty' });
    }

    const source = await Database.createKnowledgeSource({
      assistantId,
      title: itemTitle,
      type: batchType === 'products' ? 'custom' : 'web_page',
      fileSizeBytes: Buffer.byteLength(cleanMarkdown, 'utf-8'),
      status: 'processing',
    });

    const doc = {
      title: itemTitle,
      type: (batchType === 'products' ? 'custom' : 'web_page') as any,
      content: cleanMarkdown,
      metadata: { wpId: item.id, batchType, sku: item.sku || '', price: item.price || '' },
    };

    const rawChunks = chunkDocument(doc, { maxChunkCharacters: 1600, chunkOverlap: 200 });
    const textsToEmbed = rawChunks.map((c) => c.content);
    const embeddings = await generateEmbeddingsBatch(textsToEmbed);

    const chunkRecords = rawChunks.map((chunk, i) => ({
      assistantId,
      knowledgeSourceId: source.id,
      content: chunk.content,
      chunkIndex: chunk.chunkIndex,
      tokenCount: chunk.tokenCount,
      metadata: { ...chunk.metadata, sourceTitle: itemTitle, wpId: item.id, contentHash },
      embedding: embeddings[i],
    }));

    await Database.saveChunks(chunkRecords);
    await Database.updateKnowledgeSource(source.id, {
      status: 'ready',
      chunkCount: chunkRecords.length,
    });

    clearRetrievalCache(assistantId);

    return NextResponse.json(
      { success: true, action: 'updated', id: item.id, chunks: chunkRecords.length },
      { status: 200, headers: { 'Access-Control-Allow-Origin': '*' } }
    );
  } catch (error: any) {
    console.error('[WordPressConnector] Sync-item failed:', error);
    return NextResponse.json(
      { success: false, error: error?.message || 'Failed to sync item' },
      { status: 500, headers: { 'Access-Control-Allow-Origin': '*' } }
    );
  }
}
