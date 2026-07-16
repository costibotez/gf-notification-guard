<?php
/**
 * WP_List_Table implementation for the notification ledger.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders the filterable ledger with a per-row Resend action.
 */
class GFNG_Ledger_Table extends WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'gfng_ledger_row',
				'plural'   => 'gfng_ledger_rows',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Column definitions.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'status'            => __( 'Status', 'gf-notification-guard' ),
			'created_at'        => __( 'When', 'gf-notification-guard' ),
			'form'              => __( 'Form', 'gf-notification-guard' ),
			'entry_id'          => __( 'Entry', 'gf-notification-guard' ),
			'notification_name' => __( 'Notification', 'gf-notification-guard' ),
			'recipient'         => __( 'Recipient', 'gf-notification-guard' ),
			'reason'            => __( 'Reason', 'gf-notification-guard' ),
			'attempts'          => __( 'Attempts', 'gf-notification-guard' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'created_at' => array( 'created_at', true ),
			'status'     => array( 'status', false ),
			'entry_id'   => array( 'entry_id', false ),
			'attempts'   => array( 'attempts', false ),
		);
	}

	/**
	 * Load, filter, sort and paginate the ledger rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page = 20;

		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		// Read-only filters; nonce-verified for the search box below.
		$args = array(
			'form_id'  => isset( $_GET['form_id'] ) ? absint( wp_unslash( $_GET['form_id'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'date'     => isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'paged'    => $this->get_pagenum(),
			'per_page' => $per_page,
		);

		$total = GFNG_Ledger::count( $args );

		$this->items = GFNG_Ledger::query( $args );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * Default column renderer with escaping.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Status column with a coloured traffic-light badge.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		$status = (string) $item['status'];

		$map = array(
			GFNG_Ledger::STATUS_SENT     => array( __( 'Sent', 'gf-notification-guard' ), '#10B981' ),
			GFNG_Ledger::STATUS_FAILED   => array( __( 'Failed', 'gf-notification-guard' ), '#EF4444' ),
			GFNG_Ledger::STATUS_SKIPPED  => array( __( 'Skipped', 'gf-notification-guard' ), '#F59E0B' ),
			GFNG_Ledger::STATUS_RETRYING => array( __( 'Retrying', 'gf-notification-guard' ), '#6366F1' ),
		);

		$label = $map[ $status ][0] ?? ucfirst( $status );
		$color = $map[ $status ][1] ?? '#64748B';

		return sprintf(
			'<span class="gfng-badge" style="background:%1$s;">%2$s</span>',
			esc_attr( $color ),
			esc_html( $label )
		);
	}

	/**
	 * Human-friendly relative timestamp.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_created_at( $item ) {
		$ts = strtotime( (string) $item['created_at'] . ' UTC' );
		if ( ! $ts ) {
			return '&mdash;';
		}

		// Show the stored UTC value converted to the site's timezone on hover.
		$local = get_date_from_gmt( (string) $item['created_at'], 'Y-m-d H:i:s' );

		return sprintf(
			'<abbr title="%1$s">%2$s</abbr>',
			esc_attr( $local ),
			esc_html(
				sprintf(
					/* translators: %s: human-readable time difference. */
					__( '%s ago', 'gf-notification-guard' ),
					human_time_diff( $ts, time() )
				)
			)
		);
	}

	/**
	 * Form column resolves the form title.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_form( $item ) {
		$form_id = (int) $item['form_id'];

		if ( class_exists( 'GFAPI' ) ) {
			$form = GFAPI::get_form( $form_id );
			if ( $form && ! empty( $form['title'] ) ) {
				return esc_html( (string) $form['title'] );
			}
		}

		/* translators: %d: form ID. */
		return esc_html( sprintf( __( 'Form #%d', 'gf-notification-guard' ), $form_id ) );
	}

	/**
	 * Entry column links through to the GF entry detail screen.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_entry_id( $item ) {
		$entry_id = (int) $item['entry_id'];
		$form_id  = (int) $item['form_id'];

		if ( ! $entry_id ) {
			return '&mdash;';
		}

		$url = add_query_arg(
			array(
				'page' => 'gf_entries',
				'view' => 'entry',
				'id'   => $form_id,
				'lid'  => $entry_id,
			),
			admin_url( 'admin.php' )
		);

		return sprintf( '<a href="%1$s">#%2$d</a>', esc_url( $url ), $entry_id );
	}

	/**
	 * Notification column carries the Resend row action for failable rows.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_notification_name( $item ) {
		$name    = esc_html( (string) $item['notification_name'] );
		$actions = array();

		if ( in_array( $item['status'], array( GFNG_Ledger::STATUS_FAILED, GFNG_Ledger::STATUS_SKIPPED, GFNG_Ledger::STATUS_RETRYING ), true ) ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'page'    => 'gfng_ledger',
						'action'  => 'gfng_resend',
						'row'     => (int) $item['id'],
					),
					admin_url( 'admin.php' )
				),
				'gfng_resend_' . (int) $item['id']
			);

			$actions['resend'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $url ),
				esc_html__( 'Resend', 'gf-notification-guard' )
			);
		}

		return $name . $this->row_actions( $actions );
	}

	/**
	 * Message shown when the ledger is empty.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No notification activity recorded yet. Submit a form entry to see it appear here.', 'gf-notification-guard' );
	}

	/**
	 * Render the form/status/date filter controls above the table.
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$selected_form   = isset( $_GET['form_id'] ) ? absint( wp_unslash( $_GET['form_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_date   = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		echo '<div class="alignleft actions">';

		// Form filter.
		echo '<label class="screen-reader-text" for="gfng-form">' . esc_html__( 'Filter by form', 'gf-notification-guard' ) . '</label>';
		echo '<select name="form_id" id="gfng-form">';
		echo '<option value="0">' . esc_html__( 'All forms', 'gf-notification-guard' ) . '</option>';
		if ( class_exists( 'GFAPI' ) ) {
			foreach ( GFAPI::get_forms() as $form ) {
				printf(
					'<option value="%1$d" %2$s>%3$s</option>',
					(int) $form['id'],
					selected( $selected_form, (int) $form['id'], false ),
					esc_html( $form['title'] )
				);
			}
		}
		echo '</select>';

		// Status filter.
		$statuses = array(
			''                           => __( 'All statuses', 'gf-notification-guard' ),
			GFNG_Ledger::STATUS_SENT     => __( 'Sent', 'gf-notification-guard' ),
			GFNG_Ledger::STATUS_FAILED   => __( 'Failed', 'gf-notification-guard' ),
			GFNG_Ledger::STATUS_SKIPPED  => __( 'Skipped', 'gf-notification-guard' ),
			GFNG_Ledger::STATUS_RETRYING => __( 'Retrying', 'gf-notification-guard' ),
		);
		echo '<label class="screen-reader-text" for="gfng-status">' . esc_html__( 'Filter by status', 'gf-notification-guard' ) . '</label>';
		echo '<select name="status" id="gfng-status">';
		foreach ( $statuses as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $selected_status, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		// Date filter.
		echo '<label class="screen-reader-text" for="gfng-date">' . esc_html__( 'Filter by date', 'gf-notification-guard' ) . '</label>';
		printf(
			'<input type="date" name="date" id="gfng-date" value="%s" />',
			esc_attr( $selected_date )
		);

		submit_button( __( 'Filter', 'gf-notification-guard' ), '', 'filter_action', false );

		echo '</div>';
	}
}
