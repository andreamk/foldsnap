/**
 * Build the authenticated admin-post URL for a recursive folder archive.
 *
 * @param {number}            folderId          Folder term ID.
 * @param {'originals'|'all'} mode              Archive content mode.
 * @param {boolean}           includeSubfolders Include descendant folders.
 * @return {string} Download URL.
 */
export const getFolderDownloadUrl = (
	folderId,
	mode = 'originals',
	includeSubfolders = true
) => {
	const url = new URL(
		window.foldsnap_data.folderDownloadUrl,
		window.location.href
	);
	url.searchParams.set( 'folder_id', String( folderId ) );
	url.searchParams.set( 'mode', mode );
	url.searchParams.set( 'include_subfolders', includeSubfolders ? '1' : '0' );
	url.searchParams.set(
		'_wpnonce',
		window.foldsnap_data.folderDownloadNonce
	);
	return url.toString();
};

/**
 * Trigger a browser download without replacing the current Media Library.
 *
 * @param {number}            folderId          Folder term ID.
 * @param {'originals'|'all'} mode              Archive content mode.
 * @param {boolean}           includeSubfolders Include descendant folders.
 * @return {void}
 */
export const downloadFolder = (
	folderId,
	mode = 'originals',
	includeSubfolders = true
) => {
	const link = document.createElement( 'a' );
	link.href = getFolderDownloadUrl( folderId, mode, includeSubfolders );
	link.click();
};
