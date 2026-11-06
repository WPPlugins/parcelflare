<?php
/**
 * Optional review prompt after real use (Guideline 11: no admin hijacking).
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Asks for a WordPress.org review only after a genuine milestone.
 */
class Parcelflare_Reviews {

	/** Option: unix timestamp when the free plugin was first activated. */
	const INSTALLED_OPTION = 'parcelflare_installed_at';

	/** Option: number of orders successfully synced (never decreases). */
	const SYNCED_OPTION = 'parcelflare_synced_count';

	/** User meta: 1 = never ask again. */
	const DISMISS_META = 'parcelflare_dismissed_review_notice';

	/** User meta: unix timestamp until which the notice is snoozed. */
	const SNOOZE_META = 'parcelflare_review_snooze_until';

	const MIN_SYNCED  = 10;
	const MIN_DAYS    = 7;
	const SNOOZE_DAYS = 30;
	const REVIEW_URL  = 'https://wordpress.org/support/plugin/parcelflare/reviews/#new-post';

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'parcelflare_order_synced', array( __CLASS__, 'on_order_synced' ), 10, 0 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'admin_post_parcelflare_review_later', array( __CLASS__, 'handle_later' ) );
		add_action( 'admin_post_parcelflare_review_dismiss', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Record first activation time (idempotent).
	 */
	public static function record_install() {
		if ( false === get_option( self::INSTALLED_OPTION ) ) {
			add_option( self::INSTALLED_OPTION, time(), '', false );
		}
	}

	/**
	 * Bump the lifetime success counter after a real sync.
	 */
	public static function on_order_synced() {
		$count = (int) get_option( self::SYNCED_OPTION, 0 );
		update_option( self::SYNCED_OPTION, $count + 1, false );
	}

	/**
	 * Whether the milestone has been reached for this site.
	 *
	 * @return bool
	 */
	public static function milestone_met() {
		$installed = (int) get_option( self::INSTALLED_OPTION, 0 );
		$synced    = (int) get_option( self::SYNCED_OPTION, 0 );
		if ( $synced < self::MIN_SYNCED ) {
			return false;
		}
		if ( $installed < 1 ) {
			return false;
		}
		return ( time() - $installed ) >= ( self::MIN_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * Whether the notice may show for the current user and screen.
	 *
	 * @return bool
	 */
	private static function should_show() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		if ( ! self::milestone_met() ) {
			return false;
		}
		$user_id = get_current_user_id();
		if ( get_user_meta( $user_id, self::DISMISS_META, true ) ) {
			return false;
		}
		$snooze = (int) get_user_meta( $user_id, self::SNOOZE_META, true );
		if ( $snooze && time() < $snooze ) {
			return false;
		}
		return self::is_relevant_screen();
	}

	/**
	 * Parcelflare settings/log and WooCommerce order screens only.
	 *
	 * @return bool
	 */
	private static function is_relevant_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		if ( false !== strpos( $id, 'parcelflare' ) ) {
			return true;
		}
		return in_array( $id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
	}

	/**
	 * Render the dismissible review request.
	 */
	public static function admin_notice() {
		if ( ! self::should_show() ) {
			return;
		}
		$later   = wp_nonce_url( admin_url( 'admin-post.php?action=parcelflare_review_later' ), 'parcelflare_review_later' );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=parcelflare_review_dismiss' ), 'parcelflare_review_dismiss' );
		printf(
			'<div class="notice notice-info is-dismissible parcelflare-review-notice"><p>%s</p><p>%s | %s | %s</p></div>',
			esc_html__( 'Enjoying Parcelflare? A short review on WordPress.org helps other WooCommerce stores find it.', 'parcelflare' ),
			'<a href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'parcelflare' ) . '</a>',
			'<a href="' . esc_url( $later ) . '">' . esc_html__( 'Maybe later', 'parcelflare' ) . '</a>',
			'<a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Don\'t ask again', 'parcelflare' ) . '</a>'
		);
	}

	/**
	 * Snooze for 30 days.
	 */
	public static function handle_later() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_review_later' );
		update_user_meta( get_current_user_id(), self::SNOOZE_META, time() + ( self::SNOOZE_DAYS * DAY_IN_SECONDS ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=parcelflare' ) );
		exit;
	}

	/**
	 * Never ask this user again.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_review_dismiss' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		delete_user_meta( get_current_user_id(), self::SNOOZE_META );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=parcelflare' ) );
		exit;
	}
}
