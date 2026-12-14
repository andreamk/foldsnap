/* global jQuery, MutationObserver, Node */

/**
 * FoldSnap Drag & Drop Bridge
 *
 * Uses jQuery UI draggable/droppable to enable dragging native WordPress
 * grid attachments and list-table rows onto sidebar folders and content tiles.
 *
 * Communicates with the React app via wp.data store:
 *   wp.data.dispatch('foldsnap/folders').assignMedia(folderId, mediaIds)
 *
 * @param {Object} $  jQuery instance.
 * @param {Object} wp WordPress global object.
 */
( function ( $, wp ) {
	if ( ! $ || ! wp || ! wp.data ) {
		return;
	}

	const STORE_NAME = 'foldsnap/folders';

	const GRID_ATTACHMENT_SELECTOR = '.foldsnap-folder-browser .attachment';
	const LIST_ROW_SELECTOR = '.wp-list-table.media tbody tr[id^="post-"]';
	const FOLDER_TARGET_SELECTOR =
		'.foldsnap-folder-item, .foldsnap-content-folder, .foldsnap-quick-access__folder';

	/**
	 * Parse media IDs from a jQuery collection.
	 *
	 * @param {Object} $elements Attachment elements or list-table rows.
	 * @param {string} attribute Attribute containing the media ID.
	 * @return {number[]} Array of attachment IDs.
	 */
	function collectIds( $elements, attribute ) {
		const ids = [];
		$elements.each( function () {
			const id = parseInt( $( this ).attr( attribute ), 10 );
			if ( ! isNaN( id ) ) {
				ids.push( id );
			}
		} );
		return ids;
	}

	/**
	 * Collect IDs for a grid drag. Multiple selected attachments move together
	 * only while WordPress is explicitly in Bulk Select mode and the dragged
	 * attachment itself belongs to that selection.
	 *
	 * @param {Object} $draggedItem The attachment element being dragged.
	 * @return {number[]} Array of attachment IDs.
	 */
	function getGridSelectedIds( $draggedItem ) {
		const isBulkMode = $draggedItem
			.closest( '.media-frame' )
			.hasClass( 'mode-select' );
		if ( ! isBulkMode || ! $draggedItem.hasClass( 'selected' ) ) {
			return collectIds( $draggedItem, 'data-id' );
		}

		return collectIds(
			$draggedItem
				.closest( '.media-frame' )
				.find( '.attachments-browser .attachment.selected' ),
			'data-id'
		);
	}

	/**
	 * Collect IDs for a list-table drag. Checked rows move together only when
	 * the dragged row is checked; dragging any unchecked row remains a
	 * single-item operation.
	 *
	 * @param {Object} $draggedRow The list-table row being dragged.
	 * @return {number[]} Array of attachment IDs.
	 */
	function getListSelectedIds( $draggedRow ) {
		const $draggedCheckbox = $draggedRow.find( 'input[name="media[]"]' );
		if ( ! $draggedCheckbox.prop( 'checked' ) ) {
			return collectIds( $draggedCheckbox, 'value' );
		}

		return collectIds(
			$draggedRow
				.closest( '.wp-list-table.media' )
				.find( 'input[name="media[]"]:checked' ),
			'value'
		);
	}

	/**
	 * Resolve the media IDs represented by one draggable element.
	 *
	 * @param {Object} $element Grid attachment or list-table row.
	 * @return {number[]} Array of attachment IDs.
	 */
	function getDraggedIds( $element ) {
		return $element.is( 'tr' )
			? getListSelectedIds( $element )
			: getGridSelectedIds( $element );
	}

	/**
	 * Build the shared drag helper for grid and list modes.
	 *
	 * @param {number[]} ids Attachment IDs in this drag operation.
	 * @return {Object} jQuery drag helper.
	 */
	function buildDragHelper( ids ) {
		const $helper = $( '<div class="foldsnap-drag-helper"></div>' );
		$helper.text(
			wp.i18n.sprintf(
				// translators: %d is the number of media items being dragged.
				wp.i18n._n( '%d item', '%d items', ids.length, 'foldsnap' ),
				ids.length
			)
		);
		$helper.attr( 'data-ids', ids.join( ',' ) );
		return $helper;
	}

	/**
	 * Make a native media element draggable via jQuery UI.
	 *
	 * @param {HTMLElement} el The grid attachment or list-table row.
	 */
	function makeDraggable( el ) {
		const $el = $( el );

		if ( $el.data( 'foldsnap-draggable' ) ) {
			return;
		}
		$el.data( 'foldsnap-draggable', true );

		const isListRow = $el.is( 'tr' );
		if ( isListRow ) {
			const $selectionCell = $el.find( '.check-column' ).first();
			if (
				$selectionCell.length &&
				! $selectionCell.find( '.foldsnap-list-drag-handle' ).length
			) {
				const $handle = $(
					'<button type="button" class="button-link foldsnap-list-drag-handle"></button>'
				);
				$handle.attr(
					'aria-label',
					wp.i18n.__( 'Drag media to folder', 'foldsnap' )
				);
				$handle.append(
					'<span class="dashicons dashicons-move" aria-hidden="true"></span>'
				);
				$handle.attr(
					'data-foldsnap-tooltip',
					wp.i18n.__( 'Drag media to folder', 'foldsnap' )
				);
				$selectionCell.append( $handle );
			}
		}

		$el.draggable( {
			helper() {
				return buildDragHelper( getDraggedIds( $el ) );
			},
			...( isListRow
				? {
						handle: '.foldsnap-list-drag-handle',
						cancel: 'input, textarea, select, option, a',
					}
				: {} ),
			appendTo: 'body',
			cursor: 'move',
			cursorAt: { left: 10, top: 10 },
			distance: 8,
			revert: 'invalid',
			revertDuration: 200,
			zIndex: 100000,
			start() {
				$el.addClass( 'foldsnap-dragging' );
			},
			stop() {
				$el.removeClass( 'foldsnap-dragging' );
			},
		} );
	}

	/**
	 * Make sidebar folders and content tiles droppable via jQuery UI.
	 * Re-scanned when the React tree re-renders (MutationObserver).
	 */
	function initDroppables() {
		$( FOLDER_TARGET_SELECTOR ).each( function () {
			const $folder = $( this );

			if ( $folder.data( 'foldsnap-droppable' ) ) {
				return;
			}
			$folder.data( 'foldsnap-droppable', true );

			$folder.droppable( {
				accept: `${ GRID_ATTACHMENT_SELECTOR }, ${ LIST_ROW_SELECTOR }`,
				greedy: true,
				hoverClass: 'foldsnap-folder-item--drag-over',
				tolerance: 'pointer',
				drop( event, ui ) {
					const rawIds = ui.helper.attr( 'data-ids' );
					if ( ! rawIds ) {
						return;
					}

					const mediaIds = rawIds
						.split( ',' )
						.map( ( s ) => parseInt( s, 10 ) )
						.filter( ( n ) => ! isNaN( n ) );

					if ( ! mediaIds.length ) {
						return;
					}

					const folderId = parseInt(
						$folder.attr( 'data-folder-id' ),
						10
					);
					if ( isNaN( folderId ) ) {
						return;
					}

					wp.data
						.dispatch( STORE_NAME )
						.assignMedia( folderId, mediaIds )
						.then( () => {
							if ( ui.draggable.is( 'tr' ) ) {
								window.location.reload();
								return;
							}
							return window.foldsnap?.finishMediaMove?.(
								folderId,
								mediaIds
							);
						} )
						.catch( ( error ) => {
							document.dispatchEvent(
								new CustomEvent( 'foldsnap:notice', {
									detail: {
										status: 'error',
										message:
											error.message ||
											wp.i18n.__(
												'Media could not be moved. Please try again.',
												'foldsnap'
											),
									},
								} )
							);
						} );
				},
			} );
		} );
	}

	/**
	 * Initialise draggables on existing grid attachments and list-table rows.
	 */
	function initDraggables() {
		$( `${ GRID_ATTACHMENT_SELECTOR }, ${ LIST_ROW_SELECTOR }` ).each(
			function () {
				makeDraggable( this );
			}
		);
	}

	/**
	 * Watch a container for added subtrees. Calls `onAdd()` once per
	 * mutation batch when at least one added node matches `selector`.
	 *
	 * @param {Element}    container Container to observe.
	 * @param {string}     selector  CSS selector to match against added nodes.
	 * @param {() => void} onAdd     Callback to run on match.
	 */
	function observeAdditions( container, selector, onAdd ) {
		if ( ! container ) {
			return;
		}
		const observer = new MutationObserver( ( mutations ) => {
			for ( const mutation of mutations ) {
				for ( const node of mutation.addedNodes ) {
					if ( node.nodeType !== Node.ELEMENT_NODE ) {
						continue;
					}
					if (
						node.matches?.( selector ) ||
						node.querySelector?.( selector )
					) {
						onAdd();
						return;
					}
				}
			}
		} );
		observer.observe( container, { childList: true, subtree: true } );
	}

	$( () => {
		initDraggables();
		initDroppables();

		// Both the Backbone media modal and the React sidebar can be created
		// long after DOM ready. Observing body covers upload.php and every
		// post-editor modal without a fragile polling deadline.
		observeAdditions(
			document.body,
			`${ GRID_ATTACHMENT_SELECTOR }, ${ LIST_ROW_SELECTOR }`,
			initDraggables
		);
		observeAdditions(
			document.body,
			FOLDER_TARGET_SELECTOR,
			initDroppables
		);
	} );
} )( jQuery, window.wp );
