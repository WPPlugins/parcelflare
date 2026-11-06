<?php
/**
 * Settings storage, defaults and sanitisation.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the single `parcelflare_settings` option.
 */
class Parcelflare_Settings {

	const OPTION = 'parcelflare_settings';

	const PRODUCTION_BASE_URL = 'https://api.parcel.royalmail.com/api/v1';

	/** Package formats documented by the Click & Drop API (ShipmentPackageRequest). */
	const PACKAGE_FORMATS = array( 'undefined', 'letter', 'largeLetter', 'smallParcel', 'mediumParcel', 'largeParcel', 'parcel', 'documents' );

	/** Customs declaration categories documented by the API (ProductItemRequest). */
	const CUSTOMS_CATEGORIES = array( 'none', 'gift', 'commercialSample', 'documents', 'other', 'returnedGoods', 'commercialSaleOfGoods', 'eCommerceSaleOfGoods' );

	/** Delivery terms documented by the API (CreateOrderRequest.deliveryTerm). */
	const DELIVERY_TERMS = array( 'DDU_DAP', 'DDP', 'IOSS_DDP', 'IOSS_DDU', 'DTP', 'IOSS_DTP' );

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'api_key'               => '',
			'api_base_url'          => self::PRODUCTION_BASE_URL,
			'auth_scheme'           => 'raw',
			'country_code_format'   => 'iso2',
			'enabled'               => 'yes',
			'trigger_statuses'      => array( 'processing' ),
			'reference_prefix'      => '',
			'default_item_weight'   => 500,
			'packaging_weight'      => 0,
			'missing_weight_policy' => 'default',
			'package_format'        => 'auto',
			'large_letter_max'      => 750,
			'small_parcel_max'      => 2000,
			'service_map'           => '',
			'sender_name'           => '',
			'sender_phone'          => '',
			'sender_email'          => '',
			'share_customer_email'  => 'yes',
			'include_customer_note' => 'yes',
			'international_policy'  => 'send',
			'origin_country'        => 'GB',
			'customs_category'      => 'eCommerceSaleOfGoods',
			'delivery_term'         => '',
			'ioss_number'           => '',
			'alert_email'           => '',
			'email_alerts'          => 'yes',
			'max_attempts'          => 10,
			'log_retention_days'    => 90,
			'health_check'          => 'yes',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * Single setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all   = self::all();
		$value = isset( $all[ $key ] ) ? $all[ $key ] : null;
		/**
		 * Filters a single setting value.
		 *
		 * @param mixed  $value Value.
		 * @param string $key   Setting key.
		 */
		return apply_filters( 'parcelflare_setting', $value, $key );
	}

	/**
	 * Update one or more settings (sanitised).
	 *
	 * @param array $values Values to merge.
	 */
	public static function update( array $values ) {
		$merged = self::sanitize( array_merge( self::all(), $values ), false );
		update_option( self::OPTION, $merged, false );
		self::flush();
	}

	/**
	 * Clear the in-memory cache.
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Whether an API key is configured.
	 *
	 * @return bool
	 */
	public static function has_api_key() {
		return '' !== (string) self::get( 'api_key' );
	}

	/**
	 * Recipient address for alert emails.
	 *
	 * @return string
	 */
	public static function alert_email() {
		$email = (string) self::get( 'alert_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * Sanitise raw input (used by register_setting and update()).
	 *
	 * @param mixed $input             Raw input.
	 * @param bool  $from_settings_form Whether this came from the settings form (keeps saved key when field left blank).
	 * @return array
	 */
	public static function sanitize( $input, $from_settings_form = true ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$current  = get_option( self::OPTION, array() );
		$current  = is_array( $current ) ? $current : array();
		$out      = array();

		// API key: the form shows a blank password field; blank means "keep existing".
		$key = isset( $input['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $input['api_key'] ) ) ) : '';
		if ( $from_settings_form && '' === $key && empty( $input['api_key_clear'] ) ) {
			$key = isset( $current['api_key'] ) ? (string) $current['api_key'] : '';
		}
		$out['api_key'] = $key;

		$url                 = isset( $input['api_base_url'] ) ? esc_url_raw( trim( (string) $input['api_base_url'] ), array( 'https', 'http' ) ) : '';
		$out['api_base_url'] = $url ? untrailingslashit( $url ) : self::PRODUCTION_BASE_URL;

		$out['auth_scheme'] = ( isset( $input['auth_scheme'] ) && 'bearer' === $input['auth_scheme'] ) ? 'bearer' : 'raw';

		$out['country_code_format'] = ( isset( $input['country_code_format'] ) && 'iso3' === $input['country_code_format'] ) ? 'iso3' : 'iso2';

		foreach ( array( 'enabled', 'share_customer_email', 'include_customer_note', 'email_alerts', 'health_check' ) as $flag ) {
			$out[ $flag ] = ( isset( $input[ $flag ] ) && in_array( $input[ $flag ], array( 'yes', '1', 1, true ), true ) ) ? 'yes' : 'no';
		}

		$statuses                = isset( $input['trigger_statuses'] ) ? (array) $input['trigger_statuses'] : array();
		$valid                   = function_exists( 'wc_get_order_statuses' ) ? array_map( array( __CLASS__, 'strip_wc_prefix' ), array_keys( wc_get_order_statuses() ) ) : array( 'processing', 'on-hold', 'completed' );
		$out['trigger_statuses'] = array_values( array_intersect( array_map( 'sanitize_key', $statuses ), $valid ) );

		$out['reference_prefix'] = substr( preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) ( isset( $input['reference_prefix'] ) ? $input['reference_prefix'] : '' ) ), 0, 10 );

		// Weight ranges follow the Click & Drop API (30 kg per package). Retry attempts and log retention
		// have a lower bound only: the site owner chooses any value.
		foreach ( array(
			'default_item_weight' => array( 1, 30000 ),
			'packaging_weight'    => array( 0, 5000 ),
			'large_letter_max'    => array( 1, 30000 ),
			'small_parcel_max'    => array( 1, 30000 ),
			'max_attempts'        => array( 1, null ),
			'log_retention_days'  => array( 0, null ), // 0 = keep the log forever.
		) as $int_key => $range ) {
			$value           = isset( $input[ $int_key ] ) && '' !== $input[ $int_key ] ? absint( $input[ $int_key ] ) : $defaults[ $int_key ];
			$value           = max( $range[0], $value );
			$out[ $int_key ] = null === $range[1] ? $value : min( $range[1], $value );
		}

		$out['missing_weight_policy'] = ( isset( $input['missing_weight_policy'] ) && 'hold' === $input['missing_weight_policy'] ) ? 'hold' : 'default';

		$format                = isset( $input['package_format'] ) ? (string) $input['package_format'] : 'auto';
		$out['package_format'] = ( 'auto' === $format || in_array( $format, self::PACKAGE_FORMATS, true ) ) ? $format : 'auto';

		$out['service_map'] = isset( $input['service_map'] ) ? sanitize_textarea_field( wp_unslash( $input['service_map'] ) ) : '';

		$out['sender_name']  = isset( $input['sender_name'] ) ? substr( sanitize_text_field( wp_unslash( $input['sender_name'] ) ), 0, 250 ) : '';
		$out['sender_phone'] = isset( $input['sender_phone'] ) ? substr( sanitize_text_field( wp_unslash( $input['sender_phone'] ) ), 0, 25 ) : '';
		$sender_email        = isset( $input['sender_email'] ) ? sanitize_email( wp_unslash( $input['sender_email'] ) ) : '';
		$out['sender_email'] = is_email( $sender_email ) ? $sender_email : '';

		$policy                      = isset( $input['international_policy'] ) ? (string) $input['international_policy'] : 'send';
		$out['international_policy'] = in_array( $policy, array( 'send', 'hold', 'skip' ), true ) ? $policy : 'send';

		$origin                = isset( $input['origin_country'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $input['origin_country'] ) ) : 'GB';
		$out['origin_country'] = ( strlen( $origin ) >= 2 && strlen( $origin ) <= 3 ) ? $origin : 'GB';

		$category                = isset( $input['customs_category'] ) ? (string) $input['customs_category'] : 'eCommerceSaleOfGoods';
		$out['customs_category'] = in_array( $category, self::CUSTOMS_CATEGORIES, true ) ? $category : 'eCommerceSaleOfGoods';

		$term                 = isset( $input['delivery_term'] ) ? (string) $input['delivery_term'] : '';
		$out['delivery_term'] = in_array( $term, self::DELIVERY_TERMS, true ) ? $term : '';

		$out['ioss_number'] = isset( $input['ioss_number'] ) ? substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) $input['ioss_number'] ), 0, 50 ) : '';

		$alert              = isset( $input['alert_email'] ) ? sanitize_email( wp_unslash( $input['alert_email'] ) ) : '';
		$out['alert_email'] = is_email( $alert ) ? $alert : '';

		/**
		 * Lets extensions sanitise extra keys.
		 *
		 * @param array $out   Sanitised values.
		 * @param array $input Raw input.
		 */
		return apply_filters( 'parcelflare_sanitize_settings', $out, $input );
	}

	/**
	 * Strip the wc- prefix from a status key.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function strip_wc_prefix( $status ) {
		return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/**
	 * Parse the "shipping method = service code" map.
	 *
	 * @return array<string,string> Lowercased method id / title => service code.
	 */
	public static function service_map() {
		$map = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) self::get( 'service_map' ) ) as $line ) {
			if ( false === strpos( $line, '=' ) ) {
				continue;
			}
			list( $method, $code ) = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( '' !== $method && '' !== $code ) {
				$map[ strtolower( $method ) ] = substr( $code, 0, 10 );
			}
		}
		return $map;
	}
}
