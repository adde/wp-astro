<?php
/**
 * Seeds demo pages built from ACF flexible content blocks.
 * Idempotent: re-running updates the existing pages instead of duplicating them.
 * Run via: wp eval-file /scripts/seed.php
 */

if (!function_exists('update_field')) {
    WP_CLI::error('ACF Pro is not active.');
}

function seed_page(string $title, string $slug, int $parent = 0, int $order = 0): int
{
    $path     = $parent ? get_page_uri($parent) . '/' . $slug : $slug;
    $existing = get_page_by_path($path, OBJECT, 'page');

    $id = wp_insert_post([
        'ID'          => $existing ? $existing->ID : 0,
        'post_type'   => 'page',
        'post_status' => 'publish',
        'post_title'  => $title,
        'post_name'   => $slug,
        'post_parent' => $parent,
        'menu_order'  => $order,
    ], true);

    if (is_wp_error($id)) {
        WP_CLI::error($id->get_error_message());
    }

    WP_CLI::log(($existing ? 'Updated' : 'Created') . " page: /{$path}");
    return $id;
}

function seed_link(int $page_id, string $title): array
{
    return ['title' => $title, 'url' => get_permalink($page_id), 'target' => ''];
}

/**
 * Imports an image from scripts/images into the media library and returns its ID.
 * Imported once: re-runs reuse the attachment (tagged with the _seed_image meta key).
 */
function seed_image(string $file, string $title, string $alt): int
{
    $existing = get_posts([
        'post_type'   => 'attachment',
        'post_status' => 'inherit',
        'meta_key'    => '_seed_image',
        'meta_value'  => $file,
        'fields'      => 'ids',
        'numberposts' => 1,
    ]);

    if ($existing) {
        $id = $existing[0];
    } else {
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        // media_handle_sideload() moves the file into uploads, so give it a copy.
        $tmp = wp_tempnam($file);
        copy(__DIR__ . '/images/' . $file, $tmp);
        $id = media_handle_sideload(['name' => $file, 'tmp_name' => $tmp], 0, $title);
        if (is_wp_error($id)) {
            @unlink($tmp);
            WP_CLI::error("Could not import {$file}: " . $id->get_error_message());
        }
        update_post_meta($id, '_seed_image', $file);
        WP_CLI::log("Imported image: {$file}");
    }

    update_post_meta($id, '_wp_attachment_image_alt', $alt);
    return $id;
}

// Remove the default WordPress sample page so it doesn't show up in the menu.
if ($sample = get_page_by_path('sample-page', OBJECT, 'page')) {
    wp_delete_post($sample->ID, true);
    WP_CLI::log('Deleted default page: /sample-page');
}

// Create pages first so links between them can be resolved.
$home  = seed_page('Home', 'home', 0, 0);
$stack = seed_page('Tech stack', 'tech-stack', 0, 1);
$about = seed_page('About', 'about', 0, 2);
$team  = seed_page('Team', 'team', $about, 0);

// The Team page uses the "Team" page template (see headless_page_templates()).
update_post_meta($team, '_wp_page_template', 'team');

$routing_image = seed_image(
    'dynamic-routing.png',
    'Dynamic routing',
    'The Team page, nested under About in wp-admin, open in the browser at localhost:4321/about/team.'
);

update_option('show_on_front', 'page');
update_option('page_on_front', $home);

update_field('field_blocks', [
    [
        'acf_fc_layout' => 'hero',
        'eyebrow'       => 'Headless WordPress demo',
        'heading'       => 'Content in WordPress. Speed from Astro.',
        'text'          => 'Editors build pages from flexible ACF blocks. Astro fetches them over the REST API and renders lightweight, Tailwind-styled HTML.',
        'primary_cta'   => seed_link($stack, 'Explore the stack'),
        'secondary_cta' => seed_link($about, 'About this demo'),
        'background'    => 'gradient',
    ],
    [
        'acf_fc_layout' => 'feature_grid',
        'heading'       => 'Why go headless?',
        'intro'         => 'Keep the editing experience your content team knows and give developers a modern frontend toolchain.',
        'columns'       => '3',
        'features'      => [
            ['icon' => '⚡', 'title' => 'Fast by default', 'text' => 'Astro ships zero JavaScript unless a component needs it.'],
            ['icon' => '🧱', 'title' => 'Block based', 'text' => 'ACF Pro flexible content gives editors reusable, structured blocks.'],
            ['icon' => '🔌', 'title' => 'API driven', 'text' => 'Any page created in WordPress is instantly available at its slug.'],
        ],
    ],
    [
        'acf_fc_layout'  => 'media_text',
        'image'          => $routing_image,
        'image_position' => 'right',
        'eyebrow'        => 'Dynamic routing',
        'heading'        => 'Create a page, get a route',
        'content'        => '<p>Create a page called <strong>Example</strong> in WordPress and it is live at <code>/example</code>. Child pages work too: <code>/about/team</code>.</p>',
        'cta'            => seed_link($team, 'See a nested page'),
    ],
    [
        'acf_fc_layout' => 'cta',
        'heading'       => 'Try it yourself',
        'text'          => 'Log in to wp-admin, add a block to this page and refresh.',
        'button'        => ['title' => 'Open wp-admin', 'url' => admin_url('post.php?post=' . $home . '&action=edit'), 'target' => '_blank'],
    ],
], $home);

update_field('field_blocks', [
    [
        'acf_fc_layout' => 'hero',
        'eyebrow'       => 'Under the hood',
        'heading'       => 'The tech stack',
        'text'          => 'Four well-known tools, each doing what it is best at.',
        'background'    => 'dark',
    ],
    [
        'acf_fc_layout' => 'feature_grid',
        'columns'       => '4',
        'features'      => [
            ['icon' => '📝', 'title' => 'WordPress', 'text' => 'Content management, users, media library and revisions.'],
            ['icon' => '🧩', 'title' => 'ACF Pro', 'text' => 'Flexible content field defines the page blocks, registered in code.'],
            ['icon' => '🚀', 'title' => 'Astro', 'text' => 'Server-renders pages on request from the WordPress REST API.'],
            ['icon' => '🎨', 'title' => 'Tailwind CSS', 'text' => 'Utility-first styling for every block component.'],
        ],
    ],
    [
        'acf_fc_layout' => 'rich_text',
        'width'         => 'narrow',
        'content'       => '<h2>How a request flows</h2><ol><li>A visitor requests <code>/tech-stack</code>.</li><li>Astro calls <code>/wp-json/wp/v2/pages?slug=tech-stack&amp;acf_format=standard</code>.</li><li>Each item in <code>acf.blocks</code> is mapped to an Astro component by its <code>acf_fc_layout</code> name.</li><li>The page is returned as plain HTML and CSS.</li></ol>',
    ],
    [
        'acf_fc_layout' => 'faq',
        'heading'       => 'Questions',
        'items'         => [
            ['question' => 'Do I need to rebuild when content changes?', 'answer' => 'No. Astro runs in server mode, so every request fetches fresh content.'],
            ['question' => 'Where are the ACF fields defined?', 'answer' => 'In wordpress/mu-plugins/headless.php using acf_add_local_field_group(), so they live in Git.'],
            ['question' => 'How do I add a new block?', 'answer' => 'Add a layout in the mu-plugin, create a matching Astro component and register it in BlockRenderer.astro.'],
        ],
    ],
], $stack);

update_field('field_blocks', [
    [
        'acf_fc_layout' => 'hero',
        'heading'       => 'About this demo',
        'text'          => 'A minimal but realistic starting point for headless WordPress projects.',
        'background'    => 'light',
    ],
    [
        'acf_fc_layout' => 'rich_text',
        'width'         => 'narrow',
        'content'       => '<p>This site is a showcase. Every page you see is a WordPress page whose content is a list of ACF flexible content blocks.</p><p>Pages can be nested; this page has a child page called <a href="' . esc_url(get_permalink($team)) . '">Team</a>.</p>',
    ],
], $about);

update_field('field_blocks', [
    [
        'acf_fc_layout' => 'hero',
        'eyebrow'       => 'Nested page',
        'heading'       => 'The team',
        'text'          => 'This page lives at /about/team because its parent is About.',
        'background'    => 'gradient',
    ],
    [
        'acf_fc_layout' => 'cta',
        'heading'       => 'Back to the start',
        'button'        => seed_link($home, 'Go home'),
    ],
], $team);

// Main menu – only created if missing, so edits made in wp-admin are never overwritten.
if (!wp_get_nav_menu_object('Main menu')) {
    $menu_id = wp_create_nav_menu('Main menu');
    $add     = fn (int $page_id, int $parent = 0) => wp_update_nav_menu_item($menu_id, 0, [
        'menu-item-object-id' => $page_id,
        'menu-item-object'    => 'page',
        'menu-item-type'      => 'post_type',
        'menu-item-status'    => 'publish',
        'menu-item-parent-id' => $parent,
    ]);

    $add($home);
    $add($stack);
    $about_item = $add($about);
    $add($team, $about_item);
    WP_CLI::log('Created menu: Main menu');
}

$menu = wp_get_nav_menu_object('Main menu');
if ($menu && empty(get_nav_menu_locations()['primary'])) {
    set_theme_mod('nav_menu_locations', array_merge(get_nav_menu_locations(), ['primary' => $menu->term_id]));
    WP_CLI::log('Assigned "Main menu" to the primary location');
}

WP_CLI::success('Demo content seeded.');
