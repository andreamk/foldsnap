import { getListModeUrl } from '../list-mode-redirector';

describe( 'list-mode-redirector', () => {
	it( 'encodes All Media so it survives the page reload', () => {
		const url = new URL(
			getListModeUrl(
				null,
				'https://example.org/wp-admin/upload.php?mode=list&foldsnap_folder_id=7'
			)
		);

		expect( url.searchParams.get( 'foldsnap_folder_id' ) ).toBeNull();
		expect( url.searchParams.get( 'foldsnap_all_media' ) ).toBe( '1' );
	} );

	it( 'removes the All Media marker when selecting a folder', () => {
		const url = new URL(
			getListModeUrl(
				9,
				'https://example.org/wp-admin/upload.php?mode=list&foldsnap_all_media=1'
			)
		);

		expect( url.searchParams.get( 'foldsnap_folder_id' ) ).toBe( '9' );
		expect( url.searchParams.get( 'foldsnap_all_media' ) ).toBeNull();
	} );
} );
