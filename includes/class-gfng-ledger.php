<?php
/**
 * Notification ledger: schema, CRUD and retention pruning.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Data-access layer for the {prefix}gfng_ledger table.
 *
 * Every method that touches the database is static; there is no per-request
 * state to hold. Statuses are constrained to the four values the capture,
 * retry and report subsystems agree on.
 */
class GFNG_Ledger {

	const STATUS_SENT     = 'sent';
	const STATUS_FAILED   = 'failed';
	const STATUS_SKIPPED  = 'skipped';
	const STATUS_RETRYING = 'retrying';

	/**
	 * Fully-qualified table name including the site prefix.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'gfng_ledger';
	}

	/**
	 * Create or upgrade the ledger table via dbDelta.
	 *
	 * dbDelta is idempotent, so this runs safely on both activation and
	 * version upgrades. The formatting (two spaces after PRIMARY KEY, one
	 * field per line) is required by dbDelta's naive parser.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			entry_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			form_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			notification_id VARCHAR(191) NOT NULL DEFAULT '',
			notification_name VARCHAR(255) NOT NULL DEFAULT '',
			recipient TEXT NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'retrying',
			reason TEXT NOT NULL,
			attempts TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY entry_id (entry_id),
			KEY form_id (form_id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );

		update_option( 'gfng_db_version', GFNG_VERSION );
	}

	/**
	 * Insert a ledger row.
	 *
	 * @param array $data Column values (entry_id, form_id, notification_id, etc.).
	 * @return int Inserted row ID, or 0 on failure.
	 */
	public static function insert( array $data ) {
		global $wpdb;

		// Store in UTC so the trailing-window queries in stats_by_form() and
		// prune() (which build UTC cutoffs with gmdate) compare correctly.
		$now = gmdate( 'Y-m-d H:i:s' );

		$row = wp_parse_args(
			$data,
			array(
				'entry_id'          => 0,
				'form_id'           => 0,
				'notification_id'   => '',
				'notification_name' => '',
				'recipient'         => '',
				'status'            => self::STATUS_RETRYING,
				'reason'            => '',
				'attempts'          => 0,
				'created_at'        => $now,
				'updated_at'        => $now,
			)
		);

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table_name(),
			array(
				'entry_id'          => (int) $row['entry_id'],
				'form_id'           => (int) $row['form_id'],
				'notification_id'   => (string) $row['notification_id'],
				'notification_name' => (string) $row['notification_name'],
				'recipient'         => (string) $row['recipient'],
				'status'            => (string) $row['status'],
				'reason'            => (string) $row['reason'],
				'attempts'          => (int) $row['attempts'],
				'created_at'        => (string) $row['created_at'],
				'updated_at'        => (string) $row['updated_at'],
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a ledger row by ID.
	 *
	 * Always refreshes updated_at. Callers pass only the columns they want to
	 * change.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Columns to update.
	 * @return bool
	 */
	public static function update( $id, array $data ) {
		global $wpdb;

		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		$formats = array();
		foreach ( $data as $key => $value ) {
			$formats[] = ( 'attempts' === $key || 'entry_id' === $key || 'form_id' === $key ) ? '%d' : '%s';
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table_name(),
			$data,
			array( 'id' => (int) $id ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Fetch a single row by ID.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = self::table_name();

		// Table name is derived from $wpdb->prefix, not user input.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Query ledger rows with optional filters and pagination.
	 *
	 * @param array $args {
	 *     Optional. Query arguments.
	 *
	 *     @type int    $form_id  Filter by form.
	 *     @type string $status   Filter by status.
	 *     @type string $date     Filter by created_at date (Y-m-d).
	 *     @type int    $entry_id Filter by entry.
	 *     @type string $search   Search recipient / notification name.
	 *     @type string $orderby  Column to sort by.
	 *     @type string $order    ASC or DESC.
	 *     @type int    $per_page Rows per page.
	 *     @type int    $paged    Page number (1-based).
	 * }
	 * @return array List of associative row arrays.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;

		$where  = self::build_where( $args );
		$table  = self::table_name();
		$order  = self::sanitize_order( $args );
		$paged  = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$per    = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$offset = ( $paged - 1 ) * $per;

		// $where and $order are built from a fixed allow-list; params are bound.
		$sql = $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT * FROM {$table} {$where['sql']} ORDER BY {$order} LIMIT %d OFFSET %d",
			array_merge( $where['params'], array( $per, $offset ) )
		);

		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Count rows matching the same filters used by query().
	 *
	 * @param array $args Filter arguments.
	 * @return int
	 */
	public static function count( array $args = array() ) {
		global $wpdb;

		$where = self::build_where( $args );
		$table = self::table_name();

		if ( empty( $where['params'] ) ) {
			// No bound params: safe to run the constant query directly.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where['sql']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$sql = $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT COUNT(*) FROM {$table} {$where['sql']}",
			$where['params']
		);

		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Aggregate status counts per form over a trailing window.
	 *
	 * @param int $days Number of days to look back.
	 * @return array Map of form_id => [ sent, failed, skipped, retrying, total ].
	 */
	public static function stats_by_form( $days = 7 ) {
		global $wpdb;

		$table = self::table_name();
		$since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT form_id, status, COUNT(*) AS c FROM {$table} WHERE created_at >= %s GROUP BY form_id, status",
				$since
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$fid = (int) $row['form_id'];
			if ( ! isset( $out[ $fid ] ) ) {
				$out[ $fid ] = array(
					'sent'     => 0,
					'failed'   => 0,
					'skipped'  => 0,
					'retrying' => 0,
					'total'    => 0,
				);
			}

			$status = $row['status'];
			if ( isset( $out[ $fid ][ $status ] ) ) {
				$out[ $fid ][ $status ] = (int) $row['c'];
			}
			$out[ $fid ]['total'] += (int) $row['c'];
		}

		return $out;
	}

	/**
	 * Delete rows older than the retention window.
	 *
	 * @param int $retention_days Days of history to keep.
	 * @return int Number of rows removed.
	 */
	public static function prune( $retention_days ) {
		global $wpdb;

		$retention_days = max( 1, (int) $retention_days );
		$table          = self::table_name();
		$cutoff         = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff )
		);
	}

	/**
	 * Drop the ledger table. Called only from uninstall.php.
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;

		$table = self::table_name();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Build a parameterised WHERE clause from filter args.
	 *
	 * @param array $args Filter arguments.
	 * @return array { @type string $sql, @type array $params }
	 */
	private static function build_where( array $args ) {
		$clauses = array();
		$params  = array();

		if ( ! empty( $args['form_id'] ) ) {
			$clauses[] = 'form_id = %d';
			$params[]  = (int) $args['form_id'];
		}

		if ( ! empty( $args['entry_id'] ) ) {
			$clauses[] = 'entry_id = %d';
			$params[]  = (int) $args['entry_id'];
		}

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::statuses(), true ) ) {
			$clauses[] = 'status = %s';
			$params[]  = (string) $args['status'];
		}

		if ( ! empty( $args['date'] ) ) {
			$clauses[] = 'DATE(created_at) = %s';
			$params[]  = (string) $args['date'];
		}

		if ( ! empty( $args['search'] ) ) {
			$like      = '%' . $GLOBALS['wpdb']->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = '(recipient LIKE %s OR notification_name LIKE %s)';
			$params[]  = $like;
			$params[]  = $like;
		}

		$sql = $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '';

		return array(
			'sql'    => $sql,
			'params' => $params,
		);
	}

	/**
	 * Validate and format the ORDER BY clause against an allow-list.
	 *
	 * @param array $args Query args carrying orderby/order.
	 * @return string
	 */
	private static function sanitize_order( array $args ) {
		$allowed = array( 'id', 'entry_id', 'form_id', 'status', 'attempts', 'created_at', 'updated_at' );
		$orderby = in_array( ( $args['orderby'] ?? '' ), $allowed, true ) ? $args['orderby'] : 'created_at';
		$order   = ( isset( $args['order'] ) && 'asc' === strtolower( $args['order'] ) ) ? 'ASC' : 'DESC';

		return "{$orderby} {$order}";
	}

	/**
	 * The valid status set.
	 *
	 * @return string[]
	 */
	public static function statuses() {
		return array(
			self::STATUS_SENT,
			self::STATUS_FAILED,
			self::STATUS_SKIPPED,
			self::STATUS_RETRYING,
		);
	}
}
