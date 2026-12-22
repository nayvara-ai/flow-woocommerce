=== Nayvara Flow for WooCommerce ===
Contributors: nayvara
Tags: woocommerce, shipping, carriers, pickup points, fulfilment
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.2
WC tested up to: 11.4
Stable tag: 0.1.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shows which carrier and pickup point Flow recommends for each order, to the people who pack your orders.

== Description ==

Flow weighs what each of your carriers charges you against how good its pickup point near the customer is, by preferences you set in Flow. This plugin puts the answer on the order's page in your shop's admin, where the parcel is booked:

* The carrier and pickup point Flow recommends for the order, with the pickup point's address and the carrier's own id for it.
* If you want: the best pickup point of each of your other carriers, and why it came second. Distance, opening hours, Flow's rating of the pickup point, and whether the carrier costs you less or more.
* A field for the parcel's weight, for when it differs from what the products weigh.

It is for shops where the customer does not choose the carrier in the checkout, and whoever packs the order does.

Prices are never shown. An option says whether its carrier costs less or more than the recommended one, never how much. For the amounts, sync your orders with Flow and read the report there.

You need an account with Flow, with your carriers, prices and preferences set up. The plugin connects with one click: press Connect, approve the shop in Flow, done. Nobody copies a key.

The widget works with orders stored in WooCommerce's own tables (HPOS) and as posts.

== External services ==

This plugin relies on Flow, a service by Nayvara, at https://flow.nayvara.ai. Without a connection to Flow it shows nothing.

When you press Connect, your browser goes to Flow with your shop's address. When you approve there, the plugin fetches a key from Flow and keeps it in your shop's database.

When somebody opens an order that is still to be packed, or enters a parcel weight on it, the plugin sends Flow:

* the postal code and country the order ships to,
* the weight of the parcel, in grams (from the products' weights, or as entered),
* the order's number.

It sends no names, street addresses, email addresses, phone numbers, products or amounts. Flow keeps a record of each question and its answer.

When you press Disconnect, or delete the plugin, it tells Flow to stop accepting the key.

The plugin is updated from its releases on GitHub, at https://github.com/nayvara-ai/flow-woocommerce. A few times a day, when WordPress looks for updates, the plugin fetches a small file from there that says which version is the latest. It sends nothing about your shop with that request. When you install an update, WordPress downloads it from GitHub the way it downloads any plugin, which includes your shop's address in the request. GitHub sees your server's IP address both times. GitHub's terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service. GitHub's privacy statement: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement.

== Installation ==

1. Download `nayvara-flow.zip` from the latest release at https://github.com/nayvara-ai/flow-woocommerce/releases.
2. In your shop's admin, go to Plugins → Add New Plugin → Upload Plugin, choose the file and activate the plugin.
3. Go to WooCommerce → Flow and press Connect to Flow. Sign in to Flow and approve the shop. Only an owner of your organization in Flow can.
4. Open an order that is processing. The box "Flow recommends" is in the column on the right.

Your shop has to be on https.

== Frequently Asked Questions ==

= Who sees the widget? =

Everybody who can edit orders in your shop. Connecting, disconnecting and the settings need the permission to manage WooCommerce.

= Which orders have the widget? =

Orders that are pending payment, processing or on hold, unless you choose other statuses under WooCommerce → Flow. Orders with nothing to ship have none.

= Why does it say that no weight is known? =

A product in the order has no weight in your shop. Flow then compares your carriers for their lightest parcel. Enter the parcel's weight in the box to get the answer for that weight, or give your products weights.

= Does it book the parcel? =

No. It shows what Flow recommends. You book the parcel as you do today.

= What happens in my shop when Flow is slow or down? =

Only the box is affected. The order's page never waits for Flow: it comes up first, and the box asks afterwards. Your shop gives Flow five seconds to answer. If it doesn't, the box says that Flow could not be reached, and the plugin leaves Flow alone for a minute, so that the next orders you open cost your shop nothing. However many orders are opened at the same moment, no more than two of your shop's requests ever wait for Flow; the other boxes ask again a moment later. WooCommerce → Status → Logs (source nayvara-flow) says when Flow did not answer.

= How is it updated? =

Like any other plugin: WordPress tells you when there is a newer version, under Plugins and Dashboard → Updates, and installs it when you say so. The new version comes from the plugin's releases on GitHub.

= Does it change anything in my shop? =

No. It reads the order to ask Flow, and stores its own settings and its key. It adds nothing to orders.

== Changelog ==

= 0.1.2 =
* A Flow that is slow or down costs the shop less: the plugin gives up after five seconds and then leaves Flow alone for a minute, instead of waiting again for every order that is opened.
* No more than two of the shop's requests wait for Flow at the same time, however many orders are opened at once.
* The plugin's settings page gives up on a Flow that doesn't answer after three seconds, and doesn't wait at all while Flow is being left alone.
* An answer that is not Flow's (a network's sign-in page, half an answer) is no longer shown or kept.
* An error in the box can no longer keep the order's page from showing. It is written to WooCommerce's log.
* Looking for a new version of the plugin never makes an order's page wait for GitHub.

= 0.1.1 =
* WordPress now tells you when there is a newer version of the plugin, and installs it like any other update.

= 0.1.0 =
* The first version: one-click connect to Flow, and the recommended carrier and pickup point on the order's page.
