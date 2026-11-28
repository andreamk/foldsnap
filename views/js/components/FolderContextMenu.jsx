import { useEffect, useRef } from '@wordpress/element';
import { MenuItem, Popover } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Context menu for one folder row.
 *
 * Real folders expose additional mutations and recursive archive download.
 *
 * @param {Object}                                      props                    Component props.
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
	const menuRef = useRef( null );
	useEffect( () => {
		const ownerDocument = anchor.ownerDocument;
		const dismissOutside = ( event ) => {
			if ( ! menuRef.current?.contains( event.target ) ) {
				onClose();
			}
		};
		const dismissOnEscape = ( event ) => {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				event.stopPropagation();
				onClose();
			}
		};
		ownerDocument.addEventListener( 'pointerdown', dismissOutside, true );
		ownerDocument.addEventListener( 'keydown', dismissOnEscape, true );
		return () => {
			ownerDocument.removeEventListener(
				'pointerdown',
				dismissOutside,
				true
			);
			ownerDocument.removeEventListener(
				'keydown',
				dismissOnEscape,
				true
			);
		};
	}, [ anchor, onClose ] );

	const invoke = ( callback ) => {
		onClose();
		callback();
	};

	return (
		<Popover
			anchor={ anchor }
			focusOnMount={ openedWithKeyboard ? 'firstElement' : false }
			placement="bottom-start"
			noArrow
			onClose={ onClose }
			className="foldsnap-folder-context-menu"
		>
			<div
				ref={ menuRef }
				className="foldsnap-folder-context-menu__items"
				role="menu"
				aria-label={ __( 'Folder actions', 'foldsnap' ) }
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
			</div>
		</Popover>
	);
};

export default FolderContextMenu;
