<?php
/**
 * Single-run mutex unit tests.
 *
 * @package WooStockSync
 */

/**
 * Tests for the single-run mutex, which lives in the options table (requires WordPress).
 *
 * @covers WSS_Runner
 */
class Test_Lock extends WSS_Integration_TestCase {

	/**
	 * Runner instance.
	 *
	 * @var WSS_Runner
	 */
	private $runner;

	public function set_up() {
		parent::set_up();
		$this->runner = new WSS_Runner();
		$this->runner->force_release_lock();
	}

	public function test_acquire_is_exclusive_and_reentrant() {
		$this->assertTrue( $this->runner->acquire_lock( 1 ) );
		$this->assertSame( 1, $this->runner->get_lock_holder() );

		// A different run cannot acquire while it is held.
		$this->assertFalse( $this->runner->acquire_lock( 2 ) );
		$this->assertSame( 1, $this->runner->get_lock_holder() );

		// The holder may reacquire (resume).
		$this->assertTrue( $this->runner->acquire_lock( 1 ) );
	}

	public function test_release_only_by_holder() {
		$this->runner->acquire_lock( 5 );

		$this->runner->release_lock( 6 );
		$this->assertSame( 5, $this->runner->get_lock_holder(), 'A non-holder cannot release the lock.' );

		$this->runner->release_lock( 5 );
		$this->assertSame( 0, $this->runner->get_lock_holder() );
	}

	public function test_force_release_clears_any_holder() {
		$this->runner->acquire_lock( 9 );
		$this->runner->force_release_lock();

		$this->assertSame( 0, $this->runner->get_lock_holder() );
		$this->assertTrue( $this->runner->acquire_lock( 10 ), 'The lock is free after a force release.' );
	}
	/**
	 * A lock another process took after this request last read it as free is not overwritten.
	 *
	 * The notoptions cache still says the lock is missing, which is what made add_option() skip
	 * its existence check and upsert the row, handing the lock to both runs.
	 */
	public function test_a_lock_taken_by_another_process_is_not_overwritten() {
		global $wpdb;

		$this->assertSame( 0, $this->runner->get_lock_holder() );
		$this->assertFalse( get_option( WSS_Runner::LOCK_OPTION ) );

		// Another process takes the lock behind this request's caches.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				WSS_Runner::LOCK_OPTION,
				'7'
			)
		);

		$this->assertFalse( $this->runner->acquire_lock( 3 ) );
		$this->assertSame( 7, $this->runner->get_lock_holder() );
	}

	/**
	 * The holder is read from the table, not from a copy cached earlier in the request.
	 */
	public function test_holder_is_not_read_from_a_stale_cache() {
		global $wpdb;

		$this->assertTrue( $this->runner->acquire_lock( 4 ) );
		$this->assertSame( '4', (string) get_option( WSS_Runner::LOCK_OPTION ) );

		// Another process releases the lock and a third run takes it.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", '8', WSS_Runner::LOCK_OPTION ) );

		$this->assertSame( 8, $this->runner->get_lock_holder() );
		$this->assertFalse( $this->runner->acquire_lock( 4 ) );

		$this->runner->release_lock( 4 );
		$this->assertSame( 8, $this->runner->get_lock_holder(), 'A run that lost the lock cannot release it.' );
	}
}
