import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import FolderDestinationModal from '../FolderDestinationModal';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@wordpress/components', () => ( {
	Modal: ( { children, title } ) => (
		<div role="dialog" aria-label={ title }>
			{ children }
		</div>
	),
	Notice: ( { children } ) => <div>{ children }</div>,
	Spinner: () => <div>Loading</div>,
	Icon: () => null,
	TextControl: ( { label, value, onChange } ) => (
		<div>
			<label htmlFor="destination-search">{ label }</label>
			<input
				id="destination-search"
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		</div>
	),
	Button: ( { children, disabled, onClick, 'aria-label': ariaLabel } ) => (
		<button
			disabled={ disabled }
			onClick={ onClick }
			aria-label={ ariaLabel }
		>
			{ children }
		</button>
	),
} ) );

const rootPage = ( folders, totalPages = 1 ) => ( {
	mode: 'children',
	folders,
	total_pages: totalPages,
} );

const renderPicker = ( excludedId = null ) => {
	const onMove = jest.fn().mockResolvedValue( undefined );
	render(
		<FolderDestinationModal
			title="Choose destination"
			onClose={ jest.fn() }
			onMove={ onMove }
			excludedId={ excludedId }
		/>
	);
	return onMove;
};

describe( 'FolderDestinationModal', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'searches full paths and moves into a nested result', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			const params = new URL( path, 'https://example.test' ).searchParams;
			if ( params.get( 'search' ) === 'Portfolio' ) {
				return Promise.resolve( {
					mode: 'search',
					results: [
						{
							folder: { id: 9, name: 'Portfolio' },
							breadcrumb: [
								{ id: 0, name: 'Root' },
								{ id: 4, name: 'Projects' },
							],
						},
					],
					total_pages: 1,
				} );
			}
			return Promise.resolve( rootPage( [] ) );
		} );
		const onMove = renderPicker();
		fireEvent.change( screen.getByLabelText( 'Find destination folder' ), {
			target: { value: 'Portfolio' },
		} );
		const nested = await screen.findByRole( 'button', {
			name: 'Root / Projects / Portfolio',
		} );
		expect(
			screen.getByRole( 'button', { name: 'Move here' } )
		).toBeDisabled();
		fireEvent.click( nested );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Move here' } )
			).toBeEnabled()
		);
		expect(
			screen.getByText( 'Destination: Root / Projects / Portfolio' )
		).toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Move here' } ) );
		await waitFor( () =>
			expect( onMove ).toHaveBeenCalledWith(
				9,
				'Root / Projects / Portfolio'
			)
		);
	} );

	it( 'finds Root by name and selects it without adding a duplicate path segment', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.includes( 'search=' )
					? { mode: 'search', results: [], total_pages: 0 }
					: rootPage( [] )
			)
		);
		const onMove = renderPicker();
		fireEvent.change( screen.getByLabelText( 'Find destination folder' ), {
			target: { value: 'rOoT' },
		} );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Root' } )
		);
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Move here' } )
			).toBeEnabled()
		);
		expect(
			screen.queryByRole( 'button', { name: 'Previous page' } )
		).not.toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Move here' } ) );
		await waitFor( () =>
			expect( onMove ).toHaveBeenCalledWith( 0, 'Root' )
		);
	} );

	it( 'opens a destination from a later page', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			const params = new URL( path, 'https://example.test' ).searchParams;
			const page = Number( params.get( 'page' ) );
			return Promise.resolve(
				rootPage(
					[
						{
							id: page === 1 ? 1 : 52,
							name: page === 1 ? 'First' : 'Later',
						},
					],
					2
				)
			);
		} );
		const onMove = renderPicker();
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Next page' } )
			).toBeEnabled()
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
		const later = await screen.findByRole( 'button', { name: 'Later' } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: expect.stringContaining( 'page=2' ),
		} );
		fireEvent.click( later );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Move here' } )
			).toBeEnabled()
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Move here' } ) );
		await waitFor( () =>
			expect( onMove ).toHaveBeenCalledWith( 52, 'Root / Later' )
		);
	} );

	it( 'hides the moved folder and its descendants from search', async () => {
		apiFetch.mockImplementation( ( { path } ) => {
			const params = new URL( path, 'https://example.test' ).searchParams;
			if ( params.has( 'search' ) ) {
				return Promise.resolve( {
					mode: 'search',
					results: [
						{
							folder: { id: 7, name: 'Source' },
							breadcrumb: [ { id: 0, name: 'Root' } ],
						},
						{
							folder: { id: 8, name: 'Child' },
							breadcrumb: [
								{ id: 0, name: 'Root' },
								{ id: 7, name: 'Source' },
							],
						},
						{
							folder: { id: 9, name: 'Other' },
							breadcrumb: [ { id: 0, name: 'Root' } ],
						},
					],
					total_pages: 1,
				} );
			}
			return Promise.resolve(
				rootPage( [
					{ id: 7, name: 'Source' },
					{ id: 9, name: 'Other' },
				] )
			);
		} );
		renderPicker( 7 );
		await screen.findByRole( 'button', { name: 'Other' } );
		expect(
			screen.queryByRole( 'button', { name: 'Source' } )
		).not.toBeInTheDocument();
		fireEvent.change( screen.getByLabelText( 'Find destination folder' ), {
			target: { value: 'o' },
		} );
		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: expect.stringContaining( 'search=o' ),
			} )
		);
		await waitFor( () =>
			expect(
				[
					...screen.getByRole( 'list' ).querySelectorAll( 'button' ),
				].map( ( button ) => button.getAttribute( 'aria-label' ) )
			).toEqual( [ 'Root', 'Root / Other' ] )
		);
	} );
} );
