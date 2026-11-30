// @ts-check
import { defineConfig, envField, memoryCache } from 'astro/config';
import node from '@astrojs/node';
import netlify from '@astrojs/netlify';
import { cacheNetlify } from '@astrojs/netlify/cache';
import tailwindcss from '@tailwindcss/vite';

// Netlify sets NETLIFY=true during its builds. Everywhere else (local, Docker, a VPS) we build for Node.
const onNetlify = process.env.NETLIFY === 'true';

export default defineConfig({
  // Server rendering: pages created in WordPress are available immediately, no rebuild needed.
  output: 'server',
  adapter: onNetlify ? netlify() : node({ mode: 'standalone' }),
  // Rendered pages are cached so WordPress isn't hit on every request; WordPress purges the cache
  // on content changes (POST /api/revalidate). Lifetimes are set per page in src/lib/cache.ts.
  // - Netlify: cached in Netlify's CDN, purged with Netlify's purge API.
  // - Node: cached in memory, per process.
  // Disabled in `astro dev`.
  cache: {
    provider: onNetlify ? cacheNetlify() : memoryCache({ max: 1000 }),
  },
  vite: {
    plugins: [tailwindcss()],
  },
  env: {
    schema: {
      // "secret" = read at runtime, so the same build can point at different WordPress instances.
      WP_URL: envField.string({ context: 'server', access: 'secret', default: 'http://localhost:8080' }),
      // Shared with WordPress; authorizes cache purges via POST /api/revalidate.
      REVALIDATE_SECRET: envField.string({ context: 'server', access: 'secret', optional: true }),
    },
  },
});
