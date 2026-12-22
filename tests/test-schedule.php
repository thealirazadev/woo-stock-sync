<?php
/**
 * Schedule registration, scheduled-fetch skip, and cancel integration tests.
 *
 * @package WooStockSync
 */

/**
 * Integration tests for scheduling and cancellation (requires WordPress + WooCommerce/Action Scheduler).
 *
 * @covers WSS_Runner
 */
class Test_Schedule extends WSS_Integration_TestCase {

	/**
	 * Runner.
	 *
	 * @var WSS_Runner
	 */
	private $runner;

	public function set_up() {
		parent::set_up();
		WSS_Install::install();
		$this->runner = new WSS_Runner();
	}

	public function tear_down() {
		as_unschedule_all_actions( 'wss_scheduled_fetch', array(), 'woo-stock-sync' );
		as_unschedule_all_actions( 'wss_fetch_run', array(), 'woo-stock-sync' );
		as_unschedule_all_actions( 'wss_diff_batch', array(), 'woo-stock-sync' );
		$this->runner->force_release_lock();
		parent::tear_down();
	}

	public function test_sync_schedule_registers_updates_and_clears() {
		$this->runner->sync_schedule( 'hourly' );
		$this->assertTrue( as_has_scheduled_action( 'wss_scheduled_fetch', array(), 'woo-stock-sync' ) );

		// Changing the interval leaves exactly one recurring action, not two.
		$this->runner->sync_schedule( 'daily' );
		$pending = as_get_scheduled_actions(
			array(
				'hook'   => 'wss_scheduled_fetch',
				'status' => 'pending',
				'group'  => 'woo-stock-sync',
			),
			'ids'
		);
		$this->assertCount( 1, $pending );

		// Manual removes the recurring action.
		$this->runner->sync_schedule( 'manual' );
		$this->assertFalse( as_has_scheduled_action( 'wss_scheduled_fetch', array(), 'woo-stock-sync' ) );
	}

	public function test_deactivation_removes_the_recurring_fetch_and_activation_restores_it() {
		update_option( 'wss_settings', array_merge( wss_get_settings(), array( 'schedule' => 'daily' ) ) );
		$this->runner->resync_schedule();
		$this->assertTrue( as_has_scheduled_action( 'wss_scheduled_fetch', array(), 'woo-stock-sync' ) );

		wss_deactivate();
		$this->assertFalse( as_has_scheduled_action( 'wss_scheduled_fetch', array(), 'woo-stock-sync' ) );

		wss_activate();
		$this->assertTrue( as_has_scheduled_action( 'wss_scheduled_fetch', array(), 'woo-stock-sync' ) );
	}

	public function test_scheduled_fetch_skips_when_locked() {
		$this->runner->acquire_lock( 999 );
		$this->runner->handle_scheduled_fetch();

		global $wpdb;
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_runs WHERE trigger_type = 'schedule'" );
		$this->assertSame( 0, $count, 'No scheduled run is created while the lock is held.' );
	}

	public function test_scheduled_fetch_skips_when_a_prior_scheduled_run_is_unfinished() {
		// A configured feed so begin_run() would otherwise create a run: the only thing that should
		// stop it here is the unfinished prior scheduled run, not missing settings.
		update_option(
			'wss_settings',
			array(
				'source_type' => 'url',
				'feed_url'    => 'https://example.com/feed.csv',
				'mapping'     => array(
					'sku'   => 'sku',
					'stock' => 'qty',
				),
			)
		);

		global $wpdb;

		// A prior scheduled run that stopped at the preview (non-terminal, lock already released).
		$prior = $this->runner->create_run(
			array(
				'trigger_type' => 'schedule',
				'source_type'  => 'url',
				'source_ref'   => 'https://example.com/feed.csv',
				'mapping'      => array(
					'sku'   => 'sku',
					'stock' => 'qty',
				),
			)
		);
		$this->runner->set_status( $prior, 'previewed' );

		$this->runner->handle_scheduled_fetch();

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_runs WHERE trigger_type = 'schedule'" );
		$this->assertSame( 1, $count, 'No new scheduled run is created while a prior scheduled run is unfinished.' );

		// Once the prior run reaches a terminal state, the schedule is free to start a new run.
		$this->runner->set_status( $prior, 'cancelled' );
		$this->runner->handle_scheduled_fetch();

		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_runs WHERE trigger_type = 'schedule'" );
		$this->assertSame( 2, $after, 'A new scheduled run starts once the prior one is finished.' );
	}

	/**
	 * Save a valid URL feed configuration so begin_run() would create a run.
	 *
	 * @return void
	 */
	private function configure_url_feed() {
		update_option(
			'wss_settings',
			array(
				'source_type' => 'url',
				'feed_url'    => 'https://example.com/feed.csv',
				'mapping'     => array(
					'sku'   => 'sku',
					'stock' => 'qty',
				),
			)
		);
	}

	/**
	 * Create a scheduled run in a working status whose last activity was 20 minutes ago, with one
	 * staged row, and no background action queued for it (the action died).
	 *
	 * @param string $status Working status.
	 * @return int Run ID.
	 */
	private function abandoned_scheduled_run( $status ) {
		global $wpdb;

		$run_id = $this->runner->create_run(
			array(
				'trigger_type' => 'schedule',
				'source_type'  => 'url',
				'source_ref'   => 'https://example.com/feed.csv',
				'mapping'      => array(
					'sku'   => 'sku',
					'stock' => 'qty',
				),
			)
		);
		$this->runner->set_status( $run_id, $status );

		$long_ago = gmdate( 'Y-m-d H:i:s', time() - 20 * MINUTE_IN_SECONDS );
		$wpdb->update( $wpdb->prefix . 'wss_runs', array( 'created_at' => $long_ago ), array( 'id' => $run_id ) );
		$wpdb->insert(
			$wpdb->prefix . 'wss_rows',
			array(
				'run_id'     => $run_id,
				'row_num'    => 1,
				'sku'        => 'S-1',
				'new_values' => '{"stock":"1"}',
				'status'     => 'staged',
				'updated_at' => $long_ago,
			)
		);

		return $run_id;
	}

	public function test_scheduled_fetch_fails_a_dead_fetch_and_starts_a_new_run() {
		global $wpdb;

		$this->configure_url_feed();
		$prior = $this->abandoned_scheduled_run( 'fetching' );
		$this->runner->acquire_lock( $prior );

		$this->runner->handle_scheduled_fetch();

		$this->assertSame( 'failed', wss_get_run( $prior )->status, 'the dead fetch is marked failed' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_rows WHERE run_id = %d", $prior ) ), 'its partial rows are removed' );
		$this->assertNotSame( $prior, $this->runner->get_lock_holder(), 'it no longer holds the lock' );

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_runs WHERE trigger_type = 'schedule'" );
		$this->assertSame( 2, $count, 'the schedule starts a new run instead of skipping forever' );
	}

	public function test_scheduled_fetch_resumes_a_stalled_diff() {
		global $wpdb;

		$this->configure_url_feed();
		$prior = $this->abandoned_scheduled_run( 'diffing' );

		$this->runner->handle_scheduled_fetch();

		$this->assertSame( 'diffing', wss_get_run( $prior )->status );
		$this->assertTrue( as_has_scheduled_action( 'wss_diff_batch', array( $prior ), 'woo-stock-sync' ), 'the next diff batch is queued' );
		$this->assertSame( $prior, $this->runner->get_lock_holder(), 'the resumed diff holds the lock again' );

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wss_runs WHERE trigger_type = 'schedule'" );
		$this->assertSame( 1, $count, 'no new run starts while the resumed one finishes' );
	}

	public function test_an_active_fetch_is_not_recovered() {
		$run_id = $this->runner->create_run(
			array(
				'trigger_type' => 'schedule',
				'source_type'  => 'url',
				'source_ref'   => 'https://example.com/feed.csv',
			)
		);
		$this->runner->set_status( $run_id, 'fetching' );

		$result = $this->runner->recover_stalled_run( wss_get_run( $run_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'not_stalled', $result->get_error_code() );
		$this->assertSame( 'fetching', wss_get_run( $run_id )->status );
	}

	public function test_cancel_previewed_run() {
		$run_id = $this->runner->create_run(
			array(
				'source_type' => 'upload',
				'source_ref'  => 'feed.csv',
				'mapping'     => array(),
			)
		);
		$this->runner->set_status( $run_id, 'previewed' );

		$this->assertTrue( $this->runner->cancel_run( $run_id ) );
		$this->assertSame( 'cancelled', wss_get_run( $run_id )->status );

		// A second cancel is a no-op.
		$this->assertFalse( $this->runner->cancel_run( $run_id ) );
	}
}
