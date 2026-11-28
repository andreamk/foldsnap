import apiFetch from '@wordpress/api-fetch';
import { runRecount, runImport } from '../settings';

jest.mock( '../services/native-tooltips', () => jest.fn() );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@wordpress/i18n', () => ( {
	__: ( s ) => s,
	sprintf: ( fmt, ...args ) => {
		let i = 0;
		return fmt
			.replace( /%\d?\$?d/g, () => String( args[ i++ ] ) )
			.replace( /%\d?\$?s/g, () => String( args[ i++ ] ) );
	},
} ) );

const makeBtnAndStatus = () => {
	const btn = { disabled: false };
	const status = { textContent: '' };
	return { btn, status };
};

describe( 'runRecount', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'sends reset:true on the first call and reset:false on subsequent calls', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				processed: 10,
				remaining: 5,
				done: false,
			} )
			.mockResolvedValueOnce( {
				processed: 5,
				remaining: 0,
				done: true,
			} );

		const { btn, status } = makeBtnAndStatus();
		await runRecount( btn, status );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			limit: 200,
			reset: true,
		} );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data ).toEqual( {
			limit: 200,
			reset: false,
		} );
	} );

	it( 'accumulates processed counts across chunks and reports total on completion', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				processed: 7,
				remaining: 4,
				done: false,
			} )
			.mockResolvedValueOnce( {
				processed: 3,
				remaining: 1,
				done: false,
			} )
			.mockResolvedValueOnce( {
				processed: 1,
				remaining: 0,
				done: true,
			} );

		const { btn, status } = makeBtnAndStatus();
		await runRecount( btn, status );

		expect( status.textContent ).toContain( '11' );
		expect( status.textContent ).toMatch( /Done/ );
	} );

	it( 're-enables the button and reports error on apiFetch rejection', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'boom' ) );

		const { btn, status } = makeBtnAndStatus();
		await runRecount( btn, status );

		expect( btn.disabled ).toBe( false );
		expect( status.textContent ).toContain( 'boom' );
	} );

	it( 'falls back to String(err) when the rejection is a plain string', async () => {
		apiFetch.mockRejectedValueOnce( 'network down' );

		const { btn, status } = makeBtnAndStatus();
		await runRecount( btn, status );

		expect( btn.disabled ).toBe( false );
		expect( status.textContent ).toContain( 'network down' );
	} );

	it( 'falls back to String(err) when the rejection is null', async () => {
		apiFetch.mockRejectedValueOnce( null );

		const { btn, status } = makeBtnAndStatus();
		await runRecount( btn, status );

		expect( btn.disabled ).toBe( false );
		expect( status.textContent ).toContain( 'null' );
	} );

	it( 'treats missing processed/remaining fields as zero', async () => {
		apiFetch.mockResolvedValueOnce( { done: true } );

		const { btn, status } = makeBtnAndStatus();
		await runRecount( btn, status );

		expect( status.textContent ).toContain( '0' );
		expect( status.textContent ).toMatch( /Done/ );
	} );

	it( 'disables the button while running and re-enables it after completion', async () => {
		let resolveFirst;
		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					resolveFirst = resolve;
				} )
		);

		const { btn, status } = makeBtnAndStatus();
		const promise = runRecount( btn, status );

		await Promise.resolve();
		expect( btn.disabled ).toBe( true );

		resolveFirst( { processed: 1, remaining: 0, done: true } );
		await promise;
		expect( btn.disabled ).toBe( false );
	} );
} );

describe( 'runImport', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	const controls = () => {
		const source = document.createElement( 'fieldset' );
		source.innerHTML =
			'<input type="radio" value="filebird" checked><input type="radio" value="folders" disabled>';
		return {
			button: {
				disabled: false,
				dataset: { runId: '' },
				textContent: '',
			},
			status: { textContent: '' },
			source,
		};
	};

	it( 'continues the same run and uses cumulative server totals', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				run_id: 'active-run',
				done: false,
				processed: 200,
				total_folders: 2,
				remaining: 1,
				assigned: 199,
				skipped: 0,
			} )
			.mockResolvedValueOnce( {
				run_id: 'active-run',
				done: true,
				processed: 3,
				created: 2,
				reused: 0,
				assigned: 200,
				skipped: 1,
			} );
		const { button, status, source } = controls();
		await runImport( button, status, source );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			source: 'filebird',
			limit: 200,
			run_id: '',
		} );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.run_id ).toBe(
			'active-run'
		);
		expect( status.textContent ).toBe(
			'Import complete: 2 folders created, 0 reused, 200 media assigned, 1 associations skipped.'
		);
		expect( source.disabled ).toBe( false );
		expect( button.disabled ).toBe( false );
		expect( button.dataset.runId ).toBe( '' );
	} );

	it( 'keeps the continuation and selected source after an interrupted request', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				run_id: 'resume-run',
				done: false,
				total_folders: 1,
				remaining: 1,
				assigned: 2,
				skipped: 0,
			} )
			.mockRejectedValueOnce( new Error( 'connection lost' ) );
		const { button, status, source } = controls();
		await runImport( button, status, source );
		expect( button.dataset.runId ).toBe( 'resume-run' );
		expect( button.disabled ).toBe( false );
		expect( source.disabled ).toBe( true );
		expect( status.textContent ).toContain( 'connection lost' );
		apiFetch.mockResolvedValueOnce( {
			run_id: 'resume-run',
			done: true,
			created: 1,
			reused: 0,
			assigned: 3,
			skipped: 0,
		} );
		await runImport( button, status, source );
		expect( apiFetch.mock.calls[ 2 ][ 0 ].data.run_id ).toBe(
			'resume-run'
		);
		expect( source.disabled ).toBe( false );
	} );
} );
