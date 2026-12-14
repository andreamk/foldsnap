import initSidebarToolbarLayout from './sidebar-toolbar-layout';

/**
 * Align the sidebar with the native toolbar and fit it below the admin bar.
 *
 * @param {HTMLElement} host Sidebar mount point.
 */
export default function initSidebarLayout( host ) {
	const content = document.getElementById( 'wpbody-content' );
	initSidebarToolbarLayout( host, content, { shareLibraryHeight: true } );
	const heading = content.querySelector( 'h1.wp-heading-inline' );
	const getAnchor = () =>
		Array.from(
			content.querySelectorAll(
				'.media-toolbar, .wp-filter, #plupload-upload-ui, #html-upload-ui'
			)
		).find( ( node ) => node.getClientRects().length > 0 );
	let pending = false;
	let offset = 0;
	const update = () => {
		pending = false;
		const toolbar = getAnchor();
		const bodyTop = host.parentElement.getBoundingClientRect().top;
		if ( heading ) {
			const rect = heading.getBoundingClientRect();
			const style = window.getComputedStyle( heading );
			const headingTop = rect.top - host.getBoundingClientRect().top;
			// Center on the text, accounting for Core's asymmetric heading padding.
			const textCenter =
				( rect.height +
					parseFloat( style.paddingTop ) -
					parseFloat( style.paddingBottom ) ) /
				2;
			host.style.setProperty(
				'--foldsnap-heading-font',
				`${ style.fontStyle } ${ style.fontWeight } ${ style.fontSize }/${ style.lineHeight } ${ style.fontFamily }`
			);
			host.style.setProperty(
				'--foldsnap-heading-center',
				`${ headingTop + textCenter }px`
			);
		}
		const toolbarStyle = toolbar && window.getComputedStyle( toolbar );
		if ( toolbar && toolbarStyle.position !== 'fixed' ) {
			offset = Math.max(
				0,
				toolbar.getBoundingClientRect().top - bodyTop
			);

			host.style.setProperty(
				'--foldsnap-sidebar-offset',
				`${ offset }px`
			);
		}
		const adminBottom = Math.max(
			0,
			document.getElementById( 'wpadminbar' )?.getBoundingClientRect()
				.bottom || 0
		);
		// Keep the scroll viewport height stable as the document scrolls, so a
		// folder position near the bottom is not clamped by a taller viewport.
		const top =
			( document.getElementById( 'wpadminbar' )?.offsetHeight || 0 ) +
			offset;
		const footerClearance = Math.max(
			parseFloat( window.getComputedStyle( content ).paddingBottom ) || 0,
			document.getElementById( 'wpfooter' )?.getBoundingClientRect()
				.height || 0
		);
		host.style.setProperty(
			'--foldsnap-footer-clearance',
			`${ footerClearance }px`
		);
		host.style.setProperty(
			'--foldsnap-sidebar-top',
			`${ adminBottom }px`
		);
		host.style.setProperty(
			'--foldsnap-sidebar-height',
			`${ Math.max( 120, window.innerHeight - top - footerClearance ) }px`
		);
	};
	const schedule = () => {
		if ( ! pending ) {
			pending = true;
			window.requestAnimationFrame( update );
		}
	};
	const observer = new window.ResizeObserver( schedule );
	observer.observe( content );
	// Dismissing the notice moves the toolbar even when the grid keeps its height.
	const feedback = content.querySelector( '.foldsnap-feedback' );
	if ( feedback ) {
		observer.observe( feedback );
	}
	// The grid toolbar is mounted asynchronously inside the native frame.
	const mounting = new window.MutationObserver( () => {
		const toolbar = getAnchor();
		if ( toolbar ) {
			observer.observe( toolbar );
			mounting.disconnect();
			schedule();
		}
	} );
	mounting.observe( content, { childList: true, subtree: true } );
	window.addEventListener( 'scroll', schedule, { passive: true } );
	window.addEventListener( 'resize', schedule );
	schedule();
}
