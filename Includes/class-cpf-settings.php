<?php
/**
 * Settings page: Settings > Custom FAQ (tabs: General, Global FAQs, Additional CSS, Shortcode, Info).
 *
 * @package custom-product-faq
 */

defined( 'ABSPATH' ) || exit;

final class CPF_Settings {

	const OPTION     = 'cpf_settings';
	const GROUP      = 'cpf_settings_group';
	const MENU_SLUG  = 'cpf-settings';
	const CAPABILITY = 'manage_options';
	const PARENT     = 'options-general.php'; // The Settings menu of WordPress.

	// Additional CSS tab: its own option (so saving General never touches it), settings group and tab slug.
	const CSS_OPTION = 'cpf_additional_css';
	const CSS_GROUP  = 'cpf_additional_css_group';
	const CSS_TAB    = 'additional-css';
	const CSS_MAX    = 50000; // Characters.

	/** @var string|false Hook suffix of the settings page (set when the menu is added). */
	private static $hook = false;

	/** @var array|null Per-request cache of the saved colours. */
	private static $options = null;

	public static function init() {
		// Late priority, so the item lands at the end of the Settings submenu (after the other additions).
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CPF_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/* ---------------------------------------------------------------------
	 * Saved colours
	 * ------------------------------------------------------------------ */

	/**
	 * The three colour settings: key => label and help text.
	 */
	public static function colour_fields() {
		return array(
			'section_bg'  => array(
				'label' => __( 'FAQ section background colour', 'custom-product-faq' ),
				'help'  => __( 'Background of the whole FAQ section. Empty = none.', 'custom-product-faq' ),
			),
			'question_bg' => array(
				'label' => __( 'Question background colour', 'custom-product-faq' ),
				'help'  => __( 'Background of each question bar. Empty = white.', 'custom-product-faq' ),
			),
			'answer_bg'   => array(
				'label' => __( 'Answer background colour', 'custom-product-faq' ),
				'help'  => __( 'Background of each opened answer. Empty = white.', 'custom-product-faq' ),
			),
		);
	}

	/**
	 * The FAQ design types: value => label. "dropdown" is the original accordion (chevron, opens and closes),
	 * "plain" shows every question and answer open, without a chevron.
	 */
	public static function design_choices() {
		return array(
			'dropdown' => __( 'Dropdown', 'custom-product-faq' ),
			'plain'    => __( 'Plain', 'custom-product-faq' ),
		);
	}

	private static function clean_design( $value ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return array_key_exists( $value, self::design_choices() ) ? $value : 'dropdown';
	}

	/**
	 * Where the FAQs go on a product page: value => label.
	 * "tab"        : a tab inside WooCommerce's tab group (the original behaviour).
	 * "after_tabs" : its own section after the tab group.
	 * "custom"     : its own section for product pages that have no tab group; the priority puts it after Description, Additional information or Reviews.
	 */
	public static function placement_choices() {
		return array(
			'tab'        => __( 'Inside Tab Group', 'custom-product-faq' ),
			'after_tabs' => __( 'After Tab Group', 'custom-product-faq' ),
			'custom'     => __( 'Custom Section', 'custom-product-faq' ),
		);
	}

	const DEFAULT_PRIORITY = 21;

	/** Where WooCommerce prints the tab group, Upsells and Related products; the default hook of the product page sections. */
	const DEFAULT_SECTION_HOOK = 'woocommerce_after_single_product_summary';

	/** Where WooCommerce ends the product list; the default hook of the category page Custom Section. */
	const DEFAULT_CATEGORY_SECTION_HOOK = 'woocommerce_after_shop_loop';

	/** Hook name typed in Custom Section Hook: letters, numbers, _ and - only. Empty means the default hook. */
	private static function clean_hook( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		return substr( preg_replace( '/[^A-Za-z0-9_\-]/', '', $value ), 0, 100 );
	}

	/**
	 * Where the FAQs go on a product category page: value => label.
	 * "after_description" : right after the category description (the original behaviour).
	 * "after_products"    : below the product list and its page numbers.
	 * "custom"            : its own section on a hook you type (empty hook = same place as "after_products").
	 */
	public static function category_placement_choices() {
		return array(
			'after_description' => __( 'After Category Description', 'custom-product-faq' ),
			'after_products'    => __( 'After Product List', 'custom-product-faq' ),
			'custom'            => __( 'Custom Section', 'custom-product-faq' ),
		);
	}

	private static function clean_category_placement( $value ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return array_key_exists( $value, self::category_placement_choices() ) ? $value : 'after_description';
	}

	private static function clean_placement( $value ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return array_key_exists( $value, self::placement_choices() ) ? $value : 'tab';
	}

	/** Whole number 0-999; an empty or invalid value falls back to the default (21). */
	private static function clean_priority( $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
			return self::DEFAULT_PRIORITY;
		}
		return max( 0, min( 999, (int) round( (float) $value ) ) );
	}

	/** Category page priority: a whole number 0-999, or '' for Auto (right after the category description). */
	private static function clean_category_priority( $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
			return '';
		}
		return max( 0, min( 999, (int) round( (float) $value ) ) );
	}

	/** True when the FAQs are shown in the Plain design. */
	public static function is_plain() {
		return 'plain' === self::get( 'design' );
	}

	/**
	 * The "Enable FAQ Schema" switch: 'off' only when it was saved as off (0, '0', false or 'off'); anything else,
	 * including nothing saved yet or a damaged value, is 'on' (the default).
	 */
	private static function clean_schema_switch( $value ) {
		if ( false === $value || 0 === $value || '0' === $value || ( is_string( $value ) && 'off' === strtolower( trim( $value ) ) ) ) {
			return 'off';
		}
		return 'on';
	}

	/**
	 * Is FAQ schema enabled for the whole plugin? On unless switched off in Settings > General > Enable FAQ Schema.
	 * Off means no schema anywhere and no "FAQ schema markup" option on the Global FAQ, product and category edit pages.
	 */
	public static function schema_enabled() {
		return 'off' !== self::get( 'schema' );
	}

	/**
	 * Saved settings as array( key => value ): the colours ('#hex' or '', anything that is not a valid hex colour is '')
	 * 'design' ('dropdown' or 'plain'; 'dropdown' when nothing was saved yet) and 'schema' ('on' or 'off'; 'on' when nothing was saved yet).
	 */
	public static function get_options() {
		if ( null !== self::$options ) {
			return self::$options;
		}
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$out = array();
		foreach ( array_keys( self::colour_fields() ) as $key ) {
			$out[ $key ] = self::clean_colour( isset( $saved[ $key ] ) ? $saved[ $key ] : '' );
		}
		$out['design']           = self::clean_design( isset( $saved['design'] ) ? $saved['design'] : 'dropdown' );
		$out['product_placement'] = self::clean_placement( isset( $saved['product_placement'] ) ? $saved['product_placement'] : 'tab' );
		$out['product_priority']  = self::clean_priority( isset( $saved['product_priority'] ) ? $saved['product_priority'] : self::DEFAULT_PRIORITY );
		$out['custom_hook']       = self::clean_hook( isset( $saved['custom_hook'] ) ? $saved['custom_hook'] : '' );
		$out['category_custom_hook'] = self::clean_hook( isset( $saved['category_custom_hook'] ) ? $saved['category_custom_hook'] : '' );
		$out['category_placement'] = self::clean_category_placement( isset( $saved['category_placement'] ) ? $saved['category_placement'] : 'after_description' );
		$out['category_priority'] = self::clean_category_priority( isset( $saved['category_priority'] ) ? $saved['category_priority'] : '' );
		$out['schema']            = self::clean_schema_switch( isset( $saved['schema'] ) ? $saved['schema'] : 'on' );
		self::$options = $out;
		return $out;
	}

	public static function get( $key ) {
		$options = self::get_options();
		return isset( $options[ $key ] ) ? $options[ $key ] : '';
	}

	private static function clean_colour( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$colour = sanitize_hex_color( trim( $value ) );
		return $colour ? $colour : '';
	}

	/**
	 * Sanitize callback for register_setting().
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( array_keys( self::colour_fields() ) as $key ) {
			$out[ $key ] = self::clean_colour( isset( $input[ $key ] ) ? $input[ $key ] : '' );
		}
		$out['design']            = self::clean_design( isset( $input['design'] ) ? $input['design'] : 'dropdown' );
		$out['product_placement'] = self::clean_placement( isset( $input['product_placement'] ) ? $input['product_placement'] : 'tab' );
		$out['product_priority']  = self::clean_priority( isset( $input['product_priority'] ) ? $input['product_priority'] : self::DEFAULT_PRIORITY );
		$out['custom_hook']       = self::clean_hook( isset( $input['custom_hook'] ) ? $input['custom_hook'] : '' );
		$out['category_custom_hook'] = self::clean_hook( isset( $input['category_custom_hook'] ) ? $input['category_custom_hook'] : '' );
		$out['category_placement'] = self::clean_category_placement( isset( $input['category_placement'] ) ? $input['category_placement'] : 'after_description' );
		$out['category_priority'] = self::clean_category_priority( isset( $input['category_priority'] ) ? $input['category_priority'] : '' );
		$out['schema']            = self::clean_schema_switch( isset( $input['schema'] ) ? $input['schema'] : 'on' );
		self::$options = null;
		return $out;
	}

	/**
	 * CSS for the saved colours ('' when none is set). Colours are validated hex values.
	 */
	public static function inline_css() {
		$o   = self::get_options();
		$css = '';
		if ( $o['section_bg'] ) {
			$css .= '.cpf-faqs{background-color:' . $o['section_bg'] . ';}';
		}
		if ( $o['question_bg'] ) {
			// "summary" is the question bar of the Dropdown design, ".cpf-faq-head" the one of the Plain design.
			$css .= '.cpf-faqs .cpf-faq>summary,.cpf-faqs .cpf-faq>.cpf-faq-head{background-color:' . $o['question_bg'] . ';}';
		}
		if ( $o['answer_bg'] ) {
			$css .= '.cpf-faqs .cpf-faq>.cpf-faq-a{background-color:' . $o['answer_bg'] . ';}';
		}
		return $css;
	}

	/* ---------------------------------------------------------------------
	 * Menu, registration, assets
	 * ------------------------------------------------------------------ */

	/**
	 * Admin URL of the settings page (optionally a given tab).
	 */
	public static function page_url( $tab = '' ) {
		$url = self::PARENT . '?page=' . self::MENU_SLUG;
		if ( $tab ) {
			$url .= '&tab=' . $tab;
		}
		return admin_url( $url );
	}

	public static function add_menu() {
		// A sub-item of the WordPress Settings menu (not a menu of its own).
		self::$hook = add_submenu_page(
			self::PARENT,
			__( 'Custom FAQs for Posts, Pages, Products & Categories', 'custom-product-faq' ),
			__( 'Custom FAQ', 'custom-product-faq' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
		register_setting(
			self::CSS_GROUP,
			self::CSS_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_css' ),
				'default'           => '',
			)
		);
	}

	/**
	 * Sanitize callback of the Additional CSS box: plain CSS only. No HTML tags and no "<" at all, so nothing
	 * typed here can close the <style> tag it is printed in; at most CSS_MAX characters.
	 */
	public static function sanitize_css( $input ) {
		if ( ! is_string( $input ) ) {
			return '';
		}
		$css = str_replace( "\0", '', $input );
		$css = wp_strip_all_tags( $css );
		$css = str_replace( '<', '', $css );
		$css = str_replace( array( "\r\n", "\r" ), "\n", $css );
		$css = function_exists( 'mb_substr' ) ? mb_substr( $css, 0, self::CSS_MAX ) : substr( $css, 0, self::CSS_MAX );
		return trim( $css );
	}

	/** The saved Additional CSS ('' when empty). Cleaned again here, so a value written any other way is safe too. */
	public static function additional_css() {
		$css = get_option( self::CSS_OPTION, '' );
		if ( ! is_string( $css ) || '' === trim( $css ) ) {
			return '';
		}
		return trim( str_replace( '<', '', wp_strip_all_tags( $css ) ) );
	}

	public static function action_links( $links ) {
		$link = '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'custom-product-faq' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}

	public static function enqueue( $hook ) {
		if ( ! self::$hook || $hook !== self::$hook ) {
			return;
		}
		// The heading block at the top of the tabs (Global FAQs, Additional CSS, Shortcode): the same on every tab.
		wp_enqueue_style( 'cpf-tab-head', plugins_url( 'assets/tab-head.css', CPF_PLUGIN_FILE ), array(), CPF_Custom_Product_FAQ::VERSION );
		if ( CPF_Global_FAQs::TAB === self::current_tab() ) {
			CPF_Global_FAQs::enqueue_assets(); // This tab needs none of the colour picker / preview assets.
			return;
		}
		if ( self::CSS_TAB === self::current_tab() ) {
			return; // A plain textarea and a table: no extra assets.
		}
		$ver = CPF_Custom_Product_FAQ::VERSION;

		wp_enqueue_style( 'wp-color-picker' );
		// The preview uses the real front-end accordion styles and script.
		wp_enqueue_style( 'cpf-front', plugins_url( 'assets/front.css', CPF_PLUGIN_FILE ), array(), $ver );
		wp_enqueue_style( 'cpf-settings', plugins_url( 'assets/settings.css', CPF_PLUGIN_FILE ), array( 'cpf-front' ), $ver );
		wp_enqueue_script( 'cpf-front', plugins_url( 'assets/front.js', CPF_PLUGIN_FILE ), array(), $ver, true );
		wp_enqueue_script( 'cpf-settings', plugins_url( 'assets/settings.js', CPF_PLUGIN_FILE ), array( 'jquery', 'wp-color-picker' ), $ver, true );
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	private static function tabs() {
		return array(
			'general'            => __( 'General', 'custom-product-faq' ),
			CPF_Global_FAQs::TAB => __( 'Global FAQs', 'custom-product-faq' ),
			self::CSS_TAB        => __( 'Additional CSS', 'custom-product-faq' ),
			'shortcode'          => __( 'Shortcode', 'custom-product-faq' ),
			'info'               => __( 'Info', 'custom-product-faq' ),
		);
	}

	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to show.
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'general';
	}

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$current = self::current_tab();
		?>
		<div class="wrap cpf-settings-wrap">
			<h1><?php esc_html_e( 'Custom FAQs for Posts, Pages, Products & Categories', 'custom-product-faq' ); ?></h1>
			<?php // No settings_errors() here: pages under the Settings menu get "Settings saved." printed by WordPress itself (options-head.php), so a second call would show it twice. ?>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Settings tabs', 'custom-product-faq' ); ?>">
				<?php foreach ( self::tabs() as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::page_url( $slug ) ); ?>" class="nav-tab<?php echo ( $slug === $current ) ? ' nav-tab-active' : ''; ?>"<?php echo ( $slug === $current ) ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="cpf-tab-content cpf-tab-<?php echo esc_attr( $current ); ?>">
				<?php
				if ( 'shortcode' === $current ) {
					self::render_shortcode_tab();
				} elseif ( 'info' === $current ) {
					self::render_info_tab();
				} elseif ( CPF_Global_FAQs::TAB === $current ) {
					CPF_Global_FAQs::render_tab();
				} elseif ( self::CSS_TAB === $current ) {
					self::render_css_tab();
				} else {
					self::render_general_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/* ----- General ----- */

	private static function render_general_tab() {
		$values = self::get_options();
		?>
		<div class="cpf-tab-head">
			<h2><?php esc_html_e( 'General', 'custom-product-faq' ); ?></h2>
			<p class="cpf-tab-sub"><?php esc_html_e( 'FAQ schema, design, placement and colours. Changes show on the front end after you save.', 'custom-product-faq' ); ?></p>
		</div>

		<form method="post" action="options.php">
			<?php settings_fields( self::GROUP ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="cpf_schema"><?php esc_html_e( 'Enable FAQ Schema', 'custom-product-faq' ); ?></label></th>
					<td>
						<div class="cpf-schema-field">
							<input type="hidden" name="<?php echo esc_attr( self::OPTION . '[schema]' ); ?>" value="0" />
							<label class="cpf-switch" for="cpf_schema">
								<input type="checkbox" id="cpf_schema" name="<?php echo esc_attr( self::OPTION . '[schema]' ); ?>" value="1"<?php checked( 'off' !== $values['schema'] ); ?> />
								<span class="cpf-switch-track" aria-hidden="true"></span>
								<span class="cpf-switch-text">
									<strong class="cpf-on"><?php esc_html_e( 'On', 'custom-product-faq' ); ?></strong>
									<strong class="cpf-off"><?php esc_html_e( 'Off', 'custom-product-faq' ); ?></strong>
								</span>
							</label>
							<p class="description"><?php esc_html_e( 'On: adds FAQ schema and shows the "FAQ schema markup" option on edit pages. Off: no schema, and the option is hidden.', 'custom-product-faq' ); ?></p>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cpf_design"><?php esc_html_e( 'FAQ design type', 'custom-product-faq' ); ?></label></th>
					<td>
						<select id="cpf_design" name="<?php echo esc_attr( self::OPTION . '[design]' ); ?>">
							<?php foreach ( self::design_choices() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $values['design'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Dropdown: answers open and close. Plain: all answers are always shown.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cpf_product_placement"><?php esc_html_e( 'Product Page FAQ Placement', 'custom-product-faq' ); ?></label></th>
					<td>
						<select id="cpf_product_placement" name="<?php echo esc_attr( self::OPTION . '[product_placement]' ); ?>">
							<?php foreach ( self::placement_choices() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $values['product_placement'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Inside Tab Group: an "FAQs" tab. After Tab Group: a section below the tabs. Custom Section: a section on a hook you choose.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr id="cpf-custom-hook-row"<?php echo ( 'custom' === $values['product_placement'] ) ? '' : ' style="display:none;"'; ?>>
					<th scope="row"><label for="cpf_custom_hook"><?php esc_html_e( 'Custom Section Hook', 'custom-product-faq' ); ?></label></th>
					<td>
						<input type="text" id="cpf_custom_hook" class="regular-text code" maxlength="100" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( self::DEFAULT_SECTION_HOOK ); ?>" name="<?php echo esc_attr( self::OPTION . '[custom_hook]' ); ?>" value="<?php echo esc_attr( $values['custom_hook'] ); ?>">
						<p class="description"><?php esc_html_e( 'The hook where your theme prints its product page sections. Empty = woocommerce_after_single_product_summary.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cpf_product_priority"><?php esc_html_e( 'Product Page FAQ Placement Priority', 'custom-product-faq' ); ?></label></th>
					<td>
						<input type="number" id="cpf_product_priority" class="small-text" min="0" max="999" step="1" name="<?php echo esc_attr( self::OPTION . '[product_priority]' ); ?>" value="<?php echo esc_attr( $values['product_priority'] ); ?>">
						<p class="description"><?php esc_html_e( 'A smaller number comes first. Default: 21.', 'custom-product-faq' ); ?></p>
						<p class="description cpf-priority-hint" data-placement="tab"<?php echo ( 'tab' === $values['product_placement'] ) ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Tab priority: Description 10, Additional information 20, Reviews 30. 21 puts FAQs before Reviews.', 'custom-product-faq' ); ?></p>
						<p class="description cpf-priority-hint" data-placement="after_tabs"<?php echo ( 'after_tabs' === $values['product_placement'] ) ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Tab group is 10, Upsells 15, Related products 20. 11 puts FAQs right below the tabs.', 'custom-product-faq' ); ?></p>
						<p class="description cpf-priority-hint" data-placement="custom"<?php echo ( 'custom' === $values['product_placement'] ) ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'The order among your theme\'s sections. Change the number until it sits where you want.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cpf_category_placement"><?php esc_html_e( 'Product Category Page FAQ Placement', 'custom-product-faq' ); ?></label></th>
					<td>
						<select id="cpf_category_placement" name="<?php echo esc_attr( self::OPTION . '[category_placement]' ); ?>">
							<?php foreach ( self::category_placement_choices() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $values['category_placement'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'After Category Description: above the products. After Product List: below them. Custom Section: on your hook. First page only.', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr id="cpf-category-custom-hook-row"<?php echo ( 'custom' === $values['category_placement'] ) ? '' : ' style="display:none;"'; ?>>
					<th scope="row"><label for="cpf_category_custom_hook"><?php esc_html_e( 'Product Category Custom Section Hook', 'custom-product-faq' ); ?></label></th>
					<td>
						<input type="text" id="cpf_category_custom_hook" class="regular-text code" maxlength="100" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( self::DEFAULT_CATEGORY_SECTION_HOOK ); ?>" name="<?php echo esc_attr( self::OPTION . '[category_custom_hook]' ); ?>" value="<?php echo esc_attr( $values['category_custom_hook'] ); ?>">
						<p class="description"><?php esc_html_e( 'The hook where your theme prints its category page sections. Empty = woocommerce_after_shop_loop (below the product list).', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cpf_category_priority"><?php esc_html_e( 'Product Category Page FAQ Placement Priority', 'custom-product-faq' ); ?></label></th>
					<td>
						<input type="number" id="cpf_category_priority" class="small-text" min="0" max="999" step="1" placeholder="<?php esc_attr_e( 'Auto', 'custom-product-faq' ); ?>" name="<?php echo esc_attr( self::OPTION . '[category_priority]' ); ?>" value="<?php echo esc_attr( $values['category_priority'] ); ?>">
						<p class="description"><?php esc_html_e( 'Empty (Auto) = the normal position. A smaller number comes first.', 'custom-product-faq' ); ?></p>
						<p class="description cpf-cat-priority-hint" data-placement="after_description"<?php echo ( 'after_description' === $values['category_placement'] ) ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Auto = right after the description. The description is 10: 9 goes before it, 11 right after.', 'custom-product-faq' ); ?></p>
						<p class="description cpf-cat-priority-hint" data-placement="after_products"<?php echo ( 'after_products' === $values['category_placement'] ) ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Auto = below the products and page numbers. The page numbers are 10: 9 or less goes above them.', 'custom-product-faq' ); ?></p>
						<p class="description cpf-cat-priority-hint" data-placement="custom"<?php echo ( 'custom' === $values['category_placement'] ) ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Auto = priority 10 on your hook (below the product list if the hook is empty).', 'custom-product-faq' ); ?></p>
					</td>
				</tr>
				<?php foreach ( self::colour_fields() as $key => $field ) : ?>
					<tr>
						<th scope="row"><label for="cpf_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field['label'] ); ?></label></th>
						<td>
							<input type="text" class="cpf-color-field" id="cpf_<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( self::OPTION . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $values[ $key ] ); ?>" maxlength="7" />
							<p class="description"><?php echo esc_html( $field['help'] ); ?></p>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button(); ?>
		</form>

		<div class="cpf-preview-wrap">
			<h3><?php esc_html_e( 'Live preview', 'custom-product-faq' ); ?></h3>
			<p class="description"><?php esc_html_e( 'A sample. It updates as you change the design and colours.', 'custom-product-faq' ); ?></p>
			<section class="cpf-faqs cpf-faqs--product cpf-preview-section<?php echo $values['section_bg'] ? ' cpf-has-bg' : ''; ?>" id="cpf-preview" data-design="dropdown"<?php echo ( 'dropdown' === $values['design'] ) ? '' : ' style="display:none;"'; ?>>
				<h2 class="cpf-faqs-title"><?php esc_html_e( 'FAQs', 'custom-product-faq' ); ?></h2>
				<details class="cpf-faq" open>
					<summary><h3 class="cpf-faq-q"><?php esc_html_e( 'How long does delivery take?', 'custom-product-faq' ); ?></h3></summary>
					<div class="cpf-faq-a"><p><?php esc_html_e( 'Delivery usually takes 2-3 working days.', 'custom-product-faq' ); ?></p></div>
				</details>
				<details class="cpf-faq">
					<summary><h3 class="cpf-faq-q"><?php esc_html_e( 'Is the product original?', 'custom-product-faq' ); ?></h3></summary>
					<div class="cpf-faq-a"><p><?php esc_html_e( 'Yes, every product is 100% genuine.', 'custom-product-faq' ); ?></p></div>
				</details>
			</section>
			<section class="cpf-faqs cpf-faqs--product cpf-faqs--plain cpf-preview-section<?php echo $values['section_bg'] ? ' cpf-has-bg' : ''; ?>" id="cpf-preview-plain" data-design="plain"<?php echo ( 'plain' === $values['design'] ) ? '' : ' style="display:none;"'; ?>>
				<h2 class="cpf-faqs-title"><?php esc_html_e( 'FAQs', 'custom-product-faq' ); ?></h2>
				<div class="cpf-faq cpf-faq--plain">
					<div class="cpf-faq-head"><h3 class="cpf-faq-q"><?php esc_html_e( 'How long does delivery take?', 'custom-product-faq' ); ?></h3></div>
					<div class="cpf-faq-a"><p><?php esc_html_e( 'Delivery usually takes 2-3 working days.', 'custom-product-faq' ); ?></p></div>
				</div>
				<div class="cpf-faq cpf-faq--plain">
					<div class="cpf-faq-head"><h3 class="cpf-faq-q"><?php esc_html_e( 'Is the product original?', 'custom-product-faq' ); ?></h3></div>
					<div class="cpf-faq-a"><p><?php esc_html_e( 'Yes, every product is 100% genuine.', 'custom-product-faq' ); ?></p></div>
				</div>
			</section>
		</div>
		<?php
	}

	/* ----- Additional CSS ----- */

	/**
	 * The classes the front end uses: group title => list of array( selector, what it is ).
	 */
	private static function css_class_reference() {
		return array(
			__( 'The section around all the FAQs of a page', 'custom-product-faq' ) => array(
				array( '.cpf-faqs', __( 'The section that holds the heading and all the questions. It is on every FAQ section, whatever the placement (the shortcode too).', 'custom-product-faq' ) ),
				array( '.cpf-faqs--product', __( 'Added to the FAQs of a product.', 'custom-product-faq' ) ),
				array( '.cpf-faqs--category', __( 'Added to the FAQ section of a product category page (the box with a border).', 'custom-product-faq' ) ),
				array( '.cpf-faqs--block', __( 'Added to the FAQs printed by the Custom FAQ block of the block editor.', 'custom-product-faq' ) ),
				array( '.cpf-faqs--elementor', __( 'Added to the FAQs printed by the Custom FAQ widget of Elementor.', 'custom-product-faq' ) ),
				array( '.cpf-faqs--section', __( 'Added to product page FAQs that are a section of their own (After Tab Group or Custom Section), not a tab.', 'custom-product-faq' ) ),
				array( '.cpf-faqs-section-wrap', __( 'A div around that section. It holds the space above (padding-top) and below (margin-bottom) it.', 'custom-product-faq' ) ),
				array( '.cpf-faqs--plain', __( 'Added when FAQ design type is Plain.', 'custom-product-faq' ) ),
				array( '.cpf-has-bg', __( 'Added when a Section background colour is set in the General tab.', 'custom-product-faq' ) ),
				array( '.cpf-faqs-title', __( 'The H2 heading above the questions.', 'custom-product-faq' ) ),
			),
			__( 'One question and its answer', 'custom-product-faq' ) => array(
				array( '.cpf-faq', __( 'One question with its answer: border, background and the space between items. A details element in the Dropdown design, a div in the Plain design.', 'custom-product-faq' ) ),
				array( '.cpf-faq--plain', __( 'The same item in the Plain design.', 'custom-product-faq' ) ),
				array( '.cpf-faq > summary', __( 'Dropdown design: the question bar you click (padding, font size, text colour, background).', 'custom-product-faq' ) ),
				array( '.cpf-faq > .cpf-faq-head', __( 'Plain design: the question bar.', 'custom-product-faq' ) ),
				array( '.cpf-faq-q', __( 'The H3 inside the question bar that holds the question text.', 'custom-product-faq' ) ),
				array( '.cpf-faq-a', __( 'The answer box (padding, background). The answer itself can hold paragraphs, links and lists.', 'custom-product-faq' ) ),
				array( '.cpf-faq-img', __( 'The box under the answer text that holds the FAQ\'s optional image (only there when the FAQ has an image). The picture itself is .cpf-faq-img > img.', 'custom-product-faq' ) ),
			),
			__( 'Dropdown design only', 'custom-product-faq' ) => array(
				array( '.cpf-faq > summary::before', __( 'The chevron. It is drawn with a border: border-color is its colour, width and height its size, left its place.', 'custom-product-faq' ) ),
				array( '.cpf-faq[open]', __( 'An item that is open. .cpf-faq[open] > summary is its question bar (the one with the line under it).', 'custom-product-faq' ) ),
				array( '.cpf-closing', __( 'Added by the script for a moment while an item closes.', 'custom-product-faq' ) ),
			),
			__( 'Product page tab (added by WooCommerce; your theme may style it differently)', 'custom-product-faq' ) => array(
				array( '.cpf_faqs_tab', __( 'The tab button in the tab list (Inside Tab Group).', 'custom-product-faq' ) ),
				array( '#tab-cpf_faqs', __( 'The tab panel that holds the FAQs. It also has the class .woocommerce-Tabs-panel--cpf_faqs.', 'custom-product-faq' ) ),
			),
		);
	}

	private static function render_css_tab() {
		$css = self::additional_css();
		?>
		<div class="cpf-tab-head">
			<h2><?php esc_html_e( 'Additional CSS', 'custom-product-faq' ); ?></h2>
			<p class="cpf-tab-sub"><?php esc_html_e( 'Write your own CSS here to change how the FAQs look on your site. It is added after the plugin\'s own styles, on every page that shows FAQs (the shortcode too). Plain CSS only, no HTML tags. The preview in the General tab does not use it.', 'custom-product-faq' ); ?></p>
		</div>

		<form method="post" action="options.php">
			<?php settings_fields( self::CSS_GROUP ); ?>
			<label for="cpf_additional_css" class="screen-reader-text"><?php esc_html_e( 'Additional CSS', 'custom-product-faq' ); ?></label>
			<textarea id="cpf_additional_css" name="<?php echo esc_attr( self::CSS_OPTION ); ?>" class="large-text code" rows="16" maxlength="<?php echo esc_attr( self::CSS_MAX ); ?>" spellcheck="false" autocomplete="off" autocapitalize="off" autocorrect="off" placeholder="<?php echo esc_attr( ".cpf-faqs .cpf-faq > summary {\n\tfont-size: 20px;\n}" ); ?>"><?php echo esc_textarea( $css ); ?></textarea>
			<?php submit_button(); ?>
		</form>

		<hr>
		<h2><?php esc_html_e( 'CSS classes used by this plugin', 'custom-product-faq' ); ?></h2>
		<p><?php esc_html_e( 'Use these in the box above. Your CSS is loaded after the plugin\'s, so a selector of the same strength wins. If a rule does not apply, make the selector stronger (for example start it with .cpf-faqs) or add !important. The three colours from the General tab are set with strong selectors, so use the same selector or !important to override them.', 'custom-product-faq' ); ?></p>

		<?php foreach ( self::css_class_reference() as $group => $rows ) : ?>
			<h3><?php echo esc_html( $group ); ?></h3>
			<div style="overflow-x:auto;">
				<table class="widefat striped" style="max-width:900px;">
					<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td style="width:34%;"><code><?php echo esc_html( $row[0] ); ?></code></td>
							<td><?php echo esc_html( $row[1] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endforeach; ?>

		<h3><?php esc_html_e( 'Examples', 'custom-product-faq' ); ?></h3>
		<p><?php esc_html_e( 'The plugin switches to its phone spacing at 768px: @media (max-width: 768px) { ... }. Copy any of these into the box and press Save Changes.', 'custom-product-faq' ); ?></p>
		<pre style="background:#fff;border:1px solid #c3c4c7;padding:12px;overflow:auto;max-width:900px;">/* Bigger question text (both designs) */
.cpf-faqs .cpf-faq > summary,
.cpf-faqs .cpf-faq > .cpf-faq-head {
	font-size: 20px;
}

/* Rounded corners */
.cpf-faqs .cpf-faq {
	border-radius: 8px;
	overflow: hidden;
}

/* Hide the FAQs heading */
.cpf-faqs-title {
	display: none;
}

/* Blue chevron (Dropdown design) */
.cpf-faq > summary::before {
	border-color: #0073aa;
}</pre>
		<?php
	}

	/* ----- Shortcode ----- */

	private static function render_shortcode_tab() {
		$shortcode = '[' . CPF_Custom_Product_FAQ::SHORTCODE_TAG . ']';
		?>
		<div class="cpf-tab-head">
			<h2><?php esc_html_e( 'Shortcode', 'custom-product-faq' ); ?></h2>
			<p class="cpf-tab-sub"><?php esc_html_e( 'Paste this shortcode into Elementor, ShopLentor, ShopEngine or any other page builder (use its Shortcode widget) to show the FAQs.', 'custom-product-faq' ); ?></p>
		</div>

		<div class="cpf-shortcode-box">
			<input type="text" id="cpf-shortcode" class="code" readonly="readonly" value="<?php echo esc_attr( $shortcode ); ?>" aria-label="<?php esc_attr_e( 'Plugin shortcode', 'custom-product-faq' ); ?>" />
			<button type="button" class="button button-primary cpf-copy" data-target="#cpf-shortcode" data-copied="<?php esc_attr_e( 'Copied!', 'custom-product-faq' ); ?>"><?php esc_html_e( 'Copy', 'custom-product-faq' ); ?></button>
		</div>

		<h3><?php esc_html_e( 'How it works', 'custom-product-faq' ); ?></h3>
		<ul class="cpf-list">
			<li><?php esc_html_e( 'It shows only the FAQs of the page where you place it: the product or product category being viewed. On a product or category page that includes the Global FAQs that apply to that page.', 'custom-product-faq' ); ?></li>
			<li><?php esc_html_e( 'If that page has no FAQs, nothing is shown at all.', 'custom-product-faq' ); ?></li>
			<li><?php esc_html_e( 'It takes no attributes, so it can never show another page\'s FAQs.', 'custom-product-faq' ); ?></li>
			<li><?php esc_html_e( 'The same heading, colours, accordion design and schema On/Off switch of that page are used.', 'custom-product-faq' ); ?></li>
			<li><?php esc_html_e( 'Use it inside your custom Single Product or Product Archive template. Normal WordPress pages and posts have no FAQs to show.', 'custom-product-faq' ); ?></li>
		</ul>
		<?php
	}

	/* ----- Info ----- */

	private static function render_info_tab() {
		$features = array(
			array( __( 'FAQs for each product', 'custom-product-faq' ), __( 'A "Custom FAQ" tab in the product editor (Product data box), right after Attributes. Add, remove and drag to reorder question and answer pairs. Answers allow basic HTML such as links, bold text and lists. FAQs saved here belong to that product only. For one FAQ shared by many products, use Global FAQs.', 'custom-product-faq' ) ),
			array( __( 'FAQs for each product category', 'custom-product-faq' ), __( 'An FAQs section on the product category edit screen, saved for that category only.', 'custom-product-faq' ) ),
			array( __( 'FAQs on the product page', 'custom-product-faq' ), __( 'Shown only for products that have FAQs. In the General tab, Product Page FAQ Placement chooses where: Inside Tab Group (a new "FAQs" tab, priority 21 by default, so right after Additional information and before Reviews), After Tab Group (its own section below the tab group) or Custom Section (its own section for product pages without a tab group; the Custom Section Hook field sets the hook it is printed on). Product Page FAQ Placement Priority moves it earlier or later for all three.', 'custom-product-faq' ) ),
			array( __( 'FAQs on category pages', 'custom-product-faq' ), __( 'In the General tab, Product Category Page FAQ Placement chooses After Category Description, After Product List or Custom Section (a hook you type in Product Category Custom Section Hook), and Product Category Page FAQ Placement Priority moves the section earlier or later (empty = Auto).', 'custom-product-faq' ) ),
			array( __( 'Additional CSS', 'custom-product-faq' ), __( 'The Additional CSS tab has a box for your own CSS to change the look of the FAQs on the front end, a Save button, and a list of the CSS classes this plugin uses.', 'custom-product-faq' ) ),
			array( __( 'Custom FAQ block', 'custom-product-faq' ), __( 'In the block editor, add the "Custom FAQ" block to any post or page: write questions and answers, add an image, hide or reorder them. It is printed with the same design, colours and Additional CSS as the other FAQs, and with FAQ schema unless you switch it off for the block or in General.', 'custom-product-faq' ) ),
			array( __( 'Custom FAQ widget for Elementor', 'custom-product-faq' ), __( 'In Elementor, add the "Custom FAQ" widget (General group). Choose: Write your FAQs here (questions and answers, an image, single FAQs can be switched off), or This page have FAQs in the backend (the saved FAQs of the product or product category being viewed, like the shortcode). It is printed with the same design, colours and Additional CSS as the other FAQs, and with FAQ schema unless you switch it off for the widget or in General.', 'custom-product-faq' ) ),
			array( __( 'FAQ section on the category page', 'custom-product-faq' ), __( 'Shown right after the category description, even when the description is moved below the product list and pagination. Displayed on the first page of the category only.', 'custom-product-faq' ) ),
			array( __( 'Global FAQs', 'custom-product-faq' ), __( 'In the Global FAQs tab you write one question and answer once and show it on many pages. Add them one at a time. Make each one for Products or for Product Categories. For products choose where with Implement (All Products, Product Category, Tags, Brands or individually searched Products) and what to skip with Exclude (the same options, or None); for category pages pick the product categories. Every Global FAQ has its own Schema On/Off switch. Global FAQs appear after a page\'s own FAQs.', 'custom-product-faq' ) ),
			array( __( 'Editable heading', 'custom-product-faq' ), __( 'Every product and category can have its own H2 heading (for example "FAQs" or "Frequently Asked Questions"). Empty means "FAQs".', 'custom-product-faq' ) ),
			array( __( 'Two designs', 'custom-product-faq' ), __( 'In the General tab, FAQ design type lets you choose Dropdown (bordered question bars with a chevron and a smooth open and close) or Plain (every question and answer shown open, with no chevron). Questions are H3 headings. The Dropdown design still works without JavaScript and respects the "reduce motion" setting.', 'custom-product-faq' ) ),
			array( __( 'Colours', 'custom-product-faq' ), __( 'Choose the FAQ section, question and answer background colours in the General tab, with a live preview. They apply to both designs.', 'custom-product-faq' ) ),
			array( __( 'Automatic FAQ schema', 'custom-product-faq' ), __( 'FAQPage structured data (JSON-LD) is generated dynamically, only on pages that show FAQs. Each product and category has its own schema On/Off switch. The Enable FAQ Schema switch in the General tab (On by default) turns the schema off for the whole plugin: when it is Off, no schema is added anywhere and the FAQ schema markup option is hidden on the Global FAQ, product and category edit pages.', 'custom-product-faq' ) ),
			array( __( 'One shortcode', 'custom-product-faq' ), __( 'The shortcode in the Shortcode tab shows the current page\'s own FAQs inside any page builder, and nothing when the page has none.', 'custom-product-faq' ) ),
		);
		$notes    = array(
			array( __( 'Page-builder aware', 'custom-product-faq' ), __( 'When a custom template (Elementor, ShopLentor, ShopEngine and similar) designs your product or category page, the automatic FAQ sections (After Tab Group, Custom Section and the category page section) are not injected into your design. Use the shortcode there. The exception is Inside Tab Group: the FAQs tab still appears inside the template\'s Product Data Tabs widget. Your theme\'s own templates keep all the automatic FAQs.', 'custom-product-faq' ) ),
			array( __( 'Your data stays yours', 'custom-product-faq' ), __( 'FAQs are kept in your own database, the plugin uses no external services, and your FAQs stay saved even if the plugin is deleted.', 'custom-product-faq' ) ),
		);
		$filters  = array(
			'cpf_faq_auto_display'      => __( 'Force the automatic FAQ tab or section on or off.', 'custom-product-faq' ),
			'cpf_faq_builder_plugins'   => __( 'Add more page-builder plugin folders to the detection list.', 'custom-product-faq' ),
			'cpf_faq_heading'           => __( 'Change the heading text by code.', 'custom-product-faq' ),
			'cpf_faq_tab_title'         => __( 'Rename the "FAQs" tab on the product page.', 'custom-product-faq' ),
			'cpf_faq_product_section_hook' => __( 'Change the hook used by After Tab Group and Custom Section (default: woocommerce_after_single_product_summary). It overrides the Custom Section Hook setting.', 'custom-product-faq' ),
			'cpf_faq_enable_schema'     => __( 'Turn the FAQ schema off by code. The Enable FAQ Schema switch in the General tab does the same without code.', 'custom-product-faq' ),
			'cpf_faq_image_size'        => __( 'Change the image size used for a FAQ\'s image (default: large).', 'custom-product-faq' ),
			'cpf_faq_category_location' => __( 'Move the category FAQ section to another hook.', 'custom-product-faq' ),
			'cpf_faq_brand_taxonomy'    => __( 'Use another taxonomy for the Brands option of Global FAQs.', 'custom-product-faq' ),
		);
		?>
		<div class="cpf-info">
			<div class="cpf-tab-head">
				<h2><?php esc_html_e( 'Info', 'custom-product-faq' ); ?></h2>
				<p class="cpf-tab-sub">
					<?php
					/* translators: %s: plugin version */
					echo esc_html( sprintf( __( 'Custom FAQs for Posts, Pages, Products & Categories, version %s. Add FAQs to individual products and product categories, show them as a smooth accordion and mark them up with FAQ schema automatically.', 'custom-product-faq' ), CPF_Custom_Product_FAQ::VERSION ) );
					?>
				</p>
			</div>

			<div class="cpf-info-body">
				<h3 class="cpf-info-title"><?php esc_html_e( 'Core features', 'custom-product-faq' ); ?></h3>
				<div class="cpf-info-grid">
					<?php foreach ( $features as $feature ) : ?>
						<div class="cpf-info-card">
							<h4><?php echo esc_html( $feature[0] ); ?></h4>
							<p><?php echo esc_html( $feature[1] ); ?></p>
						</div>
					<?php endforeach; ?>
				</div>

				<h3 class="cpf-info-title"><?php esc_html_e( 'Important notes', 'custom-product-faq' ); ?></h3>
				<div class="cpf-info-notes">
					<?php foreach ( $notes as $note ) : ?>
						<p><strong><?php echo esc_html( $note[0] ); ?>:</strong> <?php echo esc_html( $note[1] ); ?></p>
					<?php endforeach; ?>
				</div>

				<h3 class="cpf-info-title"><?php esc_html_e( 'For developers', 'custom-product-faq' ); ?></h3>
				<div class="cpf-info-grid">
					<?php foreach ( $filters as $name => $text ) : ?>
						<div class="cpf-info-card">
							<h4><code><?php echo esc_html( $name ); ?></code></h4>
							<p><?php echo esc_html( $text ); ?></p>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
