import { useEffect, useRef } from '@wordpress/element';
import { Popover } from '@wordpress/components';

/**
 * Create a virtual Popover anchor at viewport coordinates.
 *
 * @param {Document} ownerDocument Anchor document.
 * @param {number}   x             Horizontal viewport coordinate.
 * @param {number}   y             Vertical viewport coordinate.
 * @return {Object} Popover virtual anchor.
 */
export const createContextMenuAnchor = ( ownerDocument, x, y ) => ( {
	ownerDocument,
	getBoundingClientRect: () => ( {
		x,
		y,
		top: y,
		right: x,
		bottom: y,
		left: x,
		width: 0,
		height: 0,
		toJSON: () => ( {} ),
	} ),
} );

export default function ActionMenu( {
	anchor,
	openedWithKeyboard,
	onClose,
	label,
	type,
	children,
} ) {
	const menuRef = useRef( null );
	useEffect( () => {
		const ownerDocument = anchor.ownerDocument;
		const dismissOutside = ( event ) => {
			if ( ! menuRef.current?.contains( event.target ) ) {
				onClose();
			}
		};
		const dismissOnEscape = ( event ) => {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				event.stopPropagation();
				// Some host dialogs close on keyup. Keep both events in the menu.
				if ( event.type === 'keyup' ) {
					onClose();
				}
			}
		};
		ownerDocument.addEventListener( 'pointerdown', dismissOutside, true );
		ownerDocument.addEventListener( 'keydown', dismissOnEscape, true );
		ownerDocument.addEventListener( 'keyup', dismissOnEscape, true );
		return () => {
			ownerDocument.removeEventListener(
				'pointerdown',
				dismissOutside,
				true
			);
			ownerDocument.removeEventListener(
				'keydown',
				dismissOnEscape,
				true
			);
			ownerDocument.removeEventListener( 'keyup', dismissOnEscape, true );
		};
	}, [ anchor, onClose ] );

	return (
		<Popover
			anchor={ anchor }
			focusOnMount={ openedWithKeyboard ? 'firstElement' : false }
			placement="bottom-start"
			noArrow
			onClose={ onClose }
			className={ `foldsnap-context-menu foldsnap-${ type }-context-menu` }
		>
			<div
				ref={ menuRef }
				className={ `foldsnap-context-menu__items foldsnap-${ type }-context-menu__items` }
				role="menu"
				aria-label={ label }
			>
				{ children }
			</div>
		</Popover>
	);
}
