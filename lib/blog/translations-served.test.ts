import { describe, expect, it } from 'vitest';
import { getPostInLocale } from './translated';
import { blogLanguages, translatedSlugs } from './translations';
import { LOCALES } from '../i18n/paths';

/**
 * A translation whose structure differs from the English article (and is not marked `localized`) is silently ignored and the
 * English text is shown instead. These tests make that visible: every translation that exists must really be the one served.
 */
describe('translated articles are the ones that get served', () => {
  for (const locale of LOCALES.filter((l) => l !== 'en')) {
    it(`${locale}: every translated article is shown in ${locale}, not replaced by the English text`, async () => {
      const notServed: string[] = [];
      for (const slug of translatedSlugs(locale)) {
        const served = await getPostInLocale(slug, locale);
        if (!served?.translated) notServed.push(slug);
      }
      expect(notServed).toEqual([]);
    }, 60_000);
  }

  it('offers articles in English only while the site is English only', async () => {
    expect(blogLanguages('conversational-lead-capture')).toEqual(['en']);
    const served = await getPostInLocale('conversational-lead-capture', 'es');
    expect(served?.translated).toBe(false);
  });
});
