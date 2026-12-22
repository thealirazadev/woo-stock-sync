<?php
/**
 * Integration tests for the dry-run diff (requires WordPress + WooCommerce).
 *
 * @package WooStockSync
 */

/**
 * Dry-run diff status tests.
 *
 * @covers WSS_Runner
 */
class Test_Diff extends WSS_Integration_TestCase {

	/**
	 * Runner under test.
	 *
	 * @var WSS_Runner
	 */
	private $runner;

	/**
	 * Temp files to remove.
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
		remove_all_filters( 'woocommerce_product_get_stock_quantity' );
		parent::tear_down();
	}

	/**
	 * Create a simple, stock-managed product.
	 *
	 * @param string $sku      SKU.
	 * @param int    $stock    Stock quantity.
	 * @param string $regular  Regular price.
	 * @param string $sale     Sale price.
	 * @param bool   $manage   Whether to manage stock.
	 * @return int Product ID.
	 */
	private function make_product( $sku, $stock, $regular, $sale = '', $manage = true ) {
		$product = new WC_Product_Simple();
		$product->set_sku( $sku );
		$product->set_manage_stock( $manage );
		if ( $manage ) {
			$product->set_stock_quantity( $stock );
		}
		$product->set_regular_price( $regular );
		if ( '' !== $sale ) {
			$product->set_sale_price( $sale );
		}
		return $product->save();
	}

	/**
	 * Configure settings and stage + diff a run from a CSV body.
	 *
	 * @param string $csv            CSV content.
	 * @param array  $mapping        Column mapping.
	 * @param array  $extra_settings Extra settings merged over the defaults (for example a markup).
	 * @return int Run ID.
	 */
	private function run_diff( $csv, $mapping, $extra_settings = array() ) {
		$path        = tempnam( sys_get_temp_dir(), 'wssdiff' ) . '.csv';
		$this->tmp[] = $path;
		file_put_contents( $path, $csv );

		update_option(
			'wss_settings',
			array_merge(
				wss_settings_defaults(),
				array(
					'source_type' => 'upload',
					'upload_path' => $path,
					'mapping'     => $mapping,
				),
				$extra_settings
			)
		);

		$run_id = $this->runner->create_run(
			array(
				'trigger_type' => 'manual',
				'source_type'  => 'upload',
				'source_ref'   => $path,
				'mapping'      => $mapping,
			)
		);

		$this->runner->handle_fetch( $run_id );

		$guard = 0;
		while ( 'diffing' === wss_get_run( $run_id )->status && $guard < 1000 ) {
			$this->runner->handle_diff_batch( $run_id );
			++$guard;
		}

		return $run_id;
	}

	/**
	 * Read a run's rows keyed by SKU.
	 *
	 * @param int $run_id Run ID.
	 * @return array
	 */
	private function rows_by_sku( $run_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", $run_id )
		);
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ $row->sku ] = $row;
		}
		return $map;
	}

	public function test_diff_statuses() {
		$this->make_product( 'D-CHANGE', 5, '20.00' );
		$this->make_product( 'D-SAME', 8, '9.99' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$csv = "sku,qty,price\n"
			. "D-CHANGE,12,25.00\n"
			. "D-SAME,8,9.99\n"
			. "D-UNKNOWN,3,4.00\n";

		$run_id = $this->run_diff( $csv, $mapping );
		$run    = wss_get_run( $run_id );
		$rows   = $this->rows_by_sku( $run_id );

		$this->assertSame( 'previewed', $run->status );
		$this->assertSame( 'planned', $rows['D-CHANGE']->status );
		$this->assertSame( 'no_change', $rows['D-SAME']->status );
		$this->assertSame( 'skipped', $rows['D-UNKNOWN']->status );
		$this->assertSame( 'unknown_sku', $rows['D-UNKNOWN']->reason );
		$this->assertSame( 1, (int) $run->rows_planned );
	}

	/**
	 * A row that maps one price is checked against the price the product keeps, so the sync never
	 * leaves a sale price at or above the regular price.
	 */
	public function test_a_single_mapped_price_cannot_break_sale_below_regular() {
		$this->make_product( 'P-SALE-HIGH', 5, '20.00' );
		$this->make_product( 'P-SALE-OK', 5, '20.00' );

		$run_id = $this->run_diff(
			"sku,sale\nP-SALE-HIGH,25.00\nP-SALE-OK,15.00\n",
			array(
				'sku'           => 'sku',
				'stock'         => '',
				'regular_price' => '',
				'sale_price'    => 'sale',
			)
		);
		$rows   = $this->rows_by_sku( $run_id );

		$this->assertSame( 'failed', $rows['P-SALE-HIGH']->status );
		$this->assertSame( 'invalid_sale_price', $rows['P-SALE-HIGH']->reason );
		$this->assertSame( 'planned', $rows['P-SALE-OK']->status );

		$this->make_product( 'P-REG-LOW', 5, '20.00', '15.00' );
		$this->make_product( 'P-REG-OK', 5, '20.00', '15.00' );

		$run_id = $this->run_diff(
			"sku,price\nP-REG-LOW,12.00\nP-REG-OK,18.00\n",
			array(
				'sku'           => 'sku',
				'stock'         => '',
				'regular_price' => 'price',
				'sale_price'    => '',
			)
		);
		$rows   = $this->rows_by_sku( $run_id );

		$this->assertSame( 'failed', $rows['P-REG-LOW']->status );
		$this->assertSame( 'invalid_sale_price', $rows['P-REG-LOW']->reason );
		$this->assertSame( 'planned', $rows['P-REG-OK']->status );
	}

	/**
	 * A product that already has a sale price above its regular price is not blocked from stock
	 * updates, and a feed price that fixes it is planned.
	 */
	public function test_an_existing_price_conflict_does_not_block_other_changes() {
		$this->make_product( 'P-BAD-STOCK', 5, '20.00', '25.00' );
		$this->make_product( 'P-BAD-FIX', 5, '20.00', '25.00' );

		$run_id = $this->run_diff(
			"sku,qty,price\nP-BAD-STOCK,9,20.00\nP-BAD-FIX,5,30.00\n",
			array(
				'sku'           => 'sku',
				'stock'         => 'qty',
				'regular_price' => 'price',
				'sale_price'    => '',
			)
		);
		$rows   = $this->rows_by_sku( $run_id );

		$this->assertSame( 'planned', $rows['P-BAD-STOCK']->status );
		$this->assertSame( 'planned', $rows['P-BAD-FIX']->status );
	}

	/**
	 * Of two workers fetching the same pending run (the CLI and the queued action), only the one
	 * that moves it out of pending stages the feed; the other leaves it alone.
	 */
	public function test_a_run_claimed_by_another_worker_is_not_staged_twice() {
		global $wpdb;

		$path        = tempnam( sys_get_temp_dir(), 'wssdiff' ) . '.csv';
		$this->tmp[] = $path;
		file_put_contents( $path, "sku,qty\nRACE-1,4\nRACE-2,6\n" );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => '',
			'sale_price'    => '',
		);

		update_option(
			'wss_settings',
			array_merge(
				wss_settings_defaults(),
				array(
					'source_type' => 'upload',
					'upload_path' => $path,
					'mapping'     => $mapping,
				)
			)
		);

		$run_id = $this->runner->create_run(
			array(
				'source_type' => 'upload',
				'source_ref'  => $path,
				'mapping'     => $mapping,
			)
		);

		// The other worker claims the run just before this one writes its status change.
		$claimed = false;
		$other   = static function ( $query ) use ( &$claimed, $run_id, $wpdb ) {
			if ( ! $claimed && 0 === stripos( ltrim( $query ), 'UPDATE' ) && false !== strpos( $query, 'wss_runs' ) && false !== strpos( $query, "'fetching'" ) ) {
				$claimed = true;
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wss_runs SET status = 'fetching' WHERE id = %d", $run_id ) );
			}

			return $query;
		};

		add_filter( 'query', $other );
		$this->runner->handle_fetch( $run_id );
		remove_filter( 'query', $other );

		$this->assertTrue( $claimed );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", $run_id ) ) );
		$this->assertFalse( $this->runner->claim_status( $run_id, 'pending', 'fetching' ) );
	}

	public function test_a_throwing_product_is_isolated_and_the_preview_completes() {
		$this->make_product( 'D-GOOD', 5, '20.00' );
		$boom_id = $this->make_product( 'D-BOOM', 5, '20.00' );

		// A third-party hook that throws while the diff reads a product's stock (view context).
		add_filter(
			'woocommerce_product_get_stock_quantity',
			static function ( $qty, $product ) use ( $boom_id ) {
				if ( (int) $product->get_id() === (int) $boom_id ) {
					throw new RuntimeException( 'boom' );
				}
				return $qty;
			},
			10,
			2
		);

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$run_id = $this->run_diff( "sku,qty,price\nD-GOOD,12,25.00\nD-BOOM,12,25.00\n", $mapping );
		$run    = wss_get_run( $run_id );
		$rows   = $this->rows_by_sku( $run_id );

		// Before per-row isolation the thrown error aborted the batch and the run never left
		// 'diffing'; the good row and the completed preview prove the batch recovered.
		$this->assertSame( 'previewed', $run->status );
		$this->assertSame( 'planned', $rows['D-GOOD']->status );
		$this->assertSame( 'failed', $rows['D-BOOM']->status );
		$this->assertSame( 'wc_error', $rows['D-BOOM']->reason );
	}

	/**
	 * An exception whose text is not valid UTF-8 is still recorded on the row, so the row leaves
	 * staged and the preview completes instead of the batch picking it up forever.
	 */
	public function test_an_error_message_with_invalid_utf8_does_not_strand_the_run() {
		$this->make_product( 'D-OK', 5, '20.00' );
		$bad_id = $this->make_product( 'D-BYTES', 5, '20.00' );

		add_filter(
			'woocommerce_product_get_stock_quantity',
			static function ( $qty, $product ) use ( $bad_id ) {
				if ( (int) $product->get_id() === (int) $bad_id ) {
					throw new RuntimeException( "Bad product name \xC3\x28 from a supplier" );
				}
				return $qty;
			},
			10,
			2
		);

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$run_id = $this->run_diff( "sku,qty,price\nD-OK,12,25.00\nD-BYTES,12,25.00\n", $mapping );
		$rows   = $this->rows_by_sku( $run_id );

		$this->assertSame( 'previewed', wss_get_run( $run_id )->status );
		$this->assertSame( 'failed', $rows['D-BYTES']->status );
		$this->assertSame( 'wc_error', $rows['D-BYTES']->reason );
		$this->assertStringStartsWith( 'Bad product name ', $rows['D-BYTES']->message );
	}

	public function test_stock_not_managed_when_stock_only() {
		$this->make_product( 'D-NOSTOCK', 0, '10.00', '', false );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => '',
			'sale_price'    => '',
		);

		$run_id = $this->run_diff( "sku,qty\nD-NOSTOCK,15\n", $mapping );
		$rows   = $this->rows_by_sku( $run_id );

		$this->assertSame( 'skipped', $rows['D-NOSTOCK']->status );
		$this->assertSame( 'stock_not_managed', $rows['D-NOSTOCK']->reason );
	}

	public function test_markup_is_reflected_in_the_diff() {
		$this->make_product( 'M-UP', 5, '20.00' );
		// Already sitting at the marked-up price (20.00 + 15% = 23.00).
		$this->make_product( 'M-SAME', 5, '23.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => '',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		$run_id = $this->run_diff(
			"sku,price\nM-UP,20.00\nM-SAME,20.00\n",
			$mapping,
			array(
				'markup_type'  => 'percentage',
				'markup_value' => 15,
			)
		);
		$rows   = $this->rows_by_sku( $run_id );

		// The preview shows the final adjusted price (supplier price plus markup), not the raw feed
		// value, and the change decision is made against that adjusted value.
		$this->assertSame( 'planned', $rows['M-UP']->status );
		$new = json_decode( $rows['M-UP']->new_values, true );
		$this->assertSame( '23.00', $new['regular_price'], 'the diff shows the adjusted price, not the raw 20.00' );

		$current = json_decode( $rows['M-UP']->current_values, true );
		$this->assertSame( '20.00', (string) $current['regular_price'] );

		// The store already matches the adjusted price, so there is nothing to change.
		$this->assertSame( 'no_change', $rows['M-SAME']->status );
	}

	public function test_windows_1252_bytes_do_not_drop_a_chunk_of_rows() {
		$this->make_product( 'W-OK', 5, '10.00' );

		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => 'price',
			'sale_price'    => '',
		);

		// An Excel export saved as Windows-1252: a euro sign (0x80) in a price and an accented SKU
		// (0xC9). Either byte used to make wpdb refuse the whole 250-row insert they were part of.
		$csv = "sku,qty,price\nW-OK,20,15.00\nW-EURO,1,\x8012\nCAF\xC9-01,3,4.00\n";
		for ( $i = 1; $i <= 300; $i++ ) {
			$csv .= 'W-FILL-' . $i . ",1,1.00\n";
		}

		$run_id = $this->run_diff( $csv, $mapping );
		$run    = wss_get_run( $run_id );

		global $wpdb;
		$stored = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", $run_id ) );

		$this->assertSame( 'previewed', $run->status );
		$this->assertSame( 303, (int) $run->rows_total );
		$this->assertSame( 303, $stored, 'every feed row is in the preview' );

		$rows = $this->rows_by_sku( $run_id );
		$this->assertSame( 'planned', $rows['W-OK']->status );
		$this->assertSame( 'invalid_number', $rows['W-EURO']->reason );
		$this->assertSame( 'invalid_sku', $rows["CAF\u{FFFD}-01"]->reason );
	}

	public function test_a_lost_staging_chunk_fails_the_run() {
		$mapping = array(
			'sku'           => 'sku',
			'stock'         => 'qty',
			'regular_price' => '',
			'sale_price'    => '',
		);

		// Make the staging insert fail the way a database error would.
		$fail_insert = static function ( $query ) {
			global $wpdb;
			return 0 === strpos( $query, "INSERT INTO {$wpdb->prefix}wss_rows" ) ? 'SELECT broken FROM nowhere' : $query;
		};
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail_insert );

		$run_id = $this->run_diff( "sku,qty\nL-1,1\nL-2,2\n", $mapping );

		remove_filter( 'query', $fail_insert );
		$wpdb->suppress_errors( $suppress );

		$run = wss_get_run( $run_id );
		$this->assertSame( 'failed', $run->status, 'a partial feed is never previewed' );
		$this->assertNotEmpty( $run->error );
		$this->assertSame( 0, $this->runner->get_lock_holder() );
	}
}
