// Tells Bing, Yandex and other IndexNow engines which pages exist, so they are crawled (and reach ChatGPT search / Copilot) within
// hours instead of weeks. Run after a deploy:  node scripts/indexnow.mjs [https://www.crescelo.com]
// The key is public by design: it is served from public/<key>.txt. INDEXNOW_KEY overrides it.
const key = process.env.INDEXNOW_KEY?.trim() || 'c708649dcec3437bb8ace78d42c16b2f';
const origin = (process.argv[2] || 'https://www.crescelo.com').replace(/\/$/, '');

const xml = await (await fetch(`${origin}/sitemap.xml`)).text();
const urls = [...xml.matchAll(/<loc>([^<]+)<\/loc>/g)].map((m) => m[1]);
if (!urls.length) { console.error('No URLs in sitemap.'); process.exit(1); }

for (let i = 0; i < urls.length; i += 10000) {
  const res = await fetch('https://api.indexnow.org/indexnow', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
    body: JSON.stringify({ host: new URL(origin).host, key, keyLocation: `${origin}/${key}.txt`, urlList: urls.slice(i, i + 10000) }),
  });
  console.log(`Submitted ${Math.min(10000, urls.length - i)} URLs: HTTP ${res.status}`);
}
