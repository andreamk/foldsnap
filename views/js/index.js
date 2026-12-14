import { createRoot } from '@wordpress/element';
import { dispatch } from '@wordpress/data';
import FoldSnapTooltip from './components/FoldSnapTooltip';
import FolderSidebar from './components/FolderSidebar';
import initAttachmentDetailsBreadcrumb from './services/attachment-details-breadcrumb';
import initNativeTooltips from './services/native-tooltips';
import initMediaModeBridge from './services/media-mode-bridge';
import initModalSidebar from './services/modal-sidebar';
import initUploadFolderBridge from './services/upload-folder-bridge';
import initUploadDestination from './services/upload-destination';
import initMediaZipImport from './services/media-zip-import';
import initMediaReplace from './services/media-replace';
import initMediaMove from './services/media-move';
import initMediaBulkActions from './services/media-bulk-actions';
import initSidebarLayout from './services/sidebar-layout';
import initContentFolders from './services/content-folders';
import { STORE_NAME } from './store/constants';
import './store';

const mountMediaLibrarySidebar = () => {
	const wpbodyContent = document.getElementById( 'wpbody-content' );
	if ( ! wpbodyContent?.parentNode ) {
		return;
	}

	const container = document.createElement( 'div' );
	container.id = 'foldsnap-sidebar';
	wpbodyContent.parentNode.insertBefore( container, wpbodyContent );
	const brand = `FoldSnap ${ window.foldsnap_data.version }`;
	createRoot( container ).render(
		<>
			{ window.foldsnap_data.isMediaLibrary && (
				<FoldSnapTooltip content={ brand } placement="bottom-start">
					<span className="foldsnap-library-brand" tabIndex={ 0 }>
						<img
							src={ window.foldsnap_data.logoUrl }
							alt=""
							width="36"
							height="36"
						/>
						FoldSnap
					</span>
				</FoldSnapTooltip>
			) }
			<FolderSidebar />
		</>
	);
	initSidebarLayout( container );
};

initUploadFolderBridge();
initMediaZipImport();
initUploadDestination();
initAttachmentDetailsBreadcrumb();
initMediaMove();
initMediaReplace();
initContentFolders();
dispatch( STORE_NAME ).bootFromUrl();

if (
	window.foldsnap_data.isMediaLibrary ||
	window.foldsnap_data.isUploadPage
) {
	mountMediaLibrarySidebar();
	if ( window.foldsnap_data.isMediaLibrary ) {
		initMediaModeBridge();
		initNativeTooltips();
		initMediaBulkActions();
	}
} else if ( window.foldsnap_data.modalEnabled ) {
	initMediaModeBridge( { pollForGrid: false } );
	initModalSidebar();
}
