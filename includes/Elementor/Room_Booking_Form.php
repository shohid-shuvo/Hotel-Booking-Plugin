<?php
/**
 * Single room "Book Now" form: [arc_room_booking]
 *
 * Flow: form POST -> admin-post handler -> server-side availability + price
 * check -> empty cart -> add hotel container product -> redirect to checkout.
 *
 * @package ARC\HotelCore\Elementor
 */

namespace ARC\HotelCore\Elementor;

use ARC\HotelCore\Booking\Room_Quote;
use ARC\HotelCore\Cart\Cart_Guard;
use ARC\HotelCore\Settings\Settings;
use ARC\HotelCore\Rooms\Room_Post_Type;
use ARC\HotelCore\Plugin;

defined( 'ABSPATH' ) || exit;

class Room_Booking_Form {

	const ACTION = 'arc_book_room';

	/**
	 * Register shortcode and admin-post hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_shortcode( 'arc_room_booking', [ __CLASS__, 'render' ] );
		add_action( 'admin_post_nopriv_' . self::ACTION, [ __CLASS__, 'handle' ] );
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle' ] );
	}

	/**
	 * Resolve the room post ID: shortcode attribute first, then current post.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return int Post ID.
	 */
	private static function resolve_post_id( array $atts ): int {
		$id = isset( $atts['room_id'] ) ? absint( $atts['room_id'] ) : 0;
		if ( ! $id ) {
			$id = (int) get_the_ID();
		}
		return ( $id && Room_Post_Type::POST_TYPE === get_post_type( $id ) ) ? $id : 0;
	}

	/**
	 * Render the Single Room Booking Widget Form.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML output.
	 */
	public static function render( array $atts = [] ): string {
		$atts    = shortcode_atts( [ 'room_id' => 0 ], $atts, 'arc_room_booking' );
		$post_id = self::resolve_post_id( $atts );

		// Elementor Theme Builder preview/editor: fall back to the first room so form is visible.
		if ( ! $post_id ) {
			$fallback = get_posts( [
				'post_type'   => Room_Post_Type::POST_TYPE,
				'numberposts' => 1,
				'fields'      => 'ids',
			] );
			$post_id  = $fallback ? (int) $fallback[0] : 0;
		}

		if ( ! $post_id ) {
			return '';
		}

		$today         = new \DateTimeImmutable( 'today', wp_timezone() );
		$stay          = self::stay_fields( $_GET );
		$valid_dates   = Room_Quote::validate_dates( $stay['check_in'], $stay['check_out'] );
		$arrival       = $valid_dates ? new \DateTimeImmutable( $stay['check_in'], $today->getTimezone() ) : $today;
		$min_check_out = $arrival->modify( '+1 day' )->format( 'Y-m-d' );
		$check_out     = $valid_dates ? $stay['check_out'] : $min_check_out;
		$from_price = (float) get_post_meta( $post_id, '_arc_from_price', true );
		$error      = is_string( $_GET['arc_err'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['arc_err'] ) ) : '';

		ob_start();
		?>
		<div class="arc-single-booking-box" style="background:#fff;border:1px solid #D5DBE3;border-radius:10px;padding:22px;box-shadow:0 4px 6px -1px rgba(0,0,0,0.05);">
			<?php if ( $from_price > 0 ) : ?>
				<div class="arc-box-header" style="border-bottom:1px solid #F2F6F5;padding-bottom:14px;margin-bottom:18px;">
					<span style="font-size:12px;text-transform:uppercase;color:#475467;letter-spacing:0.5px;display:block;"><?php esc_html_e( 'Rates from', 'arc-hotel-core' ); ?></span>
					<h3 style="margin:4px 0 0;font-size:24px;font-weight:700;color:#101828;">
						<?php echo esc_html( Settings::format_price( $from_price ) ); ?>
						<span style="font-size:13px;font-weight:400;color:#475467;">/ <?php esc_html_e( 'night', 'arc-hotel-core' ); ?></span>
					</h3>
				</div>
			<?php endif; ?>

			<form class="arc-room-booking" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="room_post_id" value="<?php echo esc_attr( $post_id ); ?>">
				<input type="hidden" name="arc_book_nonce" value="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>">

				<?php if ( ! empty( $error ) ) : ?>
					<div class="arc-booking-error" role="alert" style="background:#FDF2F2;color:#A3161B;padding:12px;border-radius:6px;margin-bottom:16px;font-size:13.5px;border-left:4px solid #A3161B;">
						&#9888; <?php echo esc_html( $error ); ?>
					</div>
				<?php endif; ?>

				<div style="display:flex;gap:12px;margin-bottom:14px;flex-wrap:wrap;">
					<div style="flex:1;min-width:130px;">
						<label for="arc_check_in" style="display:block;font-size:12px;font-weight:600;margin-bottom:6px;color:#101828;text-transform:uppercase;"><?php esc_html_e( 'Check-in', 'arc-hotel-core' ); ?></label>
						<input type="date" id="arc_check_in" name="check_in" min="<?php echo esc_attr( $today->format( 'Y-m-d' ) ); ?>" value="<?php echo esc_attr( $arrival->format( 'Y-m-d' ) ); ?>" required style="width:100%;padding:10px 12px;border:1px solid #D5DBE3;border-radius:6px;font-size:14px;background:#F2F6F5;color:#101828;">
					</div>
					<div style="flex:1;min-width:130px;">
						<label for="arc_check_out" style="display:block;font-size:12px;font-weight:600;margin-bottom:6px;color:#101828;text-transform:uppercase;"><?php esc_html_e( 'Check-out', 'arc-hotel-core' ); ?></label>
						<input type="date" id="arc_check_out" name="check_out" min="<?php echo esc_attr( $min_check_out ); ?>" value="<?php echo esc_attr( $check_out ); ?>" required style="width:100%;padding:10px 12px;border:1px solid #D5DBE3;border-radius:6px;font-size:14px;background:#F2F6F5;color:#101828;">
					</div>
				</div>

				<div style="display:flex;gap:12px;margin-bottom:20px;flex-wrap:wrap;">
					<div style="flex:1;min-width:130px;">
						<label for="arc_adults" style="display:block;font-size:12px;font-weight:600;margin-bottom:6px;color:#101828;text-transform:uppercase;"><?php esc_html_e( 'Adults', 'arc-hotel-core' ); ?></label>
						<select id="arc_adults" name="adults" style="width:100%;padding:10px 12px;border:1px solid #D5DBE3;border-radius:6px;font-size:14px;background:#F2F6F5;color:#101828;">
							<?php for ( $i = 1; $i <= 8; $i++ ) : ?>
								<option value="<?php echo (int) $i; ?>" <?php selected( $i, $stay['adults'] ); ?>><?php printf( esc_html__( '%d Adult(s)', 'arc-hotel-core' ), (int) $i ); ?></option>
							<?php endfor; ?>
						</select>
					</div>
					<div style="flex:1;min-width:130px;">
						<label for="arc_children" style="display:block;font-size:12px;font-weight:600;margin-bottom:6px;color:#101828;text-transform:uppercase;"><?php esc_html_e( 'Children', 'arc-hotel-core' ); ?></label>
						<select id="arc_children" name="children" style="width:100%;padding:10px 12px;border:1px solid #D5DBE3;border-radius:6px;font-size:14px;background:#F2F6F5;color:#101828;">
							<?php for ( $i = 0; $i <= 6; $i++ ) : ?>
								<option value="<?php echo (int) $i; ?>" <?php selected( $i, $stay['children'] ); ?>><?php printf( esc_html__( '%d Child(ren)', 'arc-hotel-core' ), (int) $i ); ?></option>
							<?php endfor; ?>
						</select>
					</div>
				</div>

				<button type="submit" class="arc-book-now-btn" style="width:100%;background:#C81E24;color:#fff;border:0;padding:14px 18px;border-radius:3px;font-weight:700;font-size:15px;letter-spacing:0.5px;cursor:pointer;transition:background 0.2s ease;">
					<?php esc_html_e( 'Book Now &bull; Proceed to Checkout', 'arc-hotel-core' ); ?> &rarr;
				</button>
			</form>
		</div>

		<?php
		return ob_get_clean();
	}

	/**
	 * admin-post handler: validate, verify availability + price server-side, add to cart, go to checkout.
	 *
	 * @return void
	 */
	public static function handle(): void {
		$post_id = is_string( $_POST['room_post_id'] ?? null ) ? absint( $_POST['room_post_id'] ) : 0;
		$back    = ( $post_id ? get_permalink( $post_id ) : false ) ?: home_url( '/' );

		// Nonce validation (supports both self::ACTION and arc_add_room_to_cart for cache resilience)
		$nonce = $_POST['arc_book_nonce'] ?? $_POST['arc_nonce'] ?? '';
		$nonce = is_string( $nonce ) ? sanitize_text_field( wp_unslash( $nonce ) ) : '';
		if ( ! self::verify_form_nonce( $nonce ) ) {
			self::fail( $back, __( 'Session expired or invalid security token. Please refresh the page and try again.', 'arc-hotel-core' ) );
		}

		if ( ! $post_id || Room_Post_Type::POST_TYPE !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id )
			|| get_post_meta( $post_id, '_arc_company_code', true ) !== Settings::get( 'company_code' ) ) {
			self::fail( $back, __( 'Invalid hotel room selected.', 'arc-hotel-core' ) );
		}

		$stay = self::stay_fields( $_POST );
		[ 'check_in' => $check_in, 'check_out' => $check_out, 'adults' => $adults, 'children' => $children ] = $stay;
		if ( ! Room_Quote::validate_dates( $check_in, $check_out ) ) {
			self::fail( $back, __( 'Please select valid check-in and check-out dates within the booking limits.', 'arc-hotel-core' ) );
		}
		$back = add_query_arg( $stay, $back );

		$room_type_id = (int) get_post_meta( $post_id, '_arc_room_type_id', true );
		if ( ! $room_type_id ) {
			self::fail( $back, __( 'This room is not currently connected for online booking.', 'arc-hotel-core' ) );
		}

		if ( ! function_exists( 'wc_load_cart' ) || ! function_exists( 'WC' ) ) {
			self::fail( $back, __( 'Booking checkout system is temporarily unavailable.', 'arc-hotel-core' ) );
		}

		wc_load_cart();
		$cart = WC()->cart;
		if ( ! $cart || ! WC()->session ) {
			self::fail( $back, __( 'Booking checkout system is temporarily unavailable.', 'arc-hotel-core' ) );
		}

		if ( Cart_Guard::cart_has_food() ) {
			self::fail( $back, Cart_Guard::food_conflict_message() );
		}

		$result = Room_Quote::search( $check_in, $check_out, $adults, $children, $room_type_id );
		if ( ! $result->ok() ) {
			self::fail( $back, __( 'Could not verify room availability right now. Please try again shortly.', 'arc-hotel-core' ) );
		}

		$picked = Room_Quote::select( $result->data(), $room_type_id );
		if ( ! $picked ) {
			self::fail( $back, __( 'Sorry, no rooms are available for the selected dates and guest count.', 'arc-hotel-core' ) );
		}

		$product_id = Plugin::ensure_room_container_product();
		$product    = $product_id ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			self::fail( $back, __( 'The booking product is temporarily unavailable. Please contact the hotel to reserve your room.', 'arc-hotel-core' ) );
		}

		$booking_data                   = Room_Quote::booking_data( $picked, $check_in, $check_out, $adults, $children );
		$booking_data['room_post_id']   = $post_id;
		$booking_data['room_type_name'] = $booking_data['room_type_name'] ?: sanitize_text_field( get_the_title( $post_id ) );
		$booking_data['thumbnail_url']  = $booking_data['thumbnail_url'] ?: esc_url_raw( (string) get_the_post_thumbnail_url( $post_id, 'full' ) );

		// Provide both 'arc_room' (for Cart_Guard/Checkout_Fields) and '_arc_booking' (for Order meta)
		$cart_item_data = [
			'_is_hotel_room' => 'yes',
			'arc_room'       => $booking_data,
			'_arc_booking'   => $booking_data,
		];

		if ( ! $cart->is_empty() ) {
			$cart->empty_cart();
		}
		if ( ! $cart->add_to_cart( $product_id, 1, 0, [], $cart_item_data ) ) {
			self::fail( $back, __( 'Could not start your booking session. Please try again.', 'arc-hotel-core' ) );
		}

		wp_safe_redirect( wc_get_checkout_url(), 303 );
		exit;
	}

	private static function stay_fields( array $input ): array {
		$adults   = filter_var( $input['adults'] ?? 2, FILTER_VALIDATE_INT );
		$children = filter_var( $input['children'] ?? 0, FILTER_VALIDATE_INT );

		return [
			'check_in'  => is_string( $input['check_in'] ?? null ) ? sanitize_text_field( wp_unslash( $input['check_in'] ) ) : '',
			'check_out' => is_string( $input['check_out'] ?? null ) ? sanitize_text_field( wp_unslash( $input['check_out'] ) ) : '',
			'adults'    => false === $adults ? 2 : max( 1, min( 8, $adults ) ),
			'children'  => false === $children ? 0 : max( 0, min( 6, $children ) ),
		];
	}

	/** Verify the submitting user's nonce; cached guest pages refresh through REST. */
	public static function verify_form_nonce( string $nonce ): bool {
		if ( empty( $nonce ) ) {
			return false;
		}

		// 1. Direct verify against current user (guest if guest, logged-in user if logged-in)
		if ( wp_verify_nonce( $nonce, self::ACTION ) || wp_verify_nonce( $nonce, 'arc_add_room_to_cart' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Redirect back with error notice.
	 *
	 * @param string $url     Return URL.
	 * @param string $message Error message.
	 * @return void
	 */
	private static function fail( string $url, string $message ): void {
		wp_safe_redirect( add_query_arg( 'arc_err', rawurlencode( $message ), $url ) );
		exit;
	}
}
