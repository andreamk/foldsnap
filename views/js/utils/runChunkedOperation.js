import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Run consecutive REST chunks and share progress, error and button handling.
 *
 * @param {Object}                           options                Request and presentation callbacks.
 * @param {HTMLButtonElement}                options.button         Action button disabled while running.
 * @param {HTMLElement|null}                 options.status         Progress message container.
 * @param {string}                           options.path           REST endpoint path.
 * @param {function(Object=): Object}        options.getData        Build request data from the previous response.
 * @param {string}                           options.initialMessage Message shown before the first request.
 * @param {function(Object, number): string} options.formatProgress Format each response for display.
 * @return {Promise<Object|null>} Final response, or null after a reported error.
 */
export const runChunkedOperation = async ( {
	button,
	status,
	path,
	getData,
	initialMessage,
	formatProgress,
} ) => {
	const show = ( message ) => {
		if ( status ) {
			status.textContent = message;
		}
	};
	button.disabled = true;
	show( initialMessage );
	try {
		let response;
		let totalProcessed = 0;
		do {
			response = await apiFetch( {
				path,
				method: 'POST',
				data: getData( response ),
			} );
			totalProcessed += response.processed ?? 0;
			show( formatProgress( response, totalProcessed ) );
		} while ( ! response.done );
		return response;
	} catch ( err ) {
		show(
			sprintf(
				/* translators: %s: error message */
				__( 'Failed: %s', 'foldsnap' ),
				err?.message ?? String( err )
			)
		);
		return null;
	} finally {
		button.disabled = false;
	}
};
