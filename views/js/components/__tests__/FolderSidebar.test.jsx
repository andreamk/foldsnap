import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useDispatch, useSelect } from '@wordpress/data';
import { pointerWithin } from '@dnd-kit/core';
import FolderSidebar, { folderCollisionDetection } from '../FolderSidebar';
import { savePreference } from '../../preferences';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

const capturedResize = { onResizeStop: null };
jest.mock( '../../services/media-move', () => ( {
	getSelectedMediaIds: jest.fn(),
	requestMediaMove: jest.fn(),
} ) );
jest.mock( '@wordpress/components', () => ( {
	Popover: ( { children } ) => children,
	Button: ( { children, onClick, label } ) => (
		<button onClick={ onClick } aria-label={ label }>
			{ children }
		</button>
	),
	Notice: ( { children } ) => <div role="alert">{ children }</div>,
	ToggleControl: ( { label, checked, onChange } ) => (
		<div data-testid="all-media-toggle">
			<input
				type="checkbox"
				aria-label={ label }
				checked={ checked }
				onChange={ ( e ) => onChange( e.target.checked ) }
			/>
		</div>
	),
	ResizableBox: ( { children, className, onResizeStop } ) => {
		capturedResize.onResizeStop = onResizeStop;
		return (
			<div className={ className } data-testid="resizable-box">
				{ children }
			</div>
		);
	},
} ) );

jest.mock( '../../preferences', () => ( {
	PREF_KEYS: {
		SIDEBAR_WIDTH: 'sidebarWidth',
		SHOW_MEDIA_COUNT: 'showMediaCount',
		SHOW_SIZE: 'showSize',
		INCLUDE_SUBFOLDERS: 'includeSubfolders',
		USE_DISK_SIZE: 'useDiskSize',
		SHOW_FOLDERS_IN_CONTENT: 'showFoldersInContent',
	},
	getInitialPreferences: jest.fn( () => ( { sidebarWidth: 280 } ) ),
	savePreference: jest.fn(),
} ) );

jest.mock( '../FolderTree', () => {
	const MockFolderTree = ( { toolbarActions } ) => (
		<div data-testid="folder-tree">{ toolbarActions }FolderTree</div>
	);
	return MockFolderTree;
} );

const mockOnDragEnd = jest.fn();
jest.mock( '@dnd-kit/core', () => ( {
	DragOverlay: ( { children } ) => <>{ children }</>,
	DndContext: ( { children, onDragEnd } ) => {
		mockOnDragEnd.mockImplementation( onDragEnd );
		return <div data-testid="dnd-context">{ children }</div>;
	},
	PointerSensor: jest.fn(),
	pointerWithin: jest.fn(),
	useSensor: jest.fn(),
	useSensors: jest.fn( () => [] ),
} ) );

const FOLDER_BY_ID = {
	10: { id: 10, name: 'Photos', parent_id: 0, position: 0 },
	20: { id: 20, name: 'Documents', parent_id: 0, position: 3 },
};

const setupSelect = ( { allMediaActive = false } = {} ) => {
	useSelect.mockImplementation( ( fn ) =>
		fn( () => ( {
			getFolderById: ( id ) => FOLDER_BY_ID[ id ],
			isFolderExpanded: () => false,
			isAllMediaActive: () => allMediaActive,
			getDisplayPreferences: () => window.foldsnap_data.preferences,
		} ) )
	);
};

describe( 'FolderSidebar', () => {
	let mockUpdateFolder;
	let mockReorderFolder;
	let mockSetAllMedia;

	beforeEach( () => {
		mockUpdateFolder = jest.fn();
		mockReorderFolder = jest.fn();
		mockSetAllMedia = jest.fn();
		useDispatch.mockReturnValue( {
			updateFolder: mockUpdateFolder,
			reorderFolder: mockReorderFolder,
			setAllMedia: mockSetAllMedia,
		} );
		setupSelect();
		mockOnDragEnd.mockClear();
		capturedResize.onResizeStop = null;
		savePreference.mockClear();
	} );

	it( 'renders FolderTree inside DndContext', () => {
		render( <FolderSidebar /> );
		expect( screen.getByTestId( 'dnd-context' ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'folder-tree' ) ).toBeInTheDocument();
	} );

	it( 'opens per-user controls from the settings button', async () => {
		const user = userEvent.setup();
		render( <FolderSidebar /> );
		expect(
			screen.queryByTestId( 'all-media-toggle' )
		).not.toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Settings' } ) );
		expect( screen.getAllByTestId( 'all-media-toggle' ) ).toHaveLength( 6 );
		await user.click(
			screen.getByRole( 'checkbox', { name: 'All Media' } )
		);
		expect( mockSetAllMedia ).toHaveBeenCalledWith( true );
	} );

	it( 'applies the all-media modifier class when active', () => {
		setupSelect( { allMediaActive: true } );
		const { container } = render( <FolderSidebar /> );
		expect(
			container.querySelector( '.foldsnap-sidebar--all-media' )
		).toBeInTheDocument();
	} );

	it( 'keeps the tree interactive when All Media is active', () => {
		setupSelect( { allMediaActive: true } );
		const { container } = render( <FolderSidebar /> );
		const tree = container.querySelector( '.foldsnap-sidebar__tree' );
		// All Media must remain a usable starting point for organization.
		expect( tree ).not.toHaveAttribute( 'inert' );
		expect( tree ).not.toHaveAttribute( 'aria-hidden' );
	} );

	it( 'no-ops when over is null', () => {
		render( <FolderSidebar /> );
		mockOnDragEnd( { active: { id: 10 }, over: null } );
		expect( mockUpdateFolder ).not.toHaveBeenCalled();
	} );

	it( 'no-ops when active and over are the same', () => {
		render( <FolderSidebar /> );
		mockOnDragEnd( {
			active: {
				id: 10,
				data: { current: { type: 'folder', folderId: 10 } },
			},
			over: {
				id: 10,
				data: { current: { type: 'folder', folderId: 10 } },
			},
		} );
		expect( mockUpdateFolder ).not.toHaveBeenCalled();
	} );

	it( 'reparents on folder-drop drop zone', () => {
		render( <FolderSidebar /> );
		mockOnDragEnd( {
			active: {
				id: 10,
				data: { current: { type: 'folder', folderId: 10 } },
			},
			over: {
				id: 'folder-drop-20',
				data: {
					current: {
						type: 'folder',
						folderId: 20,
						position: 'inside',
					},
				},
			},
		} );
		expect( mockUpdateFolder ).toHaveBeenCalledWith( 10, {
			name: 'Photos',
			parentId: 20,
		} );
	} );

	it( 'does not reparent when target is the same folder', () => {
		render( <FolderSidebar /> );
		mockOnDragEnd( {
			active: {
				id: 10,
				data: { current: { type: 'folder', folderId: 10 } },
			},
			over: {
				id: 'folder-drop-10',
				data: { current: { type: 'folder', folderId: 10 } },
			},
		} );
		expect( mockUpdateFolder ).not.toHaveBeenCalled();
	} );

	it( 'reorders through the dedicated sibling-order action', () => {
		render( <FolderSidebar /> );
		mockOnDragEnd( {
			active: {
				id: 10,
				data: { current: { type: 'folder', folderId: 10 } },
			},
			over: {
				id: 20,
				data: {
					current: {
						type: 'folder',
						folderId: 20,
						position: 'before',
					},
				},
			},
		} );
		expect( mockReorderFolder ).toHaveBeenCalledWith( 10, 20, 'before' );
	} );

	it( 'moves to the target parent before inserting alongside it', async () => {
		const previous = FOLDER_BY_ID[ 20 ];
		FOLDER_BY_ID[ 20 ] = { ...previous, parent_id: 5 };
		render( <FolderSidebar /> );
		await mockOnDragEnd( {
			active: {
				id: 10,
				data: { current: { type: 'folder', folderId: 10 } },
			},
			over: {
				id: 20,
				data: {
					current: {
						type: 'folder',
						folderId: 20,
						position: 'before',
					},
				},
			},
		} );
		expect( mockUpdateFolder ).toHaveBeenCalledWith( 10, {
			name: 'Photos',
			parentId: 5,
		} );
		expect( mockReorderFolder ).toHaveBeenCalledWith( 10, 20, 'before' );
		FOLDER_BY_ID[ 20 ] = previous;
	} );

	it( 'chooses distinct before, inside and after row targets', () => {
		const collisions = [ 'before', 'inside', 'after' ].map(
			( position ) => ( {
				id: `folder-${ position }-20`,
				data: {
					droppableContainer: {
						data: {
							current: { type: 'folder', folderId: 20, position },
						},
					},
				},
			} )
		);
		pointerWithin.mockReturnValue( collisions );
		const args = {
			droppableContainers: [],
			droppableRects: new Map(
				collisions.map( ( collision ) => [
					collision.id,
					{ top: 100, height: 40 },
				] )
			),
		};
		for ( const [ y, index ] of [
			[ 103, 0 ],
			[ 120, 1 ],
			[ 137, 2 ],
		] ) {
			expect(
				folderCollisionDetection( {
					...args,
					pointerCoordinates: { y },
				} )[ 0 ]
			).toBe( collisions[ index ] );
		}
	} );

	it( 'persists sidebar width on resize stop', () => {
		render( <FolderSidebar /> );
		expect( typeof capturedResize.onResizeStop ).toBe( 'function' );
		capturedResize.onResizeStop( null, null, { offsetWidth: 400 } );
		expect( savePreference ).toHaveBeenCalledWith( 'sidebarWidth', 400 );
	} );

	it( 'ignores non-folder drag types', () => {
		render( <FolderSidebar /> );
		mockOnDragEnd( {
			active: {
				id: 'media-99',
				data: { current: { type: 'media', mediaIds: [ 99 ] } },
			},
			over: {
				id: 5,
				data: { current: { type: 'folder', folderId: 5 } },
			},
		} );
		expect( mockUpdateFolder ).not.toHaveBeenCalled();
	} );
} );
