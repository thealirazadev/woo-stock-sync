<?php
/**
 * Staged-row preparation unit tests.
 *
 * @package WooStockSync
 */

/**
 * Unit tests for making parsed rows safe to stage (pure logic; no WordPress required).
 *
 * @covers WSS_Runner::prepare_staged_row
 */
class Test_Staging extends \PHPUnit\Framework\TestCase {

	/**
	 * A parsed row as WSS_Feed::map_and_validate_row() returns it.
	 *
	 * @param string $sku     SKU.
	 * @param string $status  Row status.
	 * @param string $reason  Reason.
	 * @param string $message Message.
	 * @return array
	 */
	private function row( $sku, $status = 'staged', $reason = '', $message = '' ) {
		return array(
			'row_num'    => 1,
			'sku'        => $sku,
			'new_values' => 'staged' === $status ? array( 'stock' => '5' ) : array(),
			'status'     => $status,
			'reason'     => $reason,
			'message'    => $message,
		);
	}

	public function test_a_plain_row_is_unchanged() {
		$row = $this->row( 'ABC-123' );

		$this->assertSame( $row, WSS_Runner::prepare_staged_row( $row ) );
	}

	public function test_a_multibyte_sku_within_the_limit_is_kept_whole() {
		// 40 characters but 120 bytes: a byte cut at 100 used to mangle it into another SKU.
		$sku = str_repeat( "\u{5546}\u{54C1}", 20 );

		$row = WSS_Runner::prepare_staged_row( $this->row( $sku ) );

		$this->assertSame( 'staged', $row['status'] );
		$this->assertSame( $sku, $row['sku'] );
	}

	public function test_a_windows_1252_sku_fails_with_valid_text() {
		// "CAFÉ-01" saved by Excel as Windows-1252: É is the lone byte 0xC9.
		$row = WSS_Runner::prepare_staged_row( $this->row( "CAF\xC9-01" ) );

		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'invalid_sku', $row['reason'] );
		$this->assertSame( array(), $row['new_values'], 'a row that cannot be matched carries no values' );
		$this->assertSame( "CAF\u{FFFD}-01", $row['sku'] );
		$this->assertSame( 1, preg_match( '//u', $row['message'] ) );
		$this->assertStringContainsString( 'UTF-8', $row['message'] );
	}

	public function test_an_over_long_sku_fails_and_is_cut_at_a_character() {
		$sku = str_repeat( 'a', 99 ) . "\u{00E9}\u{00E9}";

		$row = WSS_Runner::prepare_staged_row( $this->row( $sku ) );

		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'invalid_sku', $row['reason'] );
		$this->assertStringContainsString( '100', $row['message'] );
		$this->assertSame( str_repeat( 'a', 99 ) . "\u{00E9}", $row['sku'], 'cut to 100 characters, not 100 bytes' );
	}

	public function test_a_sku_of_exactly_the_limit_is_accepted() {
		$sku = str_repeat( "\u{00E9}", WSS_Runner::SKU_MAX_LENGTH );

		$row = WSS_Runner::prepare_staged_row( $this->row( $sku ) );

		$this->assertSame( 'staged', $row['status'] );
		$this->assertSame( $sku, $row['sku'] );
	}

	public function test_an_already_failed_row_keeps_its_reason_and_gets_valid_text() {
		// An invalid price cell from a Windows-1252 feed ("€12", € is 0x80) is quoted in the message.
		$row = WSS_Runner::prepare_staged_row(
			$this->row( 'ABC-1', 'failed', 'invalid_number', "The stock value \"\x8012\" is not a valid non-negative number." )
		);

		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'invalid_number', $row['reason'] );
		$this->assertSame( "The stock value \"\u{FFFD}12\" is not a valid non-negative number.", $row['message'] );
	}

	public function test_a_failed_row_with_a_bad_sku_keeps_its_own_reason() {
		$row = WSS_Runner::prepare_staged_row( $this->row( "DUP\xC9", 'failed', 'duplicate_sku', 'Seen before.' ) );

		$this->assertSame( 'duplicate_sku', $row['reason'] );
		$this->assertSame( "DUP\u{FFFD}", $row['sku'] );
	}

	public function test_markup_like_text_survives_the_round_trip() {
		$row = WSS_Runner::prepare_staged_row( $this->row( "A&amp;B <x> 'q' \xC9" ) );

		$this->assertSame( "A&amp;B <x> 'q' \u{FFFD}", $row['sku'] );
	}
}
