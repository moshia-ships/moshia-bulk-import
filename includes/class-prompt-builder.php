<?php
/**
 * Prompt Builder — single source of truth for AI copywriting prompts and context.
 *
 * Guarantees identical prompt quality across Gemini, OpenAI, and Claude, and
 * ensures empty store settings fall back cleanly without broken prompt grammar.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Prompt_Builder {

    public const ALLOWED_TONES   = [ 'professional', 'premium', 'plain', 'technical', 'playful' ];
    public const ALLOWED_LENGTHS = [ 'short', 'medium', 'long' ];

    /**
     * Build sanitized generation context from saved WordPress options.
     *
     * @return array{ industry: string, tone: string, length: string }
     */
    public static function context_from_options(): array {
        $industry = trim( (string) get_option( 'mosh_industry', '' ) );
        if ( $industry === '' ) {
            $industry = 'retail store';
        }

        $tone = (string) get_option( 'mosh_tone', 'professional' );
        if ( ! in_array( $tone, self::ALLOWED_TONES, true ) ) {
            $tone = 'professional';
        }

        $length = (string) get_option( 'mosh_desc_length', 'medium' );
        if ( ! in_array( $length, self::ALLOWED_LENGTHS, true ) ) {
            $length = 'medium';
        }

        return [
            'industry' => $industry,
            'tone'     => $tone,
            'length'   => $length,
        ];
    }

    /**
     * System instruction shared by all providers.
     */
    public static function system_prompt( array $context ): string {
        $industry = trim( (string) ( $context['industry'] ?? '' ) );
        if ( $industry === '' ) {
            $industry = 'retail store';
        }

        return "You are an expert e-commerce product copywriter for a {$industry}. "
            . 'You always respond with a single valid JSON object only — no markdown fences, no commentary before or after the JSON.';
    }

    /**
     * Full structured user prompt (knowledge check + category-aware copywriting rules).
     */
    public static function user_prompt( array $item, array $context ): string {
        $name    = trim( (string) ( $item['name'] ?? '' ) );
        $variant = trim( (string) ( $item['variant'] ?? '' ) );
        $price   = trim( (string) ( $item['price'] ?? '' ) );
        $tone    = (string) ( $context['tone'] ?? 'professional' );
        $length  = (string) ( $context['length'] ?? 'medium' );

        $length_instruction = match ( $length ) {
            'short' => 'approximately 60 words',
            'long'  => 'approximately 150 words',
            default => 'approximately 90 words',
        };

        $lines = [
            "Product: {$name}",
        ];
        if ( $variant !== '' ) {
            $lines[] = "Variant/Spec: {$variant}";
        }
        if ( $price !== '' ) {
            $lines[] = "Price: {$price}";
        }
        $lines[] = "Tone: {$tone}";
        $lines[] = "Long description length: {$length_instruction}";

        $product_block = implode( "\n", $lines );

        return "STEP 1 — KNOWLEDGE CHECK (decide this before writing):\n"
            . "Decide whether this is a real, existing product that you recognise well enough to describe its main features accurately.\n"
            . "Product names are often typed informally (missing words like \"Galaxy\", lowercase, extra spaces). Interpret them sensibly.\n\n"
            . "Set \"is_known\": true if you recognise both the brand AND the specific model or product line, and can state its key features without guessing.\n"
            . "Examples: \"Samsung S25 ultra\" (Galaxy S25 Ultra), \"iphone 15 pro\", \"Nike Air Max 270\", \"Panadol Extra\", \"Heineken 600ml\", \"Carlo Rossi California Red Wine\".\n\n"
            . "Set \"is_known\": false if:\n"
            . "- The name is generic with no brand or model (e.g. \"Garri\", \"Cement bag\", \"Red Wine\").\n"
            . "- You do not recognise this specific model or variant, even if you recognise the brand.\n"
            . "- You would have to guess specs or facts to describe it.\n\n"
            . "STEP 2 — WRITE CONTENT:\n"
            . "If is_known is true: write specific, accurate content using real specs and real features.\n"
            . "If is_known is false: write helpful, honest general content for this product category. Do NOT invent facts. Keep bullets general (style, occasion, usage). List any unverifiable facts in uncertain_fields.\n\n"
            . "{$product_block}\n\n"
            . "WRITING RULES:\n"
            . "1. Long description MUST start with the product name in <strong> tags in the first sentence.\n"
            . "2. First paragraph: engaging descriptive prose — what the product is and its key qualities.\n"
            . "3. After the paragraph, add one section heading and 3–4 bullet points using category-appropriate labels:\n"
            . "   - Electronics -> \"Key Features\" | bullets: Display, Processor, Camera, Battery\n"
            . "   - Beverages/wine/spirits -> \"Tasting Notes\" | bullets: Nose, Palate, Finish\n"
            . "   - Food/grocery -> \"Product Details\" | bullets: Origin, Texture, Best Used For\n"
            . "   - Fashion -> \"Product Details\" | bullets: Material, Fit, Care\n"
            . "   - Home/furniture/hardware/building materials -> \"Product Details\" | bullets: Material, Dimensions, Finish, Best Used For\n"
            . "   - Pharmacy/health -> \"Product Information\" | bullets: Active Ingredient, Dosage, Usage\n"
            . "   - Seeds/plants/agriculture -> \"Growing Information\" | bullets: Variety, Planting Season, Spacing, Time to Harvest\n"
            . "   - Sports/gym/fitness -> \"Key Features\" | bullets: Material, Weight or Capacity, Dimensions, Suitable For\n"
            . "   - Beauty/skincare -> \"Product Details\" | bullets: Skin Type, Key Ingredients, How to Use\n"
            . "   - Anything else -> invent a fitting heading and 3–4 bullets suited to that product type. Never skip this section.\n"
            . "4. End the long description with a one-line spec summary (e.g. Size: 70cl | ABV: 21% for spirits, Storage: 256GB | Display: 6.1\" for phones).\n"
            . "5. Short description: ONE punchy sentence only. No bullets. Maximum 15 words.\n"
            . "6. CRITICAL: If you are uncertain about any specific fact, do NOT state it. Add it to uncertain_fields instead.\n"
            . "7. Brand: extract from product name. Empty string if unclear.\n"
            . "8. Slug: lowercase, hyphens only, URL-safe.\n"
            . "9. Meta description: max 155 characters, includes product name and key benefit.\n"
            . "10. Focus keyword: the most valuable SEO keyword phrase for this product.\n\n"
            . "Return ONLY valid JSON — no markdown fences, no explanation:\n"
            . "{\n"
            . "  \"is_known\": true,\n"
            . "  \"long_description\": \"HTML with <strong>, <p>, <ul>, <li> tags\",\n"
            . "  \"short_description\": \"Plain text one sentence\",\n"
            . "  \"slug\": \"url-safe-slug\",\n"
            . "  \"brand\": \"Brand Name or empty string\",\n"
            . "  \"meta_description\": \"SEO meta under 155 chars\",\n"
            . "  \"focus_keyword\": \"primary keyword phrase\",\n"
            . "  \"attributes\": [\n"
            . "    {\"label\": \"Attribute Name\", \"value\": \"Attribute Value\"}\n"
            . "  ],\n"
            . "  \"uncertain_fields\": []\n"
            . '}';
    }
}
