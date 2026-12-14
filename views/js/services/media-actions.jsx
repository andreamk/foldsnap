import { createRoot, useState } from '@wordpress/element';
import { Button, MenuItem, Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import ActionMenu, { createContextMenuAnchor } from '../components/ActionMenu';
import { flushPendingSaves } from '../preferences';
import {
	getPickerFolderId,
	openMediaReplace,
	refreshPickerTotals,
} from './media-replace';

const removeMedia = async ( model, trash, picker ) => {
	const status = model.get( 'status' );
	const folderId = picker ? await getPickerFolderId( model.id ) : null;
	try {
		if ( trash ) {
			// Core's save-attachment request reads changed attributes from the model.
			model.set( 'status', status === 'trash' ? 'inherit' : 'trash' );
			await model.save();
		} else {
			await model.destroy( { wait: true } );
		}
	} catch {
		model.set( 'status', status );
		document.dispatchEvent(
			new CustomEvent( 'foldsnap:notice', {
				detail: {
					status: 'error',
					message: window.wp.media.view.l10n.errorDeleting,
				},
			} )
		);
		return;
	}
	if ( picker ) {
		if ( trash ) {
			window.foldsnap?.refreshGrid?.();
		}
		refreshPickerTotals( folderId );
		return;
	}
	// Refresh the filtered grid and the sidebar's folder and storage totals together.
	await flushPendingSaves();
	window.location.reload();
};

function MediaActions( { model, tile, onClose, ...props } ) {
	const { link, editLink, url, nonces, status, filename, mime } =
		model.attributes;
	const trash = window.wp.media.view.settings.mediaTrash;
	const picker = !! tile.closest( '.media-modal' );
	const linkProps = picker
		? { target: '_blank', rel: 'noopener noreferrer' }
		: {};
	const trashed = status === 'trash';
	const canEdit = !! nonces?.update;
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const remove = () => {
		onClose();
		void removeMedia( model, trash, picker );
	};
	const trashLabel = trashed
		? __( 'Restore from Trash', 'foldsnap' )
		: __( 'Move to Trash', 'foldsnap' );
	const deleteLabel = __( 'Delete permanently', 'foldsnap' );
	if ( confirmDelete ) {
		return (
			<Modal
				title={ deleteLabel }
				onRequestClose={ onClose }
				bodyOpenClassName="foldsnap-modal-open"
				overlayClassName="foldsnap-modal-overlay"
				className="foldsnap-media-delete"
			>
				<p>
					<strong data-media-id={ model.id }>{ filename }</strong>
				</p>
				<p>
					{ __(
						'Deleting this file from your site cannot be undone.',
						'foldsnap'
					) }
				</p>
				<div className="foldsnap-confirm-actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'foldsnap' ) }
					</Button>
					<Button variant="primary" isDestructive onClick={ remove }>
						{ deleteLabel }
					</Button>
				</div>
			</Modal>
		);
	}
	const replace = () => {
		onClose();
		openMediaReplace( { mediaId: model.id, filename, mime }, tile );
	};
	return (
		<ActionMenu
			type="media"
			label={ __( 'Media actions', 'foldsnap' ) }
			onClose={ onClose }
			{ ...props }
		>
			{ link && (
				<MenuItem
					data-action="view"
					href={ link }
					{ ...linkProps }
					onClick={ onClose }
				>
					{ __( 'View media file', 'foldsnap' ) }
				</MenuItem>
			) }
			{ canEdit && editLink && (
				<MenuItem
					data-action="edit"
					href={ editLink }
					{ ...linkProps }
					onClick={ onClose }
				>
					{ __( 'Edit more details', 'foldsnap' ) }
				</MenuItem>
			) }
			{ canEdit && link && url && (
				<MenuItem
					data-action="download"
					href={ url }
					download
					onClick={ onClose }
				>
					{ __( 'Download file', 'foldsnap' ) }
				</MenuItem>
			) }
			{ canEdit && ! trashed && (
				<MenuItem data-action="replace" onClick={ replace }>
					{ __( 'Replace media file…', 'foldsnap' ) }
				</MenuItem>
			) }
			{ nonces?.delete && ( ! trash || canEdit ) && (
				<MenuItem
					data-action="delete"
					isDestructive={ ! trashed || ! trash }
					onClick={ trash ? remove : () => setConfirmDelete( true ) }
				>
					{ trash ? trashLabel : deleteLabel }
				</MenuItem>
			) }
		</ActionMenu>
	);
}

function openMenu( event ) {
	const tile = event.currentTarget.closest( '.attachment' );
	const button = tile.querySelector( '.foldsnap-media-actions' );
	const model = window.wp.media.attachment( tile.dataset.id );
	if (
		! button ||
		! model ||
		tile
			.closest( '.attachments-browser' )
			?.querySelector( '.media-toolbar-mode-select' )
	) {
		return;
	}
	event.preventDefault();
	event.stopPropagation();
	const keyboard =
		event.type === 'keydown' ||
		( event.type === 'click' && ! event.detail );
	const rect = button.getBoundingClientRect();
	const pointer = event.type === 'contextmenu';
	const anchor = createContextMenuAnchor(
		document,
		pointer ? event.clientX : rect.left,
		pointer ? event.clientY : rect.bottom
	);
	const host = document.createElement( 'div' );
	document.body.appendChild( host );
	const root = createRoot( host );
	button.setAttribute( 'aria-expanded', 'true' );
	const close = () => {
		button.setAttribute( 'aria-expanded', 'false' );
		root.unmount();
		host.remove();
		if ( keyboard ) {
			tile.focus();
		}
	};
	root.render(
		<MediaActions
			model={ model }
			tile={ tile }
			anchor={ anchor }
			openedWithKeyboard={ keyboard }
			onClose={ close }
		/>
	);
}

function handleKey( event ) {
	if (
		event.key === 'ContextMenu' ||
		( event.shiftKey && event.key === 'F10' )
	) {
		openMenu( event );
	} else if ( event.target.closest( '.foldsnap-media-actions' ) ) {
		event.stopPropagation();
	}
}

/**
 * Extend the host's own attachment view, including custom native pickers.
 *
 * @param {Object} AttachmentView Native Backbone view class.
 * @return {Object} Attachment view class with file actions.
 */
export default function withMediaActions( AttachmentView ) {
	return AttachmentView.extend( {
		render( ...args ) {
			const result = AttachmentView.prototype.render.apply( this, args );
			if (
				! this.model.id ||
				this.model.get( 'uploading' ) ||
				this.el.querySelector( '.foldsnap-media-actions' )
			) {
				return result;
			}
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className =
				'foldsnap-media-actions dashicons dashicons-ellipsis';
			button.setAttribute(
				'aria-label',
				sprintf(
					/* translators: %s: media filename. */
					__( 'Actions for %s', 'foldsnap' ),
					this.model.get( 'filename' )
				)
			);
			button.setAttribute( 'aria-haspopup', 'menu' );
			button.setAttribute( 'aria-expanded', 'false' );
			button.addEventListener( 'click', openMenu );
			this.el.appendChild( button );
			this.el.addEventListener( 'contextmenu', openMenu );
			this.el.addEventListener( 'keydown', handleKey, true );
			return result;
		},
	} );
}
