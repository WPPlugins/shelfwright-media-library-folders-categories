<?php
/**
 * A request for a review on WordPress.org, for administrators who have used Shelfwright for a while: it appears
 * 7 days after activation (or after updating to this version) and only when the site has at least one folder, on
 * the Media Library, Media → Folders and the Plugins screen. "Leave a review" and "Don't ask again" end it for good,
 * "Maybe later" (or the X) hides it for 30 days. The choice is stored for the site; nothing is sent anywhere.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

const REVIEW_OPTION  = 'shelfwright_review_notice';
const REVIEW_ACTION  = 'shelfwright_review';
const REVIEW_URL     = 'https://wordpress.org/support/plugin/shelfwright-media-library-folders-categories/reviews/#new-post';
const REVIEW_DELAY   = 7 * 86400;
const REVIEW_SNOOZE  = 30 * 86400;
const REVIEW_SCREENS = array( 'upload', 'edit-media_category', 'plugins' );

/**
 * The stored state: since when Shelfwright has been active, until when the request is snoozed, and whether it is
 * done ('reviewed' or 'never'). Created on activation, or the first time it is read after an update.
 *
 * @return array{since:int,snoozed:int,done:string}
 */
function review_state() {
	$state = get_option( REVIEW_OPTION );
	if ( ! is_array( $state ) ) {
		$state = array(
			'since'   => time(),
			'snoozed' => 0,
			'done'    => '',
		);
		update_option( REVIEW_OPTION, $state, false );
	}
	return array(
		'since'   => isset( $state['since'] ) ? (int) $state['since'] : time(),
		'snoozed' => isset( $state['snoozed'] ) ? (int) $state['snoozed'] : 0,
		'done'    => isset( $state['done'] ) && in_array( $state['done'], array( 'reviewed', 'never' ), true ) ? $state['done'] : '',
	);
}

/**
 * Start the clock on activation (a reactivation keeps the first date and any choice).
 */
function review_start() {
	review_state();
}
register_activation_hook( SHELFWRIGHT_FILE, __NAMESPACE__ . '\\review_start' );

/**
 * Whether the request is due: active for 7 days, at least one folder, no choice ends it and it is not snoozed.
 *
 * @param int|null $now Timestamp (for tests).
 * @return bool
 */
function review_due( $now = null ) {
	$now   = null === $now ? time() : (int) $now;
	$state = review_state();
	if ( '' !== $state['done'] || $now < $state['since'] + REVIEW_DELAY || $state['snoozed'] > $now ) {
		return false;
	}
	$folders = wp_count_terms(
		array(
			'taxonomy'   => TAX,
			'hide_empty' => false,
		)
	);
	return ! is_wp_error( $folders ) && (int) $folders > 0;
}

/**
 * Whether the request may be shown to the current user on the current screen.
 *
 * @return bool
 */
function review_visible() {
	if ( ! current_user_can( 'manage_options' ) || is_network_admin() || ! function_exists( 'get_current_screen' ) ) {
		return false;
	}
	$screen = get_current_screen();
	return $screen && in_array( $screen->id, REVIEW_SCREENS, true ) && review_due();
}

/**
 * Store a choice.
 *
 * @param string   $choice review, later or never.
 * @param int|null $now    Timestamp (for tests).
 * @return bool Whether the choice was known.
 */
function review_record( $choice, $now = null ) {
	$now   = null === $now ? time() : (int) $now;
	$state = review_state();
	if ( 'review' === $choice ) {
		$state['done'] = 'reviewed';
	} elseif ( 'never' === $choice ) {
		$state['done'] = 'never';
	} elseif ( 'later' === $choice ) {
		$state['snoozed'] = $now + REVIEW_SNOOZE;
	} else {
		return false;
	}
	update_option( REVIEW_OPTION, $state, false );
	return true;
}

/**
 * The notice.
 */
function review_notice() {
	if ( ! review_visible() ) {
		return;
	}
	$link = function ( $choice ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => REVIEW_ACTION,
					'choice' => $choice,
				),
				admin_url( 'admin-post.php' )
			),
			REVIEW_ACTION
		);
	};
	?>
	<div class="notice notice-info is-dismissible shelfwright-review-notice" data-action="<?php echo esc_attr( REVIEW_ACTION ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( REVIEW_ACTION ) ); ?>">
		<p><?php esc_html_e( 'Is Shelfwright useful to you? A short, honest review on WordPress.org helps other site owners find it.', 'shelfwright-media-library-folders-categories' ); ?></p>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer" data-choice="review"><?php esc_html_e( 'Leave a review', 'shelfwright-media-library-folders-categories' ); ?></a>
			<a class="button" href="<?php echo esc_url( $link( 'later' ) ); ?>" data-choice="later"><?php esc_html_e( 'Maybe later', 'shelfwright-media-library-folders-categories' ); ?></a>
			<a class="button-link" href="<?php echo esc_url( $link( 'never' ) ); ?>" data-choice="never"><?php esc_html_e( 'Don\'t ask again', 'shelfwright-media-library-folders-categories' ); ?></a>
		</p>
	</div>
	<?php
}
add_action( 'admin_notices', __NAMESPACE__ . '\\review_notice' );

add_action(
	'admin_enqueue_scripts',
	function () {
		if ( review_visible() ) {
			wp_enqueue_script( 'shelfwright-review-notice', SHELFWRIGHT_URL . 'assets/review-notice.js', array(), SHELFWRIGHT_VERSION, true );
		}
	}
);

/**
 * "Maybe later" and "Don't ask again" without JavaScript: a link to admin-post.php, then back.
 */
function review_choice_link() {
	check_admin_referer( REVIEW_ACTION );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'shelfwright-media-library-folders-categories' ), 403 );
	}
	$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
	if ( 'review' === $choice || ! review_record( $choice ) ) {
		wp_die( esc_html__( 'Unknown choice.', 'shelfwright-media-library-folders-categories' ), 400 );
	}
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : admin_url( 'plugins.php' ) );
	exit;
}
add_action( 'admin_post_' . REVIEW_ACTION, __NAMESPACE__ . '\\review_choice_link' );

/**
 * Every button, and the X, with JavaScript: the choice is stored and the notice goes away.
 */
function review_choice_ajax() {
	check_ajax_referer( REVIEW_ACTION );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
	if ( ! review_record( $choice ) ) {
		wp_send_json_error( null, 400 );
	}
	wp_send_json_success();
}
add_action( 'wp_ajax_' . REVIEW_ACTION, __NAMESPACE__ . '\\review_choice_ajax' );
