<?php
/**
 * Decides the stock quantity an apply writes for a planned row.
 *
 * @package WooStockSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure stock-write planning, kept free of WordPress so it can be unit tested in isolation.
 *
 * A run is previewed first and applied later, sometimes much later. Orders keep reducing stock in
 * between, so writing the feed quantity as-is would put every unit sold since the preview back on
 * sale. Instead the apply writes the change the preview showed (feed minus the previewed quantity)
 * on top of the quantity the product held right before the apply. That base comes from the run's
 * insert-once snapshot, so a batch that dies and is resumed computes the same target again rather
 * than applying the change twice.
 */
class WSS_Stock_Write {

	/**
	 * Plan the stock value to write for one row.
	 *
	 * @param mixed $feed      Feed quantity staged for the row.
	 * @param mixed $previewed Quantity the product held when the run was diffed (null when it was
	 *                         managed but unset, or when the row predates this field).
	 * @param mixed $prior     Quantity the product held right before the apply, from the run's
	 *                         snapshot (null when managed but unset).
	 * @return array {
	 *     @type bool      $write Whether stock should be written at all.
	 *     @type int|float $value Quantity to write (meaningful only when $write is true).
	 *     @type int|float $drift How far stock moved between the preview and the apply (0 when the
	 *                            feed value is written as-is).
	 * }
	 */
	public static function plan( $feed, $previewed, $prior ) {
		$feed = self::number( $feed );

		if ( null === $feed ) {
			return array(
				'write' => false,
				'value' => 0,
				'drift' => 0,
			);
		}

		$previewed = self::number( $previewed );
		$prior     = self::number( $prior );

		// Without both reference points there is no change to carry over: write the feed value.
		if ( null === $previewed || null === $prior ) {
			return array(
				'write' => true,
				'value' => $feed,
				'drift' => 0,
			);
		}

		$change = self::tidy( $feed - $previewed );

		// The preview planned no stock change (the row is planned for its prices), so stock is left
		// alone and any sales or restocks since the preview stand.
		if ( 0 === $change ) {
			return array(
				'write' => false,
				'value' => $prior,
				'drift' => self::tidy( $prior - $previewed ),
			);
		}

		return array(
			'write' => true,
			'value' => self::tidy( $prior + $change ),
			'drift' => self::tidy( $prior - $previewed ),
		);
	}

	/**
	 * Read a quantity as a number, or null when it is blank or not numeric.
	 *
	 * @param mixed $value Raw value.
	 * @return int|float|null
	 */
	private static function number( $value ) {
		if ( null === $value || '' === $value || is_bool( $value ) || ! is_numeric( $value ) ) {
			return null;
		}

		return self::tidy( $value + 0 );
	}

	/**
	 * Round away float noise (0.1 + 0.2) and return whole quantities as integers, so a zero is
	 * always int 0 and can be compared strictly.
	 *
	 * @param int|float $value Quantity.
	 * @return int|float
	 */
	private static function tidy( $value ) {
		$value = round( (float) $value, 6 );

		if ( floor( $value ) === $value && abs( $value ) < PHP_INT_MAX ) {
			return (int) $value;
		}

		return $value;
	}
}
