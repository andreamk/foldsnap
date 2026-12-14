import { ROOT_PARENT_ID } from './constants';
import { __ } from '@wordpress/i18n';

export const getPinnedIds = ( state ) => state.pinnedIds;
export const getPinnedName = ( state, id ) =>
	state.foldersById[ id ]?.name ?? window.foldsnap_data.pinnedNames?.[ id ];

const EMPTY_ARRAY = Object.freeze( [] );

/**
 * Returns the children of a parent folder, or an empty array if not loaded.
 *
 * Always returns the same frozen empty array reference for missing slots so
 * downstream useSelect comparisons stay stable.
 *
 * @param {Object} state    Store state.
 * @param {number} parentId Parent folder ID (0 = root).
 * @return {Array} Children folders.
 */
export const getChildrenOf = ( state, parentId ) =>
	state.foldersByParent[ parentId ] ?? EMPTY_ARRAY;

/**
 * Returns the root-level folders (children of parent 0).
 *
 * @param {Object} state Store state.
 * @return {Array} Root folders.
 */
export const getRootFolders = ( state ) =>
	getChildrenOf( state, ROOT_PARENT_ID );

/**
 * O(1) lookup of a folder by ID.
 *
 * @param {Object} state    Store state.
 * @param {number} folderId Folder ID.
 * @return {Object|undefined} Folder or undefined.
 */
export const getFolderById = ( state, folderId ) =>
	state.foldersById[ folderId ];

// A path response can include ancestors already visible in a paginated tree.
export const getMissingPathParents = ( state, path ) =>
	path
		.slice( 0, -1 )
		.filter(
			( parent, index ) =>
				! getChildrenOf( state, parent.id ).some(
					( row ) => row.id === path[ index + 1 ].id
				)
		)
		.map( ( parent ) => parent.id );

// Path metadata alone cannot reveal a row missing from a paginated branch.
export const getLoadedFolderPath = ( state, folderId ) => {
	const path = [];
	const visited = new Set();
	let folder = state.foldersById[ folderId ];
	while ( folder && ! visited.has( folder.id ) ) {
		path.push( folder );
		if ( folder.id === ROOT_PARENT_ID ) {
			return path.reverse();
		}
		visited.add( folder.id );
		const siblings = getChildrenOf( state, folder.parent_id );
		if ( ! siblings.some( ( row ) => row.id === folder.id ) ) {
			break;
		}
		folder = state.foldersById[ folder.parent_id ];
	}
	return null;
};

// A hidden branch can have cached children before its own row is loaded.
export const isKnownFolder = ( state, folderId ) =>
	folderId === ROOT_PARENT_ID ||
	state.foldersById[ folderId ] !== undefined ||
	getChildrenOf( state, folderId ).length > 0;

/**
 * Whether the user has expanded this folder in the tree.
 *
 * @param {Object} state    Store state.
 * @param {number} folderId Folder ID.
 * @return {boolean} Expansion flag.
 */
export const isFolderExpanded = ( state, folderId ) =>
	state.expandedIds.includes( folderId );

/**
 * Returns the full set of expanded folder IDs.
 *
 * @param {Object} state Store state.
 * @return {number[]} Expanded folder IDs.
 */
export const getExpandedIds = ( state ) => state.expandedIds;

/**
 * Whether the children of this parent have been fetched at least once.
 *
 * @param {Object} state    Store state.
 * @param {number} parentId Parent folder ID.
 * @return {boolean} Loaded flag.
 */
export const isFolderLoaded = ( state, parentId ) =>
	state.loadedParents.includes( parentId );

/**
 * Whether a fetch for this parent's children is currently in flight.
 *
 * @param {Object} state    Store state.
 * @param {number} parentId Parent folder ID.
 * @return {boolean} Fetching flag.
 */
export const isFolderFetching = ( state, parentId ) =>
	state.fetchingParents.includes( parentId );

/**
 * Pagination state for a parent's children list.
 *
 * @param {Object} state    Store state.
 * @param {number} parentId Parent folder ID.
 * @return {{page: number, totalPages: number}|undefined} Pagination or undefined.
 */
export const getParentPagination = ( state, parentId ) =>
	state.parentsPagination[ parentId ];

/**
 * Currently selected folder ID (null = root / All Media).
 *
 * @param {Object} state Store state.
 * @return {number|null} Selected ID.
 */
export const getSelectedFolderId = ( state ) => state.selectedFolderId;

/**
 * Whether the "All Media" override is active.
 *
 * When true the native media grid stops
 * being filtered by folder.
 *
 * @param {Object} state Store state.
 * @return {boolean} Active flag.
 */
export const isAllMediaActive = ( state ) => state.allMediaActive;

/**
 * Current search query string.
 *
 * @param {Object} state Store state.
 * @return {string} Query.
 */
export const getSearchQuery = ( state ) => state.searchQuery;

/**
 * Current search result entries (each: { folder, breadcrumb }).
 *
 * @param {Object} state Store state.
 * @return {Array} Results.
 */
export const getSearchResults = ( state ) => state.searchResults;

/**
 * Whether the search request is currently in flight.
 *
 * @param {Object} state Store state.
 * @return {boolean} Loading flag.
 */
export const isSearchLoading = ( state ) => state.searchIsLoading;

/**
 * Current page of the active search.
 *
 * @param {Object} state Store state.
 * @return {number} Page number.
 */
export const getSearchPage = ( state ) => state.searchPage;

/**
 * Total pages of the active search.
 *
 * @param {Object} state Store state.
 * @return {number} Total pages.
 */
export const getSearchTotalPages = ( state ) => state.searchTotalPages;

/**
 * Total result count of the active search.
 *
 * @param {Object} state Store state.
 * @return {number} Total results.
 */
export const getSearchTotal = ( state ) => state.searchTotal;

/**
 * Last error message, or null.
 *
 * @param {Object} state Store state.
 * @return {string|null} Error.
 */
export const getError = ( state ) => state.error;

/**
 * Path shown beside upload controls, without triggering folder navigation.
 *
 * @param {Object} state Store state.
 */
export const getUploadDestination = ( state ) => {
	let id = state.allMediaActive ? 0 : state.selectedFolderId;
	if ( ! id ) {
		return __( 'Root', 'foldsnap' );
	}
	const names = [];
	const visited = new Set();
	while ( id > 0 && ! visited.has( id ) ) {
		visited.add( id );
		const folder = state.foldersById[ id ];
		if ( ! folder ) {
			return __( 'Loading folder…', 'foldsnap' );
		}
		names.unshift( folder.name );
		id = folder.parent_id;
	}
	return names.join( ' / ' );
};

/**
 * Current user's reactive row display choices.
 *
 * @param {Object} state Store state.
 */
export const getDisplayPreferences = ( state ) => state.displayPreferences;
