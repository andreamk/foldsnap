import { createRoot, useEffect, useState } from '@wordpress/element';
import { dispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { Notice } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import FolderDestinationModal from '../components/FolderDestinationModal';
import { STORE_NAME } from '../store/constants';
import { refreshAttachmentFolderPaths } from './attachment-details-breadcrumb';

const REQUEST_EVENT = 'foldsnap:move-media';
const NOTICE_EVENT = 'foldsnap:notice';

/**
 * Refresh open details and reveal the destination after a media move.
 *
 * @param {number}   folderId Destination folder ID.
 * @param {number[]} mediaIds Moved attachment IDs.
 */
export const finishMediaMove = async ( folderId, mediaIds ) => {
	await refreshAttachmentFolderPaths( mediaIds );
	const actions = dispatch( STORE_NAME );
	await actions.expandPathTo( folderId );
	actions.clearSearch();
	actions.selectFolder( folderId );
	window.foldsnap?.refreshGrid?.();
};

/**
 * Open the shared destination dialog for an explicit attachment selection.
 *
 * @param {number[]} mediaIds Selected attachment IDs.
 */
export const requestMediaMove = ( mediaIds ) => {
	document.dispatchEvent(
		new CustomEvent( REQUEST_EVENT, { detail: mediaIds } )
	);
};

/** Read native selections from the active media surface. */
export const getSelectedMediaIds = () => {
	const modal = document.querySelector( '.media-modal' );
	const scope = modal || document;
	const nodes = scope.querySelectorAll(
		'.attachments .attachment.selected[data-id], #the-list input[name="media[]"]:checked'
	);
	return [
		...new Set(
			[ ...nodes ]
				.map( ( node ) => Number( node.dataset.id || node.value ) )
				.filter( ( id ) => id > 0 )
		),
	];
};

function MediaMoveApp() {
	const [ mediaIds, setMediaIds ] = useState( [] );
	const [ notice, setNotice ] = useState( null );
	const [ initialPath, setInitialPath ] = useState( [] );
	useEffect( () => {
		let request = 0;
		const open = async ( event ) => {
			const revision = ++request;
			if ( ! event.detail.length ) {
				setNotice( {
					message: __(
						'Select media first using Bulk select or the list checkboxes.',
						'foldsnap'
					),
					status: 'info',
				} );
				return;
			}
			setNotice( null );
			try {
				const response =
					event.detail.length === 1
						? await apiFetch( {
								path: `/foldsnap/v1/media/${ event.detail[ 0 ] }/folder-path`,
							} )
						: { path: [] };
				if ( revision === request ) {
					setInitialPath( response.path );
					setMediaIds( event.detail );
				}
			} catch ( error ) {
				if ( revision === request ) {
					setNotice( { status: 'error', message: error.message } );
				}
			}
		};
		const showNotice = ( event ) => setNotice( event.detail );
		document.addEventListener( REQUEST_EVENT, open );
		document.addEventListener( NOTICE_EVENT, showNotice );
		return () => {
			++request;
			document.removeEventListener( REQUEST_EVENT, open );
			document.removeEventListener( NOTICE_EVENT, showNotice );
		};
	}, [] );
	const move = async ( folderId, destination ) => {
		await dispatch( STORE_NAME ).assignMedia( folderId, mediaIds );
		if (
			window.foldsnap_data.isMediaLibrary &&
			window.foldsnap_data.mediaMode === 'list'
		) {
			window.location.reload();
			return;
		}
		await finishMediaMove( folderId, mediaIds );
		setNotice( {
			status: 'success',
			message: sprintf(
				/* translators: 1: media count, 2: destination folder path. */
				_n(
					'%1$d item moved to %2$s.',
					'%1$d items moved to %2$s.',
					mediaIds.length,
					'foldsnap'
				),
				mediaIds.length,
				destination
			),
		} );
	};
	return (
		<>
			{ notice && (
				<div className="foldsnap-move-notice">
					<Notice
						status={ notice.status }
						onRemove={ () => setNotice( null ) }
					>
						{ notice.message }
					</Notice>
				</div>
			) }
			{ mediaIds.length > 0 && (
				<FolderDestinationModal
					title={ __( 'Move media to folder', 'foldsnap' ) }
					initialPath={ initialPath }
					onClose={ () => setMediaIds( [] ) }
					onMove={ move }
				/>
			) }
		</>
	);
}

/** Attach the shared dialog and native attachment-details action. */
export default function initMediaMove() {
	window.foldsnap = window.foldsnap || {};
	window.foldsnap.finishMediaMove = finishMediaMove;
	const host = document.createElement( 'div' );
	host.id = 'foldsnap-media-move';
	document.body.appendChild( host );
	createRoot( host ).render( <MediaMoveApp /> );
	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest?.( '.foldsnap-move-media' );
		if ( button ) {
			event.preventDefault();
			requestMediaMove( [ Number( button.dataset.mediaId ) ] );
		}
	} );
}
