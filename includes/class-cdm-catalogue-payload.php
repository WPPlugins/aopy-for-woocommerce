<?php
/**
 * class-cdm-catalogue-payload.php (1.10.0)
 *
 * Builds the product JSON of a catalogue batch with WooCommerce's own REST v3
 * controllers, so Aopy maps it with the exact code it uses for a store it reads
 * over the REST API (byte-identical shape, no second mapping to keep in step).
 * The controllers are called directly, never through rest_do_request(): that
 * runs the permission check as user 0 inside Action Scheduler and gets a 401.
 *
 * Each item is { product, variations } where `variations` is the variation
 * list of a variable product, [] for a product that has none (Aopy then clears
 * a stale variant list), or null with `variations_omitted: true` when the
 * product with its variations is too big to send (Aopy keeps what it has).
 *
 * Sizes: a batch holds at most Aopy_Catalogue::ITEMS_MAX items and about
 * BATCH_MAX_BYTES of JSON. A bigger product goes alone; over PRODUCT_MAX_BYTES
 * it goes without its variations; still over, or unreadable, it is "kept":
 * never sent this pass, and reported so Aopy never removes it.
 *
 * @internal Reached through Aopy_Catalogue_Pass only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Catalogue_Payload {

	/**
	 * @param int[] $ids   Product ids, ascending.
	 * @param int   $limit Most items in this batch (1..ITEMS_MAX).
	 * @return array { items: array[], consumed: int[], kept: int[] }. `consumed`
	 *               is every id this batch settled (sent or kept), in order;
	 *               an id not consumed starts the next batch.
	 */
	public static function build_batch( $ids, $limit ) {
		$items    = array();
		$consumed = array();
		$kept     = array();
		$bytes    = 0;
		foreach ( $ids as $id ) {
			if ( count( $items ) >= $limit ) {
				break;
			}
			$item = self::item( (int) $id );
			$size = null === $item ? 0 : self::size( $item );
			if ( null === $item || 0 === $size ) {
				$kept[]     = (int) $id;
				$consumed[] = (int) $id;
				continue;
			}
			if ( $size > Aopy_Catalogue::BATCH_MAX_BYTES ) {
				if ( array() !== $items ) {
					break; // It goes alone, in the next batch.
				}
				if ( $size > Aopy_Catalogue::PRODUCT_MAX_BYTES ) {
					$item = array(
						'product'            => $item['product'],
						'variations'         => null,
						'variations_omitted' => true,
					);
					$size = self::size( $item );
				}
				$consumed[] = (int) $id;
				if ( 0 === $size || $size > Aopy_Catalogue::PRODUCT_MAX_BYTES ) {
					$kept[] = (int) $id;
					continue;
				}
				$items[] = $item;
				break;
			}
			if ( $bytes + $size > Aopy_Catalogue::BATCH_MAX_BYTES ) {
				break;
			}
			$items[]    = $item;
			$bytes     += $size;
			$consumed[] = (int) $id;
		}
		return array(
			'items'    => $items,
			'consumed' => $consumed,
			'kept'     => $kept,
		);
	}

	/**
	 * @param int $id
	 * @return array|null { product, variations } or null when it cannot be read.
	 */
	public static function item( $id ) {
		try {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				return null;
			}
			$data = self::rest_data( new WC_REST_Products_Controller(), $product, '/wc/v3/products/' . $id, array( 'id' => $id ) );
			if ( ! isset( $data['id'] ) ) {
				return null;
			}
			$variations = array();
			if ( isset( $data['variations'] ) && is_array( $data['variations'] ) && array() !== $data['variations'] ) {
				$controller = new WC_REST_Product_Variations_Controller();
				foreach ( $data['variations'] as $variation_id ) {
					$variation = wc_get_product( (int) $variation_id );
					if ( ! $variation ) {
						continue; // Gone since the parent was read: the REST list would not show it either.
					}
					$variations[] = self::rest_data(
						$controller,
						$variation,
						'/wc/v3/products/' . $id . '/variations/' . (int) $variation_id,
						array(
							'product_id' => $id,
							'id'         => (int) $variation_id,
						)
					);
				}
			}
			return array(
				'product'    => $data,
				'variations' => $variations,
			);
		} catch ( Throwable $e ) {
			Aopy_Api_Client::log_failure( Aopy_Catalogue::PATH, 'product ' . $id . ' could not be read: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * One object as WooCommerce's REST API would answer it in `view` context,
	 * without `_links`.
	 *
	 * @param object $controller
	 * @param object $object
	 * @param string $route
	 * @param array  $params
	 * @return array
	 * @throws RuntimeException When the controller returns no data.
	 */
	private static function rest_data( $controller, $object, $route, $params ) {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_param( 'context', 'view' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( is_callable( array( $controller, 'prepare_object_for_response' ) ) ) {
			$response = $controller->prepare_object_for_response( $object, $request );
		} else {
			// Declared protected on some WooCommerce versions.
			$method = new ReflectionMethod( $controller, 'prepare_object_for_response' );
			$method->setAccessible( true );
			$response = $method->invoke( $controller, $object, $request );
		}
		$data = ( is_object( $response ) && method_exists( $response, 'get_data' ) ) ? $response->get_data() : null;
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( esc_html( 'no REST data for ' . $route ) );
		}
		unset( $data['_links'] );
		return $data;
	}

	/**
	 * @param array $item
	 * @return int Encoded bytes, as Aopy_Api_Client sends them; 0 when it cannot be encoded.
	 */
	public static function size( $item ) {
		$json = wp_json_encode( $item );
		return is_string( $json ) ? strlen( $json ) : 0;
	}
}
