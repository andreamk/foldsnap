import { createRoot } from '@wordpress/element';
import { select } from '@wordpress/data';
import { applyGridFilter } from '../grid-reflector';
import initModalSidebar, { mountModalSidebar } from '../modal-sidebar';

const mockRender = jest.fn();
const mockUnmount = jest.fn();

jest.mock( '@wordpress/element', () => ( {
	createRoot: jest.fn( () => ( {
		render: mockRender,
		unmount: mockUnmount,
	} ) ),
	createElement: ( type, props ) => ( { type, props } ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
} ) );

jest.mock( '../grid-reflector', () => ( {
	...jest.requireActual( '../grid-reflector' ),
	applyGridFilter: jest.fn(),
	setActiveModalFrame: jest.fn(),
} ) );

jest.mock( '../../components/FolderSidebar', () => 'FolderSidebar' );
jest.mock( '../sidebar-toolbar-layout', () => jest.fn( () => jest.fn() ) );

describe( 'modal-sidebar', () => {
	beforeEach( () => {
		mockRender.mockClear();
		mockUnmount.mockClear();
		createRoot.mockClear();
		applyGridFilter.mockClear();
		select.mockReturnValue( {
			isAllMediaActive: () => false,
			getSelectedFolderId: () => 7,
		} );
	} );

	afterEach( () => {
		delete window.wp;
	} );

	it( 'mounts a React sidebar inside the media-frame content region', () => {
		const content = document.createElement( 'div' );
		document.body.appendChild( content );
		const frame = {
			modal: {},
			content: { el: content, mode: () => 'browse' },
		};

		expect( mountModalSidebar( frame ) ).toBe( true );

		expect(
			content.querySelector( '.foldsnap-modal-sidebar-host' )
		).toBeInTheDocument();
		expect( content ).toHaveClass( 'foldsnap-modal-content--with-sidebar' );
		expect( createRoot ).toHaveBeenCalledTimes( 1 );
		expect( mockRender ).toHaveBeenCalledTimes( 1 );
		expect( applyGridFilter ).toHaveBeenCalledWith( 7 );
		content.remove();
	} );

	it( 'patches future MediaFrame instances', () => {
		const originalInitialize = jest.fn();
		function MediaFrame() {}
		MediaFrame.prototype.initialize = originalInitialize;
		window.wp = { media: { view: { MediaFrame } } };

		expect( initModalSidebar() ).toBe( true );
		const frame = new MediaFrame();
		frame.on = jest.fn();
		frame.initialize();

		expect( originalInitialize ).toHaveBeenCalledTimes( 1 );
		expect( frame.on ).toHaveBeenCalledWith(
			'open',
			expect.any( Function )
		);
		expect( frame.on ).toHaveBeenCalledWith(
			'content:render',
			expect.any( Function )
		);
	} );
} );
