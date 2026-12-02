# Release Notes for Stripe Express Checkout



## 1.0.8 - 2026-12-02
### Fixed
- The `charge.succeeded` webhook handler now only processes payments created by the express checkout. Payment intents created in that flow are tagged with `metadata.express_checkout`; regular onsite checkout payments are left untouched. Previously the handler also ran for regular card payments, which carry no shipping details and usually no billing email.
- A missing `billing_details.email` no longer throws a `TypeError`; the order keeps its existing customer.
- Errors during webhook processing are now caught as `Throwable`, so Stripe receives a successful response instead of HTTP 500 and stops retrying the event.

### Changed
- `WebhookFailedEvent::$exception` is now typed `?Throwable` instead of `?yii\base\Exception`.

## 1.0.7 - 2026-09-01
### Fixed
- The `charge.succeeded` webhook no longer aborts when the store rejects the billing address a wallet returns (most commonly a country that is not in the store's country list). The shipping address is used as the billing address instead, so the order keeps running through the regular status flow. Previously the order was left without a billing address and stuck in its initial status, while the payment had already been captured.
- Corrected a misplaced closing parenthesis in the billing address completeness check, which evaluated all three `empty()` calls as a single boolean expression instead of checking each field.

## 1.0.6 - 2026-07-02
### Added
- New `Variable::EVENT_MODIFY_BUTTON_OPTIONS` event (`ModifyButtonOptionsEvent`), fired before the express checkout buttons are rendered. Handlers can modify the options passed to the client side `StripeExpressCheckout.init()` call.
- The client side element now forwards a `paymentMethodConfiguration` option (if set) to `stripe.elements()`, so host projects can control which payment methods the Express Checkout Element displays (set it via `EVENT_MODIFY_BUTTON_OPTIONS`).

## 1.0.5 - 2026-05-29
### Added
- The express checkout request now flags itself via `Craft::$app->params['stripeExpressCheckout']` before processing payment. Host projects can read this flag (e.g. in an `EVENT_BUILD_GATEWAY_REQUEST` handler) to distinguish the express checkout flow from the regular onsite checkout, since both run through `PaymentIntents::createPaymentIntent`.

## 1.0.4 - 2026-05-20
### Fixed
- README: corrected `setItemQty` parameter order to `(qty, id?)` to match the actual JS signature. Previously documented as `(id, qty)`.

## 1.0.3 - 2026-05-20
### Fixed
- Order is now created with the correct `orderSiteId` matching the site the customer placed the order from. Previously fell back to the first site in the
  store.

### Added
- `siteId` is sent with every plugin API request so the order site is deterministic regardless of the AJAX site-resolution.

## 1.0.0
- Initial release
