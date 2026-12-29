<?php
/**
 * Minimal WordPress, WooCommerce, and Action Scheduler test doubles with a
 * real SQLite-backed $wpdb so SQL queries run against an actual database.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}

/**
 * Shared in-memory test state that each test can reset.
 */
final class Moshia_Test_State {
    public static array $options           = [];
    public static array $transients        = [];
    public static array $post_meta         = [];
    public static array $products          = [];
    public static array $object_terms      = [];
    public static array $scheduled_actions = [];
    public static array $settings_errors   = [];
    public static array $http_responses    = [];
    public static array $http_requests     = [];
    public static array $hooks             = [];
    public static int   $next_post_id      = 100;
    public static int   $current_user_id   = 1;
    public static bool  $can_manage_wc     = true;
    public static bool  $can_manage_opts   = true;
    public static ?string $last_redirect   = null;
    public static ?array  $last_json       = null;
    public static bool    $as_available    = true;

    public static function reset(): void {
        self::$options           = [];
        self::$transients        = [];
        self::$post_meta         = [];
        self::$products          = [];
        self::$object_terms      = [];
        self::$scheduled_actions = [];
        self::$settings_errors   = [];
        self::$http_responses    = [];
        self::$http_requests     = [];
        self::$hooks             = [];
        self::$next_post_id      = 100;
        self::$current_user_id   = 1;
        self::$can_manage_wc     = true;
        self::$can_manage_opts   = true;
        self::$last_redirect     = null;
        self::$last_json         = null;
        self::$as_available      = true;

        if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof Moshia_SQLite_WPDB ) {
            $GLOBALS['wpdb']->reset();
        }
    }
}

class WP_Error {
    private string $code;
    private string $message;
    private mixed  $data;

    public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data(): mixed {
        return $this->data;
    }
}

function is_wp_error( mixed $thing ): bool {
    return $thing instanceof WP_Error;
}

class Moshia_Redirect_Exception extends RuntimeException {
    public string $location;
    public function __construct( string $location ) {
        parent::__construct( 'Redirect: ' . $location );
        $this->location = $location;
    }
}

class Moshia_Json_Exception extends RuntimeException {
    public array $payload;
    public function __construct( array $payload ) {
        parent::__construct( 'JSON response' );
        $this->payload = $payload;
    }
}

/**
 * SQLite-backed $wpdb supporting prepare(), get_col(), get_var(), query(), esc_like().
 */
class Moshia_SQLite_WPDB {
    public string $prefix   = 'wp_';
    public string $posts    = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $options  = 'wp_options';
    public PDO    $pdo;
    public bool   $has_lookup_table = true;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->reset();
    }

    public function reset(): void {
        $this->has_lookup_table = true;
        $this->pdo->exec( 'DROP TABLE IF EXISTS wp_wc_product_meta_lookup' );
        $this->pdo->exec( 'DROP TABLE IF EXISTS wp_posts' );
        $this->pdo->exec( 'DROP TABLE IF EXISTS wp_postmeta' );
        $this->pdo->exec( 'DROP TABLE IF EXISTS wp_options' );

        $this->pdo->exec( 'CREATE TABLE wp_wc_product_meta_lookup (product_id INTEGER PRIMARY KEY, sku TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_title TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT)' );
    }

    public function drop_lookup_table(): void {
        $this->has_lookup_table = false;
        $this->pdo->exec( 'DROP TABLE IF EXISTS wp_wc_product_meta_lookup' );
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function prepare( string $query, mixed ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $i = 0;
        return (string) preg_replace_callback( '/%[sdf]/', function ( array $m ) use ( $args, &$i ): string {
            $val = $args[ $i++ ] ?? '';
            if ( $m[0] === '%d' ) {
                return (string) (int) $val;
            }
            if ( $m[0] === '%f' ) {
                return (string) (float) $val;
            }
            return $this->pdo->quote( (string) $val );
        }, $query );
    }

    private function translate_sql( string $sql ): string {
        if ( preg_match( '/^SHOW TABLES LIKE\s+(.+)$/i', trim( $sql ), $m ) ) {
            return "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE " . $m[1];
        }
        // SQLite treats LIKE with ESCAPE '\' when needed.
        if ( stripos( $sql, ' LIKE ' ) !== false && stripos( $sql, ' ESCAPE ' ) === false ) {
            $sql = preg_replace( "/LIKE\s+('(?:[^']|'')*')/i", "LIKE $1 ESCAPE '\\'", $sql );
        }
        return $sql;
    }

    public function get_var( string $sql ): mixed {
        $stmt = $this->pdo->query( $this->translate_sql( $sql ) );
        $val  = $stmt->fetchColumn();
        return $val === false ? null : $val;
    }

    public function get_col( string $sql ): array {
        $stmt = $this->pdo->query( $this->translate_sql( $sql ) );
        return $stmt->fetchAll( PDO::FETCH_COLUMN, 0 );
    }

    public function query( string $sql ): int {
        return (int) $this->pdo->exec( $this->translate_sql( $sql ) );
    }
}

$GLOBALS['wpdb'] = new Moshia_SQLite_WPDB();

class WC_Product_Attribute {
    private string $name    = '';
    private array  $options = [];
    private bool   $visible = true;

    public function set_name( string $name ): void { $this->name = $name; }
    public function get_name(): string { return $this->name; }
    public function set_options( array $options ): void { $this->options = $options; }
    public function get_options(): array { return $this->options; }
    public function set_visible( bool $visible ): void { $this->visible = $visible; }
    public function get_visible(): bool { return $this->visible; }
}

class WC_Product_Simple {
    private int    $id                = 0;
    private string $name              = '';
    private string $regular_price     = '';
    private string $sale_price        = '';
    private string $sku               = '';
    private string $status            = 'draft';
    private string $description       = '';
    private string $short_description = '';
    private string $slug              = '';
    private array  $attributes        = [];
    private string $type              = 'product';

    public function get_id(): int { return $this->id; }
    public function set_id( int $id ): void { $this->id = $id; }
    public function set_name( string $name ): void { $this->name = $name; }
    public function get_name(): string { return $this->name; }
    public function set_regular_price( string $price ): void { $this->regular_price = $price; }
    public function get_regular_price(): string { return $this->regular_price; }
    public function set_sale_price( string $price ): void { $this->sale_price = $price; }
    public function get_sale_price(): string { return $this->sale_price; }
    public function set_status( string $status ): void { $this->status = $status; }
    public function get_status(): string { return $this->status; }
    public function set_description( string $desc ): void { $this->description = $desc; }
    public function get_description(): string { return $this->description; }
    public function set_short_description( string $desc ): void { $this->short_description = $desc; }
    public function get_short_description(): string { return $this->short_description; }
    public function set_slug( string $slug ): void { $this->slug = $slug; }
    public function get_slug(): string { return $this->slug; }
    public function set_attributes( array $attributes ): void { $this->attributes = $attributes; }
    public function get_attributes(): array { return $this->attributes; }
    public function set_post_type( string $type ): void { $this->type = $type; }

    public function set_sku( string $sku ): void {
        if ( $sku !== '' ) {
            $existing = wc_get_product_id_by_sku( $sku );
            if ( $existing > 0 && $existing !== $this->id ) {
                throw new Exception( 'Invalid or duplicated SKU.' );
            }
        }
        $this->sku = $sku;
    }

    public function get_sku(): string { return $this->sku; }

    public function save(): int {
        if ( $this->id === 0 ) {
            $this->id = Moshia_Test_State::$next_post_id++;
        }
        Moshia_Test_State::$products[ $this->id ] = $this;

        /** @var Moshia_SQLite_WPDB $wpdb */
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->pdo->prepare( 'REPLACE INTO wp_posts (ID, post_type, post_status, post_title) VALUES (?, ?, ?, ?)' )
            ->execute( [ $this->id, $this->type, $this->status, $this->name ] );

        $wpdb->pdo->prepare( 'DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?' )
            ->execute( [ $this->id, '_sku' ] );
        if ( $this->sku !== '' ) {
            $wpdb->pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)' )
                ->execute( [ $this->id, '_sku', $this->sku ] );
        }
        if ( $wpdb->has_lookup_table ) {
            $wpdb->pdo->prepare( 'REPLACE INTO wp_wc_product_meta_lookup (product_id, sku) VALUES (?, ?)' )
                ->execute( [ $this->id, $this->sku ] );
        }
        return $this->id;
    }
}

function wc_get_product( int $id ): ?WC_Product_Simple {
    return Moshia_Test_State::$products[ $id ] ?? null;
}

function wc_get_product_id_by_sku( string $sku ): int {
    foreach ( Moshia_Test_State::$products as $id => $p ) {
        if ( $p->get_status() !== 'trash' && strcasecmp( $p->get_sku(), $sku ) === 0 ) {
            return (int) $id;
        }
    }
    return 0;
}

// WordPress core helpers
function __( string $text, string $domain = 'default' ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( string $text, string $domain = 'default' ): void { echo esc_html__( $text, $domain ); }
function esc_attr_e( string $text, string $domain = 'default' ): void { echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
function sanitize_key( string $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function settings_fields( string $option_group ): void {}
function do_settings_sections( string $page ): void {}
function wp_kses_post( string $data ): string { return strip_tags( $data, '<p><br><strong><em><ul><ol><li><h3><h4><span><div>' ); }
function wp_unslash( mixed $value ): mixed { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function sanitize_text_field( string $str ): string { return trim( preg_replace( '/[\r\n\t]+/', ' ', strip_tags( $str ) ) ); }
function sanitize_textarea_field( string $str ): string { return trim( strip_tags( $str ) ); }
function sanitize_title( string $title ): string {
    $slug = strtolower( trim( $title ) );
    $slug = (string) preg_replace( '/[^a-z0-9\-]+/', '-', $slug );
    return trim( $slug, '-' );
}
function wp_json_encode( mixed $data ): string|false { return json_encode( $data ); }
function add_action( string $hook, callable $cb, int $priority = 10, int $args = 1 ): void { Moshia_Test_State::$hooks[ $hook ][] = $cb; }
function add_filter( string $hook, callable $cb, int $priority = 10, int $args = 1 ): void { Moshia_Test_State::$hooks[ $hook ][] = $cb; }
function get_current_user_id(): int { return Moshia_Test_State::$current_user_id; }
function current_user_can( string $cap ): bool {
    if ( $cap === 'manage_options' ) { return Moshia_Test_State::$can_manage_opts; }
    return Moshia_Test_State::$can_manage_wc;
}
function current_time( string $type = 'mysql' ): string { return '2026-12-25 14:00:00'; }
function admin_url( string $path = '' ): string { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function get_edit_post_link( int $id ): string { return 'https://example.test/wp-admin/post.php?post=' . $id . '&action=edit'; }
function add_query_arg( string|array $key, string $val = '', string $url = '' ): string {
    if ( is_array( $key ) ) {
        $url = $val;
        $sep = str_contains( $url, '?' ) ? '&' : '?';
        return $url . $sep . http_build_query( $key );
    }
    $sep = str_contains( $url, '?' ) ? '&' : '?';
    return $url . $sep . rawurlencode( $key ) . '=' . rawurlencode( $val );
}
function wp_create_nonce( string $action = '' ): string { return 'nonce_' . $action; }
function wp_nonce_url( string $url, string $action = '' ): string { return add_query_arg( '_wpnonce', wp_create_nonce( $action ), $url ); }
function wp_nonce_field( string $action, string $name = '_wpnonce' ): void { echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />'; }
function check_admin_referer( string $action, string $query_arg = '_wpnonce' ): bool { return true; }
function check_ajax_referer( string $action, string $query_arg = 'nonce' ): bool { return true; }
function wp_die( string $msg ): never { throw new RuntimeException( 'wp_die: ' . $msg ); }
function wp_safe_redirect( string $location ): void {
    Moshia_Test_State::$last_redirect = $location;
    throw new Moshia_Redirect_Exception( $location );
}
function wp_send_json_success( mixed $data = null ): never {
    Moshia_Test_State::$last_json = [ 'success' => true, 'data' => $data ];
    throw new Moshia_Json_Exception( Moshia_Test_State::$last_json );
}
function wp_send_json_error( mixed $data = null ): never {
    Moshia_Test_State::$last_json = [ 'success' => false, 'data' => $data ];
    throw new Moshia_Json_Exception( Moshia_Test_State::$last_json );
}
function selected( mixed $selected, mixed $current = true, bool $display = true ): string {
    $res = ( (string) $selected === (string) $current ) ? 'selected="selected"' : '';
    if ( $display ) { echo $res; }
    return $res;
}
function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
    $res = ( (bool) $checked === (bool) $current ) ? 'checked="checked"' : '';
    if ( $display ) { echo $res; }
    return $res;
}
function submit_button( string $text = 'Submit', string $type = 'primary', string $name = 'submit', bool $wrap = true ): void {
    echo '<button type="submit" name="' . esc_attr( $name ) . '" class="button button-' . esc_attr( $type ) . '">' . esc_html( $text ) . '</button>';
}

// Options + Transients (mirrored into SQLite wp_options so uninstall SQL works too)
function get_option( string $option, mixed $default = false ): mixed {
    return array_key_exists( $option, Moshia_Test_State::$options ) ? Moshia_Test_State::$options[ $option ] : $default;
}
function update_option( string $option, mixed $value, mixed $autoload = null ): bool {
    Moshia_Test_State::$options[ $option ] = $value;
    /** @var Moshia_SQLite_WPDB $wpdb */
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->pdo->prepare( 'REPLACE INTO wp_options (option_name, option_value) VALUES (?, ?)' )
        ->execute( [ $option, is_scalar( $value ) ? (string) $value : serialize( $value ) ] );
    return true;
}
function delete_option( string $option ): bool {
    unset( Moshia_Test_State::$options[ $option ] );
    /** @var Moshia_SQLite_WPDB $wpdb */
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->pdo->prepare( 'DELETE FROM wp_options WHERE option_name = ?' )->execute( [ $option ] );
    return true;
}
function get_transient( string $name ): mixed {
    return Moshia_Test_State::$transients[ $name ] ?? false;
}
function set_transient( string $name, mixed $value, int $expiration = 0 ): bool {
    Moshia_Test_State::$transients[ $name ] = $value;
    /** @var Moshia_SQLite_WPDB $wpdb */
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->pdo->prepare( 'REPLACE INTO wp_options (option_name, option_value) VALUES (?, ?)' )
        ->execute( [ '_transient_' . $name, serialize( $value ) ] );
    return true;
}
function delete_transient( string $name ): bool {
    unset( Moshia_Test_State::$transients[ $name ] );
    /** @var Moshia_SQLite_WPDB $wpdb */
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->pdo->prepare( 'DELETE FROM wp_options WHERE option_name = ?' )->execute( [ '_transient_' . $name ] );
    return true;
}

// Post meta (mirrored into SQLite wp_postmeta so uninstall SQL works too)
function get_post_meta( int $post_id, string $key = '', bool $single = false ): mixed {
    if ( $key === '' ) {
        return Moshia_Test_State::$post_meta[ $post_id ] ?? [];
    }
    if ( ! isset( Moshia_Test_State::$post_meta[ $post_id ][ $key ] ) ) {
        return $single ? '' : [];
    }
    return $single ? Moshia_Test_State::$post_meta[ $post_id ][ $key ] : [ Moshia_Test_State::$post_meta[ $post_id ][ $key ] ];
}
function update_post_meta( int $post_id, string $key, mixed $value ): bool {
    Moshia_Test_State::$post_meta[ $post_id ][ $key ] = $value;
    /** @var Moshia_SQLite_WPDB $wpdb */
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->pdo->prepare( 'DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?' )->execute( [ $post_id, $key ] );
    $wpdb->pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)' )
        ->execute( [ $post_id, $key, is_scalar( $value ) ? (string) $value : serialize( $value ) ] );
    return true;
}
function delete_post_meta( int $post_id, string $key ): bool {
    unset( Moshia_Test_State::$post_meta[ $post_id ][ $key ] );
    /** @var Moshia_SQLite_WPDB $wpdb */
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->pdo->prepare( 'DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?' )->execute( [ $post_id, $key ] );
    return true;
}
function wp_set_object_terms( int $object_id, mixed $terms, string $taxonomy, bool $append = false ): array {
    Moshia_Test_State::$object_terms[ $object_id ][ $taxonomy ] = (array) $terms;
    return [ 1 ];
}
function taxonomy_exists( string $taxonomy ): bool {
    return in_array( $taxonomy, [ 'product_tag', 'product_cat', 'product_brand' ], true );
}
function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void {
    Moshia_Test_State::$settings_errors[] = compact( 'setting', 'code', 'message', 'type' );
}
function register_setting( string $group, string $name, array $args = [] ): void {}
function add_settings_section( string $id, string $title, callable $cb, string $page ): void {}
function add_settings_field( string $id, string $title, callable $cb, string $page, string $section = 'default', array $args = [] ): void {}
function add_submenu_page( string $parent, string $page_title, string $menu_title, string $cap, string $slug, callable $cb ): string { return $parent . '_page_' . $slug; }
function wp_enqueue_style( string $handle, string $src = '', array $deps = [], mixed $ver = false ): void {}
function wp_enqueue_script( string $handle, string $src = '', array $deps = [], mixed $ver = false, bool $in_footer = false ): void {}
function wp_localize_script( string $handle, string $object_name, array $l10n ): bool { return true; }

// HTTP API stubs
function wp_remote_post( string $url, array $args = [] ): array|WP_Error {
    Moshia_Test_State::$http_requests[] = [ 'method' => 'POST', 'url' => $url, 'args' => $args ];
    if ( ! empty( Moshia_Test_State::$http_responses ) ) {
        return array_shift( Moshia_Test_State::$http_responses );
    }
    return new WP_Error( 'http_request_failed', 'No stubbed HTTP response configured.' );
}
function wp_remote_get( string $url, array $args = [] ): array|WP_Error {
    Moshia_Test_State::$http_requests[] = [ 'method' => 'GET', 'url' => $url, 'args' => $args ];
    if ( ! empty( Moshia_Test_State::$http_responses ) ) {
        return array_shift( Moshia_Test_State::$http_responses );
    }
    return new WP_Error( 'http_request_failed', 'No stubbed HTTP response configured.' );
}
function wp_remote_retrieve_response_code( array|WP_Error $response ): int {
    return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
}
function wp_remote_retrieve_body( array|WP_Error $response ): string {
    return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
}

// Action Scheduler stubs
function as_schedule_single_action( int $timestamp, string $hook, array $args = [], string $group = '' ): int {
    $id = count( Moshia_Test_State::$scheduled_actions ) + 1;
    Moshia_Test_State::$scheduled_actions[] = [
        'id'        => $id,
        'timestamp' => $timestamp,
        'hook'      => $hook,
        'args'      => $args,
        'group'     => $group,
    ];
    return $id;
}
function as_unschedule_all_actions( string $hook, ?array $args = null, string $group = '' ): void {
    Moshia_Test_State::$scheduled_actions = array_values( array_filter(
        Moshia_Test_State::$scheduled_actions,
        static function ( array $action ) use ( $hook, $args, $group ): bool {
            if ( $action['hook'] !== $hook ) { return true; }
            if ( $group !== '' && $action['group'] !== $group ) { return true; }
            if ( $args !== null && $action['args'] !== $args ) { return true; }
            return false;
        }
    ) );
}
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
    foreach ( Moshia_Test_State::$scheduled_actions as $action ) {
        if ( $action['hook'] === $hook
            && ( $group === '' || $action['group'] === $group )
            && ( $args === null || $action['args'] === $args )
        ) {
            return true;
        }
    }
    return false;
}
