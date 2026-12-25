import { describe, it, expect, afterAll, beforeEach, vi } from 'vitest';
import { NextRequest } from 'next/server';

const embed = vi.hoisted(() => vi.fn(async (texts: string[]) => texts.map(() => new Array(384).fill(0.02))));
vi.mock('@/lib/rag/embedder', () => ({ generateEmbeddingsBatch: embed }));

import { Database } from '../db';
import { disablePostgresTemporarily } from '../db/postgres';
import { POST as syncPost } from '../../app/api/connectors/wordpress/sync/route';
import { POST as syncItemPost } from '../../app/api/connectors/wordpress/sync-item/route';
import { wordpressContentHash } from './wordpress-index';

const KEY = 'cres_wp_unchanged_key_123456';
const created: string[] = [];

async function makeAssistant() {
  const ast = await Database.createAssistant({ name: 'WP unchanged', workspaceId: 'default-workspace', webhookSecret: KEY });
  created.push(ast.id);
  return ast;
}

function post(path: string, body: unknown) {
  const ip = `10.${Math.floor(Math.random() * 250)}.${Math.floor(Math.random() * 250)}.${Math.floor(Math.random() * 250)}`;
  return new NextRequest(`http://localhost/api/connectors/wordpress/${path}`, {
    method: 'POST',
    headers: { 'content-type': 'application/json', 'x-forwarded-for': ip, 'x-crescelo-key': KEY },
    body: JSON.stringify(body),
  });
}

const page = { id: 11, title: 'Parking', content: 'Parking is free for all guests behind the building.', dateModified: '2026-01-01' };

beforeEach(() => {
  embed.mockClear();
});

afterAll(async () => {
  for (const id of created) await Database.deleteAssistant(id, '*').catch(() => undefined);
  disablePostgresTemporarily(1);
});

describe('WordPress sync and content that did not change', () => {
  it('ignores the modification date but nothing else', () => {
    const hash = wordpressContentHash(page, 'page');
    expect(wordpressContentHash({ ...page, dateModified: '2026-02-02' }, 'page')).toBe(hash);
    expect(wordpressContentHash({ ...page, content: 'Parking costs 5 a night.' }, 'page')).not.toBe(hash);
    expect(wordpressContentHash({ ...page, title: 'Garage' }, 'page')).not.toBe(hash);
  });

  it('embeds an item once, again only after it changes', async () => {
    const ast = await makeAssistant();
    const send = async (item: typeof page) =>
      (await syncPost(post('sync', { assistantId: ast.id, batchType: 'page', items: [item] }))).json();

    const first = await send(page);
    expect(first).toMatchObject({ success: true, processedCount: 1, unchangedCount: 0 });
    expect(embed).toHaveBeenCalledTimes(1);

    const second = await send({ ...page, dateModified: '2026-03-03' });
    expect(second).toMatchObject({ success: true, processedCount: 1, unchangedCount: 1, totalChunks: first.totalChunks });
    expect(embed).toHaveBeenCalledTimes(1);

    const single = await (await syncItemPost(post('sync-item', { assistantId: ast.id, batchType: 'page', item: page }))).json();
    expect(single).toMatchObject({ success: true, action: 'unchanged' });
    expect(embed).toHaveBeenCalledTimes(1);

    const third = await send({ ...page, content: 'Parking costs 5 a night.' });
    expect(third).toMatchObject({ unchangedCount: 0 });
    expect(embed).toHaveBeenCalledTimes(2);
    expect(await Database.getKnowledgeSources(ast.id)).toHaveLength(1);
  });
});
