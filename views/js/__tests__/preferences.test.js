jest.mock( '@wordpress/api-fetch', () => jest.fn() );

let preferences;
let apiFetch;

const reloadModule = () => {
	jest.resetModules();
	apiFetch = require( '@wordpress/api-fetch' );
	apiFetch.mockReset();
	preferences = require( '../preferences' );
};

let originalFoldsnapData;

beforeEach( () => {
	jest.useFakeTimers();
	window.sessionStorage.clear();
	originalFoldsnapData = window.foldsnap_data;
	reloadModule();
} );

afterEach( () => {
	jest.useRealTimers();
	if ( originalFoldsnapData === undefined ) {
		delete window.foldsnap_data;
	} else {
		window.foldsnap_data = originalFoldsnapData;
	}
} );

it( 'retries the last expansion after a reload until the server acknowledges it', async () => {
	const saved = [ 0, 18, 25 ];
	const collapsed = [ 0, 25 ];
	preferences.savePreference( 'expandedFolders', collapsed );

	jest.clearAllTimers();
	reloadModule();
	expect( preferences.restoreExpandedFolders( saved ) ).toEqual( collapsed );
	await preferences.flushPendingSaves();
	expect( apiFetch ).toHaveBeenCalledWith( {
		path: '/foldsnap/v1/preferences/expandedFolders',
		method: 'PUT',
		data: { value: collapsed },
	} );
	expect( preferences.restoreExpandedFolders( saved ) ).toBe( saved );
} );

it( 'keeps a newer collapse when an earlier expansion is acknowledged', async () => {
	let acknowledge;
	apiFetch.mockImplementationOnce(
		() =>
			new Promise( ( resolve ) => {
				acknowledge = resolve;
			} )
	);
	preferences.savePreference( 'expandedFolders', [ 0, 18 ] );
	const inFlight = preferences.flushPendingSaves();
	await Promise.resolve();
	preferences.savePreference( 'expandedFolders', [ 0 ] );
	acknowledge();
	await inFlight;

	jest.clearAllTimers();
	reloadModule();
	expect( preferences.restoreExpandedFolders( [ 0, 18 ] ) ).toEqual( [ 0 ] );
} );

describe( 'getInitialPreferences', () => {
	it( 'returns the localised preferences blob from window.foldsnap_data', () => {
		window.foldsnap_data = {
			preferences: {
				expandedFolders: [ 0, 5 ],
				allMedia: true,
				sidebarWidth: 320,
			},
		};
		reloadModule();

		expect( preferences.getInitialPreferences() ).toEqual( {
			expandedFolders: [ 0, 5 ],
			allMedia: true,
			sidebarWidth: 320,
		} );
	} );
} );

describe( 'savePreference', () => {
	it( 'debounces multiple rapid calls on the same key into one PUT', async () => {
		apiFetch.mockResolvedValue( {} );

		preferences.savePreference( 'expandedFolders', [ 1 ] );
		preferences.savePreference( 'expandedFolders', [ 1, 2 ] );
		preferences.savePreference( 'expandedFolders', [ 1, 2, 3 ] );

		await jest.advanceTimersByTimeAsync( 800 );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/foldsnap/v1/preferences/expandedFolders',
			method: 'PUT',
			data: { value: [ 1, 2, 3 ] },
		} );
	} );

	it( 'debounces independently per key', async () => {
		apiFetch.mockResolvedValue( {} );

		preferences.savePreference( 'expandedFolders', [ 5 ] );
		preferences.savePreference( 'allMedia', true );

		await jest.advanceTimersByTimeAsync( 800 );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		const paths = apiFetch.mock.calls.map( ( c ) => c[ 0 ].path );
		expect( paths ).toEqual(
			expect.arrayContaining( [
				'/foldsnap/v1/preferences/expandedFolders',
				'/foldsnap/v1/preferences/allMedia',
			] )
		);
	} );

	it( 'does not fire the PUT before the debounce window elapses', () => {
		preferences.savePreference( 'allMedia', true );

		jest.advanceTimersByTime( 799 );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'swallows server-side rejections silently', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'server down' ) );

		preferences.savePreference( 'allMedia', true );
		jest.advanceTimersByTime( 800 );

		await expect(
			preferences.flushPendingSaves()
		).resolves.toBeUndefined();
	} );
} );

describe( 'flushPendingSaves', () => {
	it( 'fires every pending PUT immediately and clears the queue', async () => {
		apiFetch.mockResolvedValue( {} );

		preferences.savePreference( 'expandedFolders', [ 1 ] );
		preferences.savePreference( 'allMedia', true );

		expect( apiFetch ).not.toHaveBeenCalled();

		await preferences.flushPendingSaves();

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'PREF_KEYS', () => {
	it( 'exposes the expected key constants', () => {
		expect( preferences.PREF_KEYS.EXPANDED_FOLDERS ).toBe(
			'expandedFolders'
		);
		expect( preferences.PREF_KEYS.ALL_MEDIA ).toBe( 'allMedia' );
		expect( preferences.PREF_KEYS.SIDEBAR_WIDTH ).toBe( 'sidebarWidth' );
		expect( preferences.PREF_KEYS.SELECTED_FOLDER_ID ).toBe(
			'selectedFolderId'
		);
	} );
} );
