<?php
/**
 * Failure alerts: admin notice + throttled email.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Alerts.
 */
class Parcelflare_Alerts {

	const OPTION       = 'parcelflare_problem_orders';
	const DIGEST_HOOK  = 'parcelflare_send_alert_digest';
	const THROTTLE_KEY = 'parcelflare_alert_throttle';

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( self::DIGEST_HOOK, array( __CLASS__, 'send_digest' ) );
		// A deleted or trashed order can no longer be fixed, so stop reporting it.
		foreach ( array( 'woocommerce_delete_order', 'woocommerce_trash_order', 'deleted_post', 'trashed_post' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget_order' ) );
		}
	}

	/**
	 * Drop the problem entry of an order that was deleted or trashed.
	 *
	 * @param int $order_id Order (or post) id.
	 */
	public static function forget_order( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id ) {
			self::resolve( $order_id );
		}
	}

	/**
	 * Problems: order_id => [time, message, emailed].
	 *
	 * @return array
	 */
	public static function problems() {
		$p = get_option( self::OPTION, array() );
		return is_array( $p ) ? $p : array();
	}

	/**
	 * Record a problem and send/queue an email.
	 *
	 * @param int    $order_id Order.
	 * @param string $message  Message.
	 */
	public static function raise( $order_id, $message ) {
		$problems              = self::problems();
		$problems[ $order_id ] = array(
			'time'    => time(),
			'message' => $message,
			'emailed' => false,
		);
		update_option( self::OPTION, $problems, false );

		if ( 'yes' !== Parcelflare_Settings::get( 'email_alerts' ) ) {
			return;
		}
		if ( get_transient( self::THROTTLE_KEY ) ) {
			if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::DIGEST_HOOK ) ) {
				as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, self::DIGEST_HOOK, array(), Parcelflare_Sync_Service::GROUP );
			}
			return;
		}
		self::send_digest();
	}

	/**
	 * Clear a problem (e.g. after a successful sync).
	 *
	 * @param int $order_id Order.
	 */
	public static function resolve( $order_id ) {
		$problems = self::problems();
		if ( isset( $problems[ $order_id ] ) ) {
			unset( $problems[ $order_id ] );
			update_option( self::OPTION, $problems, false );
		}
	}

	/**
	 * Email all problems not yet emailed (throttled to one email per 15 minutes).
	 *
	 * @return bool Sent.
	 */
	public static function send_digest() {
		$problems = self::problems();
		$pending  = array_filter(
			$problems,
			static function ( $p ) {
				return empty( $p['emailed'] );
			}
		);
		if ( ! $pending ) {
			return false;
		}
		$lines = array();
		foreach ( $pending as $order_id => $p ) {
			if ( ! $order_id ) { // Site-wide problem (e.g. rejected API key).
				$lines[] = $p['message'];
				continue;
			}
			$order = wc_get_order( $order_id );
			/* translators: 1: order number, 2: error, 3: edit link. */
			$lines[] = sprintf( __( "Order #%1\$s: %2\$s\n%3\$s", 'parcelflare' ), $order ? $order->get_order_number() : $order_id, $p['message'], $order ? $order->get_edit_order_url() : '' );
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: 1: site name, 2: count. */
		$subject = sprintf( _n( '[%1$s] %2$d order did not reach Click & Drop', '[%1$s] %2$d orders did not reach Click & Drop', count( $pending ), 'parcelflare' ), $site, count( $pending ) );
		$body    = __( 'These orders could not be sent to Royal Mail Click & Drop and will not appear there until fixed:', 'parcelflare' ) . "\n\n"
			. implode( "\n\n", $lines ) . "\n\n"
			/* translators: %s: URL of the sync log. */
			. sprintf( __( 'Sync log: %s', 'parcelflare' ), admin_url( 'admin.php?page=parcelflare&tab=log&level=error' ) );
		$sent = wp_mail( Parcelflare_Settings::alert_email(), $subject, $body );
		foreach ( array_keys( $pending ) as $order_id ) {
			$problems[ $order_id ]['emailed'] = true;
		}
		update_option( self::OPTION, $problems, false );
		set_transient( self::THROTTLE_KEY, 1, 15 * MINUTE_IN_SECONDS );
		Parcelflare_Logger::log( $sent ? 'info' : 'warning', 'alert_email', $sent ? sprintf( 'Alert email sent to %s.', Parcelflare_Settings::alert_email() ) : 'Alert email could not be sent (wp_mail failed).' );
		return (bool) $sent;
	}

	/** User meta flag set when the "no API key yet" notice is dismissed. */
	const DISMISS_META = 'parcelflare_dismissed_setup_notice';

	/**
	 * Whether the current admin screen is one where notices are shown: the Dashboard,
	 * Plugins and WooCommerce screens (not every admin page).
	 *
	 * @param bool $include_own_page Whether the plugin's own page counts.
	 * @return bool
	 */
	private static function is_relevant_screen( $include_own_page ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		if ( false !== strpos( $id, 'parcelflare' ) ) {
			return $include_own_page;
		}
		if ( in_array( $id, array( 'dashboard', 'plugins', 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return true;
		}
		return 0 === strpos( $id, 'woocommerce_page_' ) || 'toplevel_page_woocommerce' === $id;
	}

	/**
	 * URL that dismisses the setup notice for the current user.
	 *
	 * @return string
	 */
	public static function dismiss_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=parcelflare_dismiss_setup' ), 'parcelflare_dismiss_setup' );
	}

	/**
	 * Dismiss the setup notice for the current user.
	 */
	public static function handle_dismiss_setup() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_dismiss_setup' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Admin notices for users who manage WooCommerce: a dismissible setup reminder, and alerts
	 * when orders are not reaching Click & Drop. Shown on the Dashboard, Plugins and WooCommerce screens only.
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( ! Parcelflare_Settings::has_api_key() ) {
			if ( ! self::is_relevant_screen( false ) || get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
				return;
			}
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a> | <a href="%s">%s</a></p></div>',
				esc_html__( 'Parcelflare needs your Click & Drop API key before it can send orders.', 'parcelflare' ),
				esc_url( admin_url( 'admin.php?page=parcelflare' ) ),
				esc_html__( 'Open settings', 'parcelflare' ),
				esc_url( self::dismiss_url() ),
				esc_html__( 'Dismiss', 'parcelflare' )
			);
			return;
		}
		if ( ! self::is_relevant_screen( true ) ) {
			return;
		}
		if ( get_option( 'parcelflare_auth_failed' ) ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'Click & Drop rejected your API key.', 'parcelflare' ),
				esc_html__( 'New orders are not being sent. Check the key in Click & Drop (Settings > Integrations).', 'parcelflare' ),
				esc_url( admin_url( 'admin.php?page=parcelflare' ) ),
				esc_html__( 'Open settings', 'parcelflare' )
			);
		}
		$count = count( self::problems() );
		if ( $count ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %d: number of orders. */
				esc_html( sprintf( _n( '%d order could not be sent to Click & Drop.', '%d orders could not be sent to Click & Drop.', $count, 'parcelflare' ), $count ) ),
				esc_url( admin_url( 'admin.php?page=parcelflare&tab=log&level=error' ) ),
				esc_html__( 'Review and retry', 'parcelflare' )
			);
		}
	}
}
