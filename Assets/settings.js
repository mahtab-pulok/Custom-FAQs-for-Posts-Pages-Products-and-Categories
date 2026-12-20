/* Custom Product FAQ - settings page: colour pickers, live preview, copy button */
( function ( $ ) {
	'use strict';

	function isHex( value ) {
		return /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test( value );
	}

	function val( selector ) {
		return $.trim( $( selector ).val() || '' );
	}

	function updatePreview() {
		var $preview = $( '.cpf-preview-section' ); // One sample per design; only the chosen one is visible.
		if ( ! $preview.length ) {
			return;
		}
		var section = val( '#cpf_section_bg' );
		var question = val( '#cpf_question_bg' );
		var answer = val( '#cpf_answer_bg' );

		$preview.css( 'background-color', isHex( section ) ? section : '' ).toggleClass( 'cpf-has-bg', isHex( section ) );
		$preview.find( '.cpf-faq > summary, .cpf-faq > .cpf-faq-head' ).css( 'background-color', isHex( question ) ? question : '' );
		$preview.find( '.cpf-faq > .cpf-faq-a' ).css( 'background-color', isHex( answer ) ? answer : '' );
	}

	function updateDesign() {
		var design = $( '#cpf_design' ).val();
		$( '.cpf-preview-section' ).each( function () {
			$( this ).toggle( $( this ).data( 'design' ) === design );
		} );
	}

	function updatePriorityHint() {
		var placement = $( '#cpf_product_placement' ).val();
		$( '#cpf-custom-hook-row' ).toggle( 'custom' === placement ); // The hook field is only for Custom Section.
		$( '.cpf-priority-hint' ).each( function () {
			$( this ).toggle( $( this ).data( 'placement' ) === placement );
		} );
	}

	function updateCategoryHint() {
		var placement = $( '#cpf_category_placement' ).val();
		$( '#cpf-category-custom-hook-row' ).toggle( 'custom' === placement ); // The hook field is only for Custom Section.
		$( '.cpf-cat-priority-hint' ).each( function () {
			$( this ).toggle( $( this ).data( 'placement' ) === placement );
		} );
	}

	function later() {
		// Let the colour picker write its value into the input first.
		setTimeout( updatePreview, 0 );
	}

	function initColourFields() {
		var $fields = $( '.cpf-color-field' );
		if ( ! $fields.length ) {
			return;
		}
		if ( $.fn.wpColorPicker ) {
			try {
				$fields.wpColorPicker( { change: later, clear: later } );
			} catch ( e ) {
				// Without the picker the fields still work as plain hex inputs.
			}
		}
		$fields.on( 'input change keyup', later );
		updatePreview();
	}

	function copyShortcode( event ) {
		event.preventDefault();
		var $button = $( this );
		var $input = $( $button.data( 'target' ) );
		var original = $button.data( 'label' ) || $button.text();
		$button.data( 'label', original );

		function done() {
			$button.text( $button.data( 'copied' ) || 'Copied!' );
			setTimeout( function () {
				$button.text( original );
			}, 1500 );
		}

		function fallback() {
			$input.trigger( 'focus' ).trigger( 'select' );
			try {
				if ( document.execCommand( 'copy' ) ) {
					done();
				}
			} catch ( e ) {
				// The text is selected, so the user can still press Ctrl/Cmd+C.
			}
		}

		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( $input.val() ).then( done, fallback );
		} else {
			fallback();
		}
	}

	$( function () {
		initColourFields();
		$( '#cpf_design' ).on( 'change', updateDesign );
		updateDesign();
		$( '#cpf_product_placement' ).on( 'change', updatePriorityHint );
		updatePriorityHint();
		$( '#cpf_category_placement' ).on( 'change', updateCategoryHint );
		updateCategoryHint();
		$( document ).on( 'click', '.cpf-copy', copyShortcode );
		$( document ).on( 'focus click', '#cpf-shortcode', function () {
			this.select();
		} );
	} );
} )( jQuery );
