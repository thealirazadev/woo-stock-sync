<?php
/**
 * Stock-write planning unit tests.
 *
 * @package WooStockSync
 */

/**
 * Unit tests for the stock quantity an apply writes (pure logic; no WordPress required).
 *
 * @covers WSS_Stock_Write
 */
class Test_Stock_Write extends \PHPUnit\Framework\TestCase {

	public function test_nothing_moved_since_the_preview_writes_the_feed_value() {
		$plan = WSS_Stock_Write::plan( '10', 12, 12 );

		$this->assertTrue( $plan['write'] );
		$this->assertSame( 10, $plan['value'] );
		$this->assertSame( 0, $plan['drift'] );
	}

	public function test_sales_since_the_preview_are_kept() {
		// Previewed at 12, feed says 10, three units sold before the apply: 9 - 2 = 7, not 10.
		$plan = WSS_Stock_Write::plan( '10', 12, 9 );

		$this->assertTrue( $plan['write'] );
		$this->assertSame( 7, $plan['value'] );
		$this->assertSame( -3, $plan['drift'] );
	}

	public function test_a_restock_since_the_preview_is_kept() {
		$plan = WSS_Stock_Write::plan( '50', 5, 8 );

		$this->assertSame( 53, $plan['value'] );
		$this->assertSame( 3, $plan['drift'] );
	}

	public function test_an_unchanged_stock_field_is_not_written() {
		// The row is planned for its price; stock matched at preview and has sold down since.
		$plan = WSS_Stock_Write::plan( '10', 10, 6 );

		$this->assertFalse( $plan['write'], 'writing the feed value back would undo four sales' );
		$this->assertSame( -4, $plan['drift'] );
	}

	public function test_more_sold_than_the_feed_has_goes_negative() {
		// The supplier is out and two units sold after the preview: those two are backordered.
		$plan = WSS_Stock_Write::plan( '0', 5, 3 );

		$this->assertSame( -2, $plan['value'] );
	}

	public function test_without_a_previewed_quantity_the_feed_value_is_written() {
		// Managed but unset at preview, or a row diffed before current_values held stock.
		$plan = WSS_Stock_Write::plan( '10', null, 4 );

		$this->assertTrue( $plan['write'] );
		$this->assertSame( 10, $plan['value'] );
		$this->assertSame( 0, $plan['drift'] );
	}

	public function test_without_a_prior_quantity_the_feed_value_is_written() {
		$plan = WSS_Stock_Write::plan( '10', 4, null );

		$this->assertTrue( $plan['write'] );
		$this->assertSame( 10, $plan['value'] );
	}

	public function test_a_resumed_batch_computes_the_same_target() {
		// The prior comes from the insert-once snapshot, so a retry after the write landed (stock
		// now 7) still plans 7 rather than applying the -2 change a second time.
		$first = WSS_Stock_Write::plan( '10', 12, 9 );
		$retry = WSS_Stock_Write::plan( '10', 12, 9 );

		$this->assertSame( $first, $retry );
	}

	public function test_fractional_quantities_avoid_float_noise() {
		$plan = WSS_Stock_Write::plan( '0.3', 0.1, 0.2 );

		$this->assertSame( 0.4, $plan['value'] );
		$this->assertSame( 0.1, $plan['drift'] );
	}

	public function test_whole_floats_and_numeric_strings_come_back_as_integers() {
		$plan = WSS_Stock_Write::plan( '20.0', '5', 5.0 );

		$this->assertSame( 20, $plan['value'] );
		$this->assertSame( 0, $plan['drift'] );
	}

	public function test_a_non_numeric_feed_value_is_never_written() {
		foreach ( array( '', null, 'abc', true ) as $feed ) {
			$this->assertFalse( WSS_Stock_Write::plan( $feed, 5, 5 )['write'] );
		}
	}

	public function test_non_numeric_reference_values_fall_back_to_the_feed_value() {
		$plan = WSS_Stock_Write::plan( '10', 'n/a', '' );

		$this->assertTrue( $plan['write'] );
		$this->assertSame( 10, $plan['value'] );
	}
}
