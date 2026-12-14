import { Button } from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import {
	chevronDown,
	chevronRight,
	closeSmall,
	Icon,
	pin,
} from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store/constants';

const NAVIGATION_DELAY = 150;

function Shortcut( { id, selected, onOpen } ) {
	const name = useSelect(
		( select ) => select( STORE_NAME ).getPinnedName( id ),
		[ id ]
	);
	const { togglePin } = useDispatch( STORE_NAME );
	return (
		<li className="foldsnap-quick-access__item">
			<Button
				className="foldsnap-quick-access__folder"
				data-folder-id={ id }
				aria-current={ selected ? 'true' : undefined }
				onClick={ onOpen }
			>
				<Icon icon={ pin } size={ 18 } />
				<span>{ name }</span>
			</Button>
			<Button
				className="foldsnap-quick-access__remove"
				icon={ closeSmall }
				size="small"
				onClick={ () => togglePin( id ) }
				label={ sprintf(
					/* translators: %s: folder name. */
					__( 'Unpin %s from Quick Access', 'foldsnap' ),
					name
				) }
			/>
		</li>
	);
}

export default function QuickAccess( { selectedFolderId } ) {
	const ids = useSelect(
		( select ) => select( STORE_NAME ).getPinnedIds(),
		[]
	);
	const [ open, setOpen ] = useState( true );
	const { openShortcut } = useDispatch( STORE_NAME );
	const [ pending, setPending ] = useState( null );

	useEffect( () => {
		if ( ! pending ) {
			return;
		}
		const { id, from } = pending;
		if ( ! open || ! ids.includes( id ) || from !== selectedFolderId ) {
			setPending( null );
			return;
		}

		const controller = new AbortController();
		const { signal } = controller;
		const timer = setTimeout( async () => {
			await openShortcut( id, signal );
			if ( ! signal.aborted ) {
				setPending( null );
			}
		}, NAVIGATION_DELAY );

		return () => {
			clearTimeout( timer );
			controller.abort();
		};
	}, [ pending, selectedFolderId, ids, open, openShortcut ] );

	if ( ! ids.length ) {
		return null;
	}
	return (
		<div className="foldsnap-quick-access">
			<Button
				className="foldsnap-quick-access__toggle"
				aria-expanded={ open }
				onClick={ () => setOpen( ! open ) }
				icon={ open ? chevronDown : chevronRight }
			>
				{ __( 'Quick Access', 'foldsnap' ) }
			</Button>
			{ open && (
				<ul>
					{ ids.map( ( id ) => (
						<Shortcut
							key={ id }
							id={ id }
							selected={
								( pending?.id ?? selectedFolderId ) === id
							}
							onOpen={ () =>
								setPending( { id, from: selectedFolderId } )
							}
						/>
					) ) }
				</ul>
			) }
		</div>
	);
}
