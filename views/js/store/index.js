import {
	createReduxStore,
	register,
	dispatch,
	select,
	subscribe,
} from '@wordpress/data';

import { STORE_NAME } from './constants';
import reducer from './reducer';
import * as actions from './actions';
import * as selectors from './selectors';
import * as resolvers from './resolvers';
import controls from './controls';
import {
	getInitialPreferences,
	restoreExpandedFolders,
	savePreference,
	PREF_KEYS,
	DISPLAY_PREFERENCE_KEYS,
} from '../preferences';

const store = createReduxStore( STORE_NAME, {
	reducer,
	actions,
	selectors,
	resolvers,
	controls,
} );

register( store );

if ( typeof window !== 'undefined' ) {
	if ( ! window.foldsnap_data ) {
		throw new Error(
			'foldsnap_data is missing: wp_add_inline_script did not run for foldsnap-admin'
		);
	}

	const initial = getInitialPreferences();
	dispatch( STORE_NAME ).hydrate( {
		pinnedIds: initial[ PREF_KEYS.PINNED_FOLDERS ],
		expandedIds: restoreExpandedFolders(
			initial[ PREF_KEYS.EXPANDED_FOLDERS ]
		),
		allMediaActive: initial[ PREF_KEYS.ALL_MEDIA ],
		selectedFolderId: initial[ PREF_KEYS.SELECTED_FOLDER_ID ],
		displayPreferences: Object.fromEntries(
			DISPLAY_PREFERENCE_KEYS.map( ( key ) => [ key, initial[ key ] ] )
		),
	} );

	let lastPins = select( STORE_NAME ).getPinnedIds();
	let lastExpandedIds = select( STORE_NAME ).getExpandedIds?.() ?? [];
	let lastAllMediaActive = select( STORE_NAME ).isAllMediaActive?.() ?? false;
	let lastSelectedFolderId =
		select( STORE_NAME ).getSelectedFolderId?.() ?? null;

	let lastDisplayPreferences = select( STORE_NAME ).getDisplayPreferences();

	subscribe( () => {
		const displayPreferences = select( STORE_NAME ).getDisplayPreferences();
		if ( displayPreferences !== lastDisplayPreferences ) {
			for ( const key of DISPLAY_PREFERENCE_KEYS ) {
				if (
					displayPreferences[ key ] !== lastDisplayPreferences[ key ]
				) {
					savePreference( key, displayPreferences[ key ] );
				}
			}
			lastDisplayPreferences = displayPreferences;
		}
		const pinned = select( STORE_NAME ).getPinnedIds();
		if ( pinned !== lastPins ) {
			lastPins = pinned;
			savePreference( PREF_KEYS.PINNED_FOLDERS, pinned );
		}
		const expandedIds = select( STORE_NAME ).getExpandedIds?.();
		if ( Array.isArray( expandedIds ) && expandedIds !== lastExpandedIds ) {
			lastExpandedIds = expandedIds;
			savePreference( PREF_KEYS.EXPANDED_FOLDERS, expandedIds );
		}

		const allMediaActive = select( STORE_NAME ).isAllMediaActive?.();
		if (
			typeof allMediaActive === 'boolean' &&
			allMediaActive !== lastAllMediaActive
		) {
			lastAllMediaActive = allMediaActive;
			savePreference( PREF_KEYS.ALL_MEDIA, allMediaActive );
		}

		const selectedFolderId = select( STORE_NAME ).getSelectedFolderId?.();
		if (
			typeof selectedFolderId === 'number' &&
			selectedFolderId !== lastSelectedFolderId
		) {
			lastSelectedFolderId = selectedFolderId;
			savePreference( PREF_KEYS.SELECTED_FOLDER_ID, selectedFolderId );
		}
	}, STORE_NAME );
}

export { STORE_NAME };
export default store;
