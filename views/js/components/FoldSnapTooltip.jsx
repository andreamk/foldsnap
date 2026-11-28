import {
	cloneElement,
	useCallback,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { Popover } from '@wordpress/components';

/**
 * Show formatted, non-interactive help on hover or keyboard focus.
 *
 * @param {Object}                    props           Component props.
 * @param {JSX.Element}               props.children  React trigger. Omit to serve native controls marked with data-foldsnap-tooltip.
 * @param {import('react').ReactNode} props.content   Tooltip content.
 * @param {string}                    props.placement Tooltip position relative to the trigger.
 * @param {boolean}                   props.disabled  Suppress during other interactions.
 */
export default function FoldSnapTooltip( {
	children,
	content,
	disabled = false,
	placement = 'right-start',
} ) {
	const id = `foldsnap-tooltip-${ useId() }`;
	const [ anchor, setAnchor ] = useState( null );
	const timer = useRef();
	const clearTimer = useCallback( () => clearTimeout( timer.current ), [] );
	const close = useCallback( () => {
		clearTimer();
		setAnchor( null );
	}, [ clearTimer ] );

	useEffect( () => clearTimer, [ clearTimer ] );
	useEffect( () => {
		if ( disabled ) {
			close();
		}
	}, [ disabled, close ] );

	useEffect( () => {
		if ( ! anchor ) {
			return;
		}
		const document = anchor.ownerDocument;
		const handleKeyDown = ( event ) => {
			if ( event.key === 'Escape' ) {
				event.stopPropagation();
				close();
			}
		};
		document.addEventListener( 'keydown', handleKeyDown, true );
		document.addEventListener( 'pointerdown', close, true );
		return () => {
			document.removeEventListener( 'keydown', handleKeyDown, true );
			document.removeEventListener( 'pointerdown', close, true );
		};
	}, [ anchor, close ] );

	const show = ( event, target = event.currentTarget ) => {
		clearTimer();
		if ( disabled || event.pointerType === 'touch' || event.buttons > 0 ) {
			return;
		}
		if ( target !== anchor ) {
			timer.current = setTimeout( () => setAnchor( target ), 350 );
		}
	};
	const hide = () => {
		clearTimer();
		timer.current = setTimeout( close, 150 );
	};
	// The WordPress toolbar and server-rendered settings own their DOM nodes.
	// Delegate events so controls inserted after a grid refresh also receive help.
	useEffect( () => {
		if ( children ) {
			return;
		}
		const handle = ( event ) => {
			const trigger = event.target.closest?.( '[data-foldsnap-tooltip]' );
			if ( ! trigger || trigger.contains( event.relatedTarget ) ) {
				return;
			}
			switch ( event.type ) {
				case 'pointerover':
				case 'focusin':
					show( event, trigger );
					break;
				case 'pointerout':
					hide();
					break;
				default:
					close();
			}
		};
		const events = [
			'pointerover',
			'pointerout',
			'focusin',
			'focusout',
			'pointerdown',
		];
		events.forEach( ( name ) =>
			document.addEventListener( name, handle, true )
		);
		return () =>
			events.forEach( ( name ) =>
				document.removeEventListener( name, handle, true )
			);
	} );

	useEffect( () => {
		if ( children || ! anchor ) {
			return;
		}
		const previous = anchor.getAttribute( 'aria-describedby' );
		anchor.setAttribute(
			'aria-describedby',
			[ previous, id ].filter( Boolean ).join( ' ' )
		);
		return () => {
			if ( previous ) {
				anchor.setAttribute( 'aria-describedby', previous );
			} else {
				anchor.removeAttribute( 'aria-describedby' );
			}
		};
	}, [ anchor, children, id ] );

	const handlers = {
		onPointerEnter: show,
		onPointerLeave: hide,
		onFocus: ( event ) => {
			if ( ! event.currentTarget.contains( event.relatedTarget ) ) {
				show( event );
			}
		},
		onBlur: close,
		onClick: close,
		onContextMenu: close,
		onPointerDown: close,
		onKeyDown: ( event ) => {
			if ( event.key === 'Escape' ) {
				close();
			}
		},
	};
	const triggerProps = Object.fromEntries(
		Object.entries( handlers ).map( ( [ name, handler ] ) => [
			name,
			( event ) => {
				children.props[ name ]?.( event );
				handler( event );
			},
		] )
	);
	const isOpen = anchor && ! disabled;

	return (
		<>
			{ children &&
				cloneElement( children, {
					...triggerProps,
					'aria-describedby':
						[
							children.props[ 'aria-describedby' ],
							isOpen ? id : null,
						]
							.filter( Boolean )
							.join( ' ' ) || undefined,
				} ) }
			{ isOpen && (
				<Popover
					anchor={ anchor }
					placement={ placement }
					offset={ 6 }
					focusOnMount={ false }
					constrainTabbing={ false }
					animate={ false }
					noArrow
					resize={ false }
					shift
					onClose={ close }
					className="foldsnap-tooltip"
					onPointerEnter={ clearTimer }
					onPointerLeave={ hide }
				>
					<div
						id={ id }
						role="tooltip"
						className="foldsnap-tooltip__body"
					>
						{ content ?? anchor.dataset.foldsnapTooltip }
					</div>
				</Popover>
			) }
		</>
	);
}
