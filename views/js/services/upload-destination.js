import { select, subscribe } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store/constants';
import { flushPendingSaves } from '../preferences';
import { supportsFolderNavigation } from './grid-reflector';
import { requestMediaZipImport } from './media-zip-import';
import { getEffectiveFolderId } from './upload-folder-bridge';

const PATCH_FLAG = '__foldsnapDestinationPatched';
const uploadFrames = new WeakMap();

/**
 * Provide the native Media Library upload action for a folder when available.
 *
 * @param {number}     folderId     Destination folder ID.
 * @param {() => void} selectFolder Select the destination in the grid.
 * @return {(() => Promise<void>)|undefined} Menu action.
 */
export const getLibraryUploadAction = ( folderId, selectFolder ) => {
	if ( ! window.foldsnap_data.isMediaLibrary ) {
		return;
	}
	const button = document.querySelector(
		'#wpbody-content .wrap > .page-title-action'
	);
	if ( ! button ) {
		return;
	}
	return async () => {
		if ( window.foldsnap_data.mediaMode === 'list' ) {
			const url = new URL( button.href );
			url.searchParams.set( 'foldsnap_folder_id', folderId );
			await flushPendingSaves();
			window.location.assign( url );
			return;
		}
		selectFolder();
		if ( button.getAttribute( 'aria-expanded' ) !== 'true' ) {
			button.click();
		}
	};
};

const prepareActions = ( container ) => {
	if ( ! container ) {
		return;
	}
	container.classList.add( 'foldsnap-upload-actions' );
	if (
		! window.foldsnap_data.zipImportMaxSize ||
		container.querySelector( '.foldsnap-zip-import-button' )
	) {
		return;
	}
	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'button foldsnap-zip-import-button';
	button.textContent = __( 'Import ZIP', 'foldsnap' );
	button.addEventListener( 'click', requestMediaZipImport );
	container.insertBefore(
		button,
		container.querySelector( '#async-upload-wrap > a' )
	);
};

// Keep Core's file picker in its own Plupload lifecycle, including its replacement on ready.
const inlineActions = ( uploader ) => {
	const picker = uploader.querySelector( '.browser' );
	if (
		! picker ||
		picker.parentElement.classList.contains( 'foldsnap-upload-actions' )
	) {
		return;
	}
	const actions = document.createElement( 'div' );
	picker.before( actions );
	actions.appendChild( picker );
	prepareActions( actions );
};

const setDestinationLabel = ( element, template, path ) => {
	// Keep translations reorderable and folder names as text, never HTML.
	const parts = sprintf( template, '\u0000' ).split( '\u0000' );
	element.replaceChildren();
	parts.forEach( ( text, index ) => {
		if ( index > 0 ) {
			const folder = document.createElement( 'span' );
			folder.className = 'foldsnap-upload-folder';
			folder.textContent = path;
			element.appendChild( folder );
		}
		element.appendChild( document.createTextNode( text ) );
	} );
};

const addUploadDetails = ( panel ) => {
	const limit = panel?.querySelector( '.max-upload-size' );
	if (
		! limit ||
		limit.parentElement.classList.contains( 'foldsnap-upload-details' )
	) {
		return;
	}
	const details = document.createElement( 'div' );
	details.className = 'foldsnap-upload-details';
	const help = document.createElement( 'p' );
	help.className = 'foldsnap-upload-help';
	help.textContent = __(
		'Choose the upload folder in the sidebar.',
		'foldsnap'
	);
	limit.before( details );
	details.append( help, limit );
};

/**
 * Show the destination only inside native upload controls.
 *
 * @param {Document|Element} scope Native uploader subtree or document.
 */
export const updateUploadDestination = ( scope = document ) => {
	const store = select( STORE_NAME );
	const path = store.getUploadDestination();
	const folderId = getEffectiveFolderId();
	const headingTemplate =
		/* translators: %s: destination folder path. */
		__( 'Drop files to upload to %s', 'foldsnap' );
	for ( const heading of scope.querySelectorAll(
		'#drag-drop-area .drag-drop-info, .uploader-inline h2.upload-instructions.drop-instructions'
	) ) {
		const frame = uploadFrames.get( heading.closest( '.uploader-inline' ) );
		if ( frame?.modal && ! supportsFolderNavigation( frame ) ) {
			continue;
		}
		heading.classList.add( 'foldsnap-upload-destination' );
		heading.setAttribute( 'aria-live', 'polite' );
		heading.dataset.folderId = String( folderId );
		setDestinationLabel( heading, headingTemplate, path );
		const dropArea = heading.closest( '#drag-drop-area' );
		if ( dropArea ) {
			prepareActions( dropArea.querySelector( '.drag-drop-buttons' ) );
			addUploadDetails( dropArea.closest( 'form' ) );
		} else {
			const panel = heading.closest( '.uploader-inline' );
			panel.classList.add( 'foldsnap-upload-panel' );
			inlineActions( heading.closest( '.upload-ui' ) );
			addUploadDetails( panel );
		}
	}

	const browserUploader = scope.querySelector( '#html-upload-ui' );
	if ( browserUploader ) {
		let label = browserUploader.querySelector(
			'.foldsnap-upload-destination'
		);
		if ( ! label ) {
			label = document.createElement( 'p' );
			label.className = 'foldsnap-upload-destination';
			label.setAttribute( 'aria-live', 'polite' );
			browserUploader.prepend( label );
		}
		label.dataset.folderId = String( folderId );
		setDestinationLabel(
			label,
			/* translators: %s: destination folder path. */
			__( 'Upload files to %s', 'foldsnap' ),
			path
		);
		prepareActions( browserUploader.querySelector( '#async-upload-wrap' ) );
		addUploadDetails( browserUploader.closest( 'form' ) );
	}

	// The standalone browser uploader submits this native form directly.
	const form = scope.querySelector( '#file-form' );
	if ( window.foldsnap_data.isUploadPage && form ) {
		for ( const [ name, value ] of Object.entries( {
			foldsnap_folder_id: folderId,
			foldsnap_folder_nonce: window.foldsnap_data.uploadFolderNonce,
		} ) ) {
			let input = form.querySelector( `input[name="${ name }"]` );
			if ( ! input ) {
				input = document.createElement( 'input' );
				input.type = 'hidden';
				input.name = name;
				form.appendChild( input );
			}
			input.value = String( value );
		}
	}
};

/**
 * Follow folder selection and lazily rendered WordPress upload panels.
 *
 * @return {() => void} Unsubscribe from destination changes.
 */
export default function initUploadDestination() {
	const UploaderInline = window.wp?.media?.view?.UploaderInline;
	if (
		UploaderInline?.prototype?.render &&
		! UploaderInline.prototype[ PATCH_FLAG ]
	) {
		const render = UploaderInline.prototype.render;
		UploaderInline.prototype.render = function ( ...args ) {
			const result = render.apply( this, args );
			uploadFrames.set( this.el, this.controller );
			updateUploadDestination( this.el );
			return result;
		};
		UploaderInline.prototype[ PATCH_FLAG ] = true;
	}

	let previous = '';
	const sync = () => {
		const store = select( STORE_NAME );
		const key = JSON.stringify( [
			store.getUploadDestination(),
			store.getSelectedFolderId(),
			store.isAllMediaActive(),
		] );
		if ( key !== previous ) {
			previous = key;
			updateUploadDestination();
		}
	};
	sync();
	return subscribe( sync, STORE_NAME );
}
