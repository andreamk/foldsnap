import { waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import initAttachmentDetailsBreadcrumb, {
	mountAttachmentDetailsBreadcrumb,
	positionEditMediaBreadcrumb,
} from '../attachment-details-breadcrumb';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const createDetailsView = ( attachmentId = 42 ) => {
	const el = document.createElement( 'div' );
	el.innerHTML = `
		<div class="attachment-info">
			<div class="details">
				<div class="filename">photo.jpg</div>
				<div class="compat-meta"></div>
			</div>
		</div>
	`;
	document.body.appendChild( el );

	return {
		el,
		model: {
			get: ( key ) => ( key === 'id' ? attachmentId : undefined ),
		},
	};
};

describe( 'attachment-details-breadcrumb', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		window.foldsnap_data = {
			mediaLibraryUrl: 'https://example.org/wp-admin/upload.php',
		};
	} );

	afterEach( () => {
		document.body.replaceChildren();
		delete window.foldsnap_data;
		delete window.wp;
		jest.restoreAllMocks();
	} );

	it( 'renders linked folders with a visible text label', async () => {
		apiFetch.mockResolvedValue( {
			path: [
				{ id: 0, name: 'Root', is_root: true },
				{ id: 7, name: 'Photos', is_root: false },
				{ id: 9, name: 'Trips', is_root: false },
			],
		} );
		const view = createDetailsView();

		expect( await mountAttachmentDetailsBreadcrumb( view ) ).toBe( true );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/foldsnap/v1/media/42/folder-path',
		} );
		const breadcrumb = view.el.querySelector(
			'.foldsnap-attachment-folder-path'
		);
		expect( breadcrumb ).toHaveTextContent( 'Folder:Root/Photos/Trips' );
		expect( breadcrumb.querySelector( '.dashicons-category' ) ).toBeNull();
		expect(
			breadcrumb.querySelector(
				'.foldsnap-attachment-folder-path__label'
			)
		).toHaveTextContent( 'Folder:' );
		const links = breadcrumb.querySelectorAll( 'a' );
		expect( links ).toHaveLength( 3 );
		expect( links[ 0 ] ).toHaveAttribute(
			'href',
			'https://example.org/wp-admin/upload.php?foldsnap_folder_id=0'
		);
		expect( links[ 2 ] ).toHaveAttribute(
			'href',
			'https://example.org/wp-admin/upload.php?foldsnap_folder_id=9'
		);
		const filename = view.el.querySelector( '.filename' );
		expect( filename.nextElementSibling ).toBe( breadcrumb );
		expect( breadcrumb.nextElementSibling ).toHaveClass( 'compat-meta' );
	} );

	it( 'moves the Edit Media breadcrumb directly below File name', () => {
		document.body.innerHTML = `
			<div id="misc-publishing-actions">
				<div class="misc-pub-section misc-pub-filename">File name</div>
				<div class="misc-pub-section misc-pub-filetype">File type</div>
				<div class="misc-pub-section foldsnap-attachment-folder">Folder</div>
			</div>
		`;
		const filename = document.querySelector( '.misc-pub-filename' );
		const breadcrumb = document.querySelector(
			'.foldsnap-attachment-folder'
		);

		expect( positionEditMediaBreadcrumb() ).toBe( true );
		expect( filename.nextElementSibling ).toBe( breadcrumb );
		expect( breadcrumb.nextElementSibling ).toHaveClass(
			'misc-pub-filetype'
		);
	} );

	it( 'removes the placeholder when the folder path cannot be loaded', async () => {
		const error = new Error( 'Request failed' );
		apiFetch.mockRejectedValue( error );
		const view = createDetailsView();

		expect( await mountAttachmentDetailsBreadcrumb( view ) ).toBe( false );
		expect(
			view.el.querySelector( '.foldsnap-attachment-folder-path' )
		).not.toBeInTheDocument();
		expect( window.console ).toHaveWarnedWith(
			'FoldSnap: unable to load the attachment folder path.',
			error
		);
		expect( window.console.warn ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'patches the native Attachment.Details render method', async () => {
		apiFetch.mockResolvedValue( {
			path: [ { id: 0, name: 'Root', is_root: true } ],
		} );
		function Details() {}
		const originalRender = jest.fn( function () {
			return this;
		} );
		Details.prototype.render = originalRender;
		window.wp = { media: { view: { Attachment: { Details } } } };

		expect( initAttachmentDetailsBreadcrumb() ).toBe( true );
		const view = Object.assign( new Details(), createDetailsView( 81 ) );

		expect( view.render() ).toBe( view );
		expect( originalRender ).toHaveBeenCalledTimes( 1 );
		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/foldsnap/v1/media/81/folder-path',
			} )
		);
	} );
} );
