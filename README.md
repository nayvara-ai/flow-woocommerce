# Nayvara Flow for WooCommerce

A WooCommerce plugin that shows, on each order's page in the shop's admin, which carrier and pickup
point [Flow](https://flow.nayvara.ai) recommends for the parcel. It is for the people who pack
orders in shops where the customer does not choose the carrier in the checkout.

What people who install it need to know is in [readme.txt](readme.txt): what it shows, how to
install and connect it, and what it sends to Flow. This file is for working on the plugin.

## How it works

- **Connecting** (`includes/class-connect.php`). The shop's admin presses Connect and is sent to
  Flow with the shop's address, a state and a challenge. They approve the shop there and come back
  to the plugin's page with a one-time code, which the plugin exchanges for its key together with
  the secret behind the challenge. The key can ask for recommendations for one merchant and nothing
  else.
- **The widget** (`includes/class-order-widget.php`, `assets/`). A box on the order's page that
  asks the shop for the answer once the page is up, so a slow answer never holds up the order. The
  shop asks Flow (`includes/class-client.php`) and renders the answer
  (`includes/class-recommendation-view.php`).
- **What is sent** (`includes/class-parcel.php`): the postal code and country, the parcel's weight
  and the order's number. No names, addresses or contact details.
- **Settings** (`includes/class-admin-page.php`, WooCommerce → Flow): the connection, what the
  widget shows, and on which orders.
- **When Flow is slow, down or strange** (`includes/class-client.php`). The shop must never suffer
  for it. The order page doesn't wait for Flow at all. Every call gives up within seconds (5 for a
  recommendation, 3 for the settings page, 8 for Connect and Disconnect) and takes at most 64 KB.
  No more than two requests wait for a recommendation at once (`includes/class-gate.php`, a row
  per slot in the options table); one more is told to come back, and the box asks again by itself.
  After a call that got no answer, a 3xx, 5xx or 429, or an answer that is not a JSON object, the
  calls the plugin makes on its own are skipped for a minute and answer "could not be reached" at
  once. So a Flow that hangs holds up two requests a minute at most, however many orders are
  opened. Only an answer that names a carrier and a pickup point is shown or kept. Whatever is
  thrown while the box is set up or filled ends in WooCommerce's log (source `nayvara-flow`), and
  the order page comes up without the box. The time limits are whole-request limits with
  WordPress's usual cURL transport; where WordPress falls back to plain sockets, a server that
  sends its answer a byte at a time can take longer, and the two slots are what bounds the harm.
- **Updates** (`includes/class-updater.php`). The plugin's header names this repository as its
  `Update URI`, so WordPress asks the plugin, not WordPress.org, whether there is a newer version.
  The plugin answers from `nayvara-flow.json` in the latest release here, and WordPress shows the
  notice and installs the release's zip like any other update. GitHub is asked at most every six
  hours, and only in WordPress's background check, on the Plugins and Updates pages and in WP-CLI:
  never in the middle of another admin page. While GitHub doesn't answer, the last release it
  told of stays. A copy that is a checkout of this
  repository, or sits in another folder than `nayvara-flow`, is never offered an update.

Flow never sends prices and the widget never shows any.

To point the plugin at another Flow than `https://flow.nayvara.ai`, define `NAYVARA_FLOW_URL` in
`wp-config.php`.

## Working on it

You need podman or docker. PHP and Composer are only needed for the checks, and can be run in a
container too.

```sh
dev/shop.sh up      # a WooCommerce shop with the plugin, at http://localhost:8090 (admin / admin)
dev/shop.sh reset   # the same, from scratch
dev/shop.sh down
```

The shop expects a Flow on this machine, with its portal at `http://localhost:3002` and its API on
port 3000. For anything else, put `FLOW_URL` (where the browser finds Flow) and `FLOW_API_URL`
(where the shop's container does) in `dev/.env`, so that every command gets them.
`WOO_HPOS=no dev/shop.sh reset` gives a shop with orders stored as posts.

```sh
composer install
composer lint       # WordPress coding standards, and nothing newer than PHP 7.4
composer test       # unit tests, without WordPress
```

The unit tests cover what the plugin sends and how it shows an answer, against a small stand-in for
WordPress (`tests/bootstrap.php`). Connecting and the widget on the page are tried by hand in the
shop above.

Written to the rules of the WordPress.org plugin directory, so that it can be listed there later:
everything is escaped on output, every action checks a nonce and a capability, texts are
translatable (text domain `nayvara-flow`), and nothing is loaded from elsewhere.

## Releasing

1. Set the new version in `nayvara-flow.php` (the header and `NAYVARA_FLOW_VERSION`) and as
   `Stable tag` in `readme.txt`, and add a changelog entry there. `bin/check-version.sh` says
   whether they agree.
2. Merge to `main`, then tag it: `git tag v1.2.3 && git push origin v1.2.3`.

The tag starts the Release workflow, which runs the checks, builds `nayvara-flow.zip`
(`bin/build.sh`: what is committed, without the development files) and publishes it as a GitHub
release with the changelog entry as its notes. The release also carries `nayvara-flow.json`
(`bin/release-manifest.sh`): the version, what it needs and the notes. Installed plugins read it
from the latest release when WordPress looks for updates, normally twice a day, and an admin then
installs it (or WordPress does, where automatic updates are on for the plugin). A release that
needs a newer WordPress than a shop has is not offered there.

This reaches shops where the plugin is active and is 0.1.1 or later. 0.1.0 had no updater: a shop
on it installs a newer zip by hand once (Plugins → Add New Plugin → Upload Plugin, and replace
the current version).

Should the plugin be listed on WordPress.org, the `Update URI` header and `class-updater.php` come
out of that build: the directory updates its plugins itself and does not allow another updater.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
