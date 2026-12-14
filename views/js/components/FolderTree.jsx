import { useState, useEffect, useCallback } from '@wordpress/element';
import { Button, TextControl, Spinner, Notice } from '@wordpress/components';
import FoldSnapTooltip from './FoldSnapTooltip';
import { useSelect, useDispatch } from '@wordpress/data';
import { Icon, plus, search } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';
import { STORE_NAME, ROOT_PARENT_ID } from '../store/constants';
import { useDebounce } from '@wordpress/compose';
import QuickAccess from './QuickAccess';
import FolderItem from './FolderItem';
import CreateFolderModal from './CreateFolderModal';
import SearchResultsList from './SearchResultsList';

/**
 * Sidebar folder tree with debounced search and a "Add folder" button.
 *
 * Two display modes mutually exclusive:
 *   - search active → SearchResultsList (paginated server-side)
 *   - empty query   → root folders + on-demand expand via FolderItem
 *
 * Search input is locally controlled (no roundtrip on every keystroke);
 * dispatches setSearchQuery + searchFolders only after the debounce window.
 *
 * @param {Object}      props                Component props.
 * @param {JSX.Element} props.toolbarActions Trailing toolbar controls.
 * @return {JSX.Element} Rendered folder tree.
 */
const FolderTree = ( { toolbarActions } ) => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const [ modalParentId, setModalParentId ] = useState( 0 );
	const [ inputValue, setInputValue ] = useState( '' );

	const {
		rootHydrated,
		isRootLoading,
		selectedFolderId,
		error,
		searchQuery,
	} = useSelect( ( select ) => {
		const store = select( STORE_NAME );
		return {
			rootHydrated: store.getFolderById( ROOT_PARENT_ID ) !== undefined,
			isRootLoading:
				! store.isFolderLoaded( ROOT_PARENT_ID ) &&
				store.isFolderFetching( ROOT_PARENT_ID ),
			selectedFolderId: store.isAllMediaActive()
				? null
				: store.getSelectedFolderId(),
			error: store.getError(),
			searchQuery: store.getSearchQuery(),
		};
	}, [] );

	const { selectFolder, setSearchQuery, searchFolders, clearSearch } =
		useDispatch( STORE_NAME );

	useEffect( () => {
		// Keep the local input in sync with external resets (e.g. a search
		// result click clears the query).
		if ( searchQuery !== inputValue ) {
			setInputValue( searchQuery );
		}
		// Sync only on external changes; not on every render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ searchQuery ] );

	const commitSearch = useDebounce(
		useCallback(
			( value ) => {
				setSearchQuery( value );
				if ( value.trim() === '' ) {
					clearSearch();
				} else {
					searchFolders( value );
				}
			},
			[ setSearchQuery, clearSearch, searchFolders ]
		),
		300
	);

	const handleSearchChange = ( value ) => {
		setInputValue( value );
		commitSearch( value );
	};

	const handleOpenModal = ( parentId ) => {
		setModalParentId( parentId );
		setIsModalOpen( true );
	};

	const handleCloseModal = () => {
		setIsModalOpen( false );
		setModalParentId( ROOT_PARENT_ID );
	};

	const isSearching = searchQuery.trim() !== '';

	return (
		<div className="foldsnap-folder-tree">
			<div className="foldsnap-folder-tree__toolbar">
				<div className="foldsnap-folder-tree__search">
					<Icon
						icon={ search }
						size={ 18 }
						className="foldsnap-folder-tree__search-icon"
					/>
					<TextControl
						label={ __( 'Search folders', 'foldsnap' ) }
						hideLabelFromVision
						placeholder={ __( 'Search folders…', 'foldsnap' ) }
						value={ inputValue }
						onChange={ handleSearchChange }
						className="foldsnap-search-input"
					/>
				</div>
				<FoldSnapTooltip content={ __( 'Add folder', 'foldsnap' ) }>
					<Button
						variant="secondary"
						icon={ plus }
						label={ __( 'Add folder', 'foldsnap' ) }
						showTooltip={ false }
						className="foldsnap-new-folder"
						onClick={ () => handleOpenModal( ROOT_PARENT_ID ) }
					/>
				</FoldSnapTooltip>
				{ toolbarActions }
			</div>

			<div className="foldsnap-folder-tree__scroll">
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }

				{ isSearching ? (
					<SearchResultsList />
				) : (
					<>
						{ isRootLoading && ! rootHydrated && (
							<div className="foldsnap-folder-tree__loading">
								<Spinner />
							</div>
						) }
						{ rootHydrated && (
							<FolderItem
								key={ ROOT_PARENT_ID }
								folderId={ ROOT_PARENT_ID }
								selectedFolderId={ selectedFolderId }
								onSelect={ selectFolder }
								depth={ 0 }
								onAddSubfolder={ handleOpenModal }
							/>
						) }
					</>
				) }
			</div>

			{ ! isSearching && (
				<QuickAccess selectedFolderId={ selectedFolderId } />
			) }
			{ isModalOpen && (
				<CreateFolderModal
					parentId={ modalParentId }
					onClose={ handleCloseModal }
				/>
			) }
		</div>
	);
};

export default FolderTree;
