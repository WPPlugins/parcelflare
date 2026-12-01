<?php
/**
 * Admin UI: settings, sync log, order screens, product customs fields.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
class Parcelflare_Admin {

	const CAP  = 'manage_woocommerce';
	const SLUG = 'parcelflare';

	/** User meta: this person has dismissed the settings-page Pro note. */
	const PRO_DISMISS_META = 'parcelflare_dismissed_pro_notice';

	/** User meta: this person has dismissed the order-screen Pro tip. */
	const PRO_ORDER_TIP_META = 'parcelflare_dismissed_pro_order_tip';

	/** User meta: this person has dismissed the settings-page setup checklist. */
	const CHECKLIST_DISMISS_META = 'parcelflare_dismissed_setup_checklist';

	/** Option written when a connection test succeeds (service code => name). */
	const SERVICE_CODES_OPTION = 'parcelflare_service_codes';

	/** Product page. No tracking parameters. */
	const PRO_URL = 'https://parcelflare.pages.dev';

	/** @var Parcelflare_Sync_Service */
	private $sync;

	/**
	 * Constructor.
	 *
	 * @param Parcelflare_Sync_Service $sync Sync service.
	 */
	public function __construct( Parcelflare_Sync_Service $sync ) {
		$this->sync = $sync;
	}

	/**
	 * Hooks.
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_parcelflare_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_parcelflare_dismiss_setup_checklist', array( __CLASS__, 'handle_dismiss_setup_checklist' ) );
		add_action( 'admin_post_parcelflare_retry', array( $this, 'handle_retry' ) );
		add_action( 'admin_post_parcelflare_retry_all', array( $this, 'handle_retry_all' ) );
		add_action( 'admin_post_parcelflare_export_log', array( $this, 'handle_export_log' ) );
		add_action( 'admin_post_parcelflare_dismiss_setup', array( 'Parcelflare_Alerts', 'handle_dismiss_setup' ) );
		add_action( 'admin_post_parcelflare_dismiss_pro_notice', array( __CLASS__, 'handle_dismiss_pro_notice' ) );
		add_action( 'admin_post_parcelflare_dismiss_pro_order_tip', array( __CLASS__, 'handle_dismiss_pro_order_tip' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PARCELFLARE_FILE ), array( $this, 'action_links' ) );

		// Orders: meta box, list column, bulk + single actions (HPOS and legacy screens).
		add_action( 'add_meta_boxes', array( $this, 'meta_box' ) );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'column_value' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'column_value' ), 10, 2 );
		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			add_filter( "bulk_actions-{$screen}", array( $this, 'bulk_actions' ) );
			add_filter( "handle_bulk_actions-{$screen}", array( $this, 'handle_bulk' ), 10, 3 );
		}
		add_filter( 'woocommerce_order_actions', array( $this, 'order_actions' ) );
		add_action( 'woocommerce_order_action_parcelflare_send', array( $this, 'order_action_send' ) );

		// Products: customs fields.
		add_action( 'woocommerce_product_options_shipping', array( $this, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );
	}

	/**
	 * Menu under WooCommerce.
	 */
	public function menu() {
		add_submenu_page( 'woocommerce', __( 'Parcelflare – Royal Mail Click & Drop for WooCommerce', 'parcelflare' ), __( 'Parcelflare', 'parcelflare' ), self::CAP, self::SLUG, array( $this, 'render_page' ) );
	}

	/**
	 * Settings API registration.
	 */
	public function register_settings() {
		register_setting(
			'parcelflare',
			Parcelflare_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Parcelflare_Settings', 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Styles for our screens only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) && false === strpos( (string) $hook, 'wc-orders' ) && false === strpos( (string) $hook, 'post.php' ) && false === strpos( (string) $hook, 'edit.php' ) ) {
			return;
		}
		wp_enqueue_style( 'parcelflare-admin', PARCELFLARE_URL . 'assets/admin.css', array(), PARCELFLARE_VERSION );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$out = array( '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'parcelflare' ) . '</a>' );
		if ( ! self::pro_addon_is_active() ) {
			$out[] = '<a href="' . esc_url( self::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get Pro', 'parcelflare' ) . '</a>';
		}
		return array_merge( $out, $links );
	}

	/**
	 * Tabs (extensible).
	 *
	 * @return array
	 */
	private function tabs() {
		return apply_filters(
			'parcelflare_admin_tabs',
			array(
				'settings' => __( 'Settings', 'parcelflare' ),
				'log'      => __( 'Sync log', 'parcelflare' ),
			)
		);
	}

	/**
	 * Render page.
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'parcelflare' ) );
		}
		$tabs = $this->tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'settings';
		echo '<div class="wrap parcelflare-wrap"><h1 class="parcelflare-title">' . esc_html__( 'Parcelflare', 'parcelflare' ) . '</h1><p class="parcelflare-tagline">' . esc_html__( 'Orders sent to Click & Drop automatically, and a flare goes up if one fails.', 'parcelflare' ) . '</p>';
		$this->render_flash();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $key ) ), $tab === $key ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( 'settings' === $tab ) {
			$this->render_pro_notice();
			$this->render_settings();
		} elseif ( 'log' === $tab ) {
			$this->render_log();
		} else {
			do_action( 'parcelflare_render_tab_' . $tab );
		}
		echo '</div>';
	}

	/**
	 * Whether the paid add-on plugin is active. Filtered so tests can pretend it is not.
	 *
	 * @return bool
	 */
	public static function pro_addon_is_active() {
		$active = class_exists( 'Parcelflare_Pro', false );
		return (bool) apply_filters( 'parcelflare_pro_addon_active', $active );
	}

	/**
	 * Settings-tab note about Pro. Not an admin_notices callback, so it cannot appear on other screens.
	 */
	public function render_pro_notice() {
		if ( ! current_user_can( self::CAP ) || self::pro_addon_is_active() ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::PRO_DISMISS_META, true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=parcelflare_dismiss_pro_notice' ), 'parcelflare_dismiss_pro_notice' );
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s" target="_blank" rel="noopener">%s</a> | <a href="%s">%s</a></p></div>',
			esc_html__( 'Parcelflare Pro is a paid add-on that writes Royal Mail tracking numbers back to your orders and can send the customer a tracking link.', 'parcelflare' ),
			esc_url( self::PRO_URL ),
			esc_html__( 'See Parcelflare Pro', 'parcelflare' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'parcelflare' )
		);
	}

	/**
	 * Permanently hide the settings-page Pro note for this user.
	 */
	public static function handle_dismiss_pro_notice() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_dismiss_pro_notice' );
		update_user_meta( get_current_user_id(), self::PRO_DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Small note inside the order meta box after an order has been sent. Not an admin notice.
	 *
	 * @param WC_Order $order Order.
	 */
	public function render_pro_order_tip( $order ) {
		if ( ! $order instanceof WC_Order || ! current_user_can( self::CAP ) || self::pro_addon_is_active() ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::PRO_ORDER_TIP_META, true ) ) {
			return;
		}
		$sent = (bool) $order->get_meta( Parcelflare_Sync_Service::META_IDENTIFIER )
			|| Parcelflare_Sync_Service::STATUS_SYNCED === (string) $order->get_meta( Parcelflare_Sync_Service::META_STATUS );
		if ( ! $sent ) {
			return;
		}
		$dismiss = wp_nonce_url(
			admin_url( 'admin-post.php?action=parcelflare_dismiss_pro_order_tip&order_id=' . $order->get_id() ),
			'parcelflare_dismiss_pro_order_tip'
		);
		printf(
			'<p class="description parcelflare-pro-tip">%s <a href="%s" target="_blank" rel="noopener">%s</a> | <a href="%s">%s</a></p>',
			esc_html__( 'Want the tracking number written back automatically? Parcelflare Pro does that.', 'parcelflare' ),
			esc_url( self::PRO_URL ),
			esc_html__( 'See Parcelflare Pro', 'parcelflare' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'parcelflare' )
		);
	}

	/**
	 * Permanently hide the order-screen Pro tip for this user.
	 */
	public static function handle_dismiss_pro_order_tip() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_dismiss_pro_order_tip' );
		update_user_meta( get_current_user_id(), self::PRO_ORDER_TIP_META, 1 );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * One-off messages after admin-post redirects.
	 */
	private function render_flash() {
		$flash = get_transient( 'parcelflare_flash_' . get_current_user_id() );
		if ( ! $flash ) {
			return;
		}
		delete_transient( 'parcelflare_flash_' . get_current_user_id() );
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $flash['type'] ), esc_html( $flash['message'] ) );
	}

	/**
	 * Store a flash message.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message.
	 */
	private function flash( $type, $message ) {
		set_transient(
			'parcelflare_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Status summary cards shown above settings.
	 */
	private function render_summary() {
		$problems = count( Parcelflare_Alerts::problems() );
		$last     = '';
		// A successful connection test is also logged as success, with no order. Only a sent order counts.
		if ( (int) get_option( Parcelflare_Reviews::SYNCED_OPTION, 0 ) > 0 ) {
			$recent = Parcelflare_Logger::query(
				array(
					'level'    => 'success',
					'per_page' => 50,
				)
			);
			foreach ( $recent['items'] as $row ) {
				if ( ! empty( $row['order_id'] ) ) {
					$last = $row['created_at'];
					break;
				}
			}
		}
		echo '<div class="parcelflare-cards">';
		printf(
			'<div class="parcelflare-card"><span class="parcelflare-card-label">%s</span><span class="parcelflare-card-value %s">%s</span></div>',
			esc_html__( 'Connection', 'parcelflare' ),
			Parcelflare_Settings::has_api_key() && ! get_option( 'parcelflare_auth_failed' ) ? 'is-ok' : 'is-bad',
			esc_html( ! Parcelflare_Settings::has_api_key() ? __( 'No API key', 'parcelflare' ) : ( get_option( 'parcelflare_auth_failed' ) ? __( 'Key rejected', 'parcelflare' ) : __( 'Key saved', 'parcelflare' ) ) )
		);
		printf(
			'<div class="parcelflare-card"><span class="parcelflare-card-label">%s</span><span class="parcelflare-card-value">%s</span></div>',
			esc_html__( 'Last order sent', 'parcelflare' ),
			esc_html( $last ? self::local_time( $last ) : __( 'None yet', 'parcelflare' ) )
		);
		printf(
			'<div class="parcelflare-card"><span class="parcelflare-card-label">%s</span><span class="parcelflare-card-value %s">%d</span></div>',
			esc_html__( 'Orders needing attention', 'parcelflare' ),
			$problems ? 'is-bad' : 'is-ok',
			(int) $problems
		);
		do_action( 'parcelflare_summary_cards' );
		echo '</div>';
	}

	/**
	 * Settings form.
	 */
	private function render_settings() {
		$s        = Parcelflare_Settings::all();
		$name     = Parcelflare_Settings::OPTION;
		$statuses = wc_get_order_statuses();
		$this->render_setup_checklist();
		$this->render_summary();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="parcelflare-settings">';
		wp_nonce_field( 'parcelflare_save_settings' );
		echo '<input type="hidden" name="action" value="parcelflare_save_settings">';

		echo '<h2>' . esc_html__( 'Connection', 'parcelflare' ) . '</h2><table class="form-table" role="presentation">';
		$this->row(
			__( 'API key', 'parcelflare' ),
			sprintf(
				'<input type="password" class="regular-text" name="%1$s[api_key]" value="" autocomplete="new-password" placeholder="%2$s"> <label><input type="checkbox" name="%1$s[api_key_clear]" value="1"> %3$s</label><p class="description">%4$s</p>%5$s',
				esc_attr( $name ),
				esc_attr( $s['api_key'] ? sprintf( '•••••••• %s', substr( $s['api_key'], -4 ) ) : __( 'Paste your Click & Drop API key', 'parcelflare' ) ),
				esc_html__( 'Remove saved key', 'parcelflare' ),
				esc_html__( 'In Click & Drop go to Settings > Integrations > Add a new integration > Click & Drop API, then copy the "Click & Drop API authorisation key". Leave blank to keep the saved key. Press Save and test to check the key in this box, including one you have just pasted.', 'parcelflare' ),
				$this->save_actions_html()
			)
		);
		$this->row(
			__( 'Automatic sync', 'parcelflare' ),
			$this->checkbox( 'enabled', $s['enabled'], __( 'Send orders to Click & Drop automatically', 'parcelflare' ) )
		);
		$checks = '';
		foreach ( $statuses as $key => $label ) {
			$plain   = Parcelflare_Settings::strip_wc_prefix( $key );
			$checks .= sprintf( '<label class="parcelflare-inline"><input type="checkbox" name="%s[trigger_statuses][]" value="%s" %s> %s</label> ', esc_attr( $name ), esc_attr( $plain ), checked( in_array( $plain, (array) $s['trigger_statuses'], true ), true, false ), esc_html( $label ) );
		}
		$this->row( __( 'Send when order becomes', 'parcelflare' ), $checks );
		$this->row( __( 'Order reference prefix', 'parcelflare' ), $this->text( 'reference_prefix', $s['reference_prefix'], __( 'Optional, e.g. "SHOP1-" if several shops share one Click & Drop account.', 'parcelflare' ), 'small-text' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Weights & packages', 'parcelflare' ) . '</h2><table class="form-table" role="presentation">';
		$this->row( __( 'Default item weight (g)', 'parcelflare' ), $this->number( 'default_item_weight', $s['default_item_weight'], __( 'Used for products that have no weight set.', 'parcelflare' ) ) );
		$this->row(
			__( 'When a product has no weight', 'parcelflare' ),
			$this->select(
				'missing_weight_policy',
				$s['missing_weight_policy'],
				array(
					'default' => __( 'Use the default weight and log a warning', 'parcelflare' ),
					'hold'    => __( 'Hold the order and alert me', 'parcelflare' ),
				)
			)
		);
		$this->row( __( 'Packaging weight (g)', 'parcelflare' ), $this->number( 'packaging_weight', $s['packaging_weight'], __( 'Added to every order (box, padding).', 'parcelflare' ) ) );
		$formats = array( 'auto' => __( 'Choose by weight (see thresholds below)', 'parcelflare' ) ) + array_combine( Parcelflare_Settings::PACKAGE_FORMATS, Parcelflare_Settings::PACKAGE_FORMATS );
		$this->row( __( 'Package format', 'parcelflare' ), $this->select( 'package_format', $s['package_format'], $formats ) );
		$this->row( __( 'Large letter up to (g)', 'parcelflare' ), $this->number( 'large_letter_max', $s['large_letter_max'] ) );
		$this->row( __( 'Small parcel up to (g)', 'parcelflare' ), $this->number( 'small_parcel_max', $s['small_parcel_max'], __( 'Heavier orders are sent as medium parcels (up to 20kg). Weight-based choice cannot see dimensions — check oversized items.', 'parcelflare' ) ) );
		$this->row(
			__( 'Service codes by shipping method', 'parcelflare' ),
			sprintf( '<textarea name="%s[service_map]" rows="3" class="large-text code" placeholder="flat_rate:1 = OLP2&#10;Next day = TOLP24">%s</textarea><p class="description">%s</p>%s', esc_attr( $name ), esc_textarea( $s['service_map'] ), esc_html__( 'Optional. One per line: shipping method ID, method:instance or title = Click & Drop service code. Leave empty to let Click & Drop rules choose.', 'parcelflare' ), $this->service_codes_html() )
		);
		echo '</table>';

		echo '<h2>' . esc_html__( 'Sender & customer data', 'parcelflare' ) . '</h2><table class="form-table" role="presentation">';
		$this->row( __( 'Trading name', 'parcelflare' ), $this->text( 'sender_name', $s['sender_name'], __( 'Defaults to the site title.', 'parcelflare' ) ) );
		$this->row( __( 'Sender phone', 'parcelflare' ), $this->text( 'sender_phone', $s['sender_phone'] ) );
		$this->row( __( 'Sender email', 'parcelflare' ), $this->text( 'sender_email', $s['sender_email'], __( 'Phone or email is required for USA shipments.', 'parcelflare' ) ) );
		$this->row( __( 'Customer email', 'parcelflare' ), $this->checkbox( 'share_customer_email', $s['share_customer_email'], __( 'Share the customer\'s email with Royal Mail for delivery notifications', 'parcelflare' ) ) );
		$this->row( __( 'Customer note', 'parcelflare' ), $this->checkbox( 'include_customer_note', $s['include_customer_note'], __( 'Copy the checkout note into special instructions', 'parcelflare' ) ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'International orders', 'parcelflare' ) . '</h2><table class="form-table" role="presentation">';
		$this->row(
			__( 'Orders needing customs', 'parcelflare' ),
			$this->select(
				'international_policy',
				$s['international_policy'],
				array(
					'send' => __( 'Send with customs details', 'parcelflare' ),
					'hold' => __( 'Hold for manual review', 'parcelflare' ),
					'skip' => __( 'Do not send', 'parcelflare' ),
				),
				__( 'Anything outside GB and the Isle of Man, including the Channel Islands.', 'parcelflare' )
			)
		);
		$this->row( __( 'Default country of origin', 'parcelflare' ), $this->text( 'origin_country', $s['origin_country'], __( 'ISO code. Override per product under Product data > Shipping.', 'parcelflare' ), 'small-text' ) );
		$this->row( __( 'Customs category', 'parcelflare' ), $this->select( 'customs_category', $s['customs_category'], array_combine( Parcelflare_Settings::CUSTOMS_CATEGORIES, Parcelflare_Settings::CUSTOMS_CATEGORIES ) ) );
		$this->row( __( 'Delivery terms', 'parcelflare' ), $this->select( 'delivery_term', $s['delivery_term'], array( '' => __( 'Click & Drop account default', 'parcelflare' ) ) + array_combine( Parcelflare_Settings::DELIVERY_TERMS, Parcelflare_Settings::DELIVERY_TERMS ) ) );
		$this->row( __( 'IOSS number', 'parcelflare' ), $this->text( 'ioss_number', $s['ioss_number'], __( 'Optional, sent for EU destinations only.', 'parcelflare' ) ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Alerts & log', 'parcelflare' ) . '</h2><table class="form-table" role="presentation">';
		$this->row( __( 'Email alerts', 'parcelflare' ), $this->checkbox( 'email_alerts', $s['email_alerts'], __( 'Email me when an order cannot be sent (at most one email every 15 minutes)', 'parcelflare' ) ) );
		$this->row( __( 'Alert email', 'parcelflare' ), $this->text( 'alert_email', $s['alert_email'], sprintf( /* translators: %s: email. */ __( 'Defaults to the site admin email (%s).', 'parcelflare' ), get_option( 'admin_email' ) ) ) );
		$this->row( __( 'Keep log for (days)', 'parcelflare' ), $this->number( 'log_retention_days', $s['log_retention_days'], __( 'Enter 0 to keep the log forever.', 'parcelflare' ) ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Reliability', 'parcelflare' ) . '</h2><table class="form-table" role="presentation">';
		$this->row( __( 'Retry attempts', 'parcelflare' ), $this->number( 'max_attempts', $s['max_attempts'], __( 'How many times to try sending an order before giving up and alerting you. The wait between attempts grows from about 2 minutes to at most 6 hours.', 'parcelflare' ), 1 ) );
		$this->row( __( 'Health check', 'parcelflare' ), $this->checkbox( 'health_check', $s['health_check'], __( 'Every 6 hours, check the API key still works and send any recent order that was missed', 'parcelflare' ) ) );
		echo '</table>';

		echo '<details class="parcelflare-advanced"><summary>' . esc_html__( 'Advanced', 'parcelflare' ) . '</summary><table class="form-table" role="presentation">';
		$this->row( __( 'API base URL', 'parcelflare' ), $this->text( 'api_base_url', $s['api_base_url'], __( 'Leave as the Royal Mail default unless testing against a mock server.', 'parcelflare' ), 'regular-text code' ) );
		$this->row(
			__( 'Authorization header', 'parcelflare' ),
			$this->select(
				'auth_scheme',
				$s['auth_scheme'],
				array(
					'raw'    => __( 'Key only (as in Royal Mail\'s help article)', 'parcelflare' ),
					'bearer' => __( '"Bearer <key>" (as in the OpenAPI spec)', 'parcelflare' ),
				),
				__( '"Save and test" picks whichever works.', 'parcelflare' )
			)
		);
		$this->row(
			__( 'Country code format', 'parcelflare' ),
			$this->select(
				'country_code_format',
				$s['country_code_format'],
				array(
					'iso2' => __( 'Two letters, e.g. GB (default, confirmed with the live API)', 'parcelflare' ),
					'iso3' => __( 'Three letters, e.g. GBR', 'parcelflare' ),
				),
				__( 'Only change this if Click & Drop rejects orders because of the country code.', 'parcelflare' )
			)
		);
		echo '</table></details>';

		/**
		 * Extra settings rows for extensions. Field names must be inside the parcelflare_settings array.
		 *
		 * @param array $s Settings.
		 */
		do_action( 'parcelflare_settings_after_fields', $s );
		echo $this->save_actions_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_submit_button() returns escaped markup.
		echo '</form>';
	}

	/**
	 * Save and Save and test, shown beside the API key and at the bottom of the form.
	 *
	 * @return string
	 */
	private function save_actions_html() {
		return '<p class="parcelflare-save-actions">'
			. get_submit_button( __( 'Save changes', 'parcelflare' ), 'primary', 'parcelflare_save', false )
			. get_submit_button( __( 'Save and test', 'parcelflare' ), 'secondary', 'parcelflare_save_and_test', false )
			. '</p>';
	}

	/**
	 * Table row.
	 *
	 * @param string $label Label.
	 * @param string $html  Pre-escaped field HTML.
	 */
	private function row( $label, $html ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}

	/**
	 * Text field.
	 */
	private function text( $key, $value, $desc = '', $css_class = 'regular-text' ) {
		return sprintf( '<input type="text" class="%s" name="%s[%s]" value="%s">%s', esc_attr( $css_class ), esc_attr( Parcelflare_Settings::OPTION ), esc_attr( $key ), esc_attr( $value ), $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' );
	}

	/**
	 * Number field.
	 */
	private function number( $key, $value, $desc = '', $min = 0 ) {
		return sprintf( '<input type="number" min="%d" step="1" class="small-text" name="%s[%s]" value="%d">%s', (int) $min, esc_attr( Parcelflare_Settings::OPTION ), esc_attr( $key ), (int) $value, $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' );
	}

	/**
	 * Checkbox.
	 */
	private function checkbox( $key, $value, $label ) {
		return sprintf( '<label><input type="checkbox" name="%s[%s]" value="yes" %s> %s</label>', esc_attr( Parcelflare_Settings::OPTION ), esc_attr( $key ), checked( 'yes', $value, false ), esc_html( $label ) );
	}

	/**
	 * Select.
	 */
	private function select( $key, $value, array $options, $desc = '' ) {
		$html = sprintf( '<select name="%s[%s]">', esc_attr( Parcelflare_Settings::OPTION ), esc_attr( $key ) );
		foreach ( $options as $k => $label ) {
			$html .= sprintf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( (string) $value, (string) $k, false ), esc_html( $label ) );
		}
		return $html . '</select>' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' );
	}

	/**
	 * Log tab.
	 */
	private function render_log() {
		require_once PARCELFLARE_DIR . 'includes/admin/class-parcelflare-log-table.php';
		$table = new Parcelflare_Log_Table();
		$table->prepare_items();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="log">';
		$table->views();
		$table->search_box( __( 'Search messages', 'parcelflare' ), 'parcelflare-log' );
		$table->display();
		echo '</form>';
		echo '<div class="parcelflare-log-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="parcelflare-export">';
		wp_nonce_field( 'parcelflare_export_log' );
		echo '<input type="hidden" name="action" value="parcelflare_export_log">';
		submit_button( __( 'Export log (CSV)', 'parcelflare' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( Parcelflare_Alerts::problems() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'parcelflare_retry_all' );
			echo '<input type="hidden" name="action" value="parcelflare_retry_all">';
			submit_button( __( 'Retry all orders needing attention', 'parcelflare' ), 'primary', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * List of service codes fetched at the last successful connection test.
	 *
	 * @return string HTML.
	 */
	private function service_codes_html() {
		$codes = get_option( self::SERVICE_CODES_OPTION, array() );
		if ( ! is_array( $codes ) || ! $codes ) {
			return '<p class="description">' . esc_html__( 'Run "Save and test" to list the service codes available on your Click & Drop account.', 'parcelflare' ) . '</p>';
		}
		$items = array();
		foreach ( $codes as $code => $label ) {
			$items[] = '<code>' . esc_html( $code ) . '</code> ' . esc_html( $label );
		}
		return '<details><summary>' . esc_html__( 'Service codes on your account', 'parcelflare' ) . '</summary><p class="description">' . implode( '<br>', $items ) . '</p></details>';
	}

	/**
	 * Save the settings form. "Save and test" also checks the key just saved, including one
	 * pasted into the form and not stored before this request. The key is never echoed.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_save_settings' );

		$input = array();
		if ( isset( $_POST[ Parcelflare_Settings::OPTION ] ) && is_array( $_POST[ Parcelflare_Settings::OPTION ] ) ) {
			$input = wp_unslash( $_POST[ Parcelflare_Settings::OPTION ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parcelflare_Settings::sanitize() sanitizes every field.
		}
		$previous = (string) Parcelflare_Settings::get( 'api_key' );
		$clean    = Parcelflare_Settings::sanitize( $input, true );
		update_option( Parcelflare_Settings::OPTION, $clean, false );
		Parcelflare_Settings::flush();
		if ( (string) $clean['api_key'] !== $previous ) {
			delete_option( self::SERVICE_CODES_OPTION );
			delete_option( 'parcelflare_auth_failed' );
		}

		if ( isset( $_POST['parcelflare_save_and_test'] ) ) {
			$this->run_connection_test();
		} else {
			$this->flash( 'success', __( 'Settings saved.', 'parcelflare' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Test the saved API key. Tries the configured header style, then the other one.
	 * Messages and the log never include the key.
	 */
	private function run_connection_test() {
		if ( ! Parcelflare_Settings::has_api_key() ) {
			$this->flash( 'error', __( 'No Click & Drop API key has been saved yet.', 'parcelflare' ) );
			return;
		}
		$current = (string) Parcelflare_Settings::get( 'auth_scheme' );
		$schemes = array_unique( array( $current, 'raw' === $current ? 'bearer' : 'raw' ) );
		$result  = null;
		foreach ( $schemes as $scheme ) {
			$result = ( new Parcelflare_Api_Client( null, null, $scheme ) )->check_credentials();
			if ( $result->ok() ) {
				if ( $scheme !== $current ) {
					Parcelflare_Settings::update( array( 'auth_scheme' => $scheme ) );
				}
				delete_option( 'parcelflare_auth_failed' );
				$codes = ( new Parcelflare_Api_Client( null, null, $scheme ) )->get_service_codes( (string) WC()->countries->get_base_postcode() );
				update_option( self::SERVICE_CODES_OPTION, $codes, false );
				Parcelflare_Logger::log( 'success', 'connection_ok', __( 'Connection test succeeded.', 'parcelflare' ), 0, array( 'service_codes' => count( $codes ) ) );
				$this->flash( 'success', __( 'Connected to Click & Drop. Your API key works.', 'parcelflare' ) );
				return;
			}
			if ( 'auth' !== $result->error ) {
				break; // Network/server problem: trying another header style will not help.
			}
		}
		if ( $result && ! $result->ok() ) {
			if ( 'auth' === $result->error ) {
				delete_option( self::SERVICE_CODES_OPTION );
			}
			Parcelflare_Logger::log( 'error', 'connection_failed', self::message_without_key( $result->message ) );
			/* translators: %s: error message. */
			$this->flash( 'error', sprintf( __( 'Connection failed: %s', 'parcelflare' ), self::message_without_key( $result->message ) ) );
		}
	}

	/**
	 * Remove the saved API key from a message before it is shown or logged.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private static function message_without_key( $message ) {
		$key = (string) Parcelflare_Settings::get( 'api_key' );
		if ( strlen( $key ) >= 6 ) {
			$message = str_replace( $key, '***', (string) $message );
		}
		return (string) $message;
	}

	/**
	 * Setup steps, from state the plugin already stores.
	 *
	 * @return array<int,array{id:string,label:string,done:bool}>
	 */
	public static function setup_checklist_steps() {
		$key_saved = Parcelflare_Settings::has_api_key();
		return array(
			array(
				'id'    => 'api_key',
				'label' => __( 'API key saved', 'parcelflare' ),
				'done'  => $key_saved,
			),
			array(
				'id'    => 'connection',
				'label' => __( 'Connection tested OK', 'parcelflare' ),
				'done'  => self::connection_tested_ok(),
			),
			array(
				'id'    => 'first_order',
				'label' => __( 'First order sent', 'parcelflare' ),
				'done'  => (int) get_option( Parcelflare_Reviews::SYNCED_OPTION, 0 ) > 0,
			),
		);
	}

	/**
	 * Whether a successful connection test is on record and the key is not currently rejected.
	 *
	 * @return bool
	 */
	public static function connection_tested_ok() {
		if ( ! Parcelflare_Settings::has_api_key() || get_option( 'parcelflare_auth_failed' ) ) {
			return false;
		}
		$codes = get_option( self::SERVICE_CODES_OPTION, false );
		return false !== $codes && is_array( $codes );
	}

	/**
	 * Whether every setup step is done.
	 *
	 * @return bool
	 */
	public static function setup_checklist_complete() {
		foreach ( self::setup_checklist_steps() as $step ) {
			if ( empty( $step['done'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Checklist for a new install. Hidden once every step is done, or after this user dismisses it.
	 */
	private function render_setup_checklist() {
		if ( ! current_user_can( self::CAP ) || self::setup_checklist_complete() ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::CHECKLIST_DISMISS_META, true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=parcelflare_dismiss_setup_checklist' ), 'parcelflare_dismiss_setup_checklist' );
		echo '<div class="parcelflare-checklist">';
		echo '<h2>' . esc_html__( 'Setup checklist', 'parcelflare' ) . '</h2>';
		echo '<p>' . esc_html__( 'Three steps to the first order in Click & Drop.', 'parcelflare' ) . '</p>';
		echo '<ul>';
		foreach ( self::setup_checklist_steps() as $step ) {
			printf(
				'<li class="%1$s"><span aria-hidden="true">%2$s</span> %3$s</li>',
				esc_attr( $step['done'] ? 'is-done' : 'is-todo' ),
				esc_html( $step['done'] ? '✓' : '○' ),
				esc_html( $step['label'] )
			);
		}
		echo '</ul>';
		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'parcelflare' )
		);
		echo '</div>';
	}

	/**
	 * Permanently hide the setup checklist for this user.
	 */
	public static function handle_dismiss_setup_checklist() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_dismiss_setup_checklist' );
		update_user_meta( get_current_user_id(), self::CHECKLIST_DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Retry one order (from the log or the order screen).
	 */
	public function handle_retry() {
		$order_id = isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_retry_' . $order_id );
		$queued = $this->sync->enqueue( $order_id, 0, true );
		/* translators: %d: order id. */
		$this->flash( $queued ? 'success' : 'warning', $queued ? sprintf( __( 'Order #%d queued for sending to Click & Drop.', 'parcelflare' ), $order_id ) : __( 'That order is already in Click & Drop (or no longer exists).', 'parcelflare' ) );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=' . self::SLUG . '&tab=log' ) );
		exit;
	}

	/**
	 * Retry everything in the problem list.
	 */
	public function handle_retry_all() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_retry_all' );
		$count = 0;
		foreach ( array_keys( Parcelflare_Alerts::problems() ) as $order_id ) {
			if ( $this->sync->enqueue( (int) $order_id, 0, true ) ) {
				++$count;
			} else {
				Parcelflare_Alerts::resolve( (int) $order_id );
			}
		}
		/* translators: %d: count. */
		$this->flash( 'success', sprintf( _n( '%d order queued.', '%d orders queued.', $count, 'parcelflare' ), $count ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=log' ) );
		exit;
	}

	/**
	 * Download the sync log as CSV.
	 */
	public function handle_export_log() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'parcelflare' ), 403 );
		}
		check_admin_referer( 'parcelflare_export_log' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=parcelflare-log-' . gmdate( 'Ymd-His' ) . '.csv' );
		self::write_log_csv( fopen( 'php://output', 'w' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		exit;
	}

	/**
	 * Write the log (newest first) as CSV to a stream.
	 *
	 * @param resource $out Stream.
	 * @return int Rows written.
	 */
	public static function write_log_csv( $out ) {
		fputcsv( $out, array( 'time_utc', 'order_id', 'level', 'event', 'message' ), ',', '"', '\\' );
		$written = 0;
		$page    = 1;
		do {
			$rows = Parcelflare_Logger::query(
				array(
					'per_page' => 1000,
					'page'     => $page,
				)
			)['items'];
			foreach ( $rows as $r ) {
				// Prefix cells that spreadsheet apps would treat as formulas.
				$cells = array_map(
					static function ( $v ) {
						return preg_match( '/^[=+\-@]/', (string) $v ) ? "'" . $v : $v;
					},
					array( $r['created_at'], $r['order_id'], $r['level'], $r['event'], $r['message'] )
				);
				fputcsv( $out, $cells, ',', '"', '\\' );
				++$written;
			}
			++$page;
			$batch = count( $rows );
		} while ( 1000 === $batch );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $written;
	}

	/**
	 * Retry URL.
	 *
	 * @param int $order_id Order.
	 * @return string
	 */
	public static function retry_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=parcelflare_retry&order_id=' . absint( $order_id ) ), 'parcelflare_retry_' . absint( $order_id ) );
	}

	/**
	 * Format a UTC MySQL datetime in the site timezone.
	 *
	 * @param string $mysql_gmt Datetime.
	 * @return string
	 */
	public static function local_time( $mysql_gmt ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $mysql_gmt . ' UTC' ) );
	}

	/**
	 * Status badge HTML.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function badge( $order ) {
		$status = (string) $order->get_meta( Parcelflare_Sync_Service::META_STATUS );
		if ( '' === $status ) {
			return '<span class="parcelflare-badge">&ndash;</span>';
		}
		$labels = Parcelflare_Sync_Service::status_labels();
		$title  = (string) $order->get_meta( Parcelflare_Sync_Service::META_ERROR );
		return sprintf( '<span class="parcelflare-badge parcelflare-badge-%s" title="%s">%s</span>', esc_attr( $status ), esc_attr( $title ), esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) );
	}

	/**
	 * Meta box registration.
	 */
	public function meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'parcelflare-order', __( 'Click & Drop', 'parcelflare' ), array( $this, 'render_meta_box' ), $screen, 'side', 'default' );
		}
	}

	/**
	 * Meta box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Object.
	 */
	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$identifier = (int) $order->get_meta( Parcelflare_Sync_Service::META_IDENTIFIER );
		echo '<p>' . self::badge( $order ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $identifier ) {
			/* translators: %d: identifier. */
			echo '<p>' . esc_html( sprintf( __( 'Click & Drop order: %d', 'parcelflare' ), $identifier ) ) . '</p>';
		}
		$error = (string) $order->get_meta( Parcelflare_Sync_Service::META_ERROR );
		if ( $error && ! $identifier ) {
			echo '<p class="parcelflare-error">' . esc_html( $error ) . '</p>';
		}
		$next = (int) $order->get_meta( Parcelflare_Sync_Service::META_NEXT_RETRY );
		if ( $next && ! $identifier ) {
			/* translators: %s: date/time. */
			echo '<p>' . esc_html( sprintf( __( 'Next retry: %s', 'parcelflare' ), wp_date( get_option( 'time_format' ), $next ) ) ) . '</p>';
		}
		do_action( 'parcelflare_order_meta_box', $order );
		if ( ! $identifier ) {
			printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( self::retry_url( $order->get_id() ) ), esc_html__( 'Send to Click & Drop now', 'parcelflare' ) );
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=log&order_id=' . $order->get_id() ) ), esc_html__( 'View sync log', 'parcelflare' ) );
		$this->render_pro_order_tip( $order );
	}

	/**
	 * Orders list column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['parcelflare'] = __( 'Click & Drop', 'parcelflare' );
			}
		}
		if ( ! isset( $out['parcelflare'] ) ) {
			$out['parcelflare'] = __( 'Click & Drop', 'parcelflare' );
		}
		return $out;
	}

	/**
	 * Column value.
	 *
	 * @param string       $column        Column.
	 * @param int|WC_Order $order_or_id   Order or post id.
	 */
	public function column_value( $column, $order_or_id ) {
		if ( 'parcelflare' !== $column ) {
			return;
		}
		$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		if ( $order ) {
			echo self::badge( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Bulk action.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public function bulk_actions( $actions ) {
		$actions['parcelflare_send'] = __( 'Send to Click & Drop', 'parcelflare' );
		return $actions;
	}

	/**
	 * Handle bulk action (WordPress has already verified the bulk-action nonce).
	 *
	 * @param string $redirect Redirect.
	 * @param string $action   Action.
	 * @param array  $ids      Ids.
	 * @return string
	 */
	public function handle_bulk( $redirect, $action, $ids ) {
		if ( 'parcelflare_send' !== $action || ! current_user_can( self::CAP ) ) {
			return $redirect;
		}
		$count = 0;
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			if ( $this->sync->enqueue( $id, 0, true ) ) {
				++$count;
			}
		}
		/* translators: %d: count. */
		$this->flash( 'success', sprintf( _n( '%d order queued for Click & Drop.', '%d orders queued for Click & Drop.', $count, 'parcelflare' ), $count ) );
		return $redirect;
	}

	/**
	 * Single order action.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public function order_actions( $actions ) {
		$actions['parcelflare_send'] = __( 'Send to Click & Drop', 'parcelflare' );
		return $actions;
	}

	/**
	 * Run single order action.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_action_send( $order ) {
		$this->sync->enqueue( $order->get_id(), 0, true );
	}

	/**
	 * Customs fields on Product data > Shipping.
	 */
	public function product_fields() {
		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'          => Parcelflare_Order_Mapper::META_HS_CODE,
				'label'       => __( 'HS tariff code', 'parcelflare' ),
				'desc_tip'    => true,
				'description' => __( 'Used on customs declarations for international Click & Drop orders (6–10 digits).', 'parcelflare' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => Parcelflare_Order_Mapper::META_ORIGIN,
				'label'       => __( 'Country of origin', 'parcelflare' ),
				'desc_tip'    => true,
				'description' => __( 'ISO country code where the item was made. Leave blank for the plugin default.', 'parcelflare' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Parcelflare_Order_Mapper::META_MANUFACTURER_ID,
				'label'             => __( 'Manufacturer ID (non-standardised)', 'parcelflare' ),
				'desc_tip'          => true,
				'description'       => __( 'The manufacturer\'s own product code, not a barcode or the SKU. Royal Mail requires this for EU e-commerce goods from 1 November 2026 (max 50 characters). Leave blank to omit it. A variation uses its own value, or the parent product\'s when that is blank.', 'parcelflare' ),
				'custom_attributes' => array( 'maxlength' => Parcelflare_Order_Mapper::MANUFACTURER_ID_MAX ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Parcelflare_Order_Mapper::META_STANDARDISED_MANUFACTURER_ID,
				'label'             => __( 'Manufacturer ID (standardised)', 'parcelflare' ),
				'desc_tip'          => true,
				'description'       => __( 'Optional GTIN, EAN or UPC (max 50 characters). Leave blank to omit it. If the non-standardised ID is empty, Click & Drop uses this value instead.', 'parcelflare' ),
				'custom_attributes' => array( 'maxlength' => Parcelflare_Order_Mapper::MANUFACTURER_ID_MAX ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Parcelflare_Order_Mapper::META_CUSTOMS_DESC,
				'label'             => __( 'Customs description', 'parcelflare' ),
				'desc_tip'          => true,
				'description'       => __( 'Short description for customs (max 50 characters). Defaults to the product name.', 'parcelflare' ),
				'custom_attributes' => array( 'maxlength' => 50 ),
			)
		);
		woocommerce_wp_select(
			array(
				'id'          => Parcelflare_Order_Mapper::META_FORMAT,
				'label'       => __( 'Click & Drop package size', 'parcelflare' ),
				'desc_tip'    => true,
				'description' => __( 'Smallest package format this product fits in (e.g. a mug is never a large letter). Orders use the largest format of their items.', 'parcelflare' ),
				'options'     => array(
					''             => __( 'Automatic (by weight)', 'parcelflare' ),
					'letter'       => __( 'Letter', 'parcelflare' ),
					'largeLetter'  => __( 'Large letter', 'parcelflare' ),
					'smallParcel'  => __( 'Small parcel', 'parcelflare' ),
					'mediumParcel' => __( 'Medium parcel', 'parcelflare' ),
					'largeParcel'  => __( 'Large parcel', 'parcelflare' ),
					'parcel'       => __( 'Parcel', 'parcelflare' ),
				),
			)
		);
		echo '</div>';
	}

	/**
	 * Save customs fields (WooCommerce verifies the product edit nonce before this hook).
	 *
	 * @param WC_Product $product Product.
	 */
	public function save_product_fields( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ Parcelflare_Order_Mapper::META_HS_CODE ] ) ) {
			$product->update_meta_data( Parcelflare_Order_Mapper::META_HS_CODE, substr( preg_replace( '/[^0-9]/', '', sanitize_text_field( wp_unslash( $_POST[ Parcelflare_Order_Mapper::META_HS_CODE ] ) ) ), 0, 10 ) );
		}
		if ( isset( $_POST[ Parcelflare_Order_Mapper::META_ORIGIN ] ) ) {
			$product->update_meta_data( Parcelflare_Order_Mapper::META_ORIGIN, substr( strtoupper( preg_replace( '/[^A-Za-z]/', '', sanitize_text_field( wp_unslash( $_POST[ Parcelflare_Order_Mapper::META_ORIGIN ] ) ) ) ), 0, 3 ) );
		}
		if ( isset( $_POST[ Parcelflare_Order_Mapper::META_MANUFACTURER_ID ] ) ) {
			$product->update_meta_data( Parcelflare_Order_Mapper::META_MANUFACTURER_ID, Parcelflare_Order_Mapper::manufacturer_id( wp_unslash( $_POST[ Parcelflare_Order_Mapper::META_MANUFACTURER_ID ] ) ) );
		}
		if ( isset( $_POST[ Parcelflare_Order_Mapper::META_STANDARDISED_MANUFACTURER_ID ] ) ) {
			$product->update_meta_data( Parcelflare_Order_Mapper::META_STANDARDISED_MANUFACTURER_ID, Parcelflare_Order_Mapper::manufacturer_id( wp_unslash( $_POST[ Parcelflare_Order_Mapper::META_STANDARDISED_MANUFACTURER_ID ] ) ) );
		}
		if ( isset( $_POST[ Parcelflare_Order_Mapper::META_CUSTOMS_DESC ] ) ) {
			$product->update_meta_data( Parcelflare_Order_Mapper::META_CUSTOMS_DESC, Parcelflare_Order_Mapper::trunc( sanitize_text_field( wp_unslash( $_POST[ Parcelflare_Order_Mapper::META_CUSTOMS_DESC ] ) ), 50 ) );
		}
		if ( isset( $_POST[ Parcelflare_Order_Mapper::META_FORMAT ] ) ) {
			$format = sanitize_text_field( wp_unslash( $_POST[ Parcelflare_Order_Mapper::META_FORMAT ] ) );
			$product->update_meta_data( Parcelflare_Order_Mapper::META_FORMAT, in_array( $format, Parcelflare_Order_Mapper::FORMAT_RANK, true ) ? $format : '' );
		}
		// phpcs:enable
	}
}
