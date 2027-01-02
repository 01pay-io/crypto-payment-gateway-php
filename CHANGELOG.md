# Changelog

## 1.1.0 (January 2027)

- Prices in another currency: send `price_amount` and `price_currency` instead of the amount in dollars, and 01Pay converts the price at the current rate.
- A call for the list of currencies and their rates.

## 1.0.1 (December 2026)

- The amount is sent as text with two decimals: with some `serialize_precision` settings 19.99 went out as 19.989999999999998.
- A description with broken UTF-8 no longer breaks the request.

## 1.0.0 (December 2026)

- First public release.
