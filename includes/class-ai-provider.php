<?php
/**
 * AI Provider interface.
 *
 * Every provider (Gemini, OpenAI, Claude) implements this single contract.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

interface AI_Provider {

    /**
     * Generate a complete SEO description for one product.
     * Knowledge assessment is handled internally in a single call.
     *
     * @param array $item    { name: string, variant: string, price: string }
     * @param array $context { industry: string, tone: string, length: string }
     *
     * @return array {
     *   is_known:          bool     — true = specific content written, false = generic
     *   long_description:  string   — HTML
     *   short_description: string   — plain text
     *   slug:              string
     *   brand:             string
     *   meta_description:  string
     *   focus_keyword:     string
     *   attributes:        array    — list of { label: string, value: string }
     *   uncertain_fields:  array    — unverifiable facts flagged by the model
     *   error_code:        string   — canonical code on failure, empty string on success
     *   error_detail:      string   — raw diagnostic detail on failure
     * }
     */
    public function generate( array $item, array $context ): array;
}