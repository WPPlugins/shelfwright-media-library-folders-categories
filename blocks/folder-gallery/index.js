/* Folder gallery block: pick a folder, the gallery shows its images. Rendered on the server. */
( function ( wp ) {
	const { registerBlockType } = wp.blocks;
	const { createElement: el, useState, useEffect, Fragment } = wp.element;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, SelectControl, RangeControl, ToggleControl, Placeholder, Spinner } = wp.components;
	const { __, sprintf } = wp.i18n;
	const ServerSideRender = wp.serverSideRender;

	function useFolders() {
		const [ list, setList ] = useState( null );
		const [ error, setError ] = useState( '' );
		useEffect( () => {
			wp.apiFetch( { path: '/shelfwright/v1/folders' } )
				.then( ( res ) => {
					const by = {};
					res.folders.forEach( ( f ) => ( by[ f.parent ] = ( by[ f.parent ] || [] ).concat( f ) ) );
					const out = [];
					// Every folder once, however deep; a broken parent chain cannot loop.
					const seen = new Set();
					const walk = ( p, d ) => ( by[ p ] || [] ).forEach( ( f ) => {
						if ( seen.has( f.id ) ) {
							return;
						}
						seen.add( f.id );
						out.push( { value: String( f.id ), label: '— '.repeat( d ) + f.name + ' (' + f.count + ')' } );
						walk( f.id, d + 1 );
					} );
					walk( 0, 0 );
					setList( out );
				} )
				.catch( ( e ) => {
					setError( ( e && e.message ) || __( 'Unknown error.', 'shelfwright-media-library-folders-categories' ) );
					setList( [] );
				} );
		}, [] );
		return { list, error };
	}

	registerBlockType( 'shelfwright/folder-gallery', {
		edit( { attributes: a, setAttributes: set } ) {
			const { list: folders, error: loadError } = useFolders();
			const props = useBlockProps();
			const picker = el( SelectControl, {
				label: __( 'Folder', 'shelfwright-media-library-folders-categories' ),
				value: String( a.folder || '' ),
				options: [ { value: '', label: __( 'Choose a folder', 'shelfwright-media-library-folders-categories' ) } ].concat( folders || [] ),
				onChange: ( v ) => set( { folder: Number( v ) || 0 } ),
				__nextHasNoMarginBottom: true,
			} );
			const controls = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Gallery', 'shelfwright-media-library-folders-categories' ) },
					picker,
					el( RangeControl, { label: __( 'Columns', 'shelfwright-media-library-folders-categories' ), value: a.columns, min: 1, max: 9, onChange: ( v ) => set( { columns: v } ) } ),
					el( SelectControl, {
						label: __( 'Image size', 'shelfwright-media-library-folders-categories' ),
						value: a.size,
						options: [
							{ value: 'thumbnail', label: __( 'Thumbnail', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'medium', label: __( 'Medium', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'large', label: __( 'Large', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'full', label: __( 'Full size', 'shelfwright-media-library-folders-categories' ) },
						],
						onChange: ( v ) => set( { size: v } ),
					} ),
					el( SelectControl, {
						label: __( 'Link to', 'shelfwright-media-library-folders-categories' ),
						value: a.link,
						options: [
							{ value: 'file', label: __( 'Image file', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'post', label: __( 'Attachment page', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'none', label: __( 'None', 'shelfwright-media-library-folders-categories' ) },
						],
						onChange: ( v ) => set( { link: v } ),
					} ),
					el( SelectControl, {
						label: __( 'Order', 'shelfwright-media-library-folders-categories' ),
						value: a.orderby,
						options: [
							{ value: 'menu_order', label: __( 'Media Library order', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'date', label: __( 'Newest first', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'title', label: __( 'Title', 'shelfwright-media-library-folders-categories' ) },
							{ value: 'rand', label: __( 'Random', 'shelfwright-media-library-folders-categories' ) },
						],
						onChange: ( v ) => set( { orderby: v, order: v === 'date' ? 'DESC' : 'ASC' } ),
					} ),
					el( RangeControl, { label: __( 'Most images (0 = all)', 'shelfwright-media-library-folders-categories' ), value: a.limit, min: 0, max: 100, onChange: ( v ) => set( { limit: v || 0 } ) } ),
					el( ToggleControl, { label: __( 'Include subfolders', 'shelfwright-media-library-folders-categories' ), checked: !! a.subfolders, onChange: ( v ) => set( { subfolders: v } ), __nextHasNoMarginBottom: true } )
				)
			);
			let body;
			if ( folders === null ) {
				body = el( Placeholder, { icon: 'format-gallery', label: __( 'Folder gallery', 'shelfwright-media-library-folders-categories' ) }, el( Spinner ) );
			} else if ( ! a.folder ) {
				let instructions = folders.length ? __( 'Show the images in a Media Library folder. Images you add to the folder later appear here too.', 'shelfwright-media-library-folders-categories' ) : __( 'Create a folder in Media → Library first.', 'shelfwright-media-library-folders-categories' );
				if ( loadError ) {
					/* translators: %s: error message */
					instructions = sprintf( __( 'The folders could not be loaded: %s', 'shelfwright-media-library-folders-categories' ), loadError );
				}
				body = el( Placeholder, { icon: 'format-gallery', label: __( 'Folder gallery', 'shelfwright-media-library-folders-categories' ), instructions }, folders.length ? picker : null );
			} else {
				body = el( ServerSideRender, {
					block: 'shelfwright/folder-gallery',
					attributes: a,
					EmptyResponsePlaceholder: () => el( Placeholder, { icon: 'format-gallery', label: __( 'Folder gallery', 'shelfwright-media-library-folders-categories' ), instructions: __( 'This folder has no images yet.', 'shelfwright-media-library-folders-categories' ) } ),
				} );
			}
			return el( Fragment, null, controls, el( 'div', props, body ) );
		},
		save: () => null,
	} );
} )( window.wp );
