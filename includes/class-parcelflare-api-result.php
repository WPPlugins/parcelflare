<?php
/**
 * Value object for an API call outcome.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Result of a Click & Drop API request.
 */
class Parcelflare_Api_Result {

	/** @var int HTTP status (0 = transport error). */
	public $status = 0;

	/** @var mixed Decoded JSON body. */
	public $data = null;

	/** @var string Error category: '', transport, auth, feature, rate_limit, server, validation, not_found, unexpected. */
	public $error = '';

	/** @var string Human readable message. */
	public $message = '';

	/** @var int Seconds suggested by Retry-After (0 if none). */
	public $retry_after = 0;

	/** @var int[] Order identifiers Click & Drop reported as not existing (error code 2). */
	public $missing_ids = array();

	/** @var string[] Order references Click & Drop reported as not existing (error code 3). */
	public $missing_references = array();

	/** @var int|null x-ratelimit-remaining header value, if sent. */
	public $rate_remaining = null;

	/**
	 * Build from a wp_remote_request() response.
	 *
	 * @param array|WP_Error $response Response.
	 * @return self
	 */
	public static function from_response( $response ) {
		$r = new self();
		if ( is_wp_error( $response ) ) {
			$r->error   = 'transport';
			$r->message = $response->get_error_message();
			return $r;
		}
		$r->status = (int) wp_remote_retrieve_response_code( $response );
		$body      = wp_remote_retrieve_body( $response );
		$r->data   = '' === $body ? null : json_decode( $body, true );
		$api_msg   = is_array( $r->data ) && isset( $r->data['message'] ) ? (string) $r->data['message'] : '';
		$remaining = wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
		if ( '' !== $remaining && is_numeric( $remaining ) ) {
			$r->rate_remaining = (int) $remaining;
		}

		if ( $r->status >= 200 && $r->status < 300 ) {
			return $r;
		}
		if ( 401 === $r->status ) {
			// Live API: 401 has an empty body.
			$r->error   = 'auth';
			$r->message = $api_msg ? $api_msg : __( 'Click & Drop rejected the API key (HTTP 401).', 'parcelflare' );
		} elseif ( 403 === $r->status ) {
			// Live API: 403 means the key is valid but the account lacks the feature, e.g. {"message":"Forbidden (Feature not available)"}.
			$r->error = 'feature';
			/* translators: %s: error message from the API. */
			$r->message = sprintf( __( 'This Click & Drop account cannot use this feature: %s', 'parcelflare' ), $api_msg ? $api_msg : __( 'forbidden (HTTP 403)', 'parcelflare' ) );
		} elseif ( 429 === $r->status ) {
			$r->error       = 'rate_limit';
			$r->retry_after = absint( wp_remote_retrieve_header( $response, 'retry-after' ) );
			$r->message     = __( 'Click & Drop rate limit reached (HTTP 429).', 'parcelflare' );
		} elseif ( $r->status >= 500 || 408 === $r->status ) {
			$r->error = 'server';
			/* translators: %d: HTTP status code. */
			$r->message = sprintf( __( 'Click & Drop server error (HTTP %d).', 'parcelflare' ), $r->status ) . ( $api_msg ? ' ' . $api_msg : '' );
		} elseif ( 404 === $r->status ) {
			$r->error   = 'not_found';
			$r->message = $api_msg ? $api_msg : __( 'Not found.', 'parcelflare' );
		} elseif ( 400 === $r->status ) {
			self::parse_bad_request( $r, $api_msg );
		} else {
			$r->error = 'unexpected';
			/* translators: %d: HTTP status code. */
			$r->message = sprintf( __( 'Unexpected response from Click & Drop (HTTP %d).', 'parcelflare' ), $r->status );
		}
		return $r;
	}

	/**
	 * Interpret a 400. GET /orders/{ids} reports unknown orders as a 400 with a JSON array of
	 * OrderErrorResponse objects (code 2 = id does not exist, 3 = reference does not exist,
	 * 1 = summary "some or all ... invalid", 4 = malformed identifier). Other endpoints send {"message": "..."}
	 * or {"errors": [...]}.
	 *
	 * @param self   $r       Result being built.
	 * @param string $api_msg Top-level message, if any.
	 */
	private static function parse_bad_request( self $r, $api_msg ) {
		$entries = array();
		if ( is_array( $r->data ) && isset( $r->data[0] ) ) {
			$entries = $r->data;
		} elseif ( is_array( $r->data ) && isset( $r->data['errors'] ) && is_array( $r->data['errors'] ) ) {
			$entries = $r->data['errors'];
		}
		$messages  = array();
		$all_known = ! empty( $entries );
		foreach ( $entries as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$code = isset( $e['code'] ) ? (string) $e['code'] : '';
			if ( '2' === $code && isset( $e['accountOrderNumber'] ) ) {
				$r->missing_ids[] = (int) $e['accountOrderNumber'];
			} elseif ( '3' === $code && isset( $e['channelOrderReference'] ) ) {
				$r->missing_references[] = (string) $e['channelOrderReference'];
			} elseif ( '1' !== $code ) {
				$all_known = false;
			}
			if ( '1' !== $code && ! empty( $e['message'] ) ) {
				$messages[] = (string) $e['message'];
			}
		}
		$messages = array_values( array_unique( $messages ) );
		if ( $all_known && ( $r->missing_ids || $r->missing_references ) ) {
			$r->error   = 'not_found';
			$r->message = implode( ' ', $messages );
			return;
		}
		$r->error = 'validation';
		if ( $api_msg ) {
			$messages = array( $api_msg );
		}
		/* translators: %s: error message from the API. */
		$r->message = sprintf( __( 'Click & Drop rejected the request: %s', 'parcelflare' ), $messages ? implode( ' ', array_slice( $messages, 0, 5 ) ) : __( 'bad request', 'parcelflare' ) );
	}

	/**
	 * Whether the call succeeded.
	 *
	 * @return bool
	 */
	public function ok() {
		return '' === $this->error;
	}

	/**
	 * Whether the failure is transient and worth retrying.
	 *
	 * @return bool
	 */
	public function is_retryable() {
		return in_array( $this->error, array( 'transport', 'rate_limit', 'server', 'unexpected' ), true );
	}

	/**
	 * Whether the request may have reached Click & Drop (so a duplicate is possible on retry).
	 *
	 * @return bool
	 */
	public function is_ambiguous() {
		return in_array( $this->error, array( 'transport', 'server' ), true );
	}
}
