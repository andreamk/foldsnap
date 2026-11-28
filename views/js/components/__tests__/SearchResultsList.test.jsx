import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useDispatch, useSelect } from '@wordpress/data';
import SearchResultsList from '../SearchResultsList';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

jest.mock( '@wordpress/components', () => ( {
	Spinner: () => <div data-testid="spinner" />,
	Button: ( { children, onClick, disabled } ) => (
		<button onClick={ onClick } disabled={ disabled }>
			{ children }
		</button>
	),
} ) );

const setup = ( {
	results = [],
	query = '',
	isLoading = false,
	pagination = { page: 1, totalPages: 1, total: results.length },
} = {} ) => {
	useSelect.mockImplementation( ( fn ) =>
		fn( () => ( {
			getSearchResults: () => results,
			getSearchQuery: () => query,
			isSearchLoading: () => isLoading,
			getSearchPage: () => pagination.page,
			getSearchTotalPages: () => pagination.totalPages,
			getSearchTotal: () => pagination.total,
		} ) )
	);
};

describe( 'SearchResultsList', () => {
	let selectFolder;
	let expandPathTo;
	let setSearchQuery;
	let clearSearch;
	let loadMoreSearchResults;

	beforeEach( () => {
		selectFolder = jest.fn();
		expandPathTo = jest.fn().mockResolvedValue( undefined );
		setSearchQuery = jest.fn();
		clearSearch = jest.fn();
		loadMoreSearchResults = jest.fn();
		useDispatch.mockReturnValue( {
			selectFolder,
			expandPathTo,
			setSearchQuery,
			clearSearch,
			loadMoreSearchResults,
		} );
	} );

	it( 'renders spinner while initial load is pending', () => {
		setup( { isLoading: true } );
		render( <SearchResultsList /> );
		expect( screen.getByTestId( 'spinner' ) ).toBeInTheDocument();
	} );

	it( 'renders empty state when no results', () => {
		setup();
		render( <SearchResultsList /> );
		expect(
			screen.getByText( 'No folders match your search.' )
		).toBeInTheDocument();
	} );

	it( 'renders results with breadcrumb', () => {
		setup( {
			results: [
				{
					folder: { id: 1, name: 'Vacation' },
					breadcrumb: [
						{ id: 0, name: 'Root' },
						{ id: 5, name: 'Photos' },
					],
				},
			],
			pagination: { page: 1, totalPages: 1, total: 1 },
		} );
		render( <SearchResultsList /> );
		expect(
			screen.getByRole( 'button', { name: 'Root / Photos / Vacation' } )
		).toBeInTheDocument();
		expect( screen.getByText( '1 folders found' ) ).toBeInTheDocument();
	} );

	it.each( [
		[ '2', '2023', [ '2', '2' ] ],
		[ '[2]', 'Album [2]', [ '[2]' ] ],
		[ 'photo', 'Photo PHOTO', [ 'Photo', 'PHOTO' ] ],
	] )(
		'highlights every literal match for %s in the complete path',
		( query, name, matches ) => {
			setup( {
				query,
				results: [
					{
						folder: { id: 7, name },
						breadcrumb: [ { id: 0, name: 'Root' } ],
					},
				],
			} );
			render( <SearchResultsList /> );
			const result = screen.getByRole( 'button' );
			expect( result ).toHaveTextContent( `Root / ${ name }` );
			expect(
				[ ...result.querySelectorAll( '.foldsnap-search-match' ) ].map(
					( node ) => node.textContent
				)
			).toEqual( matches );
			expect(
				result.querySelector( '.foldsnap-path-separator' )
			).toHaveTextContent( '/' );
		}
	);

	it( 'on click: selects, expands path, clears search', async () => {
		const user = userEvent.setup();
		setup( {
			results: [ { folder: { id: 7, name: 'Hit' }, breadcrumb: [] } ],
		} );
		render( <SearchResultsList /> );
		await user.click( screen.getByText( 'Hit' ) );
		expect( selectFolder ).toHaveBeenCalledWith( 7 );
		await waitFor( () => {
			expect( expandPathTo ).toHaveBeenCalledWith( 7 );
			expect( setSearchQuery ).toHaveBeenCalledWith( '' );
			expect( clearSearch ).toHaveBeenCalled();
		} );
	} );

	it( 'shows Load more button when more pages available', async () => {
		const user = userEvent.setup();
		setup( {
			results: [ { folder: { id: 1, name: 'A' }, breadcrumb: [] } ],
			pagination: { page: 1, totalPages: 3, total: 100 },
		} );
		render( <SearchResultsList /> );
		await user.click( screen.getByText( 'Load more' ) );
		expect( loadMoreSearchResults ).toHaveBeenCalled();
	} );

	it( 'hides Load more button on last page', () => {
		setup( {
			results: [ { folder: { id: 1, name: 'A' }, breadcrumb: [] } ],
			pagination: { page: 3, totalPages: 3, total: 100 },
		} );
		render( <SearchResultsList /> );
		expect( screen.queryByText( 'Load more' ) ).not.toBeInTheDocument();
	} );
} );
