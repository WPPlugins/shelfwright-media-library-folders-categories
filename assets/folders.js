/* Shelfwright: folders for the WordPress Media Library.
 * - A folder tree beside the library (grid and list view), with drag and drop, rename, subfolders and keyboard use.
 * - Uploads go into the open folder.
 * - A folder filter in the media dialogs of the editor.
 * - Folder checkboxes in the attachment details. */
( function ( $ ) {
	const data = window.shelfwrightData;
	if ( ! data || ! data.folders || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	const { __, _n, sprintf } = wp.i18n;
	const S = data.settings || {};
	const KEY = 'shelfwright_folder';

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
		kids.flat().forEach( ( c ) => c !== null && c !== undefined && c !== false && el.append( c ) );
		return el;
	}
	// Saved state belongs to one site and one user (the server sends both): two WordPress sites under one
	// origin, or two users in one browser, never see each other's open folder, branches or unsaved selections.
	const SCOPE = String( data.storageScope || '' );
	const store = {
		key( k ) {
			return 'shelfwright-' + ( SCOPE ? SCOPE + '-' : '' ) + k;
		},
		get( k, d ) {
			try {
				const v = window.localStorage.getItem( store.key( k ) );
				return v === null ? d : JSON.parse( v );
			} catch ( e ) {
				return d;
			}
		},
		// false when the browser refused (storage full or blocked).
		set( k, v ) {
			try {
				window.localStorage.setItem( store.key( k ), JSON.stringify( v ) );
				return true;
			} catch ( e ) {
				return false;
			}
		},
	};
	if ( SCOPE ) {
		// Unsaved selections from 1.0.5 and earlier say neither site nor user: drop them instead of guessing.
		try {
			window.localStorage.removeItem( 'shelfwright-unsaved-folders' );
		} catch ( e ) {}
	}
	function api( path, opts ) {
		return wp.apiFetch( Object.assign( { path: '/shelfwright/v1' + path }, opts || {} ) );
	}
	function errorText( e ) {
		return ( e && e.message ) || __( 'Something went wrong. Reload the page and try again.', 'shelfwright-media-library-folders-categories' );
	}

	/* ---------- state ---------- */

	const state = {
		folders: data.folders,
		totals: data.totals,
		// List view gets the folder from the URL; grid view and dialogs remember it.
		current: data.view === 'list' ? String( data.current ) : String( store.get( 'current-' + data.view, 'all' ) ),
		open: new Set( store.get( 'open', [] ).map( Number ) ),
		search: '',
	};
	if ( state.current !== 'all' && state.current !== 'none' && ! byId( state.current ) ) {
		state.current = 'all';
	}
	const listeners = [];
	// Folders this page knows or has known, and whether its tree has come from the server again since the page
	// opened: the folder checkboxes of a file (syncBox) may have been drawn before or after that.
	const seenFolders = new Set( state.folders.map( ( f ) => f.id ) );
	let treeIsNew = false;
	function setTree( payload ) {
		if ( payload && payload.folders ) {
			state.folders = payload.folders;
			state.totals = payload.totals || state.totals;
			payload.folders.forEach( ( f ) => seenFolders.add( f.id ) );
			treeIsNew = true;
			listeners.forEach( ( f ) => f() );
		}
		return payload;
	}
	function byId( id ) {
		return state.folders.find( ( f ) => f.id === Number( id ) );
	}
	// A folder whose parent no longer exists (a delete that did not finish) is shown at the top level, never hidden.
	function childrenOf( id ) {
		if ( 0 === id ) {
			const ids = new Set( state.folders.map( ( f ) => f.id ) );
			return state.folders.filter( ( f ) => ! f.parent || ! ids.has( f.parent ) );
		}
		return state.folders.filter( ( f ) => f.parent === id );
	}
	function pathOf( id ) {
		const out = [];
		let f = byId( id );
		// Up to the top, however deep; a broken parent chain cannot loop.
		while ( f && ! out.includes( f ) ) {
			out.unshift( f );
			f = byId( f.parent );
		}
		return out;
	}
	function folderLabel( id ) {
		if ( id === 'all' ) {
			return __( 'All files', 'shelfwright-media-library-folders-categories' );
		}
		if ( id === 'none' ) {
			return __( 'In no folder', 'shelfwright-media-library-folders-categories' );
		}
		const f = byId( id );
		return f ? f.name : '';
	}
	function isFolder( id ) {
		return id !== 'all' && id !== 'none' && !! byId( id );
	}
	function refreshTree() {
		return api( '/folders' )
			.then( setTree )
			.catch( ( e ) => toast( sprintf( __( 'The folder tree could not be updated: %s', 'shelfwright-media-library-folders-categories' ), errorText( e ) ), true ) );
	}
	// A folder that no longer exists (deleted in another tab) refreshes the tree as well as saying so.
	function treeError( e ) {
		toast( errorText( e ), true );
		if ( e && 'shelfwright_missing' === e.code ) {
			refreshTree();
		}
	}

	/* ---------- toast ---------- */

	let toastEl = null;
	let toastTimer = 0;
	function toast( text, error ) {
		if ( ! toastEl ) {
			toastEl = h( 'div', { class: 'shelfwright-toast', role: 'status', 'aria-live': 'polite' } );
			document.body.append( toastEl );
		}
		toastEl.textContent = text;
		toastEl.classList.toggle( 'is-error', !! error );
		toastEl.classList.add( 'is-on' );
		window.clearTimeout( toastTimer );
		toastTimer = window.setTimeout( () => toastEl.classList.remove( 'is-on' ), error ? 7000 : 3500 );
	}

	/* ---------- moving files ---------- */

	const view = {
		// Set by the grid or list integration: re-run the current query after files moved.
		refresh: () => {},
		// Files changed folders without the user asking for the view to change (automatic sorting, an AI apply
		// that left the dialog open): the grid shows it at once, the list view offers a reload instead of
		// reloading under the user.
		changed: () => {},
		// Selected file IDs in the current view.
		selected: () => [],
	};

	// The server takes at most 2,000 files per request and refuses more, so large selections go in batches.
	// Every batch is sent even if one fails; the totals and the files that were not handled come back together.
	const ASSIGN_BATCH = 500;
	async function assignAll( ids, folder, mode, from ) {
		const out = { res: null, done: 0, unchanged: 0, skipped: 0, skippedIds: [], failedIds: [], partialIds: [], titles: {}, error: null };
		// Details views of these files drawn later ask the server for their folders again.
		forgetFolders( ids );
		for ( let i = 0; i < ids.length; i += ASSIGN_BATCH ) {
			const part = ids.slice( i, i + ASSIGN_BATCH );
			try {
				// The subfolder setting of this view: the server uses it instead of a setting changed elsewhere since.
				const res = await api( '/assign', { method: 'POST', data: { ids: part, folder, mode, from, subfolders: !! S.subfolders } } );
				out.res = res;
				out.done += res.done || 0;
				out.unchanged += res.unchanged || 0;
				out.skipped += res.skipped || 0;
				out.skippedIds.push( ...( res.skipped_ids || [] ) );
				// Files whose folders the server could not write (not a permission matter): reported as not changed.
				if ( res.failed_ids && res.failed_ids.length ) {
					out.failedIds.push( ...res.failed_ids );
					out.error = out.error || new Error( __( 'The folders could not be saved. Try again.', 'shelfwright-media-library-folders-categories' ) );
				}
				out.partialIds.push( ...( res.partial_ids || [] ) );
				Object.assign( out.titles, res.titles || {} );
			} catch ( e ) {
				out.failedIds.push( ...part );
				out.error = out.error || e;
			}
		}
		if ( out.res ) {
			setTree( out.res );
		}
		return out;
	}

	function moveFiles( ids, target, copy ) {
		ids = Array.from( new Set( ids.map( Number ).filter( Boolean ) ) );
		if ( ! ids.length ) {
			return Promise.resolve();
		}
		const from = isFolder( state.current ) ? Number( state.current ) : 0;
		let mode = 'add';
		if ( target === 'none' ) {
			mode = 'remove';
		} else if ( from && from !== Number( target ) && S.drag === 'move' && ! copy ) {
			mode = 'move';
		}
		const folder = target === 'none' ? from : Number( target );
		return assignAll( ids, folder, mode, from )
			.then( ( res ) => {
				if ( ! res.res && res.error ) {
					throw res.error;
				}
				const n = res.done || 0;
				let msg;
				if ( mode === 'remove' ) {
					// With the subfolders' files in the view, the server takes the files out of those folders too.
					const deep = from && S.subfolders && childrenOf( from ).length;
					msg = from
						? sprintf( deep ? _n( 'Took %1$d file out of “%2$s” and its subfolders.', 'Took %1$d files out of “%2$s” and its subfolders.', n, 'shelfwright-media-library-folders-categories' ) : _n( 'Took %1$d file out of “%2$s”.', 'Took %1$d files out of “%2$s”.', n, 'shelfwright-media-library-folders-categories' ), n, folderLabel( from ) )
						: sprintf( _n( 'Took %d file out of every folder.', 'Took %d files out of every folder.', n, 'shelfwright-media-library-folders-categories' ), n );
				} else if ( mode === 'move' ) {
					msg = sprintf( _n( 'Moved %1$d file to “%2$s”.', 'Moved %1$d files to “%2$s”.', n, 'shelfwright-media-library-folders-categories' ), n, folderLabel( Number( target ) ) );
				} else {
					msg = sprintf( _n( 'Added %1$d file to “%2$s”.', 'Added %1$d files to “%2$s”.', n, 'shelfwright-media-library-folders-categories' ), n, folderLabel( Number( target ) ) );
				}
				if ( res.unchanged ) {
					msg += ' ' + sprintf( _n( '%d file was already that way.', '%d files were already that way.', res.unchanged, 'shelfwright-media-library-folders-categories' ), res.unchanged );
				}
				if ( res.skipped ) {
					msg += ' ' + sprintf( _n( '%d file was skipped (no permission).', '%d files were skipped (no permission).', res.skipped, 'shelfwright-media-library-folders-categories' ), res.skipped );
				}
				// The files that were not changed, by name (five at most, then how many more).
				const names = ( list ) => {
					const t = list.slice( 0, 5 ).map( ( id ) => '“' + ( res.titles[ id ] || '#' + id ) + '”' ).join( ', ' );
					return list.length > 5 ? t + ' ' + sprintf( __( 'and %d more', 'shelfwright-media-library-folders-categories' ), list.length - 5 ) : t;
				};
				if ( res.failedIds.length ) {
					msg += ' ' + sprintf( _n( '%1$d file was not changed (%3$s): %2$s', '%1$d files were not changed (%3$s): %2$s', res.failedIds.length, 'shelfwright-media-library-folders-categories' ), res.failedIds.length, errorText( res.error ), names( res.failedIds ) );
				}
				if ( res.partialIds.length ) {
					msg += ' ' + sprintf( _n( '%1$d file was added but is still in its old folder too (%2$s). Try again to take it out.', '%1$d files were added but are still in their old folder too (%2$s). Try again to take them out.', res.partialIds.length, 'shelfwright-media-library-folders-categories' ), res.partialIds.length, names( res.partialIds ) );
				}
				const trouble = res.failedIds.length > 0 || res.partialIds.length > 0;
				toast( msg, trouble );
				if ( state.current !== 'all' && ( mode !== 'add' || state.current === 'none' ) ) {
					// After a failure the list view offers a reload instead of reloading, so the message stays readable.
					if ( trouble || res.skipped ) {
						view.changed();
					} else {
						view.refresh();
					}
				}
				if ( res.error && 'shelfwright_missing' === res.error.code ) {
					refreshTree();
				}
			} )
			.catch( treeError );
	}

	/* ---------- the tree ---------- */

	function Tree( opts ) {
		const el = h( 'aside', { class: 'shelfwright-tree', 'aria-label': __( 'Folders', 'shelfwright-media-library-folders-categories' ) } );
		el.style.setProperty( '--shelfwright-width', store.get( 'width', 260 ) + 'px' );
		const list = h( 'ul', { class: 'shelfwright-list', role: 'tree', 'aria-label': __( 'Folders', 'shelfwright-media-library-folders-categories' ) } );
		const search = h( 'input', { type: 'search', class: 'shelfwright-search', placeholder: __( 'Find a folder', 'shelfwright-media-library-folders-categories' ), 'aria-label': __( 'Find a folder', 'shelfwright-media-library-folders-categories' ) } );
		const newBtn = data.can.edit
			? h( 'button', { type: 'button', class: 'button shelfwright-new', title: __( 'New folder (in the open folder)', 'shelfwright-media-library-folders-categories' ) }, h( 'span', { class: 'dashicons dashicons-plus-alt2', 'aria-hidden': 'true' } ), ' ' + __( 'New folder', 'shelfwright-media-library-folders-categories' ) )
			: null;
		const head = h( 'div', { class: 'shelfwright-tree__head' }, h( 'h2', { text: __( 'Folders', 'shelfwright-media-library-folders-categories' ) } ), newBtn );
		const tools = h( 'div', { class: 'shelfwright-tree__tools' } );
		const hint = h( 'p', { class: 'shelfwright-hint', text: data.can.assign ? ( S.drag === 'move' ? __( 'Drag files onto a folder to move them there. Hold Ctrl or Alt to copy.', 'shelfwright-media-library-folders-categories' ) : __( 'Drag files onto a folder to add them to it.', 'shelfwright-media-library-folders-categories' ) ) : '' } );
		const resize = h( 'div', { class: 'shelfwright-resize', 'aria-hidden': 'true', title: __( 'Drag to resize', 'shelfwright-media-library-folders-categories' ) } );
		el.append( head, tools, search, list, hint, resize );
		if ( data.serverUrl ) {
			el.insertBefore( h( 'p', { class: 'shelfwright-tree__server' }, h( 'a', { href: data.serverUrl, text: __( 'Import files from the server', 'shelfwright-media-library-folders-categories' ) } ) ), search );
		}
		// One quiet line about Pro, inside Shelfwright's own panel; closing it hides it for good in this browser.
		if ( ! data.pro && data.proUrl && ! store.get( 'pro-hidden', false ) && data.view !== 'modal' ) {
			const pro = h(
				'p',
				{ class: 'shelfwright-pro-line' },
				h( 'a', { href: data.proUrl, target: '_blank', rel: 'noopener', text: __( 'Sort images into folders with AI: Shelfwright Pro', 'shelfwright-media-library-folders-categories' ) } ),
				h( 'button', { type: 'button', class: 'shelfwright-pro-line__close', 'aria-label': __( 'Hide', 'shelfwright-media-library-folders-categories' ), onclick: () => {
					store.set( 'pro-hidden', true );
					pro.remove();
				} }, '×' )
			);
			el.insertBefore( pro, resize );
		}

		let focusId = state.current;
		let editing = null;
		let renderLater = false;
		// Folder moves and reorders go to the server one at a time, in the order they were made.
		let treeChanges = Promise.resolve();

		function count( n ) {
			return S.counts ? h( 'span', { class: 'shelfwright-count', text: String( n ) } ) : null;
		}
		function visible( f ) {
			if ( ! state.search ) {
				return true;
			}
			const q = state.search.toLowerCase();
			const hit = ( x ) => x.name.toLowerCase().includes( q ) || childrenOf( x.id ).some( hit );
			return hit( f );
		}
		function row( id, label, icon, extra ) {
			const r = h(
				'div',
				{ class: 'shelfwright-row', tabindex: '-1' },
				extra && extra.caret,
				h( 'span', { class: 'dashicons ' + icon, 'aria-hidden': 'true' } ),
				h( 'span', { class: 'shelfwright-name', text: label } ),
				extra && extra.count,
				extra && extra.menu
			);
			r.dataset.folder = String( id );
			return r;
		}
		function item( f, level ) {
			const kids = childrenOf( f.id ).filter( visible );
			const open = state.search ? true : state.open.has( f.id );
			const caret = kids.length
				? h( 'button', { type: 'button', class: 'shelfwright-caret', tabindex: '-1', 'aria-hidden': 'true', onclick: ( e ) => {
					e.stopPropagation();
					toggle( f.id );
				} } )
				: h( 'span', { class: 'shelfwright-caret is-empty', 'aria-hidden': 'true' } );
			const menu = data.can.edit
				? h( 'button', { type: 'button', class: 'shelfwright-more', tabindex: '-1', 'aria-label': sprintf( __( 'Actions for %s', 'shelfwright-media-library-folders-categories' ), f.name ), onclick: ( e ) => {
					e.stopPropagation();
					openMenu( f.id, e.currentTarget );
				} }, h( 'span', { class: 'dashicons dashicons-ellipsis', 'aria-hidden': 'true' } ) )
				: null;
			// A folder that only holds subfolders shows no "0".
			const r = row( f.id, f.name, open && kids.length ? 'dashicons-open-folder' : 'dashicons-category', { caret, count: f.count || ! childrenOf( f.id ).length ? count( f.count ) : null, menu } );
			if ( f.color ) {
				r.style.setProperty( '--shelfwright-color', f.color );
			}
			if ( data.can.edit ) {
				r.draggable = true;
			}
			const li = h( 'li', { role: 'treeitem', 'aria-level': String( level ), 'aria-selected': String( state.current === String( f.id ) ), 'aria-expanded': kids.length ? String( open ) : null }, r );
			if ( kids.length && open ) {
				li.append( h( 'ul', { role: 'group' }, kids.map( ( k ) => item( k, level + 1 ) ) ) );
			}
			return li;
		}
		function render() {
			// A refresh (finished upload, auto-sort, attachment save) must not throw away a name being typed:
			// draw again once the rename or new-folder box closes.
			if ( editing ) {
				renderLater = true;
				return;
			}
			const hadFocus = el.contains( document.activeElement ) && document.activeElement.classList.contains( 'shelfwright-row' );
			list.textContent = '';
			const fixed = [
				[ 'all', __( 'All files', 'shelfwright-media-library-folders-categories' ), 'dashicons-admin-media', state.totals.all ],
				[ 'none', __( 'In no folder', 'shelfwright-media-library-folders-categories' ), 'dashicons-portfolio', state.totals.none ],
			];
			fixed.forEach( ( [ id, label, icon, n ] ) => {
				const r = row( id, label, icon, { caret: h( 'span', { class: 'shelfwright-caret is-empty', 'aria-hidden': 'true' } ), count: count( n ) } );
				list.append( h( 'li', { role: 'treeitem', 'aria-level': '1', 'aria-selected': String( state.current === id ), class: 'is-fixed' }, r ) );
			} );
			const top = childrenOf( 0 ).filter( visible );
			if ( top.length ) {
				list.append( h( 'li', { role: 'none', class: 'shelfwright-sep' } ) );
				top.forEach( ( f ) => list.append( item( f, 1 ) ) );
			} else if ( ! state.search ) {
				list.append( h( 'li', { role: 'none', class: 'shelfwright-empty', text: data.can.edit ? __( 'No folders yet. Click “New folder” to make one.', 'shelfwright-media-library-folders-categories' ) : __( 'No folders yet.', 'shelfwright-media-library-folders-categories' ) } ) );
			} else {
				list.append( h( 'li', { role: 'none', class: 'shelfwright-empty', text: __( 'No folder matches.', 'shelfwright-media-library-folders-categories' ) } ) );
			}
			const rows = list.querySelectorAll( '.shelfwright-row' );
			let target = list.querySelector( '.shelfwright-row[data-folder="' + focusId + '"]' ) || list.querySelector( '.shelfwright-row[data-folder="' + state.current + '"]' ) || rows[ 0 ];
			rows.forEach( ( r ) => ( r.tabIndex = r === target ? 0 : -1 ) );
			list.querySelectorAll( '[aria-selected="true"] > .shelfwright-row' ).forEach( ( r ) => r.classList.add( 'is-current' ) );
			if ( hadFocus && target ) {
				target.focus();
			}
			wp.hooks.doAction( 'shelfwright.treeRendered', el, API );
		}
		function toggle( id, force ) {
			const open = force === undefined ? ! state.open.has( id ) : force;
			if ( open ) {
				state.open.add( id );
			} else {
				state.open.delete( id );
			}
			store.set( 'open', Array.from( state.open ) );
			render();
		}
		function select( id ) {
			id = String( id );
			focusId = id;
			if ( id === state.current ) {
				markCurrent();
				return;
			}
			state.current = id;
			if ( data.view !== 'list' ) {
				store.set( 'current-' + data.view, id );
			}
			// Opening a folder shows where it is. Otherwise only the marking changes, so the row under the
			// mouse stays the same element (a double-click to rename still works).
			const closed = pathOf( id ).slice( 0, -1 ).filter( ( f ) => ! state.open.has( f.id ) );
			if ( closed.length ) {
				closed.forEach( ( f ) => state.open.add( f.id ) );
				render();
			} else {
				markCurrent();
			}
			opts.onSelect( id );
		}
		function markCurrent() {
			list.querySelectorAll( '[role="treeitem"]' ).forEach( ( li ) => {
				const r = li.querySelector( ':scope > .shelfwright-row' );
				const on = !! r && r.dataset.folder === state.current;
				li.setAttribute( 'aria-selected', String( on ) );
				if ( r ) {
					r.classList.toggle( 'is-current', on );
				}
			} );
			list.querySelectorAll( '.shelfwright-row' ).forEach( ( r ) => ( r.tabIndex = r.dataset.folder === focusId ? 0 : -1 ) );
		}

		/* rename, create, delete */
		function inlineInput( r, value, done ) {
			const name = r.querySelector( '.shelfwright-name' );
			const input = h( 'input', { type: 'text', class: 'shelfwright-input', value, 'aria-label': __( 'Folder name', 'shelfwright-media-library-folders-categories' ) } );
			name.replaceWith( input );
			editing = input;
			input.focus();
			input.select();
			let finished = false;
			const finish = ( save ) => {
				if ( finished ) {
					return;
				}
				finished = true;
				editing = null;
				const v = input.value.trim();
				done( save && v && v !== value ? v : null );
				if ( renderLater ) {
					renderLater = false;
					render();
				}
			};
			input.addEventListener( 'keydown', ( e ) => {
				e.stopPropagation();
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					finish( true );
				} else if ( e.key === 'Escape' ) {
					e.preventDefault();
					finish( false );
				}
			} );
			input.addEventListener( 'blur', () => finish( true ) );
			input.addEventListener( 'click', ( e ) => e.stopPropagation() );
		}
		function rename( id ) {
			const r = list.querySelector( '.shelfwright-row[data-folder="' + id + '"]' );
			const f = byId( id );
			if ( ! r || ! f ) {
				return;
			}
			inlineInput( r, f.name, ( v ) => {
				if ( ! v ) {
					render();
					return;
				}
				api( '/folders/' + id, { method: 'POST', data: { name: v } } )
					.then( ( res ) => {
						setTree( res );
						toast( sprintf( __( 'Renamed to “%s”.', 'shelfwright-media-library-folders-categories' ), v ) );
					} )
					.catch( ( e ) => {
						render();
						treeError( e );
					} );
			} );
		}
		function create( parent ) {
			parent = Number( parent ) || 0;
			if ( parent ) {
				state.open.add( parent );
			}
			state.search = '';
			search.value = '';
			render();
			// A temporary row where the new folder will appear.
			const r = row( 'new', '', 'dashicons-category', { caret: h( 'span', { class: 'shelfwright-caret is-empty' } ) } );
			const li = h( 'li', { role: 'treeitem', class: 'is-new' }, r );
			const host = parent ? list.querySelector( '.shelfwright-row[data-folder="' + parent + '"]' ) : null;
			if ( host ) {
				let group = host.parentElement.querySelector( ':scope > ul' );
				if ( ! group ) {
					group = h( 'ul', { role: 'group' } );
					host.parentElement.append( group );
				}
				group.append( li );
			} else {
				const sep = list.querySelector( '.shelfwright-empty' );
				if ( sep ) {
					sep.remove();
				}
				if ( ! list.querySelector( '.shelfwright-sep' ) ) {
					list.append( h( 'li', { role: 'none', class: 'shelfwright-sep' } ) );
				}
				list.append( li );
			}
			inlineInput( r, '', ( v ) => {
				if ( ! v ) {
					render();
					return;
				}
				api( '/folders', { method: 'POST', data: { name: v, parent } } )
					.then( ( res ) => {
						focusId = String( res.created );
						setTree( res );
						toast( sprintf( __( 'Folder “%s” created.', 'shelfwright-media-library-folders-categories' ), v ) );
					} )
					.catch( ( e ) => {
						render();
						treeError( e );
					} );
			} );
		}
		function remove( id ) {
			const f = byId( id );
			if ( ! f || ! data.can.delete ) {
				return;
			}
			const sub = childrenOf( f.id ).length;
			const msg = sub
				? sprintf( __( 'Delete the folder “%s”? The files in it stay in the Media Library, and its subfolders move up one level.', 'shelfwright-media-library-folders-categories' ), f.name )
				: sprintf( __( 'Delete the folder “%s”? The files in it stay in the Media Library.', 'shelfwright-media-library-folders-categories' ), f.name );
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( msg ) ) {
				return;
			}
			api( '/folders/' + id, { method: 'DELETE' } )
				.then( ( res ) => {
					if ( state.current === String( id ) ) {
						select( f.parent ? String( f.parent ) : 'all' );
					}
					setTree( res );
					toast( sprintf( __( 'Folder “%s” deleted.', 'shelfwright-media-library-folders-categories' ), f.name ) );
				} )
				.catch( treeError );
		}

		/* the actions menu */
		let menuEl = null;
		function closeMenu() {
			if ( menuEl ) {
				menuEl.remove();
				menuEl = null;
				document.removeEventListener( 'mousedown', outside, true );
			}
		}
		function outside( e ) {
			if ( menuEl && ! menuEl.contains( e.target ) ) {
				closeMenu();
			}
		}
		function openMenu( id, anchor ) {
			closeMenu();
			const items = [
				[ __( 'New subfolder', 'shelfwright-media-library-folders-categories' ), () => create( id ) ],
				[ __( 'Rename', 'shelfwright-media-library-folders-categories' ), () => rename( id ) ],
				data.can.delete && [ __( 'Delete', 'shelfwright-media-library-folders-categories' ), () => remove( id ), 'is-danger' ],
			].filter( Boolean );
			menuEl = h(
				'div',
				{ class: 'shelfwright-menu', role: 'menu' },
				items.map( ( [ label, fn, cls ] ) =>
					h( 'button', { type: 'button', role: 'menuitem', class: cls || '', text: label, onclick: () => {
						closeMenu();
						fn();
					} } )
				)
			);
			wp.hooks.doAction( 'shelfwright.folderMenu', menuEl, Number( id ), API );
			document.body.append( menuEl );
			const r = anchor.getBoundingClientRect();
			menuEl.style.top = window.scrollY + r.bottom + 4 + 'px';
			menuEl.style.left = Math.max( 8, window.scrollX + r.right - menuEl.offsetWidth ) + 'px';
			menuEl.addEventListener( 'keydown', ( e ) => {
				const btns = Array.from( menuEl.querySelectorAll( 'button' ) );
				const i = btns.indexOf( document.activeElement );
				if ( e.key === 'Escape' ) {
					closeMenu();
					anchor.closest( '.shelfwright-row' ).focus();
				} else if ( e.key === 'ArrowDown' ) {
					e.preventDefault();
					btns[ ( i + 1 ) % btns.length ].focus();
				} else if ( e.key === 'ArrowUp' ) {
					e.preventDefault();
					btns[ ( i - 1 + btns.length ) % btns.length ].focus();
				}
			} );
			menuEl.querySelector( 'button' ).focus();
			document.addEventListener( 'mousedown', outside, true );
		}

		/* mouse */
		list.addEventListener( 'click', ( e ) => {
			const r = e.target.closest( '.shelfwright-row' );
			if ( r && r.dataset.folder !== 'new' && ! editing ) {
				select( r.dataset.folder );
			}
		} );
		list.addEventListener( 'dblclick', ( e ) => {
			const r = e.target.closest( '.shelfwright-row' );
			if ( r && isFolder( r.dataset.folder ) && data.can.edit ) {
				rename( Number( r.dataset.folder ) );
			}
		} );
		list.addEventListener( 'contextmenu', ( e ) => {
			const r = e.target.closest( '.shelfwright-row' );
			if ( r && isFolder( r.dataset.folder ) && data.can.edit ) {
				e.preventDefault();
				openMenu( Number( r.dataset.folder ), r.querySelector( '.shelfwright-more' ) || r );
			}
		} );

		/* keyboard (WAI-ARIA tree pattern) */
		list.addEventListener( 'keydown', ( e ) => {
			const r = e.target.closest( '.shelfwright-row' );
			if ( ! r || editing ) {
				return;
			}
			const rows = Array.from( list.querySelectorAll( '.shelfwright-row' ) );
			const i = rows.indexOf( r );
			const id = r.dataset.folder;
			const f = isFolder( id ) ? byId( id ) : null;
			const go = ( t ) => {
				if ( t ) {
					rows.forEach( ( x ) => ( x.tabIndex = -1 ) );
					t.tabIndex = 0;
					t.focus();
					focusId = t.dataset.folder;
				}
			};
			switch ( e.key ) {
				case 'ArrowDown':
					e.preventDefault();
					go( rows[ i + 1 ] );
					break;
				case 'ArrowUp':
					e.preventDefault();
					go( rows[ i - 1 ] );
					break;
				case 'Home':
					e.preventDefault();
					go( rows[ 0 ] );
					break;
				case 'End':
					e.preventDefault();
					go( rows[ rows.length - 1 ] );
					break;
				case 'ArrowRight':
					if ( f && childrenOf( f.id ).length ) {
						e.preventDefault();
						if ( ! state.open.has( f.id ) ) {
							focusId = id;
							toggle( f.id, true );
						} else {
							go( rows[ i + 1 ] );
						}
					}
					break;
				case 'ArrowLeft':
					if ( f ) {
						e.preventDefault();
						if ( state.open.has( f.id ) && childrenOf( f.id ).length ) {
							focusId = id;
							toggle( f.id, false );
						} else if ( f.parent ) {
							go( list.querySelector( '.shelfwright-row[data-folder="' + f.parent + '"]' ) );
						}
					}
					break;
				case 'Enter':
				case ' ':
					e.preventDefault();
					select( id );
					break;
				case 'F2':
					if ( f && data.can.edit ) {
						e.preventDefault();
						rename( f.id );
					}
					break;
				case 'Delete':
					if ( f ) {
						e.preventDefault();
						remove( f.id );
					}
					break;
				case 'ContextMenu':
					if ( f && data.can.edit ) {
						e.preventDefault();
						openMenu( f.id, r.querySelector( '.shelfwright-more' ) || r );
					}
					break;
				default:
					if ( e.key === 'F10' && e.shiftKey && f && data.can.edit ) {
						e.preventDefault();
						openMenu( f.id, r.querySelector( '.shelfwright-more' ) || r );
					}
			}
		} );

		/* drag and drop: files onto folders, folders onto folders */
		let dragFolder = null;
		list.addEventListener( 'dragstart', ( e ) => {
			const r = e.target.closest && e.target.closest( '.shelfwright-row' );
			if ( ! r || ! isFolder( r.dataset.folder ) ) {
				return;
			}
			dragFolder = Number( r.dataset.folder );
			document.body.classList.add( 'shelfwright-dragging' );
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData( 'text/x-shelfwright-folder', String( dragFolder ) );
			r.classList.add( 'is-dragging' );
		} );
		list.addEventListener( 'dragend', () => {
			dragFolder = null;
			list.querySelectorAll( '.is-dragging, .is-drop, .is-before, .is-after' ).forEach( ( x ) => x.classList.remove( 'is-dragging', 'is-drop', 'is-before', 'is-after' ) );
		} );
		function dropSpot( e, r ) {
			const id = r.dataset.folder;
			if ( dragFolder !== null ) {
				if ( ! isFolder( id ) ) {
					return id === 'all' ? 'root' : null;
				}
				if ( Number( id ) === dragFolder || pathOf( id ).some( ( p ) => p.id === dragFolder ) ) {
					return null;
				}
				const box = r.getBoundingClientRect();
				const y = ( e.clientY - box.top ) / box.height;
				return y < 0.28 ? 'before' : y > 0.72 ? 'after' : 'inside';
			}
			if ( ! fileDrag ) {
				return null;
			}
			if ( id === 'all' || ! data.can.assign ) {
				return null;
			}
			return id === 'none' && state.current === 'all' ? 'none-all' : 'inside';
		}
		list.addEventListener( 'dragover', ( e ) => {
			const r = e.target.closest && e.target.closest( '.shelfwright-row' );
			list.querySelectorAll( '.is-drop, .is-before, .is-after' ).forEach( ( x ) => x.classList.remove( 'is-drop', 'is-before', 'is-after' ) );
			if ( ! r ) {
				return;
			}
			const spot = dropSpot( e, r );
			if ( ! spot ) {
				return;
			}
			e.preventDefault();
			e.dataTransfer.dropEffect = dragFolder === null && ( e.ctrlKey || e.altKey || S.drag === 'add' ) ? 'copy' : 'move';
			r.classList.add( spot === 'before' ? 'is-before' : spot === 'after' ? 'is-after' : 'is-drop' );
			// Hovering a closed folder opens it after a moment.
			if ( spot === 'inside' && isFolder( r.dataset.folder ) ) {
				const fid = Number( r.dataset.folder );
				if ( ! state.open.has( fid ) && childrenOf( fid ).length ) {
					window.clearTimeout( r.__open );
					r.__open = window.setTimeout( () => toggle( fid, true ), 700 );
				}
			}
		} );
		list.addEventListener( 'drop', ( e ) => {
			const r = e.target.closest && e.target.closest( '.shelfwright-row' );
			if ( ! r ) {
				return;
			}
			const spot = dropSpot( e, r );
			if ( ! spot ) {
				return;
			}
			e.preventDefault();
			const target = r.dataset.folder;
			if ( dragFolder !== null ) {
				moveFolder( dragFolder, target, spot );
				return;
			}
			const ids = fileDrag || [];
			fileDrag = null;
			moveFiles( ids, target, e.ctrlKey || e.altKey );
		} );
		function moveFolder( id, target, spot ) {
			let parent;
			let siblings;
			if ( spot === 'root' ) {
				parent = 0;
				siblings = childrenOf( 0 ).map( ( f ) => f.id ).filter( ( x ) => x !== id ).concat( id );
			} else if ( spot === 'inside' ) {
				parent = Number( target );
				siblings = childrenOf( parent ).map( ( f ) => f.id ).filter( ( x ) => x !== id ).concat( id );
				state.open.add( parent );
			} else {
				const t = byId( target );
				parent = t.parent;
				siblings = childrenOf( parent ).map( ( f ) => f.id ).filter( ( x ) => x !== id );
				const at = siblings.indexOf( t.id ) + ( spot === 'after' ? 1 : 0 );
				siblings.splice( at, 0, id );
			}
			// The dragged folder is sent on its own: the server moves only that one, so an older copy of the
			// tree (changed in another tab) never moves other folders back.
			treeChanges = treeChanges.then( () =>
				api( '/order', { method: 'POST', data: { parent, ids: siblings, moved: id } } )
					.then( setTree )
					.catch( treeError )
			);
		}

		/* search, new, resize */
		search.addEventListener( 'input', () => {
			state.search = search.value.trim();
			render();
		} );
		if ( newBtn ) {
			newBtn.addEventListener( 'click', () => create( isFolder( state.current ) ? Number( state.current ) : 0 ) );
		}
		resize.addEventListener( 'mousedown', ( e ) => {
			e.preventDefault();
			const start = e.clientX;
			const w0 = el.getBoundingClientRect().width;
			const mv = ( ev ) => el.style.setProperty( '--shelfwright-width', Math.min( 520, Math.max( 190, w0 + ev.clientX - start ) ) + 'px' );
			const up = () => {
				document.removeEventListener( 'mousemove', mv );
				document.removeEventListener( 'mouseup', up );
				store.set( 'width', Math.round( el.getBoundingClientRect().width ) );
			};
			document.addEventListener( 'mousemove', mv );
			document.addEventListener( 'mouseup', up );
		} );

		listeners.push( render );
		render();
		return { el, tools, render, select, create, rename, remove };
	}

	/* ---------- dragging files out of the library ---------- */

	let fileDrag = null;
	function dragBadge( n ) {
		const b = h( 'div', { class: 'shelfwright-drag', text: sprintf( _n( '%d file', '%d files', n, 'shelfwright-media-library-folders-categories' ), n ) } );
		document.body.append( b );
		window.setTimeout( () => b.remove(), 0 );
		return b;
	}
	function startFileDrag( e, ids ) {
		if ( ! data.can.assign || ! ids.length ) {
			return;
		}
		fileDrag = ids;
		e.dataTransfer.effectAllowed = 'copyMove';
		e.dataTransfer.setData( 'text/x-shelfwright-files', ids.join( ',' ) );
		if ( ids.length > 1 && e.dataTransfer.setDragImage ) {
			e.dataTransfer.setDragImage( dragBadge( ids.length ), 12, 12 );
		}
		document.body.classList.add( 'shelfwright-dragging' );
	}
	document.addEventListener( 'dragend', endDrag );
	document.addEventListener( 'drop', () => window.setTimeout( endDrag, 0 ) );
	function endDrag() {
		fileDrag = null;
		if ( ! document.body.classList.contains( 'shelfwright-dragging' ) ) {
			return;
		}
		document.body.classList.remove( 'shelfwright-dragging' );
		// WordPress shows its "Drop files to upload" window on any drag; ours were not files, so close it.
		$( '.uploader-window' ).css( 'opacity', 0 ).hide();
		$( '.drag-over' ).removeClass( 'drag-over' );
	}

	/* ---------- layout ---------- */

	function mountSidebar( tree ) {
		const wrap = document.querySelector( '#wpbody-content > .wrap' );
		if ( ! wrap ) {
			return false;
		}
		const layout = h( 'div', { class: 'shelfwright-layout' } );
		wrap.parentNode.insertBefore( layout, wrap );
		layout.append( tree.el, wrap );
		return true;
	}

	/* ---------- grid view ---------- */

	function gridView() {
		// Start on the remembered folder without loading "All files" first.
		if ( state.current !== 'all' && wp.media && wp.media.query ) {
			const query = wp.media.query;
			wp.media.query = function ( props ) {
				wp.media.query = query;
				return query.call( this, Object.assign( {}, props, { [ KEY ]: state.current } ) );
			};
		}
		let frame = null;
		function library() {
			frame = frame || wp.media.frame;
			return frame && frame.state && frame.state().get( 'library' );
		}
		view.refresh = () => {
			const lib = library();
			if ( lib ) {
				lib.props.set( { [ KEY ]: state.current === 'all' ? null : state.current, shelfwrightRefresh: Date.now() } );
			}
		};
		view.changed = () => view.refresh();
		view.selected = () => {
			const sel = frame && frame.state && frame.state().get( 'selection' );
			return sel ? sel.pluck( 'id' ) : [];
		};
		const tree = Tree( {
			onSelect: ( id ) => {
				const lib = library();
				if ( lib ) {
					lib.props.set( { [ KEY ]: id === 'all' ? null : id } );
				}
				heading();
			},
		} );
		function heading() {
			let el = document.querySelector( '.shelfwright-heading' );
			if ( ! el ) {
				const h1 = document.querySelector( '#wpbody-content .wrap h1' );
				if ( ! h1 ) {
					return;
				}
				el = h( 'span', { class: 'shelfwright-heading' } );
				h1.append( el );
			}
			el.textContent = state.current === 'all' ? '' : ' · ' + ( state.current === 'none' ? folderLabel( 'none' ) : pathOf( state.current ).map( ( f ) => f.name ).join( ' / ' ) );
		}
		$( () => {
			if ( S.sidebar ) {
				mountSidebar( tree );
			}
			heading();
		} );
		// Files in the grid can be dragged onto folders; selected files go together.
		$( document ).on( 'mouseenter', '.attachments-browser li.attachment', function () {
			this.draggable = true;
		} );
		$( document ).on( 'dragstart', '.attachments-browser li.attachment', function ( ev ) {
			const e = ev.originalEvent;
			const id = Number( this.getAttribute( 'data-id' ) );
			const sel = view.selected();
			startFileDrag( e, sel.includes( id ) ? sel : [ id ] );
		} );
		return tree;
	}

	/* ---------- list view ---------- */

	function listView() {
		view.refresh = () => window.location.reload();
		// Never a reload the user did not ask for: an open rename box or AI review would be lost.
		view.changed = () => {
			if ( document.querySelector( '.shelfwright-reload' ) ) {
				return;
			}
			const reload = h( 'button', { type: 'button', class: 'button button-small', text: __( 'Reload', 'shelfwright-media-library-folders-categories' ), onclick: () => window.location.reload() } );
			const notice = h( 'div', { class: 'notice notice-info shelfwright-reload' }, h( 'p', null, __( 'Some files have changed folders. Reload the list to see them where they are now.', 'shelfwright-media-library-folders-categories' ), ' ', reload ) );
			const anchor = document.querySelector( '#wpbody-content .wp-header-end' ) || document.querySelector( '#wpbody-content .wrap h1' );
			if ( anchor ) {
				anchor.after( notice );
			} else {
				toast( __( 'Some files have changed folders. Reload the list to see them where they are now.', 'shelfwright-media-library-folders-categories' ) );
			}
		};
		view.selected = () => Array.from( document.querySelectorAll( '#the-list input[name="media[]"]:checked' ) ).map( ( c ) => Number( c.value ) );
		const tree = Tree( {
			onSelect: ( id ) => {
				const url = new URL( window.location.href );
				url.searchParams.delete( 'paged' );
				url.searchParams.set( 'mode', 'list' );
				if ( id === 'all' ) {
					url.searchParams.delete( KEY );
				} else {
					url.searchParams.set( KEY, id );
				}
				window.location.href = url.toString();
			},
		} );
		$( () => {
			if ( S.sidebar ) {
				mountSidebar( tree );
			}
			document.querySelectorAll( '#the-list tr[id^="post-"]' ).forEach( ( tr ) => {
				tr.draggable = true;
				tr.addEventListener( 'dragstart', ( e ) => {
					const id = Number( tr.id.replace( 'post-', '' ) );
					const sel = view.selected();
					startFileDrag( e, sel.includes( id ) ? sel : [ id ] );
				} );
			} );
		} );
		return tree;
	}

	/* ---------- media dialogs (editor): a folder dropdown ---------- */

	function dialogFilter() {
		const media = wp.media;
		if ( ! media || ! media.view || ! media.view.AttachmentFilters || ! media.view.AttachmentsBrowser ) {
			return;
		}
		const FolderFilter = media.view.AttachmentFilters.extend( {
			className: 'attachment-filters shelfwright-filter',
			id: 'shelfwright-folder-filter',
			createFilters() {
				const filters = {
					all: { text: __( 'All folders', 'shelfwright-media-library-folders-categories' ), props: { [ KEY ]: null }, priority: 10 },
					none: { text: __( 'In no folder', 'shelfwright-media-library-folders-categories' ), props: { [ KEY ]: 'none' }, priority: 20 },
				};
				let p = 30;
				// Every folder once, however deep; a broken parent chain cannot loop.
				const seen = new Set();
				const walk = ( parent, depth ) => {
					childrenOf( parent ).forEach( ( f ) => {
						if ( seen.has( f.id ) ) {
							return;
						}
						seen.add( f.id );
						filters[ 'f' + f.id ] = { text: '— '.repeat( depth ) + f.name, props: { [ KEY ]: String( f.id ) }, priority: p++ };
						walk( f.id, depth + 1 );
					} );
				};
				walk( 0, 0 );
				this.filters = filters;
			},
			select() {
				const value = this.model.get( KEY );
				this.$el.val( value ? ( value === 'none' ? 'none' : 'f' + value ) : 'all' );
			},
		} );
		const Browser = media.view.AttachmentsBrowser;
		media.view.AttachmentsBrowser = Browser.extend( {
			createToolbar() {
				Browser.prototype.createToolbar.apply( this, arguments );
				if ( data.view === 'grid' || ! this.toolbar || ! this.collection || ! this.collection.props ) {
					return;
				}
				// Label like the date filter's: visible above the dropdown in WordPress 7, hidden before that.
				const dateLabel = this.toolbar.get( 'dateFilterLabel' );
				const cls = dateLabel && dateLabel.el ? dateLabel.el.className : 'screen-reader-text';
				const label = h( 'label', { class: cls, for: 'shelfwright-folder-filter', text: __( 'Filter by folder', 'shelfwright-media-library-folders-categories' ) } );
				this.toolbar.set( 'shelfwrightLabel', new media.View( { el: label, priority: -74 } ) );
				this.toolbar.set( 'shelfwrightFilter', new FolderFilter( { controller: this.controller, model: this.collection.props, priority: -73 } ).render() );
			},
		} );
	}

	/* ---------- uploads go into the open folder ---------- */

	function uploads() {
		if ( ! wp.Uploader || ! S.upload || ! data.can.assign ) {
			return;
		}
		const init = wp.Uploader.prototype.init;
		wp.Uploader.prototype.init = function () {
			const r = init ? init.apply( this, arguments ) : undefined;
			if ( this.uploader && this.uploader.bind ) {
				const openFolder = () => {
					if ( data.view === 'modal' ) {
						const props = currentDialogProps();
						return props && props.get( KEY ) && props.get( KEY ) !== 'none' ? String( props.get( KEY ) ) : '';
					}
					return isFolder( state.current ) ? state.current : '';
				};
				// The folder that was open when the files were dropped, recorded per file: clicking another
				// folder while a batch uploads does not send the later files somewhere else.
				this.uploader.bind( 'FilesAdded', ( up, files ) => {
					const folder = openFolder();
					( files || [] ).forEach( ( f ) => {
						f.shelfwrightFolder = folder;
					} );
				} );
				this.uploader.bind( 'BeforeUpload', ( up, file ) => {
					const folder = file && undefined !== file.shelfwrightFolder ? file.shelfwrightFolder : openFolder();
					up.settings.multipart_params = Object.assign( {}, up.settings.multipart_params, { [ KEY ]: folder } );
				} );
				// A file the server could not put into its folder (the folder was deleted meanwhile, or the write
				// failed) is reported once per batch instead of landing in no folder unnoticed.
				let notFiled = [];
				this.uploader.bind( 'FileUploaded', ( up, file, answer ) => {
					try {
						const att = JSON.parse( ( answer && answer.response ) || '{}' ).data || {};
						if ( att.shelfwrightFolderError ) {
							notFiled.push( { name: att.filename || ( file && file.name ) || '', error: att.shelfwrightFolderError } );
						}
					} catch ( e ) {}
				} );
				this.uploader.bind( 'UploadComplete', () => {
					refreshTree();
					if ( notFiled.length ) {
						const names = notFiled.map( ( f ) => f.name ).filter( Boolean );
						toast( notFiled[ 0 ].error + ' ' + sprintf( _n( 'File: %s', 'Files: %s', names.length, 'shelfwright-media-library-folders-categories' ), names.join( ', ' ) ), true );
						notFiled = [];
					}
				} );
			}
			return r;
		};
	}
	function currentDialogProps() {
		const f = wp.media && wp.media.frame;
		const lib = f && f.state && f.state() && f.state().get && f.state().get( 'library' );
		return lib && lib.props;
	}

	/* ---------- attachment details: folder checkboxes ---------- */

	// Each file has one save job. It never holds a whole selection to send: it holds the folders the server
	// last reported for the file (server) and the user's own changes that are not saved yet (add, remove),
	// one net change per folder. One request at a time is on its way and carries only its own changes (sent);
	// changes made meanwhile wait in add/remove. When the response comes back, the folders the server
	// returned become the new baseline and the waiting changes stay on top of them, so a folder added or
	// removed elsewhere meanwhile (another tab, a drag, automatic sorting) never turns into a user edit.
	// A failed request may still have been saved (an error page after PHP finished): its changes come back,
	// a change the user made to the same folder meanwhile wins over it, and the server is asked what the file
	// has now before anything is shown or sent again. The job does not depend on the details view: closing
	// the dialog or moving to another file does not drop a change. A failure (with nothing newer waiting)
	// stays in the job and in localStorage, so the view shows "Folders not saved" with Retry whenever the
	// file is opened again.
	const folderSaves = new Map();
	const UNSAVED_KEY = 'unsaved-folders';
	// The REST route takes at most 500 changes per list; more wait for the next request instead of failing.
	const CHANGES_PER_SAVE = 500;
	// The folders the server last reported for a file in this page, and files whose folders changed in bulk
	// (drag and drop, AI sorting) since their details were drawn. WordPress keeps the details form it drew
	// first, so a view drawn again is put right from these instead of showing the old folders.
	const known = new Map();
	const stale = new Set();
	function forgetFolders( ids ) {
		ids.map( Number ).forEach( ( id ) => {
			known.delete( id );
			stale.add( id );
		} );
	}

	// Every details view of the file: closed classic-editor dialogs (Add Media, featured image) stay in the
	// page, so one file can have several, and all of them must show the same selection.
	function folderBoxes( id ) {
		return Array.from( document.querySelectorAll( '.shelfwright-field[data-id="' + id + '"]' ) );
	}
	function storedUnsaved() {
		const u = store.get( UNSAVED_KEY, {} );
		return u && 'object' === typeof u ? u : {};
	}
	const diff = ( a, b ) => a.filter( ( x ) => ! b.includes( x ) );
	const idList = ( s ) => String( s || '' ).split( ',' ).filter( Boolean ).map( Number );
	const numbers = ( a ) => ( Array.isArray( a ) ? a.map( Number ).filter( Boolean ) : [] );
	const sameIds = ( a, b ) => numbers( a ).sort().join() === numbers( b ).sort().join();
	// Changes on top of a list of folders.
	const applied = ( list, ch ) => [ ...new Set( [ ...diff( list, ch.remove ), ...ch.add ] ) ];
	const pending = ( job ) => job.add.length + job.remove.length > 0;
	// What the boxes show: the server's folders, the request on its way, then the changes still waiting.
	const shownFolders = ( job ) => applied( job.sent ? applied( job.server, job.sent ) : job.server, job );
	// One more change by the user. Undoing a change that is still waiting removes it instead of adding the
	// opposite, so ticking and unticking a box before it is sent changes nothing on the server. A change that
	// came back from a failed request may be on the server already: undoing it is sent as a change of its own.
	function record( job, folder, on ) {
		const mine = on ? job.add : job.remove;
		const other = on ? job.remove : job.add;
		const i = other.indexOf( folder );
		if ( i >= 0 ) {
			other.splice( i, 1 );
			if ( ! job.uncertain.includes( folder ) ) {
				return;
			}
		}
		if ( ! mine.includes( folder ) ) {
			mine.push( folder );
		}
	}
	// Waiting changes that the server already shows (another tab made the same change) are dropped.
	function dropDone( job ) {
		job.add = job.add.filter( ( f ) => ! job.server.includes( f ) );
		job.remove = job.remove.filter( ( f ) => job.server.includes( f ) );
	}
	// A failed job is kept in localStorage under its own key, so the page can tell whether its record is really
	// there (storage full or blocked, or another tab saved the same file since) before letting the user leave.
	function rememberUnsaved( id, job ) {
		const u = storedUnsaved();
		u[ id ] = { server: job.server, add: job.add, remove: job.remove, uncertain: job.uncertain, error: job.error, key: job.key };
		store.set( UNSAVED_KEY, u );
	}
	// Removes this job's record only: unsaved changes another tab stored for the same file stay.
	function forgetUnsaved( id, job ) {
		const u = storedUnsaved();
		if ( u[ id ] && ( ! u[ id ].key || u[ id ].key === job.key ) ) {
			delete u[ id ];
			store.set( UNSAVED_KEY, u );
		}
	}
	function isStored( id, job ) {
		const s = storedUnsaved()[ id ];
		return !! s && s.key === job.key && sameIds( s.add, job.add ) && sameIds( s.remove, job.remove );
	}
	function newJob( server ) {
		const s = numbers( server );
		return { server: s, start: s, add: [], remove: [], uncertain: [], sent: null, checking: false, edits: 0, seq: 0, error: '', key: Math.random().toString( 36 ).slice( 2 ) + Date.now().toString( 36 ) };
	}
	function jobFor( id ) {
		let job = folderSaves.get( id );
		if ( ! job ) {
			const kept = storedUnsaved()[ id ];
			if ( ! kept || 'object' !== typeof kept ) {
				return null;
			}
			if ( Array.isArray( kept.add ) || Array.isArray( kept.remove ) ) {
				job = newJob( kept.server );
				job.add = numbers( kept.add );
				job.remove = numbers( kept.remove );
				job.uncertain = numbers( kept.uncertain );
			} else if ( Array.isArray( kept.folders ) && Array.isArray( kept.base ) ) {
				// Stored by 1.0.6 as a selection and the folders it started from: keep only the difference.
				job = newJob( kept.base );
				job.add = diff( numbers( kept.folders ), job.server );
				job.remove = diff( job.server, numbers( kept.folders ) );
			} else {
				return null;
			}
			job.key = String( kept.key || job.key );
			if ( ! pending( job ) ) {
				forgetUnsaved( id, job );
				return null;
			}
			job.error = String( kept.error || '' ) || __( 'The last save did not finish.', 'shelfwright-media-library-folders-categories' );
			folderSaves.set( id, job );
			// The file may have changed since that save failed (moved, sorted, another tab or user): show the
			// unsaved changes on top of the folders it has now. A save that finished meanwhile wins.
			const seq = job.seq;
			api( '/media/' + id ).then( ( res ) => {
				if ( job.sent || job.checking || job.seq !== seq || folderSaves.get( id ) !== job ) {
					return;
				}
				job.server = numbers( res.folders );
				job.uncertain = [];
				dropDone( job );
				if ( ! pending( job ) ) {
					// The change is already there: nothing is left unsaved.
					finishFolders( id, job );
					return;
				}
				rememberUnsaved( id, job );
				paintFolders( id );
			}, () => {} );
		}
		return job;
	}
	function setBoxes( id, folders ) {
		folderBoxes( id ).forEach( ( box ) => {
			box.dataset.folders = folders.join( ',' );
			box.querySelectorAll( 'input[type="checkbox"]' ).forEach( ( c ) => {
				c.checked = folders.includes( Number( c.value ) );
			} );
		} );
	}
	// Every folder once, each under its parent, with its depth: the same list as tree_options() in PHP.
	function folderRows() {
		const ids = new Set( state.folders.map( ( f ) => f.id ) );
		const kids = new Map();
		state.folders.forEach( ( f ) => {
			const parent = ids.has( f.parent ) ? f.parent : 0;
			if ( ! kids.has( parent ) ) {
				kids.set( parent, [] );
			}
			kids.get( parent ).push( f );
		} );
		const rows = [];
		const done = new Set();
		const walk = ( parent, depth ) => ( kids.get( parent ) || [] ).forEach( ( f ) => {
			if ( ! done.has( f.id ) ) {
				done.add( f.id );
				rows.push( { id: f.id, name: f.name, depth } );
				walk( f.id, depth + 1 );
			}
		} );
		walk( 0, 0 );
		return rows;
	}
	// The checkboxes are drawn on the server, and WordPress keeps that HTML with the file until the page is loaded
	// again: a folder made, renamed, moved or deleted since then would be missing or still there. Draws the list
	// again from the tree when it differs.
	function syncBox( box ) {
		const labels = Array.from( box.querySelectorAll( 'label' ) );
		const have = labels.map( ( l ) => ( {
			id: Number( ( l.querySelector( 'input' ) || {} ).value ),
			name: l.textContent.trim(),
			depth: Math.round( ( parseFloat( l.style.marginLeft ) || 0 ) / 12 ),
		} ) );
		const want = folderRows();
		if ( want.length === have.length && want.every( ( f, i ) => f.id === have[ i ].id && f.name.trim() === have[ i ].name && f.depth === have[ i ].depth ) ) {
			return;
		}
		// The list can also be newer than this page's tree (folders changed in another tab or by another user):
		// then the tree is fetched first, and setTree() comes back here.
		const unknown = have.filter( ( f ) => ! seenFolders.has( f.id ) );
		if ( ! treeIsNew || unknown.length ) {
			api( '/folders' ).then( ( res ) => {
				unknown.forEach( ( f ) => seenFolders.add( f.id ) );
				setTree( res );
			}, () => {} );
			return;
		}
		const focused = box.contains( document.activeElement ) ? Number( document.activeElement.value ) : 0;
		const top = box.scrollTop;
		const mine = idList( box.dataset.folders );
		labels.forEach( ( l ) => l.remove() );
		box.querySelectorAll( 'p.description' ).forEach( ( p ) => p.remove() );
		const rows = want.map( ( f ) => {
			// No name: this script saves the boxes itself (see watchFolderFields).
			const input = h( 'input', { type: 'checkbox', value: f.id } );
			input.checked = mine.includes( f.id );
			const label = h( 'label', {}, input, ' ' + f.name );
			label.style.marginLeft = 12 * f.depth + 'px';
			return label;
		} );
		box.prepend( ...( rows.length ? rows : [ h( 'p', { class: 'description', text: __( 'No folders yet. Create one in the folder tree.', 'shelfwright-media-library-folders-categories' ) } ) ] ) );
		box.scrollTop = top;
		if ( focused ) {
			const again = box.querySelector( 'input[type="checkbox"][value="' + focused + '"]' );
			if ( again ) {
				again.focus( { preventScroll: true } );
			}
		}
		paintFolders( Number( box.dataset.id ) );
	}
	listeners.push( () => document.querySelectorAll( '.shelfwright-field' ).forEach( syncBox ) );
	// Puts a details view in line with its job: the selection the user made, the saving state and any error.
	// Without a job, a view drawn from an old copy of the form gets the folders the server reported last.
	function paintFolders( id ) {
		const job = jobFor( id );
		if ( ! job ) {
			if ( known.has( id ) ) {
				setBoxes( id, known.get( id ) );
			} else if ( stale.has( id ) ) {
				stale.delete( id );
				api( '/media/' + id ).then( ( res ) => {
					known.set( id, numbers( res.folders ) );
					if ( ! folderSaves.has( id ) ) {
						setBoxes( id, known.get( id ) );
					}
				}, () => stale.add( id ) );
			}
			return;
		}
		const shown = shownFolders( job );
		folderBoxes( id ).forEach( ( box ) => {
			box.querySelectorAll( 'input[type="checkbox"]' ).forEach( ( c ) => {
				c.checked = shown.includes( Number( c.value ) );
			} );
			box.classList.toggle( 'is-saving', !! job.sent || job.checking );
			const old = box.querySelector( '.shelfwright-field__unsaved' );
			if ( old ) {
				old.remove();
			}
			if ( job.error && ! job.sent && ! job.checking ) {
				const retry = h( 'button', { type: 'button', class: 'button-link', text: __( 'Retry', 'shelfwright-media-library-folders-categories' ) } );
				retry.addEventListener( 'click', () => {
					job.error = '';
					drainFolders( id );
				} );
				box.append( h( 'p', { class: 'shelfwright-field__unsaved', role: 'alert' }, sprintf( __( 'Folders not saved: %s', 'shelfwright-media-library-folders-categories' ), job.error ), ' ', retry ) );
			}
		} );
	}
	// The folder the open view lists (grid view or a media dialog), or null when it lists every file.
	function openFilter() {
		if ( data.view === 'modal' ) {
			const props = currentDialogProps();
			const v = props && props.get( KEY );
			return v ? String( v ) : null;
		}
		return data.view === 'grid' && state.current !== 'all' ? state.current : null;
	}
	function inFilter( folders, filter ) {
		if ( filter === 'none' ) {
			return ! folders.length;
		}
		const scope = [ Number( filter ) ];
		if ( S.subfolders ) {
			// The folder view also lists its subfolders' files.
			for ( let i = 0; i < scope.length; i++ ) {
				childrenOf( scope[ i ] ).forEach( ( f ) => ! scope.includes( f.id ) && scope.push( f.id ) );
			}
		}
		return folders.some( ( f ) => scope.includes( f ) );
	}
	// Nothing is waiting any more: every view shows what the server has. A file that left (or joined) the
	// folder the view lists is taken out of (or put into) the list by running the view's query again.
	function finishFolders( id, job ) {
		folderSaves.delete( id );
		forgetUnsaved( id, job );
		known.set( id, job.server );
		stale.delete( id );
		setBoxes( id, job.server );
		folderBoxes( id ).forEach( ( box ) => {
			box.classList.remove( 'is-saving' );
			const old = box.querySelector( '.shelfwright-field__unsaved' );
			if ( old ) {
				old.remove();
			}
		} );
		const filter = openFilter();
		if ( filter && inFilter( job.start, filter ) !== inFilter( job.server, filter ) ) {
			if ( data.view === 'modal' ) {
				const props = currentDialogProps();
				if ( props ) {
					props.set( { shelfwrightRefresh: Date.now() } );
				}
			} else {
				view.refresh();
			}
		}
	}
	// base: the folders the view showed when the file had no job yet (the server's last answer).
	function queueFolders( id, folder, on, base ) {
		let job = jobFor( id );
		if ( ! job ) {
			job = newJob( known.has( id ) ? known.get( id ) : base );
			folderSaves.set( id, job );
		}
		record( job, folder, on );
		job.edits++;
		if ( job.error ) {
			job.error = '';
			forgetUnsaved( id, job );
		}
		if ( ! job.sent && ! job.checking && ! pending( job ) ) {
			// Ticked and unticked again before anything was sent.
			finishFolders( id, job );
			return;
		}
		paintFolders( id );
		drainFolders( id );
	}
	function drainFolders( id ) {
		const job = folderSaves.get( id );
		if ( ! job || job.sent || job.checking || job.error || ! pending( job ) ) {
			return;
		}
		const sent = { remove: job.remove.slice( 0, CHANGES_PER_SAVE ), add: job.add.slice( 0, CHANGES_PER_SAVE ) };
		job.sent = sent;
		job.remove = job.remove.slice( sent.remove.length );
		job.add = job.add.slice( sent.add.length );
		paintFolders( id );
		// Only this request's changes go to the server, which applies them to the file's folders as they are now.
		api( '/media/' + id, { method: 'POST', data: { add: sent.add, remove: sent.remove } } ).then(
			( res ) => {
				setTree( res );
				job.sent = null;
				job.seq++;
				// The server's answer is the new baseline (it includes changes made elsewhere); the changes made
				// while this request was on its way stay on top of it.
				job.server = Array.isArray( res.media ) ? numbers( res.media ) : applied( job.server, sent );
				job.uncertain = [];
				dropDone( job );
				if ( pending( job ) ) {
					paintFolders( id );
					drainFolders( id );
					return;
				}
				finishFolders( id, job );
			},
			( e ) => {
				// This request may have been saved although its answer failed. Its changes come back, but a change
				// the user made to the same folder meanwhile wins over it (never cancels against it), and the folders
				// it touched stay uncertain until the server has said what the file has now.
				const touched = new Set( [ ...job.add, ...job.remove ] );
				const edits = job.edits;
				job.sent = null;
				job.add = [ ...sent.add.filter( ( f ) => ! touched.has( f ) ), ...job.add ];
				job.remove = [ ...sent.remove.filter( ( f ) => ! touched.has( f ) ), ...job.remove ];
				job.uncertain = [ ...new Set( [ ...job.uncertain, ...sent.add, ...sent.remove ] ) ];
				recheckFolders( id, job, touched.size ? '' : errorText( e ), edits );
			}
		);
	}
	// After a failed request: ask the server which folders the file has, then send what is still missing, or
	// report the failure (failure is empty when the user changed something while the request was on its way:
	// then everything is sent once more instead). If the server cannot be asked either, the changes stay
	// marked uncertain, and undoing one of them is sent as a change of its own.
	function recheckFolders( id, job, failure, edits ) {
		job.checking = true;
		const seq = ++job.seq;
		paintFolders( id );
		api( '/media/' + id )
			.then( ( res ) => {
				if ( job.seq === seq ) {
					job.server = numbers( res.folders );
					job.uncertain = [];
					dropDone( job );
				}
			}, () => {} )
			.then( () => {
				job.checking = false;
				if ( folderSaves.get( id ) !== job || job.seq !== seq ) {
					return;
				}
				if ( ! pending( job ) ) {
					finishFolders( id, job );
					return;
				}
				if ( ! failure || job.edits !== edits ) {
					drainFolders( id );
					return;
				}
				job.error = failure;
				rememberUnsaved( id, job );
				paintFolders( id );
				toast( sprintf( __( 'Folders not saved: %s', 'shelfwright-media-library-folders-categories' ), job.error ), true );
			} );
	}

	$( document ).on( 'change', '.shelfwright-field input[type="checkbox"]', function () {
		const box = this.closest( '.shelfwright-field' );
		queueFolders( Number( box.dataset.id ), Number( this.value ), this.checked, idList( box.dataset.folders ) );
	} );
	// A details view drawn again (another file, the dialog reopened, a reload) shows its job, if it has one.
	function watchFolderFields() {
		if ( window.MutationObserver ) {
			new window.MutationObserver( ( records ) => {
				records.forEach( ( r ) => r.addedNodes.forEach( ( n ) => {
					if ( 1 !== n.nodeType ) {
						return;
					}
					const boxes = n.matches( '.shelfwright-field' ) ? [ n ] : Array.from( n.querySelectorAll( '.shelfwright-field' ) );
					boxes.forEach( ( b ) => {
						// This script saves the boxes itself; without names, WordPress's own form save leaves them alone.
						b.querySelectorAll( 'input[name]' ).forEach( ( i ) => i.removeAttribute( 'name' ) );
						syncBox( b );
						paintFolders( Number( b.dataset.id ) );
					} );
				} ) );
			} ).observe( document.body, { childList: true, subtree: true } );
		}
		document.querySelectorAll( '.shelfwright-field' ).forEach( ( b ) => {
			b.querySelectorAll( 'input[name]' ).forEach( ( i ) => i.removeAttribute( 'name' ) );
			syncBox( b );
			paintFolders( Number( b.dataset.id ) );
		} );
	}
	if ( document.body ) {
		watchFolderFields();
	} else {
		document.addEventListener( 'DOMContentLoaded', watchFolderFields );
	}
	// Leaving the page while a change is on its way, or while a failed change is not safely stored in this
	// browser (storage full or blocked, or another tab replaced the record), would lose it: ask first.
	window.addEventListener( 'beforeunload', ( e ) => {
		const unsafe = Array.from( folderSaves.entries() ).some( ( [ id, j ] ) => j.sent || j.checking || ( pending( j ) && ( ! j.error || ! isStored( id, j ) ) ) );
		if ( unsafe ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	/* ---------- importing folders from other plugins ---------- */

	function importCards( tree ) {
		if ( ! tree || ! tree.tools ) {
			return;
		}
		( data.imports || [] )
			.filter( ( src ) => src.unfinished || ! store.get( 'import-hidden-' + src.id, false ) )
			.forEach( ( src ) => {
				const status = h( 'p', { class: 'shelfwright-import__status', role: 'status' } );
				const report = h( 'div', { class: 'shelfwright-import__report' } );
				const go = h( 'button', { type: 'button', class: 'button button-primary button-small', text: __( 'Import', 'shelfwright-media-library-folders-categories' ) } );
				const later = h( 'button', { type: 'button', class: 'button-link', text: __( 'Not now', 'shelfwright-media-library-folders-categories' ) } );
				const retry = h( 'button', { type: 'button', class: 'button button-primary button-small', text: __( 'Retry failed', 'shelfwright-media-library-folders-categories' ) } );
				const finish = h( 'button', { type: 'button', class: 'button-link', text: __( 'Finish without them', 'shelfwright-media-library-folders-categories' ) } );
				retry.hidden = true;
				finish.hidden = true;
				const card = h(
					'div',
					{ class: 'shelfwright-import' },
					h( 'p', null, h( 'strong', { text: sprintf( __( 'Folders from %s', 'shelfwright-media-library-folders-categories' ), src.label ) } ) ),
					h( 'p', { text: sprintf( _n( '%d folder', '%d folders', src.folders, 'shelfwright-media-library-folders-categories' ), src.folders ) + ', ' + sprintf( _n( '%d file in them', '%d files in them', src.files, 'shelfwright-media-library-folders-categories' ), src.files ) + '. ' + __( 'Your files and the other plugin stay as they are.', 'shelfwright-media-library-folders-categories' ) } ),
					h( 'p', { class: 'shelfwright-import__actions' }, go, ' ', later, retry, ' ', finish ),
					status,
					report
				);
				if ( src.unfinished ) {
					// After a reload: the server kept the position and every failure; Import continues and shows them.
					status.textContent = src.failed
						? __( 'This import is not finished: some folders or files could not be saved. Click Import to see them.', 'shelfwright-media-library-folders-categories' )
						: __( 'This import is not finished. Click Import to continue it.', 'shelfwright-media-library-folders-categories' );
					later.hidden = true;
				}
				const buttons = ( on ) => [ go, retry, finish ].forEach( ( b ) => ( b.disabled = ! on ) );
				const line = ( x ) => ( 'folder' === x.type
					? sprintf( __( 'Folder "%1$s": %2$s', 'shelfwright-media-library-folders-categories' ), x.title, x.error )
					: sprintf( __( '%1$s (ID %2$d) → %3$s: %4$s', 'shelfwright-media-library-folders-categories' ), x.title || '#' + x.id, x.id, x.folders.join( ', ' ), x.error ) );

				// Every failure, a page at a time from the server.
				const allFailures = async () => {
					const items = [];
					for ( let page = 1; ; page++ ) {
						const res = await api( '/import/failures?source=' + encodeURIComponent( src.id ) + '&page=' + page );
						items.push( ...res.items );
						if ( ! res.items.length || items.length >= res.total ) {
							return items;
						}
					}
				};

				// The import is never shown as done while something failed: the server keeps every folder and
				// file it could not write, and the card lists them with Retry and Finish without them.
				let lastRes = null;
				const showFailures = ( res ) => {
					lastRes = res;
					go.hidden = true;
					later.hidden = true;
					retry.hidden = false;
					finish.hidden = false;
					const parts = [];
					if ( res.failed_files ) {
						parts.push( sprintf( _n( '%d file could not be put into its folders.', '%d files could not be put into their folders.', res.failed_files, 'shelfwright-media-library-folders-categories' ), res.failed_files ) );
					}
					if ( res.failed ) {
						parts.push( sprintf( _n( '%d folder could not be created.', '%d folders could not be created.', res.failed, 'shelfwright-media-library-folders-categories' ), res.failed ) );
					}
					status.textContent = __( 'Import not finished.', 'shelfwright-media-library-folders-categories' ) + ' ' + parts.join( ' ' ) + ' ' + __( 'The rest of the import is saved. Retry failed writes them again; your files and the other plugin are unchanged.', 'shelfwright-media-library-folders-categories' );
					const shown = res.failures || [];
					const list = h( 'ul', { class: 'shelfwright-import__failures' }, shown.map( ( x ) => h( 'li', { text: line( x ) } ) ) );
					const more = res.failed + res.failed_files - shown.length;
					const tools = h( 'p', { class: 'shelfwright-import__more' } );
					if ( more > 0 ) {
						tools.append(
							h( 'button', { type: 'button', class: 'button-link', text: sprintf( _n( 'Show %d more', 'Show all %d more', more, 'shelfwright-media-library-folders-categories' ), more ), onclick: async ( e ) => {
								e.target.disabled = true;
								try {
									list.replaceChildren( ...( await allFailures() ).map( ( x ) => h( 'li', { text: line( x ) } ) ) );
									e.target.remove();
								} catch ( err ) {
									e.target.disabled = false;
									toast( errorText( err ), true );
								}
							} } ),
							' '
						);
					}
					tools.append(
						h( 'button', { type: 'button', class: 'button-link', text: __( 'Download the list (CSV)', 'shelfwright-media-library-folders-categories' ), onclick: async ( e ) => {
							e.target.disabled = true;
							try {
								const cell = ( v ) => '"' + String( v ).replace( /"/g, '""' ) + '"';
								const rows = [ [ 'type', 'id', 'name', 'folders', 'error' ] ].concat( ( await allFailures() ).map( ( x ) => [ x.type, x.id, x.title, x.folders.join( ' | ' ), x.error ] ) );
								const a = h( 'a', { href: URL.createObjectURL( new Blob( [ rows.map( ( r ) => r.map( cell ).join( ',' ) ).join( '\r\n' ) ], { type: 'text/csv' } ) ), download: 'shelfwright-import-not-saved.csv' } );
								document.body.append( a );
								a.click();
								a.remove();
							} catch ( err ) {
								toast( errorText( err ), true );
							}
							e.target.disabled = false;
						} } )
					);
					report.replaceChildren( list, tools );
				};

				const finished = ( res ) => {
					setTree( res );
					card.remove();
					data.imports = data.imports.filter( ( x ) => x.id !== src.id );
					if ( res.already ) {
						toast( sprintf( __( 'The import from %s was already finished (in another tab or by another administrator).', 'shelfwright-media-library-folders-categories' ), src.label ) );
						view.refresh();
						return;
					}
					const notes = [];
					if ( res.left_out || res.left_folders ) {
						notes.push( sprintf( __( 'Finished without %1$d files and %2$d folders that could not be saved, as you chose.', 'shelfwright-media-library-folders-categories' ), res.left_out, res.left_folders ) );
					}
					if ( res.unmapped || res.skipped ) {
						notes.push( sprintf( __( '%1$d links pointed to folders that %3$s itself no longer has and %2$d to files that were deleted; there was nothing to import for them.', 'shelfwright-media-library-folders-categories' ), res.unmapped, res.skipped, src.label ) );
					}
					const done = sprintf( _n( 'Imported from %2$s: %1$d new folder.', 'Imported from %2$s: %1$d new folders.', res.created, 'shelfwright-media-library-folders-categories' ), res.created, src.label );
					toast( [ done ].concat( notes ).join( ' ' ), notes.length > 0 );
					// With notes the list view offers a reload instead of reloading under the message.
					if ( notes.length ) {
						view.changed();
					} else {
						view.refresh();
					}
				};

				// The server keeps the position: every click continues where the import stopped.
				let foldersDone = -1;
				const run = async ( mode ) => {
					buttons( false );
					try {
						// Step after step until the server says it is done or incomplete. A step that does not move
						// forward stops with a message instead of looping or quietly giving up.
						let next = -1;
						for ( ;; ) {
							const res = await api( '/import', { method: 'POST', data: { source: src.id, mode } } );
							if ( res.folders_total ) {
								// The folders are created in batches first; each batch moves this count forward.
								status.textContent = sprintf( __( 'Creating folders… %1$d of %2$d', 'shelfwright-media-library-folders-categories' ), res.folders_done, res.folders_total );
								if ( res.folders_done !== foldersDone ) {
									foldersDone = res.folders_done;
									continue;
								}
								throw new Error( sprintf( __( 'The import stopped at folder %1$d of %2$d. Click Import to continue.', 'shelfwright-media-library-folders-categories' ), res.folders_done, res.folders_total ) );
							}
							if ( res.done ) {
								finished( res );
								return;
							}
							if ( mode === 'retry' ) {
								// One pass tries every kept file once, a batch per request.
								if ( res.pass_done ) {
									showFailures( res );
									return;
								}
								status.textContent = sprintf( __( 'Retrying… %d left', 'shelfwright-media-library-folders-categories' ), res.failed_files );
								continue;
							}
							if ( res.incomplete ) {
								showFailures( res );
								return;
							}
							status.textContent = sprintf( __( 'Importing… %1$d of %2$d links', 'shelfwright-media-library-folders-categories' ), Math.min( res.next, res.total ), res.total );
							if ( ! ( res.next > next ) ) {
								throw new Error( sprintf( __( 'The import stopped at link %1$d of %2$d. Click Import to continue.', 'shelfwright-media-library-folders-categories' ), res.next, res.total ) );
							}
							next = res.next;
						}
					} catch ( e ) {
						status.textContent = errorText( e );
					} finally {
						buttons( true );
					}
				};
				go.addEventListener( 'click', () => {
					later.hidden = true;
					run( 'run' );
				} );
				retry.addEventListener( 'click', () => run( 'retry' ) );
				finish.addEventListener( 'click', () => {
					const r = lastRes || { failed_files: 0, failed: 0 };
					// eslint-disable-next-line no-alert
					if ( window.confirm( sprintf( __( 'Finish the import without the %1$d files and %2$d folders that could not be saved? They stay in %3$s as they are, and you can put them into folders yourself.', 'shelfwright-media-library-folders-categories' ), r.failed_files, r.failed, src.label ) ) ) {
						run( 'finish' );
					}
				} );
				later.addEventListener( 'click', () => {
					store.set( 'import-hidden-' + src.id, true );
					card.remove();
				} );
				tree.tools.append( card );
			} );
	}

	/* ---------- start ---------- */

	const API = { state, api, setTree, refreshTree, moveFiles, assignAll, forgetFolders, toast, h, folderLabel, isFolder, view, byId, childrenOf };
	window.shelfwright = API;

	uploads();
	if ( data.settings.modal || data.view === 'list' ) {
		dialogFilter();
	}
	if ( data.view === 'grid' ) {
		API.tree = gridView();
	} else if ( data.view === 'list' ) {
		API.tree = listView();
	}
	importCards( API.tree );
	wp.hooks.doAction( 'shelfwright.ready', API );
} )( jQuery );
