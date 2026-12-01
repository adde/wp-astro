# Headless WordPress + Astro demo

WordPress (with ACF Pro) is the CMS. Astro renders the frontend, fetches pages over the WordPress REST API and styles them with Tailwind CSS.

```
┌──────────────────────────┐   REST API (JSON)    ┌──────────────────────────┐
│ WordPress  :8080         │ ───────────────────▶ │ Astro (SSR)  :4321       │
│ ACF Pro flexible content │                      │ [...slug].astro          │
│ mu-plugins/headless.php  │                      │ BlockRenderer → blocks/* │
└──────────────────────────┘                      └──────────────────────────┘
```

- **Dynamic routes:** create a page "Example" in WordPress and it's live at `/example`. Child pages work too (`/about/team`). Astro runs in server mode, so you don't need to rebuild.
- **Blocks:** each page is an ACF flexible content field (`blocks`). Each layout maps to an Astro component.
- **Fields in git, editable in the UI:** ACF field groups are stored as ACF Local JSON in `wordpress/acf-json`. Edit them in wp-admin and the JSON is updated; change the JSON (for example via `git pull`) and sync it into WordPress.

## Requirements

- Docker + Docker Compose. WordPress runs as your user ID so that files it writes (ACF JSON) belong to you. The default is 1000; if `id -u` shows something else, put `HOST_UID=...` and `HOST_GID=...` in a `.env` file next to `docker-compose.yml`.
- Node.js ≥ 22.23.4. The repo pins Node 24 in `mise.toml`, so with [mise](https://mise.jdx.dev) installed, run `mise install`
- An ACF Pro zip (it's licensed, so it isn't included)

## Getting started

```bash
# 1. Add ACF Pro
unzip advanced-custom-fields-pro.zip -d wordpress/plugins/
# -> wordpress/plugins/advanced-custom-fields-pro/acf.php

# 2. Build and start WordPress
docker compose up -d --build

# 3. Install WP, activate ACF Pro, import ACF field groups and seed demo pages (safe to re-run)
docker compose run --rm wpcli sh /scripts/setup.sh

# 4. Start Astro
cd frontend
npm install
npm run dev
```

In Astro 7, `npm run dev` starts the dev server in the background and gives you your terminal back. Use `npx astro dev status`, `npx astro dev logs` and `npx astro dev stop` to check on it, read its output or stop it.

| URL | |
| --- | --- |
| http://localhost:4321 | Astro frontend |
| http://localhost:8080/wp-admin | WordPress admin (`admin` / `admin`) |
| http://localhost:8080/wp-json/headless/v1/site | Site info endpoint |
| http://localhost:8080/wp-json/wp/v2/pages?acf_format=standard | Pages with ACF blocks |

To point Astro at another WordPress instance, set `WP_URL` (default `http://localhost:8080`) in `frontend/.env` or in the environment. It's read when the server runs, so you don't need to rebuild.

## Debugging

WordPress runs with PHP 8.5. To see PHP notices, warnings and deprecations, start WordPress in debug mode and follow its logs:

```bash
WORDPRESS_DEBUG=1 docker compose up -d wordpress
docker compose logs -f wordpress
```

Run `docker compose up -d wordpress` without the variable to turn debug mode off again. Debug mode only lasts until the container is recreated. Running a `wpcli` command recreates it if the variable isn't set in that shell too, so `export WORDPRESS_DEBUG=1` for longer debugging sessions.

## How it works

### WordPress: `wordpress/mu-plugins/headless.php`
- Loads and saves ACF field groups as **Local JSON** in `wp-content/acf-json` (mounted from `wordpress/acf-json`). The **Page blocks** group is a flexible content field with *Show in REST API* turned on, so it appears as `acf.blocks` on `/wp/v2/pages`.
- Removes the page editor, so pages are built from blocks only.
- Redirects every WordPress frontend URL (pages, posts, feeds, 404s and so on) to `/wp-admin`. The REST API, `wp-login.php`, wp-admin and files under `wp-content` aren't affected.
- Points the site name (house icon) and "Visit Site" in the admin bar at the Astro start page.
- Rewrites page permalinks to the Astro URL (`HEADLESS_FRONTEND_URL`, set in `docker-compose.yml`). As a result, "View page" in wp-admin and ACF link fields point at the frontend.
- Registers **page templates** (currently *Team*), which appear under Page Attributes → Template. There are no PHP template files: the REST API returns the chosen template as `template`, and Astro renders the matching component.
- Registers a **Main menu** location, which also turns on **Appearance → Menus** for the block theme. Astro's header shows whatever menu is assigned to that location, with child items as dropdowns (two levels). If no menu is assigned, it falls back to the top-level pages.
- Saves uploaded JPEG, PNG, WebP and HEIC images as **AVIF**: the full-size image and every generated size. WordPress keeps the uploaded file as the original. GIFs are left as they are so animations keep working. This only applies to new uploads. To convert existing images, run `docker compose run --rm wpcli wp media regenerate --yes`.
- Adds `GET /wp-json/headless/v1/site`, which returns the site name, the front page ID and the main menu as a nested tree.

### Astro: `frontend/`
| File | Role |
| --- | --- |
| `src/lib/wp.ts` | REST client, TypeScript types for blocks, and helpers |
| `src/pages/index.astro` | Renders the page set under *Settings → Reading* as the homepage |
| `src/pages/[...slug].astro` | Catch-all route. Looks up the page by its last slug segment, checks the full path, then redirects to the canonical path or returns a 404 |
| `src/lib/cache.ts` | Cache lifetimes. `cachePage()` marks a response as cacheable |
| `src/pages/api/revalidate.ts` | `POST` endpoint WordPress calls to clear the page cache |
| `src/components/PageContent.astro` | Picks a template component from the page's WordPress template |
| `src/templates/*.astro` | `Default` renders the blocks. `Team` renders the blocks plus a static team section |
| `src/components/BlockRenderer.astro` | Maps `acf_fc_layout` to a component |
| `src/components/blocks/*.astro` | Hero, RichText, MediaText, FeatureGrid, Cta, Faq |
| `src/styles/global.css` | Tailwind v4 plus the typography plugin and a `brand` colour palette |

### Adding a page template
1. Add it to `headless_page_templates()` in `headless.php`, for example `'landing' => 'Landing page'`.
2. Create `src/templates/Landing.astro`. It receives `page` and can render `getBlocks(page)` with `BlockRenderer`, plus anything else.
3. Register it in `src/components/PageContent.astro`. Pages with an unknown or default template use `Default.astro`.

### Editing ACF fields and blocks

Edit field groups in wp-admin under **Custom Fields → Field Groups**. Saving writes the change to `wordpress/acf-json/<group key>.json`; commit that file.

When the JSON is newer than the database (for example after `git pull`), the Field Groups screen shows **Sync available**. Click it, or run:

```bash
docker compose run --rm wpcli wp eval-file /scripts/acf-sync.php
```

Don't change a field's **name** or the layout **name** once content exists. Astro reads fields by name, and existing content is stored under the old one. Labels can change freely.

### Adding a new block
1. In wp-admin, open **Custom Fields → Field Groups → Page blocks** and add a layout to the *Blocks* field. The layout **name** (for example `quote`) is what Astro sees as `acf_fc_layout`.
2. Add its type to the `Block` union in `src/lib/wp.ts`.
3. Create `src/components/blocks/Quote.astro` and register it under the layout name in `BlockRenderer.astro`.
4. Commit `wordpress/acf-json/group_page_blocks.json` along with the Astro changes.

In dev mode, a block that has no component shows up as a yellow placeholder.

## Caching and performance

In production, Astro caches rendered pages, so WordPress isn't queried on every page view. On a Node server the cache lives in memory; on Netlify it lives in Netlify's CDN (see [Deploying to Netlify](#deploying-to-netlify)), and everything below works the same way. When content changes, WordPress tells Astro to clear the cache, so editors see their changes on the next request. In `npm run dev` the cache is off, so you always see live content.

```
Visitor ──▶ (CDN, optional) ──▶ Astro memory cache ──miss──▶ WordPress REST API ──▶ MariaDB
                                       ▲
WordPress save ── POST /api/revalidate ┘  (clears all cached pages)
```

| | Astro memory cache | CDN or proxy (`Cache-Control`) |
| --- | --- | --- |
| Fresh for | 10 min | 60 s |
| Then served stale while refreshing | up to 1 h | up to 5 min |
| Cleared when WordPress content changes | yes, instantly | no (expires on its own) |
| 404 pages | 60 s | 30 s |

Lifetimes are set in `frontend/src/lib/cache.ts`. Responses include an `X-Astro-Cache: HIT | MISS | STALE` header. Static assets (`/_astro/*`) are cached for a year, since their file names change on every build.

WordPress clears the cache when you save, trash or delete a page or menu item, change a menu or menu location, or change the site name, tagline or homepage. Clearing is all or nothing, because menus, titles and slugs affect every page anyway.

**Measured on a development laptop** (the `/tech-stack` page, production build):

| | Before caching | With caching |
| --- | --- | --- |
| One visitor at a time | 18 ms | 0.8 ms |
| 20 concurrent visitors, 95th percentile | 3,490 ms | 10 ms |
| Throughput | 43 pages/s | about 2,250 pages/s |
| WordPress requests per 2,251 page views | about 4,500 | 0 |

### Enabling cache clearing

WordPress and Astro need the same secret. Without it, the cache still works, but edits only appear once a cached page expires (up to 10 minutes).

```bash
# Next to docker-compose.yml (Compose reads this file automatically):
echo "REVALIDATE_SECRET=$(openssl rand -hex 24)" > .env
# Give Astro the same value, as an environment variable or in frontend/.env
```

Use a `.env` file rather than `export`. Every `docker compose run wpcli …` recreates the WordPress container from the current environment, and a shell without the variable silently removes the secret.

WordPress sends the clear request to `REVALIDATE_URL` (`docker-compose.yml`). Locally that's `http://host.docker.internal:4321/api/revalidate`, which only works when Astro listens on all interfaces (`HOST=0.0.0.0`). Failed requests are logged in `docker compose logs wordpress` as `[headless] Cache purge failed`.

### Things to know before scaling out

- **The memory cache belongs to one Node process.** With several Astro instances, each has its own cache, and WordPress only clears the one behind `REVALIDATE_URL`. For more than one instance, put a CDN in front, use a shared cache provider (Astro supports custom providers via `cache.provider`), or deploy to Netlify.
- **A CDN isn't cleared by WordPress.** It follows `Cache-Control` (60 s, plus up to 5 min stale), so edits can take up to about a minute to appear there. To clear it instantly, add a call to your CDN's purge API in `headless_queue_revalidation()`.
- **The memory cache holds up to 1,000 pages** (least recently used are dropped first). Set this with `memoryCache({ max })` in `astro.config.mjs`.

## Deploying to Netlify

The frontend deploys to Netlify as is. The free plan allows commercial use. `astro.config.mjs` switches automatically when building on Netlify (Netlify sets `NETLIFY=true`):

| | Netlify | Everywhere else |
| --- | --- | --- |
| Adapter | `@astrojs/netlify` (serverless functions) | `@astrojs/node` |
| Page cache | Netlify's CDN, cleared with Netlify's purge API | Memory, per process |

**WordPress has to be publicly reachable**, because Netlify fetches content from it and it sends cache-clear requests to Netlify. The local Docker setup won't do for a deployed site.

1. **Create a site in Netlify** from this repository. `netlify.toml` sets the base directory (`frontend`), the build command and Node 24.
2. **Set environment variables in Netlify** (Site configuration → Environment variables):
   - `WP_URL`: the public WordPress URL, for example `https://cms.example.com`
   - `REVALIDATE_SECRET`: a long random value, for example from `openssl rand -hex 24`
3. **Point WordPress at Netlify.** With this repo's Compose file, put these in the `.env` file next to `docker-compose.yml` and run `docker compose up -d wordpress`. On other hosting, define the matching `HEADLESS_*` constants in `wp-config.php`.
   ```bash
   FRONTEND_URL=https://your-site.netlify.app
   REVALIDATE_URL=https://your-site.netlify.app/api/revalidate
   REVALIDATE_SECRET=<same value as in Netlify>
   ```
4. **Check it works:** load a page twice, then look for `Cache-Status: "Netlify Edge"; hit` in the response headers. Edit the page in WordPress and reload. The change should appear right away, and `docker compose logs wordpress` should show no `Cache purge failed` lines.

On Netlify, a cached page is served by the CDN without running the function, and the CDN shares its cache across all function instances. The scaling caveats above about the memory cache therefore don't apply there.

## Production (Node server)

```bash
cd frontend && npm run build
WP_URL=https://cms.example.com REVALIDATE_SECRET=... HOST=0.0.0.0 PORT=4321 node dist/server/entry.mjs
```

In WordPress, set `FRONTEND_URL` to the public Astro URL and `REVALIDATE_URL` to an address where WordPress can reach Astro's `/api/revalidate` (see `docker-compose.yml`).
