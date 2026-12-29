<?php
/**
 * Runs when the plugin is deleted.
 * Removes API keys, settings, transients, pending background jobs, and Moshia's
 * internal product status meta. Products and their descriptions/SKUs stay untouched.
 *
 * @package Moshia
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Cancel any pending Action Scheduler jobs queued by Moshia.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( 'mosh_generate_description', null, 'moshia-bulk-import' );
}

$mosh_options = [
    'mosh_gemini_api_key',
    'mosh_openai_api_key',
    'mosh_anthropic_api_key',
    'mosh_ai_provider',
    'mosh_ai_model', // Legacy v1.0.0 option.
    'mosh_model_gemini',
    'mosh_model_openai',
    'mosh_model_claude',
    'mosh_gemini_thinking',
    'mosh_industry',
    'mosh_tone',
    'mosh_desc_length',
    'mosh_sku_prefix',
    'mosh_sku_pad_length',
    'mosh_db_version',
];

foreach ( $mosh_options as $mosh_option ) {
    delete_option( $mosh_option );
}

global $wpdb;

// Per-user import history and temporary queues.
foreach ( [ 'mosh_import_history_', '_transient_mosh_', '_transient_timeout_mosh_' ] as $mosh_prefix ) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of wildcard user options and transients.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( $mosh_prefix ) . '%'
        )
    );
}

// Remove Moshia's internal product meta while leaving product content untouched (D4).
$mosh_meta_keys = [
    '_mosh_ai_status',
    '_mosh_ai_known',
    '_mosh_ai_error',
    '_mosh_ai_error_code',
    '_mosh_ai_uncertain',
    '_mosh_ai_lock',
    '_mosh_ai_force',
    '_mosh_ai_retries',
    '_mosh_brand',
];

$mosh_placeholders = implode( ', ', array_fill( 0, count( $mosh_meta_keys ), '%s' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall cleanup of fixed Moshia meta keys.
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ({$mosh_placeholders})",
        ...$mosh_meta_keys
    )
);