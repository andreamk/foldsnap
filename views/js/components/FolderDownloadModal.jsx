import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { Button, Modal, Notice, ToggleControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { downloadFolder } from '../utils/folder-download';
import formatSize from '../utils/format-size';

/**
 * Choose archive contents and preview the files selected by the archive builder.
 *
 * @param {Object}     props         Component props.
 * @param {Object}     props.folder  Folder to download.
 * @param {() => void} props.onClose Close callback.
 */
export default function FolderDownloadModal( { folder, onClose } ) {
	const [ includeVariants, setIncludeVariants ] = useState( false );
	const [ includeSubfolders, setIncludeSubfolders ] = useState( true );
	const [ summary, setSummary ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const mode = includeVariants ? 'all' : 'originals';

	useEffect( () => {
		let cancelled = false;
		setLoading( true );
		setSummary( null );
		setError( '' );
		const params = new URLSearchParams( {
			mode,
			include_subfolders: includeSubfolders ? '1' : '0',
		} );
		apiFetch( {
			path: `/foldsnap/v1/folders/${ folder.id }/download-summary?${ params }`,
		} )
			.then( ( response ) => {
				if ( ! cancelled ) {
					setSummary( response );
				}
			} )
			.catch( ( failure ) => {
				if ( ! cancelled ) {
					setError(
						failure.message ||
							__(
								'Download details could not be loaded.',
								'foldsnap'
							)
					);
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setLoading( false );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ folder.id, mode, includeSubfolders ] );

	return (
		<Modal
			bodyOpenClassName="foldsnap-modal-open"
			overlayClassName="foldsnap-modal-overlay"
			className="foldsnap-download-modal"
			title={ createInterpolateElement(
				/* translators: <folder/>: folder name. */
				__( 'Download folder <folder/>', 'foldsnap' ),
				{
					folder: (
						<span className="foldsnap-modal-folder-name">
							{ folder.name }
						</span>
					),
				}
			) }
			onRequestClose={ onClose }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="foldsnap-download-options">
				<ToggleControl
					label={ __( 'Include all variants', 'foldsnap' ) }
					help={
						includeVariants
							? __(
									'Original uploads, resized images and editor backups.',
									'foldsnap'
								)
							: __(
									'Only the original upload for each media item.',
									'foldsnap'
								)
					}
					name="includeVariants"
					checked={ includeVariants }
					onChange={ setIncludeVariants }
				/>
				<ToggleControl
					label={ __( 'Include subfolders', 'foldsnap' ) }
					help={
						includeSubfolders
							? __(
									'Download the entire folder tree, preserving its structure.',
									'foldsnap'
								)
							: __(
									'Download only files directly in this folder.',
									'foldsnap'
								)
					}
					name="includeSubfolders"
					checked={ includeSubfolders }
					onChange={ setIncludeSubfolders }
				/>
			</div>
			<div
				className="foldsnap-download-summary"
				data-file-count={ summary?.file_count }
				data-total-size={ summary?.total_size }
				aria-live="polite"
				aria-busy={ loading }
			>
				{ loading && (
					<p>{ __( 'Calculating download…', 'foldsnap' ) }</p>
				) }
				{ ! loading && summary && (
					<>
						<p>
							{ sprintf(
								/* translators: 1: number of files, 2: formatted file size. */ __(
									'Files: %1$d · Total size: %2$s',
									'foldsnap'
								),
								summary.file_count,
								formatSize( summary.total_size )
							) }
						</p>
						<p className="foldsnap-description">
							{ __( 'Size before ZIP compression.', 'foldsnap' ) }
						</p>
						{ summary.skipped_count > 0 && (
							<p className="foldsnap-description">
								{ __(
									'Files unavailable on this site are excluded.',
									'foldsnap'
								) }
							</p>
						) }
					</>
				) }
			</div>
			<div className="foldsnap-confirm-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Cancel', 'foldsnap' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ loading || ! summary || !! error }
					onClick={ () => {
						downloadFolder( folder.id, mode, includeSubfolders );
						onClose();
					} }
				>
					{ __( 'Download ZIP', 'foldsnap' ) }
				</Button>
			</div>
		</Modal>
	);
}
