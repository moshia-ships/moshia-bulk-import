<?php
/**
 * Template: one preview table row.
 * Expects: $index (int), $row (array)
 *
 * @package Moshia
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$type = $row['type'];

if ( $type === \Moshia\Parser::TYPE_EMPTY ) {
    return;
}

if ( $type === \Moshia\Parser::TYPE_HEADING ) : ?>
    <tr class="mosh-row-heading">
        <td></td>
        <td><?php echo esc_html( (string) $row['line_number'] ); ?></td>
        <td colspan="6" class="mosh-heading-text">
            <?php echo esc_html( $row['name'] ); ?>
            <span class="mosh-badge mosh-badge-heading"><?php esc_html_e( 'Heading', 'moshia-bulk-import' ); ?></span>
        </td>
    </tr>
    <?php
    return;
endif;

$is_flagged = $type === \Moshia\Parser::TYPE_FLAGGED;
$flags      = $row['flags'] ?? [];
?>
<tr class="<?php echo esc_attr( $is_flagged ? 'mosh-row-flagged' : 'mosh-row-product' ); ?>">
    <td class="check-column">
        <input type="checkbox" name="mosh_selected[]"
            value="<?php echo esc_attr( (string) $index ); ?>"
            class="mosh-row-checkbox" <?php checked( ! $is_flagged ); ?> />
    </td>
    <td><?php echo esc_html( (string) $row['line_number'] ); ?></td>
    <td class="mosh-col-sku"><?php echo esc_html( (string) ( $row['preview_sku'] ?? '' ) ); ?></td>
    <td>
        <input type="text" name="mosh_name[<?php echo esc_attr( (string) $index ); ?>]"
            value="<?php echo esc_attr( (string) $row['name'] ); ?>" class="regular-text mosh-editable" />
    </td>
    <td>
        <input type="text" name="mosh_variant[<?php echo esc_attr( (string) $index ); ?>]"
            value="<?php echo esc_attr( (string) $row['variant'] ); ?>" class="small-text mosh-editable" />
    </td>
    <td>
        <input type="text" name="mosh_price[<?php echo esc_attr( (string) $index ); ?>]"
            value="<?php echo esc_attr( (string) $row['price'] ); ?>" class="small-text mosh-editable" />
    </td>
    <td>
        <input type="text" name="mosh_sale_price[<?php echo esc_attr( (string) $index ); ?>]"
            value="<?php echo esc_attr( (string) ( $row['sale_price'] ?? '' ) ); ?>" class="small-text mosh-editable" placeholder="—" />
    </td>
    <td>
        <?php if ( $is_flagged && ! empty( $flags ) ) : ?>
            <?php foreach ( $flags as $flag ) : ?>
                <?php
                $label = match ( $flag ) {
                    'no-price' => __( 'No price', 'moshia-bulk-import' ),
                    'no-name'  => __( 'No name', 'moshia-bulk-import' ),
                    default    => (string) $flag,
                };
                ?>
                <span class="mosh-badge mosh-badge-warning"><?php echo esc_html( $label ); ?></span>
            <?php endforeach; ?>
        <?php else : ?>
            <span class="mosh-badge mosh-badge-ok"><?php esc_html_e( 'Ready', 'moshia-bulk-import' ); ?></span>
        <?php endif; ?>
    </td>
</tr>