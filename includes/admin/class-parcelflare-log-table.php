<?php
/**
 * Sync log list table.
 *
 * @package OrderSyncForClickDrop
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Log table.
 */
class Parcelflare_Log_Table extends WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'parcelflare-log-entry',
				'plural'   => 'parcelflare-log-entries',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'created_at' => __( 'Time', 'parcelflare' ),
			'level'      => __( 'Level', 'parcelflare' ),
			'order_id'   => __( 'Order', 'parcelflare' ),
			'message'    => __( 'Message', 'parcelflare' ),
			'actions'    => __( 'Action', 'parcelflare' ),
		);
	}

	/**
	 * Current filters from the request (read-only GET filters; no state change).
	 *
	 * @return array
	 */
	private function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$level = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : '';
		return array(
			'level'    => in_array( $level, array( 'info', 'warning', 'error', 'success' ), true ) ? $level : '',
			'order_id' => isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0,
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		);
		// phpcs:enable
	}

	/**
	 * Load items.
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$per_page              = 25;
		$result                = Parcelflare_Logger::query(
			array_merge(
				$this->filters(),
				array(
					'per_page' => $per_page,
					'page'     => $this->get_pagenum(),
				)
			)
		);
		$this->items           = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Level views.
	 *
	 * @return array
	 */
	protected function get_views() {
		$current = $this->filters()['level'];
		$base    = admin_url( 'admin.php?page=parcelflare&tab=log' );
		$views   = array();
		foreach ( array(
			''        => __( 'All', 'parcelflare' ),
			'error'   => __( 'Errors', 'parcelflare' ),
			'warning' => __( 'Warnings', 'parcelflare' ),
			'success' => __( 'Sent', 'parcelflare' ),
			'info'    => __( 'Info', 'parcelflare' ),
		) as $level => $label ) {
			$count                            = Parcelflare_Logger::query(
				array(
					'level'    => $level,
					'per_page' => 1,
				)
			)['total'];
			$views[ $level ? $level : 'all' ] = sprintf( '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>', esc_url( $level ? add_query_arg( 'level', $level, $base ) : $base ), $current === $level ? 'current' : '', esc_html( $label ), (int) $count );
		}
		return $views;
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'Nothing logged yet. Entries appear here as orders are sent to Click & Drop.', 'parcelflare' );
	}

	/**
	 * Default column.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column.
	 * @return string
	 */
	protected function column_default( $item, $column ) {
		switch ( $column ) {
			case 'created_at':
				return esc_html( Parcelflare_Admin::local_time( $item['created_at'] ) );
			case 'level':
				return sprintf( '<span class="parcelflare-level parcelflare-level-%1$s">%1$s</span>', esc_html( $item['level'] ) );
			case 'order_id':
				if ( ! $item['order_id'] ) {
					return '&ndash;';
				}
				$order = wc_get_order( $item['order_id'] );
				return $order ? sprintf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) ) : '#' . (int) $item['order_id'];
			case 'message':
				return esc_html( $item['message'] );
			case 'actions':
				if ( ! $item['order_id'] || ! in_array( $item['level'], array( 'error', 'warning' ), true ) ) {
					return '';
				}
				$order = wc_get_order( $item['order_id'] );
				if ( ! $order || $order->get_meta( Parcelflare_Sync_Service::META_IDENTIFIER ) ) {
					return '';
				}
				return sprintf( '<a class="button button-small" href="%s">%s</a>', esc_url( Parcelflare_Admin::retry_url( $item['order_id'] ) ), esc_html__( 'Retry now', 'parcelflare' ) );
		}
		return '';
	}
}
