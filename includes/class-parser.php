<?php
/**
 * Parser — core text-to-product extraction engine for Moshia.
 *
 * Turns raw pasted product lists (WhatsApp price lists, supplier sheets,
 * copy-pasted tables) into structured rows with product name, variant/spec,
 * regular price, and optional sale price.
 *
 * Rules:
 * - Category-agnostic: works for electronics, fashion, pharmacy, groceries, etc.
 * - Numbers attached to recognised units are specs, not prices.
 * - Prices are found by tiered scoring (currency > formatted/shorthand > delimited > trailing),
 *   never by blindly grabbing the last number on the line.
 * - Sale pairs ("was ₦5,000 now ₦3,500", "~~$120~~ $89") populate both regular and sale price.
 * - Headings are detected using explicit markers or list context, never silently dropped.
 *
 * @package Moshia
 */

declare( strict_types = 1 );

namespace Moshia;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Parser {

    // Row type constants.
    public const TYPE_PRODUCT = 'product';
    public const TYPE_HEADING = 'heading';
    public const TYPE_EMPTY   = 'empty';
    public const TYPE_FLAGGED = 'flagged';

    // Recognised units — numbers attached to these become specs, not prices.
    private const UNIT_PATTERNS = [
        // Volume
        'litres?', 'liters?', 'ltrs?', 'cl', 'ml', 'l',
        // Weight
        'kgs?', 'mg', 'grams?', 'g', 'lbs?', 'oz',
        // Digital & imaging
        'tb', 'gb', 'mb', 'kb', 'mp',
        // Length & area
        'mm', 'cm', 'metres?', 'meters?', 'inch(?:es)?', 'yards?', 'yds?', 'ft', 'feet',
        // Electrical & mechanical
        'mah', 'wh', 'kwh', 'watts?', 'kw', 'kva', 'volts?', 'mhz', 'ghz', 'hz', 'hp',
        // Packaging & count
        'tablets?', 'caps?(?:ules?)?', 'pcs?', 'pieces?', 'packs?',
        'doz(?:en)?', 'bottles?', 'btls?', 'cans?', 'sachets?',
        'cartons?', 'ctns?', 'rolls?', 'boxes?', 'pairs?', 'sets?',
        'sheets?', 'strips?', 'vials?',
    ];

    // Multi-char apparel patterns (case-insensitive).
    private const APPAREL_CI_PATTERNS = [
        'XXX?[SL]',
        'X[SL]',
        '(?:size|sz)\.?\s*[SML]',
        '(?:UK|EU|US|AU)\s*\d+(?:\.\d+)?',
        '[WL]\d{2,3}',
    ];

    // Column label patterns that mark a line as a heading.
    private const HEADER_PATTERNS = [
        '/^product\s*[\/|,]\s*(?:cl|size|qty|variant|spec)\s*[\/|,]\s*price$/i',
        '/^name\s*[\/|,]\s*(?:size|qty|variant|spec)\s*[\/|,]\s*price$/i',
        '/^item\s*[\/|,]/i',
        '/^[-=*#]{2,}\s*[^0-9]+[-=*#]{2,}$/u',
    ];

    // Currency symbols and ISO codes used for price extraction.
    private const CURRENCY_SYMBOLS = [
        '₦', '\$', '€', '£', '¥', '₹', '₵',
        'KSh', 'NGN', 'USD', 'EUR', 'GBP', 'KES', 'GHS',
        'ZAR', 'CAD', 'AUD', 'XOF', 'XAF', 'UGX', 'TZS',
    ];

    // Reusable regex fragment for a single numeric token (US, EU, or k/m shorthand).
    private const NUM_TOKEN = '\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?';

    /**
     * Parse a block of pasted text into structured rows.
     *
     * @param string $text Raw text, one product per line.
     * @return array<int, array<string, mixed>>
     */
    public function parse( string $text ): array {
        $lines       = $this->split_lines( $text );
        $count       = count( $lines );
        $results     = [];
        $line_number = 0;

        for ( $i = 0; $i < $count; $i++ ) {
            $raw_line = $lines[ $i ];
            $trimmed  = trim( $raw_line );

            if ( $trimmed === '' ) {
                $results[] = $this->make_row( self::TYPE_EMPTY, $raw_line, 0 );
                continue;
            }

            $line_number++;

            if ( $this->is_heading( $trimmed, $lines, $i ) ) {
                $results[] = $this->make_row( self::TYPE_HEADING, $raw_line, $line_number, [
                    'name' => trim( $trimmed, " \t:-=*#" ),
                ] );
                continue;
            }

            $results[] = $this->parse_product_line( $trimmed, $raw_line, $line_number );
        }

        return $results;
    }

    /**
     * Normalise a user-entered or extracted price string into a standard
     * WooCommerce decimal string (e.g. "45000.00"), or null if invalid.
     *
     * Supports:
     * - Currency prefixes/suffixes: "₦9,500", "$999", "450,000 NGN", "29,99 €"
     * - Shorthand multipliers: "45k", "₦45.5k", "1.2m"
     * - US/NG thousands commas: "450,000", "1,299.50"
     * - European dot-thousands & comma-decimals: "1.299,00", "29,99", "450.000"
     */
    public static function normalize_price( string $raw ): ?string {
        $clean = trim( $raw );
        if ( $clean === '' ) {
            return null;
        }

        // Strip known currency symbols and ISO codes.
        $curr_alt = implode( '|', self::CURRENCY_SYMBOLS );
        $clean    = (string) preg_replace( '/(?<![a-zA-Z])(?:' . $curr_alt . ')(?![a-zA-Z])/iu', '', $clean );
        // Also strip symbol characters glued directly to digits (e.g. "₦45k", "5000₦").
        $clean = str_replace( [ '₦', '$', '€', '£', '¥', '₹', '₵' ], '', $clean );
        $clean = trim( $clean );

        if ( $clean === '' ) {
            return null;
        }

        // Detect k / m shorthand suffix (e.g. "45k", "1.5m", "1,5m").
        $multiplier = 1.0;
        if ( preg_match( '/^([0-9.,]+)\s*([km])$/i', $clean, $m ) ) {
            $clean      = $m[1];
            $multiplier = strtolower( $m[2] ) === 'm' ? 1000000.0 : 1000.0;
        }

        // Only digits, dots, and commas may remain.
        if ( ! preg_match( '/^\d[\d.,]*$/', $clean ) ) {
            return null;
        }

        $numeric = self::parse_locale_number( $clean );
        if ( $numeric === null || $numeric < 0 ) {
            return null;
        }

        return number_format( $numeric * $multiplier, 2, '.', '' );
    }

    /**
     * Convert a locale-formatted numeric string (no currency, no suffix) to float.
     */
    private static function parse_locale_number( string $num ): ?float {
        $has_dot   = str_contains( $num, '.' );
        $has_comma = str_contains( $num, ',' );

        if ( $has_dot && $has_comma ) {
            $last_dot   = strrpos( $num, '.' );
            $last_comma = strrpos( $num, ',' );
            if ( $last_comma > $last_dot ) {
                // European: 1.299,00
                $num = str_replace( '.', '', $num );
                $num = str_replace( ',', '.', $num );
            } else {
                // US / NG: 1,299.00
                $num = str_replace( ',', '', $num );
            }
        } elseif ( $has_comma ) {
            if ( preg_match( '/^\d{1,3}(?:,\d{3})+$/', $num ) ) {
                // Thousands separator: 9,500 or 450,000
                $num = str_replace( ',', '', $num );
            } elseif ( preg_match( '/^\d+,\d{1,2}$/', $num ) ) {
                // European decimal comma: 29,99 or 19,5
                $num = str_replace( ',', '.', $num );
            } else {
                return null;
            }
        } elseif ( $has_dot ) {
            if ( preg_match( '/^\d{1,3}(?:\.\d{3})+$/', $num ) ) {
                // European thousands separator: 1.299 or 450.000
                $num = str_replace( '.', '', $num );
            } elseif ( substr_count( $num, '.' ) > 1 ) {
                return null;
            }
        }

        return is_numeric( $num ) ? (float) $num : null;
    }

    private function split_lines( string $text ): array {
        $text = str_replace( [ "\r\n", "\r" ], "\n", $text );
        return explode( "\n", $text );
    }

    /**
     * Decide whether a line is a section/column heading.
     *
     * Explicit header patterns (column labels, decorative dividers, trailing colon)
     * are always headings. Bare ALL-CAPS lines without digits are headings ONLY
     * when followed by a product line that contains a price or digits — so a list
     * of ALL-CAPS product names without prices is flagged for review, not discarded.
     *
     * @param string   $line  Trimmed current line.
     * @param string[] $lines All lines in the paste.
     * @param int      $index Current index in $lines.
     */
    private function is_heading( string $line, array $lines, int $index ): bool {
        foreach ( self::HEADER_PATTERNS as $pattern ) {
            if ( preg_match( $pattern, $line ) ) {
                return true;
            }
        }

        // Trailing colon with no digits (e.g. "DRINKS:", "Phones & Tablets:").
        if ( str_ends_with( $line, ':' ) && strlen( $line ) <= 45 && ! preg_match( '/\d/', $line ) ) {
            return true;
        }

        // ALL-CAPS + no digits + short: only a heading if followed by a priced/numbered line.
        $cleaned = (string) preg_replace( '/[\s\/|\-—–&]+/u', '', $line );
        $upper   = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $cleaned ) : strtoupper( $cleaned );

        if (
            $cleaned !== '' &&
            strlen( $cleaned ) <= 40 &&
            $upper === $cleaned &&
            ! preg_match( '/\d/', $cleaned )
        ) {
            $word_count = count( preg_split( '/\s+/', $line ) ?: [] );
            if ( $word_count <= 4 && $this->next_non_empty_has_price_or_digits( $lines, $index ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Look ahead to the next non-empty line to check whether it looks like a product entry.
     *
     * @param string[] $lines All lines.
     * @param int      $index Current line index.
     */
    private function next_non_empty_has_price_or_digits( array $lines, int $index ): bool {
        $total = count( $lines );
        for ( $j = $index + 1; $j < $total; $j++ ) {
            $next = trim( $lines[ $j ] );
            if ( $next === '' ) {
                continue;
            }
            return (bool) preg_match( '/\d/', $next );
        }
        return false;
    }

    private function parse_product_line( string $line, string $raw, int $line_number ): array {
        $flags      = [];
        $variant    = '';
        $specs      = [];
        $price      = '';
        $sale_price = '';

        // Strip leading numbering: "1. " or "2) " or "• " / "- " bullet, but NOT "818 " or "4th ".
        $work = (string) preg_replace( '/^(?:\d+[.)]|[•●▪◦*])\s+/u', '', $line );

        // Normalise tabs to our delimiter.
        $work = (string) preg_replace( '/\t+/', ' — ', $work );

        // Extract explicit sale price pairs first ("was ₦5,000 now ₦3,500", "~~$120~~ $89").
        $work = $this->extract_sale_prices( $work, $price, $sale_price );

        // Mask unit-attached numbers & display resolutions so they can't be picked as price.
        $work = $this->extract_unit_specs( $work, $specs );
        $work = $this->extract_resolution_specs( $work, $specs );
        $work = $this->extract_apparel_specs( $work, $specs );
        $work = $this->extract_inch_symbol( $work, $specs );

        // Find single regular price from what remains (if sale extractor didn't already find one).
        if ( $price === '' ) {
            $work = $this->extract_price( $work, $price );
        }

        if ( ! empty( $specs ) ) {
            $variant = implode( ' / ', $specs );
        }

        $name = $this->clean_name( $work );
        if ( $name === '' ) {
            $flags[] = 'no-name';
        }
        if ( $price === '' ) {
            $flags[] = 'no-price';
        }

        $type = empty( $flags ) ? self::TYPE_PRODUCT : self::TYPE_FLAGGED;

        return $this->make_row( $type, $raw, $line_number, [
            'name'       => $name,
            'variant'    => $variant,
            'price'      => $price,
            'sale_price' => $sale_price,
            'flags'      => $flags,
        ] );
    }

    /**
     * Detect regular + sale price pairs before single-price extraction.
     *
     * Examples:
     * - "Jollof Rice Mix was ₦5,000 now ₦3,500"
     * - "Sneakers ~~$120~~ $89.99"
     * - "Rice ₦60,000 -> ₦52,000"
     */
    private function extract_sale_prices( string $line, string &$regular_price, string &$sale_price ): string {
        $curr_alt = implode( '|', self::CURRENCY_SYMBOLS );
        $p_expr   = '(?:(?:' . $curr_alt . ')\s*)?(?:' . self::NUM_TOKEN . ')(?:\s*[km])?(?:\s*(?:' . $curr_alt . '))?';

        $patterns = [
            // "was ₦5,000 now ₦3,500" / "old 25k new 18k" / "(was ₦5,000) now ₦3,500"
            '/\(?\b(?:was|before|old|from|rrp)\s*:?\s*(' . $p_expr . ')\)?\s*[,\/\-—–]?\s*\b(?:now|new|sale|promo)\s*:?\s*(' . $p_expr . ')/iu',
            // WhatsApp strikethrough: "~~₦5,000~~ ₦3,500" or "~₦5,000~ ₦3,500"
            '/~+(' . $p_expr . ')~+\s*(?:now\s*)?(' . $p_expr . ')/iu',
            // Arrow: "₦60,000 -> ₦52,000" or "$120 → $89"
            '/(' . $p_expr . ')\s*(?:->|→|=>)\s*(' . $p_expr . ')/iu',
        ];

        foreach ( $patterns as $pattern ) {
            if ( preg_match( $pattern, $line, $m ) ) {
                $p1 = self::normalize_price( $m[1] );
                $p2 = self::normalize_price( $m[2] );

                if ( $p1 !== null && $p2 !== null ) {
                    $f1 = (float) $p1;
                    $f2 = (float) $p2;
                    if ( $f1 > $f2 ) {
                        $regular_price = $p1;
                        $sale_price    = $p2;
                    } else {
                        $regular_price = $p2;
                        $sale_price    = $f1 < $f2 ? $p1 : '';
                    }
                    return str_replace( $m[0], ' ', $line );
                }
            }
        }

        return $line;
    }

    private function extract_unit_specs( string $line, array &$specs ): string {
        $alt = implode( '|', self::UNIT_PATTERNS );

        // Parenthesised first: "(60 caps)", "(50kg bag)", "(16 tablets)".
        $paren = '/\(\s*(\d+(?:[.,]\d+)?)\s*(' . $alt . ')(?:\s+\w+)?\s*\)/i';
        $line  = (string) preg_replace_callback( $paren, static function ( array $m ) use ( &$specs ): string {
            // Preserve cellular generation tokens like "(5G)".
            if ( preg_match( '/^[2-5]G$/', $m[1] . $m[2] ) ) {
                return $m[0];
            }
            $specs[] = $m[1] . $m[2];
            return ' ';
        }, $line );

        // Inline: "70cl", "70g", "500mg", "256GB", "20000mAh", "1.5HP", "2L".
        $pattern = '/(?<!\w)(\d+(?:[.,]\d+)?)\s*(' . $alt . ')(?!\w)/i';
        $line    = (string) preg_replace_callback( $pattern, static function ( array $m ) use ( &$specs ): string {
            $token = $m[1] . $m[2];
            // Do not strip mobile network generations (2G/3G/4G/5G) from product names.
            if ( preg_match( '/^[2-5]G$/', $token ) ) {
                return $m[0];
            }
            $specs[] = $token;
            return ' ';
        }, $line );

        return $line;
    }

    /**
     * Mask display resolutions like 4K, 5K, 8K (when NOT preceded by a currency symbol)
     * so they become specs rather than "k" shorthand prices.
     */
    private function extract_resolution_specs( string $line, array &$specs ): string {
        $curr_alt = implode( '|', self::CURRENCY_SYMBOLS );
        $pattern  = '/(?<!\w)(?<!₦)(?<!\$)(?<!€)(?<!£)(?<!¥)(?<!₹)(?<!₵)([458]K)(?!\w)/';

        return (string) preg_replace_callback( $pattern, static function ( array $m ) use ( &$specs, $curr_alt, $line ): string {
            // Guard against "NGN 4K" / "USD 5K" where a currency code precedes it.
            if ( preg_match( '/(?:' . $curr_alt . ')\s*' . preg_quote( $m[1], '/' ) . '/i', $line ) ) {
                return $m[0];
            }
            $specs[] = $m[1];
            return ' ';
        }, $line );
    }

    private function extract_apparel_specs( string $line, array &$specs ): string {
        // Multi-character apparel patterns (case-insensitive, lookarounds keep adjacent tokens intact).
        foreach ( self::APPAREL_CI_PATTERNS as $pat ) {
            $full = '/(?<=^|\s|[,\/])(' . $pat . ')(?=\s|$|[,\/])/i';
            $line = (string) preg_replace_callback( $full, static function ( array $m ) use ( &$specs ): string {
                $val     = (string) preg_replace( '/^(?:size|sz)\.?\s*/i', '', trim( $m[1] ) );
                $specs[] = strtoupper( $val );
                return '';
            }, $line );
        }

        // Single-letter sizes S, M, L: case-sensitive uppercase so stray lowercase letters aren't eaten.
        $line = (string) preg_replace_callback(
            '/(?<=^|\s|[,\/])([SML])(?=\s|$|[,\/])/',
            static function ( array $m ) use ( &$specs ): string {
                $specs[] = $m[1];
                return '';
            },
            $line
        );

        return $line;
    }

    private function extract_inch_symbol( string $line, array &$specs ): string {
        return (string) preg_replace_callback(
            '/\b(\d+(?:\.\d+)?)\s*["″]/u',
            static function ( array $m ) use ( &$specs ): string {
                $specs[] = $m[1] . '"';
                return ' ';
            },
            $line
        );
    }

    private function extract_price( string $line, string &$price ): string {
        $curr_alt   = implode( '|', self::CURRENCY_SYMBOLS );
        $num        = self::NUM_TOKEN;
        $candidates = [];

        // Tier 1a: Prefix currency symbol/code + number (with optional k/m suffix).
        // Examples: "₦450,000", "$999", "₦45k", "€1.299,00", "NGN 12,500".
        $pat1a = '/(?<![a-zA-Z])(' . $curr_alt . ')\s*(' . $num . ')([km])?(?![a-zA-Z0-9])/iu';
        if ( preg_match_all( $pat1a, $line, $ms, PREG_SET_ORDER ) ) {
            foreach ( $ms as $m ) {
                $raw_val = $m[2] . ( $m[3] ?? '' );
                $norm    = self::normalize_price( $raw_val );
                if ( $norm === null ) {
                    continue;
                }
                $has_sep      = str_contains( $m[2], ',' ) || str_contains( $m[2], '.' ) || ! empty( $m[3] );
                $candidates[] = [
                    'value' => (float) $norm,
                    'norm'  => $norm,
                    'score' => 100 + ( $has_sep ? 50 : 0 ),
                    'full'  => $m[0],
                ];
            }
        }

        // Tier 1b: Number (with optional k/m suffix) + suffix currency symbol/code.
        // Examples: "450,000 NGN", "29,99 €", "5000₦", "45k NGN".
        $pat1b = '/(?<![a-zA-Z0-9])(' . $num . ')([km])?\s*(' . $curr_alt . ')(?![a-zA-Z])/iu';
        if ( preg_match_all( $pat1b, $line, $ms, PREG_SET_ORDER ) ) {
            foreach ( $ms as $m ) {
                $raw_val = $m[1] . ( $m[2] ?? '' );
                $norm    = self::normalize_price( $raw_val );
                if ( $norm === null ) {
                    continue;
                }
                $has_sep      = str_contains( $m[1], ',' ) || str_contains( $m[1], '.' ) || ! empty( $m[2] );
                $candidates[] = [
                    'value' => (float) $norm,
                    'norm'  => $norm,
                    'score' => 100 + ( $has_sep ? 50 : 0 ),
                    'full'  => $m[0],
                ];
            }
        }

        // Tier 2: Unambiguous formatted price without currency symbol:
        // - Shorthand k/m: "45k", "1.2m" (2+ digits or decimal before k/m).
        // - Thousands separator: "380,000", "1.299,00", "450.000".
        // - Decimal price with 2 decimal digits at end or after delimiter: "19.99", "29,99".
        if ( empty( $candidates ) ) {
            $pat2_km = '/(?<![a-zA-Z0-9])(\d{2,}(?:[.,]\d{1,2})?|\d+[.,]\d{1,2})\s*([km])(?![a-zA-Z0-9])/i';
            if ( preg_match_all( $pat2_km, $line, $ms, PREG_SET_ORDER ) ) {
                foreach ( $ms as $m ) {
                    $norm = self::normalize_price( $m[1] . $m[2] );
                    if ( $norm !== null ) {
                        $candidates[] = [
                            'value' => (float) $norm,
                            'norm'  => $norm,
                            'score' => 75,
                            'full'  => $m[0],
                        ];
                    }
                }
            }

            $pat2_fmt = '/(?<![a-zA-Z0-9])(\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?)(?![a-zA-Z0-9])/';
            if ( preg_match_all( $pat2_fmt, $line, $ms, PREG_SET_ORDER ) ) {
                foreach ( $ms as $m ) {
                    $norm = self::normalize_price( $m[1] );
                    if ( $norm !== null ) {
                        $candidates[] = [
                            'value' => (float) $norm,
                            'norm'  => $norm,
                            'score' => 70,
                            'full'  => $m[0],
                        ];
                    }
                }
            }

            $pat2_dec = '/(?<![a-zA-Z0-9])(\d+[.,]\d{2})(?=\s*$|\s*[—–\-|])/u';
            if ( preg_match_all( $pat2_dec, $line, $ms, PREG_SET_ORDER ) ) {
                foreach ( $ms as $m ) {
                    $norm = self::normalize_price( $m[1] );
                    if ( $norm !== null ) {
                        $candidates[] = [
                            'value' => (float) $norm,
                            'norm'  => $norm,
                            'score' => 60,
                            'full'  => $m[0],
                        ];
                    }
                }
            }
        }

        // Tier 3: Bare number immediately after an explicit price delimiter (— – - : | @ =).
        // Examples: "Polo shirt M — 8500", "Coke 50cl - 500", "Soap @ 450".
        if ( empty( $candidates ) ) {
            $pat3 = '/(?:[—–\-:|@=])\s*(\d+(?:[.,]\d{1,2})?)(?=\s*$|\s*[—–\-|])/u';
            if ( preg_match_all( $pat3, $line, $ms, PREG_SET_ORDER ) ) {
                foreach ( $ms as $m ) {
                    $norm = self::normalize_price( $m[1] );
                    if ( $norm !== null ) {
                        $candidates[] = [
                            'value' => (float) $norm,
                            'norm'  => $norm,
                            'score' => 40,
                            'full'  => $m[0],
                        ];
                    }
                }
            }
        }

        // Tier 4: Bare integer ≥ 4 digits at the very end of the line (last resort).
        // Catches "Nike Air Max 270 45000" and "Panadol Extra (16 tablets) 1200",
        // while refusing 3-digit model numbers like "Nike Air Max 270".
        if ( empty( $candidates ) ) {
            $pat4 = '/(?<![a-zA-Z0-9#])(\d{4,}(?:\.\d{1,2})?)\s*$/';
            if ( preg_match( $pat4, $line, $m ) ) {
                $norm = self::normalize_price( $m[1] );
                if ( $norm !== null ) {
                    $candidates[] = [
                        'value' => (float) $norm,
                        'norm'  => $norm,
                        'score' => 10,
                        'full'  => $m[0],
                    ];
                }
            }
        }

        if ( empty( $candidates ) ) {
            return $line;
        }

        // Highest score wins; larger value breaks ties.
        usort( $candidates, static fn( array $a, array $b ): int =>
            $b['score'] !== $a['score']
                ? $b['score'] <=> $a['score']
                : $b['value'] <=> $a['value']
        );

        $winner = $candidates[0];
        $price  = $winner['norm'];
        $pos    = strpos( $line, $winner['full'] );
        if ( $pos !== false ) {
            $line = substr_replace( $line, ' ', $pos, strlen( $winner['full'] ) );
        }

        return $line;
    }

    private function clean_name( string $text ): string {
        $text = (string) preg_replace( '/\s*[—–\-\/|@=:]+\s*$/u', '', $text );
        $text = (string) preg_replace( '/^\s*[—–\-\/|@=:]+\s*/u', '', $text );
        $text = (string) preg_replace( '/\(\s*\)/', '', $text );
        // Remove dangling empty separators left behind when tokens were extracted (e.g. "T-shirt , / ").
        $text = (string) preg_replace( '/\s*[,\/]+\s*(?=$|[—–\-|])/u', '', $text );
        $text = (string) preg_replace( '/\s+/', ' ', $text );
        return trim( $text, " \t\n\r,-/|:;@" );
    }

    private function make_row( string $type, string $raw, int $line_number, array $data = [] ): array {
        return array_merge( [
            'type'        => $type,
            'raw'         => $raw,
            'line_number' => $line_number,
            'name'        => '',
            'variant'     => '',
            'price'       => '',
            'sale_price'  => '',
            'flags'       => [],
        ], $data );
    }
}