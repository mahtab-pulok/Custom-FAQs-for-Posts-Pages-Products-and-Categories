<?php
/**
 * Global FAQs.
 *
 * A Global FAQ is ONE question + answer that is shown on many products at once.
 * Where it shows is set with two rules:
 *   - Implement: All Products / Product Category / Tags / Brands / Products
 *   - Exclude:   None / the same five options (wins over Implement)
 *
 * Settings > Custom FAQ > "Global FAQs" tab is where they are created, one at a time.
 *
 * @package custom-product-faq
 */

defined( 'ABSPATH' ) || exit;

final class CPF_Global_FAQs {

	const OPTION       = 'cpf_global_faqs';
	const TAB          = 'global';
	const NONCE        = 'cpf_gf_save';
	const NONCE_FIELD  = 'cpf_gf_nonce';
	const SEARCH_ACTION = 'cpf_gf_search_products';
	const SEARCH_NONCE = 'cpf_gf_search';

	/** @var array|null Per-request cache of the saved Global FAQs. */
	private static $items = null;

	/** @var array Per-request cache of the terms (and their parents) a product has. */
	private static $term_cache = array();

	/** @var array|null After a failed save: array( 'errors' => [], 'values' => [], 'id' => int ). */
	private static $form = null;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'handle_request' ) );
		add_action( 'wp_ajax_' . self::SEARCH_ACTION, array( __CLASS__, 'ajax_search_products' ) );
	}

	/* ---------------------------------------------------------------------
	 * Option types
	 * ------------------------------------------------------------------ */

	/**
	 * Where a Global FAQ is shown: on product pages, or on product category pages.
	 */
	public static function scopes() {
		return array(
			'product'  => __( 'Product', 'custom-product-faq' ),
			'category' => __( 'Product Category', 'custom-product-faq' ),
		);
	}

	/**
	 * Choices of the Implement / Exclude dropdown. Exclude also has "None" (the default there).
	 * Product category pages can only be targeted by category, so that scope has just that option.
	 */
	public static function types( $with_none = false, $scope = 'product' ) {
		$types = array();
		if ( $with_none ) {
			$types['none'] = __( 'None', 'custom-product-faq' );
		}
		if ( 'category' === $scope ) {
			$types['categories'] = __( 'Product Category', 'custom-product-faq' );
			return $types;
		}
		$types['all']        = __( 'All Products', 'custom-product-faq' );
		$types['categories'] = __( 'Product Category', 'custom-product-faq' );
		$types['tags']       = __( 'Tags', 'custom-product-faq' );
		$types['brands']     = __( 'Brands', 'custom-product-faq' );
		$types['products']   = __( 'Products', 'custom-product-faq' );
		return $types;
	}

	/** Types that need a list of things to be picked. */
	private static function needs_ids( $type ) {
		return in_array( $type, array( 'categories', 'tags', 'brands', 'products' ), true );
	}

	public static function taxonomy_for( $type ) {
		switch ( $type ) {
			case 'categories':
				return 'product_cat';
			case 'tags':
				return 'product_tag';
			case 'brands':
				return self::brand_taxonomy();
		}
		return '';
	}

	/**
	 * WooCommerce's own Brands taxonomy, or a popular brand plugin's. Filter `cpf_faq_brand_taxonomy` overrides it.
	 */
	public static function brand_taxonomy() {
		$taxonomy = 'product_brand';
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' ) as $candidate ) {
			if ( taxonomy_exists( $candidate ) ) {
				$taxonomy = $candidate;
				break;
			}
		}
		return (string) apply_filters( 'cpf_faq_brand_taxonomy', $taxonomy );
	}

	/* ---------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	/**
	 * All saved Global FAQs, oldest first, keyed by id. Anything damaged is skipped.
	 */
	public static function all() {
		if ( null !== self::$items ) {
			return self::$items;
		}
		$raw   = get_option( self::OPTION, array() );
		$items = array();
		if ( is_array( $raw ) && isset( $raw['items'] ) && is_array( $raw['items'] ) ) {
			foreach ( $raw['items'] as $row ) {
				$item = self::normalize_item( $row );
				if ( $item ) {
					$items[ $item['id'] ] = $item;
				}
			}
		}
		ksort( $items );
		self::$items = $items;
		return $items;
	}

	public static function reset_cache() {
		self::$items      = null;
		self::$term_cache = array();
		self::$form       = null;
	}

	private static function normalize_item( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$id       = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
		$question = ( isset( $row['question'] ) && is_string( $row['question'] ) ) ? trim( $row['question'] ) : '';
		$answer   = ( isset( $row['answer'] ) && is_string( $row['answer'] ) ) ? trim( $row['answer'] ) : '';
		if ( ! $id || '' === $question || '' === $answer ) {
			return null;
		}
		// Entries saved before category support have no scope: they are product FAQs.
		$scope = isset( $row['scope'] ) ? $row['scope'] : 'product';
		if ( ! is_string( $scope ) || ! array_key_exists( $scope, self::scopes() ) ) {
			return null;
		}
		$implement = self::normalize_rule( isset( $row['implement'] ) ? $row['implement'] : null, false, $scope );
		$exclude   = self::normalize_rule( isset( $row['exclude'] ) ? $row['exclude'] : array( 'type' => 'none' ), true, $scope );
		if ( ! $implement || ! $exclude ) {
			return null; // Fails closed: a damaged rule means the FAQ is not shown.
		}
		return array(
			'id'        => $id,
			'scope'     => $scope,
			'question'  => $question,
			'answer'    => $answer,
			'image'     => ( isset( $row['image'] ) && is_scalar( $row['image'] ) ) ? absint( $row['image'] ) : 0, // Optional image (Media Library id), 0 = none.
			'schema'    => ! isset( $row['schema'] ) || (bool) $row['schema'], // On unless saved as off.
			'implement' => $implement,
			'exclude'   => $exclude,
		);
	}

	/**
	 * Rule as array( 'type' => ..., 'ids' => int[] ), or null when the type is not valid for the scope.
	 */
	private static function normalize_rule( $rule, $allow_none, $scope = 'product' ) {
		if ( ! is_array( $rule ) || ! isset( $rule['type'] ) || ! is_string( $rule['type'] ) ) {
			return null;
		}
		$type = $rule['type'];
		if ( ! array_key_exists( $type, self::types( $allow_none, $scope ) ) ) {
			return null;
		}
		$ids = array();
		if ( self::needs_ids( $type ) && isset( $rule['ids'] ) && is_array( $rule['ids'] ) ) {
			$ids = self::clean_ids( $rule['ids'] );
		}
		return array(
			'type' => $type,
			'ids'  => $ids,
		);
	}

	private static function clean_ids( $list ) {
		$ids = array();
		foreach ( (array) $list as $value ) {
			if ( is_scalar( $value ) ) {
				$id = absint( $value );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		return array_values( $ids );
	}

	private static function write( $items, $next_id ) {
		update_option(
			self::OPTION,
			array(
				'next_id' => (int) $next_id,
				'items'   => array_values( $items ),
			),
			false // Not autoloaded: it is only needed on product pages and on this screen.
		);
		self::$items = null;
	}

	private static function next_id() {
		$raw = get_option( self::OPTION, array() );
		$max = 0;
		foreach ( array_keys( self::all() ) as $id ) {
			$max = max( $max, (int) $id );
		}
		$stored = ( is_array( $raw ) && isset( $raw['next_id'] ) ) ? absint( $raw['next_id'] ) : 0;
		return max( $stored, $max + 1 );
	}

	/* ---------------------------------------------------------------------
	 * Which Global FAQs does a product get?
	 * ------------------------------------------------------------------ */

	/**
	 * Global FAQs for a product, as array( array( 'q' => ..., 'a' => ..., 'schema' => bool ), ... ) in creation order.
	 * A FAQ is shown when its Implement rule matches the product and its Exclude rule does not.
	 * Only FAQs made on the "Product" tab are considered here.
	 */
	public static function for_product( $product_id ) {
		$product_id = absint( $product_id );
		$out        = array();
		if ( ! $product_id ) {
			return $out;
		}
		foreach ( self::all() as $item ) {
			if ( 'product' !== $item['scope'] ) {
				continue;
			}
			if ( ! self::rule_matches( $item['implement'], $product_id ) ) {
				continue;
			}
			if ( self::rule_matches( $item['exclude'], $product_id ) ) {
				continue;
			}
			$out[] = self::row( $item );
		}
		return $out;
	}

	/**
	 * Global FAQs for a product category page. Only FAQs made on the "Product Category" tab count.
	 * Exact match only: a category you pick shows the FAQ on that category's own page, never on its
	 * parent or its subcategories. To show it on a subcategory too, pick that subcategory as well.
	 */
	public static function for_category( $term_id ) {
		$term_id = absint( $term_id );
		$out     = array();
		if ( ! $term_id ) {
			return $out;
		}
		$candidates = array();
		foreach ( self::all() as $item ) {
			if ( 'category' === $item['scope'] ) {
				$candidates[] = $item;
			}
		}
		if ( ! $candidates ) {
			return $out; // Most sites: no category Global FAQs, so no extra lookups on category pages.
		}
		$have = array( $term_id ); // Only the category being viewed (no parents), so each pick applies to that category alone.
		foreach ( $candidates as $item ) {
			if ( ! self::category_rule_matches( $item['implement'], $have ) ) {
				continue;
			}
			if ( self::category_rule_matches( $item['exclude'], $have ) ) {
				continue;
			}
			$out[] = self::row( $item );
		}
		return $out;
	}

	private static function category_rule_matches( $rule, $have ) {
		return 'categories' === $rule['type'] && $rule['ids'] && (bool) array_intersect( $rule['ids'], $have );
	}

	/** A Global FAQ in the plugin's own FAQ format (plus whether it goes into the schema). */
	private static function row( $item ) {
		$row = array(
			'q'      => $item['question'],
			'a'      => $item['answer'],
			'schema' => $item['schema'],
		);
		if ( ! empty( $item['image'] ) ) {
			$row['img'] = (int) $item['image']; // No key = no image.
		}
		return $row;
	}

	public static function rule_matches( $rule, $product_id ) {
		switch ( $rule['type'] ) {
			case 'all':
				return true;
			case 'products':
				return in_array( (int) $product_id, $rule['ids'], true );
			case 'categories':
			case 'tags':
			case 'brands':
				$taxonomy = self::taxonomy_for( $rule['type'] );
				if ( '' === $taxonomy || ! $rule['ids'] ) {
					return false;
				}
				return (bool) array_intersect( $rule['ids'], self::product_term_ids( $product_id, $taxonomy ) );
		}
		return false; // "none" and anything unknown.
	}

	/**
	 * Ids of the terms a product has.
	 *
	 * Product categories: exactly the categories the product is in, never their parents. Picking "Phones"
	 * does not cover a product that is only in "Smartphones" (a child of Phones); pick "Smartphones" for that.
	 * Other hierarchical taxonomies (brands) still count the parents too.
	 */
	private static function product_term_ids( $product_id, $taxonomy ) {
		$key = $taxonomy . ':' . $product_id;
		if ( isset( self::$term_cache[ $key ] ) ) {
			return self::$term_cache[ $key ];
		}
		$ids   = array();
		$terms = get_the_terms( $product_id, $taxonomy );
		if ( is_array( $terms ) ) {
			$hierarchical = ( 'product_cat' !== $taxonomy ) && is_taxonomy_hierarchical( $taxonomy );
			foreach ( $terms as $term ) {
				$ids[] = (int) $term->term_id;
				if ( $hierarchical ) {
					foreach ( (array) get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) as $parent ) {
						$ids[] = (int) $parent;
					}
				}
			}
		}
		self::$term_cache[ $key ] = array_values( array_unique( $ids ) );
		return self::$term_cache[ $key ];
	}

	/* ---------------------------------------------------------------------
	 * Saving and deleting
	 * ------------------------------------------------------------------ */

	public static function handle_request() {
		if ( ! isset( $_POST['cpf_gf_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
			return;
		}
		if ( ! isset( $_GET['page'] ) || CPF_Settings::MENU_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( CPF_Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'custom-product-faq' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE, self::NONCE_FIELD );

		$result = self::process_post( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above, cleaned in process_post().
		if ( isset( $result['redirect'] ) ) {
			wp_safe_redirect( $result['redirect'] );
			exit;
		}
		self::$form = $result;
	}

	/**
	 * Does what a submitted form asks (save or delete), on already unslashed data.
	 *
	 * @return array array( 'redirect' => url ) when done, or array( 'errors' => [], 'values' => [], 'id' => int ) to show the form again.
	 */
	public static function process_post( $post ) {
		$action = ( isset( $post['cpf_gf_action'] ) && is_string( $post['cpf_gf_action'] ) ) ? $post['cpf_gf_action'] : '';
		$id     = isset( $post['cpf_gf_id'] ) ? absint( $post['cpf_gf_id'] ) : 0;

		if ( 'delete' === $action ) {
			$items = self::all();
			$scope = isset( $items[ $id ] ) ? $items[ $id ]['scope'] : 'product';
			if ( isset( $items[ $id ] ) ) {
				$next = self::next_id();
				unset( $items[ $id ] );
				self::write( $items, $next );
			}
			return array( 'redirect' => self::url( array( 'cpf_msg' => 'deleted', 'cpf_scope' => $scope ) ) );
		}

		if ( 'save' !== $action ) {
			return array( 'redirect' => self::url() );
		}

		$raw    = ( isset( $post['cpf_gf'] ) && is_array( $post['cpf_gf'] ) ) ? $post['cpf_gf'] : array();
		$values = self::clean_form( $raw );
		$errors = self::validate( $values );
		$items  = self::all();

		if ( ! CPF_Settings::schema_enabled() ) {
			// Enable FAQ Schema is Off: the Schema switch is not on the form, so an existing Global FAQ keeps the
			// choice it had (it comes back when the switch is turned On again) and a new one starts On, the default.
			$values['schema'] = ( $id && isset( $items[ $id ] ) ) ? (bool) $items[ $id ]['schema'] : true;
		}

		if ( $id && ! isset( $items[ $id ] ) ) {
			$errors[] = __( 'This Global FAQ no longer exists. Go back to the list and add it again.', 'custom-product-faq' );
		}
		if ( $errors ) {
			return array(
				'errors' => $errors,
				'values' => $values,
				'id'     => $id,
			);
		}

		$next = self::next_id();
		if ( ! $id ) {
			$id   = $next;
			$next = $next + 1;
		}
		$items[ $id ] = array(
			'id'        => $id,
			'scope'     => $values['scope'],
			'question'  => $values['question'],
			'answer'    => $values['answer'],
			'image'     => $values['image'],
			'schema'    => $values['schema'],
			'implement' => $values['implement'],
			'exclude'   => $values['exclude'],
		);
		self::write( $items, $next );

		return array( 'redirect' => self::url( array( 'cpf_msg' => 'saved', 'cpf_scope' => $values['scope'] ) ) );
	}

	/**
	 * Clean the submitted form. An unknown scope or rule type is kept as '' so validation can complain.
	 */
	private static function clean_form( $raw ) {
		$question = isset( $raw['question'] ) && is_string( $raw['question'] ) ? trim( sanitize_text_field( $raw['question'] ) ) : '';
		$answer   = isset( $raw['answer'] ) && is_string( $raw['answer'] ) ? trim( wp_kses_post( $raw['answer'] ) ) : '';
		$scope    = ( isset( $raw['scope'] ) && is_string( $raw['scope'] ) ) ? $raw['scope'] : 'product';
		if ( ! array_key_exists( $scope, self::scopes() ) ) {
			$scope = '';
		}
		$rule_scope = ( '' === $scope ) ? 'product' : $scope;
		return array(
			'scope'     => $scope,
			'question'  => $question,
			'answer'    => $answer,
			'image'     => isset( $raw['image'] ) ? CPF_Custom_Product_FAQ::clean_image_id( $raw['image'] ) : 0,
			// The switch sends 0 or 1; if the field is missing the default (On) applies.
			'schema'    => ! isset( $raw['schema'] ) || ( is_scalar( $raw['schema'] ) && '1' === (string) $raw['schema'] ),
			'implement' => self::clean_rule( isset( $raw['implement'] ) ? $raw['implement'] : array(), false, $rule_scope ),
			'exclude'   => self::clean_rule( isset( $raw['exclude'] ) ? $raw['exclude'] : array(), true, $rule_scope ),
		);
	}

	private static function clean_rule( $raw, $allow_none, $scope ) {
		$raw  = is_array( $raw ) ? $raw : array();
		$type = ( isset( $raw['type'] ) && is_string( $raw['type'] ) ) ? $raw['type'] : '';
		if ( ! array_key_exists( $type, self::types( $allow_none, $scope ) ) ) {
			$type = '';
		}
		$ids = array();
		if ( self::needs_ids( $type ) && isset( $raw['ids'] ) ) {
			// The browser sends one comma separated field, so any number of products fits in one PHP input.
			$list = is_array( $raw['ids'] ) ? $raw['ids'] : preg_split( '/[\s,]+/', (string) $raw['ids'], -1, PREG_SPLIT_NO_EMPTY );
			$ids  = self::clean_ids( $list );
		}
		return array(
			'type' => $type,
			'ids'  => $ids,
		);
	}

	private static function validate( $values ) {
		$errors = array();
		$types  = self::types( true );
		if ( '' === $values['scope'] ) {
			$errors[] = __( 'Please choose Product or Product Category.', 'custom-product-faq' );
		}
		if ( '' === $values['question'] ) {
			$errors[] = __( 'Please enter the question.', 'custom-product-faq' );
		}
		if ( '' === $values['answer'] ) {
			$errors[] = __( 'Please enter the answer.', 'custom-product-faq' );
		}
		foreach ( array( 'implement' => __( 'Implement', 'custom-product-faq' ), 'exclude' => __( 'Exclude', 'custom-product-faq' ) ) as $key => $label ) {
			$rule = $values[ $key ];
			if ( '' === $rule['type'] ) {
				/* translators: %s: Implement or Exclude */
				$errors[] = sprintf( __( '%s: please choose one of the options.', 'custom-product-faq' ), $label );
			} elseif ( self::needs_ids( $rule['type'] ) && ! $rule['ids'] ) {
				/* translators: 1: Implement or Exclude, 2: option name such as Tags */
				$errors[] = sprintf( __( '%1$s: please select at least one item for "%2$s".', 'custom-product-faq' ), $label, $types[ $rule['type'] ] );
			}
		}
		return $errors;
	}

	/* ---------------------------------------------------------------------
	 * Product search (AJAX) for the "Products" option
	 * ------------------------------------------------------------------ */

	public static function ajax_search_products() {
		check_ajax_referer( self::SEARCH_NONCE, 'nonce' );
		if ( ! current_user_can( CPF_Settings::CAPABILITY ) ) {
			wp_send_json_error( array(), 403 );
		}
		$term = isset( $_GET['term'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['term'] ) ) ) : '';
		wp_send_json_success( self::search_products( $term ) );
	}

	/**
	 * Products matching a name, SKU or id: array( array( 'id' => int, 'text' => string ), ... ), at most 20.
	 */
	public static function search_products( $term ) {
		$term = trim( (string) $term );
		if ( '' === $term ) {
			return array();
		}
		$limit = 20;
		$ids   = array();

		if ( ctype_digit( $term ) ) {
			$post = get_post( (int) $term );
			if ( $post && 'product' === $post->post_type && 'trash' !== $post->post_status ) {
				$ids[] = (int) $post->ID;
			}
		}

		$base  = array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'private', 'draft', 'pending' ),
			'posts_per_page' => $limit,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		$query = new WP_Query( $base + array( 's' => $term ) );
		foreach ( (array) $query->posts as $id ) {
			$ids[] = (int) $id;
		}
		if ( count( array_unique( $ids ) ) < $limit ) {
			$by_sku = new WP_Query(
				$base + array(
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small, limited admin lookup.
						array(
							'key'     => '_sku',
							'value'   => $term,
							'compare' => 'LIKE',
						),
					),
				)
			);
			foreach ( (array) $by_sku->posts as $id ) {
				$ids[] = (int) $id;
			}
		}

		$out = array();
		foreach ( array_slice( array_values( array_unique( $ids ) ), 0, $limit ) as $id ) {
			$out[] = array(
				'id'   => $id,
				'text' => self::product_label( $id ),
			);
		}
		return $out;
	}

	private static function plain_title( $post_id ) {
		return wp_specialchars_decode( (string) get_the_title( $post_id ), ENT_QUOTES );
	}

	private static function product_label( $post_id ) {
		$label = self::plain_title( $post_id );
		$sku   = get_post_meta( $post_id, '_sku', true );
		if ( is_string( $sku ) && '' !== $sku ) {
			$label .= ' — ' . $sku;
		}
		return $label . ' (#' . $post_id . ')';
	}

	/* ---------------------------------------------------------------------
	 * Admin page: assets + tab
	 * ------------------------------------------------------------------ */

	private static function url( $args = array() ) {
		$url = CPF_Settings::page_url( self::TAB );
		return $args ? $url . '&' . http_build_query( $args ) : $url;
	}

	public static function enqueue_assets() {
		$ver = CPF_Custom_Product_FAQ::VERSION;
		wp_enqueue_style( 'cpf-global', plugins_url( 'assets/global.css', CPF_PLUGIN_FILE ), array(), $ver );
		wp_enqueue_script( 'cpf-global', plugins_url( 'assets/global.js', CPF_PLUGIN_FILE ), array(), $ver, true );
		$view = isset( $_GET['cpf_view'] ) ? sanitize_key( wp_unslash( $_GET['cpf_view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::$form || 'add' === $view || 'edit' === $view ) {
			CPF_Custom_Product_FAQ::enqueue_image_picker(); // The Image field is only on the add / edit form.
		}
		wp_localize_script(
			'cpf-global',
			'cpfGlobal',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::SEARCH_ACTION,
				'nonce'   => wp_create_nonce( self::SEARCH_NONCE ),
				'i18n'    => array(
					/* translators: %d: number of selected items */
					'selected'      => __( '%d selected', 'custom-product-faq' ),
					/* translators: %d: number of selected products */
					'productsCount' => __( '%d products selected', 'custom-product-faq' ),
					'searching'     => __( 'Searching…', 'custom-product-faq' ),
					'noResults'     => __( 'No products found.', 'custom-product-faq' ),
					'error'         => __( 'The search failed. Please try again.', 'custom-product-faq' ),
					'remove'        => __( 'Remove', 'custom-product-faq' ),
					'confirmDelete' => __( 'Delete this Global FAQ?', 'custom-product-faq' ),
				),
			)
		);
	}

	public static function render_tab() {
		$items = self::all();

		if ( self::$form ) { // A save that did not pass validation: show the form again with what was typed.
			self::render_form( self::$form['values'], (int) self::$form['id'], self::$form['errors'] );
			return;
		}

		$view = isset( $_GET['cpf_view'] ) ? sanitize_key( wp_unslash( $_GET['cpf_view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id   = isset( $_GET['cpf_id'] ) ? absint( $_GET['cpf_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'add' === $view ) {
			$values          = self::blank_values();
			$values['scope'] = self::current_list_scope();
			self::render_form( $values, 0, array() );
		} elseif ( 'edit' === $view && isset( $items[ $id ] ) ) {
			$item = $items[ $id ];
			self::render_form(
				array(
					'scope'     => $item['scope'],
					'question'  => $item['question'],
					'answer'    => $item['answer'],
					'image'     => $item['image'],
					'schema'    => $item['schema'],
					'implement' => $item['implement'],
					'exclude'   => $item['exclude'],
				),
				$id,
				array()
			);
		} else {
			self::render_list( $items );
		}
	}

	/**
	 * Which of the two tabs above the list (and above "Add new Global FAQ") is current.
	 * Defaults to Product when the URL has nothing valid.
	 */
	private static function current_list_scope() {
		$scope = isset( $_GET['cpf_scope'] ) ? sanitize_key( wp_unslash( $_GET['cpf_scope'] ) ) : 'product'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to show.
		return array_key_exists( $scope, self::scopes() ) ? $scope : 'product';
	}

	private static function blank_values() {
		return array(
			'scope'     => 'product',
			'question'  => '',
			'answer'    => '',
			'image'     => 0,
			'schema'    => true,
			'implement' => array(
				'type' => 'all',
				'ids'  => array(),
			),
			'exclude'   => array(
				'type' => 'none',
				'ids'  => array(),
			),
		);
	}

	/**
	 * Icon next to "Product" (a t-shirt, drawn inline because Dashicons has no clothing icon) and
	 * "Product Category" (the Dashicons category icon). Both follow the text colour, so they turn white on the active tab.
	 */
	private static function render_scope_icon( $scope ) {
		if ( 'category' === $scope ) {
			echo '<span class="dashicons dashicons-category cpf-gf-tab-icon" aria-hidden="true"></span>';
			return;
		}
		// Fixed markup, nothing from the user.
		echo '<svg class="cpf-gf-tab-icon cpf-gf-tab-icon--shirt" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true" focusable="false"><path d="M8.5 3 3 6.5l2 4 2.5-1.3V21h9V9.2l2.5 1.3 2-4L15.5 3c0 1.4-1.6 2.5-3.5 2.5S8.5 4.4 8.5 3z"/></svg>';
	}

	/* ----- List ----- */

	private static function render_list( $items ) {
		$msg   = isset( $_GET['cpf_msg'] ) ? sanitize_key( wp_unslash( $_GET['cpf_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$scope = self::current_list_scope();
		$rows  = array_filter(
			$items,
			function ( $item ) use ( $scope ) {
				return $scope === $item['scope'];
			}
		);
		?>
		<div class="cpf-tab-head">
			<h2><?php esc_html_e( 'Global FAQs', 'custom-product-faq' ); ?></h2>
			<p class="cpf-tab-sub"><?php esc_html_e( 'A Global FAQ is one question and answer that you write once and show on many pages. Add them one at a time. Make it for Products or for Product Categories, then choose where it appears with Implement and what to skip with Exclude.', 'custom-product-faq' ); ?></p>
		</div>

		<?php if ( 'saved' === $msg ) : ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Global FAQ saved.', 'custom-product-faq' ); ?></p></div>
		<?php elseif ( 'deleted' === $msg ) : ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Global FAQ deleted.', 'custom-product-faq' ); ?></p></div>
		<?php endif; ?>

		<?php self::render_list_scope_tabs( $scope ); ?>

		<p><a class="button button-primary" href="<?php echo esc_url( self::url( array( 'cpf_view' => 'add', 'cpf_scope' => $scope ) ) ); ?>"><?php esc_html_e( 'Add new Global FAQ', 'custom-product-faq' ); ?></a></p>

		<?php if ( ! $rows ) : ?>
			<p class="cpf-gf-empty">
				<?php
				if ( 'category' === $scope ) {
					esc_html_e( 'No Product Category Global FAQs yet.', 'custom-product-faq' );
				} else {
					esc_html_e( 'No Product Global FAQs yet.', 'custom-product-faq' );
				}
				?>
			</p>
		<?php else : ?>
			<div class="cpf-gf-table-wrap">
			<table class="widefat striped cpf-gf-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Question', 'custom-product-faq' ); ?></th>
						<th><?php esc_html_e( 'Implement', 'custom-product-faq' ); ?></th>
						<th><?php esc_html_e( 'Exclude', 'custom-product-faq' ); ?></th>
						<?php if ( CPF_Settings::schema_enabled() ) : ?>
							<th><?php esc_html_e( 'Schema', 'custom-product-faq' ); ?></th>
						<?php endif; ?>
						<th class="cpf-gf-actions"><?php esc_html_e( 'Actions', 'custom-product-faq' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $item ) : ?>
						<tr>
							<td><strong><a href="<?php echo esc_url( self::url( array( 'cpf_view' => 'edit', 'cpf_id' => $item['id'] ) ) ); ?>"><?php echo esc_html( $item['question'] ); ?></a></strong></td>
							<td><?php echo esc_html( self::rule_summary( $item['implement'] ) ); ?></td>
							<td><?php echo esc_html( self::rule_summary( $item['exclude'] ) ); ?></td>
							<?php if ( CPF_Settings::schema_enabled() ) : ?>
								<td><?php echo $item['schema'] ? esc_html__( 'On', 'custom-product-faq' ) : esc_html__( 'Off', 'custom-product-faq' ); ?></td>
							<?php endif; ?>
							<td class="cpf-gf-actions">
								<a href="<?php echo esc_url( self::url( array( 'cpf_view' => 'edit', 'cpf_id' => $item['id'] ) ) ); ?>"><?php esc_html_e( 'Edit', 'custom-product-faq' ); ?></a>
								|
								<form method="post" action="<?php echo esc_url( self::url() ); ?>" class="cpf-gf-delete-form">
									<input type="hidden" name="cpf_gf_nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>" />
									<input type="hidden" name="cpf_gf_action" value="delete" />
									<input type="hidden" name="cpf_gf_id" value="<?php echo esc_attr( $item['id'] ); ?>" />
									<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'custom-product-faq' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Product / Product Category tabs above "Add new Global FAQ". Plain links (not JS toggles):
	 * each tab is its own filtered list, and decides the scope of whatever "Add new" creates next.
	 */
	private static function render_list_scope_tabs( $scope ) {
		?>
		<div class="cpf-gf-scope-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Global FAQ type', 'custom-product-faq' ); ?>">
			<?php foreach ( self::scopes() as $key => $label ) : ?>
				<a href="<?php echo esc_url( self::url( array( 'cpf_scope' => $key ) ) ); ?>" role="tab" class="cpf-gf-scope-tab<?php echo ( $scope === $key ) ? ' is-active' : ''; ?>" aria-selected="<?php echo ( $scope === $key ) ? 'true' : 'false'; ?>">
					<?php self::render_scope_icon( $key ); ?>
					<?php echo esc_html( $label ); ?>
				</a>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * One line for the list: "Product Category: Phones, Laptops +2 more".
	 */
	private static function rule_summary( $rule ) {
		$types = self::types( true );
		$label = isset( $types[ $rule['type'] ] ) ? $types[ $rule['type'] ] : '';
		if ( ! self::needs_ids( $rule['type'] ) ) {
			return $label;
		}
		$names = array();
		foreach ( array_slice( $rule['ids'], 0, 3 ) as $id ) {
			$names[] = self::id_label( $rule['type'], $id );
		}
		$more = count( $rule['ids'] ) - 3;
		/* translators: %d: how many more items are selected */
		return $label . ': ' . implode( ', ', $names ) . ( $more > 0 ? ' ' . sprintf( __( '+%d more', 'custom-product-faq' ), $more ) : '' );
	}

	private static function id_label( $type, $id ) {
		if ( 'products' === $type ) {
			$title = self::plain_title( $id );
			return '' !== $title ? $title : '#' . $id;
		}
		$term = get_term( $id, self::taxonomy_for( $type ) );
		return ( $term && ! is_wp_error( $term ) && isset( $term->name ) ) ? wp_specialchars_decode( $term->name, ENT_QUOTES ) : '#' . $id;
	}

	/* ----- Form ----- */

	/**
	 * "Product FAQ" / "Product Category FAQ" — the label used in the form's own heading.
	 * The scope itself is no longer chosen in the form: it is fixed by which of the two
	 * tabs above the list the user was on when they clicked "Add new Global FAQ" (or, when
	 * editing, by the FAQ's own scope).
	 */
	private static function scope_form_label( $scope ) {
		$labels = array(
			'product'  => __( 'Product FAQ', 'custom-product-faq' ),
			'category' => __( 'Product Category FAQ', 'custom-product-faq' ),
		);
		return isset( $labels[ $scope ] ) ? $labels[ $scope ] : $labels['product'];
	}

	private static function render_form( $values, $id, $errors ) {
		$scope = array_key_exists( $values['scope'], self::scopes() ) ? $values['scope'] : 'product';
		$label = self::scope_form_label( $scope );
		?>
		<h2>
			<?php
			if ( $id ) {
				/* translators: %s: "Product FAQ" or "Product Category FAQ" */
				echo esc_html( sprintf( __( 'Edit %s', 'custom-product-faq' ), $label ) );
			} else {
				/* translators: %s: "Product FAQ" or "Product Category FAQ" */
				echo esc_html( sprintf( __( 'Add new %s', 'custom-product-faq' ), $label ) );
			}
			?>
		</h2>

		<?php foreach ( $errors as $error ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
		<?php endforeach; ?>

		<form method="post" action="<?php echo esc_url( self::url() ); ?>" id="cpf-gf-form" class="cpf-gf-form">
			<input type="hidden" name="cpf_gf_nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>" />
			<input type="hidden" name="cpf_gf_action" value="save" />
			<input type="hidden" name="cpf_gf_id" value="<?php echo esc_attr( $id ); ?>" />
			<input type="hidden" name="cpf_gf[scope]" value="<?php echo esc_attr( $scope ); ?>" />

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cpf_gf_question"><?php esc_html_e( 'Question', 'custom-product-faq' ); ?></label></th>
					<td><input type="text" id="cpf_gf_question" class="large-text" name="cpf_gf[question]" value="<?php echo esc_attr( $values['question'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="cpf_gf_answer"><?php esc_html_e( 'Answer', 'custom-product-faq' ); ?></label></th>
					<td>
						<textarea id="cpf_gf_answer" class="large-text" rows="6" name="cpf_gf[answer]"><?php echo esc_textarea( $values['answer'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Basic HTML (links, bold, lists) is allowed.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr class="cpf-gf-image-row">
					<th scope="row"><?php esc_html_e( 'Image', 'custom-product-faq' ); ?></th>
					<td>
						<?php CPF_Custom_Product_FAQ::render_image_field( 'cpf_gf[image]', isset( $values['image'] ) ? $values['image'] : 0 ); ?>
						<p class="description"><?php esc_html_e( 'Optional. Shown under the answer. With no image, nothing extra is shown.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<?php if ( CPF_Settings::schema_enabled() ) : // Enable FAQ Schema (Settings > General) Off hides this option. ?>
				<tr class="cpf-gf-schema-row">
					<th scope="row"><?php esc_html_e( 'Schema', 'custom-product-faq' ); ?></th>
					<td>
						<div class="cpf-schema-field">
							<input type="hidden" name="cpf_gf[schema]" value="0" />
							<label class="cpf-switch" for="cpf_gf_schema">
								<input type="checkbox" id="cpf_gf_schema" name="cpf_gf[schema]" value="1"<?php echo $values['schema'] ? ' checked="checked"' : ''; ?> />
								<span class="cpf-switch-track" aria-hidden="true"></span>
								<span class="cpf-switch-text">
									<?php esc_html_e( 'FAQ schema markup:', 'custom-product-faq' ); ?>
									<strong class="cpf-on"><?php esc_html_e( 'On', 'custom-product-faq' ); ?></strong>
									<strong class="cpf-off"><?php esc_html_e( 'Off', 'custom-product-faq' ); ?></strong>
								</span>
							</label>
							<p class="description"><?php esc_html_e( 'On: this FAQ is added to the FAQPage schema of every page where it appears. Off: it is still shown, but not added to the schema. (A page\'s own schema switch still decides whether that page has any schema.)', 'custom-product-faq' ); ?></p>
						</div>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Implement', 'custom-product-faq' ); ?></th>
					<td>
						<?php self::render_rule( 'implement', $values['implement'], false, $scope ); ?>
						<p class="description">
							<?php
							if ( 'category' === $scope ) {
								esc_html_e( 'The product category pages that show this FAQ. Only the categories you pick are used: a parent category does not include its subcategories, so pick each subcategory yourself if you want it there too.', 'custom-product-faq' );
							} else {
								esc_html_e( 'Where this FAQ is shown. For Categories, only products that are in the exact categories you pick get it: a parent category does not include the products of its subcategories, so pick each subcategory yourself if you want it there too.', 'custom-product-faq' );
							}
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Exclude', 'custom-product-faq' ); ?></th>
					<td>
						<?php self::render_rule( 'exclude', $values['exclude'], true, $scope ); ?>
						<p class="description">
							<?php
							if ( 'category' === $scope ) {
								esc_html_e( 'Product category pages that must NOT show this FAQ, even if they match Implement. Only the exact categories you pick are excluded (not their subcategories). Leave it on None to exclude nothing.', 'custom-product-faq' );
							} else {
								esc_html_e( 'Products that must NOT get this FAQ, even if they match Implement. For Categories, only the exact categories you pick are excluded (not their subcategories). Leave it on None to exclude nothing.', 'custom-product-faq' );
							}
							?>
						</p>
					</td>
				</tr>
			</table>

			<p class="submit">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Global FAQ', 'custom-product-faq' ); ?></button>
				<a class="button" href="<?php echo esc_url( self::url( array( 'cpf_scope' => $scope ) ) ); ?>"><?php esc_html_e( 'Cancel', 'custom-product-faq' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * One Implement / Exclude row: the dropdown, and to its right the matching picker.
	 */
	private static function render_rule( $key, $rule, $allow_none, $scope ) {
		$name = 'cpf_gf[' . $key . ']';
		$type = $rule['type'];
		?>
		<div class="cpf-gf-rule" data-rule="<?php echo esc_attr( $key ); ?>">
			<select class="cpf-gf-type" name="<?php echo esc_attr( $name . '[type]' ); ?>" aria-label="<?php echo esc_attr( ucfirst( $key ) ); ?>">
				<?php foreach ( self::types( $allow_none, $scope ) as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"<?php echo ( $type === $value ) ? ' selected="selected"' : ''; ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="cpf-gf-right">
				<?php
				foreach ( array( 'categories', 'tags', 'brands' ) as $term_type ) {
					self::render_term_picker( $term_type, ( $type === $term_type ) ? $rule['ids'] : array(), $type === $term_type );
				}
				self::render_product_picker( ( 'products' === $type ) ? $rule['ids'] : array(), 'products' === $type );
				?>
			</span>
			<input type="hidden" class="cpf-gf-ids" name="<?php echo esc_attr( $name . '[ids]' ); ?>" value="<?php echo esc_attr( implode( ',', $rule['ids'] ) ); ?>" />
		</div>
		<?php
	}

	/**
	 * All terms of a taxonomy in tree order, as array( array( 'id', 'name', 'depth' ), ... ).
	 */
	private static function term_options( $taxonomy ) {
		if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		if ( ! is_taxonomy_hierarchical( $taxonomy ) ) {
			$out = array();
			foreach ( $terms as $term ) {
				$out[] = array(
					'id'    => (int) $term->term_id,
					'name'  => (string) $term->name,
					'depth' => 0,
				);
			}
			return $out;
		}

		$by_parent = array();
		foreach ( $terms as $term ) {
			$by_parent[ (int) $term->parent ][] = $term;
		}
		$out  = array();
		$seen = array();
		self::walk_terms( $by_parent, 0, 0, $out, $seen );
		foreach ( $terms as $term ) { // Terms whose parent is missing from the list.
			if ( ! isset( $seen[ (int) $term->term_id ] ) ) {
				self::walk_terms( array( 0 => array( $term ) ) + $by_parent, 0, 0, $out, $seen );
			}
		}
		return $out;
	}

	private static function walk_terms( $by_parent, $parent, $depth, &$out, &$seen ) {
		if ( empty( $by_parent[ $parent ] ) ) {
			return;
		}
		foreach ( $by_parent[ $parent ] as $term ) {
			$term_id = (int) $term->term_id;
			if ( isset( $seen[ $term_id ] ) ) {
				continue; // Guards against a parent loop.
			}
			$seen[ $term_id ] = true;
			$out[]            = array(
				'id'    => $term_id,
				'name'  => (string) $term->name,
				'depth' => $depth,
			);
			self::walk_terms( $by_parent, $term_id, $depth + 1, $out, $seen );
		}
	}

	/**
	 * Checkbox dropdown (categories, tags or brands): "Select all" on top, one checkbox per term.
	 * The checkboxes have no name; global.js keeps the chosen ids in the hidden field.
	 */
	private static function render_term_picker( $type, $selected, $active ) {
		$options = self::term_options( self::taxonomy_for( $type ) );
		$empty   = array(
			'categories' => __( 'Select categories', 'custom-product-faq' ),
			'tags'       => __( 'Select tags', 'custom-product-faq' ),
			'brands'     => __( 'Select brands', 'custom-product-faq' ),
		);
		$none    = array(
			'categories' => __( 'No product categories found.', 'custom-product-faq' ),
			'tags'       => __( 'No product tags found.', 'custom-product-faq' ),
			'brands'     => __( 'No brands found.', 'custom-product-faq' ),
		);
		$count   = count( $selected );
		?>
		<div class="cpf-gf-control cpf-gf-ms" data-type="<?php echo esc_attr( $type ); ?>"<?php echo $active ? '' : ' hidden'; ?>>
			<button type="button" class="button cpf-gf-ms-toggle" aria-expanded="false" data-empty="<?php echo esc_attr( $empty[ $type ] ); ?>">
				<span class="cpf-gf-ms-label"><?php echo esc_html( $count ? sprintf( __( '%d selected', 'custom-product-faq' ), $count ) : $empty[ $type ] ); ?></span>
				<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
			</button>
			<div class="cpf-gf-ms-panel" hidden>
				<?php if ( ! $options ) : ?>
					<p class="cpf-gf-ms-none"><?php echo esc_html( $none[ $type ] ); ?></p>
				<?php else : ?>
					<label class="cpf-gf-ms-all"><input type="checkbox" class="cpf-gf-ms-selectall" /> <strong><?php esc_html_e( 'Select all', 'custom-product-faq' ); ?></strong></label>
					<input type="search" class="cpf-gf-ms-filter" placeholder="<?php esc_attr_e( 'Search…', 'custom-product-faq' ); ?>" autocomplete="off" />
					<div class="cpf-gf-ms-list">
						<?php foreach ( $options as $option ) : ?>
							<label class="cpf-gf-ms-item" style="padding-left:<?php echo esc_attr( 8 + 18 * (int) $option['depth'] ); ?>px">
								<input type="checkbox" class="cpf-gf-cb" value="<?php echo esc_attr( $option['id'] ); ?>"<?php echo in_array( $option['id'], $selected, true ) ? ' checked="checked"' : ''; ?> />
								<span class="cpf-gf-ms-name"><?php echo esc_html( $option['name'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Search box + chips for picking any number of individual products.
	 */
	private static function render_product_picker( $selected, $active ) {
		$titles = array();
		if ( $selected ) {
			$posts = get_posts(
				array(
					'post_type'      => 'product',
					'post_status'    => 'any',
					'include'        => $selected,
					'posts_per_page' => -1,
					'orderby'        => 'post__in',
				)
			);
			foreach ( (array) $posts as $post ) {
				$titles[ (int) $post->ID ] = self::plain_title( $post->ID );
			}
		}
		?>
		<div class="cpf-gf-control cpf-gf-products" data-type="products"<?php echo $active ? '' : ' hidden'; ?>>
			<input type="search" class="cpf-gf-psearch" placeholder="<?php esc_attr_e( 'Search products by name, SKU or ID…', 'custom-product-faq' ); ?>" autocomplete="off" />
			<ul class="cpf-gf-results" hidden></ul>
			<p class="cpf-gf-pcount description"></p>
			<ul class="cpf-gf-chips">
				<?php foreach ( $selected as $id ) : ?>
					<li data-id="<?php echo esc_attr( $id ); ?>">
						<span><?php echo esc_html( isset( $titles[ $id ] ) ? $titles[ $id ] : '#' . $id ); ?></span>
						<button type="button" class="cpf-gf-chip-x" aria-label="<?php esc_attr_e( 'Remove', 'custom-product-faq' ); ?>">&times;</button>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}
}
