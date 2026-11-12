<?php
/**
 * Queues and performs order syncs with retry/backoff.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sync service.
 */
class Parcelflare_Sync_Service {

	const HOOK  = 'parcelflare_sync_order';
	const GROUP = 'parcelflare';

	const META_STATUS     = '_parcelflare_status';
	const META_IDENTIFIER = '_parcelflare_order_identifier';
	const META_ATTEMPTS   = '_parcelflare_attempts';
	const META_ERROR      = '_parcelflare_last_error';
	const META_AMBIGUOUS  = '_parcelflare_last_error_ambiguous';
	const META_SYNCED_AT  = '_parcelflare_synced_at';
	const META_NEXT_RETRY = '_parcelflare_next_retry';

	const STATUS_QUEUED    = 'queued';
	const STATUS_SYNCED    = 'synced';
	const STATUS_RETRYING  = 'retrying';
	const STATUS_FAILED    = 'failed';
	const STATUS_ATTENTION = 'attention';
	const STATUS_SKIPPED   = 'skipped';
	const STATUS_UNKNOWN   = 'unknown';

	/** @var Parcelflare_Api_Client|null Injected client (tests). */
	private $client;

	/** @var Parcelflare_Order_Mapper */
	private $mapper;

	/**
	 * Constructor.
	 *
	 * @param Parcelflare_Api_Client|null   $client Client.
	 * @param Parcelflare_Order_Mapper|null $mapper Mapper.
	 */
	public function __construct( $client = null, $mapper = null ) {
		$this->client = $client;
		$this->mapper = $mapper ? $mapper : new Parcelflare_Order_Mapper();
	}

	/**
	 * Register hooks.
	 */
	public function hooks() {
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( __CLASS__, 'cpt_query_vars' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 3 );
		add_action( self::HOOK, array( $this, 'process' ), 10, 2 );
	}

	/**
	 * API client (lazy so settings changes apply).
	 *
	 * @return Parcelflare_Api_Client
	 */
	public function client() {
		return $this->client ? $this->client : new Parcelflare_Api_Client();
	}

	/**
	 * Labels for statuses.
	 *
	 * @return array
	 */
	public static function status_labels() {
		return array(
			self::STATUS_QUEUED    => __( 'Queued', 'parcelflare' ),
			self::STATUS_SYNCED    => __( 'Sent', 'parcelflare' ),
			self::STATUS_RETRYING  => __( 'Retrying', 'parcelflare' ),
			self::STATUS_FAILED    => __( 'Failed', 'parcelflare' ),
			self::STATUS_ATTENTION => __( 'Needs attention', 'parcelflare' ),
			self::STATUS_SKIPPED   => __( 'Not sent', 'parcelflare' ),
			self::STATUS_UNKNOWN   => __( 'Needs a check', 'parcelflare' ),
		);
	}

	/**
	 * Auto-queue on trigger statuses.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public function on_status_changed( $order_id, $from, $to ) {
		if ( 'yes' !== Parcelflare_Settings::get( 'enabled' ) ) {
			return;
		}
		if ( ! in_array( $to, (array) Parcelflare_Settings::get( 'trigger_statuses' ), true ) ) {
			return;
		}
		$this->enqueue( $order_id );
	}

	/**
	 * Maximum automatic attempts per order, as set on the settings page (no upper limit).
	 *
	 * @return int
	 */
	public static function max_attempts() {
		return max( 1, (int) Parcelflare_Settings::get( 'max_attempts' ) );
	}

	/**
	 * Exponential backoff with jitter: 2, 4, 8, 16, 32 … minutes, capped at 6 hours.
	 *
	 * @param int $attempt     Attempt number that just failed (1-based).
	 * @param int $retry_after Server-requested delay (seconds).
	 * @return int Seconds.
	 */
	public static function retry_delay( $attempt, $retry_after = 0 ) {
		$base   = (int) apply_filters( 'parcelflare_retry_base_seconds', 120 );
		$cap    = (int) apply_filters( 'parcelflare_retry_cap_seconds', 6 * HOUR_IN_SECONDS );
		$delay  = (int) min( $cap, $base * pow( 2, max( 0, $attempt - 1 ) ) );
		$jitter = (int) floor( $delay * 0.2 * ( wp_rand( 0, 1000 ) / 1000 ) );
		$delay  = max( $delay + $jitter, (int) $retry_after );
		return (int) apply_filters( 'parcelflare_retry_delay', $delay, $attempt, $retry_after );
	}

	/**
	 * wc_get_orders() args with a meta query that works on both HPOS and legacy post storage
	 * (the legacy data store ignores `meta_query`, so it is passed through a custom query var).
	 *
	 * @param array $args       wc_get_orders args.
	 * @param array $meta_query Meta query clauses.
	 * @return array
	 */
	public static function order_query( array $args, array $meta_query ) {
		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		} else {
			$args['parcelflare_meta_query'] = $meta_query;
		}
		return $args;
	}

	/**
	 * Legacy data store: map parcelflare_meta_query into the WP_Query args.
	 *
	 * @param array $query      WP_Query args.
	 * @param array $query_vars wc_get_orders vars.
	 * @return array
	 */
	public static function cpt_query_vars( $query, $query_vars ) {
		if ( ! empty( $query_vars['parcelflare_meta_query'] ) ) {
			$query['meta_query']   = isset( $query['meta_query'] ) ? (array) $query['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$query['meta_query'][] = $query_vars['parcelflare_meta_query'];
		}
		return $query;
	}

	/**
	 * Queue an order for syncing.
	 *
	 * @param int  $order_id Order id.
	 * @param int  $delay    Seconds from now.
	 * @param bool $manual   Manual request (resets attempts, bypasses "hold" policies).
	 * @return bool Queued.
	 */
	public function enqueue( $order_id, $delay = 0, $manual = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::META_IDENTIFIER ) ) {
			return false;
		}
		$args = array(
			'order_id' => (int) $order_id,
			'manual'   => (bool) $manual,
		);
		if ( function_exists( 'as_has_scheduled_action' ) && ( as_has_scheduled_action(
			self::HOOK,
			array(
				'order_id' => (int) $order_id,
				'manual'   => false,
			),
			self::GROUP
		) || as_has_scheduled_action(
			self::HOOK,
			array(
				'order_id' => (int) $order_id,
				'manual'   => true,
			),
			self::GROUP
		) ) ) {
			if ( ! $manual ) {
				return false;
			}
			as_unschedule_all_actions(
				self::HOOK,
				array(
					'order_id' => (int) $order_id,
					'manual'   => false,
				),
				self::GROUP
			);
			as_unschedule_all_actions(
				self::HOOK,
				array(
					'order_id' => (int) $order_id,
					'manual'   => true,
				),
				self::GROUP
			);
		}
		if ( $manual ) {
			$order->update_meta_data( self::META_ATTEMPTS, 0 );
		}
		$order->update_meta_data( self::META_STATUS, self::STATUS_QUEUED );
		$order->save();
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, $args, self::GROUP );
		}
		return true;
	}

	/**
	 * Perform a sync attempt. Runs inside Action Scheduler.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $manual   Manual request.
	 * @return string Resulting status.
	 */
	public function process( $order_id, $manual = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return '';
		}
		if ( $order->get_meta( self::META_IDENTIFIER ) ) {
			return self::STATUS_SYNCED;
		}
		if ( ! $this->lock( $order_id ) ) {
			return (string) $order->get_meta( self::META_STATUS );
		}
		try {
			return $this->attempt( $order, (bool) $manual );
		} finally {
			$this->unlock( $order_id );
		}
	}

	/**
	 * One attempt.
	 *
	 * @param WC_Order $order  Order.
	 * @param bool     $manual Manual.
	 * @return string Status.
	 */
	private function attempt( WC_Order $order, $manual ) {
		$order_id = $order->get_id();

		if ( ! Parcelflare_Settings::has_api_key() ) {
			return $this->give_up( $order, self::STATUS_FAILED, __( 'No Click & Drop API key saved. Add it under WooCommerce > Parcelflare, then retry.', 'parcelflare' ), 'no_api_key' );
		}

		$bypass = static function ( $value, $key ) {
			return ( 'international_policy' === $key && 'hold' === $value ) ? 'send' : $value;
		};
		if ( $manual ) {
			add_filter( 'parcelflare_setting', $bypass, 10, 2 );
		}
		$payload = $this->mapper->map( $order );
		if ( $manual ) {
			remove_filter( 'parcelflare_setting', $bypass, 10 );
		}

		if ( is_wp_error( $payload ) ) {
			$data    = $payload->get_error_data();
			$outcome = is_array( $data ) && isset( $data['outcome'] ) ? $data['outcome'] : 'attention';
			if ( 'skip' === $outcome ) {
				$order->update_meta_data( self::META_STATUS, self::STATUS_SKIPPED );
				$order->update_meta_data( self::META_ERROR, $payload->get_error_message() );
				$order->save();
				Parcelflare_Logger::log( 'info', 'skipped', $payload->get_error_message(), $order_id );
				return self::STATUS_SKIPPED;
			}
			return $this->give_up( $order, self::STATUS_ATTENTION, $payload->get_error_message(), $payload->get_error_code() );
		}
		foreach ( $this->mapper->warnings as $warning ) {
			Parcelflare_Logger::log( 'warning', 'default_weight', $warning, $order_id );
		}

		$client   = $this->client();
		$attempts = (int) $order->get_meta( self::META_ATTEMPTS );

		// A previous attempt may have reached Click & Drop. Look the reference up before creating.
		// Anything other than a definite "not found" must not create: a failed lookup leaves the
		// order for a manual check. Manual sync uses the same path and does not create blindly.
		if ( $this->needs_prior_lookup( $order ) && ! empty( $payload['orderReference'] ) ) {
			$lookup = $client->get_orders_by_reference( array( $payload['orderReference'] ) );
			$linked = $this->match_lookup( $lookup, $payload['orderReference'] );
			if ( is_array( $linked ) ) {
				Parcelflare_Logger::log( 'info', 'recovered', __( 'Order was already in Click & Drop from an earlier attempt; linked it instead of creating a duplicate.', 'parcelflare' ), $order_id, array( 'orderIdentifier' => $linked['orderIdentifier'] ) );
				return $this->mark_synced( $order, $linked );
			}
			if ( 'not_found' !== $lookup->error ) {
				if ( $lookup->ok() ) {
					$lookup->error   = 'unexpected';
					$lookup->message = __( 'Click & Drop did not confirm that this order is missing.', 'parcelflare' );
				}
				return $this->hold_unknown( $order, $lookup );
			}
		}

		++$attempts;
		$order->update_meta_data( self::META_ATTEMPTS, $attempts );
		$order->save();

		$result = $client->create_orders( array( $payload ) );

		if ( $result->ok() ) {
			$data = is_array( $result->data ) ? $result->data : array();
			if ( ! empty( $data['createdOrders'][0]['orderIdentifier'] ) ) {
				return $this->mark_synced( $order, $data['createdOrders'][0] );
			}
			if ( ! empty( $data['failedOrders'][0] ) ) {
				$msg = $this->format_order_errors( $data['failedOrders'][0] );
				return $this->give_up( $order, self::STATUS_ATTENTION, $msg, 'rejected', array( 'errors' => $data['failedOrders'][0]['errors'] ?? array() ) );
			}
			$result->error   = 'unexpected';
			$result->message = __( 'Click & Drop returned an empty response.', 'parcelflare' );
		}

		if ( $result->is_retryable() && $attempts < self::max_attempts() ) {
			$delay = self::retry_delay( $attempts, $result->retry_after );
			$order->update_meta_data( self::META_STATUS, self::STATUS_RETRYING );
			$order->update_meta_data( self::META_ERROR, $result->message );
			$order->update_meta_data( self::META_AMBIGUOUS, $result->is_ambiguous() ? 'yes' : 'no' );
			$order->update_meta_data( self::META_NEXT_RETRY, time() + $delay );
			$order->save();
			as_schedule_single_action(
				time() + $delay,
				self::HOOK,
				array(
					'order_id' => $order_id,
					'manual'   => false,
				),
				self::GROUP
			);
			Parcelflare_Logger::log(
				'warning',
				'retry_scheduled',
				/* translators: 1: attempt, 2: max attempts, 3: error, 4: minutes. */
				sprintf( __( 'Attempt %1$d of %2$d failed: %3$s Retrying in about %4$d min.', 'parcelflare' ), $attempts, self::max_attempts(), rtrim( $result->message, '. ' ) . '.', max( 1, (int) round( $delay / 60 ) ) ),
				$order_id,
				array(
					'http_status' => $result->status,
					'delay'       => $delay,
				)
			);
			return self::STATUS_RETRYING;
		}

		$order->update_meta_data( self::META_AMBIGUOUS, $result->is_ambiguous() ? 'yes' : 'no' );
		if ( 'auth' === $result->error ) {
			update_option( 'parcelflare_auth_failed', time(), false );
		}
		$message = $result->is_retryable()
			/* translators: 1: attempts, 2: error. */
			? sprintf( __( 'Gave up after %1$d attempts. Last error: %2$s', 'parcelflare' ), $attempts, $result->message )
			: $result->message;
		$status = 'validation' === $result->error ? self::STATUS_ATTENTION : self::STATUS_FAILED;
		return $this->give_up(
			$order,
			$status,
			$message,
			$result->error,
			array(
				'http_status' => $result->status,
				'response'    => $result->data,
			)
		);
	}

	/**
	 * Whether this attempt must look the order up before it may create one.
	 *
	 * True after an ambiguous create (timeout or lost response) and while the order
	 * is waiting for a manual check. A manual retry resets the attempt count but
	 * does not clear that flag, so it still looks up first.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function needs_prior_lookup( WC_Order $order ) {
		return 'yes' === (string) $order->get_meta( self::META_AMBIGUOUS ) || self::STATUS_UNKNOWN === (string) $order->get_meta( self::META_STATUS );
	}

	/**
	 * Matching Click & Drop order from a successful lookup, or null.
	 *
	 * @param Parcelflare_Api_Result $lookup    Lookup result.
	 * @param string                 $reference Order reference we asked for.
	 * @return array|null
	 */
	private function match_lookup( Parcelflare_Api_Result $lookup, $reference ) {
		if ( ! $lookup->ok() || ! is_array( $lookup->data ) ) {
			return null;
		}
		foreach ( $lookup->data as $remote ) {
			if ( is_array( $remote ) && isset( $remote['orderReference'], $remote['orderIdentifier'] ) && (string) $remote['orderReference'] === (string) $reference ) {
				return $remote;
			}
		}
		return null;
	}

	/**
	 * Stop automatic retries. The order may already exist in Click & Drop, and the
	 * lookup that would tell us did not succeed. A later manual sync looks up again.
	 *
	 * @param WC_Order               $order  Order.
	 * @param Parcelflare_Api_Result $lookup Failed or inconclusive lookup.
	 * @return string
	 */
	private function hold_unknown( WC_Order $order, Parcelflare_Api_Result $lookup ) {
		$order_id = $order->get_id();
		$why      = $lookup->message ? $lookup->message : __( 'the lookup did not return a definite result', 'parcelflare' );
		$message  = sprintf(
			/* translators: %s: why the Click & Drop lookup failed. */
			__( 'Could not check whether this order is already in Click & Drop (%s), so it was not sent again. Outcome unknown: it needs a manual check. Use Send to Click & Drop when you are ready. That looks the order up again and only creates it if Click & Drop says it is not there.', 'parcelflare' ),
			rtrim( $why, '. ' )
		);
		$order->update_meta_data( self::META_STATUS, self::STATUS_UNKNOWN );
		$order->update_meta_data( self::META_ERROR, $message );
		$order->update_meta_data( self::META_AMBIGUOUS, 'yes' );
		$order->delete_meta_data( self::META_NEXT_RETRY );
		$order->save();
		if ( 'auth' === $lookup->error ) {
			update_option( 'parcelflare_auth_failed', time(), false );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions(
				self::HOOK,
				array(
					'order_id' => $order_id,
					'manual'   => false,
				),
				self::GROUP
			);
			as_unschedule_all_actions(
				self::HOOK,
				array(
					'order_id' => $order_id,
					'manual'   => true,
				),
				self::GROUP
			);
		}
		Parcelflare_Logger::log(
			'warning',
			'lookup_failed',
			$message,
			$order_id,
			array(
				'http_status' => $lookup->status,
				'error'       => $lookup->error,
			)
		);
		Parcelflare_Alerts::raise( $order_id, $message );
		return self::STATUS_UNKNOWN;
	}

	/**
	 * Record success.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $remote CreateOrderResponse / GetOrderInfoResource.
	 * @return string
	 */
	private function mark_synced( WC_Order $order, array $remote ) {
		$identifier = absint( $remote['orderIdentifier'] );
		$order->update_meta_data( self::META_IDENTIFIER, $identifier );
		$order->update_meta_data( self::META_STATUS, self::STATUS_SYNCED );
		$order->update_meta_data( self::META_SYNCED_AT, time() );
		$order->delete_meta_data( self::META_ERROR );
		$order->delete_meta_data( self::META_AMBIGUOUS );
		$order->delete_meta_data( self::META_NEXT_RETRY );
		/* translators: %d: Click & Drop order identifier. */
		$order->add_order_note( sprintf( __( 'Sent to Royal Mail Click & Drop (order %d).', 'parcelflare' ), $identifier ) );
		$order->save();
		delete_option( 'parcelflare_auth_failed' );
		Parcelflare_Alerts::resolve( $order->get_id() );
		/* translators: %d: Click & Drop order identifier. */
		Parcelflare_Logger::log( 'success', 'synced', sprintf( __( 'Sent to Click & Drop as order %d.', 'parcelflare' ), $identifier ), $order->get_id(), array( 'orderIdentifier' => $identifier ) );
		/**
		 * Fires after an order is in Click & Drop.
		 *
		 * @param WC_Order $order  Order.
		 * @param array    $remote API response for the order.
		 */
		do_action( 'parcelflare_order_synced', $order, $remote );
		return self::STATUS_SYNCED;
	}

	/**
	 * Record a terminal failure and alert.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $status  failed|attention.
	 * @param string   $message Message.
	 * @param string   $code    Error code.
	 * @param array    $context Context.
	 * @return string
	 */
	private function give_up( WC_Order $order, $status, $message, $code, array $context = array() ) {
		$order->update_meta_data( self::META_STATUS, $status );
		$order->update_meta_data( self::META_ERROR, $message );
		$order->delete_meta_data( self::META_NEXT_RETRY );
		$order->save();
		Parcelflare_Logger::log( 'error', $code ? $code : 'failed', $message, $order->get_id(), $context );
		Parcelflare_Alerts::raise( $order->get_id(), $message );
		do_action( 'parcelflare_order_sync_failed', $order, $status, $message, $code );
		return $status;
	}

	/**
	 * Human-readable FailedOrderResponse.
	 *
	 * @param array $failed FailedOrderResponse.
	 * @return string
	 */
	private function format_order_errors( array $failed ) {
		$parts = array();
		foreach ( (array) ( $failed['errors'] ?? array() ) as $error ) {
			$fields = array();
			foreach ( (array) ( $error['fields'] ?? array() ) as $field ) {
				if ( ! empty( $field['fieldName'] ) ) {
					$fields[] = $field['fieldName'];
				}
			}
			$parts[] = trim( ( $error['errorMessage'] ?? '' ) . ( $fields ? ' [' . implode( ', ', $fields ) . ']' : '' ) );
		}
		/* translators: %s: error list. */
		return sprintf( __( 'Click & Drop rejected the order: %s', 'parcelflare' ), $parts ? implode( '; ', $parts ) : __( 'no reason given', 'parcelflare' ) );
	}

	/**
	 * Per-order lock (prevents duplicate concurrent sends).
	 *
	 * @param int $order_id Order.
	 * @return bool
	 */
	private function lock( $order_id ) {
		$name = 'parcelflare_lock_' . $order_id;
		if ( add_option( $name, time(), '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( $name );
		if ( $since && $since < time() - 5 * MINUTE_IN_SECONDS ) {
			update_option( $name, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Release lock.
	 *
	 * @param int $order_id Order.
	 */
	private function unlock( $order_id ) {
		delete_option( 'parcelflare_lock_' . $order_id );
	}
}
