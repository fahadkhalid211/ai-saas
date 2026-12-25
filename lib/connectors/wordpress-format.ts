/**
 * Turns items sent by the Crescelo WordPress plugin into Markdown for the knowledge base.
 *
 * Shared by the bulk route (`/api/connectors/wordpress/sync`) and the real-time route (`.../sync-item`) so an item
 * looks the same whichever route indexed it. Items come from third-party sites, so every field is treated as
 * untrusted: anything that is not the expected shape is coerced or ignored instead of throwing.
 */

/** Batch keys the plugin uses besides post type slugs. */
const SPECIAL_BATCH_TYPES = new Set(['products', 'documents']);

/**
 * A safe batch type: `products`, `documents`, or a WordPress post type slug (lowercase letters, digits, `_` and `-`,
 * at most 20 characters, which is WordPress' own limit). Returns null for anything else.
 */
export function normalizeBatchType(raw: unknown): string | null {
  if (typeof raw !== 'string') return null;
  const value = raw.trim().toLowerCase();
  if (SPECIAL_BATCH_TYPES.has(value)) return value;
  return /^[a-z0-9_-]{1,20}$/.test(value) ? value : null;
}

function str(value: unknown): string {
  if (typeof value === 'string') return value.trim();
  if (typeof value === 'number' || typeof value === 'boolean') return String(value);
  return '';
}

function list(value: unknown): string {
  if (Array.isArray(value)) return value.map(str).filter(Boolean).join(', ');
  return str(value);
}

/** Lines for a `{ label: [terms] }` map such as taxonomies or attributes. */
function termLines(map: unknown, indent: string): string[] {
  if (!map || typeof map !== 'object' || Array.isArray(map)) return [];
  const lines: string[] = [];
  for (const [key, val] of Object.entries(map as Record<string, unknown>)) {
    const text = list(val);
    if (text) lines.push(`${indent}**${str(key)}**: ${text}`);
  }
  return lines;
}

function metaLines(meta: unknown): string[] {
  if (!meta || typeof meta !== 'object' || Array.isArray(meta)) return [];
  const lines: string[] = [];
  for (const [key, val] of Object.entries(meta as Record<string, unknown>)) {
    if (val === undefined || val === null || val === '') continue;
    const text = Array.isArray(val) ? list(val) : typeof val === 'object' ? JSON.stringify(val) : str(val);
    if (text) lines.push(`  - **${str(key)}**: ${text}`);
  }
  return lines;
}

export function formatProductToMarkdown(item: any): string {
  const parts: string[] = [];
  parts.push(`# Product: ${str(item.title) || 'Untitled Product'}`);
  parts.push(`- **Product ID**: ${str(item.id)}`);
  if (str(item.sku)) parts.push(`- **SKU**: ${str(item.sku)}`);
  if (str(item.price)) parts.push(`- **Price**: ${str(item.price)}`);
  if (str(item.regularPrice) && str(item.regularPrice) !== str(item.price)) {
    parts.push(`- **Regular Price**: ${str(item.regularPrice)}`);
  }
  if (str(item.salePrice)) parts.push(`- **Sale Price**: ${str(item.salePrice)}`);
  if (str(item.stockStatus)) {
    const qty = typeof item.stockQuantity === 'number' ? ` (${item.stockQuantity} in stock)` : '';
    parts.push(`- **Stock Status**: ${str(item.stockStatus)}${qty}`);
  }

  const categories = list(item.categories);
  if (categories) parts.push(`- **Categories**: ${categories}`);
  const tags = list(item.tags);
  if (tags) parts.push(`- **Tags**: ${tags}`);

  // Brands and other custom product taxonomies.
  for (const line of termLines(item.taxonomies, '- ')) parts.push(line);

  const attrLines = termLines(item.attributes, '  - ');
  if (attrLines.length > 0) parts.push(`- **Attributes & Variations**:\n${attrLines.join('\n')}`);

  if (str(item.url)) parts.push(`- **Product URL**: ${str(item.url)}`);
  if (str(item.imageUrl)) parts.push(`- **Image URL**: ${str(item.imageUrl)}`);
  if (str(item.dateModified)) parts.push(`- **Last Updated**: ${str(item.dateModified)}`);

  if (str(item.shortDescription)) parts.push(`\n### Overview\n${str(item.shortDescription)}`);
  if (str(item.description)) parts.push(`\n### Product Details & Specifications\n${str(item.description)}`);

  return parts.join('\n');
}

export function formatPageToMarkdown(item: any, batchType: string): string {
  const parts: string[] = [];
  parts.push(`# ${str(item.title) || 'Untitled Document'}`);
  if (str(item.url)) parts.push(`- **URL**: ${str(item.url)}`);
  parts.push(`- **Content Type**: ${str(item.postTypeLabel) || str(item.postType) || batchType}`);
  if (str(item.author)) parts.push(`- **Author**: ${str(item.author)}`);
  if (str(item.dateModified)) parts.push(`- **Last Updated**: ${str(item.dateModified)}`);

  const categories = list(item.categories);
  if (categories) parts.push(`- **Categories**: ${categories}`);
  const tags = list(item.tags);
  if (tags) parts.push(`- **Tags**: ${tags}`);

  for (const line of termLines(item.taxonomies, '- ')) {
    // Categories and tags are already listed above.
    if (/^- \*\*(Categories|Tags)\*\*:/.test(line) && (categories || tags)) continue;
    parts.push(line);
  }

  const meta = metaLines(item.meta);
  if (meta.length > 0) parts.push(`- **Metadata & Custom Fields**:\n${meta.join('\n')}`);

  if (str(item.imageUrl)) parts.push(`- **Featured Image**: ${str(item.imageUrl)}`);
  if (str(item.excerpt)) parts.push(`\n### Summary\n${str(item.excerpt)}`);
  if (str(item.content)) parts.push(`\n### Content\n${str(item.content)}`);

  return parts.join('\n');
}

/** Markdown for any item, chosen by batch type. */
export function formatWordPressItem(item: any, batchType: string): string {
  return batchType === 'products' ? formatProductToMarkdown(item) : formatPageToMarkdown(item, batchType);
}
