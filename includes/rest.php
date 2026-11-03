<?php
/**
 * REST API for the folder tree: list, create, rename, move, delete, order, and put files into folders.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

const REST_NS = 'shelfwright/v1';
// Most files one /assign request may change. Larger selections are sent in batches by the browser.
const ASSIGN_MAX = 2000;

/**
 * Whether the current user may do something with folders.
 *
 * @param string $cap manage_terms, edit_terms, delete_terms or assign_terms.
 * @return bool
 */
function can( $cap ) {
	$tax = get_taxonomy( TAX );
	return $tax && current_user_can( $tax->cap->$cap );
}

/**
 * Folder list and totals, the payload every change returns.
 *
 * @return array<string, mixed>
 */
function tree_payload() {
	return array(
		'folders' => folders(),
		'totals'  => totals(),
	);
}

add_action(
	'rest_api_init',
	function () {
		$id_arg = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
			),
		);
		register_rest_route(
			REST_NS,
			'/folders',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						return rest_ensure_response( tree_payload() );
					},
					'permission_callback' => function () {
						return current_user_can( 'upload_files' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => __NAMESPACE__ . '\\rest_create',
					'permission_callback' => function () {
						return can( 'edit_terms' );
					},
					'args'                => array(
						'name'   => array(
							'type'     => 'string',
							'required' => true,
						),
						'parent' => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/folders/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => __NAMESPACE__ . '\\rest_update',
					'permission_callback' => function () {
						return can( 'edit_terms' );
					},
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => __NAMESPACE__ . '\\rest_delete',
					'permission_callback' => function () {
						return can( 'delete_terms' );
					},
					'args'                => $id_arg,
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/order',
			array(
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\\rest_order',
				'permission_callback' => function () {
					return can( 'edit_terms' );
				},
				'args'                => array(
					'parent' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'ids'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/assign',
			array(
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\\rest_assign',
				'permission_callback' => function () {
					return can( 'assign_terms' );
				},
				'args'                => array(
					'ids'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
					'folder' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'mode'   => array(
						'type'    => 'string',
						'enum'    => array( 'add', 'move', 'remove' ),
						'default' => 'add',
					),
					'subfolders' => array(
						'type' => 'boolean',
					),
					'from'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			REST_NS,
			'/media/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function ( $req ) {
						return rest_ensure_response( array( 'folders' => folders_of( (int) $req['id'] ) ) );
					},
					'permission_callback' => function ( $req ) {
						return 'attachment' === get_post_type( (int) $req['id'] ) && current_user_can( 'edit_post', (int) $req['id'] );
					},
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'POST',
					'callback'            => __NAMESPACE__ . '\\rest_set_media',
					'permission_callback' => function ( $req ) {
						return 'attachment' === get_post_type( (int) $req['id'] ) && current_user_can( 'edit_post', (int) $req['id'] ) && can( 'assign_terms' );
					},
					// Only changes: there is no "set the whole list", so a request can never take away a folder
					// that someone else gave the file after the request was made.
					'args'                => $id_arg + array(
						'add'    => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => 500,
						),
						'remove' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => 500,
						),
					),
				),
			)
		);
	}
);

/**
 * Clean a folder name.
 *
 * @param mixed $name Raw name.
 * @return string|\WP_Error
 */
function clean_name( $name ) {
	$name = trim( sanitize_text_field( (string) $name ) );
	if ( '' === $name ) {
		return new \WP_Error( 'shelfwright_name', __( 'Give the folder a name.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
	}
	return cut( $name, 190 );
}

/**
 * Whether $parent is $id or one of its subfolders (a folder cannot move into itself).
 *
 * @param int $id     Folder.
 * @param int $parent New parent.
 * @return bool
 */
function is_inside( $id, $parent ) {
	$seen = array();
	while ( $parent ) {
		// A broken parent chain (a loop made outside Shelfwright) cannot make this run forever.
		if ( $parent === $id || isset( $seen[ $parent ] ) ) {
			return $parent === $id;
		}
		$seen[ $parent ] = true;
		$t      = get_term( $parent, TAX );
		$parent = $t && ! is_wp_error( $t ) ? (int) $t->parent : 0;
	}
	return false;
}

/**
 * POST /folders – create a folder.
 *
 * @param \WP_REST_Request $req Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_create( $req ) {
	$name = clean_name( $req['name'] );
	if ( is_wp_error( $name ) ) {
		return $name;
	}
	$parent = (int) $req['parent'];
	if ( $parent && ! term_exists( $parent, TAX ) ) {
		// Never create it at the top level instead: the parent was deleted, perhaps in another tab.
		return new \WP_Error( 'shelfwright_missing', __( 'The parent folder no longer exists. Nothing was created; the folder tree is refreshed.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	// One change to the tree at a time, so two requests cannot both pass the name check.
	$made = with_lock(
		'tree',
		10,
		60,
		function () use ( $name, $parent ) {
			return wp_insert_term( $name, TAX, array( 'parent' => $parent ) );
		}
	);
	if ( is_wp_error( $made ) && 'shelfwright_busy' === $made->get_error_code() ) {
		return $made;
	}
	if ( is_wp_error( $made ) ) {
		$status = 'term_exists' === $made->get_error_code() ? 409 : 400;
		$msg    = 'term_exists' === $made->get_error_code() ? __( 'There is already a folder with that name here.', 'shelfwright-media-library-folders-categories' ) : $made->get_error_message();
		return new \WP_Error( 'shelfwright_create', $msg, array( 'status' => $status ) );
	}
	// New folders go last among their siblings.
	$max = 0;
	foreach ( folders() as $f ) {
		if ( $f['parent'] === $parent ) {
			$max = max( $max, $f['order'] );
		}
	}
	update_term_meta( (int) $made['term_id'], ORDER_KEY, $max + 1 );
	return rest_ensure_response( tree_payload() + array( 'created' => (int) $made['term_id'] ) );
}

/**
 * POST /folders/{id} – rename or move a folder.
 *
 * @param \WP_REST_Request $req Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_update( $req ) {
	$id   = (int) $req['id'];
	$term = get_term( $id, TAX );
	if ( ! $term || is_wp_error( $term ) ) {
		return new \WP_Error( 'shelfwright_missing', __( 'That folder no longer exists.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	$args = array();
	if ( null !== $req['name'] ) {
		$name = clean_name( $req['name'] );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$args['name'] = $name;
	}
	if ( null !== $req['parent'] ) {
		$parent = (int) $req['parent'];
		if ( $parent && ( ! term_exists( $parent, TAX ) || is_inside( $id, $parent ) ) ) {
			return new \WP_Error( 'shelfwright_parent', __( 'A folder cannot be moved into itself or one of its subfolders.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
		}
		$args['parent'] = $parent;
	}
	if ( $args ) {
		$res = with_lock(
			'tree',
			10,
			60,
			function () use ( $id, $term, $args ) {
				// wp_update_term() only refuses a duplicate slug, and a renamed folder keeps its old slug, so two
				// folders with the same name side by side are refused here.
				if ( sibling_named( $args['name'] ?? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ), $args['parent'] ?? (int) $term->parent, $id ) ) {
					return new \WP_Error( 'term_exists', '' );
				}
				$res = wp_update_term( $id, TAX, $args );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				// Read back: a write the database did not take is an error, never a success.
				clean_term_cache( $id, TAX );
				$now = get_term( $id, TAX );
				if ( ! $now || is_wp_error( $now ) || ( isset( $args['name'] ) && html_entity_decode( $now->name, ENT_QUOTES, 'UTF-8' ) !== $args['name'] ) || ( isset( $args['parent'] ) && (int) $now->parent !== (int) $args['parent'] ) ) {
					return new \WP_Error( 'shelfwright_save', '' );
				}
				return $res;
			}
		);
		if ( is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code() ) {
			return $res;
		}
		if ( is_wp_error( $res ) ) {
			$msg = 'duplicate_term_slug' === $res->get_error_code() || 'term_exists' === $res->get_error_code() ? __( 'There is already a folder with that name here.', 'shelfwright-media-library-folders-categories' ) : ( 'shelfwright_save' === $res->get_error_code() ? __( 'The folder could not be saved. Try again.', 'shelfwright-media-library-folders-categories' ) : $res->get_error_message() );
			return new \WP_Error( 'shelfwright_update', $msg, array( 'status' => 409 ) );
		}
	}
	/**
	 * Fires after a folder was saved through POST /folders/{id}, for add-ons that keep more data per folder.
	 *
	 * @param int              $id  Folder (term) id.
	 * @param \WP_REST_Request $req The request.
	 */
	do_action( 'shelfwright_folder_saved', $id, $req );
	return rest_ensure_response( tree_payload() );
}

/**
 * DELETE /folders/{id} – delete a folder. Its files stay in the library; subfolders move up one level.
 *
 * @param \WP_REST_Request $req Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_delete( $req ) {
	$id   = (int) $req['id'];
	$term = get_term( $id, TAX );
	if ( ! $term || is_wp_error( $term ) ) {
		return new \WP_Error( 'shelfwright_missing', __( 'That folder no longer exists.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	// Under the tree lock, so a subfolder created or moved into this folder at the same moment is not left with
	// a deleted parent; and checked afterwards: the folder is gone and none of its subfolders still points to it.
	$res = with_lock(
		'tree',
		10,
		60,
		function () use ( $id ) {
			$done = wp_delete_term( $id, TAX );
			clean_term_cache( $id, TAX );
			$orphans = get_terms(
				array(
					'taxonomy'   => TAX,
					'parent'     => $id,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			if ( is_wp_error( $done ) || ! $done || term_exists( $id, TAX ) || ! is_array( $orphans ) || $orphans ) {
				return new \WP_Error( 'shelfwright_delete', __( 'The folder could not be deleted completely. Reload the folder tree and try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
			}
			return true;
		}
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return rest_ensure_response( tree_payload() );
}

/**
 * POST /order – the order of the folders under one parent.
 *
 * @param \WP_REST_Request $req Request.
 * @return \WP_REST_Response
 */
function rest_order( $req ) {
	$parent = (int) $req['parent'];
	if ( $parent && ! term_exists( $parent, TAX ) ) {
		return new \WP_Error( 'shelfwright_missing', __( 'That folder no longer exists. Reload the folder tree.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	// Only the folder that was dragged changes parent. The order list may come from an older copy of the tree
	// (another tab changed it), so it never moves any other folder: it only orders folders that are under
	// this parent now, and the rest of them keep their place after the listed ones.
	$moved = (int) $req['moved'];
	if ( $moved ) {
		$t = get_term( $moved, TAX );
		if ( ! $t || is_wp_error( $t ) ) {
			return new \WP_Error( 'shelfwright_missing', __( 'That folder no longer exists. Reload the folder tree.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
		}
		if ( (int) $t->parent !== $parent ) {
			if ( $moved === $parent || is_inside( $moved, $parent ) ) {
				return new \WP_Error( 'shelfwright_parent', __( 'A folder cannot be moved into itself or one of its subfolders.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
			}
			$res = with_lock(
				'tree',
				10,
				60,
				function () use ( $moved, $t, $parent ) {
					if ( sibling_named( html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ), $parent, $moved ) ) {
						return new \WP_Error( 'term_exists', '' );
					}
					return wp_update_term( $moved, TAX, array( 'parent' => $parent ) );
				}
			);
			if ( is_wp_error( $res ) && 'shelfwright_busy' === $res->get_error_code() ) {
				return $res;
			}
			if ( is_wp_error( $res ) ) {
				return new \WP_Error( 'shelfwright_update', __( 'There is already a folder with that name here.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 409 ) );
			}
		}
	}
	$under = array();
	foreach ( folders() as $f ) {
		if ( $f['parent'] === $parent ) {
			$under[ $f['id'] ] = $f['order'];
		}
	}
	$listed = array_values( array_filter( array_map( 'intval', (array) $req['ids'] ), fn( $id ) => isset( $under[ $id ] ) ) );
	asort( $under );
	$rest = array_values( array_diff( array_keys( $under ), $listed ) );
	// update_term_meta() answers false both for "same value" and for a failed write, so each position is read
	// back; a partly saved order is an error, never a success.
	$failed = 0;
	foreach ( array_merge( $listed, $rest ) as $i => $id ) {
		update_term_meta( $id, ORDER_KEY, $i + 1 );
		if ( (int) get_term_meta( $id, ORDER_KEY, true ) !== $i + 1 ) {
			++$failed;
		}
	}
	if ( $failed ) {
		return new \WP_Error( 'shelfwright_order', __( 'The new order could not be saved completely. Reload the folder tree and try again.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 500 ) );
	}
	return rest_ensure_response( tree_payload() );
}

/**
 * POST /assign – put files into a folder, move them, or take them out.
 *
 * @param \WP_REST_Request $req Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_assign( $req ) {
	$folder = (int) $req['folder'];
	$mode   = (string) $req['mode'];
	if ( $folder && ! term_exists( $folder, TAX ) ) {
		return new \WP_Error( 'shelfwright_missing', __( 'That folder no longer exists.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 404 ) );
	}
	if ( ! $folder && 'remove' !== $mode ) {
		// Dropping on "No folder" takes the files out of the folder they came from (or all folders).
		$mode   = 'remove';
		$folder = (int) $req['from'];
	}
	$ids = (array) $req['ids'];
	if ( count( $ids ) > ASSIGN_MAX ) {
		return new \WP_Error(
			'shelfwright_too_many',
			/* translators: %s: the most files per request */
			sprintf( __( 'At most %s files can be put in a folder per request. Nothing was changed; send them in smaller batches.', 'shelfwright-media-library-folders-categories' ), number_format_i18n( ASSIGN_MAX ) ),
			array( 'status' => 400 )
		);
	}
	// The subfolder setting of the view the user dragged from, so a move never takes a file out of subfolders
	// that view did not show (the setting may have changed in another tab since the page was loaded).
	$scope = null === $req['subfolders'] ? null : (bool) $req['subfolders'];
	$res   = assign( $ids, $folder, $mode, (int) $req['from'], $scope );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return rest_ensure_response( tree_payload() + $res );
}

/**
 * POST /media/{id} – change which folders one file is in. add and remove are applied to the folders the
 * file has at this moment, one relationship at a time, so a folder someone else gave or took from the file
 * meanwhile stays that way. Folders that no longer exist are left out. The answer carries the file's
 * folders after the change (media), which the script uses as its new baseline.
 *
 * @param \WP_REST_Request $req Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_set_media( $req ) {
	$id = (int) $req['id'];
	if ( null === $req['add'] && null === $req['remove'] ) {
		return new \WP_Error( 'shelfwright_media', __( 'Send the folders to add or remove.', 'shelfwright-media-library-folders-categories' ), array( 'status' => 400 ) );
	}
	$done = change_folders( $id, (array) $req['add'], (array) $req['remove'] );
	if ( is_wp_error( $done ) ) {
		return $done;
	}
	return rest_ensure_response( tree_payload() + array( 'media' => folders_of( $id ) ) );
}
