<?php
/**
 * Sync log stored in a custom table.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes and reads sync log entries.
 */
class Parcelflare_Logger {

	const DB_VERSION = '1';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'parcelflare_log';
	}

	/**
	 * Create / upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				level varchar(10) NOT NULL DEFAULT 'info',
				event varchar(40) NOT NULL DEFAULT '',
				message text NOT NULL,
				context longtext NULL,
				PRIMARY KEY  (id),
				KEY order_id (order_id),
				KEY level_created (level, created_at)
			) {$charset};"
		);
		update_option( 'parcelflare_db_version', self::DB_VERSION, false );
	}

	/**
	 * Add a log entry.
	 *
	 * @param string $level    info|warning|error|success.
	 * @param string $event    Short machine event name.
	 * @param string $message  Human readable message.
	 * @param int    $order_id Related order id (0 for none).
	 * @param array  $context  Extra data (API keys are stripped).
	 * @return int Insert id.
	 */
	public static function log( $level, $event, $message, $order_id = 0, array $context = array() ) {
		global $wpdb;
		$level = in_array( $level, array( 'info', 'warning', 'error', 'success' ), true ) ? $level : 'info';
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'order_id'   => absint( $order_id ),
				'level'      => $level,
				'event'      => substr( sanitize_key( $event ), 0, 40 ),
				'message'    => wp_strip_all_tags( $message ),
				'context'    => $context ? wp_json_encode( self::redact( $context ) ) : null,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		do_action( 'parcelflare_logged', $level, $event, $message, $order_id, $context );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Remove secrets from context before it is stored.
	 *
	 * @param array $context Context.
	 * @return array
	 */
	public static function redact( array $context ) {
		foreach ( $context as $k => $v ) {
			if ( is_array( $v ) ) {
				$context[ $k ] = self::redact( $v );
			} elseif ( is_string( $k ) && preg_match( '/authori[sz]ation|api_?key|secret|token|password/i', $k ) ) {
				$context[ $k ] = '***';
			}
		}
		return $context;
	}

	/**
	 * Query entries.
	 *
	 * @param array $args level, order_id, search, per_page, page.
	 * @return array{items: array, total: int}
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$args   = wp_parse_args(
			$args,
			array(
				'level'    => '',
				'order_id' => 0,
				'search'   => '',
				'per_page' => 25,
				'page'     => 1,
			)
		);
		$level  = (string) $args['level'];
		$order  = (int) $args['order_id'];
		$search = '' === $args['search'] ? '' : '%' . $wpdb->esc_like( $args['search'] ) . '%';
		$limit  = max( 1, (int) $args['per_page'] );
		$offset = ( max( 1, (int) $args['page'] ) - 1 ) * $limit;
		$table  = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE ( %s = '' OR level = %s ) AND ( %d = 0 OR order_id = %d ) AND ( %s = '' OR message LIKE %s )",
				$table,
				$level,
				$level,
				$order,
				$order,
				$search,
				$search
			)
		);
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( %s = '' OR level = %s ) AND ( %d = 0 OR order_id = %d ) AND ( %s = '' OR message LIKE %s ) ORDER BY id DESC LIMIT %d OFFSET %d",
				$table,
				$level,
				$level,
				$order,
				$order,
				$search,
				$search,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'items' => $items ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Delete entries older than the retention period set on the settings page (0 = keep forever).
	 *
	 * @return int Rows deleted.
	 */
	public static function purge() {
		global $wpdb;
		$days = (int) Parcelflare_Settings::get( 'log_retention_days' );
		if ( $days < 1 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days );
		$table  = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) ); // phpcs:ignore
	}
}
