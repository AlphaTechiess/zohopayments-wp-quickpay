=== Zoho Payments Quick Pay ===
Contributors: zohopayments
Tags: zoho payments, quick pay, payment button, upi, gutenberg
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn any WordPress Button block into a Zoho Payments Quick Pay checkout button with on-demand OAuth token caching and HMAC-verified webhooks.

== Description ==

**Zoho Payments Quick Pay** extends the native WordPress `core/button` Gutenberg block so you can accept instant payments anywhere on your site without a full e-commerce cart.

= Key Features =

* **Native Block Editor Integration:** Enable Zoho Quick Pay directly on any WordPress Button block while keeping 100% of your theme's button styling.
* **India (`zoho.in`) & US (`zoho.com`) Dual-Edition Support:** Supports both Live and Sandbox environments.
* **Tamper-Proof Checkout:** Button amounts, currency, descriptions, and redirect URLs are cryptographically signed server-side via `wp_hash()` before rendering.
* **On-Demand OAuth 2.0 Token Caching:** Zero background cron jobs, encrypted refresh token storage, atomic refresh locking, and automatic 401 retry.
* **Verified Payment Log:** Records `Quick Pay WP` transactions confirmed by HMAC-SHA256 verified Zoho webhooks.

= External Services =

This plugin connects to Zoho Payments services to authenticate your account and create checkout sessions:

* **Zoho Accounts OAuth 2.0 (`https://accounts.zoho.in`, `https://accounts.zoho.com`)** — Used for OAuth authorization and on-demand token refresh.
* **Zoho Payments REST API (`https://payments.zoho.in`, `https://paymentssandbox.zoho.in`, `https://payments.zoho.com`, `https://paymentssandbox.zoho.com`)** — Used to create payment sessions when a visitor clicks a Quick Pay button.
* **Zoho Payments Widget SDK (`https://static.zohocdn.com/zpay/zpay-js/v1/zpayments.js`)** — Loaded on pages containing a Quick Pay button to open Zoho's payment modal.
* **Legal:** [Zoho Terms of Service](https://www.zoho.com/terms.html) | [Zoho Privacy Policy](https://www.zoho.com/privacy.html)

== Installation ==

1. Upload and activate via **Plugins → Add New → Upload Plugin**.
2. Go to **Zoho Payments → Settings** in your WordPress Admin menu.
3. Choose your **Edition** (`India` or `United States`), enter your Zoho ORG Client credentials, save, and click **Connect Zoho OAuth**.
4. Register the **Webhook URL** in Zoho Payments Developer Space and save your **Webhook Signing Key**.
5. Add any **Button** block in the WordPress editor and enable **Zoho Quick Pay** in the right sidebar.

== Changelog ==

= 1.0 =
* Initial production release with Gutenberg Button block integration, India & US dual-edition support, on-demand OAuth caching, and HMAC-verified payment logging.
