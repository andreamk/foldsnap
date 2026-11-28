import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { Button, Modal, Notice, RadioControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

/**
 * Choose what happens to all media when deleting a folder tree.
 *
 * @param {Object}                            props            Component props.
 * @param {Object}                            props.folder     Folder being deleted.
 * @param {string}                            props.folderPath Full path of the folder being deleted.
 * @param {(action: string) => Promise<void>} props.onDelete   Delete callback receiving the media policy.
 * @param {() => void}                        props.onClose    Close callback.
 */
export default function FolderDeleteModal( {
	folder,
	folderPath,
	onDelete,
	onClose,
} ) {
	const [ mediaAction, setMediaAction ] = useState( 'root' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ summary, setSummary ] = useState( null );
	useEffect( () => {
		let cancelled = false;
		setSummary( null );
		setError( '' );
		apiFetch( {
			path: `/foldsnap/v1/folders/${ folder.id }/deletion-summary`,
		} )
			.then( ( response ) => {
				if ( ! cancelled ) {
					setSummary( response );
				}
			} )
			.catch( ( failure ) => {
				if ( ! cancelled ) {
					setError(
						failure?.message ||
							__(
								'Folder contents could not be loaded.',
								'foldsnap'
							)
					);
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ folder.id ] );
	const remove = async () => {
		if ( busy || ! summary ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await onDelete( mediaAction );
			onClose();
		} catch ( failure ) {
			setError(
				failure?.message ||
					__( 'Folder could not be deleted.', 'foldsnap' )
			);
		} finally {
			setBusy( false );
		}
	};
	return (
		<Modal
			className="foldsnap-delete-modal"
			bodyOpenClassName="foldsnap-modal-open"
			overlayClassName="foldsnap-modal-overlay"
			title={ createInterpolateElement(
				/* translators: <folder/>: folder name. */
				__( 'Delete folder <folder/>', 'foldsnap' ),
				{
					folder: (
						<span className="foldsnap-modal-folder-name">
							{ folder.name }
						</span>
					),
				}
			) }
			onRequestClose={ busy ? () => {} : onClose }
			size="small"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p
				className="foldsnap-delete-folder-path"
				data-folder-id={ folder.id }
			>
				<strong>
					{ folderPath.slice( 0, -folder.name.length ) }
					<span className="foldsnap-modal-folder-name">
						{ folder.name }
					</span>
				</strong>
			</p>
			<p
				aria-live="polite"
				data-subfolders={ summary?.subfolder_count }
				data-media={ summary?.media_count }
			>
				{ summary
					? createInterpolateElement(
							/* translators: <folders/>: subfolder count; <media/>: media file count. */
							__(
								'This folder contains <folders/> and <media/>.',
								'foldsnap'
							),
							{
								folders: (
									<strong>
										{ sprintf(
											/* translators: %d: number of descendant folders. */
											_n(
												'%d subfolder',
												'%d subfolders',
												summary.subfolder_count,
												'foldsnap'
											),
											summary.subfolder_count
										) }
									</strong>
								),
								media: (
									<strong>
										{ sprintf(
											/* translators: %d: number of media files in the complete folder tree. */
											_n(
												'%d media file',
												'%d media files',
												summary.media_count,
												'foldsnap'
											),
											summary.media_count
										) }
									</strong>
								),
							}
						)
					: ! error && __( 'Loading folder contents…', 'foldsnap' ) }
			</p>
			<RadioControl
				selected={ mediaAction }
				onChange={ setMediaAction }
				disabled={ busy }
				options={ [
					{
						label: (
							<strong>
								{ __( 'Move media files to Root', 'foldsnap' ) }
							</strong>
						),
						value: 'root',
					},

					{
						label: createInterpolateElement(
							/* translators: <strong> highlights the action label. */
							__(
								'<strong>Delete media files permanently.</strong> All media files in this folder and its subfolders will be permanently lost. This action cannot be undone.',
								'foldsnap'
							),
							{ strong: <strong /> }
						),
						value: 'delete',
					},
				] }
			/>

			<div className="foldsnap-confirm-actions">
				<Button
					variant="tertiary"
					disabled={ busy }
					onClick={ onClose }
				>
					{ __( 'Cancel', 'foldsnap' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					disabled={ busy || ! summary }
					isBusy={ busy }
					onClick={ remove }
				>
					{ mediaAction === 'delete'
						? __(
								'Delete folder and media permanently',
								'foldsnap'
							)
						: __( 'Delete folder', 'foldsnap' ) }
				</Button>
			</div>
		</Modal>
	);
}
