/**
 * The public origin of this app, used to build OAuth redirect URIs and post-login redirects.
 *
 * In production it comes from NEXT_PUBLIC_APP_URL so a forged Host header cannot steer a redirect
 * or the redirect_uri sent to an identity provider. It is only honoured when it belongs to the same
 * site as the request (crescelo.com <-> www.crescelo.com); a stale value pointing at some other
 * domain (an old *.vercel.app address, say) is ignored rather than bouncing visitors there.
 * In development it is the request's own origin.
 *
 * Behind a reverse proxy (Hostinger's LiteSpeed, for one) `req.url` carries the address the Node
 * server is bound to, such as https://0.0.0.0:3000, not the domain the visitor typed. The address
 * the visitor used is read from the forwarded / Host headers instead, and a bind address is never
 * handed out as the public origin.
 */
function registrableDomain(hostname: string): string {
  return hostname.toLowerCase().split('.').slice(-2).join('.');
}

/** True for addresses a server binds to or reaches itself on, which are never the public site. */
export function isInternalHostname(hostname: string): boolean {
  const h = hostname.toLowerCase().replace(/^\[|\]$/g, '');
  return (
    h === '' ||
    h === '0.0.0.0' ||
    h === '::' ||
    h === '::1' ||
    h === 'localhost' ||
    h.endsWith('.localhost') ||
    /^127\./.test(h)
  );
}

function firstHeaderValue(req: Request, name: string): string {
  return (req.headers.get(name) || '').split(',')[0].trim();
}

/**
 * The origin the visitor's browser used for this request: the forwarded host and scheme when a
 * proxy supplies them, then the Host header, then `req.url`.
 */
export function requestOrigin(req: Request): string {
  const requestUrl = new URL(req.url);
  const host = firstHeaderValue(req, 'x-forwarded-host') || firstHeaderValue(req, 'host');
  if (!host) return requestUrl.origin;
  const proto = firstHeaderValue(req, 'x-forwarded-proto').replace(/:$/, '') || requestUrl.protocol.replace(/:$/, '');
  try {
    const url = new URL(`${proto === 'http' ? 'http' : 'https'}://${host}`);
    // A proxy that forwards the bind address tells us nothing; keep what Next.js saw.
    return isInternalHostname(url.hostname) ? requestUrl.origin : url.origin;
  } catch {
    return requestUrl.origin;
  }
}

export function canonicalOrigin(req: Request): string {
  if (process.env.NODE_ENV !== 'production') return new URL(req.url).origin;

  const seen = new URL(requestOrigin(req));
  const configured = (process.env.NEXT_PUBLIC_APP_URL || '').trim();
  if (configured) {
    try {
      const withScheme = /^https?:\/\//i.test(configured) ? configured : `https://${configured}`;
      const url = new URL(withScheme);
      if (url.hostname && !isInternalHostname(url.hostname)) {
        // Same site, or the request only shows the server's bind address: the configured domain wins.
        if (isInternalHostname(seen.hostname) || registrableDomain(url.hostname) === registrableDomain(seen.hostname)) {
          return url.origin;
        }
      }
    } catch {
      // fall through to the request origin
    }
  }
  return seen.origin;
}
