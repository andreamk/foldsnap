import { __ } from '@wordpress/i18n';
import { Icon, archive } from '@wordpress/icons';
import formatSize from '../utils/format-size';

/**
 * Complete statistics, independent of the optional row badges.
 *
 * @param {Object} props        Component props.
 * @param {Object} props.folder Folder with direct and recursive counters.
 */
export default function FolderMetrics( { folder } ) {
	const metrics = [
		[ 'media_count', __( 'Direct media', 'foldsnap' ), folder.media_count ],
		[
			'total_media_count',
			__( 'Total media', 'foldsnap' ),
			folder.total_media_count,
		],
		[
			'total_size',
			__( 'Original uploads', 'foldsnap' ),
			formatSize( folder.total_size ?? 0 ),
		],
		[
			'total_disk_file_count',
			__( 'Physical files', 'foldsnap' ),
			folder.total_disk_file_count ?? 0,
		],
		[
			'total_disk_size',
			__( 'Total size', 'foldsnap' ),
			formatSize( folder.total_disk_size ?? 0 ),
		],
	];
	return (
		<>
			<strong className="foldsnap-tooltip__heading">
				<Icon icon={ archive } size={ 18 } />
				<span className="foldsnap-tooltip__folder-name">
					{ folder.name }
				</span>
			</strong>
			<dl
				className="foldsnap-folder-metrics"
				data-folder-id={ folder.id }
			>
				{ metrics.map( ( [ key, label, value ] ) => (
					<div
						key={ key }
						data-metric={ key }
						className="foldsnap-folder-metrics__row"
					>
						<dt>{ label }</dt>
						<dd>
							<data value={ folder[ key ] ?? 0 }>{ value }</data>
						</dd>
					</div>
				) ) }
			</dl>
			<p className="foldsnap-tooltip__note">
				{ __( 'Totals include subfolders.', 'foldsnap' ) }
			</p>
		</>
	);
}
