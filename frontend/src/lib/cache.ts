import type { AstroGlobal } from 'astro';

/**
 * Every page that renders WordPress content gets this tag. WordPress calls
 * /api/revalidate on any content change, which purges everything with the tag.
 * (Menus, titles and slugs affect every page, so purging per page isn't worth it.)
 */
export const CACHE_TAG = 'wordpress';

/**
 * Lifetimes in seconds. `swr` = after maxAge, serve the stale copy instantly and re-render in the background.
 *
 * - purgeable: Astro's cache provider (memory on Node, Netlify's CDN on Netlify). WordPress purges
 *   it on every change, so it can be long; the lifetime only matters if a purge is missed.
 * - shared: other CDNs / reverse proxies, via Cache-Control. WordPress can't purge those, so this
 *   bounds how stale they can get after an edit. (Netlify's CDN ignores it in favour of the
 *   Netlify-CDN-Cache-Control header the provider sets.)
 */
const TTL = {
  page: { purgeable: { maxAge: 600, swr: 3600 }, shared: { maxAge: 60, swr: 300 } },
  notFound: { purgeable: { maxAge: 60, swr: 0 }, shared: { maxAge: 30, swr: 0 } },
};

/**
 * Marks the current SSR response as cacheable.
 * Must be called before returning (also before `return Astro.redirect()`).
 */
export function cachePage(Astro: AstroGlobal, { notFound = false } = {}) {
  const { purgeable, shared } = notFound ? TTL.notFound : TTL.page;

  // Astro's response cache (no-op in `astro dev`), tagged so /api/revalidate can purge it.
  Astro.cache.set({ ...purgeable, tags: [CACHE_TAG] });

  // Browsers always revalidate; CDNs and proxies cache for `shared`.
  Astro.response.headers.set(
    'Cache-Control',
    `public, max-age=0, s-maxage=${shared.maxAge}${shared.swr ? `, stale-while-revalidate=${shared.swr}` : ''}`,
  );
}
