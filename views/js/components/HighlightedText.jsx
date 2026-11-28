/**
 * Emphasize path separators and literal search matches as separate text nodes.
 *
 * @param {Object} props       Component props.
 * @param {string} props.text  Complete text to display.
 * @param {string} props.query Search text.
 * @return {Array|string} Text interleaved with bold matches.
 */
export default function HighlightedText( { text, query } ) {
	const needle = query.trim();
	const pattern = needle
		? new RegExp(
				`(${ needle.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) })|(/)`,
				'gi'
			)
		: /\//g;
	const parts = [];
	let offset = 0;
	for ( const match of text.matchAll( pattern ) ) {
		parts.push( text.slice( offset, match.index ) );
		parts.push(
			<strong
				key={ match.index }
				className={
					match[ 1 ]
						? 'foldsnap-search-match'
						: 'foldsnap-path-separator'
				}
			>
				{ match[ 0 ] }
			</strong>
		);
		offset = match.index + match[ 0 ].length;
	}
	parts.push( text.slice( offset ) );
	return parts;
}
