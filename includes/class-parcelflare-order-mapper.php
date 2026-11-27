<?php
/**
 * Maps a WooCommerce order to a Click & Drop CreateOrderRequest.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order mapper.
 */
class Parcelflare_Order_Mapper {

	/** Documented maximum package weight (ShipmentPackageRequest.weightInGrams). */
	const MAX_WEIGHT_G = 30000;

	/** Product meta keys for customs data (core feature). */
	const META_HS_CODE                      = '_parcelflare_hs_code';
	const META_FORMAT                       = '_parcelflare_package_format';
	const FORMAT_RANK                       = array( 'letter', 'largeLetter', 'smallParcel', 'mediumParcel', 'largeParcel', 'parcel' );
	const META_ORIGIN                       = '_parcelflare_origin_country';
	const META_CUSTOMS_DESC                 = '_parcelflare_customs_description';
	const META_MANUFACTURER_ID              = '_parcelflare_manufacturer_id';
	const META_STANDARDISED_MANUFACTURER_ID = '_parcelflare_standardised_manufacturer_id';

	/** ProductItemRequest manufacturer-id maxLength (both the standardised and non-standardised fields). */
	const MANUFACTURER_ID_MAX = 50;

	/**
	 * Warnings collected during the last map() call (e.g. default weights applied).
	 *
	 * @var string[]
	 */
	public $warnings = array();

	/**
	 * Build the payload.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error Payload, or WP_Error with data['outcome'] = 'skip'|'attention'.
	 */
	public function map( WC_Order $order ) {
		$this->warnings = array();

		$shippable = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();
			if ( ! $product || $product->needs_shipping() ) {
				$shippable[] = $item;
			}
		}
		if ( ! $shippable ) {
			return $this->error( 'no_shipping', __( 'Order has no items that need shipping.', 'parcelflare' ), 'skip' );
		}

		$use_shipping = $order->has_shipping_address();
		$country      = strtoupper( $use_shipping ? $order->get_shipping_country() : $order->get_billing_country() );
		if ( '' === $country ) {
			$country = strtoupper( (string) WC()->countries->get_base_country() );
		}
		$international = self::requires_customs( $country );

		if ( $international ) {
			$policy = Parcelflare_Settings::get( 'international_policy' );
			if ( 'skip' === $policy ) {
				/* translators: %s: country code. */
				return $this->error( 'international_skip', sprintf( __( 'International order to %s skipped (per settings).', 'parcelflare' ), $country ), 'skip' );
			}
			if ( 'hold' === $policy ) {
				/* translators: %s: country code. */
				return $this->error( 'international_hold', sprintf( __( 'International order to %s held for manual review (per settings). Use "Send now" to sync it.', 'parcelflare' ), $country ), 'attention' );
			}
		}

		$address = $this->address( $order, $use_shipping ? 'shipping' : 'billing', $country );
		$missing = array();
		foreach ( array( 'addressLine1', 'city' ) as $required ) {
			if ( empty( $address[ $required ] ) ) {
				$missing[] = $required;
			}
		}
		if ( 'GB' === $country && empty( $address['postcode'] ) ) {
			$missing[] = 'postcode';
		}
		if ( $missing ) {
			/* translators: %s: list of field names. */
			return $this->error( 'invalid_address', sprintf( __( 'Delivery address is incomplete (missing: %s).', 'parcelflare' ), implode( ', ', $missing ) ), 'attention' );
		}

		// Contents + weight.
		$contents       = array();
		$total_weight   = 0;
		$default_weight = (int) Parcelflare_Settings::get( 'default_item_weight' );
		$missing_weight = array();
		$min_format     = '';
		foreach ( $shippable as $item ) {
			$product    = $item->get_product();
			$min_format = $this->larger_format( $min_format, self::product_format( $product ) );
			$qty        = max( 1, (int) $item->get_quantity() );
			$unit_g     = 0;
			if ( $product && '' !== (string) $product->get_weight() && (float) $product->get_weight() > 0 ) {
				$unit_g = (int) ceil( wc_get_weight( (float) $product->get_weight(), 'g' ) );
			}
			if ( $unit_g <= 0 ) {
				$missing_weight[] = $item->get_name();
				$unit_g           = $default_weight;
			}
			$total_weight += $unit_g * $qty;

			$line = array(
				'name'              => self::trunc( $item->get_name(), 800 ),
				'quantity'          => min( 999999, $qty ),
				'unitValue'         => self::money( (float) $item->get_total() / $qty ),
				'unitWeightInGrams' => min( 999999, $unit_g ),
			);
			$sku  = $product ? (string) $product->get_sku() : '';
			if ( '' !== $sku ) {
				$line['SKU'] = self::trunc( $sku, 100 );
			}
			if ( $international ) {
				$line = array_merge( $line, $this->customs_fields( $product, $item ) );
			}
			/**
			 * Filters a single contents line.
			 *
			 * @param array         $line    ProductItemRequest.
			 * @param WC_Order_Item $item    Order item.
			 * @param WC_Order      $order   Order.
			 */
			$contents[] = apply_filters( 'parcelflare_order_payload_item', array_filter( $line, array( __CLASS__, 'not_empty' ) ), $item, $order );
		}

		if ( $missing_weight ) {
			if ( 'hold' === Parcelflare_Settings::get( 'missing_weight_policy' ) ) {
				/* translators: %s: product names. */
				return $this->error( 'missing_weight', sprintf( __( 'Products without a weight: %s. Add weights or switch the missing-weight setting to use the default weight.', 'parcelflare' ), implode( ', ', $missing_weight ) ), 'attention' );
			}
			/* translators: 1: grams, 2: product names. */
			$this->warnings[] = sprintf( __( 'Default weight of %1$dg per item used for: %2$s', 'parcelflare' ), $default_weight, implode( ', ', $missing_weight ) );
		}

		$total_weight += (int) Parcelflare_Settings::get( 'packaging_weight' );
		$total_weight  = max( 1, $total_weight );
		if ( $total_weight > self::MAX_WEIGHT_G ) {
			/* translators: %d: weight in grams. */
			return $this->error( 'overweight', sprintf( __( 'Order weighs %dg, above the 30,000g per-package limit of the Click & Drop API. Split it into several packages in Click & Drop manually.', 'parcelflare' ), $total_weight ), 'attention' );
		}

		$recipient = array( 'address' => $address );
		$phone     = $use_shipping && method_exists( $order, 'get_shipping_phone' ) && $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
		if ( $phone ) {
			$recipient['phoneNumber'] = self::trunc( $phone, 25 );
		}
		$share_email = 'yes' === Parcelflare_Settings::get( 'share_customer_email' );
		if ( $share_email && is_email( $order->get_billing_email() ) ) {
			$recipient['emailAddress'] = self::trunc( $order->get_billing_email(), 254 );
		}

		$subtotal = 0.0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$subtotal += (float) $item->get_total();
		}
		$fees = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$fees += (float) $fee->get_total();
		}

		$payload = array(
			'orderReference'      => self::reference( $order ),
			'recipient'           => $recipient,
			'sender'              => $this->sender(),
			'billing'             => $this->billing( $order, $share_email ),
			'packages'            => array(
				array(
					'weightInGrams'           => $total_weight,
					'packageFormatIdentifier' => $this->package_format( $total_weight, $min_format ),
					'contents'                => $contents,
				),
			),
			'orderDate'           => self::iso_date( $order->get_date_created() ),
			'subtotal'            => self::money( max( 0, $subtotal ) ),
			'shippingCostCharged' => self::money( max( 0, (float) $order->get_shipping_total() ) ),
			'otherCosts'          => self::money( max( 0, $fees ) ),
			'orderTax'            => self::money( max( 0, (float) $order->get_total_tax() ) ),
			'total'               => self::money( max( 0, (float) $order->get_total() ) ),
			'currencyCode'        => self::trunc( $order->get_currency(), 3 ),
			'postageDetails'      => $this->postage( $order, $country, $international, $share_email ),
		);

		if ( 'yes' === Parcelflare_Settings::get( 'include_customer_note' ) && $order->get_customer_note() ) {
			$payload['specialInstructions'] = self::trunc( wp_strip_all_tags( $order->get_customer_note() ), 500 );
		}
		if ( $international && Parcelflare_Settings::get( 'delivery_term' ) ) {
			$payload['deliveryTerm'] = Parcelflare_Settings::get( 'delivery_term' );
		}
		if ( ! $payload['otherCosts'] ) {
			unset( $payload['otherCosts'] );
		}
		$payload = array_filter( $payload, array( __CLASS__, 'not_empty' ) );

		/**
		 * Filters the final CreateOrderRequest payload.
		 *
		 * @param array    $payload Payload.
		 * @param WC_Order $order   Order.
		 */
		return apply_filters( 'parcelflare_order_payload', $payload, $order );
	}

	/**
	 * Destinations that need customs data. GB and Isle of Man share a customs territory; Channel Islands do not.
	 *
	 * @param string $country ISO country code.
	 * @return bool
	 */
	public static function requires_customs( $country ) {
		return (bool) apply_filters( 'parcelflare_requires_customs', ! in_array( strtoupper( $country ), array( 'GB', 'IM' ), true ), $country );
	}

	/**
	 * Order reference. Click & Drop splits look-ups on ';' (even when percent-encoded) and references are wrapped in
	 * double quotes, so neither character may appear in a reference.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function reference( WC_Order $order ) {
		$ref = str_replace( array( ';', '"' ), '-', Parcelflare_Settings::get( 'reference_prefix' ) . $order->get_order_number() );
		return self::trunc( $ref, 40 );
	}

	/**
	 * AddressRequest.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $type    shipping|billing.
	 * @param string   $country Country.
	 * @return array
	 */
	private function address( WC_Order $order, $type, $country ) {
		$get  = static function ( $field ) use ( $order, $type ) {
			$method = "get_{$type}_{$field}";
			return method_exists( $order, $method ) ? trim( (string) $order->$method() ) : '';
		};
		$name = trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		$state  = $get( 'state' );
		$states = WC()->countries->get_states( $country );
		if ( $state && is_array( $states ) && isset( $states[ $state ] ) ) {
			$state = html_entity_decode( $states[ $state ], ENT_QUOTES, 'UTF-8' );
		}
		return array_filter(
			array(
				'fullName'     => self::trunc( $name, 210 ),
				'companyName'  => self::trunc( $get( 'company' ), 100 ),
				'addressLine1' => self::trunc( $get( 'address_1' ), 100 ),
				'addressLine2' => self::trunc( $get( 'address_2' ), 100 ),
				'city'         => self::trunc( $get( 'city' ), 100 ),
				'county'       => self::trunc( $state, 100 ),
				'postcode'     => self::trunc( strtoupper( $get( 'postcode' ) ), 20 ),
				'countryCode'  => self::trunc( Parcelflare_Countries::for_order( $country ), 3 ),
			),
			array( __CLASS__, 'not_empty' )
		);
	}

	/**
	 * BillingDetailsRequest.
	 *
	 * @param WC_Order $order       Order.
	 * @param bool     $share_email Include email.
	 * @return array
	 */
	private function billing( WC_Order $order, $share_email ) {
		$country = strtoupper( $order->get_billing_country() );
		if ( ! $order->get_billing_address_1() || ! $order->get_billing_city() || ! $country ) {
			return array();
		}
		$billing = array( 'address' => $this->address( $order, 'billing', $country ) );
		if ( $order->get_billing_phone() ) {
			$billing['phoneNumber'] = self::trunc( $order->get_billing_phone(), 25 );
		}
		if ( $share_email && is_email( $order->get_billing_email() ) ) {
			$billing['emailAddress'] = self::trunc( $order->get_billing_email(), 254 );
		}
		return $billing;
	}

	/**
	 * SenderDetailsRequest.
	 *
	 * @return array
	 */
	private function sender() {
		$name = (string) Parcelflare_Settings::get( 'sender_name' );
		return array_filter(
			array(
				'tradingName'  => self::trunc( '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 250 ),
				'phoneNumber'  => self::trunc( (string) Parcelflare_Settings::get( 'sender_phone' ), 25 ),
				'emailAddress' => self::trunc( (string) Parcelflare_Settings::get( 'sender_email' ), 254 ),
			),
			array( __CLASS__, 'not_empty' )
		);
	}

	/**
	 * PostageDetailsRequest.
	 *
	 * @param WC_Order $order         Order.
	 * @param string   $country       Destination.
	 * @param bool     $international Customs needed.
	 * @param bool     $share_email   Customer email shared.
	 * @return array
	 */
	private function postage( WC_Order $order, $country, $international, $share_email ) {
		$postage = array();
		if ( $share_email ) {
			$postage['sendNotificationsTo'] = 'recipient';
		}
		$map = Parcelflare_Settings::service_map();
		if ( $map ) {
			foreach ( $order->get_shipping_methods() as $method ) {
				$keys = array(
					strtolower( $method->get_method_id() . ':' . $method->get_instance_id() ),
					strtolower( $method->get_method_id() ),
					strtolower( $method->get_name() ),
				);
				foreach ( $keys as $key ) {
					if ( isset( $map[ $key ] ) ) {
						$postage['serviceCode'] = $map[ $key ];
						break 2;
					}
				}
			}
		}
		$ioss = (string) Parcelflare_Settings::get( 'ioss_number' );
		if ( $international && $ioss && in_array( $country, WC()->countries->get_european_union_countries(), true ) ) {
			$postage['IOSSNumber'] = $ioss;
		}
		return $postage;
	}

	/**
	 * Customs fields for a contents line.
	 *
	 * @param WC_Product|false $product Product.
	 * @param WC_Order_Item    $item    Item.
	 * @return array
	 */
	private function customs_fields( $product, $item ) {
		$meta   = static function ( $key ) use ( $product ) {
			if ( ! $product ) {
				return '';
			}
			$value = (string) $product->get_meta( $key );
			if ( '' === $value && $product->get_parent_id() ) {
				$parent = wc_get_product( $product->get_parent_id() );
				$value  = $parent ? (string) $parent->get_meta( $key ) : '';
			}
			return trim( $value );
		};
		$desc   = $meta( self::META_CUSTOMS_DESC );
		$origin = strtoupper( $meta( self::META_ORIGIN ) );
		$fields = array(
			'customsDescription'         => self::trunc( '' !== $desc ? $desc : $item->get_name(), 50 ),
			'customsCode'                => self::trunc( preg_replace( '/[^0-9]/', '', $meta( self::META_HS_CODE ) ), 10 ),
			'originCountryCode'          => self::trunc( Parcelflare_Countries::for_order( '' !== $origin ? $origin : (string) Parcelflare_Settings::get( 'origin_country' ) ), 3 ),
			'customsDeclarationCategory' => (string) Parcelflare_Settings::get( 'customs_category' ),
		);
		// The API requires NonStandardisedManufacturerId for EU e-commerce goods, separately from SKU.
		// It does not say a SKU may stand in for it, so a blank value is left off the line.
		// StandardisedManufacturerId (GTIN/EAN/UPC) is optional. Click & Drop copies it into the
		// non-standardised field only when that field is absent; this plugin does not copy it.
		$manufacturer = self::manufacturer_id( $meta( self::META_MANUFACTURER_ID ) );
		if ( '' !== $manufacturer ) {
			$fields['NonStandardisedManufacturerId'] = $manufacturer;
		}
		$standardised = self::manufacturer_id( $meta( self::META_STANDARDISED_MANUFACTURER_ID ) );
		if ( '' !== $standardised ) {
			$fields['StandardisedManufacturerId'] = $standardised;
		}
		return $fields;
	}

	/**
	 * Choose the package format.
	 *
	 * @param int    $grams      Weight.
	 * @param string $min_format Smallest format allowed by the products (per-product setting), or ''.
	 * @return string
	 */
	private function package_format( $grams, $min_format = '' ) {
		$format = (string) Parcelflare_Settings::get( 'package_format' );
		if ( 'auto' !== $format ) {
			return $this->larger_format( $format, $min_format );
		}
		if ( $grams <= (int) Parcelflare_Settings::get( 'large_letter_max' ) ) {
			$format = 'largeLetter';
		} elseif ( $grams <= (int) Parcelflare_Settings::get( 'small_parcel_max' ) ) {
			$format = 'smallParcel';
		} elseif ( $grams <= 20000 ) {
			$format = 'mediumParcel';
		} else {
			$format = 'parcel';
		}
		/**
		 * Filter the automatically chosen package format.
		 *
		 * @param string $format Format identifier.
		 * @param int    $grams  Total weight.
		 */
		return (string) apply_filters( 'parcelflare_package_format', $this->larger_format( $format, $min_format ), $grams );
	}

	/**
	 * Per-product minimum package format (variations inherit from the parent).
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return string
	 */
	public static function product_format( $product ) {
		if ( ! $product ) {
			return '';
		}
		$format = (string) $product->get_meta( self::META_FORMAT );
		if ( '' === $format && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$format = $parent ? (string) $parent->get_meta( self::META_FORMAT ) : '';
		}
		return in_array( $format, self::FORMAT_RANK, true ) ? $format : '';
	}

	/**
	 * The larger of two package formats ('' and unranked formats lose to ranked ones).
	 *
	 * @param string $a Format.
	 * @param string $b Format.
	 * @return string
	 */
	private function larger_format( $a, $b ) {
		$ra = array_search( $a, self::FORMAT_RANK, true );
		$rb = array_search( $b, self::FORMAT_RANK, true );
		if ( false === $rb ) {
			return $a;
		}
		if ( false === $ra ) {
			return '' === $a ? $b : $a;
		}
		return $rb > $ra ? $b : $a;
	}

	/**
	 * Error helper.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param string $outcome skip|attention.
	 * @return WP_Error
	 */
	private function error( $code, $message, $outcome ) {
		return new WP_Error( 'parcelflare_' . $code, $message, array( 'outcome' => $outcome ) );
	}

	/**
	 * Sanitise a manufacturer id to the ProductItemRequest maxLength (50).
	 *
	 * Used for NonStandardisedManufacturerId and StandardisedManufacturerId.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function manufacturer_id( $value ) {
		return self::trunc( sanitize_text_field( (string) $value ), self::MANUFACTURER_ID_MAX );
	}

	/**
	 * Truncate to a documented maxLength (multibyte-safe).
	 *
	 * @param string $value Value.
	 * @param int    $max   Max length.
	 * @return string
	 */
	public static function trunc( $value, $max ) {
		$value = trim( (string) $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Round money to 2dp (API multipleOf 0.01).
	 *
	 * @param float $amount Amount.
	 * @return float
	 */
	public static function money( $amount ) {
		return round( (float) $amount, 2 );
	}

	/**
	 * ISO 8601 UTC date.
	 *
	 * @param WC_DateTime|null $date Date.
	 * @return string
	 */
	public static function iso_date( $date ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', $date ? $date->getTimestamp() : time() );
	}

	/**
	 * array_filter callback keeping 0 numbers and false but removing '' / null / empty arrays.
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	public static function not_empty( $v ) {
		return ! ( null === $v || '' === $v || array() === $v );
	}
}
