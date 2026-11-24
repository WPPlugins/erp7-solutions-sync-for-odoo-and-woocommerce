=== Odoo Integration for WooCommerce ===
Contributors: smgom
Tags: odoo, woocommerce, erp, inventory-sync, order-sync
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.3.9
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

WooCommerce Odoo integration: sync orders, products, inventory, customers, invoices and payments automatically. Odoo 16 to 20, HPOS ready.

== Description ==

**Sync WooCommerce and Odoo automatically — orders, products, inventory, customers, invoices and payments, in both directions, with no CSVs and no manual re-keying.**

This WooCommerce Odoo integration connects your storefront to your back office. Set it up once and every order, customer, product and payment reaches Odoo's Sales, Inventory and Invoicing apps on its own. [Read the setup guide](https://odooconnector.cloud/woocommerce/docs).

Built for stores that cannot afford synchronization errors, this connector runs on an asynchronous background queue. This means a slow Odoo server will never slow down your WooCommerce checkout.

Fully compatible with Odoo 16, 17, 18, 19, and 20, WooCommerce HPOS, and block-based checkouts.

= Automated Order Management (Bi-Directional) =

* **Triggered on Checkout:** Orders export to Odoo before the customer even sees the thank-you page.
* **Status-Based Rules:** Choose exactly which orders export. (e.g., Send "Processing" orders automatically, but hold "Pending Payment" or "COD" orders).
* **Quotation or Sales Order:** Draft incoming WooCommerce orders as Odoo Quotations for manual review, or push them straight through as confirmed Sales Orders.
* **Custom Numbering:** Keep your exact WooCommerce order numbers in Odoo (with optional prefixes/suffixes) so your referencing stays clean.
* **Discount & Shipping Mapping:** Shipping costs and coupon codes land on their own specific Odoo order lines, keeping your accountant happy and reporting accurate.
* **Odoo to WooCommerce Import:** Pull Odoo sales orders down into WooCommerce on a schedule or on demand.
* **Built for Volume:** Orders travel to Odoo in batches of 25 rather than one at a time, which is what turns a backlog of several thousand orders into a job of hours rather than days.

= Smart Invoicing & Payment Routing =

* **Automated Financials:** Odoo invoices are created automatically based on the order statuses you define.
* **Payment Journal Mapping:** Route funds correctly. Stripe payments, PayPal funds, and Cash on Delivery can each land in their own dedicated Odoo payment journal — eliminating month-end reclassification.
* **Automated Credit Notes:** Processing a refund in WooCommerce automatically generates the corresponding credit note in Odoo.
* **Invoice State Control:** Separate your triggers. Choose one status to mark an invoice in payment and another to mark it fully paid.

= Complete Product & Inventory Sync =

* **Two-Way Product Sync:** Import and export products, including complex variations, attributes, nested categories, and high-res images.
* **Intelligent Stock Rules:** Sync Quantity Available or Quantity On Hand based on what your fulfillment team actually trusts. Limit stock sync to specific Odoo warehouses.
* **Field Mapping:** Carry custom data between systems. Map WooCommerce standard or custom fields directly to Odoo custom fields (`x_...`), in either direction, including fields on variants.
* **Barcode & SKU Matching:** Prevent duplicates. Link your existing Odoo catalog to your store via Internal Reference (`default_code`) or Barcode matching.
* **Safe Updates:** On re-import, choose to update everything, update price/stock only, or leave existing WooCommerce product details untouched.
* **Images on Their Own Terms:** Import images on a dedicated Media tab, at the size you choose (thumbnail through to the full 1920px), and an image is downloaded again only when Odoo's copy has actually changed.

= Customer & CRM Alignment =

* **Flexible Customer Handling:** Create a unique Odoo contact for every buyer, log guest checkouts, route orders by tag, or map all B2C retail orders to one single "Web Sales" customer account.
* **Role-Based Export:** Choose which WordPress user roles sync to Odoo, keeping your ERP contacts free of store administrators and subscribers.

= Built for Enterprise Reliability =

We know what happens when a sync fails during a busy sales event. We built this connector to be transparent, resilient, and honest.

* **Asynchronous Background Queue:** Every sync runs through a background queue with automatic retries. Your site performance is completely isolated from Odoo's uptime.
* **Human-Readable Logs:** No cryptic error codes. Get plain-language messages (e.g., "Odoo returned a temporary error — retrying automatically"). Full technical payloads are one click away for debugging.
* **Secure Webhooks:** Authenticated webhook callbacks confirm every synchronization result.
* **Honest Dashboards:** Live progress reporting. See exactly how many records synced and how many failed. Failures never quietly disappear from the total.
* **Multi-Company Odoo Support:** Explicitly pick which Odoo company your store synchronizes with.

= Pricing & Transparency =

Every single feature listed above is fully functional in the plugin itself. There are no disabled code paths, trialware gates, or hidden "Pro-only" toggle switches inside WordPress. The connection runs through the OdooConnector service.

* **Free Plan:** Currently 25 orders, 25 products, and 25 customers synced per month, free forever — enough for testing and very low-volume setups. The plugin's Features tab always shows your store's current allowance.
* **Paid Plans:** Removes the volume limits for growing stores. Cancel at any time, and the plugin shows the price and any free trial a plan carries before you subscribe.
* **Real Support:** Live-chat support is built directly into the plugin settings page — and yes, we provide support to Free plan users, too.

= Technical Requirements =

* WooCommerce 7.0 or higher
* Compatible with WooCommerce High-Performance Order Storage (HPOS)
* An active Odoo instance (URL, database name, username, password)
* Compatible with Odoo versions 16, 17, 18, 19, and 20
* Network access to the OdooConnector service

= Ready in 3 Minutes =

1. Install and activate the plugin.
2. Enter your Odoo URL and credentials, then click "Test Connection."
3. Place a test order in WooCommerce and watch it appear in Odoo instantly.

== External services ==

This plugin relies on two outside services. Nothing is sent to either of them
until you choose to use the feature that needs it.

= OdooConnector =

Every call this plugin makes to Odoo goes through OdooConnector, a service run
by this plugin's authors at https://wp.odooconnector.cloud. The plugin never
contacts your Odoo server directly.

What is sent: your site's address and the token identifying it to the service;
the Odoo server address, database name and API key or password you enter on the
settings screen, which the service stores so it can sign in to Odoo on your
behalf; and the records each sync carries - orders (number, date, status,
totals, taxes, line items, coupon codes, and the billing and shipping name,
address, email and phone on them), customers (name, email, phone and
addresses), and products (name, reference, price, stock levels and categories).

When it is sent: nothing at all before you connect Odoo on the settings screen.
After that, when you press an export or import button, when a scheduled sync
runs, when an order reaches a status you chose to export, and when Odoo pushes
a stock change to your store. The account screens also ask the service for your
plan and usage figures.

If you take a paid plan, the service passes the payment to Stripe. Card details
are entered on Stripe's own pages; this plugin never receives or sends them.

Terms: https://odooconnector.cloud/terms
Privacy policy: https://odooconnector.cloud/privacy

= Zoho SalesIQ =

The support chat widget on this plugin's settings screens is loaded from Zoho
SalesIQ, at https://salesiq.zohopublic.in. It loads only on this plugin's own
settings pages - never anywhere else in wp-admin, and never on your storefront.
Zoho receives what any website chat widget receives: your browser and IP
address, the page you are on, and anything you type into the chat.

Terms: https://www.zoho.com/terms.html
Privacy policy: https://www.zoho.com/privacy.html

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/erp7-solutions-sync-for-odoo-and-woocommerce/` (or install via WordPress admin)
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Navigate to WooCommerce → Odoo Connector and enter your Odoo URL, database, username, and password, then test the connection
4. Configure sync preferences and save
5. Optionally subscribe to the OdooConnector service from the Features tab for unlimited middleware order sync

== Frequently Asked Questions ==

= Is this plugin free? Does it require a paid service? =

The plugin is free and every feature in it is fully functional. Synchronization runs through the OdooConnector cloud service, whose free plan currently includes 25 order, 25 product, and 25 customer syncs per calendar month — enough to run a small store or evaluate everything. Paid service plans remove the limits and add inventory/price sync; the plugin shows the price and any free trial before you subscribe.

= How do I sync WooCommerce orders to Odoo? =

Install the plugin, enter your Odoo URL and credentials, and enable "Export on checkout". From then on every order is created in Odoo automatically — customer, order lines, invoice, and payment included. You can also export on specific status changes or with one click from the Orders tab.

= Can I import products from Odoo to WooCommerce? =

Yes. Product sync works in both directions: import your Odoo catalog into WooCommerce (variations, attributes, categories, and images included) or export WooCommerce products to Odoo, manually or on a schedule.

= Are any features locked behind a paid upgrade in the plugin? =

No — everything is built into this one plugin, with no license check, feature gate, or add-on to install. Here is what each plan of the OdooConnector service provides:

Free:

* Order export to Odoo — automatic on checkout, on status change, and manual
* Order import from Odoo, invoice creation, payment registration, and refund sync (credit notes)
* Product import and export, customer export
* 25 orders, 25 products, and 25 customers synced per month
* Dashboard, sync logs, and live-chat support

Paid:

* Everything in Free, with unlimited syncs
* Inventory and price sync (scheduled and on-demand, per warehouse)
* Scheduled automation with background processing
* Priority email support
* Cancel at any time — no contract

The Plans tab in the plugin shows the full comparison, and the Features tab shows your store's current monthly allowance.

= Does it work with Odoo Online (odoo.com) and Odoo.sh? =

Yes. Any Odoo instance the OdooConnector service can reach over the internet works: Odoo Online (odoo.com), Odoo.sh, and self-hosted Odoo Community or Enterprise.

= Which Odoo versions are supported? =

Odoo 16 through 20 are supported. For Odoo 16–18 the service communicates with your Odoo instance over XML-RPC; for Odoo 19 and later it uses Odoo's modern JSON-2 API. Your Odoo version is detected automatically when you connect — there is nothing to select or configure, and the detected version is shown in the API Connection bar.

= How do I create an Odoo API key? =

In Odoo, open Preferences → Account Security → New API Key, copy the generated key, and paste it into the Password / API Key field on the API Settings tab. The key is shown only once. An API key is required on Odoo 19 and later; on Odoo 16–18 your account password also works. Full step-by-step guide, including where to find your server URL, database name and username: https://odooconnector.cloud/docs/odoo-api-credentials

= Is HPOS supported? =

Yes, this plugin is fully compatible with WooCommerce High-Performance Order Storage (HPOS).

= How do I sync WooCommerce stock with Odoo inventory? =

Turn on Inventory sync in Settings → Products. Stock levels are read from Odoo on a schedule you choose and written to the matching WooCommerce products, matched by SKU. The inventory sync owns quantities on its own — no field mapping is needed for it, and a mapping rule cannot write stock, so the two can never fight over the same number.

= How do I sync WooCommerce refunds as Odoo credit notes? =

Both directions work. A refund made in WooCommerce is sent to Odoo as a credit note against the invoice for that order. A credit note raised in Odoo is imported back as a WooCommerce refund, matched to the order it belongs to — line by line when the note names lines, and as a total otherwise.

= Does it work with Odoo Community edition? =

Yes. The plugin reads and writes Odoo's standard models — products, sale orders, contacts and invoices — all of which are in Community. You need the Sales and Inventory apps installed for product and order sync, and Invoicing if you want invoices and payments.

= How do I connect WooCommerce to Odoo 17, 18, 19 or 20? =

The same way for every version: paste your Odoo URL, database name, username and API key on the API Settings tab, then press Test Connection. Your Odoo version is detected for you — XML-RPC is used for Odoo 16 to 18 and Odoo's JSON-2 API for 19 and later — so there is nothing to choose.

= What is the difference between the free and paid versions? =

Every feature is in the plugin itself, free. The paid plan governs how much you sync, never what works: the free plan currently includes 25 order, product and customer syncs per month, and Pro removes the limits. Nothing is disabled, no feature is held back, and your settings keep working if a plan lapses.

== Screenshots ==

1. WooCommerce Odoo sync dashboard — what has synced, what runs next, and the last orders that reached Odoo
2. WooCommerce product sync with Odoo — import from Odoo and export back, each direction switched on separately
3. WooCommerce to Odoo order sync settings — export on checkout at the statuses you choose, and import Odoo orders back
4. Odoo sync logs — a plain-language record of every product and order, filterable by type and context
5. WooCommerce customer export to Odoo — in bulk or the moment an account changes, limited to the roles you pick
6. Odoo sync defaults: company, warehouse and price list — company, warehouse, price list, journals and tax, chosen from your own Odoo

== Changelog ==

= 2.3.9 =
* Fixed - A sync that died no longer stops the scheduled stock and price sync from ever running again. The plugin marks a run as in progress and clears the mark when it finishes; if the run died first, a watchdog was supposed to clear it. That watchdog first asked what kind of run it had been, and quietly did nothing for any kind it did not recognise - an export, or a mark left behind with no kind recorded at all. The mark then stayed set for good, and every hourly sync from that moment on was skipped with "real-time sync already running" while nothing was running, so stock in WooCommerce silently stopped following Odoo and no screen said why. One store lost five hours of stock updates to this. The watchdog now looks at every kind of run. What stops it from cutting a live run short is unchanged: a run with work still moving on its queue is never treated as idle, and it has to look idle twice, three minutes apart, before the mark is cleared. A store stuck in this state clears itself within a few minutes of the update, with no action needed
* Fixed - On a phone, the date fields on the Orders tab and the Delete Connection button on the Connection screen sat past the right edge of the screen, where they could not be read or tapped. WordPress cuts off anything past the edge of an admin page rather than letting it scroll, so the export end date and that button were simply not there: the Orders tab came out 442 pixels wide on a 375 pixel screen and the Connection screen 429. Each of those rows was told never to give up any width, so it kept its full desktop size however small the screen, and the label beside it was squeezed to one word per line. The date fields now sit under their label rather than beside it, the connection buttons stack, and a long text field such as the Odoo URL no longer runs past the card holding it. Checked at 375 pixels across the Dashboard, Products, Orders, Customers, Settings, Field mapping and Health screens
* Added - Customers who order with a phone number are matched to the Odoo contact they already have, instead of a new one being created every time. For shops whose customers check out by phone and give an email address that does not reach them, each order used to make another copy of the same person in Odoo, so one customer became five contacts and none of them held the whole history. Switch on "Match Customers by Phone" on the Customers tab and the number is looked for whenever the email address matches nobody. Spaces, brackets and country codes are ignored, so +33 6 12 34 56 78 finds a contact stored as 0612345678. The email is always tried first, and a number held by two Odoo customers matches neither of them - a new customer is created as before, and the sync log names both contacts so you can merge them in Odoo yourself, because two people really can share a line. Off until you turn it on, so nothing changes for a store that does not need it. A contact found by its number keeps what Odoo already holds for it - its name, its email address, and the spelling of its number - because what the order carried is whatever somebody typed into a checkout, and a real contact should not be rewritten by it. A number that already belongs to another contact is not copied onto a second one either, since a number on two contacts matches neither of them. Every one of these decisions is written to the sync log without needing debug logging turned on, so "why did this order go to that contact?" has an answer on the Logs tab. Needs the matching connector update
* Added - Products arrive in every Odoo category they belong to, not only the main one. An Odoo product has one category, and a store whose products belong to several keeps the rest in a second field someone added to their Odoo. Name that field in "Extra Category Field" on the Products tab and every category comes across, each placed under its own parents in your category tree exactly as the main one always has been: a product in "Mujer / Chalecos" and "Rebajas" arrives in both. Categories you added in WooCommerce yourself are still never touched, and a category this import assigned and Odoo no longer sends is still taken back off. Leave the box empty - which is how every store starts - and nothing changes at all. Needs the matching connector update; until the connector has it, the main category comes across as before and nothing you already have is removed
* Fixed - Turning on real-time stock now tells you what went wrong. The service already worked out why your Odoo could not be set up - too old to send webhooks, no Automation Rules app installed, no Inventory app, an Odoo user without access to the stock fields, a rule Odoo refused to create - and sent the reason back. The plugin looked for it in the wrong place in the reply and found nothing, so every one of those causes, each of which has a different fix, appeared as the same sentence: "Odoo could not be set up for real-time stock." You now get the sentence for the actual cause, naming the app to install or the access to grant, and the reason is written to Health -> Sync Logs as well so support can see it on a store that has already given up. Nothing about when the feature works has changed, and no connector update is needed
* Added - Stock can now follow Odoo as it changes, instead of waiting for the next scheduled read. One button on Products → Inventory turns it on, and everything it needs in Odoo is created for you — there is nothing to set up over there and nothing to copy between the two. A sale, a delivery or a stock adjustment in Odoo reaches the storefront within seconds rather than up to an hour, which is the window a store was overselling in. The scheduled sync keeps running underneath it and is unchanged: Odoo does not retry a webhook it failed to deliver, so the schedule stays the safety net that quietly corrects anything a lost one dropped. Changes are gathered for a few seconds before they are applied, so confirming a sixty-line delivery note is one update to WooCommerce rather than sixty. Off until you turn it on, so an existing store behaves exactly as it does today, and it respects the Enable Inventory Sync and Enable Stock Sync switches it sits beside — with both of those off, a pushed quantity is still ignored, and the button says so. Needs Odoo 17 or newer: older versions cannot send webhooks at all, and those stores are told so plainly and keep the scheduled sync. Part of the paid plan; turning it off is never refused, whatever the plan. Needs the matching connector update
* Fixed - Real-time stock actually reaches WooCommerce. Odoo fired on every quantity change and the service accepted and processed every one of them, but the result was delivered to the store's order-sync address instead of the one built for it. That address matches a result to a row in the store's own sync queue, and a pushed stock change has no such row, so it was acknowledged and thrown away: the sync log read "Webhook callbacks ignored", nothing was written, and the button went on saying the feature was working. Quantities now land within seconds of the change in Odoo, as intended. No store had a wrong quantity written — they simply had none written at all, and the scheduled sync went on correcting them on its own schedule throughout. Needs the matching connector update
* Fixed - The real-time stock button no longer says it is working when the store is ignoring what arrives. With Enable Stock Sync off, every pushed quantity is refused — correctly, because that switch says this store does not take stock from Odoo — but the status line underneath still read "Odoo is sending stock changes as they happen", which is true and useless: the changes arrive and are discarded. It now says the store is ignoring them and names the two switches to turn on. Nothing about which quantities are written has changed
* Fixed - Changing your warehouses or the on-hand/available choice now reaches real-time stock. Those two decide whether a pushed quantity can be taken as the product's whole total or has to be read back from Odoo first, and they were sent once, when the button was pressed, and never again — so a store that later added a warehouse, or switched from available to on hand, had quantities worked out under the old answer with nothing on screen to say so. Saving Products → Inventory now sends them, and only when one of them actually changed. Stores that have not changed either since turning the feature on were always correct. Needs the matching connector update
* Added - You can now remove a product's link to Odoo, from the Products list or from the product itself. Each synced product stores the id of the Odoo record it belongs to, and that id is what every later stock update, price update and order line is matched against — so when one is wrong, the product quietly takes another product's stock, and when one is missing it is skipped with nothing said. Until now the only way to correct that was editing the database by hand. Select the products and choose "Remove Odoo link" from Bulk actions, or use the button on the product's own Odoo panel, and the link is forgotten: the next product import matches the product to Odoo by SKU and links it again. Everything imported from Odoo is kept — barcode, cost, category and images — so nothing is downloaded a second time, and "Exclude from Odoo sync" is left as you set it. Two things worth knowing before you use it. An unlinked product receives no stock and no price from Odoo until that import runs, which the screen tells you each time. And a variation with no SKU cannot be matched back automatically, so those are counted and named for you — give them a SKU matching Odoo before importing. It also stands aside while a product or inventory sync is running, rather than removing a link the running sync is in the middle of writing. No connector update is needed
* Added - You can now remove an order's link to Odoo, from the Orders list. Select the orders and choose "Remove Odoo link" from Bulk actions. Please read the rest of this before using it, because it does not behave like the same option on products. A product re-links itself: the next import finds it again by SKU, so the worst that happens is a wait. An order has no SKU, and nothing will ever reconnect it to the Odoo order it came from. Removing the link does not tell the plugin to leave the order alone — it tells it the sale was never sent, so the next status change on that order can create a second order in Odoo for the same money, and automatic order export is on unless you have turned it off. The screen says so each time, and names whether that switch is on. Because nothing else would remember it, the Odoo order id and reference of every order you unlink are written to Health → Sync Logs first, so the two records can still be reconnected by hand. The order's own status, totals and history are untouched, and unlinking never sends the order anywhere or emails the customer. It also stands aside while an order sync is running. No connector update is needed
* Fixed - A scheduled stock or price sync that does not run now says why, in the sync log. It could decline for four reasons — the plan not covering inventory, the Pro add-on being inactive, "Enable Inventory Sync" being off, or "Enable Stock Sync" being off — and every one of them returned in silence. Worse, the reasons that did write a line wrote it at a level that never reaches the log unless you have turned logging up to debug, so a store could watch the hourly job fire all day against an empty log while a single switch one line below the one they had checked was off. All of these now appear at the normal logging level, each naming the exact setting to turn on. Nothing about which products sync has changed, and no connector update is needed
* Fixed - An inventory sync you run by hand now leaves your prices alone when Enable Price Sync is off. It used to update both stock and price whatever those two switches said, on the reasoning that they were labelled "scheduled (cron)" — so a shop that keeps its own prices, and had turned Enable Price Sync off to say exactly that, had no way to pull stock from Odoo by hand without Odoo's prices landing on the catalogue a moment later. The button overwrote the very thing the switch was set to protect, and the only warning was a sentence further down the page. Both switches now mean what their names say, on the schedule and by hand alike, and their descriptions have been corrected to match. If you have been using the button to refresh prices while that switch is off, turn Enable Price Sync on and it behaves as before. With both switches off there is nothing for a manual run to do, so it now says so instead of appearing to run. No connector update is needed
* Added - Hide Out of Stock Products, on Products → Inventory. With stock syncing from Odoo, a product that sells out stays on the shop looking available until somebody notices — and the setting that fixes it lives on a different screen, under a different name, which is not where anyone thinks to look. The checkbox is now beside Update Stock Status, where the decision is actually made. It is WooCommerce's own "Out of stock visibility" setting rather than a second copy of it: ticking it here ticks it under WooCommerce → Settings → Products → Inventory, and a change made there shows here, so the two can never disagree about what your shop is doing. A hidden product stays published, so its links and its search ranking survive, and it reappears the moment Odoo reports stock again — which with real-time stock is within seconds. Off unless you turn it on, or unless you had already turned it on in WooCommerce, in which case nothing about your shop changes. No connector update needed
* Added - A store given free access by support is told it has it, and when it ends. Support can switch on every paid feature for a store for a number of days, with no subscription and no card — but the store could not tell: the plan pill in the header read "Pro plan active", the upgrade card disappeared, and the Plans tab went on offering the free plan and a Subscribe button directly under a badge saying syncs were unlimited, with nothing anywhere saying the access was temporary or when it stopped. The header pill now reads "Free access" and names the end date when you hover it, the usage badge reads "Unlimited syncs until <date>, granted by support", the Plans tab explains above the cards why the free plan is still being offered and how many days are left, and the Dashboard carries a card with the date that changes tone in the final week. A store that is paying for its plan, and a store on the free allowance, both read exactly as they did before. Needs the matching connector update: an older connector does not send the date, and every one of these screens then reads as it does today
* Added - Products can be held back from the website until Odoo says they are finished. Add a Yes/No field to the product template in Odoo — tick it once a product has its description, images and price — and name that field under "Only import products marked ready in Odoo" on the Products tab. Only products where it is ticked are imported, by the scheduled sync and by both import buttons. Until now the import could only be narrowed by exclusion — a category, a named Odoo ID, a tag — and none of those describe "finished", so a store whose catalogue lives in Odoo had half-built products appearing in the shop. The field name is checked against Odoo when you save, so a typo is caught on the screen rather than stopping an import days later; if the field is removed in Odoo afterwards, imports bring back nothing and say so in the sync log, rather than publishing every product you were holding back. Leave it empty — which is how every existing store upgrades — and every product is imported exactly as before. Products already imported are not touched or re-imported, and no connector update is needed
* Added - Developers can narrow a product import with the new erp7sync_product_import_conditions filter, which receives the finished Odoo domain every import path uses. A store whose rule is not "one Yes/No field is ticked" can now express it without editing the plugin; there was previously no filter on these conditions at all. A filter that returns anything other than a list of conditions is ignored and noted in the log, rather than reaching Odoo as a broken search and losing the import
* Added - Two buttons on the WooCommerce order screen, in the Odoo Integration box, for an order that is already in Odoo: "Update Odoo Order" and "Update WC Order". Neither moves the order's status, which is the point of them — until now the only way to make the plugin look at an order again was to change its status and hope the sync fired. Each appears only where its direction is switched on in the Orders settings, and neither appears on an order that has never been exported, because that order wants the ordinary export instead.
* Added - "Update Odoo Order" adds the lines a sale order is missing. An order could reach Odoo with a line short — a line whose quantity was zero, or whose product had been deleted from WooCommerce and could not be found in Odoo by its SKU — and exporting it again could never put that line back: once an order carries an Odoo id the export only refreshes its contacts and tax totals, and both the Export Orders button and the scheduled export skip an order that already has an id. The shortfall had to be typed into Odoo by hand. The button now compares the sale order's lines with the order's own and adds only what is missing, priced exactly as its neighbours were priced — before the coupon, with the discount either on its own line or in the line's Disc.% field, whichever your discount setting chose for that order. It never edits and never deletes a line Odoo already has, so a line that has been invoiced or delivered cannot be rewritten from here, and pressing it twice adds nothing the second time. Two lines of the same product are counted rather than matched, so an order that sold the same item twice and reached Odoo once is seen as one line short rather than complete. A cancelled or locked sale order is refused before anything is sent, naming the sale order and the reason. A line whose product is not in Odoo at all is reported back and left alone rather than guessed at — sync the product first. No connector update is needed
* Added - "Update WC Order" re-reads the Odoo sale order and applies it to the WooCommerce order: the status, where "Sync order status" is on and the direction rules allow that move, and any import field mappings you have set. Line items and addresses are deliberately left alone, exactly as a repeated import callback leaves them, so re-reading an order can never rewrite what the shop sold. Nothing it writes is sent back to Odoo
* Fixed - A write that adds order lines to Odoo is now sent once and never replayed. Every call the plugin makes was retried up to three times when the connection timed out, which is right for reading and for setting a field to a known value, but wrong for a call that appends: a timeout says nothing about whether Odoo ran it, so an append that had in fact landed could be applied again and leave the same lines in the sale order two, three or four times. The new button's write is sent once and hands back the error, leaving you to look at the order in Odoo rather than risking duplicates. Every other call behaves exactly as before
* Added - Inventory and prices can be read from Odoo every 15 minutes. The shortest the Sync Frequency dropdown offered was Hourly, so a shop selling the same stock over the counter and online could show a quantity an hour out of date — long enough to sell the last one twice. "Every 15 minutes" now sits at the top of the list on the Products tab, under Inventory. It asks Odoo four times as often, so a large catalogue or an Odoo that rate-limits is better left on a longer gap; a store that does not change the setting keeps syncing hourly exactly as before, and no connector update is needed
* Fixed - A sync frequency WordPress does not recognise no longer stops the sync altogether. The frequency was saved as it arrived and handed straight to WordPress's scheduler, which refuses a schedule it does not know — so the stock or price sync was left with no next run at all, and nothing said so. Only a value that did not come from the dropdown could do it, which a settings file moved from another store can produce. The screen now keeps only frequencies it offers, and a schedule WordPress cannot run falls back to hourly with a line in the sync log naming it

= 2.3.8 =
* Fixed - Variable products import with variations the shopper can actually choose, on Odoo 19 and newer. A product arrived as a variable product with its variations underneath, but the parent had no attribute on it at all, so every variation read as "Any Size" and nothing could be put in the basket — which looks from the catalogue like the variations were never created. Odoo returns a template's attribute lines as a list of ids and nothing more, and the import expands them with a second call; when that call was refused, answered with nothing, or — on a busy store Odoo is rate-limiting — answered "Too Many Requests", every option was dropped and the parent was saved without any. The import now rebuilds the attributes from the variants themselves, which carry the same values and were already being read, so the parent gets its attribute and each variation keeps its own value. A product already imported in the broken shape is repaired the next time the import actually writes it — which, on a store with "Update existing products" switched off, or when nothing about the product has changed in Odoo since the last run, does not happen on its own; deleting the product and importing it again does. Products that imported correctly are unchanged, and no connector update is needed
* Fixed - Importing a variable product asks Odoo for its attribute values once instead of once per attribute. A product with three attributes made four calls where one would do, and on a store Odoo is already answering "Too Many Requests" every extra call is another that can be refused — which is how a product lost its attributes altogether. The values for every attribute line are now read together. Nothing about what is imported has changed, and no connector update is needed
* Fixed - Variable products import with their variations on the free plan. Working out which value each variation carries needs one lookup in Odoo, and the plugin asked for it with a search the service classes as a paid catalogue read, so a free store was refused with "an active plan is required" and every variation arrived with nothing selected. The lookup now reads the records by the ids it already has, which is the same records in one call and is allowed on every plan. Stores on a paid plan were never refused and are unchanged
* Fixed - The log says when Odoo would not answer for a product's attributes. The call that expands a template's attribute lines could fail without writing a single line to the sync log, so a store whose Odoo refuses that read saw variations that could not be chosen and had nothing to go on. The failure is now recorded as a warning naming the product, at the default logging level

= 2.3.7 =
* Fixed - The free plan's monthly allowance is quoted from the service instead of always being printed as ten. Ten screens said it in so many words — the upgrade banner above the settings tabs, the banner on the WordPress dashboard, the upgrade card on the plugin's Dashboard, the upgrade sidebar, the Free plan card and the Free-vs-Pro comparison on the Features tab, the usage block, the Upgrade to Pro card, the monthly-limit notice and the "limit reached" dialog all read "10 orders, 10 products and 10 customers" whatever the service was actually allowing, so a store given a larger allowance was told it had ten, and a store given a smaller one was promised ten it did not have. Each screen now names the allowance the service last reported, per sync type, and a store that has never had an answer is told the free plan has a monthly allowance rather than being quoted a number nobody has given it. The counters beside those sentences were always the service's own figures and are unchanged, and no connector update is needed: the allowance has always travelled with them.
* Fixed - The order-sync callback checks who is calling before it writes anything to the sync log. A caller that did not know the store's webhook secret was refused, as it always was, but the refusal was recorded first — so on a store with debug logging switched on, repeated calls from anywhere on the internet could fill the Sync Logs screen and bury the lines that matter. Nothing is written now until the secret matches. Stores on the default logging level were never affected
* Fixed - Customer export asks Odoo far less and finishes sooner. Each batch of customers now asks once which of them Odoo already knows and what addresses they already have, instead of asking twice over for every customer in turn — a batch of ten went from ninety Odoo calls to thirty-two. Exports are limited by how fast Odoo will answer, so fewer questions is the whole of the saving: a run of a thousand customers that took an hour and a half should now take a fraction of it. Nothing about what reaches Odoo has changed, and a store syncing one customer at a time works exactly as before
* Fixed - An order that reached Odoo without its tax now says which of the two reasons it was. The log warned "Line 163 has tax_ids  but tax amount is 0. Check if tax IDs are valid in Odoo." for every line whenever Odoo returned no tax — including lines carrying no tax at all, where the list of ids came out empty and the advice sent you looking for ids that were never sent. A line with no tax now says so, and says to set a default tax or add the matching tax in Odoo; a line whose ids Odoo would not apply still asks you to check those ids. Only the wording changed, so an order already exported is unaffected
* Fixed - Customer export stops asking Odoo for the same country list over and over. The country a contact belongs to was looked up once per batch, but the export starts a fresh connection for every batch of ten — so a run of a thousand customers asked Odoo which countries it has around three hundred times, for an answer that does not change. The list is now read once and kept for a day, on the Cache tab beside the other Odoo lookups, where Refresh clears it. A country code the list does not cover is still looked up directly, so a country you add in Odoo is found on the next sync rather than after the cache expires. Nothing about what reaches Odoo has changed, and no connector update is needed
* Added - A one-off invitation to review the plugin on WordPress.org, shown on the Dashboard once a store has had the plugin for a while and has seen it sync something — never on a store whose syncs have not worked, and never more than once however you answer it. Whether it is shown at all, and how many days a store must have had the plugin first, are set on the service side, so nothing is asked until we turn it on. A permanent "Leave a review" link also sits in the footer of the plugin's own screens, for anyone who dismissed the card and later changed their mind. Needs the matching connector update
* Added - Deactivating the plugin now asks why, so a problem we could have fixed does not leave with you. One list of reasons and a box for anything else; it can be skipped or closed and the plugin deactivates either way, exactly as the link always did. Nothing is asked on a store that has not connected Odoo, because the answer travels on the same notification the plugin has always sent when it is switched off — there is no new connection and nothing extra is sent. The reasons come from the service, so they can change without you updating the plugin; a store that cannot reach it, or has not connected, sees the list the plugin ships, in its own language. Needs the matching connector update
* Fixed - Products import from an Odoo that has no Inventory app. The quantity fields are not part of Odoo itself, they come with the Inventory app, so on a database without it every product read was refused with "Invalid field 'qty_available' on 'product.template'" and the whole batch was lost — on one store, every import batch for days. The connector now asks the Odoo once whether it has those fields and leaves them out when it does not, so products, prices, images and categories all import as usual and only the stock figures are missing. Stores that do have Inventory are unaffected and nothing extra is asked of them. Needs the matching connector update
* Fixed - An inventory sync now says why it brought no stock. The connector has always been able to explain a batch it could not answer fully — warehouses that no longer exist in Odoo, or an Odoo keeping no stock figures at all — and the plugin discarded every one of those messages, so the merchant saw quantities silently arrive as zero. The explanation now appears in the sync log, once per run rather than once per batch. Needs the matching connector update
* Added - The subscribe button, the plan badges and the WordPress dashboard banner show whatever free trial the plan on offer carries — including none at all, where the trial wording disappears rather than advertising days the plan will not give. A trial changed on the service side reaches the store within five minutes, with no plugin update needed, so the length a store is shown is always the length it would actually get. A store already part-way through a trial keeps the days it was given; a change applies to new subscriptions only. Needs the matching connector update
* Fixed - The Plans card no longer calls a finished subscription "Active". When a cancellation is never closed off at the service, the stored record keeps reading "active", and the card printed that word straight out — so a store saw a green Active badge, and a "Next billing date" already weeks in the past, directly above a button offering it a free trial. The card now goes by the date, as the rest of the screen already did: a subscription whose paid period has ended reads "Ended" and shows when access stopped. A store that is genuinely subscribed sees no change
* Fixed - The Plans card quotes the price of the plan you can actually buy. A store whose subscription had been ended by the service, or whose cancellation had run past the period it paid for, was shown the price of the plan it used to have — $9.00 a month, say — directly above a button charging $15.00 for the plan now on offer, with that plan's trial length beside it; price and button disagreed about what was being bought. The card now describes the plan on offer the moment a store has no paid access, and goes on describing the store's own plan for as long as it does — including a plan that is no longer sold to anyone, which the service now sends back for the stores still paying for it. A paying store whose record did not carry its own price or billing period was quoted the first plan in the list instead, and could be offered a switch to the yearly billing it was already on; both now follow the plan that store is really on. Needs the matching connector update for a retired plan to be named; the price a store is quoted is corrected either way
* Fixed - A store whose subscription the service ended is told when there is nothing for it to buy. The Plans card said "Subscribe again to continue using the paid service" and then, whenever the connector could not be reached or had no plan for that store, showed no button and no explanation at all — the "Pricing is unavailable right now" message the rest of the screen has always used could not be reached once a subscription was terminated. It now appears there too, saying which of the two reasons it is, with the Try again button beside it. A terminated store that does have a plan to buy sees exactly what it saw before, and no connector update is needed
* Fixed - Products with a single-value attribute import with their variation, price and SKU. A product whose Odoo template carried an attribute with one value — Size: Unica, say — arrived in WooCommerce as a variable product with no variations, no price and the rest of its import missing, and failed the same way on every run after that. Odoo reports a one-variant template's internal reference as the template's own, so the import put it on the parent product, and WooCommerce then refused the variation that needed it: a reference belongs to one product or variation, never two. The reference now goes to the variation, where stock and price already live, and the parent is left without one, which is how WooCommerce expects a variable product to be built. Products with two or more variants were never affected and are unchanged. A product already stuck in the broken shape repairs itself on the next import of it — the parent lets go of the reference and the missing variation is created, with its price arriving from the next inventory sync. A store that wants its own reference on the parent can set one with the new erp7sync_import_parent_sku filter

= 2.3.6 =
* Added - Move your settings from one store to another. Health → Move settings downloads a file of everything that can travel, and applies one downloaded from another store — so a configuration tested on a staging site does not have to be typed again on the live one. Your Odoo address, database, username and API key are never in the file, and neither is the connector the store talks to; those stay with the store they belong to. Settings that name a record inside one Odoo — the invoice journal, warehouse, taxes, sales team — are checked against the Odoo you are importing into and left for you to set when that record is not there, with a list saying which. Nothing is written until you have seen what would change The screen is available before Odoo is connected, which is when a new store is most likely to be applying a file; settings that name an Odoo record are applied as they came, and the preview says to check them once Odoo is connected
* Fixed - Stopping a sync no longer reports it as completed. Stop set the "Last … completed at" time, so an inventory sync stopped at 0 of 40 products read "Last inventory sync completed at" the moment of the Stop, and the same went for the other syncs. Stop now leaves the last real completion time alone. A time already overwritten by an earlier Stop stays as it is until the next completed run
* Fixed - Export Orders with nothing left to export no longer shows "Status: Failed 0 / 0". When every order had already gone to Odoo, the button said "No orders to export" and the progress panel then reported a failed run. The panel is now left as it was, and the message still says there is nothing to export
* Fixed - Import Products says when product import is switched off. With "Enable Product Import" saved as off, the button searched Odoo, imported nothing and answered "No products to sync", which looked like the import could not see new products. It now says the import is switched off and names the setting to turn on, without searching Odoo first
* Fixed - Export Orders no longer queues refunds as orders. WooCommerce stores a refund as an order of its own, so the button picked refunds up with the orders, and each one then failed with "Order not found" and counted as a failed order in the run's progress. Only orders are picked now; refunds are still sent by the refund sync, when it is on, as before. The "sync recent orders" action had the same gap and is fixed too
* Fixed - Customer export spends less time on large customer lists. Every contact written to Odoo looked its country up again — three times for each customer, since a customer is written along with its billing and delivery contacts — so an export of a thousand customers spent a third of all its Odoo calls re-asking for the same country. A country is now looked up once for each batch the export works through, and a country code this Odoo has no country for is not searched for again either. The saving applies anywhere an address goes to Odoo, order export and order import included. Needs no connector update
* Fixed - A finished order export stops looking like a running one. The panel settled at "Progress: 2 / 3 (100%)" with a full bar, "Status: Completed" and the log reporting all three orders saved: the count was left at whatever was last read while the run was still going, and the last order to finish was missed every time. It now ends at the run total. The "Export Running..." button is also handed back when the run ends — opening the Orders tab while an export was going left it greyed out and labelled that way until the page was reloaded, with no way to start another export meanwhile

= 2.3.5.1 =
* Added - The dashboard can show a message written for your store as well as the general service news, instead of only one of them. A store the service has written to directly used to see that message and nothing else, so a general notice — scheduled maintenance, for instance — never reached it while the other was running. Both are now shown, yours first. Needs the matching connector update; with an older connector one message is shown, exactly as before
* Fixed - A Completed order of virtual products is invoiced. Products invoiced in Odoo on delivered quantities were never invoiceable when they were services, because a service has no delivery order and its delivered quantity stays 0 until someone types it in; the order reached Odoo and the log said "nothing to invoice yet (delivered quantities may be required)". A Completed order now counts as delivered: the connector sets the delivered quantity on those lines only, then invoices. Products that ship through an Odoo delivery still wait for it to be validated, and an order invoiced on Processing still waits until something is delivered. Needs the matching connector update
* Fixed - Exporting products no longer creates the same Odoo product tag over and over. A tag that already existed was matched only by exact spelling and case, so every product carrying it added another copy, and Odoo filled with near-duplicate tags that split the products between them. An existing tag is now found and reused whatever its case, and only a genuinely new one is created

= 2.3.5 =
* Added - Shipment tracking reaches Odoo. With "Send shipment tracking to Odoo" on (Orders tab, off by default), the tracking number and status a shipping plugin stores on an order go to that order's delivery in Odoo, with a note on the delivery and on the sales order naming the carrier, number and status. It reads WooCommerce Shipment Tracking, Advanced Shipment Tracking, AfterShip, YITH Order Tracking and Germanized, the fields many smaller plugins use, and any field you name under "Custom tracking fields"; the same number from two plugins is sent once. Only news is sent: a new number or a changed status. A private note on the WooCommerce order says what went where. "Tracking as a note line" also puts each new number on the Odoo sales order as a line. Where Odoo has no Delivery app the number goes in the delivery's notes. Needs the matching connector update
* Added - "Get shipping status from Odoo" (Orders tab, off by default). Once an order's deliveries are validated in Odoo, the WooCommerce order gets their tracking numbers — through WooCommerce Shipment Tracking or Advanced Shipment Tracking when installed, otherwise in the order emails — and a note naming the delivery, and is marked Completed unless "Complete shipped orders" is off. Open orders are checked once an hour in one request. Needs the matching connector update
* Added - "Mark the Odoo delivery done" (shown with shipment tracking, off by default). When every package on an order reports Delivered, the Odoo delivery is validated with its full quantities, once per order. This takes the stock out in Odoo. A delivery Odoo will not validate as it stands (a back order, lot or serial numbers) is left alone and the order notes why. Needs the matching connector update
* Added - "Odoo tax for each WooCommerce rate" on the Orders tab: map each WooCommerce tax rate to the Odoo sales tax it means. Matching by percentage cannot tell two Odoo taxes of the same rate apart — goods and services both at 20%, a reverse-charge 0% — and took the first. A mapped rate gets the tax you chose on product, shipping and coupon discount lines; a rate left on "Match by rate", and every store that never fills the table, works as before. Needs the matching connector update
* Added - A Health check under Health → Overview. One button checks the site address (HTTPS, not a local address), WordPress's scheduler, the OdooConnector service and, through it, Odoo access with your address, database and key, the chosen company, and whether results from Odoo can reach this site — and says how to fix each problem it finds. Needs the matching connector update; without it the Odoo checks show as not checked
* Fixed - Export Orders respects the export date range. The scheduled export and live orders kept to it, but the Export Orders button queued every unsynced order, so orders outside the range were sent to Odoo anyway. The button now picks only orders dated in the range, and the queue checks the range before sending, so an order queued before the range was set is skipped too

= 2.3.4 =
* Fixed - Orders sent to Odoo as they happen go into the sales team chosen under Sales Team Mapping. Only orders sent with Export Orders carried it; every other order landed in Odoo's default team, so a store that picked "Website" found its orders under "Sales" (or its translation). Orders already in Odoo keep their team, and with no team chosen Odoo still picks one

= 2.3.3 =
* Added - Customer import (Odoo → WooCommerce) has controls you can find. The flow existed but had no screen: its switch and frequency were on a tab that is not in the menu, there was no way to start it, and nothing said whether it had ever run. It now has a card on the Customers tab with a switch, a frequency, an Import Customers button and the time of the last run. Addresses are optional: off, only the name, email and phone come over and WooCommerce's own addresses are left alone. A run queues every customer Odoo has, instead of the same arbitrary 500 every time while the rest stayed unreachable. Contacts are read in batches rather than one at a time, so a thousand customers take a minute instead of eight. An Odoo too large for one run carries on from where it stopped. A run shows its progress and names each contact as it arrives — customer import was missing from the list the sync widget reads, so it reported nothing anywhere
* Added - Field mapping for Orders and Customers. The tabs said "Coming soon" for something three-quarters built: the sync paths already applied a mapping and only the editor was missing. Order export, order import, customer export and customer import now all map custom fields
* Added - Your settings are sent to support, redacted. An Odoo password, username, API key or webhook secret is never included — only whether one is set — so a configuration question can be answered without handing over admin access to your site
* Added - "Publish Odoo internal notes", off by default. See the fix below for why it exists
* Added - "Update price on existing products", on by default, under Products → Export to Odoo. Turn it off where Odoo owns pricing: an export then carries names, SKUs, categories and stock as usual but never changes the price of a product Odoo already has. A product being created is still given its price, because there is nothing to preserve. The mirror of "Update prices" on the import side, which has governed the other direction all along
* Added - "VAT from WooCommerce on each line" under Orders → Shipping and discounts, off by default. Each exported order line, shipping included, gets the Odoo sales tax matching the rate WooCommerce charged — a 5.5% book and a 20% gift card each get theirs, and an untaxed line stays untaxed — ahead of the Sync defaults order tax. A rate with no matching Odoo tax keeps the tax it would have had, and the log says so. The Orders tab now explains which tax a line gets with it on and off. Needs the matching connector update
* Added - The Odoo order shows the coupon codes used and the customer's note from checkout. Neither reached Odoo before. Coupon codes on orders sent with Export Orders need the matching connector update
* Added - An exported order's total is checked against WooCommerce's. A few cents of rounding are covered by one untaxed "Rounding (WooCommerce total)" line on a service product, so Odoo's total matches; a larger difference is logged and left as it is, not hidden. Needs the matching connector update
* Added - A warning under Export Stock while order export is on too. Each exported order already creates a delivery in Odoo, so writing WooCommerce's quantity as on-hand takes sold items off twice
* Fixed - A product sync no longer attaches a category the product does not belong to. Products filed under one category came back from every sync with an unrelated one as well — women's vests also under footwear, men's windbreakers also under t-shirts — the same products and the same wrong pairing on every run, and correcting them by hand was undone by the next sync. The plugin records which Odoo category each WooCommerce category stands for, and nothing kept that one to one; where two of them claimed the same Odoo category, the import took whichever had been recorded first, which was not the right one. That record is now kept one to one, a category is identified by its name and its place in the tree rather than by whichever row answered first, and an import can take back a category it assigned and no longer sends. A category you added in WooCommerce yourself is left alone
* Fixed - Refunding part of an order no longer credits all of it in Odoo. A refund entered as an amount — the ordinary way to refund part of an order — arrived with no lines, which read as "refund everything": a 25.00 refund against a 110.00 invoice raised a 110.00 credit note and marked the invoice reversed, crediting the customer 85.00 nobody had given them. An amount smaller than the invoice now credits that amount. A refund for the whole invoice still reverses it line by line, which keeps the invoice's own tax treatment
* Fixed - Editing a customer's billing address no longer adds another contact to them in Odoo every time. One customer reached six, and the oldest — the one Odoo displays and earlier records point at — held the address they had moved away from. The customer save was using the matcher written for order addresses, which keeps a separate contact for each distinct address because an order already shipped has to keep the address it went to. A customer's own address book is now one invoice and one delivery contact, kept current
* Fixed - A refund imported from Odoo is no longer sent straight back to Odoo as a second credit note. Nothing asked where a refund had come from, so an imported credit note was raised again — crediting the order twice, once by whoever raised it in Odoo and once by this
* Fixed - An invoice whose reply was lost can be found again. When the call that creates an invoice timed out on the way back, Odoo had created it but the store never learned its number, and every retry was told the order was already invoiced and treated that as a failure. Refund export for that order then failed for good with "No invoice found in Odoo for this order". A retry now returns the invoice that already exists
* Fixed - An imported product is not put on sale without a price. A new product was created published and out of stock with no price at all, and stayed that way until the separate inventory and price sync ran — on a daily schedule, a day of shop a customer could neither buy from nor judge. It is created as a draft now and published as soon as it has a price. This only happens where "Update prices" is on, because the price sync is what publishes it; with that off nothing would ever lift the draft and the import behaves as before. A product you have already published is never unpublished by an import, and a draft you created yourself is left alone
* Fixed - A WooCommerce order cancelled in Odoo is no longer reported as a refusal. The cancellation itself worked, and the order was then noted with "Odoo did not cancel this order" and a warning in the log, because the plugin was looking for a word in the reply that the reply does not carry
* Fixed - An order Odoo has locked now completes in WooCommerce. Odoo's final state was being read as "processing", so Completed could never arrive from Odoo however the store was configured. Odoo 19 and 20 have no such state, so this affects 16, 17 and 18
* Fixed - The settings reported for support are the settings you have. Most of them are kept in a single record, and that record was large enough to be dropped whole as "too large" — so 93 of the 130 settings the support view describes read as never configured while the plugin was using real values
* Fixed - A tax of 10% is written in the log as 10%, not 1000%
* Fixed - "Export Price" and "Export Stock" apply to variations. They were read only when building a simple product, so a store that had turned Export Price off kept sending variation prices to Odoo while its simple products withheld theirs — the settings quietly meant "simple products only". The values are now left out of the payload rather than sent as zero, and every place that writes a variant treats a missing price as "leave Odoo's alone": sending the 0 they previously fell back to would have made a setting that means "do not export prices" erase them instead
* Fixed - Odoo's internal notes could be published on your storefront. Odoo keeps two description fields: an internal one staff write for each other, and a Sales Description it shows customers. The import put the internal one into the WooCommerce long description — the body of the public product page. The customer-facing text is used now; the old behaviour is available as a setting
* Fixed - "Odoo Order Creation State: Quotation" was ignored and every exported order arrived confirmed. The cause was a step that confirmed any draft order "to trigger tax calculation", whatever the setting said. Odoo works out the tax on a quotation by itself. Asking for an invoice still confirms the order, because Odoo cannot invoice a quotation, and the log says so when it happens
* Fixed - Customers were exported even when no user role was selected. The scheduled run and the Start Export button both refused, as the help text promised; the live update when a customer was saved checked nothing and sent every one
* Fixed - An order tax deleted in Odoo now fails the export with the name of the setting that holds it and the page to fix it on, instead of Odoo's own "Record does not exist or has been deleted. (Record: account.tax(284,), User: 2)"
* Fixed - A WooCommerce order cancelled after export now cancels its Odoo sale order
* Fixed - Credit notes raised in Odoo can be imported as WooCommerce refunds on demand, not only on a schedule
* Fixed - Order status import no longer reopens orders you have finished. Completed and Cancelled orders were being set back to Processing
* Fixed - Pressing Update on an unchanged product no longer rewrites Odoo's price and stock with WooCommerce's older copy, and no longer writes a price of zero over it. A simple product is written twice in Odoo — on the template and on its variant — and the second write was sending the regular price over the sale price the first had just set, or a zero when there was no price to send
* Fixed - The inventory and price import honours "Exclude from Odoo sync"
* Fixed - New import settings apply to products you already have, instead of waiting for the Odoo product to change
* Fixed - A product image replaced in Odoo now reaches WooCommerce, and the old file no longer stays behind in the Media Library. Images are deliberately left out of the check that decides whether a product needs rewriting, because an image carries a check of its own — but the two were each waiting for the other, so a product whose only change in Odoo was its picture kept the old one indefinitely
* Fixed - Buttons that finish with nothing to do say so. "Import Images" wrote its message into a panel it then animated shut, so the button looked broken
* Fixed - Run counts describe the run. "Products Created: 37" for three new products, "imported →" in the log for products that were skipped, and a dashboard reading 0 exported after two exports
* Fixed - Each Products sub-tab reports its own last run. Inventory and Media showed the product import's time under their own heading
* Fixed - The dashboard names an order the way Odoo does — S00042, or your WooCommerce number — instead of Odoo's internal row id, which appears nowhere in Odoo and cannot be looked up
* Fixed - Products with no value in the field your store matches on are counted and reported once, with the field named. A catalogue with 34 such products logged 34 failures on every run
* Fixed - The connection message reports the version Odoo itself gives, not the one picked in the dropdown, so it stops disagreeing with the badge beside it
* Fixed - A coupon sent to Odoo as a discount line takes the tax down as it does in WooCommerce. The discount is split into one line per VAT rate, each with that rate; a single untaxed line left Odoo taxing the full price (Odoo 56.47 for a WooCommerce 55.80). Orders sent with Export Orders need the matching connector update
* Fixed - With a Discount product named, orders exported as they happen send the coupon as its own line, as the Orders tab says, instead of discounting the product lines. The "Discount the product lines instead" switch greys as soon as a product is typed, not only after saving
* Fixed - Checkout no longer waits 15–30 seconds for the customer to be written in Odoo. With customer export on, a customer saved at checkout is sent by the background queue; saves in wp-admin still go at once
* Fixed - Export Products no longer re-sends a product nobody changed. A product whose price or stock had just been sent went out again on the next run. The first run after updating sends each product once more
* Fixed - The Export Products panel stays open when the run ends and says what happened — sent, unchanged, left out, failed — instead of disappearing. A run with nothing to send still logs that it finished, including one started straight after another
* Fixed - The order export summary adds up: never a negative "skipped" or a total of 0, and an order exported on its own reads "1 exported, 0 skipped or failed (of 1 total)"
* Fixed - Saving Connection or Sync defaults returns to the same tab once setup is done, instead of moving on to the next setup step every time
* Fixed - "Next Scheduled Sync" counts order import and customer import schedules. A store scheduling only those read "Not scheduled"
* Fixed - Prices go to Odoo as 25.99, not 25.989999999999998, on hosts whose PHP writes decimals at full precision
* Fixed - The Cache tab shows when cached Odoo data expires on hosts with Redis or Memcached, instead of "Expired" for everything even after Refresh
* Fixed - "Undefined array key 0" warnings in PHP logs when Odoo returned a linked record as a record rather than a pair. The link itself — a sales team's company, for one — was lost too
* Fixed - A line with no tax is noted in the log instead of being reported as a fault
* Fixed - Cancelling an order in WooCommerce reaches Odoo even when the store's connector token had just been cleared — it expires, and it is cleared when the company is changed in Sync defaults. The cancel was refused as "not connected" until some other call fetched a new token; it now logs in first. Card and plan changes on the Plans screen benefit the same way
* Changed - Help text that described behaviour the plugin does not have. Shipping, fee and coupon amounts are not dropped when you name no product — one is created from the method or fee name. Only one price goes to Odoo, which has a single sales price per product, and it is the one a customer pays
* Changed - The Cache tab no longer offers Territories, Cost Centers or Customer Groups. They are vocabulary from another system, nothing read them, and refreshing them did nothing
* Changed - "Enable Product Export" turns the feature on; it no longer sends a product every time one is saved. Exporting on save is its own setting now, "Export as products are saved", off by default. The master switch registering the save hooks meant anything that saves products in bulk — a CSV import, a bulk edit, another plugin — produced one request to Odoo per product with no pacing, which is a common cause of timeouts during an import. The Export Products button is unaffected: the master switch still governs it
* Changed - A product with no SKU is no longer exported to Odoo, and the log names the product and says why. SKU is what the two systems match on — it becomes Odoo's Internal Reference, or Barcode under the other mapping, and it is how a later export finds the record it already created instead of making a second one. Variations were already refused for exactly this, so a store could export a SKU-less product while every SKU-less variation under it was skipped. It is one rule now. A variable product is the exception it has to be: Odoo keeps the reference on each variant and a template with several of them commonly has none, so a parent without a SKU is exported as long as its variations have them — and refused only when nothing underneath has one either

= 2.3.2 =
* Added - Order status changes in Odoo can now update orders that already exist in WooCommerce, not only orders being imported for the first time. One switch, "Update order", and it is obeyed by both the manual import and the scheduled one
* Added - Product import schedules are followed as set. A schedule changed to Daily kept running hourly, and "Batch size" now means what it says — how many records are read from Odoo per call — instead of silently capping the whole run
* Added - A product import whose previous run is still going is skipped rather than queued behind it, so an hourly schedule and a two-hour catalogue no longer pile up
* Fixed - The Plans tab could show a Pro card with no price and no subscribe button, with no way to pay. A failed price lookup was being cached as "this connector sells nothing" for five minutes; a failure is now a failure, the last known prices keep serving, and when there is genuinely nothing to show the card says so and offers to retry
* Fixed - "Pro plan active" could appear on a store that had never paid, while the page below it offered a free trial. The badge read a leftover local record; it now reads the same verdict as every other screen
* Fixed - A subscription that had been cancelled or moved to another store could linger locally forever. The hourly check now acts on "this store has no subscription" instead of ignoring it
* Fixed - A checkout in progress was not recorded locally at all: the column holding its id was too short for the id, and the write failed without a word
* Fixed - Importing images only asks Odoo for the products that have one. A catalogue of 20,000 products with few photos queued 20,000 jobs to discover there was nothing to fetch
* Fixed - Progress bars count the run you are watching. Four flows measured themselves against every row the site had ever queued, or against a start time the database could not read, so a 3,942-order export opened at 3,996 and a scheduled import reported from stale counters
* Fixed - Excluding a product category now excludes it everywhere — the scheduled import, the manual import and the counts all honour it
* Fixed - A variant whose SKU changed in Odoo is picked up again. Products were compared by a date that moves on any edit, so a renamed SKU could be skipped
* Fixed - Credit notes are matched to the WooCommerce order they belong to more reliably, including orders exported to Odoo before the note was raised
* Fixed - The dashboard's "Products Synced" tile counts the catalogue, not the successes twice: a run of 100 with 4 failures reads 96/100
* Fixed - A sync started from an external cron manager shows its own progress and its own log, instead of 0% under the previous run's output
* Fixed - "Subscription already active" no longer blocks a new checkout when nothing is actually active — an abandoned checkout or a lapsed trial is not a subscription
* Fixed - The payment method can be updated with any method the account offers, not card only
* Changed - The Orders and Customers tabs under Field mapping say "Coming soon" on the page instead of in a tooltip nobody sees. Their standard fields already sync; only custom-field mapping is still to come

= 2.3.1 =
* Fixed - Activating the plugin could fail outright on stores west of UTC. A one-off queue repair that runs during activation read a class constant before activation had loaded that class, which is a fatal error rather than a warning — and it only fires on a negative GMT offset, so every store in the Americas met it and no store east of London did

= 2.3.0 =
* Added - Odoo 20 is supported end to end. Order import reads a line's description from `label`, which is where Odoo 20 moved it — on Odoo 20 every imported line previously arrived with an empty description. Invoicing, payment registration and credit notes were re-checked against Odoo 20's own call shapes, and product images are read in the form Odoo 20 returns
* Added - Credit notes raised in Odoo import into WooCommerce as refunds, matched to the order they belong to, line by line where the note names lines
* Added - "Export Invoice" now issues the invoice at every point an order reaches Odoo, not only on one path. Stores had 7,958 exported orders and no invoices
* Added - A notification email address, so welcome, payment and uninstall mail can go somewhere other than the store's admin address
* Fixed - A sync the plan does not cover now stops and says so. Product import, product export and inventory sync used to retry the service's refusal every couple of hours indefinitely — one store did so for six days with its progress bar frozen at 50% and nothing on screen explaining why
* Fixed - The free monthly allowance is honoured even when the service cannot be reached. An unanswered usage check was treated as "no limit", and one store queued its entire 20,003-product catalogue on a free plan
* Fixed - Pressing Import Products no longer leaves the previous run's "an active plan is required" notice on screen after the plan is upgraded
* Fixed - Product export no longer stalls silently when the service declines to read your Odoo categories. The queued items are failed with the reason instead of being retried for ever
* Fixed - Two PHP warnings on sites with WP_DEBUG on: an undefined variable in the billing history fetch (which also meant the row limit never reached the service) and an undefined array key on stores with no customer accounts

= 2.2.9 =
* Fixed - Stop could not end a sync that was still collecting the products it was about to work on. Nothing had been queued yet, so Stop found nothing to cancel and left the run marked as preparing: the widget went on reporting "Sync in progress" and the button could be pressed repeatedly with no effect
* Fixed - A new sync opened showing the previous run's log lines beneath a progress bar reading 0%, which reads as a run already well under way. The console is now cleared the moment a run starts collecting, and says what it is doing
* Fixed - Starting an image import on a large catalogue read the Odoo link back one product at a time — twenty thousand extra database queries inside a single admin request, long enough to be cut off before the run had queued anything

== Upgrade Notice ==

= 2.3.9 =
Stock can follow Odoo as it changes instead of waiting for the next scheduled read. Products arrive in every Odoo category they belong to, and customers who order by phone are matched to the contact they already have rather than duplicated. A sync that died no longer stops the scheduled stock sync from running again. Needs the matching connector update.

= 2.3.5 =
Shipment tracking to Odoo, shipping status back from Odoo, a tax mapping for each WooCommerce rate, and a Health check that names each problem and its fix. All new options are off until you turn them on. Export Orders now keeps to the export date range.

= 2.3.4 =
Orders sent to Odoo as they happen now go into the sales team you chose under Sales Team Mapping, instead of Odoo's default team.

= 2.3.3 =
Exported orders match WooCommerce — coupons, VAT per line, totals — Export Products no longer overwrites Odoo's prices or cost, and checkout no longer waits for Odoo. The first Export Products after updating sends each product once more.

= 2.3.2 =
Fixes the Plans tab showing a Pro card with no price and no way to subscribe, and "Pro plan active" appearing on stores that never paid. Product import now follows the schedule you set, excluded categories are excluded everywhere, order status changes in Odoo can update existing WooCommerce orders, and progress bars count the run you are watching. Recommended for every store.

= 2.3.1 =
Fixes a fatal error when activating the plugin on stores west of UTC. Install this if activation failed for you on 2.3.0.

= 2.3.0 =
Odoo 20 is fully supported — imported order lines arrive with their descriptions, and invoices, payments and credit notes all use Odoo 20's own call shapes. Credit notes raised in Odoo now import as WooCommerce refunds. A sync your plan does not cover stops and says so instead of retrying for days. Recommended for every store, and required for anyone on Odoo 20.

