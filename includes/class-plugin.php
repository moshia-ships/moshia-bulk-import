<?php
/**
 * Plugin — central hook wiring.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Plugin {

    public function init(): void {
        Settings::maybe_migrate();

        $admin_page = new Admin_Page();
        add_action( 'admin_menu',                  [ $admin_page, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts',       [ $admin_page, 'enqueue_assets' ] );
        add_action( 'admin_post_mosh_parse',       [ $admin_page, 'handle_parse' ] );
        add_action( 'admin_post_mosh_import',      [ $admin_page, 'handle_import' ] );
        add_action( 'admin_post_mosh_import_next', [ $admin_page, 'handle_import_next' ] );
        add_action( 'admin_init',                  [ $admin_page, 'maybe_clear_data' ] );

        // AJAX endpoints (logged-in WooCommerce managers only).
        add_action( 'wp_ajax_mosh_import_chunk',  [ $admin_page, 'handle_import_chunk' ] );
        add_action( 'wp_ajax_mosh_poll_progress', [ $admin_page, 'handle_poll_progress' ] );
        add_action( 'wp_ajax_mosh_generate_one',  [ $admin_page, 'handle_generate_one' ] );

        // Background AI description worker (WooCommerce Action Scheduler).
        $queue = new Description_Queue();
        add_action( Description_Queue::AS_HOOK, [ $queue, 'process_scheduled_action' ], 10, 2 );

        $settings = new Settings();
        add_action( 'admin_menu',                   [ $settings, 'register_menu' ] );
        add_action( 'admin_init',                   [ $settings, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts',        [ $settings, 'enqueue_assets' ] );
        add_action( 'wp_ajax_mosh_test_connection', [ $settings, 'handle_test_connection' ] );

        $status_column = new Status_Column();
        $status_column->register();
    }
}