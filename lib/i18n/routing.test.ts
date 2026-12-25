import { describe, expect, it } from 'vitest';
import { decideRoute, type RoutingInput } from './routing';
import { isLocalizablePath, localizeHref, splitLocale, alternatesFor } from './paths';
import { translate } from './translate';
import { localizeJsonLd } from './jsonld';
import { LOCALES } from './paths';
import fs from 'node:fs';

const HUMAN = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120';
const base = (over: Partial<RoutingInput>): RoutingInput => ({
  pathname: '/pricing', search: '', method: 'GET', host: 'www.crescelo.com', cookies: {}, country: null, acceptLanguage: null,
  userAgent: HUMAN, accept: 'text/html', translatedBlog: { sv: ['a-post'] }, ...over,
});

describe('paths', () => {
  // English only for now: every link points at the plain address.
  it('gives every public page one address, without a language prefix', () => {
    expect(localizeHref('/pricing', 'sv')).toBe('/pricing');
    expect(localizeHref('/', 'fi')).toBe('/');
    expect(localizeHref('/sv/pricing', 'en')).toBe('/pricing');
    expect(localizeHref('/es/pricing?x=1#a', 'es')).toBe('/pricing?x=1#a');
  });
  it('leaves the app, files and other sites alone', () => {
    expect(localizeHref('/dashboard', 'sv')).toBe('/dashboard');
    expect(localizeHref('/login?mode=register', 'sv')).toBe('/login?mode=register');
    expect(localizeHref('https://example.com/x', 'sv')).toBe('https://example.com/x');
    expect(localizeHref('#top', 'sv')).toBe('#top');
    expect(isLocalizablePath('/blog/feed.xml')).toBe(false);
    expect(isLocalizablePath('/api/x')).toBe(false);
  });
  it('still recognises an old language prefix', () => {
    expect(splitLocale('/sv/blog/x')).toEqual({ locale: 'sv', path: '/blog/x' });
    expect(splitLocale('/svensk')).toEqual({ locale: null, path: '/svensk' });
    expect(alternatesFor('/pricing').map((a) => a.path)).toEqual(['/pricing']);
  });
});

describe('routing decisions', () => {
  it('never sends a visitor to another language, whatever their country, browser or saved choice', () => {
    const english = { action: 'rewrite', to: '/en/pricing' };
    expect(decideRoute(base({ country: 'SE' }))).toEqual(english);
    expect(decideRoute(base({ acceptLanguage: 'es-ES,es;q=0.9' }))).toEqual(english);
    expect(decideRoute(base({ country: 'US', cookies: { locale: 'fi' } }))).toEqual(english);
    expect(decideRoute(base({ pathname: '/blog/a-post', country: 'SE' }))).toEqual({ action: 'rewrite', to: '/en/blog/a-post' });
  });
  it('moves old language addresses to the English page for good', () => {
    for (const [from, to] of [['/en/pricing', '/pricing'], ['/sv/pricing', '/pricing'], ['/es/blog/a-post', '/blog/a-post'], ['/sv/dashboard', '/dashboard']]) {
      expect(decideRoute(base({ pathname: from }))).toMatchObject({ action: 'redirect', to, status: 308 });
    }
  });
  it('serves the signed-in screens in English at the same address', () => {
    expect(decideRoute(base({ pathname: '/dashboard', cookies: { locale: 'it' } }))).toEqual({ action: 'rewrite', to: '/en/dashboard' });
    expect(decideRoute(base({ pathname: '/embed/abc', cookies: { locale: 'it' } }))).toEqual({ action: 'rewrite', to: '/en/embed/abc' });
  });
});

describe('translate', () => {
  it('falls back to English and keeps the spaces around a text', () => {
    globalThis.__I18N = { sv: { 'Save changes': 'Spara ändringar', '{n} leads': '{n} leads' } };
    expect(translate(' Save changes ', 'sv')).toBe(' Spara ändringar ');
    expect(translate('Unknown text', 'sv')).toBe('Unknown text');
    expect(translate('{n} leads', 'sv', { n: 3 })).toBe('3 leads');
    expect(translate('Save changes', 'en')).toBe('Save changes');
    delete globalThis.__I18N;
  });
});

describe('structured data', () => {
  it('keeps the plain page address and leaves shared identities and images alone', () => {
    const out: any = localizeJsonLd({ inLanguage: 'en', url: 'https://x.com/pricing', '@id': 'https://x.com/#organization', image: 'https://x.com/opengraph-image' }, 'en', 'https://x.com');
    expect(out).toMatchObject({ inLanguage: 'en', url: 'https://x.com/pricing', '@id': 'https://x.com/#organization', image: 'https://x.com/opengraph-image' });
  });
});

describe('catalogs', () => {
  it('keep every {placeholder} and **bold** marker of the English text', () => {
    const sig = (t: string) => (t.match(/\{\w+\}/g) || []).sort().join(',') + '|' + (t.match(/\*\*/g) || []).length;
    for (const l of LOCALES.filter((x) => x !== 'en')) {
      const cat = JSON.parse(fs.readFileSync(`lib/i18n/catalog/${l}.json`, 'utf8')) as Record<string, string>;
      expect(Object.keys(cat).length).toBeGreaterThan(4000);
      for (const [en, tr] of Object.entries(cat)) expect(sig(tr), `${l}: ${en}`).toBe(sig(en));
    }
  });
});
