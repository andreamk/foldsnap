import domReady from '@wordpress/dom-ready';
import { writePreference } from './preferences';

domReady( () => {
	const notice = document.querySelector( '.foldsnap-feedback' );
	if ( ! notice ) {
		return;
	}

	// Core owns the close button and removes the notice after the click.
	notice.addEventListener( 'click', ( event ) => {
		if ( event.target.closest( '.foldsnap-feedback__close' ) ) {
			notice.querySelector( '.notice-dismiss' )?.click();
		} else if ( event.target.closest( '.notice-dismiss' ) ) {
			void writePreference( 'feedbackDismissed', true, true ).catch(
				() => {
					// Leave the invitation eligible on the next page if saving failed.
				}
			);
		}
	} );
} );
