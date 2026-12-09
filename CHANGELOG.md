## 1.1.2

- Fix: Security hardening of the visitor IP address recorded with the digital content waiver at Hyvä Checkout
- Fix: Digital Content Waiver step of Hyvä Checkout silently not continuing when a box is unticked, without saying which one
- Fix: The Digital Content Waiver step name in the Hyvä Checkout progress bar and on its buttons shown in English on store views in other languages
- Fix: The digital content waiver missing from Hyvä Checkout orders paid with PayPal Express, or recorded without a valid country when accepted before the billing country was entered
* Change: At Hyvä Checkout, the waiver boxes stay ticked after an address change that keeps the same waiver text; unticking a box after the step withdraws the waiver
* Other: Requires EU Withdrawal 1.3.0

## 1.1.0

+ New: Hyvä Checkout 3 support, with or without Magewire backward compatibility
+ New: Own texts in 22 languages, independent of the base module
- Fix: Security hardening of the digital content consent record
- Fix: Billing country change after consent no longer blocks Place Order
* Change: Consent asked again after an address, cart or text change
* Other: Hyvä Checkout 1.3 still supported

## 1.0.5

- Fix: Digital content waiver step keeps its styling

## 1.0.4

- Fix: Waiver step hidden and consent not recorded while switched off
- Fix: Checkout no longer stuck after the waiver step is switched off

## 1.0.3

- Fix: Pre-contract information shows your withdrawal period, not 14 days

## 1.0.2

- Fix: Waiver step hidden for orders outside your withdrawal scope
- Fix: Waiver consent recording fails safely and can be retried

## 1.0.1

* Change: Waiver step skipped outside your withdrawal country and group scope

## 1.0.0

+ New: Hyvä Checkout support for pre-contract information and the waiver step
