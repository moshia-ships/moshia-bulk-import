<?php
/**
 * Template: import report.
 * Expects: $report, $total, $remaining_count, $unselected_count, $page_url, $next_batch_url, $drafts_url, $has_as
 *
 * @package Moshia
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="mosh-report">
    <h2><?php esc_html_e( 'Import Report', 'moshia-bulk-import' ); ?></h2>

    <?php if ( $remaining_count > 0 ) : ?>
        <div class="notice notice-info inline" id="mosh-chunk-notice">
            <p id="mosh-chunk-status">
                <?php
                printf(
                    /* translators: %d: number of remaining selected products to import */
                    esc_html__( '%d selected product(s) remaining. Continuing automatically…', 'moshia-bulk-import' ),
                    (int) $remaining_count
                );
                ?>
            </p>
            <noscript>
                <p>
                    <a href="<?php echo esc_url( $next_batch_url ); ?>" class="button button-primary">
                        <?php esc_html_e( 'Import Next Batch', 'moshia-bulk-import' ); ?>
                    </a>
                </p>
            </noscript>
        </div>
    <?php endif; ?>

    <?php if ( $total > 0 || $remaining_count > 0 ) : ?>
        <?php
        $this->render_template( 'progress', [
            'total'      => $total,
            'back_url'   => $drafts_url,
            'back_label' => __( 'View Draft Products', 'moshia-bulk-import' ),
            'has_as'     => ! empty( $has_as ),
        ] );
        ?>
    <?php endif; ?>

    <div class="mosh-report-summary">
        <p id="mosh-report-summary-text">
            <?php
            printf(
                /* translators: 1: number of created products, 2: number of skipped rows, 3: number of failed rows */
                esc_html__( 'Import complete: %1$d created, %2$d skipped, %3$d failed', 'moshia-bulk-import' ),
                (int) $report['created'],
                (int) $report['skipped'],
                (int) $report['failed']
            );
            ?>
        </p>
    </div>

    <table class="widefat striped mosh-report-table">
        <thead>
            <tr>
                <th><?php esc_html_e( 'Line', 'moshia-bulk-import' ); ?></th>
                <th><?php esc_html_e( 'Product', 'moshia-bulk-import' ); ?></th>
                <th><?php esc_html_e( 'SKU', 'moshia-bulk-import' ); ?></th>
                <th><?php esc_html_e( 'Outcome', 'moshia-bulk-import' ); ?></th>
                <th><?php esc_html_e( 'Reason', 'moshia-bulk-import' ); ?></th>
                <th><?php esc_html_e( 'Action', 'moshia-bulk-import' ); ?></th>
            </tr>
        </thead>
        <tbody id="mosh-report-tbody">
            <?php foreach ( $report['rows'] as $row ) : ?>
                <?php $this->render_template( 'report-row', [ 'row' => $row ] ); ?>
            <?php endforeach; ?>
        </tbody>
    </table>

    <p class="mosh-report-actions">
        <a href="<?php echo esc_url( $page_url ); ?>" class="button button-primary">
            <?php
            if ( ! empty( $unselected_count ) ) {
                printf(
                    /* translators: %d: number of unselected rows still saved in preview */
                    esc_html__( 'Review %d Remaining Row(s)', 'moshia-bulk-import' ),
                    (int) $unselected_count
                );
            } else {
                esc_html_e( 'Import More', 'moshia-bulk-import' );
            }
            ?>
        </a>
        <?php if ( $report['created'] > 0 && $total === 0 && $remaining_count === 0 ) : ?>
            <a href="<?php echo esc_url( $drafts_url ); ?>" class="button">
                <?php esc_html_e( 'View Draft Products', 'moshia-bulk-import' ); ?>
            </a>
        <?php endif; ?>
    </p>
</div>