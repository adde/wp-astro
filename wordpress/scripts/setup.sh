#!/bin/sh
# Installs WordPress, activates ACF Pro and seeds demo pages.
# Run with: docker compose run --rm wpcli sh /scripts/setup.sh
set -e

if ! wp core is-installed 2>/dev/null; then
  wp core install \
    --url="http://localhost:8080" \
    --title="Headless Demo" \
    --admin_user=admin \
    --admin_password=admin \
    --admin_email=admin@example.com \
    --skip-email
fi

wp option update blogdescription "WordPress + ACF Pro + Astro + Tailwind"
wp rewrite structure '/%postname%/' --hard

if [ ! -d wp-content/plugins/advanced-custom-fields-pro ]; then
  echo "ERROR: ACF Pro not found. Unzip it to wordpress/plugins/advanced-custom-fields-pro and re-run." >&2
  exit 1
fi

wp plugin activate advanced-custom-fields-pro
# Import ACF field groups from wordpress/acf-json so they can be edited in wp-admin.
wp eval-file /scripts/acf-sync.php
wp eval-file /scripts/seed.php
