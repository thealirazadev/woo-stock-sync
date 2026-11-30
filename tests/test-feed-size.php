<?php
/**
 * Remote feed size cap integration tests.
 *
 * @package WooStockSync
 */

/**
 * Integration tests for the download size cap in WSS_Feed::download_remote() (requires WordPress).
 *
 * @covers WSS_Feed
 */
class Test_Feed_Size extends WSS_Integration_TestCase {

	/**
	 * Arguments the last HTTP request was made with.
	 *
	 * @var array|null
	 */
	private $captured_args = null;

	/**
	 * Body the mocked server sends.
	 *
	 * @var string
	 */
	private $body = '';

	public function set_up() {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'mock_response' ), 10, 2 );
		add_filter(
			'wss_remote_feed_max_bytes',
			static function () {
				return 64;
			}
		);
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'mock_response' ), 10 );
		remove_all_filters( 'wss_remote_feed_max_bytes' );
		parent::tear_down();
	}

	/**
	 * Stand in for the transport: write the body to the stream file, honoring the byte limit the
	 * way WordPress does (bytes past the limit are dropped).
	 *
	 * @param false|array $pre  Short-circuit value.
	 * @param array       $args Request arguments.
	 * @return array
	 */
	public function mock_response( $pre, $args ) {
		$this->captured_args = $args;

		$body = $this->body;
		if ( ! empty( $args['limit_response_size'] ) ) {
			$body = substr( $body, 0, (int) $args['limit_response_size'] );
		}
		file_put_contents( $args['filename'], $body );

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
	}

	public function test_the_request_is_capped_one_byte_over_the_limit() {
		$this->body = "sku,qty\nA,1\n";

		$path = ( new WSS_Feed() )->download_remote( 'https://feeds.example.com/stock.csv' );

		$this->assertIsString( $path );
		$this->assertSame( 65, $this->captured_args['limit_response_size'] );
		$this->assertSame( $this->body, file_get_contents( $path ) );

		wp_delete_file( $path );
	}

	public function test_a_feed_of_exactly_the_limit_is_accepted() {
		$this->body = str_pad( "sku,qty\nA,1\n", 64, '#' );

		$path = ( new WSS_Feed() )->download_remote( 'https://feeds.example.com/stock.csv' );

		$this->assertIsString( $path );
		$this->assertSame( 64, filesize( $path ) );

		wp_delete_file( $path );
	}

	public function test_an_oversized_feed_is_refused_and_its_temp_file_removed() {
		// Cut at the limit this would end in "B,1", a valid-looking row with the wrong quantity.
		$this->body = "sku,qty\n" . str_repeat( "SKU-1,5\n", 6 ) . "S-2,5\nB,120\n";
		$this->assertSame( 62, strpos( $this->body, 'B,120' ) );

		$result = ( new WSS_Feed() )->download_remote( 'https://feeds.example.com/stock.csv' );

		$this->assertWPError( $result );
		$this->assertSame( 'fetch_failed', $result->get_error_code() );
		$this->assertFileDoesNotExist( $this->captured_args['filename'] );
	}
}
