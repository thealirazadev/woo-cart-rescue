=== WooCommerce Cart Rescue ===
Contributors: thealirazadev
Tags: woocommerce, abandoned cart, cart recovery, email, gdpr
Requires at least: 6.4
Tested up to: 6.8
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 10.9
Stable tag: 1.1.0
License: MIT
License URI: https://opensource.org/license/mit/

Consent-gated abandoned cart recovery for WooCommerce with signed restore links, a race-safe email sequence, and a GDPR data lifecycle.

== Description ==

WooCommerce Cart Rescue recovers abandoned checkouts without a SaaS or an external email platform. It records the cart of every logged-in customer automatically, and the cart of a guest only after they enter an email at checkout and tick an explicit, unchecked-by-default consent box. A recurring Action Scheduler sweep marks a cart abandoned after a configurable idle window, then sends up to three recovery emails on configurable delays through the store's own WooCommerce mailer.

Each email carries an HMAC-signed, expiring, single-use restore link that rebuilds the cart and lands the shopper on checkout, plus an unsubscribe link that stops the sequence immediately. The moment an order is paid (or put on hold for an offline payment) the remaining sequence is cancelled, including a step already dispatched to a worker; an order whose payment fails keeps the reminders going. Orders placed through a restore link within an attribution window are counted as recovered, and an admin report shows carts abandoned, emails sent per step, recovered orders, recovered revenue, and recovery rate.

Privacy is a first-class concern: no open or click tracking pixels, a documented retention schedule that purges or anonymizes stale cart data, and full integration with the WordPress personal-data export and erase tools.

= Features =

* Consent-gated capture: logged-in customers tracked automatically; guests only after email plus explicit consent.
* Abandonment detection via Action Scheduler with a configurable idle window.
* Up to three recovery email steps, each with its own enable toggle, delay, subject, and heading.
* Optional auto-generated recovery coupons: a unique, single-use, expiring coupon per send, shown via a merge tag and applied automatically when the restore link is followed.
* HMAC-SHA256 signed restore links: expiring, single-use, and invalidated by order completion or unsubscribe.
* Automatic cancellation once the order is paid, race-safe against in-flight sends.
* Recovery attribution and an admin report with recovered revenue.
* GDPR data lifecycle: retention cleanup, anonymization, exporter and eraser, clean uninstall.
* HPOS (custom order tables) compatible.

== Installation ==

1. Upload the plugin to the `/wp-content/plugins/woo-cart-rescue` directory, or install it through the Plugins screen.
2. Activate the plugin. WooCommerce must be active; otherwise activation is blocked with a notice.
3. Go to WooCommerce > Cart Rescue to configure the idle window, retention, consent label, and the email steps.
4. Edit each step's subject and heading under WooCommerce > Settings > Emails.

== Frequently Asked Questions ==

= Does it track email opens? =

No. There are no tracking pixels or remote images. "Opens" is reported as not tracked. Clicks are known only when a restore or unsubscribe link is actually used.

= Are guest carts tracked without consent? =

Never. A guest cart is recorded only after the guest enters a valid email at checkout and ticks the consent box, which is unchecked by default. Unticking the box again removes the saved cart.

= Does it work with the block checkout? =

Yes. The guest consent checkbox appears on both the classic shortcode checkout and the Checkout block. On the Checkout block it needs WooCommerce 8.9 or later and sits in the contact section next to the email field; it is optional, unchecked by default, and never blocks the order. On older WooCommerce versions with the Checkout block, guest carts are not captured; logged-in customers are tracked on either checkout.

= How do the recovery coupons work? =

Coupons are off by default. When you enable them and switch on the coupon toggle for a step, each send of that step generates its own unique WooCommerce coupon with a usage limit of one and an expiry set from the validity window you choose. The code appears in the email through the {coupon_code} merge tag and is applied to the cart automatically when the shopper follows the restore link. Expired auto-generated coupons are removed by the daily cleanup.

== Changelog ==

= Unreleased =
* Carts are now closed when the order is paid (or put on hold), not when checkout creates it, so a declined payment keeps the reminders going.
* A logged-in customer who empties their cart no longer gets reminders for it.
* Unticking the guest consent box at checkout removes the saved cart.
* The restore and unsubscribe pages use the theme's header and footer under block themes.
* A restore link submitted from another site only shows the confirmation page.
* The report shows recovered revenue per currency.
* The retention cleanup works in batches and unschedules the reminders of the carts it deletes; erasing a shopper's data cancels their queued reminders.

= 1.1.0 =
* Optional auto-generated recovery coupons: a unique, single-use, expiring WooCommerce coupon per send, exposed through the {coupon_code} email merge tag and applied automatically when the restore link is followed. Expired coupons are removed by the retention cleanup.

= 1.0.0 =
* Initial release: consent-gated capture, abandonment detection, three-step recovery sequence, signed restore and unsubscribe links, recovery attribution and reporting, and the GDPR data lifecycle.
