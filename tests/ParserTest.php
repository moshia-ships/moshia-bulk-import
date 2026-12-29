<?php
/**
 * Unit tests for Moshia\Parser (bugs B1–B8 + regressions).
 *
 * @package Moshia
 */

declare( strict_types = 1 );

use Moshia\Parser;

final class ParserTest extends Moshia_Base_TestCase {

    private Parser $parser;

    protected function setUp(): void {
        $this->parser = new Parser();
    }

    public function testBaselineLinesStillParseCorrectly(): void {
        $rows = $this->parser->parse( implode( "\n", [
            'Samsung 55" QLED TV — ₦450,000',
            'iPhone 15 Pro 256GB — $999',
            'Cement 50kg bag — ₦9,500',
            'Vitamin C 1000mg 60 caps ₦7,000',
            'HP 250 G8 Laptop 380,000',
            'Polo shirt M — 8500',
            'Panadol Extra (16 tablets) 1200',
        ] ) );

        $this->assertSame( 'Samsung QLED TV', $rows[0]['name'] );
        $this->assertSame( '55"', $rows[0]['variant'] );
        $this->assertSame( '450000.00', $rows[0]['price'] );

        $this->assertSame( 'iPhone 15 Pro', $rows[1]['name'] );
        $this->assertSame( '256GB', $rows[1]['variant'] );
        $this->assertSame( '999.00', $rows[1]['price'] );

        $this->assertSame( 'Cement bag', $rows[2]['name'] );
        $this->assertSame( '50kg', $rows[2]['variant'] );
        $this->assertSame( '9500.00', $rows[2]['price'] );

        $this->assertSame( 'Vitamin C', $rows[3]['name'] );
        $this->assertSame( '1000mg / 60caps', $rows[3]['variant'] );
        $this->assertSame( '7000.00', $rows[3]['price'] );

        $this->assertSame( 'HP 250 G8 Laptop', $rows[4]['name'] );
        $this->assertSame( '380000.00', $rows[4]['price'] );

        $this->assertSame( 'Polo shirt', $rows[5]['name'] );
        $this->assertSame( 'M', $rows[5]['variant'] );
        $this->assertSame( '8500.00', $rows[5]['price'] );

        $this->assertSame( 'Panadol Extra', $rows[6]['name'] );
        $this->assertSame( '16tablets', $rows[6]['variant'] );
        $this->assertSame( '1200.00', $rows[6]['price'] );
    }

    public function testB1ShorthandKMPricesAndResolutionGuard(): void {
        $rows = $this->parser->parse( implode( "\n", [
            'Indomie Chicken 70g carton ₦45k',
            'Generator 3.5kva — 1.2m',
            'AirPods Pro 2 45.5k',
            'Samsung 55" 4K QLED TV — ₦450,000',
            'Power Bank 20000mAh ₦15K',
        ] ) );

        $this->assertSame( 'Indomie Chicken carton', $rows[0]['name'] );
        $this->assertSame( '70g', $rows[0]['variant'] );
        $this->assertSame( '45000.00', $rows[0]['price'] );

        $this->assertSame( 'Generator', $rows[1]['name'] );
        $this->assertSame( '3.5kva', $rows[1]['variant'] );
        $this->assertSame( '1200000.00', $rows[1]['price'] );

        $this->assertSame( 'AirPods Pro 2', $rows[2]['name'] );
        $this->assertSame( '45500.00', $rows[2]['price'] );

        // 4K must be treated as a resolution spec, not 4,000 price.
        $this->assertSame( 'Samsung QLED TV', $rows[3]['name'] );
        $this->assertStringContainsString( '4K', $rows[3]['variant'] );
        $this->assertSame( '450000.00', $rows[3]['price'] );

        $this->assertSame( 'Power Bank', $rows[4]['name'] );
        $this->assertSame( '20000mAh', $rows[4]['variant'] );
        $this->assertSame( '15000.00', $rows[4]['price'] );
    }

    public function testB2EuropeanNumberFormats(): void {
        $rows = $this->parser->parse( implode( "\n", [
            'Philips Air Fryer €1.299,00',
            'Olive Oil 1L — 29,99 €',
            'Espresso Machine 1.450,50',
            'Desk Lamp €19,95',
        ] ) );

        $this->assertSame( 'Philips Air Fryer', $rows[0]['name'] );
        $this->assertSame( '1299.00', $rows[0]['price'] );

        $this->assertSame( 'Olive Oil', $rows[1]['name'] );
        $this->assertSame( '1L', $rows[1]['variant'] );
        $this->assertSame( '29.99', $rows[1]['price'] );

        $this->assertSame( 'Espresso Machine', $rows[2]['name'] );
        $this->assertSame( '1450.50', $rows[2]['price'] );

        $this->assertSame( 'Desk Lamp', $rows[3]['name'] );
        $this->assertSame( '19.95', $rows[3]['price'] );
    }

    public function testB3ModelNumbersNotMistakenForPrices(): void {
        $rows = $this->parser->parse( implode( "\n", [
            'Nike Air Max 270',
            'Nike Air Max 270 45000',
            'Peugeot 307 Brake Pad',
            'Coke 50cl - 500',
        ] ) );

        $this->assertSame( Parser::TYPE_FLAGGED, $rows[0]['type'] );
        $this->assertSame( 'Nike Air Max 270', $rows[0]['name'] );
        $this->assertSame( '', $rows[0]['price'] );
        $this->assertContains( 'no-price', $rows[0]['flags'] );

        $this->assertSame( Parser::TYPE_PRODUCT, $rows[1]['type'] );
        $this->assertSame( 'Nike Air Max 270', $rows[1]['name'] );
        $this->assertSame( '45000.00', $rows[1]['price'] );

        $this->assertSame( Parser::TYPE_FLAGGED, $rows[2]['type'] );
        $this->assertSame( 'Peugeot 307 Brake Pad', $rows[2]['name'] );

        $this->assertSame( Parser::TYPE_PRODUCT, $rows[3]['type'] );
        $this->assertSame( 'Coke', $rows[3]['name'] );
        $this->assertSame( '500.00', $rows[3]['price'] );
    }

    public function testB4SalePriceDetection(): void {
        $rows = $this->parser->parse( implode( "\n", [
            'Jollof Rice Mix was ₦5,000 now ₦3,500',
            'Sneakers ~~$120~~ $89.99',
            'Basmati Rice 5kg ₦60,000 -> ₦52,000',
            'Handbag (was 25k) now 18k',
        ] ) );

        $this->assertSame( 'Jollof Rice Mix', $rows[0]['name'] );
        $this->assertSame( '5000.00', $rows[0]['price'] );
        $this->assertSame( '3500.00', $rows[0]['sale_price'] );

        $this->assertSame( 'Sneakers', $rows[1]['name'] );
        $this->assertSame( '120.00', $rows[1]['price'] );
        $this->assertSame( '89.99', $rows[1]['sale_price'] );

        $this->assertSame( 'Basmati Rice', $rows[2]['name'] );
        $this->assertSame( '5kg', $rows[2]['variant'] );
        $this->assertSame( '60000.00', $rows[2]['price'] );
        $this->assertSame( '52000.00', $rows[2]['sale_price'] );

        $this->assertSame( 'Handbag', $rows[3]['name'] );
        $this->assertSame( '25000.00', $rows[3]['price'] );
        $this->assertSame( '18000.00', $rows[3]['sale_price'] );
    }

    public function testB5SuffixCurrencyCodesAndSymbols(): void {
        $rows = $this->parser->parse( implode( "\n", [
            '450,000 NGN Samsung A55 5G',
            'Milo Tin 400g 5000₦',
            'Leather Belt 45 USD',
            'Solar Panel 200W — 85k GHS',
        ] ) );

        $this->assertSame( 'Samsung A55 5G', $rows[0]['name'] );
        $this->assertSame( '450000.00', $rows[0]['price'] );

        $this->assertSame( 'Milo Tin', $rows[1]['name'] );
        $this->assertSame( '400g', $rows[1]['variant'] );
        $this->assertSame( '5000.00', $rows[1]['price'] );

        $this->assertSame( 'Leather Belt', $rows[2]['name'] );
        $this->assertSame( '45.00', $rows[2]['price'] );

        $this->assertSame( '85000.00', $rows[3]['price'] );
    }

    public function testB6MissingUnitsAndCellular5GPreserved(): void {
        $rows = $this->parser->parse( implode( "\n", [
            'Indomie 70g — ₦300',
            'Cooking Oil 2L — ₦4,500',
            'Ankara Fabric 6 yards — ₦12,000',
            'Split AC 1.5HP — ₦320,000',
            'Samsung Galaxy A55 5G 256GB — ₦550,000',
        ] ) );

        $this->assertSame( '70g', $rows[0]['variant'] );
        $this->assertSame( '2L', $rows[1]['variant'] );
        $this->assertSame( '6yards', $rows[2]['variant'] );
        $this->assertSame( '1.5HP', $rows[3]['variant'] );
        $this->assertSame( 'Samsung Galaxy A55 5G', $rows[4]['name'] );
        $this->assertSame( '256GB', $rows[4]['variant'] );
    }

    public function testB7ContextAwareAllCapsHeadings(): void {
        // Standalone ALL-CAPS product name without price -> flagged, NOT heading.
        $single = $this->parser->parse( 'GUINNESS STOUT' );
        $this->assertSame( Parser::TYPE_FLAGGED, $single[0]['type'] );
        $this->assertSame( 'GUINNESS STOUT', $single[0]['name'] );

        // ALL-CAPS list with no prices -> all flagged, NOT headings.
        $list = $this->parser->parse( "GUINNESS STOUT\nHEINEKEN\nSTAR LAGER" );
        $this->assertSame( Parser::TYPE_FLAGGED, $list[0]['type'] );
        $this->assertSame( Parser::TYPE_FLAGGED, $list[1]['type'] );
        $this->assertSame( Parser::TYPE_FLAGGED, $list[2]['type'] );

        // ALL-CAPS section heading before priced products -> heading.
        $sectioned = $this->parser->parse( "BEVERAGES\nHeineken 600ml — ₦1,200\nDRINKS:\nFanta 50cl — ₦500" );
        $this->assertSame( Parser::TYPE_HEADING, $sectioned[0]['type'] );
        $this->assertSame( 'BEVERAGES', $sectioned[0]['name'] );
        $this->assertSame( Parser::TYPE_PRODUCT, $sectioned[1]['type'] );
        $this->assertSame( Parser::TYPE_HEADING, $sectioned[2]['type'] );
        $this->assertSame( 'DRINKS', $sectioned[2]['name'] );
        $this->assertSame( Parser::TYPE_PRODUCT, $sectioned[3]['type'] );
    }

    public function testB8AdjacentApparelSizes(): void {
        $rows = $this->parser->parse( 'Cotton T-shirt S M L XL — ₦8,500' );
        $this->assertSame( 'Cotton T-shirt', $rows[0]['name'] );
        $this->assertSame( '8500.00', $rows[0]['price'] );
        $this->assertStringContainsString( 'S', $rows[0]['variant'] );
        $this->assertStringContainsString( 'M', $rows[0]['variant'] );
        $this->assertStringContainsString( 'L', $rows[0]['variant'] );
        $this->assertStringContainsString( 'XL', $rows[0]['variant'] );
    }

    public function testB14PublicNormalizePrice(): void {
        $this->assertSame( '9500.00', Parser::normalize_price( '₦9,500' ) );
        $this->assertSame( '45000.00', Parser::normalize_price( '45k' ) );
        $this->assertSame( '1299.00', Parser::normalize_price( '€1.299,00' ) );
        $this->assertSame( '450000.00', Parser::normalize_price( '450,000 NGN' ) );
        $this->assertSame( '1500000.00', Parser::normalize_price( '1.5m' ) );
        $this->assertSame( '0.00', Parser::normalize_price( '0' ) );
        $this->assertSame( null, Parser::normalize_price( '' ) );
        $this->assertSame( null, Parser::normalize_price( 'free' ) );
        $this->assertSame( null, Parser::normalize_price( '-500' ) );
    }
}
