import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useDispatch, useSelect } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { downloadFolder } from '../../utils/folder-download';
import FolderItem from '../FolderItem';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

jest.mock( '../../utils/folder-download', () => ( {
	downloadFolder: jest.fn(),
} ) );

jest.mock( '@dnd-kit/core', () => ( {
	useDraggable: () => ( {
		attributes: {},
		listeners: {},
		setNodeRef: jest.fn(),
		setActivatorNodeRef: jest.fn(),
		isDragging: false,
	} ),
	useDndContext: () => ( { active: null } ),
	useDroppable: () => ( {
		isOver: false,
		setNodeRef: jest.fn(),
	} ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	RadioControl: ( { options, selected, onChange, disabled } ) => (
		<fieldset>
			{ options.map( ( option ) => (
				<label
					key={ option.value }
					htmlFor={ `delete-media-${ option.value }` }
				>
					<input
						id={ `delete-media-${ option.value }` }
						type="radio"
						value={ option.value }
						checked={ selected === option.value }
						disabled={ disabled }
						onChange={ () => onChange( option.value ) }
					/>
					{ option.label }
				</label>
			) ) }
		</fieldset>
	),
	Button: ( { children, onClick, disabled } ) => (
		<button onClick={ onClick } disabled={ disabled }>
			{ children }
		</button>
	),
	DropdownMenu: ( { label, controls } ) => (
		<div data-testid="dropdown-menu" aria-label={ label }>
			{ controls.map( ( c ) => (
				<button key={ c.title } onClick={ c.onClick }>
					{ c.title }
				</button>
			) ) }
		</div>
	),
	Popover: ( { children } ) => <>{ children }</>,
	MenuItem: ( { children, onClick, isDestructive } ) => (
		<button onClick={ onClick } data-destructive={ isDestructive }>
			{ children }
		</button>
	),
	Modal: ( { children, title, onRequestClose } ) => (
		<div data-testid="confirm-modal" aria-label={ title }>
			{ children }
			<button onClick={ onRequestClose }>Close</button>
		</div>
	),
	TextControl: ( { label, value, onChange, onKeyDown } ) => (
		<input
			aria-label={ label }
			value={ value }
			onChange={ ( e ) => onChange( e.target.value ) }
			onKeyDown={ onKeyDown }
		/>
	),
	Notice: ( { children } ) => <div>{ children }</div>,
	ToggleControl: ( { label, checked, onChange, help } ) => (
		<label htmlFor={ label.replace( /\s+/g, '-' ) }>
			<input
				id={ label.replace( /\s+/g, '-' ) }
				type="checkbox"
				checked={ checked }
				onChange={ () => onChange( ! checked ) }
			/>
			{ label }
			<span>{ help }</span>
		</label>
	),
	Spinner: () => <div data-testid="spinner" />,
	Icon: ( { icon } ) => <span data-testid={ `icon-${ icon }` } />,
} ) );

const makeFolder = ( overrides = {} ) => ( {
	id: 1,
	name: 'Photos',
	media_count: 5,
	parent_id: 0,
	color: '',
	total_media_count: 5,
	total_size: 1024,
	total_disk_file_count: 10,
	total_disk_size: 4096,
	has_children: false,
	...overrides,
} );

const setupSelect = ( {
	folder,
	isExpanded = false,
	isFetching = false,
	children = [],
	childrenById = {},
	displayPreferences = window.foldsnap_data.preferences,
} ) => {
	useSelect.mockImplementation( ( fn ) =>
		fn( () => ( {
			getDisplayPreferences: () => displayPreferences,
			getParentPagination: () => ( { page: 1, totalPages: 1 } ),
			getPinnedIds: () => [],
			getFolderById: ( id ) =>
				id === folder?.id ? folder : childrenById[ id ],
			isFolderExpanded: () => isExpanded,
			isFolderFetching: () => isFetching,
			getChildrenOf: ( id ) => ( id === folder?.id ? children : [] ),
		} ) )
	);
};

describe( 'FolderItem', () => {
	let mockDeleteFolder;
	let mockExpandFolder;
	let mockCollapseFolder;
	let mockUpdateFolder;
	let user;

	beforeEach( () => {
		mockDeleteFolder = jest.fn();
		mockExpandFolder = jest.fn();
		mockCollapseFolder = jest.fn();
		mockUpdateFolder = jest.fn();
		useDispatch.mockReturnValue( {
			deleteFolder: mockDeleteFolder,
			expandFolder: mockExpandFolder,
			collapseFolder: mockCollapseFolder,
			updateFolder: mockUpdateFolder,
		} );
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.endsWith( '/deletion-summary' )
					? { subfolder_count: 0, media_count: 5 }
					: { file_count: 1, total_size: 1024, skipped_count: 0 }
			)
		);
		user = userEvent.setup();
	} );

	it( 'returns null when folder not in store', () => {
		setupSelect( { folder: undefined } );
		const { container } = render(
			<FolderItem
				folderId={ 99 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect( container.firstChild ).toBeNull();
	} );

	it( 'renders folder name and data-folder-id', () => {
		setupSelect( { folder: makeFolder( { id: 42, name: 'Vacation' } ) } );
		const { container } = render(
			<FolderItem
				folderId={ 42 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Vacation' ) ).toBeInTheDocument();
		expect(
			container.querySelector( '.foldsnap-folder-item' )
		).toHaveAttribute( 'data-folder-id', '42' );
	} );

	it( 'fires onSelect when row is clicked', async () => {
		const onSelect = jest.fn();
		setupSelect( { folder: makeFolder( { id: 42 } ) } );
		render(
			<FolderItem
				folderId={ 42 }
				selectedFolderId={ null }
				onSelect={ onSelect }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.click( screen.getByText( 'Photos' ) );
		expect( onSelect ).toHaveBeenCalledWith( 42 );
	} );

	it( 'applies selected class when selectedFolderId matches', () => {
		setupSelect( { folder: makeFolder( { id: 7 } ) } );
		const { container } = render(
			<FolderItem
				folderId={ 7 }
				selectedFolderId={ 7 }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect(
			container.querySelector( '.foldsnap-folder-item--selected' )
		).toBeInTheDocument();
	} );

	it( 'renders chevron only when has_children is true', () => {
		setupSelect( { folder: makeFolder( { has_children: true } ) } );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect( screen.getByLabelText( 'Expand' ) ).toBeInTheDocument();
	} );

	it( 'expandFolder is dispatched when chevron is clicked while collapsed', async () => {
		setupSelect( {
			folder: makeFolder( { id: 1, has_children: true } ),
			isExpanded: false,
		} );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.click( screen.getByLabelText( 'Expand' ) );
		expect( mockExpandFolder ).toHaveBeenCalledWith( 1 );
	} );

	it( 'collapseFolder is dispatched when chevron is clicked while expanded', async () => {
		setupSelect( {
			folder: makeFolder( { id: 1, has_children: true } ),
			isExpanded: true,
			children: [],
		} );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.click( screen.getByLabelText( 'Collapse' ) );
		expect( mockCollapseFolder ).toHaveBeenCalledWith( 1 );
	} );

	it( 'shows spinner while fetching with no children loaded', () => {
		setupSelect( {
			folder: makeFolder( { id: 1, has_children: true } ),
			isExpanded: true,
			isFetching: true,
			children: [],
		} );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect( screen.getByTestId( 'spinner' ) ).toBeInTheDocument();
	} );

	it( 'renders child FolderItems when expanded with loaded children', () => {
		const child = makeFolder( {
			id: 2,
			name: 'Subfolder',
			parent_id: 1,
			has_children: false,
		} );
		// Two-level mock: parent first, then child renders use childrenById.
		useSelect.mockImplementation( ( fn ) =>
			fn( () => ( {
				getDisplayPreferences: () => window.foldsnap_data.preferences,
				getParentPagination: () => ( { page: 1, totalPages: 1 } ),
				getPinnedIds: () => [],
				getFolderById: ( id ) => {
					if ( id === 1 ) {
						return makeFolder( { id: 1, has_children: true } );
					}
					if ( id === 2 ) {
						return child;
					}
					return undefined;
				},
				isFolderExpanded: ( id ) => id === 1,
				isFolderFetching: () => false,
				getChildrenOf: ( id ) => ( id === 1 ? [ child ] : [] ),
			} ) )
		);
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Subfolder' ) ).toBeInTheDocument();
	} );

	it( 'renders color dot when folder has color', () => {
		setupSelect( { folder: makeFolder( { color: '#ff0000' } ) } );
		const { container } = render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect(
			container.querySelector( '.foldsnap-folder-item__color-dot' )
		).toBeInTheDocument();
	} );

	it( 'keeps the direct count visible and shows recursive statistics on hover', async () => {
		setupSelect( {
			folder: makeFolder( { total_media_count: 12 } ),
			displayPreferences: {
				...window.foldsnap_data.preferences,
				includeSubfolders: false,
			},
		} );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		expect( screen.getByText( '5' ) ).not.toHaveAttribute( 'title' );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByText( 'Original uploads' )
		).not.toBeInTheDocument();
		await user.hover( screen.getByText( 'Photos' ) );
		const tooltip = await screen.findByRole( 'tooltip' );
		expect( within( tooltip ).getByText( '12' ) ).toBeInTheDocument();
		expect(
			within( tooltip ).getByText( 'Direct media' )
		).toBeInTheDocument();
		expect(
			within( tooltip ).getByText( 'Total media' )
		).toBeInTheDocument();
		expect(
			within( tooltip ).getByText( 'Totals include subfolders.' )
		).toBeInTheDocument();
	} );

	it( 'shows storage in the tooltip when row sizes are disabled', async () => {
		const previous = window.foldsnap_data.preferences;
		window.foldsnap_data.preferences = {
			...previous,
			showSize: false,
		};
		setupSelect( { folder: makeFolder( { total_size: 2048 } ) } );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		try {
			expect( screen.queryByText( '2.0 KB' ) ).not.toBeInTheDocument();
			await user.hover( screen.getByText( 'Photos' ) );
			const tooltip = await screen.findByRole( 'tooltip' );
			expect(
				within( tooltip ).getByText( '2.0 KB' )
			).toBeInTheDocument();
			expect(
				within( tooltip ).getByText( 'Physical files' )
			).toBeInTheDocument();
			expect( within( tooltip ).getByText( '10' ) ).toBeInTheDocument();
			expect(
				within( tooltip ).getByText( 'Total size' )
			).toBeInTheDocument();
			expect(
				within( tooltip ).getByText( '4.0 KB' )
			).toBeInTheDocument();
		} finally {
			window.foldsnap_data.preferences = previous;
		}
	} );

	it( 'keeps complete tooltip details when row badges are hidden', async () => {
		const previous = window.foldsnap_data.preferences;
		window.foldsnap_data.preferences = {
			...previous,
			showMediaCount: false,
			showSize: false,
		};
		setupSelect( {
			folder: makeFolder( { total_media_count: 12, total_size: 2048 } ),
		} );
		const { container } = render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);

		expect(
			container.querySelector( '.foldsnap-folder-item__badge' )
		).not.toBeInTheDocument();
		try {
			await user.hover( screen.getByText( 'Photos' ) );
			const tooltip = await screen.findByRole( 'tooltip' );
			expect(
				within( tooltip ).getByText( 'Direct media' )
			).toBeInTheDocument();
			expect(
				within( tooltip ).getByText( 'Original uploads' )
			).toBeInTheDocument();
			expect(
				within( tooltip ).getByText( 'Physical files' )
			).toBeInTheDocument();
			expect(
				within( tooltip ).getByText( 'Total size' )
			).toBeInTheDocument();
		} finally {
			window.foldsnap_data.preferences = previous;
		}
	} );

	it( 'distinguishes Root direct media from site-wide totals', async () => {
		setupSelect( {
			folder: makeFolder( {
				id: 0,
				name: 'Root',
				is_root: true,
				total_media_count: 99,
			} ),
		} );
		render(
			<FolderItem
				folderId={ 0 }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.hover( screen.getByText( 'Root' ) );
		const tooltip = await screen.findByRole( 'tooltip' );
		expect(
			within( tooltip ).getByText( 'Totals include subfolders.' )
		).toBeInTheDocument();
		expect(
			within( tooltip ).getByText( 'Total media' )
		).toBeInTheDocument();
		expect(
			within( tooltip ).getByText( 'Original uploads' )
		).toBeInTheDocument();
	} );

	it( 'opens folder actions on right-click', async () => {
		setupSelect( { folder: makeFolder( { id: 5 } ) } );
		render(
			<FolderItem
				folderId={ 5 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);

		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
	} );

	it( 'opens folder actions from the keyboard context-menu shortcut', async () => {
		setupSelect( { folder: makeFolder( { id: 5 } ) } );
		render(
			<FolderItem
				folderId={ 5 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);

		screen.getByText( 'Photos' ).closest( '.foldsnap-folder-item' ).focus();
		await user.keyboard( '{Shift>}{F10}{/Shift}' );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
	} );

	it( 'closes a pointer-opened menu on Escape without focusing a menu item', async () => {
		setupSelect( { folder: makeFolder( { id: 5 } ) } );
		render(
			<FolderItem
				folderId={ 5 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
		const hostEscape = jest.fn();
		window.addEventListener( 'keyup', hostEscape );
		try {
			await user.keyboard( '{Escape}' );
			expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
			expect( hostEscape ).not.toHaveBeenCalled();
			await user.keyboard( '{Escape}' );
			expect( hostEscape ).toHaveBeenCalledTimes( 1 );
		} finally {
			window.removeEventListener( 'keyup', hostEscape );
		}
	} );

	it( 'closes the menu on an outside click while allowing the clicked action', async () => {
		const outsideAction = jest.fn();
		setupSelect( { folder: makeFolder( { id: 5 } ) } );
		render(
			<>
				<button onClick={ outsideAction }>Outside action</button>
				<FolderItem
					folderId={ 5 }
					selectedFolderId={ null }
					onSelect={ jest.fn() }
					onAddSubfolder={ jest.fn() }
				/>
			</>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Outside action' } )
		);
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
		expect( outsideAction ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'downloads the context-menu target without selecting it', async () => {
		const onSelect = jest.fn();
		setupSelect( { folder: makeFolder( { id: 5 } ) } );
		render(
			<FolderItem
				folderId={ 5 }
				selectedFolderId={ null }
				onSelect={ onSelect }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		await user.click( screen.getByText( 'Download…' ) );
		expect( downloadFolder ).not.toHaveBeenCalled();
		expect(
			await screen.findByText( 'Files: 1 · Total size: 1.0 KB' )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Download ZIP' } )
		);
		expect( downloadFolder ).toHaveBeenCalledWith( 5, 'originals', true );
		expect( onSelect ).not.toHaveBeenCalled();
	} );

	it( 'fires onAddSubfolder from the context menu', async () => {
		const onAddSubfolder = jest.fn();
		setupSelect( { folder: makeFolder( { id: 5 } ) } );
		render(
			<FolderItem
				folderId={ 5 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ onAddSubfolder }
			/>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		await user.click( screen.getByText( 'Add folder' ) );
		expect( onAddSubfolder ).toHaveBeenCalledWith( 5 );
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
	} );

	it( 'shows confirmation modal then calls deleteFolder on confirm', async () => {
		setupSelect( { folder: makeFolder( { id: 7 } ) } );
		render(
			<FolderItem
				folderId={ 7 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		await user.click( screen.getByText( 'Delete' ) );
		expect( screen.getByTestId( 'confirm-modal' ) ).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Delete folder', exact: true } )
		);
		expect( mockDeleteFolder ).toHaveBeenCalledWith( 7, 'root' );
	} );

	it( 'keeps the delete modal open and reports API errors', async () => {
		mockDeleteFolder.mockRejectedValueOnce( new Error( 'Delete failed' ) );
		setupSelect( { folder: makeFolder( { id: 7 } ) } );
		render(
			<FolderItem
				folderId={ 7 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		await user.click( screen.getByText( 'Delete' ) );
		await user.click(
			screen.getByRole( 'button', { name: 'Delete folder', exact: true } )
		);

		expect(
			await screen.findByText( 'Delete failed' )
		).toBeInTheDocument();
		expect( screen.getByTestId( 'confirm-modal' ) ).toBeInTheDocument();
	} );

	it( 'cancel closes modal without deleting', async () => {
		setupSelect( { folder: makeFolder() } );
		render(
			<FolderItem
				folderId={ 1 }
				selectedFolderId={ null }
				onSelect={ jest.fn() }
				onAddSubfolder={ jest.fn() }
			/>
		);
		await user.pointer( {
			target: screen.getByText( 'Photos' ),
			keys: '[MouseRight]',
		} );
		await user.click( screen.getByText( 'Delete' ) );
		await user.click( screen.getByText( 'Cancel' ) );
		expect(
			screen.queryByTestId( 'confirm-modal' )
		).not.toBeInTheDocument();
		expect( mockDeleteFolder ).not.toHaveBeenCalled();
	} );

	describe( 'rename modal', () => {
		const renderItem = () =>
			render(
				<FolderItem
					folderId={ 1 }
					selectedFolderId={ null }
					onSelect={ jest.fn() }
					onAddSubfolder={ jest.fn() }
				/>
			);

		const openRenameModal = async () => {
			await user.pointer( {
				target: screen.getByText( 'Photos' ),
				keys: '[MouseRight]',
			} );
			await user.click( screen.getByText( 'Rename' ) );
		};

		it( 'opens modal pre-filled with the current folder name', async () => {
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			const input = screen.getByLabelText( 'Folder name' );
			expect( input ).toHaveValue( 'Photos' );
		} );

		it( 'submits trimmed value via updateFolder', async () => {
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			const input = screen.getByLabelText( 'Folder name' );
			await user.clear( input );
			await user.type( input, '  Travel  ' );
			// The last "Rename" button in the DOM is the modal's submit button.
			const buttons = screen.getAllByText( 'Rename' );
			await user.click( buttons[ buttons.length - 1 ] );
			expect( mockUpdateFolder ).toHaveBeenCalledWith( 1, {
				name: 'Travel',
			} );
			expect(
				screen.queryByLabelText( 'Folder name' )
			).not.toBeInTheDocument();
		} );

		it( 'keeps the rename modal open and reports API errors', async () => {
			mockUpdateFolder.mockRejectedValueOnce(
				new Error( 'Rename failed' )
			);
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			const input = screen.getByLabelText( 'Folder name' );
			await user.clear( input );
			await user.type( input, 'Travel' );
			const buttons = screen.getAllByText( 'Rename' );
			await user.click( buttons[ buttons.length - 1 ] );

			expect(
				await screen.findByText( 'Rename failed' )
			).toBeInTheDocument();
			expect(
				screen.getByLabelText( 'Folder name' )
			).toBeInTheDocument();
		} );

		it( 'cancel closes modal without dispatching', async () => {
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			await user.click( screen.getByText( 'Cancel' ) );
			expect(
				screen.queryByLabelText( 'Folder name' )
			).not.toBeInTheDocument();
			expect( mockUpdateFolder ).not.toHaveBeenCalled();
		} );

		it( 'does not call updateFolder when the value is blank', async () => {
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			const input = screen.getByLabelText( 'Folder name' );
			await user.clear( input );
			await user.type( input, '   ' );
			// Submit button is disabled, so click the unfocused-but-present last button.
			const buttons = screen.getAllByText( 'Rename' );
			const submit = buttons[ buttons.length - 1 ];
			expect( submit ).toBeDisabled();
			expect( mockUpdateFolder ).not.toHaveBeenCalled();
		} );

		it( 'does not call updateFolder or close the modal when the value is unchanged', async () => {
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			const buttons = screen.getAllByText( 'Rename' );
			const submit = buttons[ buttons.length - 1 ];
			expect( submit ).toBeDisabled();
			const input = screen.getByLabelText( 'Folder name' );
			await user.type( input, '{Enter}' );
			expect( mockUpdateFolder ).not.toHaveBeenCalled();
			// Modal must stay open so the user can correct the value;
			// previously Enter on an invalid name silently dismissed it.
			expect(
				screen.getByLabelText( 'Folder name' )
			).toBeInTheDocument();
		} );

		it( 'submits when Enter is pressed in the input', async () => {
			setupSelect( {
				folder: makeFolder( { id: 1, name: 'Photos' } ),
			} );
			renderItem();
			await openRenameModal();
			const input = screen.getByLabelText( 'Folder name' );
			await user.clear( input );
			await user.type( input, 'Travel{Enter}' );
			expect( mockUpdateFolder ).toHaveBeenCalledWith( 1, {
				name: 'Travel',
			} );
			expect(
				screen.queryByLabelText( 'Folder name' )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'when rendering the virtual Root folder', () => {
		const rootFolder = {
			id: 0,
			name: 'Root',
			parent_id: 0,
			color: '',
			total_media_count: 50,
			total_size: 0,
			has_children: true,
			is_root: true,
		};

		it( 'shows the home icon', () => {
			setupSelect( { folder: rootFolder } );
			render(
				<FolderItem
					folderId={ 0 }
					selectedFolderId={ null }
					onSelect={ jest.fn() }
					onAddSubfolder={ jest.fn() }
				/>
			);
			expect(
				screen.getByLabelText( 'Root folder' )
			).toBeInTheDocument();
		} );

		it( 'only exposes Add folder in the Root context menu', async () => {
			setupSelect( { folder: rootFolder } );
			render(
				<FolderItem
					folderId={ 0 }
					selectedFolderId={ null }
					onSelect={ jest.fn() }
					onAddSubfolder={ jest.fn() }
				/>
			);
			await user.pointer( {
				target: screen.getByText( 'Root' ),
				keys: '[MouseRight]',
			} );
			expect( screen.getByText( 'Add folder' ) ).toBeInTheDocument();
			expect( screen.queryByText( 'Delete' ) ).not.toBeInTheDocument();
			expect( screen.queryByText( 'Download…' ) ).not.toBeInTheDocument();
		} );

		it( 'omits Rename from the Root context menu', async () => {
			setupSelect( { folder: rootFolder } );
			render(
				<FolderItem
					folderId={ 0 }
					selectedFolderId={ null }
					onSelect={ jest.fn() }
					onAddSubfolder={ jest.fn() }
				/>
			);
			await user.pointer( {
				target: screen.getByText( 'Root' ),
				keys: '[MouseRight]',
			} );
			expect( screen.queryByText( 'Rename' ) ).not.toBeInTheDocument();
		} );

		it( 'does not render the drag handle', () => {
			setupSelect( { folder: rootFolder } );
			const { container } = render(
				<FolderItem
					folderId={ 0 }
					selectedFolderId={ null }
					onSelect={ jest.fn() }
					onAddSubfolder={ jest.fn() }
				/>
			);
			expect(
				container.querySelector( '.foldsnap-folder-item__drag-handle' )
			).not.toBeInTheDocument();
		} );
	} );
} );
