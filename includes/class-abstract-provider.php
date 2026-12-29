<?php
/**
 * Abstract AI Provider — shared retry, JSON parsing, validation, and error mapping.
 *
 * Concrete providers only implement send_request() with their REST endpoint and
 * provider-specific HTTP error classification.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class Abstract_Provider implements AI_Provider {

    protected const TIMEOUT     = 60;
    protected const MAX_RETRIES = 2;

    protected string $api_key;
    protected string $model;

    public function __construct( string $api_key, string $model ) {
        $this->api_key = $api_key;
        $this->model   = $model;
    }

    /**
     * Send the system + user prompts to the provider API and return raw text,
     * or a WP_Error whose code is a canonical Moshia error code.
     */
    abstract protected function send_request( string $system_prompt, string $user_prompt ): string|\WP_Error;

    /**
     * Perform a lightweight zero-token model lookup to verify the API key and model ID.
     */
    abstract protected function check_connection(): bool|\WP_Error;

    /**
     * Verify that the configured API key and model ID are accepted by the provider.
     *
     * @return array{ ok: bool, error_code: string, error_detail: string, model: string }
     */
    public function test_connection(): array {
        $res = $this->check_connection();
        if ( is_wp_error( $res ) ) {
            $classified = $this->classify_wp_error( $res );
            return [
                'ok'           => false,
                'error_code'   => $classified['code'],
                'error_detail' => $classified['detail'],
                'model'        => $this->model,
            ];
        }

        return [
            'ok'           => true,
            'error_code'   => '',
            'error_detail' => '',
            'model'        => $this->model,
        ];
    }

    public function generate( array $item, array $context ): array {
        $system_prompt = Prompt_Builder::system_prompt( $context );
        $user_prompt   = Prompt_Builder::user_prompt( $item, $context );

        for ( $attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++ ) {
            $response = $this->send_request( $system_prompt, $user_prompt );

            if ( is_wp_error( $response ) ) {
                $classified = $this->classify_wp_error( $response );
                return $this->empty_description( $classified['code'], $classified['detail'] );
            }

            $parsed = $this->parse_json_object( $response );

            if ( $parsed !== null && $this->validate_description( $parsed ) ) {
                return $this->normalize_result( $parsed );
            }
        }

        return $this->empty_description(
            'invalid_response',
            'Model did not return valid description JSON after ' . self::MAX_RETRIES . ' attempts.'
        );
    }

    /**
     * Classify a transport-level or provider-level WP_Error into a canonical error code.
     *
     * @return array{ code: string, detail: string }
     */
    protected function classify_wp_error( \WP_Error $error ): array {
        $code   = (string) $error->get_error_code();
        $detail = (string) $error->get_error_message();

        $known = [
            'quota_daily',
            'rate_limited',
            'overloaded',
            'auth',
            'model_not_found',
            'bad_request',
            'network',
            'timeout',
            'empty_response',
            'api_error',
        ];

        if ( in_array( $code, $known, true ) ) {
            return [ 'code' => $code, 'detail' => $detail ];
        }

        // Transport errors from wp_remote_post() (usually code 'http_request_failed').
        if ( str_contains( $detail, 'cURL error 28' ) || stripos( $detail, 'timed out' ) !== false ) {
            return [ 'code' => 'timeout', 'detail' => $detail ];
        }
        if (
            str_contains( $detail, 'cURL error 6' ) ||
            str_contains( $detail, 'cURL error 7' ) ||
            stripos( $detail, 'Could not resolve host' ) !== false
        ) {
            return [ 'code' => 'network', 'detail' => $detail ];
        }

        return [ 'code' => 'api_error', 'detail' => $detail ];
    }

    protected function parse_json_object( string $text ): ?array {
        $text = $this->strip_markdown_fences( $text );
        $data = json_decode( $text, true );

        if ( ! is_array( $data ) || isset( $data[0] ) ) {
            return null;
        }

        return $data;
    }

    protected function strip_markdown_fences( string $text ): string {
        $text = trim( $text );
        $text = (string) preg_replace( '/^```(?:json)?\s*/i', '', $text );
        $text = (string) preg_replace( '/\s*```$/', '', $text );
        return trim( $text );
    }

    protected function validate_description( array $data ): bool {
        $required = [
            'long_description',
            'short_description',
            'slug',
            'brand',
            'meta_description',
            'focus_keyword',
        ];
        foreach ( $required as $field ) {
            if ( ! array_key_exists( $field, $data ) ) {
                return false;
            }
        }
        return is_string( $data['long_description'] ) && trim( $data['long_description'] ) !== '';
    }

    protected function normalize_result( array $parsed ): array {
        $attributes = [];
        if ( isset( $parsed['attributes'] ) && is_array( $parsed['attributes'] ) ) {
            foreach ( $parsed['attributes'] as $attr ) {
                if ( is_array( $attr ) && ! empty( $attr['label'] ) && ! empty( $attr['value'] ) ) {
                    $attributes[] = [
                        'label' => trim( (string) $attr['label'] ),
                        'value' => trim( (string) $attr['value'] ),
                    ];
                }
            }
        }

        $uncertain = [];
        if ( isset( $parsed['uncertain_fields'] ) && is_array( $parsed['uncertain_fields'] ) ) {
            foreach ( $parsed['uncertain_fields'] as $entry ) {
                $text = is_scalar( $entry ) ? trim( (string) $entry ) : '';
                if ( $text !== '' ) {
                    $uncertain[] = $text;
                }
            }
        }

        return [
            'is_known'          => isset( $parsed['is_known'] ) ? (bool) $parsed['is_known'] : false,
            'long_description'  => (string) $parsed['long_description'],
            'short_description' => (string) ( $parsed['short_description'] ?? '' ),
            'slug'              => (string) ( $parsed['slug'] ?? '' ),
            'brand'             => (string) ( $parsed['brand'] ?? '' ),
            'meta_description'  => (string) ( $parsed['meta_description'] ?? '' ),
            'focus_keyword'     => (string) ( $parsed['focus_keyword'] ?? '' ),
            'attributes'        => $attributes,
            'uncertain_fields'  => $uncertain,
            'error_code'        => '',
            'error_detail'      => '',
        ];
    }

    protected function empty_description( string $error_code, string $detail ): array {
        return [
            'is_known'          => false,
            'long_description'  => '',
            'short_description' => '',
            'slug'              => '',
            'brand'             => '',
            'meta_description'  => '',
            'focus_keyword'     => '',
            'attributes'        => [],
            'uncertain_fields'  => [],
            'error_code'        => $error_code,
            'error_detail'      => $detail,
        ];
    }
}
