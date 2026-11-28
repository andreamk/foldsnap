import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import {
	Button,
	Modal,
	Spinner,
	Icon,
	TextControl,
} from '@wordpress/components';
import {
	chevronDown,
	chevronRight,
	dragHandle,
	home,
	moreVertical,
} from '@wordpress/icons';
import { useDispatch, useSelect } from '@wordpress/data';
import { useDndContext, useDraggable, useDroppable } from '@dnd-kit/core';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store/constants';
import { getLibraryUploadAction } from '../services/upload-destination';
import FolderMetrics from './FolderMetrics';
import FoldSnapTooltip from './FoldSnapTooltip';
import FolderRowMetrics from './FolderRowMetrics';
import FolderDestinationModal from './FolderDestinationModal';
import FolderDownloadModal from './FolderDownloadModal';
import FolderDeleteModal from './FolderDeleteModal';
import FolderContextMenu from './FolderContextMenu';

/**
 * Create a virtual Popover anchor at viewport coordinates.
 *
 * @param {Document} ownerDocument Anchor document.
 * @param {number}   x             Horizontal viewport coordinate.
 * @param {number}   y             Vertical viewport coordinate.
 * @return {Object} Popover virtual anchor.
 */
const createContextMenuAnchor = ( ownerDocument, x, y ) => ( {
	ownerDocument,
	getBoundingClientRect: () => ( {
		x,
		y,
		top: y,
		right: x,
		bottom: y,
		left: x,
		width: 0,
		height: 0,
		toJSON: () => ( {} ),
	} ),
} );

/**
 * Renders a single folder node in the lazy-loaded tree.
 *
 * Reads the folder, expansion, fetch state and children list directly from
 * the store via `folderId` (no folder object passed down) so a parent's
 * mutation doesn't force an unrelated subtree to re-render.
 *
 * Children list is rendered only when `isExpanded` AND children have been
 * loaded; while a fetch is in flight a small spinner stands in.
 *
 * @param {Object}                     props                  Component props.
 * @param {number}                     props.folderId         Folder term ID.
 * @param {number|null}                props.selectedFolderId Currently selected folder ID.
 * @param {(folderId: number) => void} props.onSelect         Selection callback.
 * @param {string}                     props.parentPath       Full path of the parent folder.
 * @param {number}                     props.depth            Nesting depth (0 = root).
 * @param {(folderId: number) => void} props.onAddSubfolder   Open create-modal with parent pre-set.
 * @return {JSX.Element|null} Rendered folder item, or null if folder not in store.
 */
const FolderItem = ( {
	folderId,
	selectedFolderId,
	onSelect,
	depth = 0,
	parentPath = '',
	onAddSubfolder,
} ) => {
	const [ showMoveModal, setShowMoveModal ] = useState( false );
	const [ showDownloadModal, setShowDownloadModal ] = useState( false );
	const [ showDeleteConfirm, setShowDeleteConfirm ] = useState( false );
	const [ showRenameModal, setShowRenameModal ] = useState( false );
	const [ renameValue, setRenameValue ] = useState( '' );
	const [ mutationError, setMutationError ] = useState( '' );
	const [ isMutating, setIsMutating ] = useState( false );
	const [ contextMenuAnchor, setContextMenuAnchor ] = useState( null );
	const [ menuKeyboardFocus, setMenuKeyboardFocus ] = useState( false );
	const { active: draggedFolder } = useDndContext();
	const rowRef = useRef( null );

	const { folder, isExpanded, isFetching, children, pagination } = useSelect(
		( select ) => {
			const store = select( STORE_NAME );
			return {
				pagination: store.getParentPagination( folderId ),
				folder: store.getFolderById( folderId ),
				isExpanded: store.isFolderExpanded( folderId ),
				isFetching: store.isFolderFetching( folderId ),
				children: store.getChildrenOf( folderId ),
			};
		},
		[ folderId ]
	);

	const {
		deleteFolder,
		expandFolder,
		collapseFolder,
		updateFolder,
		loadMoreChildren,
	} = useDispatch( STORE_NAME );

	const dropData = {
		type: 'folder',
		folderId,
		isRoot: folder?.is_root === true,
		isExpanded,
	};
	const { isOver: isBefore, setNodeRef: setBeforeRef } = useDroppable( {
		id: `folder-before-${ folderId }`,
		data: { ...dropData, position: 'before' },
		disabled: folder?.is_root === true,
	} );
	const { isOver: isAfter, setNodeRef: setAfterRef } = useDroppable( {
		id: `folder-after-${ folderId }`,
		data: { ...dropData, position: 'after' },
		disabled: folder?.is_root === true || isExpanded,
	} );
	const { isOver: isInside, setNodeRef: setInsideRef } = useDroppable( {
		id: `folder-drop-${ folderId }`,
		data: { ...dropData, position: 'inside' },
	} );
	const {
		attributes,
		listeners,
		setNodeRef: setDraggableRef,
		setActivatorNodeRef,
		isDragging,
	} = useDraggable( {
		id: folderId,
		data: { type: 'folder', folderId },
		disabled: folder?.is_root === true,
	} );
	const setRowRef = useCallback(
		( node ) => {
			rowRef.current = node;
			setDraggableRef( node );
			setBeforeRef( node );
			setAfterRef( node );
			setInsideRef( node );
		},
		[ setDraggableRef, setBeforeRef, setAfterRef, setInsideRef ]
	);

	const hasFolder = !! folder;
	useEffect( () => {
		if ( selectedFolderId !== folderId || ! hasFolder ) {
			return;
		}
		const frame = window.requestAnimationFrame( () => {
			const row = rowRef.current;
			const scroller = row?.closest( '.foldsnap-folder-tree__scroll' );
			if ( ! scroller ) {
				return;
			}
			const bounds = row.getBoundingClientRect();
			const viewport = scroller.getBoundingClientRect();
			if ( bounds.top < viewport.top ) {
				scroller.scrollTop += bounds.top - viewport.top;
			} else if ( bounds.bottom > viewport.bottom ) {
				scroller.scrollTop += bounds.bottom - viewport.bottom;
			}
		} );
		return () => window.cancelAnimationFrame( frame );
	}, [ selectedFolderId, folderId, hasFolder ] );

	useEffect( () => {
		if (
			! draggedFolder ||
			! isInside ||
			isExpanded ||
			! folder?.has_children
		) {
			return;
		}
		const timer = setTimeout( () => expandFolder( folderId ), 500 );
		return () => clearTimeout( timer );
	}, [
		draggedFolder,
		isInside,
		isExpanded,
		folder?.has_children,
		folderId,
		expandFolder,
	] );

	if ( ! folder ) {
		return null;
	}

	const isRoot = folder.is_root === true;
	const hasChildren = isRoot || folder.has_children === true;
	const isSelected = selectedFolderId === folder.id;
	const handleToggleExpand = ( e ) => {
		e.stopPropagation();
		if ( isExpanded ) {
			collapseFolder( folder.id );
		} else {
			expandFolder( folder.id );
		}
	};

	const handleSelect = () => {
		onSelect( folder.id );
	};

	const handleDoubleClick = ( event ) => {
		if ( event.target.closest( 'button' ) ) {
			return;
		}
		if ( hasChildren ) {
			handleToggleExpand( event );
		}
		handleSelect();
	};

	const openRenameModal = () => {
		setRenameValue( folder.name );
		setMutationError( '' );
		setShowRenameModal( true );
	};

	const openDeleteModal = () => {
		setMutationError( '' );
		setShowDeleteConfirm( true );
	};

	const handleContextMenu = ( event ) => {
		setMenuKeyboardFocus( false );
		event.preventDefault();
		event.stopPropagation();
		setContextMenuAnchor(
			createContextMenuAnchor(
				event.currentTarget.ownerDocument,
				event.clientX,
				event.clientY
			)
		);
	};

	const handleKeyDown = ( event ) => {
		if ( event.target !== event.currentTarget ) {
			return;
		}
		if ( event.key === 'Enter' || event.key === ' ' ) {
			event.preventDefault();
			handleSelect();
			return;
		}
		if (
			event.key !== 'ContextMenu' &&
			! ( event.shiftKey && event.key === 'F10' )
		) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();
		const rect = event.currentTarget.getBoundingClientRect();
		setMenuKeyboardFocus( true );
		setContextMenuAnchor(
			createContextMenuAnchor(
				event.currentTarget.ownerDocument,
				rect.left + 24,
				rect.top + rect.height / 2
			)
		);
	};

	const trimmedRename = renameValue.trim();
	const isRenameInvalid = ! trimmedRename || trimmedRename === folder.name;

	const handleRenameSubmit = async () => {
		if ( isRenameInvalid || isMutating ) {
			return;
		}
		setMutationError( '' );
		setIsMutating( true );
		try {
			await updateFolder( folder.id, { name: trimmedRename } );
			setShowRenameModal( false );
		} catch ( error ) {
			setMutationError(
				error?.message ??
					__( 'Folder could not be renamed.', 'foldsnap' )
			);
		} finally {
			setIsMutating( false );
		}
	};

	const folderPath = parentPath
		? `${ parentPath } / ${ folder.name }`
		: folder.name;
	const indentStyle = { paddingLeft: depth * 16 + 'px' };

	return (
		<div>
			<FoldSnapTooltip
				content={ <FolderMetrics folder={ folder } /> }
				disabled={
					!! draggedFolder ||
					!! contextMenuAnchor ||
					showMoveModal ||
					showDownloadModal ||
					showRenameModal ||
					showDeleteConfirm
				}
			>
				<div
					ref={ setRowRef }
					className={ [
						'foldsnap-folder-item',
						isSelected ? 'foldsnap-folder-item--selected' : '',
						isInside ? 'foldsnap-folder-item--drag-over' : '',
						isBefore ? 'foldsnap-folder-item--drop-before' : '',
						isAfter ? 'foldsnap-folder-item--drop-after' : '',
						isDragging ? 'foldsnap-folder-item--dragging' : '',
						contextMenuAnchor
							? 'foldsnap-folder-item--context-open'
							: '',
					]
						.filter( Boolean )
						.join( ' ' ) }
					style={ indentStyle }
					role="button"
					tabIndex={ 0 }
					data-folder-id={ folder.id }
					onClick={ handleSelect }
					onDoubleClick={ handleDoubleClick }
					onContextMenu={ handleContextMenu }
					onKeyDown={ handleKeyDown }
				>
					{ ! isRoot && (
						<button
							type="button"
							ref={ setActivatorNodeRef }
							className="foldsnap-folder-item__drag-handle"
							{ ...listeners }
							{ ...attributes }
							aria-label={ __( 'Drag to reorder', 'foldsnap' ) }
							onClick={ ( e ) => e.stopPropagation() }
						>
							<Icon icon={ dragHandle } size={ 18 } />
						</button>
					) }

					{ hasChildren ? (
						<button
							type="button"
							className="foldsnap-folder-item__chevron"
							aria-expanded={ isExpanded }
							onClick={ handleToggleExpand }
							aria-label={
								isExpanded
									? __( 'Collapse', 'foldsnap' )
									: __( 'Expand', 'foldsnap' )
							}
						>
							<Icon
								icon={ isExpanded ? chevronDown : chevronRight }
								size={ 20 }
							/>
						</button>
					) : (
						<span className="foldsnap-folder-item__chevron foldsnap-folder-item__chevron--empty" />
					) }

					{ isRoot && (
						<span
							className="foldsnap-folder-item__icon"
							aria-label={ __( 'Root folder', 'foldsnap' ) }
						>
							<Icon icon={ home } size={ 16 } />
						</span>
					) }

					{ folder.color && (
						<span
							className="foldsnap-folder-item__color-dot"
							style={ { backgroundColor: folder.color } }
							aria-hidden="true"
						/>
					) }

					<span className="foldsnap-folder-item__name">
						{ folder.name }
					</span>

					<FolderRowMetrics folder={ folder } />
					<button
						type="button"
						className="foldsnap-folder-item__actions"
						aria-label={ sprintf(
							/* translators: %s: folder name. */ __(
								'Actions for %s',
								'foldsnap'
							),
							folder.name
						) }
						aria-haspopup="menu"
						aria-expanded={ !! contextMenuAnchor }
						onClick={ ( event ) => {
							event.stopPropagation();
							setMenuKeyboardFocus( event.detail === 0 );
							const rect =
								event.currentTarget.getBoundingClientRect();
							setContextMenuAnchor(
								createContextMenuAnchor(
									event.currentTarget.ownerDocument,
									rect.left,
									rect.bottom
								)
							);
						} }
					>
						<Icon icon={ moreVertical } size={ 20 } />
					</button>
				</div>
			</FoldSnapTooltip>

			{ contextMenuAnchor && (
				<FolderContextMenu
					anchor={ contextMenuAnchor }
					openedWithKeyboard={ menuKeyboardFocus }
					isRoot={ isRoot }
					onClose={ () => setContextMenuAnchor( null ) }
					onAddSubfolder={ () => onAddSubfolder( folder.id ) }
					onUpload={ getLibraryUploadAction(
						folder.id,
						handleSelect
					) }
					onRename={ openRenameModal }
					onMove={ () => setShowMoveModal( true ) }
					onDownload={ () => setShowDownloadModal( true ) }
					onDelete={ openDeleteModal }
				/>
			) }

			{ isExpanded && (
				<div className="foldsnap-folder-item__children">
					{ isFetching && children.length === 0 && (
						<div className="foldsnap-folder-item__loading">
							<Spinner />
						</div>
					) }
					<>
						{ children.map( ( child ) => (
							<FolderItem
								key={ child.id }
								folderId={ child.id }
								selectedFolderId={ selectedFolderId }
								onSelect={ onSelect }
								depth={ isRoot ? 0 : depth + 1 }
								parentPath={ folderPath }
								onAddSubfolder={ onAddSubfolder }
							/>
						) ) }
					</>
					{ pagination?.page < pagination?.totalPages && (
						<Button
							variant="secondary"
							disabled={ isFetching }
							data-action="load-more"
							onClick={ () => loadMoreChildren( folderId ) }
						>
							{ __( 'Load more folders', 'foldsnap' ) }
						</Button>
					) }
				</div>
			) }

			{ mutationError && ! showRenameModal && ! showDeleteConfirm && (
				<p role="alert">{ mutationError }</p>
			) }
			{ showMoveModal && (
				<FolderDestinationModal
					title={ createInterpolateElement(
						/* translators: <folder/>: folder name. */
						__( 'Move folder <folder/>', 'foldsnap' ),
						{
							folder: (
								<span className="foldsnap-modal-folder-name">
									{ folder.name }
								</span>
							),
						}
					) }
					excludedId={ folderId }
					onClose={ () => setShowMoveModal( false ) }
					onMove={ ( parentId ) =>
						updateFolder( folderId, { parentId } )
					}
				/>
			) }
			{ showDownloadModal && (
				<FolderDownloadModal
					folder={ folder }
					onClose={ () => setShowDownloadModal( false ) }
				/>
			) }

			{ showRenameModal && (
				<Modal
					className="foldsnap-rename-modal"
					bodyOpenClassName="foldsnap-modal-open"
					overlayClassName="foldsnap-modal-overlay"
					title={ createInterpolateElement(
						/* translators: <folder/>: folder name. */
						__( 'Rename folder <folder/>', 'foldsnap' ),
						{
							folder: (
								<span className="foldsnap-modal-folder-name">
									{ folder.name }
								</span>
							),
						}
					) }
					onRequestClose={ () => setShowRenameModal( false ) }
					size="small"
				>
					{ mutationError && (
						<div className="notice notice-error inline">
							<p>{ mutationError }</p>
						</div>
					) }
					<TextControl
						label={ __( 'Folder name', 'foldsnap' ) }
						value={ renameValue }
						onChange={ setRenameValue }
						onKeyDown={ ( e ) => {
							if ( e.key === 'Enter' && ! isRenameInvalid ) {
								handleRenameSubmit();
							}
						} }
					/>
					<div className="foldsnap-confirm-actions">
						<Button
							variant="tertiary"
							onClick={ () => setShowRenameModal( false ) }
						>
							{ __( 'Cancel', 'foldsnap' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ handleRenameSubmit }
							disabled={ isRenameInvalid || isMutating }
							isBusy={ isMutating }
						>
							{ __( 'Rename', 'foldsnap' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ showDeleteConfirm && (
				<FolderDeleteModal
					folder={ folder }
					folderPath={ folderPath }
					onClose={ () => setShowDeleteConfirm( false ) }
					onDelete={ async ( mediaAction ) => {
						await deleteFolder( folder.id, mediaAction );
						if ( window.foldsnap_data?.mediaMode === 'list' ) {
							window.location.reload();
						} else {
							window.foldsnap?.refreshGrid?.();
						}
					} }
				/>
			) }
		</div>
	);
};

export default FolderItem;
