import { select } from '@wordpress/data';
import initUploadFolderBridge, {
	bindUploadFolder,
} from '../upload-folder-bridge';

jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
} ) );

const makeInstance = () => {
	const handlers = {};
	const uploader = {
		settings: { multipart_params: {} },
		bind: jest.fn( ( event, callback ) => {
			handlers[ event ] = callback;
		} ),
	};
	return { instance: { uploader }, uploader, handlers };
};

describe( 'upload-folder-bridge', () => {
	beforeEach( () => {
		select.mockReturnValue( {
			isAllMediaActive: () => false,
			getSelectedFolderId: () => 42,
		} );
		window.foldsnap = { refreshGrid: jest.fn() };
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.wp;
	} );

	it.each( [ 'FileFiltered', 'BeforeUpload' ] )(
		'sets the folder and nonce on %s',
		( event ) => {
			const { instance, uploader, handlers } = makeInstance();
			expect( bindUploadFolder( instance ) ).toBe( true );

			handlers[ event ]( uploader );

			expect( uploader.settings.multipart_params ).toMatchObject( {
				foldsnap_folder_id: 42,
				foldsnap_folder_nonce: 'upload-nonce',
			} );
		}
	);

	it( 'uploads to Root while All Media is active', () => {
		select.mockReturnValue( {
			isAllMediaActive: () => true,
			getSelectedFolderId: () => 42,
		} );
		const { instance, uploader, handlers } = makeInstance();
		bindUploadFolder( instance );
		handlers.BeforeUpload( uploader );

		expect( uploader.settings.multipart_params.foldsnap_folder_id ).toBe(
			0
		);
	} );

	it( 'refreshes the current collection after a successful upload', () => {
		const { instance, handlers } = makeInstance();
		bindUploadFolder( instance );
		handlers.FileUploaded();
		jest.runAllTimers();

		expect( window.foldsnap.refreshGrid ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'refreshes after Core finalizes a REST upload without a FileUploaded event', () => {
		const { instance, handlers } = makeInstance();
		const success = jest.fn().mockReturnValue( 'done' );
		instance.success = success;
		bindUploadFolder( instance );
		expect( handlers.FileUploaded ).toBeUndefined();
		expect( instance.success( { id: 12 } ) ).toBe( 'done' );
		expect( success ).toHaveBeenCalledWith( { id: 12 } );
		expect( window.foldsnap.refreshGrid ).not.toHaveBeenCalled();
		jest.runAllTimers();
		expect( window.foldsnap.refreshGrid ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'patches future wp.Uploader instances', () => {
		const originalInit = jest.fn();
		function Uploader() {}
		Uploader.prototype.init = originalInit;
		window.wp = { Uploader, media: {} };

		expect( initUploadFolderBridge() ).toBe( true );
		const { instance } = makeInstance();
		Object.setPrototypeOf( instance, Uploader.prototype );
		instance.init();

		expect( instance.uploader.bind ).toHaveBeenCalledWith(
			'BeforeUpload',
			expect.any( Function )
		);
		expect( originalInit ).toHaveBeenCalledTimes( 1 );
	} );
} );
