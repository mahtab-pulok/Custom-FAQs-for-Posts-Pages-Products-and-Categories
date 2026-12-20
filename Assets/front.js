/* Custom Product FAQ - smooth open/close for the <details> accordion.
 * Without this script (or with "reduce motion" on) the FAQ still works as a plain <details>. */
( function () {
	'use strict';

	if ( ! window.Element || ! Element.prototype.animate ) {
		return;
	}

	var DURATION = 350; // Same as the Rank Math FAQ: 0.35s ease.
	var EASING = 'ease';
	var reduceMotion = window.matchMedia ? window.matchMedia( '(prefers-reduced-motion: reduce)' ) : null;

	function px( value ) {
		return parseFloat( value ) || 0;
	}

	function toggle( details ) {
		var content = details.querySelector( ':scope > .cpf-faq-a' );
		if ( ! content ) {
			details.open = ! details.open;
			return;
		}

		var opening = ! details.open || details.classList.contains( 'cpf-closing' );

		// Where the panel is right now (non-zero if the user clicks mid-animation).
		var startHeight = details.open ? content.getBoundingClientRect().height : 0;
		var startStyle = window.getComputedStyle( content );
		var startPadTop = details.open ? px( startStyle.paddingTop ) : 0;
		var startPadBottom = details.open ? px( startStyle.paddingBottom ) : 0;

		if ( details._cpfAnim ) {
			details._cpfAnim.cancel();
			details._cpfAnim = null;
		}

		var endHeight = 0;
		var endPadTop = 0;
		var endPadBottom = 0;

		if ( opening ) {
			details.classList.remove( 'cpf-closing' );
			details.open = true;
			// Natural (fully open) size, measured with no animation running.
			var natural = window.getComputedStyle( content );
			endHeight = content.getBoundingClientRect().height;
			endPadTop = px( natural.paddingTop );
			endPadBottom = px( natural.paddingBottom );
		} else {
			details.classList.add( 'cpf-closing' );
		}

		var anim = content.animate(
			[
				{ height: startHeight + 'px', paddingTop: startPadTop + 'px', paddingBottom: startPadBottom + 'px' },
				{ height: endHeight + 'px', paddingTop: endPadTop + 'px', paddingBottom: endPadBottom + 'px' }
			],
			{ duration: DURATION, easing: EASING, fill: 'forwards' }
		);
		details._cpfAnim = anim;

		anim.onfinish = function () {
			if ( details._cpfAnim !== anim ) {
				return;
			}
			if ( ! opening ) {
				details.open = false;
				details.classList.remove( 'cpf-closing' );
			}
			details._cpfAnim = null;
			anim.cancel(); // fill: forwards held the end state until now, so there is no flash.
		};
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		var summary = target.closest( '.cpf-faq > summary' );
		if ( ! summary ) {
			return;
		}
		if ( reduceMotion && reduceMotion.matches ) {
			return; // Native instant toggle.
		}
		event.preventDefault();
		toggle( summary.parentNode );
	} );
} )();
