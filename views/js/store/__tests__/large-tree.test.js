import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, createRegistry } from '@wordpress/data';
import { STORE_NAME } from '../constants';
import reducer from '../reducer';
import * as actions from '../actions';
import * as selectors from '../selectors';
import controls from '../controls';
import { getFolderById } from '../resolvers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'large expanded trees through the WordPress action runtime', () => {
	let registry;
	let dispatch;
	let state;
	let originalPreferences;
	let originalUrl;

	const createTestStore = ( initialState, resolvers = {} ) => {
		registry = createRegistry();
		registry.register(
			createReduxStore( STORE_NAME, {
				initialState,
				reducer,
				resolvers,
				actions,
				selectors,
				controls: {
					...controls,
					// Keep SELECT synchronous, but use this isolated registry.
					SELECT( { selector, args } ) {
						return registry
							.select( STORE_NAME )
							[ selector ]( ...args );
					},
				},
			} )
		);
		dispatch = registry.dispatch( STORE_NAME );
		state = registry.select( STORE_NAME );
	};

	beforeEach( () => {
		originalPreferences = window.foldsnap_data.preferences;
		originalUrl = window.location.href;
		window.foldsnap_data.preferences = { selectedFolderId: 0 };
		window.history.replaceState( {}, '', '/' );
		createTestStore();
	} );

	afterEach( () => {
		window.foldsnap_data.preferences = originalPreferences;
		window.history.replaceState( {}, '', originalUrl );
		jest.resetAllMocks();
	} );

	it( 'keeps ordered shortcuts when moving a pinned folder to a new parent', async () => {
		const folder = { id: 3, name: 'Gardens', parent_id: 1 };
		const moved = { ...folder, parent_id: 2 };
		apiFetch
			.mockResolvedValueOnce( { folders: [ folder ] } )
			.mockResolvedValueOnce( { folder: moved } )
			.mockResolvedValueOnce( { folders: [ moved ] } );
		await dispatch.fetchChildrenBatch( [ 1, 2 ] );
		await dispatch.hydrate( { pinnedIds: [ 3, 2 ] } );
		const pins = state.getPinnedIds();
		await dispatch.updateFolder( 3, { parentId: 2 } );
		expect( state.getChildrenOf( 1 ) ).toEqual( [] );
		expect( state.getChildrenOf( 2 ) ).toEqual( [ moved ] );
		expect( state.getPinnedName( 3 ) ).toBe( 'Gardens' );
		expect( state.getPinnedIds() ).toBe( pins );
		expect( pins ).toEqual( [ 3, 2 ] );
	} );

	it( 'loads only the missing branch and keeps the current selection on failure', async () => {
		const path = [
			{ id: 0, is_root: true },
			{ id: 1, parent_id: 0 },
			{ id: 2, parent_id: 1 },
		];
		apiFetch
			.mockResolvedValueOnce( {
				folders: [ path[ 1 ] ],
				root: path[ 0 ],
			} )
			.mockResolvedValueOnce( { path } )
			.mockRejectedValueOnce( new Error( 'Unavailable' ) )
			.mockResolvedValueOnce( { path } )
			.mockResolvedValueOnce( { folders: [ path[ 2 ] ] } );
		await dispatch.fetchChildrenBatch( [ 0 ] );
		await dispatch.selectFolder( 1 );
		await dispatch.openShortcut( 2, new AbortController().signal );
		expect( state.getSelectedFolderId() ).toBe( 1 );
		expect( state.getExpandedIds() ).toEqual( [] );
		await dispatch.openShortcut( 2, new AbortController().signal );
		expect( state.getSelectedFolderId() ).toBe( 2 );
		const request = new URL(
			apiFetch.mock.calls[ 4 ][ 0 ].path,
			'https://example.test'
		);
		expect( request.searchParams.getAll( 'parent_ids[]' ) ).toEqual( [
			'1',
		] );
	} );

	it( 'ignores a late shortcut path even if the request resolves after cancellation', async () => {
		const controller = new AbortController();
		let respond;
		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					respond = resolve;
				} )
		);
		const pending = dispatch.openShortcut( 2, controller.signal );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				signal: controller.signal,
			} )
		);
		controller.abort();
		await dispatch.selectFolder( 7 );
		respond( { path: [ { id: 0 }, { id: 2, parent_id: 0 } ] } );
		await pending;
		expect( state.getSelectedFolderId() ).toBe( 7 );
		expect( state.getFolderById( 2 ) ).toBeUndefined();
		expect( state.getError() ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'cancels a partial branch without opening it or fetching more pages', async () => {
		const controller = new AbortController();
		const path = [ { id: 0 }, { id: 2, parent_id: 0 } ];
		apiFetch
			.mockResolvedValueOnce( { path } )
			.mockImplementationOnce( async () => {
				controller.abort();
				return { folders: [ path[ 1 ] ], total_pages: 2 };
			} );
		await dispatch.openShortcut( 2, controller.signal );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( state.getLoadedFolderPath( 2 ) ).toBeNull();
		expect( state.isFolderFetching( 0 ) ).toBe( false );
		expect( state.getExpandedIds() ).toEqual( [] );
		expect( state.getSelectedFolderId() ).toBeNull();
		expect( state.getError() ).toBeNull();
	} );

	it( 'restores 1000 expanded parents and all 10000 folders without overflowing', async () => {
		const folders = Array.from( { length: 10000 }, ( _, index ) => {
			let parentId = 0;
			if ( index >= 1000 ) {
				parentId = 101 + Math.floor( ( index - 1000 ) / 10 );
			} else if ( index >= 100 ) {
				parentId = 1 + Math.floor( ( index - 100 ) / 9 );
			}
			return {
				id: index + 1,
				parent_id: parentId,
				name: `Folder ${ index + 1 }`,
			};
		} );
		const expandedIds = Array.from( { length: 1001 }, ( _, id ) => id );
		apiFetch.mockImplementation( async ( { path } ) => {
			const params = new URL( path, 'https://example.test' ).searchParams;
			const parents = params.getAll( 'parent_ids[]' ).map( Number );
			const page = Number( params.get( 'page' ) );
			const perPage = Number( params.get( 'per_page' ) );
			const matches = parents.flatMap( ( parentId ) =>
				folders.filter( ( folder ) => folder.parent_id === parentId )
			);
			return {
				folders: matches.slice(
					( page - 1 ) * perPage,
					page * perPage
				),
				page,
				total_pages: Math.ceil( matches.length / perPage ),
				root: { id: 0, parent_id: -1, is_root: true },
			};
		} );
		dispatch.hydrate( { expandedIds } );

		await dispatch.bootFromUrl();

		expect( state.getExpandedIds() ).toEqual( expandedIds );
		expect( state.getSelectedFolderId() ).toBe( 0 );
		expect( state.getError() ).toBeNull();
		for ( const id of expandedIds ) {
			expect( state.isFolderLoaded( id ) ).toBe( true );
			expect( state.isFolderFetching( id ) ).toBe( false );
			expect( state.getChildrenOf( id ) ).toEqual(
				folders.filter( ( folder ) => folder.parent_id === id )
			);
		}
		for ( const folder of folders ) {
			expect( state.getFolderById( folder.id ) ).toEqual( folder );
		}
	} );

	it( 'only checks the uncached ID before pruning it from a large tree', async () => {
		const existing = Array.from( { length: 1000 }, ( _, index ) => ( {
			id: index + 1,
			parent_id: 0,
			name: `Folder ${ index + 1 }`,
		} ) );
		const expandedIds = Array.from( { length: 1002 }, ( _, id ) => id );
		createTestStore( {
			...reducer( undefined, {} ),
			expandedIds,
			loadedParents: expandedIds,
			foldersById: Object.fromEntries(
				existing.map( ( folder ) => [ folder.id, folder ] )
			),
		} );
		apiFetch.mockResolvedValue( {
			folders: [],
			missing_parent_ids: [ 1001 ],
		} );

		await dispatch.bootFromUrl();

		expect( state.getExpandedIds() ).toEqual( [
			0,
			...existing.map( ( folder ) => folder.id ),
		] );
		expect( state.getSelectedFolderId() ).toBe( 0 );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/foldsnap/v1/folders?parent_ids%5B%5D=1001&page=1&per_page=200&check_parents=1',
			method: 'GET',
		} );
	} );

	it( 'restores a hidden expanded child while a different branch is selected', async () => {
		const root = { id: 0, parent_id: -1, is_root: true };
		const selected = { id: 5, parent_id: 0 };
		const clientWork = { id: 18, parent_id: 0 };
		const year = { id: 25, parent_id: 18 };
		const album = { id: 19, parent_id: 25 };
		const folders = [ selected, clientWork, year, album ];
		createTestStore( undefined, { getFolderById } );
		window.foldsnap_data.preferences.selectedFolderId = selected.id;
		dispatch.hydrate( { expandedIds: [ 0, year.id ] } );
		apiFetch.mockImplementation( async ( { path } ) => {
			if ( path === '/foldsnap/v1/folders/5/path' ) {
				return { path: [ root, selected ] };
			}
			const parents = new URL( path, 'https://example.test' ).searchParams
				.getAll( 'parent_ids[]' )
				.map( Number );
			return {
				root,
				folders: folders.filter( ( f ) =>
					parents.includes( f.parent_id )
				),
			};
		} );

		await dispatch.bootFromUrl();
		expect( state.getSelectedFolderId() ).toBe( selected.id );
		expect( state.getExpandedIds() ).toEqual( [ 0, year.id ] );
		await dispatch.expandFolder( clientWork.id );
		expect( state.getChildrenOf( clientWork.id ) ).toEqual( [ year ] );
		expect( state.isFolderExpanded( year.id ) ).toBe( true );
		expect( state.getChildrenOf( year.id ) ).toEqual( [ album ] );
	} );

	it( 'replaces every requested slot atomically and preserves unrelated state', async () => {
		const unrelated = { id: 9001, parent_id: 9000 };
		const stale = { id: 2, parent_id: 1 };
		const first = { id: 3, parent_id: 1 };
		const second = { id: 4, parent_id: 1 };
		const initialState = {
			...reducer( undefined, {} ),
			foldersByParent: { 1: [ stale ], 9000: [ unrelated ] },
			foldersById: { 2: stale, 9001: unrelated },
			loadedParents: [ 1, 9000 ],
			fetchingParents: [ 9000 ],
			parentsPagination: {
				1: { page: 1, totalPages: 3 },
				9000: { page: 2, totalPages: 4 },
			},
		};
		createTestStore( initialState );
		apiFetch.mockImplementation( async ( { path } ) => {
			expect( state.isFolderFetching( 1 ) ).toBe( true );
			expect( state.isFolderFetching( 5 ) ).toBe( true );
			expect( state.getChildrenOf( 1 ) ).toEqual( [ stale ] );
			return {
				folders: path.includes( 'page=1&' ) ? [ first ] : [ second ],
				total_pages: 2,
			};
		} );

		await dispatch.fetchChildrenBatch( [ 1, 5 ] );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( state.getError() ).toBeNull();
		expect( state.getChildrenOf( 1 ) ).toEqual( [ first, second ] );
		expect( state.getChildrenOf( 5 ) ).toEqual( [] );
		for ( const id of [ 1, 5 ] ) {
			expect( state.isFolderLoaded( id ) ).toBe( true );
			expect( state.isFolderFetching( id ) ).toBe( false );
			expect( state.getParentPagination( id ) ).toEqual( {
				page: 1,
				totalPages: 1,
			} );
		}
		expect( state.getFolderById( 3 ) ).toEqual( first );
		expect( state.getFolderById( 4 ) ).toEqual( second );
		expect( state.getChildrenOf( 9000 ) ).toBe(
			initialState.foldersByParent[ 9000 ]
		);
		expect( state.getFolderById( 9001 ) ).toBe( unrelated );
		expect( state.isFolderFetching( 9000 ) ).toBe( true );
		expect( state.getParentPagination( 9000 ) ).toEqual( {
			page: 2,
			totalPages: 4,
		} );
		expect( initialState.foldersByParent[ 1 ] ).toEqual( [ stale ] );
		expect( initialState.loadedParents ).toEqual( [ 1, 9000 ] );
	} );

	it( 'clears all pending parents on a late batch failure without replacing cached children', async () => {
		const parentIds = Array.from(
			{ length: 1000 },
			( _, index ) => index + 1
		);
		const cached = { id: 10001, parent_id: 1 };
		const initialState = {
			...reducer( undefined, {} ),
			foldersByParent: { 1: [ cached ] },
			foldersById: { 10001: cached },
			loadedParents: [ 1 ],
			fetchingParents: [ 9999 ],
			parentsPagination: { 1: { page: 1, totalPages: 2 } },
		};
		createTestStore( initialState );
		apiFetch.mockImplementation( async ( { path } ) => {
			const firstParent = Number(
				new URL( path, 'https://example.test' ).searchParams.get(
					'parent_ids[]'
				)
			);
			if ( firstParent === 991 ) {
				throw new Error( 'Network unavailable' );
			}
			return {
				folders: [
					{ id: 20000 + firstParent, parent_id: firstParent },
				],
				total_pages: 1,
			};
		} );

		await dispatch.fetchChildrenBatch( parentIds );

		expect( apiFetch ).toHaveBeenCalledTimes( 100 );
		expect( state.getError() ).toBe( 'Network unavailable' );
		for ( const id of parentIds ) {
			expect( state.isFolderFetching( id ) ).toBe( false );
			expect( state.isFolderLoaded( id ) ).toBe( id === 1 );
		}
		expect( state.isFolderFetching( 9999 ) ).toBe( true );
		expect( state.getChildrenOf( 1 ) ).toEqual( [ cached ] );
		expect( state.getParentPagination( 1 ) ).toEqual( {
			page: 1,
			totalPages: 2,
		} );
		expect( state.getFolderById( 20001 ) ).toBeUndefined();
	} );

	it( 'does not resolve cached rows again when their subtree is deleted', async () => {
		const folders = Array.from( { length: 25 }, ( _, index ) => ( {
			id: index + 1,
			parent_id: index === 0 ? 0 : 1,
		} ) );
		const deletedIds = folders.map( ( folder ) => folder.id );
		const root = { id: 0, parent_id: -1, is_root: true };
		createTestStore(
			{
				...reducer( undefined, {} ),
				foldersByParent: { 0: [ folders[ 0 ] ], 1: folders.slice( 1 ) },
				foldersById: Object.fromEntries(
					[ root, ...folders ].map( ( folder ) => [
						folder.id,
						folder,
					] )
				),
				loadedParents: [ 0, 1 ],
				expandedIds: [ 0, 1 ],
			},
			{ getFolderById }
		);
		apiFetch
			.mockResolvedValueOnce( { deleted_ids: deletedIds, root } )
			.mockResolvedValue( {
				folders: [],
				path: [],
				root,
				total_pages: 1,
			} );
		// Mounted rows read their folder again on the removal notification,
		// before React can commit their unmounts.
		const unsubscribe = registry.subscribe( () => {
			for ( const id of deletedIds ) {
				state.getFolderById( id );
			}
		}, STORE_NAME );
		jest.useFakeTimers();
		try {
			for ( const id of deletedIds ) {
				expect( state.getFolderById( id ) ).toBeDefined();
			}

			await dispatch.deleteFolder( 1 );
			unsubscribe();
			await jest.runAllTimersAsync();

			expect(
				apiFetch.mock.calls.map( ( [ request ] ) => request )
			).toEqual( [
				{
					path: '/foldsnap/v1/folders/1',
					method: 'DELETE',
					data: { media_action: 'root' },
				},
				{
					path: '/foldsnap/v1/folders?parent_ids%5B%5D=0&page=1&per_page=100',
					method: 'GET',
				},
			] );
			for ( const id of deletedIds ) {
				expect( state.getFolderById( id ) ).toBeUndefined();
			}
			expect( state.getChildrenOf( 0 ) ).toEqual( [] );
			expect( state.getError() ).toBeNull();

			expect( state.getFolderById( 99 ) ).toBeUndefined();
			await jest.runAllTimersAsync();
			expect( apiFetch ).toHaveBeenNthCalledWith( 3, {
				path: '/foldsnap/v1/folders/99/path',
				method: 'GET',
			} );
			expect( apiFetch ).toHaveBeenCalledTimes( 3 );
		} finally {
			unsubscribe();
			jest.useRealTimers();
		}
	} );

	it( 'reads 10000 cached folders without scheduling resolver notifications', async () => {
		const folders = Array.from( { length: 10000 }, ( _, index ) => ( {
			id: index + 1,
			parent_id: 0,
		} ) );
		createTestStore(
			{
				...reducer( undefined, {} ),
				foldersById: Object.fromEntries(
					folders.map( ( folder ) => [ folder.id, folder ] )
				),
			},
			{ getFolderById }
		);
		const notify = jest.fn();
		const unsubscribe = registry.subscribe( notify, STORE_NAME );
		jest.useFakeTimers();
		try {
			for ( const folder of folders ) {
				expect( state.getFolderById( folder.id ) ).toEqual( folder );
			}
			await jest.runAllTimersAsync();
			expect( notify ).not.toHaveBeenCalled();
			expect( apiFetch ).not.toHaveBeenCalled();
		} finally {
			unsubscribe();
			jest.useRealTimers();
		}
	} );
} );
