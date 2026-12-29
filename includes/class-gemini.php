<?php
/**
 * Gemini AI Provider.
 *
 * Implements AI_Provider using Google's Gemini REST API via wp_remote_post().
 * API keys are sent in the x-goog-api-key header and never touch the browser.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Gemini_Provider extends Abstract_Provider {

    // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Supports WordPress 6.0+.
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private string $thinking_level;

    public function __construct(
        string $api_key,
        string $model = 'gemini-3.5-flash-lite',
        string $thinking_level = 'low'
    ) {
        parent::__construct( $api_key, $model );
        $this->thinking_level = $thinking_level;
    }

    protected function send_request( string $system_prompt, string $user_prompt ): string|\WP_Error {
        $endpoint = self::API_BASE . rawurlencode( $this->model ) . ':generateContent';

        $supports_thinking = str_starts_with( $this->model, 'gemini-3' ) || str_starts_with( $this->model, 'gemini-4' );
        $thinking          = $supports_thinking
            ? [ 'thinkingConfig' => [ 'thinkingLevel' => $this->thinking_level ] ]
            : [];

        $payload = wp_json_encode( [
            'systemInstruction' => [
                'parts' => [
                    [ 'text' => $system_prompt ],
                ],
            ],
            'contents' => [
                [
                    'parts' => [
                        [ 'text' => $user_prompt ],
                    ],
                ],
            ],
            'generationConfig' => array_merge( [
                'temperature'      => 0.7,
                'topP'             => 0.95,
                'maxOutputTokens'  => 8192,
                'responseMimeType' => 'application/json',
            ], $thinking ),
        ] );

        $response = wp_remote_post( $endpoint, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Content-Type'   => 'application/json',
                'x-goog-api-key' => $this->api_key,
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
        if ( ! isset( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
            return new \WP_Error( 'empty_response', 'Gemini returned no content.' );
        }

        return (string) $data['candidates'][0]['content']['parts'][0]['text'];
    }

    protected function check_connection(): bool|\WP_Error {
        $endpoint = self::API_BASE . rawurlencode( $this->model );
        $response = wp_remote_get( $endpoint, [
            'timeout' => 15,
            'headers' => [
                'x-goog-api-key' => $this->api_key,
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
        $decoded    = json_decode( $body, true );
        $err_status = strtoupper( (string) ( $decoded['error']['status'] ?? '' ) );
        $err_msg    = (string) ( $decoded['error']['message'] ?? $body );
        $detail     = sprintf( 'Gemini HTTP %d (%s): %s', $status_code, $err_status ?: 'ERROR', $err_msg );

        if ( $status_code === 404 || $err_status === 'NOT_FOUND' ) {
            return new \WP_Error( 'model_not_found', $detail );
        }

        if (
            $status_code === 401 ||
            $status_code === 403 ||
            $err_status === 'UNAUTHENTICATED' ||
            $err_status === 'PERMISSION_DENIED' ||
            stripos( $err_msg, 'API key' ) !== false ||
            stripos( $body, 'API_KEY_INVALID' ) !== false
        ) {
            return new \WP_Error( 'auth', $detail );
        }

        if ( $status_code === 429 || $err_status === 'RESOURCE_EXHAUSTED' ) {
            if (
                stripos( $body, 'per_day' ) !== false ||
                stripos( $body, 'perday' ) !== false ||
                stripos( $body, 'daily' ) !== false
            ) {
                return new \WP_Error( 'quota_daily', $detail );
            }
            return new \WP_Error( 'rate_limited', $detail );
        }

        if ( $status_code === 503 || $status_code === 500 || $err_status === 'UNAVAILABLE' ) {
            return new \WP_Error( 'overloaded', $detail );
        }

        if ( $status_code === 400 || $err_status === 'INVALID_ARGUMENT' ) {
            return new \WP_Error( 'bad_request', $detail );
        }

        return new \WP_Error( 'api_error', $detail );
    }
}