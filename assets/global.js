/* Custom Product FAQ - Global FAQs screen.
 * Implement / Exclude rows: a dropdown, and to its right either a checkbox dropdown with "Select all"
 * (categories, tags, brands) or a product search with chips (any number of products).
 * The chosen ids are kept in ONE hidden comma separated field per row, so even thousands of
 * products fit inside PHP's max_input_vars limit. */
( function () {
	'use strict';

	var cfg = window.cpfGlobal || {};
	var i18n = cfg.i18n || {};

	function fmt( template, number ) {
		return String( template ).replace( '%d', number );
	}

	function all( root, selector ) {
		return Array.prototype.slice.call( root.querySelectorAll( selector ) );
	}

	/* ---- checkbox dropdown (categories, tags, brands) ---- */

	function initMultiSelect( box, notify ) {
		var toggle = box.querySelector( '.cpf-gf-ms-toggle' );
		var panel = box.querySelector( '.cpf-gf-ms-panel' );
		var label = box.querySelector( '.cpf-gf-ms-label' );
		var selectAll = box.querySelector( '.cpf-gf-ms-selectall' );
		var filter = box.querySelector( '.cpf-gf-ms-filter' );
		var items = all( box, '.cpf-gf-ms-item' );
		var boxes = all( box, '.cpf-gf-cb' );

		function visibleBoxes() {
			return boxes.filter( function ( cb ) {
				return ! cb.closest( '.cpf-gf-ms-item' ).hidden;
			} );
		}

		function refresh() {
			var checked = boxes.filter( function ( cb ) {
				return cb.checked;
			} ).length;
			label.textContent = checked ? fmt( i18n.selected || '%d selected', checked ) : toggle.getAttribute( 'data-empty' );
			if ( selectAll ) {
				var visible = visibleBoxes();
				var visibleChecked = visible.filter( function ( cb ) {
					return cb.checked;
				} ).length;
				selectAll.checked = visible.length > 0 && visibleChecked === visible.length;
				selectAll.indeterminate = visibleChecked > 0 && visibleChecked < visible.length;
			}
		}

		function setOpen( open ) {
			panel.hidden = ! open;
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}
		box._cpfClose = function () {
			setOpen( false );
		};

		toggle.addEventListener( 'click', function () {
			setOpen( panel.hidden );
		} );

		panel.addEventListener( 'change', function ( event ) {
			if ( event.target === selectAll ) {
				// "Select all" ticks (or clears) everything that is currently listed.
				visibleBoxes().forEach( function ( cb ) {
					cb.checked = selectAll.checked;
				} );
			}
			refresh();
			notify();
		} );

		if ( filter ) {
			filter.addEventListener( 'input', function () {
				var term = filter.value.trim().toLowerCase();
				items.forEach( function ( item ) {
					var name = item.querySelector( '.cpf-gf-ms-name' ).textContent.toLowerCase();
					item.hidden = term !== '' && name.indexOf( term ) === -1;
				} );
				refresh();
			} );
			filter.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault(); // Enter must not submit the form.
				}
			} );
		}

		box._cpfIds = function () {
			return boxes.filter( function ( cb ) {
				return cb.checked;
			} ).map( function ( cb ) {
				return cb.value;
			} );
		};
		refresh();
	}

	/* ---- product search with chips ---- */

	function initProducts( box, notify ) {
		var input = box.querySelector( '.cpf-gf-psearch' );
		var results = box.querySelector( '.cpf-gf-results' );
		var chips = box.querySelector( '.cpf-gf-chips' );
		var count = box.querySelector( '.cpf-gf-pcount' );
		var timer = null;
		var sequence = 0;

		function ids() {
			return all( chips, 'li' ).map( function ( li ) {
				return li.getAttribute( 'data-id' );
			} );
		}

		function updateCount() {
			var n = ids().length;
			count.textContent = n ? fmt( i18n.productsCount || '%d products selected', n ) : '';
		}

		function hideResults() {
			sequence++; // Ignore any search that is still on its way.
			results.hidden = true;
			results.innerHTML = '';
		}

		function showMessage( text ) {
			results.innerHTML = '';
			var li = document.createElement( 'li' );
			li.className = 'cpf-gf-msg';
			li.textContent = text;
			results.appendChild( li );
			results.hidden = false;
		}

		function addChip( id, text ) {
			if ( ids().indexOf( String( id ) ) !== -1 ) {
				return;
			}
			var li = document.createElement( 'li' );
			li.setAttribute( 'data-id', String( id ) );
			var span = document.createElement( 'span' );
			span.textContent = text;
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'cpf-gf-chip-x';
			button.setAttribute( 'aria-label', i18n.remove || 'Remove' );
			button.textContent = '×';
			li.appendChild( span );
			li.appendChild( button );
			chips.appendChild( li );
			updateCount();
			notify();
		}

		function search( term ) {
			var mine = ++sequence;
			showMessage( i18n.searching || 'Searching…' );
			var url = cfg.ajaxUrl + '?action=' + encodeURIComponent( cfg.action ) + '&nonce=' + encodeURIComponent( cfg.nonce ) + '&term=' + encodeURIComponent( term );
			fetch( url, { credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					if ( mine !== sequence ) {
						return;
					}
					if ( ! json || ! json.success || ! Array.isArray( json.data ) ) {
						showMessage( i18n.error || 'The search failed.' );
						return;
					}
					var chosen = ids();
					var list = json.data.filter( function ( row ) {
						return chosen.indexOf( String( row.id ) ) === -1;
					} );
					if ( ! list.length ) {
						showMessage( i18n.noResults || 'No products found.' );
						return;
					}
					results.innerHTML = '';
					list.forEach( function ( row ) {
						var li = document.createElement( 'li' );
						var button = document.createElement( 'button' );
						button.type = 'button';
						button.className = 'cpf-gf-result';
						button.setAttribute( 'data-id', String( row.id ) );
						button.textContent = row.text;
						li.appendChild( button );
						results.appendChild( li );
					} );
					results.hidden = false;
				} )
				.catch( function () {
					if ( mine === sequence ) {
						showMessage( i18n.error || 'The search failed.' );
					}
				} );
		}

		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			var term = input.value.trim();
			if ( term.length < 2 ) {
				hideResults();
				return;
			}
			timer = setTimeout( function () {
				search( term );
			}, 300 );
		} );
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault(); // Enter must not submit the form.
			}
		} );

		results.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '.cpf-gf-result' ) : null;
			if ( ! button ) {
				return;
			}
			addChip( button.getAttribute( 'data-id' ), button.textContent );
			input.value = '';
			hideResults();
			input.focus();
		} );

		chips.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '.cpf-gf-chip-x' ) : null;
			if ( ! button ) {
				return;
			}
			var li = button.closest( 'li' );
			li.parentNode.removeChild( li );
			updateCount();
			notify();
		} );

		box._cpfClose = hideResults;
		box._cpfIds = ids;
		updateCount();
	}

	/* ---- one Implement / Exclude row ---- */

	function initRule( rule ) {
		var select = rule.querySelector( '.cpf-gf-type' );
		var hidden = rule.querySelector( '.cpf-gf-ids' );
		var controls = all( rule, '.cpf-gf-control' );

		function active() {
			for ( var i = 0; i < controls.length; i++ ) {
				if ( controls[ i ].getAttribute( 'data-type' ) === select.value ) {
					return controls[ i ];
				}
			}
			return null;
		}

		function sync() {
			var control = active();
			hidden.value = control && control._cpfIds ? control._cpfIds().join( ',' ) : '';
		}

		function showActive() {
			var current = active();
			controls.forEach( function ( control ) {
				control.hidden = control !== current;
				if ( control._cpfClose ) {
					control._cpfClose();
				}
			} );
		}

		controls.forEach( function ( control ) {
			if ( control.classList.contains( 'cpf-gf-products' ) ) {
				initProducts( control, sync );
			} else {
				initMultiSelect( control, sync );
			}
		} );

		select.addEventListener( 'change', function () {
			showActive();
			sync();
		} );

		showActive();
		sync();
	}

	function init() {
		all( document, '.cpf-gf-rule' ).forEach( initRule );

		// Close any open dropdown / result list when clicking elsewhere or pressing Esc.
		document.addEventListener( 'click', function ( event ) {
			all( document, '.cpf-gf-control' ).forEach( function ( control ) {
				if ( control._cpfClose && ! control.contains( event.target ) ) {
					control._cpfClose();
				}
			} );
		} );
		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				all( document, '.cpf-gf-control' ).forEach( function ( control ) {
					if ( control._cpfClose ) {
						control._cpfClose();
					}
				} );
			}
		} );

		document.addEventListener( 'submit', function ( event ) {
			var form = event.target;
			if ( form && form.classList && form.classList.contains( 'cpf-gf-delete-form' ) ) {
				if ( ! window.confirm( i18n.confirmDelete || 'Delete this Global FAQ?' ) ) {
					event.preventDefault();
				}
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
