<?php
/**
 * Decides what a rollback writes for one product.
 *
 * @package WooStockSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure rollback planning: given what a product held before a run, what the run wrote, and what the
 * product holds now, work out which values to restore.
 *
 * A rollback can run hours or days after the apply. In that time orders reduce stock and the store
 * owner may edit prices by hand. Restoring every snapshot field to its prior value would throw all
 * of that away: a price-only sync rolled back after a week of sales would put stock back to what it
 * was a week ago and oversell. So a rollback only undoes what the run itself did:
 *
 * - Fields the run never wrote are left alone.
 * - Stock the run wrote is moved back by the run's own change. If 5 became 50 and 3 have sold since
 *   (47 now), rollback writes 5 - 3 = 2, keeping the sales.
 * - A price the run wrote is restored only while it still holds the value the run wrote. A price
 *   changed since (by hand or another tool) is kept and reported.
 *
 * Kept free of WordPress and WooCommerce calls so it can be unit tested on its own.
 */
class WSS_Rollback_Plan {

	/**
	 * Plan the restore for one product.
	 *
	 * @param array $prior   Snapshot taken before the first write: manages_stock (absent on
	 *                       snapshots from before it was recorded), stock_quantity,
	 *                       regular_price, sale_price.
	 * @param array $applied Values the run wrote, keyed stock / regular_price / sale_price, as
	 *                       staged in the run's applied rows. Empty when nothing was applied,
	 *                       which plans no writes.
	 * @param array $current The product now: manages_stock (bool), stock_quantity,
	 *                       regular_price, sale_price.
	 * @return array {
	 *     @type array $set     Field => value to write: stock_quantity ('' for managed-but-unset),
	 *                          regular_price, sale_price.
	 *     @type array $changes Field => what happened to a field that changed after the apply:
	 *                          array( 'kept' => true ) when it was left as is, or
	 *                          array( 'delta' => number ) when stock was moved back by the run's
	 *                          change while keeping the later difference.
	 * }
	 */
	public static function plan( array $prior, array $applied, array $current ) {
		$plan = array(
			'set'     => array(),
			'changes' => array(),
		);

		$current_manages = ! empty( $current['manages_stock'] );
		$current_stock   = isset( $current['stock_quantity'] ) ? $current['stock_quantity'] : null;
		$prior_stock     = isset( $prior['stock_quantity'] ) ? $prior['stock_quantity'] : null;

		// Stock: only when the run wrote it, stock was managed before, and is still managed now.
		if ( array_key_exists( 'stock', $applied ) && self::stock_was_managed( $prior ) && $current_manages ) {
			$written = $applied['stock'];

			if ( self::same_number( $current_stock, $written ) ) {
				$plan['set']['stock_quantity'] = self::stock_value( $prior_stock );
			} elseif ( is_numeric( $prior_stock ) && is_numeric( $current_stock ) && is_numeric( $written ) ) {
				$delta                         = self::as_number( $current_stock ) - self::as_number( $written );
				$plan['set']['stock_quantity'] = self::as_number( $prior_stock ) + $delta;
				$plan['changes']['stock']      = array( 'delta' => $delta );
			} else {
				// Nothing to measure the later change against (the quantity was unset before or is
				// unset now), so the current value is the safest one to keep.
				$plan['changes']['stock'] = array( 'kept' => true );
			}
		}

		foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
			if ( ! array_key_exists( $field, $applied ) ) {
				continue;
			}

			$now = isset( $current[ $field ] ) ? $current[ $field ] : '';
			if ( self::same_price( $now, $applied[ $field ] ) ) {
				$plan['set'][ $field ] = self::price_value( isset( $prior[ $field ] ) ? $prior[ $field ] : '' );
			} else {
				$plan['changes'][ $field ] = array( 'kept' => true );
			}
		}

		return $plan;
	}

	/**
	 * Whether stock was under management when the snapshot was taken.
	 *
	 * Snapshots written before manages_stock was recorded fall back to a non-null quantity.
	 *
	 * @param array $prior Snapshot.
	 * @return bool
	 */
	private static function stock_was_managed( array $prior ) {
		if ( array_key_exists( 'manages_stock', $prior ) ) {
			return ! empty( $prior['manages_stock'] );
		}

		return array_key_exists( 'stock_quantity', $prior ) && null !== $prior['stock_quantity'];
	}

	/**
	 * The value to pass to set_stock_quantity() for a prior quantity.
	 *
	 * A null prior quantity means managed-but-unset; '' restores that, whereas null would be coerced
	 * to 0 by wc_stock_amount().
	 *
	 * @param mixed $quantity Prior quantity.
	 * @return mixed
	 */
	private static function stock_value( $quantity ) {
		return ( null === $quantity || '' === $quantity ) ? '' : $quantity;
	}

	/**
	 * The value to pass to a price setter for a prior price.
	 *
	 * @param mixed $price Prior price.
	 * @return string
	 */
	private static function price_value( $price ) {
		return ( null === $price ) ? '' : (string) $price;
	}

	/**
	 * Whether two stock quantities are the same number. Null or blank never matches a number.
	 *
	 * @param mixed $a First quantity.
	 * @param mixed $b Second quantity.
	 * @return bool
	 */
	private static function same_number( $a, $b ) {
		if ( ! is_numeric( $a ) || ! is_numeric( $b ) ) {
			return false;
		}

		return self::as_number( $a ) === self::as_number( $b );
	}

	/**
	 * Whether two prices are equal once formatting is ignored ("15.00" equals "15"; "" equals "").
	 *
	 * @param mixed $a First price.
	 * @param mixed $b Second price.
	 * @return bool
	 */
	private static function same_price( $a, $b ) {
		$a = trim( (string) $a );
		$b = trim( (string) $b );

		if ( '' === $a || '' === $b ) {
			return $a === $b;
		}

		return is_numeric( $a ) && is_numeric( $b ) && (float) $a === (float) $b;
	}

	/**
	 * A numeric value as an int when it is whole, else a float, so whole quantities stay integers.
	 *
	 * @param mixed $value Numeric value.
	 * @return int|float
	 */
	private static function as_number( $value ) {
		$number = (float) $value;

		return ( floor( $number ) === $number && abs( $number ) < PHP_INT_MAX ) ? (int) $number : $number;
	}
}
