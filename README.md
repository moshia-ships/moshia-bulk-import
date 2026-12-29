# Moshia Bulk Import for WooCommerce

A WordPress plugin that turns plain-text product lists (WhatsApp supplier lists, spreadsheets, chat notes) into WooCommerce draft products with sequential SKUs and AI-written product descriptions.

Live on WordPress.org: https://wordpress.org/plugins/moshia-bulk-import/

## Why I built this

Most small store owners receive stock updates as messy text messages or spreadsheets, not clean WooCommerce CSV files. Manually creating products one by one, checking the last SKU number, and writing descriptions for every item takes hours.

Moshia lets you paste the raw list, review and fix anything in an editable table, create draft products in batches of 10, and let AI write the descriptions and SEO metadata in the background. Nothing is published automatically; every imported item stays a draft tagged `needs-review` until you check it.

## What it does

- **Plain-text parser (`includes/class-parser.php`)**: Extracts product names, variants/specs (sizes, weights, volumes, storage, dimensions), regular prices, and sale prices (`was ... now ...`, strikethroughs, arrows). Handles currency prefixes and suffixes (`₦`, `$`, `€`, `£`, `NGN`, `USD`, `GHS`, `KES`), `k`/`m` shorthand (`₦45k`, `1.2m`), and European decimal formatting (`€1.299,00`). Keeps model numbers (`Nike Air Max 270`) and network tags (`5G`) out of the price column.
- **Sequential SKUs at scale (`includes/class-sku-generator.php`)**: Queries WooCommerce's `wc_product_meta_lookup` table directly (covering both products and variations) to continue from the highest existing SKU number without loading every product object into memory.
- **Multi-provider AI copywriting (BYO API key)**: Supports Google Gemini (works on the free tier), OpenAI, and Anthropic Claude behind one shared `AI_Provider` interface and `Abstract_Provider` base class. Each provider stores its own model and API key, with a zero-token **Test API Connection** check on the settings page.
- **Anti-hallucination check**: Before writing copy, the model decides if it actually recognises the brand and model. Known products get full specs; generic items (like "Stainless Steel Electric Kettle") get honest general copy and are flagged in the Products table with the exact details to verify.
- **Background processing**: Runs description jobs through WooCommerce's built-in Action Scheduler so you can close the tab while descriptions generate. Also populates WooCommerce's native Product Brands (`product_brand`) taxonomy and Yoast SEO / Rank Math fields.

## Requirements

- WordPress 6.0+ (tested up to 7.2)
- WooCommerce 8.0+ (tested up to 11.4, HPOS compatible)
- PHP 8.0+

## Installation

Install directly from your WordPress dashboard (**Plugins > Add New** -> search **Moshia**), or install manually:

1. Download the latest release or clone this repository into `wp-content/plugins/moshia-bulk-import/`.
2. Activate the plugin in **Plugins** (WooCommerce must be active).
3. Go to **WooCommerce > Moshia Settings**, pick your AI provider, enter your API key, and click **Test API Connection**.
4. Go to **WooCommerce > Moshia** and paste your first product list.

## Project structure

```text
moshia-bulk-import/
├── moshia-bulk-import.php          # Plugin bootstrap, headers, HPOS declaration
├── uninstall.php                   # Cleans up options, transients, AS jobs, and internal meta
├── assets/
│   ├── admin.css                   # Admin styles
│   └── admin.js                    # Preview SKU calculation, settings UI, progress poller
├── includes/
│   ├── class-plugin.php            # Hook wiring
│   ├── class-parser.php            # Line parser and price normaliser
│   ├── class-sku-generator.php     # Indexed SQL SKU generator
│   ├── class-ai-provider.php       # Provider interface
│   ├── class-prompt-builder.php    # Shared prompt and store context builder
│   ├── class-abstract-provider.php # Shared retry, JSON parsing, validation, connection check
│   ├── class-gemini.php            # Google Gemini REST client
│   ├── class-openai.php            # OpenAI Chat Completions client
│   ├── class-claude.php            # Anthropic Messages client
│   ├── class-description-queue.php # Action Scheduler worker and product updater
│   ├── class-admin-page.php        # Import controller and AJAX handlers
│   ├── class-settings.php          # WordPress Settings API page and migration
│   └── class-status-column.php     # Products table AI Status column and bulk action
├── templates/                      # Admin view templates
└── tests/                          # Unit and SQLite-backed integration tests
```

## Running the tests

The test suite runs with plain PHP (no external dependencies required) using an in-memory SQLite database for `$wpdb` queries:

```bash
php tests/run.php
```

You can also run it via Composer/PHPUnit:

```bash
composer install
vendor/bin/phpunit
```

## Security

Please see [SECURITY.md](SECURITY.md) for how to report security issues privately and how API keys are handled.

## License

GPL v2 or later. See [LICENSE](LICENSE).
