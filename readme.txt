=== Palette Payment ===
Contributors: palette
Tags: woocommerce, card to card, payment gateway, iran
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later

Card-to-card gateway for WooCommerce with automatic confirmation from the bank SMS (Palette SMS Relay app).

== Description ==
* Customers pay to your card and register the receipt / tracking code after checkout.
* The Palette SMS Relay app forwards the bank deposit message; the order is confirmed only when its amount equals the order total and exactly one open order fits.
* Several orders with the same total, early or unmatched deposits are held for you instead of being guessed.
* Classic and Block checkout, HPOS, guest orders, unique per-order amount.
* Works side by side with Palette Panel 2.10.1+ (this plugin takes over card-to-card).

== Changelog ==
= 1.0.1 =
Polished receipt form.

= 1.0.0 =
* First release: the card-to-card module of Palette Panel as a standalone plugin, with strict matching, replay protection, early-SMS parking, block checkout, protected receipts and full compatibility with Palette SMS Relay 1.0 / 1.1.
