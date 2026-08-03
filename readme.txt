=== Odoo Integration for WooCommerce ===
Contributors: smgom
Tags: odoo, woocommerce, erp, integration, sync
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 2.1.4
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Orders, invoices, payments & refunds flow from WooCommerce into Odoo automatically. Set up in minutes — no CSVs, no double data entry.

== Description ==

**Stop copying orders into Odoo by hand.** Every order your customers place is typed, checked, and re-typed — or it just flows into Odoo on its own, seconds after checkout, with the customer, the products, the invoice, and the payment already in place. This plugin makes it the second one.

Odoo Integration for WooCommerce connects your store to your Odoo ERP through the OdooConnector cloud service. Set it up once, and your WooCommerce checkout becomes a direct feed into Odoo's sales, invoicing, and accounting — no CSV exports, no double data entry, no missed orders at month-end.

**Compatible with Odoo 16, 17, 18, and 19+** · classic and block (Gutenberg) checkout · WooCommerce HPOS · works with your existing Odoo products via SKU matching.

= ⚡ Orders flow in automatically =

* **Export on checkout** — the order is in Odoo before your customer sees the thank-you page, and you choose exactly which statuses qualify (Processing for paid orders, On hold for bank transfer / COD…)
* Export on status change and one-click manual export, for full control
* **Your numbering, your rules** — keep WooCommerce order numbers in Odoo (with optional prefix/suffix), create orders as quotations or confirmed sales orders, assign a default warehouse and sales team
* Discounts, coupons, and shipping land on Odoo order lines the way your accountant expects
* Flexible customer handling: real customer records, guest orders, or map everything to a single Odoo customer

= 💳 Invoicing that runs itself =

* Odoo invoices created automatically at the order statuses you choose
* Payments registered and invoices marked paid — with per-payment-gateway journal mapping, so Stripe money and COD money land in the right books
* Refund in WooCommerce → credit note in Odoo. Done.

= 🔄 Two-way, when you need it =

* Import Odoo sales orders into WooCommerce, scheduled or on demand
* Imported orders arrive as WooCommerce guests — no surprise user accounts on your store

= 🛡 Built for stores that can't afford sync surprises =

* Background queue with automatic retries — a slow Odoo server never blocks your checkout
* Secure, authenticated webhook callbacks for every sync result
* **Human-readable logs**: plain-language messages ("Odoo returned a temporary error — retrying automatically"), with the technical details one click away when you want them
* Dashboard with sync statistics and order history at a glance
* **Live-chat support built into the settings pages** — real help, also on the free plan

Every feature listed above is fully functional in this plugin — there is no license unlock, trialware gate, or disabled code path.

= 🚀 Ready in minutes =

1. Install and activate the plugin
2. Enter your Odoo URL and credentials, click Test Connection
3. Place a test order — watch it appear in Odoo

= Go further with Pro =

When you're ready to run your **entire catalog** through Odoo, the **ERP7 Sync for Odoo Pro** add-on (a separate commercial plugin, distributed from https://odooconnector.cloud — not from WordPress.org) adds:

* **Product sync in both directions** — variations, attributes, categories, and images
* **Inventory and price sync**, scheduled or on demand, per warehouse — your stock levels stay true everywhere
* **Customer export to Odoo**, including real-time export the moment an account changes
* **Unlimited order syncs** on the service

The Features tab in this plugin shows a plain, honest comparison of what this plugin does versus what the add-on adds.

= Trademark notice =

"Odoo" is a trademark of Odoo S.A. "WooCommerce" is a trademark of Automattic Inc. This plugin is an independent integration developed by ERP7 Solutions and is not affiliated with, endorsed by, or sponsored by Odoo S.A., Automattic Inc., or WooCommerce.

= Requirements =

* WooCommerce 7.0 or higher
* An Odoo instance (URL, database, username, password)
* Network access to the OdooConnector service (see "External services" below)

== External services ==

This plugin relies on **OdooConnector** (https://odooconnector.cloud), a cloud middleware service operated by the plugin author, to perform synchronization between WooCommerce and Odoo. The plugin does not sync to Odoo without it.

**What the service does:** it receives sync requests from your store, connects to your Odoo instance on your behalf, and executes the operations you request.

**Free plan scope:** without a paid OdooConnector plan, the service processes up to 10 successful order syncs per calendar month — including invoice and payment handling as part of each order — and may reject further requests with a quota error. Paid service plans enable unlimited order sync on the middleware and are required by the separate Pro add-on for product, inventory, and customer sync. This plugin does not disable its own sync functions when a service limit is reached.

Subscription billing for the service is processed by Stripe.

**What the service needs from your store — and why:**

The service only receives what is necessary to run the synchronization you set up. Everything travels over an encrypted (HTTPS) connection and is used solely to provide the service, as described in the privacy policy below.

* **Your site URL** — identifies your store to the service and checks your plan status. This is the only thing sent before you configure anything.
* **Your Odoo connection details** (Odoo URL, database name, username, password) — this is how the service connects to *your* Odoo on your behalf to perform syncs. Sent and stored only after you enter them and save/test the connection.
* **A webhook secret** — a random key generated by your store that protects you: it ensures only genuine sync results from the service are accepted by your site.
* **Your WordPress admin email** — only if you subscribe to a paid plan, and only for billing receipts and service notifications.
* **The order data you choose to sync** (orders and their customer details) — this is the plugin doing its job; nothing is sent until you connect and start syncing.

In short: no data leaves your store until you act — activating sends only your site URL, and everything else follows from steps you take yourself (saving the connection, subscribing, syncing). By taking those steps you consent to the corresponding data being processed by the OdooConnector service.

* Service website: https://odooconnector.cloud
* Terms of Use: https://odooconnector.cloud/terms
* Privacy policy: https://odooconnector.cloud/privacy

**Support chat (Zoho SalesIQ):** on this plugin's own settings pages (WooCommerce → ERP7 Sync) only, a live-chat support widget is loaded from Zoho SalesIQ (https://www.zoho.com/salesiq/) so you can contact us. The widget script is served by Zoho and may set cookies and process the chat messages you send, per Zoho's privacy policy (https://www.zoho.com/privacy.html). It does not load anywhere else in your admin or on your store front end.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/erp7-solutions-sync-for-odoo-and-woocommerce/` (or install via WordPress admin)
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Navigate to WooCommerce → ERP7 Sync and enter your Odoo URL, database, username, and password, then test the connection
4. Configure sync preferences and save
5. Optionally subscribe to the OdooConnector service from the Features tab for unlimited middleware order sync

== Frequently Asked Questions ==

= Does this plugin require a paid service? =

Yes, plugin requires a paid service after 10 orders. Paid version also includes product, customer, inventory sync options.

= Are any features locked behind a paid upgrade in the plugin? =

No — everything this plugin ships is fully functional, with no license check or feature gate. Here is what each plan of the OdooConnector service provides:

**Free:**

* Order export to Odoo — automatic on checkout, on status change, and manual (up to 10 order syncs per month)
* Order import from Odoo
* Invoice creation, payment registration, and refund sync (credit notes)
* Dashboard, sync logs, and live-chat support

**Paid (with the Pro add-on plugin):**

* Everything in Free, with unlimited order syncs
* Product sync in both directions — variations, attributes, categories, images
* Inventory and price sync (scheduled and on-demand)
* Customer export to Odoo, including real-time export on account changes
* Scheduled automation with background processing
* Email support

The paid features are delivered by a separate Pro add-on plugin from odooconnector.cloud; the Features tab in this plugin shows the full comparison.

= Which Odoo versions are supported? =

Odoo 16 and later are supported. For Odoo 16–18 the service communicates with your Odoo instance over XML-RPC; for Odoo 19 and later it uses Odoo's modern JSON-2 API. Your Odoo version is detected automatically when you connect — there is nothing to select or configure, and the detected version is shown in the API Connection bar.

= Is HPOS supported? =

Yes, this plugin is fully compatible with WooCommerce High-Performance Order Storage (HPOS).

== Changelog ==

= 2.1.4 =
* Added - Dashboard now lists recent order syncs (successes and failures) with links to the WooCommerce order and the Odoo sale order
* Added - Odoo order and invoice IDs on the order screen link directly to the record in Odoo
* Added - Odoo server version is detected automatically — the manual version selection was removed
* Improved - Configuration refresh buttons fetch fresh data from Odoo instead of the stored cache
* Improved - Order export and import write clear success entries and per-run summaries to the logs
* Improved - Scheduled order export settings with per-run result totals
* Fixed - Subscription state display when the service ends a subscription

= 2.1.3 =
* Fixed - Various bug fixes and stability improvements
* Improved - Settings, logs, and subscription user interface

= 2.1.2 =
* Changed - Pro download and Support links now point at the service domain (wp.odooconnector.cloud)

= 2.1.1 =
* Changed - Plugin scope clarified: this plugin focuses on complete order sync (export, import, invoices, payments, refunds); product/customer/inventory sync moved to the separate Pro add-on
* Fixed - Order export on checkout: sync classes now load on front-end requests, so checkout hooks (classic and block checkout) fire reliably
* Fixed - Queue cleanup failed on strict-mode MySQL (invalid DATETIME comparison)
* Fixed - Order import progress counts included deferred webhook rows, so totals no longer fluctuate
* Fixed - Invoice ID extraction handles all Odoo response shapes; refunds fall back to an amount-only credit note line when products are unmapped
* Improved - Settings screens reorganized into cards; dashboard icon alignment; stale progress panels auto-hide
* Improved - Subscription state reconciles from the service (stale local subscriptions are purged)

= 1.0.0 =
* Initial public release as ERP7 Solutions Sync for Odoo and WooCommerce
* Order sync through OdooConnector
* WordPress.org compliance: no trialware or plugin-side feature locks
* Mandatory webhook secret (hash_equals); guest orders on import
* Text domain aligned to plugin slug `erp7-solutions-sync-for-odoo-and-woocommerce`
* Dashboard, logging, HPOS-compatible order handling

== Upgrade Notice ==

= 2.1.3 =
Bug fixes and user-interface improvements.

= 2.1.1 =
Order-sync fixes (checkout export now reliable) and clarified plugin scope. Re-save connection after install so the connector receives your webhook secret.
