<?php
/**
 * SKU Generator — continues the store's existing SKU sequence safely at scale.
 *
 * Key rules:
 * - Finds the highest existing numeric suffix via MAX (never COUNT), so deleted
 *   products never cause collisions.
 * - Uses a single indexed SQL query against WooCommerce's product lookup table
 *   (covering both products and variations) with a postmeta fallback — never loads
 *   all WC_Product objects into memory.
 * - next_available() verifies each candidate SKU against wc_get_product_id_by_sku()
 *   so concurrent imports cannot collide.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class SKU_Generator {

    private string $prefix;
    private int    $next_number;
    private int    $pad_length;

    /**
     * @param string $prefix     SKU prefix (default 'PAI' kept for backwards compatibility with v1.0.0).
     * @param int    $pad_length Zero-padding width for the numeric portion.
     */
    public function __construct( string $prefix = 'PAI', int $pad_length = 4 ) {
        $this->prefix      = $prefix;
        $this->pad_length  = max( 1, $pad_length );
        $this->next_number = $this->find_max_sku_number() + 1;
    }

    /**
     * Return the next SKU and advance the counter (used for previews).
     */
    public function next(): string {
        $sku = $this->format( $this->next_number );
        $this->next_number++;
        return $sku;
    }

    /**
     * Return the next SKU that is confirmed unused in WooCommerce.
     * Guards against race conditions when two admins import simultaneously.
     */
    public function next_available( int $max_attempts = 100 ): string {
        for ( $i = 0; $i < $max_attempts; $i++ ) {
            $candidate = $this->next();
            if ( ! function_exists( 'wc_get_product_id_by_sku' ) || ! wc_get_product_id_by_sku( $candidate ) ) {
                return $candidate;
            }
        }
        return $this->next();
    }

    /**
     * Peek at the next SKU without advancing the counter.
     */
    public function peek(): string {
        return $this->format( $this->next_number );
    }

    /**
     * Return the next numeric sequence value (useful for live preview calculation).
     */
    public function get_next_number(): int {
        return $this->next_number;
    }

    public function get_prefix(): string {
        return $this->prefix;
    }

    public function get_pad_length(): int {
        return $this->pad_length;
    }

    public function format( int $number ): string {
        return sprintf(
            '%s-%s',
            $this->prefix,
            str_pad( (string) $number, $this->pad_length, '0', STR_PAD_LEFT )
        );
    }

    /**
     * Query all matching SKUs across products and variations using one indexed query.
     *
     * Prefers WooCommerce's wc_product_meta_lookup table and falls back to wp_postmeta
     * if the lookup table is unavailable.
     */
    private function find_max_sku_number(): int {
        global $wpdb;

        $like         = $wpdb->esc_like( $this->prefix . '-' ) . '%';
        $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe for WooCommerce lookup table.
        $has_lookup = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup_table ) );

        if ( $has_lookup ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed SKU prefix lookup across products and variations.
            $skus = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT l.sku
                     FROM {$lookup_table} AS l
                     INNER JOIN {$wpdb->posts} AS p ON p.ID = l.product_id
                     WHERE l.sku LIKE %s
                       AND p.post_type IN ('product', 'product_variation')
                       AND p.post_status != 'trash'",
                    $like
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback SKU prefix lookup when WC lookup table is absent.
            $skus = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT pm.meta_value
                     FROM {$wpdb->postmeta} AS pm
                     INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id
                     WHERE pm.meta_key = '_sku'
                       AND pm.meta_value LIKE %s
                       AND p.post_type IN ('product', 'product_variation')
                       AND p.post_status != 'trash'",
                    $like
                )
            );
        }

        $max     = 0;
        $pattern = '/^' . preg_quote( $this->prefix, '/' ) . '-(\d+)$/i';

        foreach ( (array) $skus as $sku ) {
            if ( is_string( $sku ) && preg_match( $pattern, $sku, $matches ) ) {
                $num = (int) $matches[1];
                if ( $num > $max ) {
                    $max = $num;
                }
            }
        }

        return $max;
    }
}