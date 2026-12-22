/* Custom Product FAQ - the "Custom FAQ" block of the block editor (Gutenberg).
 *
 * Plain JavaScript on WordPress's own globals: there is no build step and no JSX.
 * The block is printed by the server (CPF_Custom_Product_FAQ::render_block), so `save` returns null and
 * the front end uses the same design, colours, Additional CSS and FAQ schema as every other FAQ of the plugin.
 *
 * Each FAQ is saved as { id, q, a, img, hidden }: question (plain text), answer (a little HTML), the
 * Media Library id of an optional image, and `hidden` (eye icon: kept in the editor, not printed). */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var __ = wp.i18n.__;
	var registerBlockType = wp.blocks.registerBlockType;
	var blockEditor = wp.blockEditor;
	var components = wp.components;
	var useSelect = wp.data && wp.data.useSelect;

	var cfg = window.cpfFaqBlock || {};
	var schemaEnabled = false !== cfg.schemaEnabled;
	var maxRows = parseInt( cfg.maxRows, 10 ) || 100;
	var domain = 'custom-product-faq';

	var counter = 0;
	function newId() {
		counter += 1;
		return 'f' + Date.now().toString( 36 ) + counter;
	}
	function blankFaq( id ) {
		return { id: id || newId(), q: '', a: '', img: 0, hidden: false };
	}

	/* The optional image of one FAQ: Add / Change image (Media Library), a small preview and Remove. */
	function ImageControl( props ) {
		var id = props.id ? parseInt( props.id, 10 ) : 0;
		var media = useSelect
			? useSelect(
					function ( select ) {
						return id ? select( 'core' ).getMedia( id ) : null;
					},
					[ id ]
			  )
			: null;
		var url = '';
		if ( media ) {
			var sizes = media.media_details && media.media_details.sizes;
			url = ( sizes && sizes.thumbnail && sizes.thumbnail.source_url ) || media.source_url || '';
		}

		return el(
			blockEditor.MediaUploadCheck,
			null,
			el( blockEditor.MediaUpload, {
				allowedTypes: [ 'image' ],
				value: id || undefined,
				onSelect: function ( picked ) {
					props.onChange( picked && picked.id ? picked.id : 0 );
				},
				render: function ( obj ) {
					return el(
						'div',
						{ className: 'cpf-block-media' },
						id && url ? el( 'img', { className: 'cpf-block-thumb', src: url, alt: '' } ) : null,
						el(
							components.Button,
							{ className: 'cpf-block-btn', onClick: obj.open },
							id ? __( 'Change Image', domain ) : __( 'Add Image', domain )
						),
						id
							? el(
									components.Button,
									{
										className: 'cpf-block-remove-image',
										onClick: function () {
											props.onChange( 0 );
										}
									},
									__( 'Remove image', domain )
							  )
							: null
					);
				}
			} )
		);
	}

	function Edit( props ) {
		var attributes = props.attributes;
		var setAttributes = props.setAttributes;
		var faqs = Array.isArray( attributes.faqs ) ? attributes.faqs : [];
		var infoState = useState( false );
		var showInfo = infoState[ 0 ];
		var setShowInfo = infoState[ 1 ];
		var blockProps = blockEditor.useBlockProps( { className: 'cpf-block' } );

		function save( list ) {
			setAttributes( { faqs: list } );
		}
		function update( index, patch ) {
			save(
				faqs.map( function ( faq, i ) {
					return i === index ? Object.assign( {}, faq, patch ) : faq;
				} )
			);
		}
		function remove( index ) {
			save(
				faqs.filter( function ( faq, i ) {
					return i !== index;
				} )
			);
		}
		function move( index, step ) {
			var target = index + step;
			if ( target < 0 || target >= faqs.length ) {
				return;
			}
			var list = faqs.slice();
			var moved = list.splice( index, 1 )[ 0 ];
			list.splice( target, 0, moved );
			save( list );
		}
		function add() {
			if ( faqs.length >= maxRows ) {
				return;
			}
			save( faqs.concat( [ blankFaq() ] ) );
		}

		function tool( icon, label, onClick, extraClass, disabled ) {
			return el( components.Button, {
				className: 'cpf-block-tool ' + ( extraClass || '' ),
				icon: icon,
				label: label,
				onClick: onClick,
				disabled: !! disabled
			} );
		}

		var cards = faqs.map( function ( faq, index ) {
			var hidden = !! faq.hidden;
			return el(
				'div',
				{ className: 'cpf-block-card' + ( hidden ? ' is-hidden' : '' ), key: faq.id || index },
				el(
					'div',
					{ className: 'cpf-block-tools' },
					tool( 'arrow-up-alt2', __( 'Move up', domain ), function () { move( index, -1 ); }, 'cpf-block-move', 0 === index ),
					tool( 'arrow-down-alt2', __( 'Move down', domain ), function () { move( index, 1 ); }, 'cpf-block-move', index === faqs.length - 1 ),
					tool(
						hidden ? 'hidden' : 'visibility',
						hidden ? __( 'Hidden on the site. Click to show this FAQ', domain ) : __( 'Shown on the site. Click to hide this FAQ', domain ),
						function () { update( index, { hidden: ! hidden } ); },
						'cpf-block-eye'
					),
					tool( 'trash', __( 'Delete this FAQ', domain ), function () { remove( index ); }, 'cpf-block-trash' )
				),
				el( blockEditor.PlainText, {
					className: 'cpf-block-q',
					value: faq.q || '',
					placeholder: __( 'Question...', domain ),
					'aria-label': __( 'Question', domain ),
					onChange: function ( value ) { update( index, { q: value } ); },
					onKeyDown: function ( event ) {
						if ( 'Enter' === event.key ) {
							event.preventDefault(); // One line only.
						}
					}
				} ),
				el( blockEditor.RichText, {
					tagName: 'div',
					className: 'cpf-block-a',
					value: faq.a || '',
					placeholder: __( 'Enter the answer to the question', domain ),
					'aria-label': __( 'Answer', domain ),
					allowedFormats: [ 'core/bold', 'core/italic', 'core/link' ],
					onChange: function ( value ) { update( index, { a: value } ); }
				} ),
				el( ImageControl, {
					id: faq.img,
					onChange: function ( value ) { update( index, { img: value } ); }
				} )
			);
		} );

		return el(
			Fragment,
			null,
			el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __( 'FAQ settings', domain ), initialOpen: true },
					el( components.TextControl, {
						label: __( 'FAQ section heading (H2)', domain ),
						value: attributes.heading || '',
						placeholder: __( 'FAQs', domain ),
						help: __( 'Leave empty to use "FAQs".', domain ),
						onChange: function ( value ) { setAttributes( { heading: value } ); },
						__nextHasNoMarginBottom: true
					} ),
					schemaEnabled
						? el( components.ToggleControl, {
								label: __( 'FAQ schema markup', domain ),
								checked: false !== attributes.schema,
								help: false !== attributes.schema
									? __( 'On: the FAQs of this block are added to the FAQPage schema of the page.', domain )
									: __( 'Off: no schema is added for this block (the FAQs are still shown).', domain ),
								onChange: function ( value ) { setAttributes( { schema: !! value } ); },
								__nextHasNoMarginBottom: true
						  } )
						: null,
					el(
						'p',
						{ className: 'cpf-block-note' },
						__( 'The design (Dropdown or Plain), colours and Additional CSS come from Settings > Custom FAQ.', domain )
					)
				)
			),
			el(
				'div',
				blockProps,
				cards,
				el(
					'div',
					{ className: 'cpf-block-footer' },
					el(
						components.Button,
						{ className: 'cpf-block-btn cpf-block-add', onClick: add, disabled: faqs.length >= maxRows },
						__( 'Add New FAQ', domain )
					),
					el( components.Button, {
						className: 'cpf-block-info',
						icon: 'info',
						label: __( 'About this block', domain ),
						'aria-expanded': showInfo,
						onClick: function () { setShowInfo( ! showInfo ); }
					} )
				),
				showInfo
					? el(
							'div',
							{ className: 'cpf-block-infotext' },
							__( 'A FAQ needs both a question and an answer, otherwise it is not shown on the site. The eye icon hides a FAQ from the site without deleting it. The image goes under the answer and is not part of the schema.', domain )
					  )
					: null
			)
		);
	}

	registerBlockType( 'cpf/faq', {
		apiVersion: 3,
		title: __( 'Custom FAQ', domain ),
		description: __( 'Questions and answers with an optional image, shown with the design, colours and schema of the Custom FAQ plugin.', domain ),
		category: 'widgets',
		icon: 'editor-help',
		keywords: [ 'faq', 'questions', 'answers', 'accordion', 'schema' ],
		attributes: {
			heading: { type: 'string', default: '' },
			schema: { type: 'boolean', default: true },
			faqs: {
				type: 'array',
				items: { type: 'object' },
				default: [ blankFaq( 'f1' ), blankFaq( 'f2' ), blankFaq( 'f3' ) ]
			}
		},
		edit: Edit,
		save: function () {
			return null; // Printed by the server.
		}
	} );
} )( window.wp );
