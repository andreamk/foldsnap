import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice } from '@wordpress/components';
import { createRoot, useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { dispatch, select } from '@wordpress/data';
import { STORE_NAME } from '../store/constants';
import { flushPendingSaves } from '../preferences';

// Capture the direct folder before a deletion makes the attachment unavailable.
export async function getPickerFolderId( mediaId ) {
	const store = select( STORE_NAME );
	const fallback = store.isAllMediaActive() ? 0 : store.getSelectedFolderId();
	try {
		const { path } = await apiFetch( {
			path: `/foldsnap/v1/media/${ mediaId }/folder-path`,
		} );
		return path.at( -1 )?.id ?? fallback;
	} catch {
		// A failed breadcrumb request should not prevent the file operation.
		return fallback;
	}
}

export function refreshPickerTotals( folderId ) {
	void dispatch( STORE_NAME ).fetchFolderPath( folderId || 0 );
}

function ReplaceFile( { attachment, onClose, picker } ) {
	const inputId = useId();
	const [ file, setFile ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { mediaId, filename, mime } = attachment;
	const submit = async ( event ) => {
		event.preventDefault();
		if ( busy || ! file ) {
			return;
		}
		setBusy( true );
		setError( '' );
		const body = new FormData();
		body.set( 'file', file );
		try {
			await apiFetch( {
				path: `/foldsnap/v1/media/${ mediaId }/replace`,
				method: 'POST',
				body,
			} );
			if ( picker ) {
				onClose();
				void getPickerFolderId( mediaId ).then( refreshPickerTotals );
				// Refresh the shared model without leaving the editor or changing its selection.
				window.wp.media
					.attachment( mediaId )
					.fetch()
					.fail( () => window.foldsnap?.refreshGrid?.() );
				return;
			}
			await flushPendingSaves();
			window.location.reload();
		} catch ( failure ) {
			setError(
				failure?.message ||
					__( 'The file could not be replaced.', 'foldsnap' )
			);
			setBusy( false );
		}
	};

	return (
		<Modal
			title={ __( 'Replace file', 'foldsnap' ) }
			bodyOpenClassName="foldsnap-modal-open"
			overlayClassName="foldsnap-modal-overlay"
			className="foldsnap-replace-modal"
			onRequestClose={ busy ? undefined : onClose }
			isDismissible={ ! busy }
			shouldCloseOnClickOutside={ false }
			shouldCloseOnEsc={ ! busy }
		>
			<form onSubmit={ submit }>
				<p className="foldsnap-replace-modal__filename">
					{ sprintf(
						/* translators: %s: current filename. */
						__( 'Current file: %s', 'foldsnap' ),
						filename
					) }
				</p>
				<p>
					{ __(
						'Choose a new file in the same format. The filename, URL and folder will stay the same.',
						'foldsnap'
					) }
				</p>
				<label htmlFor={ inputId }>
					{ __( 'New file', 'foldsnap' ) }
				</label>
				<p>
					<input
						type="file"
						id={ inputId }
						accept={ mime }
						disabled={ busy }
						onChange={ ( event ) => {
							setFile( event.target.files[ 0 ] || null );
							setError( '' );
						} }
					/>
				</p>
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This replaces the file everywhere it is used on this site and removes previous image edits.',
						'foldsnap'
					) }
					{ ! picker &&
						' ' +
							__(
								'The page will reload. Save any unsaved changes first.',
								'foldsnap'
							) }
				</Notice>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<div className="foldsnap-confirm-actions">
					<Button
						variant="tertiary"
						onClick={ onClose }
						disabled={ busy }
					>
						{ __( 'Cancel', 'foldsnap' ) }
					</Button>
					<Button
						type="submit"
						variant="primary"
						disabled={ ! file || busy }
						isBusy={ busy }
					>
						{ __( 'Replace file', 'foldsnap' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

export function openMediaReplace( attachment, trigger ) {
	if ( document.getElementById( 'foldsnap-media-replace' ) ) {
		return;
	}
	const host = document.createElement( 'div' );
	host.id = 'foldsnap-media-replace';
	document.body.appendChild( host );
	const root = createRoot( host );
	const close = () => {
		root.unmount();
		host.remove();
		trigger.focus();
	};
	const picker =
		!! trigger.closest( '.media-modal' ) &&
		! trigger.closest( '.edit-attachment-frame' );
	root.render(
		<ReplaceFile
			attachment={ attachment }
			picker={ picker }
			onClose={ close }
		/>
	);
}

/** Bind both the native grid details view and the standalone Edit Media action. */
export default function initMediaReplace() {
	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest?.( 'button.foldsnap-replace-file' );
		if ( button ) {
			openMediaReplace( button.dataset, button );
		}
	} );
}
