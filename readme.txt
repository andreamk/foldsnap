=== FoldSnap – Media Library Folders & Disk Usage ===
Contributors: andreamk
Tags: media library folders, media folders, media library, folders, file manager
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Organize your Media Library in folders, see how much disk space each folder uses, and import or download entire folders as ZIP files.

== Description ==

FoldSnap adds virtual folders to the WordPress Media Library. Group files by client, project or campaign, and use the same folders when choosing images in the editor. You can move files between folders without changing their URLs or their location on disk.

**All features are free.** Create as many folders and subfolders as you need. FoldSnap runs on your site without an account, ads or usage tracking.

= See how much space each folder uses =

WordPress can store several sizes of the same photo. In our example archive (screenshot 2), **142.9 MB of original uploads** take up **334.5 MB on disk** when you include the extra copies.

* **Folder sizes.** Show media counts and sizes beside each folder in the sidebar. Choose whether to include subfolders.
* **Originals and total disk usage.** Hover over a folder to compare the original uploads with all files on disk, including resized images and local backups of image edits.
* **Media and file counts.** Compare items in the current folder with the total across all subfolders, and see how many files they represent on disk.
* **Individual files.** Open an attachment to see its folder path and total disk usage. For photos, you can also inspect the individual resized copies.
* **Scheduled recalculation.** Administrators can recalculate storage totals on demand or schedule daily or weekly updates under **Media > FoldSnap**.

= Organize and find media =

* **Drag and drop.** Create and rename folders in the sidebar. Drag a folder between its neighbors to reorder it or onto another folder to nest it.
* **Bulk moves.** Drag a selection from the grid, use checkboxes in list view or choose a destination by name. You can also move a single file from its attachment details.
* **Quick Access.** Pin your favorite folders below the tree. Jump straight to a nested folder or drop files onto its shortcut to move them there.
* **Folder search.** See the full path for every match. If two clients each have a folder called Logos, you can tell them apart.
* **Folder tiles.** Browse subfolders above the media grid and drop files onto a tile. Choose **Root** for unfiled media or **All Media** for the whole library.
* **Personal views.** Editors share the folder tree. FoldSnap remembers each person’s shortcuts, selected folder, expanded branches, sidebar width and display preferences.

= Upload and download files by folder =

* **Direct uploads.** New files go into the selected folder, even when you upload from the editor.
* **ZIP downloads.** Hand off a project with just the original uploads or include generated image sizes and edit backups. You can include subfolders to preserve the whole branch, even empty folders.
* **Download preview.** Check the file count and size before compression. Downloads include files available on your server.
* **ZIP imports.** Import a ZIP into the selected folder. FoldSnap recreates nested and empty folders and adds each accepted file to the Media Library as a new attachment.

= Work with files in the editor =

* **Media picker.** Browse folders when inserting a block, choosing a featured image, setting a site logo or adding an image in a widget or the Customizer.
* **Folder paths.** Follow an attachment’s folder path to find related files without leaving the editor.
* **File actions.** Right-click a thumbnail, open its three-dot menu or press Shift+F10 to view, edit, download, replace or delete a file, depending on your permissions. FoldSnap asks you to confirm the filename before permanent deletion.
* **File replacement.** Replace a file with another of the same format without changing its URL or closing the media picker. Your unsaved edits stay in place. Replacement is also available in list view, attachment details and the Edit Media screen.

= Bring over folders from another plugin =

Administrators can copy folders and media assignments from these plugins on the same site. Even if the plugin is inactive, you can import its data as long as it’s still available.

* **FileBird.** Import the shared folder tree or your own tree if per-user mode is enabled.
* **Folders by Premio.** Import media folders only.
* **Real Media Library.** Import folders and turn collections and galleries into ordinary folders. FoldSnap skips shortcuts.

FoldSnap keeps empty folders, reuses matching folders and preserves assignments you’ve already made in FoldSnap. You can resume an interrupted import. The source plugin’s data stays intact.

= Use folders in other plugins =

The folder sidebar is available when these controls open the WordPress Media Library.

* **WooCommerce** — product image and product gallery pickers in the classic product editor.
* **Advanced Custom Fields Free** — the Image field in the post editor.
* **FooGallery Free** — Add From Media Library in the gallery editor.
* **Elementor Free** — the Image widget.
* **Beaver Builder Lite** — the Photo module.
* **SeedProd Lite** — the landing page Image block.
* **SiteOrigin Page Builder Free** — the WordPress Image widget inside a Layout block.
* **Brizy Free** — the block background image picker, tested on PHP 8.1.
* **Zion Builder Free** — the Image element.
* **MailPoet** — the Image control in the classic newsletter editor.
* **Visual Composer Free** — the Single Image picker, checked on PHP 8.1.
* **Secure Custom Fields** — native WordPress media pickers. Compatibility is based on a source review.

= Automate media management =

* **WP-CLI.** Build a folder tree, set folder colors, list files across subfolders, move media in bulk and recalculate storage totals. Choose table output or JSON for scripts.
* **WordPress Abilities API.** Authenticated applications can search and manage folders, inspect files and move media in bulk. A publishing tool can upload a photo to a project folder and set its alt text in one request.
* **MCP.** An installed Model Context Protocol adapter can make the same abilities available to an MCP client.
* **Access controls.** Administrators can disable Abilities or explicitly allow sensitive actions such as file replacement, deletion and schedule changes. WordPress user permissions still apply.

Both WP-CLI and Abilities support file uploads, same-format replacements, downloads of individual files or folder archives, and updates to titles, captions, descriptions and alt text. Applications can send file contents or supply a URL. For URL uploads, WordPress contacts the specified host to retrieve the file.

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

1. See the media count and disk usage for each folder, with three pinned folders in Quick Access.
2. Hover over Photography Archive to see direct and nested media counts, physical files and disk usage.
3. Upload to Studio Library / On Assignment / Action Sports using Select Files or Import ZIP.
4. Choose Pin to Quick Access from the folder menu to add a shortcut below the tree.
5. Review the file count and size, then choose whether to include subfolders and generated variants in the ZIP.
6. Move Selects to Editorial Projects while keeping the library folders and media in view.
7. Choose which folders, media counts and storage sizes appear in the library sidebar.
8. Check the folder path, resized images and total disk usage, or replace the file from Attachment details.
9. Schedule folder resyncs, set the ZIP import limit and manage WordPress Abilities.
10. A simulated Claude Code terminal session uses FoldSnap's WordPress Abilities to list JPEGs in Action Sports and look up the dimensions of BMX flight.
11. Open a thumbnail’s menu to view, edit, download, replace or delete the file.
12. Replace a file with another in the same format while keeping the filename, URL and folder.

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
