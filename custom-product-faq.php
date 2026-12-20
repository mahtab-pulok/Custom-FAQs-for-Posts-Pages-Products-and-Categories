<?php
/**
 * Plugin Name:       Custom FAQs for Posts, Pages, Products & Categories
 * Description:       Add FAQs to products, product categories, posts and pages. Write them for one product or category, once for many with Global FAQs, or in the block editor and Elementor. Show them as Dropdown or Plain in a product tab, a section or with a shortcode, with optional images, your own colours and CSS, and automatic FAQPage schema.
 * Version:           1.8.9
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Mahtab Pulok
 * Text Domain:       custom-product-faq
 * License:           GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'CPF_PLUGIN_FILE', __FILE__ );
require_once __DIR__ . '/includes/class-cpf-settings.php';
require_once __DIR__ . '/includes/class-cpf-global-faqs.php';

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

final class CPF_Custom_Product_FAQ {

	const VERSION  = '1.8.9';

	/** The one shortcode of this plugin. */
	const SHORTCODE_TAG = 'custom_product_and_category_faq';
	const META_KEY = '_cpf_faqs';

	/** Term meta holding the editable H2 heading of a category's FAQ section. */
	const HEADING_META = '_cpf_faq_heading';

	/** Meta holding 'off' when FAQ schema is switched off for a product or category (no meta = on). */
	const SCHEMA_META = '_cpf_faq_schema';
	const NONCE    = 'cpf_save_faqs';
	const MAX_ROWS = 100;

	/** The block of the block editor (Gutenberg). */
	const BLOCK_NAME = 'cpf/faq';

	/** @var CPF_Custom_Product_FAQ|null */
	private static $instance = null;

	/** FAQs rendered on this request, keyed by source, used for the schema. */
	private $schema_items = array();

	/** Per-request cache of FAQ lists. */
	private $cache = array();

	/** Whether the colour settings were already added as inline CSS on this request. */
	private $inline_css_added = false;

	/** Page-builder template types that announced themselves on this request (ShopEngine). */
	private $builder_templates = array();

	/** Blocks printed on this request (gives each one its own render source, "block:1", "block:2" ...). */
	private $block_count = 0;

	/** Render sources of blocks whose "FAQ schema markup" switch is Off. */
	private $block_schema_off = array();

	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Product editor.
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_faqs' ) );

		// Product category editor.
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_term_fields' ) );
		add_action( 'edited_product_cat', array( $this, 'save_term_faqs' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );

		// Front end.
		add_filter( 'woocommerce_product_tabs', array( $this, 'add_front_tab' ) );
		add_action( 'template_redirect', array( $this, 'hook_category_faqs' ), 999 );
		add_action( 'template_redirect', array( $this, 'hook_product_faqs' ), 999 );
		add_action( 'wp_enqueue_scripts', array( $this, 'front_assets' ) );
		add_action( 'wp_footer', array( $this, 'print_schema' ), 20 );

		// The "Custom FAQ" block of the block editor.
		add_action( 'init', array( $this, 'register_block' ) );

		// The "Custom FAQ" widget of Elementor (only does anything when Elementor is active).
		add_action( 'elementor/widgets/register', array( $this, 'register_elementor_widget' ) );

		// Shortcode for page builders (Elementor etc.): one shortcode, shows this page's own FAQs.
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render_shortcode' ) );

		// ShopEngine announces its product/archive templates with these (documented) hooks.
		foreach ( array( 'single', 'archive', 'shop' ) as $type ) {
			add_action(
				'shopengine/templates/elementor/content/before_' . $type,
				function () use ( $type ) {
					$this->builder_templates[ $type ] = true;
				}
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------------ */

	/**
	 * Get cleaned FAQs for a product (type "post") or a category (type "term").
	 */
	private function get_faqs( $id, $type ) {
		$id  = absint( $id );
		$key = $type . ':' . $id;
		if ( isset( $this->cache[ $key ] ) ) {
			return $this->cache[ $key ];
		}
		if ( ! $id ) {
			return array();
		}
		$raw                 = ( 'term' === $type ) ? get_term_meta( $id, self::META_KEY, true ) : get_post_meta( $id, self::META_KEY, true );
		$this->cache[ $key ] = $this->normalize( $raw );
		return $this->cache[ $key ];
	}

	/**
	 * What a page actually shows: its own FAQs, then the Global FAQs that apply to it (Implement /
	 * Exclude rules; "Product" ones for a product, "Product Category" ones for a category page).
	 * A Global FAQ whose question is the same as one the page already has is skipped, so nothing
	 * appears twice.
	 *
	 * The editors use get_faqs() (own FAQs only), so Global FAQs are never copied into a product or category.
	 */
	private function get_page_faqs( $id, $type ) {
		$type = ( 'term' === $type ) ? 'term' : 'post';
		$id   = absint( $id );
		$key  = 'page:' . $type . ':' . $id;
		if ( isset( $this->cache[ $key ] ) ) {
			return $this->cache[ $key ];
		}
		$faqs    = $this->get_faqs( $id, $type );
		$globals = ( 'term' === $type ) ? CPF_Global_FAQs::for_category( $id ) : CPF_Global_FAQs::for_product( $id );
		$seen    = array();
		foreach ( $faqs as $faq ) {
			$seen[ $this->question_key( $faq['q'] ) ] = true;
		}
		foreach ( $globals as $faq ) {
			$k = $this->question_key( $faq['q'] );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$faqs[]     = $faq;
		}
		$this->cache[ $key ] = $faqs;
		return $faqs;
	}

	private function question_key( $question ) {
		$text = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $question ) ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Keep only rows that have both a question and an answer.
	 */
	private function normalize( $raw ) {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$q = isset( $row['q'] ) ? trim( (string) $row['q'] ) : '';
			$a = isset( $row['a'] ) ? trim( (string) $row['a'] ) : '';
			if ( '' === $q || '' === $a ) {
				continue;
			}
			$item = array(
				'q' => $q,
				'a' => $a,
			);
			if ( isset( $row['img'] ) && is_scalar( $row['img'] ) && absint( $row['img'] ) ) {
				$item['img'] = absint( $row['img'] ); // The optional image (Media Library id); no key = no image.
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Media Library id of a submitted image, or 0 when there is none or it is not an image.
	 */
	public static function clean_image_id( $value ) {
		if ( ! is_scalar( $value ) ) {
			return 0;
		}
		$id = absint( $value );
		return ( $id && wp_attachment_is_image( $id ) ) ? $id : 0;
	}

	/**
	 * Sanitize submitted (already unslashed) form data.
	 */
	private function sanitize_submitted( $raw ) {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$q = isset( $row['q'] ) ? trim( sanitize_text_field( $row['q'] ) ) : '';
			$a = isset( $row['a'] ) ? trim( wp_kses_post( $row['a'] ) ) : '';
			if ( '' === $q || '' === $a ) {
				continue;
			}
			$item = array(
				'q' => $q,
				'a' => $a,
			);
			$img  = isset( $row['img'] ) ? self::clean_image_id( $row['img'] ) : 0;
			if ( $img ) {
				$item['img'] = $img; // Optional image under the answer; no key = no image.
			}
			$out[] = $item;
			if ( count( $out ) >= self::MAX_ROWS ) {
				break;
			}
		}
		return $out;
	}

	private function nonce_is_valid() {
		return isset( $_POST['cpf_faq_nonce'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cpf_faq_nonce'] ) ), self::NONCE );
	}

	/* ---------------------------------------------------------------------
	 * Admin: product editor
	 * ------------------------------------------------------------------ */

	public function add_product_tab( $tabs ) {
		$tabs['cpf_faq'] = array(
			'label'    => __( 'Custom FAQ', 'custom-product-faq' ),
			'target'   => 'cpf_faq_data',
			'class'    => array(),
			'priority' => 55, // After Attributes (50), before Variations (60) and Advanced (70).
		);
		return $tabs;
	}

	public function render_product_panel() {
		global $post;
		if ( ! $post ) {
			return;
		}
		echo '<div id="cpf_faq_data" class="panel woocommerce_options_panel hidden">';
		$this->render_heading_field( $this->get_heading( $post->ID, 'post' ), __( 'product', 'custom-product-faq' ) );
		$this->render_schema_field( $this->schema_enabled( $post->ID, 'post' ), __( 'product', 'custom-product-faq' ) );
		$this->render_repeater( $this->get_faqs( $post->ID, 'post' ) );
		echo '</div>';
	}

	public function save_product_faqs( $post_id ) {
		if ( ! $this->nonce_is_valid() || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$raw  = isset( $_POST['cpf_faqs'] ) ? wp_unslash( $_POST['cpf_faqs'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$faqs = $this->sanitize_submitted( $raw );
		if ( $faqs ) {
			update_post_meta( $post_id, self::META_KEY, $faqs );
		} else {
			delete_post_meta( $post_id, self::META_KEY );
		}
		$this->save_heading( $post_id, 'post' );
		$this->save_schema_flag( $post_id, 'post' );
	}

	/* ---------------------------------------------------------------------
	 * Admin: product category editor
	 * ------------------------------------------------------------------ */

	public function render_term_fields( $term ) {
		$faqs = $this->get_faqs( $term->term_id, 'term' );
		?>
		<tr class="form-field cpf-term-faqs">
			<th scope="row"><?php esc_html_e( 'FAQs', 'custom-product-faq' ); ?></th>
			<td>
				<?php $this->render_heading_field( $this->get_heading( $term->term_id, 'term' ), __( 'category', 'custom-product-faq' ) ); ?>
				<?php $this->render_schema_field( $this->schema_enabled( $term->term_id, 'term' ), __( 'category', 'custom-product-faq' ) ); ?>
				<?php $this->render_repeater( $faqs ); ?>
			</td>
		</tr>
		<?php
	}

	public function save_term_faqs( $term_id ) {
		if ( ! $this->nonce_is_valid() || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		$raw  = isset( $_POST['cpf_faqs'] ) ? wp_unslash( $_POST['cpf_faqs'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$faqs = $this->sanitize_submitted( $raw );
		if ( $faqs ) {
			update_term_meta( $term_id, self::META_KEY, $faqs );
		} else {
			delete_term_meta( $term_id, self::META_KEY );
		}
		$this->save_heading( $term_id, 'term' );
		$this->save_schema_flag( $term_id, 'term' );
	}

	/* ---------------------------------------------------------------------
	 * Admin: editable H2 heading (products and categories)
	 * ------------------------------------------------------------------ */

	/**
	 * Custom H2 heading saved for a product ("post") or category ("term"); '' when none.
	 */
	private function get_heading( $id, $type ) {
		$id      = absint( $id );
		$heading = ( 'term' === $type ) ? get_term_meta( $id, self::HEADING_META, true ) : get_post_meta( $id, self::HEADING_META, true );
		return is_string( $heading ) ? trim( $heading ) : '';
	}

	/**
	 * Save the submitted heading. Empty means "use the default", so the meta is removed.
	 * Callers have already verified the nonce and capability.
	 */
	private function save_heading( $id, $type ) {
		if ( ! isset( $_POST['cpf_faq_heading'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the caller.
			return;
		}
		$heading = trim( sanitize_text_field( wp_unslash( $_POST['cpf_faq_heading'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$heading = function_exists( 'mb_substr' ) ? mb_substr( $heading, 0, 200 ) : substr( $heading, 0, 200 );

		if ( 'term' === $type ) {
			if ( '' !== $heading ) {
				update_term_meta( $id, self::HEADING_META, $heading );
			} else {
				delete_term_meta( $id, self::HEADING_META );
			}
			return;
		}
		if ( '' !== $heading ) {
			update_post_meta( $id, self::HEADING_META, $heading );
		} else {
			delete_post_meta( $id, self::HEADING_META );
		}
	}

	/**
	 * Is FAQ schema switched on for this product ("post") or category ("term")? On unless saved as 'off'.
	 */
	private function schema_enabled( $id, $type ) {
		$id    = absint( $id );
		$value = ( 'term' === $type ) ? get_term_meta( $id, self::SCHEMA_META, true ) : get_post_meta( $id, self::SCHEMA_META, true );
		return 'off' !== $value;
	}

	/** Same check from a render source such as "post:11" or "term:7". */
	private function schema_enabled_for_source( $source ) {
		if ( 0 === strpos( (string) $source, 'block:' ) || 0 === strpos( (string) $source, 'elementor:' ) ) {
			return empty( $this->block_schema_off[ $source ] ); // A block or an Elementor widget carries its own switch.
		}
		$parts = explode( ':', (string) $source, 2 );
		if ( 2 !== count( $parts ) ) {
			return true;
		}
		return $this->schema_enabled( $parts[1], ( 'term' === $parts[0] ) ? 'term' : 'post' );
	}

	/**
	 * Save the schema On/Off switch. On is the default, so only Off is stored.
	 * Callers have already verified the nonce and capability.
	 */
	private function save_schema_flag( $id, $type ) {
		if ( ! CPF_Settings::schema_enabled() ) {
			return; // Enable FAQ Schema is Off: the page's own choice is kept as it is, for when it is turned On again.
		}
		if ( ! isset( $_POST['cpf_faq_schema'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the caller.
			return;
		}
		$on = ( '1' === sanitize_text_field( wp_unslash( $_POST['cpf_faq_schema'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( 'term' === $type ) {
			if ( $on ) {
				delete_term_meta( $id, self::SCHEMA_META );
			} else {
				update_term_meta( $id, self::SCHEMA_META, 'off' );
			}
			return;
		}
		if ( $on ) {
			delete_post_meta( $id, self::SCHEMA_META );
		} else {
			update_post_meta( $id, self::SCHEMA_META, 'off' );
		}
	}

	private function render_schema_field( $enabled, $page_label ) {
		if ( ! CPF_Settings::schema_enabled() ) {
			return; // Enable FAQ Schema is Off (Settings > General): the "FAQ schema markup" option is hidden.
		}
		?>
		<div class="cpf-schema-field">
			<input type="hidden" name="cpf_faq_schema" value="0" />
			<label class="cpf-switch" for="cpf_faq_schema">
				<input type="checkbox" id="cpf_faq_schema" name="cpf_faq_schema" value="1" <?php checked( $enabled ); ?> />
				<span class="cpf-switch-track" aria-hidden="true"></span>
				<span class="cpf-switch-text">
					<?php esc_html_e( 'FAQ schema markup:', 'custom-product-faq' ); ?>
					<strong class="cpf-on"><?php esc_html_e( 'On', 'custom-product-faq' ); ?></strong>
					<strong class="cpf-off"><?php esc_html_e( 'Off', 'custom-product-faq' ); ?></strong>
				</span>
			</label>
			<p class="description">
				<?php
				/* translators: %s: "product" or "category" */
				echo esc_html( sprintf( __( 'On: FAQPage schema is added to this %s page. Off: no schema is added (the FAQs are still shown).', 'custom-product-faq' ), $page_label ) );
				?>
			</p>
		</div>
		<?php
	}

	private function render_heading_field( $heading, $page_label ) {
		?>
		<div class="cpf-heading-field">
			<label for="cpf_faq_heading"><strong><?php esc_html_e( 'FAQ section heading (H2)', 'custom-product-faq' ); ?></strong></label>
			<input type="text" id="cpf_faq_heading" name="cpf_faq_heading" value="<?php echo esc_attr( $heading ); ?>" placeholder="<?php esc_attr_e( 'FAQs', 'custom-product-faq' ); ?>" />
			<p class="description">
				<?php
				/* translators: %s: "product" or "category" */
				echo esc_html( sprintf( __( 'Shown as the H2 above the FAQs on this %s page. Leave empty to use "FAQs".', 'custom-product-faq' ), $page_label ) );
				?>
			</p>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Admin: shared repeater UI
	 * ------------------------------------------------------------------ */

	private function render_repeater( $faqs ) {
		wp_nonce_field( self::NONCE, 'cpf_faq_nonce', false );
		?>
		<div class="cpf-repeater">
			<div class="cpf-rows">
				<?php
				foreach ( $faqs as $i => $faq ) {
					$this->render_row( $i, $faq['q'], $faq['a'], isset( $faq['img'] ) ? $faq['img'] : 0 );
				}
				?>
			</div>
			<p><button type="button" class="button button-primary cpf-add"><?php esc_html_e( '+ Add FAQ', 'custom-product-faq' ); ?></button></p>
			<script type="text/html" class="cpf-template"><?php $this->render_row( '__INDEX__', '', '', 0 ); ?></script>
		</div>
		<?php
	}

	private function render_row( $index, $q, $a, $img = 0 ) {
		?>
		<div class="cpf-row">
			<div class="cpf-row-head">
				<span class="dashicons dashicons-menu cpf-handle" title="<?php esc_attr_e( 'Drag to reorder', 'custom-product-faq' ); ?>"></span>
				<input type="text" class="cpf-q" name="cpf_faqs[<?php echo esc_attr( $index ); ?>][q]" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Question', 'custom-product-faq' ); ?>" />
				<button type="button" class="button-link cpf-remove"><?php esc_html_e( 'Remove', 'custom-product-faq' ); ?></button>
			</div>
			<textarea class="cpf-a" rows="4" name="cpf_faqs[<?php echo esc_attr( $index ); ?>][a]" placeholder="<?php esc_attr_e( 'Answer', 'custom-product-faq' ); ?>"><?php echo esc_textarea( $a ); ?></textarea>
			<?php self::render_image_field( 'cpf_faqs[' . $index . '][img]', $img ); ?>
		</div>
		<?php
	}

	/**
	 * The optional image of one FAQ: a button that opens the Media Library, a small preview and a Remove link.
	 * The chosen Media Library id travels in one hidden input (empty = no image). Used by the product and
	 * category editors and by the Global FAQ form; assets/image-field.js does the rest.
	 */
	public static function render_image_field( $input_name, $image_id ) {
		$image_id = absint( $image_id );
		$thumb    = $image_id ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
		if ( ! $thumb ) {
			$image_id = 0; // The image was deleted from the Media Library: treat it as no image (saving clears it).
		}
		?>
		<div class="cpf-img-field<?php echo $image_id ? ' has-image' : ''; ?>">
			<input type="hidden" class="cpf-img-id" name="<?php echo esc_attr( $input_name ); ?>" value="<?php echo $image_id ? esc_attr( $image_id ) : ''; ?>" />
			<span class="cpf-img-preview"><?php echo $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="" />' : ''; ?></span>
			<span class="cpf-img-actions">
				<button type="button" class="button cpf-img-pick"
					data-add="<?php esc_attr_e( 'Add image', 'custom-product-faq' ); ?>"
					data-change="<?php esc_attr_e( 'Change image', 'custom-product-faq' ); ?>"
					data-title="<?php esc_attr_e( 'Choose an image for this FAQ', 'custom-product-faq' ); ?>"
					data-use="<?php esc_attr_e( 'Use this image', 'custom-product-faq' ); ?>"><?php
					if ( $image_id ) {
						esc_html_e( 'Change image', 'custom-product-faq' );
					} else {
						esc_html_e( 'Add image', 'custom-product-faq' );
					}
				?></button>
				<button type="button" class="button-link cpf-img-remove"><?php esc_html_e( 'Remove image', 'custom-product-faq' ); ?></button>
			</span>
		</div>
		<?php
	}

	/** Loads the Media Library and the small script and style behind render_image_field(). */
	public static function enqueue_image_picker() {
		wp_enqueue_media();
		wp_enqueue_style( 'cpf-image-field', plugins_url( 'assets/image-field.css', CPF_PLUGIN_FILE ), array(), self::VERSION );
		wp_enqueue_script( 'cpf-image-field', plugins_url( 'assets/image-field.js', CPF_PLUGIN_FILE ), array( 'media-views' ), self::VERSION, true );
	}

	public function admin_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}
		$is_product = ( 'post' === $screen->base && 'product' === $screen->post_type );
		$is_term    = ( 'term' === $screen->base && 'product_cat' === $screen->taxonomy );
		if ( ! $is_product && ! $is_term ) {
			return;
		}
		self::enqueue_image_picker();
		wp_enqueue_style( 'cpf-admin', plugins_url( 'assets/admin.css', __FILE__ ), array( 'cpf-image-field' ), self::VERSION );
		wp_enqueue_script( 'cpf-admin', plugins_url( 'assets/admin.js', __FILE__ ), array( 'jquery', 'jquery-ui-sortable' ), self::VERSION, true );
		wp_localize_script(
			'cpf-admin',
			'cpfFaq',
			array(
				'confirmRemove' => __( 'Remove this FAQ?', 'custom-product-faq' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Front end
	 * ------------------------------------------------------------------ */

	/**
	 * FAQs that belong to the page currently being viewed.
	 */
	private function current_page_faqs() {
		$context = $this->current_page_context();
		return $context ? $this->get_page_faqs( $context[1], $context[0] ) : array();
	}

	/**
	 * What the page being viewed is: array( 'post', product_id ), array( 'term', category_id ),
	 * or null when it is neither a product page nor the first page of a product category.
	 */
	private function current_page_context() {
		if ( function_exists( 'is_product' ) && is_product() ) {
			$id = absint( get_queried_object_id() );
			return $id ? array( 'post', $id ) : null;
		}
		if ( function_exists( 'is_product_category' ) && is_product_category() && 0 === absint( get_query_var( 'paged' ) ) ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				return array( 'term', absint( $term->term_id ) );
			}
		}
		return null;
	}

	public function front_assets() {
		if ( $this->current_page_faqs() ) {
			$this->enqueue_front_assets();
		}
	}

	private function enqueue_front_assets() {
		wp_enqueue_style( 'cpf-front', plugins_url( 'assets/front.css', __FILE__ ), array(), self::VERSION );
		// The script only animates the Dropdown design; the Plain design has nothing to open or close.
		if ( ! CPF_Settings::is_plain() ) {
			wp_enqueue_script( 'cpf-front', plugins_url( 'assets/front.js', __FILE__ ), array(), self::VERSION, true );
		}

		// Colours chosen in Settings > Custom FAQ > General, then the Additional CSS (added once per request).
		if ( ! $this->inline_css_added ) {
			$this->inline_css_added = true;
			$css                    = CPF_Settings::inline_css();
			$extra                  = CPF_Settings::additional_css(); // Settings > Custom FAQ > Additional CSS: last, so it wins.
			if ( '' !== $extra ) {
				$css .= "\n" . $extra;
			}
			if ( '' !== $css ) {
				wp_add_inline_style( 'cpf-front', $css );
			}
		}
	}

	/**
	 * [custom_product_and_category_faq]
	 *
	 * Prints the FAQs of the page that contains the shortcode (the product or product
	 * category being viewed; for a product that includes the Global FAQs that apply to it),
	 * and nothing at all when that page has none.
	 * It takes no attributes, so it can never show another page's FAQs.
	 */
	public function render_shortcode() {
		$context = $this->current_page_context();
		if ( ! $context ) {
			return '';
		}
		list( $type, $id ) = $context;
		$faqs              = $this->get_page_faqs( $id, $type );
		if ( ! $faqs ) {
			return '';
		}

		// Needed when the shortcode sits in a template where the normal enqueue did not run.
		$this->enqueue_front_assets();

		ob_start();
		$this->render_faqs( $faqs, $type . ':' . $id, $this->get_heading( $id, $type ) );
		return (string) ob_get_clean();
	}

	/* ---------------------------------------------------------------------
	 * The "Custom FAQ" block (block editor)
	 * ------------------------------------------------------------------ */

	/**
	 * Registers the block. Its editor is assets/block-editor.js (plain JavaScript, no build step); the front end
	 * is printed by render_block(), which uses the same render_faqs() as everything else in this plugin, so the
	 * design (Dropdown or Plain), colours, Additional CSS and FAQ schema are exactly the same.
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'cpf-block-editor',
			plugins_url( 'assets/block-editor.js', __FILE__ ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-data', 'wp-core-data' ),
			self::VERSION,
			true
		);
		wp_add_inline_script(
			'cpf-block-editor',
			'window.cpfFaqBlock = ' . wp_json_encode(
				array(
					'schemaEnabled' => CPF_Settings::schema_enabled(), // Enable FAQ Schema Off: the block's schema switch is hidden.
					'maxRows'       => self::MAX_ROWS,
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
		wp_register_style( 'cpf-block-editor', plugins_url( 'assets/block-editor.css', __FILE__ ), array(), self::VERSION );

		$blank = array();
		foreach ( array( 'f1', 'f2', 'f3' ) as $key ) {
			$blank[] = array(
				'id'     => $key,
				'q'      => '',
				'a'      => '',
				'img'    => 0,
				'hidden' => false,
			);
		}

		register_block_type(
			self::BLOCK_NAME,
			array(
				'api_version'     => 3,
				'title'           => __( 'Custom FAQ', 'custom-product-faq' ),
				'description'     => __( 'Questions and answers with an optional image, shown with the design, colours and schema of the Custom FAQ plugin.', 'custom-product-faq' ),
				'category'        => 'widgets',
				'icon'            => 'editor-help',
				'keywords'        => array( 'faq', 'questions', 'answers', 'accordion', 'schema' ),
				'attributes'      => array(
					'heading' => array(
						'type'    => 'string',
						'default' => '',
					),
					'schema'  => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'faqs'    => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'object' ),
						'default' => $blank,
					),
				),
				'editor_script'   => 'cpf-block-editor',
				'editor_style'    => 'cpf-block-editor',
				'render_callback' => array( $this, 'render_block' ),
			)
		);
	}

	/**
	 * Front end of the block: hidden FAQs (the eye icon) are skipped, the rest goes to render_standalone().
	 */
	public function render_block( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$rows       = array();
		if ( isset( $attributes['faqs'] ) && is_array( $attributes['faqs'] ) ) {
			foreach ( $attributes['faqs'] as $row ) {
				if ( is_array( $row ) && empty( $row['hidden'] ) ) {
					$rows[] = $row;
				}
			}
		}
		return $this->render_standalone(
			'block',
			$rows,
			isset( $attributes['heading'] ) ? $attributes['heading'] : '',
			! ( isset( $attributes['schema'] ) && false === $attributes['schema'] )
		);
	}

	/**
	 * Prints FAQs that were typed into an editor (the block of the block editor or the Elementor widget) and
	 * returns the HTML. It is the same render_faqs() as everywhere else, so the design (Dropdown or Plain),
	 * colours, Additional CSS, images and FAQ schema are exactly the same.
	 *
	 * Everything is cleaned again here with the same rules as the product and category editors
	 * (sanitize_submitted(): a question and an answer are both needed, the image must be an image of the
	 * Media Library, at most MAX_ROWS).
	 *
	 * @param string $origin    'block' or 'elementor'.
	 * @param array  $rows      array( array( 'q' => , 'a' => , 'img' => ) ... ).
	 * @param string $heading   Heading of the section ('' = the default).
	 * @param bool   $schema_on The "FAQ schema markup" switch of this block or widget.
	 */
	public function render_standalone( $origin, $rows, $heading = '', $schema_on = true ) {
		if ( is_feed() ) {
			return '';
		}
		$origin = ( 'elementor' === $origin ) ? 'elementor' : 'block';
		$faqs   = $this->sanitize_submitted( is_array( $rows ) ? $rows : array() );
		if ( ! $faqs ) {
			return '';
		}

		$heading = is_string( $heading ) ? trim( sanitize_text_field( $heading ) ) : '';
		$source  = $origin . ':' . ( ++$this->block_count );
		if ( ! $schema_on ) {
			$this->block_schema_off[ $source ] = true;
		}

		// Needed because the normal enqueue only runs for product and category pages.
		$this->enqueue_front_assets();

		ob_start();
		$this->render_faqs( $faqs, $source, $heading, 'cpf-faqs--' . $origin );
		return (string) ob_get_clean();
	}

	/** The colours and the Additional CSS, for a preview that cannot use wp_add_inline_style() (the Elementor editor). */
	public function standalone_preview_css() {
		$css   = CPF_Settings::inline_css();
		$extra = CPF_Settings::additional_css();
		if ( '' !== $extra ) {
			$css .= "\n" . $extra;
		}
		return $css;
	}

	/* ---------------------------------------------------------------------
	 * The "Custom FAQ" widget (Elementor)
	 * ------------------------------------------------------------------ */

	/**
	 * Registers the widget with Elementor 3.5 or newer. Its class extends an Elementor class, so the file is
	 * only loaded here, when Elementor is there. It prints through render_standalone().
	 */
	public function register_elementor_widget( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}
		// Registered early so the widget can declare them (the Elementor editor preview loads the declared ones).
		wp_register_style( 'cpf-front', plugins_url( 'assets/front.css', CPF_PLUGIN_FILE ), array(), self::VERSION );
		wp_register_script( 'cpf-front', plugins_url( 'assets/front.js', CPF_PLUGIN_FILE ), array(), self::VERSION, true );

		require_once __DIR__ . '/includes/class-cpf-elementor-widget.php';
		$widgets_manager->register( new CPF_Elementor_FAQ_Widget() );
	}

	/* ---------------------------------------------------------------------
	 * Custom templates (page builders): which automatic FAQs are switched off
	 * ------------------------------------------------------------------ */

	/**
	 * May the automatic FAQ be shown right now? Used by the product page sections (After Tab Group and
	 * Custom Section) and the category page section.
	 *
	 * It is switched off when a page-builder template (Elementor, ShopLentor,
	 * ShopEngine ...) is designing the page, so nothing is injected into that
	 * design; the shortcode still works there. With the theme's own templates
	 * nothing changes. The "FAQs" tab of Inside Tab Group is the exception, see tab_display_allowed().
	 *
	 * Filter `cpf_faq_auto_display( $show, $location, $custom_template_detected )`
	 * lets a snippet force it on or off. $location is 'product_tab' or 'category_section'.
	 */
	private function auto_display_allowed( $location ) {
		$custom = $this->custom_template_active( $location );
		return (bool) apply_filters( 'cpf_faq_auto_display', ! $custom, $location, $custom );
	}

	/**
	 * May the "FAQs" tab (Product Page FAQ Placement = Inside Tab Group) be added?
	 *
	 * Yes, also when a page-builder template designs the product page: its "Product Data Tabs"
	 * widget prints WooCommerce's own tab group, and the FAQs tab belongs in it. The same filter
	 * `cpf_faq_auto_display( $show, 'product_tab', $custom_template_detected )` can still switch it off.
	 */
	private function tab_display_allowed() {
		$custom = $this->custom_template_active( 'product_tab' );
		return (bool) apply_filters( 'cpf_faq_auto_display', true, 'product_tab', $custom );
	}

	private function custom_template_active( $location ) {
		$is_tab = ( 'product_tab' === $location );

		// 1. ShopEngine says one of its templates is being displayed.
		foreach ( $is_tab ? array( 'single' ) : array( 'archive', 'shop' ) as $type ) {
			if ( ! empty( $this->builder_templates[ $type ] ) ) {
				return true;
			}
		}

		// 2. Elementor Pro Theme Builder has a template for this page.
		if ( $this->elementor_pro_has_template( $is_tab ? 'single' : 'archive' ) ) {
			return true;
		}

		// 3. This code is being run from inside a page-builder plugin (its widget or template).
		return $this->called_from_builder();
	}

	private function elementor_pro_has_template( $location ) {
		if ( ! class_exists( 'ElementorPro\Modules\ThemeBuilder\Module' ) ) {
			return false;
		}
		try {
			$module  = \ElementorPro\Modules\ThemeBuilder\Module::instance();
			$manager = ( is_object( $module ) && method_exists( $module, 'get_conditions_manager' ) ) ? $module->get_conditions_manager() : null;
			if ( ! is_object( $manager ) || ! method_exists( $manager, 'get_documents_for_location' ) ) {
				return false;
			}
			$documents = $manager->get_documents_for_location( $location );
			return ! empty( $documents );
		} catch ( \Throwable $e ) {
			return false; // When unsure, behave as before.
		}
	}

	/**
	 * True when a page-builder plugin is on the call stack, i.e. its widget or template
	 * is the one asking for the FAQ. WooCommerce and the theme are not builders.
	 */
	private function called_from_builder() {
		$slugs = apply_filters(
			'cpf_faq_builder_plugins',
			array(
				'elementor',
				'elementor-pro',
				'woolentor-addons', // ShopLentor (formerly WooLentor).
				'woolentor-addons-pro',
				'shopengine',
				'shopengine-pro',
				'bb-plugin',
				'bb-theme-builder',
				'beaver-builder-lite-version',
				'oxygen',
				'js_composer',
				'divi-builder',
			)
		);
		if ( ! is_array( $slugs ) || ! $slugs ) {
			return false;
		}

		$base = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		$dirs = array();
		foreach ( $slugs as $slug ) {
			$slug = trim( (string) $slug, '/' );
			if ( '' !== $slug ) {
				$dirs[] = $base . $slug . '/';
			}
		}

		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		foreach ( $frames as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = wp_normalize_path( $frame['file'] );
			foreach ( $dirs as $dir ) {
				if ( 0 === strpos( $file, $dir ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Settings > Product Page FAQ Placement = "Inside Tab Group": an "FAQs" tab in the product tab group.
	 * Its priority is the Product Page FAQ Placement Priority (default 21: after Description (10) and
	 * Additional information (20), before Reviews (30)).
	 */
	public function add_front_tab( $tabs ) {
		if ( 'tab' !== CPF_Settings::get( 'product_placement' ) ) {
			return $tabs;
		}
		$id = $this->current_product_id();
		if ( ! $id || ! $this->get_page_faqs( $id, 'post' ) || ! $this->tab_display_allowed() ) {
			return $tabs;
		}
		$tabs['cpf_faqs'] = array(
			'title'    => apply_filters( 'cpf_faq_tab_title', __( 'FAQs', 'custom-product-faq' ) ),
			'priority' => (int) CPF_Settings::get( 'product_priority' ),
			'callback' => array( $this, 'render_product_tab' ),
		);
		return $tabs;
	}

	/**
	 * Settings > Product Page FAQ Placement = "After Tab Group" or "Custom Section": the FAQs are not a tab but
	 * a section of their own on the product page, printed at the Product Page FAQ Placement Priority.
	 *
	 * WooCommerce prints the tab group, Upsells and Related products on woocommerce_after_single_product_summary
	 * (10, 15 and 20). For "Custom Section" the hook typed in Settings > Custom Section Hook is used instead
	 * (empty = that same default), for a theme that prints its Description and Reviews sections somewhere else.
	 * Filter `cpf_faq_product_section_hook( $hook, $placement )` has the last word, for a code snippet.
	 */
	public function hook_product_faqs() {
		$placement = CPF_Settings::get( 'product_placement' );
		if ( 'tab' === $placement || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$hook = CPF_Settings::DEFAULT_SECTION_HOOK;
		if ( 'custom' === $placement && '' !== CPF_Settings::get( 'custom_hook' ) ) {
			$hook = CPF_Settings::get( 'custom_hook' );
		}
		$hook = apply_filters( 'cpf_faq_product_section_hook', $hook, $placement );
		if ( ! is_string( $hook ) || '' === $hook ) {
			return;
		}
		add_action( $hook, array( $this, 'render_product_section' ), (int) CPF_Settings::get( 'product_priority' ) );
	}

	public function render_product_section() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		// The product of this page. Not the global $product: after Related products it can be a related product.
		$id = (int) get_queried_object_id();
		if ( ! $id ) {
			$id = $this->current_product_id();
		}
		if ( ! $id ) {
			return;
		}
		$faqs = $this->get_page_faqs( $id, 'post' );
		if ( ! $faqs || ! $this->auto_display_allowed( 'product_tab' ) ) {
			return;
		}
		ob_start();
		$this->render_faqs( $faqs, 'post:' . $id, $this->get_heading( $id, 'post' ), 'cpf-faqs--section' );
		$html = (string) ob_get_clean();
		if ( '' !== trim( $html ) ) {
			// The wrapper holds the space above (padding, so floats or collapsing margins cannot eat it) and below.
			echo '<div class="cpf-faqs-section-wrap">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped inside render_faqs().
		}
	}

	public function render_product_tab() {
		$id = $this->current_product_id();
		$this->render_faqs( $this->get_page_faqs( $id, 'post' ), 'post:' . $id, $this->get_heading( $id, 'post' ) );
	}

	private function current_product_id() {
		global $product;
		if ( $product instanceof WC_Product ) {
			return $product->get_id();
		}
		return (int) get_the_ID();
	}

	/**
	 * Attach the category FAQ section right after wherever the category
	 * description is printed. Runs late (template_redirect) so that a snippet or
	 * theme that moved the description below the product list has already
	 * re-hooked it.
	 */
	public function hook_category_faqs() {
		if ( ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
			return;
		}
		list( $hook, $priority ) = $this->find_faq_location();
		add_action( $hook, array( $this, 'render_category_faqs' ), $priority );
	}

	/**
	 * Work out [hook, priority] for the category FAQ section.
	 *
	 * Settings > Product Category Page FAQ Placement = "After Product List" uses the end of the product
	 * loop. "Custom Section" uses the hook typed in Product Category Custom Section Hook (priority 10 unless a
	 * Placement Priority is set; with the hook empty it is the same as "After Product List"). The default,
	 * "After Category Description", works as follows:
	 *
	 * It follows WooCommerce's description callback wherever it is hooked now,
	 * and goes one priority after it, unless a Product Category Page FAQ Placement Priority
	 * is set in the settings (then that number is used on the same hook). If that callback is not hooked anywhere
	 * (the theme prints the description itself), it falls back to the end of
	 * the product loop, after pagination.
	 */
	private function find_faq_location() {
		global $wp_filter;

		// Settings > Product Category Page FAQ Placement = "After Product List": below the products and their
		// page numbers (pagination is printed at priority 10 on this hook).
		if ( 'after_products' === CPF_Settings::get( 'category_placement' ) ) {
			return $this->finish_faq_location( array( 'woocommerce_after_shop_loop', 11 ) );
		}

		// Settings > Product Category Page FAQ Placement = "Custom Section": the hook typed in the settings.
		if ( 'custom' === CPF_Settings::get( 'category_placement' ) ) {
			$typed = CPF_Settings::get( 'category_custom_hook' );
			if ( '' === $typed ) {
				return $this->finish_faq_location( array( CPF_Settings::DEFAULT_CATEGORY_SECTION_HOOK, 11 ) );
			}
			return $this->finish_faq_location( array( $typed, 10 ) );
		}

		$found = array();
		if ( is_array( $wp_filter ) ) {
			foreach ( $wp_filter as $hook => $hook_obj ) {
				if ( ! is_object( $hook_obj ) || empty( $hook_obj->callbacks ) ) {
					continue;
				}
				foreach ( $hook_obj->callbacks as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						if ( isset( $callback['function'] ) && 'woocommerce_taxonomy_archive_description' === $callback['function'] ) {
							$found[] = array( (string) $hook, (int) $priority );
						}
					}
				}
			}
		}

		// Prefer a moved location over the untouched default one.
		$target = null;
		foreach ( $found as $location ) {
			if ( 'woocommerce_archive_description' !== $location[0] ) {
				$target = $location;
				break;
			}
		}
		if ( ! $target && $found ) {
			$target = $found[0];
		}

		if ( $target ) {
			$location = array( $target[0], $target[1] + 1 );
			if ( 'woocommerce_after_shop_loop' === $location[0] ) {
				// Pagination is printed at priority 10 on this hook.
				$location[1] = max( $location[1], 11 );
			}
		} else {
			$location = array( 'woocommerce_after_shop_loop', 100 );
		}

		return $this->finish_faq_location( $location );
	}

	/**
	 * Last step for [hook, priority]: Settings > Product Category Page FAQ Placement Priority
	 * (empty = Auto, keep the priority worked out above), then the `cpf_faq_category_location` filter.
	 */
	private function finish_faq_location( $location ) {
		$chosen = CPF_Settings::get( 'category_priority' );
		if ( '' !== $chosen && is_numeric( $chosen ) ) {
			$location[1] = (int) $chosen;
		}

		$filtered = apply_filters( 'cpf_faq_category_location', $location );
		if ( is_array( $filtered ) && 2 === count( $filtered ) ) {
			$location = array( (string) reset( $filtered ), (int) end( $filtered ) );
		}
		return $location;
	}

	/**
	 * FAQ section for a category page (first page only).
	 */
	/** The category section is printed once per page, even if a typed hook fires more than once. */
	private $category_rendered = false;

	public function render_category_faqs() {
		if ( $this->category_rendered || ! function_exists( 'is_product_category' ) || ! is_product_category() || 0 !== absint( get_query_var( 'paged' ) ) ) {
			return;
		}
		$term = get_queried_object();
		if ( ! $term instanceof WP_Term ) {
			return;
		}
		$faqs = $this->get_page_faqs( $term->term_id, 'term' );
		if ( ! $faqs || ! $this->auto_display_allowed( 'category_section' ) ) {
			return;
		}
		$this->category_rendered = true;
		$this->render_faqs( $faqs, 'term:' . $term->term_id, $this->get_heading( $term->term_id, 'term' ) );
	}

	private function render_faqs( $faqs, $source, $custom_heading = '', $extra_class = '' ) {
		if ( empty( $faqs ) ) {
			return;
		}
		// Schema is built only from what is actually printed on the page, and only
		// when it is switched on for this product / category.
		// "Enable FAQ Schema" (Settings > General) Off: nothing is collected at all.
		if ( CPF_Settings::schema_enabled() && $this->schema_enabled_for_source( $source ) ) {
			$this->schema_items[ $source ] = $faqs;
		}

		$default = ( '' !== (string) $custom_heading ) ? (string) $custom_heading : __( 'FAQs', 'custom-product-faq' );
		$heading = apply_filters( 'cpf_faq_heading', $default, $source );

		$class = ( 0 === strpos( $source, 'term:' ) ) ? 'cpf-faqs cpf-faqs--category' : 'cpf-faqs cpf-faqs--product';
		if ( CPF_Settings::get( 'section_bg' ) ) {
			$class .= ' cpf-has-bg'; // Gives the section some inner spacing so the colour does not hug the items.
		}
		if ( $extra_class ) {
			$class .= ' ' . $extra_class; // "cpf-faqs--section": a product page section of its own (not a tab).
		}
		$plain = CPF_Settings::is_plain(); // Plain design: question and answer always shown, no chevron.
		if ( $plain ) {
			$class .= ' cpf-faqs--plain';
		}
		echo '<section class="' . esc_attr( $class ) . '">';
		if ( $heading ) {
			echo '<h2 class="cpf-faqs-title">' . esc_html( $heading ) . '</h2>';
		}
		foreach ( $faqs as $faq ) {
			if ( $plain ) {
				echo '<div class="cpf-faq cpf-faq--plain">';
				echo '<div class="cpf-faq-head"><h3 class="cpf-faq-q">' . esc_html( $faq['q'] ) . '</h3></div>';
				echo '<div class="cpf-faq-a">' . wp_kses_post( wpautop( $faq['a'] ) ) . $this->image_html( $faq, $source ) . '</div>';
				echo '</div>';
				continue;
			}
			echo '<details class="cpf-faq">';
			echo '<summary><h3 class="cpf-faq-q">' . esc_html( $faq['q'] ) . '</h3></summary>';
			echo '<div class="cpf-faq-a">' . wp_kses_post( wpautop( $faq['a'] ) ) . $this->image_html( $faq, $source ) . '</div>';
			echo '</details>';
		}
		echo '</section>';
	}

	/**
	 * The optional image of a FAQ, shown under its answer. '' (nothing at all) when the FAQ has no image
	 * or the image is no longer in the Media Library. The image is not part of the FAQPage schema (text only).
	 */
	private function image_html( $faq, $source ) {
		$id = isset( $faq['img'] ) ? absint( $faq['img'] ) : 0;
		if ( ! $id ) {
			return '';
		}
		$size  = apply_filters( 'cpf_faq_image_size', 'large', $faq, $source );
		$image = wp_get_attachment_image( $id, $size, false, array( 'class' => 'cpf-faq-img-el' ) );
		return $image ? '<div class="cpf-faq-img">' . $image . '</div>' : '';
	}

	/* ---------------------------------------------------------------------
	 * FAQPage schema (JSON-LD)
	 * ------------------------------------------------------------------ */

	public function print_schema() {
		if ( ! CPF_Settings::schema_enabled() ) {
			return; // Settings > General > Enable FAQ Schema is Off: this plugin adds no schema anywhere.
		}
		if ( empty( $this->schema_items ) || ! apply_filters( 'cpf_faq_enable_schema', true ) ) {
			return;
		}
		$entities = array();
		foreach ( $this->schema_items as $faqs ) {
			foreach ( $faqs as $faq ) {
				if ( isset( $faq['schema'] ) && false === $faq['schema'] ) {
					continue; // A Global FAQ whose Schema switch is Off is shown but not added to the schema.
				}
				$entities[] = array(
					'@type'          => 'Question',
					'name'           => $faq['q'],
					'acceptedAnswer' => array(
						'@type' => 'Answer',
						'text'  => $this->schema_answer( $faq['a'] ),
					),
				);
			}
		}
		if ( ! $entities ) {
			return;
		}
		$data = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => $entities,
		);
		echo "\n" . '<script type="application/ld+json">'
			. wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP )
			. '</script>' . "\n";
	}

	/**
	 * Answer HTML limited to the tags Google's FAQ documentation allows.
	 */
	private function schema_answer( $answer ) {
		$allowed = array(
			'h1'     => array(),
			'h2'     => array(),
			'h3'     => array(),
			'h4'     => array(),
			'h5'     => array(),
			'h6'     => array(),
			'br'     => array(),
			'ol'     => array(),
			'ul'     => array(),
			'li'     => array(),
			'p'      => array(),
			'div'    => array(),
			'b'      => array(),
			'strong' => array(),
			'i'      => array(),
			'em'     => array(),
			'a'      => array( 'href' => array() ),
		);
		$text = trim( wp_kses( wpautop( $answer ), $allowed ) );
		return preg_replace( '/>\s+</', '><', $text );
	}
}

add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'WooCommerce' ) ) {
			CPF_Custom_Product_FAQ::init();
			CPF_Settings::init();
			CPF_Global_FAQs::init();
		}
	}
);
