<?php
/**
 * Plugin Name: Arc Food Menu
 * Description: A standalone WooCommerce food menu. In Code Snippets, omit the opening PHP tag and run the snippet everywhere.
 * Version: 1.0.0
 * Text Domain: arc-food-menu
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

final class Arc_Restaurant_Food_Menu {
	private const ACTION = 'arc_restaurant_food_menu';
	private const PER_PAGE = 9;

	public static function register() {
		add_shortcode( 'arc_food_menu', array( self::class, 'shortcode' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'ajax' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( self::class, 'ajax' ) );
		add_filter( 'woocommerce_add_cart_item_data', array( self::class, 'guard_cart' ), 99, 3 );
	}

	private static function room_terms() {
		static $ids = null;
		if ( null === $ids ) {
			$term = get_term_by( 'slug', 'hotel-rooms', 'product_cat' );
			$ids  = $term ? array( (int) $term->term_id ) : array();
			if ( $term ) {
				$children = get_term_children( $term->term_id, 'product_cat' );
				if ( ! is_wp_error( $children ) ) {
					$ids = array_merge( $ids, array_map( 'intval', $children ) );
				}
			}
		}
		return $ids;
	}

	private static function is_room( $product_id ) {
		$room_terms = self::room_terms();
		return $product_id && (
			in_array( 'yes', get_post_meta( $product_id, '_is_hotel_room', false ), true ) ||
			( $room_terms && has_term( $room_terms, 'product_cat', $product_id ) )
		);
	}

	public static function guard_cart( $data, $product_id, $variation_id = 0 ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $data;
		}
		$items = WC()->cart->get_cart();
		if ( ! $items ) {
			return $data;
		}
		$adding_room = self::is_room( $product_id ) || self::is_room( $variation_id );
		foreach ( $items as $item ) {
			$existing_room = self::is_room( $item['product_id'] ) || self::is_room( $item['variation_id'] ?? 0 );
			if ( $adding_room !== $existing_room ) {
				$message = __( 'Food orders and room bookings must be checked out separately. Complete your current order or remove its items first.', 'arc-food-menu' );
				if ( defined( 'REST_REQUEST' ) && REST_REQUEST && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
					throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'arc_food_menu_mixed_cart', $message, 409 );
				}
				throw new \Exception( $message );
			}
		}
		return $data;
	}

	private static function sorts() {
		return array(
			'default'    => __( 'Default', 'arc-food-menu' ),
			'popular'    => __( 'Popular', 'arc-food-menu' ),
			'price-asc'  => __( 'Price: Low to High', 'arc-food-menu' ),
			'price-desc' => __( 'Price: High to Low', 'arc-food-menu' ),
			'newest'     => __( 'Newest', 'arc-food-menu' ),
		);
	}

	private static function query( $filters = array(), $count_categories = false ) {
		global $wpdb;
		$filters = wp_parse_args( $filters, array( 'category' => 0, 'search' => '', 'sale' => false, 'sort' => 'default', 'page' => 1 ) );
		$visibility = wc_get_product_visibility_term_ids();
		$hidden     = array( $visibility['exclude-from-catalog'] ?? 0 );
		if ( '' !== $filters['search'] ) {
			$hidden[] = $visibility['exclude-from-search'] ?? 0;
		}
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$hidden[] = $visibility['outofstock'] ?? 0;
		}
		$tax_query = array( 'relation' => 'AND' );
		if ( array_filter( $hidden ) ) {
			$tax_query[] = array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => array_filter( $hidden ), 'operator' => 'NOT IN' );
		}
		if ( self::room_terms() ) {
			$tax_query[] = array( 'taxonomy' => 'product_cat', 'terms' => self::room_terms(), 'operator' => 'NOT IN', 'include_children' => false );
		}
		if ( $filters['category'] ) {
			$tax_query[] = array( 'taxonomy' => 'product_cat', 'terms' => array( $filters['category'] ), 'include_children' => false );
		}

		$args = array(
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'has_password'        => false,
			'ignore_sticky_posts' => true,
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $filters['page'],
			'tax_query'           => $tax_query,
			's'                   => $filters['search'],
			'orderby'             => 'newest' === $filters['sort']
				? array( 'date' => 'DESC', 'ID' => 'DESC' )
				: array( 'menu_order' => 'ASC', 'title' => 'ASC', 'ID' => 'ASC' ),
		);
		if ( $filters['sale'] ) {
			$args['post__in'] = wc_get_product_ids_on_sale() ?: array( 0 );
		}
		if ( $count_categories ) {
			$args = array_merge( $args, array( 'fields' => 'ids', 'posts_per_page' => -1, 'orderby' => 'none', 'no_found_rows' => true, 'cache_results' => false ) );
		}
		$query   = new WP_Query();
		$clauses = static function ( $sql, $current_query ) use ( $wpdb, $query, $filters ) {
			if ( $query !== $current_query ) {
				return $sql;
			}
			$sql['where'] .= $wpdb->prepare(
				" AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS arc_room_meta WHERE arc_room_meta.post_id = {$wpdb->posts}.ID AND arc_room_meta.meta_key = %s AND arc_room_meta.meta_value = %s)",
				'_is_hotel_room',
				'yes'
			);
			$sorts = array( 'popular' => 'total_sales DESC', 'price-asc' => 'min_price ASC', 'price-desc' => 'max_price DESC' );
			if ( isset( $sorts[ $filters['sort'] ] ) ) {
				$sql['join']   .= " LEFT JOIN {$wpdb->wc_product_meta_lookup} AS arc_food_lookup ON arc_food_lookup.product_id = {$wpdb->posts}.ID";
				$sql['orderby'] = "arc_food_lookup.{$sorts[ $filters['sort'] ]}, {$wpdb->posts}.ID DESC";
			}
			return $sql;
		};
		$skip_query = static function ( $posts, $current_query ) use ( $query ) {
			return $query === $current_query ? array() : $posts;
		};
		add_filter( 'posts_clauses', $clauses, 10, 2 );
		if ( $count_categories ) {
			add_filter( 'posts_pre_query', $skip_query, 10, 2 );
		}
		try {
			$query->query( $args );
		} finally {
			remove_filter( 'posts_clauses', $clauses, 10 );
			if ( $count_categories ) {
				remove_filter( 'posts_pre_query', $skip_query, 10 );
			}
		}
		return $query;
	}

	private static function categories() {
		global $wpdb;
		$catalog = self::query( array(), true );
		$counts  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT taxonomy.term_id, COUNT(DISTINCT food.ID) AS total
				 FROM ({$catalog->request}) AS food
				 INNER JOIN {$wpdb->term_relationships} AS links ON links.object_id = food.ID
				 INNER JOIN {$wpdb->term_taxonomy} AS taxonomy ON taxonomy.term_taxonomy_id = links.term_taxonomy_id
				 WHERE taxonomy.taxonomy = %s GROUP BY taxonomy.term_id",
				'product_cat'
			),
			OBJECT_K
		);
		if ( ! $counts ) {
			return array();
		}
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'include' => array_keys( $counts ), 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		return array_map(
			static function ( $term ) use ( $counts ) {
				return array( 'id' => $term->term_id, 'name' => $term->name, 'total' => (int) $counts[ $term->term_id ]->total );
			},
			$terms
		);
	}

	private static function result_count( $total ) {
		return sprintf( _n( '%s menu item found.', '%s menu items found.', $total, 'arc-food-menu' ), number_format_i18n( $total ) );
	}

	private static function cards( $query, $active_category = 0 ) {
		if ( ! $query->posts ) {
			return '<p class="arc-food-empty">' . esc_html__( 'No menu items match. Try another search or reset your filters.', 'arc-food-menu' ) . '</p>';
		}
		ob_start();
		foreach ( $query->posts as $post ) {
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				continue;
			}
			$name    = $product->get_name();
			$url     = $product->get_permalink();
			$photo   = wp_get_attachment_image( $product->get_image_id(), 'woocommerce_thumbnail', false, array( 'decoding' => 'async' ) );
			$terms   = get_the_terms( $post->ID, 'product_cat' );
			$badge   = __( 'Menu', 'arc-food-menu' );
			$excerpt = wp_trim_words( strip_shortcodes( $product->get_short_description() ?: $product->get_description() ), 24 );
			$price   = $product->get_price_html();
			if ( $terms && ! is_wp_error( $terms ) ) {
				$badge = reset( $terms )->name;
				foreach ( $terms as $term ) {
					if ( (int) $term->term_id === $active_category ) {
						$badge = $term->name;
						break;
					}
				}
			}
			$buy   = $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock();
			$ajax  = $buy && $product->supports( 'ajax_add_to_cart' );
			$label = $product->is_type( 'variable' ) ? __( 'Select Options', 'arc-food-menu' ) : ( $buy ? __( 'Add to Cart', 'arc-food-menu' ) : __( 'View Details', 'arc-food-menu' ) );
			?>
			<article class="arc-food-card">
				<div class="arc-food-photo">
					<?php if ( $photo ) : ?>
						<?php echo wp_kses_post( $photo ); ?>
					<?php else : ?>
						<span><?php esc_html_e( 'No photo available', 'arc-food-menu' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="arc-food-card-body">
					<div class="arc-food-badges">
						<span class="arc-food-badge"><?php echo esc_html( $badge ); ?></span>
						<?php if ( $product->is_on_sale() ) : ?>
							<span class="arc-food-badge arc-food-sale"><?php esc_html_e( 'On Sale', 'arc-food-menu' ); ?></span>
						<?php endif; ?>
					</div>
					<h3 class="arc-food-title" tabindex="-1"><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $name ); ?></a></h3>
					<?php if ( '' !== $excerpt ) : ?>
						<p class="arc-food-excerpt"><?php echo esc_html( $excerpt ); ?></p>
					<?php endif; ?>
					<p class="arc-food-price"><?php echo wp_kses_post( $price ?: __( 'Price unavailable', 'arc-food-menu' ) ); ?></p>
					<div class="arc-food-card-actions">
						<a class="arc-food-control arc-food-primary<?php echo $ajax ? ' add_to_cart_button ajax_add_to_cart' : ''; ?>"
							href="<?php echo esc_url( $buy ? $product->add_to_cart_url() : $url ); ?>"
							aria-label="<?php echo esc_attr( sprintf( __( '%1$s: %2$s', 'arc-food-menu' ), $label, $name ) ); ?>"
							<?php if ( $ajax ) : ?>
								data-quantity="1" data-product_id="<?php echo esc_attr( $product->get_id() ); ?>" data-product_sku="<?php echo esc_attr( $product->get_sku() ); ?>" rel="nofollow"
								data-success_message="<?php echo esc_attr( sprintf( __( '%s was added to your cart.', 'arc-food-menu' ), $name ) ); ?>"
							<?php endif; ?>><?php echo esc_html( $label ); ?></a>
					</div>
				</div>
			</article>
			<?php
		}
		return ob_get_clean();
	}

	public static function shortcode() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return '<p class="arc-food-menu-wrap">' . esc_html__( 'The food menu is currently unavailable.', 'arc-food-menu' ) . '</p>';
		}

		self::assets();
		$query = self::query();
		$uid   = wp_unique_id( 'arc-food-menu-' );
		$pills = array_merge( array( array( 'id' => 0, 'name' => __( 'All Menu', 'arc-food-menu' ), 'total' => (int) $query->found_posts ) ), self::categories() );
		ob_start();
		?>
		<div class="arc-food-menu-wrap" data-arc-food-menu
			data-url="<?php echo esc_url( admin_url( 'admin-ajax.php', 'relative' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>"
			data-action="<?php echo esc_attr( self::ACTION ); ?>"
			data-pages="<?php echo esc_attr( $query->max_num_pages ); ?>"
			data-loading="<?php esc_attr_e( 'Loading menu items…', 'arc-food-menu' ); ?>"
			data-error="<?php esc_attr_e( 'The menu could not load. Please try again.', 'arc-food-menu' ); ?>"
			data-end="<?php esc_attr_e( 'There are no more menu items to load.', 'arc-food-menu' ); ?>"
			data-expired="<?php esc_attr_e( 'The menu session expired. Reload this page to continue.', 'arc-food-menu' ); ?>">
			<form class="arc-food-filters" aria-label="<?php esc_attr_e( 'Food menu filters', 'arc-food-menu' ); ?>" hidden>
				<div class="arc-food-pills" role="group" aria-label="<?php esc_attr_e( 'Food categories', 'arc-food-menu' ); ?>">
					<?php foreach ( $pills as $pill ) : ?>
						<button type="button" class="arc-food-control arc-food-pill" data-category="<?php echo esc_attr( $pill['id'] ); ?>" aria-pressed="<?php echo 0 === $pill['id'] ? 'true' : 'false'; ?>"><?php echo esc_html( $pill['name'] ); ?> <span>(<?php echo esc_html( number_format_i18n( $pill['total'] ) ); ?>)</span></button>
					<?php endforeach; ?>
				</div>
				<div class="arc-food-toolbar">
					<div class="arc-food-field">
						<label for="<?php echo esc_attr( $uid . '-search' ); ?>"><?php esc_html_e( 'Search menu', 'arc-food-menu' ); ?></label>
						<div class="arc-food-search">
							<input type="search" name="food_search" id="<?php echo esc_attr( $uid . '-search' ); ?>" maxlength="100" placeholder="<?php esc_attr_e( 'Search dishes…', 'arc-food-menu' ); ?>" autocomplete="off">
							<button type="button" class="arc-food-control arc-food-clear" data-clear aria-label="<?php esc_attr_e( 'Clear search', 'arc-food-menu' ); ?>" hidden>×</button>
						</div>
					</div>
					<div class="arc-food-field">
						<label for="<?php echo esc_attr( $uid . '-sort' ); ?>"><?php esc_html_e( 'Sort by', 'arc-food-menu' ); ?></label>
						<select name="sort" id="<?php echo esc_attr( $uid . '-sort' ); ?>">
							<?php foreach ( self::sorts() as $value => $title ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $title ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<button type="button" class="arc-food-control arc-food-toggle" data-sale aria-pressed="false"><?php esc_html_e( 'On Sale', 'arc-food-menu' ); ?></button>
					<button type="reset" class="arc-food-control"><?php esc_html_e( 'Reset Filters', 'arc-food-menu' ); ?></button>
				</div>
			</form>
			<noscript><p><?php esc_html_e( 'Enable JavaScript to use filters or load more menu items.', 'arc-food-menu' ); ?></p></noscript>
			<p class="arc-food-status" role="status" aria-atomic="true"><?php echo esc_html( self::result_count( (int) $query->found_posts ) ); ?></p>
			<div class="arc-food-grid" aria-busy="false">
				<?php echo self::cards( $query ); ?>
			</div>
			<div class="arc-food-pagination">
				<button type="button" class="arc-food-control arc-food-primary" data-load hidden><?php esc_html_e( 'Load More', 'arc-food-menu' ); ?></button>
				<button type="button" class="arc-food-control" data-retry hidden><?php esc_html_e( 'Try Again', 'arc-food-menu' ); ?></button>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function request_text( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	public static function ajax() {
		if ( ! wp_verify_nonce( self::request_text( 'nonce' ), self::ACTION ) ) {
			wp_send_json_error( null, 403 );
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			wp_send_json_error( null, 503 );
		}
		$sort     = sanitize_key( self::request_text( 'sort' ) );
		$category = absint( self::request_text( 'category' ) );
		$query    = self::query( array(
			'category' => $category,
			'search'   => wp_html_excerpt( self::request_text( 'search' ), 100, '' ),
			'sort'     => isset( self::sorts()[ $sort ] ) ? $sort : 'default',
			'sale'     => '1' === self::request_text( 'sale' ),
			'page'     => max( 1, min( 100000, absint( self::request_text( 'page' ) ) ) ),
		) );
		wp_send_json_success( array(
			'html'    => self::cards( $query, $category ),
			'pages'   => (int) $query->max_num_pages,
			'summary' => self::result_count( (int) $query->found_posts ),
		) );
	}

	private static function assets() {
		static $loaded = false;
		if ( $loaded ) {
			return;
		}
		$loaded = true;
		wp_register_style( 'arc-food-menu', false, array(), null );
		wp_enqueue_style( 'arc-food-menu' );
		wp_add_inline_style( 'arc-food-menu', self::styles() );
		wp_register_script( 'arc-food-menu', false, array( 'wc-add-to-cart' ), null, true );
		wp_enqueue_script( 'arc-food-menu' );
		wp_add_inline_script( 'arc-food-menu', self::script() );
	}

	private static function styles() {
		return <<<'CSS'
.arc-food-menu-wrap {
  box-sizing: border-box; width: 100%; min-width: 0; max-width: 100%;
  color: var(--arc-text-dark, #101828); background: #fff; line-height: 1.5; overflow-wrap: anywhere;
}
.arc-food-menu-wrap *, .arc-food-menu-wrap *::before, .arc-food-menu-wrap *::after { box-sizing: inherit; }
.arc-food-menu-wrap [hidden] { display: none !important; }
.arc-food-menu-wrap .arc-food-filters { display: grid; grid-template-columns: minmax(0, 1fr); gap: .75rem; margin: 0 0 .875rem; }
.arc-food-menu-wrap .arc-food-pills {
  display: flex; gap: .5rem; min-width: 0; max-width: 100%; padding: .375rem;
  overflow-x: auto; overscroll-behavior-inline: contain;
}
.arc-food-menu-wrap .arc-food-toolbar {
  display: grid; grid-template-columns: minmax(0, 1fr); gap: .75rem; padding: .875rem;
  background: var(--arc-sage-tint, #F2F6F5); border-radius: .875rem;
}
.arc-food-menu-wrap .arc-food-field { display: grid; gap: .25rem; min-width: 0; }
.arc-food-menu-wrap .arc-food-field label { color: var(--arc-text-dark, #101828); font-weight: 600; }
.arc-food-menu-wrap .arc-food-search { display: flex; gap: .375rem; min-width: 0; }
.arc-food-menu-wrap .arc-food-field input, .arc-food-menu-wrap .arc-food-field select,
.arc-food-menu-wrap .arc-food-control, .arc-food-menu-wrap .arc-food-card-actions .added_to_cart {
  min-height: 44px; margin: 0; border: 1px solid var(--arc-border-light, #D5DBE3);
  border-radius: .625rem; background-color: #fff; color: var(--arc-text-dark, #101828);
  font: inherit; font-size: 1rem; line-height: 1.35;
}
.arc-food-menu-wrap .arc-food-field input, .arc-food-menu-wrap .arc-food-field select { width: 100%; min-width: 0; padding: .5rem .625rem; }
.arc-food-menu-wrap .arc-food-search input { flex: 1 1 0; }
.arc-food-menu-wrap .arc-food-search input::placeholder { color: var(--arc-text-muted, #475467); opacity: 1; }
.arc-food-menu-wrap .arc-food-search input::-webkit-search-cancel-button { display: none; }
.arc-food-menu-wrap .arc-food-control, .arc-food-menu-wrap .arc-food-card-actions .added_to_cart {
  display: inline-flex; align-items: center; justify-content: center; padding: .5rem .75rem;
  text-align: center; text-decoration: none; text-transform: none; cursor: pointer; font-weight: 600;
}
.arc-food-menu-wrap .arc-food-control:hover, .arc-food-menu-wrap .arc-food-card-actions .added_to_cart:hover {
  border-color: var(--arc-brand-slate, #2F4F49); color: var(--arc-brand-slate, #2F4F49); background: #fff;
}
.arc-food-menu-wrap .arc-food-pill { display: inline-block; flex: 0 0 auto; max-width: 100%; border-radius: 999px; }
.arc-food-menu-wrap .arc-food-pill[aria-pressed="true"], .arc-food-menu-wrap .arc-food-toggle[aria-pressed="true"] {
  color: #fff; background: var(--arc-brand-slate, #2F4F49); border-color: var(--arc-brand-slate, #2F4F49);
}
.arc-food-menu-wrap .arc-food-pill[aria-pressed="true"]:hover, .arc-food-menu-wrap .arc-food-toggle[aria-pressed="true"]:hover {
  color: #fff; background: var(--arc-brand-slate-dark, #1E3531); border-color: var(--arc-brand-slate-dark, #1E3531);
}
.arc-food-menu-wrap .arc-food-clear { flex: 0 0 44px; font-size: 1.25rem; }
.arc-food-menu-wrap .arc-food-primary, .arc-food-menu-wrap .arc-food-primary:visited {
  color: #fff; background: var(--arc-primary-red, #C81E24); border-color: var(--arc-primary-red, #C81E24);
}
.arc-food-menu-wrap .arc-food-primary:hover, .arc-food-menu-wrap .arc-food-primary:active {
  color: #fff; background: var(--arc-primary-red-hover, #A3161B); border-color: var(--arc-primary-red-hover, #A3161B);
}
.arc-food-menu-wrap .arc-food-card-actions .added_to_cart:visited { color: var(--arc-text-dark, #101828); }
.arc-food-menu-wrap .arc-food-card-actions .loading, .arc-food-menu-wrap .arc-food-control[aria-disabled="true"] { opacity: 1; cursor: progress; }
.arc-food-menu-wrap :is(button, input, select, a, .arc-food-title):focus-visible {
  outline: 2px solid var(--arc-text-dark, #101828); outline-offset: 2px; box-shadow: 0 0 0 2px #fff;
}
.arc-food-menu-wrap .arc-food-status { min-height: 1.5em; margin: 0 0 .75rem; color: var(--arc-text-muted, #475467); }
.arc-food-menu-wrap .arc-food-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; }
.arc-food-menu-wrap .arc-food-card {
  display: flex; flex-direction: column; min-width: 0; border: 1px solid var(--arc-border-light, #D5DBE3);
  border-radius: 1rem; background: #fff;
}
.arc-food-menu-wrap .arc-food-photo {
  display: grid; place-items: center; width: 100%; aspect-ratio: 4 / 3; overflow: hidden;
  border-radius: .9375rem .9375rem 0 0; background: var(--arc-sage-tint, #F2F6F5);
  color: var(--arc-brand-slate, #2F4F49); font-weight: 600; text-align: center;
}
.arc-food-menu-wrap .arc-food-photo img { display: block; width: 100%; height: 100%; min-height: 0; object-fit: cover; }
.arc-food-menu-wrap .arc-food-card-body { display: flex; flex: 1; flex-direction: column; gap: .625rem; padding: 1rem; }
.arc-food-menu-wrap .arc-food-badges { display: flex; flex-wrap: wrap; gap: .375rem; }
.arc-food-menu-wrap .arc-food-badge {
  max-width: 100%; padding: .1875rem .5625rem; border-radius: 999px;
  color: var(--arc-brand-slate, #2F4F49); background: var(--arc-sage-tint, #F2F6F5); font-weight: 600; font-size: .875rem;
}
.arc-food-menu-wrap .arc-food-sale { color: var(--arc-primary-red-hover, #A3161B); background: var(--arc-surface-tint, #FDF2F2); }
.arc-food-menu-wrap .arc-food-title, .arc-food-menu-wrap .arc-food-title a, .arc-food-menu-wrap .arc-food-title a:visited {
  margin: 0; color: var(--arc-brand-slate, #2F4F49); font-size: 1.25rem; line-height: 1.3;
}
.arc-food-menu-wrap .arc-food-title a:hover { color: var(--arc-brand-slate-dark, #1E3531); text-decoration: underline; }
.arc-food-menu-wrap .arc-food-excerpt {
  display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2;
  max-height: 3em; overflow: hidden; margin: 0; color: var(--arc-text-muted, #475467); line-height: 1.5;
}
.arc-food-menu-wrap .arc-food-price { margin: auto 0 0; padding-top: .25rem; color: var(--arc-text-dark, #101828); font-weight: 700; }
.arc-food-menu-wrap .arc-food-price :is(del, ins, bdi, small, .amount) { color: inherit; opacity: 1; }
.arc-food-menu-wrap .arc-food-price ins { background: none; }
.arc-food-menu-wrap .arc-food-card-actions { display: grid; gap: .5rem; }
.arc-food-menu-wrap .arc-food-card-actions a { width: 100%; }
.arc-food-menu-wrap .arc-food-pagination { display: flex; flex-wrap: wrap; justify-content: center; gap: .5rem; }
.arc-food-menu-wrap .arc-food-pagination button:not([hidden]) { margin: 1rem 0 0; }
.arc-food-menu-wrap .arc-food-empty {
  grid-column: 1 / -1; margin: 0; padding: 1.5rem 1rem; border-radius: .875rem; text-align: center;
  color: var(--arc-text-dark, #101828); background: var(--arc-sage-tint, #F2F6F5);
}
@media (min-width: 768px) {
  .arc-food-menu-wrap .arc-food-pills { flex-wrap: wrap; overflow: visible; }
  .arc-food-menu-wrap .arc-food-toolbar { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: end; }
  .arc-food-menu-wrap .arc-food-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1024px) {
  .arc-food-menu-wrap .arc-food-toolbar { grid-template-columns: minmax(0, 2fr) minmax(0, 1.4fr) auto auto; }
  .arc-food-menu-wrap .arc-food-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); grid-auto-rows: 1fr; }
}
CSS;
	}

	private static function script() {
		return <<<'JS'
(() => {
  const init = () => document.querySelectorAll('[data-arc-food-menu]').forEach((root) => {
    if (root.dataset.ready) return;
    root.dataset.ready = 'true';
    const form = root.querySelector('form');
    const search = form.elements.food_search;
    const sort = form.elements.sort;
    const sale = form.querySelector('[data-sale]');
    const clear = form.querySelector('[data-clear]');
    const pills = Array.from(form.querySelectorAll('[data-category]'));
    const grid = root.querySelector('.arc-food-grid');
    const status = root.querySelector('.arc-food-status');
    const load = root.querySelector('[data-load]');
    const retry = root.querySelector('[data-retry]');
    let category = '0';
    let pages = Number(root.dataset.pages);
    let page = 1;
    let timer;
    let controller;
    let retryPage = 1;

    form.hidden = false;
    load.hidden = pages <= 1;

    const updateControls = () => {
      clear.hidden = search.value === '';
      pills.forEach((pill) => pill.setAttribute('aria-pressed', String(pill.dataset.category === category)));
    };

    const request = async (next) => {
      const current = new AbortController();
      controller = current;
      const append = next > 1;
      const controlFocus = [load, retry].includes(document.activeElement);
      const body = new URLSearchParams({
        action: root.dataset.action, nonce: root.dataset.nonce, category,
        search: search.value.trim(), sort: sort.value,
        sale: sale.getAttribute('aria-pressed') === 'true' ? '1' : '0', page: String(next)
      });

      grid.setAttribute('aria-busy', 'true');
      retry.hidden = true;
      load.setAttribute('aria-disabled', 'true');
      status.textContent = root.dataset.loading;
      try {
        const response = await fetch(root.dataset.url, { method: 'POST', body, signal: current.signal, credentials: 'same-origin' });
        if (!response.ok) throw new Error(String(response.status));
        const payload = await response.json();
        if (!payload.success) throw new Error();
        if (controller !== current) return;
        const previous = append ? grid.children.length : 0;
        if (append) {
          if (payload.data.pages > 0) grid.insertAdjacentHTML('beforeend', payload.data.html);
        } else {
          grid.innerHTML = payload.data.html;
        }
        page = next;
        pages = payload.data.pages;
        load.hidden = page >= pages;
        status.textContent = append && pages === 0 ? root.dataset.end : payload.data.summary;
        if (controlFocus && (document.activeElement === load || document.activeElement === document.body)) {
          const target = grid.children[previous]?.querySelector('.arc-food-title') || grid.lastElementChild?.querySelector('.arc-food-title') || search;
          target.focus();
        }
      } catch (error) {
        if (controller !== current) return;
        const expired = error.message === '403';
        const restoreFocus = controlFocus && [load, document.body].includes(document.activeElement);
        status.textContent = expired ? root.dataset.expired : root.dataset.error;
        load.hidden = true;
        retry.hidden = expired;
        retryPage = next;
        if (restoreFocus) (expired ? search : retry).focus();
      } finally {
        if (controller === current) {
          grid.setAttribute('aria-busy', 'false');
          load.removeAttribute('aria-disabled');
          controller = null;
        }
      }
    };

    const refresh = (delay = 0) => {
      window.clearTimeout(timer);
      if (controller) controller.abort();
      controller = null;
      updateControls();
      load.hidden = true;
      retry.hidden = true;
      grid.setAttribute('aria-busy', 'true');
      if (delay) timer = window.setTimeout(() => request(1), delay);
      else request(1);
    };

    form.addEventListener('submit', (event) => { event.preventDefault(); refresh(); });
    form.addEventListener('reset', (event) => {
      event.preventDefault();
      search.value = '';
      sort.value = 'default';
      sale.setAttribute('aria-pressed', 'false');
      category = '0';
      refresh();
    });
    search.addEventListener('input', (event) => { if (!event.isComposing) refresh(350); });
    search.addEventListener('compositionend', () => refresh(350));
    clear.addEventListener('click', () => { search.value = ''; search.focus(); refresh(); });
    sort.addEventListener('change', () => refresh());
    sale.addEventListener('click', () => { sale.setAttribute('aria-pressed', String(sale.getAttribute('aria-pressed') !== 'true')); refresh(); });
    pills.forEach((pill) => pill.addEventListener('click', () => {
      if (category !== pill.dataset.category) { category = pill.dataset.category; refresh(); }
    }));
    load.addEventListener('click', () => { if (!controller && page < pages) request(page + 1); });
    retry.addEventListener('click', () => { if (!controller) request(retryPage); });
  });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
JS;
	}
}

Arc_Restaurant_Food_Menu::register();
