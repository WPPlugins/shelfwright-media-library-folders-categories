/* Shelfwright: Media → Import from server.
 * Choose a folder on the server, see what an import would do, import it (resumable: the server keeps the
 * position, so the page can be closed and opened again), and see every file that could not be imported. */
( function () {
	const app = document.getElementById( 'shelfwright-server-app' );
	const config = window.shelfwrightServer;
	if ( ! app || ! config || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	const { __, _n, sprintf } = wp.i18n;

	/* ---------- helpers ---------- */

	function h( tag, attrs, ...kids ) {
		const el = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( v === false || v === null || v === undefined ) {
				return;
			}
			if ( k === 'class' ) {
				el.className = v;
			} else if ( k === 'text' ) {
				el.textContent = v;
			} else if ( k.startsWith( 'on' ) ) {
				el.addEventListener( k.slice( 2 ), v );
			} else {
				el.setAttribute( k, v === true ? '' : v );
			}
		} );
		kids.flat( Infinity ).forEach( ( c ) => c !== null && c !== undefined && c !== false && el.append( c ) );
		return el;
	}
	const api = ( path, opts ) => wp.apiFetch( Object.assign( { path: '/shelfwright/v1' + path }, opts || {} ) );
	const num = ( n ) => Number( n ).toLocaleString();
	const size = ( bytes ) => {
		const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		let v = Number( bytes );
		let i = 0;
		while ( v >= 1024 && i < units.length - 1 ) {
			v /= 1024;
			i++;
		}
		return ( i === 0 ? String( v ) : v.toFixed( v < 10 ? 1 : 0 ) ) + ' ' + units[ i ];
	};
	const errorText = ( e ) => ( e && e.message ? e.message : __( 'The request failed. Check your connection and try again.', 'shelfwright-media-library-folders-categories' ) );
	const types = ( counts ) => Object.entries( counts || {} )
		.sort( ( a, b ) => b[ 1 ] - a[ 1 ] )
		.map( ( [ ext, n ] ) => ( ext === '-' ? __( '(no extension)', 'shelfwright-media-library-folders-categories' ) : ext === '*' ? __( 'other types', 'shelfwright-media-library-folders-categories' ) : '.' + ext ) + ' ' + num( n ) )
		.join( ', ' );

	/* ---------- state ---------- */

	const state = {
		overview: null,
		browse: { root: '', path: '', page: 1, data: null, error: '' },
		busy: false,
		status: '',
		error: '',
		dismissed: false,
		choice: { parent: 0, copy: false, existing: false },
	};
	const API = { api, state, h, num, size, errorText, refresh: () => load(), config };
	window.shelfwrightServerApi = API;

	/* ---------- picking a folder ---------- */

	async function browse( root, path, page ) {
		const b = state.browse;
		b.root = root;
		b.path = path;
		b.page = page;
		try {
			b.data = await api( '/server/browse?root=' + encodeURIComponent( root ) + '&path=' + encodeURIComponent( path ) + '&page=' + page );
			b.error = '';
		} catch ( e ) {
			b.data = null;
			b.error = errorText( e );
		}
		render();
	}

	function pickerView() {
		const roots = state.overview.roots;
		const b = state.browse;
		if ( ! roots.length ) {
			return h( 'div', { class: 'notice notice-warning inline' }, h( 'p', { text: __( 'There is no folder on this server that can be imported from. The uploads folder could not be found.', 'shelfwright-media-library-folders-categories' ) } ) );
		}
		if ( ! b.root ) {
			b.root = roots[ 0 ].id;
		}
		const root = roots.find( ( r ) => r.id === b.root ) || roots[ 0 ];
		const parts = b.path === '' ? [] : b.path.split( '/' );
		const crumbs = [ h( 'button', { type: 'button', class: 'button-link', text: root.label, onclick: () => browse( root.id, '', 1 ) } ) ];
		parts.forEach( ( part, i ) => {
			crumbs.push( ' / ', h( 'button', { type: 'button', class: 'button-link', text: part, onclick: () => browse( root.id, parts.slice( 0, i + 1 ).join( '/' ), 1 ) } ) );
		} );
		const list = h( 'ul', { class: 'shelfwright-server__dirs' } );
		const d = b.data;
		if ( d ) {
			d.dirs.forEach( ( name ) => list.append( h( 'li', null, h( 'button', { type: 'button', class: 'button-link', text: name, onclick: () => browse( root.id, b.path === '' ? name : b.path + '/' + name, 1 ) } ) ) ) );
		}
		const pages = d ? Math.ceil( d.total / d.per ) : 0;
		const use = h( 'button', { type: 'button', class: 'button button-primary', text: __( 'Use this folder', 'shelfwright-media-library-folders-categories' ), disabled: ! d || state.busy, onclick: () => start( root.id, b.path ) } );
		return h(
			'div',
			{ class: 'shelfwright-server__card' },
			h( 'h2', { text: __( '1. Choose a folder', 'shelfwright-media-library-folders-categories' ) } ),
			roots.length > 1
				? h(
					'p',
					null,
					h( 'label', { for: 'shelfwright-server-root', text: __( 'Start in', 'shelfwright-media-library-folders-categories' ) + ' ' } ),
					h(
						'select',
						{ id: 'shelfwright-server-root', onchange: ( e ) => browse( e.target.value, '', 1 ) },
						roots.map( ( r ) => h( 'option', { value: r.id, selected: r.id === root.id, text: r.label + ' (' + r.path + ')' } ) )
					)
				)
				: h( 'p', { class: 'description', text: sprintf( __( 'Folder on the server: %s', 'shelfwright-media-library-folders-categories' ), root.path ) } ),
			h( 'p', { class: 'shelfwright-server__crumbs', 'aria-label': __( 'Current folder', 'shelfwright-media-library-folders-categories' ) }, crumbs ),
			b.error ? h( 'p', { class: 'shelfwright-server__error', role: 'alert', text: b.error } ) : null,
			d && ! d.total ? h( 'p', { class: 'description', text: __( 'This folder has no sub-folders.', 'shelfwright-media-library-folders-categories' ) } ) : list,
			pages > 1
				? h(
					'p',
					null,
					h( 'button', { type: 'button', class: 'button', text: __( 'Previous page', 'shelfwright-media-library-folders-categories' ), disabled: b.page <= 1, onclick: () => browse( root.id, b.path, b.page - 1 ) } ),
					' ' + sprintf( __( 'Page %1$d of %2$d', 'shelfwright-media-library-folders-categories' ), b.page, pages ) + ' ',
					h( 'button', { type: 'button', class: 'button', text: __( 'Next page', 'shelfwright-media-library-folders-categories' ), disabled: b.page >= pages, onclick: () => browse( root.id, b.path, b.page + 1 ) } )
				)
				: null,
			h( 'p', { class: 'shelfwright-server__use' }, use, ' ', d ? h( 'span', { class: 'description', text: sprintf( _n( '%d file directly in this folder', '%d files directly in this folder', d.files, 'shelfwright-media-library-folders-categories' ), d.files ) } ) : null )
		);
	}

	async function start( root, path ) {
		state.busy = true;
		state.error = '';
		render();
		try {
			state.overview.job = await api( '/server/job', { method: 'POST', data: { root, path } } );
			state.dismissed = false;
			state.choice = { parent: 0, copy: false, existing: false };
			state.busy = false;
			await drive( 'scan' );
		} catch ( e ) {
			state.busy = false;
			state.error = errorText( e );
			render();
		}
	}

	/* ---------- running steps ---------- */

	// A number that grows whenever a step got somewhere; a step that stands still three times in a row stops
	// the loop with a message instead of going round for ever.
	const signature = ( j ) => JSON.stringify( [ j.phase, j.scan.entries, j.scan.dirs, j.entries, j.counts, j.meta_left, j.failed, j.done ] );

	async function drive( mode, extra ) {
		state.busy = true;
		state.error = '';
		state.status = __( 'Working…', 'shelfwright-media-library-folders-categories' );
		render();
		let still = 0;
		let last = '';
		try {
			let job = state.overview.job;
			let first = true;
			for ( ;; ) {
				job = await api( '/server/step', { method: 'POST', data: Object.assign( { mode: first ? mode : ( mode === 'scan' ? 'scan' : 'run' ) }, first ? extra || {} : {} ) } );
				first = false;
				state.overview.job = job;
				state.status = progressText( job );
				render();
				if ( job.done || job.incomplete || ( mode === 'scan' && job.phase !== 'scan' ) || mode === 'finish' ) {
					break;
				}
				const sig = signature( job );
				still = sig === last ? still + 1 : 0;
				last = sig;
				if ( still >= 3 ) {
					throw new Error( __( 'The import stopped moving forward. Click Continue to try again.', 'shelfwright-media-library-folders-categories' ) );
				}
			}
			if ( job.done ) {
				await load( true );
			}
		} catch ( e ) {
			state.error = errorText( e );
		}
		state.busy = false;
		render();
	}

	function progressText( j ) {
		if ( j.phase === 'scan' ) {
			return sprintf( __( 'Counting files… %s so far', 'shelfwright-media-library-folders-categories' ), num( j.scan.entries ) );
		}
		if ( j.phase === 'meta' ) {
			const total = Math.max( j.counts.registered, j.meta_left );
			return sprintf( __( 'Creating thumbnails and file details… %1$s of %2$s', 'shelfwright-media-library-folders-categories' ), num( Math.max( 0, total - j.meta_left ) ), num( total ) );
		}
		if ( j.phase === 'assign' ) {
			return __( 'Putting files into their folders again…', 'shelfwright-media-library-folders-categories' );
		}
		return sprintf( __( 'Importing… %1$s of about %2$s files looked at', 'shelfwright-media-library-folders-categories' ), num( j.entries ), num( Math.max( j.entries, j.preview.entries ) ) );
	}

	/* ---------- the job ---------- */

	function skipLines( s, withOutside ) {
		const lines = [];
		if ( s.existing ) {
			lines.push( sprintf( _n( '%d file is already in the Media Library.', '%d files are already in the Media Library.', s.existing, 'shelfwright-media-library-folders-categories' ), s.existing ) );
		}
		if ( s.generated ) {
			lines.push( sprintf( _n( '%d file is a resized copy WordPress made of another file.', '%d files are resized copies WordPress made of other files.', s.generated, 'shelfwright-media-library-folders-categories' ), s.generated ) );
		}
		const unsupported = Object.values( s.unsupported || {} ).reduce( ( a, b ) => a + b, 0 );
		if ( unsupported ) {
			lines.push( sprintf( _n( '%1$d file is of a type WordPress does not allow, or its content does not match its name (%2$s).', '%1$d files are of types WordPress does not allow, or their content does not match their names (%2$s).', unsupported, 'shelfwright-media-library-folders-categories' ), unsupported, types( s.unsupported ) ) );
		}
		const other = ( s.unreadable || 0 ) + ( s.lost || 0 );
		if ( other ) {
			lines.push( sprintf( _n( '%d file or folder was empty, could not be read or went missing.', '%d files or folders were empty, could not be read or went missing.', other, 'shelfwright-media-library-folders-categories' ), other ) );
		}
		if ( s.hidden ) {
			lines.push( sprintf( _n( '%d hidden file or folder (a name starting with a dot) was left out.', '%d hidden files or folders (names starting with a dot) were left out.', s.hidden, 'shelfwright-media-library-folders-categories' ), s.hidden ) );
		}
		if ( s.links ) {
			lines.push( sprintf( _n( '%d symbolic link was left out. Links are never followed.', '%d symbolic links were left out. Links are never followed.', s.links, 'shelfwright-media-library-folders-categories' ), s.links ) );
		}
		if ( s.odd ) {
			lines.push( sprintf( _n( '%d file or folder was left out because its name cannot be used safely: it contains #, ? or %%, a backslash or a control character, or is not valid UTF-8. Rename it and import again.', '%d files or folders were left out because their names cannot be used safely: they contain #, ? or %%, a backslash or a control character, or are not valid UTF-8. Rename them and import again.', s.odd, 'shelfwright-media-library-folders-categories' ), s.odd ) );
		}
		if ( s.deep ) {
			lines.push( sprintf( _n( '%d folder was not entered because it is nested too deeply.', '%d folders were not entered because they are nested too deeply.', s.deep, 'shelfwright-media-library-folders-categories' ), s.deep ) );
		}
		if ( withOutside && s.outside ) {
			lines.push( sprintf( _n( '%d file outside the uploads folder was not imported, because copying was not chosen.', '%d files outside the uploads folder were not imported, because copying was not chosen.', s.outside, 'shelfwright-media-library-folders-categories' ), s.outside ) );
		}
		return lines;
	}

	function readyView( j ) {
		const s = j.scan;
		const lines = skipLines( s, false );
		const folderSelect = h(
			'select',
			{ id: 'shelfwright-server-parent', onchange: ( e ) => ( state.choice.parent = Number( e.target.value ) ) },
			h( 'option', { value: '0', text: __( 'Top level (no parent folder)', 'shelfwright-media-library-folders-categories' ) } ),
			state.overview.folders.map( ( f ) => h( 'option', { value: String( f.id ), selected: f.id === state.choice.parent, text: '— '.repeat( f.depth ) + f.name } ) )
		);
		const importable = () => s.files - ( s.outside && ! state.choice.copy ? s.outside : 0 );
		const importBtn = h( 'button', { type: 'button', class: 'button button-primary', disabled: state.busy || ( importable() < 1 && ! s.existing ), text: __( 'Import', 'shelfwright-media-library-folders-categories' ), onclick: () => drive( 'run', { parent: state.choice.parent, copy: state.choice.copy, existing: state.choice.existing } ) } );
		const out = [];
		out.push( h( 'h2', { text: __( '2. Check what will be imported', 'shelfwright-media-library-folders-categories' ) } ) );
		out.push( h( 'p', null, h( 'strong', { text: sprintf( __( 'Folder: %s', 'shelfwright-media-library-folders-categories' ), j.label + ( j.path ? ' / ' + j.path : '' ) ) } ) ) );
		out.push( h( 'p', { class: 'shelfwright-server__big', text: sprintf( _n( '%1$s file (%2$s) in %3$s folder can be imported.', '%1$s files (%2$s) in %3$s folders can be imported.', s.files, 'shelfwright-media-library-folders-categories' ), num( s.files ), size( s.bytes ), num( s.folders ) ) } ) );
		out.push( h( 'p', { class: 'description', text: sprintf( __( '%1$s files and %2$s folders were looked at. Folders without files to import are not created.', 'shelfwright-media-library-folders-categories' ), num( s.entries ), num( s.dirs ) ) } ) );
		if ( lines.length ) {
			out.push( h( 'ul', { class: 'shelfwright-server__skips' }, lines.map( ( t ) => h( 'li', { text: t } ) ) ) );
		}
		out.push( h( 'p', null, h( 'label', { for: 'shelfwright-server-parent', text: __( 'Put the folder inside', 'shelfwright-media-library-folders-categories' ) + ' ' } ), folderSelect ) );
		if ( s.outside ) {
			out.push(
				h(
					'div',
					{ class: 'notice notice-warning inline' },
					h( 'p', { text: sprintf( _n( '%s of these files is outside your uploads folder. WordPress can only serve files from the uploads folder, so Shelfwright would copy it there (into server-import). The original stays where it is.', '%s of these files are outside your uploads folder. WordPress can only serve files from the uploads folder, so Shelfwright would copy them there (into server-import). The originals stay where they are.', s.outside, 'shelfwright-media-library-folders-categories' ), num( s.outside ) ) } ),
					h( 'p', null, h( 'label', null, h( 'input', { type: 'checkbox', id: 'shelfwright-server-copy', checked: state.choice.copy, onchange: ( e ) => {
						state.choice.copy = e.target.checked;
						importBtn.disabled = state.busy || ( importable() < 1 && ! s.existing );
					} } ), ' ' + __( 'Copy the files that are outside the uploads folder into the uploads folder', 'shelfwright-media-library-folders-categories' ) ) )
				)
			);
		}
		if ( s.existing ) {
			out.push(
				h( 'p', null, h( 'label', null, h( 'input', { type: 'checkbox', id: 'shelfwright-server-existing', checked: state.choice.existing, onchange: ( e ) => ( state.choice.existing = e.target.checked ) } ), ' ' + __( 'Also put the files that are already in the Media Library into these folders', 'shelfwright-media-library-folders-categories' ) ) ),
				h( 'p', { class: 'description', text: __( 'Off by default: files already in the library are left exactly as they are. Turn it on once to sort files that were added earlier, for example with Add From Server.', 'shelfwright-media-library-folders-categories' ) } )
			);
		}
		out.push(
			h(
				'p',
				{ class: 'shelfwright-server__actions' },
				importBtn,
				' ',
				h( 'button', { type: 'button', class: 'button-link', disabled: state.busy, text: __( 'Choose another folder', 'shelfwright-media-library-folders-categories' ), onclick: discard } )
			)
		);
		return out;
	}

	function failureLine( x ) {
		if ( x.type === 'file' ) {
			return sprintf( __( 'Not imported: %1$s: %2$s', 'shelfwright-media-library-folders-categories' ), x.title, x.error );
		}
		if ( x.type === 'folder' ) {
			return sprintf( __( '%1$s (ID %2$d) is in the library, but could not be put into the folder for "%3$s": %4$s', 'shelfwright-media-library-folders-categories' ), x.title, x.id, x.folder, x.error );
		}
		return sprintf( __( '%1$s (ID %2$d) is in the library, without thumbnails: %3$s', 'shelfwright-media-library-folders-categories' ), x.title, x.id, x.error );
	}

	async function allFailures() {
		const items = [];
		for ( let page = 1; ; page++ ) {
			const res = await api( '/server/failures?page=' + page );
			items.push( ...res.items );
			if ( ! res.items.length || items.length >= res.total ) {
				return items;
			}
		}
	}

	function failuresView( j ) {
		const list = h( 'ul', { class: 'shelfwright-server__failures' }, j.failures.map( ( x ) => h( 'li', { text: failureLine( x ) } ) ) );
		const total = j.failed.files + j.failed.folder + j.failed.meta;
		const tools = h( 'p', { class: 'shelfwright-server__more' } );
		if ( total > j.failures.length ) {
			tools.append(
				h( 'button', { type: 'button', class: 'button-link', text: sprintf( __( 'Show all %d', 'shelfwright-media-library-folders-categories' ), total ), onclick: async ( e ) => {
					e.target.disabled = true;
					try {
						list.replaceChildren( ...( await allFailures() ).map( ( x ) => h( 'li', { text: failureLine( x ) } ) ) );
						e.target.remove();
					} catch ( err ) {
						e.target.disabled = false;
						state.error = errorText( err );
						render();
					}
				} } ),
				' '
			);
		}
		tools.append(
			h( 'button', { type: 'button', class: 'button-link', text: __( 'Download the list (CSV)', 'shelfwright-media-library-folders-categories' ), onclick: async ( e ) => {
				e.target.disabled = true;
				try {
					// A name that starts with = + - or @ would be read as a formula by a spreadsheet: it gets a quote in front.
					const cell = ( v ) => '"' + ( /^[=+\-@\t\r]/.test( String( v ) ) ? "'" : '' ) + String( v ).replace( /"/g, '""' ) + '"';
					const rows = [ [ 'type', 'id', 'name', 'folder', 'error' ] ].concat( ( await allFailures() ).map( ( x ) => [ x.type, x.id, x.title, x.folder, x.error ] ) );
					const a = h( 'a', { href: URL.createObjectURL( new Blob( [ rows.map( ( r ) => r.map( cell ).join( ',' ) ).join( '\r\n' ) ], { type: 'text/csv' } ) ), download: 'shelfwright-server-import-problems.csv' } );
					document.body.append( a );
					a.click();
					a.remove();
				} catch ( err ) {
					state.error = errorText( err );
					render();
				}
				e.target.disabled = false;
			} } )
		);
		return [ list, tools ];
	}

	function runningView( j ) {
		const out = [];
		out.push( h( 'h2', { text: __( '3. Import', 'shelfwright-media-library-folders-categories' ) } ) );
		out.push( h( 'p', null, h( 'strong', { text: sprintf( __( 'Folder: %s', 'shelfwright-media-library-folders-categories' ), j.label + ( j.path ? ' / ' + j.path : '' ) ) } ) ) );
		const c = j.counts;
		const total = j.phase === 'meta' ? Math.max( c.registered, j.meta_left ) : Math.max( j.entries, j.preview.entries, 1 );
		const value = j.phase === 'meta' ? Math.max( 0, total - j.meta_left ) : Math.min( j.entries, total );
		out.push( h( 'progress', { class: 'shelfwright-server__bar', max: String( total ), value: String( value ), 'aria-label': __( 'Import progress', 'shelfwright-media-library-folders-categories' ) } ) );
		out.push( h( 'p', { class: 'shelfwright-server__status', role: 'status', 'aria-live': 'polite', text: state.busy ? state.status : sprintf( __( 'Paused: %s Click Continue to go on. Your progress is saved on the server, so you can also close this page and come back.', 'shelfwright-media-library-folders-categories' ), progressText( j ) ) } ) );
		out.push( h( 'p', { class: 'description', text: sprintf( __( 'Added so far: %1$s files, %2$s new folders.', 'shelfwright-media-library-folders-categories' ), num( c.registered ), num( c.created ) ) } ) );
		out.push(
			h(
				'p',
				{ class: 'shelfwright-server__actions' },
				h( 'button', { type: 'button', class: 'button button-primary', disabled: state.busy, text: __( 'Continue', 'shelfwright-media-library-folders-categories' ), onclick: () => drive( 'run' ) } ),
				' ',
				h( 'button', { type: 'button', class: 'button-link', disabled: state.busy, text: __( 'Discard this import', 'shelfwright-media-library-folders-categories' ), onclick: () => {
					// eslint-disable-next-line no-alert
					if ( window.confirm( __( 'Discard this import? Files that were already added stay in the Media Library and in their folders.', 'shelfwright-media-library-folders-categories' ) ) ) {
						discard();
					}
				} } )
			)
		);
		return out;
	}

	function incompleteView( j ) {
		const parts = [];
		if ( j.failed.files ) {
			parts.push( sprintf( _n( '%d file could not be added.', '%d files could not be added.', j.failed.files, 'shelfwright-media-library-folders-categories' ), j.failed.files ) );
		}
		if ( j.failed.folder ) {
			parts.push( sprintf( _n( '%d file could not be put into its folder.', '%d files could not be put into their folders.', j.failed.folder, 'shelfwright-media-library-folders-categories' ), j.failed.folder ) );
		}
		if ( j.failed.meta ) {
			parts.push( sprintf( _n( '%d file has no thumbnails or file details.', '%d files have no thumbnails or file details.', j.failed.meta, 'shelfwright-media-library-folders-categories' ), j.failed.meta ) );
		}
		return [
			h( 'h2', { text: __( 'The import is not finished', 'shelfwright-media-library-folders-categories' ) } ),
			h( 'p', { role: 'status', text: parts.join( ' ' ) + ' ' + __( 'Everything else is saved. Retry tries these again; your original files are untouched.', 'shelfwright-media-library-folders-categories' ) } ),
			failuresView( j ),
			h(
				'p',
				{ class: 'shelfwright-server__actions' },
				h( 'button', { type: 'button', class: 'button button-primary', disabled: state.busy, text: __( 'Retry failed', 'shelfwright-media-library-folders-categories' ), onclick: () => drive( 'retry' ) } ),
				' ',
				h( 'button', { type: 'button', class: 'button-link', disabled: state.busy, text: __( 'Finish without them', 'shelfwright-media-library-folders-categories' ), onclick: () => {
					const n = j.failed.files + j.failed.folder + j.failed.meta;
					// eslint-disable-next-line no-alert
					if ( window.confirm( sprintf( _n( 'Finish the import without this %d problem? The file stays where it is on the server, and you can import the folder again later.', 'Finish the import without these %d problems? The files stay where they are on the server, and you can import the folder again later.', n, 'shelfwright-media-library-folders-categories' ), n ) ) ) {
						drive( 'finish' );
					}
				} } )
			),
		];
	}

	function doneView( j ) {
		const c = j.counts;
		// After a retry the files of the first pass are in the library: only the first pass says "already in the library".
		const lines = skipLines( Object.assign( {}, j.scan, j.skips, j.passes > 1 ? { existing: 0 } : {} ), true );
		const out = [
			h( 'h2', { text: __( 'Import finished', 'shelfwright-media-library-folders-categories' ) } ),
			h( 'p', { class: 'shelfwright-server__big', role: 'status', text: sprintf( _n( '%1$s file added to the Media Library, %2$s new folder created.', '%1$s files added to the Media Library, %2$s new folders created.', c.registered, 'shelfwright-media-library-folders-categories' ), num( c.registered ), num( c.created ) ) } ),
		];
		if ( c.filed ) {
			out.push( h( 'p', { text: sprintf( _n( '%d file was put into its folder.', '%d files were put into their folders.', c.filed, 'shelfwright-media-library-folders-categories' ), c.filed ) } ) );
		}
		if ( c.copied ) {
			out.push( h( 'p', { text: sprintf( _n( '%d file was copied into the uploads folder (the original stays where it was).', '%d files were copied into the uploads folder (the originals stay where they were).', c.copied, 'shelfwright-media-library-folders-categories' ), c.copied ) } ) );
		}
		if ( j.left_out ) {
			out.push( h( 'p', { class: 'shelfwright-server__error', text: sprintf( _n( 'Finished without %d problem that you chose to leave.', 'Finished without %d problems that you chose to leave.', j.left_out, 'shelfwright-media-library-folders-categories' ), j.left_out ) } ) );
		}
		if ( lines.length ) {
			out.push( h( 'ul', { class: 'shelfwright-server__skips' }, lines.map( ( t ) => h( 'li', { text: t } ) ) ) );
		}
		out.push(
			h(
				'p',
				{ class: 'shelfwright-server__actions' },
				h( 'a', { class: 'button button-primary', href: config.libraryUrl, text: __( 'Open the Media Library', 'shelfwright-media-library-folders-categories' ) } ),
				' ',
				h( 'button', { type: 'button', class: 'button', text: __( 'Import another folder', 'shelfwright-media-library-folders-categories' ), onclick: () => {
					state.dismissed = true;
					render();
				} } )
			)
		);
		return out;
	}

	async function discard() {
		state.busy = true;
		render();
		try {
			await api( '/server/job', { method: 'DELETE' } );
			state.overview.job = null;
			state.error = '';
		} catch ( e ) {
			state.error = errorText( e );
		}
		state.busy = false;
		render();
	}

	function jobView( j ) {
		let body;
		if ( j.done ) {
			body = doneView( j );
		} else if ( j.incomplete ) {
			body = incompleteView( j );
		} else if ( j.phase === 'scan' ) {
			body = [
				h( 'h2', { text: __( '2. Check what will be imported', 'shelfwright-media-library-folders-categories' ) } ),
				h( 'p', null, h( 'strong', { text: sprintf( __( 'Folder: %s', 'shelfwright-media-library-folders-categories' ), j.label + ( j.path ? ' / ' + j.path : '' ) ) } ) ),
				h( 'p', { role: 'status', 'aria-live': 'polite', text: state.busy ? state.status : __( 'Counting stopped. Click Continue to go on.', 'shelfwright-media-library-folders-categories' ) } ),
				h(
					'p',
					{ class: 'shelfwright-server__actions' },
					h( 'button', { type: 'button', class: 'button button-primary', disabled: state.busy, text: __( 'Continue', 'shelfwright-media-library-folders-categories' ), onclick: () => drive( 'scan' ) } ),
					' ',
					h( 'button', { type: 'button', class: 'button-link', disabled: state.busy, text: __( 'Choose another folder', 'shelfwright-media-library-folders-categories' ), onclick: discard } )
				),
			];
		} else if ( j.phase === 'ready' ) {
			body = readyView( j );
		} else {
			body = runningView( j );
		}
		return h( 'div', { class: 'shelfwright-server__card' }, body );
	}

	/* ---------- folders imported before ---------- */

	function sourcesView() {
		const list = state.overview.sources;
		if ( ! list.length ) {
			return null;
		}
		return h(
			'div',
			{ class: 'shelfwright-server__card' },
			h( 'h2', { text: __( 'Folders imported before', 'shelfwright-media-library-folders-categories' ) } ),
			h( 'p', { class: 'description', text: __( 'Import a folder again to add the files that were put there since. Files that are already in the Media Library are skipped, so nothing is added twice.', 'shelfwright-media-library-folders-categories' ) } ),
			h(
				'ul',
				{ class: 'shelfwright-server__sources' },
				list.map( ( s ) => {
					const extras = wp.hooks.applyFilters( 'shelfwright.serverSourceExtras', [], s, API );
					return h(
						'li',
						null,
						h( 'strong', { text: s.path === '' ? s.name : s.path } ),
						' ',
						h( 'span', { class: 'description', text: sprintf( _n( 'Imported %1$s time. Last run %2$s: %3$s files added.', 'Imported %1$s times. Last run %2$s: %3$s files added.', s.runs, 'shelfwright-media-library-folders-categories' ), num( s.runs ), new Date( s.last.time * 1000 ).toLocaleString(), num( s.last.registered ) ) } ),
						' ',
						h( 'button', { type: 'button', class: 'button button-small', disabled: state.busy || ! s.available, text: s.available ? __( 'Import again', 'shelfwright-media-library-folders-categories' ) : __( 'Folder not available', 'shelfwright-media-library-folders-categories' ), onclick: () => start( s.root, s.path ) } ),
						extras
					);
				} )
			)
		);
	}

	/* ---------- the page ---------- */

	function render() {
		if ( ! state.overview ) {
			return;
		}
		const j = state.overview.job;
		const show = j && ! ( j.done && state.dismissed );
		app.replaceChildren( ...[
			h(
				'div',
				{ class: 'shelfwright-server__intro' },
				h( 'p', { text: __( 'Add files that are already on this server (put there by FTP, a backup or a migration) to the Media Library. Shelfwright registers them where they are, without copying them, and turns their folders into Shelfwright folders with the same structure.', 'shelfwright-media-library-folders-categories' ) } ),
				h( 'p', { class: 'description', text: __( 'Your files are never moved, renamed or deleted. Only files of the types WordPress allows are imported, and files that are already in the Media Library are skipped.', 'shelfwright-media-library-folders-categories' ) } )
			),
			state.error ? h( 'div', { class: 'notice notice-error inline', role: 'alert' }, h( 'p', { text: state.error } ) ) : null,
			show ? jobView( j ) : pickerView(),
			sourcesView(),
			state.overview.roots.length ? h( 'p', { class: 'description', text: __( 'Other folders can be allowed by the site owner with the SHELFWRIGHT_IMPORT_ROOTS constant in wp-config.php.', 'shelfwright-media-library-folders-categories' ) } ) : null,
		].filter( Boolean ) );
	}

	async function load( keepPicker ) {
		try {
			state.overview = await api( '/server' );
		} catch ( e ) {
			app.replaceChildren( h( 'div', { class: 'notice notice-error inline', role: 'alert' }, h( 'p', { text: errorText( e ) } ) ) );
			return;
		}
		if ( ! keepPicker && state.overview.job && state.overview.job.done ) {
			state.dismissed = false;
		}
		const b = state.browse;
		if ( ! b.data && state.overview.roots.length ) {
			await browse( b.root || state.overview.roots[ 0 ].id, b.path, b.page );
			return;
		}
		render();
	}

	load().then( () => wp.hooks.doAction( 'shelfwright.serverReady', API ) );
}() );
