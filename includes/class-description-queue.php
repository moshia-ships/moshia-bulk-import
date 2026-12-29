<?php
/**
 * Description Queue — AI description generation and Action Scheduler orchestration.
 *
 * Handles:
 * - Per-provider model resolution (never sends a Gemini model name to OpenAI/Claude).
 * - Background scheduling via WooCommerce's bundled Action Scheduler (tab-safe).
 * - Lock-protected single-product generation (prevents double-calls).
 * - Canonical error-code mapping (translation-safe).
 * - Applying long/short descriptions, slug, SEO meta, attributes, and uncertain fields.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Description_Queue {

    public const AS_HOOK            = 'mosh_generate_description';
    public const AS_GROUP           = 'moshia-bulk-import';
    public const VARIANT_ATTR_KEY   = 'variant';
    private const SCHEDULE_SPACING  = 6;  // Seconds between scheduled jobs.
    private const RETRY_DELAY       = 30; // Seconds before retrying a 429/503 job.
    private const MAX_AS_RETRIES    = 2;
    private const LOCK_TTL          = 90;

    /** Default model ID per provider (verified active API IDs). */
    public const DEFAULT_MODELS = [
        'gemini' => 'gemini-3.5-flash-lite',
        'openai' => 'gpt-5-mini',
        'claude' => 'claude-haiku-5-5',
    ];

    /** Preset model dropdown options per provider. */
    public const MODEL_PRESETS = [
        'gemini' => [
            'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash-Lite (Free & Paid, fastest)',
            'gemini-3.8-flash'      => 'Gemini 3.8 Flash (Free & Paid, balanced)',
            'gemini-3.6-flash'      => 'Gemini 3.6 Flash (Free & Paid)',
            'gemini-4-hydrogen'     => 'Gemini 4 Hydrogen (Free & Paid)',
            'gemini-4-carbon'       => 'Gemini 4 Carbon (Paid, flagship)',
        ],
        'openai' => [
            'gpt-5-mini'  => 'GPT-5 mini (fast, cost-efficient)',
            'gpt-5-nano'  => 'GPT-5 nano (lowest cost)',
            'gpt-4.1-mini' => 'GPT-4.1 mini',
            'gpt-4o-mini' => 'GPT-4o mini',
            'gpt-5'       => 'GPT-5 (flagship)',
        ],
        'claude' => [
            'claude-haiku-5-5'          => 'Claude Haiku 5.5 (fastest, cost-efficient)',
            'claude-sonnet-5-5'         => 'Claude Sonnet 5.5 (flagship writing)',
            'claude-haiku-4-5-20251001' => 'Claude Haiku 4.5',
            'claude-sonnet-4-6'         => 'Claude Sonnet 4.6',
        ],
    ];

    /** True when the active provider has an API key configured. */
    public function is_ready(): bool {
        return $this->get_provider() !== null;
    }

    /** True when WooCommerce's Action Scheduler API is available. */
    public static function has_action_scheduler(): bool {
        return function_exists( 'as_schedule_single_action' )
            && function_exists( 'as_has_scheduled_action' )
            && function_exists( 'as_unschedule_all_actions' );
    }

    /** Return the configured (or default) model ID for a specific provider. */
    public static function get_model_for_provider( string $provider ): string {
        $option_key = 'mosh_model_' . $provider;
        $saved      = trim( (string) get_option( $option_key, '' ) );
        if ( $saved !== '' ) {
            return $saved;
        }
        return self::DEFAULT_MODELS[ $provider ] ?? self::DEFAULT_MODELS['gemini'];
    }

    /**
     * Queue a batch of product IDs for background AI description generation via Action Scheduler.
     *
     * @param int[] $product_ids WooCommerce product IDs.
     * @param bool  $force       When true, regenerate even if status is already 'done'.
     * @return int Number of products queued.
     */
    public function schedule_batch( array $product_ids, bool $force = false ): int {
        if ( ! $this->is_ready() || empty( $product_ids ) ) {
            return 0;
        }

        $scheduled = 0;
        $base_time = time();

        foreach ( $product_ids as $raw_id ) {
            $product_id = (int) $raw_id;
            if ( $product_id <= 0 ) {
                continue;
            }

            $current = (string) get_post_meta( $product_id, '_mosh_ai_status', true );
            if ( $current === 'done' && ! $force ) {
                continue;
            }

            update_post_meta( $product_id, '_mosh_ai_status', 'queued' );
            update_post_meta( $product_id, '_mosh_ai_known', 'pending' );
            update_post_meta( $product_id, '_mosh_ai_retries', '0' );
            delete_post_meta( $product_id, '_mosh_ai_error' );
            delete_post_meta( $product_id, '_mosh_ai_error_code' );

            if ( $force ) {
                update_post_meta( $product_id, '_mosh_ai_force', '1' );
            } else {
                delete_post_meta( $product_id, '_mosh_ai_force' );
            }

            if ( self::has_action_scheduler() ) {
                $args = [ 'product_id' => $product_id, 'force' => $force ];
                if ( ! as_has_scheduled_action( self::AS_HOOK, $args, self::AS_GROUP ) ) {
                    as_schedule_single_action(
                        $base_time + ( $scheduled * self::SCHEDULE_SPACING ),
                        self::AS_HOOK,
                        $args,
                        self::AS_GROUP
                    );
                }
            }

            $scheduled++;
        }

        return $scheduled;
    }

    /**
     * Action Scheduler worker callback for one product.
     */
    public function process_scheduled_action( int $product_id, bool $force = false ): void {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return;
        }

        // Prevent stale force=true AS actions from double-running after the browser fallback finished them.
        $current_status = (string) get_post_meta( $product_id, '_mosh_ai_status', true );
        $force_pending  = (string) get_post_meta( $product_id, '_mosh_ai_force', true ) === '1';
        if ( $current_status === 'done' && ( ! $force || ! $force_pending ) ) {
            return;
        }

        $item    = self::build_item_from_product( $product );
        $context = Prompt_Builder::context_from_options();
        $result  = $this->generate_one( $product_id, $item, $context, $force );

        if ( $result['status'] === 'failed' ) {
            if ( $result['error_code'] === 'quota_daily' ) {
                $this->cancel_pending_scheduled_actions();
                return;
            }

            if ( $result['retry'] && self::has_action_scheduler() ) {
                $retries = (int) get_post_meta( $product_id, '_mosh_ai_retries', true );
                if ( $retries < self::MAX_AS_RETRIES ) {
                    update_post_meta( $product_id, '_mosh_ai_retries', (string) ( $retries + 1 ) );
                    update_post_meta( $product_id, '_mosh_ai_status', 'retrying' );
                    as_schedule_single_action(
                        time() + self::RETRY_DELAY,
                        self::AS_HOOK,
                        [ 'product_id' => $product_id, 'force' => $force ],
                        self::AS_GROUP
                    );
                }
            }
        }
    }

    /**
     * Generate an AI description for a single product.
     *
     * Lock-protected so an open browser poller and an Action Scheduler worker
     * never send duplicate API requests for the same product.
     *
     * @param int   $product_id WooCommerce product ID.
     * @param array $item       { name, variant, price }
     * @param array $context    { industry, tone, length }
     * @param bool  $force      Regenerate even if status is already 'done'.
     *
     * @return array{
     *   status: string,
     *   error_code: string,
     *   error: string,
     *   retry: bool,
     *   is_known: bool,
     *   uncertain_count: int
     * }
     */
    public function generate_one( int $product_id, array $item, array $context, bool $force = false ): array {
        $current = (string) get_post_meta( $product_id, '_mosh_ai_status', true );
        if ( $current === 'done' && ! $force ) {
            $known     = (string) get_post_meta( $product_id, '_mosh_ai_known', true ) === 'yes';
            $uncertain = get_post_meta( $product_id, '_mosh_ai_uncertain', true );
            return [
                'status'          => 'done',
                'error_code'      => '',
                'error'           => '',
                'retry'           => false,
                'is_known'        => $known,
                'uncertain_count' => is_array( $uncertain ) ? count( $uncertain ) : 0,
            ];
        }

        if ( ! $this->acquire_lock( $product_id ) ) {
            return [
                'status'          => 'in_progress',
                'error_code'      => '',
                'error'           => '',
                'retry'           => false,
                'is_known'        => false,
                'uncertain_count' => 0,
            ];
        }

        try {
            $provider = $this->get_provider();
            if ( $provider === null ) {
                $msg = $this->message_for_code( 'no_api_key', '' );
                $this->mark_failed( $product_id, 'no_api_key', $msg );
                return [
                    'status'          => 'failed',
                    'error_code'      => 'no_api_key',
                    'error'           => $msg,
                    'retry'           => false,
                    'is_known'        => false,
                    'uncertain_count' => 0,
                ];
            }

            $result = $provider->generate( $item, $context );

            if ( ! empty( $result['long_description'] ) ) {
                $known     = ! empty( $result['is_known'] );
                $uncertain = is_array( $result['uncertain_fields'] ?? null ) ? $result['uncertain_fields'] : [];

                $this->apply_description( $product_id, $result );
                update_post_meta( $product_id, '_mosh_ai_status', 'done' );
                update_post_meta( $product_id, '_mosh_ai_known', $known ? 'yes' : 'no' );
                delete_post_meta( $product_id, '_mosh_ai_error' );
                delete_post_meta( $product_id, '_mosh_ai_error_code' );
                delete_post_meta( $product_id, '_mosh_ai_force' );
                delete_post_meta( $product_id, '_mosh_ai_retries' );
                $this->unschedule_product_actions( $product_id );

                return [
                    'status'          => 'done',
                    'error_code'      => '',
                    'error'           => '',
                    'retry'           => false,
                    'is_known'        => $known,
                    'uncertain_count' => count( $uncertain ),
                ];
            }

            $code   = (string) ( $result['error_code'] ?? 'api_error' );
            $detail = (string) ( $result['error_detail'] ?? '' );
            $msg    = $this->message_for_code( $code, $detail );
            $retry  = $this->is_retryable_code( $code );

            $this->mark_failed( $product_id, $code, $msg );
            if ( ! $retry ) {
                $this->unschedule_product_actions( $product_id );
            }

            return [
                'status'          => 'failed',
                'error_code'      => $code,
                'error'           => $msg,
                'retry'           => $retry,
                'is_known'        => false,
                'uncertain_count' => 0,
            ];
        } finally {
            $this->release_lock( $product_id );
        }
    }

    /**
     * Mark remaining queued products as failed when daily quota is exhausted.
     *
     * @param int[]  $product_ids Batch product IDs.
     * @param int    $except_id   Product ID already marked failed.
     * @param string $message     User-facing quota message.
     */
    public function fail_remaining_for_quota( array $product_ids, int $except_id, string $message ): void {
        $this->cancel_pending_scheduled_actions();

        foreach ( $product_ids as $raw_id ) {
            $id = (int) $raw_id;
            if ( $id === $except_id || $id <= 0 ) {
                continue;
            }
            $status = (string) get_post_meta( $id, '_mosh_ai_status', true );
            if ( in_array( $status, [ 'queued', 'retrying' ], true ) ) {
                $this->mark_failed( $id, 'quota_daily', $message );
            }
        }
    }

    /**
     * Summarise current progress for a list of product IDs (used by the live poller).
     *
     * @param int[] $product_ids
     * @return array<string, mixed>
     */
    public function get_batch_status( array $product_ids ): array {
        $done         = 0;
        $failed       = 0;
        $queued       = 0;
        $retrying     = 0;
        $quota_hit    = false;
        $last_error   = '';
        $next_queued  = 0;

        foreach ( $product_ids as $raw_id ) {
            $id     = (int) $raw_id;
            $status = (string) get_post_meta( $id, '_mosh_ai_status', true );
            $code   = (string) get_post_meta( $id, '_mosh_ai_error_code', true );

            if ( $status === 'done' ) {
                $done++;
            } elseif ( $status === 'failed' ) {
                $failed++;
                if ( $code === 'quota_daily' ) {
                    $quota_hit  = true;
                    $last_error = (string) get_post_meta( $id, '_mosh_ai_error', true );
                }
            } elseif ( $status === 'retrying' ) {
                $retrying++;
            } else {
                $queued++;
                if ( $next_queued === 0 ) {
                    $next_queued = $id;
                }
            }
        }

        return [
            'total'       => count( $product_ids ),
            'done'        => $done,
            'failed'      => $failed,
            'queued'      => $queued,
            'retrying'    => $retrying,
            'completed'   => $done + $failed,
            'finished'    => ( $queued + $retrying ) === 0,
            'quota_hit'   => $quota_hit,
            'last_error'  => $last_error,
            'next_queued' => $next_queued,
        ];
    }

    /**
     * Reconstruct the AI item array from an existing WooCommerce product.
     * Looks up the language-independent 'variant' attribute first, with a
     * backwards-compatible fallback for v1.0.0 products saved under the translated label.
     *
     * @param object $product WC_Product instance.
     * @return array{ name: string, variant: string, price: string }
     */
    public static function build_item_from_product( object $product ): array {
        $variant          = '';
        $translated_label = __( 'Variant', 'moshia-bulk-import' );

        foreach ( $product->get_attributes() as $key => $attribute ) {
            $attr_name = method_exists( $attribute, 'get_name' ) ? (string) $attribute->get_name() : '';
            if (
                strcasecmp( (string) $key, self::VARIANT_ATTR_KEY ) === 0 ||
                strcasecmp( $attr_name, self::VARIANT_ATTR_KEY ) === 0 ||
                strcasecmp( $attr_name, 'Variant' ) === 0 ||
                strcasecmp( $attr_name, $translated_label ) === 0
            ) {
                $options = method_exists( $attribute, 'get_options' ) ? $attribute->get_options() : [];
                $variant = isset( $options[0] ) ? (string) $options[0] : '';
                break;
            }
        }

        return [
            'name'    => (string) $product->get_name(),
            'variant' => $variant,
            'price'   => (string) $product->get_regular_price(),
        ];
    }

    private function cancel_pending_scheduled_actions(): void {
        if ( self::has_action_scheduler() ) {
            as_unschedule_all_actions( self::AS_HOOK, null, self::AS_GROUP );
        }
    }

    private function unschedule_product_actions( int $product_id ): void {
        if ( self::has_action_scheduler() ) {
            as_unschedule_all_actions( self::AS_HOOK, [ 'product_id' => $product_id, 'force' => false ], self::AS_GROUP );
            as_unschedule_all_actions( self::AS_HOOK, [ 'product_id' => $product_id, 'force' => true ], self::AS_GROUP );
        }
    }

    private function acquire_lock( int $product_id ): bool {
        $now      = time();
        $existing = (int) get_post_meta( $product_id, '_mosh_ai_lock', true );
        if ( $existing > 0 && ( $now - $existing ) < self::LOCK_TTL ) {
            return false;
        }
        update_post_meta( $product_id, '_mosh_ai_lock', (string) $now );
        return true;
    }

    private function release_lock( int $product_id ): void {
        delete_post_meta( $product_id, '_mosh_ai_lock' );
    }

    private function is_retryable_code( string $code ): bool {
        return in_array( $code, [ 'rate_limited', 'overloaded', 'timeout' ], true );
    }

    private function mark_failed( int $product_id, string $code, string $message ): void {
        update_post_meta( $product_id, '_mosh_ai_status', 'failed' );
        update_post_meta( $product_id, '_mosh_ai_error_code', sanitize_text_field( $code ) );
        update_post_meta( $product_id, '_mosh_ai_error', sanitize_text_field( $message ) );
    }

    public function message_for_code( string $code, string $detail ): string {
        return match ( $code ) {
            'no_api_key'       => __( 'No API key configured. Add one in WooCommerce > Moshia Settings.', 'moshia-bulk-import' ),
            'quota_daily'      => __( 'Daily quota or API credit limit reached. Try again tomorrow or top up your API plan.', 'moshia-bulk-import' ),
            'rate_limited'     => __( 'Rate limit reached. The job will retry automatically.', 'moshia-bulk-import' ),
            'overloaded'       => __( 'AI service is temporarily overloaded. Try again in a few minutes.', 'moshia-bulk-import' ),
            'auth'             => __( 'API key rejected. Check your API key in Moshia Settings.', 'moshia-bulk-import' ),
            'model_not_found'  => __( 'Model not found. Check the model selected in Moshia Settings.', 'moshia-bulk-import' ),
            'bad_request'      => __( 'The AI provider rejected this request.', 'moshia-bulk-import' )
                . ( $detail !== '' ? ' ' . mb_substr( $detail, 0, 140 ) : '' ),
            'network'          => __( 'Network error: server cannot reach the AI API.', 'moshia-bulk-import' ),
            'timeout'          => __( 'Request timed out. Retry from the Products list if needed.', 'moshia-bulk-import' ),
            'invalid_response' => __( 'The AI model returned an unexpected format. Try regenerating or switching models.', 'moshia-bulk-import' ),
            default            => __( 'AI request failed.', 'moshia-bulk-import' )
                . ( $detail !== '' ? ' ' . mb_substr( $detail, 0, 120 ) : '' ),
        };
    }

    /**
     * Build a concrete provider instance for a given provider/key/model combination.
     */
    public static function create_provider_instance(
        string $provider_name,
        string $api_key,
        string $model,
        string $thinking = 'low'
    ): ?Abstract_Provider {
        if ( $api_key === '' ) {
            return null;
        }

        return match ( $provider_name ) {
            'openai' => new OpenAI_Provider( $api_key, $model ),
            'claude' => new Claude_Provider( $api_key, $model ),
            default  => new Gemini_Provider( $api_key, $model, $thinking ),
        };
    }

    private function get_provider(): ?AI_Provider {
        $provider_name = (string) get_option( 'mosh_ai_provider', 'gemini' );
        $model         = self::get_model_for_provider( $provider_name );

        switch ( $provider_name ) {
            case 'openai':
                $key = (string) get_option( 'mosh_openai_api_key', '' );
                return self::create_provider_instance( 'openai', $key, $model );

            case 'claude':
                $key = (string) get_option( 'mosh_anthropic_api_key', '' );
                return self::create_provider_instance( 'claude', $key, $model );

            default:
                $key      = (string) get_option( 'mosh_gemini_api_key', '' );
                $thinking = (string) get_option( 'mosh_gemini_thinking', 'low' );
                return self::create_provider_instance( 'gemini', $key, $model, $thinking );
        }
    }

    private function apply_description( int $product_id, array $desc ): void {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return;
        }

        if ( ! empty( $desc['long_description'] ) ) {
            $product->set_description( wp_kses_post( (string) $desc['long_description'] ) );
        }
        if ( ! empty( $desc['short_description'] ) ) {
            $product->set_short_description( sanitize_text_field( (string) $desc['short_description'] ) );
        }
        if ( ! empty( $desc['slug'] ) ) {
            $slug = sanitize_title( (string) $desc['slug'] );
            if ( $slug !== '' ) {
                $product->set_slug( $slug );
            }
        }

        // Apply AI-extracted attributes without clobbering existing attributes (e.g. Variant).
        if ( ! empty( $desc['attributes'] ) && is_array( $desc['attributes'] ) ) {
            $existing      = $product->get_attributes();
            $existing_keys = [];
            foreach ( $existing as $attr ) {
                if ( method_exists( $attr, 'get_name' ) ) {
                    $existing_keys[] = strtolower( (string) $attr->get_name() );
                }
            }

            foreach ( $desc['attributes'] as $item_attr ) {
                $label = sanitize_text_field( (string) ( $item_attr['label'] ?? '' ) );
                $value = sanitize_text_field( (string) ( $item_attr['value'] ?? '' ) );
                if ( $label === '' || $value === '' || in_array( strtolower( $label ), $existing_keys, true ) ) {
                    continue;
                }
                $wc_attr = new \WC_Product_Attribute();
                $wc_attr->set_name( $label );
                $wc_attr->set_options( [ $value ] );
                $wc_attr->set_visible( true );
                $existing[]      = $wc_attr;
                $existing_keys[] = strtolower( $label );
            }

            $product->set_attributes( $existing );
        }

        $product->save();

        if ( ! empty( $desc['meta_description'] ) ) {
            $meta_desc = sanitize_text_field( (string) $desc['meta_description'] );
            update_post_meta( $product_id, '_yoast_wpseo_metadesc', $meta_desc );
            update_post_meta( $product_id, 'rank_math_description', $meta_desc );
        }
        if ( ! empty( $desc['focus_keyword'] ) ) {
            $focus_kw = sanitize_text_field( (string) $desc['focus_keyword'] );
            update_post_meta( $product_id, '_yoast_wpseo_focuskw', $focus_kw );
            update_post_meta( $product_id, 'rank_math_focus_keyword', $focus_kw );
        }
        if ( ! empty( $desc['brand'] ) ) {
            $brand = sanitize_text_field( (string) $desc['brand'] );
            if ( $brand !== '' ) {
                update_post_meta( $product_id, '_mosh_brand', $brand );
                // Populate WooCommerce's built-in Product Brands taxonomy when available.
                if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ) ) {
                    wp_set_object_terms( $product_id, $brand, 'product_brand', false );
                }
            }
        }

        // Persist AI-reported uncertain fields so reviewers see exactly what to verify (B24).
        $uncertain = [];
        if ( ! empty( $desc['uncertain_fields'] ) && is_array( $desc['uncertain_fields'] ) ) {
            foreach ( $desc['uncertain_fields'] as $fact ) {
                $clean = sanitize_text_field( (string) $fact );
                if ( $clean !== '' ) {
                    $uncertain[] = $clean;
                }
            }
        }
        if ( ! empty( $uncertain ) ) {
            update_post_meta( $product_id, '_mosh_ai_uncertain', $uncertain );
        } else {
            delete_post_meta( $product_id, '_mosh_ai_uncertain' );
        }
    }
}