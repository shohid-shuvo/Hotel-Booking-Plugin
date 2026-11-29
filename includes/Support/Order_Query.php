<?php
/** WooCommerce metadata queries for both HPOS and legacy post storage. */
namespace ARC\HotelCore\Support;
defined( 'ABSPATH' ) || exit;

class Order_Query {
	private static bool $cpt_adapter_registered = false;

	public static function get_orders( array $args ): array|\stdClass {
		return wc_get_orders( self::prepare_args( $args ) );
	}

	private static function prepare_args( array $args ): array {
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( ! $hpos && ! empty( $args['meta_query'] ) ) {
			if ( ! self::$cpt_adapter_registered ) {
				add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', [ self::class, 'apply_cpt_meta_query' ], 10, 2 );
				self::$cpt_adapter_registered = true;
			}
			$args['arc_meta_query'] = $args['meta_query'];
			unset( $args['meta_query'] );
		}
		return $args;
	}

	public static function apply_cpt_meta_query( array $query, array $query_vars ): array {
		if ( ! empty( $query_vars['arc_meta_query'] ) ) {
			$query['meta_query'] = empty( $query['meta_query'] ) ? $query_vars['arc_meta_query'] : [
				'relation' => 'AND',
				$query['meta_query'],
				$query_vars['arc_meta_query'],
			];
		}
		return $query;
	}
}
