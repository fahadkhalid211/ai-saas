=== Crescelo – AI Chatbot, Website Scraper & Customer Support Assistant ===
Contributors: crescelo, fahadkhalid
Tags: ai chatbot, chatbot, customer support, woocommerce, knowledge base
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add the Crescelo AI chatbot to your site and train it on your pages, posts, products, custom post types and documents.

== Description ==

Crescelo adds an AI chat assistant to your WordPress or WooCommerce site and trains it on your own content, so it can answer visitor questions, recommend products and help with orders around the clock.

A setup wizard scans your site, shows every content type it found, and lets you pick what the chatbot should learn from. Content is sent to your Crescelo assistant in small batches, and kept up to date automatically when you publish, edit or delete.

**This plugin is a connector for the Crescelo service.** It needs a Crescelo account (https://crescelo.com). See "External services" below for exactly what is sent and when.

= Features =

* **Detects all your content types**: pages, posts, WooCommerce products, and custom post types from your theme or from plugins such as ACF, CPT UI, JetEngine, Pods, The Events Calendar or LearnDash. Custom types that are not public (for example FAQ or testimonial types) are listed too, marked "Not public", and are never selected unless you tick them.
* **Taxonomies included**: categories, tags, product categories and tags, brands, and any custom taxonomy, including taxonomies shared by several post types. Choose which taxonomies to include; new ones are included automatically.
* **One-click scraper**: syncs selected content in batches with a progress bar and log, and retries temporary errors.
* **Real-time sync**: publishing, updating, unpublishing, password-protecting or deleting an item updates the knowledge base. Scheduled posts and imports are synced too.
* **WooCommerce aware**: prices, sale prices, stock, SKUs, attributes and variations are included for products.
* **Live stock and order checks**: the assistant can check live stock, look up an order (order number plus billing email), and, if you allow it, cancel an unfulfilled order on the customer's request. Cancelled orders are marked in your order list.
* **Two extraction modes**: clean database content, or the rendered page (for Elementor, Divi and other page builders).
* **Private content stays private**: drafts, private posts, password-protected posts, orders, coupons, form entries and other internal records are never sent.

== External services ==

This plugin connects to the Crescelo service, operated by Crescelo (https://crescelo.com), which hosts the AI assistant, stores the knowledge base built from your content, and serves the chat widget. Without it the plugin does nothing.

* Terms of Service: https://crescelo.com/terms
* Privacy Policy: https://crescelo.com/privacy

**What is sent, and when**

* **When you connect** (one-click connect or connector key): your site URL and site name, and, for the setup wizard's registration step, the site administrator email address and the website type, goal and features you chose. One-click connect opens a page on crescelo.com in your browser, where you sign in.
* **When you run the scraper, and when real-time sync is on and you publish, update, unpublish or delete content** of a type you selected: for each item, its ID, title, URL, content, excerpt, author display name, publish and modified dates, featured image URL, the terms of the taxonomies you selected, and (if "Include Custom Fields & Meta" is on) its public custom field values. For products: also SKU, prices, stock status and quantity, attributes, and descriptions. For Media Library documents: title and file URL. Only published content that is not password protected is sent.
* **When a visitor uses the chat widget**: the widget script is loaded from crescelo.com on your site's pages, and the visitor's messages are sent to Crescelo to generate answers.
* **When the assistant checks stock or an order**: Crescelo calls your site's REST API (`/wp-json/crescelo/v1/stock-check`, `/order-lookup`, `/order-cancel`), authenticated with your site secret. Order lookups return the order status, items, totals and tracking details only when the order number and billing email both match.

Your connection key is stored in your WordPress database and sent only to the Crescelo server you connected to. No analytics or tracking data is collected by the plugin.

== Installation ==

1. Install the plugin from the Plugins screen, or upload the `crescelo` folder to `/wp-content/plugins/`.
2. Activate it.
3. Open **Crescelo AI** in the admin menu and follow the setup wizard:
   1. Choose your website type and goal, and connect with **Log In & Connect** (or paste a connector key from your Crescelo dashboard).
   2. The scanner lists your content types, taxonomies, products and documents.
   3. Pick the content types to include.
   4. Watch the content sync.
   5. Preview the chatbot and turn on the widget.

== Frequently Asked Questions ==

= Do I need a Crescelo account? =

Yes. The chatbot, the knowledge base and the AI run on the Crescelo service. The plugin connects your site to it.

= A custom post type or taxonomy is missing. Why? =

The plugin lists every public post type, and every non-public post type that has an admin screen, except WordPress internals (revisions, menus, templates, reusable blocks) and types that hold orders, coupons, form entries or payments. Taxonomies attached to any listed type are shown. If a type is still missing, check that it is registered on the `init` hook. Developers can adjust the lists with the `crescelo_detected_post_types`, `crescelo_excluded_post_types` and `crescelo_excluded_taxonomy_types` filters.

= Will scraping slow down my site? =

No. Content is sent in small batches (10 to 50 items, configurable) and processed on the Crescelo servers. Real-time sync requests are sent in the background and do not delay saving.

= What happens if Crescelo is unreachable? =

Your site keeps working. The scraper shows the error and retries temporary failures; real-time sync skips that update, and the item is refreshed on its next save or the next scrape.

= Can I connect with just an Assistant ID? =

Yes, for showing the chat widget only. Syncing content and the stock and order features need a connector key or one-click connect.

= What is removed when I delete the plugin? =

All plugin settings, the connection key and temporary data. Order notes and the "cancelled by chatbot" flags on WooCommerce orders are kept as part of your order history. Content already synced to Crescelo is managed from your Crescelo dashboard.

== Screenshots ==

1. Setup wizard: website type and goal.
2. Site scan with all detected content types.
3. Choosing content types, with detected taxonomies.
4. Content sync with progress and log.
5. Chat preview.

== Changelog ==

= 2.3.0 =
* Detection: lists every public custom post type and non-public types that have an admin screen (flagged "Not public"); internal, order, coupon, form-entry and payment types stay hidden.
* Detection: taxonomies shared by several post types, WooCommerce brands and custom product taxonomies are now included; new "Taxonomies to include" setting.
* Fix: WooCommerce product real-time sync and order badges never ran, because the plugin started before WooCommerce loaded.
* Fix: saving the Scraper or Widget settings form reset the other form's settings and could send you back to the setup wizard.
* Fix: password-protected posts and products were sent to the knowledge base.
* Fix: scheduled posts, imports and WP-CLI updates were not synced; deleted posts were not always removed.
* Fix: the scraper could stop early or skip items when some items in a batch were skipped.
* Fix: the "Content Extraction Method" and "Batch Size" settings were ignored by the standalone scraper.
* Fix: connecting with an Assistant ID set the public ID as the REST API secret. It now connects the widget only.
* Fix: one-click connect state is now tied to the admin who started it, and site names with special characters no longer break the connect link.
* Fix: PHP warning on the setup wizard page; double-escaped titles in the wizard.
* Clearer errors, and retries, when the Crescelo server is unreachable or returns an error page.
* The connection key is no longer printed into admin page HTML.
* Uninstall now removes all options and temporary data, on every site of a multisite network.
* Coding standards and WordPress.org guideline updates.

= 2.2.1 =
* Setup wizard and dashboard improvements; WooCommerce stock check, order lookup and order cancellation endpoints.

= 2.2.0 =
* Renamed to `crescelo` (slug and text domain); sanitization and escaping updates.

= 2.1.0 =
* Post type selection, one-click scraper, metadata and taxonomy extraction, rendered-HTML extraction mode.

= 2.0.0 =
* Setup wizard, database scanner, WooCommerce product cards, stock check endpoint, real-time sync.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.3.0 =
Fixes WooCommerce product sync, settings being reset when saving, and missing custom post types and taxonomies. Recommended for all users.
