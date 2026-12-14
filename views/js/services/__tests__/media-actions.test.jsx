import { fireEvent, screen, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import withMediaActions from '../media-actions';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
	select: jest.fn(),
} ) );
jest.mock( '@wordpress/components', () => ( {
	MenuItem: ( { children, onClick } ) => (
		<button onClick={ onClick }>{ children }</button>
	),
} ) );
jest.mock( '../../components/ActionMenu', () => ( {
	__esModule: true,
	default: ( { children } ) => <div>{ children }</div>,
	createContextMenuAnchor: jest.fn(),
} ) );

describe( 'media picker trash actions', () => {
	const originalWP = window.wp;
	let model;
	let fetchFolderPath;
	let saved;

	beforeEach( () => {
		saved = [];
		model = {
			id: 72,
			attributes: {
				status: 'inherit',
				filename: 'garden.png',
				nonces: { update: 'edit', delete: 'remove' },
			},
			get: ( key ) => model.attributes[ key ],
			set: ( key, value ) => {
				model.attributes[ key ] = value;
			},
			save: jest.fn( () => {
				saved.push( model.get( 'status' ) );
				return Promise.resolve();
			} ),
			destroy: jest.fn(),
		};
		window.wp = {
			media: {
				attachment: () => model,
				view: {
					settings: { mediaTrash: true },
					l10n: { errorDeleting: 'Failed' },
				},
			},
		};
		fetchFolderPath = jest.fn();
		dispatch.mockReturnValue( { fetchFolderPath } );
		select.mockReturnValue( { isAllMediaActive: () => true } );
		apiFetch.mockResolvedValue( { path: [ { id: 0 }, { id: 7 } ] } );
		document.body.innerHTML =
			'<div class="media-modal"><li class="attachment" data-id="72"></li></div>';
		const view = withMediaActions( {
			extend: ( methods ) => methods,
			prototype: { render: jest.fn() },
		} );
		view.render.call( {
			el: document.querySelector( '.attachment' ),
			model,
		} );
	} );

	afterEach( () => {
		window.wp = originalWP;
		document.body.replaceChildren();
		jest.clearAllMocks();
	} );

	const choose = async ( name ) => {
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for garden.png' } )
		);
		fireEvent.click( await screen.findByRole( 'button', { name } ) );
	};

	it( 'trashes and restores without destroying the file and refreshes its direct folder', async () => {
		await choose( 'Move to Trash' );
		await waitFor( () =>
			expect( fetchFolderPath ).toHaveBeenCalledWith( 7 )
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/foldsnap/v1/media/72/folder-path',
		} );
		await choose( 'Restore from Trash' );
		await waitFor( () =>
			expect( fetchFolderPath ).toHaveBeenCalledTimes( 2 )
		);
		expect( saved ).toEqual( [ 'trash', 'inherit' ] );
		expect( model.destroy ).not.toHaveBeenCalled();
	} );

	it( 'restores the prior status if saving fails', async () => {
		model.save.mockRejectedValueOnce( new Error( 'Unavailable' ) );
		await choose( 'Move to Trash' );
		await waitFor( () => expect( model.save ).toHaveBeenCalledTimes( 1 ) );
		expect( model.get( 'status' ) ).toBe( 'inherit' );
		expect( model.destroy ).not.toHaveBeenCalled();
		expect( fetchFolderPath ).not.toHaveBeenCalled();
	} );
} );
