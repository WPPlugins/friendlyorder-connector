=== FriendlyOrder Connector ===
Contributors: loveamusementgeo
Tags: woocommerce, orders, shipping, awb, mobile app
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your WooCommerce store to the FriendlyOrder mobile app and reuses the courier and invoicing plugins already configured on your site.

== Description ==

FriendlyOrder Connector is the official plugin of FriendlyOrder (https://friendlyorder.com), the mobile app developed by TAG DEVELOPER SRL.

FriendlyOrder is a mobile app for WooCommerce store owners: orders, customers, sales and shipping labels from your phone.

This plugin lets the app use what you have already set up on your site, so you don't have to enter API keys again:

* Detects active courier and invoicing plugins (Sameday, FAN Courier, Cargus, DPD, SmartBill, Oblio).
* Creates Sameday shipping labels (AWB) from the app, using the settings of the official Sameday plugin on your site (pickup point, service, package weight).
* Issues Oblio and SmartBill invoices from the app and opens the invoice PDF, using the settings of the official Oblio or SmartBill plugin on your site.
* Creates Cargus shipping labels (AWB) through the official Cargus plugin, with its settings.
* Opens the Sameday and Cargus shipping label PDF.
* Optional conversion tracking set up from the app: Google Ads conversion (with enhanced conversions), GA4 purchase and Meta Pixel. It is off by default: nothing is added to your site until you enable it from the app, and even then nothing is loaded or sent until each visitor accepts marketing cookies in your site's cookie banner.

The plugin has no settings page; everything is configured from the app. It adds a few REST API routes under `friendlyorder/v1`, available only to authenticated users who can manage WooCommerce (store administrators and shop managers). It works with the access you approve when connecting your store in the app (WordPress Application Passwords or WooCommerce REST API keys).

Requests come from the FriendlyOrder app only after you connect your store and approve access. The plugin does not send store data to FriendlyOrder or any other service by itself.

== External services ==

**Conversion tracking (off by default, opt-in).** Only if the store owner enables it from the app by entering their own Google Ads, GA4 or Meta Pixel ID, the plugin adds a small script to the site's pages. That script loads nothing from Google or Meta and sends nothing until the visitor accepts marketing cookies in the site's cookie banner. Supported banners: any plugin that implements the WP Consent API (for example Complianz, CookieYes or Cookiebot), Complianz, CookieYes and Cookiebot directly, or any banner that dispatches the `friendlyorder_consent` event. Without such a banner, nothing is ever loaded or sent.

After the visitor's consent, the plugin loads Google's tag (www.googletagmanager.com) and/or the Meta Pixel (connect.facebook.net) and, on the order confirmation page, sends the purchase to Google and/or Meta: order value, currency, order number, purchased products and, for enhanced conversions, the customer's email and phone. [Google Privacy Policy](https://policies.google.com/privacy) · [Google Terms](https://policies.google.com/terms) · [Meta Privacy Policy](https://www.facebook.com/privacy/policy/) · [Meta Terms](https://www.facebook.com/legal/terms)

To recognise the order on the confirmation page, the plugin sets a first-party cookie `fo_pending` at checkout (order ID and a signature, no personal data). It is never sent to any third party and is deleted after the purchase is sent or after 24 hours.

This plugin only contacts third-party services that you already use through their own plugins on your site, and only when you open an invoice or a shipping label PDF from the app:

* **SmartBill Cloud** (ws.smartbill.ro): when you open a SmartBill invoice, the plugin asks SmartBill for the PDF of that invoice, using the account configured in the official SmartBill plugin. It sends your company VAT code, the invoice series and number. [Terms](https://www.smartbill.ro/termeni-si-conditii) · [Privacy policy](https://www.smartbill.ro/politica-de-confidentialitate)
* **Oblio** (www.oblio.eu): when you open an Oblio invoice, the plugin downloads the PDF from the invoice link saved by the official Oblio plugin. [Terms](https://www.oblio.eu/terms)

* **Cargus** (urgentcargus.azure-api.net): when you open a Cargus shipping label, the plugin asks Cargus for the label PDF, using the account configured in the official Cargus plugin. It sends the AWB number. [Terms](https://www.cargus.ro/termeni-conditii-transport) · [Privacy policy](https://www.cargus.ro/politica-de-confidentialitate/)

Sameday and Cargus shipping labels and all invoices or labels created from the app are produced by the official Sameday, Cargus, SmartBill and Oblio plugins, which contact their own services as described in their documentation.

== Installation ==

1. Install and activate the plugin from Plugins → Add New, or let the FriendlyOrder app install it for you when you connect your store.
2. Open the FriendlyOrder app and connect your store.
3. Courier and invoicing plugins configured on your site appear automatically in the app under Settings.

== Frequently Asked Questions ==

= Do I need to configure anything? =

No. The plugin has no settings. It only reads which supported plugins are active and calls their own functions when you ask for it in the app.

= Who can use the REST routes? =

Only authenticated users with the `manage_woocommerce` capability.

= Which couriers can create labels from the app? =

Sameday and Cargus, through their official plugins. Other couriers are detected and will get label support in future versions.

== Changelog ==

= 0.6.3 =
* Conversion tracking loads nothing and sends nothing until the visitor accepts marketing cookies.
* Scripts are loaded with wp_enqueue_script.

= 0.6.2 =
* Invoice PDFs are downloaded only from the invoicing service (HTTPS, oblio.eu or smartbill.ro).

= 0.6.1 =
* Fix: refunds are skipped when detecting the thank-you page.

= 0.6.0 =
* Purchase tracking also works with the store's existing custom thank-you page (CartFlows, FunnelKit, a hand-made "Thank you" page): the page is detected automatically and the sale is sent there, once per order, only for paid or confirmed orders. No pages are created.
* New read-only endpoint that reports the thank-you page and active tracking plugins, so the app can warn about double counting.

= 0.5.0 =
* Optional Google Ads, GA4 and Meta Pixel conversion tracking, configured from the FriendlyOrder app, with Consent Mode v2.

= 0.4.0 =
* Cargus: read, create and print shipping labels through the official Cargus plugin.
* Suggests the courier the customer chose at checkout.

= 0.3.1 =
* SmartBill: read the invoice series and number the way the SmartBill plugin stores them.

= 0.3.0 =
* SmartBill: read and issue invoices through the official SmartBill plugin.
* Invoice PDF (SmartBill, Oblio) and Sameday label PDF.

= 0.2.0 =
* Oblio: read the order invoice and issue new invoices through the official Oblio plugin.

= 0.1.0 =
* First release: plugin detection and Sameday AWB creation through the official Sameday plugin.
