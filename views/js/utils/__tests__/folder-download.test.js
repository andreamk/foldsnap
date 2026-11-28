import { downloadFolder, getFolderDownloadUrl } from '../folder-download';

describe( 'folder download', () => {
	it( 'builds an authenticated admin-post URL for the target folder', () => {
		const url = new URL( getFolderDownloadUrl( 42 ) );

		expect( url.pathname ).toBe( '/wp-admin/admin-post.php' );
		expect( url.searchParams.get( 'action' ) ).toBe(
			'foldsnap_download_folder'
		);
		expect( url.searchParams.get( 'folder_id' ) ).toBe( '42' );
		expect( url.searchParams.get( 'mode' ) ).toBe( 'originals' );
		expect( url.searchParams.get( '_wpnonce' ) ).toBe( 'download-nonce' );
	} );

	it( 'supports downloading every physical attachment file', () => {
		const url = new URL( getFolderDownloadUrl( 42, 'all' ) );
		expect( url.searchParams.get( 'mode' ) ).toBe( 'all' );
	} );

	it( 'clicks a temporary link without adding it to the document', () => {
		const click = jest.fn();
		const createElement = jest
			.spyOn( document, 'createElement' )
			.mockReturnValue( { click } );

		downloadFolder( 7 );

		expect( createElement ).toHaveBeenCalledWith( 'a' );
		expect( click ).toHaveBeenCalledTimes( 1 );
		const link = createElement.mock.results[ 0 ].value;
		expect( new URL( link.href ).searchParams.get( 'folder_id' ) ).toBe(
			'7'
		);
		createElement.mockRestore();
	} );
} );
