<?php
/**
 * The Media Library side: the folder tree, filters in every view, uploads into the open folder,
 * and folder checkboxes in the attachment details.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

const QUERY_KEY = 'shelfwright_folder';


/**
 * Register the scripts (in the admin, and on the front end when a page opens a media dialog).
 */
function register_assets() {
	if ( wp_script_is( 'shelfwright', 'registered' ) ) {
		return;
	}
	wp_register_style( 'shelfwright', SHELFWRIGHT_URL . 'assets/folders.css', array(), SHELFWRIGHT_VERSION . '.' . filemtime( SHELFWRIGHT_DIR . 'assets/folders.css' ) );
	wp_register_script( 'shelfwright', SHELFWRIGHT_URL . 'assets/folders.js', array( 'jquery', 'wp-api-fetch', 'wp-i18n', 'wp-hooks', 'media-views' ), SHELFWRIGHT_VERSION . '.' . filemtime( SHELFWRIGHT_DIR . 'assets/folders.js' ), true );
	wp_set_script_translations( 'shelfwright', 'shelfwright-media-library-folders-categories' );
}
add_action( 'admin_init', __NAMESPACE__ . '\\register_assets' );

/**
 * The data the folder script needs.
 *
 * @param string $view grid, list or modal.
 * @return array<string, mixed>
 */
function script_data( $view ) {
	$s = settings();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
	$current = isset( $_GET[ QUERY_KEY ] ) ? parse_folder( sanitize_text_field( wp_unslash( $_GET[ QUERY_KEY ] ) ) ) : null;
	$data    = array(
		// Browser storage key part: this site (address and blog) and this user, so saved state never crosses them.
		'storageScope' => substr( md5( home_url( '/' ) . '|' . get_current_blog_id() ), 0, 12 ) . '-' . get_current_user_id(),
		'view'     => $view,
		'current'  => null === $current || 'missing' === $current ? 'all' : $current,
		'settings' => array(
			'sidebar'    => (bool) $s['sidebar'],
			'drag'       => $s['drag'],
			'subfolders' => (bool) $s['subfolders'],
			'counts'     => (bool) $s['counts'],
			'modal'      => (bool) $s['modal'],
			'upload'     => (bool) $s['upload'],
		),
		'can'      => array(
			'edit'   => can( 'edit_terms' ),
			'delete' => can( 'delete_terms' ),
			'assign' => can( 'assign_terms' ),
		),
		'listUrl'  => admin_url( 'upload.php?mode=list' ),
		'settingsUrl' => admin_url( 'options-media.php#shelfwright-settings' ),
		// The server import screen, for administrators.
		'serverUrl' => 'modal' !== $view && current_user_can( 'manage_options' ) ? admin_url( 'upload.php?page=shelfwright-server-import' ) : '',
		// Set by Shelfwright Pro (shelfwright_script_data below); only hides the line about Pro.
		'pro'      => false,
		'proUrl'   => (string) apply_filters( 'shelfwright_pro_url', 'https://karelialabs.gumroad.com/l/shelfwright-pro' ),
		// Folders found in other plugins, offered once per source in the folder tree (admins only).
		'imports'  => 'modal' !== $view && current_user_can( 'manage_options' ) ? array_values(
			array_filter(
				found_sources(),
				function ( $x ) {
					return ! $x['imported'];
				}
			)
		) : array(),
	) + tree_payload();
	/**
	 * Filters the data the folder script gets.
	 *
	 * @param array<string, mixed> $data The data.
	 * @param string               $view grid, list or modal.
	 */
	return (array) apply_filters( 'shelfwright_script_data', $data, $view );
}

/**
 * Load the folder tree on the Media Library and the folder filter wherever media dialogs open.
 */
add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( 'upload.php' !== $hook ) {
			return;
		}
		$mode = get_user_option( 'media_library_mode', get_current_user_id() ) ? get_user_option( 'media_library_mode', get_current_user_id() ) : 'grid';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the mode switch is a plain link.
		if ( isset( $_GET['mode'] ) && in_array( $_GET['mode'], array( 'grid', 'list' ), true ) ) {
			$mode = sanitize_key( $_GET['mode'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		// Enqueue first: wp_enqueue_media() below fires the dialog hook, which then sees the script is already here.
		wp_enqueue_style( 'shelfwright' );
		wp_enqueue_script( 'shelfwright' );
		wp_add_inline_script( 'shelfwright', 'window.shelfwrightData = ' . wp_json_encode( script_data( $mode ) ) . ';', 'before' );
		wp_enqueue_media();
		do_action( 'shelfwright_enqueue_library', $mode );
	}
);

/**
 * Media → Edit shows the same folder boxes. WordPress's own form saves them there, so only the styles are needed.
 */
add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		$screen = get_current_screen();
		if ( 'post.php' === $hook && $screen && 'attachment' === $screen->post_type ) {
			wp_enqueue_style( 'shelfwright' );
		}
	}
);

/*
 * Every media dialog gets the folder script, also with the folder filter switched off (the script then only
 * handles the folder boxes in the attachment details) and on the front end: the script saves each tick as
 * its own change, which WordPress's own form save cannot do.
 */
add_action(
	'wp_enqueue_media',
	function () {
		if ( ! current_user_can( 'upload_files' ) || wp_script_is( 'shelfwright', 'enqueued' ) ) {
			return;
		}
		register_assets();
		wp_enqueue_style( 'shelfwright' );
		wp_enqueue_script( 'shelfwright' );
		wp_add_inline_script( 'shelfwright', 'window.shelfwrightData = ' . wp_json_encode( script_data( 'modal' ) ) . ';', 'before' );
	}
);

/**
 * Grid view and media dialogs: filter the attachment query by the folder the script asks for.
 */
add_filter(
	'ajax_query_attachments_args',
	function ( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- read-only: core's query-attachments request checks the capability; this only narrows its result.
		$raw = isset( $_REQUEST['query'][ QUERY_KEY ] ) ? sanitize_text_field( wp_unslash( $_REQUEST['query'][ QUERY_KEY ] ) ) : null;
		return filter_args( $args, parse_folder( $raw ) );
	}
);

/**
 * List view: filter by ?shelfwright_folder= and show a folder dropdown next to the date filter.
 */
add_action(
	'pre_get_posts',
	function ( $q ) {
		global $pagenow;
		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $q->is_main_query() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		$raw    = isset( $_GET[ QUERY_KEY ] ) ? sanitize_text_field( wp_unslash( $_GET[ QUERY_KEY ] ) ) : null;
		$folder = parse_folder( $raw );
		if ( 'missing' === $folder ) {
			// A deleted folder lists nothing, never the whole library.
			$q->set( 'post__in', array( 0 ) );
		} elseif ( null !== $folder ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- listing the files of a folder is a taxonomy query by design.
			$q->set( 'tax_query', filter_args( array( 'tax_query' => (array) $q->get( 'tax_query' ) ), $folder )['tax_query'] );
		}
	}
);

add_action(
	'restrict_manage_posts',
	function ( $post_type ) {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		$cur = isset( $_GET[ QUERY_KEY ] ) ? sanitize_text_field( wp_unslash( $_GET[ QUERY_KEY ] ) ) : '';
		echo '<label for="shelfwright-filter" class="screen-reader-text">' . esc_html__( 'Filter by folder', 'shelfwright-media-library-folders-categories' ) . '</label>';
		echo '<select name="' . esc_attr( QUERY_KEY ) . '" id="shelfwright-filter">';
		echo '<option value="">' . esc_html__( 'All folders', 'shelfwright-media-library-folders-categories' ) . '</option>';
		echo '<option value="none"' . selected( $cur, 'none', false ) . '>' . esc_html__( 'In no folder', 'shelfwright-media-library-folders-categories' ) . '</option>';
		foreach ( tree_options() as $o ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $o['id'], selected( $cur, (string) $o['id'], false ), esc_html( str_repeat( '— ', $o['depth'] ) . $o['name'] ) );
		}
		echo '</select>';
	}
);

/**
 * Folders in tree order with their depth, for dropdowns.
 *
 * @return array<int, array{id:int,name:string,depth:int}>
 */
function tree_options() {
	$by_parent = array();
	foreach ( folders() as $f ) {
		$by_parent[ $f['parent'] ][] = $f;
	}
	$out  = array();
	$seen = array();
	// Every folder once, however deep; a broken parent chain cannot loop.
	$walk = function ( $parent, $depth ) use ( &$walk, &$out, &$seen, $by_parent ) {
		foreach ( $by_parent[ $parent ] ?? array() as $f ) {
			if ( isset( $seen[ $f['id'] ] ) ) {
				continue;
			}
			$seen[ $f['id'] ] = true;
			$out[]            = array(
				'id'    => $f['id'],
				'name'  => $f['name'],
				'depth' => $depth,
			);
			$walk( $f['id'], $depth + 1 );
		}
	};
	$walk( 0, 0 );
	return $out;
}

/**
 * Uploads: put the new file into the folder that was open when it was uploaded.
 */
add_action(
	'add_attachment',
	function ( $id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below with the upload form's own nonce.
		if ( empty( $_POST[ QUERY_KEY ] ) || empty( $_POST['_wpnonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'media-form' ) || ! settings()['upload'] || ! can( 'assign_terms' ) ) {
			return;
		}
		$folder = parse_folder( sanitize_text_field( wp_unslash( $_POST[ QUERY_KEY ] ) ) );
		$error  = '';
		if ( null !== $folder && 'none' !== $folder ) {
			upload_note( (int) $id, 'requested', true );
		}
		if ( 'missing' === $folder ) {
			$error = __( 'The folder that was open was deleted, so the file is in no folder.', 'shelfwright-media-library-folders-categories' );
		} elseif ( is_int( $folder ) ) {
			// Added to what the new file has, so a folder another plugin gave it on upload stays.
			$res = wp_add_object_terms( (int) $id, array( $folder ), TAX );
			if ( is_wp_error( $res ) || ! in_array( $folder, folders_saved( (int) $id ), true ) ) {
				$error = __( 'The file could not be put into the open folder.', 'shelfwright-media-library-folders-categories' );
			}
		}
		if ( '' !== $error ) {
			// Reported with the upload's own answer (see wp_prepare_attachment_for_js below), never dropped in silence.
			upload_note( (int) $id, 'error', $error );
		}
	}
);

/**
 * What happened to a file uploaded in this request: whether a folder was asked for and why it could not be set.
 * Kept in memory for this request only, so no other request (another tab loading the library) can read it.
 *
 * @param int         $id    Attachment ID.
 * @param string|null $key   Key to set ('requested' or 'error'), or null to read.
 * @param mixed       $value Value to set.
 * @return array<string, mixed>
 */
function upload_note( $id, $key = null, $value = null ) {
	static $notes = array();
	if ( null !== $key ) {
		$notes[ (int) $id ][ $key ] = $value;
	}
	return $notes[ (int) $id ] ?? array();
}

/**
 * The upload's answer carries a folder that could not be set, once; the media library shows it.
 */
add_filter(
	'wp_prepare_attachment_for_js',
	function ( $response, $attachment ) {
		$note = $attachment instanceof \WP_Post ? upload_note( $attachment->ID ) : array();
		if ( ! empty( $note['error'] ) ) {
			$response['shelfwrightFolderError'] = (string) $note['error'];
		}
		return $response;
	},
	10,
	2
);

/**
 * Attachment details in the media dialog: folder checkboxes instead of the plain text field.
 */
add_filter(
	'attachment_fields_to_edit',
	function ( $fields, $post ) {
		unset( $fields[ TAX ] );
		if ( ! can( 'assign_terms' ) ) {
			return $fields;
		}
		$mine = folders_of( $post->ID );
		// data-folders: what the file is in now, so the script sends only the user's change. The inputs carry
		// names for pages where the script is not loaded (Media → Edit, a dialog with scripts blocked); there
		// WordPress's own form save stores them.
		$html  = '<div class="shelfwright-field" data-id="' . (int) $post->ID . '" data-folders="' . esc_attr( implode( ',', $mine ) ) . '">';
		$html .= '<input type="hidden" name="attachments[' . (int) $post->ID . '][shelfwright_sent]" value="1">';
		// The folders the form showed, so WordPress's own form save also stores only the user's change, and a
		// random name for this copy of the form, under which the server remembers what the form saved last.
		$html .= '<input type="hidden" name="attachments[' . (int) $post->ID . '][shelfwright_base]" value="' . esc_attr( implode( ',', $mine ) ) . '">';
		$html .= '<input type="hidden" name="attachments[' . (int) $post->ID . '][shelfwright_form]" value="' . esc_attr( wp_generate_password( 16, false ) ) . '">';
		$opts = tree_options();
		if ( ! $opts ) {
			$html .= '<p class="description">' . esc_html__( 'No folders yet. Create one in the folder tree.', 'shelfwright-media-library-folders-categories' ) . '</p>';
		}
		foreach ( $opts as $o ) {
			// One name per folder: WordPress's media dialog sends its form as name => value pairs, so boxes
			// sharing one "[]" name would arrive as only the last ticked one.
			$html .= sprintf(
				'<label style="margin-left:%1$dpx"><input type="checkbox" name="attachments[%5$d][shelfwright_in][%2$d]" value="%2$d"%3$s> %4$s</label>',
				12 * $o['depth'],
				(int) $o['id'],
				in_array( $o['id'], $mine, true ) ? ' checked' : '',
				esc_html( $o['name'] ),
				(int) $post->ID
			);
		}
		$html .= '</div>';
		$fields['shelfwright'] = array(
			'label'        => __( 'Folders', 'shelfwright-media-library-folders-categories' ),
			'input'        => 'html',
			'html'         => $html,
			// Also on Media → Edit, where it replaces the core Folders box (see register()).
			'show_in_edit' => true,
		);
		return $fields;
	},
	20,
	2
);

/**
 * Where the folder script is not loaded (Media → Edit, a dialog whose scripts are blocked), WordPress's own
 * attachment form saves the folder boxes. Only the difference between the boxes and what this copy of the
 * form last saved is applied, so a folder added or removed elsewhere since the form was drawn stays as it is.
 *
 * In a media dialog WordPress sends the whole form again after every click, several requests at once. The
 * server remembers what each copy of the form saved last (under its random name, for an hour) and handles
 * one save per file at a time, so ticking A, ticking B and unticking A quickly leaves the file in B only.
 * A save that fails is reported: in the response where WordPress shows errors, and as a notice on the
 * next admin screen (the media dialog itself does not display them).
 */
add_filter(
	'attachment_fields_to_save',
	function ( $post, $attachment ) {
		if ( empty( $attachment['shelfwright_sent'] ) || ! can( 'assign_terms' ) || ! current_user_can( 'edit_post', (int) $post['ID'] ) ) {
			return $post;
		}
		$id     = (int) $post['ID'];
		$ticked = array_values( (array) ( $attachment['shelfwright_in'] ?? array() ) );
		// Forms drawn before 1.0.7 send the boxes as one list.
		$ticked = array_merge( $ticked, (array) ( $attachment['shelfwright_folders'] ?? array() ) );
		$ticked = array_values( array_filter( array_unique( array_map( 'absint', $ticked ) ) ) );
		// A form from before 1.0.7 has no list of what it showed: compare with what the file has now.
		$shown = isset( $attachment['shelfwright_base'] )
			? array_values( array_filter( array_map( 'absint', explode( ',', (string) $attachment['shelfwright_base'] ) ) ) )
			: folders_of( $id );
		$form  = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $attachment['shelfwright_form'] ?? '' ) );
		$done  = with_lock(
			'media_' . $id,
			15,
			60,
			function () use ( $id, $ticked, $shown, $form ) {
				$key  = '' !== $form ? 'shelfwright_form_' . md5( $id . '|' . get_current_user_id() . '|' . $form ) : '';
				$last = '' !== $key ? get_transient( $key ) : false;
				$base = is_array( $last ) ? array_map( 'absint', $last ) : $shown;
				$res  = change_folders( $id, array_diff( $ticked, $base ), array_diff( $base, $ticked ) );
				if ( ! is_wp_error( $res ) && '' !== $key ) {
					set_transient( $key, $ticked, HOUR_IN_SECONDS );
				}
				return $res;
			}
		);
		if ( is_wp_error( $done ) ) {
			/* translators: 1: file title, 2: the reason */
			$msg = sprintf( __( 'Folders of “%1$s” not saved: %2$s', 'shelfwright-media-library-folders-categories' ), file_title( $id ), $done->get_error_message() );
			$post['errors']['shelfwright']['errors'][] = $msg;
			set_transient( 'shelfwright_notice_' . get_current_user_id(), $msg, 10 * MINUTE_IN_SECONDS );
		}
		return $post;
	},
	10,
	2
);

/**
 * A folder save that failed in WordPress's own form (see above), shown once on the next admin screen.
 */
add_action(
	'admin_notices',
	function () {
		$key = 'shelfwright_notice_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! $msg ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}
);

/**
 * A notice when Enhanced Media Library is still active: both would manage the same folders.
 */
add_action(
	'admin_notices',
	function () {
		if ( ! defined( 'EML_VERSION' ) && ! function_exists( 'wpuxss_eml_on_init' ) ) {
			return;
		}
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Shelfwright already shows your Enhanced Media Library categories as folders. Deactivate Enhanced Media Library so the two do not both change the Media Library. Your categories stay.', 'shelfwright-media-library-folders-categories' ) . '</p></div>';
	}
);
