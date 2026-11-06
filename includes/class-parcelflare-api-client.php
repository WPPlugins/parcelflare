<?php
/**
 * Thin client for the Royal Mail Click & Drop REST API v1.
 *
 * @see https://api.parcel.royalmail.com/ (OpenAPI: /doc/v1/click-and-drop-api-v1.yaml)
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Click & Drop API client.
 */
class Parcelflare_Api_Client {

	/** Documented rate limit is 2 calls per second; we space calls by at least this many microseconds. */
	const MIN_INTERVAL_US = 550000;

	/** Documented maximum number of identifiers per GET /orders/{orderIdentifiers}. */
	const MAX_IDENTIFIERS = 100;

	/** @var string */
	private $api_key;

	/** @var string */
	private $base_url;

	/** @var string raw|bearer */
	private $auth_scheme;

	/** @var float Microtime of last call in this process. */
	private static $last_call = 0.0;

	/**
	 * Constructor.
	 *
	 * @param string|null $api_key     Key (defaults to settings).
	 * @param string|null $base_url    Base URL (defaults to settings).
	 * @param string|null $auth_scheme raw|bearer (defaults to settings).
	 */
	public function __construct( $api_key = null, $base_url = null, $auth_scheme = null ) {
		$this->api_key     = null === $api_key ? (string) Parcelflare_Settings::get( 'api_key' ) : (string) $api_key;
		$this->base_url    = untrailingslashit( null === $base_url ? (string) Parcelflare_Settings::get( 'api_base_url' ) : (string) $base_url );
		$this->auth_scheme = null === $auth_scheme ? (string) Parcelflare_Settings::get( 'auth_scheme' ) : (string) $auth_scheme;
	}

	/**
	 * GET /version — used for "Test connection". Note: the spec lists this endpoint as unauthenticated,
	 * so we additionally call GET /orders?pageSize=1 to verify the key.
	 *
	 * @return Parcelflare_Api_Result
	 */
	public function check_credentials() {
		return $this->request( 'GET', '/orders?pageSize=1' );
	}

	/**
	 * POST /orders.
	 *
	 * @param array $orders List of CreateOrderRequest arrays (max 2000 per the docs; we send small batches).
	 * @return Parcelflare_Api_Result
	 */
	public function create_orders( array $orders ) {
		return $this->request( 'POST', '/orders', array( 'items' => array_values( $orders ) ) );
	}

	/**
	 * GET /orders/{orderIdentifiers} by numeric identifiers.
	 *
	 * @param int[] $identifiers Up to 100 order identifiers.
	 * @return Parcelflare_Api_Result
	 */
	public function get_orders_by_id( array $identifiers ) {
		$ids = array_slice( array_filter( array_map( 'absint', $identifiers ) ), 0, self::MAX_IDENTIFIERS );
		return $this->request( 'GET', '/orders/' . implode( ';', $ids ) );
	}

	/**
	 * GET /orders/{orderIdentifiers} by order reference. References must be double-quoted and URL-encoded.
	 *
	 * @param string[] $references References.
	 * @return Parcelflare_Api_Result
	 */
	public function get_orders_by_reference( array $references ) {
		$parts = array();
		foreach ( array_slice( $references, 0, self::MAX_IDENTIFIERS ) as $ref ) {
			$parts[] = rawurlencode( '"' . $ref . '"' );
		}
		return $this->request( 'GET', '/orders/' . implode( ';', $parts ) );
	}

	/**
	 * Service codes available to this account (read-only look-ups). Pay-as-you-go (OLP) accounts get their codes
	 * from GET /services/olp; contract (OBA) accounts from GET /services. Both require alpha-3 country codes.
	 *
	 * @param string $postcode Optional UK postcode (GET /services needs one for GBR).
	 * @return array<string,string> Service code => name (empty if none or on error).
	 */
	public function get_service_codes( $postcode = '' ) {
		$codes = array();
		$olp   = $this->request(
			'GET',
			'/services/olp?' . http_build_query(
				array(
					'country' => 'GBR',
					'weight'  => 1000,
				)
			)
		);
		if ( $olp->ok() && isset( $olp->data['services'] ) && is_array( $olp->data['services'] ) ) {
			foreach ( $olp->data['services'] as $svc ) {
				if ( ! empty( $svc['serviceCode'] ) ) {
					$codes[ (string) $svc['serviceCode'] ] = isset( $svc['serviceName'] ) ? (string) $svc['serviceName'] : '';
				}
			}
		}
		$query = array( 'destinationCountryCode' => 'GBR' );
		if ( '' !== $postcode ) {
			$query['destinationPostcode'] = $postcode;
		}
		$oba = $this->request( 'GET', '/services?' . http_build_query( $query ) );
		if ( $oba->ok() && is_array( $oba->data ) ) {
			foreach ( $oba->data as $svc ) {
				if ( is_array( $svc ) && ! empty( $svc['serviceCode'] ) ) {
					$codes[ (string) $svc['serviceCode'] ] = isset( $svc['serviceName'] ) ? (string) $svc['serviceName'] : '';
				}
			}
		}
		return $codes;
	}

	/**
	 * Perform a request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path relative to base URL.
	 * @param array|null $body   JSON body.
	 * @return Parcelflare_Api_Result
	 */
	public function request( $method, $path, $body = null ) {
		if ( '' === $this->api_key ) {
			$r          = new Parcelflare_Api_Result();
			$r->error   = 'auth';
			$r->message = __( 'No Click & Drop API key has been saved yet.', 'parcelflare' );
			return $r;
		}
		$this->throttle();
		$args = array(
			'method'  => $method,
			'timeout' => (int) apply_filters( 'parcelflare_http_timeout', 20 ),
			'headers' => array(
				'Authorization' => 'bearer' === $this->auth_scheme ? 'Bearer ' . $this->api_key : $this->api_key,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'User-Agent'    => 'Parcelflare/' . PARCELFLARE_VERSION . '; ' . home_url( '/' ),
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		/**
		 * Filters request args before sending (e.g. proxies).
		 *
		 * @param array  $args   wp_remote_request args.
		 * @param string $method Method.
		 * @param string $path   Path.
		 */
		$args = apply_filters( 'parcelflare_http_request_args', $args, $method, $path );
		// wp_remote_request (not wp_safe_remote_request): the base URL is admin-configured and may be a local mock.
		$response = wp_remote_request( $this->base_url . $path, $args );
		return Parcelflare_Api_Result::from_response( $response );
	}

	/**
	 * Keep below the documented 2 requests/second.
	 */
	private function throttle() {
		$now  = microtime( true );
		$wait = (int) ( self::MIN_INTERVAL_US - ( $now - self::$last_call ) * 1000000 );
		if ( self::$last_call > 0 && $wait > 0 && apply_filters( 'parcelflare_throttle_enabled', true ) ) {
			usleep( $wait );
		}
		self::$last_call = microtime( true );
	}
}
