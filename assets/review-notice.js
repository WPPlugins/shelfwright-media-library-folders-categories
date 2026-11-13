/**
 * The review request's buttons and its X store the choice in the background and remove the notice.
 * "Leave a review" still opens WordPress.org in a new tab. Without this script the two other buttons are plain
 * links that store the choice and come back. Only the site itself is contacted.
 */
( function () {
	var notice = document.querySelector( '.shelfwright-review-notice' );
	if ( ! notice || ! window.fetch || ! window.FormData ) {
		return;
	}

	function send( choice ) {
		var body = new window.FormData();
		body.append( 'action', notice.getAttribute( 'data-action' ) );
		body.append( 'choice', choice );
		body.append( '_wpnonce', notice.getAttribute( 'data-nonce' ) );
		return window.fetch( window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( response ) {
			return response.ok ? response.json() : { success: false };
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( 'not stored' );
			}
		} );
	}

	function remove() {
		if ( notice.parentNode ) {
			notice.parentNode.removeChild( notice );
		}
	}

	notice.addEventListener( 'click', function ( event ) {
		var target = event.target.closest ? event.target.closest( '[data-choice], .notice-dismiss' ) : null;
		if ( ! target ) {
			return;
		}
		if ( target.classList.contains( 'notice-dismiss' ) ) {
			// WordPress removes the notice itself; closing it counts as "Maybe later".
			send( 'later' ).catch( function () {} );
			return;
		}
		var choice = target.getAttribute( 'data-choice' );
		if ( 'review' === choice ) {
			send( choice ).catch( function () {} );
			remove();
			return;
		}
		event.preventDefault();
		send( choice ).then( remove, function () {
			window.location.href = target.href;
		} );
	} );
}() );
