import ActionMenu from './ActionMenu';
import { MenuItem } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { STORE_NAME } from '../store/constants';
import { __ } from '@wordpress/i18n';

/**
 * Context menu for one folder row.
 *
 * Real folders expose additional mutations and recursive archive download.
 *
 * @param {Object}                                      props                    Component props.
 * @param {number}                                      props.folderId           Target folder.
 * @param {Object}                                      props.anchor             Popover virtual anchor.
 * @param {boolean}                                     props.openedWithKeyboard Whether to focus the first item.
 * @param {boolean}                                     props.isRoot             Whether the target is Root.
 * @param {() => void}                                  props.onClose            Close callback.
 * @param {() => void}                                  props.onAddSubfolder     Add-child callback.
 * @param {() => void}                                  props.onUpload           Open the native library uploader.
 * @param {() => void}                                  props.onRename           Rename callback.
 * @param {() => void}                                  props.onDownload         Open download options.
 * @param {() => void}                                  props.onDelete           Delete callback.
 * @param {(id: number, path: string) => Promise<void>} props.onMove             Open destination dialog.
 * @return {JSX.Element} Folder context menu.
 */
const FolderContextMenu = ( {
	folderId,
	anchor,
	openedWithKeyboard = false,
	isRoot,
	onClose,
	onAddSubfolder,
	onUpload,
	onRename,
	onDownload,
	onDelete,
	onMove,
} ) => {
	const pinned = useSelect(
		( select ) => select( STORE_NAME ).getPinnedIds().includes( folderId ),
		[ folderId ]
	);
	const { togglePin } = useDispatch( STORE_NAME );
	const invoke = ( callback ) => {
		onClose();
		callback();
	};

	return (
		<ActionMenu
			type="folder"
			label={ __( 'Folder actions', 'foldsnap' ) }
			anchor={ anchor }
			openedWithKeyboard={ openedWithKeyboard }
			onClose={ onClose }
		>
			<MenuItem
				data-action="create"
				onClick={ () => invoke( onAddSubfolder ) }
			>
				{ __( 'Add folder', 'foldsnap' ) }
			</MenuItem>
			{ onUpload && (
				<MenuItem
					data-action="upload"
					onClick={ () => invoke( onUpload ) }
				>
					{ __( 'Upload images', 'foldsnap' ) }
				</MenuItem>
			) }
			{ ! isRoot && (
				<>
					<MenuItem
						data-action="rename"
						onClick={ () => invoke( onRename ) }
					>
						{ __( 'Rename', 'foldsnap' ) }
					</MenuItem>
					<MenuItem
						data-action="move"
						onClick={ () => invoke( onMove ) }
					>
						{ __( 'Move to folder…', 'foldsnap' ) }
					</MenuItem>
					<MenuItem
						data-action="pin"
						onClick={ () => invoke( () => togglePin( folderId ) ) }
					>
						{ pinned
							? __( 'Unpin from Quick Access', 'foldsnap' )
							: __( 'Pin to Quick Access', 'foldsnap' ) }
					</MenuItem>
					<MenuItem
						data-action="download"
						onClick={ () => invoke( onDownload ) }
					>
						{ __( 'Download…', 'foldsnap' ) }
					</MenuItem>
					<MenuItem
						data-action="delete"
						isDestructive
						onClick={ () => invoke( onDelete ) }
					>
						{ __( 'Delete', 'foldsnap' ) }
					</MenuItem>
				</>
			) }
		</ActionMenu>
	);
};

export default FolderContextMenu;
