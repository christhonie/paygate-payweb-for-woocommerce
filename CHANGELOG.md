# Changelog

## [1.7.1-idl.3] - 2026-12-14 (Idealogic fork, based on 1.7.1)

### Fixed

- Showing the pay page again for an unchanged order reuses its open pay request instead of
  starting another at PayGate. A pay request is reused only while it is the latest one, was
  started for the same amount and reference, is at most 15 minutes old, and PayWeb still reports
  it "not done" (status 0, or no transaction yet because no card has been entered, which PayWeb
  answers as `NO_TRANS_DATA`). On wpcycling.com 99.5% of payments complete within 15 minutes of the pay
  request starting. A pay request that PayWeb reports approved completes the order instead.
- The pay page never starts a pay request for a paid order, and never sets one back to Pending.
- Every pay request an order has started is recorded in order meta. The cron and the admin
  "Query order status" action query all of them, not only the latest one found in the notes: the
  order is completed by any approved pay request, and failed only when every one has a definite
  unsuccessful answer. Orders started before this release are queried by the pay request ids in
  their notes.
- Reuse also requires the same payment choices (payment method, saving the card, which saved
  card), since PayGate receives them when the pay request starts.
- A declined or cancelled redirect or notify fails the order only when it is the order's only pay
  request. With others, the order stays Pending and the cron decides across all of them; the
  cron fails it only when every pay request the order holds at that moment has failed.
- Notify and the redirect take a per-order database lock around the re-read, the paid check and
  the write, so arriving together they complete the order once, with one success note and one set
  of order emails. The pay page starts and records a pay request under the same lock, so two
  renders at once start one pay request.
- The cron no longer stops its sweep at the first order with no pay request; it skips that order.
- Notify answers PayGate with a plain 200 `OK`. It used to end with the buyer's browser redirect
  (a 302), which PayGate takes for a failed delivery, so it sent a notify it had already
  delivered a second time.
- A failure to start a payment shows the buyer a plain message, and the exception text goes to
  the log. A typo (`catch (Exceptione`) meant such exceptions were not caught at all.
- After a declined or cancelled payment the buyer returns to the order's pay page to try again,
  and the page says what happened. They used to be sent to WooCommerce's cancel link: an empty
  basket for an order made outside the basket, and, when followed by the order's customer, a
  cancelled order. The message travels in the pay page address (`paygate_result`), not the
  WooCommerce session, which PayGate's cross-site return does not carry; the same applies to
  the "not confirmed yet" message.
- The per-order lock is released when a handler ends the request inside it. `exit()` skipped
  the release, so the lock stayed held until the whole request was over; a notify arriving with
  the redirect waited 4 to 6 seconds behind it and answered PayGate so late that PayGate sent it
  again. Each handler now logs how long it waited for the lock.

### Changed

- The notify URL sent to PayGate is the path form `/wc-api/WC_Gateway_PayGate_Notify/` (the
  query form when pretty permalinks are off), so a site behind basic auth can exempt the callback
  path alone.

## [1.7.1-idl.2] - 2026-11-05 (Idealogic fork, based on 1.7.1)

### Fixed

- WordPress no longer offers the upstream plugin as an update. PHP's `version_compare()` ranks
  upstream `1.7.1` above `1.7.1-idl.1`, and the plugin keeps its WordPress.org slug, so a site
  with plugin updates enabled could replace the fork and lose its redirect and checksum guards.
  The header now declares `Update URI: false`. A new fork release is installed by changing the
  pinned tag in the site image.

## [1.7.1-idl.1] - 2026-11-04 (Idealogic fork, based on 1.7.1)

### Fixed

- A browser redirect no longer changes a paid order. It used to be able to fail one, and then hand
  out the cancel link, when a buyer replayed the PayGate return page after paying.
- The redirect handler enforces its checksum for every order, and acts on the status from the
  server-side PayWeb query instead of the status in the browser POST.
- A redirect or notify that fails its checksum no longer sets the order to Pending, and its raw
  payload is logged. A rejected notify adds an order note. A rejected redirect adds none and is
  sent to the account page: the redirect checksum is now checked before anything that answers
  with an order-specific URL, so a forged request cannot obtain the order key.
- The notify checksum is validated over the unslashed, unescaped values in PayGate's documented
  field order. Escaping and WordPress's added slashes made genuine notifies fail.
- The cron and the admin "Query order status" action never move a paid order.
- An approved redirect completes the order with the PayGate transaction id, whether or not notify
  is enabled, and order notes name the path taken (Redirect or Notify).
- A redirect without a final status sends the buyer back to the pay page, not to the cancel link.

## [[1.7.1]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.7.1)

### Fixed

- Fixed an issue with the Composer autoloader that could prevent the plugin from loading correctly on some setups.

## [[1.7.0]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.7.0)

### Added

- Revised configuration branding to Payfast Gateway.
- Updated branding to use the Payfast by Network logo.

## Tested

- Tested on WooCommerce 10.2 and WordPress 6.8.

## [[1.6.0]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.6.0)

### Fixed

- Resolved a fatal error that could occur when retrieving order notes for invalid or missing orders.

### Added

- Updated to the Payfast Common Library v1.4.0 for improved payment processing.

### Tested

- Tested on WooCommerce 9.9 and WordPress 6.8.

### Updated

- Code quality and security fixes.

## [[1.5.0]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.5.0)

### Added

- Integration with the Payfast common library for streamlined payment processing.
- Full compatibility with PHP 8.2, ensuring optimal performance on the latest platform version.
- Enhanced code quality through refactoring and adherence to modern coding standards.

### Fixed

- **Initiate Transaction** method firing more than once.

### Tested

- Tested on WooCommerce 9.4.1 and WordPress 6.7.

## [[1.4.9]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.9)

### Fixed

- Fixed inline script blocking redirect to pay page.

### Tested

- Tested on WooCommerce 9.3.2, PHP 8.1, and WordPress 6.6.2.

## [[1.4.8]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.8)

### Fixed

- Fixed payment types compatibility.

### Tested

- Tested on WooCommerce 8.9.1, PHP 8.1, and WordPress 6.5.3.

## [[1.4.7]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.7)

### Added

- Support for HPOS and Blocks.
- Added Apple Pay, Samsung Pay, and RCS payment types.

### Fixed

- Other fixes and improvements.

### Tested

- Tested on WooCommerce 8.3.1, PHP 8.0, and WordPress 6.4.1.

## [[1.4.6]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.6)

### Fixed

- Fixed multi-domain multisite network activation.
- Fixed invalid checksum message if order is already paid.

### Tested

- Tested on WooCommerce 6.7.0, PHP 8.0, and WordPress 6.0.1.

## [[1.4.5]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.5)

### Added

- Implemented payment type filter hooks.
- Updated Masterpass to Scan to Pay.
- Added transient in notify handler to curb duplicate transactions.

### Tested

- Tested on WooCommerce 6.0 and WordPress 5.8.

## [[1.4.4]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.4)

### Added

- Added PayPal payment type.
- Moved plugin to WordPress.org.

## [[1.4.3]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.3)

### Added

- Added SnapScan payment type.
- Added cron job for query function on orders older than 60 minutes.

### Fixed

- Fixed error messaging on canceled and declined transactions.
- Fixed incorrect order note on transaction declined for Notify method.

### Tested

- Tested on WooCommerce 5.3 and WordPress 5.7.

## [[1.4.2]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.2)

### Added

- Added PayGate Plus logo option.
- Switched to SVG payment logo.

### Fixed

- Fixed an issue where PayVault did not work while Payment Type selection was active.
- Removed iFrame support.
- Tweaked order notes and default gateway title.
- Improved WC notices handling.

### Tested

- Tested on WooCommerce 4.9 and WordPress 5.6.

## [[1.4.1]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.1)

### Added

- Added alternate cart handling if cart is not cleared upon successful transaction.

### Tested

- Compatibility with WordPress 5.5.1.

## [[1.4.0]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.4.0)

### Added

- Added payment types selection on checkout (SiD, eWallet, etc.).
- Added custom order meta to payment reference.
- Improved error messaging.

### Fixed

- Fixed SQL syntax error in PayWeb query cron.
- Fixed cart not clearing on some configurations.
- Code quality improvements and refactor.

### Tested

- Tested with WooCommerce 4.3.1.

## [[1.3.2]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.3.2)

### Fixed

- Fixed session bug.
- Improved query reliability.

### Tested

- Tested with WooCommerce 4.3.0.

## [[1.3.1]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.3.1)

### Added

- Minified style and scripts for improved performance.
- Added Order Transaction Query function under the order menu.
- Added PayGate Query cron function for 'pending' orders PayGate orders.

### Fixed

- PayVault Bugfix for WooCommerce 4.2.0.
- Fixed the 'pay' link from the order-pay page and account link.
- Tested with WooCommerce 4.2.0 and WordPress 5.4.2.

## [[1.3.0]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.3.0)

### Added

- Combined iFrame and Redirect implementations.
- PHP 7.3 compatible.

### Fixed

- Fixed SSL Verify which breaks on some servers.
- Fixed bugs and improved card vaulting.

### Tested

- WooCommerce 4.0 compatible.

## [[1.2.0]](https://github.com/Payfast/woocommerce-gateway/releases/tag/1.2.0i)

### Fixed

- Fixed overflow scroll for smaller iPhones.
- WordPress 5.2 Update - handled WP_Error object.

### Tested

- Tested on WooCommerce 3.6.

## [[1.1.9]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.1.9i)

### Added

- Added support for sequential order number plugins.
- Added support for plugin update icons and 'Tested Version'.

### Fixed

- WordPress 5 compatibility.

## [[1.1.8]](https://github.co/Payfast/woocommerce-gateway/releases/tag/v1.1.8i)

### Added

- Catered for abandoned carts allowing users to 'edit' cart on failed payment.

### Fixed

- Canceled transactions now have an order status of 'canceled'.

## [[1.1.7]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.1.7i)

### Added

- Added auto-update feature.
- Added check for terms and conditions on "pay_for_order" page.

## [[1.1.6]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.1.6i)

### Fixed

- Use non-conflict jQuery.

## [[1.1.5]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.1.5)

### Fixed

- Applied alternative approach to JS click event.

## [[1.1.4]](https://github.com/Payfast/woocommerce-gateway/releases/tag/v1.1.4)

### Fixed

- Backwards compatibility with older plugin settings.

## [1.1.3]

### Added

- Added options to toggle redirect or notify.
- WooCommerce 3.3 compatibility.

### Fixed

- Fixed double stock reduction on SiD notify.
- Fixed WP debug.log entry when NOTIFY method is accessed directly.
- Fixed notify URL broken on some URL rewrites to HTTPS.
- Fixed redirect response sometimes not captured.

## [1.1.1]

### Fixed

- Fixed WooCommerce compatibility issues including order status on 'Thank You' page and order total.

## [1.1.0]

### Added

- Added PayVault tokenization functionality.

## [1.0.3]

### Fixed

- Updated return method to better handle transaction status and messages.

## [1.0.2]

### Fixed

- Updated plugin to update order status with the notify from PayGate.

## [1.0.1]

### Fixed

- Updated notify function on return from PayGate to echo OK and get Order number.

## [1.0.0]

### Added

- Initial release.
