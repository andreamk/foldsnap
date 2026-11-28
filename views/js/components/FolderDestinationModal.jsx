import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Icon,
	Modal,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import HighlightedText from './HighlightedText';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Browse paginated destinations without changing the library selection.
 *
 * @param {Object}                                      props             Component props.
 * @param {string}                                      props.title       Dialog title.
 * @param {() => void}                                  props.onClose     Close callback.
 * @param {(id: number, path: string) => Promise<void>} props.onMove      Async move callback.
 * @param {?number}                                     props.excludedId  Folder whose subtree cannot be selected.
 * @param {Object[]}                                    props.initialPath Current attachment folder path.
 */
export default function FolderDestinationModal( {
	title,
	onClose,
	onMove,
	excludedId = null,
	initialPath = [],
} ) {
	const [ trail, setTrail ] = useState( () =>
		initialPath.filter( ( folder ) => folder.id !== 0 )
	);
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const folderId = trail.at( -1 )?.id ?? 0;
	const searching = query.trim().length > 0;
	const root = { id: 0, name: __( 'Root', 'foldsnap' ) };
	const path = [ root, ...trail ];
	const destination = [
		__( 'Root', 'foldsnap' ),
		...trail.map( ( folder ) => folder.name ),
	].join( ' / ' );

	useEffect( () => {
		let cancelled = false;
		setLoading( true );
		setError( '' );
		const timer = setTimeout(
			async () => {
				try {
					const params = new URLSearchParams( {
						page,
						per_page: 50,
					} );
					if ( query.trim() ) {
						params.set( 'search', query.trim() );
						params.set( 'orderby', 'depth' );
					} else {
						params.set( 'parent_ids[]', folderId );
					}
					const response = await apiFetch( {
						path: `/foldsnap/v1/folders?${ params }`,
					} );
					if ( ! cancelled ) {
						setResult( response );
					}
				} catch ( failure ) {
					if ( ! cancelled ) {
						setError(
							failure.message ||
								__( 'Folders could not be loaded.', 'foldsnap' )
						);
					}
				} finally {
					if ( ! cancelled ) {
						setLoading( false );
					}
				}
			},
			query ? 300 : 0
		);
		return () => {
			cancelled = true;
			clearTimeout( timer );
		};
	}, [ folderId, page, query ] );

	const openFolder = ( folder, ancestors = trail ) => {
		setTrail(
			folder.id === 0
				? []
				: [ ...ancestors.filter( ( item ) => item.id !== 0 ), folder ]
		);
		setQuery( '' );
		setPage( 1 );
	};
	const move = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await onMove( folderId, destination );
			onClose();
		} catch ( failure ) {
			setError(
				failure.message ||
					__( 'Move failed. Please try again.', 'foldsnap' )
			);
		} finally {
			setBusy( false );
		}
	};
	const searchEntries = result?.mode === 'search' ? result.results : [];
	const entries = (
		searching
			? [ ...searchEntries ]
			: ( result?.folders ?? [] ).map( ( folder ) => ( {
					folder,
					breadcrumb: path,
				} ) )
	).filter(
		( entry ) =>
			entry.folder.id !== excludedId &&
			! entry.breadcrumb?.some(
				( ancestor ) => ancestor.id === excludedId
			)
	);
	if (
		searching &&
		page === 1 &&
		root.name
			.toLocaleLowerCase()
			.includes( query.trim().toLocaleLowerCase() )
	) {
		entries.unshift( { folder: root, breadcrumb: [] } );
	}
	const totalPages = result?.total_pages ?? 1;

	return (
		<Modal
			bodyOpenClassName="foldsnap-modal-open"
			overlayClassName="foldsnap-modal-overlay"
			className="foldsnap-destination-modal"
			title={ title }
			onRequestClose={ busy ? () => {} : onClose }
			size="large"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="foldsnap-destination-selected">
				<span className="foldsnap-destination-selected__label">
					{ __( 'Selected destination', 'foldsnap' ) }
				</span>
				<div className="foldsnap-destination-selected__path">
					<nav
						aria-label={ __(
							'Destination folder path',
							'foldsnap'
						) }
					>
						{ path.map( ( folder, index ) => (
							<span key={ folder.id }>
								{ index > 0 && (
									<span
										className="foldsnap-destination-separator"
										aria-hidden="true"
									>
										{ ' ' }
										/{ ' ' }
									</span>
								) }
								{ index === path.length - 1 ? (
									<span
										data-folder-id={ folder.id }
										aria-current="location"
									>
										{ folder.name }
									</span>
								) : (
									<Button
										variant="link"
										data-folder-id={ folder.id }
										disabled={ busy }
										onClick={ () =>
											openFolder(
												folder,
												path.slice( 0, index )
											)
										}
									>
										{ folder.name }
									</Button>
								) }
							</span>
						) ) }
					</nav>
				</div>
				<p className="screen-reader-text" aria-live="polite">
					{ sprintf(
						/* translators: %s: chosen folder path. */ __(
							'Destination: %s',
							'foldsnap'
						),
						destination
					) }
				</p>
			</div>
			<TextControl
				label={ __( 'Find destination folder', 'foldsnap' ) }
				value={ query }
				onChange={ ( value ) => {
					setQuery( value );
					setPage( 1 );
				} }
				disabled={ busy }
			/>
			<div className="foldsnap-destination-browser">
				<div className="foldsnap-destination-browser__header">
					<span>
						{ searching
							? __( 'Search results', 'foldsnap' )
							: __( 'Folders', 'foldsnap' ) }
					</span>
					{ ! searching && trail.length > 0 && (
						<Button
							variant="tertiary"
							icon="arrow-up-alt2"
							aria-label={ __( 'Up one level', 'foldsnap' ) }
							disabled={ busy }
							onClick={ () =>
								openFolder( path.at( -2 ), path.slice( 0, -2 ) )
							}
						>
							{ __( 'Up one level', 'foldsnap' ) }
						</Button>
					) }
				</div>
				<p className="foldsnap-destination-browser__help">
					{ __(
						'Open a folder to select it as the destination.',
						'foldsnap'
					) }
				</p>
				<div
					className="foldsnap-destination-results"
					aria-busy={ loading }
				>
					{ loading ? (
						<Spinner />
					) : (
						<ul className="foldsnap-destination-list">
							{ entries.map( ( entry ) => {
								const fullPath = [
									...entry.breadcrumb.map(
										( item ) => item.name
									),
									entry.folder.name,
								].join( ' / ' );
								return (
									<li key={ entry.folder.id }>
										<Button
											variant="tertiary"
											className="foldsnap-destination-folder"
											data-folder-id={ entry.folder.id }
											disabled={ busy }
											aria-label={
												searching
													? fullPath
													: entry.folder.name
											}
											onClick={ () =>
												openFolder(
													entry.folder,
													entry.breadcrumb
												)
											}
										>
											<span className="foldsnap-destination-folder__text">
												<span className="foldsnap-destination-folder__name">
													<HighlightedText
														text={
															entry.folder.name
														}
														query={ query.trim() }
													/>
												</span>
												<span
													className="foldsnap-destination-folder__path"
													data-ancestor-ids={ entry.breadcrumb
														.map(
															( folder ) =>
																folder.id
														)
														.join( ',' ) }
												>
													{ '/ ' +
														entry.breadcrumb
															.filter(
																( item ) =>
																	item.id !==
																	0
															)
															.map(
																( item ) =>
																	item.name
															)
															.join( ' / ' ) }
												</span>
											</span>
											<Icon
												icon="arrow-right-alt2"
												aria-hidden="true"
												size={ 18 }
											/>
										</Button>
									</li>
								);
							} ) }
							{ entries.length === 0 && (
								<li className="foldsnap-destination-empty">
									{ __(
										'No folders found here.',
										'foldsnap'
									) }
								</li>
							) }
						</ul>
					) }
				</div>
				{ totalPages > 1 && (
					<div
						className="foldsnap-destination-pagination"
						data-page={ page }
						data-pages={ totalPages }
					>
						<Button
							variant="tertiary"
							disabled={ busy || loading || page === 1 }
							data-action="prev"
							onClick={ () => setPage( page - 1 ) }
						>
							{ __( 'Previous page', 'foldsnap' ) }
						</Button>
						<span>
							{ sprintf(
								/* translators: 1: current page, 2: total pages. */ __(
									'Page %1$d of %2$d',
									'foldsnap'
								),
								page,
								totalPages
							) }
						</span>
						<Button
							variant="tertiary"
							disabled={ busy || loading || page >= totalPages }
							data-action="next"
							onClick={ () => setPage( page + 1 ) }
						>
							{ __( 'Next page', 'foldsnap' ) }
						</Button>
					</div>
				) }
			</div>
			<div className="foldsnap-destination-footer">
				<Button
					variant="secondary"
					disabled={ busy }
					onClick={ onClose }
				>
					{ __( 'Cancel', 'foldsnap' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ busy || loading || searching }
					isBusy={ busy }
					onClick={ move }
				>
					{ __( 'Move here', 'foldsnap' ) }
				</Button>
			</div>
		</Modal>
	);
}
