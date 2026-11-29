<?php

namespace ARC\HotelCore\Account;

use ARC\HotelCore\Cart\Cart_Guard;
use ARC\HotelCore\Settings\Settings;
use ARC\HotelCore\Support\Guest_Identity;
use ARC\HotelCore\Support\Order_Query;
use ARC\HotelCore\Track\Track_Controller;

defined( 'ABSPATH' ) || exit;

class MyAccount {

	private const ENDPOINT = 'hotel-bookings';
	private const ID_FIELD = 'arc_id_number';
	private const ID_META = '_arc_id_number';
	private const PER_PAGE = 6;
	public const REWRITE_OPTION = 'arc_account_rewrite_ready';

	public function init(): void {
		add_filter( 'woocommerce_get_query_vars', [ $this, 'add_endpoint' ] );
		add_action( 'init', [ $this, 'maybe_flush_rewrites' ], 20 );
		add_filter( 'woocommerce_account_menu_items', [ $this, 'menu_items' ] );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', [ $this, 'tab_title' ] );
		add_filter( 'woocommerce_my_account_my_orders_query', [ $this, 'food_orders_query' ] );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', [ $this, 'food_orders_cpt_args' ], 10, 2 );
		add_filter( 'posts_where', [ $this, 'food_orders_cpt_where' ], 10, 2 );
		add_filter( 'woocommerce_orders_table_query_clauses', [ $this, 'food_orders_hpos_clauses' ], 10, 3 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', [ $this, 'render_bookings' ] );
		add_action( 'template_redirect', [ $this, 'handle_cancellation' ] );
		add_action( 'wp_ajax_arc_account_booking_status', [ $this, 'ajax_booking_status' ] );
		add_action( 'woocommerce_before_customer_login_form', [ $this, 'open_auth_grid' ], 20 );
		add_action( 'woocommerce_after_customer_login_form', [ $this, 'render_guest_lookup' ], 5 );
		add_action( 'woocommerce_edit_account_form', [ $this, 'render_id_field' ] );
		add_action( 'woocommerce_save_account_details_errors', [ $this, 'validate_id_field' ] );
		add_action( 'woocommerce_save_account_details', [ $this, 'save_id_field' ] );
		add_filter( 'woocommerce_checkout_get_value', [ $this, 'prefill_checkout_id' ], 10, 2 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_styles' ] );
	}

	public function add_endpoint( array $vars ): array {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	public function maybe_flush_rewrites(): void {
		if ( ! get_option( self::REWRITE_OPTION ) ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_OPTION, '1' );
		}
	}

	public function tab_title(): string {
		return __( 'Hotel Bookings', 'arc-hotel-core' );
	}

	public function menu_items( array $items ): array {
		$menu = [];
		foreach ( $items as $key => $label ) {
			$menu[ $key ] = 'orders' === $key ? __( 'Food Orders', 'arc-hotel-core' ) : $label;
			if ( 'dashboard' === $key ) {
				$menu[ self::ENDPOINT ] = $this->tab_title();
			}
		}
		return $menu + [ self::ENDPOINT => $this->tab_title() ];
	}

	public function food_orders_query( array $args ): array {
		$args['arc_food_orders_only'] = true;
		return $args;
	}

	public function food_orders_cpt_args( array $query, array $args ): array {
		if ( ! empty( $args['arc_food_orders_only'] ) ) {
			$query['arc_food_orders_only'] = true;
			$query['suppress_filters'] = false;
		}
		return $query;
	}

	public function food_orders_cpt_where( string $where, \WP_Query $query ): string {
		global $wpdb;
		return $query->get( 'arc_food_orders_only' ) ? $where . self::exclude_room_sql( $wpdb->postmeta, 'post_id', $wpdb->posts . '.ID' ) : $where;
	}

	public function food_orders_hpos_clauses( array $clauses, $query, array $args ): array {
		if ( ! empty( $args['arc_food_orders_only'] ) ) {
			$clauses['where'] .= self::exclude_room_sql( $query->get_table_name( 'meta' ), 'order_id', $query->get_table_name( 'orders' ) . '.id' );
		}
		return $clauses;
	}

	private static function exclude_room_sql( string $table, string $order_key, string $order_id ): string {
		global $wpdb;
		return $wpdb->prepare(
			" AND NOT EXISTS (SELECT 1 FROM {$table} AS arc_room_meta WHERE arc_room_meta.{$order_key} = {$order_id} AND arc_room_meta.meta_key = %s AND arc_room_meta.meta_value = %s)",
			'_arc_order_type',
			'room'
		);
	}

	public function enqueue_styles(): void {
		if ( is_account_page() ) {
			wp_enqueue_style( 'arc-account', ARC_PLUGIN_URL . 'assets/css/arc-account.css', [ 'arc-hotel-core-css' ], ARC_VERSION );
		}
	}

	public function open_auth_grid(): void {
		if ( is_user_logged_in() || ! is_account_page() ) {
			return;
		}
		echo '<div class="arc-account-auth-grid"><div class="arc-account-auth-card">';
	}

	public function render_guest_lookup(): void {
		if ( is_user_logged_in() || ! is_account_page() ) {
			return;
		}
		?>
			</div>
			<section class="arc-account-auth-card arc-account-guest" aria-label="<?php esc_attr_e( 'Guest booking lookup', 'arc-hotel-core' ); ?>">
				<p><?php esc_html_e( 'Booked without an account? Use your booking number and full booking phone number to track or cancel your reservation.', 'arc-hotel-core' ); ?></p>
				<?php echo do_shortcode( '[arc_booking_tracker]' ); ?>
			</section>
		</div>
		<?php
	}

	public function render_id_field(): void {
		?>
		<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
			<label for="arc_account_id_number"><?php esc_html_e( 'NID / Passport Number (optional)', 'arc-hotel-core' ); ?></label>
			<input type="text" class="woocommerce-Input input-text" id="arc_account_id_number" name="arc_id_number" maxlength="17" autocomplete="off" aria-describedby="arc-account-id-help" value="<?php echo esc_attr( get_user_meta( get_current_user_id(), self::ID_META, true ) ); ?>">
			<span id="arc-account-id-help"><?php esc_html_e( 'Save this to pre-fill hotel checkout. Clear the field and save to remove it.', 'arc-hotel-core' ); ?></span>
		</p>
		<?php
	}

	public function validate_id_field( \WP_Error $errors ): void {
		$value = self::post_text( self::ID_FIELD );
		if ( isset( $_POST[ self::ID_FIELD ] ) && ( ! is_string( $_POST[ self::ID_FIELD ] ) || ( '' !== $value && ! preg_match( '/\A(?:[0-9]{10}|[0-9]{13}|[0-9]{17}|[A-Za-z0-9]{6,9})\z/', $value ) ) ) ) {
			$errors->add( 'arc_invalid_account_id', __( 'Enter a 10, 13, or 17-digit NID or a 6 to 9-character passport number.', 'arc-hotel-core' ) );
		}
	}

	public function save_id_field( int $user_id ): void {
		if ( $user_id !== get_current_user_id() || ! isset( $_POST[ self::ID_FIELD ] ) || ! is_string( $_POST[ self::ID_FIELD ] ) ) {
			return;
		}
		$value = self::post_text( self::ID_FIELD );
		if ( '' === $value ) {
			delete_user_meta( $user_id, self::ID_META );
		} else {
			update_user_meta( $user_id, self::ID_META, $value );
		}
	}

	public function prefill_checkout_id( $value, string $field ) {
		if ( self::ID_FIELD === $field && null === $value && is_user_logged_in() && Cart_Guard::cart_has_room() ) {
			return get_user_meta( get_current_user_id(), self::ID_META, true );
		}
		return $value;
	}

	public function render_bookings( $page = '' ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		wp_enqueue_script( 'arc-account', ARC_PLUGIN_URL . 'assets/js/arc-account.js', [], ARC_VERSION, true );
		$voucher_requested = isset( $_GET['arc_voucher'] );
		$voucher_id = $voucher_requested && is_string( $_GET['arc_voucher'] ) ? absint( wp_unslash( $_GET['arc_voucher'] ) ) : 0;
		?>
		<section class="arc-account-bookings" data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-status-nonce="<?php echo esc_attr( wp_create_nonce( 'arc_account_booking_status' ) ); ?>">
			<h2><?php echo esc_html( $voucher_requested ? __( 'Booking Voucher', 'arc-hotel-core' ) : $this->tab_title() ); ?></h2>
			<?php
			if ( $voucher_requested ) {
				$order = self::owned_room_order( $voucher_id );
				if ( $order && self::reference( $order ) ) {
					$this->render_card( $order, true );
				} else {
					echo '<p>' . esc_html__( 'This voucher is unavailable.', 'arc-hotel-core' ) . '</p>';
				}
				printf( '<p><a class="arc-account-link" href="%s">%s</a></p>', esc_url( wc_get_account_endpoint_url( self::ENDPOINT ) ), esc_html__( 'Back to Hotel Bookings', 'arc-hotel-core' ) );
			} else {
				$this->render_list( max( 1, absint( $page ) ) );
			}
			?>
		</section>
		<?php
	}

	private function render_list( int $page ): void {
		$result = Order_Query::get_orders( [
			'customer_id' => get_current_user_id(),
			'type'        => 'shop_order',
			'limit'       => self::PER_PAGE,
			'paged'       => $page,
			'paginate'    => true,
			'meta_query'  => [ [ 'key' => '_arc_order_type', 'value' => 'room' ] ],
		] );
		$orders = $result->orders ?? [];
		$max_pages = $result->max_num_pages ?? 0;
		if ( ! $orders ) {
			echo '<p>' . esc_html__( 'No hotel bookings found.', 'arc-hotel-core' ) . '</p>';
		}
		foreach ( $orders as $order ) {
			$this->render_card( $order );
		}
		if ( $page > 1 || $page < $max_pages ) {
			?>
			<nav class="arc-account-pagination" aria-label="<?php esc_attr_e( 'Hotel booking pages', 'arc-hotel-core' ); ?>">
				<?php if ( $page > 1 ) : ?>
					<a class="arc-account-button" href="<?php echo esc_url( self::page_url( $page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'arc-hotel-core' ); ?></a>
				<?php endif; ?>
				<?php if ( $page < $max_pages ) : ?>
					<a class="arc-account-button" href="<?php echo esc_url( self::page_url( $page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'arc-hotel-core' ); ?></a>
				<?php endif; ?>
			</nav>
			<?php
		}
	}

	private static function page_url( int $page ): string {
		return wc_get_endpoint_url( self::ENDPOINT, $page > 1 ? (string) $page : '', wc_get_page_permalink( 'myaccount' ) );
	}

	private function render_card( \WC_Order $order, bool $voucher = false ): void {
		$booking = (array) $order->get_meta( '_arc_booking' );
		$reference = self::reference( $order );
		$order_id = $order->get_id();
		$can_lookup = self::can_lookup( $order );
		$status = __( 'Awaiting reservation confirmation', 'arc-hotel-core' );
		if ( $order->has_status( [ 'cancelled', 'failed', 'refunded' ] ) ) {
			$status = wc_get_order_status_name( $order->get_status() );
		} elseif ( in_array( $order->get_meta( '_arc_sync_status' ), [ 'manual', 'unknown', 'failed' ], true ) ) {
			$status = __( 'Under hotel review', 'arc-hotel-core' );
		}
		if ( $reference ) {
			$status = __( 'Live status unavailable', 'arc-hotel-core' );
		}
		$details = [
			'checkInDate'  => [ __( 'Check-in', 'arc-hotel-core' ), $booking['check_in'] ?? '—' ],
			'checkOutDate' => [ __( 'Check-out', 'arc-hotel-core' ), $booking['check_out'] ?? '—' ],
			'totalAmount'  => [ __( 'Total', 'arc-hotel-core' ), self::money( $order->get_meta( '_arc_api_total_amount' ) ?: ( $booking['total_price'] ?? null ), $order ) ],
			'paidAmount'   => [ __( 'Paid', 'arc-hotel-core' ), self::money( $order->get_meta( '_arc_api_paid_amount' ), $order ) ],
			'dueAmount'    => [ __( 'Due', 'arc-hotel-core' ), self::money( $order->get_meta( '_arc_api_due_amount' ), $order ) ],
		];
		?>
		<article class="arc-account-card" data-order-id="<?php echo esc_attr( $can_lookup ? $order_id : '' ); ?>" data-status-loading="<?php esc_attr_e( 'Checking live status…', 'arc-hotel-core' ); ?>" data-status-error="<?php esc_attr_e( 'Live status unavailable', 'arc-hotel-core' ); ?>">
			<header class="arc-account-card-header">
				<div>
					<p class="arc-account-reference"><?php echo esc_html( $reference ?: sprintf( __( 'Order #%s', 'arc-hotel-core' ), $order->get_order_number() ) ); ?></p>
					<h3 data-arc-detail="roomType"><?php echo esc_html( $booking['room_type_name'] ?? __( 'Hotel room', 'arc-hotel-core' ) ); ?></h3>
				</div>
				<span class="arc-account-status" role="status" data-arc-status><?php echo esc_html( $status ); ?></span>
			</header>
			<dl class="arc-account-details">
				<?php foreach ( $details as $key => [ $label, $value ] ) : ?>
					<div><dt><?php echo esc_html( $label ); ?></dt><dd data-arc-detail="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $value ); ?></dd></div>
				<?php endforeach; ?>
			</dl>
			<?php if ( $reference && ! $voucher ) : ?>
				<div class="arc-account-actions">
					<a class="arc-account-button" href="<?php echo esc_url( add_query_arg( 'arc_voucher', $order_id, wc_get_account_endpoint_url( self::ENDPOINT ) ) ); ?>"><?php esc_html_e( 'View Voucher', 'arc-hotel-core' ); ?></a>
					<?php if ( $can_lookup ) : ?>
						<details class="arc-account-cancel" hidden>
							<summary><?php esc_html_e( 'Cancel Booking', 'arc-hotel-core' ); ?></summary>
							<form method="post" action="<?php echo esc_url( wc_get_account_endpoint_url( self::ENDPOINT ) ); ?>">
								<p><?php esc_html_e( 'Cancelling does not issue an automatic refund. Contact the hotel about refunds.', 'arc-hotel-core' ); ?></p>
								<label for="arc-cancel-<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Cancellation reason', 'arc-hotel-core' ); ?></label>
								<textarea id="arc-cancel-<?php echo esc_attr( $order_id ); ?>" name="arc_cancel_reason" maxlength="500" required></textarea>
								<input type="hidden" name="arc_cancel_order" value="<?php echo esc_attr( $order_id ); ?>">
								<?php wp_nonce_field( 'arc_cancel_account_booking_' . $order_id, 'arc_cancel_nonce', false ); ?>
								<button type="submit" class="arc-account-button"><?php esc_html_e( 'Confirm cancellation', 'arc-hotel-core' ); ?></button>
							</form>
						</details>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</article>
		<?php
	}

	public function ajax_booking_status(): void {
		check_ajax_referer( 'arc_account_booking_status', 'nonce' );
		nocache_headers();
		$order = self::owned_room_order( absint( self::post_text( 'order_id' ) ) );
		if ( ! $order || ! self::can_lookup( $order ) ) {
			wp_send_json_error( null, 404 );
		}
		$row = Track_Controller::lookup( self::reference( $order ), $order->get_billing_phone(), 0 );
		if ( ! $row || empty( $row['status'] ) ) {
			wp_send_json_error( null, 503 );
		}
		$status = sanitize_text_field( $row['status'] );
		$details = [];
		foreach ( [ 'roomType', 'checkInDate', 'checkOutDate' ] as $key ) {
			if ( ! empty( $row[ $key ] ) ) {
				$details[ $key ] = sanitize_text_field( $row[ $key ] );
				if ( in_array( $key, [ 'checkInDate', 'checkOutDate' ], true ) ) {
					$details[ $key ] = substr( $details[ $key ], 0, 10 );
				}
			}
		}
		foreach ( [ 'totalAmount', 'paidAmount', 'dueAmount' ] as $key ) {
			if ( is_numeric( $row[ $key ] ?? null ) ) {
				$details[ $key ] = self::money( $row[ $key ], $order );
			}
		}
		wp_send_json_success( [ 'status' => $status, 'canCancel' => Track_Controller::can_cancel( $row ), 'details' => $details ] );
	}

	public function handle_cancellation(): void {
		if ( ! is_account_page() || ! is_wc_endpoint_url( self::ENDPOINT ) || ! is_user_logged_in() || ! isset( $_POST['arc_cancel_order'] ) ) {
			return;
		}
		$order_id = absint( self::post_text( 'arc_cancel_order' ) );
		$order = wp_verify_nonce( self::post_text( 'arc_cancel_nonce' ), 'arc_cancel_account_booking_' . $order_id ) ? self::owned_room_order( $order_id ) : null;
		if ( ! $order || ! self::can_lookup( $order ) ) {
			wc_add_notice( __( 'This booking could not be verified. Refresh the page and try again.', 'arc-hotel-core' ), 'error' );
		} else {
			$reason = isset( $_POST['arc_cancel_reason'] ) && is_string( $_POST['arc_cancel_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['arc_cancel_reason'] ) ) : '';
			$result = Track_Controller::cancel_booking( self::reference( $order ), $order->get_billing_phone(), $reason, $order );
			if ( $result instanceof \WP_Error ) {
				wc_add_notice( esc_html( $result->get_error_message() ), 'error' );
			} else {
				wc_add_notice( __( 'Your reservation is cancelled. Payment refunds are handled separately by the hotel.', 'arc-hotel-core' ), 'success' );
			}
		}
		wp_safe_redirect( wc_get_account_endpoint_url( self::ENDPOINT ) );
		exit;
	}

	private static function owned_room_order( int $order_id ): ?\WC_Order {
		$user_id = get_current_user_id();
		$order = $user_id && $order_id ? wc_get_order( $order_id ) : false;
		return $order instanceof \WC_Order && $user_id === $order->get_customer_id() && 'room' === $order->get_meta( '_arc_order_type' ) ? $order : null;
	}

	private static function can_lookup( \WC_Order $order ): bool {
		$company = (string) Settings::get( 'company_code' );
		$booking = (array) $order->get_meta( '_arc_booking' );
		return '' !== $company && ( $booking['company_code'] ?? $company ) === $company
			&& (bool) preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_-]{5,119}\z/', self::reference( $order ) )
			&& '' !== Guest_Identity::normalize_phone( $order->get_billing_phone() );
	}

	private static function reference( \WC_Order $order ): string {
		return (string) $order->get_meta( '_arc_aspnet_reservation_no' );
	}

	private static function post_text( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function money( $amount, \WC_Order $order ): string {
		return is_numeric( $amount ) ? html_entity_decode( wp_strip_all_tags( wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' ) : '—';
	}
}
