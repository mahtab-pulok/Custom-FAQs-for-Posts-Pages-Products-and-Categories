<?php
/**
 * The "Custom FAQ" widget for Elementor (Elementor 3.5 or newer).
 *
 * This file is only loaded by CPF_Custom_Product_FAQ::register_elementor_widget(), when Elementor is active,
 * because the class extends an Elementor class.
 *
 * The widget has no look of its own, so the design (Dropdown or Plain), colours, Additional CSS, images and
 * FAQ schema come from Settings > Custom FAQ. It has two sources:
 * - "Write your FAQs here": printed through CPF_Custom_Product_FAQ::render_standalone(), the same code as the block
 *   of the block editor;
 * - "This page have FAQs in the backend": printed with render_shortcode(), the code of the shortcode, so it shows the FAQs of
 *   the product or category being viewed and can never show another page's FAQs.
 */

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Repeater;
use Elementor\Widget_Base;

class CPF_Elementor_FAQ_Widget extends Widget_Base {

	public function get_name() {
		return 'cpf_faq';
	}

	public function get_title() {
		return __( 'Custom FAQ', 'custom-product-faq' );
	}

	public function get_icon() {
		return 'eicon-accordion';
	}

	public function get_categories() {
		return array( 'general' );
	}

	public function get_keywords() {
		return array( 'faq', 'questions', 'answers', 'accordion', 'schema' );
	}

	/** Registered by CPF_Custom_Product_FAQ::register_elementor_widget(). The editor preview loads these. */
	public function get_style_depends() {
		return array( 'cpf-front' );
	}

	public function get_script_depends() {
		return array( 'cpf-front' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'cpf_content',
			array(
				'label' => __( 'FAQs', 'custom-product-faq' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'source',
			array(
				'label'       => __( 'Choose', 'custom-product-faq' ),
				'type'        => Controls_Manager::SELECT,
				'label_block' => true,
				'default'     => 'custom',
				'options'     => array(
					'custom' => __( 'Write your FAQs here', 'custom-product-faq' ),
					'page'   => __( 'This page have FAQs in the backend (product or product category)', 'custom-product-faq' ),
				),
			)
		);

		$this->add_control(
			'cpf_page_note',
			array(
				'type'            => Controls_Manager::RAW_HTML,
				'raw'             => esc_html__( 'Shows the FAQs saved for the product or product category being viewed (for a product, the Global FAQs that apply to it too), exactly like the shortcode, and nothing when there are none. Its heading and schema switch are set in the product or category editor. Use it in a Single Product or Product Archive template. The editor preview may be empty: check the live page.', 'custom-product-faq' ),
				'content_classes' => 'elementor-descriptor',
				'condition'       => array( 'source' => 'page' ),
			)
		);

		$this->add_control(
			'heading',
			array(
				'label'       => __( 'FAQ section heading (H2)', 'custom-product-faq' ),
				'type'        => Controls_Manager::TEXT,
				'label_block' => true,
				'placeholder' => __( 'FAQs', 'custom-product-faq' ),
				'description' => __( 'Leave empty to use "FAQs".', 'custom-product-faq' ),
				'condition'   => array( 'source' => 'custom' ),
			)
		);

		$repeater = new Repeater();
		$repeater->add_control(
			'question',
			array(
				'label'       => __( 'Question', 'custom-product-faq' ),
				'type'        => Controls_Manager::TEXT,
				'label_block' => true,
				'placeholder' => __( 'Question...', 'custom-product-faq' ),
			)
		);
		$repeater->add_control(
			'answer',
			array(
				'label' => __( 'Answer', 'custom-product-faq' ),
				'type'  => Controls_Manager::WYSIWYG,
			)
		);
		$repeater->add_control(
			'image',
			array(
				'label'       => __( 'Image (optional)', 'custom-product-faq' ),
				'type'        => Controls_Manager::MEDIA,
				'media_types' => array( 'image' ),
				'description' => __( 'Shown under the answer. It is not part of the schema.', 'custom-product-faq' ),
			)
		);
		$repeater->add_control(
			'show',
			array(
				'label'        => __( 'Show on the site', 'custom-product-faq' ),
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'custom-product-faq' ),
				'label_off'    => __( 'No', 'custom-product-faq' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$blank = array(
			'question' => '',
			'answer'   => '',
			'show'     => 'yes',
		);
		$this->add_control(
			'items',
			array(
				'label'       => __( 'Questions and answers', 'custom-product-faq' ),
				'type'        => Controls_Manager::REPEATER,
				'fields'      => $repeater->get_controls(),
				'default'     => array( $blank, $blank, $blank ),
				'title_field' => '{{{ question || "..." }}}',
				'condition'   => array( 'source' => 'custom' ),
			)
		);

		// Enable FAQ Schema Off in Settings > Custom FAQ: no schema anywhere, so the switch is not shown.
		if ( CPF_Settings::schema_enabled() ) {
			$this->add_control(
				'schema',
				array(
					'label'        => __( 'FAQ schema markup', 'custom-product-faq' ),
					'type'         => Controls_Manager::SWITCHER,
					'label_on'     => __( 'On', 'custom-product-faq' ),
					'label_off'    => __( 'Off', 'custom-product-faq' ),
					'return_value' => 'yes',
					'default'      => 'yes',
					'separator'    => 'before',
					'condition'    => array( 'source' => 'custom' ),
					'description'  => __( 'On: the FAQs of this widget are added to the FAQPage schema of the page. Off: no schema for this widget (the FAQs are still shown).', 'custom-product-faq' ),
				)
			);
		}

		$this->add_control(
			'cpf_note',
			array(
				'type'            => Controls_Manager::RAW_HTML,
				'raw'             => sprintf(
					/* translators: %s: link to the plugin settings */
					esc_html__( 'A FAQ needs both a question and an answer, otherwise it is not shown. The design (Dropdown or Plain), colours and Additional CSS come from %s.', 'custom-product-faq' ),
					'<a href="' . esc_url( CPF_Settings::page_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Settings > Custom FAQ', 'custom-product-faq' ) . '</a>'
				),
				'content_classes' => 'elementor-descriptor',
				'separator'       => 'before',
			)
		);

		$this->end_controls_section();
	}

	protected function render() {
		$settings = $this->get_settings_for_display();

		$plugin = CPF_Custom_Product_FAQ::init();

		if ( isset( $settings['source'] ) && 'page' === $settings['source'] ) {
			$page = true;
			$html = $plugin->render_shortcode(); // The shortcode's own code: this page's FAQs, never another page's.
		} else {
			$page = false;
			$rows = array();
			if ( ! empty( $settings['items'] ) && is_array( $settings['items'] ) ) {
				foreach ( $settings['items'] as $item ) {
					if ( ! is_array( $item ) || ( isset( $item['show'] ) && 'yes' !== $item['show'] ) ) {
						continue; // A FAQ switched off with "Show on the site".
					}
					$rows[] = array(
						'q'   => isset( $item['question'] ) ? $item['question'] : '',
						'a'   => isset( $item['answer'] ) ? $item['answer'] : '',
						'img' => ( isset( $item['image']['id'] ) && is_numeric( $item['image']['id'] ) ) ? absint( $item['image']['id'] ) : 0,
					);
				}
			}
			$heading   = isset( $settings['heading'] ) ? $settings['heading'] : '';
			$schema_on = ! isset( $settings['schema'] ) || 'yes' === $settings['schema'];
			$html      = $plugin->render_standalone( 'elementor', $rows, $heading, $schema_on );
		}

		$editing = false;
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance ) ) {
			$instance = \Elementor\Plugin::$instance;
			$editing  = ( isset( $instance->editor ) && $instance->editor->is_edit_mode() )
				|| ( isset( $instance->preview ) && $instance->preview->is_preview_mode() );
		}

		if ( '' === $html ) {
			if ( $editing ) {
				$message = $page
					? __( 'Custom FAQ: no FAQs to show for this page here. On a product or product category page it shows that page\'s own FAQs.', 'custom-product-faq' )
					: __( 'Custom FAQ: add at least one question and its answer in the panel. A FAQ needs both.', 'custom-product-faq' );
				echo '<div style="padding:20px;border:1px dashed #c3c4c7;text-align:center;color:#757575;">' . esc_html( $message ) . '</div>';
			}
			return;
		}

		if ( $editing ) {
			// Styles added with wp_add_inline_style() while a widget is rendered by the editor do not reach the preview.
			// The CSS has no "<" (the colours are checked hex values, the Additional CSS is stripped), so it cannot close the tag.
			echo '<style>' . $plugin->standalone_preview_css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped inside render_faqs().
	}
}
