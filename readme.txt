=== Moshia Bulk Import for WooCommerce ===
Contributors: emmanuelakinyemi
Tags: woocommerce, bulk import, ai product description, gemini, openai
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Requires Plugins: woocommerce
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bulk import plain-text product lists into WooCommerce drafts with AI descriptions.

== Description ==

**Stop typing. Start reviewing.**

Moshia turns an unstructured, plain-text product list (WhatsApp supplier lists, spreadsheets, chat notes) into reviewable WooCommerce draft products with continuous SKUs and AI-written, SEO-ready descriptions.

= Key Features =

* **Category-Agnostic Smart Parser:** Extracts product names, variants/specs (volumes, weights, storage, dimensions, apparel sizes), regular prices, and sale prices (`was ... now ...`, strikethroughs) from raw pasted text. Supports currency prefixes and suffixes, `k`/`m` shorthand (e.g. `₦45k`, `1.2m`), and European decimal formatting (`€1.299,00`).
* **Collision-Safe Sequential SKUs at Scale:** Uses a single indexed lookup across both products and variations to continue your highest SKU number (e.g. `PAI-0001`, `PAI-0002`) without memory limits.
* **Interactive Preview Table:** Edit names, variants, regular prices, and sale prices inline before importing, with live SKU recalculation.
* **Controlled Batch Imports:** Imports up to 10 products per batch to keep shared hosting fast and timeout-free, with a clear import report showing created, skipped, and failed rows.
* **Multi-Provider AI Copywriting:** Supports Google Gemini (`gemini-3.5-flash-lite`, `gemini-3.8-flash`), OpenAI (`gpt-5-mini`, `gpt-4.1-mini`, `gpt-4o-mini`), and Anthropic Claude (`claude-haiku-5-5`, `claude-sonnet-5-5`), plus custom model IDs and a zero-token **Test API Connection** check.
* **Anti-Hallucination Knowledge Check:** Automatically detects whether a product is a known brand/model or a generic item, saving uncertain facts for human verification instead of inventing specs.
* **Built-In SEO, Attributes & Native Brands:** Populates long description, short description, URL slug, product attributes, WooCommerce native Product Brands, and Yoast SEO / Rank Math focus keywords and meta descriptions.
* **Background Queue & Real Regeneration:** Runs AI descriptions in the background via WooCommerce Action Scheduler so you can close the tab safely, with a "Generate AI Descriptions" bulk action on the Products screen.

== External Services ==

This plugin connects to third-party AI APIs to generate product descriptions. No requests are made unless the store administrator explicitly configures an API key in **WooCommerce > Moshia Settings** and initiates an import, connection test, or bulk description generation.

What data is sent: Only the product name, variant/specification, price, and the store's configured industry, tone, and length preference. No customer data, order data, or personal user data is ever transmitted.

1. **Google Gemini API** (`https://generativelanguage.googleapis.com`)
   * [Google APIs Terms of Service](https://developers.google.com/terms)
   * [Google Privacy Policy](https://policies.google.com/privacy)

2. **OpenAI API** (`https://api.openai.com`)
   * [OpenAI Terms of Use](https://openai.com/policies/terms-of-use/)
   * [OpenAI Privacy Policy](https://openai.com/policies/privacy-policy/)

3. **Anthropic Claude API** (`https://api.anthropic.com`)
   * [Anthropic Commercial Terms of Service](https://www.anthropic.com/legal/commercial-terms)
   * [Anthropic Privacy Policy](https://www.anthropic.com/legal/privacy)

== Installation ==

1. Ensure **WooCommerce** is installed and activated on your site.
2. In your WordPress admin dashboard, go to **Plugins > Add New Plugin**.
3. Search for **Moshia**, then click **Install Now** and **Activate**.
4. Go to **WooCommerce > Moshia Settings** to set your SKU prefix, choose your AI provider and model, enter your API key, and click **Test API Connection**.
5. Go to **WooCommerce > Moshia** to paste and import your first product list.

== Frequently Asked Questions ==

= Does this plugin publish products immediately? =
No. All imported products are created as **Drafts** tagged `needs-review` so you can verify prices and descriptions before publishing.

= Which AI providers are supported? =
Google Gemini, OpenAI, and Anthropic Claude. You bring your own API key (Google Gemini offers a free tier to get started), and each provider keeps its own saved model and key.

= Can I close the browser tab while descriptions are generating? =
Yes. AI descriptions run in the background through WooCommerce's built-in Action Scheduler.

= How many products can I import at once? =
Up to 10 products per batch to prevent timeouts on shared hosting and avoid hitting AI rate limits.

== Screenshots ==

1. Paste any plain-text product list in WooCommerce > Moshia (mixed currencies, specs, and incomplete rows supported).
2. Review and edit parsed product names, variants, regular prices, sale prices, and live sequential SKUs before importing.
3. Background AI copywriting via WooCommerce Action Scheduler with automatic retry on temporary API rate limits.
4. Completed import report with sequential SKUs, skipped-row tracking, and quick links to edit or review drafts.
5. WooCommerce Products list showing auto-populated Product Brands, AI Status badges, and uncertain-fact verification tooltips.
6. Multi-provider AI settings supporting Google Gemini (with free tier), OpenAI, and Anthropic Claude plus custom SKU prefixes.
7. Per-provider model controls, Gemini thinking level, and a zero-token Test API Connection check.

== Changelog ==

= 1.1.2 =
* Compatibility: fixed PHP 8.0 and PHP 8.1 fatal parse error on AI provider connection checks (`bool|\WP_Error` instead of PHP 8.2's `true|\WP_Error`).

= 1.1.1 =
* Action Scheduler reliability: automatically unschedules pending background actions when a product finishes or fails permanently, preventing leftover past-due notices and double API calls on bulk regenerations.
* Settings: added a zero-token **Test API Connection** button to verify your API key and selected model before importing, plus guided 60-second Gemini free-tier setup hints.
* Onboarding: added a clear first-run setup banner on WooCommerce > Moshia when no AI key is configured yet.
* WooCommerce Brands: AI-detected brand names now automatically populate WooCommerce's built-in Product Brands (`product_brand`) taxonomy when available.
* UI polish: cleaner progress copy and improved contrast on the background status notice.

= 1.1.0 =
* Parser: added `k`/`m` price shorthand (`₦45k`, `1.2m`), European decimal/thousand formats (`€1.299,00`), sale price detection (`was ... now ...`, `~~price~~`, arrows), suffix currency codes (`450,000 NGN`), missing units (`g`, `L`, `yards`, `HP`, etc.), adjacent apparel sizes (`S M L`), model-number protection (`Nike Air Max 270`), and context-aware ALL-CAPS heading detection.
* SKUs: replaced full-catalog object loading with a single indexed SQL query covering both products and variations, plus collision-safe SKU reservation.
* Imports: enforces a safe 10-product batch limit with live preview SKUs and accurate selected counts; edited formatted prices (`₦9,500`, `45k`) are normalised automatically; added optional sale price support.
* AI & Settings: separate saved model per provider with current valid defaults (`gemini-3.5-flash-lite`, `gpt-5-mini`, `claude-haiku-5-5`) and custom model support; unified high-quality prompt across all three providers; OpenAI reasoning-model (`max_completion_tokens` + `reasoning_effort: low`) support; accurate HTTP error mapping; translation-safe quota and report status codes.
* Background queue: moved AI generation to WooCommerce Action Scheduler (tab-safe); "Generate AI Descriptions" bulk action now genuinely regenerates completed products; AI-extracted attributes and uncertain facts are now saved and surfaced for review.
* Packaging: declared `Requires Plugins: woocommerce` in the main plugin header, updated compatibility to WordPress 7.2 and WooCommerce 11.4, and expanded uninstall cleanup to remove internal Moshia meta.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.1.2 =
Fixes a PHP 8.0/8.1 compatibility error in AI provider connection checks. Recommended for all sites running PHP 8.0 or 8.1.