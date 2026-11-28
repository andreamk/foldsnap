import { fetchChildren, fetchFolderPath } from './actions';
import { ROOT_PARENT_ID } from './constants';

/**
 * Auto-fetch the root folder list the first time `getRootFolders` is read.
 *
 * After hydrating root, walks the already-hydrated expansion set so
 * previously open branches refill themselves without a user action.
 *
 * @return {Iterable} Action generator.
 */
export function* getRootFolders() {
	yield* fetchChildren( ROOT_PARENT_ID );
	const persisted = yield {
		type: 'SELECT',
		selector: 'getExpandedIds',
		args: [],
	};
	if ( Array.isArray( persisted ) ) {
		for ( const id of persisted ) {
			// Root was just fetched above; the persisted list normally
			// includes it as the default-expanded folder.
			if ( id === ROOT_PARENT_ID ) {
				continue;
			}
			yield* fetchChildren( id );
		}
	}
}

/**
 * Auto-fetch when `getFolderById` is called for an unknown folder.
 *
 * Root is supplied with its children. Other missing rows are supplied by
 * their folder path. Reading a row must preserve the user's expansion state.
 *
 * @param {number} folderId Folder ID.
 * @return {Iterable} Action generator.
 */
export function* getFolderById( folderId ) {
	if ( typeof folderId !== 'number' || folderId < 0 ) {
		return;
	}

	const existing = yield {
		type: 'SELECT',
		selector: 'getFolderById',
		args: [ folderId ],
	};
	if ( existing !== undefined ) {
		return;
	}

	if ( folderId === ROOT_PARENT_ID ) {
		yield* fetchChildren( ROOT_PARENT_ID );
		return;
	}
	yield* fetchFolderPath( folderId );
}

// Cached rows need no resolver, including its start/finish notifications.
getFolderById.isFulfilled = ( state, folderId ) =>
	state.foldersById[ folderId ] !== undefined;
