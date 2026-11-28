import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Popover, ToggleControl } from '@wordpress/components';
import { cog } from '@wordpress/icons';
import { useDispatch, useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../store/constants';
import { PREF_KEYS } from '../preferences';
import FoldSnapTooltip from './FoldSnapTooltip';

/**
 * Per-user sidebar display controls, applied immediately in every host.
 */
export default function SidebarSettings() {
	const [ anchor, setAnchor ] = useState( null );
	const { allMediaActive, preferences } = useSelect( ( select ) => {
		const store = select( STORE_NAME );
		return {
			allMediaActive: store.isAllMediaActive(),
			preferences: store.getDisplayPreferences(),
		};
	}, [] );
	const { setAllMedia, setDisplayPreference } = useDispatch( STORE_NAME );
	const panel = useRef( null );
	useEffect( () => {
		if ( ! anchor ) {
			return;
		}
		const dismiss = ( event ) => {
			if (
				! anchor.contains( event.target ) &&
				! panel.current?.contains( event.target )
			) {
				setAnchor( null );
			}
		};
		const doc = anchor.ownerDocument;
		doc.addEventListener( 'pointerdown', dismiss, true );
		return () => doc.removeEventListener( 'pointerdown', dismiss, true );
	}, [ anchor ] );
	const controls = [
		{
			key: PREF_KEYS.SHOW_FOLDERS_IN_CONTENT,
			label: __( 'Show folders in media area', 'foldsnap' ),
		},
		{
			key: PREF_KEYS.SHOW_MEDIA_COUNT,
			label: __( 'Show media count', 'foldsnap' ),
		},
		{ key: PREF_KEYS.SHOW_SIZE, label: __( 'Show size', 'foldsnap' ) },
		{
			key: PREF_KEYS.INCLUDE_SUBFOLDERS,
			label: __( 'Include subfolders', 'foldsnap' ),
			help: __(
				'Include subfolders in the media counts and sizes shown next to each folder.',
				'foldsnap'
			),
		},
		{
			key: PREF_KEYS.USE_DISK_SIZE,
			label: __( 'Use disk space', 'foldsnap' ),
			help: __(
				'Includes generated images and editor backups. Turn off to show original upload sizes.',
				'foldsnap'
			),
		},
	];
	return (
		<>
			<FoldSnapTooltip
				content={
					allMediaActive
						? __( 'Settings: All Media active', 'foldsnap' )
						: __( 'Settings', 'foldsnap' )
				}
				disabled={ !! anchor }
			>
				<Button
					icon={ cog }
					label={ __( 'Settings', 'foldsnap' ) }
					showTooltip={ false }
					className={ `foldsnap-sidebar-settings-toggle${ allMediaActive ? ' foldsnap-sidebar-settings-toggle--all-media' : '' }` }
					aria-haspopup="dialog"
					aria-expanded={ !! anchor }
					onClick={ ( event ) =>
						setAnchor( anchor ? null : event.currentTarget )
					}
				/>
			</FoldSnapTooltip>
			{ anchor && (
				<Popover
					anchor={ anchor }
					focusOnMount={
						anchor.matches( ':focus-visible' )
							? 'firstElement'
							: false
					}
					placement="bottom-end"
					offset={ 6 }
					noArrow
					resize={ false }
					shift
					role="dialog"
					aria-label={ __( 'Settings', 'foldsnap' ) }
					onClose={ () => setAnchor( null ) }
					className="foldsnap-tooltip foldsnap-sidebar-settings"
				>
					<div
						ref={ panel }
						className="foldsnap-sidebar-settings__body"
					>
						<strong className="foldsnap-tooltip__heading">
							{ __( 'Settings', 'foldsnap' ) }
						</strong>
						<ToggleControl
							name="allMedia"
							label={ __( 'All Media', 'foldsnap' ) }
							help={ __(
								'Show all media, regardless of folder.',
								'foldsnap'
							) }
							checked={ allMediaActive }
							onChange={ setAllMedia }
						/>
						<div className="foldsnap-sidebar-settings__display">
							{ controls.map( ( { key, label, help } ) => (
								<ToggleControl
									key={ key }
									name={ key }
									label={ label }
									help={ help }
									checked={ preferences[ key ] }
									onChange={ ( value ) =>
										setDisplayPreference( key, value )
									}
								/>
							) ) }
						</div>
					</div>
				</Popover>
			) }
		</>
	);
}
