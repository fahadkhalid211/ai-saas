/**
 * Where to send someone after signing in, when a page asked to come back to itself (for example the WordPress
 * connect page, whose query string carries the site URL, return URL and state token).
 *
 * Only same-origin paths under `/connect/` are accepted, so a crafted link can never turn sign-in into an open
 * redirect. Safe to use on both server and client.
 */
const MAX_LENGTH = 2000;

export function safeReturnPath(raw: unknown): string | null {
  if (typeof raw !== 'string') return null;
  const value = raw.trim();
  if (!value || value.length > MAX_LENGTH) return null;
  // Relative path only: no scheme, no protocol-relative "//host", no backslashes browsers treat as slashes.
  if (!value.startsWith('/') || value.startsWith('//') || value.includes('\\')) return null;
  // eslint-disable-next-line no-control-regex
  if (/[\u0000-\u001f\u007f]/.test(value)) return null;
  // /connect/<integration> with an optional locale prefix, then an optional query string.
  return /^\/(?:[a-z]{2}(?:-[A-Za-z]{2,4})?\/)?connect\/[a-z0-9-]+\/?(?:\?[^#]*)?$/.test(value) ? value : null;
}

/** Cookie that remembers the return path across the Google redirect. */
export const RETURN_PATH_COOKIE = 'crescelo_oauth_next';
