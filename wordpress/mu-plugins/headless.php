<?php
/**
 * Plugin Name: Headless (Astro) setup
 * Description: Headless setup for the Astro frontend: ACF Local JSON, REST endpoint, menus, page templates,
 *              cache purging and permalinks pointing at Astro. ACF field groups live in wordpress/acf-json.
 */

defined('ABSPATH') || exit;

if (!defined('HEADLESS_FRONTEND_URL')) {
    define('HEADLESS_FRONTEND_URL', 'http://localhost:4321');
}

/* -------------------------------------------------------------------------
 * Pages are composed from ACF blocks only – hide the classic/Gutenberg editor.
 * ---------------------------------------------------------------------- */
add_action('init', function () {
    remove_post_type_support('page', 'editor');
});

/* -------------------------------------------------------------------------
 * Permalinks point to Astro. This makes "View page" in wp-admin, ACF link
 * fields and the REST `link` property all use frontend URLs.
 * ---------------------------------------------------------------------- */
function headless_frontend_link(string $url): string
{
    return str_replace(untrailingslashit(home_url()), untrailingslashit(HEADLESS_FRONTEND_URL), $url);
}
add_filter('page_link', 'headless_frontend_link');

/* -------------------------------------------------------------------------
 * WordPress has no public frontend: every theme-rendered URL (pages, posts,
 * archives, feeds, 404s) redirects to wp-admin. `template_redirect` only runs
 * for frontend requests, so wp-admin, wp-login.php, the REST API and cron
 * are unaffected. Logged-out visitors land on the login screen.
 * ---------------------------------------------------------------------- */
add_action('template_redirect', function () {
    wp_safe_redirect(admin_url(), 302);
    exit;
}, 0);

/* -------------------------------------------------------------------------
 * Cache purging: Astro caches rendered pages in memory. When content changes
 * (pages, ACF blocks, menus, site settings), POST to Astro's /api/revalidate
 * once at the end of the request. Configured with HEADLESS_REVALIDATE_URL and
 * HEADLESS_REVALIDATE_SECRET (see docker-compose.yml); a no-op if either is empty.
 * ---------------------------------------------------------------------- */
function headless_queue_revalidation(): void
{
    static $queued = false;

    $url    = defined('HEADLESS_REVALIDATE_URL') ? HEADLESS_REVALIDATE_URL : '';
    $secret = defined('HEADLESS_REVALIDATE_SECRET') ? HEADLESS_REVALIDATE_SECRET : '';
    if ($queued || !$url || !$secret) {
        return;
    }
    $queued = true;

    // Once per request, after all changes (post, ACF fields, menu items) are saved.
    add_action('shutdown', function () use ($url, $secret) {
        $response = wp_remote_post($url, [
            'timeout' => 3,
            'headers' => ['X-Revalidate-Secret' => $secret],
        ]);
        $code = wp_remote_retrieve_response_code($response);
        if (is_wp_error($response) || $code !== 200) {
            error_log('[headless] Cache purge failed: ' . (is_wp_error($response) ? $response->get_error_message() : "HTTP $code"));
        }
    });
}

// Pages, menu items and anything else saved, trashed or deleted.
add_action('save_post', function (int $post_id, WP_Post $post) {
    if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) || $post->post_status === 'auto-draft') {
        return;
    }
    headless_queue_revalidation();
}, 10, 2);
add_action('deleted_post', 'headless_queue_revalidation');

// Menus and menu locations.
add_action('wp_update_nav_menu', 'headless_queue_revalidation');
add_action('wp_delete_nav_menu', 'headless_queue_revalidation');

// Site name, tagline, homepage and theme mods (includes menu locations).
add_action('updated_option', function (string $option) {
    if (in_array($option, ['blogname', 'blogdescription', 'show_on_front', 'page_on_front'], true)
        || str_starts_with($option, 'theme_mods_')) {
        headless_queue_revalidation();
    }
});

/* -------------------------------------------------------------------------
 * Page templates: listed in Page Attributes → Template. They have no PHP
 * template file – the value is exposed as `template` in the REST API and
 * Astro picks a matching component (frontend/src/templates/).
 * ---------------------------------------------------------------------- */
function headless_page_templates(): array
{
    return [
        'team' => 'Team',
    ];
}

// Replace (not extend) the theme's templates: only templates Astro implements are offered.
add_filter('theme_page_templates', fn () => headless_page_templates());

/* -------------------------------------------------------------------------
 * Menus: registering a location enables Appearance → Menus (also with block
 * themes). Astro renders whatever menu is assigned to "Main menu".
 * ---------------------------------------------------------------------- */
add_action('after_setup_theme', function () {
    register_nav_menus(['primary' => 'Main menu']);
});

/**
 * Menu assigned to a location as a nested tree:
 * [{ id, title, url, target, children: [...] }]. Null if no menu is assigned.
 */
function headless_menu(string $location): ?array
{
    $locations = get_nav_menu_locations();
    if (empty($locations[$location])) {
        return null;
    }

    $items = wp_get_nav_menu_items($locations[$location]) ?: [];
    $items = array_filter($items, fn ($item) => empty($item->_invalid)); // e.g. links to deleted pages

    $nodes = [];
    foreach ($items as $item) {
        $nodes[$item->ID] = [
            'id'       => $item->ID,
            'title'    => html_entity_decode($item->title, ENT_QUOTES, 'UTF-8'),
            'url'      => $item->url,
            'target'   => $item->target,
            'parent'   => (int) $item->menu_item_parent,
            'children' => [],
        ];
    }

    // Attach children to parents (items are ordered by menu_order, so build bottom-up via references).
    $tree = [];
    foreach ($nodes as $id => &$node) {
        if ($node['parent'] && isset($nodes[$node['parent']])) {
            $nodes[$node['parent']]['children'][] = &$node;
        } else {
            $tree[] = &$node;
        }
    }
    unset($node);

    $strip = function (array $node) use (&$strip): array {
        unset($node['parent']);
        $node['children'] = array_map($strip, $node['children']);
        return $node;
    };

    return array_map($strip, $tree);
}

/* -------------------------------------------------------------------------
 * Admin bar: the site name / house icon and its "Visit Site" item open the
 * Astro start page instead of the (redirected) WordPress frontend.
 * ---------------------------------------------------------------------- */
add_action('admin_bar_menu', function (WP_Admin_Bar $admin_bar) {
    foreach (['site-name', 'view-site'] as $id) {
        if ($node = $admin_bar->get_node($id)) {
            $node->href = trailingslashit(HEADLESS_FRONTEND_URL);
            $admin_bar->add_node((array) $node);
        }
    }
}, 100);

/* -------------------------------------------------------------------------
 * Uploaded images are saved as AVIF: every generated size, and the full-size
 * image too (WordPress keeps the uploaded original as `original_image`).
 * Applies to new uploads only; regenerate existing ones with
 * `wp media regenerate`. GIFs are left alone so animations survive.
 * Skipped if the server's image editor (GD/Imagick) can't write AVIF.
 * ---------------------------------------------------------------------- */
add_filter('image_editor_output_format', function (array $formats): array {
    if (!wp_image_editor_supports(['mime_type' => 'image/avif'])) {
        return $formats;
    }
    foreach (['image/jpeg', 'image/png', 'image/webp', 'image/heic'] as $mime) {
        $formats[$mime] = 'image/avif';
    }
    return $formats;
});

/* -------------------------------------------------------------------------
 * ACF Local JSON: field groups live in wordpress/acf-json (mounted at
 * wp-content/acf-json) and are version controlled. Editing a field group in
 * wp-admin writes the JSON file; a newer JSON file (e.g. after git pull) shows
 * up as "Sync available" in Custom Fields → Field Groups, or run
 * wordpress/scripts/acf-sync.php.
 * ---------------------------------------------------------------------- */
add_filter('acf/settings/save_json', fn () => WP_CONTENT_DIR . '/acf-json');
add_filter('acf/settings/load_json', fn () => [WP_CONTENT_DIR . '/acf-json']);

/* -------------------------------------------------------------------------
 * GET /wp-json/headless/v1/site – everything the Astro layout needs in one call.
 * ---------------------------------------------------------------------- */
add_action('rest_api_init', function () {
    register_rest_route('headless/v1', '/site', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function () {
            $front_page = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;

            // Fallback when no menu is assigned to "Main menu": top-level published pages.
            $menu = headless_menu('primary') ?? array_map(fn (WP_Post $page) => [
                'id'       => $page->ID,
                'title'    => html_entity_decode(get_the_title($page), ENT_QUOTES, 'UTF-8'),
                'url'      => get_permalink($page),
                'target'   => '',
                'children' => [],
            ], get_pages([
                'parent'      => 0,
                'post_status' => 'publish',
                'sort_column' => 'menu_order,post_title',
            ]));

            return [
                'name'        => html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
                'description' => html_entity_decode(get_bloginfo('description'), ENT_QUOTES, 'UTF-8'),
                'frontPage'   => $front_page ?: null,
                'menu'        => $menu,
            ];
        },
    ]);
});
