import { WP_URL } from 'astro:env/server';

const API = `${WP_URL.replace(/\/$/, '')}/wp-json`;

/* ---------------------------------------------------------------------------
 * Types – mirror the ACF field group in wordpress/mu-plugins/headless.php
 * ------------------------------------------------------------------------ */

/** ACF returns `false`/`''`/`null` for empty fields. */
type Maybe<T> = T | false | '' | null | undefined;

export interface WPImage {
  url: string;
  alt: string;
  width: number;
  height: number;
  sizes?: Record<string, string | number>;
}

export interface WPLink {
  title: string;
  url: string;
  target: string;
}

export interface HeroBlock {
  acf_fc_layout: 'hero';
  eyebrow?: string;
  heading: string;
  text?: string;
  primary_cta?: Maybe<WPLink>;
  secondary_cta?: Maybe<WPLink>;
  image?: Maybe<WPImage>;
  background?: 'gradient' | 'dark' | 'light';
}

export interface RichTextBlock {
  acf_fc_layout: 'rich_text';
  content: string;
  width?: 'narrow' | 'wide';
}

export interface MediaTextBlock {
  acf_fc_layout: 'media_text';
  image?: Maybe<WPImage>;
  image_position?: 'left' | 'right';
  eyebrow?: string;
  heading?: string;
  content?: string;
  cta?: Maybe<WPLink>;
}

export interface FeatureGridBlock {
  acf_fc_layout: 'feature_grid';
  heading?: string;
  intro?: string;
  columns?: '2' | '3' | '4';
  features?: Maybe<{ icon?: string; title: string; text?: string }[]>;
}

export interface CtaBlock {
  acf_fc_layout: 'cta';
  heading: string;
  text?: string;
  button?: Maybe<WPLink>;
}

export interface FaqBlock {
  acf_fc_layout: 'faq';
  heading?: string;
  items?: Maybe<{ question: string; answer: string }[]>;
}

export type Block = HeroBlock | RichTextBlock | MediaTextBlock | FeatureGridBlock | CtaBlock | FaqBlock;

export interface WPPage {
  id: number;
  slug: string;
  link: string;
  title: { rendered: string };
  /** Page template chosen in Page Attributes → Template ('' = default). */
  template: string;
  acf?: { blocks?: Maybe<Block[]> };
}

/** An item from the menu assigned to "Main menu" in Appearance → Menus. */
export interface MenuItem {
  id: number;
  title: string;
  url: string;
  target: string;
  children: MenuItem[];
}

export interface SiteInfo {
  name: string;
  description: string;
  frontPage: number | null;
  menu: MenuItem[];
}

/* ---------------------------------------------------------------------------
 * Fetching
 * ------------------------------------------------------------------------ */

async function wpFetch<T>(path: string, params: Record<string, string | number> = {}): Promise<T> {
  const url = new URL(API + path);
  for (const [key, value] of Object.entries(params)) url.searchParams.set(key, String(value));

  const res = await fetch(url, { headers: { Accept: 'application/json' } });
  if (!res.ok) throw new Error(`WordPress API responded ${res.status} for ${url}`);
  return res.json() as Promise<T>;
}

const PAGE_FIELDS = {
  _fields: 'id,slug,link,title,template,acf',
  // Return formatted ACF values (image/link arrays) instead of raw IDs.
  acf_format: 'standard',
};

export const getSite = () => wpFetch<SiteInfo>('/headless/v1/site');

export const getPageById = (id: number) => wpFetch<WPPage>(`/wp/v2/pages/${id}`, PAGE_FIELDS);

/**
 * Resolves a URL path (e.g. "about/team") to a WordPress page.
 * Matches on the last segment's slug, then verifies the full path so that
 * nested pages with the same slug don't collide.
 * If exactly one page has the slug but lives elsewhere, a redirect to its canonical path is returned.
 */
export async function resolvePage(path: string): Promise<{ page?: WPPage; redirect?: string }> {
  const normalized = trimSlashes(path);
  const slug = normalized.split('/').pop();
  if (!slug) return {};

  const pages = await wpFetch<WPPage[]>('/wp/v2/pages', { ...PAGE_FIELDS, slug });

  const page = pages.find((p) => pathOf(p.link) === normalized);
  if (page) return { page };
  if (pages.length === 1) return { redirect: `/${pathOf(pages[0].link)}` };
  return {};
}

/* ---------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------ */

export const getBlocks = (page: WPPage | null | undefined): Block[] =>
  Array.isArray(page?.acf?.blocks) ? page.acf.blocks : [];

const trimSlashes = (s: string) => s.replace(/^\/+|\/+$/g, '');

/** "http://localhost:4321/about/team/" -> "about/team" */
export const pathOf = (link: string) => trimSlashes(decodeURIComponent(new URL(link).pathname));

/**
 * Turns links pointing at WordPress or this frontend into relative paths; leaves external links alone.
 * @param siteOrigin origin of the current request (`Astro.url.origin`), e.g. https://example.netlify.app
 */
export function toHref(url: string, siteOrigin: string): string {
  try {
    const parsed = new URL(url);
    const wpOrigin = new URL(WP_URL).origin;
    const isWordPress = parsed.origin === wpOrigin && !parsed.pathname.startsWith('/wp-');
    const isFrontend = parsed.origin === siteOrigin;
    return isWordPress || isFrontend ? parsed.pathname + parsed.search + parsed.hash : url;
  } catch {
    return url; // already relative, mailto:, etc.
  }
}

const NAMED_ENTITIES: Record<string, string> = {
  amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ',
  hellip: '…', ndash: '–', mdash: '—', lsquo: '‘', rsquo: '’', ldquo: '“', rdquo: '”',
};

/** WordPress returns `title.rendered` with HTML entities (e.g. &#8217;). */
export function decodeEntities(input = ''): string {
  return input.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (match, entity: string) => {
    if (entity[0] === '#') {
      const code = entity[1].toLowerCase() === 'x' ? parseInt(entity.slice(2), 16) : parseInt(entity.slice(1), 10);
      return Number.isNaN(code) ? match : String.fromCodePoint(code);
    }
    return NAMED_ENTITIES[entity.toLowerCase()] ?? match;
  });
}

/** Picks a reasonably sized rendition of an ACF image. */
export function imageSrc(image: WPImage, size = 'large'): { src: string; width: number; height: number } {
  const src = image.sizes?.[size];
  if (typeof src === 'string') {
    return {
      src,
      width: Number(image.sizes?.[`${size}-width`]) || image.width,
      height: Number(image.sizes?.[`${size}-height`]) || image.height,
    };
  }
  return { src: image.url, width: image.width, height: image.height };
}
