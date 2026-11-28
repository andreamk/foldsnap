import { createRoot, useId, useState } from '@wordpress/element';
import { dispatch, select } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import formatSize from '../utils/format-size';
import { STORE_NAME } from '../store/constants';
import { getEffectiveFolderId } from './upload-folder-bridge';

let openImport;

/** Open the importer for the folder selected when the upload button is used. */
export const requestMediaZipImport = () => {
	openImport?.();
};

function MediaZipImport( { folderId, destination, onClose } ) {
	const inputId = useId();
	const [ archive, setArchive ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ result, setResult ] = useState( null );
	const maxSize = window.foldsnap_data.zipImportMaxSize;

	const submit = async ( event ) => {
		event.preventDefault();
		if ( busy || ! archive || result ) {
			return;
		}
		if ( archive.size === 0 || archive.size > maxSize ) {
			setError(
				__(
					'Choose a ZIP archive within the upload size limit.',
					'foldsnap'
				)
			);
			return;
		}
		setBusy( true );
		setError( '' );
		const body = new FormData();
		body.set( 'archive', archive );
		body.set( 'folder_id', String( folderId ) );
		try {
			const response = await apiFetch( {
				path: '/foldsnap/v1/media/import-zip',
				method: 'POST',
				body,
			} );
			setResult( response );
			window.foldsnap?.refreshGrid?.();
			void dispatch( STORE_NAME ).applyZipImport( response, folderId );
		} catch ( failure ) {
			setError(
				failure.message || __( 'The ZIP import failed.', 'foldsnap' )
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Modal
			bodyOpenClassName="foldsnap-modal-open"
			overlayClassName="foldsnap-modal-overlay"
			className="foldsnap-zip-import-modal"
			title={ __( 'Import media from ZIP', 'foldsnap' ) }
			onRequestClose={ busy ? undefined : onClose }
			isDismissible={ ! busy }
			shouldCloseOnClickOutside={ false }
			shouldCloseOnEsc={ ! busy }
		>
			<p data-folder-id={ folderId }>
				{ sprintf(
					/* translators: %s: chosen folder path. */
					__( 'Destination: %s', 'foldsnap' ),
					destination
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ result ? (
				<>
					<Notice
						status={ result.skipped.length ? 'warning' : 'success' }
						isDismissible={ false }
					>
						{ sprintf(
							/* translators: 1: files imported, 2: folders created, 3: entries skipped. */
							__(
								'Files imported: %1$d. Folders created: %2$d. Entries skipped: %3$d.',
								'foldsnap'
							),
							result.imported,
							result.folders_created,
							result.skipped.length
						) }
					</Notice>
					{ result.skipped.length > 0 && (
						<ul className="foldsnap-zip-import-skipped">
							{ result.skipped.map( ( name ) => (
								<li key={ name } data-entry={ name }>
									{ name }
								</li>
							) ) }
						</ul>
					) }
					<div className="foldsnap-confirm-actions">
						<Button
							variant="primary"
							onClick={ onClose }
							disabled={ busy }
						>
							{ __( 'Done', 'foldsnap' ) }
						</Button>
					</div>
				</>
			) : (
				<form onSubmit={ submit }>
					<label htmlFor={ inputId }>
						{ __( 'ZIP archive', 'foldsnap' ) }
					</label>
					<p>
						<input
							id={ inputId }
							type="file"
							accept=".zip,application/zip"
							disabled={ busy }
							onChange={ ( event ) => {
								setArchive( event.target.files[ 0 ] || null );
								setError( '' );
							} }
						/>
					</p>
					<p className="foldsnap-description">
						{ sprintf(
							/* translators: %s: maximum archive upload size. */
							__(
								'Folder structure is preserved. Maximum ZIP size: %s.',
								'foldsnap'
							),
							formatSize( maxSize )
						) }
					</p>
					<div className="foldsnap-confirm-actions">
						<Button
							variant="secondary"
							onClick={ onClose }
							disabled={ busy }
						>
							{ __( 'Cancel', 'foldsnap' ) }
						</Button>
						<Button
							type="submit"
							variant="primary"
							disabled={ ! archive || busy }
							isBusy={ busy }
						>
							{ busy
								? __( 'Importing…', 'foldsnap' )
								: __( 'Import ZIP', 'foldsnap' ) }
						</Button>
					</div>
				</form>
			) }
		</Modal>
	);
}

/** Mount one shared dialog for native upload panels on the current page. */
export default function initMediaZipImport() {
	if ( ! window.foldsnap_data.zipImportMaxSize ) {
		return;
	}
	const host = document.createElement( 'div' );
	document.body.appendChild( host );
	const root = createRoot( host );
	openImport = () => {
		root.render(
			<MediaZipImport
				folderId={ getEffectiveFolderId() }
				destination={ select( STORE_NAME ).getUploadDestination() }
				onClose={ () => root.render( null ) }
			/>
		);
	};
}
