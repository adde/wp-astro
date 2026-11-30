/**
 * POST /api/revalidate – purges cached pages. Called by WordPress (headless.php) on content changes.
 * Requires the `X-Revalidate-Secret` header to match REVALIDATE_SECRET.
 */
import type { APIRoute } from 'astro';
import { REVALIDATE_SECRET } from 'astro:env/server';
import { CACHE_TAG } from '../../lib/cache';

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' },
  });

/** Constant-time string comparison, so the secret can't be guessed via response timing. */
const safeEqual = (a: string, b: string) => {
  const [x, y] = [new TextEncoder().encode(a), new TextEncoder().encode(b)];
  let diff = x.length ^ y.length;
  for (let i = 0; i < y.length; i++) diff |= (x[i] ?? 0) ^ y[i];
  return diff === 0;
};

export const POST: APIRoute = async ({ request, cache }) => {
  // Nothing is cached in `astro dev`, so there is nothing to purge (and nothing to protect).
  if (!cache.enabled) {
    return json({ revalidated: false, reason: 'Cache is disabled (dev mode).' });
  }
  if (!REVALIDATE_SECRET) {
    return json({ error: 'Revalidation is not configured (REVALIDATE_SECRET is not set).' }, 503);
  }
  if (!safeEqual(request.headers.get('x-revalidate-secret') ?? '', REVALIDATE_SECRET)) {
    return json({ error: 'Unauthorized' }, 401);
  }

  await cache.invalidate({ tags: CACHE_TAG });
  return json({ revalidated: true, tags: [CACHE_TAG] });
};
