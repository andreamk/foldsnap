import { createRoot } from '@wordpress/element';
import FoldSnapTooltip from '../components/FoldSnapTooltip';

/** Share one tooltip across native WordPress controls and PHP-rendered labels. */
export default function initNativeTooltips() {
	const host = document.createElement( 'div' );
	document.body.appendChild( host );
	createRoot( host ).render( <FoldSnapTooltip placement="top" /> );
}
