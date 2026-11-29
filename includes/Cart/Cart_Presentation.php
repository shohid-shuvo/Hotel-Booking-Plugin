<?php

namespace ARC\HotelCore\Cart;

defined( 'ABSPATH' ) || exit;

class Cart_Presentation {
	public function init(): void {
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_action( 'woocommerce_before_cart_table', [ $this, 'reservation_heading' ] );
		add_action( 'woocommerce_before_cart_totals', [ $this, 'summary_heading' ] );
		add_filter( 'woocommerce_cart_item_name', [ $this, 'room_name' ], 10, 2 );
		add_filter( 'woocommerce_cart_item_thumbnail', [ $this, 'room_thumbnail' ], 10, 2 );
	}

	private function is_room_cart(): bool {
		return is_cart() && Cart_Guard::cart_has_room();
	}

	public function body_class( array $classes ): array {
		if ( $this->is_room_cart() ) {
			$classes[] = 'arc-room-cart';
		}
		return $classes;
	}

	public function reservation_heading(): void {
		if ( $this->is_room_cart() ) {
			echo '<h2 class="arc-room-cart-title">' . esc_html__( 'Your Reservation', 'arc-hotel-core' ) . '</h2>';
		}
	}

	public function summary_heading(): void {
		if ( $this->is_room_cart() ) {
			echo '<h2 class="arc-room-cart-title arc-room-cart-summary">' . esc_html__( 'Booking Summary', 'arc-hotel-core' ) . '</h2>';
		}
	}

	public function room_name( string $name, array $item ): string {
		$booking = $item['arc_room'] ?? $item['_arc_booking'] ?? [];
		return is_cart() && ! empty( $booking['room_type_name'] ) ? esc_html( $booking['room_type_name'] ) : $name;
	}

	public function room_thumbnail( string $thumbnail, array $item ): string {
		$booking = $item['arc_room'] ?? $item['_arc_booking'] ?? [];
		if ( ! is_cart() || empty( $booking['thumbnail_url'] ) ) {
			return $thumbnail;
		}

		$url = esc_url( $booking['thumbnail_url'] );
		return $url ? sprintf( '<img src="%s" alt="" loading="lazy" decoding="async">', $url ) : $thumbnail;
	}
}
