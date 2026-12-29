<?php
/**
 * Template: preview table.
 * Expects: $rows, $product_count, $flagged_count, $clear_url, $max_batch, $sku_prefix, $sku_pad, $sku_start
 *
 * @package Moshia
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="mosh-preview">
    <h2><?php esc_html_e( 'Preview', 'moshia-bulk-import' ); ?></h2>
    <p class="description">
        <?php
        printf(
            /* translators: 1: number of ready products, 2: number of flagged rows */
            esc_html__( 'Found %1$d ready products (%2$d flagged for review). Edit inline if needed, then select which rows to import.', 'moshia-bulk-import' ),
            (int) $product_count,
            (int) $flagged_count
        );
        ?>
    </p>

    <div class="notice notice-info inline">
        <p>
            <?php
            printf(
                /* translators: %1$d: maximum number of products per batch */
                esc_html__( 'Limit: %1$d products per batch. Only the first %1$d selected products are imported; any rows beyond %1$d are skipped.', 'moshia-bulk-import' ),
                (int) $max_batch
            );
            ?>
        </p>
    </div>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <?php wp_nonce_field( 'mosh_import_action', 'mosh_import_nonce' ); ?>
        <input type="hidden" name="action" value="mosh_import" />

        <table class="widefat striped mosh-preview-table"
            id="mosh-preview-table"
            data-sku-prefix="<?php echo esc_attr( (string) $sku_prefix ); ?>"
            data-sku-pad="<?php echo esc_attr( (string) $sku_pad ); ?>"
            data-sku-start="<?php echo esc_attr( (string) $sku_start ); ?>"
            data-max-batch="<?php echo esc_attr( (string) $max_batch ); ?>">
            <thead>
                <tr>
                    <th class="check-column"><input type="checkbox" id="mosh-select-all" /></th>
                    <th><?php esc_html_e( '#', 'moshia-bulk-import' ); ?></th>
                    <th><?php esc_html_e( 'SKU', 'moshia-bulk-import' ); ?></th>
                    <th><?php esc_html_e( 'Product Name', 'moshia-bulk-import' ); ?></th>
                    <th><?php esc_html_e( 'Variant / Spec', 'moshia-bulk-import' ); ?></th>
                    <th><?php esc_html_e( 'Regular Price', 'moshia-bulk-import' ); ?></th>
                    <th><?php esc_html_e( 'Sale Price', 'moshia-bulk-import' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'moshia-bulk-import' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $rows as $index => $row ) : ?>
                    <?php $this->render_template( 'preview-row', [ 'index' => $index, 'row' => $row ] ); ?>
                <?php endforeach; ?>
            </tbody>
        </table>

        <p class="mosh-import-actions">
            <button type="submit"
                name="mosh_import_submit"
                id="mosh-import-submit"
                class="button button-primary"
                data-label-template="<?php echo esc_attr__( 'Import %d Products as Drafts', 'moshia-bulk-import' ); ?>">
                <?php
                printf(
                    /* translators: %d: number of selected products to import */
                    esc_html__( 'Import %d Products as Drafts', 'moshia-bulk-import' ),
                    min( (int) $max_batch, (int) $product_count )
                );
                ?>
            </button>
            <a href="<?php echo esc_url( $clear_url ); ?>" class="button">
                <?php esc_html_e( 'Start Over', 'moshia-bulk-import' ); ?>
            </a>
        </p>
    </form>
</div>