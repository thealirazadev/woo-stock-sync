<?php
/**
 * Batched apply integration tests.
 *
 * @package WooStockSync
 */

/**
 * Integration tests for batched apply: isolation, snapshots, resume (requires WordPress + WooCommerce).
 *
 * @covers WSS_Runner
 */
class Test_Apply extends WSS_Integration_TestCase {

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
		remove_all_filters( 'wss_batch_size' );
		remove_all_actions( 'woocommerce_before_product_object_save' );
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

	private function stage_and_diff( $csv, $mapping, $extra_settings = array() ) {
		$path        = tempnam( sys_get_temp_dir(), 'wssapply' ) . '.csv';
		$this->tmp[] = $path;
		file_put_contents( $path, $csv );

		$run_id = $this->runner->create_run(
			array(
				'source_type' => 'upload',
				'source_ref'  => $path,
				'mapping'     => $mapping,
			)
		);

		update_option(
			'wss_settings',
			array_merge( wss_settings_defaults(), array( 'mapping' => $mapping ), $extra_settings )
		);

		$this->runner->handle_fetch( $run_id );

		$guard = 0;
		while ( 'diffing' === wss_get_run( $run_id )->status && $guard < 1000 ) {
			$this->runner->handle_diff_batch( $run_id );
			++$guard;
		}

		return $run_id;
	}

	private function apply_run( $run_id ) {
		$guard = 0;
		while ( in_array( wss_get_run( $run_id )->status, array( 'previewed', 'applying' ), true ) && $guard < 5000 ) {
			$this->runner->handle_apply_batch( $run_id );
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

	public function test_valid_rows_apply_and_failures_are_isolated() {
		$this->make_product( 'A-OK', 5, '10.00' );
		$this->make_product( 'A-THROW', 5, '10.00' );

		add_action(
			'woocommerce_before_product_object_save',
			static function ( $product ) {
				if ( 'A-THROW' === $product->get_sku() ) {
					throw new Exception( 'forced failure' );
				}
			}
		);

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
		$csv     = "sku,qty,price\nA-OK,20,15.00\nA-THROW,20,15.00\nA-UNKNOWN,3,4.00\n";

		$run_id = $this->stage_and_diff( $csv, $mapping );
		$this->apply_run( $run_id );

		$run  = wss_get_run( $run_id );
		$rows = $this->rows_by_sku( $run_id );

		$this->assertSame( 'applied', $run->status );
		$this->assertSame( 'applied', $rows['A-OK']->status );
		$this->assertSame( 'apply_failed', $rows['A-THROW']->status );
		$this->assertSame( 'wc_error', $rows['A-THROW']->reason );
		$this->assertSame( 'skipped', $rows['A-UNKNOWN']->status );

		$ok = wc_get_product( wc_get_product_id_by_sku( 'A-OK' ) );
		$this->assertSame( 20.0, (float) $ok->get_stock_quantity() );
		$this->assertSame( '15.00', $ok->get_regular_price() );

		// The failed product is untouched.
		$this->assertSame( 5.0, (float) wc_get_product( wc_get_product_id_by_sku( 'A-THROW' ) )->get_stock_quantity() );
	}

	/**
	 * A cancel that lands while an apply is starting is not overwritten: the apply stops and the
	 * product keeps its values.
	 */
	public function test_an_apply_that_loses_to_a_cancel_writes_nothing() {
		global $wpdb;

		$id      = $this->make_product( 'A-CANCEL', 5, '10.00' );
		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
		$run_id  = $this->stage_and_diff( "sku,qty,price\nA-CANCEL,20,15.00\n", $mapping );

		$this->assertSame( 'previewed', wss_get_run( $run_id )->status );

		// The owner's cancel commits just before the apply writes its status change.
		$cancelled = false;
		$cancel    = static function ( $query ) use ( &$cancelled, $run_id, $wpdb ) {
			if ( ! $cancelled && 0 === stripos( ltrim( $query ), 'UPDATE' ) && false !== strpos( $query, 'wss_runs' ) && false !== strpos( $query, "'applying'" ) ) {
				$cancelled = true;
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wss_runs SET status = 'cancelled' WHERE id = %d", $run_id ) );
			}

			return $query;
		};

		add_filter( 'query', $cancel );
		$this->runner->handle_apply_batch( $run_id );
		remove_filter( 'query', $cancel );

		$this->assertTrue( $cancelled );
		$this->assertSame( 'cancelled', wss_get_run( $run_id )->status );
		$this->assertSame( 5.0, (float) wc_get_product( $id )->get_stock_quantity() );
		$this->assertSame( 0, $this->runner->get_lock_holder() );
	}

	/**
	 * A cancel that loses to an apply reports that it did not cancel.
	 */
	public function test_a_cancel_after_the_apply_started_is_refused() {
		$this->make_product( 'A-LATE', 5, '10.00' );
		$run_id = $this->stage_and_diff(
			"sku,qty\nA-LATE,20\n",
			array(
				'sku'           => 'sku',
				'stock'         => 'qty',
				'regular_price' => '',
				'sale_price'    => '',
			)
		);

		$this->assertTrue( $this->runner->claim_status( $run_id, 'previewed', 'applying' ) );
		$this->assertFalse( $this->runner->cancel_run( $run_id ) );
		$this->assertSame( 'applying', wss_get_run( $run_id )->status );
	}

	public function test_a_product_deleted_before_apply_is_isolated() {
		$keep_id = $this->make_product( 'G-KEEP', 5, '10.00' );
		$gone_id = $this->make_product( 'G-GONE', 5, '10.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
		$csv     = "sku,qty,price\nG-KEEP,20,15.00\nG-GONE,20,15.00\n";

		$run_id = $this->stage_and_diff( $csv, $mapping );

		// The product resolved at preview vanishes before apply (deleted in wp-admin).
		wp_delete_post( $gone_id, true );

		$this->apply_run( $run_id );

		$run  = wss_get_run( $run_id );
		$rows = $this->rows_by_sku( $run_id );

		$this->assertSame( 'applied', $run->status, 'the batch completes despite the missing product' );
		$this->assertSame( 'applied', $rows['G-KEEP']->status );
		$this->assertSame( 'apply_failed', $rows['G-GONE']->status );
		$this->assertSame( 'wc_error', $rows['G-GONE']->reason );
		$this->assertSame( 20.0, (float) wc_get_product( $keep_id )->get_stock_quantity() );
	}

	public function test_a_product_locked_after_preview_is_skipped_at_apply() {
		$open_id   = $this->make_product( 'G-OPEN', 5, '10.00' );
		$locked_id = $this->make_product( 'G-LOCK', 5, '10.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
		$csv     = "sku,qty,price\nG-OPEN,20,15.00\nG-LOCK,20,15.00\n";

		$run_id = $this->stage_and_diff( $csv, $mapping );

		// Locked between preview and apply: the apply-time re-check must skip it, untouched.
		update_post_meta( $locked_id, '_wss_locked', 'yes' );

		$this->apply_run( $run_id );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'applied', $rows['G-OPEN']->status );
		$this->assertSame( 'skipped', $rows['G-LOCK']->status );
		$this->assertSame( 'locked', $rows['G-LOCK']->reason );
		$this->assertSame( 5.0, (float) wc_get_product( $locked_id )->get_stock_quantity(), 'locked product untouched' );
		$this->assertSame( 20.0, (float) wc_get_product( $open_id )->get_stock_quantity() );
	}

	public function test_snapshot_written_once_and_resume_is_idempotent() {
		$this->make_product( 'A-1', 5, '10.00' );
		$this->make_product( 'A-2', 5, '10.00' );

		add_filter(
			'wss_batch_size',
			static function () {
				return 1;
			}
		);

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);
		$csv     = "sku,qty,price\nA-1,20,15.00\nA-2,30,25.00\n";

		$run_id = $this->stage_and_diff( $csv, $mapping );

		// One batch of size 1 leaves the run applying with rows remaining.
		$this->runner->handle_apply_batch( $run_id );
		$this->assertSame( 'applying', wss_get_run( $run_id )->status );

		// Resume to completion.
		$this->apply_run( $run_id );
		$this->assertSame( 'applied', wss_get_run( $run_id )->status );

		global $wpdb;
		$snapshots = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_snapshots WHERE run_id = %d", $run_id ) );
		$this->assertSame( 2, $snapshots );

		// Re-running a batch after completion changes nothing.
		$this->runner->handle_apply_batch( $run_id );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_snapshots WHERE run_id = %d", $run_id ) ) );
		$this->assertSame( 20.0, (float) wc_get_product( wc_get_product_id_by_sku( 'A-1' ) )->get_stock_quantity() );
	}

	public function test_markup_is_written_through_crud_and_rolls_back_to_the_prior_price() {
		$this->make_product( 'M-APPLY', 5, '10.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => '',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$run_id = $this->stage_and_diff(
			"sku,price\nM-APPLY,10.00\n",
			$mapping,
			array(
				'markup_type'  => 'fixed',
				'markup_value' => 5,
			)
		);
		$this->apply_run( $run_id );

		$this->assertSame( 'applied', wss_get_run( $run_id )->status );

		// The apply path wrote the adjusted price (10.00 + 5.00) through WooCommerce CRUD.
		$this->assertSame( '15.00', wc_get_product( wc_get_product_id_by_sku( 'M-APPLY' ) )->get_regular_price() );

		// Rollback restores the real prior price, not the marked-up value.
		$guard = 0;
		while ( in_array( wss_get_run( $run_id )->status, array( 'applied', 'rolling_back' ), true ) && $guard < 5000 ) {
			$this->runner->handle_rollback_batch( $run_id );
			++$guard;
		}

		$this->assertSame( 'rolled_back', wss_get_run( $run_id )->status );
		$this->assertSame( '10.00', wc_get_product( wc_get_product_id_by_sku( 'M-APPLY' ) )->get_regular_price() );
	}

	public function test_sales_between_preview_and_apply_are_kept() {
		$id = $this->make_product( 'S-SOLD', 12, '10.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => '',
			'sale_price'    => '',
		);

		$run_id = $this->stage_and_diff( "sku,qty\nS-SOLD,10\n", $mapping );

		// Three units sell while the preview waits for review.
		wc_update_product_stock( $id, 3, 'decrease' );

		$this->apply_run( $run_id );

		$row = $this->rows_by_sku( $run_id )['S-SOLD'];
		$this->assertSame( 'applied', $row->status );
		$this->assertSame( 7.0, (float) wc_get_product( $id )->get_stock_quantity(), 'the -2 change lands on top of the 3 sales' );
		$this->assertSame( 7, json_decode( $row->new_values, true )['stock'], 'the row records the quantity written' );
		$this->assertStringContainsString( '-3', $row->message );
	}

	public function test_a_price_only_change_leaves_stock_sold_since_the_preview_alone() {
		$id = $this->make_product( 'S-PRICE', 10, '10.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$run_id = $this->stage_and_diff( "sku,qty,price\nS-PRICE,10,15.00\n", $mapping );

		wc_update_product_stock( $id, 4, 'decrease' );

		$this->apply_run( $run_id );

		$product = wc_get_product( $id );
		$row     = $this->rows_by_sku( $run_id )['S-PRICE'];
		$this->assertSame( 'applied', $row->status );
		$this->assertArrayNotHasKey( 'stock', json_decode( $row->new_values, true ), 'stock was not written, so it is not recorded as written' );
		$this->assertSame( '15.00', $product->get_regular_price() );
		$this->assertSame( 6.0, (float) $product->get_stock_quantity(), 'writing the feed 10 back would undo four sales' );
	}

	public function test_a_variation_using_parent_stock_is_not_written() {
		$parent = new WC_Product_Variable();
		$parent->set_sku( 'V-PARENT' );
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 20 );
		$parent_id = $parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_sku( 'V-CHILD' );
		$variation->set_manage_stock( false );
		$variation->set_regular_price( '10.00' );
		$variation_id = $variation->save();

		$stock_only = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => '',
			'sale_price'    => '',
		);

		$run_id = $this->stage_and_diff( "sku,qty\nV-CHILD,5\n", $stock_only );

		$row = $this->rows_by_sku( $run_id )['V-CHILD'];
		$this->assertSame( 'skipped', $row->status );
		$this->assertSame( 'stock_managed_by_parent', $row->reason );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$run_id = $this->stage_and_diff( "sku,qty,price\nV-CHILD,5,12.00\n", $mapping );
		$this->assertSame( 'planned', $this->rows_by_sku( $run_id )['V-CHILD']->status, 'the price still syncs' );

		$this->apply_run( $run_id );

		$this->assertSame( '12.00', wc_get_product( $variation_id )->get_regular_price() );
		$this->assertSame( 20.0, (float) wc_get_product( $parent_id )->get_stock_quantity(), 'the shared stock is untouched' );
		$this->assertNotSame( '5', (string) get_post_meta( $variation_id, '_stock', true ), 'nothing written to the variation either' );
	}
}
