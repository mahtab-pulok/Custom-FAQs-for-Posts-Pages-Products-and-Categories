/* Custom Product FAQ - the optional image of a FAQ (Add / Change / Remove) in the product editor,
 * the category editor and the Global FAQ form. The chosen Media Library id goes into one hidden input. */
( function () {
	'use strict';

	function setImage( field, id, url ) {
		var input = field.querySelector( '.cpf-img-id' );
		var preview = field.querySelector( '.cpf-img-preview' );
		var pick = field.querySelector( '.cpf-img-pick' );
		if ( ! input || ! preview || ! pick ) {
			return;
		}
		input.value = id ? String( id ) : '';
		preview.innerHTML = '';
		if ( id && url ) {
			var img = document.createElement( 'img' );
			img.src = url;
			img.alt = '';
			preview.appendChild( img );
		}
		field.classList.toggle( 'has-image', !! id ); // An image was chosen even if its preview address is missing: keep it and let it be removed.
		pick.textContent = pick.getAttribute( id ? 'data-change' : 'data-add' ) || pick.textContent;
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		var button = target.closest( '.cpf-img-pick, .cpf-img-remove' );
		if ( ! button ) {
			return;
		}
		var field = button.closest( '.cpf-img-field' );
		if ( ! field ) {
			return;
		}
		event.preventDefault();

		if ( button.classList.contains( 'cpf-img-remove' ) ) {
			setImage( field, '', '' );
			return;
		}
		if ( ! window.wp || ! window.wp.media ) {
			return;
		}

		var input = field.querySelector( '.cpf-img-id' );
		var frame = window.wp.media( {
			title: button.getAttribute( 'data-title' ) || '',
			button: { text: button.getAttribute( 'data-use' ) || '' },
			library: { type: 'image' },
			multiple: false
		} );
		// Open with the current image already ticked.
		frame.on( 'open', function () {
			var current = input ? input.value : '';
			if ( current ) {
				var attachment = window.wp.media.attachment( current );
				attachment.fetch();
				frame.state().get( 'selection' ).add( attachment );
			}
		} );
		frame.on( 'select', function () {
			var chosen = frame.state().get( 'selection' ).first();
			if ( ! chosen ) {
				return;
			}
			var data = chosen.toJSON();
			var url = ( data.sizes && data.sizes.thumbnail && data.sizes.thumbnail.url ) || data.url || '';
			setImage( field, data.id, url );
		} );
		frame.open();
	} );
} )();
