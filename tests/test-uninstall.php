<?php
/**
 * Uninstall cleanup integration test (requires WordPress + WooCommerce).
 *
 * @package WooStockSync
 */

/**
 * Verifies uninstall removes tables, options, and lock meta.
 *
 * @covers WSS_Install
 */
class Test_Uninstall extends WSS_Integration_TestCase {

	public function set_up() {
		parent::set_up();
		WSS_Install::install();
	}

	/**
	 * Whether a table can be queried.
	 *
	 * The test case turns CREATE TABLE into CREATE TEMPORARY TABLE, and SHOW TABLES lists
	 * temporary tables only on MariaDB 11.2 and later, so it cannot tell on MySQL or older
	 * MariaDB. Querying the table works on all of them.
	 *
	 * @param string $table Table name.
	 * @return bool True when the table exists.
	 */
	private function table_exists( $table ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test probe of a plugin table.
		$found = $wpdb->query( "SELECT 1 FROM {$table} LIMIT 1" );
		$wpdb->suppress_errors( $suppress );

		return false !== $found;
	}

	public function test_uninstall_removes_tables_options_and_meta() {
		global $wpdb;

		update_option( 'wss_settings', array( 'source_type' => 'upload' ) );
		update_option( 'wss_db_version', '1' );

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_wss_locked', 'yes' );

		$runner = new WSS_Runner();
		$runner->create_run(
			array(
				'source_type' => 'upload',
				'source_ref'  => 'feed.csv',
				'mapping'     => array(),
			)
		);

		$runs_table = $wpdb->prefix . 'wss_runs';
		$this->assertTrue( $this->table_exists( $runs_table ) );

		WSS_Install::uninstall();

		$this->assertFalse( $this->table_exists( $runs_table ) );
		$this->assertFalse( $this->table_exists( $wpdb->prefix . 'wss_rows' ) );
		$this->assertFalse( $this->table_exists( $wpdb->prefix . 'wss_snapshots' ) );

		$this->assertFalse( get_option( 'wss_settings', false ) );
		$this->assertFalse( get_option( 'wss_db_version', false ) );
		$this->assertFalse( get_option( 'wss_active_run', false ) );

		$this->assertSame( '', get_post_meta( $post_id, '_wss_locked', true ) );
	}

	/**
	 * Uninstall runs once, on one site, but every site of a network that loaded the plugin has
	 * its own tables, settings and lock meta.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_cleans_every_site_of_a_network() {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires multisite; run with WP_MULTISITE=1.' );
		}

		// The new site has no Action Scheduler tables, so its unschedule queries fail harmlessly.
		$suppress = $wpdb->suppress_errors( true );
		$site_id  = self::factory()->blog->create();

		switch_to_blog( $site_id );
		WSS_Install::install();
		update_option( 'wss_settings', array( 'source_type' => 'upload' ) );
		$post_id    = self::factory()->post->create();
		$runs_table = $wpdb->prefix . 'wss_runs';
		update_post_meta( $post_id, '_wss_locked', 'yes' );
		restore_current_blog();

		WSS_Install::uninstall();

		switch_to_blog( $site_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->query( "SELECT 1 FROM {$runs_table} LIMIT 1" );
		$wpdb->suppress_errors( $suppress );
		$settings = get_option( 'wss_settings', false );
		$version  = get_option( 'wss_db_version', false );
		$locked   = get_post_meta( $post_id, '_wss_locked', true );
		restore_current_blog();

		$this->assertFalse( $found, 'The second site keeps its runs table.' );
		$this->assertFalse( $settings );
		$this->assertFalse( $version );
		$this->assertSame( '', $locked );
	}
}
