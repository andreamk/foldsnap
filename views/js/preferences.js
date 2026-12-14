import apiFetch from '@wordpress/api-fetch';

/**
 * Per-user UI preferences persistence.
 */

export const PREF_KEYS = Object.freeze( {
	PINNED_FOLDERS: 'pinnedFolders',
	EXPANDED_FOLDERS: 'expandedFolders',
	ALL_MEDIA: 'allMedia',
	SIDEBAR_WIDTH: 'sidebarWidth',
	SELECTED_FOLDER_ID: 'selectedFolderId',
	SHOW_MEDIA_COUNT: 'showMediaCount',
	SHOW_SIZE: 'showSize',
	SHOW_FOLDERS_IN_CONTENT: 'showFoldersInContent',
	INCLUDE_SUBFOLDERS: 'includeSubfolders',
	USE_DISK_SIZE: 'useDiskSize',
} );

export const DISPLAY_PREFERENCE_KEYS = Object.freeze( [
	PREF_KEYS.SHOW_MEDIA_COUNT,
	PREF_KEYS.SHOW_SIZE,
	PREF_KEYS.INCLUDE_SUBFOLDERS,
	PREF_KEYS.USE_DISK_SIZE,
	PREF_KEYS.SHOW_FOLDERS_IN_CONTENT,
] );

const PREF_REST_PATH = '/foldsnap/v1/preferences';
const PREF_DEBOUNCE_MS = 800;

/**
 * Read the preferences blob localised by PHP at enqueue time.
 *
 * @return {Object} Map of key → value, complete with all declared keys.
 */
export const getInitialPreferences = () => window.foldsnap_data.preferences;

const pendingTimers = new Map();
const pendingValues = new Map();
let latestExpansion;

const expansionStorageKey = () =>
	`foldsnap:expandedFolders:${ window.foldsnap_data.restUrl }:${ window.foldsnap_data.userId }`;

// Keep only unacknowledged expansion changes in this tab across a reload.
const rememberExpansion = ( value ) => {
	latestExpansion = value;
	try {
		if ( value === undefined ) {
			window.sessionStorage.removeItem( expansionStorageKey() );
		} else {
			window.sessionStorage.setItem(
				expansionStorageKey(),
				JSON.stringify( value )
			);
		}
	} catch {
		// Browser storage can be disabled. The REST save still runs.
	}
};

// Both entry bundles write the same user-meta map. Share the queue across bundles.
export const writePreference = ( key, value, keepalive = false ) => {
	window.foldsnap = window.foldsnap || {};
	const previous = window.foldsnap.preferenceSave ?? Promise.resolve();
	const request = previous.then( () =>
		apiFetch( {
			path: `${ PREF_REST_PATH }/${ encodeURIComponent( key ) }`,
			method: 'PUT',
			data: { value },
			...( keepalive ? { keepalive: true } : {} ),
		} )
	);
	// Keep the queue usable after an error while letting the caller handle it.
	window.foldsnap.preferenceSave = request.catch( () => undefined );
	return request;
};

const flushKey = async ( key ) => {
	if ( ! pendingValues.has( key ) ) {
		return;
	}
	const value = pendingValues.get( key );
	pendingValues.delete( key );
	pendingTimers.delete( key );
	await writePreference( key, value )
		.then( () => {
			if (
				key === PREF_KEYS.EXPANDED_FOLDERS &&
				value === latestExpansion
			) {
				rememberExpansion( undefined );
			}
		} )
		.catch( () => {
			// A failed save must not block subsequent preference updates.
		} );
};

/**
 * Save a single preference: per-key debounced PUT to the REST endpoint.
 *
 * @param {string}  key   Preference key (must be a value of PREF_KEYS).
 * @param {unknown} value New value (server validates type).
 */
export const savePreference = ( key, value ) => {
	if ( key === PREF_KEYS.EXPANDED_FOLDERS ) {
		rememberExpansion( value );
	}
	pendingValues.set( key, value );
	const existing = pendingTimers.get( key );
	if ( existing ) {
		clearTimeout( existing );
	}
	const timer = setTimeout( () => flushKey( key ), PREF_DEBOUNCE_MS );
	pendingTimers.set( key, timer );
};

export const restoreExpandedFolders = ( saved ) => {
	let pending;
	try {
		pending = JSON.parse(
			window.sessionStorage.getItem( expansionStorageKey() )
		);
	} catch {
		return saved;
	}
	if ( ! Array.isArray( pending ) || ! pending.every( Number.isInteger ) ) {
		return saved;
	}
	savePreference( PREF_KEYS.EXPANDED_FOLDERS, pending );
	return pending;
};

/**
 * Flush pending UI preferences before navigation or an explicit save boundary.
 *
 * @return {Promise<void>}
 */
export const flushPendingSaves = async () => {
	const keys = Array.from( pendingTimers.keys() );
	for ( const key of keys ) {
		const timer = pendingTimers.get( key );
		if ( timer ) {
			clearTimeout( timer );
		}
	}
	await Promise.all( keys.map( ( key ) => flushKey( key ) ) );
	await window.foldsnap?.preferenceSave;
};
