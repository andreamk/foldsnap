import { Spinner, Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { Icon, archive } from '@wordpress/icons';
import HighlightedText from './HighlightedText';
import { STORE_NAME } from '../store/constants';

/**
 * Renders the paginated search-results panel that replaces the folder tree
 * while a query is active.
 *
 * Each row shows one complete path (Root → … → matched folder)
 * so users can disambiguate same-named folders. Clicking a row selects the
 * folder, inflates the path so the tree shows it expanded, and clears the
 * search so the user lands back on the tree view focused on the result.
 *
 * @return {JSX.Element} Search results panel.
 */
const SearchResultsList = () => {
	const { results, isLoading, page, totalPages, total, query } = useSelect(
		( select ) => {
			const store = select( STORE_NAME );
			return {
				results: store.getSearchResults(),
				query: store.getSearchQuery(),
				isLoading: store.isSearchLoading(),
				page: store.getSearchPage(),
				totalPages: store.getSearchTotalPages(),
				total: store.getSearchTotal(),
			};
		},
		[]
	);

	const {
		selectFolder,
		expandPathTo,
		setSearchQuery,
		clearSearch,
		loadMoreSearchResults,
	} = useDispatch( STORE_NAME );

	const handleSelect = async ( folderId ) => {
		selectFolder( folderId );
		await expandPathTo( folderId );
		setSearchQuery( '' );
		clearSearch();
	};

	if ( isLoading && results.length === 0 ) {
		return (
			<div className="foldsnap-search-results foldsnap-search-results--loading">
				<Spinner />
			</div>
		);
	}

	if ( results.length === 0 ) {
		return (
			<div className="foldsnap-search-results foldsnap-search-results--empty">
				{ __( 'No folders match your search.', 'foldsnap' ) }
			</div>
		);
	}

	const hasMore = page < totalPages;

	return (
		<div className="foldsnap-search-results">
			<div className="foldsnap-search-results__count" aria-live="polite">
				{ sprintf(
					/* translators: %d: total number of matching folders. */
					__( '%d folders found', 'foldsnap' ),
					total
				) }
			</div>
			<ul className="foldsnap-search-results__list">
				{ results.map( ( entry ) => (
					<li
						key={ entry.folder.id }
						className="foldsnap-search-results__item"
					>
						<button
							type="button"
							className="foldsnap-search-results__button"
							data-folder-id={ entry.folder.id }
							onClick={ () => handleSelect( entry.folder.id ) }
						>
							<Icon icon={ archive } size={ 20 } />
							<span className="foldsnap-search-results__path">
								<HighlightedText
									text={ [
										...( entry.breadcrumb ?? [] ).map(
											( ancestor ) => ancestor.name
										),
										entry.folder.name,
									].join( ' / ' ) }
									query={ query }
								/>
							</span>
						</button>
					</li>
				) ) }
			</ul>
			{ hasMore && (
				<div className="foldsnap-search-results__more">
					<Button
						variant="tertiary"
						onClick={ loadMoreSearchResults }
						disabled={ isLoading }
						isBusy={ isLoading }
					>
						{ __( 'Load more', 'foldsnap' ) }
					</Button>
				</div>
			) }
		</div>
	);
};

export default SearchResultsList;
