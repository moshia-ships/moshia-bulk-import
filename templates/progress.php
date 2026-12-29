<?php
/**
 * Template: AI generation & chunked import progress bar.
 * Behaviour lives in assets/admin.js; styles in assets/admin.css.
 * Expects: $total (int), $back_url (string), $back_label (string), $has_as (bool)
 *
 * @package Moshia
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="mosh-ai-progress" id="mosh-ai-progress">
    <h3><?php esc_html_e( 'Generating AI Descriptions', 'moshia-bulk-import' ); ?></h3>
    <div class="mosh-progress-track">
        <div class="mosh-progress-fill" id="mosh-progress-fill"></div>
    </div>
    <p id="mosh-progress-text">
        <?php
        printf(
            /* translators: %d: total number of products */
            esc_html__( 'Starting… 0 of %d', 'moshia-bulk-import' ),
            (int) $total
        );
        ?>
    </p>
    <?php if ( ! empty( $has_as ) ) : ?>
        <p class="mosh-bg-note" id="mosh-bg-note">
            <?php esc_html_e( 'Running in the background via WooCommerce Action Scheduler. You can safely close this tab.', 'moshia-bulk-import' ); ?>
        </p>
    <?php endif; ?>
    <a id="mosh-view-drafts" href="<?php echo esc_url( $back_url ); ?>" class="button button-primary mosh-hidden">
        <?php echo esc_html( $back_label ); ?>
    </a>
</div>