import { controls } from '@wordpress/data';
import {
	ACTION_TYPES,
	STORE_NAME,
	ROOT_PARENT_ID,
	BATCH_PARENTS_PER_REQUEST,
} from './constants';

const apiFetch = ( request ) => ( { type: 'API_FETCH', request } );

// redux-routine resumes synchronous yields recursively. Bound those chains
// independently of HTTP pagination, including fully cached expansion sets.
function* yieldBetweenParentBatches( index ) {
	if ( index > 0 && index % BATCH_PARENTS_PER_REQUEST === 0 ) {
		yield { type: 'YIELD_TO_MICROTASK' };
	}
}

/**
 * Seed the store with persisted UI state.
 *
 * @param {Object}   payload                      Hydration payload.
 * @param {number[]} [payload.pinnedIds]          Personal shortcuts.
 * @param {number[]} [payload.expandedIds]        Persisted expanded folder IDs.
 * @param {boolean}  [payload.allMediaActive]     Persisted "All Media" toggle.
 * @param {number}   [payload.selectedFolderId]   Persisted selected folder.
 * @param {Object}   [payload.displayPreferences] Persisted row display preferences.
 * @return {Object} Action.
 */
export const hydrate = ( {
	pinnedIds,
	expandedIds,
	allMediaActive,
	selectedFolderId,
	displayPreferences,
} = {} ) => ( {
	type: ACTION_TYPES.HYDRATE,
	pinnedIds,
	expandedIds,
	allMediaActive,
	selectedFolderId,
	displayPreferences,
} );

export const togglePin = ( folderId ) => ( {
	type: ACTION_TYPES.TOGGLE_PIN,
	folderId,
} );

const buildChildrenPath = ( parentIds, page, perPage, checkParents ) => {
	const params = new URLSearchParams();
	for ( const id of parentIds ) {
		params.append( 'parent_ids[]', String( id ) );
	}
	params.set( 'page', String( page ) );
	params.set( 'per_page', String( perPage ) );
	if ( checkParents ) {
		params.set( 'check_parents', '1' );
	}
	return `/foldsnap/v1/folders?${ params.toString() }`;
};

/**
 * Fetch the first page of children for one parent. Idempotent: dropped if
 * the parent is already being fetched.
 *
 * @param {number} parentId        Parent folder ID (0 = root).
 * @param {Object} options         Options.
 * @param {number} options.page    Page number.
 * @param {number} options.perPage Page size.
 * @return {Iterable} Action generator.
 */
export function* fetchChildren(
	parentId,
	{ page = 1, perPage = window.foldsnap_data.foldersPerPage } = {}
) {
	const pagination = yield {
		type: 'SELECT',
		selector: 'getParentPagination',
		args: [ parentId ],
	};
	const previousTotalPages = pagination?.totalPages ?? Math.max( 1, page );

	yield { type: ACTION_TYPES.FETCH_CHILDREN_START, parentId };
	try {
		const response = yield apiFetch( {
			path: buildChildrenPath( [ parentId ], page, perPage ),
			method: 'GET',
		} );
		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_SUCCESS,
			parentId,
			folders: response.folders,
			page: response.page ?? page,
			totalPages: response.total_pages ?? previousTotalPages,
		};
		if ( response.root ) {
			yield { type: ACTION_TYPES.UPSERT_FOLDER, folder: response.root };
		}
	} catch ( error ) {
		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_ERROR,
			parentId,
			error: error.message,
		};
	}
}

/**
 * Fetch the next page of children for an already-loaded parent.
 *
 * @param {number} parentId        Parent folder ID.
 * @param {Object} options         Options.
 * @param {number} options.perPage Page size.
 * @return {Iterable} Action generator.
 */
export function* loadMoreChildren(
	parentId,
	{ perPage = window.foldsnap_data.foldersPerPage } = {}
) {
	const pagination = yield {
		type: 'SELECT',
		selector: 'getParentPagination',
		args: [ parentId ],
	};
	const currentPage = pagination?.page ?? 0;
	const totalPages = pagination?.totalPages ?? 0;
	if ( currentPage >= totalPages ) {
		return;
	}
	const nextPage = currentPage + 1;

	yield { type: ACTION_TYPES.FETCH_CHILDREN_START, parentId };
	try {
		const response = yield apiFetch( {
			path: buildChildrenPath( [ parentId ], nextPage, perPage ),
			method: 'GET',
		} );
		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_APPEND,
			parentId,
			folders: response.folders,
			page: response.page ?? nextPage,
			totalPages: response.total_pages ?? totalPages,
		};
	} catch ( error ) {
		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_ERROR,
			parentId,
			error: error.message,
		};
	}
}

/**
 * Fetch all pages of children in requests of BATCH_PARENTS_PER_REQUEST
 * parents, then publish the complete result in one store update.
 *
 * @param {number[]}    parentIds            Parent IDs to fetch.
 * @param {Object}      options              Options.
 * @param {number}      options.perPage      Page size.
 * @param {boolean}     options.checkParents Request confirmation of missing parents.
 * @param {AbortSignal} [options.signal]     Cancel obsolete shortcut navigation.
 * @return {Iterable} Action generator returning confirmed missing parents.
 */
export function* fetchChildrenBatch(
	parentIds,
	{
		perPage = window.foldsnap_data.foldersMaxPerPage,
		checkParents = false,
		signal,
	} = {}
) {
	if ( parentIds.length === 0 ) {
		return;
	}
	yield { type: ACTION_TYPES.FETCH_CHILDREN_BATCH_START, parentIds };
	try {
		const accumulated = {};
		const missingParentIds = new Set();
		for ( const id of parentIds ) {
			accumulated[ id ] = [];
		}
		let rootFolder = null;

		for (
			let i = 0;
			i < parentIds.length;
			i += BATCH_PARENTS_PER_REQUEST
		) {
			const chunk = parentIds.slice( i, i + BATCH_PARENTS_PER_REQUEST );
			let page = 1;
			let totalPages = 1;
			do {
				const response = yield apiFetch( {
					path: buildChildrenPath(
						chunk,
						page,
						perPage,
						checkParents && page === 1
					),
					method: 'GET',
					signal,
				} );
				if ( signal?.aborted ) {
					throw signal.reason;
				}
				for ( const folder of response.folders ) {
					const pid = folder.parent_id ?? ROOT_PARENT_ID;
					if ( accumulated[ pid ] ) {
						accumulated[ pid ].push( folder );
					}
				}
				if ( response.root ) {
					rootFolder = response.root;
				}
				for ( const id of response.missing_parent_ids ?? [] ) {
					missingParentIds.add( id );
				}
				totalPages = response.total_pages || 1;
				page += 1;
			} while ( page <= totalPages );
		}

		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_BATCH_SUCCESS,
			childrenByParent: accumulated,
		};
		if ( rootFolder ) {
			yield { type: ACTION_TYPES.UPSERT_FOLDER, folder: rootFolder };
		}
		return missingParentIds;
	} catch ( error ) {
		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_BATCH_ERROR,
			parentIds,
			error: signal?.aborted ? null : error.message,
		};
	}
}

/**
 * Mark a folder as expanded and ensure its children are loaded.
 *
 * @param {number} folderId Folder ID.
 * @return {Iterable} Action generator.
 */
export function* expandFolder( folderId ) {
	yield { type: ACTION_TYPES.EXPAND_FOLDER, folderId };
	const isLoaded = yield {
		type: 'SELECT',
		selector: 'isFolderLoaded',
		args: [ folderId ],
	};
	const isFetching = yield {
		type: 'SELECT',
		selector: 'isFolderFetching',
		args: [ folderId ],
	};
	if ( ! isLoaded && ! isFetching ) {
		yield* fetchChildren( folderId );
	}
}

export const collapseFolder = ( folderId ) => ( {
	type: ACTION_TYPES.COLLAPSE_FOLDER,
	folderId,
} );

/**
 * Cache a folder and its ancestors without changing the visible tree.
 *
 * @param {number}      folderId Folder to look up.
 * @param {AbortSignal} [signal] Cancel obsolete shortcut navigation.
 * @return {Iterable} Returns the path, an empty array for a missing folder,
 *                    or undefined if the request failed.
 */
export function* fetchFolderPath( folderId, signal ) {
	try {
		const { path } = yield apiFetch( {
			path: `/foldsnap/v1/folders/${ folderId }/path`,
			method: 'GET',
			signal,
		} );
		if ( signal?.aborted ) {
			return;
		}
		if ( path.length ) {
			yield { type: ACTION_TYPES.APPLY_PATH_TOTALS, path };
		}
		return path;
	} catch ( error ) {
		if ( signal?.aborted ) {
			return;
		}
		yield {
			type: ACTION_TYPES.FETCH_CHILDREN_ERROR,
			parentId: ROOT_PARENT_ID,
			error: error.message,
		};
	}
}

function* expandAncestors( ancestorIds ) {
	const expanded = yield {
		type: 'SELECT',
		selector: 'getExpandedIds',
		args: [],
	};
	const ids = Array.from( new Set( [ ...expanded, ...ancestorIds ] ) );
	if ( ids.length !== expanded.length ) {
		yield { type: ACTION_TYPES.SET_EXPANDED_IDS, ids };
	}
}

/**
 * Reveal a navigation target and load its siblings at each level.
 *
 * @param {number} folderId Folder to surface.
 * @return {Iterable} Action generator returning the requested path.
 */
export function* expandPathTo( folderId ) {
	if ( ! folderId ) {
		return;
	}
	const path = yield* fetchFolderPath( folderId );
	if ( path?.length ) {
		const ancestorIds = path.slice( 0, -1 ).map( ( folder ) => folder.id );
		yield* expandAncestors( ancestorIds );
		yield* fetchChildrenBatch( ancestorIds );
	}
	return path;
}

/**
 * Load only missing branch rows and keep the selection on failure or cancellation.
 *
 * @param {number}      folderId Pinned folder.
 * @param {AbortSignal} signal   Cancelled on subsequent navigation.
 */
export function* openShortcut( folderId, signal ) {
	const loaded = yield {
		type: 'SELECT',
		selector: 'getLoadedFolderPath',
		args: [ folderId ],
	};
	const path = loaded ?? ( yield* fetchFolderPath( folderId, signal ) );
	if ( ! path || signal.aborted ) {
		return;
	}
	if ( ! path.length ) {
		yield togglePin( folderId );
		return;
	}
	if ( ! loaded ) {
		const missing = yield {
			type: 'SELECT',
			selector: 'getMissingPathParents',
			args: [ path ],
		};
		if ( missing.length ) {
			const result = yield* fetchChildrenBatch( missing, { signal } );
			if ( ! result ) {
				return;
			}
		}
	}
	if ( ! signal.aborted ) {
		const ancestorIds = path.slice( 0, -1 ).map( ( folder ) => folder.id );
		yield* expandAncestors( ancestorIds );
		yield selectFolder( folderId );
	}
}

export const setSearchQuery = ( query ) => ( {
	type: ACTION_TYPES.SET_SEARCH_QUERY,
	query,
} );

export const clearSearch = () => ( { type: ACTION_TYPES.CLEAR_SEARCH } );

/**
 * Build the REST path for a folder-search request. Exported so consumers
 * that need an isolated search (e.g. the picker) can hit the same endpoint
 * without going through the shared search slice.
 *
 * @param {string} query   Trimmed search query.
 * @param {number} page    1-based page number.
 * @param {number} perPage Page size.
 * @return {string} REST path.
 */
export const buildSearchPath = ( query, page, perPage ) => {
	const params = new URLSearchParams();
	params.set( 'search', query );
	params.set( 'page', String( page ) );
	params.set( 'per_page', String( perPage ) );
	return `/foldsnap/v1/folders?${ params.toString() }`;
};

/**
 * Run a search query against the API.
 *
 * @param {string} query           Non-empty search string.
 * @param {Object} options         Options.
 * @param {number} options.perPage Page size.
 * @return {Iterable} Action generator.
 */
export function* searchFolders(
	query,
	{ perPage = window.foldsnap_data.searchPerPage } = {}
) {
	const trimmed = query.trim();
	if ( trimmed === '' ) {
		yield { type: ACTION_TYPES.CLEAR_SEARCH };
		return;
	}
	yield { type: ACTION_TYPES.FETCH_SEARCH_START };
	try {
		const response = yield apiFetch( {
			path: buildSearchPath( trimmed, 1, perPage ),
			method: 'GET',
		} );
		yield {
			type: ACTION_TYPES.FETCH_SEARCH_SUCCESS,
			results: response.results ?? [],
			page: response.page ?? 1,
			totalPages: response.total_pages ?? 0,
			total: response.total ?? 0,
		};
	} catch ( error ) {
		yield { type: ACTION_TYPES.FETCH_SEARCH_ERROR, error: error.message };
	}
}

/**
 * Load the next page of search results.
 *
 * @param {Object} options         Options.
 * @param {number} options.perPage Page size.
 * @return {Iterable} Action generator.
 */
export function* loadMoreSearchResults( {
	perPage = window.foldsnap_data.searchPerPage,
} = {} ) {
	const query = yield {
		type: 'SELECT',
		selector: 'getSearchQuery',
		args: [],
	};
	const trimmed = ( query ?? '' ).trim();
	if ( trimmed === '' ) {
		return;
	}
	const currentPage =
		( yield {
			type: 'SELECT',
			selector: 'getSearchPage',
			args: [],
		} ) ?? 0;
	const totalPages =
		( yield {
			type: 'SELECT',
			selector: 'getSearchTotalPages',
			args: [],
		} ) ?? 0;
	if ( currentPage >= totalPages ) {
		return;
	}
	const nextPage = currentPage + 1;
	yield { type: ACTION_TYPES.FETCH_SEARCH_START };
	try {
		const response = yield apiFetch( {
			path: buildSearchPath( trimmed, nextPage, perPage ),
			method: 'GET',
		} );
		yield {
			type: ACTION_TYPES.FETCH_SEARCH_APPEND,
			results: response.results ?? [],
			page: response.page ?? nextPage,
			totalPages: response.total_pages ?? totalPages,
			total: response.total ?? 0,
		};
	} catch ( error ) {
		yield { type: ACTION_TYPES.FETCH_SEARCH_ERROR, error: error.message };
	}
}

const applyMutationEnvelope = function* ( envelope ) {
	if ( envelope.folder ) {
		yield { type: ACTION_TYPES.UPSERT_FOLDER, folder: envelope.folder };
	}
	if ( envelope.root ) {
		yield { type: ACTION_TYPES.UPSERT_FOLDER, folder: envelope.root };
	}
	if ( Array.isArray( envelope.paths ) ) {
		for ( const chain of envelope.paths ) {
			if ( Array.isArray( chain ) && chain.length > 0 ) {
				yield { type: ACTION_TYPES.APPLY_PATH_TOTALS, path: chain };
			}
		}
	}
	if ( Array.isArray( envelope.affected_parents ) ) {
		yield {
			type: ACTION_TYPES.APPLY_AFFECTED_PARENTS,
			affectedParents: envelope.affected_parents,
		};
	}
};

/**
 * Apply a ZIP import's folder snapshots and reload any affected open lists.
 * @param {Object} response Import result.
 * @param {number} folderId Import destination.
 * @return {Iterable} Action generator.
 */
export function* applyZipImport( response, folderId ) {
	yield { type: ACTION_TYPES.APPLY_PATH_TOTALS, path: response.folders };
	for ( const parentId of response.changed_parent_ids ) {
		const loaded = yield {
			type: 'SELECT',
			selector: 'isFolderLoaded',
			args: [ parentId ],
		};
		if ( loaded ) {
			yield* fetchChildren( parentId );
		}
	}
	if ( response.folders_created > 0 ) {
		yield* expandFolder( folderId );
	}
}

/**
 * Create a folder under the given parent.
 *
 * @param {Object} params          Folder parameters.
 * @param {string} params.name     Folder name.
 * @param {number} params.parentId Parent ID (0 = root).
 * @param {string} params.color    Hex color.
 * @param {number} params.position Position.
 * @return {Iterable} Action generator.
 */
export function* createFolder( {
	name,
	parentId = ROOT_PARENT_ID,
	color = '',
	position = 0,
} ) {
	const response = yield apiFetch( {
		path: '/foldsnap/v1/folders',
		method: 'POST',
		data: { name, parent_id: parentId, color, position },
	} );
	yield* applyMutationEnvelope( response );
	// Refresh the parent slot to reflect the new sibling order from the server.
	yield* fetchChildren( parentId );
	if ( parentId ) {
		yield { type: ACTION_TYPES.EXPAND_FOLDER, folderId: parentId };
	}
}

/**
 * Update an existing folder. Omitted fields are left unchanged. Reparenting
 * is detected from the response envelope; both old and new parent slots are
 * refreshed so the tree stays consistent.
 *
 * @param {number} id                Folder ID.
 * @param {Object} params            Fields to update.
 * @param {string} [params.name]
 * @param {number} [params.parentId]
 * @param {string} [params.color]
 * @param {number} [params.position]
 * @return {Iterable} Action generator.
 */
export function* updateFolder( id, { name, parentId, color, position } = {} ) {
	const previous = yield {
		type: 'SELECT',
		selector: 'getFolderById',
		args: [ id ],
	};
	const oldParentId = previous?.parent_id ?? null;

	const data = {};
	if ( name !== undefined ) {
		data.name = name;
	}
	if ( parentId !== undefined ) {
		data.parent_id = parentId;
	}
	if ( color !== undefined ) {
		data.color = color;
	}
	if ( position !== undefined ) {
		data.position = position;
	}

	const response = yield apiFetch( {
		path: `/foldsnap/v1/folders/${ id }`,
		method: 'PUT',
		data,
	} );

	const newParentId = response.folder?.parent_id ?? null;

	if (
		oldParentId !== null &&
		newParentId !== null &&
		oldParentId !== newParentId
	) {
		// Reparented: drop from old slot before applying envelope so the new
		// parent's slot can host it (envelope's UPSERT_FOLDER inserts there).
		yield {
			type: ACTION_TYPES.REMOVE_FOLDER,
			folderId: id,
			parentId: oldParentId,
		};
		yield* applyMutationEnvelope( response );
		yield* fetchChildrenBatch( [ oldParentId, newParentId ] );
		yield { type: ACTION_TYPES.EXPAND_FOLDER, folderId: newParentId };
		yield setSelectedFolder( id );
	} else {
		yield* applyMutationEnvelope( response );
		if ( oldParentId !== null ) {
			yield* fetchChildren( oldParentId );
		}
	}
}

/**
 * Insert a folder before or after a sibling.
 *
 * @param {number} id       Folder ID.
 * @param {number} targetId Target sibling ID.
 * @param {string} position Insert before or after the target.
 * @return {Iterable} Action generator.
 */
export function* reorderFolder( id, targetId, position = 'before' ) {
	const response = yield apiFetch( {
		path: `/foldsnap/v1/folders/${ id }/order`,
		method: 'PUT',
		data: { target_id: targetId, position },
	} );
	yield* applyMutationEnvelope( response );
	const parentId = response.folder?.parent_id;
	if ( typeof parentId === 'number' ) {
		yield* fetchChildren( parentId );
	}
}

/**
 * Delete a folder tree with the chosen policy for all its media.
 *
 * @param {number} id          Folder ID.
 * @param {string} mediaAction root or delete.
 * @return {Iterable} Action generator.
 */
export function* deleteFolder( id, mediaAction = 'root' ) {
	const previous = yield {
		type: 'SELECT',
		selector: 'getFolderById',
		args: [ id ],
	};
	const oldParentId = previous?.parent_id ?? ROOT_PARENT_ID;

	const response = yield apiFetch( {
		path: `/foldsnap/v1/folders/${ id }`,
		method: 'DELETE',
		data: { media_action: mediaAction },
	} );

	const deletedIds = response.deleted_ids ?? [ id ];
	// Complete resolution before row subscriptions observe the missing folders.
	yield controls.dispatch(
		STORE_NAME,
		'finishResolutions',
		'getFolderById',
		deletedIds.map( ( folderId ) => [ folderId ] )
	);
	yield {
		type: ACTION_TYPES.REMOVE_FOLDERS,
		folderIds: deletedIds,
	};
	yield* applyMutationEnvelope( response );
	yield* fetchChildren( oldParentId );
}

/**
 * Assign media items to a folder. The visible WordPress media grid is
 * refreshed independently by the dragdrop bridge via
 * `window.foldsnap.refreshGrid()`.
 *
 * @param {number}   folderId Folder ID.
 * @param {number[]} mediaIds Attachment IDs.
 * @return {Iterable} Action generator.
 */
export function* assignMedia( folderId, mediaIds ) {
	const response = yield apiFetch( {
		path: `/foldsnap/v1/folders/${ folderId }/media`,
		method: 'POST',
		data: { media_ids: mediaIds },
	} );
	yield* applyMutationEnvelope( response );
}

export const setSelectedFolder = ( folderId ) => ( {
	type: ACTION_TYPES.SET_SELECTED_FOLDER,
	folderId,
} );

/**
 * Select a folder and leave All Media in a single navigation update.
 *
 * @param {number} folderId Destination filter.
 */
export const selectFolder = ( folderId ) => ( {
	type: ACTION_TYPES.SET_SELECTED_FOLDER,
	folderId,
	allMediaActive: false,
} );

export const setAllMedia = ( active ) => ( {
	type: ACTION_TYPES.SET_ALL_MEDIA,
	active: Boolean( active ),
} );

/**
 * Bootstrap the selected folder and All Media state. URL state wins over
 * persisted preferences so shared links route the user where they expect.
 *
 * @return {Iterable} Action generator.
 */
export function* bootFromUrl() {
	const urlParams = new URLSearchParams( window.location.search );
	const folderParam = urlParams.get( 'foldsnap_folder_id' )?.trim();
	const parsedFolderId = /^\+?\d+$/.test( folderParam ?? '' )
		? Number( folderParam )
		: NaN;
	const urlFolderId = Number.isSafeInteger( parsedFolderId )
		? parsedFolderId
		: null;
	const folderId =
		urlFolderId ?? window.foldsnap_data.preferences.selectedFolderId ?? 0;

	if ( urlFolderId !== null ) {
		yield setAllMedia( false );
	} else if ( window.foldsnap_data.allMediaFromUrl ) {
		yield setAllMedia( true );
	}
	yield setSelectedFolder( folderId );
	if ( folderId !== 0 ) {
		const isReload =
			window.performance.getEntriesByType?.( 'navigation' )[ 0 ]?.type ===
			'reload';
		const loadPath =
			urlFolderId !== null && ! isReload ? expandPathTo : fetchFolderPath;
		const path = yield* loadPath( folderId );
		if ( path?.length === 0 ) {
			yield setSelectedFolder( 0 );
		}
	}

	// Re-hydrate children for folders the user had previously expanded.
	// Without this, the chevron shows "expanded" but children stay empty
	// until the user collapses + re-expands.
	const persistedExpanded = yield {
		type: 'SELECT',
		selector: 'getExpandedIds',
		args: [],
	};
	const parentsToRestore = [];
	for ( const [ index, id ] of ( persistedExpanded ?? [] ).entries() ) {
		yield* yieldBetweenParentBatches( index );
		const isLoaded = yield {
			type: 'SELECT',
			selector: 'isFolderLoaded',
			args: [ id ],
		};
		if ( isLoaded ) {
			const known = yield {
				type: 'SELECT',
				selector: 'isKnownFolder',
				args: [ id ],
			};
			if ( known ) {
				continue;
			}
		}
		parentsToRestore.push( id );
	}
	const missingParentIds = yield* fetchChildrenBatch( parentsToRestore, {
		checkParents: true,
	} );
	if ( missingParentIds?.size ) {
		const expandedIds = yield {
			type: 'SELECT',
			selector: 'getExpandedIds',
			args: [],
		};
		yield {
			type: ACTION_TYPES.SET_EXPANDED_IDS,
			ids: expandedIds.filter( ( id ) => ! missingParentIds.has( id ) ),
		};
	}
}

/**
 * Apply a row display choice immediately; the store subscription persists it.
 *
 * @param {string}  key   Display preference key.
 * @param {boolean} value New value.
 */
export const setDisplayPreference = ( key, value ) => ( {
	type: ACTION_TYPES.SET_DISPLAY_PREFERENCE,
	key,
	value,
} );
