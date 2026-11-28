import { Icon } from '@wordpress/components';
import { file } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';
import { useSelect } from '@wordpress/data';
import { PREF_KEYS } from '../preferences';
import { STORE_NAME } from '../store/constants';
import formatSize from '../utils/format-size';

/**
 * Optional count and size badges with a shared direct/recursive scope.
 *
 * @param {Object} props        Component props.
 * @param {Object} props.folder Folder counters.
 */
export default function FolderRowMetrics( { folder } ) {
	const settings = useSelect(
		( select ) => select( STORE_NAME ).getDisplayPreferences(),
		[]
	);
	const recursive = settings[ PREF_KEYS.INCLUDE_SUBFOLDERS ] === true;
	const disk = settings[ PREF_KEYS.USE_DISK_SIZE ] === true;
	const count = recursive ? folder.total_media_count : folder.media_count;
	const sizeKey = disk ? 'disk_size' : 'size';
	const size = formatSize(
		folder[ recursive ? `total_${ sizeKey }` : sizeKey ] ?? 0
	);
	const countLabel = recursive
		? sprintf(
				/* translators: %d: recursive media count. */
				__( '%d media including subfolders', 'foldsnap' ),
				count
			)
		: sprintf(
				/* translators: %d: direct media count. */
				__( '%d direct media', 'foldsnap' ),
				count
			);
	const sizeLabel = disk
		? sprintf(
				/* translators: %s: formatted physical size. */
				__( 'Total size: %s', 'foldsnap' ),
				size
			)
		: sprintf(
				/* translators: %s: formatted original size. */
				__( 'Original uploads: %s', 'foldsnap' ),
				size
			);
	const showCount = settings[ PREF_KEYS.SHOW_MEDIA_COUNT ] !== false;
	const showSize = settings[ PREF_KEYS.SHOW_SIZE ] === true;
	if ( ! showCount && ! showSize ) {
		return null;
	}
	return (
		<span className="foldsnap-folder-item__badge">
			{ showCount && (
				<span
					className="foldsnap-folder-item__metric"
					role="img"
					aria-label={ countLabel }
					data-count={ count }
				>
					<Icon icon={ file } size={ 14 } />
					{ count }
				</span>
			) }
			{ showSize && (
				<span
					className="foldsnap-folder-item__metric"
					role="img"
					aria-label={ sizeLabel }
				>
					<Icon icon="database" size={ 14 } />
					{ size }
				</span>
			) }
		</span>
	);
}
