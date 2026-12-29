<?php
/**
 * OpenAI Provider.
 *
 * Implements AI_Provider using OpenAI's Chat Completions API.
 * Uses max_completion_tokens and omits temperature for reasoning models
 * (gpt-5*, gpt-6*, o-series) so current and legacy models both work cleanly.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class OpenAI_Provider extends Abstract_Provider {

    // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Supports WordPress 6.0+.
    private const API_URL = 'https://api.openai.com/v1/chat/completions';

    public function __construct( string $api_key, string $model = 'gpt-5-mini' ) {
        parent::__construct( $api_key, $model );
    }

    protected function send_request( string $system_prompt, string $user_prompt ): string|\WP_Error {
        $is_reasoning = (bool) preg_match( '/^(?:gpt-5|gpt-6|o[1-9])(?:[-.]|$)/i', $this->model );

        $request_data = [
            'model'                 => $this->model,
            'messages'              => [
                [ 'role' => 'system', 'content' => $system_prompt ],
                [ 'role' => 'user',   'content' => $user_prompt ],
            ],
            'response_format'       => [ 'type' => 'json_object' ],
            'max_completion_tokens' => $is_reasoning ? 2048 : 1024,
        ];

        if ( $is_reasoning ) {
            // Keep hidden reasoning tokens low to protect BYO-API users' token budgets.
            // o1-mini does not accept reasoning_effort; all gpt-5*, gpt-6*, o3*, o4* accept "low".
            if ( ! str_starts_with( strtolower( $this->model ), 'o1-mini' ) ) {
                $request_data['reasoning_effort'] = 'low';
            }
        } else {
            // Standard models accept temperature; reasoning models reject custom temperature.
            $request_data['temperature'] = 0.7;
        }

        $response = wp_remote_post( self::API_URL, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $this->api_key,
            ],
            'body'    => wp_json_encode( $request_data ),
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
        if ( ! isset( $data['choices'][0]['message']['content'] ) ) {
            return new \WP_Error( 'empty_response', 'OpenAI returned no content.' );
        }

        return (string) $data['choices'][0]['message']['content'];
    }

    protected function check_connection(): true|\WP_Error {
        $endpoint = 'https://api.openai.com/v1/models/' . rawurlencode( $this->model );
        $response = wp_remote_get( $endpoint, [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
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
        $err_code = strtolower( (string) ( $decoded['error']['code'] ?? '' ) );
        $err_type = strtolower( (string) ( $decoded['error']['type'] ?? '' ) );
        $err_msg  = (string) ( $decoded['error']['message'] ?? $body );
        $detail   = sprintf( 'OpenAI HTTP %d (%s): %s', $status_code, $err_code ?: $err_type ?: 'error', $err_msg );

        if ( $err_code === 'model_not_found' || $status_code === 404 ) {
            return new \WP_Error( 'model_not_found', $detail );
        }

        if (
            $status_code === 401 ||
            $status_code === 403 ||
            $err_code === 'invalid_api_key' ||
            $err_type === 'authentication_error'
        ) {
            return new \WP_Error( 'auth', $detail );
        }

        if ( $err_code === 'insufficient_quota' || $err_type === 'insufficient_quota' ) {
            return new \WP_Error( 'quota_daily', $detail );
        }

        if ( $status_code === 429 || $err_code === 'rate_limit_exceeded' ) {
            return new \WP_Error( 'rate_limited', $detail );
        }

        if ( in_array( $status_code, [ 500, 502, 503, 504 ], true ) || $err_type === 'server_error' ) {
            return new \WP_Error( 'overloaded', $detail );
        }

        if ( $status_code === 400 || $err_type === 'invalid_request_error' ) {
            return new \WP_Error( 'bad_request', $detail );
        }

        return new \WP_Error( 'api_error', $detail );
    }
}