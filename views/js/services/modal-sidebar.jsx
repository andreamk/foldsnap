import { createRoot } from '@wordpress/element';
import { select } from '@wordpress/data';
import FolderSidebar from '../components/FolderSidebar';
import { STORE_NAME } from '../store/constants';
import {
	applyGridFilter,
	setActiveModalFrame,
	supportsFolderNavigation,
} from './grid-reflector';
import initSidebarToolbarLayout from './sidebar-toolbar-layout';

const FRAME_FLAG = '__foldsnapSidebarAttached';
const PATCH_FLAG = '__foldsnapSidebarPatched';
const mounted = new WeakMap();

const getEffectiveFolderId = () => {
	const store = select( STORE_NAME );
	return store.isAllMediaActive()
		? null
		: ( store.getSelectedFolderId() ?? 0 );
};

const getContentElement = ( frame ) =>
	frame?.content?.el || frame?.$el?.find?.( '.media-frame-content' )?.[ 0 ];

/**
 * Mount the sidebar only in the library and upload views of a media modal.
 *
 * @param {Object} frame Backbone MediaFrame instance.
 * @return {boolean} Whether the sidebar was mounted.
 */
export const mountModalSidebar = ( frame ) => {
	if ( ! frame?.modal ) {
		return false;
	}

	const content = getContentElement( frame );
	if ( ! content ) {
		return false;
	}

	setActiveModalFrame( frame );
	const supportsSidebar = supportsFolderNavigation( frame );
	const previous = mounted.get( frame );
	if ( supportsSidebar && previous?.host?.isConnected ) {
		applyGridFilter( getEffectiveFolderId() );
		return true;
	}
	if ( previous ) {
		previous.stopToolbarLayout();
		previous.root.unmount();
		previous.host.remove();
		mounted.delete( frame );
	}

	if ( ! supportsSidebar ) {
		content.classList.remove( 'foldsnap-modal-content--with-sidebar' );
		content.style.removeProperty( '--foldsnap-modal-sidebar-width' );
		return false;
	}

	const host = document.createElement( 'div' );
	host.className = 'foldsnap-modal-sidebar-host';
	content.classList.add( 'foldsnap-modal-content--with-sidebar' );
	content.style.setProperty(
		'--foldsnap-modal-sidebar-width',
		`${ window.foldsnap_data.preferences.sidebarWidth }px`
	);
	content.appendChild( host );

	const root = createRoot( host );
	root.render(
		<FolderSidebar
			onWidthChange={ ( width ) => {
				content.style.setProperty(
					'--foldsnap-modal-sidebar-width',
					`${ width }px`
				);
			} }
		/>
	);
	const stopToolbarLayout = initSidebarToolbarLayout( host, content );
	mounted.set( frame, { host, root, stopToolbarLayout } );
	applyGridFilter( getEffectiveFolderId() );
	return true;
};

const attachFrame = ( frame ) => {
	if ( ! frame || frame[ FRAME_FLAG ] ) {
		return;
	}
	frame[ FRAME_FLAG ] = true;
	const scheduleMount = () =>
		window.setTimeout( () => mountModalSidebar( frame ), 0 );
	frame.on?.( 'open', scheduleMount );
	frame.on?.( 'content:render', scheduleMount );
};

/**
 * Patch the MediaFrame base class so every post-editor media modal receives
 * a FoldSnap sidebar, including frames created long after page load.
 */
export default function initModalSidebar() {
	const MediaFrame = window.wp?.media?.view?.MediaFrame;
	if ( ! MediaFrame?.prototype ) {
		return false;
	}

	if ( ! MediaFrame.prototype[ PATCH_FLAG ] ) {
		const originalInitialize = MediaFrame.prototype.initialize;
		MediaFrame.prototype.initialize = function ( ...args ) {
			const result = originalInitialize.apply( this, args );
			attachFrame( this );
			return result;
		};
		MediaFrame.prototype[ PATCH_FLAG ] = true;
	}

	attachFrame( window.wp?.media?.frame );
	return true;
}
