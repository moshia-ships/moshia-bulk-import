<?php
/**
 * Status Column — shows AI description status and uncertain-fact hints in the Products list,
 * and handles the "Generate AI Descriptions" bulk action (with real regeneration).
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Status_Column {

    public function register(): void {
        add_filter( 'manage_edit-product_columns',        [ $this, 'add_column' ] );
        add_action( 'manage_product_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
        add_action( 'admin_enqueue_scripts',              [ $this, 'enqueue_styles' ] );
        add_filter( 'bulk_actions-edit-product',          [ $this, 'register_bulk_action' ] );
        add_filter( 'handle_bulk_actions-edit-product',   [ $this, 'handle_bulk_action' ], 10, 3 );
    }

    /** Loads admin.css on the Products list so the status column keeps a fixed width. */
    public function enqueue_styles( string $hook_suffix ): void {
        if ( $hook_suffix !== 'edit.php' ) {
            return;
        }

        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'edit-product' ) {
            return;
        }

        wp_enqueue_style(
            'mosh-admin',
            MOSHIA_PLUGIN_URL . 'assets/admin.css',
            [],
            MOSHIA_VERSION
        );
    }

    public function add_column( array $columns ): array {
        $columns['mosh_ai_status'] = __( 'AI Status', 'moshia-bulk-import' );
        return $columns;
    }

    public function render_column( string $column, int $post_id ): void {
        if ( $column !== 'mosh_ai_status' ) {
            return;
        }

        $status    = (string) get_post_meta( $post_id, '_mosh_ai_status', true );
        $known     = (string) get_post_meta( $post_id, '_mosh_ai_known', true );
        $uncertain = get_post_meta( $post_id, '_mosh_ai_uncertain', true );

        switch ( $status ) {
            case 'queued':
                echo '<span class="mosh-status-text">' . esc_html__( 'Queued', 'moshia-bulk-import' ) . '</span>';
                break;

            case 'retrying':
                echo '<span class="mosh-status-text">' . esc_html__( 'Retrying', 'moshia-bulk-import' ) . '</span>';
                break;

            case 'done':
                if ( $known === 'no' ) {
                    echo '<span class="mosh-badge mosh-badge-warning">' . esc_html__( 'Generic, please verify', 'moshia-bulk-import' ) . '</span>';
                } else {
                    echo '<span class="mosh-badge mosh-badge-ok">' . esc_html__( 'Done', 'moshia-bulk-import' ) . '</span>';
                }

                if ( is_array( $uncertain ) && ! empty( $uncertain ) ) {
                    $tooltip = implode( '; ', array_map( 'strval', $uncertain ) );
                    printf(
                        '<div class="mosh-uncertain-hint" title="%s">%s</div>',
                        esc_attr( $tooltip ),
                        esc_html(
                            sprintf(
                                /* translators: %d: number of facts the AI marked as uncertain */
                                __( 'Verify %d uncertain fact(s)', 'moshia-bulk-import' ),
                                count( $uncertain )
                            )
                        )
                    );
                }
                break;

            case 'failed':
                $error = (string) get_post_meta( $post_id, '_mosh_ai_error', true );
                echo '<span class="mosh-status-error">' . esc_html(
                    sprintf(
                        /* translators: %s: error description */
                        __( 'Failed: %s', 'moshia-bulk-import' ),
                        $error
                    )
                ) . '</span>';
                break;

            default:
                echo '—';
        }
    }

    /** Adds "Generate AI Descriptions" to the bulk actions dropdown. */
    public function register_bulk_action( array $actions ): array {
        $actions['mosh_generate_descriptions'] = __( 'Generate AI Descriptions', 'moshia-bulk-import' );
        return $actions;
    }

    /**
     * Handles the bulk action POST.
     * Schedules background regeneration (force=true so finished products genuinely refresh)
     * and redirects to the Moshia progress screen.
     */
    public function handle_bulk_action( string $redirect_to, string $action, array $product_ids ): string {
        if ( $action !== 'mosh_generate_descriptions' ) {
            return $redirect_to;
        }

        if ( ! current_user_can( 'manage_woocommerce' ) || empty( $product_ids ) ) {
            return $redirect_to;
        }

        $valid_ids = [];
        foreach ( $product_ids as $raw_id ) {
            $product_id = (int) $raw_id;
            if ( $product_id > 0 && wc_get_product( $product_id ) ) {
                $valid_ids[] = $product_id;
            }
        }

        if ( empty( $valid_ids ) ) {
            return $redirect_to;
        }

        $queue = new Description_Queue();
        if ( ! $queue->is_ready() ) {
            return add_query_arg( 'mosh_error', 'no_api_key', admin_url( 'admin.php?page=' . Admin_Page::MENU_SLUG ) );
        }

        // force=true fixes B21 so already-done products genuinely regenerate.
        $queue->schedule_batch( $valid_ids, true );

        set_transient(
            'mosh_retry_batch_' . get_current_user_id(),
            [
                'product_ids' => $valid_ids,
                'force'       => true,
            ],
            HOUR_IN_SECONDS
        );

        return admin_url( 'admin.php?page=' . Admin_Page::MENU_SLUG . '&mosh_retry=1' );
    }
}