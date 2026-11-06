<?php
/**
 * Health check: every 6 hours, confirm the API key still works and queue any recent
 * order that reached a trigger status without being sent (e.g. a payment gateway that
 * bypassed the status hooks, or a site outage).
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Health check.
 */
class Parcelflare_Health {

	const HOOK = 'parcelflare_health_check';

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
	}

	/**
	 * Schedule or unschedule the recurring check according to the setting.
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( 'yes' === Parcelflare_Settings::get( 'health_check' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK ) ) {
				as_schedule_recurring_action( time() + 300, 6 * HOUR_IN_SECONDS, self::HOOK, array(), Parcelflare_Sync_Service::GROUP );
			}
		} elseif ( as_has_scheduled_action( self::HOOK ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Run the check.
	 *
	 * @return array{auth_ok:bool,swept:int}
	 */
	public static function run() {
		$out = array(
			'auth_ok' => true,
			'swept'   => 0,
		);
		if ( 'yes' !== Parcelflare_Settings::get( 'health_check' ) || ! Parcelflare_Settings::has_api_key() ) {
			return $out;
		}
		$check = ( new Parcelflare_Api_Client() )->check_credentials();
		if ( 'auth' === $check->error ) {
			$out['auth_ok'] = false;
			update_option( 'parcelflare_auth_failed', time(), false );
			Parcelflare_Logger::log( 'error', 'health_auth', __( 'Health check: Click & Drop rejected the API key. Orders cannot be sent until it is fixed.', 'parcelflare' ) );
			Parcelflare_Alerts::raise( 0, __( 'Health check: Click & Drop rejected the API key.', 'parcelflare' ) );
			return $out;
		}
		if ( 'yes' !== Parcelflare_Settings::get( 'enabled' ) ) {
			return $out;
		}
		$missed = wc_get_orders(
			Parcelflare_Sync_Service::order_query(
				array(
					'limit'        => 50,
					'type'         => 'shop_order',
					'status'       => (array) Parcelflare_Settings::get( 'trigger_statuses' ),
					'date_created' => '>' . ( time() - 3 * DAY_IN_SECONDS ),
				),
				array(
					array(
						'key'     => Parcelflare_Sync_Service::META_STATUS,
						'compare' => 'NOT EXISTS',
					),
				)
			)
		);
		foreach ( $missed as $order ) {
			if ( parcelflare()->sync->enqueue( $order->get_id() ) ) {
				++$out['swept'];
			}
		}
		if ( $out['swept'] ) {
			Parcelflare_Logger::log(
				'warning',
				'health_sweep',
				/* translators: %d: number of orders. */
				sprintf( _n( 'Health check found %d order that had not been sent and queued it.', 'Health check found %d orders that had not been sent and queued them.', $out['swept'], 'parcelflare' ), $out['swept'] )
			);
		}
		return $out;
	}
}
