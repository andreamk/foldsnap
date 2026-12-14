=== FoldSnap – Media Library Folders & File Manager ===
Contributors: andreamk
Tags: media library folders, media folders, media library, folders, file manager
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Organize your Media Library into folders, pin favorites to Quick Access, move files in bulk and replace media without changing URLs.

== Description ==

FoldSnap adds virtual folders to the WordPress Media Library. Group uploads by client, project, or campaign. Pin your most used folders to Quick Access and open the same shortcuts when choosing an image in the editor. Moving a file between folders keeps its location on disk and its URL, so images already in use stay where you published them.

All features are free. You can create as many folders and levels as you need. FoldSnap runs on your WordPress site without an account, ads, or usage tracking.

= Organize and find media =

* Create, rename, and move folders in the sidebar. Drag a folder between its neighbors to reorder it, or onto another folder to nest it there.
* Move files individually or in bulk. Drag a selection from the grid, use the checkboxes in list view, or choose a destination by name. You can also move a file while viewing its attachment details.
* Choose **Pin to Quick Access** from a folder’s menu. Click the shortcut below the tree to reveal a nested folder, or drag files onto it to move them there. Each editor has their own shortcuts.
* Search folders by name and see the full path for every match. If two clients each have a folder called Logos, the search results show which one belongs to whom.
* Browse subfolders as tiles above the media, or use the sidebar to switch branches. Drop files onto a tile to move them. **Root** shows the media still waiting to be filed. **All Media** shows the whole library.
* Set up your own view. FoldSnap remembers your selected folder, expanded branches, sidebar width, and choice of counts and sizes. The folder tree is shared with other editors on the site, and each editor keeps their own display preferences.

= Work with individual files =

* **Media actions menu.** In the Media Library grid or a WordPress media picker, right-click a thumbnail, click its three dots or focus it and press Shift+F10. Depending on your permissions, you can view the file, edit its details, download it, replace it or delete it. Before permanent deletion, FoldSnap asks you to confirm the filename.
* **Replace media file…** Choose a new file of the same format. You can also start from a row in list view, attachment details or the Edit Media screen. In the editor, the media picker stays open and your unsaved changes are preserved.

= See what takes up space =

One photo in the Media Library can occupy several files on disk. Hover over a folder name to see how many attachments it contains directly, how many are in the whole branch, how much space the original uploads use, and the total number and size of files on disk. That total includes WordPress-generated sizes and locally stored image-edit backups.

You can show counts and sizes next to each folder name and choose whether to include subfolders. Open an attachment to see its folder path, total disk usage, and, for images, the individual resized copies. Administrators can recalculate the figures under **Media > FoldSnap**, either on demand or on a daily or weekly schedule.

= Upload and download files by folder =

* **Upload to a folder.** Select a folder before using the WordPress uploader. New uploads go straight there, including files added from the editor.
* **Download a folder as a ZIP.** Open the folder menu and choose **Download...**. Keep just the originals, or include generated image sizes and edit backups. Include subfolders to preserve the whole branch, even empty folders. The dialog previews the file count and size before compression. Downloads include files available on the server.
* **Import a ZIP.** Select the destination folder, then choose **Import ZIP** beside the file picker. Top-level files go into the selected folder. FoldSnap recreates nested and empty folders and imports each accepted file as a new attachment.

= Bring over folders from another plugin =

As an administrator, open **Media > FoldSnap > Import from other plugins** to copy folders and existing media assignments from **FileBird**, **Folders by Premio**, or **Real Media Library** on the same site. FoldSnap keeps empty folders, reuses matching folders, and preserves assignments you have already made in FoldSnap. You can resume an interrupted import. The source organization stays intact. You can import from an inactive plugin if its folder data is still present.

For FileBird's per-user mode, the import reads the current user's tree. For Folders, it reads media folders. Real Media Library collections and galleries become ordinary folders, and shortcuts are skipped.

= Use folders while editing =

The sidebar follows you into the WordPress media picker. Browse or upload straight into a folder when inserting a block, choosing a featured image, setting a site logo in the Site Editor, or choosing an image in a widget or the Customizer. Click a folder in an attachment's path to see its neighbors without leaving the editor. WordPress handles image editing and cropping.

= Use folders in other plugins =

The folder sidebar is available when these controls open the WordPress Media Library.

* **WooCommerce**: product image and product gallery pickers in the classic product editor.
* **Advanced Custom Fields Free**: the Image field in the post editor.
* **FooGallery Free**: Add From Media Library in the gallery editor.
* **Elementor Free**: the Image widget.
* **Beaver Builder Lite**: the Photo module.
* **SeedProd Lite**: the landing page Image block.
* **SiteOrigin Page Builder Free**: the WordPress Image widget inside a Layout block.
* **Brizy Free**: the block background image picker, tested on PHP 8.1.
* **Zion Builder Free**: the Image element.
* **MailPoet**: the Image control in the classic newsletter editor.

Visual Composer Free's Single Image picker was checked on PHP 8.1. For Secure Custom Fields, compatibility with the native picker is based on a source review.

= Manage the library from WP-CLI =

Use the command line to build a folder tree, set a folder's color, batch-move media, or upload files into a chosen destination. You can also update titles, captions, descriptions, and alt text, download originals or a folder archive, and inspect or rebuild storage totals. Commands offer table output for the terminal and JSON for scripts.

Run `wp foldsnap folder search Logos` to find a folder and its ID. These examples use folder 42.

* `wp foldsnap media list --folder_id=42 --include_subfolders --format=json` lists media throughout that branch for a script to process.
* `wp foldsnap media upload ./brand-guide.pdf --folder_id=42` imports a local PDF straight into the folder.
* `wp foldsnap media replace 123 ./new-guide.pdf` replaces the file for attachment 123 and keeps its URL.
* `wp foldsnap folder download 42 --output=logos.zip` writes a ZIP of the folder's original uploads and its subfolders.

= Connect applications through WordPress Abilities =

An authenticated integration can search folders, create or move them, read attachment details, upload and download media, edit metadata, or move a batch of attachments. For example, a publishing tool can find the Logos folder with `foldsnap/folder-search`, upload an image there with `foldsnap/media-upload`, and set its alt text in the same call. Uploads accept file contents encoded as base64 or a URL you supply. For a URL upload, WordPress contacts that host to retrieve the file.

An application can look up Logos through the WordPress Abilities REST API with this authenticated request.

`GET /wp-json/wp-abilities/v1/abilities/foldsnap/folder-search/run?input%5Bsearch%5D=Logos`

The response lists matching folders with IDs and paths so the application can choose the right destination. An installed Model Context Protocol (MCP) adapter can expose the same abilities to an MCP client.

Administrators choose the access mode under **Media > FoldSnap > Integrations**. By default integrations can organize and transfer media. Replacing a file with `foldsnap/media-replace`, deleting folders or attachments and changing the maintenance schedule require the sensitive-actions mode. WordPress user permissions still apply, and administrators can switch Abilities off entirely.

= Source code =

The [FoldSnap repository](https://github.com/andreamk/foldsnap) contains the original JavaScript and JSX in `views/js/`. To rebuild the scripts from the repository root, run `npm ci` followed by `npm run build`.

== Installation ==

1. In **Plugins > Add Plugin > Upload Plugin**, select the FoldSnap plugin ZIP, install it, and activate it.
2. Open **Media > Library**, choose **Add folder** in the sidebar, and give the folder a name. Drag in an existing item or select the folder before uploading a new file.

== Frequently Asked Questions ==

= What happens to existing posts when I replace a file? =

The attachment keeps its ID, main URL, folder and alt text. WordPress regenerates image sizes. FoldSnap also tries to recreate older sizes still listed in the attachment metadata, even if your theme no longer uses them. If it cannot keep an existing local thumbnail URL, the replacement stops before changing the live files.

FoldSnap does not rewrite post content or update copies stored elsewhere. Previous image edits and their backups are removed. Download a copy first if you want to keep the old file.

= Does unpinning a folder delete its files? =

No. **Unpin from Quick Access** removes only your shortcut. The folder, its files and other users’ shortcuts stay in place.

= Can the same file appear in two folders? =

An attachment can belong to one folder at a time. You can use the same image in any number of posts or products. To find it regardless of its folder, choose **All Media**.

= What are the ZIP import limits? =

ZIP import requires the PHP ZIP extension. The default is 200 files per ZIP. Administrators can raise the limit in **Media > FoldSnap > Global Settings** to import more files at once. Large imports may time out depending on your server. Folders do not count toward the file limit. Each imported ZIP can contain up to 100 folders nested up to 20 levels deep. The ZIP file must fit within your site's WordPress upload limit. FoldSnap reuses folders with matching names under the same parent. Importing the same files again creates new attachments.

= What happens if I delete a folder? =

FoldSnap shows the number of subfolders and media items affected. By default, it removes the folders and keeps their media in **Root**. Permanently deleting the media requires choosing that option in the dialog.

= What happens if I deactivate or uninstall FoldSnap? =

Deactivation preserves your folder organization for the next time you activate FoldSnap. Uninstalling removes the folder tree, assignments, preferences, and settings. Your attachments remain in the Media Library with their original URLs.

= Can I use FoldSnap on WordPress multisite? =

Yes. Each site organizes its own Media Library and manages its own folder tree and maintenance schedule.

== Screenshots ==

1. Scroll through the Photography Archive and its 119 direct subfolders.
2. Hover over Photography Archive to see direct and nested media counts, physical files and disk usage.
3. Upload to Studio Library / On Assignment / Action Sports using Select Files or Import ZIP.
4. Open the actions menu to upload, rename, move or download a folder.
5. Review the file count and size, then choose whether to include subfolders and generated variants in the ZIP.
6. Move Selects to Editorial Projects while keeping the library folders and media in view.
7. Choose which folders, media counts and storage sizes appear in the library sidebar.
8. The outlined fields show the folder path, the move action, generated images and total storage for the FoldSnap logo.
9. View the media count and last sync, and configure automatic resync.
10. A simulated Claude Code terminal session uses FoldSnap's WordPress Abilities to list JPEGs in Action Sports and look up the dimensions of BMX flight.

== Changelog ==

= 1.1.0 =
* [NEW] Replace a media file with another of the same format while keeping its URL, attachment ID, folder and alt text. File replacement is also available through WP-CLI and the WordPress Abilities API.
* [NEW] Open the media actions menu from a thumbnail in the Media Library or media picker to view, edit, download, replace or delete a file.
* [NEW] Pin folders to Quick Access below the folder tree. Open a favorite folder with one click or drag files onto its shortcut to move them.

= 1.0.0 =
* [NEW] Organize the Media Library into searchable, nested folders. Move files in bulk without changing their URLs, and choose an upload folder in the Media Library or media picker.
* [NEW] See how many attachments and generated image files each folder contains and how much disk space they use. Recalculate totals on demand or on a schedule.
* [NEW] Download a folder and its subfolders as a ZIP, or import a ZIP to recreate its folders and add the files to the Media Library.
* [NEW] Import existing folders and media assignments from FileBird, Folders by Premio, and Real Media Library.
* [NEW] Manage folders, move media, and transfer files from WP-CLI or through the WordPress Abilities API.
