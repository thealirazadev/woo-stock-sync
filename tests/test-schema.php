<?php
/**
 * Schema migration integration tests (requires WordPress + WooCommerce).
 *
 * @package WooStockSync
 */

/**
 * Covers the versioned table definitions.
 *
 * @covers WSS_Install
 */
class Test_Schema extends WSS_Integration_TestCase {

	public function set_up() {
		parent::set_up();
		WSS_Install::install();
	}

	/**
	 * Whether the rows table has an index of the given name.
	 *
	 * @param string $name Index name.
	 * @return bool
	 */
	private function rows_index_exists( $name ) {
		global $wpdb;

		$found = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$wpdb->prefix}wss_rows WHERE Key_name = %s", $name ) );

		return ! empty( $found );
	}

	public function test_rows_have_an_index_for_the_stall_check() {
		global $wpdb;

		$this->assertTrue( $this->rows_index_exists( 'run_updated' ) );

		// A second run of the installer changes nothing and raises no database error.
		WSS_Install::install();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertCount( 2, $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$wpdb->prefix}wss_rows WHERE Key_name = %s", 'run_updated' ) ) );
		$this->assertSame( WSS_Install::DB_VERSION, get_option( 'wss_db_version' ) );
	}

	public function test_upgrading_from_version_1_adds_the_index() {
		global $wpdb;

		$wpdb->query( "ALTER TABLE {$wpdb->prefix}wss_rows DROP INDEX run_updated" );
		update_option( 'wss_db_version', '1' );

		$this->assertFalse( $this->rows_index_exists( 'run_updated' ) );

		WSS_Install::maybe_upgrade();

		$this->assertTrue( $this->rows_index_exists( 'run_updated' ) );
		$this->assertSame( '2', get_option( 'wss_db_version' ) );
	}
}
