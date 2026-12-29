<?php
/**
 * Unit tests for Moshia\SKU_Generator (bugs B9, B10, B12).
 *
 * @package Moshia
 */

declare( strict_types = 1 );

use Moshia\SKU_Generator;

final class SKUGeneratorTest extends Moshia_Base_TestCase {

    protected function setUp(): void {
        Moshia_Test_State::reset();
    }

    public function testStartsAtOneWhenCatalogEmpty(): void {
        $gen = new SKU_Generator( 'PAI', 4 );
        $this->assertSame( 'PAI-0001', $gen->peek() );
        $this->assertSame( 'PAI-0001', $gen->next() );
        $this->assertSame( 'PAI-0002', $gen->next() );
    }

    public function testB9AndB10UsesMaxAcrossProductsAndVariationsAndIgnoresTrash(): void {
        $p1 = new WC_Product_Simple();
        $p1->set_name( 'Product 1' );
        $p1->set_sku( 'PAI-0010' );
        $p1->set_status( 'publish' );
        $p1->save();

        // Variation holding higher SKU (B10).
        $v1 = new WC_Product_Simple();
        $v1->set_name( 'Variation 1' );
        $v1->set_post_type( 'product_variation' );
        $v1->set_sku( 'PAI-0070' );
        $v1->set_status( 'publish' );
        $v1->save();

        // Trashed product with even higher SKU should be ignored.
        $trashed = new WC_Product_Simple();
        $trashed->set_name( 'Trashed' );
        $trashed->set_sku( 'PAI-0999' );
        $trashed->set_status( 'trash' );
        $trashed->save();

        // Different prefix should be ignored.
        $other = new WC_Product_Simple();
        $other->set_name( 'Other' );
        $other->set_sku( 'OTHER-5000' );
        $other->set_status( 'publish' );
        $other->save();

        $gen = new SKU_Generator( 'PAI', 4 );
        $this->assertSame( 'PAI-0071', $gen->next() );
        $this->assertSame( 'PAI-0072', $gen->next() );
    }

    public function testPostmetaFallbackWhenLookupTableMissing(): void {
        $p = new WC_Product_Simple();
        $p->set_name( 'Fallback Prod' );
        $p->set_sku( 'MOSH-0042' );
        $p->set_status( 'draft' );
        $p->save();

        /** @var Moshia_SQLite_WPDB $wpdb */
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->drop_lookup_table();

        $gen = new SKU_Generator( 'MOSH', 4 );
        $this->assertSame( 'MOSH-0043', $gen->next() );
    }

    public function testB12NextAvailableSkipsConcurrentCollision(): void {
        $gen = new SKU_Generator( 'PAI', 4 );
        $this->assertSame( 'PAI-0001', $gen->peek() );

        // Simulate a concurrent admin saving PAI-0001 after $gen was constructed.
        $concurrent = new WC_Product_Simple();
        $concurrent->set_name( 'Concurrent' );
        $concurrent->set_sku( 'PAI-0001' );
        $concurrent->save();

        $this->assertSame( 'PAI-0002', $gen->next_available() );
    }
}
