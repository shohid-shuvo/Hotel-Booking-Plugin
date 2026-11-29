<?php
/**
 * Plugin Name: Arc Food Quick View & Cart
 * Description: Restaurant product quick view and a food-only WooCommerce cart layout. In Code Snippets, omit the opening PHP tag and run the snippet everywhere.
 * Version: 1.0.0
 * Text Domain: arc-food-popup-cart
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

final class Arc_Food_Popup_And_Cart {
	private const AJAX = 'arc_food_quick_view';

	public static function register() {
		add_action( 'wp_ajax_' . self::AJAX, array( self::class, 'ajax' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX, array( self::class, 'ajax' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ), 25 );
		add_filter( 'post_class', array( self::class, 'product_class' ), 10, 3 );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( self::class, 'loop_args' ), 10, 2 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'pre_render_block', array( self::class, 'cart_block' ), 10, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'cart_shell' ), 10, 2 );
		add_action( 'woocommerce_before_cart_table', array( self::class, 'order_heading' ) );
		add_action( 'woocommerce_after_cart_table', array( self::class, 'more_items' ) );
		add_action( 'woocommerce_before_cart_totals', array( self::class, 'summary_heading' ) );
		add_action( 'woocommerce_cart_totals_before_order_total', array( self::class, 'delivery_estimate' ) );
		add_action( 'woocommerce_proceed_to_checkout', array( self::class, 'coupon' ), 5 );
		add_filter( 'woocommerce_cart_item_quantity', array( self::class, 'cart_quantity' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_remove_link', array( self::class, 'cart_remove' ), 10, 2 );
		add_action( 'woocommerce_cart_is_empty', array( self::class, 'empty_cart_markup' ), 20 );
		add_action( 'woocommerce_before_checkout_billing_form', array( self::class, 'billing_heading' ) );
		add_action( 'woocommerce_before_order_notes', array( self::class, 'notes_heading' ) );
		add_action( 'woocommerce_checkout_before_order_review_heading', array( self::class, 'open_order_summary' ), 0 );
		add_action( 'woocommerce_checkout_after_order_review', array( self::class, 'close_order_summary' ), 100 );
	}

	private static function room_terms() {
		static $ids = null;
		if ( null === $ids ) {
			$root = get_term_by( 'slug', 'hotel-rooms', 'product_cat' );
			$ids  = $root ? array( (int) $root->term_id ) : array();
			if ( $root ) {
				$children = get_term_children( $root->term_id, 'product_cat' );
				if ( ! is_wp_error( $children ) ) {
					$ids = array_merge( $ids, array_map( 'intval', $children ) );
				}
			}
		}
		return $ids;
	}

	private static function is_room( $id ) {
		if ( ! $id ) {
			return false;
		}
		$terms = self::room_terms();
		return in_array( 'yes', get_post_meta( $id, '_is_hotel_room', false ), true ) || ( $terms && has_term( $terms, 'product_cat', $id ) );
	}

	public static function product_class( $classes, $class, $id ) {
		if ( 'product' === get_post_type( $id ) && self::is_room( $id ) ) {
			$classes[] = 'arc-food-room-item';
		}
		return $classes;
	}

	public static function loop_args( $args, $product ) {
		if ( self::is_room( $product->get_id() ) ) {
			$args['attributes']['data-arc-food-room'] = '1';
		}
		return $args;
	}

	private static function request( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
	}

	private static function link_product_id( $url ) {
		$url  = esc_url_raw( $url, array( 'http', 'https' ) );
		$link = wp_parse_url( $url );
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $link['host'] ) || 0 !== strcasecmp( $home['host'], $link['host'] ) || ( $link['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
			return 0;
		}
		return url_to_postid( $url );
	}

	private static function food_product( $id ) {
		$product = $id ? wc_get_product( $id ) : false;
		if ( ! $product || ! $product->is_type( array( 'simple', 'variable' ) ) || 'publish' !== $product->get_status() || 'hidden' === $product->get_catalog_visibility() || get_post_field( 'post_password', $id ) || self::is_room( $id ) ) {
			return false;
		}
		return $product;
	}

	private static function quantities( $product ) {
		$minimum = max( 1, (int) $product->get_min_purchase_quantity() );
		$maximum = (int) $product->get_max_purchase_quantity();
		return array( 'min' => $minimum, 'max' => $maximum, 'available' => $product->is_purchasable() && $product->is_in_stock() && ( $maximum < 0 || $maximum >= $minimum ) );
	}

	private static function selection( $product ) {
		$attributes = array();
		foreach ( $product->get_variation_attributes() as $name => $options ) {
			$key   = wc_variation_attribute_name( $name );
			$value = sanitize_text_field( self::request( $key ) );
			if ( '' === $value || ! in_array( $value, array_map( 'strval', $options ), true ) ) {
				return false;
			}
			$attributes[ $key ] = $value;
		}
		$id        = $attributes ? WC_Data_Store::load( 'product' )->find_matching_product_variation( $product, $attributes ) : 0;
		$variation = $id ? wc_get_product( $id ) : false;
		if ( ! $variation || $variation->get_parent_id() !== $product->get_id() || ! $variation->variation_is_visible() || ! $variation->variation_is_active() || self::is_room( $id ) ) {
			return false;
		}
		return array( $variation, $attributes );
	}

	private static function fail( $message, $status = 422 ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}

	public static function ajax() {
		if ( ! wp_verify_nonce( sanitize_text_field( self::request( 'nonce' ) ), self::AJAX ) ) {
			self::fail( __( 'Your session expired. Please refresh the page.', 'arc-food-popup-cart' ), 403 );
		}
		if ( ! function_exists( 'WC' ) ) {
			self::fail( __( 'The menu is temporarily unavailable.', 'arc-food-popup-cart' ), 503 );
		}
		$mode = sanitize_key( self::request( 'mode' ) );
		$id   = absint( self::request( 'product_id' ) );
		if ( 'view' === $mode && ! $id && self::request( 'url' ) ) {
			$id = self::link_product_id( self::request( 'url' ) );
		}
		$product = self::food_product( $id );
		if ( ! $product ) {
			self::fail( __( 'This item is not available for quick view.', 'arc-food-popup-cart' ), 404 );
		}
		if ( 'view' === $mode ) {
			wp_send_json_success( self::quantities( $product ) + array( 'id' => $product->get_id(), 'html' => self::popup( $product ), 'variable' => $product->is_type( 'variable' ) ) );
		}
		if ( ! in_array( $mode, array( 'variant', 'add' ), true ) ) {
			self::fail( __( 'Invalid menu request.', 'arc-food-popup-cart' ), 400 );
		}
		$purchase   = $product;
		$attributes = array();
		if ( $product->is_type( 'variable' ) ) {
			$selection = self::selection( $product );
			if ( ! $selection ) {
				self::fail( __( 'That combination is not available. Please choose different options.', 'arc-food-popup-cart' ) );
			}
			list( $purchase, $attributes ) = $selection;
		}
		$limits = self::quantities( $purchase );
		if ( 'variant' === $mode ) {
			wp_send_json_success( $limits + array( 'id' => $purchase->get_id(), 'price' => self::price( $purchase ) ) );
		}
		$variation_id = $attributes ? $purchase->get_id() : 0;
		$quantity     = filter_var( self::request( 'quantity' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( $variation_id !== absint( self::request( 'variation_id' ) ) || ! $limits['available'] || false === $quantity || $quantity < $limits['min'] || ( $limits['max'] >= 0 && $quantity > $limits['max'] ) ) {
			self::fail( __( 'Please check the selected options and quantity.', 'arc-food-popup-cart' ) );
		}
		self::add_to_cart( $id, $quantity, $variation_id, $attributes );
	}

	private static function add_to_cart( $id, $quantity, $variation_id, $attributes ) {
		if ( ! WC()->cart ) {
			wc_load_cart();
		}
		if ( ! WC()->cart || ! WC()->session ) {
			self::fail( __( 'The cart is temporarily unavailable.', 'arc-food-popup-cart' ), 503 );
		}
		$existing_errors = count( wc_get_notices( 'error' ) );
		$passed          = $variation_id
			? apply_filters( 'woocommerce_add_to_cart_validation', true, $id, $quantity, $variation_id, $attributes )
			: apply_filters( 'woocommerce_add_to_cart_validation', true, $id, $quantity );
		if ( $passed && WC()->cart->add_to_cart( $id, $quantity, $variation_id, $attributes ) ) {
			do_action( 'woocommerce_ajax_added_to_cart', $id );
			wp_send_json_success( array( 'cart_url' => esc_url_raw( wc_get_cart_url() ) ) );
		}
		$notices = wc_get_notices();
		$errors  = array_slice( $notices['error'] ?? array(), $existing_errors );
		if ( $errors ) {
			$notices['error'] = array_slice( $notices['error'], 0, $existing_errors );
			wc_set_notices( $notices );
		}
		$messages = array_map(
			static function ( $error ) {
				return trim( html_entity_decode( wp_strip_all_tags( is_array( $error ) ? $error['notice'] : $error, true ), ENT_QUOTES, 'UTF-8' ) );
			},
			$errors
		);
		self::fail( implode( ' ', array_filter( $messages ) ) ?: __( 'This item could not be added to your cart. Please try again.', 'arc-food-popup-cart' ), 409 );
	}

	private static function price( $product ) {
		return wp_kses_post( $product->get_price_html() ?: __( 'Price unavailable', 'arc-food-popup-cart' ) );
	}

	private static function icon( $name ) {
		$paths = array(
			'cart'  => '<path d="M2 3h3l3 13h11l3-9H6"/><circle cx="9" cy="21" r="1"/><circle cx="18" cy="21" r="1"/>',
			'trash' => '<path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>',
		);
		return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
	}

	private static function popup( $product ) {
		$id      = $product->get_id();
		$photo   = wp_get_attachment_image( $product->get_image_id(), 'large', false, array( 'decoding' => 'async' ) );
		$terms   = get_the_terms( $id, 'product_cat' );
		$tags    = get_the_terms( $id, 'product_tag' );
		$reviews = (int) $product->get_rating_count();
		$rating  = $reviews ? number_format_i18n( (float) $product->get_average_rating(), 1 ) : '';
		$filled  = $reviews ? max( 0, min( 5, (int) round( (float) $product->get_average_rating() ) ) ) : 0;
		$energy  = trim( (string) $product->get_meta( '_arc_food_calories' ) );
		$prep    = trim( (string) $product->get_meta( '_arc_food_prep_time' ) );
		$energy  = ctype_digit( $energy ) ? sprintf( __( '%s kcal', 'arc-food-popup-cart' ), number_format_i18n( (int) $energy ) ) : $energy;
		$prep    = ctype_digit( $prep ) ? sprintf( __( '%s min', 'arc-food-popup-cart' ), number_format_i18n( (int) $prep ) ) : $prep;
		$excerpt = trim( wp_strip_all_tags( strip_shortcodes( $product->get_short_description() ), true ) );
		$metrics = array(
			__( 'Calories', 'arc-food-popup-cart' )  => $energy ?: __( 'Not listed', 'arc-food-popup-cart' ),
			__( 'Prep Time', 'arc-food-popup-cart' ) => $prep ?: __( 'Not listed', 'arc-food-popup-cart' ),
			__( 'Rating', 'arc-food-popup-cart' )    => $rating ? sprintf( __( '%s/5', 'arc-food-popup-cart' ), $rating ) : __( 'Not rated', 'arc-food-popup-cart' ),
		);
		ob_start();
		?>
		<div class="arc-qv-layout">
			<div class="arc-qv-photo"><?php if ( $photo ) { echo wp_kses_post( $photo ); } else { esc_html_e( 'No photo available', 'arc-food-popup-cart' ); } ?></div>
			<div class="arc-qv-content">
				<button type="button" class="arc-qv-close" data-qv-close autofocus aria-label="<?php esc_attr_e( 'Close quick view', 'arc-food-popup-cart' ); ?>">&times;</button>
				<p class="arc-qv-category"><?php echo esc_html( $terms && ! is_wp_error( $terms ) ? reset( $terms )->name : __( 'Food Menu', 'arc-food-popup-cart' ) ); ?></p>
				<h2 id="arc-qv-title"><?php echo esc_html( $product->get_name() ); ?></h2>
				<p class="arc-qv-rating"><span aria-hidden="true"><?php echo esc_html( str_repeat( '★', $filled ) . str_repeat( '☆', 5 - $filled ) ); ?></span> <?php echo esc_html( $rating ? sprintf( _n( '%1$s out of 5 (%2$s rating)', '%1$s out of 5 (%2$s ratings)', $reviews, 'arc-food-popup-cart' ), $rating, number_format_i18n( $reviews ) ) : __( 'No ratings yet', 'arc-food-popup-cart' ) ); ?></p>
				<?php if ( $excerpt ) : ?><p class="arc-qv-excerpt"><?php echo esc_html( $excerpt ); ?></p><?php endif; ?>
				<div class="arc-qv-price" aria-live="polite" data-qv-price><?php echo self::price( $product ); ?></div>
				<dl class="arc-qv-metrics"><?php foreach ( $metrics as $label => $value ) : ?><div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div><?php endforeach; ?></dl>
				<form class="arc-qv-form">
					<?php if ( $product->is_type( 'variable' ) ) : ?>
						<?php self::variation_pills( $product ); ?>
					<?php endif; ?>
					<div class="arc-qv-stepper">
						<button type="button" data-qv-step="-1" aria-label="<?php esc_attr_e( 'Decrease quantity', 'arc-food-popup-cart' ); ?>">&minus;</button>
						<output data-qv-quantity aria-label="<?php esc_attr_e( 'Quantity', 'arc-food-popup-cart' ); ?>" aria-live="polite">1</output>
						<button type="button" data-qv-step="1" aria-label="<?php esc_attr_e( 'Increase quantity', 'arc-food-popup-cart' ); ?>">+</button>
						<span><?php esc_html_e( 'portion', 'arc-food-popup-cart' ); ?></span>
					</div>
					<?php if ( $tags && ! is_wp_error( $tags ) ) : ?><ul class="arc-qv-tags" aria-label="<?php esc_attr_e( 'Product tags', 'arc-food-popup-cart' ); ?>"><?php foreach ( $tags as $tag ) : ?><li><?php echo esc_html( $tag->name ); ?></li><?php endforeach; ?></ul><?php endif; ?>
					<p class="arc-qv-notice" role="status" aria-atomic="true" data-qv-notice></p>
					<button type="submit" class="arc-qv-add" disabled><span class="arc-qv-spinner" aria-hidden="true"></span><?php echo self::icon( 'cart' ); ?> <?php esc_html_e( 'Add to Cart', 'arc-food-popup-cart' ); ?></button>
				</form>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function variation_pills( $product ) {
		foreach ( $product->get_variation_attributes() as $name => $options ) {
			$key     = wc_variation_attribute_name( $name );
			$default = $product->get_variation_default_attribute( $name );
			?>
			<fieldset class="arc-qv-variants" data-qv-attribute="<?php echo esc_attr( $key ); ?>">
				<legend><?php echo esc_html( wc_attribute_label( $name, $product ) ); ?></legend>
				<div>
					<?php foreach ( $options as $value ) : $term = taxonomy_exists( $name ) ? get_term_by( 'slug', $value, $name ) : false; ?>
						<button type="button" data-qv-option="<?php echo esc_attr( $value ); ?>" aria-pressed="<?php echo (string) $default === (string) $value ? 'true' : 'false'; ?>"><?php echo esc_html( $term ? $term->name : $value ); ?></button>
					<?php endforeach; ?>
				</div>
			</fieldset>
			<?php
		}
	}

	private static function is_food_cart() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! WC()->cart ) {
			return false;
		}
		return self::has_food_items( WC()->cart->get_cart() );
	}

	private static function has_food_items( $items ) {
		foreach ( $items as $item ) {
			if ( empty( $item['product_id'] ) || self::is_room( $item['product_id'] ) || self::is_room( $item['variation_id'] ?? 0 ) ) {
				return false;
			}
		}
		return ! empty( $items );
	}

	private static function is_empty_cart() {
		return function_exists( 'is_cart' ) && is_cart() && WC()->cart && WC()->cart->is_empty();
	}

	private static function is_food_checkout() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || is_checkout_pay_page() || ! WC()->cart ) {
			return false;
		}

		$items = WC()->cart->get_cart();
		foreach ( $items as $item ) {
			if ( ! empty( $item['arc_room'] ) || ! empty( $item['_arc_booking'] ) ) {
				return false;
			}
		}
		return self::has_food_items( $items );
	}

	private static function is_food_confirmation() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return false;
		}

		$key = is_string( $_GET['key'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $key ? wc_get_order( absint( get_query_var( 'order-received' ) ) ) : false;
		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) || 'room' === $order->get_meta( '_arc_order_type' ) || $order->get_meta( '_arc_booking' ) ) {
			return false;
		}

		$items = $order->get_items();
		foreach ( $items as $item ) {
			if ( self::is_room( $item->get_product_id() ) || self::is_room( $item->get_variation_id() ) ) {
				return false;
			}
		}
		return ! empty( $items );
	}

	public static function body_class( $classes ) {
		if ( self::is_food_cart() ) {
			$classes[] = 'arc-food-cart';
		} elseif ( self::is_food_checkout() ) {
			$classes[] = 'arc-food-checkout';
		} elseif ( self::is_food_confirmation() ) {
			$classes[] = 'arc-food-order-received';
		}
		return $classes;
	}

	public static function cart_block( $content, $block ) {
		if ( null === $content && 'woocommerce/cart' === ( $block['blockName'] ?? '' ) && ( self::is_food_cart() || self::is_empty_cart() ) ) {
			return do_shortcode( '[woocommerce_cart]' );
		}
		return $content;
	}

	public static function cart_shell( $content, $tag ) {
		return 'woocommerce_cart' === $tag && self::is_food_cart() ? '<div class="arc-fc-shell">' . $content . '</div>' : $content;
	}

	public static function empty_cart_markup() {
		if ( ! self::is_empty_cart() ) {
			return;
		}

		$products = array();
		$ids = wc_get_products( array( 'status' => 'publish', 'type' => array( 'simple', 'variable' ), 'stock_status' => 'instock', 'limit' => 12, 'return' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ) );
		foreach ( $ids as $id ) {
			$product = self::food_product( $id );
			if ( $product && in_array( $product->get_catalog_visibility(), array( 'visible', 'catalog' ), true ) ) {
				$products[] = $product;
				if ( count( $products ) >= 6 ) {
					break;
				}
			}
		}
		?>
		<div class="arc-food-empty">
			<section class="arc-food-empty-hero">
				<span class="arc-food-empty-icon" aria-hidden="true"><?php echo self::icon( 'cart' ); ?></span>
				<h2><?php esc_html_e( 'Your cart is currently empty', 'arc-food-popup-cart' ); ?></h2>
				<p><?php esc_html_e( 'Find something delicious on the menu or explore rooms for your next stay.', 'arc-food-popup-cart' ); ?></p>
				<div class="arc-food-empty-actions">
					<a class="arc-food-empty-menu" href="<?php echo esc_url( home_url( '/food-menu/' ) ); ?>"><?php esc_html_e( 'Browse Food Menu', 'arc-food-popup-cart' ); ?></a>
					<a class="arc-food-empty-rooms" href="<?php echo esc_url( home_url( '/rooms/' ) ); ?>"><?php esc_html_e( 'Explore Rooms', 'arc-food-popup-cart' ); ?></a>
				</div>
			</section>
			<?php if ( $products ) : ?>
				<section class="arc-food-empty-suggestions">
					<h2><?php esc_html_e( 'New in store', 'arc-food-popup-cart' ); ?></h2>
					<ul class="arc-food-suggestions-grid">
						<?php foreach ( $products as $product ) : ?>
							<li class="arc-food-card product post-<?php echo esc_attr( $product->get_id() ); ?>">
								<a class="arc-food-suggestion-link" href="<?php echo esc_url( $product->get_permalink() ); ?>">
									<span class="arc-food-suggestion-photo"><?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'alt' => '', 'loading' => 'lazy' ) ) ); ?></span>
									<span class="arc-food-suggestion-row">
										<span class="arc-food-suggestion-name"><?php echo esc_html( $product->get_name() ); ?></span>
										<span class="arc-food-suggestion-leader" aria-hidden="true"></span>
										<span class="arc-food-suggestion-price"><?php echo self::price( $product ); ?></span>
									</span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function billing_heading() {
		if ( self::is_food_checkout() ) {
			echo '<h3 class="arc-food-billing-title">' . esc_html__( 'Delivery & Billing Details', 'arc-food-popup-cart' ) . '</h3>';
		}
	}

	public static function notes_heading() {
		if ( self::is_food_checkout() ) {
			echo '<h3 class="arc-food-notes-title">' . esc_html__( 'Order Notes', 'arc-food-popup-cart' ) . '</h3>';
		}
	}

	public static function open_order_summary() {
		if ( self::is_food_checkout() ) {
			echo '<section class="arc-food-checkout-summary" aria-labelledby="order_review_heading">';
		}
	}

	public static function close_order_summary() {
		if ( self::is_food_checkout() ) {
			echo '</section>';
		}
	}

	public static function order_heading() {
		if ( self::is_food_cart() ) {
			echo '<h2 class="arc-fc-order-title">' . esc_html__( 'Your Order', 'arc-food-popup-cart' ) . '</h2>';
		}
	}

	public static function summary_heading() {
		if ( self::is_food_cart() ) {
			echo '<h2 class="arc-fc-summary-title">' . esc_html__( 'Order Summary', 'arc-food-popup-cart' ) . '</h2>';
		}
	}

	public static function more_items() {
		if ( self::is_food_cart() ) {
			echo '<a class="arc-fc-more" href="' . esc_url( home_url( '/food-menu/' ) ) . '">' . esc_html__( '+ Add more items', 'arc-food-popup-cart' ) . '</a>';
		}
	}

	public static function delivery_estimate() {
		if ( ! self::is_food_cart() || ! WC()->cart->needs_shipping() || WC()->cart->show_shipping() || 'yes' === get_option( 'woocommerce_enable_shipping_calc' ) ) {
			return;
		}
		?>
		<tr class="arc-fc-delivery"><th scope="row"><?php esc_html_e( 'Delivery', 'arc-food-popup-cart' ); ?></th><td><?php esc_html_e( 'Calculated at checkout', 'arc-food-popup-cart' ); ?></td></tr>
		<?php
	}

	public static function coupon() {
		if ( ! self::is_food_cart() || ! wc_coupons_enabled() ) {
			return;
		}
		?>
		<details class="arc-fc-coupon">
			<summary><?php esc_html_e( 'Have a coupon?', 'arc-food-popup-cart' ); ?></summary>
			<form method="post" action="<?php echo esc_url( wc_get_cart_url() ); ?>">
				<label for="arc-fc-coupon-code"><?php esc_html_e( 'Coupon code', 'arc-food-popup-cart' ); ?></label>
				<input type="text" name="coupon_code" id="arc-fc-coupon-code" required>
				<button type="submit" class="button" name="apply_coupon" value="1"><?php esc_html_e( 'Apply coupon', 'arc-food-popup-cart' ); ?></button>
				<input type="hidden" name="woocommerce-cart-nonce" value="<?php echo esc_attr( wp_create_nonce( 'woocommerce-cart' ) ); ?>">
			</form>
		</details>
		<?php
	}

	public static function cart_quantity( $html, $key, $item ) {
		if ( ! self::is_food_cart() || false === strpos( $html, 'type="number"' ) || empty( $item['data'] ) || $item['data']->is_sold_individually() ) {
			return $html;
		}
		return '<div class="arc-fc-quantity"><button type="button" class="arc-fc-step" data-fc-step="-1" aria-label="' . esc_attr__( 'Decrease quantity', 'arc-food-popup-cart' ) . '">&minus;</button>' . $html . '<button type="button" class="arc-fc-step" data-fc-step="1" aria-label="' . esc_attr__( 'Increase quantity', 'arc-food-popup-cart' ) . '">+</button></div>';
	}

	public static function cart_remove( $html, $key ) {
		if ( ! self::is_food_cart() ) {
			return $html;
		}
		$item    = WC()->cart->get_cart_item( $key );
		$product = $item['data'] ?? null;
		if ( ! $product ) {
			return $html;
		}
		return sprintf(
			'<a href="%1$s" class="remove arc-fc-remove" role="button" aria-label="%2$s" data-product_id="%3$s" data-product_sku="%4$s">%5$s</a>',
			esc_url( wc_get_cart_remove_url( $key ) ),
			esc_attr( sprintf( __( 'Remove %s from cart', 'arc-food-popup-cart' ), wp_strip_all_tags( $product->get_name() ) ) ),
			esc_attr( $item['product_id'] ),
			esc_attr( $product->get_sku() ),
			self::icon( 'trash' )
		);
	}

	public static function assets() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if ( is_cart() ) {
			self::enqueue_style( 'arc-food-empty-cart', self::empty_cart_css() );
			if ( self::is_food_cart() ) {
				self::enqueue( 'arc-food-cart', self::cart_css(), self::cart_js(), array( 'wc-cart' ) );
			}
		} elseif ( is_checkout() || is_account_page() ) {
			if ( self::is_food_checkout() || self::is_food_confirmation() ) {
				self::enqueue_style( 'arc-food-checkout', self::checkout_css() );
			}
			return;
		}
		$config = array(
			'url'         => admin_url( 'admin-ajax.php', 'relative' ),
			'action'      => self::AJAX,
			'nonce'       => wp_create_nonce( self::AJAX ),
			'unavailable' => __( 'This option is currently unavailable.', 'arc-food-popup-cart' ),
			'choose'      => __( 'Choose one option for each attribute.', 'arc-food-popup-cart' ),
			'error'       => __( 'Something went wrong. Please try again.', 'arc-food-popup-cart' ),
			'adding'      => __( 'Adding to your cart...', 'arc-food-popup-cart' ),
			'cartPage'    => is_cart(),
		);
		self::enqueue( 'arc-food-quick-view', self::popup_css(), 'const arcFoodQuickView = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';' . self::popup_js() );
	}

	private static function enqueue_style( $handle, $css ) {
		wp_register_style( $handle, false, array(), null );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, $css );
	}

	private static function enqueue( $handle, $css, $script, $dependencies = array() ) {
		self::enqueue_style( $handle, $css );
		wp_register_script( $handle, false, $dependencies, null, true );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, $script );
	}

	private static function checkout_css() {
		return <<<'CSS'
body.arc-food-checkout:not(.arc-room-checkout) :is(.woocommerce:has(> form.checkout), .wp-block-woocommerce-checkout) { box-sizing:border-box; width:100%; max-width:1140px; margin-inline:auto; }
body.arc-food-checkout:not(.arc-room-checkout) :is(form.checkout, .wc-block-checkout.wc-block-components-sidebar-layout) { box-sizing:border-box; display:grid; grid-template-columns:minmax(0,1fr); gap:24px; align-items:start; width:100%; max-width:1140px; margin-inline:auto; padding-inline:clamp(8px,2vw,20px); color:var(--arc-text-dark,#101828); }
body.arc-food-checkout:not(.arc-room-checkout) form.checkout > * { grid-column:1/-1; min-width:0; }
body.arc-food-checkout:not(.arc-room-checkout) form.checkout #customer_details :is(.col-1,.col-2) { float:none; width:100%; min-width:0; }
body.arc-food-checkout:not(.arc-room-checkout) form.checkout #customer_details .col-2:has(.woocommerce-shipping-fields > *, .woocommerce-additional-fields__field-wrapper > *) { display:grid; gap:16px; margin-top:16px; }
body.arc-food-checkout:not(.arc-room-checkout) form.checkout :is(#order_review_heading,#order_review) { float:none; width:100%; margin-inline:0; }
body.arc-food-checkout:not(.arc-room-checkout) :is(.wc-block-checkout__main,.wc-block-checkout__sidebar) { width:100%; min-width:0; margin:0; }
body.arc-food-checkout:not(.arc-room-checkout) :is(.woocommerce-billing-fields,.woocommerce-shipping-fields:has(> *),.woocommerce-additional-fields:has(.woocommerce-additional-fields__field-wrapper > *),.arc-food-checkout-summary,.wc-block-checkout__main,.wc-block-checkout__sidebar) { box-sizing:border-box; padding:clamp(14px,2.2vw,26px); border:1px solid var(--arc-border-light,#D5DBE3); border-radius:16px; background:var(--arc-surface,#FFFFFF); color:var(--arc-text-dark,#101828); box-shadow:0 6px 24px rgb(16 24 40 / 7%); }
body.arc-food-checkout:not(.arc-room-checkout) :is(#customer_details h3,#order_review_heading,.wc-block-components-checkout-step__title,.wc-block-components-order-summary__title-text) { margin:0 0 12px; color:var(--arc-brand-slate,#2F4F49); font-size:clamp(1.125rem,2vw,1.45rem); line-height:1.3; }
body.arc-food-checkout:not(.arc-room-checkout) .woocommerce-billing-fields:has(> .arc-food-billing-title) > h3:not(.arc-food-billing-title),
body.arc-food-checkout:not(.arc-room-checkout) .arc-food-notes-title,
body.arc-food-checkout:not(.arc-room-checkout) .woocommerce-additional-fields:has(> .arc-food-notes-title):has(#order_comments) > h3:not(.arc-food-notes-title) { display:none; }
body.arc-food-checkout:not(.arc-room-checkout) .woocommerce-additional-fields:has(#order_comments) > .arc-food-notes-title { display:block; }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details :is(.form-row,.woocommerce-input-wrapper) { box-sizing:border-box; display:block; width:100%; min-width:0; }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details .form-row { float:none; margin:0 0 12px; padding:0; }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details .form-row:last-child { margin-bottom:0; }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details .form-row label { color:var(--arc-text-dark,#101828); font-weight:600; }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details .form-row .required { color:var(--arc-primary-red-hover,#A3161B); }
body.arc-food-checkout:not(.arc-room-checkout) :is(#customer_details .input-text,#customer_details .form-row select,#customer_details .select2-selection--single,.wc-block-components-text-input input,.wc-blocks-components-select__select,.wc-block-components-textarea) { box-sizing:border-box; width:100%; min-height:46px; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:8px; background:var(--arc-surface,#FFFFFF); color:var(--arc-text-dark,#101828); }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details :is(.input-text,.form-row select) { padding:10px 12px; }
body.arc-food-checkout:not(.arc-room-checkout) #customer_details .select2-selection--single :is(.select2-selection__rendered,.select2-selection__arrow) { min-height:44px; line-height:44px; color:var(--arc-text-dark,#101828); }
body.arc-food-checkout:not(.arc-room-checkout) :is(#customer_details textarea,.wc-block-components-textarea) { min-height:96px; resize:vertical; }
body.arc-food-checkout:not(.arc-room-checkout) :is(input,textarea)::placeholder { color:var(--arc-text-dark,#101828); opacity:1; }
body.arc-food-checkout:not(.arc-room-checkout) :is(input,select,textarea):disabled { background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-text-dark,#101828); opacity:1; }
body.arc-food-checkout:not(.arc-room-checkout) :is(.woocommerce-invalid .input-text,.woocommerce-invalid select,.has-error input) { border-color:var(--arc-primary-red-hover,#A3161B); }
body.arc-food-checkout:not(.arc-room-checkout) :is(#customer_details,#order_review) input:is([type=checkbox],[type=radio]) { accent-color:var(--arc-brand-slate,#2F4F49); }
body.arc-food-checkout:not(.arc-room-checkout) #order_review table.woocommerce-checkout-review-order-table { width:100%; margin:0 0 16px; border:0; box-shadow:none; }
body.arc-food-checkout:not(.arc-room-checkout) #order_review .woocommerce-checkout-review-order-table :is(th,td) { padding:10px 8px; background:var(--arc-surface,#FFFFFF); color:var(--arc-text-dark,#101828); overflow-wrap:anywhere; }
body.arc-food-checkout:not(.arc-room-checkout) #order_review .woocommerce-checkout-review-order-table :is(.product-total,tfoot td) { text-align:end; }
body.arc-food-checkout:not(.arc-room-checkout) #order_review .woocommerce-checkout-review-order-table .order-total > :is(th,td),
body.arc-food-checkout:not(.arc-room-checkout) .wc-block-components-totals-footer-item { padding:12px 8px; border:0; background:var(--arc-brand-slate,#2F4F49); color:var(--arc-surface,#FFFFFF); font-weight:750; }
body.arc-food-checkout:not(.arc-room-checkout) :is(.woocommerce-checkout-review-order-table .order-total,.wc-block-components-totals-footer-item) :is(strong,small,.amount,.wc-block-components-totals-item__description) { color:var(--arc-surface,#FFFFFF); }
body.arc-food-checkout:not(.arc-room-checkout) #payment { margin:0; border:0; background:none; }
body.arc-food-checkout:not(.arc-room-checkout) #payment :is(.wc_payment_methods,.place-order) { display:grid; gap:10px; margin:0 0 12px; padding:0; border:0; background:none; }
body.arc-food-checkout:not(.arc-room-checkout) #payment .wc_payment_methods { list-style:none; }
body.arc-food-checkout:not(.arc-room-checkout) :is(#payment .wc_payment_method,.wc-block-checkout__payment-method .wc-block-components-radio-control__option) { box-sizing:border-box; margin:0; padding:12px; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:10px; background:var(--arc-surface,#FFFFFF); color:var(--arc-text-dark,#101828); overflow-wrap:anywhere; }
body.arc-food-checkout:not(.arc-room-checkout) #payment .wc_payment_method label { color:var(--arc-text-dark,#101828); font-weight:650; }
body.arc-food-checkout:not(.arc-room-checkout) #payment .payment_box { margin:8px 0 0; padding:10px 12px; border-radius:8px; background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-text-dark,#101828); }
body.arc-food-checkout:not(.arc-room-checkout) #payment .payment_box::before { content:none; }
body.arc-food-checkout:not(.arc-room-checkout) #payment .payment_box a { color:var(--arc-brand-slate,#2F4F49); text-decoration:underline; }
body.arc-food-checkout:not(.arc-room-checkout) :is(#place_order,.wc-block-components-checkout-place-order-button) { box-sizing:border-box; display:flex; align-items:center; justify-content:center; float:none; width:100%; min-height:46px; margin:0; padding:12px; border:0; border-radius:8px; background:var(--arc-primary-red,#C81E24)!important; color:var(--arc-surface,#FFFFFF)!important; text-align:center; font-weight:750; }
body.arc-food-checkout:not(.arc-room-checkout) :is(#place_order,.wc-block-components-checkout-place-order-button):is(:hover,:active) { background:var(--arc-primary-red-hover,#A3161B)!important; }
body.arc-food-checkout:not(.arc-room-checkout) :is(#place_order,.wc-block-components-checkout-place-order-button):is(:disabled,[aria-disabled="true"]) { background:var(--arc-brand-slate-dark,#1E3531)!important; opacity:1; }
body.arc-food-checkout:not(.arc-room-checkout) :is(form.checkout,.wc-block-checkout) :is(a,button,input,select,textarea,[role=combobox]):focus-visible { outline:2px solid var(--arc-text-dark,#101828); outline-offset:4px; box-shadow:0 0 0 2px var(--arc-surface,#FFFFFF); }
@media (min-width:768px) {
  body.arc-food-checkout:not(.arc-room-checkout) :is(form.checkout:has(> #customer_details):has(> .arc-food-checkout-summary),.wc-block-checkout.wc-block-components-sidebar-layout) { grid-template-columns:minmax(0,3fr) minmax(0,2fr); }
  body.arc-food-checkout:not(.arc-room-checkout) form.checkout:has(> .arc-food-checkout-summary) > #customer_details { grid-column:1; }
  body.arc-food-checkout:not(.arc-room-checkout) form.checkout:has(> #customer_details) > .arc-food-checkout-summary { grid-column:2; }
  body.arc-food-checkout:not(.arc-room-checkout) :is(.arc-food-checkout-summary,.wc-block-checkout__sidebar) { position:sticky; top:110px; }
}
body.arc-food-order-received:not(.arc-room-checkout) .woocommerce:has(> .woocommerce-order) { box-sizing:border-box; width:100%; max-width:1140px; margin-inline:auto; padding-inline:clamp(8px,2vw,20px); }
body.arc-food-order-received:not(.arc-room-checkout) :is(.woocommerce-order,.wp-block-woocommerce-order-confirmation-summary,.wp-block-woocommerce-order-confirmation-totals-wrapper) { box-sizing:border-box; max-width:1140px; margin:0 auto 20px; padding:clamp(14px,2.4vw,28px); border:1px solid var(--arc-border-light,#D5DBE3); border-radius:16px; background:var(--arc-surface,#FFFFFF); color:var(--arc-text-dark,#101828); box-shadow:0 6px 24px rgb(16 24 40 / 7%); }
body.arc-food-order-received:not(.arc-room-checkout) :is(.woocommerce-order h2,.wp-block-woocommerce-order-confirmation-totals-wrapper h2) { color:var(--arc-brand-slate,#2F4F49); }
body.arc-food-order-received:not(.arc-room-checkout) .woocommerce-thankyou-order-received { margin:0 0 16px; padding:12px 16px; border-radius:8px; background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-brand-slate,#2F4F49); font-weight:650; }
body.arc-food-order-received:not(.arc-room-checkout) .woocommerce-order .woocommerce-order-overview { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,150px),1fr)); gap:12px; margin:0 0 24px; padding:0; list-style:none; }
body.arc-food-order-received:not(.arc-room-checkout) .woocommerce-order .woocommerce-order-overview::before,
body.arc-food-order-received:not(.arc-room-checkout) .woocommerce-order .woocommerce-order-overview::after { content:none; }
body.arc-food-order-received:not(.arc-room-checkout) .woocommerce-order .woocommerce-order-overview li { float:none; min-width:0; margin:0; padding:12px; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:8px; background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-text-dark,#101828); overflow-wrap:anywhere; }
body.arc-food-order-received:not(.arc-room-checkout) :is(.woocommerce-order,.wp-block-woocommerce-order-confirmation-totals-wrapper) a:focus-visible { outline:2px solid var(--arc-text-dark,#101828); outline-offset:3px; }
CSS;
	}

	private static function empty_cart_css() {
		return <<<'CSS'
body.woocommerce-cart .woocommerce:has(> .arc-food-empty) { box-sizing:border-box; width:100%; max-width:1140px; margin-inline:auto; }
body.woocommerce-cart .woocommerce:has(> .arc-food-empty) > :is(.wc-empty-cart-message,.return-to-shop) { display:none; }
body.woocommerce-cart .arc-food-empty { box-sizing:border-box; width:100%; max-width:1140px; margin-inline:auto; padding:8px clamp(8px,2vw,20px) 28px; color:var(--arc-text-dark,#101828); }
body.woocommerce-cart .arc-food-empty-hero { display:grid; justify-items:center; gap:12px; padding:clamp(20px,5vw,56px); border:1px solid var(--arc-border-light,#D5DBE3); border-radius:16px; background:var(--arc-surface,#FFFFFF); text-align:center; box-shadow:0 6px 24px rgb(16 24 40 / 7%); }
body.woocommerce-cart .arc-food-empty-icon { display:grid; place-items:center; width:64px; height:64px; border-radius:50%; background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-brand-slate,#2F4F49); }
body.woocommerce-cart .arc-food-empty-icon svg { width:30px; height:30px; }
body.woocommerce-cart .arc-food-empty :is(.arc-food-empty-hero,.arc-food-empty-suggestions) h2 { margin:0; color:var(--arc-brand-slate,#2F4F49); font-size:clamp(1.25rem,3vw,1.9rem); line-height:1.25; }
body.woocommerce-cart .arc-food-empty-hero p { max-width:54ch; margin:0; color:var(--arc-text-muted,#475467); }
body.woocommerce-cart .arc-food-empty-actions { display:flex; flex-wrap:wrap; justify-content:center; gap:10px; margin-top:6px; }
body.woocommerce-cart .arc-food-empty-actions a { box-sizing:border-box; display:inline-flex; align-items:center; justify-content:center; min-height:46px; max-width:100%; padding:10px 16px; border:1px solid; border-radius:8px; font-weight:700; text-align:center; text-decoration:none; }
body.woocommerce-cart .arc-food-empty-actions .arc-food-empty-menu { border-color:var(--arc-primary-red,#C81E24); background:var(--arc-primary-red,#C81E24); color:var(--arc-surface,#FFFFFF); }
body.woocommerce-cart .arc-food-empty-actions .arc-food-empty-menu:is(:hover,:active) { border-color:var(--arc-primary-red-hover,#A3161B); background:var(--arc-primary-red-hover,#A3161B); color:var(--arc-surface,#FFFFFF); }
body.woocommerce-cart .arc-food-empty-actions .arc-food-empty-rooms { border-color:var(--arc-brand-slate,#2F4F49); background:var(--arc-surface,#FFFFFF); color:var(--arc-brand-slate,#2F4F49); }
body.woocommerce-cart .arc-food-empty-actions .arc-food-empty-rooms:is(:hover,:active) { border-color:var(--arc-brand-slate-dark,#1E3531); background:var(--arc-brand-slate-dark,#1E3531); color:var(--arc-surface,#FFFFFF); }
body.woocommerce-cart .arc-food-empty-suggestions { margin-top:28px; }
body.woocommerce-cart .arc-food-suggestions-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:24px; margin:16px 0 0; padding:0; list-style:none; }
body.woocommerce-cart .arc-food-suggestions-grid > .arc-food-card { float:none; width:auto; min-width:0; margin:0; background:var(--arc-surface,#FFFFFF); }
body.woocommerce-cart .arc-food-suggestion-link { display:block; height:100%; border-bottom:1px solid var(--arc-border-light,#D5DBE3); color:var(--arc-text-dark,#101828); text-decoration:none; }
body.woocommerce-cart .arc-food-suggestion-photo { display:block; aspect-ratio:16/10; overflow:hidden; border-radius:0; background:var(--arc-sage-tint,#F2F6F5); }
body.woocommerce-cart .arc-food-suggestion-photo img { display:block; width:100%; height:100%; margin:0; border-radius:0; object-fit:cover; }
body.woocommerce-cart .arc-food-suggestion-row { display:grid; grid-template-columns:minmax(0,max-content) minmax(8px,1fr) minmax(0,max-content); gap:8px; align-items:baseline; padding:12px 2px; overflow-wrap:anywhere; }
body.woocommerce-cart .arc-food-suggestion-name { color:var(--arc-text-dark,#101828); font-weight:750; }
body.woocommerce-cart .arc-food-suggestion-link:hover .arc-food-suggestion-name { color:var(--arc-brand-slate-dark,#1E3531); text-decoration:underline; }
body.woocommerce-cart .arc-food-suggestion-leader { border-bottom:1px dotted #C2A668; }
body.woocommerce-cart .arc-food-suggestion-price { color:var(--arc-brand-slate,#2F4F49); font-weight:700; text-align:end; }
body.woocommerce-cart .arc-food-suggestion-price :is(.amount,ins) { background:none; color:inherit; }
body.woocommerce-cart .arc-food-suggestion-price del { color:var(--arc-text-muted,#475467); opacity:1; }
body.woocommerce-cart .arc-food-empty a:focus-visible { outline:2px solid var(--arc-text-dark,#101828); outline-offset:4px; box-shadow:0 0 0 2px var(--arc-surface,#FFFFFF); }
@media (min-width:768px) {
  body.woocommerce-cart .arc-food-suggestions-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media (min-width:1024px) {
  body.woocommerce-cart .arc-food-suggestions-grid { grid-template-columns:repeat(3,minmax(0,1fr)); }
}
CSS;
	}

	private static function cart_css() {
		return <<<'CSS'
body.arc-food-cart .arc-fc-shell { color: var(--arc-text-dark,#101828); }
body.arc-food-cart .arc-fc-shell > .woocommerce { display:grid; width:min(100%,1140px); margin-inline:auto; gap:16px; padding:8px 4px 28px; box-sizing:border-box; }
body.arc-food-cart .arc-fc-shell > .woocommerce > * { grid-column:1/-1; min-width:0; }
body.arc-food-cart .arc-fc-shell > .woocommerce::before, body.arc-food-cart .arc-fc-shell > .woocommerce::after { display:none; }
body.arc-food-cart .arc-fc-shell :is(.woocommerce-cart-form,.cart_totals) { box-sizing:border-box; padding:16px; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:14px; background:#fff; box-shadow:0 6px 24px rgb(16 24 40 / 7%); }
body.arc-food-cart .arc-fc-shell .cart-collaterals .cart_totals { float:none; width:100%; }
body.arc-food-cart .arc-fc-shell .cart-collaterals .cart_totals > h2:not(.arc-fc-summary-title) { display:none; }
body.arc-food-cart .arc-fc-shell :is(.arc-fc-order-title,.arc-fc-summary-title) { margin:0 0 14px; color:var(--arc-brand-slate,#2F4F49); font-size:1.35rem; line-height:1.25; }
body.arc-food-cart .arc-fc-shell :is(form.woocommerce-cart-form,.cart_totals) table.shop_table { width:100%; margin:0; border:0; box-shadow:none; }
body.arc-food-cart .arc-fc-shell .woocommerce-cart-form :is(table,tbody) { display:block; }
body.arc-food-cart .arc-fc-shell .woocommerce-cart-form thead { position:absolute; width:1px; height:1px; margin:-1px; overflow:hidden; clip-path:inset(50%); white-space:nowrap; }
body.arc-food-cart .arc-fc-shell .woocommerce-cart-form .cart_item { display:grid; grid-template-columns:72px minmax(0,1fr) auto; grid-template-areas:'photo name remove' 'photo price price' 'qty qty subtotal'; gap:4px 10px; align-items:center; padding:14px 0; margin:0; border-bottom:1px solid var(--arc-border-light,#D5DBE3); background:#fff; }
body.arc-food-cart .arc-fc-shell .woocommerce-cart-form .cart_item > td { display:block!important; min-width:0; padding:0; margin:0; border:0; text-align:start!important; overflow-wrap:anywhere; background:none; }
body.arc-food-cart .arc-fc-shell :is(.woocommerce-cart-form,.cart_totals) .shop_table td::before { content:none!important; }
body.arc-food-cart .arc-fc-shell .cart_item .product-thumbnail { grid-area:photo; }
body.arc-food-cart .arc-fc-shell .cart_item .product-thumbnail img { display:block; width:72px; height:72px; border-radius:10px; object-fit:cover; }
body.arc-food-cart .arc-fc-shell .cart_item .product-name { grid-area:name; align-self:end; color:var(--arc-text-dark,#101828); font-weight:700; }
body.arc-food-cart .arc-fc-shell .cart_item .product-name a { color:var(--arc-brand-slate,#2F4F49); }
body.arc-food-cart .arc-fc-shell .cart_item dl.variation { margin:4px 0 0; color:var(--arc-text-muted,#475467); font-size:.875rem; font-weight:400; }
body.arc-food-cart .arc-fc-shell .cart_item .product-price { grid-area:price; align-self:start; color:var(--arc-text-muted,#475467); }
body.arc-food-cart .arc-fc-shell .cart_item .product-quantity { grid-area:qty; }
body.arc-food-cart .arc-fc-shell .cart_item > td.product-subtotal { grid-area:subtotal; text-align:end!important; font-weight:700; }
body.arc-food-cart .arc-fc-shell .cart_item .product-remove { grid-area:remove; justify-self:end; align-self:start; }
body.arc-food-cart .arc-fc-shell a.arc-fc-remove { display:grid; place-items:center; width:44px; height:44px; color:var(--arc-primary-red-hover,#A3161B)!important; background:var(--arc-surface-tint,#FDF2F2); border-radius:8px; }
body.arc-food-cart .arc-fc-shell a.arc-fc-remove:hover { color:#fff!important; background:var(--arc-primary-red-hover,#A3161B); }
body.arc-food-cart .arc-fc-shell .arc-fc-quantity { display:inline-flex; max-width:100%; align-items:center; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:999px; }
body.arc-food-cart .arc-fc-shell .arc-fc-quantity .quantity { margin:0; }
body.arc-food-cart .arc-fc-shell .arc-fc-quantity input.qty { width:44px; min-height:44px; border:0; margin:0; padding:0; text-align:center; color:var(--arc-text-dark,#101828); background:#fff; font:inherit; appearance:textfield; }
body.arc-food-cart .arc-fc-shell .arc-fc-quantity input.qty::-webkit-inner-spin-button { appearance:none; }
body.arc-food-cart .arc-fc-shell .arc-fc-step { display:none; }
body.arc-food-cart.arc-fc-ready .arc-fc-shell .arc-fc-step { display:inline-grid; place-items:center; flex:0 0 44px; min-width:44px; min-height:44px; border:0; border-radius:50%; padding:0; margin:0; background:#fff; color:var(--arc-primary-red-hover,#A3161B); font:700 1.2rem/1 system-ui,sans-serif; cursor:pointer; }
body.arc-food-cart.arc-fc-ready .arc-fc-shell .arc-fc-step:disabled { color:var(--arc-text-dark,#101828); background:var(--arc-sage-tint,#F2F6F5); cursor:default; opacity:1; }
body.arc-food-cart.arc-fc-ready .arc-fc-shell .arc-fc-step:not(:disabled):hover { background:var(--arc-surface-tint,#FDF2F2); }
body.arc-food-cart .arc-fc-shell .woocommerce-cart-form tr:has(>td.actions) { display:block; }
body.arc-food-cart .arc-fc-shell .woocommerce-cart-form td.actions { display:block; border:0; padding:.75rem 0 0; text-align:start; }
body.arc-food-cart.arc-fc-ready .arc-fc-shell .woocommerce-cart-form [name="update_cart"] { display:none; }
body.arc-food-cart .arc-fc-shell:has(.arc-fc-coupon) .woocommerce-cart-form .coupon { display:none; }
body.arc-food-cart .arc-fc-shell .arc-fc-more { display:inline-flex; align-items:center; min-height:44px; color:var(--arc-primary-red-hover,#A3161B); text-decoration:underline; font-weight:700; }
body.arc-food-cart .arc-fc-shell .cart_totals .shop_table tr { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.25fr); align-items:start; gap:8px; border:0; border-bottom:1px solid var(--arc-border-light,#D5DBE3); background:#fff; }
body.arc-food-cart .arc-fc-shell .cart_totals .shop_table :is(th,td) { display:block; width:auto; min-width:0; padding:10px 0; border:0; text-align:start!important; color:var(--arc-text-dark,#101828); overflow-wrap:anywhere; background:none; }
body.arc-food-cart .arc-fc-shell .cart_totals .shop_table td { text-align:end!important; }
body.arc-food-cart .arc-fc-shell .cart_totals .order-total { border-bottom:0; font-size:1.2rem; font-weight:800; }
body.arc-food-cart .arc-fc-shell .cart_totals .shipping select { max-width:100%; }
body.arc-food-cart .arc-fc-shell .wc-proceed-to-checkout { display:grid; gap:12px; padding:12px 0 0; }
body.arc-food-cart .arc-fc-shell .arc-fc-coupon { margin:0; padding:0 10px; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:8px; color:var(--arc-text-dark,#101828); }
body.arc-food-cart .arc-fc-shell .arc-fc-coupon summary { align-content:center; min-height:44px; font-weight:600; cursor:pointer; }
body.arc-food-cart .arc-fc-shell .arc-fc-coupon form { display:grid; gap:6px; padding-bottom:10px; }
body.arc-food-cart .arc-fc-shell .arc-fc-coupon input { box-sizing:border-box; width:100%; min-width:0; min-height:44px; color:var(--arc-text-dark,#101828); background:#fff; }
body.arc-food-cart .arc-fc-shell .arc-fc-coupon .button { min-height:44px; margin:0; color:#fff; background:var(--arc-brand-slate,#2F4F49); }
body.arc-food-cart .arc-fc-shell .arc-fc-coupon .button:hover { color:#fff; background:var(--arc-brand-slate-dark,#1E3531); }
body.arc-food-cart .arc-fc-shell .wc-proceed-to-checkout .checkout-button { box-sizing:border-box; display:flex; justify-content:center; align-items:center; width:100%; min-height:52px; margin:0; border:0; border-radius:10px; padding:8px 16px; text-align:center; color:#fff; background:var(--arc-primary-red,#C81E24); }
body.arc-food-cart .arc-fc-shell .wc-proceed-to-checkout .checkout-button:is(:hover,:focus-visible) { color:#fff; background:var(--arc-primary-red-hover,#A3161B); }
body.arc-food-cart .arc-fc-shell :is(a,button,input,select,summary):focus-visible { outline:2px solid var(--arc-text-dark,#101828); outline-offset:2px; box-shadow:0 0 0 2px #fff; }
@media (min-width:768px) {
  body.arc-food-cart .arc-fc-shell > .woocommerce { grid-template-columns:minmax(0,1.85fr) minmax(0,1fr); align-items:start; gap:20px; }
  body.arc-food-cart .arc-fc-shell > .woocommerce > .woocommerce-cart-form { grid-column:1; }
  body.arc-food-cart .arc-fc-shell > .woocommerce > .cart-collaterals { grid-column:2; position:sticky; top:24px; }
  body.arc-food-cart .arc-fc-shell :is(.woocommerce-cart-form,.cart_totals) { padding:20px; }
}
@media (min-width:1024px) {
  body.arc-food-cart .arc-fc-shell .woocommerce-cart-form .cart_item { grid-template-columns:72px minmax(0,1fr) auto minmax(0,.55fr) 44px; grid-template-areas:'photo name qty subtotal remove' 'photo price qty subtotal remove'; column-gap:14px; }
  body.arc-food-cart .arc-fc-shell .cart_item .product-remove { align-self:center; }
}
CSS;
	}

	private static function popup_css() {
		return <<<'CSS'
body:has(.arc-food-quick[open]) { overflow:hidden; }
.arc-food-quick { box-sizing:border-box; width:min(860px,100% - 24px); max-width:none; max-height:calc(100vh - 24px); max-height:calc(100dvh - 24px); margin:auto; padding:0; border:0; border-radius:20px; overflow:hidden; background:#fff; color:var(--arc-text-dark,#101828); box-shadow:0 20px 70px rgb(0 0 0 / 25%); }
.arc-food-quick::backdrop { background:rgba(0,0,0,.65); }
.arc-food-quick :is(.arc-qv-layout,.arc-qv-content) { max-height:calc(100vh - 24px); max-height:calc(100dvh - 24px); }
.arc-food-quick .arc-qv-layout { display:grid; grid-template-columns:minmax(0,1fr); overflow:auto; overscroll-behavior:contain; }
.arc-food-quick .arc-qv-photo { position:relative; display:grid; place-items:center; height:220px; text-align:center; background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-brand-slate,#2F4F49); font-weight:600; }
.arc-food-quick .arc-qv-photo img { position:absolute; inset:0; display:block; width:100%; height:100%; object-fit:cover; }
.arc-food-quick .arc-qv-content { position:relative; box-sizing:border-box; min-width:0; max-height:none; padding:20px; overflow-wrap:anywhere; }
.arc-food-quick .arc-qv-close { position:absolute; top:10px; right:10px; display:grid; place-items:center; width:44px; height:44px; margin:0; padding:0; border:0; border-radius:50%; background:#F2F4F7; color:var(--arc-text-dark,#101828); font:600 1.55rem/1 system-ui,sans-serif; cursor:pointer; }
.arc-food-quick .arc-qv-close:hover { color:#fff; background:var(--arc-brand-slate-dark,#1E3531); }
.arc-food-quick .arc-qv-category { margin:5px 42px 4px 0; color:#896200; font-size:12px; font-weight:700; letter-spacing:1px; text-transform:uppercase; }
.arc-food-quick #arc-qv-title { margin:0 38px 8px 0; color:var(--arc-text-dark,#101828); font:700 22px/1.18 Georgia,serif; }
.arc-food-quick :is(.arc-qv-rating,.arc-qv-excerpt) { margin:0 0 12px; color:var(--arc-text-muted,#475467); font-size:14.5px; line-height:1.6; }
.arc-food-quick .arc-qv-rating span[aria-hidden] { color:#F59E0B; letter-spacing:.05em; margin-inline-end:4px; }
.arc-food-quick .arc-qv-price { margin:0 0 14px; color:var(--arc-primary-red,#C81E24); font-size:30px; font-weight:800; line-height:1.2; }
.arc-food-quick .arc-qv-price :is(bdi,.amount) { color:inherit; }
.arc-food-quick .arc-qv-price del { color:var(--arc-text-muted,#475467); opacity:1; font-size:18px; margin-inline-end:.35em; }
.arc-food-quick .arc-qv-price ins { color:inherit; background:none; text-decoration:none; }
.arc-food-quick .arc-qv-price .screen-reader-text { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); white-space:nowrap; }
.arc-food-quick .arc-qv-metrics { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:6px; margin:0 0 14px; }
.arc-food-quick .arc-qv-metrics div { padding:8px 4px; text-align:center; border-radius:8px; background:#F8F9FA; color:var(--arc-text-dark,#101828); }
.arc-food-quick .arc-qv-metrics dt { font-size:.75rem; }
.arc-food-quick .arc-qv-metrics dd { margin:0; font-size:.85rem; font-weight:700; }
.arc-food-quick .arc-qv-form { margin:0; }
.arc-food-quick .arc-qv-variants { min-width:0; margin:0 0 12px; padding:0; border:0; }
.arc-food-quick .arc-qv-variants legend { margin:0 0 6px; padding:0; color:var(--arc-text-dark,#101828); font-weight:700; }
.arc-food-quick .arc-qv-variants > div { display:flex; flex-wrap:wrap; gap:6px; }
.arc-food-quick :is([data-qv-option],[data-qv-step]) { min-width:44px; min-height:44px; margin:0; padding:6px 10px; border:1px solid var(--arc-border-light,#D5DBE3); border-radius:999px; color:var(--arc-text-dark,#101828); background:#fff; font:inherit; font-weight:650; cursor:pointer; }
.arc-food-quick [data-qv-option]:hover { color:var(--arc-brand-slate,#2F4F49); border-color:var(--arc-brand-slate,#2F4F49); }
.arc-food-quick [data-qv-option][aria-pressed="true"] { color:#fff; background:var(--arc-brand-slate,#2F4F49); border-color:var(--arc-brand-slate,#2F4F49); }
.arc-food-quick .arc-qv-stepper { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:10px 0 12px; color:var(--arc-text-muted,#475467); }
.arc-food-quick .arc-qv-stepper output { min-width:2ch; text-align:center; color:var(--arc-text-dark,#101828); font-weight:800; }
.arc-food-quick [data-qv-step] { padding:0; border:1.5px solid var(--arc-primary-red,#C81E24); color:var(--arc-primary-red-hover,#A3161B); font-size:1.25rem; }
.arc-food-quick [data-qv-step]:not(:disabled):hover { background:var(--arc-surface-tint,#FDF2F2); }
.arc-food-quick .arc-qv-tags { display:flex; flex-wrap:wrap; gap:5px; list-style:none; margin:0 0 12px; padding:0; }
.arc-food-quick .arc-qv-tags li { padding:4px 8px; border-radius:8px; background:#FFF8EB; color:var(--arc-text-dark,#101828); font-size:.8rem; }
.arc-food-quick .arc-qv-notice:empty { margin:0; padding:0; }
.arc-food-quick .arc-qv-notice:not(:empty) { margin:0 0 10px; padding:7px 10px; border-radius:8px; background:var(--arc-surface-tint,#FDF2F2); color:var(--arc-primary-red-hover,#A3161B); font-size:.875rem; }
.arc-food-quick .arc-qv-add { display:flex; align-items:center; justify-content:center; gap:8px; width:100%; min-height:50px; margin:0; padding:8px 10px; border:0; border-radius:10px; color:#fff; background:var(--arc-primary-red,#C81E24); font:inherit; font-weight:750; cursor:pointer; }
.arc-food-quick .arc-qv-add:not(:disabled):hover { color:#fff; background:var(--arc-primary-red-hover,#A3161B); }
.arc-food-quick :is(.arc-qv-add,[data-qv-option],[data-qv-step]):disabled { background:var(--arc-sage-tint,#F2F6F5); color:var(--arc-text-dark,#101828); border-color:var(--arc-border-light,#D5DBE3); cursor:default; opacity:1; }
.arc-food-quick .arc-qv-form[aria-busy="true"] .arc-qv-add { background:var(--arc-primary-red-hover,#A3161B); color:#fff; cursor:progress; }
.arc-food-quick button:focus-visible { outline:2px solid var(--arc-text-dark,#101828); outline-offset:2px; box-shadow:0 0 0 2px #fff; }
.arc-food-quick .arc-qv-spinner { display:none; width:16px; height:16px; border:2px solid currentColor; border-inline-end-color:transparent; border-radius:50%; }
.arc-food-quick .arc-qv-form[aria-busy="true"] .arc-qv-spinner { display:block; }
.arc-food-quick .arc-qv-form[aria-busy="true"] .arc-qv-add svg { display:none; }
@media (prefers-reduced-motion:no-preference) { .arc-food-quick .arc-qv-spinner { animation:arc-qv-spin .75s linear infinite; } }
@keyframes arc-qv-spin { to { transform:rotate(360deg); } }
@media (min-width:768px) {
  .arc-food-quick .arc-qv-layout { grid-template-columns:repeat(2,minmax(0,1fr)); overflow:hidden; }
  .arc-food-quick .arc-qv-photo { height:auto; min-height:100%; }
  .arc-food-quick .arc-qv-content { padding:32px; max-height:calc(100vh - 24px); max-height:calc(100dvh - 24px); overflow-y:auto; overscroll-behavior:contain; }
  .arc-food-quick .arc-qv-close { inset:14px 14px auto auto; }
  .arc-food-quick #arc-qv-title { font-size:28px; }
}
CSS;
	}

	private static function popup_js() {
		return <<<'JS'
(() => {
  if (typeof window.HTMLDialogElement?.prototype.showModal !== 'function') return;
  const config = arcFoodQuickView;
  const fallback = new WeakSet();
  let pendingView;
  let dialog;

  async function request(mode, fields, signal) {
    const body = new URLSearchParams({ action: config.action, nonce: config.nonce, mode, ...fields });
    const response = await fetch(config.url, { method:'POST', body, signal, credentials:'same-origin' });
    return response.json();
  }

  function open(data, trigger) {
    if (dialog?.open) return;
    const modal = document.createElement('dialog');
    dialog = modal;
    modal.className = 'arc-food-quick';
    modal.setAttribute('aria-labelledby','arc-qv-title');
    modal.innerHTML = data.html;
    const form = modal.querySelector('.arc-qv-form');
    const close = modal.querySelector('[data-qv-close]');
    const price = modal.querySelector('[data-qv-price]');
    const notice = modal.querySelector('[data-qv-notice]');
    const display = modal.querySelector('[data-qv-quantity]');
    const submit = form.querySelector('[type=submit]');
    const steps = Array.from(form.querySelectorAll('[data-qv-step]'));
    const groups = Array.from(form.querySelectorAll('[data-qv-attribute]'));
    const initialPrice = price.innerHTML;
    let limits = data;
    let quantity = data.min;
    let variation = 0;
    let currentVariant;
    let adding = false;

    const choices = () => {
      const values = {};
      for (const group of groups) {
        const chosen = group.querySelector('[aria-pressed=true]');
        if (!chosen) return null;
        values[group.dataset.qvAttribute] = chosen.dataset.qvOption;
      }
      return values;
    };

    function refresh() {
      const enabled = limits.available && (!data.variable || variation > 0) && !adding;
      const ceiling = limits.max < 0 ? Number.MAX_SAFE_INTEGER : limits.max;
      quantity = Math.max(limits.min, Math.min(ceiling, quantity));
      display.value = String(quantity);
      submit.disabled = !enabled;
      for (const step of steps) step.disabled = !enabled || (step.dataset.qvStep === '1' ? quantity >= ceiling : quantity <= limits.min);
    }

    async function updateVariant() {
      currentVariant?.abort();
      currentVariant = null;
      variation = 0;
      limits = data;
      price.innerHTML = initialPrice;
      notice.textContent = '';
      refresh();
      const values = choices();
      if (!values || !groups.length) return;
      const controller = new AbortController();
      currentVariant = controller;
      try {
        const result = await request('variant', {product_id:data.id, ...values}, controller.signal);
        if (currentVariant !== controller || !modal.open) return;
        if (!result.success) {
          notice.textContent = result.data?.message || config.unavailable;
          return;
        }
        limits = result.data;
        variation = Number(limits.id);
        price.innerHTML = limits.price;
        if (!limits.available) notice.textContent = config.unavailable;
        refresh();
      } catch (error) {
        if (!controller.signal.aborted && modal.open) notice.textContent = config.error;
      }
    }

    close.addEventListener('click', () => modal.close());
    modal.addEventListener('click', (event) => { if (event.target === modal) modal.close(); });
    modal.addEventListener('close', () => {
      currentVariant?.abort();
      modal.remove();
      if (dialog === modal) dialog = null;
      if (trigger.isConnected) trigger.focus({ preventScroll:true });
    }, {once:true});
    form.addEventListener('click', (event) => {
      const option = event.target.closest('[data-qv-option]');
      if (option && !adding) {
        const group = option.closest('[data-qv-attribute]');
        group.querySelectorAll('[data-qv-option]').forEach((button) => button.setAttribute('aria-pressed', String(option === button)));
        updateVariant();
      }
      const step = event.target.closest('[data-qv-step]');
      if (step && !step.disabled) { quantity += Number(step.dataset.qvStep); refresh(); }
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (adding || submit.disabled) return;
      const attributes = choices();
      if (!attributes) { notice.textContent = config.choose; return; }
      adding = true;
      form.setAttribute('aria-busy','true');
      notice.textContent = config.adding;
      refresh();
      try {
        const result = await request('add', {product_id:data.id, variation_id:variation, quantity, ...attributes});
        if (result.success && result.data?.cart_url) {
          window.location.assign(result.data.cart_url);
          return;
        }
        notice.textContent = result.data?.message || config.error;
      } catch (error) {
        notice.textContent = config.error;
      } finally {
        adding = false;
        form.removeAttribute('aria-busy');
        refresh();
      }
    });
    document.body.append(modal);
    modal.showModal();
    refresh();
    if (data.variable) updateVariant();
    else if (!data.available) notice.textContent = config.unavailable;
  }

  document.addEventListener('click', async (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const trigger = event.target.closest?.('a,button');
    if (!trigger || fallback.has(trigger) || !trigger.matches('.elementor-loop-container a, .e-loop-item a, .arc-food-card a, .add_to_cart_button')) return;
    if (config.cartPage && !trigger.closest('.arc-food-empty-suggestions')) return;
    if (trigger.closest('.arc-food-room-item, [data-arc-food-room], .arc-food-quick, .e-filter-item') || trigger.matches('.elementor-pagination a, .added_to_cart, .remove, [disabled], [aria-disabled="true"], [download]')) return;
    if (trigger.target && trigger.target !== '_self') return;
    const url = trigger.href ? new URL(trigger.href, window.location.href) : null;
    if (url && (url.origin !== window.location.origin || url.hash)) return;
    const native = trigger.matches('.add_to_cart_button');
    const card = trigger.closest('.e-loop-item, .product');
    const cardId = Array.from(card?.classList || []).find((name) => /^post-\d+$/.test(name))?.slice(5);
    const id = (native && (trigger.dataset.product_id || url?.searchParams.get('add-to-cart'))) || cardId;
    if (!id && !url) return;
    const fields = {};
    if (id) fields.product_id = id;
    if (url) fields.url = url.href;
    event.preventDefault();
    event.stopImmediatePropagation();
    pendingView?.abort();
    const controller = new AbortController();
    pendingView = controller;
    trigger.setAttribute('aria-busy','true');
    try {
      const result = await request('view', fields, controller.signal);
      if (controller.signal.aborted) return;
      if (result.success) { open(result.data, trigger); return; }
    } catch (error) {
      if (controller.signal.aborted) return;
    } finally {
      trigger.removeAttribute('aria-busy');
      if (pendingView === controller) pendingView = null;
    }
    if (!controller.signal.aborted && trigger.isConnected) {
      fallback.add(trigger);
      try { trigger.click(); } finally { fallback.delete(trigger); }
    }
  }, true);
})();
JS;
	}

	private static function cart_js() {
		return <<<'JS'
((window, document, $) => {
  if (!$ || !window.wc_cart_params) return;
  $(() => {
    const body = document.querySelector('body.arc-food-cart');
    const shell = body?.querySelector('.arc-fc-shell');
    if (!shell) return;
    let timer;
    let focusName;
    let focusStep;

    const limits = (input) => [Math.max(1, Number(input.min) || 1), input.max === '' ? Infinity : Number(input.max)];
    function refresh(input) {
      const stepper = input.closest('.arc-fc-quantity');
      if (!stepper) return;
      const [minimum, maximum] = limits(input);
      const quantity = Number(input.value);
      stepper.querySelector('[data-fc-step="-1"]').disabled = quantity <= minimum;
      stepper.querySelector('[data-fc-step="1"]').disabled = quantity >= maximum;
    }

    function initialize() {
      if (!shell.querySelector('.arc-fc-order-title')) {
        body.classList.remove('arc-food-cart','arc-fc-ready');
        return;
      }
      if (!shell.querySelector('[name="update_cart"]')) return;
      body.classList.add('arc-fc-ready');
      shell.querySelectorAll('.arc-fc-quantity input.qty').forEach(refresh);
      if (focusName && document.activeElement === body) {
        const input = shell.querySelector('.woocommerce-cart-form')?.elements.namedItem(focusName);
        const button = focusStep && input?.closest('.arc-fc-quantity')?.querySelector(`[data-fc-step="${focusStep}"]`);
        if (input) (button && !button.disabled ? button : input).focus({preventScroll:true});
      }
      focusName = null;
      focusStep = null;
    }

    function schedule(input) {
      if (!body.classList.contains('arc-food-cart')) return;
      refresh(input);
      window.clearTimeout(timer);
      if (!input.value || !input.validity.valid) return;
      timer = window.setTimeout(() => {
        const form = input.form;
        const update = form?.querySelector('[name="update_cart"]');
        if (!input.isConnected || !update || update.disabled || form.classList.contains('processing')) return;
        const active = document.activeElement;
        if (input === active || input.closest('.arc-fc-quantity')?.contains(active)) {
          focusName = input.name;
          focusStep = active.dataset.fcStep;
        }
        update.click();
      }, 250);
    }

    shell.addEventListener('click', (event) => {
      if (!body.classList.contains('arc-fc-ready')) return;
      const button = event.target.closest('[data-fc-step]');
      const input = button?.closest('.arc-fc-quantity')?.querySelector('input.qty');
      if (!input || button.disabled) return;
      const [minimum, maximum] = limits(input);
      const delta = (Number(input.step) || 1) * Number(button.dataset.fcStep);
      const quantity = Number(input.value) || minimum;
      input.value = String(Math.max(minimum, Math.min(maximum, Number((quantity + delta).toFixed(6)))));
      input.dispatchEvent(new Event('change', {bubbles:true}));
    });
    for (const type of ['change','input']) {
      shell.addEventListener(type, (event) => { if (event.target.matches('.woocommerce-cart-form .cart_item input.qty')) schedule(event.target); });
    }
    $(body).on('updated_wc_div.arcFoodCart', initialize);
    $(body).on('wc_cart_emptied.arcFoodCart', () => {
      initialize();
      if (!shell.querySelector('.woocommerce')) window.location.reload();
    });
    initialize();
  });
})(window, document, window.jQuery);
JS;
	}
}

Arc_Food_Popup_And_Cart::register();
