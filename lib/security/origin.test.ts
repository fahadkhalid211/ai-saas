import { describe, it, expect, afterEach, vi } from 'vitest';
import { canonicalOrigin, isInternalHostname, requestOrigin } from './origin';

const req = (url: string) => new Request(url);

describe('canonicalOrigin', () => {
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it('uses the configured origin for the same site (apex <-> www)', () => {
    vi.stubEnv('NODE_ENV', 'production');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'https://www.crescelo.com');
    expect(canonicalOrigin(req('https://crescelo.com/api/auth/oauth/google'))).toBe('https://www.crescelo.com');
  });

  it('ignores a stale value that points at another domain', () => {
    vi.stubEnv('NODE_ENV', 'production');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'https://kortex-old.vercel.app');
    expect(canonicalOrigin(req('https://www.crescelo.com/api/auth/oauth/google'))).toBe('https://www.crescelo.com');
  });

  it('accepts a value without a scheme and ignores garbage', () => {
    vi.stubEnv('NODE_ENV', 'production');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'www.crescelo.com');
    expect(canonicalOrigin(req('https://crescelo.com/x'))).toBe('https://www.crescelo.com');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'http://');
    expect(canonicalOrigin(req('https://crescelo.com/x'))).toBe('https://crescelo.com');
  });

  it('uses the request origin in development', () => {
    vi.stubEnv('NODE_ENV', 'development');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'https://www.crescelo.com');
    expect(canonicalOrigin(req('http://localhost:3000/x'))).toBe('http://localhost:3000');
  });
});

describe('behind a reverse proxy that forwards the bind address (Hostinger)', () => {
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  const proxied = (headers: Record<string, string>) =>
    new Request('https://0.0.0.0:3000/api/auth/oauth/google', { headers });

  it('never hands out 0.0.0.0 when the configured domain is set', () => {
    vi.stubEnv('NODE_ENV', 'production');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'https://crescelo.com');
    expect(canonicalOrigin(proxied({}))).toBe('https://crescelo.com');
    expect(canonicalOrigin(proxied({ host: '0.0.0.0:3000' }))).toBe('https://crescelo.com');
  });

  it('reads the visitor host from forwarded headers', () => {
    vi.stubEnv('NODE_ENV', 'production');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', '');
    expect(requestOrigin(proxied({ 'x-forwarded-host': 'www.crescelo.com', 'x-forwarded-proto': 'https' }))).toBe('https://www.crescelo.com');
    expect(requestOrigin(proxied({ host: 'crescelo.com' }))).toBe('https://crescelo.com');
    expect(canonicalOrigin(proxied({ host: 'crescelo.com' }))).toBe('https://crescelo.com');
  });

  it('keeps the configured domain for the same site and ignores a stale one', () => {
    vi.stubEnv('NODE_ENV', 'production');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'https://www.crescelo.com');
    expect(canonicalOrigin(proxied({ host: 'crescelo.com' }))).toBe('https://www.crescelo.com');
    vi.stubEnv('NEXT_PUBLIC_APP_URL', 'https://old.vercel.app');
    expect(canonicalOrigin(proxied({ host: 'crescelo.com' }))).toBe('https://crescelo.com');
  });

  it('flags bind and loopback addresses as internal', () => {
    for (const h of ['0.0.0.0', 'localhost', '127.0.0.1', '[::1]', '::']) expect(isInternalHostname(h)).toBe(true);
    expect(isInternalHostname('crescelo.com')).toBe(false);
  });
});
