// Reflects the React store's selected folder onto the native Backbone
// media grid by writing `foldsnap_folder_id` on the live Attachments
// collection's props (which triggers an AJAX refetch).

// Cached so the grid stays reachable while the attachment-details modal
// is open: in that state `frame.content.get('browse').collection` is null
// even though the underlying Backbone collection (which the DOM observes)
// is still alive.
let cachedGridCollection = null;
let activeModalFrame = null;

export const setActiveModalFrame = ( frame ) => {
	if ( activeModalFrame !== frame ) {
		cachedGridCollection = null;
		activeModalFrame = frame;
	}
};

export const supportsFolderNavigation = ( frame ) => {
	if ( ! [ 'browse', 'upload' ].includes( frame?.content?.mode?.() ) ) {
		return false;
	}
	const state = frame.state?.();
	const controllers = window.wp?.media?.controller;
	for ( const Controller of [
		controllers?.GalleryEdit,
		controllers?.CollectionEdit,
	] ) {
		if ( Controller && state instanceof Controller ) {
			return false;
		}
	}
	const Selection = window.wp?.media?.model?.Selection;
	return ! ( Selection && state?.get?.( 'library' ) instanceof Selection );
};

const findLiveCollection = () => {
	const frame = activeModalFrame || window.wp?.media?.frame;
	if ( ! frame ) {
		return null;
	}
	if ( activeModalFrame && ! supportsFolderNavigation( frame ) ) {
		return null;
	}
	const fromBrowse = frame.content?.get?.( 'browse' )?.collection;
	const Selection = window.wp?.media?.model?.Selection;
	if ( Selection && fromBrowse instanceof Selection ) {
		return null;
	}
	if ( fromBrowse ) {
		return fromBrowse;
	}
	// Fallback for when the modal is open: pick the library state by name,
	// not the active state (which is `edit-attachment`).
	const libState = activeModalFrame
		? frame.state?.()
		: frame.states?.get?.( 'library' );
	return libState?.get?.( 'library' ) || null;
};

export const applyGridFilter = ( folderId ) => {
	const candidate = findLiveCollection();
	if ( candidate ) {
		cachedGridCollection = candidate;
	}
	const target = activeModalFrame ? candidate : cachedGridCollection;
	if ( ! target?.props ) {
		return false;
	}
	if ( folderId === null ) {
		target.props.unset( 'foldsnap_folder_id' );
	} else {
		target.props.set( { foldsnap_folder_id: folderId } );
	}
	return true;
};

// `wp.media.frame` is constructed asynchronously by Backbone after our
// script runs; this polls until it exists (max 10s) and then runs `apply`.
export const pollUntilGridReady = (
	apply,
	{
		maxAttempts = 40,
		interval = 250,
		onTimeout = ( message ) => window.console?.warn( message ),
	} = {}
) => {
	let attempts = 0;
	const timer = setInterval( () => {
		attempts++;
		if ( apply() ) {
			clearInterval( timer );
			return;
		}
		if ( attempts >= maxAttempts ) {
			clearInterval( timer );
			onTimeout(
				'FoldSnap could not find the active WordPress media collection; folder filtering was not applied.'
			);
		}
	}, interval );
};

// Cross-bundle entry point: the non-bundled jQuery dragdrop script uses
// this to refresh the visible grid after assigning media.
export const installRefreshGridGlobal = () => {
	window.foldsnap = window.foldsnap || {};
	window.foldsnap.refreshGrid = () => {
		const target =
			findLiveCollection() ||
			( activeModalFrame ? null : cachedGridCollection );
		target?._requery?.( true );
	};
};
