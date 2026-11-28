import { ResizableBox, Notice } from '@wordpress/components';
import {
	createPortal,
	useCallback,
	useRef,
	useState,
} from '@wordpress/element';
import { Icon, archive } from '@wordpress/icons';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	DndContext,
	DragOverlay,
	PointerSensor,
	pointerWithin,
	useSensor,
	useSensors,
} from '@dnd-kit/core';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../store/constants';
import {
	PREF_KEYS,
	getInitialPreferences,
	savePreference,
} from '../preferences';
import FolderTree from './FolderTree';
import SidebarSettings from './SidebarSettings';

/**
 * Stable row hitboxes: before / inside / after, without moving siblings.
 * Exclude the source and its descendants from every possible operation.
 *
 * @param {Object}                             args          dnd-kit collision arguments.
 * @param {(id: number) => (Object|undefined)} getFolderById Read a folder's parent chain.
 * @return {Array} The single intended drop target.
 */
export const folderCollisionDetection = (
	args,
	getFolderById = () => undefined
) => {
	const sourceId = args.active?.data.current?.folderId;
	const droppableContainers = args.droppableContainers.filter(
		( container ) => {
			const data = container.data.current;
			if ( data?.type !== 'folder' ) {
				return false;
			}
			let id = data.folderId;
			const visited = new Set();
			while ( typeof id === 'number' && ! visited.has( id ) ) {
				if ( id === sourceId ) {
					return false;
				}
				visited.add( id );
				id = getFolderById( id )?.parent_id;
			}
			return true;
		}
	);
	const collisions = pointerWithin( { ...args, droppableContainers } );
	const first = collisions[ 0 ];
	if ( ! first || ! args.pointerCoordinates ) {
		return [];
	}
	const target = first.data.droppableContainer.data.current;
	const rect = args.droppableRects.get( first.id );
	if ( ! rect ) {
		return [];
	}
	const y = ( args.pointerCoordinates.y - rect.top ) / rect.height;
	let position = 'inside';
	if ( ! target.isRoot && y < 0.25 ) {
		position = 'before';
	} else if ( ! target.isRoot && ! target.isExpanded && y > 0.75 ) {
		position = 'after';
	}
	return collisions
		.filter( ( collision ) => {
			const data = collision.data.droppableContainer.data.current;
			return (
				data.folderId === target.folderId && data.position === position
			);
		} )
		.slice( 0, 1 );
};

/**
 * Root sidebar component mounted inside the native WordPress Media Library.
 *
 * Wraps FolderTree in a DndContext for folder reorder/reparent and exposes
 * the "All Media" toggle that removes the media filter. Selecting a folder
 * restores filtering without disabling the tree.
 *
 * The dnd-kit data payload only carries folder IDs — the active folder's
 * current name (required by `updateFolder`) is read from the store via
 * `getFolderById()` at drop time.
 *
 * @param {Object}                  props               Component props.
 * @param {(width: number) => void} props.onWidthChange Optional live width callback.
 * @return {JSX.Element} The rendered sidebar.
 */
const FolderSidebar = ( { onWidthChange = () => {} } ) => {
	const [ error, setError ] = useState( '' );
	const [ dragPreview, setDragPreview ] = useState( null );
	const sourceExpansion = useRef( null );
	const { updateFolder, reorderFolder, expandFolder, collapseFolder } =
		useDispatch( STORE_NAME );
	const { getFolderById, isFolderExpanded, allMediaActive } = useSelect(
		( select ) => {
			const store = select( STORE_NAME );
			return {
				getFolderById: store.getFolderById,
				isFolderExpanded: store.isFolderExpanded,
				allMediaActive: store.isAllMediaActive(),
			};
		},
		[]
	);

	const sensors = useSensors(
		useSensor( PointerSensor, {
			activationConstraint: { distance: 8 },
		} )
	);

	const collisionDetection = useCallback(
		( args ) => folderCollisionDetection( args, getFolderById ),
		[ getFolderById ]
	);
	const handleDragStart = ( { active } ) => {
		const folder = getFolderById( active.data.current?.folderId );
		if ( ! folder ) {
			return;
		}
		setDragPreview( folder );
		const expanded = isFolderExpanded( folder.id );
		sourceExpansion.current = { id: folder.id, expanded };
		if ( expanded ) {
			collapseFolder( folder.id );
		}
	};
	const finishDrag = () => {
		setDragPreview( null );
		const source = sourceExpansion.current;
		sourceExpansion.current = null;
		if ( source?.expanded ) {
			expandFolder( source.id );
		}
	};
	const handleDragEnd = async ( { active, over } ) => {
		setError( '' );
		try {
			if (
				! over ||
				active.data.current?.type !== 'folder' ||
				over.data.current?.type !== 'folder'
			) {
				return;
			}
			const source = getFolderById( active.data.current.folderId );
			const target = getFolderById( over.data.current.folderId );
			if ( ! source || ! target || source.id === target.id ) {
				return;
			}
			const position = over.data.current.position;
			if ( position === 'inside' ) {
				if ( source.parent_id !== target.id ) {
					await updateFolder( source.id, {
						name: source.name,
						parentId: target.id,
					} );
				}
				return;
			}
			if ( position !== 'before' && position !== 'after' ) {
				return;
			}
			if ( source.parent_id !== target.parent_id ) {
				await updateFolder( source.id, {
					name: source.name,
					parentId: target.parent_id,
				} );
			}
			await reorderFolder( source.id, target.id, position );
		} catch ( failure ) {
			setError(
				failure?.message ||
					__(
						'Folder could not be moved. Please try again.',
						'foldsnap'
					)
			);
		} finally {
			finishDrag();
		}
	};

	const initialWidth = getInitialPreferences()[ PREF_KEYS.SIDEBAR_WIDTH ];

	return (
		<DndContext
			screenReaderInstructions={ {
				draggable: __(
					'Use the folder actions menu to move or reorder folders without dragging.',
					'foldsnap'
				),
			} }
			sensors={ sensors }
			collisionDetection={ collisionDetection }
			autoScroll={ { acceleration: 5, threshold: { x: 0.1, y: 0.12 } } }
			onDragStart={ handleDragStart }
			onDragCancel={ finishDrag }
			onDragEnd={ handleDragEnd }
		>
			<ResizableBox
				className={ [
					'foldsnap-sidebar',
					allMediaActive ? 'foldsnap-sidebar--all-media' : '',
				]
					.filter( Boolean )
					.join( ' ' ) }
				defaultSize={ { width: initialWidth, height: 'auto' } }
				minWidth={ window.foldsnap_data.sidebarWidthMin }
				maxWidth={ window.foldsnap_data.sidebarWidthMax }
				enable={ {
					top: false,
					right: true,
					bottom: false,
					left: false,
					topRight: false,
					bottomRight: false,
					bottomLeft: false,
					topLeft: false,
				} }
				onResizeStart={ ( event ) => event.preventDefault() }
				onResize={ ( _event, _direction, ref ) => {
					onWidthChange( ref.offsetWidth );
				} }
				onResizeStop={ ( _event, _direction, ref ) => {
					onWidthChange( ref.offsetWidth );
					savePreference( PREF_KEYS.SIDEBAR_WIDTH, ref.offsetWidth );
				} }
			>
				{ error && (
					<Notice status="error" onRemove={ () => setError( '' ) }>
						{ error }
					</Notice>
				) }
				<div className="foldsnap-sidebar__tree">
					<FolderTree toolbarActions={ <SidebarSettings /> } />
				</div>
			</ResizableBox>
			{ createPortal(
				<DragOverlay dropAnimation={ null } zIndex={ 160300 }>
					{ dragPreview && (
						<div className="foldsnap-folder-drag-preview">
							<Icon icon={ archive } size={ 18 } />
							{ dragPreview.name }
						</div>
					) }
				</DragOverlay>,
				document.body
			) }
		</DndContext>
	);
};

export default FolderSidebar;
