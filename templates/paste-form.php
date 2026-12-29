<?php
/**
 * Template: paste form.
 * Expects: $ai_ready (bool), $settings_url (string)
 *
 * @package Moshia
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="mosh-paste-form">
    <?php if ( empty( $ai_ready ) ) : ?>
        <div class="notice notice-info inline mosh-onboarding-notice">
            <p>
                <strong><?php esc_html_e( 'Want automatic SEO product descriptions?', 'moshia-bulk-import' ); ?></strong>
                <?php esc_html_e( 'You can import draft products right now, or connect a free Google Gemini API key (takes 60 seconds) or an OpenAI / Claude key to write descriptions automatically.', 'moshia-bulk-import' ); ?>
                <a href="<?php echo esc_url( (string) ( $settings_url ?? admin_url( 'admin.php?page=moshia-bulk-import-settings' ) ) ); ?>" class="button button-secondary mosh-onboarding-btn">
                    <?php esc_html_e( 'Set Up AI Key', 'moshia-bulk-import' ); ?>
                </a>
            </p>
        </div>
    <?php endif; ?>

    <p class="description">
        <?php esc_html_e( 'Paste your product list below, one product per line. Supports currency symbols, "k"/"m" shorthand (e.g. ₦45k), European decimals, and sale prices ("was ... now ...").', 'moshia-bulk-import' ); ?>
    </p>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <?php wp_nonce_field( 'mosh_parse_action', 'mosh_parse_nonce' ); ?>
        <input type="hidden" name="action" value="mosh_parse" />
        <textarea
            name="mosh_raw_text"
            id="mosh-raw-text"
            rows="15"
            class="large-text code"
            placeholder="<?php esc_attr_e( "Samsung 55\" QLED TV - ₦450,000\niPhone 15 Pro 256GB - \$999\nIndomie Chicken 70g carton - ₦45k\nJollof Rice Mix was ₦5,000 now ₦3,500", 'moshia-bulk-import' ); ?>"
        ></textarea>
        <p>
            <?php submit_button( __( 'Parse & Preview', 'moshia-bulk-import' ), 'primary', 'mosh_submit', false ); ?>
        </p>
    </form>
</div>