const LIBRARY_HEIGHT_KEY = 'foldsnap.libraryToolbarHeight';

/**
 * Align the shared toolbar to its native neighbor without changing Core styles.
 * The standalone uploader carries forward the library height across pages and browser tabs.
 *
 * @param {HTMLElement} host                       Sidebar host.
 * @param {HTMLElement} content                    Native content containing the toolbar.
 * @param {Object}      options                    Layout options.
 * @param {boolean}     options.shareLibraryHeight Share the library/upload measurement.
 * @return {() => void} Disconnect the layout observers.
 */
export default function initSidebarToolbarLayout(
	host,
	content,
	{ shareLibraryHeight = false } = {}
) {
	let toolbar;
	let appliedHeight = 0;
	const applyHeight = ( height ) => {
		if (
			! Number.isFinite( height ) ||
			height <= 0 ||
			height === appliedHeight
		) {
			return;
		}
		appliedHeight = height;
		host.style.setProperty( '--foldsnap-toolbar-height', `${ height }px` );
	};
	if ( shareLibraryHeight ) {
		try {
			applyHeight(
				Number( window.localStorage.getItem( LIBRARY_HEIGHT_KEY ) )
			);
		} catch {
			// Storage may be disabled; native alignment still works on this page.
		}
	}
	const measure = () => {
		const height = toolbar?.getBoundingClientRect().height || 0;
		if ( height <= 0 || height === appliedHeight ) {
			return;
		}
		applyHeight( height );
		if ( shareLibraryHeight ) {
			try {
				window.localStorage.setItem(
					LIBRARY_HEIGHT_KEY,
					String( height )
				);
			} catch {
				// Keep alignment functional when browser storage is unavailable.
			}
		}
	};
	const resize = new window.ResizeObserver( measure );
	const connect = () => {
		const next = content.querySelector(
			'.attachments-browser > .media-toolbar, .wp-filter'
		);
		if ( next !== toolbar ) {
			resize.disconnect();
			toolbar = next;
			if ( toolbar ) {
				resize.observe( toolbar );
			}
		}
		measure();
	};
	const mounting = new window.MutationObserver( connect );
	mounting.observe( content, { childList: true, subtree: true } );
	connect();
	const syncLibraryHeight = ( event ) => {
		if (
			shareLibraryHeight &&
			! toolbar &&
			event.key === LIBRARY_HEIGHT_KEY
		) {
			applyHeight( Number( event.newValue ) );
		}
	};
	window.addEventListener( 'storage', syncLibraryHeight );
	return () => {
		window.removeEventListener( 'storage', syncLibraryHeight );
		resize.disconnect();
		mounting.disconnect();
	};
}
