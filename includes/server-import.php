<?php
/**
 * Import from server: files that are already on the server (put there by FTP, a backup, a migration) become
 * Media Library files, and their sub-folders become Shelfwright folders with the same hierarchy.
 *
 * Which folders may be read is decided by the site owner, never by the person using the screen: the uploads
 * folder, plus folders listed in the SHELFWRIGHT_IMPORT_ROOTS constant or the shelfwright_import_roots filter.
 * Every path comes from the browser as a short relative path, is checked segment by segment, resolved with
 * realpath() and must stay inside its root. Symbolic links are never followed.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

/** Option with the import in progress (or the last finished one). */
const SERVER_JOB = 'shelfwright_server_job';

/** Option with the folders that have been imported: where they are, which folders they became, the last result. */
const SERVER_SOURCES = 'shelfwright_server_sources';

/** Post meta on a file that was registered and still needs its thumbnails and metadata. */
const SERVER_PENDING = '_shelfwright_meta_pending';

/** Post meta on a file copied in from outside the uploads folder: where it came from. */
const SERVER_ORIGIN = '_shelfwright_server_source';

/** Most files looked at (and registered) in one request while importing; the time limit applies as well. */
const SERVER_FILES_PER_STEP = 100;

/** Most files looked at in one request while counting. */
const SERVER_SCAN_PER_STEP = 1500;

/** Files that get their thumbnails and metadata in one request. */
const SERVER_META_PER_STEP = 6;

/** Seconds one request keeps working before it answers and lets the browser ask again. */
const SERVER_STEP_SECONDS = 8;

/** Folders listed per page when browsing. */
const SERVER_BROWSE_PER_PAGE = 200;

/** Folders deeper than this are not entered. */
const SERVER_MAX_DEPTH = 40;

/** Failed files and folders described by name in an answer; all of them come from /server/failures. */
const SERVER_FAILURE_DETAILS = 20;

/* ---------- which folders may be read ---------- */

/**
 * A path as WordPress writes it, resolved: no links, no "..", forward slashes, no trailing slash.
 *
 * @param string $path Path.
 * @return string|false The real path, or false when it does not exist (or is the top of the file system).
 */
function server_real( $path ) {
	$real = realpath( (string) $path );
	if ( false === $real ) {
		return false;
	}
	$real = untrailingslashit( wp_normalize_path( $real ) );
	return '' === $real ? false : $real;
}

/**
 * Whether a resolved path is $base or lies inside it (both from server_real()).
 *
 * @param string $path Path.
 * @param string $base Base folder.
 * @return bool
 */
function server_under( $path, $base ) {
	$path = $path . '/';
	$base = $base . '/';
	return '\\' === DIRECTORY_SEPARATOR ? 0 === stripos( $path, $base ) : 0 === strpos( $path, $base );
}

/**
 * The folders the import may read: the uploads folder, and the folders the site owner allowed with the
 * SHELFWRIGHT_IMPORT_ROOTS constant (a list of absolute paths, or label => path) or the
 * shelfwright_import_roots filter. A folder that does not exist, cannot be read or is the top of the file
 * system is left out.
 *
 * @return array<string, array{id:string,label:string,path:string}> Root id => root.
 */
function server_roots() {
	$roots = array();
	$add   = function ( $id, $label, $real ) use ( &$roots ) {
		if ( ! is_dir( $real ) || ! is_readable( $real ) || preg_match( '#^[a-z]:$#i', $real ) ) {
			return;
		}
		foreach ( $roots as $r ) {
			if ( $r['path'] === $real ) {
				return;
			}
		}
		$roots[ $id ] = array(
			'id'    => $id,
			'label' => $label,
			'path'  => $real,
		);
	};
	$up   = wp_get_upload_dir();
	$base = empty( $up['error'] ) ? server_real( $up['basedir'] ) : false;
	if ( false !== $base ) {
		$add( 'uploads', __( 'Uploads', 'shelfwright-media-library-folders-categories' ), $base );
	}
	$extra = defined( 'SHELFWRIGHT_IMPORT_ROOTS' ) ? SHELFWRIGHT_IMPORT_ROOTS : array();
	/**
	 * Filters the extra folders the server import may read, besides the uploads folder.
	 *
	 * @param array<int|string, string> $extra Absolute paths, or label => path.
	 */
	$extra = apply_filters( 'shelfwright_import_roots', is_array( $extra ) ? $extra : array( $extra ) );
	foreach ( is_array( $extra ) ? $extra : array() as $label => $path ) {
		if ( ! is_string( $path ) || ! path_is_absolute( $path ) ) {
			continue;
		}
		$real = server_real( $path );
		if ( false !== $real ) {
			$add( 'r' . substr( md5( $real ), 0, 8 ), is_string( $label ) && '' !== trim( $label ) ? sanitize_text_field( $label ) : wp_basename( $real ), $real );
		}
	}
	return $roots;
}

/**
 * Whether a string is valid UTF-8 (a name that is not cannot be sent as JSON, nor used in a web address).
 *
 * @param string $text Text.
 * @return bool
 */
function server_utf8( $text ) {
	return 1 === preg_match( '//u', $text );
}

/**
 * A relative folder path from the browser, checked: "a/b/c" or "" (the root itself). Nothing else passes:
 * no "." or ".." segments, no empty segments, no leading slash or drive letter, no backslash, no control
 * characters (a null byte included), and on Windows no colon.
 *
 * @param mixed $rel Raw path.
 * @return string|\WP_Error
 */
function server_clean_rel( $rel ) {
	$bad = new \WP_Error( 'shelfwright_server_path', __( 'That folder path is not valid.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
	if ( ! is_string( $rel ) ) {
		return $bad;
	}
	if ( '' === $rel ) {
		return '';
	}
	if ( preg_match( '/[\x00-\x1f\x7f\\\\]/', $rel ) || '/' === $rel[0] || preg_match( '/^[A-Za-z]:/', $rel ) || ( '\\' === DIRECTORY_SEPARATOR && false !== strpos( $rel, ':' ) ) || ! server_utf8( $rel ) ) {
		return $bad;
	}
	foreach ( explode( '/', rtrim( $rel, '/' ) ) as $segment ) {
		if ( '' === $segment || '.' === $segment || '..' === $segment ) {
			return $bad;
		}
	}
	return rtrim( $rel, '/' );
}

/**
 * Turn a root id and a relative path into a real folder. The result is inside the root, was reached without
 * passing a symbolic link and is a folder, or it is an error that says nothing about what exists elsewhere.
 *
 * @param string $root_id Root id from server_roots().
 * @param mixed  $rel     Relative path.
 * @return array{root:array{id:string,label:string,path:string},rel:string,abs:string}|\WP_Error
 */
function server_resolve( $root_id, $rel ) {
	$roots = server_roots();
	if ( ! is_string( $root_id ) || ! isset( $roots[ $root_id ] ) ) {
		return new \WP_Error( 'shelfwright_server_root', __( 'That folder is not one of the folders this site allows importing from.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
	}
	$root = $roots[ $root_id ];
	$rel  = server_clean_rel( $rel );
	if ( is_wp_error( $rel ) ) {
		return $rel;
	}
	$want = '' === $rel ? $root['path'] : $root['path'] . '/' . $rel;
	$abs  = server_real( $want );
	if ( false === $abs || ! server_under( $abs, $root['path'] ) || ! is_dir( $abs ) ) {
		return new \WP_Error( 'shelfwright_server_missing', __( 'That folder does not exist, or it is not inside a folder this site allows importing from.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	if ( '\\' === DIRECTORY_SEPARATOR ? 0 !== strcasecmp( $abs, $want ) : $abs !== $want ) {
		return new \WP_Error( 'shelfwright_server_link', __( 'That folder is reached through a link. Folders behind symbolic links are never imported.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
	}
	return array(
		'root' => $root,
		'rel'  => $rel,
		'abs'  => $abs,
	);
}

/**
 * Where a real path lies inside the uploads folder, as WordPress writes it in _wp_attached_file.
 *
 * @param string $real Real path.
 * @return string|false Path relative to the uploads folder, or false when the path is outside it.
 */
function server_uploads_rel( $real ) {
	$up = wp_get_upload_dir();
	if ( ! empty( $up['error'] ) ) {
		return false;
	}
	$base = server_real( $up['basedir'] );
	return false !== $base && server_under( $real, $base ) && $real !== $base ? substr( $real, strlen( $base ) + 1 ) : false;
}

/**
 * The entries of one folder. Names that cannot be handled safely are counted and skipped: hidden entries
 * (a leading dot), symbolic links, names that are not valid UTF-8, contain a backslash, a control character or
 * one of # ? % (a file is registered where it is, so its name becomes part of its web address, and those
 * characters break the address), and anything that is neither a file nor a folder.
 *
 * @param string $abs Real path of the folder.
 * @return array{dirs:string[],files:string[],set:array<string,bool>,hidden:int,links:int,odd:int}|\WP_Error Names sorted by byte.
 */
function server_list( $abs ) {
	$names = is_readable( $abs ) ? scandir( $abs, SCANDIR_SORT_NONE ) : false;
	if ( ! is_array( $names ) ) {
		return new \WP_Error( 'shelfwright_server_read', __( 'The folder could not be read.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	sort( $names, SORT_STRING );
	$out = array(
		'dirs'   => array(),
		'files'  => array(),
		'set'    => array(),
		'hidden' => 0,
		'links'  => 0,
		'odd'    => 0,
	);
	foreach ( $names as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		if ( '.' === $name[0] ) {
			++$out['hidden'];
			continue;
		}
		if ( ! server_utf8( $name ) || preg_match( '/[\x00-\x1f\x7f\\\\#?%]/', $name ) || ( '\\' === DIRECTORY_SEPARATOR && false !== strpos( $name, ':' ) ) ) {
			++$out['odd'];
			continue;
		}
		$path = $abs . '/' . $name;
		if ( is_link( $path ) ) {
			++$out['links'];
		} elseif ( is_dir( $path ) ) {
			$out['dirs'][] = $name;
		} elseif ( is_file( $path ) ) {
			$out['files'][]       = $name;
			$out['set'][ $name ] = true;
		} else {
			++$out['odd'];
		}
	}
	return $out;
}

/* ---------- which files count ---------- */

/**
 * Whether a file is a size WordPress made of another file in the same folder (name-300x200.jpg next to
 * name.jpg), or the untouched original of a scaled or rotated image (name.jpg next to name-scaled.jpg).
 * Those belong to the file they came from; importing them would fill the library with copies.
 *
 * @param string              $name Name of the file.
 * @param array<string, bool> $set  Names of all files in the same folder.
 * @return bool
 */
function server_generated( $name, $set ) {
	if ( preg_match( '/^(.+)-\d+x\d+\.([A-Za-z0-9]+)$/', $name, $m ) ) {
		foreach ( array( '', '-scaled', '-rotated' ) as $mid ) {
			if ( isset( $set[ $m[1] . $mid . '.' . $m[2] ] ) ) {
				return true;
			}
		}
	}
	if ( preg_match( '/^(.+)\.([A-Za-z0-9]+)$/', $name, $m ) ) {
		foreach ( array( '-scaled', '-rotated' ) as $mid ) {
			if ( isset( $set[ $m[1] . $mid . '.' . $m[2] ] ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * The attachments that already have one of these values in a meta field, exactly (the database compares
 * without case and accents; this does not).
 *
 * @param string   $key    Meta key.
 * @param string[] $values Values to look for.
 * @return array<string, int> Value => attachment ID.
 */
function server_find( $key, $values ) {
	if ( ! $values ) {
		return array();
	}
	$q     = new \WP_Query(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => -1,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an exact lookup of the files in one batch.
			'meta_query'             => array(
				array(
					'key'     => $key,
					'value'   => array_values( $values ),
					'compare' => 'IN',
				),
			),
		)
	);
	$wants = array_flip( $values );
	$found = array();
	foreach ( $q->posts as $id ) {
		$v = (string) get_post_meta( (int) $id, $key, true );
		if ( isset( $wants[ $v ] ) && ( ! isset( $found[ $v ] ) || (int) $id < $found[ $v ] ) ) {
			$found[ $v ] = (int) $id;
		}
	}
	return $found;
}

/**
 * Decide what each file of a batch is: importable, already in the library, or skipped (and why).
 *
 * Statuses: new (can be imported), existing (already an attachment), resume (an attachment of an unfinished
 * import: it still needs its folder or thumbnails), generated (a size WordPress made), unsupported (not an
 * allowed type, or its content does not match its name), unreadable (empty, or cannot be read) and special
 * (not a plain file inside the allowed folder any more).
 *
 * @param array{root:array{id:string,label:string,path:string},rel:string,abs:string} $dir   Folder.
 * @param string[]                                                                    $names Names of files in it.
 * @param array<string, bool>                                                         $set   All file names in the folder.
 * @return array<int, array<string, mixed>> One entry per name: name, status, ext, and for new files also abs,
 *         real, rel (path from the root), uploads (path inside the uploads folder, or false), type and size.
 */
function server_classify( $dir, $names, $set ) {
	$out    = array();
	$lookup = array();
	foreach ( $names as $name ) {
		$abs  = $dir['abs'] . '/' . $name;
		$info = array(
			'name'   => $name,
			'status' => 'new',
			'ext'    => strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ),
			'abs'    => $abs,
			'rel'    => ( '' === $dir['rel'] ? '' : $dir['rel'] . '/' ) . $name,
		);
		$real = is_link( $abs ) ? false : server_real( $abs );
		if ( false === $real || ! is_file( $real ) || $real !== $abs || ! server_under( $real, $dir['root']['path'] ) ) {
			$info['status'] = 'special';
			$out[]          = $info;
			continue;
		}
		$info['real']    = $real;
		$info['uploads'] = server_uploads_rel( $real );
		$size            = is_readable( $real ) ? filesize( $real ) : false;
		if ( ! $size ) {
			$info['status'] = 'unreadable';
		} elseif ( false !== $info['uploads'] && server_generated( $name, $set ) ) {
			$info['status'] = 'generated';
		} else {
			$check = wp_check_filetype_and_ext( $real, $name );
			if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
				$info['status'] = 'unsupported';
			} else {
				$info['type']        = $check['type'];
				$info['size']        = (int) $size;
				$lookup[ $info['rel'] ] = count( $out );
			}
		}
		$out[] = $info;
	}
	if ( $lookup ) {
		// A file inside the uploads folder is registered where it is, so it is known by its path there; a file that
		// is copied in is known by the place it came from.
		$inside = array();
		$origin = array();
		foreach ( $lookup as $rel => $i ) {
			if ( false !== $out[ $i ]['uploads'] ) {
				$inside[ $rel ] = $out[ $i ]['uploads'];
			} else {
				$origin[ $rel ] = $dir['root']['id'] . ':' . $rel;
			}
		}
		$by_path   = server_find( '_wp_attached_file', array_values( $inside ) );
		$by_origin = server_find( SERVER_ORIGIN, array_values( $origin ) );
		foreach ( $lookup as $rel => $i ) {
			$id = isset( $inside[ $rel ] ) ? ( $by_path[ $inside[ $rel ] ] ?? 0 ) : ( $by_origin[ $origin[ $rel ] ] ?? 0 );
			if ( $id ) {
				$out[ $i ]['id']     = $id;
				$out[ $i ]['status'] = metadata_exists( 'post', $id, SERVER_PENDING ) ? 'resume' : 'existing';
			}
		}
	}
	return $out;
}

/* ---------- the job ---------- */

/**
 * The option that holds the import in a slot. The screen uses "main"; an add-on that imports in the background can use its own.
 *
 * @param string $slot Slot name.
 * @return string
 */
function server_slot_key( $slot ) {
	return 'main' === $slot ? SERVER_JOB : SERVER_JOB . '_' . sanitize_key( $slot );
}

/**
 * The saved import of a slot.
 *
 * @param string $slot Slot name.
 * @return array<string, mixed>|null
 */
function server_job_get( $slot = 'main' ) {
	$job = get_option( server_slot_key( $slot ) );
	return is_array( $job ) ? $job : null;
}

/**
 * Save a value in an option and read it back; an error when the database did not take it, so progress is
 * never reported that was not kept.
 *
 * @param string $key   Option name.
 * @param mixed  $value Value.
 * @return true|\WP_Error
 */
function server_store( $key, $value ) {
	if ( ! update_option( $key, $value, false ) && get_option( $key ) !== $value ) {
		return new \WP_Error( 'shelfwright_server_save', __( 'The import\'s progress could not be saved, so this step was not counted. Click Continue to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	return true;
}

/**
 * The numbers a walk collects (what it looked at, and what it left out), all zero.
 *
 * @return array<string, mixed>
 */
function server_scan_zero() {
	return array(
		'entries'     => 0,
		'dirs'        => 0,
		'files'       => 0,
		'folders'     => 0,
		'last_folder' => null,
		'bytes'       => 0,
		'outside'     => 0,
		'existing'    => 0,
		'generated'   => 0,
		'unsupported' => array(),
		'unreadable'  => 0,
		'hidden'      => 0,
		'links'       => 0,
		'odd'         => 0,
		'deep'        => 0,
		'lost'        => 0,
	);
}

/**
 * A new import of a folder, at the start.
 *
 * @param string $root_id Root id.
 * @param string $rel     Relative path of the folder ('' = the root).
 * @param int    $user    User the files are attributed to.
 * @return array<string, mixed>|\WP_Error
 */
function server_job_new( $root_id, $rel, $user ) {
	$dir = server_resolve( $root_id, $rel );
	if ( is_wp_error( $dir ) ) {
		return $dir;
	}
	return array(
		'id'       => wp_generate_password( 12, false ),
		'root'     => $dir['root']['id'],
		'path'     => $dir['rel'],
		'name'     => '' === $dir['rel'] ? $dir['root']['label'] : wp_basename( $dir['rel'] ),
		'label'    => $dir['root']['label'],
		'user'     => (int) $user,
		'phase'    => 'scan',
		'options'  => array(
			'parent'   => 0,
			'copy'     => false,
			'existing' => false,
		),
		'walk'     => array(
			'stack' => array( $dir['rel'] ),
			'cur'   => null,
		),
		'scan'     => server_scan_zero(),
		'preview'  => server_scan_zero(),
		'entries'  => 0,
		'skips'    => array(),
		'counts'   => array(
			'registered' => 0,
			'copied'     => 0,
			'created'    => 0,
			'filed'      => 0,
		),
		'terms'    => array(),
		'retry'    => array(),
		'retry_pos' => 0,
		'errors'   => array(),
		'messages' => array(),
		'failed_files' => array(),
		'failed_meta'  => array(),
		'passes'   => 0,
		'started'  => time(),
		'finished' => false,
		'left_out' => 0,
	);
}

/**
 * Start the import step of a job (after counting, or straight away for an import that runs in the background): set what the
 * administrator chose, forget what was counted, and restart the walk. Folders imported before from the same
 * place are found again, so a second run puts new files where the first ones went.
 *
 * @param array<string, mixed> $job     Job, updated.
 * @param array<string, mixed> $options parent (folder ID), copy (bool), existing (bool).
 * @return true|\WP_Error
 */
function server_job_begin( &$job, $options ) {
	$parent = (int) ( $options['parent'] ?? 0 );
	if ( $parent && ! term_exists( $parent, TAX ) ) {
		return new \WP_Error( 'shelfwright_missing', __( 'The folder you chose to import into no longer exists. Choose another one.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	$job['options'] = array(
		'parent'   => $parent,
		'copy'     => ! empty( $options['copy'] ),
		'existing' => ! empty( $options['existing'] ),
	);
	$source         = server_sources()[ $job['root'] . ':' . $job['path'] ] ?? null;
	$job['terms']   = $source && (int) $source['parent'] === $parent ? (array) $source['terms'] : array();
	$job['phase']   = 'import';
	$job['preview'] = $job['scan'];
	$job['scan']    = server_scan_zero();
	$job['walk']    = array(
		'stack' => array( $job['path'] ),
		'cur'   => null,
	);
	$job['entries'] = 0;
	$job['skips']   = array();
	++$job['passes'];
	return true;
}

/**
 * The imported folders on record.
 *
 * @return array<string, array<string, mixed>> "root:path" => record.
 */
function server_sources() {
	$s = get_option( SERVER_SOURCES, array() );
	return is_array( $s ) ? $s : array();
}

/**
 * Walk the folder of a job from where it stopped: files first, then each sub-folder, in name order. Every
 * folder is checked again when it is entered, and the position is a file name, not a number, so files that
 * come or go while the import is paused neither shift it nor are read twice.
 *
 * @param array<string, mixed> $job     Job, updated.
 * @param int                  $limit   Most files to look at in this call.
 * @param callable             $visit   Called with ( folder, list, names ) for each batch of files in a folder.
 * @return bool Whether the whole folder has been walked.
 */
function server_walk( &$job, $limit, $visit ) {
	$end    = microtime( true ) + SERVER_STEP_SECONDS;
	$seen   = 0;
	$cached = null;
	$walk   = &$job['walk'];
	while ( $seen < $limit && microtime( true ) < $end ) {
		if ( null === $walk['cur'] ) {
			if ( ! $walk['stack'] ) {
				return true;
			}
			$walk['cur'] = array(
				'rel'   => array_pop( $walk['stack'] ),
				'after' => null,
			);
			$cached      = null;
		}
		$rel = $walk['cur']['rel'];
		if ( null === $cached || $cached['rel'] !== $rel ) {
			$dir  = server_resolve( $job['root'], $rel );
			$list = is_wp_error( $dir ) ? $dir : server_list( $dir['abs'] );
			if ( is_wp_error( $list ) ) {
				// Gone, no longer inside the root, or unreadable: counted, and the walk goes on without it.
				++$job['scan']['lost'];
				$walk['cur'] = null;
				continue;
			}
			$cached = array(
				'rel'  => $rel,
				'dir'  => $dir,
				'list' => $list,
			);
		}
		$dir   = $cached['dir'];
		$list  = $cached['list'];
		$after = $walk['cur']['after'];
		$queue  = array_values(
			array_filter(
				$list['files'],
				function ( $n ) use ( $after ) {
					return null === $after || strcmp( $n, $after ) > 0;
				}
			)
		);
		$chunk = array_slice( $queue, 0, min( $limit - $seen, 50 ) );
		if ( $chunk ) {
			$visit( $dir, $list, $chunk );
			$walk['cur']['after'] = end( $chunk );
			$seen                += count( $chunk );
			continue;
		}
		// All files of this folder are done: count what was left out here once, queue the sub-folders.
		$s = &$job['scan'];
		++$s['dirs'];
		$s['hidden'] += $list['hidden'];
		$s['links']  += $list['links'];
		$s['odd']    += $list['odd'];
		unset( $s );
		$depth = '' === $rel ? 0 : substr_count( $rel, '/' ) + 1;
		if ( $depth >= SERVER_MAX_DEPTH ) {
			$job['scan']['deep'] += count( $list['dirs'] );
		} else {
			foreach ( array_reverse( $list['dirs'] ) as $d ) {
				$walk['stack'][] = '' === $rel ? $d : $rel . '/' . $d;
			}
		}
		$walk['cur'] = null;
		$cached      = null;
	}
	return null === $walk['cur'] && ! $walk['stack'];
}

/**
 * The step that only counts: what an import of the folder would do.
 *
 * @param array<string, mixed> $job Job, updated.
 * @return void
 */
function server_scan_step( &$job ) {
	$done = server_walk(
		$job,
		SERVER_SCAN_PER_STEP,
		function ( $dir, $list, $names ) use ( &$job ) {
			$s = &$job['scan'];
			foreach ( server_classify( $dir, $names, $list['set'] ) as $f ) {
				++$s['entries'];
				switch ( $f['status'] ) {
					case 'new':
						++$s['files'];
						$s['bytes'] += $f['size'];
						if ( false === $f['uploads'] ) {
							++$s['outside'];
						}
						if ( $s['last_folder'] !== $dir['rel'] ) {
							$s['last_folder'] = $dir['rel'];
							++$s['folders'];
						}
						break;
					case 'existing':
					case 'resume':
						++$s['existing'];
						break;
					case 'generated':
						++$s['generated'];
						break;
					case 'unsupported':
						server_count_ext( $s['unsupported'], $f['ext'] );
						break;
					default:
						++$s['unreadable'];
				}
			}
		}
	);
	if ( $done ) {
		$job['phase'] = 'ready';
	}
}

/**
 * Count a file type that is not imported. Many different types are grouped, so the saved state stays small;
 * the number of files is exact either way.
 *
 * @param array<string, int> $counts Counts by extension, updated.
 * @param string             $ext    Extension.
 * @return void
 */
function server_count_ext( &$counts, $ext ) {
	$ext = '' === $ext ? '-' : $ext;
	if ( ! isset( $counts[ $ext ] ) && count( $counts ) >= 25 ) {
		$ext = '*';
	}
	$counts[ $ext ] = ( $counts[ $ext ] ?? 0 ) + 1;
}

/* ---------- importing ---------- */

/**
 * Whether files are being imported right now (so other code can tell an import from a normal upload).
 *
 * @param int|null $change 1 when an import starts, -1 when it ends, null to read.
 * @return bool
 */
function server_importing( $change = null ) {
	static $depth = 0;
	$depth += (int) $change;
	return $depth > 0;
}

// A file that arrives by import is put into the folder of its server folder, never sorted by anything else.
add_action(
	'add_attachment',
	function ( $id ) {
		if ( server_importing() ) {
			upload_note( (int) $id, 'requested', true );
		}
	},
	15
);

/**
 * The Shelfwright folder for a server folder, found or created (parents first). A folder that was deleted
 * since it was last used is created again.
 *
 * @param array<string, mixed> $job Job, updated.
 * @param string               $rel Server folder, relative to the root.
 * @return int|\WP_Error Folder ID.
 */
function server_folder_for( &$job, $rel ) {
	if ( isset( $job['terms'][ $rel ] ) ) {
		if ( term_exists( (int) $job['terms'][ $rel ], TAX ) ) {
			return (int) $job['terms'][ $rel ];
		}
		unset( $job['terms'][ $rel ] );
	}
	if ( $rel === $job['path'] ) {
		$parent = (int) $job['options']['parent'];
		$name   = $job['name'];
	} else {
		$cut    = strrpos( $rel, '/' );
		$parent = server_folder_for( $job, false === $cut ? '' : substr( $rel, 0, $cut ) );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$name = false === $cut ? $rel : substr( $rel, $cut + 1 );
	}
	$name = trim( wp_strip_all_tags( $name ) );
	$name = '' === $name ? __( 'Untitled folder', 'shelfwright-media-library-folders-categories' ) : cut( $name, 190 );
	$made = with_lock(
		'tree',
		10,
		60,
		function () use ( $name, $parent, &$job ) {
			// The exact name under the same parent, as the other importers do (see sibling_named()).
			$exists = sibling_named( $name, $parent );
			if ( $exists ) {
				return $exists;
			}
			$t = wp_insert_term( $name, TAX, array( 'parent' => $parent ) );
			if ( is_wp_error( $t ) ) {
				return 'term_exists' === $t->get_error_code() ? (int) $t->get_error_data() : $t;
			}
			++$job['counts']['created'];
			return (int) $t['term_id'];
		}
	);
	if ( is_wp_error( $made ) ) {
		return $made;
	}
	$job['terms'][ $rel ] = (int) $made;
	return (int) $made;
}

/**
 * Put a file into a folder and read it back from the database. A file that is in the folder already is left
 * alone.
 *
 * @param int $id   Attachment ID.
 * @param int $term Folder ID.
 * @return bool|\WP_Error Whether the file was put into the folder now (false: it was there already).
 */
function server_put( $id, $term ) {
	if ( in_array( (int) $term, folders_saved( (int) $id ), true ) ) {
		return false;
	}
	$res = wp_add_object_terms( (int) $id, array( (int) $term ), TAX );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	if ( ! in_array( (int) $term, folders_saved( (int) $id ), true ) ) {
		return new \WP_Error( 'shelfwright_save', __( 'The folder could not be saved.', 'shelfwright-media-library-folders-categories' ) );
	}
	return true;
}

/**
 * The file system as WordPress writes to it (a copy never overwrites).
 *
 * @return \WP_Filesystem_Base|\WP_Error
 */
function server_fs() {
	global $wp_filesystem;
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( ! WP_Filesystem() || ! $wp_filesystem ) {
		return new \WP_Error( 'shelfwright_server_fs', __( 'WordPress cannot write files on this server without FTP details, so files outside the uploads folder cannot be copied in.', 'shelfwright-media-library-folders-categories' ) );
	}
	return $wp_filesystem;
}

/**
 * Copy a file from an allowed folder outside the uploads folder into uploads/server-import, keeping the
 * folder structure. An existing file is never overwritten (the name gets a number), and the original stays
 * where it is.
 *
 * @param string $real Real path of the source file.
 * @param string $root Root id.
 * @param string $rel  Path of the file relative to the root.
 * @return string|\WP_Error Path of the copy relative to the uploads folder.
 */
function server_copy_in( $real, $root, $rel ) {
	$up = wp_get_upload_dir();
	if ( ! empty( $up['error'] ) ) {
		return new \WP_Error( 'shelfwright_server_copy', __( 'The uploads folder is not available.', 'shelfwright-media-library-folders-categories' ) );
	}
	$fs = server_fs();
	if ( is_wp_error( $fs ) ) {
		return $fs;
	}
	$sub = array( 'server-import', $root );
	$dir = dirname( $rel );
	foreach ( '.' === $dir ? array() : explode( '/', $dir ) as $segment ) {
		$clean = sanitize_file_name( $segment );
		$sub[] = '' === $clean ? 'folder' : $clean;
	}
	$to_dir = $up['basedir'] . '/' . implode( '/', $sub );
	if ( ! wp_mkdir_p( $to_dir ) || ! is_dir( $to_dir ) ) {
		return new \WP_Error( 'shelfwright_server_copy', __( 'The folder for the copy could not be created in the uploads folder.', 'shelfwright-media-library-folders-categories' ) );
	}
	$name = wp_unique_filename( $to_dir, sanitize_file_name( wp_basename( $rel ) ) );
	$to   = $to_dir . '/' . $name;
	if ( ! $fs->copy( $real, $to, false, FS_CHMOD_FILE ) || ! is_file( $to ) || filesize( $to ) !== filesize( $real ) ) {
		if ( is_file( $to ) ) {
			$fs->delete( $to );
		}
		return new \WP_Error( 'shelfwright_server_copy', __( 'The file could not be copied into the uploads folder.', 'shelfwright-media-library-folders-categories' ) );
	}
	return implode( '/', $sub ) . '/' . $name;
}

/**
 * Register a file that is inside the uploads folder as a Media Library file, where it is.
 *
 * @param string      $rel    Path relative to the uploads folder.
 * @param string      $type   MIME type.
 * @param int         $user   Author.
 * @param string|null $origin Where the file was copied from, or null when it was not copied.
 * @return int|\WP_Error Attachment ID.
 */
function server_register( $rel, $type, $user, $origin ) {
	$up   = wp_get_upload_dir();
	// The path is written together with the row (not after it), so an attachment is never left without its file.
	$meta = array(
		'_wp_attached_file' => $rel,
		SERVER_PENDING     => 1,
	);
	if ( null !== $origin ) {
		$meta[ SERVER_ORIGIN ] = $origin;
	}
	server_importing( 1 );
	try {
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $type,
				'post_title'     => preg_replace( '/\.[^.]+$/', '', wp_basename( $rel ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_author'    => (int) $user,
				'guid'           => $up['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) ),
				'meta_input'     => $meta,
			),
			$up['basedir'] . '/' . $rel,
			0,
			true
		);
	} finally {
		server_importing( -1 );
	}
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	if ( get_post_meta( (int) $id, '_wp_attached_file', true ) !== $rel || ! metadata_exists( 'post', (int) $id, SERVER_PENDING ) ) {
		// Not stored completely: take the half-made file out of the library, and never touch the file on disk
		// (deleting an attachment normally deletes its file).
		add_filter( 'wp_delete_file', '__return_empty_string', 999 );
		wp_delete_post( (int) $id, true );
		remove_filter( 'wp_delete_file', '__return_empty_string', 999 );
		return new \WP_Error( 'shelfwright_server_register', __( 'The file could not be added to the Media Library.', 'shelfwright-media-library-folders-categories' ) );
	}
	return (int) $id;
}

/**
 * Record a failure of a file's import: the text is stored once, and the number points at it.
 *
 * @param array<string, mixed> $job   Job, updated.
 * @param \WP_Error|string     $error Error.
 * @return int
 */
function server_message( &$job, $error ) {
	return import_message( $job, is_wp_error( $error ) ? $error->get_error_message() : (string) $error );
}

/**
 * Import one file of a folder, or put an existing one into the folder: register it, put it into the
 * Shelfwright folder of its server folder and read that back. A file that is registered but cannot be put
 * into its folder is kept for the retry; a file that cannot be registered is kept as a failed file.
 *
 * @param array<string, mixed>                                                        $job  Job, updated.
 * @param array{root:array{id:string,label:string,path:string},rel:string,abs:string} $dir  Folder.
 * @param array<string, mixed>                                                        $file One entry of server_classify().
 * @return void
 */
function server_import_file( &$job, $dir, $file ) {
	$id = (int) ( $file['id'] ?? 0 );
	if ( 'new' === $file['status'] ) {
		$real = is_link( $file['abs'] ) ? false : server_real( $file['abs'] );
		if ( $real !== $file['real'] || ! is_file( $real ) || ! server_under( $real, $dir['root']['path'] ) ) {
			$job['failed_files'][ $file['rel'] ] = server_message( $job, __( 'The file changed while it was being imported and is no longer inside the allowed folder.', 'shelfwright-media-library-folders-categories' ) );
			return;
		}
		$origin = null;
		$where  = $file['uploads'];
		if ( false === $where ) {
			if ( empty( $job['options']['copy'] ) ) {
				$job['skips']['outside'] = ( $job['skips']['outside'] ?? 0 ) + 1;
				return;
			}
			$origin = $job['root'] . ':' . $file['rel'];
			$where  = server_copy_in( $real, $job['root'], $file['rel'] );
			if ( is_wp_error( $where ) ) {
				$job['failed_files'][ $file['rel'] ] = server_message( $job, $where );
				return;
			}
			++$job['counts']['copied'];
		}
		$id = server_register( $where, $file['type'], (int) $job['user'], $origin );
		if ( is_wp_error( $id ) ) {
			$job['failed_files'][ $file['rel'] ] = server_message( $job, $id );
			return;
		}
		++$job['counts']['registered'];
	} elseif ( 'resume' === $file['status'] ) {
		// Added by a step that ended before its progress was saved: counted now, and put into its folder below.
		++$job['counts']['registered'];
	}
	$term = server_folder_for( $job, $dir['rel'] );
	$put  = is_wp_error( $term ) ? $term : server_put( $id, $term );
	if ( is_wp_error( $put ) ) {
		$job['retry'][ $id ]  = $dir['rel'];
		$job['errors'][ $id ] = server_message( $job, is_wp_error( $term ) ? __( 'Its folder could not be created.', 'shelfwright-media-library-folders-categories' ) : $put );
		return;
	}
	if ( true === $put && 'existing' === $file['status'] ) {
		++$job['counts']['filed'];
	}
}

/**
 * The step that imports: one batch of files, registered where they are (or copied in when the administrator
 * chose that) and put into their folders.
 *
 * @param array<string, mixed> $job Job, updated.
 * @return void
 */
function server_import_step( &$job ) {
	wp_defer_term_counting( true );
	$done = server_walk(
		$job,
		SERVER_FILES_PER_STEP,
		function ( $dir, $list, $names ) use ( &$job ) {
			foreach ( server_classify( $dir, $names, $list['set'] ) as $f ) {
				++$job['entries'];
				if ( 'new' === $f['status'] || 'resume' === $f['status'] || ( 'existing' === $f['status'] && ! empty( $job['options']['existing'] ) ) ) {
					server_import_file( $job, $dir, $f );
					continue;
				}
				if ( 'unsupported' === $f['status'] ) {
					if ( ! isset( $job['skips']['unsupported'] ) ) {
						$job['skips']['unsupported'] = array();
					}
					server_count_ext( $job['skips']['unsupported'], $f['ext'] );
					continue;
				}
				$key                  = in_array( $f['status'], array( 'existing', 'generated' ), true ) ? $f['status'] : 'unreadable';
				$job['skips'][ $key ] = ( $job['skips'][ $key ] ?? 0 ) + 1;
			}
		}
	);
	wp_defer_term_counting( false );
	if ( $done ) {
		$job['phase'] = 'meta';
	}
}

/**
 * The step that retries folder writes: files that were registered but could not be put into their folder.
 * A batch in file ID order from where the last one stopped; a file that fails again stays in the list.
 *
 * @param array<string, mixed> $job Job, updated.
 * @return void
 */
function server_assign_step( &$job ) {
	$ids = array_map( 'intval', array_keys( $job['retry'] ) );
	sort( $ids, SORT_NUMERIC );
	$queue = array();
	foreach ( $ids as $id ) {
		if ( $id > (int) $job['retry_pos'] ) {
			$queue[] = $id;
			if ( count( $queue ) >= SERVER_FILES_PER_STEP ) {
				break;
			}
		}
	}
	wp_defer_term_counting( true );
	foreach ( $queue as $id ) {
		if ( 'attachment' !== get_post_type( $id ) ) {
			// Deleted since: there is nothing left to put anywhere.
			unset( $job['retry'][ $id ], $job['errors'][ $id ] );
			continue;
		}
		$term = server_folder_for( $job, (string) $job['retry'][ $id ] );
		$put  = is_wp_error( $term ) ? $term : server_put( $id, $term );
		if ( is_wp_error( $put ) ) {
			$job['errors'][ $id ] = server_message( $job, is_wp_error( $term ) ? __( 'Its folder could not be created.', 'shelfwright-media-library-folders-categories' ) : $put );
		} else {
			unset( $job['retry'][ $id ], $job['errors'][ $id ] );
			if ( true === $put ) {
				++$job['counts']['filed'];
			}
		}
	}
	wp_defer_term_counting( false );
	if ( count( $queue ) >= SERVER_FILES_PER_STEP ) {
		$job['retry_pos'] = max( $queue );
	} else {
		$job['retry_pos'] = 0;
		$job['phase']     = 'import';
		$job['walk']      = array(
			'stack' => array( $job['path'] ),
			'cur'   => null,
		);
		$job['entries']   = 0;
		$job['skips']     = array();
		$job['scan']      = server_scan_zero();
	}
}

/**
 * How many registered files still wait for their thumbnails and metadata.
 *
 * @return int
 */
function server_meta_left() {
	$q = new \WP_Query(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => 1,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the files of this import wait under one key.
			'meta_key'               => SERVER_PENDING,
		)
	);
	return (int) $q->found_posts;
}

/**
 * The step that makes thumbnails and metadata for a few registered files. A file is done when its metadata is
 * saved and its marker removed; one that cannot be processed is kept as a failure and its marker removed, so a
 * step always moves forward (or stops with an error). WordPress does not scale or rotate the originals here:
 * the files stay as they are.
 *
 * @param array<string, mixed> $job Job, updated.
 * @return true|\WP_Error
 */
function server_meta_step( &$job ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$q    = new \WP_Query(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => SERVER_META_PER_STEP,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the files of this import wait under one key.
			'meta_key'               => SERVER_PENDING,
		)
	);
	$end  = microtime( true ) + SERVER_STEP_SECONDS;
	add_filter( 'big_image_size_threshold', '__return_false' );
	add_filter( 'wp_image_maybe_exif_rotate', '__return_zero' );
	try {
		foreach ( $q->posts as $i => $id ) {
			if ( $i > 0 && microtime( true ) > $end ) {
				break;
			}
			$id   = (int) $id;
			$file = get_attached_file( $id );
			$fail = '';
			if ( ! $file || ! is_readable( $file ) ) {
				$fail = __( 'The file cannot be read.', 'shelfwright-media-library-folders-categories' );
			} else {
				$meta = wp_generate_attachment_metadata( $id, $file );
				if ( ! is_array( $meta ) ) {
					$fail = __( 'Thumbnails and metadata could not be made.', 'shelfwright-media-library-folders-categories' );
				} elseif ( 0 === strpos( (string) get_post_mime_type( $id ), 'image/' ) && empty( $meta['width'] ) ) {
					$fail = __( 'The image could not be read. It may be damaged.', 'shelfwright-media-library-folders-categories' );
				} elseif ( $meta ) {
					wp_update_attachment_metadata( $id, $meta );
					$back = wp_get_attachment_metadata( $id, true );
					if ( ! is_array( $back ) || ( $back['file'] ?? '' ) !== ( $meta['file'] ?? '' ) ) {
						$fail = __( 'The thumbnails and metadata could not be saved.', 'shelfwright-media-library-folders-categories' );
					}
				}
			}
			if ( '' !== $fail ) {
				$job['failed_meta'][ $id ] = import_message( $job, $fail );
			}
			delete_post_meta( $id, SERVER_PENDING );
			if ( metadata_exists( 'post', $id, SERVER_PENDING ) ) {
				// The marker stays, so the same file would come up again: stop here instead of going round.
				return new \WP_Error( 'shelfwright_server_save', __( 'The database did not accept the change, so the import stopped. Nothing was lost; click Continue to try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
			}
		}
	} finally {
		remove_filter( 'big_image_size_threshold', '__return_false' );
		remove_filter( 'wp_image_maybe_exif_rotate', '__return_zero' );
	}
	return true;
}

/* ---------- running a step ---------- */

/**
 * One step of an import. Steps run one at a time (a second tab, or an import in the background, waits). The position
 * is saved after every step, so the import can be stopped at any point and continued later, from any browser.
 *
 * Modes: "scan" counts, "run" imports (counting must be done) and keeps going through folders, folder
 * retries and thumbnails, "retry" starts another pass over what failed, "finish" ends the import without
 * what is left in the failure list.
 *
 * @param string               $mode    scan, run, retry or finish.
 * @param string               $slot    Where the job is kept.
 * @param array<string, mixed> $options Options for the step that starts importing.
 * @return array<string, mixed>|\WP_Error The summary after the step.
 */
function server_step( $mode, $slot = 'main', $options = array() ) {
	$res = with_lock(
		'server_import',
		0,
		300,
		function () use ( $mode, $slot, $options ) {
			return server_step_locked( $mode, $slot, $options );
		}
	);
	if ( is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code() ) {
		return new \WP_Error( 'shelfwright_server_busy', __( 'An import is already running (in another tab, or started by someone else). Wait a moment, then click Continue.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
	}
	return $res;
}

/**
 * The work of server_step(), run while the lock is held.
 *
 * @param string               $mode    scan, run, retry or finish.
 * @param string               $slot    Slot.
 * @param array<string, mixed> $options Options for the step that starts importing.
 * @return array<string, mixed>|\WP_Error
 */
function server_step_locked( $mode, $slot, $options ) {
	$job = server_job_get( $slot );
	if ( ! $job ) {
		return new \WP_Error( 'shelfwright_server_none', __( 'There is no import to continue. Choose a folder first.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	if ( ! empty( $job['finished'] ) ) {
		return server_summary( $job ) + array( 'already' => true );
	}
	$phase = $job['phase'];
	if ( 'scan' === $mode ) {
		if ( 'scan' === $phase ) {
			server_scan_step( $job );
		}
	} elseif ( 'finish' === $mode ) {
		if ( 'meta' !== $phase || server_meta_left() || $job['retry_pos'] ) {
			return new \WP_Error( 'shelfwright_server_state', __( 'This import is not at the end yet. Click Continue to go on with it.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
		}
		$job['left_out'] = count( $job['failed_files'] ) + count( $job['retry'] ) + count( $job['failed_meta'] );
		$closed          = server_close( $job );
		if ( is_wp_error( $closed ) ) {
			return $closed;
		}
	} elseif ( 'retry' === $mode ) {
		if ( 'meta' !== $phase || server_meta_left() ) {
			return new \WP_Error( 'shelfwright_server_state', __( 'This import is not at the end yet. Click Continue to go on with it.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
		}
		// Files that could not be registered are found again by the walk; folder writes and thumbnails are redone.
		$job['failed_files'] = array();
		foreach ( array_keys( $job['failed_meta'] ) as $id ) {
			update_post_meta( (int) $id, SERVER_PENDING, 1 );
		}
		$job['failed_meta'] = array();
		$job['retry_pos']   = 0;
		$job['phase']       = $job['retry'] ? 'assign' : 'import';
		$job['walk']        = array(
			'stack' => array( $job['path'] ),
			'cur'   => null,
		);
		$job['entries']     = 0;
		$job['skips']       = array();
		$job['scan']        = server_scan_zero();
		++$job['passes'];
	} else {
		if ( 'ready' === $phase ) {
			$begun = server_job_begin( $job, $options );
			if ( is_wp_error( $begun ) ) {
				return $begun;
			}
			$phase = $job['phase'];
		}
		if ( 'scan' === $phase ) {
			return new \WP_Error( 'shelfwright_server_state', __( 'The folder has not been counted yet.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
		}
		if ( 'import' === $phase ) {
			server_import_step( $job );
		} elseif ( 'assign' === $phase ) {
			server_assign_step( $job );
		} elseif ( 'meta' === $phase ) {
			$made = server_meta_step( $job );
			if ( is_wp_error( $made ) ) {
				server_store( server_slot_key( $slot ), $job );
				return $made;
			}
			if ( ! server_meta_left() && ! $job['failed_files'] && ! $job['retry'] && ! $job['failed_meta'] ) {
				$closed = server_close( $job );
				if ( is_wp_error( $closed ) ) {
					return $closed;
				}
			}
		}
	}
	$saved = server_store( server_slot_key( $slot ), $job );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	if ( 'main' === $slot ) {
		delete_transient( 'shelfwright_sources' );
	}
	return server_summary( $job );
}

/**
 * End an import: write down where it was imported from and which folders it made (so a second run, or an
 * import in the background, finds them), recount the folders and mark the job finished.
 *
 * @param array<string, mixed> $job Job, updated.
 * @return true|\WP_Error
 */
function server_close( &$job ) {
	$sources = server_sources();
	$key     = $job['root'] . ':' . $job['path'];
	$sources[ $key ] = array(
		'root'   => $job['root'],
		'path'   => $job['path'],
		'name'   => $job['name'],
		'parent' => (int) $job['options']['parent'],
		'copy'   => ! empty( $job['options']['copy'] ),
		'terms'  => $job['terms'],
		'runs'   => (int) ( $sources[ $key ]['runs'] ?? 0 ) + 1,
		'last'   => array(
			'time'       => time(),
			'registered' => (int) $job['counts']['registered'],
			'created'    => (int) $job['counts']['created'],
			'filed'      => (int) $job['counts']['filed'],
			'copied'     => (int) $job['counts']['copied'],
			'left_out'   => (int) $job['left_out'],
		),
	);
	$saved = server_store( SERVER_SOURCES, $sources );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$job['finished'] = true;
	$job['phase']    = 'done';
	recount();
	return true;
}

/**
 * Where an import stands, for the screen: counts, progress and the failures that are kept.
 *
 * @param array<string, mixed> $job Job.
 * @return array<string, mixed>
 */
function server_summary( $job ) {
	$phase  = $job['phase'];
	$left   = in_array( $phase, array( 'import', 'assign', 'meta' ), true ) ? server_meta_left() : 0;
	$failed = array(
		'files'  => count( $job['failed_files'] ),
		'folder' => count( $job['retry'] ),
		'meta'   => count( $job['failed_meta'] ),
	);
	$at_end = 'meta' === $phase && ! $left && ! $job['finished'];
	return array(
		'id'         => $job['id'],
		'root'       => $job['root'],
		'path'       => $job['path'],
		'name'       => $job['name'],
		'label'      => $job['label'],
		'phase'      => $phase,
		'options'    => $job['options'],
		'scan'       => $job['scan'],
		'preview'    => $job['preview'],
		'entries'    => (int) $job['entries'],
		'passes'     => (int) $job['passes'],
		'skips'      => (object) $job['skips'],
		'counts'     => $job['counts'],
		'meta_left'  => $left,
		'failed'     => $failed,
		'incomplete' => $at_end && array_sum( $failed ) > 0,
		'done'       => (bool) $job['finished'],
		'left_out'   => (int) $job['left_out'],
		'failures'   => $at_end ? server_failures( $job, 0, SERVER_FAILURE_DETAILS ) : array(),
		'started'    => (int) $job['started'],
	);
}

/**
 * The files and folders an import could not finish, by name: files that could not be added, files that could
 * not be put into their folder, files without thumbnails.
 *
 * @param array<string, mixed> $job    Job.
 * @param int                  $offset Failures to skip.
 * @param int                  $limit  Failures to describe.
 * @return array<int, array{type:string,id:int,title:string,folder:string,error:string}>
 */
function server_failures( $job, $offset, $limit ) {
	$text = function ( $i ) use ( $job ) {
		return null === $i ? '' : (string) ( $job['messages'][ (int) $i ] ?? '' );
	};
	$all  = array();
	foreach ( $job['failed_files'] as $rel => $i ) {
		$all[] = array( 'file', (string) $rel, $i );
	}
	foreach ( $job['retry'] as $id => $dir ) {
		$all[] = array( 'folder', (int) $id, $job['errors'][ $id ] ?? null );
	}
	foreach ( $job['failed_meta'] as $id => $i ) {
		$all[] = array( 'meta', (int) $id, $i );
	}
	$out = array();
	foreach ( array_slice( $all, $offset, $limit ) as $x ) {
		if ( 'file' === $x[0] ) {
			$out[] = array(
				'type'   => 'file',
				'id'     => 0,
				'title'  => $x[1],
				'folder' => '',
				'error'  => $text( $x[2] ),
			);
			continue;
		}
		$out[] = array(
			'type'   => $x[0],
			'id'     => $x[1],
			'title'  => file_title( $x[1] ),
			'folder' => 'folder' === $x[0] ? (string) ( $job['retry'][ $x[1] ] ?? '' ) : '',
			'error'  => $text( $x[2] ),
		);
	}
	return $out;
}

/* ---------- REST ---------- */

/**
 * What the screen needs to start: the folders it may read, the import in progress and the folders imported
 * before.
 *
 * @return array<string, mixed>
 */
function server_overview() {
	$roots = server_roots();
	$job   = server_job_get();
	$list  = array();
	foreach ( server_sources() as $key => $s ) {
		$row    = array(
			'key'       => (string) $key,
			'root'      => $s['root'],
			'path'      => $s['path'],
			'name'      => $s['name'],
			'available' => isset( $roots[ $s['root'] ] ) && ! is_wp_error( server_resolve( $s['root'], $s['path'] ) ),
			'runs'      => (int) $s['runs'],
			'last'      => $s['last'],
		);
		/**
		 * Filters what the screen shows about an imported folder.
		 *
		 * @param array<string, mixed> $row Row.
		 * @param string               $key Source key ("root:path").
		 */
		$list[] = apply_filters( 'shelfwright_server_source_row', $row, (string) $key );
	}
	return array(
		'roots'   => array_values( $roots ),
		'job'     => $job ? server_summary( $job ) : null,
		'sources' => $list,
		'folders' => tree_options(),
	);
}

/**
 * Start counting a folder: a new job, unless an import of another folder is half done.
 *
 * @param string $root_id Root id.
 * @param string $rel     Relative path.
 * @return array<string, mixed>|\WP_Error
 */
function server_start( $root_id, $rel ) {
	$res = with_lock(
		'server_import',
		0,
		300,
		function () use ( $root_id, $rel ) {
			$old = server_job_get();
			if ( $old && empty( $old['finished'] ) && in_array( $old['phase'], array( 'import', 'assign', 'meta' ), true ) ) {
				return new \WP_Error( 'shelfwright_server_unfinished', __( 'An import is not finished yet. Continue it, or discard it, before you start another.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
			}
			$job = server_job_new( $root_id, $rel, get_current_user_id() );
			if ( is_wp_error( $job ) ) {
				return $job;
			}
			$saved = server_store( SERVER_JOB, $job );
			return is_wp_error( $saved ) ? $saved : server_summary( $job );
		}
	);
	if ( is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code() ) {
		return new \WP_Error( 'shelfwright_server_busy', __( 'An import is already running (in another tab, or started by someone else). Wait a moment, then try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
	}
	return $res;
}

/**
 * Throw away the import in progress. Files already imported stay in the Media Library and in their folders.
 *
 * @return true|\WP_Error
 */
function server_discard() {
	$res = with_lock(
		'server_import',
		0,
		300,
		function () {
			delete_option( SERVER_JOB );
			return false === get_option( SERVER_JOB ) ? true : new \WP_Error( 'shelfwright_server_save', __( 'The import could not be discarded.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
		}
	);
	if ( is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code() ) {
		return new \WP_Error( 'shelfwright_server_busy', __( 'An import is running right now. Wait a moment, then try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
	}
	return $res;
}

add_action(
	'rest_api_init',
	function () {
		$can   = function () {
			return current_user_can( 'manage_options' );
		};
		$root  = array(
			'type'     => 'string',
			'required' => true,
		);
		$path  = array(
			'type'    => 'string',
			'default' => '',
		);
		register_rest_route(
			REST_NS,
			'/server',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					return rest_ensure_response( server_overview() );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			REST_NS,
			'/server/browse',
			array(
				'methods'             => 'GET',
				'callback'            => function ( $req ) {
					$dir = server_resolve( (string) $req['root'], (string) $req['path'] );
					if ( is_wp_error( $dir ) ) {
						return $dir;
					}
					$list = server_list( $dir['abs'] );
					if ( is_wp_error( $list ) ) {
						return $list;
					}
					$per = SERVER_BROWSE_PER_PAGE;
					return rest_ensure_response(
						array(
							'path'  => $dir['rel'],
							'total' => count( $list['dirs'] ),
							'files' => count( $list['files'] ),
							'dirs'  => array_slice( $list['dirs'], ( (int) $req['page'] - 1 ) * $per, $per ),
							'per'   => $per,
						)
					);
				},
				'permission_callback' => $can,
				'args'                => array(
					'root' => $root,
					'path' => $path,
					'page' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/server/job',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => function ( $req ) {
						$res = server_start( (string) $req['root'], (string) $req['path'] );
						return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
					},
					'permission_callback' => $can,
					'args'                => array(
						'root' => $root,
						'path' => $path,
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => function () {
						$res = server_discard();
						return is_wp_error( $res ) ? $res : rest_ensure_response( array( 'discarded' => true ) );
					},
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/server/step',
			array(
				'methods'             => 'POST',
				'callback'            => function ( $req ) {
					$res = server_step(
						(string) $req['mode'],
						'main',
						array(
							'parent'   => (int) $req['parent'],
							'copy'     => (bool) $req['copy'],
							'existing' => (bool) $req['existing'],
						)
					);
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
				'permission_callback' => $can,
				'args'                => array(
					'mode'     => array(
						'type'    => 'string',
						'enum'    => array( 'scan', 'run', 'retry', 'finish' ),
						'default' => 'run',
					),
					'parent'   => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'copy'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'existing' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/server/failures',
			array(
				'methods'             => 'GET',
				'callback'            => function ( $req ) {
					$job = server_job_get();
					if ( ! $job ) {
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
							'total' => count( $job['failed_files'] ) + count( $job['retry'] ) + count( $job['failed_meta'] ),
							'items' => server_failures( $job, ( (int) $req['page'] - 1 ) * $per, $per ),
						)
					);
				},
				'permission_callback' => $can,
				'args'                => array(
					'page' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
				),
			)
		);
	}
);

/* ---------- the screen ---------- */

add_action(
	'admin_menu',
	function () {
		add_submenu_page(
			'upload.php',
			__( 'Import from server', 'shelfwright-media-library-folders-categories' ),
			__( 'Import from server', 'shelfwright-media-library-folders-categories' ),
			'manage_options',
			'shelfwright-server-import',
			__NAMESPACE__ . '\\server_page'
		);
	}
);

/**
 * Media → Import from server: the page the script draws into.
 */
function server_page() {
	echo '<div class="wrap shelfwright-server">';
	echo '<h1>' . esc_html__( 'Import from server', 'shelfwright-media-library-folders-categories' ) . '</h1>';
	echo '<div id="shelfwright-server-app"><noscript>' . esc_html__( 'This page needs JavaScript.', 'shelfwright-media-library-folders-categories' ) . '</noscript></div>';
	/**
	 * Runs at the end of the Import from server page, for add-ons.
	 */
	do_action( 'shelfwright_server_page' );
	echo '</div>';
}

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( 'media_page_shelfwright-server-import' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'shelfwright-server', SHELFWRIGHT_URL . 'assets/server-import.css', array(), SHELFWRIGHT_VERSION . '.' . filemtime( SHELFWRIGHT_DIR . 'assets/server-import.css' ) );
		wp_enqueue_script( 'shelfwright-server', SHELFWRIGHT_URL . 'assets/server-import.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-hooks' ), SHELFWRIGHT_VERSION . '.' . filemtime( SHELFWRIGHT_DIR . 'assets/server-import.js' ), true );
		wp_set_script_translations( 'shelfwright-server', 'shelfwright-media-library-folders-categories' );
		wp_add_inline_script(
			'shelfwright-server',
			'window.shelfwrightServer = ' . wp_json_encode(
				array(
					'libraryUrl' => admin_url( 'upload.php' ),
					'perPage'    => SERVER_BROWSE_PER_PAGE,
				)
			) . ';',
			'before'
		);
		do_action( 'shelfwright_server_enqueue' );
	}
);
