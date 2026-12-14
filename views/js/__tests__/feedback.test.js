jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/dom-ready', () => ( callback ) => callback() );

describe( 'feedback invitation', () => {
	let apiFetch;
	beforeEach( () => {
		jest.resetModules();
		apiFetch = require( '@wordpress/api-fetch' );
		apiFetch.mockResolvedValue( { value: true } );
		document.body.innerHTML = `
			<div class="foldsnap-feedback">
				<strong>Feedback</strong>
				<a>Support</a>
				<button class="foldsnap-feedback__close">Close this message</button>
				<button class="notice-dismiss"><span>Close</span></button>
			</div>`;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'saves only a click on the native dismiss control', async () => {
		require( '../feedback' );
		document.querySelector( '.foldsnap-feedback a' ).click();
		expect( apiFetch ).not.toHaveBeenCalled();
		document.querySelector( '.notice-dismiss span' ).click();
		await require( '../preferences' ).flushPendingSaves();
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/foldsnap/v1/preferences/feedbackDismissed',
			method: 'PUT',
			data: { value: true },
			keepalive: true,
		} );
	} );

	it( 'routes the secondary close button through the native dismiss control', async () => {
		require( '../feedback' );
		document.querySelector( '.foldsnap-feedback__close' ).click();
		await require( '../preferences' ).flushPendingSaves();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for a sidebar save from a separate bundle before dismissing', async () => {
		const sidebar = require( '../preferences' );
		let finish;
		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					finish = resolve;
				} )
		);
		sidebar.savePreference( 'pinnedFolders', [ 14 ] );
		const pending = sidebar.flushPendingSaves();
		jest.resetModules();
		const dismissal = require( '@wordpress/api-fetch' );
		dismissal.mockResolvedValue( { value: true } );
		require( '../feedback' );
		document.querySelector( '.notice-dismiss' ).click();
		await Promise.resolve();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( dismissal ).not.toHaveBeenCalled();
		finish();
		await pending;
		expect( dismissal ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				path: '/foldsnap/v1/preferences/feedbackDismissed',
				keepalive: true,
			} )
		);
	} );
} );
