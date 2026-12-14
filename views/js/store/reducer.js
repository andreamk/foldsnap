import { ACTION_TYPES, ROOT_PARENT_ID } from './constants';
import {
	setChildrenForParent,
	appendChildrenForParent,
	removeFolderFromMap,
	replaceFolderInMap,
} from '../utils/build-children-map';

const indexById = ( folders ) => {
	const map = {};
	for ( const folder of folders ) {
		map[ folder.id ] = folder;
	}
	return map;
};

const mergeById = ( current, folders ) => {
	const next = { ...current };
	for ( const folder of folders ) {
		next[ folder.id ] = folder;
	}
	return next;
};

const without = ( list, value ) => list.filter( ( id ) => id !== value );

const DEFAULT_STATE = {
	foldersByParent: {},
	foldersById: {},
	loadedParents: [],
	fetchingParents: [],
	parentsPagination: {},
	pinnedIds: [],
	expandedIds: [],

	selectedFolderId: null,
	allMediaActive: false,
	displayPreferences: {
		showMediaCount: true,
		showSize: true,
		includeSubfolders: true,
		useDiskSize: false,
		showFoldersInContent: true,
	},

	searchQuery: '',
	searchResults: [],
	searchPage: 0,
	searchTotalPages: 0,
	searchTotal: 0,
	searchIsLoading: false,

	error: null,
};

const reducer = ( state = DEFAULT_STATE, action ) => {
	switch ( action.type ) {
		case ACTION_TYPES.HYDRATE:
			return {
				...state,
				displayPreferences: {
					...state.displayPreferences,
					...action.displayPreferences,
				},
				pinnedIds: action.pinnedIds ?? state.pinnedIds,
				expandedIds: action.expandedIds ?? state.expandedIds,
				allMediaActive: action.allMediaActive ?? state.allMediaActive,
				selectedFolderId:
					action.selectedFolderId ?? state.selectedFolderId,
			};

		case ACTION_TYPES.TOGGLE_PIN: {
			const { folderId } = action;
			if ( folderId <= ROOT_PARENT_ID ) {
				return state;
			}
			return {
				...state,
				pinnedIds: state.pinnedIds.includes( folderId )
					? without( state.pinnedIds, folderId )
					: [ ...state.pinnedIds, folderId ],
			};
		}
		case ACTION_TYPES.FETCH_CHILDREN_BATCH_START:
			return {
				...state,
				fetchingParents: [
					...new Set( [
						...state.fetchingParents,
						...action.parentIds,
					] ),
				],
				error: null,
			};

		case ACTION_TYPES.FETCH_CHILDREN_BATCH_SUCCESS: {
			const foldersByParent = { ...state.foldersByParent };
			const foldersById = { ...state.foldersById };
			const parentsPagination = { ...state.parentsPagination };
			const loadedParents = new Set( state.loadedParents );
			const completed = new Set();
			for ( const [ key, folders ] of Object.entries(
				action.childrenByParent
			) ) {
				const parentId = Number( key );
				foldersByParent[ parentId ] = folders;
				for ( const folder of folders ) {
					foldersById[ folder.id ] = folder;
				}
				parentsPagination[ parentId ] = { page: 1, totalPages: 1 };
				loadedParents.add( parentId );
				completed.add( parentId );
			}
			return {
				...state,
				foldersByParent,
				foldersById,
				parentsPagination,
				loadedParents: [ ...loadedParents ],
				fetchingParents: state.fetchingParents.filter(
					( id ) => ! completed.has( id )
				),
			};
		}

		case ACTION_TYPES.FETCH_CHILDREN_BATCH_ERROR: {
			const failed = new Set( action.parentIds );
			return {
				...state,
				fetchingParents: state.fetchingParents.filter(
					( id ) => ! failed.has( id )
				),
				error: action.error,
			};
		}

		case ACTION_TYPES.FETCH_CHILDREN_START:
			return {
				...state,
				fetchingParents: state.fetchingParents.includes(
					action.parentId
				)
					? state.fetchingParents
					: [ ...state.fetchingParents, action.parentId ],
				error: null,
			};

		case ACTION_TYPES.FETCH_CHILDREN_SUCCESS: {
			const { parentId, folders, page, totalPages } = action;
			return {
				...state,
				foldersByParent: setChildrenForParent(
					state.foldersByParent,
					parentId,
					folders
				),
				foldersById: mergeById( state.foldersById, folders ),
				loadedParents: state.loadedParents.includes( parentId )
					? state.loadedParents
					: [ ...state.loadedParents, parentId ],
				fetchingParents: without( state.fetchingParents, parentId ),
				parentsPagination: {
					...state.parentsPagination,
					[ parentId ]: { page, totalPages },
				},
			};
		}

		case ACTION_TYPES.FETCH_CHILDREN_APPEND: {
			const { parentId, folders, page, totalPages } = action;
			return {
				...state,
				foldersByParent: appendChildrenForParent(
					state.foldersByParent,
					parentId,
					folders
				),
				foldersById: mergeById( state.foldersById, folders ),
				fetchingParents: without( state.fetchingParents, parentId ),
				parentsPagination: {
					...state.parentsPagination,
					[ parentId ]: { page, totalPages },
				},
			};
		}

		case ACTION_TYPES.FETCH_CHILDREN_ERROR:
			return {
				...state,
				fetchingParents: without(
					state.fetchingParents,
					action.parentId
				),
				error: action.error,
			};

		case ACTION_TYPES.EXPAND_FOLDER: {
			if ( state.expandedIds.includes( action.folderId ) ) {
				return state;
			}
			return {
				...state,
				expandedIds: [ ...state.expandedIds, action.folderId ],
			};
		}

		case ACTION_TYPES.COLLAPSE_FOLDER: {
			if ( ! state.expandedIds.includes( action.folderId ) ) {
				return state;
			}
			return {
				...state,
				expandedIds: without( state.expandedIds, action.folderId ),
			};
		}

		case ACTION_TYPES.SET_EXPANDED_IDS:
			return { ...state, expandedIds: action.ids };

		case ACTION_TYPES.SET_SELECTED_FOLDER:
			return {
				...state,
				selectedFolderId: action.folderId,
				allMediaActive: action.allMediaActive ?? state.allMediaActive,
			};

		case ACTION_TYPES.SET_DISPLAY_PREFERENCE:
			if ( state.displayPreferences[ action.key ] === action.value ) {
				return state;
			}
			return {
				...state,
				displayPreferences: {
					...state.displayPreferences,
					[ action.key ]: action.value,
				},
			};

		case ACTION_TYPES.SET_ALL_MEDIA: {
			if ( state.allMediaActive === action.active ) {
				return state;
			}
			return { ...state, allMediaActive: action.active };
		}

		case ACTION_TYPES.SET_SEARCH_QUERY:
			return { ...state, searchQuery: action.query };

		case ACTION_TYPES.FETCH_SEARCH_START:
			return { ...state, searchIsLoading: true, error: null };

		case ACTION_TYPES.FETCH_SEARCH_SUCCESS:
			return {
				...state,
				searchIsLoading: false,
				searchResults: action.results,
				searchPage: action.page,
				searchTotalPages: action.totalPages,
				searchTotal: action.total,
			};

		case ACTION_TYPES.FETCH_SEARCH_APPEND:
			return {
				...state,
				searchIsLoading: false,
				searchResults: [ ...state.searchResults, ...action.results ],
				searchPage: action.page,
				searchTotalPages: action.totalPages,
				searchTotal: action.total,
			};

		case ACTION_TYPES.FETCH_SEARCH_ERROR:
			return { ...state, searchIsLoading: false, error: action.error };

		case ACTION_TYPES.CLEAR_SEARCH:
			return {
				...state,
				searchResults: [],
				searchPage: 0,
				searchTotalPages: 0,
				searchTotal: 0,
				searchIsLoading: false,
			};

		case ACTION_TYPES.APPLY_AFFECTED_PARENTS: {
			let foldersByParent = state.foldersByParent;
			let foldersById = state.foldersById;
			for ( const entry of action.affectedParents ) {
				const existing = foldersById[ entry.id ];
				if ( ! existing ) {
					continue;
				}
				const updated = {
					...existing,
					has_children: entry.has_children,
				};
				foldersById = { ...foldersById, [ entry.id ]: updated };
				foldersByParent = replaceFolderInMap(
					foldersByParent,
					updated
				);
			}
			if (
				foldersByParent === state.foldersByParent &&
				foldersById === state.foldersById
			) {
				return state;
			}
			return { ...state, foldersByParent, foldersById };
		}

		case ACTION_TYPES.APPLY_PATH_TOTALS: {
			let foldersByParent = state.foldersByParent;
			const foldersById = mergeById( state.foldersById, action.path );
			for ( const folder of action.path ) {
				foldersByParent = replaceFolderInMap( foldersByParent, folder );
			}
			return { ...state, foldersByParent, foldersById };
		}

		case ACTION_TYPES.UPSERT_FOLDER: {
			const { folder } = action;
			const parentId = folder.parent_id ?? ROOT_PARENT_ID;
			const foldersById = { ...state.foldersById, [ folder.id ]: folder };

			let foldersByParent = state.foldersByParent;
			// Root has parent_id = 0 by convention but is not its own child;
			// only mutate parent slots for non-root folders.
			if ( ! folder.is_root && foldersByParent[ parentId ] ) {
				const slot = foldersByParent[ parentId ];
				const idx = slot.findIndex( ( f ) => f.id === folder.id );
				const next = idx === -1 ? [ ...slot, folder ] : slot.slice();
				if ( idx !== -1 ) {
					next[ idx ] = folder;
				}
				foldersByParent = { ...foldersByParent, [ parentId ]: next };
			}
			return { ...state, foldersById, foldersByParent };
		}

		case ACTION_TYPES.REMOVE_FOLDERS: {
			const removed = new Set( action.folderIds );
			const keep = ( id ) => ! removed.has( id );
			const pins = state.pinnedIds.filter( keep );
			const pruneKeys = ( map ) =>
				Object.fromEntries(
					Object.entries( map ).filter( ( [ id ] ) =>
						keep( Number( id ) )
					)
				);
			return {
				...state,
				foldersById: pruneKeys( state.foldersById ),
				foldersByParent: Object.fromEntries(
					Object.entries( pruneKeys( state.foldersByParent ) ).map(
						( [ id, folders ] ) => [
							id,
							folders.filter( ( folder ) => keep( folder.id ) ),
						]
					)
				),
				parentsPagination: pruneKeys( state.parentsPagination ),
				pinnedIds:
					pins.length === state.pinnedIds.length
						? state.pinnedIds
						: pins,
				expandedIds: state.expandedIds.filter( keep ),
				loadedParents: state.loadedParents.filter( keep ),
				fetchingParents: state.fetchingParents.filter( keep ),
				searchResults: state.searchResults.filter( ( entry ) =>
					keep( entry.folder.id )
				),
				selectedFolderId: removed.has( state.selectedFolderId )
					? ROOT_PARENT_ID
					: state.selectedFolderId,
			};
		}

		case ACTION_TYPES.REMOVE_FOLDER: {
			const { folderId, parentId } = action;
			const foldersById = { ...state.foldersById };
			delete foldersById[ folderId ];
			return {
				...state,
				foldersById,
				foldersByParent: removeFolderFromMap(
					state.foldersByParent,
					parentId,
					folderId
				),
				expandedIds: without( state.expandedIds, folderId ),
				loadedParents: without( state.loadedParents, folderId ),
				fetchingParents: without( state.fetchingParents, folderId ),
				selectedFolderId:
					state.selectedFolderId === folderId
						? null
						: state.selectedFolderId,
			};
		}

		default:
			return state;
	}
};

export { DEFAULT_STATE, indexById };
export default reducer;
