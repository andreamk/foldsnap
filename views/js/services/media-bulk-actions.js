import { __ } from '@wordpress/i18n';
import { pollUntilGridReady } from './grid-reflector';
import { getSelectedMediaIds, requestMediaMove } from './media-move';

const ACTION = 'foldsnap_move';

/** Add the move dialog to the native list and grid bulk actions. */
export default function initMediaBulkActions() {
	if ( window.foldsnap_data.mediaMode === 'list' ) {
		const form = document.getElementById( 'posts-filter' );
		if ( ! form ) {
			return;
		}
		for ( const name of [ 'action', 'action2' ] ) {
			form.querySelector( `select[name="${ name }"]` )?.add(
				new window.Option( __( 'Move to folder…', 'foldsnap' ), ACTION )
			);
		}
		form.addEventListener( 'submit', ( event ) => {
			const id = event.submitter?.id;
			if ( id !== 'doaction' && id !== 'doaction2' ) {
				return;
			}
			const name = id === 'doaction2' ? 'action2' : 'action';
			if (
				form.querySelector( `select[name="${ name }"]` )?.value ===
				ACTION
			) {
				event.preventDefault();
				requestMediaMove( getSelectedMediaIds() );
			}
		} );
		return;
	}

	pollUntilGridReady( () => {
		const frame = window.wp?.media?.frame;
		if ( ! frame?.content?.get()?.toolbar ) {
			return false;
		}
		const Button = window.wp.media.view.Button;
		const MoveButton = Button.extend( {
			initialize() {
				Button.prototype.initialize.apply( this, arguments );
				this.listenTo(
					frame,
					'select:activate select:deactivate selection:toggle',
					this.update
				);
			},
			update() {
				this.model.set(
					'disabled',
					! frame.state().get( 'selection' )?.length
				);
				this.$el.toggleClass(
					'hidden',
					! frame.isModeActive( 'select' )
				);
			},
			render() {
				Button.prototype.render.apply( this, arguments );
				this.$el
					.addClass( 'foldsnap-move-selected' )
					.attr(
						'data-foldsnap-tooltip',
						__(
							'You can also drag selected media onto a folder.',
							'foldsnap'
						)
					);
				this.update();
				return this;
			},
		} );
		const attach = () => {
			const toolbar = frame.content.get()?.toolbar;
			if ( ! toolbar || toolbar.get( 'foldsnapMove' ) ) {
				return;
			}
			toolbar.set(
				'foldsnapMove',
				new MoveButton( {
					controller: frame,
					text: __( 'Move selected media…', 'foldsnap' ),
					size: '',
					priority: -79,
					click: () =>
						requestMediaMove(
							frame.state().get( 'selection' ).pluck( 'id' )
						),
				} ).render()
			);
		};
		frame.on( 'content:render:browse', attach );
		attach();
		return true;
	} );
}
