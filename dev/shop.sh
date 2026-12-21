#!/usr/bin/env bash
# A local WooCommerce shop with this plugin in it. See dev/README.md.
set -euo pipefail
cd "$(dirname "$0")"

# podman or docker, whichever is there.
engine="${CONTAINER_ENGINE:-$(command -v podman >/dev/null 2>&1 && echo podman || echo docker)}"
compose() { "$engine" compose -p nayvara-flow-dev -f compose.yaml "$@"; }
wpcli() { compose run --rm wpcli "$@"; }
port="${SHOP_PORT:-8090}"

up() {
  compose up -d --wait db wordpress
  wpcli sh /scripts/setup.sh
  echo "Shop:   http://localhost:$port/wp-admin  (admin / admin, or packer / packer)"
  echo "Orders: http://localhost:$port/wp-admin/admin.php?page=wc-orders"
  echo "Flow:   http://localhost:$port/wp-admin/admin.php?page=nayvara-flow"
}

case "${1:-help}" in
  up) up ;;
  down) compose down ;;
  reset)
    compose down -v
    up
    ;;
  wp)
    shift
    wpcli wp "$@"
    ;;
  logs) compose logs -f wordpress ;;
  *)
    echo "usage: $0 up | down | reset | wp <args> | logs" >&2
    exit 1
    ;;
esac
