// In list mode the page is a server-rendered table, so changing folder
// requires a full reload with the effective media state in the query string.
export const getListModeUrl = (
	folderId,
	currentUrl = window.location.href
) => {
	const url = new URL( currentUrl );
	url.searchParams.delete( 'paged' );
	if ( folderId === null ) {
		url.searchParams.delete( 'foldsnap_folder_id' );
		url.searchParams.set( 'foldsnap_all_media', '1' );
	} else {
		url.searchParams.set( 'foldsnap_folder_id', folderId );
		url.searchParams.delete( 'foldsnap_all_media' );
	}
	return url.toString();
};

export const redirectListMode = ( folderId ) => {
	window.location.href = getListModeUrl( folderId );
};
