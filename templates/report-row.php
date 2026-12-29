<?php
/**
 * Template: one import report row.
 * Expects: $row (array)
 *
 * @package Moshia
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$outcome = strtolower( (string) ( $row['outcome'] ?? 'skipped' ) );

$row_class = match ( $outcome ) {
    'created' => 'mosh-outcome-success',
    'failed'  => 'mosh-outcome-error',
    default   => 'mosh-outcome-skipped',
};

$outcome_label = \Moshia\Admin_Page::format_outcome_label( $outcome );
$reason_label  = isset( $row['reason_code'] )
    ? \Moshia\Admin_Page::format_reason_label( (string) $row['reason_code'], (string) ( $row['reason_detail'] ?? '' ) )
    : (string) ( $row['reason'] ?? '' );

$edit_url = ! empty( $row['product_id'] ) ? get_edit_post_link( (int) $row['product_id'] ) : '';
?>
<tr class="<?php echo esc_attr( $row_class ); ?>">
    <td><?php echo esc_html( (string) $row['line_number'] ); ?></td>
    <td><?php echo esc_html( (string) $row['name'] ); ?></td>
    <td><?php echo esc_html( (string) $row['sku'] ); ?></td>
    <td>
        <span class="mosh-badge mosh-badge-<?php echo esc_attr( $outcome ); ?>">
            <?php echo esc_html( $outcome_label ); ?>
        </span>
    </td>
    <td><?php echo esc_html( $reason_label ); ?></td>
    <td>
        <?php if ( $edit_url ) : ?>
            <a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'moshia-bulk-import' ); ?></a>
        <?php endif; ?>
    </td>
</tr>