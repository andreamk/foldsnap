import '@testing-library/jest-dom';

// Mirror what wp_localize_script injects in production. Tests that need
// different values can override individual fields in their own beforeEach.
window.foldsnap_data = {
	restUrl: '/wp-json/foldsnap/v1/',
	mediaMode: 'grid',
	isMediaLibrary: true,
	modalEnabled: false,
	uploadFolderNonce: 'upload-nonce',
	folderDownloadUrl:
		'/wp-admin/admin-post.php?action=foldsnap_download_folder',
	folderDownloadNonce: 'download-nonce',
	preferences: {
		sidebarWidth: 280,
		showMediaCount: true,
		showSize: false,
		includeSubfolders: false,
		useDiskSize: false,
		showFoldersInContent: false,
	},

	sidebarWidthMin: 200,
	sidebarWidthMax: 600,
	foldersPerPage: 100,
	foldersMaxPerPage: 200,
	searchPerPage: 50,
	mediaPerPage: 40,
};
