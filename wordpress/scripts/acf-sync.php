<?php
/**
 * Imports ACF Local JSON (wordpress/acf-json) into the database – the same as clicking
 * "Sync" under Custom Fields → Field Groups. Imports items that are missing from the
 * database or whose JSON file is newer. Run after `git pull`:
 *
 *   docker compose run --rm wpcli wp eval-file /scripts/acf-sync.php
 */

if (!function_exists('acf_get_local_json_files')) {
    WP_CLI::error('ACF Pro is not active.');
}

// Don't rewrite the JSON files while importing them (ACF's own sync does the same).
acf_update_setting('json', false);

$post_types = ['acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page'];
$synced     = 0;

foreach ($post_types as $post_type) {
    $files = acf_get_local_json_files($post_type);
    if (!$files) {
        continue;
    }

    foreach (acf_get_internal_post_type_posts($post_type) as $post) {
        $key = $post['key'] ?? '';
        if (($post['local'] ?? '') !== 'json' || !empty($post['private']) || !isset($files[$key])) {
            continue;
        }

        $in_db  = !empty($post['ID']);
        $newer  = $in_db && !empty($post['modified']) && $post['modified'] > get_post_modified_time('U', true, $post['ID']);
        if ($in_db && !$newer) {
            continue;
        }

        $local       = json_decode(file_get_contents($files[$key]), true);
        $local['ID'] = $post['ID'];
        acf_skip_internal_post_sanitization('acf_import_internal_post_type', $local, $post_type);

        WP_CLI::log(sprintf('%s %s "%s"', $in_db ? 'Updated' : 'Imported', $post_type, $post['title'] ?? $key));
        $synced++;
    }
}

WP_CLI::success($synced ? "Synced $synced item(s) from acf-json." : 'ACF JSON and database are already in sync.');
