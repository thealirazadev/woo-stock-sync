<?php
/**
 * Remote feed download integration tests.
 *
 * @package WooStockSync
 */

/**
 * Integration tests for WSS_Feed::download_remote() (requires WordPress).
 *
 * @covers WSS_Feed
 */
class Test_Feed_Download extends WSS_Integration_TestCase {

	/**
	 * Arguments the last HTTP request was made with.
	 *
	 * @var array|null
	 */
	private $captured_args = null;

	/**
	 * The pre_http_request mock added by a test, if any.
	 *
	 * @var callable|null
	 */
	private $mock = null;

	public function tear_down() {
		if ( $this->mock ) {
			remove_filter( 'pre_http_request', $this->mock, 10 );
		}
		parent::tear_down();
	}

	public function test_download_uses_a_safe_request_and_sends_the_auth_header() {
		$this->mock = function ( $pre, $args ) {
			$this->captured_args = $args;
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $args['filename'],
			);
		};
		add_filter( 'pre_http_request', $this->mock, 10, 2 );

		$path = ( new WSS_Feed() )->download_remote( 'https://feeds.example.com/stock.csv', 'X-Api-Key', 'secret-value' );

		$this->assertIsString( $path );
		$this->assertTrue( $this->captured_args['reject_unsafe_urls'] );
		$this->assertSame( 'secret-value', $this->captured_args['headers']['X-Api-Key'] );

		wp_delete_file( $path );
	}

	/**
	 * Mock every HTTP request with an empty 200 response, capturing its arguments.
	 *
	 * @return void
	 */
	private function mock_ok_response() {
		$this->mock = function ( $pre, $args ) {
			$this->captured_args = $args;
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $args['filename'],
			);
		};
		add_filter( 'pre_http_request', $this->mock, 10, 2 );
	}

	/**
	 * Settings with a saved feed URL and auth header.
	 *
	 * @return array
	 */
	private function header_settings() {
		return array_merge(
			wss_settings_defaults(),
			array(
				'source_type'       => 'url',
				'feed_url'          => 'https://feeds.example.com/stock.csv',
				'auth_header_name'  => 'X-Api-Key',
				'auth_header_value' => 'secret-value',
			)
		);
	}

	public function test_run_source_sends_the_auth_header_to_its_saved_host() {
		$this->mock_ok_response();

		$source = ( new WSS_Feed() )->open_run_source( 'url', 'https://feeds.example.com/other.csv', $this->header_settings() );

		$this->assertIsArray( $source );
		$this->assertSame( 'secret-value', $this->captured_args['headers']['X-Api-Key'] );

		wp_delete_file( $source['path'] );
	}

	public function test_run_source_on_another_host_is_fetched_without_the_auth_header() {
		// A `wp wss fetch --source=` override on a different host must not receive the credential.
		$this->mock_ok_response();

		$source = ( new WSS_Feed() )->open_run_source( 'url', 'https://elsewhere.example.net/stock.csv', $this->header_settings() );

		$this->assertIsArray( $source );
		$this->assertArrayNotHasKey( 'X-Api-Key', $this->captured_args['headers'] );

		wp_delete_file( $source['path'] );
	}

	public function test_redirect_to_another_host_is_followed_without_the_auth_header() {
		// Requests announces each redirect through this action, with the location and headers
		// passed by reference, before it sends the next request. Replay that here.
		$sent       = array();
		$this->mock = function ( $pre, $args ) use ( &$sent ) {
			$hops = array( 'https://feeds.example.com/v2/stock.csv', 'https://cdn.example.net/stock.csv' );
			foreach ( $hops as $location ) {
				$headers = $args['headers'];
				$data    = array();
				$options = array();
				do_action_ref_array( 'requests-requests.before_redirect', array( &$location, &$headers, &$data, &$options, null ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's name for the Requests redirect hook.
				$sent[ $location ] = $headers;
			}

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $args['filename'],
			);
		};
		add_filter( 'pre_http_request', $this->mock, 10, 2 );

		$hooked = has_action( 'requests-requests.before_redirect' );
		$path   = ( new WSS_Feed() )->download_remote( 'https://feeds.example.com/stock.csv', 'X-Api-Key', 'secret-value' );

		$this->assertIsString( $path );
		$this->assertSame( 'secret-value', $sent['https://feeds.example.com/v2/stock.csv']['X-Api-Key'], 'A same-host redirect keeps the header.' );
		$this->assertArrayNotHasKey( 'X-Api-Key', $sent['https://cdn.example.net/stock.csv'], 'A redirect to another host drops the header.' );
		$this->assertSame( $hooked, has_action( 'requests-requests.before_redirect' ), 'The redirect guard is removed after the request.' );

		wp_delete_file( $path );
	}

	public function test_loopback_feed_url_is_refused_without_a_request() {
		$result = ( new WSS_Feed() )->download_remote( 'http://127.0.0.1/feed.csv' );

		$this->assertWPError( $result );
		$this->assertSame( 'fetch_failed', $result->get_error_code() );
	}
}
