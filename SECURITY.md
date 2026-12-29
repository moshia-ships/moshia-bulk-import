# Security Policy

## Supported Versions

Security fixes are applied to the latest published release on WordPress.org.

| Version | Supported |
| ------- | --------- |
| 1.1.x   | Yes       |
| 1.0.x   | No (please update to 1.1.x) |

## Reporting a Vulnerability

Please **do not** report security vulnerabilities through public GitHub issues or the public WordPress.org support forum.

Instead, report them privately using **GitHub Security Advisories** ("Report a vulnerability" under the **Security** tab of this repository).

Please include:
- A short description of the issue and the affected file or endpoint.
- Steps to reproduce it on a fresh WordPress + WooCommerce install.
- Any relevant screenshots or request payloads.

You can expect an initial response within 72 hours, and a coordinated fix before public disclosure.

## Security Model Notes

- **API keys stay server-side:** Gemini, OpenAI, and Anthropic API keys are stored in WordPress options and sent only from the server via `wp_remote_post()` / `wp_remote_get()`. Saved keys are masked in the settings HTML and never sent to the browser.
- **Access control:** Import actions and AJAX endpoints require `manage_woocommerce` plus WordPress nonces. Settings and connection tests require `manage_options` plus nonces.
- **External data sent:** Only the product name, variant, price, and store writing preferences (industry, tone, length) are sent to the configured AI provider. Customer, order, and user data are never sent.
