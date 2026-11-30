<?php
/**
 * Unit tests for feed number normalization (pure logic; no WordPress required).
 *
 * @package WooStockSync
 */

/**
 * Plain-decimal normalization and the exact stock-amount check.
 *
 * @covers ::wss_normalize_decimal
 * @covers ::wss_is_exact_stock_amount
 */
class Test_Decimal extends \PHPUnit\Framework\TestCase {

	public function test_plain_values_pass_through_byte_for_byte() {
		$this->assertSame( '19.99', wss_normalize_decimal( '19.99' ) );
		$this->assertSame( '3.50', wss_normalize_decimal( '3.50' ) );
		$this->assertSame( '0', wss_normalize_decimal( '0' ) );
		$this->assertSame( '007', wss_normalize_decimal( '007' ) );
		$this->assertSame( '12', wss_normalize_decimal( ' 12 ' ) );
	}

	public function test_scientific_notation_is_expanded_exactly() {
		// wc_format_decimal() would turn each of these into a different number by dropping the "E".
		$this->assertSame( '150', wss_normalize_decimal( '1.5E+2' ) );
		$this->assertSame( '150', wss_normalize_decimal( '1.50E+2' ) );
		$this->assertSame( '1000', wss_normalize_decimal( '1e3' ) );
		$this->assertSame( '12.5', wss_normalize_decimal( '1.25E1' ) );
		$this->assertSame( '0.15', wss_normalize_decimal( '1.5E-1' ) );
		$this->assertSame( '0.001', wss_normalize_decimal( '1E-3' ) );
		$this->assertSame( '5', wss_normalize_decimal( '0.5E+1' ) );
		$this->assertSame( '2.5', wss_normalize_decimal( '2.5E0' ) );
		$this->assertSame( '1234567890123456.78', wss_normalize_decimal( '1.23456789012345678E+15' ), 'no float rounding' );
	}

	public function test_loose_but_unambiguous_forms_are_tidied() {
		$this->assertSame( '5', wss_normalize_decimal( '+5' ) );
		$this->assertSame( '5', wss_normalize_decimal( '5.' ) );
		$this->assertSame( '0.5', wss_normalize_decimal( '.5' ) );
		$this->assertSame( '3.50', wss_normalize_decimal( '+3.50' ) );
	}

	public function test_json_native_numbers() {
		$this->assertSame( '7', wss_normalize_decimal( 7 ) );
		$this->assertSame( '19.99', wss_normalize_decimal( 19.99 ) );
		$this->assertSame( '0.00001', wss_normalize_decimal( 0.00001 ), 'a float that casts to 1.0E-5' );
		$this->assertSame( '150', wss_normalize_decimal( 150.0 ) );
	}

	public function test_non_numbers_are_rejected() {
		$rejected = array( '', 'abc', '-3', '-0', '1,5', '1,000', '$9.99', '9.99USD', '1 000', 'INF', 'NAN', '+', '.', 'e5', '1e', '1.2.3', '1e+', '1E2.5' );
		foreach ( $rejected as $value ) {
			$this->assertNull( wss_normalize_decimal( $value ), sprintf( '"%s" is rejected', $value ) );
		}

		$this->assertNull( wss_normalize_decimal( '0x1A' ), 'hex is rejected' ); // phpcs:ignore PHPCompatibility.Miscellaneous.ValidIntegers.HexNumericStringFound -- the hex string is the input under test.
		$this->assertNull( wss_normalize_decimal( true ) );
		$this->assertNull( wss_normalize_decimal( false ) );
		$this->assertNull( wss_normalize_decimal( null ) );
		$this->assertNull( wss_normalize_decimal( array( 1 ) ) );
		$this->assertNull( wss_normalize_decimal( INF ) );
		$this->assertNull( wss_normalize_decimal( NAN ) );
		$this->assertNull( wss_normalize_decimal( -1.5 ) );
	}

	public function test_exponents_beyond_the_bound_are_rejected() {
		$this->assertSame( '1000000000000000', wss_normalize_decimal( '1E+15' ) );
		$this->assertNull( wss_normalize_decimal( '1E+16' ) );
		$this->assertNull( wss_normalize_decimal( '1E-400' ) );
		$this->assertNull( wss_normalize_decimal( '9E999999999999' ) );
	}

	public function test_exact_stock_amount_rejects_values_the_store_would_truncate() {
		// Stub mode has no wc_stock_amount(), so the WooCommerce default (intval) applies.
		$this->assertTrue( wss_is_exact_stock_amount( '12' ) );
		$this->assertTrue( wss_is_exact_stock_amount( '0' ) );
		$this->assertTrue( wss_is_exact_stock_amount( '12.0' ) );
		$this->assertFalse( wss_is_exact_stock_amount( '12.5' ) );
		$this->assertFalse( wss_is_exact_stock_amount( '0.001' ) );
		$this->assertFalse( wss_is_exact_stock_amount( '99999999999999999999999' ), 'integer overflow is not exact' );
	}
}
