import { createRoot } from '@wordpress/element';
import withMediaActions from './media-actions';
import ContentFolders from '../components/ContentFolders';

const PATCH_FLAG = '__foldsnapContentFoldersPatched';

/** Add a separate folder view without changing native attachment models. */
export default function initContentFolders() {
	if (
		window.foldsnap_data.isMediaLibrary &&
		window.foldsnap_data.mediaMode === 'list'
	) {
		const table = document.querySelector( '.wp-list-table.media' );
		if ( table ) {
			const host = document.createElement( 'div' );
			table.before( host );
			createRoot( host ).render( <ContentFolders /> );
		}
	}
	const media = window.wp?.media;
	const Browser = media?.view?.AttachmentsBrowser;
	if ( ! Browser || Browser.prototype[ PATCH_FLAG ] ) {
		return;
	}
	const createAttachments = Browser.prototype.createAttachments;
	Browser.prototype.createAttachments = function ( ...args ) {
		if (
			! this.collection?.props ||
			this.collection instanceof media.model.Selection
		) {
			return createAttachments.apply( this, args );
		}
		// Extend this browser's tile class only. Selection and ordering views stay native.
		this.options.AttachmentView = withMediaActions(
			this.options.AttachmentView || media.view.Attachment.Library
		);
		const result = createAttachments.apply( this, args );
		this.el.classList.add( 'foldsnap-folder-browser' );
		const browser = this;
		const wrapper = this.attachmentsWrapper.el;
		const hasLoadMore = ! media.view.settings.infiniteScrolling;
		const originalScrollElement = this.attachments.options.scrollElement;
		const modal = !! this.controller.modal;
		let layoutEnabled = false;
		const syncColumns = () => {
			const style = window.getComputedStyle( wrapper );
			const width =
				wrapper.clientWidth -
				parseFloat( style.paddingLeft ) -
				parseFloat( style.paddingRight );
			if ( ! layoutEnabled || width <= 0 ) {
				return;
			}
			const columns =
				Math.min(
					Math.round(
						width / browser.attachments.options.idealColumnWidth
					),
					12
				) || 1;
			wrapper.style.setProperty(
				'--foldsnap-content-columns',
				String( columns )
			);
			browser.attachments.columns = columns;
			browser.el
				.closest( '.media-frame-content' )
				?.setAttribute( 'data-columns', String( columns ) );
		};
		const resizeObserver = new window.ResizeObserver( syncColumns );
		const onVisibilityChange = ( enabled ) => {
			if ( enabled === layoutEnabled ) {
				return;
			}
			layoutEnabled = enabled;
			browser.el.classList.toggle(
				'foldsnap-content-folders-enabled',
				enabled
			);
			// Core's wrapper layout supports both load-more and infinite scrolling.
			browser.el.classList.toggle(
				'has-load-more',
				hasLoadMore || enabled
			);
			if ( enabled ) {
				resizeObserver.observe( wrapper );
				syncColumns();
			} else {
				resizeObserver.disconnect();
				wrapper.style.removeProperty( '--foldsnap-content-columns' );
				browser.attachments.setColumns();
			}
			if ( modal ) {
				if ( enabled ) {
					wrapper.appendChild( browser.uploader.el );
				} else if ( wrapper.parentNode === browser.el ) {
					browser.el.insertBefore( browser.uploader.el, wrapper );
				}
			}
			if ( modal && originalScrollElement ) {
				const attachments = browser.attachments;
				window
					.jQuery( attachments.options.scrollElement )
					.off( 'scroll', attachments.scroll );
				attachments.options.scrollElement = enabled
					? wrapper
					: originalScrollElement;
				window
					.jQuery( attachments.options.scrollElement )
					.on( 'scroll', attachments.scroll );
			}
		};
		const FolderView = media.View.extend( {
			className: 'foldsnap-content-folders-host',
			render() {
				this.root ??= createRoot( this.el );
				this.root.render(
					<ContentFolders onVisibilityChange={ onVisibilityChange } />
				);
				return this;
			},
			dispose() {
				this.root?.unmount();
				this.root = null;
				return media.View.prototype.dispose.apply( this, arguments );
			},
		} );
		this.views.add( '.attachments-wrapper', new FolderView(), { at: 0 } );
		return result;
	};
	Browser.prototype[ PATCH_FLAG ] = true;
}
