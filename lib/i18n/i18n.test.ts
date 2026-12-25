import { describe, expect, it } from 'vitest';
import { resolveGeoLocale, isValidLocale, getLocaleInfo } from './config';
import { DICTIONARIES, getDictionary } from './dictionaries';
import { SUPPORTED_LOCALES, type SupportedLocale } from './types';

describe('i18n and Geo-Detection Engine', () => {
  // The site is English only for now (it keeps the build small enough for the host).
  it('answers in English for the countries that used to have their own language', () => {
    for (const [code, name] of [['SE', 'Sweden'], ['FI', 'Finland'], ['IT', 'Italy'], ['ES', 'Spain'], ['MX', 'Mexico']]) {
      const res = resolveGeoLocale(code);
      expect(res).toMatchObject({ locale: 'en', country: code, countryName: name, isAutoDetected: false });
    }
  });

  it('defaults other countries (US, UK, DE, FR, etc.) to English (en)', () => {
    const us = resolveGeoLocale('US');
    expect(us.locale).toBe('en');
    expect(us.isAutoDetected).toBe(false);

    const uk = resolveGeoLocale('GB');
    expect(uk.locale).toBe('en');
    expect(uk.isAutoDetected).toBe(false);

    const germany = resolveGeoLocale('DE');
    expect(germany.locale).toBe('en');
    expect(germany.isAutoDetected).toBe(false);
  });

  it('ignores the browser language', () => {
    expect(resolveGeoLocale(null, 'sv-SE,sv;q=0.9,en;q=0.8').locale).toBe('en');
    expect(resolveGeoLocale(null, 'it-IT,it;q=0.9').locale).toBe('en');
  });

  it('accepts English as the only locale', () => {
    expect(isValidLocale('en')).toBe(true);
    for (const other of ['sv', 'fi', 'it', 'es', 'fr', 'de', '']) expect(isValidLocale(other)).toBe(false);
  });

  it('provides complete dictionaries for all 5 languages including Phase 2 marketing and auth sections', () => {
    const locales: SupportedLocale[] = ['en', 'sv', 'fi', 'it', 'es'];
    for (const loc of locales) {
      const dict = getDictionary(loc);
      // Phase 1
      expect(dict.nav.login).toBeDefined();
      expect(dict.nav.signup).toBeDefined();
      expect(dict.geoBanner.visitingFrom).toBeDefined();
      expect(dict.geoBanner.keep).toBeDefined();
      expect(dict.geoBanner.switchToEnglish).toBeDefined();
      expect(dict.footer.allRightsReserved).toBeDefined();

      // Phase 2 Marketing
      expect(dict.hero.eyebrow).toBeDefined();
      expect(dict.hero.title[0]).toBeDefined();
      expect(dict.hero.title[1]).toBeDefined();
      expect(dict.hero.primaryCta).toBeDefined();
      expect(dict.hero.turns.length).toBeGreaterThanOrEqual(3);

      expect(dict.story.title).toBeDefined();
      expect(dict.story.before.length).toBeGreaterThanOrEqual(4);
      expect(dict.story.after.length).toBeGreaterThanOrEqual(3);

      expect(dict.demo.question).toBeDefined();
      expect(dict.demo.groundedText).toBeDefined();

      expect(dict.useCases.items.length).toBeGreaterThanOrEqual(4);
      expect(dict.pricing.monthly).toBeDefined();
      expect(dict.pricing.annual).toBeDefined();
      expect(dict.faq.items.length).toBeGreaterThanOrEqual(8);
      expect(dict.finalCta.primary).toBeDefined();

      // Phase 2 Auth
      expect(dict.auth.registerTitle).toBeDefined();
      expect(dict.auth.loginTitle).toBeDefined();
      expect(dict.auth.continueWithGoogle).toBeDefined();
      expect(dict.auth.businessNameLabel).toBeDefined();
    }
  });
});
