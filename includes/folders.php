<?php
/**
 * Folders: the media_category taxonomy on attachments, the same one Enhanced Media Library uses,
 * so existing categories show up as folders without any import.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

const TAX       = 'media_category';
const ORDER_KEY = 'shelfwright_order';

/**
 * Cut a folder name to a number of characters without breaking a multibyte character.
 * Uses mbstring when the server has it, and a UTF-8 regular expression when it does not,
 * so folder names in any language work either way.
 *
 * @param string $text  Text.
 * @param int    $limit Characters.
 * @return string
 */
function cut( $text, $limit ) {
	$text = (string) $text;
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $text, 0, $limit, 'UTF-8' );
	}
	if ( preg_match( '/^.{0,' . (int) $limit . '}/us', $text, $m ) ) {
		return $m[0];
	}
	// Not valid UTF-8: fall back to bytes, then drop any half character at the end.
	return wp_check_invalid_utf8( substr( $text, 0, $limit ), true );
}

/**
 * Register the folder taxonomy (or attach an existing one to media).
 */
function register() {
	if ( taxonomy_exists( TAX ) ) {
		// Another plugin (Enhanced Media Library) already registered it; just make sure media use it.
		register_taxonomy_for_object_type( TAX, 'attachment' );
		return;
	}
	register_taxonomy(
		TAX,
		'attachment',
		array(
			'labels'                => array(
				'name'              => __( 'Folders', 'shelfwright-media-library-folders-categories' ),
				'singular_name'     => __( 'Folder', 'shelfwright-media-library-folders-categories' ),
				'menu_name'         => __( 'Folders', 'shelfwright-media-library-folders-categories' ),
				'search_items'      => __( 'Search folders', 'shelfwright-media-library-folders-categories' ),
				'all_items'         => __( 'All folders', 'shelfwright-media-library-folders-categories' ),
				'parent_item'       => __( 'Parent folder', 'shelfwright-media-library-folders-categories' ),
				'parent_item_colon' => __( 'Parent folder:', 'shelfwright-media-library-folders-categories' ),
				'edit_item'         => __( 'Edit folder', 'shelfwright-media-library-folders-categories' ),
				'view_item'         => __( 'View folder', 'shelfwright-media-library-folders-categories' ),
				'update_item'       => __( 'Update folder', 'shelfwright-media-library-folders-categories' ),
				'add_new_item'      => __( 'Add new folder', 'shelfwright-media-library-folders-categories' ),
				'new_item_name'     => __( 'New folder name', 'shelfwright-media-library-folders-categories' ),
				'not_found'         => __( 'No folders found.', 'shelfwright-media-library-folders-categories' ),
				'back_to_items'     => __( '← Go to folders', 'shelfwright-media-library-folders-categories' ),
			),
			'description'           => __( 'Folders for the Media Library.', 'shelfwright-media-library-folders-categories' ),
			'hierarchical'          => true,
			'public'                => (bool) settings()['archives'],
			'publicly_queryable'    => (bool) settings()['archives'],
			'show_ui'               => true,
			'show_in_menu'          => true,
			'show_in_nav_menus'     => false,
			'show_in_rest'          => true,
			'show_admin_column'     => true,
			'show_tagcloud'         => false,
			// No core Folders box on Media → Edit: it posts the whole list and would take away folders given
			// elsewhere. The folder boxes there are Shelfwright's own field, which saves only what changed.
			'meta_box_cb'           => false,
			'query_var'             => TAX,
			'rewrite'               => settings()['archives'] ? array( 'slug' => archive_slug(), 'hierarchical' => true ) : false,
			'update_count_callback' => '_update_generic_term_count',
			'capabilities'          => array(
				'manage_terms' => 'upload_files',
				'edit_terms'   => 'upload_files',
				'delete_terms' => 'edit_others_posts',
				'assign_terms' => 'upload_files',
			),
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\\register', 20 );

/**
 * Whether Enhanced Media Library is running (then it registers the taxonomies itself).
 *
 * @return bool
 */
function eml_active() {
	return defined( 'EML_VERSION' ) || function_exists( 'wpuxss_eml_on_init' );
}

/**
 * Enhanced Media Library's taxonomy settings, kept in the database after it is deactivated.
 *
 * @return array<string, array<string, mixed>>
 */
function eml_taxonomies() {
	$o = get_option( 'wpuxss_eml_taxonomies', array() );
	return is_array( $o ) ? $o : array();
}

/**
 * The URL slug of folder pages: Enhanced Media Library's, so old links keep working, or "media-folder".
 *
 * @return string
 */
function archive_slug() {
	$eml  = eml_taxonomies();
	$slug = $eml[ TAX ]['rewrite']['slug'] ?? '';
	return '' !== $slug ? sanitize_title( $slug ) : 'media-folder';
}

/**
 * Sites that used Enhanced Media Library may have more media taxonomies than media_category, and may have
 * put existing taxonomies (like Categories) on media. Register and attach them the same way, so nothing
 * disappears when EML is deactivated.
 */
function register_eml_taxonomies() {
	if ( eml_active() ) {
		return;
	}
	$archives = (bool) settings()['archives'];
	foreach ( eml_taxonomies() as $slug => $p ) {
		$slug = sanitize_key( (string) $slug );
		if ( '' === $slug || TAX === $slug || ! is_array( $p ) ) {
			continue;
		}
		if ( ! empty( $p['eml_media'] ) ) {
			if ( taxonomy_exists( $slug ) || empty( $p['labels']['name'] ) || empty( $p['labels']['singular_name'] ) ) {
				continue;
			}
			register_taxonomy(
				$slug,
				'attachment',
				array(
					'labels'                => array_map( 'sanitize_text_field', array_filter( (array) $p['labels'], 'is_string' ) ),
					'hierarchical'          => ! empty( $p['hierarchical'] ),
					'public'                => $archives,
					'publicly_queryable'    => $archives,
					'show_ui'               => true,
					'show_in_menu'          => true,
					'show_in_nav_menus'     => false,
					'show_admin_column'     => ! empty( $p['show_admin_column'] ),
					'show_in_rest'          => true,
					'query_var'             => $slug,
					'rewrite'               => $archives ? array( 'slug' => sanitize_title( $p['rewrite']['slug'] ?? $slug ) ) : false,
					'update_count_callback' => '_update_generic_term_count',
				)
			);
		} elseif ( ! empty( $p['assigned'] ) && taxonomy_exists( $slug ) ) {
			register_taxonomy_for_object_type( $slug, 'attachment' );
		}
	}
}
add_action( 'init', __NAMESPACE__ . '\\register_eml_taxonomies', 21 );

/**
 * Activation: register now (init has already run), keep Enhanced Media Library's choices on the first
 * activation, and recount the folders (EML counted differently, so stored numbers can be off).
 */
function activate() {
	register();
	register_eml_taxonomies();
	if ( false === get_option( OPTION ) ) {
		$lib  = get_option( 'wpuxss_eml_lib_options' );
		$tax  = get_option( 'wpuxss_eml_tax_options' );
		$keep = array();
		if ( is_array( $tax ) && isset( $tax['tax_archives'] ) ) {
			$keep['archives'] = $tax['tax_archives'] ? 1 : 0;
		}
		if ( is_array( $lib ) && isset( $lib['include_children'] ) ) {
			$keep['subfolders'] = $lib['include_children'] ? 1 : 0;
		}
		if ( $keep ) {
			add_option( OPTION, array_merge( settings(), $keep ) );
		}
	}
	recount();
	update_option( 'shelfwright_flush', 1, false );
}
register_activation_hook( SHELFWRIGHT_FILE, __NAMESPACE__ . '\\activate' );

/**
 * Recount the files in every folder.
 */
function recount() {
	$tt = get_terms(
		array(
			'taxonomy'   => TAX,
			'hide_empty' => false,
			'fields'     => 'tt_ids',
		)
	);
	if ( is_array( $tt ) && $tt ) {
		wp_update_term_count_now( array_map( 'intval', $tt ), TAX );
	}
}

/**
 * Folder order: a number in term meta, then the name.
 *
 * @param \WP_Term $t Term.
 * @return int
 */
function order_of( $t ) {
	$o = get_term_meta( $t->term_id, ORDER_KEY, true );
	return '' === $o ? 0 : (int) $o;
}

/**
 * All folders as a flat list, sorted for the tree.
 *
 * @return array<int, array<string, mixed>> id, name, slug, parent, count and order, plus what add-ons add
 *         through the shelfwright_folder_row filter.
 */
function folders() {
	$terms = get_terms(
		array(
			'taxonomy'   => TAX,
			'hide_empty' => false,
		)
	);
	if ( is_wp_error( $terms ) ) {
		return array();
	}
	$out = array();
	foreach ( $terms as $t ) {
		$out[] = array(
			'id'     => (int) $t->term_id,
			'name'   => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ),
			'slug'   => $t->slug,
			'parent' => (int) $t->parent,
			'count'  => (int) $t->count,
			'order'  => order_of( $t ),
		);
	}
	/**
	 * Filters each folder in the tree data, for add-ons that keep more per folder.
	 *
	 * @param array<string, mixed> $row  The folder's data.
	 * @param \WP_Term             $term The folder.
	 */
	foreach ( $terms as $i => $t ) {
		$out[ $i ] = (array) apply_filters( 'shelfwright_folder_row', $out[ $i ], $t );
	}
	usort(
		$out,
		function ( $a, $b ) {
			return array( $a['order'], strtolower( $a['name'] ) ) <=> array( $b['order'], strtolower( $b['name'] ) );
		}
	);
	return $out;
}

/**
 * Number of attachments in the library, and how many are in no folder.
 *
 * @return array{all:int,none:int}
 */
function totals() {
	$all  = new \WP_Query(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		)
	);
	$none = new \WP_Query(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the library filter needs it.
			'tax_query'              => array( none_query() ),
		)
	);
	return array(
		'all'  => (int) $all->found_posts,
		'none' => (int) $none->found_posts,
	);
}

/**
 * Tax query for "in no folder".
 *
 * @return array<string, string>
 */
function none_query() {
	return array(
		'taxonomy' => TAX,
		'operator' => 'NOT EXISTS',
	);
}

/**
 * Tax query for one folder (only files directly in it, like a folder on a disk).
 *
 * @param int  $id       Term ID.
 * @param bool $children Include files in subfolders.
 * @return array<string, mixed>
 */
function folder_query( $id, $children = false ) {
	return array(
		'taxonomy'         => TAX,
		'field'            => 'term_id',
		'terms'            => array( (int) $id ),
		'include_children' => (bool) $children,
	);
}

/**
 * Turn a request value into a folder filter: a term ID, "none" for files in no folder, "missing" for a
 * folder that no longer exists (deleted in another tab), or null for all.
 *
 * @param mixed $value Raw value.
 * @return int|string|null
 */
function parse_folder( $value ) {
	if ( null === $value || '' === $value || 'all' === $value ) {
		return null;
	}
	if ( 'none' === $value || '-1' === (string) $value ) {
		return 'none';
	}
	$id = absint( $value );
	if ( ! $id ) {
		return null;
	}
	// A deleted folder shows nothing, never the whole library under its name.
	return term_exists( $id, TAX ) ? $id : 'missing';
}

/**
 * A folder and, when "Show files in subfolders too" is on, all its subfolders: the files a folder view shows.
 *
 * @param int       $id         Term ID.
 * @param bool|null $subfolders Whether subfolders count (the view the user saw); null = the current setting.
 * @return int[]
 */
function folder_scope( $id, $subfolders = null ) {
	$ids = array( (int) $id );
	if ( $id && ( null === $subfolders ? settings()['subfolders'] : $subfolders ) ) {
		$kids = get_term_children( (int) $id, TAX );
		if ( ! is_wp_error( $kids ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $kids ) );
		}
	}
	return $ids;
}

/**
 * Add a folder filter to WP_Query arguments.
 *
 * @param array<string, mixed> $args   Query args.
 * @param int|string|null      $folder Parsed folder.
 * @return array<string, mixed>
 */
function filter_args( $args, $folder ) {
	if ( null === $folder ) {
		return $args;
	}
	if ( 'missing' === $folder ) {
		$args['post__in'] = array( 0 );
		return $args;
	}
	$tq   = isset( $args['tax_query'] ) && is_array( $args['tax_query'] ) ? $args['tax_query'] : array();
	$tq[] = 'none' === $folder ? none_query() : folder_query( $folder, (bool) settings()['subfolders'] );
	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the library filter needs it.
	$args['tax_query'] = $tq;
	return $args;
}

/**
 * Put files into a folder, move them there, or take them out.
 *
 * A file counts as done only when its folders actually changed; files that were already as asked are
 * counted as unchanged. With "Show files in subfolders too" on, leaving a folder (move or remove) also
 * leaves its subfolders, because the folder view showed those files.
 *
 * @param int[]  $ids    Attachment IDs.
 * @param int    $folder Target folder (0 with "remove" means: out of every folder).
 * @param string $mode   add, move or remove.
 * @param int    $from   For "move": the folder the files are leaving (0 = every other folder).
 * @return array{done:int,unchanged:int,skipped:int,skipped_ids:int[]}|\WP_Error
 */
function assign( $ids, $folder, $mode = 'add', $from = 0, $subfolders = null ) {
	if ( ( $folder && ! term_exists( (int) $folder, TAX ) ) || ( 'move' === $mode && $from && ! term_exists( (int) $from, TAX ) ) ) {
		return new \WP_Error( 'shelfwright_missing', __( 'That folder no longer exists. Reload the folder tree.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	$leave       = 'remove' === $mode ? ( $folder ? folder_scope( $folder, $subfolders ) : array() ) : ( $from ? folder_scope( $from, $subfolders ) : array() );
	$done        = 0;
	$unchanged   = 0;
	$skipped     = 0;
	$skipped_ids = array();
	$failed      = 0;
	$failed_ids  = array();
	$partial_ids = array();
	$titles      = array();
	$ids         = array_values( array_unique( array_map( 'absint', (array) $ids ) ) );
	// One query for the batch's posts and folders, and the folder counts updated once at the end.
	_prime_post_caches( $ids, true, false );
	wp_defer_term_counting( true );
	foreach ( $ids as $id ) {
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			++$skipped;
			$skipped_ids[] = $id;
			continue;
		}
		$current = get_the_terms( $id, TAX );
		$current = is_array( $current ) ? array_map( 'intval', wp_list_pluck( $current, 'term_id' ) ) : array();
		if ( 'remove' === $mode ) {
			$next = $folder ? array_diff( $current, $leave ) : array();
		} elseif ( 'move' === $mode ) {
			$next   = $from ? array_diff( $current, $leave ) : array();
			$next[] = $folder;
		} else {
			$next   = $current;
			$next[] = $folder;
		}
		$next = array_values( array_unique( array_filter( array_map( 'intval', $next ) ) ) );
		sort( $next );
		$before = $current;
		sort( $before );
		if ( $next === $before ) {
			++$unchanged;
			continue;
		}
		// Only the change is written: folders someone else gave the file at the same time stay. The new folders
		// are added first and read back from the database; only when every one of them is really there are the
		// old ones left. A move whose new folder could not be written keeps the file in all its old folders and
		// is reported. wp_remove_object_terms() answers false both for "nothing to remove" and for a failed
		// write, so the removal is read back too.
		$drop = array_values( array_diff( $current, $next ) );
		$add  = array_values( array_diff( $next, $current ) );
		if ( $add ) {
			$set = wp_add_object_terms( $id, $add, TAX );
			if ( is_wp_error( $set ) || array_diff( $add, folders_saved( $id ) ) ) {
				++$failed;
				$failed_ids[]  = $id;
				$titles[ $id ] = file_title( $id );
				continue;
			}
		}
		if ( $drop ) {
			$set = wp_remove_object_terms( $id, $drop, TAX );
			if ( is_wp_error( $set ) || array_intersect( $drop, folders_saved( $id ) ) ) {
				// In the new folder, but still in the old one too: reported as such, not as "not changed".
				$partial_ids[] = $id;
				$titles[ $id ] = file_title( $id );
				continue;
			}
		}
		++$done;
	}
	wp_defer_term_counting( false );
	return array(
		'done'        => $done,
		'unchanged'   => $unchanged,
		'skipped'     => $skipped,
		'skipped_ids' => $skipped_ids,
		// Files the user may change whose folders could not be written: reported apart from permission skips,
		// by name. Partial: added to the new folder, but the old one could not be left.
		'failed'      => $failed,
		'failed_ids'  => $failed_ids,
		'partial_ids' => $partial_ids,
		'titles'      => (object) $titles,
	);
}

/**
 * Add a file to folders and take it out of others, without touching its other folders: each relationship
 * is inserted or deleted on its own, so two changes at the same time (two tabs, automatic sorting) both
 * stay. Folders that no longer exist are left out.
 *
 * @param int   $id     Attachment ID.
 * @param int[] $add    Folders to add.
 * @param int[] $remove Folders to take the file out of.
 * @return true|\WP_Error
 */
function change_folders( $id, $add, $remove ) {
	$remove = array_values( array_filter( array_unique( array_map( 'absint', (array) $remove ) ) ) );
	$add    = array_values( array_filter( array_diff( array_unique( array_map( 'absint', (array) $add ) ), $remove ) ) );
	// A folder to add that no longer exists (deleted in another tab) stops the whole change before anything is
	// removed, so the file never ends up without the folder it was meant to get.
	foreach ( $add as $t ) {
		if ( ! term_exists( $t, TAX ) ) {
			return new \WP_Error( 'shelfwright_missing', __( 'A folder you ticked no longer exists, so nothing was changed. Reload the folder tree.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
		}
	}
	// The new folders first, read back from the database; the old ones are left only when they are all there,
	// so a failed write never leaves the file in neither. wp_remove_object_terms() answers false both for
	// "nothing to remove" and for a failed write, so the removal is read back too.
	$error = new \WP_Error( 'shelfwright_save', __( 'The folders could not be saved. Try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	if ( $add ) {
		$done = wp_add_object_terms( (int) $id, $add, TAX );
		if ( is_wp_error( $done ) || array_diff( $add, folders_saved( (int) $id ) ) ) {
			return $error;
		}
	}
	if ( $remove ) {
		$done = wp_remove_object_terms( (int) $id, $remove, TAX );
		if ( is_wp_error( $done ) || array_intersect( $remove, folders_saved( (int) $id ) ) ) {
			return $error;
		}
	}
	return true;
}

/**
 * Run $fn while holding a named lock, so two requests never do the same work at once. The lock is a row in
 * the options table inserted with INSERT IGNORE: only one request can insert it. A lock older than $stale
 * seconds is left over from a request that died and is taken over.
 *
 * @param string   $name  Lock name (letters, digits, _ and -).
 * @param int      $wait  Seconds to wait for the lock; 0 = give up at once.
 * @param int      $stale Seconds after which a lock counts as abandoned.
 * @param callable $fn    Work to do.
 * @return mixed|\WP_Error What $fn returns, or a WP_Error (code shelfwright_busy) when the lock stayed taken.
 */
function with_lock( $name, $wait, $stale, $fn ) {
	global $wpdb;
	$option = 'shelfwright_lock_' . $name;
	$token  = wp_generate_password( 20, false ) . '|' . time();
	$until  = microtime( true ) + $wait;
	for ( ;; ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic insert is the lock; the options API cannot do that.
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $option, $token ) ) ) {
			break;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the lock row itself, never a cached copy.
		$held = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		$since = (int) substr( strrchr( $held, '|' ), 1 );
		if ( '' !== $held && time() - $since > $stale ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- removes exactly the abandoned lock that was read.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $option, $held ) );
			continue;
		}
		if ( microtime( true ) >= $until ) {
			return new \WP_Error( 'shelfwright_busy', __( 'Another request is doing this right now. Try again in a moment.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
		}
		usleep( 100000 );
	}
	try {
		return $fn();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases only this request's own lock.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $option, $token ) );
	}
}

/**
 * A folder with exactly this name under this parent (other than $except), or 0. Names are compared as the
 * database compares them (normally without case), the same way WordPress refuses a new folder whose name a
 * sibling already has. Slugs are not used: "C++" and "C" share the slug "c" but are different folders.
 *
 * @param string $name   Folder name.
 * @param int    $parent Parent folder (0 = top level).
 * @param int    $except Folder to leave out (the one being renamed or moved).
 * @return int
 */
function sibling_named( $name, $parent, $except = 0 ) {
	$ids = get_terms(
		array(
			'taxonomy'               => TAX,
			'name'                   => (string) $name,
			'parent'                 => (int) $parent,
			'hide_empty'             => false,
			'fields'                 => 'ids',
			'update_term_meta_cache' => false,
		)
	);
	if ( ! is_array( $ids ) ) {
		return 0;
	}
	foreach ( $ids as $id ) {
		if ( (int) $id !== (int) $except ) {
			return (int) $id;
		}
	}
	return 0;
}

/**
 * Folder IDs of one attachment.
 *
 * @param int $id Attachment ID.
 * @return int[]
 */
function folders_of( $id ) {
	$ids = wp_get_object_terms( (int) $id, TAX, array( 'fields' => 'ids' ) );
	return is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
}

/**
 * A file's title for messages (its file name when it has no title).
 *
 * @param int $id Attachment ID.
 * @return string
 */
function file_title( $id ) {
	$title = trim( wp_strip_all_tags( (string) get_post_field( 'post_title', (int) $id, 'raw' ) ) );
	return '' !== $title ? $title : wp_basename( (string) get_attached_file( (int) $id ) );
}

/**
 * The folders a file has according to the database, never a cached copy: used to check a write.
 *
 * @param int $id Attachment ID.
 * @return int[]
 */
function folders_saved( $id ) {
	clean_object_term_cache( (int) $id, 'attachment' );
	return folders_of( (int) $id );
}
