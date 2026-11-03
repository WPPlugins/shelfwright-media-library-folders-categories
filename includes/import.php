<?php
/**
 * Importers: folders from FileBird, Real Media Library, Media Library Folders, and the folder taxonomies of
 * Folders (Premio), HappyFiles, WP Media Folder, Wicked Folders, Media Library Assistant and extra Enhanced
 * Media Library taxonomies. The other plugin can be active or not; its data is only read, never changed.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

const IMPORT_BATCH = 500;

/**
 * Every source Shelfwright can import from.
 *
 * @return array<string, string> id => name.
 */
function import_sources() {
	$list = array(
		'filebird'                    => 'FileBird',
		'rml'                         => 'Real Media Library',
		'mlf'                         => 'Media Library Folders',
		'tax:media_folder'            => 'Folders (Premio)',
		'tax:happyfiles_category'     => 'HappyFiles',
		'tax:wpmf-category'           => 'WP Media Folder',
		'tax:wf_attachment_folders'   => 'Wicked Folders',
		'tax:attachment_category'     => 'Media Library Assistant',
	);
	foreach ( eml_taxonomies() as $slug => $p ) {
		$slug = sanitize_key( (string) $slug );
		if ( '' !== $slug && TAX !== $slug && is_array( $p ) && ! empty( $p['eml_media'] ) && ! isset( $list[ 'tax:' . $slug ] ) ) {
			/* translators: %s: taxonomy name from Enhanced Media Library */
			$list[ 'tax:' . $slug ] = sprintf( __( 'Enhanced Media Library: %s', 'shelfwright-media-library-folders-categories' ), sanitize_text_field( (string) ( $p['labels']['name'] ?? $slug ) ) );
		}
	}
	return $list;
}

/**
 * Whether a database table exists.
 *
 * @param string $table Full table name.
 * @return bool
 */
function table_exists( $table ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks for another plugin's table.
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * The tables and columns of a source with its own tables.
 *
 * @param string $source Source id.
 * @return array{folders:string,links:string}|null Full table names, or null when the source has none.
 */
function source_tables( $source ) {
	global $wpdb;
	$tables = array(
		'filebird' => array( 'folders' => $wpdb->prefix . 'fbv', 'links' => $wpdb->prefix . 'fbv_attachment_folder' ),
		'rml'      => array( 'folders' => $wpdb->prefix . 'realmedialibrary', 'links' => $wpdb->prefix . 'realmedialibrary_posts' ),
		'mlf'      => array( 'folders' => '', 'links' => $wpdb->prefix . 'mgmlp_folders' ),
	);
	if ( ! isset( $tables[ $source ] ) ) {
		return null;
	}
	$t = $tables[ $source ];
	return table_exists( $t['links'] ) && ( '' === $t['folders'] || table_exists( $t['folders'] ) ) ? $t : null;
}

/**
 * A source's folders: id, name, parent (0 = top), order. Folder lists are small; links are read in batches.
 *
 * @param string $source Source id.
 * @return array<int, array{id:int,name:string,parent:int,order:int}>|\WP_Error
 */
function source_folders( $source ) {
	global $wpdb;
	$folders = array();
	$rows    = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the other plugin's own data, which may be inactive.
	if ( 'filebird' === $source || 'rml' === $source ) {
		$t = source_tables( $source );
		if ( $t ) {
			$where = 'filebird' === $source ? ' WHERE type = 0' : '';
			$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, parent, ord FROM %i' . $where, $t['folders'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is a fixed string.
		}
		foreach ( $rows as $r ) {
			$folders[] = array(
				'id'     => (int) $r['id'],
				'name'   => (string) $r['name'],
				'parent' => max( 0, (int) $r['parent'] ),
				'order'  => (int) $r['ord'],
			);
		}
	} elseif ( 'mlf' === $source ) {
		$t = source_tables( $source );
		if ( $t ) {
			$root = (int) get_option( 'mgmlp_upload_folder_id', 0 );
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_title, f.folder_id FROM %i p LEFT JOIN %i f ON f.post_id = p.ID WHERE p.post_type = %s', $wpdb->posts, $t['links'], 'mgmlp_media_folder' ), ARRAY_A );
			foreach ( $rows as $r ) {
				if ( (int) $r['ID'] !== $root ) {
					$folders[ (int) $r['ID'] ] = array(
						'id'     => (int) $r['ID'],
						'name'   => (string) $r['post_title'],
						'parent' => (int) $r['folder_id'] === $root ? 0 : (int) $r['folder_id'],
						'order'  => 0,
					);
				}
			}
			$folders = array_values( $folders );
		}
	} elseif ( 0 === strpos( $source, 'tax:' ) ) {
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id, t.name, tt.parent FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s', $wpdb->terms, $wpdb->term_taxonomy, substr( $source, 4 ) ), ARRAY_A );
		foreach ( $rows as $r ) {
			$folders[] = array(
				'id'     => (int) $r['term_id'],
				'name'   => html_entity_decode( (string) $r['name'], ENT_QUOTES, 'UTF-8' ),
				'parent' => (int) $r['parent'],
				'order'  => 0,
			);
		}
	}
	// phpcs:enable
	if ( '' !== $wpdb->last_error ) {
		// A failed read is never "no folders": the import would go on without them.
		return new \WP_Error( 'shelfwright_import_read', __( 'The other plugin\'s folders could not be read from the database. Nothing was changed; click Import to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	return $folders;
}

/**
 * One batch of a source's links (attachment => folder), in a fixed order. The batch starts after the last link
 * of the previous one (keyset paging), not at a row number: a link the other plugin adds or removes before
 * the position while the import runs cannot shift the rows and make one be skipped or read twice.
 *
 * @param string     $source Source id.
 * @param int[]|null $after  The last [file, folder] pair read, or null to start at the beginning.
 * @param int        $limit  Rows to read.
 * @return array{rows:int,links:array<int, array{0:int,1:int}>,last:int[]|null}|\WP_Error Rows read, the links
 *         among them and the last pair read; an error when the source cannot be read (never an empty batch,
 *         which would end the import).
 */
function source_links( $source, $after, $limit ) {
	global $wpdb;
	list( $a, $f ) = is_array( $after ) ? array( (int) $after[0], (int) $after[1] ) : array( -1, -1 );
	$links = array();
	$rows  = array();
	if ( in_array( $source, array( 'filebird', 'rml', 'mlf' ), true ) && ! source_tables( $source ) ) {
		return new \WP_Error( 'shelfwright_import_read', __( 'The other plugin\'s folder tables could not be read. Nothing was changed; click Import to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the other plugin's own data in batches.
	if ( 'filebird' === $source ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT attachment_id, folder_id, attachment_id, folder_id FROM %i WHERE attachment_id > %d OR ( attachment_id = %d AND folder_id > %d ) ORDER BY attachment_id, folder_id LIMIT %d', source_tables( $source )['links'], $a, $a, $f, $limit ), ARRAY_N );
	} elseif ( 'rml' === $source ) {
		// A shortcut is an extra attachment pointing at the original (isShortcut = original ID): the original
		// file goes into that folder too.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT CASE WHEN isShortcut > 0 THEN isShortcut ELSE attachment END, fid, attachment, fid FROM %i WHERE fid > 0 AND ( attachment > %d OR ( attachment = %d AND fid > %d ) ) ORDER BY attachment, fid LIMIT %d', source_tables( $source )['links'], $a, $a, $f, $limit ), ARRAY_N );
	} elseif ( 'mlf' === $source ) {
		$root = (int) get_option( 'mgmlp_upload_folder_id', 0 );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.post_id, f.folder_id, f.post_id, f.folder_id, p.post_type FROM %i f LEFT JOIN %i p ON p.ID = f.post_id WHERE f.post_id > %d OR ( f.post_id = %d AND f.folder_id > %d ) ORDER BY f.post_id, f.folder_id LIMIT %d', source_tables( $source )['links'], $wpdb->posts, $a, $a, $f, $limit ), ARRAY_N );
	} elseif ( 0 === strpos( $source, 'tax:' ) ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT tr.object_id, tt.term_id, tr.object_id, tt.term_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_type = 'attachment' AND ( tr.object_id > %d OR ( tr.object_id = %d AND tt.term_id > %d ) ) ORDER BY tr.object_id, tt.term_id LIMIT %d", $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts, substr( $source, 4 ), $a, $a, $f, $limit ), ARRAY_N );
	}
	// phpcs:enable
	if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
		return new \WP_Error( 'shelfwright_import_read', __( 'The other plugin\'s folders could not be read from the database. Nothing was changed; click Import to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	foreach ( $rows as $r ) {
		// Media Library Folders keeps its folders in the same table: files only, and not the uploads root.
		if ( 'mlf' === $source && ( 'mgmlp_media_folder' === $r[4] || ! (int) $r[1] || (int) $r[1] === $root ) ) {
			continue;
		}
		$links[] = array( (int) $r[0], (int) $r[1] );
	}
	$last = $rows ? end( $rows ) : null;
	return array(
		'rows'  => count( $rows ),
		'links' => $links,
		'last'  => $last ? array( (int) $last[2], (int) $last[3] ) : null,
	);
}

/**
 * How many link rows a source has, and in how many files, counted in the database.
 *
 * @param string $source Source id.
 * @return array{rows:int,files:int}
 */
function source_counts( $source ) {
	global $wpdb;
	$r = null;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- counting the other plugin's rows.
	if ( 'filebird' === $source && source_tables( $source ) ) {
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*), COUNT(DISTINCT attachment_id) FROM %i', source_tables( $source )['links'] ), ARRAY_N );
	} elseif ( 'rml' === $source && source_tables( $source ) ) {
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*), COUNT(DISTINCT CASE WHEN isShortcut > 0 THEN isShortcut ELSE attachment END) FROM %i WHERE fid > 0', source_tables( $source )['links'] ), ARRAY_N );
	} elseif ( 'mlf' === $source && source_tables( $source ) ) {
		$root = (int) get_option( 'mgmlp_upload_folder_id', 0 );
		$all  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', source_tables( $source )['links'] ) );
		$file = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT f.post_id) FROM %i f LEFT JOIN %i p ON p.ID = f.post_id WHERE ( p.post_type IS NULL OR p.post_type <> 'mgmlp_media_folder' ) AND f.folder_id > 0 AND f.folder_id <> %d", source_tables( $source )['links'], $wpdb->posts, $root ) );
		$r    = array( $all, $file );
	} elseif ( 0 === strpos( $source, 'tax:' ) ) {
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*), COUNT(DISTINCT tr.object_id) FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_type = 'attachment'", $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts, substr( $source, 4 ) ), ARRAY_N );
	}
	// phpcs:enable
	return array(
		'rows'  => $r ? (int) $r[0] : 0,
		'files' => $r ? (int) $r[1] : 0,
	);
}

/**
 * The saved state of a source's import (an option, not a transient: kept failures cannot expire or be
 * evicted from an object cache), or null when there is none.
 *
 * @param string $source Source id.
 * @return array<string, mixed>|null
 */
function import_state( $source ) {
	$state = get_option( 'shelfwright_import_' . md5( $source ) );
	return is_array( $state ) ? $state : null;
}

/**
 * Sources that have folders to import, with numbers counted in the database. Cached for a day; cleared
 * after an import step. A source that could not be read is left out of this answer and not cached.
 *
 * @return array<int, array{id:string,label:string,folders:int,files:int,imported:bool,unfinished:bool,failed:bool}>
 */
function found_sources() {
	$cached = get_transient( 'shelfwright_sources' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$done   = (array) get_option( 'shelfwright_imported', array() );
	$out    = array();
	$failed = false;
	foreach ( import_sources() as $id => $label ) {
		$folders = source_folders( $id );
		if ( is_wp_error( $folders ) ) {
			$failed = true;
			continue;
		}
		if ( ! $folders ) {
			continue;
		}
		$state = import_state( $id );
		$out[] = array(
			'id'         => $id,
			'label'      => $label,
			'folders'    => count( $folders ),
			'files'      => source_counts( $id )['files'],
			// The state says finished even if the separate "imported" record could not be written.
			'imported'   => isset( $done[ $id ] ) || ( $state && ! empty( $state['finished'] ) ),
			// Started and not finished: Import continues it (and shows what failed, if anything did).
			'unfinished' => $state && empty( $state['finished'] ),
			'failed'     => $state && ( ! empty( $state['retry'] ) || ! empty( $state['failed_folders'] ) ),
		);
	}
	if ( ! $failed ) {
		set_transient( 'shelfwright_sources', $out, DAY_IN_SECONDS );
	}
	return $out;
}

/** Folders created per import request. */
const FOLDER_BATCH = 200;

/** Failed folders and files described by name in an import answer; all of them come from /import/failures. */
const FAILURE_DETAILS = 20;

/**
 * Run one step of an import. First the folders are created, up to FOLDER_BATCH per step (merged by name
 * with folders that already exist); then each step reads up to IMPORT_BATCH links from the database and
 * puts those files into their folders. Files keep any folders they already have.
 *
 * Nothing that fails is passed over. A folder that could not be created (or was deleted while the import
 * ran), and every file whose folders could not all be written, are kept in the import's saved state with the
 * error; every write is checked against what the file has afterwards. When all links have been read, the
 * import answers "incomplete" with those failures instead of "done". The source is marked imported only when
 * every kept write has succeeded ('retry') or the administrator has seen the list and chosen to finish without
 * them ('finish'). A database error while reading stops the step without moving on.
 *
 * One step runs at a time per source: a second tab or administrator gets a 409 while a step is running. The
 * position is kept on the server only, so steps from two tabs continue the same import, and a finished import
 * is never run again by a late request.
 *
 * @param string $source Source id.
 * @param string $mode   'run' imports, 'retry' writes the failed folders and files again, 'finish' marks the
 *                       import done without the failures that are left.
 * @return array<string, mixed>|\WP_Error
 */
function import_step( $source, $mode = 'run' ) {
	if ( ! isset( import_sources()[ $source ] ) ) {
		return new \WP_Error( 'shelfwright_source', __( 'Unknown import source.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
	}
	// A step is short (at most FOLDER_BATCH folders or IMPORT_BATCH links), so a lock older than ten minutes
	// belongs to a request that died.
	$res = with_lock(
		'import_' . md5( $source ),
		0,
		600,
		function () use ( $source, $mode ) {
			return import_step_locked( $source, $mode );
		}
	);
	if ( is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code() ) {
		return new \WP_Error( 'shelfwright_import_busy', __( 'This import is already running (in another tab or by another administrator). Wait a moment, then click Import again to continue it.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
	}
	return $res;
}

/**
 * A source's folders in the order they are created: parents before children, then by order and name. A
 * missing or looping parent counts as the top.
 *
 * @param string $source Source id.
 * @return array<int, array{id:int,name:string,parent:int,order:int}>|\WP_Error
 */
function import_folder_order( $source ) {
	$folders = source_folders( $source );
	if ( is_wp_error( $folders ) ) {
		return $folders;
	}
	$by_id = array();
	foreach ( $folders as $f ) {
		$by_id[ $f['id'] ] = $f;
	}
	$depth = function ( $id ) use ( $by_id ) {
		$d    = 0;
		$seen = array();
		while ( isset( $by_id[ $id ] ) && $by_id[ $id ]['parent'] && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			$id          = $by_id[ $id ]['parent'];
			++$d;
		}
		return $d;
	};
	usort(
		$folders,
		function ( $a, $b ) use ( $depth ) {
			return array( $depth( $a['id'] ), $a['order'], $a['name'], $a['id'] ) <=> array( $depth( $b['id'] ), $b['order'], $b['name'], $b['id'] );
		}
	);
	return $folders;
}

/**
 * The number of an error message in the state's message list (each text is stored once, so many failures
 * with the same cause stay small).
 *
 * @param array<string, mixed> $state Import state, updated.
 * @param string               $text  Error message.
 * @return int
 */
function import_message( &$state, $text ) {
	$i = array_search( $text, $state['messages'], true );
	if ( false === $i ) {
		$state['messages'][] = $text;
		$i                   = count( $state['messages'] ) - 1;
	}
	return (int) $i;
}

/**
 * Create (or find by name) the Shelfwright folder for one source folder. Run while the tree lock is held.
 * A folder whose parent could not be created fails too, so it is never put at the top by mistake; it is
 * created under its parent on a retry.
 *
 * @param array{id:int,name:string,parent:int,order:int} $f     Source folder.
 * @param array<string, mixed>                           $state Import state, updated.
 * @return bool Whether the folder exists now.
 */
function import_folder( $f, &$state ) {
	if ( $f['parent'] && isset( $state['failed_folders'][ $f['parent'] ] ) ) {
		$state['failed_folders'][ $f['id'] ] = import_message( $state, __( 'Its parent folder could not be created.', 'shelfwright-media-library-folders-categories' ) );
		return false;
	}
	$name   = trim( wp_strip_all_tags( $f['name'] ) );
	$name   = '' === $name ? __( 'Untitled folder', 'shelfwright-media-library-folders-categories' ) : cut( $name, 190 );
	$parent = $f['parent'] && isset( $state['map'][ $f['parent'] ] ) ? $state['map'][ $f['parent'] ] : 0;
	// The exact name under the same parent: term_exists() would try the slug first and merge "C++" into "C"
	// (both have the slug "c").
	$exists = sibling_named( $name, $parent );
	if ( $exists ) {
		$state['map'][ $f['id'] ] = $exists;
	} else {
		$t = wp_insert_term( $name, TAX, array( 'parent' => $parent ) );
		if ( ! is_wp_error( $t ) ) {
			$state['map'][ $f['id'] ] = (int) $t['term_id'];
			update_term_meta( (int) $t['term_id'], ORDER_KEY, (int) $f['order'] );
			++$state['created'];
		} elseif ( 'term_exists' === $t->get_error_code() ) {
			$state['map'][ $f['id'] ] = (int) $t->get_error_data();
		} else {
			$state['failed_folders'][ $f['id'] ] = import_message( $state, $t->get_error_message() );
			return false;
		}
	}
	unset( $state['failed_folders'][ $f['id'] ] );
	return true;
}

/**
 * Forget imported folders that were deleted since they were created or matched (in the tree, or by another
 * administrator): they count as failed folders, so their files wait for the retry, which creates them again.
 *
 * @param int[]                $sources Source folder ids to check (all mapped ones when empty).
 * @param array<string, mixed> $state   Import state, updated.
 * @return true|\WP_Error
 */
function import_check_folders( $sources, &$state ) {
	$check = array();
	foreach ( ( $sources ? $sources : array_keys( $state['map'] ) ) as $f ) {
		if ( isset( $state['map'][ $f ] ) ) {
			$check[ (int) $f ] = (int) $state['map'][ $f ];
		}
	}
	if ( ! $check ) {
		return true;
	}
	$exist = get_terms(
		array(
			'taxonomy'               => TAX,
			'include'                => array_values( array_unique( $check ) ),
			'hide_empty'             => false,
			'fields'                 => 'ids',
			'update_term_meta_cache' => false,
		)
	);
	if ( is_wp_error( $exist ) ) {
		return new \WP_Error( 'shelfwright_import_read', __( 'Your folders could not be read from the database. Nothing was changed; click Import to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	$exist = array_map( 'intval', $exist );
	foreach ( $check as $f => $term ) {
		if ( ! in_array( $term, $exist, true ) ) {
			unset( $state['map'][ $f ] );
			$state['failed_folders'][ $f ] = import_message( $state, __( 'The folder was deleted while the import ran.', 'shelfwright-media-library-folders-categories' ) );
		}
	}
	return true;
}

/**
 * Put files into their imported folders. Every write is checked against the folders the file has
 * afterwards; a file whose folders cannot all be written is kept in $state['retry'] (only the folders still
 * missing) with the error. A later write that succeeds removes exactly the folders it wrote.
 *
 * @param array<int, int[]>    $files Attachment id => source folder ids.
 * @param array<string, mixed> $state Import state, updated.
 * @return int|\WP_Error Files written completely, or an error when the folders could not be checked.
 */
function import_write( $files, &$state ) {
	$sources = array();
	foreach ( $files as $folders ) {
		foreach ( $folders as $f ) {
			$sources[ (int) $f ] = true;
		}
	}
	$checked = import_check_folders( array_keys( $sources ), $state );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$placed = 0;
	_prime_post_caches( array_map( 'intval', array_keys( $files ) ), false, false );
	wp_defer_term_counting( true );
	foreach ( $files as $id => $folders ) {
		$id      = (int) $id;
		$folders = array_values( array_unique( array_map( 'intval', $folders ) ) );
		if ( 'attachment' !== get_post_type( $id ) ) {
			// The file was deleted, or is no longer a media file, since the other plugin filed it: there is
			// nothing to write. Counted and reported, never retried.
			++$state['skipped'];
			unset( $state['retry'][ $id ], $state['errors'][ $id ] );
			continue;
		}
		$ready = array();
		$wait  = array();
		foreach ( $folders as $f ) {
			if ( isset( $state['map'][ $f ] ) ) {
				$ready[ $f ] = (int) $state['map'][ $f ];
			} else {
				$wait[] = $f;
			}
		}
		$error = $wait ? __( 'Its folder could not be created.', 'shelfwright-media-library-folders-categories' ) : '';
		if ( $ready ) {
			$res = wp_add_object_terms( $id, array_values( array_unique( $ready ) ), TAX );
			$now = is_wp_error( $res ) ? array() : folders_saved( $id );
			$bad = array_keys( array_diff( $ready, $now ) );
			if ( is_wp_error( $res ) || $bad ) {
				$error = is_wp_error( $res ) ? $res->get_error_message() : __( 'The folders could not be saved.', 'shelfwright-media-library-folders-categories' );
				$bad   = is_wp_error( $res ) ? array_keys( $ready ) : $bad;
				$wait  = array_merge( $wait, $bad );
				$ready = array_diff_key( $ready, array_flip( $bad ) );
			}
		}
		$left = array_values( array_diff( $state['retry'][ $id ] ?? array(), array_keys( $ready ) ) );
		$left = array_values( array_unique( array_merge( $left, array_map( 'intval', $wait ) ) ) );
		if ( $left ) {
			$state['retry'][ $id ] = $left;
			if ( '' !== $error ) {
				$state['errors'][ $id ] = import_message( $state, $error );
			}
		} else {
			unset( $state['retry'][ $id ], $state['errors'][ $id ] );
			++$placed;
		}
	}
	wp_defer_term_counting( false );
	return $placed;
}

/**
 * Failed folders and files of an import, by name, from $offset on.
 *
 * @param string               $source Source id.
 * @param array<string, mixed> $state  Import state.
 * @param int                  $offset Failures to skip (folders first, then files).
 * @param int                  $limit  Failures to describe.
 * @return array<int, array{type:string,id:int,title:string,folders:string[],error:string}>
 */
function import_failures( $source, $state, $offset = 0, $limit = FAILURE_DETAILS ) {
	$names   = array();
	$folders = source_folders( $source );
	foreach ( is_wp_error( $folders ) ? array() : $folders as $f ) {
		$names[ $f['id'] ] = wp_strip_all_tags( $f['name'] );
	}
	$name = function ( $id ) use ( $names ) {
		/* translators: %d: folder id in the other plugin */
		return $names[ $id ] ?? sprintf( __( 'Folder #%d', 'shelfwright-media-library-folders-categories' ), $id );
	};
	$text = function ( $i ) use ( $state ) {
		return null === $i ? '' : (string) ( $state['messages'][ (int) $i ] ?? '' );
	};
	$all = array();
	foreach ( $state['failed_folders'] as $id => $i ) {
		$all[] = array( 'folder', (int) $id, $i );
	}
	// Files whose own write failed come before files that only wait for a folder listed above.
	$wait = array_search( __( 'Its folder could not be created.', 'shelfwright-media-library-folders-categories' ), $state['messages'], true );
	$late = array();
	foreach ( $state['retry'] as $id => $fids ) {
		$i = $state['errors'][ $id ] ?? null;
		if ( false !== $wait && $i === $wait ) {
			$late[] = array( 'file', (int) $id, $i );
		} else {
			$all[] = array( 'file', (int) $id, $i );
		}
	}
	$all = array_merge( $all, $late );
	$out = array();
	foreach ( array_slice( $all, $offset, $limit ) as $x ) {
		if ( 'folder' === $x[0] ) {
			$out[] = array(
				'type'    => 'folder',
				'id'      => $x[1],
				'title'   => $name( $x[1] ),
				'folders' => array(),
				'error'   => $text( $x[2] ),
			);
			continue;
		}
		$title = trim( wp_strip_all_tags( (string) get_post_field( 'post_title', $x[1], 'raw' ) ) );
		if ( '' === $title ) {
			$title = wp_basename( (string) get_attached_file( $x[1] ) );
		}
		$out[] = array(
			'type'    => 'file',
			'id'      => $x[1],
			'title'   => $title,
			'folders' => array_map( $name, array_map( 'intval', $state['retry'][ $x[1] ] ) ),
			'error'   => $text( $x[2] ),
		);
	}
	return $out;
}

/**
 * Save an import's state; an error (nothing moves on) when the database did not take it, so kept failures
 * are never lost behind an answer that already moved on.
 *
 * @param string               $source Source id.
 * @param array<string, mixed> $state  Import state.
 * @return true|\WP_Error
 */
function import_save( $source, $state ) {
	$key = 'shelfwright_import_' . md5( $source );
	if ( ! update_option( $key, $state, false ) && get_option( $key ) !== $state ) {
		return new \WP_Error( 'shelfwright_import_save', __( 'The import\'s progress could not be saved, so this step was not counted. Click Import to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	return true;
}

/**
 * One import step, run while the source's lock is held. See import_step().
 *
 * @param string $source Source id.
 * @param string $mode   'run', 'retry' or 'finish'.
 * @return array<string, mixed>|\WP_Error
 */
function import_step_locked( $source, $mode = 'run' ) {
	$fresh = array(
		'map'            => array(),
		'pos'            => 0,
		'next'           => 0,
		'cursor'         => null,
		'created'        => 0,
		'failed_folders' => array(),
		'retry'          => array(),
		'errors'         => array(),
		'messages'       => array(),
		'retry_pos'      => 0,
		'links_done'     => false,
		'unmapped'       => 0,
		'skipped'        => 0,
		'left_out'       => 0,
		'finished'       => false,
	);
	$state = import_state( $source );
	$state = $state ? $state + $fresh : $fresh;
	$base  = array(
		'source' => $source,
		'total'  => source_counts( $source )['rows'],
	);
	// A finished import is never run again by a late request (a second tab, a click after a 409): it answers
	// that it is done.
	if ( ! empty( $state['finished'] ) ) {
		return $base + array(
			'next'     => (int) $state['next'],
			'done'     => true,
			'already'  => true,
			'created'  => 0,
			'left_out' => (int) $state['left_out'],
		) + tree_payload();
	}
	if ( 'run' !== $mode && empty( $state['links_done'] ) ) {
		return new \WP_Error( 'shelfwright_import_state', __( 'This import is not at the end yet. Click Import to continue it.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
	}
	$tree_busy = function ( $res ) {
		return is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code()
			? new \WP_Error( 'shelfwright_tree_busy', __( 'Folders are being changed by another request right now. Nothing was skipped; click Import again in a moment.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) )
			: $res;
	};
	$placed    = 0;
	$pass_done = true;

	if ( 'run' === $mode ) {
		// 1. Folders, parents before children.
		$folders = import_folder_order( $source );
		if ( is_wp_error( $folders ) ) {
			return $folders;
		}
		if ( $state['pos'] < count( $folders ) ) {
			$slice = array_slice( $folders, $state['pos'], FOLDER_BATCH );
			// The tree lock keeps a folder created or renamed in the tree at the same time from slipping past the
			// name check.
			$made = with_lock(
				'tree',
				10,
				60,
				function () use ( $slice, &$state ) {
					foreach ( $slice as $f ) {
						++$state['pos'];
						import_folder( $f, $state );
					}
					return true;
				}
			);
			if ( is_wp_error( $made ) ) {
				return $tree_busy( $made );
			}
			$saved = import_save( $source, $state );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			if ( $state['pos'] < count( $folders ) ) {
				return $base + array(
					'next'          => 0,
					'placed'        => 0,
					'created'       => $state['created'],
					'failed'        => count( $state['failed_folders'] ),
					'folders_done'  => $state['pos'],
					'folders_total' => count( $folders ),
					'done'          => false,
				);
			}
		}

		// 2. Links, one ordered batch from the database after the last one read. Links into a folder that
		// failed are kept for the retry; a link into a folder the source itself does not have is unmapped.
		if ( ! $state['links_done'] ) {
			$batch = source_links( $source, $state['cursor'], IMPORT_BATCH );
			if ( is_wp_error( $batch ) ) {
				return $batch;
			}
			$files = array();
			foreach ( $batch['links'] as $l ) {
				if ( isset( $state['map'][ $l[1] ] ) || isset( $state['failed_folders'][ $l[1] ] ) ) {
					$files[ $l[0] ][] = $l[1];
				} else {
					++$state['unmapped'];
				}
			}
			$placed = import_write( $files, $state );
			if ( is_wp_error( $placed ) ) {
				return $placed;
			}
			$state['next']      += $batch['rows'];
			$state['cursor']     = $batch['last'] ? $batch['last'] : $state['cursor'];
			$state['links_done'] = $batch['rows'] < IMPORT_BATCH;
		}
	} elseif ( 'retry' === $mode ) {
		// Folders first: deleted ones are forgotten, then every failed one is created again (parents before
		// children). Then one batch of the kept files, in id order from where the last retry batch stopped; a
		// file that fails again goes back into the list behind the position, so one pass ends after every kept
		// file has been tried once.
		$folders = import_folder_order( $source );
		if ( is_wp_error( $folders ) ) {
			return $folders;
		}
		$checked = import_check_folders( array(), $state );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		if ( $state['failed_folders'] ) {
			$made = with_lock(
				'tree',
				10,
				60,
				function () use ( $folders, &$state ) {
					foreach ( $folders as $f ) {
						if ( isset( $state['failed_folders'][ $f['id'] ] ) ) {
							unset( $state['failed_folders'][ $f['id'] ] );
							import_folder( $f, $state );
						}
					}
					return true;
				}
			);
			if ( is_wp_error( $made ) ) {
				return $tree_busy( $made );
			}
		}
		$ids = array_map( 'intval', array_keys( $state['retry'] ) );
		sort( $ids, SORT_NUMERIC );
		$todo = array();
		foreach ( $ids as $id ) {
			if ( $id > (int) $state['retry_pos'] ) {
				$todo[ $id ] = $state['retry'][ $id ];
				if ( count( $todo ) >= IMPORT_BATCH ) {
					break;
				}
			}
		}
		$placed = import_write( $todo, $state );
		if ( is_wp_error( $placed ) ) {
			return $placed;
		}
		$state['retry_pos'] = count( $todo ) >= IMPORT_BATCH ? max( array_keys( $todo ) ) : 0;
		$pass_done          = 0 === $state['retry_pos'];
	}

	$failed_files   = count( $state['retry'] );
	$failed_folders = count( $state['failed_folders'] );
	$complete       = $state['links_done'] && ! $failed_files && ! $failed_folders;
	$done           = $complete || 'finish' === $mode;
	$out            = $base + array(
		'next'         => (int) $state['next'],
		'placed'       => $placed,
		'created'      => $state['created'],
		'failed'       => $failed_folders,
		'failed_files' => $failed_files,
		'unmapped'     => $state['unmapped'],
		'skipped'      => $state['skipped'],
		'done'         => $done,
		'incomplete'   => $state['links_done'] && ! $done,
		'pass_done'    => $pass_done,
		'left_out'     => $done && ! $complete ? $failed_files : 0,
		'left_folders' => $done && ! $complete ? $failed_folders : 0,
	);
	if ( $out['incomplete'] ) {
		$out['failures'] = import_failures( $source, $state );
	}
	if ( $done ) {
		// What was left out stays in the state, for the record; nothing is retried any more.
		$state['finished'] = true;
		$state['left_out'] = $out['left_out'];
	}
	$saved = import_save( $source, $state );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	// The folder tree offers an unfinished import again after a reload, and hides a finished one.
	delete_transient( 'shelfwright_sources' );
	if ( $done ) {
		$imported            = (array) get_option( 'shelfwright_imported', array() );
		$imported[ $source ] = time();
		update_option( 'shelfwright_imported', $imported, false );
		recount();
		$out += tree_payload();
	}
	return $out;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			REST_NS,
			'/import',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						delete_transient( 'shelfwright_sources' );
						return rest_ensure_response( found_sources() );
					},
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => function ( $req ) {
						$res = import_step( (string) $req['source'], (string) $req['mode'] );
						return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
					},
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
					'args'                => array(
						'source' => array(
							'type'     => 'string',
							'required' => true,
						),
						'mode'   => array(
							'type'    => 'string',
							'enum'    => array( 'run', 'retry', 'finish' ),
							'default' => 'run',
						),
					),
				),
			)
		);
		// Every failed folder and file of an import, a page at a time, so the whole list can be read before
		// choosing to finish without them.
		register_rest_route(
			REST_NS,
			'/import/failures',
			array(
				'methods'             => 'GET',
				'callback'            => function ( $req ) {
					$source = (string) $req['source'];
					if ( ! isset( import_sources()[ $source ] ) ) {
						return new \WP_Error( 'shelfwright_source', __( 'Unknown import source.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
					}
					$state = import_state( $source );
					$state = $state ? $state + array(
						'failed_folders' => array(),
						'retry'          => array(),
						'errors'         => array(),
						'messages'       => array(),
					) : null;
					if ( ! $state ) {
						return rest_ensure_response(
							array(
								'total' => 0,
								'items' => array(),
							)
						);
					}
					$per = 100;
					return rest_ensure_response(
						array(
							'total' => count( $state['failed_folders'] ) + count( $state['retry'] ),
							'items' => import_failures( $source, $state, ( (int) $req['page'] - 1 ) * $per, $per ),
						)
					);
				},
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'source' => array(
						'type'     => 'string',
						'required' => true,
					),
					'page'   => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
				),
			)
		);
	}
);
