<?php
/**
 * Claude (Anthropic) Provider.
 *
 * Implements AI_Provider using Anthropic's Messages API.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Claude_Provider extends Abstract_Provider {

    // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Supports WordPress 6.0+.
    private const API_URL           = 'https://api.anthropic.com/v1/messages';
    private const ANTHROPIC_VERSION = '2023-06-01';

    public function __construct( string $api_key, string $model = 'claude-haiku-5-5' ) {
        parent::__construct( $api_key, $model );
    }

    protected function send_request( string $system_prompt, string $user_prompt ): string|\WP_Error {
        $payload = wp_json_encode( [
            'model'      => $this->model,
            'max_tokens' => 2048,
            'system'     => $system_prompt,
            'messages'   => [
                [ 'role' => 'user', 'content' => $user_prompt ],
            ],
        ] );

        $response = wp_remote_post( self::API_URL, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Content-Type'      => 'application/json',
                'x-api-key'         => $this->api_key,
                'anthropic-version' => self::ANTHROPIC_VERSION,
            ],
            'body'    => $payload,
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        $body        = wp_remote_retrieve_body( $response );

        if ( $status_code !== 200 ) {
            return $this->map_http_error( $status_code, $body );
        }

        $data = json_decode( $body, true );
        if ( ! isset( $data['content'][0]['text'] ) ) {
            return new \WP_Error( 'empty_response', 'Claude returned no content.' );
        }

        return (string) $data['content'][0]['text'];
    }

    protected function check_connection(): bool|\WP_Error {
        $endpoint = 'https://api.anthropic.com/v1/models/' . rawurlencode( $this->model );
        $response = wp_remote_get( $endpoint, [
            'timeout' => 15,
            'headers' => [
                'x-api-key'         => $this->api_key,
                'anthropic-version' => self::ANTHROPIC_VERSION,
            ],
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        if ( $status_code !== 200 ) {
            return $this->map_http_error( $status_code, wp_remote_retrieve_body( $response ) );
        }

        return true;
    }

    private function map_http_error( int $status_code, string $body ): \WP_Error {
        $decoded  = json_decode( $body, true );
        $err_type = strtolower( (string) ( $decoded['error']['type'] ?? '' ) );
        $err_msg  = (string) ( $decoded['error']['message'] ?? $body );
        $detail   = sprintf( 'Anthropic HTTP %d (%s): %s', $status_code, $err_type ?: 'error', $err_msg );

        if ( $status_code === 404 || $err_type === 'not_found_error' ) {
            return new \WP_Error( 'model_not_found', $detail );
        }

        if (
            $status_code === 401 ||
            $status_code === 403 ||
            $err_type === 'authentication_error' ||
            $err_type === 'permission_error'
        ) {
            return new \WP_Error( 'auth', $detail );
        }

        if ( $status_code === 429 || $err_type === 'rate_limit_error' ) {
            return new \WP_Error( 'rate_limited', $detail );
        }

        if ( in_array( $status_code, [ 500, 502, 503, 529 ], true ) || $err_type === 'overloaded_error' ) {
            return new \WP_Error( 'overloaded', $detail );
        }

        if ( $status_code === 400 || $err_type === 'invalid_request_error' ) {
            if ( stripos( $err_msg, 'credit balance' ) !== false ) {
                return new \WP_Error( 'quota_daily', $detail );
            }
            return new \WP_Error( 'bad_request', $detail );
        }

        return new \WP_Error( 'api_error', $detail );
    }
}