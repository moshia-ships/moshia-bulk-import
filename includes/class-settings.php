<?php
/**
 * Settings — SKU prefix, pad length, per-provider AI models, and copywriting preferences.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Settings {

    public const MENU_SLUG     = 'moshia-bulk-import-settings';
    private const KEY_MASK     = '•••••••••••••••••••••••';
    private const CUSTOM_VALUE = '__custom__';

    public function register_menu(): void {
        add_submenu_page(
            'woocommerce',
            __( 'Moshia Settings', 'moshia-bulk-import' ),
            __( 'Moshia Settings', 'moshia-bulk-import' ),
            'manage_options',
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

        wp_localize_script( 'mosh-admin', 'moshSettingsData', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'mosh_test_connection_nonce' ),
            'i18n'    => [
                'testing' => __( 'Testing connection…', 'moshia-bulk-import' ),
                'failed'  => __( 'Connection test failed. Please try again.', 'moshia-bulk-import' ),
            ],
        ] );
    }

    /**
     * One-time upgrade migration from v1.0.0 to v1.1.0.
     * Moves the legacy shared mosh_ai_model into the matching per-provider option
     * while healing retired/invalid defaults (such as claude-haiku-3-5).
     */
    public static function maybe_migrate(): void {
        $db_ver = (string) get_option( 'mosh_db_version', '' );
        if ( version_compare( $db_ver, MOSHIA_VERSION, '>=' ) ) {
            return;
        }

        $legacy_model = trim( (string) get_option( 'mosh_ai_model', '' ) );

        if ( $legacy_model !== '' ) {
            if ( str_starts_with( $legacy_model, 'gemini-' ) && get_option( 'mosh_model_gemini', '' ) === '' ) {
                update_option( 'mosh_model_gemini', $legacy_model );
            } elseif (
                ( str_starts_with( $legacy_model, 'gpt-' ) || preg_match( '/^o[1-9]/', $legacy_model ) ) &&
                get_option( 'mosh_model_openai', '' ) === ''
            ) {
                update_option( 'mosh_model_openai', $legacy_model );
            } elseif (
                str_starts_with( $legacy_model, 'claude-' ) &&
                $legacy_model !== 'claude-haiku-3-5' &&
                get_option( 'mosh_model_claude', '' ) === ''
            ) {
                update_option( 'mosh_model_claude', $legacy_model );
            }
        }

        // Remove stale v1.0.0 unused option if present.
        delete_option( 'mosh_request_spacing' );

        update_option( 'mosh_db_version', MOSHIA_VERSION );
    }

    public function register_settings(): void {
        // ── SKU options
        register_setting( 'mosh_settings_group', 'mosh_sku_prefix', [
            'type'              => 'string',
            'default'           => 'PAI',
            'sanitize_callback' => [ $this, 'sanitize_prefix' ],
        ] );

        register_setting( 'mosh_settings_group', 'mosh_sku_pad_length', [
            'type'              => 'integer',
            'default'           => 4,
            'sanitize_callback' => [ $this, 'sanitize_pad_length' ],
        ] );

        // ── AI options
        register_setting( 'mosh_settings_group', 'mosh_ai_provider', [
            'type'              => 'string',
            'default'           => 'gemini',
            'sanitize_callback' => [ $this, 'sanitize_provider' ],
        ] );

        foreach ( array_keys( Description_Queue::DEFAULT_MODELS ) as $provider ) {
            register_setting( 'mosh_settings_group', 'mosh_model_' . $provider, [
                'type'              => 'string',
                'default'           => Description_Queue::DEFAULT_MODELS[ $provider ],
                'sanitize_callback' => fn( mixed $v ): string => $this->sanitize_provider_model( $v, $provider ),
            ] );
        }

        register_setting( 'mosh_settings_group', 'mosh_gemini_thinking', [
            'type'              => 'string',
            'default'           => 'low',
            'sanitize_callback' => [ $this, 'sanitize_thinking' ],
        ] );

        register_setting( 'mosh_settings_group', 'mosh_gemini_api_key', [
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => fn( mixed $v ): string => $this->keep_existing_key( $v, 'mosh_gemini_api_key' ),
        ] );

        register_setting( 'mosh_settings_group', 'mosh_openai_api_key', [
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => fn( mixed $v ): string => $this->keep_existing_key( $v, 'mosh_openai_api_key' ),
        ] );

        register_setting( 'mosh_settings_group', 'mosh_anthropic_api_key', [
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => fn( mixed $v ): string => $this->keep_existing_key( $v, 'mosh_anthropic_api_key' ),
        ] );

        register_setting( 'mosh_settings_group', 'mosh_industry', [
            'type'              => 'string',
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
        ] );

        register_setting( 'mosh_settings_group', 'mosh_tone', [
            'type'              => 'string',
            'default'           => 'professional',
            'sanitize_callback' => [ $this, 'sanitize_tone' ],
        ] );

        register_setting( 'mosh_settings_group', 'mosh_desc_length', [
            'type'              => 'string',
            'default'           => 'medium',
            'sanitize_callback' => [ $this, 'sanitize_desc_length' ],
        ] );

        // ── SKU section
        add_settings_section(
            'mosh_sku_section',
            __( 'SKU Configuration', 'moshia-bulk-import' ),
            [ $this, 'render_sku_section_description' ],
            self::MENU_SLUG
        );

        add_settings_field(
            'mosh_sku_prefix',
            __( 'SKU Prefix', 'moshia-bulk-import' ),
            [ $this, 'render_prefix_field' ],
            self::MENU_SLUG,
            'mosh_sku_section'
        );

        add_settings_field(
            'mosh_sku_pad_length',
            __( 'SKU Number Length', 'moshia-bulk-import' ),
            [ $this, 'render_pad_length_field' ],
            self::MENU_SLUG,
            'mosh_sku_section'
        );

        // ── AI section
        add_settings_section(
            'mosh_ai_section',
            __( 'AI Description Settings', 'moshia-bulk-import' ),
            [ $this, 'render_ai_section_description' ],
            self::MENU_SLUG
        );

        add_settings_field(
            'mosh_ai_provider',
            __( 'AI Provider', 'moshia-bulk-import' ),
            [ $this, 'render_provider_field' ],
            self::MENU_SLUG,
            'mosh_ai_section'
        );

        add_settings_field(
            'mosh_model_gemini',
            __( 'Gemini Model', 'moshia-bulk-import' ),
            fn() => $this->render_provider_model_field( 'gemini' ),
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-gemini' ]
        );

        add_settings_field(
            'mosh_gemini_thinking',
            __( 'Gemini Thinking Level', 'moshia-bulk-import' ),
            [ $this, 'render_thinking_field' ],
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-gemini' ]
        );

        add_settings_field(
            'mosh_gemini_api_key',
            __( 'Gemini API Key', 'moshia-bulk-import' ),
            [ $this, 'render_gemini_key_field' ],
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-gemini' ]
        );

        add_settings_field(
            'mosh_model_openai',
            __( 'OpenAI Model', 'moshia-bulk-import' ),
            fn() => $this->render_provider_model_field( 'openai' ),
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-openai' ]
        );

        add_settings_field(
            'mosh_openai_api_key',
            __( 'OpenAI API Key', 'moshia-bulk-import' ),
            [ $this, 'render_openai_key_field' ],
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-openai' ]
        );

        add_settings_field(
            'mosh_model_claude',
            __( 'Claude Model', 'moshia-bulk-import' ),
            fn() => $this->render_provider_model_field( 'claude' ),
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-claude' ]
        );

        add_settings_field(
            'mosh_anthropic_api_key',
            __( 'Anthropic API Key', 'moshia-bulk-import' ),
            [ $this, 'render_anthropic_key_field' ],
            self::MENU_SLUG,
            'mosh_ai_section',
            [ 'class' => 'mosh-provider-row mosh-provider-claude' ]
        );

        add_settings_field(
            'mosh_test_connection',
            __( 'Connection Check', 'moshia-bulk-import' ),
            [ $this, 'render_test_connection_field' ],
            self::MENU_SLUG,
            'mosh_ai_section'
        );

        add_settings_field(
            'mosh_industry',
            __( 'Store Type / Industry', 'moshia-bulk-import' ),
            [ $this, 'render_industry_field' ],
            self::MENU_SLUG,
            'mosh_ai_section'
        );

        add_settings_field(
            'mosh_tone',
            __( 'Writing Tone', 'moshia-bulk-import' ),
            [ $this, 'render_tone_field' ],
            self::MENU_SLUG,
            'mosh_ai_section'
        );

        add_settings_field(
            'mosh_desc_length',
            __( 'Description Length', 'moshia-bulk-import' ),
            [ $this, 'render_desc_length_field' ],
            self::MENU_SLUG,
            'mosh_ai_section'
        );
    }

    // ── Section descriptions

    public function render_sku_section_description(): void {
        echo '<p>' . esc_html__( 'Controls how SKUs are generated for imported products.', 'moshia-bulk-import' ) . '</p>';
    }

    public function render_ai_section_description(): void {
        echo '<p>' . esc_html__( 'Choose an AI provider, pick a model, and enter its API key. Each provider keeps its own saved model and key.', 'moshia-bulk-import' ) . '</p>';
    }

    // ── SKU field renderers

    public function render_prefix_field(): void {
        $value = (string) get_option( 'mosh_sku_prefix', 'PAI' );
        ?>
        <input type="text" id="mosh_sku_prefix" name="mosh_sku_prefix"
            value="<?php echo esc_attr( $value ); ?>"
            class="regular-text" maxlength="10" placeholder="PAI" />
        <p class="description"><?php esc_html_e( '2–10 uppercase letters or digits. Your store\'s unique SKU prefix.', 'moshia-bulk-import' ); ?></p>
        <?php
    }

    public function render_pad_length_field(): void {
        $value = (int) get_option( 'mosh_sku_pad_length', 4 );
        ?>
        <input type="number" id="mosh_sku_pad_length" name="mosh_sku_pad_length"
            value="<?php echo esc_attr( (string) $value ); ?>"
            class="small-text" min="2" max="8" />
        <?php
    }

    // ── AI field renderers

    public function render_provider_field(): void {
        $value   = (string) get_option( 'mosh_ai_provider', 'gemini' );
        $options = [
            'gemini' => __( 'Google Gemini (Free tier available, recommended to start)', 'moshia-bulk-import' ),
            'openai' => __( 'OpenAI', 'moshia-bulk-import' ),
            'claude' => __( 'Anthropic Claude', 'moshia-bulk-import' ),
        ];
        echo '<select id="mosh_ai_provider" name="mosh_ai_provider">';
        foreach ( $options as $key => $label ) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $key ),
                selected( $value, $key, false ),
                esc_html( $label )
            );
        }
        echo '</select>';
    }

    public function render_provider_model_field( string $provider ): void {
        $option    = 'mosh_model_' . $provider;
        $presets   = Description_Queue::MODEL_PRESETS[ $provider ] ?? [];
        $current   = Description_Queue::get_model_for_provider( $provider );
        $is_custom = ! array_key_exists( $current, $presets );
        $selected  = $is_custom ? self::CUSTOM_VALUE : $current;
        ?>
        <select id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>" class="mosh-model-select" data-custom-target="<?php echo esc_attr( $option . '_custom' ); ?>">
            <?php foreach ( $presets as $model_id => $label ) : ?>
                <option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( $selected, $model_id ); ?>>
                    <?php echo esc_html( $label ); ?>
                </option>
            <?php endforeach; ?>
            <option value="<?php echo esc_attr( self::CUSTOM_VALUE ); ?>" <?php selected( $selected, self::CUSTOM_VALUE ); ?>>
                <?php esc_html_e( 'Custom model ID…', 'moshia-bulk-import' ); ?>
            </option>
        </select>
        <div class="mosh-custom-model-wrap <?php echo $is_custom ? '' : 'mosh-hidden'; ?>" id="<?php echo esc_attr( $option . '_custom_wrap' ); ?>">
            <input type="text"
                id="<?php echo esc_attr( $option . '_custom' ); ?>"
                name="<?php echo esc_attr( $option . '_custom' ); ?>"
                value="<?php echo esc_attr( $is_custom ? $current : '' ); ?>"
                class="regular-text"
                placeholder="<?php echo esc_attr( Description_Queue::DEFAULT_MODELS[ $provider ] ?? '' ); ?>" />
            <p class="description"><?php esc_html_e( 'Enter any exact API model ID supported by this provider.', 'moshia-bulk-import' ); ?></p>
        </div>
        <?php
    }

    public function render_thinking_field(): void {
        $value   = (string) get_option( 'mosh_gemini_thinking', 'low' );
        $options = [
            'minimal' => __( 'Minimal / fastest', 'moshia-bulk-import' ),
            'low'     => __( 'Low / fast & reliable (recommended)', 'moshia-bulk-import' ),
            'medium'  => __( 'Medium / balanced', 'moshia-bulk-import' ),
            'high'    => __( 'High / slowest, deepest reasoning', 'moshia-bulk-import' ),
        ];
        echo '<select id="mosh_gemini_thinking" name="mosh_gemini_thinking">';
        foreach ( $options as $key => $label ) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $key ),
                selected( $value, $key, false ),
                esc_html( $label )
            );
        }
        echo '</select>';
    }

    public function render_gemini_key_field(): void {
        $this->render_key_input( 'mosh_gemini_api_key', 'AIza...' );
        ?>
        <p class="description">
            <?php esc_html_e( 'Start free in 60 seconds: open', 'moshia-bulk-import' ); ?>
            <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener noreferrer">aistudio.google.com/apikey</a>,
            <?php esc_html_e( 'click Create API key, paste it above, and test below.', 'moshia-bulk-import' ); ?>
        </p>
        <?php
    }

    public function render_openai_key_field(): void {
        $this->render_key_input( 'mosh_openai_api_key', 'sk-...' );
        ?>
        <p class="description">
            <?php esc_html_e( 'Get a key at', 'moshia-bulk-import' ); ?>
            <a href="https://platform.openai.com" target="_blank" rel="noopener noreferrer">platform.openai.com</a>.
        </p>
        <?php
    }

    public function render_anthropic_key_field(): void {
        $this->render_key_input( 'mosh_anthropic_api_key', 'sk-ant-...' );
        ?>
        <p class="description">
            <?php esc_html_e( 'Get a key at', 'moshia-bulk-import' ); ?>
            <a href="https://console.anthropic.com" target="_blank" rel="noopener noreferrer">console.anthropic.com</a>.
        </p>
        <?php
    }

    private function render_key_input( string $option, string $placeholder ): void {
        $has_key = (string) get_option( $option, '' ) !== '';
        ?>
        <input type="password" id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>"
            value="<?php echo esc_attr( $has_key ? self::KEY_MASK : '' ); ?>"
            class="regular-text" autocomplete="new-password"
            placeholder="<?php echo esc_attr( $placeholder ); ?>" />
        <?php if ( $has_key ) : ?>
            <p>
                <label>
                    <input type="checkbox" name="mosh_remove_keys[]" value="<?php echo esc_attr( $option ); ?>" />
                    <?php esc_html_e( 'Remove saved key', 'moshia-bulk-import' ); ?>
                </label>
            </p>
        <?php endif; ?>
        <?php
    }

    public function render_test_connection_field(): void {
        ?>
        <button type="button" id="mosh-test-connection" class="button button-secondary">
            <?php esc_html_e( 'Test API Connection', 'moshia-bulk-import' ); ?>
        </button>
        <span id="mosh-test-result" class="mosh-test-result" aria-live="polite"></span>
        <p class="description">
            <?php esc_html_e( 'Verifies your API key and selected model directly without spending tokens.', 'moshia-bulk-import' ); ?>
        </p>
        <?php
    }

    /**
     * AJAX handler: zero-token connection check for the selected provider, model, and key.
     */
    public function handle_test_connection(): void {
        check_ajax_referer( 'mosh_test_connection_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Permission denied.', 'moshia-bulk-import' ) ] );
        }

        $provider_name = isset( $_POST['provider'] )
            ? $this->sanitize_provider( wp_unslash( (string) $_POST['provider'] ) )
            : (string) get_option( 'mosh_ai_provider', 'gemini' );

        $raw_model = isset( $_POST['model'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['model'] ) ) ) : '';
        if ( $raw_model === self::CUSTOM_VALUE ) {
            $raw_model = isset( $_POST['custom_model'] )
                ? trim( sanitize_text_field( wp_unslash( (string) $_POST['custom_model'] ) ) )
                : '';
        }
        $model = (string) preg_replace( '/[^a-zA-Z0-9._:\-\/]/', '', $raw_model );
        if ( $model === '' ) {
            $model = Description_Queue::get_model_for_provider( $provider_name );
        }

        $key_option = match ( $provider_name ) {
            'openai' => 'mosh_openai_api_key',
            'claude' => 'mosh_anthropic_api_key',
            default  => 'mosh_gemini_api_key',
        };

        // Allow testing a newly pasted key before saving, or fall back to the saved key if masked/blank.
        $submitted_key = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['api_key'] ) ) ) : '';
        $submitted_key = (string) preg_replace( '/^\x{2022}+/u', '', $submitted_key );
        $api_key       = $submitted_key !== '' ? $submitted_key : (string) get_option( $key_option, '' );

        $queue = new Description_Queue();
        if ( $api_key === '' ) {
            wp_send_json_error( [
                'error_code' => 'no_api_key',
                'message'    => $queue->message_for_code( 'no_api_key', '' ),
            ] );
        }

        $thinking = (string) get_option( 'mosh_gemini_thinking', 'low' );
        $provider = Description_Queue::create_provider_instance( $provider_name, $api_key, $model, $thinking );
        if ( $provider === null ) {
            wp_send_json_error( [
                'error_code' => 'no_api_key',
                'message'    => $queue->message_for_code( 'no_api_key', '' ),
            ] );
        }

        $result = $provider->test_connection();
        if ( $result['ok'] ) {
            wp_send_json_success( [
                'model'   => $model,
                'message' => sprintf(
                    /* translators: %s: verified AI model ID */
                    __( 'Connected! Model "%s" is ready to use.', 'moshia-bulk-import' ),
                    $model
                ),
            ] );
        }

        wp_send_json_error( [
            'error_code' => $result['error_code'],
            'message'    => $queue->message_for_code( $result['error_code'], $result['error_detail'] ),
        ] );
    }

    public function render_industry_field(): void {
        $value = (string) get_option( 'mosh_industry', '' );
        ?>
        <input type="text" id="mosh_industry" name="mosh_industry"
            value="<?php echo esc_attr( $value ); ?>"
            class="regular-text"
            placeholder="<?php esc_attr_e( 'e.g. electronics retailer, wine shop, pharmacy', 'moshia-bulk-import' ); ?>" />
        <p class="description"><?php esc_html_e( 'Tells the AI what kind of store this is. Leave blank to default to "retail store".', 'moshia-bulk-import' ); ?></p>
        <?php
    }

    public function render_tone_field(): void {
        $value   = (string) get_option( 'mosh_tone', 'professional' );
        $options = [
            'professional' => __( 'Professional', 'moshia-bulk-import' ),
            'premium'      => __( 'Premium / Luxury', 'moshia-bulk-import' ),
            'plain'        => __( 'Plain / Simple', 'moshia-bulk-import' ),
            'technical'    => __( 'Technical', 'moshia-bulk-import' ),
            'playful'      => __( 'Playful / Fun', 'moshia-bulk-import' ),
        ];
        echo '<select id="mosh_tone" name="mosh_tone">';
        foreach ( $options as $key => $label ) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $key ),
                selected( $value, $key, false ),
                esc_html( $label )
            );
        }
        echo '</select>';
    }

    public function render_desc_length_field(): void {
        $value   = (string) get_option( 'mosh_desc_length', 'medium' );
        $options = [
            'short'  => __( 'Short (~60 words)', 'moshia-bulk-import' ),
            'medium' => __( 'Medium (~90 words)', 'moshia-bulk-import' ),
            'long'   => __( 'Long (~150 words)', 'moshia-bulk-import' ),
        ];
        echo '<select id="mosh_desc_length" name="mosh_desc_length">';
        foreach ( $options as $key => $label ) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $key ),
                selected( $value, $key, false ),
                esc_html( $label )
            );
        }
        echo '</select>';
    }

    // ── Page renderer

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'moshia-bulk-import' ) );
        }
        ?>
        <div class="wrap mosh-settings-wrap">
            <h1><?php esc_html_e( 'Moshia Settings', 'moshia-bulk-import' ); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields( 'mosh_settings_group' );
                do_settings_sections( self::MENU_SLUG );
                submit_button( __( 'Save Settings', 'moshia-bulk-import' ) );
                ?>
            </form>
        </div>
        <?php
    }

    // ── Sanitizers

    private function keep_existing_key( mixed $value, string $option ): string {
        $remove = isset( $_POST['mosh_remove_keys'] ) && is_array( $_POST['mosh_remove_keys'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs inside WordPress options.php nonce-verified flow.
            ? array_map( 'sanitize_text_field', wp_unslash( $_POST['mosh_remove_keys'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
            : [];

        if ( in_array( $option, $remove, true ) ) {
            return '';
        }

        $value = trim( sanitize_text_field( (string) $value ) );
        $value = (string) preg_replace( '/^\x{2022}+/u', '', $value );

        return $value === '' ? (string) get_option( $option, '' ) : $value;
    }

    public function sanitize_provider_model( mixed $value, string $provider ): string {
        $default = Description_Queue::DEFAULT_MODELS[ $provider ] ?? Description_Queue::DEFAULT_MODELS['gemini'];
        $clean   = trim( sanitize_text_field( (string) $value ) );

        if ( $clean === self::CUSTOM_VALUE ) {
            $custom_field = 'mosh_model_' . $provider . '_custom';
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs inside WordPress options.php nonce-verified flow.
            $custom = isset( $_POST[ $custom_field ] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST[ $custom_field ] ) ) ) : '';
            $clean  = $custom;
        }

        // Only allow safe model ID characters.
        $clean = (string) preg_replace( '/[^a-zA-Z0-9._:\-\/]/', '', $clean );

        return $clean !== '' ? $clean : $default;
    }

    public function sanitize_prefix( mixed $value ): string {
        $value = strtoupper( sanitize_text_field( (string) $value ) );
        $value = (string) preg_replace( '/[^A-Z0-9]/', '', $value );
        if ( strlen( $value ) < 2 ) {
            $value = 'PAI';
            add_settings_error(
                'mosh_sku_prefix',
                'mosh_prefix_too_short',
                __( 'SKU prefix must be at least 2 characters. Reset to PAI.', 'moshia-bulk-import' )
            );
        }
        return substr( $value, 0, 10 );
    }

    public function sanitize_pad_length( mixed $value ): int {
        $value = (int) $value;
        if ( $value < 2 || $value > 8 ) {
            $value = 4;
            add_settings_error(
                'mosh_sku_pad_length',
                'mosh_pad_length_invalid',
                __( 'SKU number length must be between 2 and 8. Reset to 4.', 'moshia-bulk-import' )
            );
        }
        return $value;
    }

    public function sanitize_provider( mixed $value ): string {
        $allowed = [ 'gemini', 'openai', 'claude' ];
        return in_array( $value, $allowed, true ) ? (string) $value : 'gemini';
    }

    public function sanitize_thinking( mixed $value ): string {
        return in_array( $value, [ 'minimal', 'low', 'medium', 'high' ], true ) ? (string) $value : 'low';
    }

    public function sanitize_tone( mixed $value ): string {
        return in_array( $value, Prompt_Builder::ALLOWED_TONES, true ) ? (string) $value : 'professional';
    }

    public function sanitize_desc_length( mixed $value ): string {
        return in_array( $value, Prompt_Builder::ALLOWED_LENGTHS, true ) ? (string) $value : 'medium';
    }
}