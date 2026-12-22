<?php
/**
 * Rollback integration tests.
 *
 * @package WooStockSync
 */

/**
 * Integration tests for rollback from snapshots (requires WordPress + WooCommerce).
 *
 * @covers WSS_Runner
 */
class Test_Rollback extends WSS_Integration_TestCase {

	/**
	 * Runner.
	 *
	 * @var WSS_Runner
	 */
	private $runner;

	/**
	 * Temp files.
	 *
	 * @var array
	 */
	private $tmp = array();

	public function set_up() {
		parent::set_up();
		WSS_Install::install();
		$this->runner = new WSS_Runner();
	}

	public function tear_down() {
		foreach ( $this->tmp as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->tmp = array();
		parent::tear_down();
	}

	private function make_product( $sku, $stock, $regular ) {
		$product = new WC_Product_Simple();
		$product->set_sku( $sku );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->set_regular_price( $regular );
		return $product->save();
	}

	private function apply_feed( $csv, $mapping ) {
		$path        = tempnam( sys_get_temp_dir(), 'wssroll' ) . '.csv';
		$this->tmp[] = $path;
		file_put_contents( $path, $csv );

		$run_id = $this->runner->create_run(
			array(
				'source_type' => 'upload',
				'source_ref'  => $path,
				'mapping'     => $mapping,
			)
		);
		update_option( 'wss_settings', array_merge( wss_settings_defaults(), array( 'mapping' => $mapping ) ) );

		$this->runner->handle_fetch( $run_id );
		$guard = 0;
		while ( 'diffing' === wss_get_run( $run_id )->status && $guard < 1000 ) {
			$this->runner->handle_diff_batch( $run_id );
			++$guard;
		}

		$guard = 0;
		while ( in_array( wss_get_run( $run_id )->status, array( 'previewed', 'applying' ), true ) && $guard < 5000 ) {
			$this->runner->handle_apply_batch( $run_id );
			++$guard;
		}

		return $run_id;
	}

	private function roll_back( $run_id ) {
		$guard = 0;
		while ( in_array( wss_get_run( $run_id )->status, array( 'applied', 'rolling_back' ), true ) && $guard < 5000 ) {
			$this->runner->handle_rollback_batch( $run_id );
			++$guard;
		}
	}

	private function rows_by_sku( $run_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", $run_id ) );
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ $row->sku ] = $row;
		}
		return $map;
	}

	private function mapping() {
		return array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
	}

	/**
	 * An older preview applied after a newer run is the run on top, so it is the one rolled back
	 * first, and rolling both back in that order restores the values from before either.
	 */
	public function test_an_older_preview_applied_last_is_rolled_back_first() {
		global $wpdb;

		$id = $this->make_product( 'R-ORDER', 5, '10.00' );

		// Run A is previewed but left waiting for review.
		$path        = tempnam( sys_get_temp_dir(), 'wssroll' ) . '.csv';
		$this->tmp[] = $path;
		file_put_contents( $path, "sku,qty,price\nR-ORDER,30,12.00\n" );
		update_option( 'wss_settings', array_merge( wss_settings_defaults(), array( 'mapping' => $this->mapping() ) ) );
		$older = $this->runner->create_run(
			array(
				'source_type' => 'upload',
				'source_ref'  => $path,
				'mapping'     => $this->mapping(),
			)
		);
		$this->runner->handle_fetch( $older );
		while ( 'diffing' === wss_get_run( $older )->status ) {
			$this->runner->handle_diff_batch( $older );
		}
		$this->assertSame( 'previewed', wss_get_run( $older )->status );

		// Run B is created later and applied first, an hour before run A.
		$newer = $this->apply_feed( "sku,qty,price\nR-ORDER,20,11.00\n", $this->mapping() );
		$wpdb->update( $wpdb->prefix . 'wss_runs', array( 'finished_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'id' => $newer ) );

		while ( in_array( wss_get_run( $older )->status, array( 'previewed', 'applying' ), true ) ) {
			$this->runner->handle_apply_batch( $older );
		}

		$this->assertSame( 'applied', wss_get_run( $older )->status );
		$this->assertSame( $older, $this->runner->latest_applied_run_id() );

		$this->roll_back( $older );
		$this->assertSame( $newer, $this->runner->latest_applied_run_id() );
		$this->roll_back( $newer );

		$product = wc_get_product( $id );
		$this->assertSame( 5.0, (float) $product->get_stock_quantity() );
		$this->assertSame( '10.00', $product->get_regular_price( 'edit' ) );
	}

	public function test_rollback_restores_prior_values() {
		$id     = $this->make_product( 'R-1', 5, '10.00' );
		$run_id = $this->apply_feed( "sku,qty,price\nR-1,20,15.00\n", $this->mapping() );

		$this->assertSame( 20.0, (float) wc_get_product( $id )->get_stock_quantity() );

		$this->roll_back( $run_id );

		$this->assertSame( 'rolled_back', wss_get_run( $run_id )->status );
		$restored = wc_get_product( $id );
		$this->assertSame( 5.0, (float) $restored->get_stock_quantity() );
		$this->assertSame( '10.00', $restored->get_regular_price() );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'rolled_back', $rows['R-1']->status );
	}

	public function test_rollback_restores_a_managed_but_unset_stock_quantity() {
		// A product that manages stock but has no quantity set (managed-but-null). The prior state is
		// null, and rollback must return it to null, not leave the applied value and not coerce to 0.
		$product = new WC_Product_Simple();
		$product->set_sku( 'R-NULL' );
		$product->set_manage_stock( true );
		$product->set_regular_price( '10.00' );
		$id = $product->save();

		$this->assertNull( wc_get_product( $id )->get_stock_quantity(), 'precondition: stock starts unset' );

		$run_id = $this->apply_feed( "sku,qty,price\nR-NULL,50,15.00\n", $this->mapping() );

		$this->assertSame( 50.0, (float) wc_get_product( $id )->get_stock_quantity(), 'apply set the quantity' );

		$this->roll_back( $run_id );

		$this->assertSame( 'rolled_back', wss_get_run( $run_id )->status );
		$restored = wc_get_product( $id );
		$this->assertNull( $restored->get_stock_quantity(), 'stock is restored to the managed-but-unset (null) state' );
		$this->assertSame( '10.00', $restored->get_regular_price() );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'rolled_back', $rows['R-NULL']->status );
	}

	public function test_rollback_keeps_stock_sold_after_the_apply() {
		$id     = $this->make_product( 'R-SOLD', 5, '10.00' );
		$run_id = $this->apply_feed( "sku,qty,price\nR-SOLD,50,15.00\n", $this->mapping() );

		// Three units sell between the apply and the rollback.
		$product = wc_get_product( $id );
		$product->set_stock_quantity( 47 );
		$product->save();

		$this->roll_back( $run_id );

		$restored = wc_get_product( $id );
		$this->assertSame( 2.0, (float) $restored->get_stock_quantity(), 'the run\'s +45 is undone and the 3 sales are kept' );
		$this->assertSame( '10.00', $restored->get_regular_price() );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'rolled_back', $rows['R-SOLD']->status );
		$this->assertSame( 'changed_since_apply', $rows['R-SOLD']->reason );
		$this->assertStringContainsString( '-3', $rows['R-SOLD']->message );
	}

	public function test_price_only_rollback_does_not_touch_stock() {
		$id      = $this->make_product( 'R-PRICE', 5, '10.00' );
		$mapping = array(
			'sku'           => 'sku',
			'stock'         => '',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
		$run_id  = $this->apply_feed( "sku,price\nR-PRICE,15.00\n", $mapping );

		$product = wc_get_product( $id );
		$product->set_stock_quantity( 2 );
		$product->save();

		$this->roll_back( $run_id );

		$restored = wc_get_product( $id );
		$this->assertSame( 2.0, (float) $restored->get_stock_quantity(), 'stock the run never wrote is not put back' );
		$this->assertSame( '10.00', $restored->get_regular_price() );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'rolled_back', $rows['R-PRICE']->status );
		$this->assertSame( '', (string) $rows['R-PRICE']->reason );
	}

	public function test_price_edited_after_the_apply_is_kept() {
		$id     = $this->make_product( 'R-EDIT', 5, '10.00' );
		$run_id = $this->apply_feed( "sku,qty,price\nR-EDIT,20,15.00\n", $this->mapping() );

		$product = wc_get_product( $id );
		$product->set_regular_price( '18.00' );
		$product->save();

		$this->roll_back( $run_id );

		$restored = wc_get_product( $id );
		$this->assertSame( '18.00', $restored->get_regular_price(), 'the hand-edited price is kept' );
		$this->assertSame( 5.0, (float) $restored->get_stock_quantity(), 'untouched stock is restored' );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'changed_since_apply', $rows['R-EDIT']->reason );
	}

	public function test_deleted_product_is_recorded_and_others_restore() {
		$id_a   = $this->make_product( 'R-A', 5, '10.00' );
		$id_b   = $this->make_product( 'R-B', 5, '10.00' );
		$run_id = $this->apply_feed( "sku,qty,price\nR-A,20,15.00\nR-B,20,15.00\n", $this->mapping() );

		wp_delete_post( $id_b, true );

		$this->roll_back( $run_id );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'rolled_back', $rows['R-A']->status );
		$this->assertSame( 'rollback_failed', $rows['R-B']->status );
		$this->assertSame( 'product_missing', $rows['R-B']->reason );
		$this->assertSame( 5.0, (float) wc_get_product( $id_a )->get_stock_quantity() );
	}
}
