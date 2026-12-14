import { select } from '@wordpress/data';
import { STORE_NAME } from '../store/constants';

const BOUND_FLAG = '__foldsnapFolderBound';
const PATCHED_FLAG = '__foldsnapFolderPatched';

export const getEffectiveFolderId = () => {
	const store = select( STORE_NAME );
	if ( store.isAllMediaActive() ) {
		return 0;
	}
	const selected = store.getSelectedFolderId();
	return typeof selected === 'number' && selected > 0 ? selected : 0;
};

/**
 * Bind folder params and post-upload refresh to one wp.Uploader instance.
 *
 * @param {Object} instance wp.Uploader instance.
 * @return {boolean} Whether an uploader was bound.
 */
export const bindUploadFolder = ( instance ) => {
	const uploader = instance?.uploader;
	if ( ! uploader?.bind || uploader[ BOUND_FLAG ] ) {
		return false;
	}

	uploader[ BOUND_FLAG ] = true;
	const setFolderParams = ( currentUploader ) => {
		currentUploader.settings.multipart_params =
			currentUploader.settings.multipart_params || {};
		currentUploader.settings.multipart_params.foldsnap_folder_id =
			getEffectiveFolderId();
		currentUploader.settings.multipart_params.foldsnap_folder_nonce =
			window.foldsnap_data.uploadFolderNonce;
	};
	// WordPress 7.2 reads multipart params at FilesAdded, before the classic upload starts.
	uploader.bind( 'FileFiltered', setFolderParams );
	uploader.bind( 'BeforeUpload', setFolderParams );
	// WordPress 7.2's REST pipeline bypasses plupload's FileUploaded event.
	// Both Core pipelines call success after finalizing the attachment.
	const refresh = () =>
		window.setTimeout( () => window.foldsnap?.refreshGrid?.(), 0 );
	const success = instance.success;
	if ( typeof success === 'function' ) {
		instance.success = function ( ...args ) {
			const result = success.apply( this, args );
			refresh();
			return result;
		};
	} else {
		uploader.bind( 'FileUploaded', refresh );
	}

	return true;
};

/**
 * Patch wp.Uploader before media frames are constructed and bind any frame
 * that already exists.
 */
export default function initUploadFolderBridge() {
	if ( window.foldsnap_data.isUploadPage ) {
		// Core's standalone uploader uses plupload directly, outside wp.Uploader.
		window.jQuery( () =>
			bindUploadFolder( { uploader: window.uploader } )
		);
	}
	const Uploader = window.wp?.Uploader;
	if ( ! Uploader?.prototype ) {
		return false;
	}

	if ( ! Uploader.prototype[ PATCHED_FLAG ] ) {
		const originalInit = Uploader.prototype.init;
		Uploader.prototype.init = function ( ...args ) {
			bindUploadFolder( this );
			return originalInit?.apply( this, args );
		};
		Uploader.prototype[ PATCHED_FLAG ] = true;
	}

	bindUploadFolder( window.wp?.media?.frame?.uploader?.uploader );
	return true;
}
