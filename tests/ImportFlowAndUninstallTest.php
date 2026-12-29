<?php
/**
 * End-to-end integration tests for chunked bulk import, formatted price edits,
 * sale prices, Status_Column bulk action, plugin headers, and uninstall cleanup
 * (bugs B4, B11, B13, B14, B16, B21, B23, B24, B28, B29, D4).
 *
 * @package Moshia
 */

declare( strict_types = 1 );

use Moshia\Admin_Page;
use Moshia\Description_Queue;
use Moshia\Status_Column;

final class ImportFlowAndUninstallTest extends Moshia_Base_TestCase {

    protected function setUp(): void {
        Moshia_Test_State::reset();
        $_POST = [];
        $_GET  = [];
    }

    public function testB13B14B4B16ChunkedBulkImportOf15ProductsPreservesEverything(): void {
        update_option( 'mosh_ai_provider', 'gemini' );
        update_option( 'mosh_gemini_api_key', 'AIza-live' );

        // Build 15 product lines (> MAX_BATCH_SIZE of 10), including a sale pair and a k-shorthand price.
        $lines = [
            'Jollof Rice Mix was ₦5,000 now ₦3,500',
            'Indomie Chicken 70g carton ₦45k',
        ];
        for ( $i = 3; $i <= 15; $i++ ) {
            $lines[] = "Product Item {$i} 500ml — ₦" . ( $i * 1000 );
        }

        $admin = new Admin_Page();

        // Step 1: Parse
        $_POST = [ 'mosh_raw_text' => implode( "\n", $lines ) ];
        try {
            $admin->handle_parse();
        } catch ( Moshia_Redirect_Exception $e ) {
            $this->assertStringContainsString( 'page=moshia-bulk-import', $e->location );
        }

        $parsed = get_transient( 'mosh_parsed_1' );
        $this->assertCount( 15, $parsed['rows'] );

        // Step 2: Import all 15 selected, editing item #2's price in formatted style "₦9,500" (B14).
        $_POST = [
            'mosh_selected'   => range( 0, 14 ),
            'mosh_price'      => [ 1 => '₦9,500' ],
            'mosh_sale_price' => [ 0 => '₦3,500' ],
        ];

        try {
            $admin->handle_import();
        } catch ( Moshia_Redirect_Exception $e ) {
            $this->assertStringContainsString( 'page=moshia-bulk-import', $e->location );
        }

        // Strict 10-product cap: first 10 created, rows 11–15 skipped with over_batch_limit.
        $report    = get_transient( 'mosh_report_1' );
        $remaining = get_transient( 'mosh_import_remaining_1' );
        $this->assertSame( 10, $report['created'] );
        $this->assertSame( 5, $report['skipped'] );
        $this->assertSame( 0, $report['failed'] );
        $this->assertFalse( $remaining );
        $this->assertCount( 10, Moshia_Test_State::$products );
        $this->assertCount( 10, Moshia_Test_State::$scheduled_actions );

        // Verify product #1 has regular + sale price (B4) and product #2 accepted "₦9,500" (B14) + fixed 'variant' key (B16).
        $p1 = wc_get_product( (int) $report['rows'][0]['product_id'] );
        $this->assertSame( '5000.00', $p1->get_regular_price() );
        $this->assertSame( '3500.00', $p1->get_sale_price() );
        $this->assertSame( 'PAI-0001', $p1->get_sku() );

        $p2 = wc_get_product( (int) $report['rows'][1]['product_id'] );
        $this->assertSame( '9500.00', $p2->get_regular_price() );
        $this->assertSame( 'PAI-0002', $p2->get_sku() );
        $this->assertSame( Description_Queue::VARIANT_ATTR_KEY, $p2->get_attributes()[0]->get_name() );
        $this->assertSame( '70g', Description_Queue::build_item_from_product( $p2 )['variant'] );

        // Report uses canonical outcome & reason codes (B23), including over_batch_limit for rows 11–15.
        $this->assertSame( 'created', $report['rows'][0]['outcome'] );
        $this->assertSame( 'ai_queued', $report['rows'][0]['reason_code'] );
        $this->assertSame( 'skipped', $report['rows'][10]['outcome'] );
        $this->assertSame( 'over_batch_limit', $report['rows'][10]['reason_code'] );
        $this->assertStringContainsString( '10 per batch', Admin_Page::format_reason_label( 'over_batch_limit', '10' ) );
    }

    public function testStatusColumnBulkActionAndUncertainHint(): void {
        update_option( 'mosh_ai_provider', 'gemini' );
        update_option( 'mosh_gemini_api_key', 'AIza-live' );

        $p = new WC_Product_Simple();
        $p->set_name( 'Mystery Item' );
        $p->set_regular_price( '1500.00' );
        $pid = $p->save();

        update_post_meta( $pid, '_mosh_ai_status', 'done' );
        update_post_meta( $pid, '_mosh_ai_known', 'no' );
        update_post_meta( $pid, '_mosh_ai_uncertain', [ 'Country of origin', 'Material composition' ] );

        $col = new Status_Column();

        ob_start();
        $col->render_column( 'mosh_ai_status', $pid );
        $html = (string) ob_get_clean();

        $this->assertStringContainsString( 'Generic, please verify', $html );
        $this->assertStringContainsString( 'Verify 2 uncertain fact(s)', $html );
        $this->assertStringContainsString( 'Country of origin; Material composition', $html );

        // Bulk action schedules force=true regeneration even though product was 'done' (B21).
        $redirect = $col->handle_bulk_action( 'edit.php', 'mosh_generate_descriptions', [ $pid ] );
        $this->assertStringContainsString( 'mosh_retry=1', $redirect );
        $this->assertSame( 'queued', get_post_meta( $pid, '_mosh_ai_status', true ) );
        $this->assertSame( '1', get_post_meta( $pid, '_mosh_ai_force', true ) );
        $this->assertCount( 1, Moshia_Test_State::$scheduled_actions );
        $this->assertTrue( Moshia_Test_State::$scheduled_actions[0]['args']['force'] );
    }

    public function testB28B29HeadersAndD4UninstallCleanup(): void {
        $main_file = (string) file_get_contents( MOSHIA_PLUGIN_DIR . 'moshia-bulk-import.php' );
        $this->assertStringContainsString( 'Version: ' . MOSHIA_VERSION, $main_file );
        $this->assertStringContainsString( 'Requires Plugins: woocommerce', $main_file );
        $this->assertStringContainsString( 'WC tested up to: 11.4', $main_file );

        // Seed options, transients, scheduled actions, and product + Moshia meta.
        update_option( 'mosh_gemini_api_key', 'AIza-secret' );
        update_option( 'mosh_model_gemini', 'gemini-3.5-flash-lite' );
        update_option( 'mosh_model_claude', 'claude-haiku-5-5' );
        update_option( 'mosh_db_version', '1.1.1' );
        update_option( 'mosh_import_history_1', [ [ 'created' => 1 ] ] );
        set_transient( 'mosh_parsed_1', [ 'rows' => [] ], 60 );

        $p = new WC_Product_Simple();
        $p->set_name( 'Keep Me' );
        $p->set_sku( 'PAI-0001' );
        $pid = $p->save();
        update_post_meta( $pid, '_mosh_ai_status', 'done' );
        update_post_meta( $pid, '_mosh_ai_uncertain', [ 'Weight' ] );
        update_post_meta( $pid, '_mosh_brand', 'Acme' );

        as_schedule_single_action( time() + 10, Description_Queue::AS_HOOK, [ 'product_id' => $pid ], Description_Queue::AS_GROUP );

        if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
            define( 'WP_UNINSTALL_PLUGIN', 'moshia-bulk-import/moshia-bulk-import.php' );
        }
        require MOSHIA_PLUGIN_DIR . 'uninstall.php';

        /** @var Moshia_SQLite_WPDB $wpdb */
        $wpdb = $GLOBALS['wpdb'];

        $this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'mosh_%' OR option_name LIKE '_transient_mosh_%'" ) );
        $this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '_mosh_%'" ) );
        // Product itself and its _sku must remain untouched!
        $this->assertSame( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_posts' ) );
        $this->assertSame( 'PAI-0001', (string) $wpdb->get_var( "SELECT meta_value FROM wp_postmeta WHERE meta_key = '_sku'" ) );
        $this->assertCount( 0, Moshia_Test_State::$scheduled_actions );
    }

    public function testAllAdminTemplatesAndSettingsRenderCleanly(): void {
        $admin = new Admin_Page();

        // 1a. Paste form WITHOUT API key -> shows first-run onboarding banner.
        ob_start();
        $admin->render_page();
        $paste_no_key = (string) ob_get_clean();
        $this->assertStringContainsString( 'mosh-raw-text', $paste_no_key );
        $this->assertStringContainsString( 'mosh-onboarding-notice', $paste_no_key );

        // 1b. Paste form WITH API key -> onboarding banner disappears automatically.
        update_option( 'mosh_gemini_api_key', 'AIza-live' );
        ob_start();
        $admin->render_page();
        $paste_with_key = (string) ob_get_clean();
        $this->assertStringNotContainsString( 'mosh-onboarding-notice', $paste_with_key );

        // 2. Preview screen (verifies B15 ready-only button count and B4 sale price column)
        $parser = new \Moshia\Parser();
        $rows   = $parser->parse( "DRINKS\nHeineken 600ml — ₦1,200\nJollof Rice was ₦5,000 now ₦3,500\nNike Air Max 270" );
        set_transient( 'mosh_parsed_1', [ 'rows' => $rows, 'raw_text' => '' ] );
        ob_start();
        $admin->render_page();
        $preview_html = (string) ob_get_clean();
        $this->assertStringContainsString( 'mosh-preview-table', $preview_html );
        $this->assertStringContainsString( 'data-max-batch="10"', $preview_html );
        $this->assertStringContainsString( 'Import 2 Products as Drafts', $preview_html );
        $this->assertStringContainsString( 'mosh_sale_price', $preview_html );

        // 3. Report screen
        set_transient( 'mosh_report_1', [
            'created'            => 1,
            'skipped'            => 1,
            'failed'             => 1,
            'pending_generation' => [ 101 ],
            'rows'               => [
                [ 'line_number' => 1, 'name' => 'Item A', 'sku' => 'PAI-0001', 'outcome' => 'created', 'reason_code' => 'ai_queued', 'reason_detail' => '', 'product_id' => 101 ],
                [ 'line_number' => 2, 'name' => 'Item B', 'sku' => '', 'outcome' => 'skipped', 'reason_code' => 'over_batch_limit', 'reason_detail' => '10', 'product_id' => 0 ],
                [ 'line_number' => 3, 'name' => 'Item C', 'sku' => '', 'outcome' => 'failed', 'reason_code' => 'invalid_price', 'reason_detail' => 'abc', 'product_id' => 0 ],
            ],
        ] );
        ob_start();
        $admin->render_page();
        $report_html = (string) ob_get_clean();
        $this->assertStringContainsString( 'mosh-report-tbody', $report_html );
        $this->assertStringContainsString( 'mosh-ai-progress', $report_html );

        // 4. Retry progress screen
        $_GET['mosh_retry'] = '1';
        set_transient( 'mosh_retry_batch_1', [ 'product_ids' => [ 101, 102 ], 'force' => true ] );
        ob_start();
        $admin->render_page();
        $retry_html = (string) ob_get_clean();
        $this->assertStringContainsString( 'Action Scheduler', $retry_html );

        // 5. Settings screen + all field renderers including Test API Connection
        $settings = new \Moshia\Settings();
        ob_start();
        $settings->render_page();
        $settings->render_prefix_field();
        $settings->render_pad_length_field();
        $settings->render_provider_field();
        $settings->render_provider_model_field( 'gemini' );
        $settings->render_provider_model_field( 'openai' );
        $settings->render_provider_model_field( 'claude' );
        $settings->render_thinking_field();
        $settings->render_gemini_key_field();
        $settings->render_openai_key_field();
        $settings->render_anthropic_key_field();
        $settings->render_test_connection_field();
        $settings->render_industry_field();
        $settings->render_tone_field();
        $settings->render_desc_length_field();
        $settings_html = (string) ob_get_clean();
        $this->assertStringContainsString( 'gemini-3.5-flash-lite', $settings_html );
        $this->assertStringContainsString( 'gpt-5-mini', $settings_html );
        $this->assertStringContainsString( 'claude-haiku-5-5', $settings_html );
        $this->assertStringContainsString( 'mosh-test-connection', $settings_html );
    }
}
