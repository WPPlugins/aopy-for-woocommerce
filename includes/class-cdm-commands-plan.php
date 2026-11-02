<?php
/**
 * class-cdm-commands-plan.php
 *
 * Turns a command's coupon fields into WC_Coupon setter calls, with every value
 * checked. Split out of class-cdm-commands.php (the facade, Aopy_Commands) so
 * the part that decides what a coupon may look like reads on its own: a coupon
 * is money, so this is the file a reviewer opens first.
 *
 * A command is data, never code: no field is executed, included or evaluated,
 * and a field this version does not know makes the whole command refuse.
 *
 * @internal Call Aopy_Commands::coupon_plan(), the stable entry point.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Commands_Plan {

	/**
	 * Turns a command's coupon fields into WC_Coupon setter calls, with every
	 * value checked. WooCommerce reads a date without a zone in the shop's own
	 * zone, the same rule its REST API applies to `date_expires`.
	 *
	 * @param mixed $spec
	 * @return array|null { setters: {setter: value}, meta: {key: value}, owner } or null to refuse.
	 */
	public static function coupon_plan( $spec ) {
		if ( ! is_array( $spec ) ) {
			return null;
		}
		$setters = array();
		$meta    = array();
		foreach ( $spec as $key => $value ) {
			switch ( $key ) {
				case 'code':
					if ( '' !== $value ) {
						return null; // Codes come only from the command's codes list.
					}
					break;
				case 'discount_type':
					if ( ! in_array( $value, array( 'percent', 'fixed_cart' ), true ) ) {
						return null;
					}
					$setters['set_discount_type'] = $value;
					break;
				case 'amount':
				case 'minimum_amount':
					if ( ! is_string( $value ) || ! preg_match( '/^\d{1,12}(\.\d{1,6})?$/', $value ) ) {
						return null;
					}
					$setters[ 'set_' . $key ] = $value;
					break;
				case 'date_expires':
					if ( null === $value ) {
						break;
					}
					if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})?)?$/', $value ) ) {
						return null;
					}
					$setters['set_date_expires'] = $value;
					break;
				case 'individual_use':
				case 'free_shipping':
					if ( ! is_bool( $value ) ) {
						return null;
					}
					$setters[ 'set_' . $key ] = $value;
					break;
				case 'usage_limit':
				case 'usage_limit_per_user':
					if ( ! is_int( $value ) || $value < 0 ) {
						return null;
					}
					$setters[ 'set_' . $key ] = $value;
					break;
				case 'product_ids':
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $product_id ) {
						if ( ! is_int( $product_id ) || $product_id <= 0 ) {
							return null;
						}
					}
					$setters['set_product_ids'] = array_values( $value );
					break;
				case 'email_restrictions':
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $email ) {
						if ( ! is_string( $email ) || ! is_email( $email ) ) {
							return null;
						}
					}
					$setters['set_email_restrictions'] = array_values( $value );
					break;
				case 'meta_data':
					if ( ! is_array( $value ) ) {
						return null;
					}
					foreach ( $value as $entry ) {
						if (
							! is_array( $entry ) || ! isset( $entry['key'], $entry['value'] )
							|| ! is_string( $entry['key'] ) || ! is_string( $entry['value'] )
							|| ! preg_match( '/^aopy_[a-z0-9_]{1,40}$/', $entry['key'] )
							|| strlen( $entry['value'] ) > 200
						) {
							return null; // Only Aopy's own meta, never a WooCommerce or theme key.
						}
						$meta[ $entry['key'] ] = $entry['value'];
					}
					break;
				default:
					return null;
			}
		}
		if ( ! isset( $setters['set_discount_type'], $setters['set_amount'] ) ) {
			return null;
		}
		if ( empty( $meta[ Aopy_Commands::OWNER_META ] ) ) {
			return null;
		}
		return array(
			'setters' => $setters,
			'meta'    => $meta,
			'owner'   => $meta[ Aopy_Commands::OWNER_META ],
		);
	}
}
