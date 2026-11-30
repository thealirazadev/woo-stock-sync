<?php
/**
 * Feed URL redaction for logs and screens (pure logic; no WordPress required).
 *
 * @package WooStockSync
 */

/**
 * Unit tests for wss_redact_url() and the URL source display.
 *
 * @covers ::wss_redact_url
 * @covers ::wss_format_source
 */
class Test_Redact_Url extends \PHPUnit\Framework\TestCase {

	public function test_plain_url_is_unchanged() {
		$this->assertSame( 'https://feeds.example.com/stock.csv', wss_redact_url( 'https://feeds.example.com/stock.csv' ) );
		$this->assertSame( 'http://feeds.example.com:8080/a/b.json', wss_redact_url( 'http://feeds.example.com:8080/a/b.json' ) );
		$this->assertSame( 'https://feeds.example.com', wss_redact_url( 'https://feeds.example.com' ) );
	}

	public function test_query_values_are_masked_and_names_kept() {
		$this->assertSame(
			'https://feeds.example.com/export?format=***&api_key=***',
			wss_redact_url( 'https://feeds.example.com/export?format=csv&api_key=s3cr3t-token' )
		);
		$this->assertSame(
			'https://feeds.example.com/export?token=***&empty=***',
			wss_redact_url( 'https://feeds.example.com/export?token=abc%3D%3D&empty=' )
		);
	}

	public function test_bare_query_entries_are_masked() {
		$this->assertSame( 'https://feeds.example.com/feed.csv?***', wss_redact_url( 'https://feeds.example.com/feed.csv?0f9c2a7be1d4' ) );
		$this->assertSame( 'https://feeds.example.com/feed.csv?a=***', wss_redact_url( 'https://feeds.example.com/feed.csv?&a=1&' ) );
	}

	public function test_user_info_and_fragment_are_removed() {
		$redacted = wss_redact_url( 'https://supplier:hunter2@feeds.example.com/stock.csv#k=secret' );

		$this->assertSame( 'https://***@feeds.example.com/stock.csv', $redacted );
		$this->assertStringNotContainsString( 'hunter2', $redacted );
		$this->assertStringNotContainsString( 'supplier', $redacted );
		$this->assertStringNotContainsString( 'secret', $redacted );
	}

	public function test_values_that_are_not_absolute_urls_redact_to_empty() {
		$this->assertSame( '', wss_redact_url( '' ) );
		$this->assertSame( '', wss_redact_url( 'feeds.example.com/stock.csv?key=secret' ) );
		$this->assertSame( '', wss_redact_url( 'http:///nohost?key=secret' ) );
	}

	public function test_run_source_display_masks_url_credentials() {
		$url_run = (object) array(
			'source_type' => 'url',
			'source_ref'  => 'https://feeds.example.com/stock.csv?key=s3cr3t',
		);
		$this->assertSame( 'https://feeds.example.com/stock.csv?key=***', wss_format_source( $url_run ) );

		$upload_run = (object) array(
			'source_type' => 'upload',
			'source_ref'  => '/var/www/wp-content/uploads/wss-feeds/feed-abc.csv',
		);
		$this->assertSame( 'feed-abc.csv', wss_format_source( $upload_run ) );
	}
}
