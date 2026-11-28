// Administration tools share the request loop; each operation owns its cursor.

import { __, sprintf } from '@wordpress/i18n';
import initNativeTooltips from './services/native-tooltips';
import { runChunkedOperation } from './utils/runChunkedOperation';

const CHUNK_LIMIT = 200;

export const runRecount = ( button, status ) =>
	runChunkedOperation( {
		button,
		status,
		path: '/foldsnap/v1/folders/recalculate',
		getData: ( previous ) => ( { limit: CHUNK_LIMIT, reset: ! previous } ),
		initialMessage: __( 'Resetting and rebuilding stack…', 'foldsnap' ),
		formatProgress: ( response, totalProcessed ) =>
			response.done
				? sprintf(
						/* translators: %d: total attachment or folder records processed */
						__( 'Done. %d records processed.', 'foldsnap' ),
						totalProcessed
					)
				: sprintf(
						/* translators: 1: records processed so far, 2: records remaining in the current phase */
						__(
							'Processed %1$d records so far, %2$d remaining in this phase…',
							'foldsnap'
						),
						totalProcessed,
						response.remaining ?? 0
					),
	} );

export const runImport = async ( button, status, sources ) => {
	const sourceKey = sources.querySelector( 'input:checked' )?.value;
	if ( ! sourceKey ) {
		return;
	}
	const savedRunId = button.dataset.runId || '';
	sources.disabled = true;
	try {
		return await runChunkedOperation( {
			button,
			status,
			path: '/foldsnap/v1/tp-import',
			getData: ( previous ) => ( {
				source: sourceKey,
				limit: CHUNK_LIMIT,
				run_id: previous?.run_id || savedRunId,
			} ),
			initialMessage: __( 'Starting or resuming import…', 'foldsnap' ),
			formatProgress: ( response ) => {
				button.dataset.runId = response.done ? '' : response.run_id;
				button.textContent = response.done
					? __( 'Import organization', 'foldsnap' )
					: __( 'Resume import', 'foldsnap' );
				return response.done
					? sprintf(
							/* translators: 1: created folders, 2: reused folders, 3: assigned media, 4: skipped associations. */
							__(
								'Import complete: %1$d folders created, %2$d reused, %3$d media assigned, %4$d associations skipped.',
								'foldsnap'
							),
							response.created,
							response.reused,
							response.assigned,
							response.skipped
						)
					: sprintf(
							/* translators: 1: completed folders, 2: total folders, 3: assigned media, 4: skipped associations. */
							__(
								'Folders: %1$d of %2$d complete. Media assigned: %3$d. Associations skipped: %4$d…',
								'foldsnap'
							),
							response.total_folders - response.remaining,
							response.total_folders,
							response.assigned,
							response.skipped
						);
			},
		} );
	} finally {
		sources.disabled = Boolean( button.dataset.runId );
	}
};

document.addEventListener( 'DOMContentLoaded', () => {
	initNativeTooltips();
	const importSource = document.getElementById( 'foldsnap-import-source' );
	const importNotes = document.getElementById( 'foldsnap-import-notes' );
	if ( importSource && importNotes ) {
		const updateImportNotes = () => {
			const notes =
				importSource.querySelector( 'input:checked' )?.dataset
					.importNotes || '';
			importNotes.querySelector( 'p' ).textContent = notes;
			importNotes.hidden = notes === '';
		};
		importSource.addEventListener( 'change', updateImportNotes );
		updateImportNotes();
	}

	const importButton = document.getElementById( 'foldsnap-import-btn' );
	if ( importButton && importSource ) {
		importButton.addEventListener( 'click', () =>
			runImport(
				importButton,
				document.getElementById( 'foldsnap-import-status' ),
				importSource
			)
		);
	}

	const frequency = document.getElementById( 'foldsnap-resync-frequency' );
	if ( frequency ) {
		const updateScheduleFields = () => {
			document.getElementById( 'foldsnap-resync-weekday-row' ).hidden =
				frequency.value !== 'weekly';
			document.getElementById( 'foldsnap-resync-time-row' ).hidden =
				frequency.value === 'disabled';
		};
		frequency.addEventListener( 'change', updateScheduleFields );
		updateScheduleFields();
	}

	const btn = document.getElementById( 'foldsnap-recount-btn' );
	if ( btn ) {
		const status = document.getElementById( 'foldsnap-recount-status' );
		btn.addEventListener( 'click', async () => {
			const result = await runRecount( btn, status );
			if ( result?.library_status ) {
				document.getElementById( 'foldsnap-media-count' ).textContent =
					result.library_status.mediaCount;
				document.getElementById( 'foldsnap-last-sync' ).textContent =
					result.library_status.lastSync;
			}
		} );
	}
} );
