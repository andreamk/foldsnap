import { useEffect } from '@wordpress/element';
import { select, useDispatch, useSelect } from '@wordpress/data';
import { Button, Icon, Notice, Spinner } from '@wordpress/components';
import { arrowUp } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../store/constants';
import FoldSnapTooltip from './FoldSnapTooltip';
import FolderMetrics from './FolderMetrics';

const folderIcon = (
	<svg viewBox="0 0 64 64" aria-hidden="true" focusable="false">
		<path
			className="foldsnap-content-folder__tab"
			d="M6 16a4 4 0 0 1 4-4h15l6 7h23a4 4 0 0 1 4 4v25a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4Z"
		/>
		<path
			className="foldsnap-content-folder__front"
			d="M7 26a4 4 0 0 1 4-4h43a4 4 0 0 1 4 4l-3 22a4 4 0 0 1-4 4H11a4 4 0 0 1-4-4Z"
		/>
		<path className="foldsnap-content-folder__highlight" d="M13 27h36" />
	</svg>
);

/**
 * Navigate direct subfolders beside the native media collection.
 *
 * @param {Object}                     props                    Component props.
 * @param {(visible: boolean) => void} props.onVisibilityChange Notify the native browser layout.
 */
export default function ContentFolders( { onVisibilityChange } ) {
	const state = useSelect( ( registry ) => {
		const store = registry( STORE_NAME );
		const folderId = store.getSelectedFolderId() ?? 0;
		return {
			folderId,
			enabled:
				store.getDisplayPreferences().showFoldersInContent &&
				! store.isAllMediaActive(),
			folder: store.getFolderById( folderId ),
			children: store.getChildrenOf( folderId ),
			pagination: store.getParentPagination( folderId ),
			loading: store.isFolderFetching( folderId ),
			error: store.getError(),
		};
	}, [] );
	const { enabled, folderId, folder, children, pagination, loading, error } =
		state;
	const {
		fetchChildren,
		loadMoreChildren,
		selectFolder,
		expandPathTo,
		clearSearch,
	} = useDispatch( STORE_NAME );

	useEffect( () => {
		if (
			enabled &&
			! select( STORE_NAME ).isFolderLoaded( folderId ) &&
			! select( STORE_NAME ).isFolderFetching( folderId )
		) {
			void fetchChildren( folderId );
		}
	}, [ enabled, folderId, fetchChildren ] );
	useEffect( () => {
		onVisibilityChange?.( !! enabled );
		return () => onVisibilityChange?.( false );
	}, [ enabled, onVisibilityChange ] );

	if ( ! enabled ) {
		return null;
	}
	const open = ( id ) => {
		clearSearch();
		selectFolder( id );
		void expandPathTo( id );
	};
	return (
		<section
			className="foldsnap-content-folders"
			aria-label={ __( 'Folders', 'foldsnap' ) }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<ul className="foldsnap-content-folders__list">
				{ folderId !== 0 && folder && (
					<li>
						<FoldSnapTooltip
							content={ __( 'Up one level', 'foldsnap' ) }
						>
							<Button
								className="foldsnap-content-folder foldsnap-content-folder--parent"
								data-folder-id={ folder.parent_id }
								onClick={ () => open( folder.parent_id ) }
							>
								<Icon icon={ arrowUp } size={ 64 } />
								<span className="foldsnap-content-folder__title">
									<span>
										{ __( 'Up one level', 'foldsnap' ) }
									</span>
								</span>
							</Button>
						</FoldSnapTooltip>
					</li>
				) }
				{ children.map( ( child ) => (
					<li key={ child.id }>
						<FoldSnapTooltip
							content={ <FolderMetrics folder={ child } /> }
						>
							<Button
								className="foldsnap-content-folder"
								data-folder-id={ child.id }
								onClick={ () => open( child.id ) }
							>
								<Icon icon={ folderIcon } size={ 64 } />
								<span className="foldsnap-content-folder__title">
									<span>{ child.name }</span>
								</span>
							</Button>
						</FoldSnapTooltip>
					</li>
				) ) }
			</ul>
			{ loading && <Spinner /> }
			{ ! loading && pagination?.page < pagination?.totalPages && (
				<Button
					variant="secondary"
					data-action="load-more"
					onClick={ () => loadMoreChildren( folderId ) }
				>
					{ __( 'Load more folders', 'foldsnap' ) }
				</Button>
			) }
			{ error && ! loading && (
				<Button
					variant="secondary"
					onClick={ () => fetchChildren( folderId ) }
				>
					{ __( 'Retry', 'foldsnap' ) }
				</Button>
			) }
		</section>
	);
}
