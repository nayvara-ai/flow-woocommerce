#!/bin/sh
# Runs inside the wpcli container. Does nothing once the shop is set up.
set -eu
cd /var/www/html

# The wordpress container copies WordPress into the shared volume on first start.
i=0
until [ -f wp-config.php ]; do
  i=$((i + 1))
  [ "$i" -gt 60 ] && { echo "wp-config.php never appeared; is the wordpress container running?" >&2; exit 1; }
  sleep 1
done

if [ "$(wp option get nayvara_flow_dev_setup_done 2>/dev/null || true)" = "yes" ]; then
  echo "Shop already set up."
  exit 0
fi

wp core is-installed 2>/dev/null || wp core install \
  --url="$SHOP_URL" --title="Test Shop AB" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email

wp option update permalink_structure '/%postname%/'

if ! wp plugin is-installed woocommerce; then
  if [ -n "${WOO_VERSION:-}" ]; then
    wp plugin install woocommerce --version="$WOO_VERSION"
  else
    wp plugin install woocommerce
  fi
fi
wp plugin activate woocommerce
# A newly activated WooCommerce sends the next visit to its setup wizard, and for WP-CLI that
# means ending the next command without a word.
wp transient delete _wc_activation_redirect >/dev/null 2>&1 || true
wp plugin activate nayvara-flow
wp plugin is-active nayvara-flow || { echo "The plugin did not activate." >&2; exit 1; }

wp eval-file /scripts/setup-shop.php

# Somebody who packs orders: sees and edits orders, but can't change the shop's settings, so
# can't connect the plugin or change what it shows.
wp role exists packer >/dev/null 2>&1 || wp role create packer Packer --clone=shop_manager
wp cap remove packer manage_woocommerce >/dev/null
wp user get packer >/dev/null 2>&1 || wp user create packer packer@example.com --user_pass=packer --role=packer

wp option update nayvara_flow_dev_setup_done yes
echo "Shop ready at $SHOP_URL"
