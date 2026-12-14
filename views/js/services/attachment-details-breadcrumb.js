import { supportsFolderNavigation } from './grid-reflector';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { dispatch } from '@wordpress/data';
import { STORE_NAME } from '../store/constants';

const PATCH_FLAG = '__foldsnapFolderBreadcrumbPatched';
const BREADCRUMB_CLASS = 'foldsnap-attachment-folder-path';

const getAttachmentId = ( view ) => {
	const id = view?.model?.get?.( 'id' ) ?? view?.model?.id;
	const parsed = Number.parseInt( id, 10 );
	return Number.isInteger( parsed ) && parsed > 0 ? parsed : 0;
};

const getFolderUrl = ( folderId ) => {
	const url = new URL( window.foldsnap_data.mediaLibraryUrl );
	url.searchParams.set( 'foldsnap_folder_id', String( folderId ) );
	return url.toString();
};

const appendPath = ( host, path ) => {
	host.replaceChildren();

	const label = document.createElement( 'span' );
	label.className = 'foldsnap-attachment-folder-path__label';
	label.textContent = __( 'Folder:', 'foldsnap' );
	host.appendChild( label );

	path.forEach( ( folder, index ) => {
		if ( index > 0 ) {
			const separator = document.createElement( 'span' );
			separator.className = 'foldsnap-attachment-folder-path__separator';
			separator.setAttribute( 'aria-hidden', 'true' );
			separator.textContent = '/';
			host.appendChild( separator );
		}

		const link = document.createElement( 'a' );
		link.className = 'foldsnap-attachment-folder-path__item';
		link.href = getFolderUrl( folder.id );
		if (
			window.foldsnap_data.modalEnabled &&
			host.classList.contains( BREADCRUMB_CLASS )
		) {
			link.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				dispatch( STORE_NAME ).selectFolder( folder.id );
				void dispatch( STORE_NAME ).expandPathTo( folder.id );
			} );
		}
		link.textContent = folder.name;
		host.appendChild( link );
	} );

	const move = document.createElement( 'button' );
	move.type = 'button';
	move.className = 'foldsnap-move-media foldsnap-attachment-folder__move';
	move.dataset.mediaId = host.dataset.foldsnapAttachmentId;
	move.setAttribute( 'aria-label', __( 'Move to folder…', 'foldsnap' ) );
	const icon = document.createElement( 'span' );
	icon.className = 'dashicons dashicons-move';
	icon.setAttribute( 'aria-hidden', 'true' );
	move.appendChild( icon );
	host.appendChild( move );
};

/**
 * Refresh only rendered breadcrumbs affected by a successful media move.
 *
 * @param {number[]} mediaIds Moved attachment IDs.
 */
export const refreshAttachmentFolderPaths = async ( mediaIds ) => {
	const hosts = document.querySelectorAll( '[data-foldsnap-attachment-id]' );
	await Promise.all(
		[ ...hosts ]
			.filter( ( host ) =>
				mediaIds.includes( Number( host.dataset.foldsnapAttachmentId ) )
			)
			.map( async ( host ) => {
				try {
					const response = await apiFetch( {
						path: `/foldsnap/v1/media/${ host.dataset.foldsnapAttachmentId }/folder-path`,
					} );
					if ( host.isConnected ) {
						appendPath( host, response.path );
					}
				} catch {
					host.textContent = __(
						'Folder changed. Reload to view its path.',
						'foldsnap'
					);
				}
			} )
	);
};

/**
 * Move the server-rendered Edit Media breadcrumb directly below File name.
 * WordPress emits its complete metadata block in one callback, so this small
 * placement step is the only way to interleave a plugin field within it.
 *
 * @return {boolean} Whether both Edit Media nodes were found.
 */
export const positionEditMediaBreadcrumb = () => {
	const breadcrumb = document.querySelector( '.foldsnap-attachment-folder' );
	const filename = document.querySelector(
		'#misc-publishing-actions .misc-pub-filename'
	);
	if ( ! breadcrumb || ! filename ) {
		return false;
	}

	filename.insertAdjacentElement( 'afterend', breadcrumb );
	return true;
};

const insertReplaceAction = ( actions, button ) => {
	const download = actions.querySelector( 'a[download]' );
	const separator = document.createElement( 'span' );
	separator.className = 'links-separator';
	separator.setAttribute( 'aria-hidden', 'true' );
	separator.textContent = '|';
	if ( download ) {
		download.after( ' ', separator, ' ', button );
	} else if ( actions.firstElementChild ) {
		actions.prepend( button, ' ', separator, ' ' );
	} else {
		actions.appendChild( button );
	}
};

/**
 * Add the current folder path to one native Attachment.Details view.
 *
 * @param {Object} view wp.media.view.Attachment.Details instance.
 * @return {Promise<boolean>} Whether a breadcrumb host was created.
 */
export const mountAttachmentDetailsBreadcrumb = async ( view ) => {
	const attachmentId = getAttachmentId( view );
	const details = view?.el?.querySelector?.( '.attachment-info > .details' );
	if ( ! attachmentId || ! details ) {
		return false;
	}

	const actions = view.el.querySelector( '.attachment-info > .actions' );
	const target = actions || details;
	if (
		( actions || supportsFolderNavigation( view.controller ) ) &&
		! view.model?.get?.( 'uploading' ) &&
		view.model?.get?.( 'status' ) !== 'trash' &&
		view.model?.get?.( 'nonces' )?.update &&
		! target.querySelector( '.foldsnap-replace-file' )
	) {
		const button = document.createElement( 'button' );
		button.className = 'button-link foldsnap-replace-file';
		button.type = 'button';
		button.dataset.mediaId = String( attachmentId );
		button.dataset.filename = view.model.get( 'filename' );
		button.dataset.mime = view.model.get( 'mime' );
		button.textContent = __( 'Replace media file…', 'foldsnap' );
		if ( actions ) {
			insertReplaceAction( actions, button );
		} else {
			const before = details.querySelector(
				'.delete-attachment, .trash-attachment, .compat-meta'
			);
			details.insertBefore( button, before );
		}
	}
	const storage = details.querySelector( '.foldsnap-storage-details' );
	const dimensions =
		details.querySelector( '.dimensions' ) ??
		details.querySelector( '.file-size' );
	if ( storage && dimensions ) {
		dimensions.insertAdjacentElement( 'afterend', storage );
	}

	details.querySelector( `.${ BREADCRUMB_CLASS }` )?.remove();

	const host = document.createElement( 'div' );
	host.dataset.foldsnapAttachmentId = String( attachmentId );
	host.className = BREADCRUMB_CLASS;
	host.setAttribute( 'aria-live', 'polite' );
	host.textContent = __( 'Loading folder…', 'foldsnap' );

	const filename = details.querySelector( '.filename' );
	if ( filename ) {
		filename.insertAdjacentElement( 'afterend', host );
	} else {
		const compat = details.querySelector( '.compat-meta' );
		details.insertBefore( host, compat );
	}

	try {
		const response = await apiFetch( {
			path: `/foldsnap/v1/media/${ attachmentId }/folder-path`,
		} );
		if ( ! host.isConnected ) {
			return true;
		}

		const path = Array.isArray( response?.path ) ? response.path : [];
		if ( path.length === 0 ) {
			host.remove();
			return false;
		}

		appendPath( host, path );
		return true;
	} catch ( error ) {
		host.remove();
		window.console?.warn?.(
			'FoldSnap: unable to load the attachment folder path.',
			error
		);
		return false;
	}
};

/**
 * Extend WordPress' native attachment-details view without replacing it.
 * The base class also covers the two-column Media Library details modal.
 *
 * @return {boolean} Whether the view class is available and patched.
 */
export default function initAttachmentDetailsBreadcrumb() {
	positionEditMediaBreadcrumb();
	const download = document.querySelector(
		'#misc-publishing-actions .misc-pub-download'
	);
	const replacement = document.querySelector(
		'#misc-publishing-actions .foldsnap-replace-action'
	);
	const button = replacement?.querySelector( '.foldsnap-replace-file' );
	if ( button ) {
		const editImage = document.getElementById(
			`imgedit-open-btn-${ button.dataset.mediaId }`
		);
		if ( editImage ) {
			const previewButton = button.cloneNode( true );
			previewButton.classList.replace( 'button-link', 'button' );
			editImage.after( previewButton );
		}
		if ( download ) {
			insertReplaceAction( download, button );
			replacement.remove();
		}
	}
	const storage = document.querySelector(
		'#misc-publishing-actions .foldsnap-storage-details'
	);
	const dimensions =
		document.querySelector(
			'#misc-publishing-actions .misc-pub-dimensions'
		) ??
		document.querySelector( '#misc-publishing-actions .misc-pub-filesize' );
	if ( storage && dimensions ) {
		storage.classList.add( 'foldsnap-storage-details--edit' );
		storage
			.querySelectorAll( 'summary, .foldsnap-storage-details__total' )
			.forEach( ( row ) => {
				row.classList.add( 'misc-pub-section' );
			} );
		dimensions.insertAdjacentElement( 'afterend', storage );
	}

	const Details = window.wp?.media?.view?.Attachment?.Details;
	if ( ! Details?.prototype?.render ) {
		return false;
	}

	if ( Details.prototype[ PATCH_FLAG ] ) {
		return true;
	}

	const originalRender = Details.prototype.render;
	Details.prototype.render = function ( ...args ) {
		const result = originalRender.apply( this, args );
		void mountAttachmentDetailsBreadcrumb( this );
		return result;
	};
	Details.prototype[ PATCH_FLAG ] = true;

	return true;
}
