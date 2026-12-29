<?php
/**
 * Admin Page — controller for the Moshia import screens and AJAX endpoints.
 *
 * Logic only: markup lives in /templates, styles in assets/admin.css,
 * behaviour in assets/admin.js.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Admin_Page {

    public const MENU_SLUG      = 'moshia-bulk-import';
    public const MAX_BATCH_SIZE = 10;

    public function register_menu(): void {
        add_submenu_page(
            'woocommerce',
            __( 'Moshia Import', 'moshia-bulk-import' ),
            __( 'Moshia', 'moshia-bulk-import' ),
            'manage_woocommerce',
            self::MENU_SLUG,
            [ $this, 'render_page' ]
        );
    }

    public function enqueue_assets( string $hook_suffix ): void {
        if ( $hook_suffix !== 'woocommerce_page_' . self::MENU_SLUG ) {
            return;
        }

        wp_enqueue_style(
            'mosh-admin',
            MOSHIA_PLUGIN_URL . 'assets/admin.css',
            [],
            MOSHIA_VERSION
        );

        wp_enqueue_script(
            'mosh-admin',
            MOSHIA_PLUGIN_URL . 'assets/admin.js',
            [],
            MOSHIA_VERSION,
            true
        );
    }

    // ── Page router

    public function render_page(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You do not have permission to access this page.', 'moshia-bulk-import' ) );
        }

        $user_id       = get_current_user_id();
        $transient_key = 'mosh_parsed_' . $user_id;
        $report_key    = 'mosh_report_' . $user_id;
        $parsed_data   = get_transient( $transient_key );
        $report        = get_transient( $report_key );

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view flag; batch comes from user-scoped transient.
        $is_retry    = isset( $_GET['mosh_retry'] ) && $_GET['mosh_retry'] === '1';
        $retry_batch = $is_retry ? get_transient( 'mosh_retry_batch_' . $user_id ) : false;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice code.
        $error_code = isset( $_GET['mosh_error'] ) ? sanitize_key( (string) wp_unslash( $_GET['mosh_error'] ) ) : '';

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__( 'Moshia Bulk Import', 'moshia-bulk-import' ) . '</h1>';

        $this->render_error_notice( $error_code );

        if ( $is_retry && is_array( $retry_batch ) && ! empty( $retry_batch['product_ids'] ) ) {
            $this->render_retry_progress( $retry_batch );
        } elseif ( is_array( $report ) && ! empty( $report ) ) {
            $this->render_report( $report );
            // Keep report while remaining chunks are still importing; delete once complete.
            $remaining = get_transient( 'mosh_import_remaining_' . $user_id );
            if ( empty( $remaining ) ) {
                delete_transient( $report_key );
            }
        } elseif ( is_array( $parsed_data ) && ! empty( $parsed_data['rows'] ) ) {
            $this->render_preview( $parsed_data );
        } else {
            $queue = new Description_Queue();
            $this->render_template( 'paste-form', [
                'ai_ready'     => $queue->is_ready(),
                'settings_url' => admin_url( 'admin.php?page=' . Settings::MENU_SLUG ),
            ] );
        }

        echo '</div>';
    }

    private function render_error_notice( string $error_code ): void {
        if ( $error_code === '' ) {
            return;
        }
        $msg = match ( $error_code ) {
            'empty'      => __( 'Please paste at least one product line before parsing.', 'moshia-bulk-import' ),
            'expired'    => __( 'Your preview session expired. Please paste your product list again.', 'moshia-bulk-import' ),
            'no_api_key' => __( 'No AI API key is configured. Add one in WooCommerce > Moshia Settings first.', 'moshia-bulk-import' ),
            default      => '',
        };
        if ( $msg !== '' ) {
            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
        }
    }

    // ── View preparation

    private function render_preview( array $data ): void {
        $rows = $data['rows'];

        $sku_gen = new SKU_Generator(
            (string) get_option( 'mosh_sku_prefix', 'PAI' ),
            (int) get_option( 'mosh_sku_pad_length', 4 )
        );

        $sku_start = $sku_gen->get_next_number();
        foreach ( $rows as &$row ) {
            $row['preview_sku'] = ( $row['type'] === Parser::TYPE_PRODUCT )
                ? $sku_gen->next()
                : '';
        }
        unset( $row );

        $product_count = count( array_filter( $rows, static fn( array $r ): bool => $r['type'] === Parser::TYPE_PRODUCT ) );
        $flagged_count = count( array_filter( $rows, static fn( array $r ): bool => $r['type'] === Parser::TYPE_FLAGGED ) );

        $this->render_template( 'preview', [
            'rows'          => $rows,
            'product_count' => $product_count,
            'flagged_count' => $flagged_count,
            'clear_url'     => wp_nonce_url( $this->get_page_url() . '&mosh_action=clear', 'mosh_clear_action' ),
            'max_batch'     => self::MAX_BATCH_SIZE,
            'sku_prefix'    => $sku_gen->get_prefix(),
            'sku_pad'       => $sku_gen->get_pad_length(),
            'sku_start'     => $sku_start,
        ] );
    }

    private function render_report( array $report ): void {
        $user_id          = get_current_user_id();
        $pending          = array_values( array_map( 'intval', (array) ( $report['pending_generation'] ?? [] ) ) );
        $remaining        = get_transient( 'mosh_import_remaining_' . $user_id );
        $remaining_count  = is_array( $remaining ) ? count( $remaining ) : 0;
        $unimported_parsed = get_transient( 'mosh_parsed_' . $user_id );
        $unselected_count = ( is_array( $unimported_parsed ) && ! empty( $unimported_parsed['rows'] ) )
            ? count( array_filter(
                $unimported_parsed['rows'],
                static fn( array $r ): bool => in_array( $r['type'], [ Parser::TYPE_PRODUCT, Parser::TYPE_FLAGGED ], true )
            ) )
            : 0;

        $total_ai = count( $pending );

        if ( $total_ai > 0 || $remaining_count > 0 ) {
            $this->localize_runner_data( $pending, $remaining_count, false );
        }

        $this->render_template( 'report', [
            'report'           => $report,
            'total'            => $total_ai,
            'remaining_count'  => $remaining_count,
            'unselected_count' => $unselected_count,
            'page_url'         => $this->get_page_url(),
            'next_batch_url'   => wp_nonce_url( admin_url( 'admin-post.php?action=mosh_import_next' ), 'mosh_import_next_action' ),
            'max_batch'        => self::MAX_BATCH_SIZE,
            'drafts_url'       => admin_url( 'edit.php?post_type=product&post_status=draft' ),
            'has_as'           => Description_Queue::has_action_scheduler(),
        ] );
    }

    /** Progress screen for the "Generate AI Descriptions" bulk action. */
    private function render_retry_progress( array $batch ): void {
        $product_ids = array_values( array_map( 'intval', (array) ( $batch['product_ids'] ?? [] ) ) );
        $force       = ! empty( $batch['force'] );
        $total       = count( $product_ids );

        $this->localize_runner_data( $product_ids, 0, $force );

        echo '<h2>' . esc_html__( 'Generating AI Descriptions', 'moshia-bulk-import' ) . '</h2>';
        echo '<p class="description">' . esc_html(
            sprintf(
                /* translators: %d: number of products */
                __( 'Generating AI descriptions for %d selected product(s).', 'moshia-bulk-import' ),
                $total
            )
        ) . '</p>';

        $this->render_template( 'progress', [
            'max_batch'  => self::MAX_BATCH_SIZE,
            'total'      => $total,
            'back_url'   => admin_url( 'edit.php?post_type=product' ),
            'back_label' => __( 'Back to Products', 'moshia-bulk-import' ),
            'has_as'     => Description_Queue::has_action_scheduler(),
        ] );
    }

    /** Passes batch state, nonces, and translated labels to assets/admin.js. */
    private function localize_runner_data( array $product_ids, int $remaining_chunks, bool $force ): void {
        wp_localize_script( 'mosh-admin', 'moshData', [
            'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
            'importNonce'      => wp_create_nonce( 'mosh_import_chunk_nonce' ),
            'pollNonce'        => wp_create_nonce( 'mosh_poll_progress_nonce' ),
            'generateNonce'    => wp_create_nonce( 'mosh_generate_nonce' ),
            'queue'            => array_values( $product_ids ),
            'remainingImports' => $remaining_chunks,
            'hasAS'            => Description_Queue::has_action_scheduler(),
            'force'            => $force,
            'i18n'             => [
                'importingChunk' => __( 'Importing next batch of products…', 'moshia-bulk-import' ),
                'importRemaining' => __( 'remaining', 'moshia-bulk-import' ),
                'of'             => __( 'of', 'moshia-bulk-import' ),
                'generated'      => __( 'descriptions generated.', 'moshia-bulk-import' ),
                'failed'         => __( 'failed. Select them in the Products list and use "Generate AI Descriptions" to retry.', 'moshia-bulk-import' ),
                'quotaStop'      => __( 'Daily quota or credit limit reached. Remaining items were paused.', 'moshia-bulk-import' ),
                'generating'     => __( 'Generating…', 'moshia-bulk-import' ),
                'backgroundNote' => __( 'Running in the background. You can safely close this tab.', 'moshia-bulk-import' ),
                'retrying'       => __( 'retrying', 'moshia-bulk-import' ),
                'edit'           => __( 'Edit', 'moshia-bulk-import' ),
                'summaryTpl'     => __( 'Import complete: %1$d created, %2$d skipped, %3$d failed', 'moshia-bulk-import' ),
            ],
        ] );
    }

    /**
     * Loads templates/{name}.php with $mosh_data exposed as local variables.
     */
    public function render_template( string $mosh_template, array $mosh_data = [] ): void {
        $file = MOSHIA_PLUGIN_DIR . 'templates/' . $mosh_template . '.php';
        if ( ! is_readable( $file ) ) {
            return;
        }
        extract( $mosh_data, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
        include $file;
    }

    // ── Form handlers

    public function handle_parse(): void {
        check_admin_referer( 'mosh_parse_action', 'mosh_parse_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'moshia-bulk-import' ) );
        }

        $raw_text = isset( $_POST['mosh_raw_text'] )
            ? sanitize_textarea_field( wp_unslash( (string) $_POST['mosh_raw_text'] ) )
            : '';

        if ( $raw_text === '' ) {
            wp_safe_redirect( add_query_arg( 'mosh_error', 'empty', $this->get_page_url() ) );
            exit;
        }

        $parser = new Parser();
        $rows   = $parser->parse( $raw_text );

        $user_id = get_current_user_id();
        set_transient( 'mosh_parsed_' . $user_id, [ 'rows' => $rows, 'raw_text' => $raw_text ], 30 * MINUTE_IN_SECONDS );
        delete_transient( 'mosh_import_remaining_' . $user_id );
        delete_transient( 'mosh_report_' . $user_id );

        wp_safe_redirect( $this->get_page_url() );
        exit;
    }

    public function handle_import(): void {
        check_admin_referer( 'mosh_import_action', 'mosh_import_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'moshia-bulk-import' ) );
        }

        $user_id       = get_current_user_id();
        $transient_key = 'mosh_parsed_' . $user_id;
        $parsed_data   = get_transient( $transient_key );

        if ( empty( $parsed_data ) || ! is_array( $parsed_data ) || empty( $parsed_data['rows'] ) ) {
            wp_safe_redirect( add_query_arg( 'mosh_error', 'expired', $this->get_page_url() ) );
            exit;
        }

        $rows               = $parsed_data['rows'];
        $selected           = isset( $_POST['mosh_selected'] ) && is_array( $_POST['mosh_selected'] )
            ? array_map( 'intval', $_POST['mosh_selected'] ) : [];
        $edited_names       = isset( $_POST['mosh_name'] ) && is_array( $_POST['mosh_name'] )
            ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mosh_name'] ) ) : [];
        $edited_variants    = isset( $_POST['mosh_variant'] ) && is_array( $_POST['mosh_variant'] )
            ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mosh_variant'] ) ) : [];
        $edited_prices      = isset( $_POST['mosh_price'] ) && is_array( $_POST['mosh_price'] )
            ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mosh_price'] ) ) : [];
        $edited_sale_prices = isset( $_POST['mosh_sale_price'] ) && is_array( $_POST['mosh_sale_price'] )
            ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mosh_sale_price'] ) ) : [];

        $report = [
            'created'            => 0,
            'failed'             => 0,
            'skipped'            => 0,
            'rows'               => [],
            'pending_generation' => [],
        ];

        $selected_items = [];
        $unselected_rows = [];

        foreach ( $rows as $index => $row ) {
            if ( ! in_array( $index, $selected, true ) ) {
                if ( in_array( $row['type'], [ Parser::TYPE_PRODUCT, Parser::TYPE_FLAGGED ], true ) ) {
                    $report['rows'][] = [
                        'line_number'   => $row['line_number'],
                        'name'          => $row['name'],
                        'sku'           => '',
                        'outcome'       => 'skipped',
                        'reason_code'   => 'not_selected',
                        'reason_detail' => '',
                        'product_id'    => 0,
                    ];
                    $report['skipped']++;
                    $unselected_rows[] = $row;
                }
                continue;
            }

            $selected_items[] = [
                'line_number' => (int) $row['line_number'],
                'name'        => (string) ( $edited_names[ $index ]       ?? $row['name'] ),
                'variant'     => (string) ( $edited_variants[ $index ]    ?? $row['variant'] ),
                'price'       => (string) ( $edited_prices[ $index ]      ?? $row['price'] ),
                'sale_price'  => (string) ( $edited_sale_prices[ $index ] ?? ( $row['sale_price'] ?? '' ) ),
            ];
        }

        // Hard cap: only import up to MAX_BATCH_SIZE (10) products; skip the rest.
        $first_chunk = array_slice( $selected_items, 0, self::MAX_BATCH_SIZE );
        $overflow    = array_slice( $selected_items, self::MAX_BATCH_SIZE );

        $chunk_result = $this->import_items_chunk( $first_chunk );

        $report['created']           += $chunk_result['created'];
        $report['failed']            += $chunk_result['failed'];
        $report['rows']               = array_merge( $report['rows'], $chunk_result['rows'] );
        $report['pending_generation'] = $chunk_result['queued_ids'];

        foreach ( $overflow as $skipped_item ) {
            $report['rows'][] = [
                'line_number'   => $skipped_item['line_number'],
                'name'          => $skipped_item['name'],
                'sku'           => '',
                'outcome'       => 'skipped',
                'reason_code'   => 'over_batch_limit',
                'reason_detail' => (string) self::MAX_BATCH_SIZE,
                'product_id'    => 0,
            ];
            $report['skipped']++;
        }

        delete_transient( $transient_key );
        delete_transient( 'mosh_import_remaining_' . $user_id );

        set_transient( 'mosh_report_' . $user_id, $report, HOUR_IN_SECONDS );
        $this->persist_report( $report );

        wp_safe_redirect( $this->get_page_url() );
        exit;
    }

    /**
     * Non-JS fallback handler for importing the next chunk of remaining selected rows.
     */
    public function handle_import_next(): void {
        check_admin_referer( 'mosh_import_next_action' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'moshia-bulk-import' ) );
        }

        $this->process_next_remaining_chunk();

        wp_safe_redirect( $this->get_page_url() );
        exit;
    }

    /**
     * AJAX handler — auto-continues importing remaining selected products in chunks of 10.
     */
    public function handle_import_chunk(): void {
        check_ajax_referer( 'mosh_import_chunk_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'moshia-bulk-import' ) ] );
        }

        $result = $this->process_next_remaining_chunk();

        $formatted_rows = [];
        foreach ( $result['chunk']['rows'] as $row ) {
            $formatted_rows[] = [
                'line_number' => (int) $row['line_number'],
                'name'        => (string) $row['name'],
                'sku'         => (string) $row['sku'],
                'outcome'     => (string) $row['outcome'],
                'outcome_lbl' => self::format_outcome_label( (string) $row['outcome'] ),
                'reason_lbl'  => self::format_reason_label( (string) $row['reason_code'], (string) $row['reason_detail'] ),
                'edit_url'    => ! empty( $row['product_id'] ) ? (string) get_edit_post_link( (int) $row['product_id'] ) : '',
            ];
        }

        wp_send_json_success( [
            'rows'       => $formatted_rows,
            'created'    => $result['report']['created'],
            'failed'     => $result['report']['failed'],
            'skipped'    => $result['report']['skipped'],
            'queued_ids' => $result['chunk']['queued_ids'],
            'remaining'  => $result['remaining_count'],
        ] );
    }

    /**
     * AJAX handler — polls live AI progress for a batch of product IDs.
     * Works alongside Action Scheduler (tab-safe background runner).
     */
    public function handle_poll_progress(): void {
        check_ajax_referer( 'mosh_poll_progress_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'moshia-bulk-import' ) ] );
        }

        $raw_ids = isset( $_POST['product_ids'] ) && is_array( $_POST['product_ids'] )
            ? array_map( 'intval', $_POST['product_ids'] )
            : [];
        $product_ids = array_values( array_filter( $raw_ids, static fn( int $id ): bool => $id > 0 ) );

        if ( empty( $product_ids ) ) {
            wp_send_json_success( [
                'total'     => 0,
                'done'      => 0,
                'failed'    => 0,
                'queued'    => 0,
                'retrying'  => 0,
                'completed' => 0,
                'finished'  => true,
                'quota_hit' => false,
            ] );
        }

        $queue  = new Description_Queue();
        $status = $queue->get_batch_status( $product_ids );

        wp_send_json_success( $status );
    }

    /**
     * AJAX fallback handler — processes one queued product when Action Scheduler
     * is unavailable or WP-Cron is inactive on a local/staging site.
     * Protected by Description_Queue's per-product lock so it can never double-run.
     */
    public function handle_generate_one(): void {
        check_ajax_referer( 'mosh_generate_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'moshia-bulk-import' ) ] );
        }

        $product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
        $force      = ! empty( $_POST['force'] ) && (string) $_POST['force'] === '1';

        if ( $product_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Invalid product ID.', 'moshia-bulk-import' ), 'product_id' => 0 ] );
        }

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            wp_send_json_error( [ 'message' => __( 'Product not found.', 'moshia-bulk-import' ), 'product_id' => $product_id ] );
        }

        // Only allow generating products that were explicitly queued by Moshia.
        $current_status = (string) get_post_meta( $product_id, '_mosh_ai_status', true );
        if ( ! in_array( $current_status, [ 'queued', 'retrying', 'done' ], true ) ) {
            wp_send_json_error( [ 'message' => __( 'Product is not queued for generation.', 'moshia-bulk-import' ), 'product_id' => $product_id ] );
        }

        $force_meta = (string) get_post_meta( $product_id, '_mosh_ai_force', true ) === '1';
        $queue      = new Description_Queue();
        $item       = Description_Queue::build_item_from_product( $product );
        $context    = Prompt_Builder::context_from_options();
        $result     = $queue->generate_one( $product_id, $item, $context, $force || $force_meta );

        if ( $result['status'] === 'failed' && $result['error_code'] === 'quota_daily' ) {
            $batch_ids = isset( $_POST['batch_ids'] ) && is_array( $_POST['batch_ids'] )
                ? array_map( 'intval', $_POST['batch_ids'] )
                : [ $product_id ];
            $queue->fail_remaining_for_quota( $batch_ids, $product_id, $result['error'] );
        }

        wp_send_json_success( array_merge( $result, [ 'product_id' => $product_id ] ) );
    }

    // ── Chunk execution helpers

    /**
     * Pop the next chunk of up to MAX_BATCH_SIZE items from mosh_import_remaining_{user},
     * create the WooCommerce products, schedule AI jobs, and update the stored report.
     *
     * @return array{ chunk: array, report: array, remaining_count: int }
     */
    private function process_next_remaining_chunk(): array {
        $user_id   = get_current_user_id();
        $remaining = get_transient( 'mosh_import_remaining_' . $user_id );
        $report    = get_transient( 'mosh_report_' . $user_id );

        if ( ! is_array( $report ) ) {
            $report = [
                'created'            => 0,
                'failed'             => 0,
                'skipped'            => 0,
                'rows'               => [],
                'pending_generation' => [],
            ];
        }

        if ( ! is_array( $remaining ) || empty( $remaining ) ) {
            delete_transient( 'mosh_import_remaining_' . $user_id );
            return [
                'chunk'           => [ 'created' => 0, 'failed' => 0, 'rows' => [], 'queued_ids' => [] ],
                'report'          => $report,
                'remaining_count' => 0,
            ];
        }

        $next_chunk = array_slice( $remaining, 0, self::MAX_BATCH_SIZE );
        $rest       = array_slice( $remaining, self::MAX_BATCH_SIZE );

        $chunk_result = $this->import_items_chunk( $next_chunk );

        $report['created']           += $chunk_result['created'];
        $report['failed']            += $chunk_result['failed'];
        $report['rows']               = array_merge( $report['rows'], $chunk_result['rows'] );
        $report['pending_generation'] = array_values( array_unique( array_merge(
            (array) ( $report['pending_generation'] ?? [] ),
            $chunk_result['queued_ids']
        ) ) );

        if ( ! empty( $rest ) ) {
            set_transient( 'mosh_import_remaining_' . $user_id, $rest, HOUR_IN_SECONDS );
        } else {
            delete_transient( 'mosh_import_remaining_' . $user_id );
        }

        set_transient( 'mosh_report_' . $user_id, $report, HOUR_IN_SECONDS );

        return [
            'chunk'           => $chunk_result,
            'report'          => $report,
            'remaining_count' => count( $rest ),
        ];
    }

    /**
     * Create WooCommerce draft products for one chunk of items and schedule AI jobs.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{ created: int, failed: int, rows: array, queued_ids: int[] }
     */
    private function import_items_chunk( array $items ): array {
        $sku_gen = new SKU_Generator(
            (string) get_option( 'mosh_sku_prefix', 'PAI' ),
            (int) get_option( 'mosh_sku_pad_length', 4 )
        );

        $queue       = new Description_Queue();
        $queue_ready = $queue->is_ready();

        $created    = 0;
        $failed     = 0;
        $rows       = [];
        $created_ids = [];

        foreach ( $items as $item ) {
            $line_number    = (int) ( $item['line_number'] ?? 0 );
            $name           = trim( (string) ( $item['name'] ?? '' ) );
            $variant        = trim( (string) ( $item['variant'] ?? '' ) );
            $raw_price      = trim( (string) ( $item['price'] ?? '' ) );
            $raw_sale_price = trim( (string) ( $item['sale_price'] ?? '' ) );

            if ( $name === '' ) {
                $rows[] = [
                    'line_number'   => $line_number,
                    'name'          => '(empty)',
                    'sku'           => '',
                    'outcome'       => 'failed',
                    'reason_code'   => 'empty_name',
                    'reason_detail' => '',
                    'product_id'    => 0,
                ];
                $failed++;
                continue;
            }

            // B14: accept formatted prices ("₦9,500", "45k", "1.299,00") edited in preview.
            $price = Parser::normalize_price( $raw_price );
            if ( $price === null ) {
                $rows[] = [
                    'line_number'   => $line_number,
                    'name'          => $name,
                    'sku'           => '',
                    'outcome'       => 'failed',
                    'reason_code'   => 'invalid_price',
                    'reason_detail' => $raw_price,
                    'product_id'    => 0,
                ];
                $failed++;
                continue;
            }

            $sale_price = '';
            if ( $raw_sale_price !== '' ) {
                $norm_sale = Parser::normalize_price( $raw_sale_price );
                if ( $norm_sale === null || (float) $norm_sale >= (float) $price ) {
                    $rows[] = [
                        'line_number'   => $line_number,
                        'name'          => $name,
                        'sku'           => '',
                        'outcome'       => 'failed',
                        'reason_code'   => 'invalid_sale_price',
                        'reason_detail' => $raw_sale_price,
                        'product_id'    => 0,
                    ];
                    $failed++;
                    continue;
                }
                $sale_price = $norm_sale;
            }

            $sku    = $sku_gen->next_available();
            $result = $this->create_wc_product( $name, $variant, $price, $sale_price, $sku );

            if ( is_wp_error( $result ) ) {
                $rows[] = [
                    'line_number'   => $line_number,
                    'name'          => $name,
                    'sku'           => $sku,
                    'outcome'       => 'failed',
                    'reason_code'   => 'wc_error',
                    'reason_detail' => $result->get_error_message(),
                    'product_id'    => 0,
                ];
                $failed++;
                continue;
            }

            $product_id = (int) $result;
            update_post_meta( $product_id, '_mosh_ai_status', 'queued' );
            update_post_meta( $product_id, '_mosh_ai_known', 'pending' );

            if ( $queue_ready ) {
                $created_ids[] = $product_id;
            }

            $rows[] = [
                'line_number'   => $line_number,
                'name'          => $name,
                'sku'           => $sku,
                'outcome'       => 'created',
                'reason_code'   => $queue_ready ? 'ai_queued' : 'ai_unconfigured',
                'reason_detail' => '',
                'product_id'    => $product_id,
            ];
            $created++;
        }

        if ( $queue_ready && ! empty( $created_ids ) ) {
            $queue->schedule_batch( $created_ids, false );
        }

        return [
            'created'    => $created,
            'failed'     => $failed,
            'rows'       => $rows,
            'queued_ids' => $created_ids,
        ];
    }

    // ── Utilities & label formatters

    public static function format_outcome_label( string $outcome ): string {
        return match ( strtolower( $outcome ) ) {
            'created' => __( 'Created', 'moshia-bulk-import' ),
            'failed'  => __( 'Failed', 'moshia-bulk-import' ),
            default   => __( 'Skipped', 'moshia-bulk-import' ),
        };
    }

    public static function format_reason_label( string $code, string $detail = '' ): string {
        return match ( $code ) {
            'ai_queued'          => __( 'Queued for AI description', 'moshia-bulk-import' ),
            'ai_unconfigured'    => __( 'Draft created (configure an AI API key to generate descriptions)', 'moshia-bulk-import' ),
            'not_selected'       => __( 'Not selected', 'moshia-bulk-import' ),
            'over_batch_limit'   => sprintf(
                /* translators: %s: maximum products per batch */
                __( 'Over the limit of %s per batch. Import these in the next batch.', 'moshia-bulk-import' ),
                $detail
            ),
            'empty_name'         => __( 'Product name is empty', 'moshia-bulk-import' ),
            'invalid_price'      => sprintf(
                /* translators: %s: raw price value entered */
                __( 'Price could not be parsed: "%s"', 'moshia-bulk-import' ),
                $detail
            ),
            'invalid_sale_price' => sprintf(
                /* translators: %s: raw sale price value entered */
                __( 'Sale price must be valid and lower than regular price: "%s"', 'moshia-bulk-import' ),
                $detail
            ),
            'wc_error'           => $detail,
            default              => $detail,
        };
    }

    private function create_wc_product(
        string $name,
        string $variant,
        string $price,
        string $sale_price,
        string $sku
    ): int|\WP_Error {
        try {
            $product = new \WC_Product_Simple();
            $product->set_name( $name );
            $product->set_regular_price( $price );
            if ( $sale_price !== '' ) {
                $product->set_sale_price( $sale_price );
            }
            $product->set_sku( $sku );
            $product->set_status( 'draft' );

            if ( $variant !== '' ) {
                $attribute = new \WC_Product_Attribute();
                // Language-independent attribute key fixes B16 across admin locales.
                $attribute->set_name( Description_Queue::VARIANT_ATTR_KEY );
                $attribute->set_options( [ $variant ] );
                $attribute->set_visible( true );
                $product->set_attributes( [ $attribute ] );
                $product->set_short_description( $name . ' — ' . $variant );
            }

            $product_id = $product->save();

            if ( ! $product_id ) {
                return new \WP_Error( 'mosh_save_failed', __( 'Product save returned no ID.', 'moshia-bulk-import' ) );
            }

            wp_set_object_terms( $product_id, 'needs-review', 'product_tag', true );

            return (int) $product_id;
        } catch ( \Exception $e ) {
            return new \WP_Error( 'mosh_exception', $e->getMessage() );
        }
    }

    private function persist_report( array $report ): void {
        $key     = 'mosh_import_history_' . get_current_user_id();
        $history = get_option( $key, [] );
        if ( ! is_array( $history ) ) {
            $history = [];
        }
        $report['timestamp'] = current_time( 'mysql' );
        array_unshift( $history, $report );
        update_option( $key, array_slice( $history, 0, 10 ), false );
    }

    public function maybe_clear_data(): void {
        if (
            isset( $_GET['mosh_action'] ) &&
            $_GET['mosh_action'] === 'clear' &&
            current_user_can( 'manage_woocommerce' )
        ) {
            check_admin_referer( 'mosh_clear_action' );
            $user_id = get_current_user_id();
            delete_transient( 'mosh_parsed_' . $user_id );
            delete_transient( 'mosh_report_' . $user_id );
            delete_transient( 'mosh_import_remaining_' . $user_id );
            delete_transient( 'mosh_retry_batch_' . $user_id );
            wp_safe_redirect( $this->get_page_url() );
            exit;
        }
    }

    private function get_page_url(): string {
        return admin_url( 'admin.php?page=' . self::MENU_SLUG );
    }
}