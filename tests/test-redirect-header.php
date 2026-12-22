<?php
/**
 * Auth header handling on feed redirects (pure logic; no WordPress required).
 *
 * @package WooStockSync
 */

/**
 * Unit tests for WSS_Feed::strip_header_off_host().
 *
 * @covers WSS_Feed::strip_header_off_host
 */
class Test_Redirect_Header extends \PHPUnit\Framework\TestCase {

	public function test_same_host_redirect_keeps_the_auth_header() {
		$headers = array( 'X-Api-Key' => 'secret-value' );

		$this->assertSame(
			$headers,
			WSS_Feed::strip_header_off_host( 'https://FEEDS.example.com/v2/stock.csv', $headers, 'https://feeds.example.com/stock.csv', 'X-Api-Key' )
		);
	}

	public function test_redirect_to_another_host_drops_the_auth_header() {
		$headers = array(
			'X-Api-Key' => 'secret-value',
			'Accept'    => 'text/csv',
		);

		$this->assertSame(
			array( 'Accept' => 'text/csv' ),
			WSS_Feed::strip_header_off_host( 'https://cdn.example.net/stock.csv', $headers, 'https://feeds.example.com/stock.csv', 'X-Api-Key' )
		);
	}

	public function test_redirect_from_https_to_http_on_the_same_host_drops_the_auth_header() {
		$headers = array( 'X-Api-Key' => 'secret-value' );

		$this->assertSame(
			array(),
			WSS_Feed::strip_header_off_host( 'http://feeds.example.com/stock.csv', $headers, 'https://feeds.example.com/stock.csv', 'X-Api-Key' )
		);
	}

	public function test_header_name_is_matched_without_regard_to_case() {
		$headers = array( 'authorization' => 'Bearer secret-value' );

		$this->assertSame(
			array(),
			WSS_Feed::strip_header_off_host( 'https://cdn.example.net/stock.csv', $headers, 'https://feeds.example.com/stock.csv', 'Authorization' )
		);
	}

	public function test_unparseable_redirect_target_drops_the_auth_header() {
		$headers = array( 'X-Api-Key' => 'secret-value' );

		$this->assertSame(
			array(),
			WSS_Feed::strip_header_off_host( 'not a url', $headers, 'https://feeds.example.com/stock.csv', 'X-Api-Key' )
		);
	}
}
