# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- A cart is now marked completed or recovered when its order becomes a purchase (a paid status or
  `on-hold`, the same `wcr_purchase_order_statuses` list the sweep uses), not when checkout creates
  the order. A declined card or a shopper who leaves the payment page keeps the reminders going.
  The cart and, inside the attribution window, the restore send are stored on the order at checkout
  (`_wcr_cart_id`, `_wcr_recovery_send_id`), so attribution holds when a gateway confirms the
  payment later without the shopper's session. Orders placed before the update are matched by user
  or email when they are paid.

### Fixed

- The schema version option is autoloaded. The plugin reads it on every request, and it cost a
  database query on every page load of a site without a persistent object cache.
- The daily retention purge works through stale carts in batches of 500 instead of one unbounded
  query, and unschedules the queued reminder actions of the carts it deletes.
- Erasing a shopper's personal data cancels the reminders still queued for their open carts.
- A restore POST sent from another site only shows the confirmation page. Before, a page elsewhere
  could auto-submit its own restore link and replace a visitor's cart, and fill an empty billing
  email with the address the link was sent to.
- The unsubscribe page is kept out of full-page caches and search engines, like the restore page.
- The restore confirmation and unsubscribe pages render with the theme's header and footer template
  parts under a block theme. They called `get_header()`, which a block theme cannot answer, so
  WordPress fell back to its deprecated theme-compat header with a deprecation notice and markup that
  matched no block theme.
- A plain-text recovery email whose template override dropped the unsubscribe link gets a text
  unsubscribe line instead of raw HTML.
- The classic checkout retries a guest capture that the server answered with an error.
- A restore no longer reopens a cart that an order or an unsubscribe closed while the restore ran,
  and a cart closed while its reminder was being sent gets no next reminder queued.
- A guest who unsubscribed and then consents with a different address in the same session is
  tracked in a new cart row. The new address and cart used to be written onto the unsubscribed row,
  which is never swept.
- The report shows recovered revenue per currency. A store selling in several currencies used to see
  every recovered total added together and labelled in the store currency.
- Deactivating the plugin unschedules the recurring sweep and retention cleanup, so Action
  Scheduler no longer records a failed action every 15 minutes while the plugin is inactive.
- The abandonment sweep and the daily retention cleanup are scheduled again on the next admin page
  load when they are missing: on sites of a network where the plugin was network-activated, and
  after the actions were deleted from the Scheduled Actions screen. Before, carts on those sites
  were captured but never swept, mailed or purged.
- Deleting the plugin on a multisite network removes its tables, options and scheduled actions from
  every site, not only the site it is deleted from.
- A logged-in shopper who empties their cart no longer gets reminders for the old contents. The
  saved contents are cleared and pending sends cancelled; the row stays open so an order already
  awaiting payment can still be attributed, and adding items again tracks the new cart.
- Unticking the guest consent box at checkout now removes the cart saved under it, with its
  scheduled reminders, on both the classic checkout and the Checkout block.

- Unsubscribing from an older reminder after the cart was recovered no longer changes the cart to
  `unsubscribed`. The retention purge deletes every cart that is not recovered or anonymized, so
  the recovered order and its revenue disappeared from the report. Only an active or abandoned
  cart changes status now; the address is opted out either way.

## [1.1.0] - 2026-07-27

### Added

- Optional auto-generated recovery coupons: when the feature is enabled and a step's coupon toggle
  is on, each send mints a unique, single-use WooCommerce coupon with an expiry set from a
  configurable validity window, exposes it through a `{coupon_code}` email merge tag, and applies it
  automatically when the restore link is followed. Expired auto-generated coupons are removed by the
  retention cleanup. Adds a `coupon_code` column to `wcr_sends` via a versioned migration.
- Contributor guide, code of conduct (Contributor Covenant 2.1), issue and pull request templates,
  and an `.editorconfig` matching the WordPress Coding Standards used here.

### Changed

- Accessibility of the settings and report admin screens: each scalar setting now has a control
  label associated with it and help text tied via `aria-describedby`, and the report summary has an
  accessible name and a screen-reader heading.
- Accessibility of the recovery email: the saved-items table gained a caption and the
  call-to-action layout table is marked `role="presentation"`.

## [1.0.0] - 2026-07-18

### Added

- Consent-gated cart capture: logged-in customers tracked automatically; guests only after entering
  an email and ticking an unchecked-by-default consent box at the classic checkout.
- Abandonment detection via a recurring Action Scheduler sweep with a configurable idle window.
- Up to three recovery email steps, each with its own enable toggle, delay, subject, and heading,
  sent through the store's own WooCommerce mailer.
- HMAC-SHA256 signed restore links: expiring, single-use, and hashed at rest, that rebuild the cart
  and land the shopper on checkout, plus an always-valid unsubscribe link.
- Automatic cancellation of the remaining sequence on order placement, race-safe against a send
  already dispatched to a worker.
- Recovery attribution within a configurable window and an admin report of carts abandoned, emails
  sent per step, recovered orders, recovered revenue, and recovery rate.
- GDPR data lifecycle: retention cleanup that purges or anonymizes stale carts, personal-data
  exporter and eraser, a suggested privacy-policy snippet, and a clean uninstall.
- HPOS (custom order tables) compatibility.

[Unreleased]: https://github.com/thealirazadev/woo-cart-rescue/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/thealirazadev/woo-cart-rescue/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/thealirazadev/woo-cart-rescue/releases/tag/v1.0.0
