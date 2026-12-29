<?php
/**
 * Test bootstrap — works with PHPUnit or the standalone tests/run.php runner.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MOSHIA_VERSION' ) ) {
    define( 'MOSHIA_VERSION', '1.1.1' );
}
if ( ! defined( 'MOSHIA_PLUGIN_DIR' ) ) {
    define( 'MOSHIA_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'MOSHIA_PLUGIN_URL' ) ) {
    define( 'MOSHIA_PLUGIN_URL', 'https://example.test/wp-content/plugins/moshia-bulk-import/' );
}

require_once __DIR__ . '/wp-stubs.php';
require_once dirname( __DIR__ ) . '/includes/class-parser.php';
require_once dirname( __DIR__ ) . '/includes/class-sku-generator.php';
require_once dirname( __DIR__ ) . '/includes/class-ai-provider.php';
require_once dirname( __DIR__ ) . '/includes/class-prompt-builder.php';
require_once dirname( __DIR__ ) . '/includes/class-abstract-provider.php';
require_once dirname( __DIR__ ) . '/includes/class-gemini.php';
require_once dirname( __DIR__ ) . '/includes/class-openai.php';
require_once dirname( __DIR__ ) . '/includes/class-claude.php';
require_once dirname( __DIR__ ) . '/includes/class-description-queue.php';
require_once dirname( __DIR__ ) . '/includes/class-settings.php';
require_once dirname( __DIR__ ) . '/includes/class-status-column.php';
require_once dirname( __DIR__ ) . '/includes/class-admin-page.php';
require_once dirname( __DIR__ ) . '/includes/class-plugin.php';
