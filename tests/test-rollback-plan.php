<?php
/**
 * Unit tests for rollback planning (pure logic; no WordPress required).
 *
 * @package WooStockSync
 */

/**
 * What a rollback writes for one product, given its snapshot, the run's writes, and its state now.
 *
 * @covers WSS_Rollback_Plan
 */
class Test_Rollback_Plan extends \PHPUnit\Framework\TestCase {

	/**
	 * A snapshot of a product that managed stock.
	 *
	 * @param mixed  $stock   Prior quantity.
	 * @param string $regular Prior regular price.
	 * @param string $sale    Prior sale price.
	 * @return array
	 */
	private function prior( $stock = 5, $regular = '10.00', $sale = '' ) {
		return array(
			'manages_stock'  => true,
			'stock_quantity' => $stock,
			'regular_price'  => $regular,
			'sale_price'     => $sale,
		);
	}

	/**
	 * A product's current state.
	 *
	 * @param mixed  $stock   Quantity now.
	 * @param string $regular Regular price now.
	 * @param string $sale    Sale price now.
	 * @param bool   $manages Whether it manages stock now.
	 * @return array
	 */
	private function now( $stock, $regular, $sale = '', $manages = true ) {
		return array(
			'manages_stock'  => $manages,
			'stock_quantity' => $stock,
			'regular_price'  => $regular,
			'sale_price'     => $sale,
		);
	}

	public function test_untouched_product_is_restored_exactly() {
		$plan = WSS_Rollback_Plan::plan(
			$this->prior(),
			array(
				'stock'         => '20',
				'regular_price' => '15.00',
			),
			$this->now( 20, '15.00' )
		);

		$this->assertSame(
			array(
				'stock_quantity' => 5,
				'regular_price'  => '10.00',
			),
			$plan['set']
		);
		$this->assertSame( array(), $plan['changes'] );
	}

	public function test_fields_the_run_did_not_write_are_left_alone() {
		// A price-only feed. Stock sold down from 5 to 2 after the apply must not be put back to 5,
		// and the sale price the run never wrote must not be touched either.
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( 5, '10.00', '8.00' ),
			array( 'regular_price' => '15.00' ),
			$this->now( 2, '15.00', '7.00' )
		);

		$this->assertSame( array( 'regular_price' => '10.00' ), $plan['set'] );
		$this->assertSame( array(), $plan['changes'] );
	}

	public function test_stock_sold_after_the_apply_is_kept() {
		// 5 -> 50 by the run, then 3 sold (47 now). Undoing the run's +45 leaves 2.
		$plan = WSS_Rollback_Plan::plan(
			$this->prior(),
			array( 'stock' => '50' ),
			$this->now( 47, '10.00' )
		);

		$this->assertSame( array( 'stock_quantity' => 2 ), $plan['set'] );
		$this->assertSame( array( 'stock' => array( 'delta' => -3 ) ), $plan['changes'] );
	}

	public function test_stock_can_go_negative_when_more_sold_than_existed_before() {
		// 5 -> 50, then 48 sold. Before the sync only 5 existed, so the store is 43 short.
		$plan = WSS_Rollback_Plan::plan(
			$this->prior(),
			array( 'stock' => '50' ),
			$this->now( 2, '10.00' )
		);

		$this->assertSame( -43, $plan['set']['stock_quantity'] );
	}

	public function test_restock_after_the_apply_is_kept() {
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( 10 ),
			array( 'stock' => '4' ),
			$this->now( 24, '10.00' )
		);

		$this->assertSame( 30, $plan['set']['stock_quantity'] );
		$this->assertSame( array( 'delta' => 20 ), $plan['changes']['stock'] );
	}

	public function test_price_edited_after_the_apply_is_kept() {
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( 5, '10.00', '9.00' ),
			array(
				'regular_price' => '15.00',
				'sale_price'    => '12.00',
			),
			$this->now( 5, '18.00', '12' )
		);

		$this->assertSame( array( 'sale_price' => '9.00' ), $plan['set'], 'sale price still holds the run value (12 == 12.00)' );
		$this->assertSame( array( 'regular_price' => array( 'kept' => true ) ), $plan['changes'] );
	}

	public function test_cleared_sale_is_restored_while_still_clear() {
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( 5, '10.00', '8.00' ),
			array( 'sale_price' => '' ),
			$this->now( 5, '10.00', '' )
		);
		$this->assertSame( array( 'sale_price' => '8.00' ), $plan['set'] );

		// A sale set again by hand after the run cleared it is kept.
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( 5, '10.00', '8.00' ),
			array( 'sale_price' => '' ),
			$this->now( 5, '10.00', '6.00' )
		);
		$this->assertSame( array(), $plan['set'] );
		$this->assertSame( array( 'sale_price' => array( 'kept' => true ) ), $plan['changes'] );
	}

	public function test_managed_but_unset_quantity_restores_to_blank() {
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( null ),
			array( 'stock' => '50' ),
			$this->now( 50, '10.00' )
		);

		$this->assertSame( array( 'stock_quantity' => '' ), $plan['set'], 'blank, not null, so WooCommerce does not coerce it to 0' );
	}

	public function test_unset_prior_quantity_with_later_sales_keeps_the_current_value() {
		// No prior number to move back to, so the current quantity is kept and reported.
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( null ),
			array( 'stock' => '50' ),
			$this->now( 47, '10.00' )
		);

		$this->assertSame( array(), $plan['set'] );
		$this->assertSame( array( 'stock' => array( 'kept' => true ) ), $plan['changes'] );
	}

	public function test_stock_is_left_alone_when_not_managed_then_or_now() {
		$unmanaged_before = array(
			'manages_stock'  => false,
			'stock_quantity' => null,
			'regular_price'  => '10.00',
			'sale_price'     => '',
		);
		$plan             = WSS_Rollback_Plan::plan( $unmanaged_before, array( 'stock' => '50' ), $this->now( 50, '10.00' ) );
		$this->assertSame( array(), $plan['set'] );

		$plan = WSS_Rollback_Plan::plan( $this->prior(), array( 'stock' => '50' ), $this->now( null, '10.00', '', false ) );
		$this->assertSame( array(), $plan['set'] );
	}

	public function test_legacy_snapshot_without_manages_stock_uses_the_quantity() {
		$legacy = array(
			'stock_quantity' => 5,
			'regular_price'  => '10.00',
			'sale_price'     => '',
		);

		$plan = WSS_Rollback_Plan::plan( $legacy, array( 'stock' => '20' ), $this->now( 20, '10.00' ) );

		$this->assertSame( array( 'stock_quantity' => 5 ), $plan['set'] );
	}

	public function test_nothing_applied_plans_no_writes() {
		// A snapshot whose row then failed to save: the run changed nothing, so nothing is undone.
		$plan = WSS_Rollback_Plan::plan( $this->prior(), array(), $this->now( 3, '12.00' ) );

		$this->assertSame( array(), $plan['set'] );
		$this->assertSame( array(), $plan['changes'] );
	}

	public function test_fractional_stock_keeps_its_fraction() {
		$plan = WSS_Rollback_Plan::plan(
			$this->prior( 2.5 ),
			array( 'stock' => '10.5' ),
			$this->now( 9.25, '10.00' )
		);

		$this->assertSame( 1.25, $plan['set']['stock_quantity'] );
	}
}
