<?php
/**
 * Reports: one audit view over every message the plugin sent or received.
 *
 * The plugin keeps two stores: the notification log (uniom_connect_log) and
 * the inbox (uniom_connect_inbox). Each one alone tells only half the story:
 * the log has the automation trail plus the errors, the inbox has the real
 * conversation. This class unions them at query time instead of copying rows,
 * so nothing has to be migrated and old data shows up immediately.
 *
 * Rules for the union:
 *  - every log row is one report row (its event decides the source);
 *  - an inbox outbound row is dropped when the log already has the same
 *    account + message id, because plugin notifications are stored in both
 *    places (queue worker copies them into the inbox to keep threads alive);
 *  - inbox rows keep their direction, so incoming replies show under the
 *    "received" filter.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Reports {

	const DEFAULT_DAYS = 7;

	/**
	 * Range presets: key => days (0 = everything).
	 *
	 * @return array<string,int>
	 */
	public static function ranges() {
		return array(
			'1'  => 1,
			'7'  => 7,
			'30' => 30,
			'90' => 90,
			'0'  => 0,
		);
	}

	/**
	 * Normalise the request args into a safe query shape.
	 *
	 * @param array $raw Raw input.
	 * @return array
	 */
	public static function normalize( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();

		$days = isset( $raw['days'] ) ? (int) $raw['days'] : self::DEFAULT_DAYS;
		if ( ! in_array( $days, self::ranges(), true ) ) {
			$days = self::DEFAULT_DAYS;
		}

		$direction = isset( $raw['direction'] ) ? sanitize_key( (string) $raw['direction'] ) : 'all';
		if ( ! in_array( $direction, array( 'all', 'out', 'in' ), true ) ) {
			$direction = 'all';
		}

		$status = isset( $raw['status'] ) ? sanitize_key( (string) $raw['status'] ) : '';
		if ( ! in_array( $status, array( '', 'sent', 'queued', 'retrying', 'failed', 'canceled', 'received' ), true ) ) {
			$status = '';
		}

		$source = isset( $raw['source'] ) ? sanitize_key( (string) $raw['source'] ) : '';
		if ( ! in_array( $source, array( '', 'system', 'manual', 'inbound' ), true ) ) {
			$source = '';
		}

		$event  = isset( $raw['event'] ) ? sanitize_key( (string) $raw['event'] ) : '';
		$account = isset( $raw['credential_id'] ) ? (int) $raw['credential_id'] : 0;
		$search  = isset( $raw['search'] ) ? sanitize_text_field( (string) $raw['search'] ) : '';

		$per_page = isset( $raw['per_page'] ) ? (int) $raw['per_page'] : 20;
		$per_page = max( 5, min( 100, $per_page ) );
		$page     = isset( $raw['page'] ) ? max( 1, (int) $raw['page'] ) : 1;

		return array(
			'days'          => $days,
			'direction'     => $direction,
			'status'        => $status,
			'source'        => $source,
			'event'         => $event,
			'credential_id' => $account,
			'search'        => $search,
			'per_page'      => $per_page,
			'page'          => $page,
		);
	}

	/**
	 * Build the WHERE fragment + params shared by rows and counters.
	 *
	 * Both halves of the union use the same placeholder order so the same
	 * params array can be passed to every prepared statement.
	 *
	 * @param array  $args   Normalised args.
	 * @param string $cutoff Cut-off datetime; '' when there is none.
	 * @return array{0:string,1:array}
	 */
	private static function where( $args, $cutoff ) {
		$log_where   = array( '1=1' );
		$inbox_where = array( '1=1' );
		// Queue rows that have no log row yet (still waiting for the worker).
		$queue_where = array( "q.status IN ('pending','processing')", 'q.log_id = 0' );
		$log_params   = array();
		$inbox_params = array();
		$queue_params = array();

		if ( '' !== $cutoff ) {
			$log_where[]   = 'l.created >= %s';
			$inbox_where[] = 'i.created >= %s';
			$queue_where[] = 'q.created >= %s';
			$log_params[]   = $cutoff;
			$inbox_params[] = $cutoff;
			$queue_params[] = $cutoff;
		}

		if ( $args['credential_id'] ) {
			$log_where[]   = 'l.credential_id = %d';
			$inbox_where[] = 'i.credential_id = %d';
			$queue_where[] = 'q.credential_id = %d';
			$log_params[]   = (int) $args['credential_id'];
			$inbox_params[] = (int) $args['credential_id'];
			$queue_params[] = (int) $args['credential_id'];
		}

		if ( '' !== $args['event'] ) {
			if ( 'manual' === $args['event'] ) {
				// "Manual" is not a stored event: it means inbox-only sends and
				// replies that never passed through the notification log.
				$log_where[]   = '1=0';
				$inbox_where[] = "i.direction = 'out'";
				$queue_where[] = '1=0';
			} else {
				$log_where[]   = 'l.event = %s';
				$inbox_where[] = '1=0';
				$queue_where[] = 'q.event = %s';
				$log_params[]   = $args['event'];
				$queue_params[] = $args['event'];
			}
		} elseif ( 'system' === $args['source'] ) {
			$inbox_where[] = '1=0';
		} elseif ( 'manual' === $args['source'] ) {
			$log_where[]   = '1=0';
			$inbox_where[] = "i.direction = 'out'";
			$queue_where[] = '1=0';
		} elseif ( 'inbound' === $args['source'] ) {
			$log_where[]   = '1=0';
			$inbox_where[] = "i.direction = 'in'";
			$queue_where[] = '1=0';
		}

		if ( 'out' === $args['direction'] ) {
			$inbox_where[] = "i.direction = 'out'";
		} elseif ( 'in' === $args['direction'] ) {
			$log_where[]   = '1=0';
			$inbox_where[] = "i.direction = 'in'";
			$queue_where[] = '1=0';
		}

		if ( 'received' === $args['status'] ) {
			$log_where[]   = '1=0';
			$inbox_where[] = "i.direction = 'in'";
			$queue_where[] = '1=0';
		} elseif ( 'queued' === $args['status'] ) {
			$log_where[]   = "l.status IN ('queued')";
			$inbox_where[] = "i.direction = 'out' AND i.state = %s";
			$inbox_params[] = $args['status'];
		} elseif ( '' !== $args['status'] ) {
			$log_where[]   = 'l.status = %s';
			$inbox_where[] = "i.direction = 'out' AND i.state = %s";
			$queue_where[] = '1=0';
			$log_params[]   = $args['status'];
			$inbox_params[] = $args['status'];
		}

		// Search runs over the visible text and the recipient label only —
		// never the stored JSON columns.
		if ( '' !== $args['search'] ) {
			$like = '%' . $args['search'] . '%';
			$log_where[]   = '(l.text LIKE %s OR l.chat_label LIKE %s OR l.chat_id LIKE %s)';
			$inbox_where[] = '(i.text LIKE %s OR i.chat_title LIKE %s OR i.chat_id LIKE %s OR i.sender_name LIKE %s OR i.topic_title LIKE %s)';
			$queue_where[] = '(q.text LIKE %s OR q.chat_label LIKE %s OR q.chat_id LIKE %s)';
			$log_params   = array_merge( $log_params, array( $like, $like, $like ) );
			$inbox_params = array_merge( $inbox_params, array( $like, $like, $like, $like, $like ) );
			$queue_params = array_merge( $queue_params, array( $like, $like, $like ) );
		}

		$log_sql   = implode( ' AND ', $log_where );
		$inbox_sql = implode( ' AND ', $inbox_where );
		$queue_sql = implode( ' AND ', $queue_where );
		// Placeholders bind textually: log, then inbox, then queue.
		$params = array_merge( $log_params, $inbox_params, $queue_params );

		$sql = "SELECT 'log' AS src, l.id AS src_id, l.event AS event, l.status AS status,
		               l.credential_id AS credential_id, l.platform AS platform, l.chat_id AS chat_id,
		               l.chat_label AS chat_label, l.text AS body, l.attempts AS attempts, l.error AS error,
		               l.message_id AS message_id, l.created AS created,
		               '' AS direction, '' AS chat_title, '' AS sender_name, '' AS media, '' AS state
		        FROM {log} l
		        WHERE {$log_sql}
		        UNION ALL
		        SELECT 'inbox' AS src, i.id AS src_id, '' AS event,
		               CASE WHEN i.direction = 'in' THEN 'received' ELSE i.state END AS status,
		               i.credential_id AS credential_id, i.platform AS platform, i.chat_id AS chat_id,
		               i.chat_title AS chat_label, i.text AS body, 0 AS attempts, i.error_text AS error,
		               i.message_id AS message_id, i.created AS created,
		               i.direction AS direction, i.chat_title AS chat_title, i.sender_name AS sender_name,
		               i.media AS media, i.state AS state
		        FROM {inbox} i
		        WHERE {$inbox_sql}" . self::dedupe_clause() . "
		        UNION ALL
		        SELECT 'queue' AS src, q.id AS src_id, q.event AS event, 'queued' AS status,
		               q.credential_id AS credential_id, '' AS platform, q.chat_id AS chat_id,
		               q.chat_label AS chat_label, q.text AS body, q.attempts AS attempts, '' AS error,
		               0 AS message_id, q.created AS created,
		               '' AS direction, '' AS chat_title, '' AS sender_name, '' AS media, '' AS state
		        FROM {queue} q
		        WHERE {$queue_sql}";

		return array( $sql, $params );
	}

	/**
	 * Skip outbound inbox rows that the notification log already represents.

	/**
	 * Skip outbound inbox rows that the notification log already represents.
	 *
	 * Two cases:
	 *  - rows written after the origin column existed carry origin
	 *    'notification' — they are always a copy of a log row, drop them;
	 *  - legacy copies are matched on account + chat + message id (exact,
	 *    because message ids are per-chat on every messenger platform).
	 *
	 * Manual sends and inbound rows are never touched.
	 *
	 * @return string
	 */
	private static function dedupe_clause() {
		return '' .
			' AND NOT ( i.direction = \'out\' AND ( ' .
			" i.origin = 'notification' OR ( i.message_id > 0 AND EXISTS ( " .
			'SELECT 1 FROM {log} l2 WHERE l2.credential_id = i.credential_id ' .
			'AND l2.message_id = i.message_id AND l2.chat_id = i.chat_id ) ) ) ) ';
	}

	/**
	 * Hydrate rows into the shape the JS expects (shared by list + CSV).
	 *
	 * @param array $rows   Raw union rows.
	 * @param array $labels event labels (key => label).
	 * @return array
	 */
	private static function hydrate( $rows, $labels ) {
		$out = array();

		foreach ( (array) $rows as $row ) {
			$src    = isset( $row['src'] ) ? (string) $row['src'] : 'log';
			$event  = isset( $row['event'] ) ? (string) $row['event'] : '';
			$body   = isset( $row['body'] ) ? (string) $row['body'] : '';
			$status = isset( $row['status'] ) ? (string) $row['status'] : '';

			$direction = 'out';
			$kind      = 'text';
			$source    = 'manual';
			$media     = null;

			if ( 'log' === $src ) {
				$source = 'system';
			} elseif ( 'queue' === $src ) {
				$source = 'system';
				$status = 'queued';
			} else {
				$direction = isset( $row['direction'] ) && 'in' === $row['direction'] ? 'in' : 'out';
				$source    = 'in' === $direction ? 'inbound' : 'manual';
				if ( ! empty( $row['media'] ) ) {
					$media = json_decode( (string) $row['media'], true );
					if ( is_array( $media ) && ! empty( $media['kind'] ) ) {
						$kind = (string) $media['kind'];
					}
				}
				if ( 'in' === $direction ) {
					$status = 'received';
				}
			}

			$label = '';
			if ( '' !== $event ) {
				$label = isset( $labels[ $event ] ) ? (string) $labels[ $event ] : $event;
			} elseif ( 'inbound' === $source ) {
				$label = 'in' === $direction ? __( 'Incoming message', 'uniom-connect' ) : __( 'Manual send', 'uniom-connect' );
			}

			$recipient = isset( $row['chat_label'] ) ? (string) $row['chat_label'] : '';
			$chat_id   = isset( $row['chat_id'] ) ? (string) $row['chat_id'] : '';
			if ( '' === $recipient ) {
				$recipient = $chat_id;
			}
			// Phone targets are masked like everywhere else in the admin.
			if ( preg_match( '/^\+\d{7,}$/', $chat_id ) ) {
				$recipient = Uniom_Connect_Api::short_phone( $chat_id );
			}

			$credential_id = (int) ( isset( $row['credential_id'] ) ? $row['credential_id'] : 0 );
			$account_view  = $credential_id ? Uniom_Connect_Accounts::view( $credential_id ) : null;

			$out[] = array(
				'src'             => $src,
				'id'              => (int) ( isset( $row['src_id'] ) ? $row['src_id'] : 0 ),
				'event'           => $event,
				'event_label'     => $label,
				'source'          => $source,
				'direction'       => $direction,
				'kind'            => $kind,
				'status'          => $status,
				'credential_id'   => $credential_id,
				'account_label'   => $account_view ? Uniom_Connect_Accounts::filter_label( $account_view ) : __( 'Default account', 'uniom-connect' ),
				'platform'        => isset( $row['platform'] ) ? (string) $row['platform'] : '',
				'chat_id'         => $chat_id,
				'chat_title'      => isset( $row['chat_title'] ) ? (string) $row['chat_title'] : '',
				'sender_name'     => isset( $row['sender_name'] ) ? (string) $row['sender_name'] : '',
				'recipient'       => $recipient,
				'body'            => $body,
				'attempts'        => (int) ( isset( $row['attempts'] ) ? $row['attempts'] : 0 ),
				'error'           => isset( $row['error'] ) ? Uniom_Connect_Logger::mask_phones( (string) $row['error'] ) : '',
				'message_id'      => (int) ( isset( $row['message_id'] ) ? $row['message_id'] : 0 ),
				'created'         => isset( $row['created'] ) ? (string) $row['created'] : '',
			);
		}

		return $out;
	}

	/**
	 * Labels for every event key including the ones without a schema entry.
	 *
	 * @return array<string,string>
	 */
	public static function event_labels() {
		$labels = array();
		foreach ( Uniom_Connect_Settings::event_schema() as $key => $schema ) {
			$labels[ $key ] = isset( $schema['label'] ) ? (string) $schema['label'] : $key;
		}

		// Synthetic events the log can actually hold.
		$extra = array(
			'test'             => __( 'Test message', 'uniom-connect' ),
			'post_published_edit'    => __( 'Post edit sync', 'uniom-connect' ),
			'product_published_edit' => __( 'Product edit sync', 'uniom-connect' ),
		);
		foreach ( $extra as $key => $label ) {
			if ( ! isset( $labels[ $key ] ) ) {
				$labels[ $key ] = $label;
			}
		}

		return $labels;
	}

	/**
	 * Distinct event keys seen in the log (drives the event filter).
	 *
	 * @return array<string,string> key => label
	 */
	public static function events_available() {
		global $wpdb;
		$table = Uniom_Connect_Logger::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$keys   = $wpdb->get_col( "SELECT DISTINCT event FROM {$table} WHERE event <> '' ORDER BY event ASC" );
		$labels = self::event_labels();
		$out    = array();

		foreach ( (array) $keys as $key ) {
			$key          = (string) $key;
			$out[ $key ] = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
		}
		// Always offer the manual bucket: manual sends have no event row.
		$out['manual'] = __( 'Manual send', 'uniom-connect' );

		return $out;
	}

	/**
	 * Cut-off datetime for the chosen range, in site wall-clock time.
	 *
	 * @param int $days Days back (0 = none).
	 * @return string
	 */
	private static function cutoff( $days ) {
		if ( $days <= 0 ) {
			return '';
		}
		return wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Paginated rows + total for the current filters.
	 *
	 * @param array $args Normalised args.
	 * @return array{items:array,total:int,page:int,pages:int}
	 */
	public static function query( $args ) {
		global $wpdb;

		$cutoff = self::cutoff( $args['days'] );
		list( $sql, $params ) = self::where( $args, $cutoff );

		$sql = str_replace(
			array( '{log}', '{inbox}', '{queue}' ),
			array( Uniom_Connect_Logger::table(), Uniom_Connect_Inbox::table(), Uniom_Connect_Queue::table() ),
			$sql
		);

		$count_sql = 'SELECT COUNT(*) FROM (' . $sql . ') AS r';
		if ( $params ) {
			$count_sql = $wpdb->prepare( $count_sql, $params );
		}
		$total = (int) $wpdb->get_var( $count_sql );

		$per_page = (int) $args['per_page'];
		$page     = (int) $args['page'];
		$offset   = ( $page - 1 ) * $per_page;

		$list_params   = array_merge( $params, array( $per_page, $offset ) );
		$list_sql      = 'SELECT * FROM (' . $sql . ') AS r ORDER BY created DESC, src_id DESC LIMIT %d OFFSET %d';
		$rows          = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A );

		$items = self::hydrate( is_array( $rows ) ? $rows : array(), self::event_labels() );
		self::attach_queue_ids( $items );

		return array(
			'items' => $items,
			'total' => $total,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/**
	 * Attach the queue row behind each log row, so failed sends can be
	 * retried and pending ones canceled. One query for the whole page.
	 *
	 * @param array $items Hydrated items (modified in place).
	 */
	private static function attach_queue_ids( &$items ) {
		global $wpdb;

		foreach ( $items as &$item ) {
			$item['queue_id']     = 0;
			$item['queue_status'] = '';
			if ( 'queue' === $item['src'] ) {
				$item['queue_id']     = $item['id'];
				$item['queue_status'] = 'pending';
			}
		}
		unset( $item );

		$log_ids = array();
		foreach ( $items as $item ) {
			if ( 'log' === $item['src'] && $item['id'] > 0 ) {
				$log_ids[] = (int) $item['id'];
			}
		}
		if ( ! $log_ids ) {
			return;
		}

		$table  = Uniom_Connect_Queue::table();
		$in_sql = implode( ',', array_map( 'intval', $log_ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$map_rows = $wpdb->get_results( "SELECT id, log_id, status FROM {$table} WHERE log_id IN ({$in_sql})", ARRAY_A );
		$map      = array();
		foreach ( (array) $map_rows as $row ) {
			$map[ (int) $row['log_id'] ] = array(
				'queue_id'     => (int) $row['id'],
				'queue_status' => (string) $row['status'],
			);
		}

		foreach ( $items as &$item ) {
			if ( 'log' === $item['src'] && isset( $map[ $item['id'] ] ) ) {
				$item['queue_id']     = $map[ $item['id'] ]['queue_id'];
				$item['queue_status'] = $map[ $item['id'] ]['queue_status'];
			}
		}
		unset( $item );
	}

	/**
	 * Summary counters for the KPI strip and the two breakdown tables.
	 *
	 * Counts come from the same filtered union, so the strip always agrees
	 * with the list below it.
	 *
	 * @param array $args Normalised args.
	 * @return array
	 */
	public static function summary( $args ) {
		global $wpdb;

		$cutoff = self::cutoff( $args['days'] );
		list( $sql, $params ) = self::where( $args, $cutoff );

		$sql = str_replace(
			array( '{log}', '{inbox}', '{queue}' ),
			array( Uniom_Connect_Logger::table(), Uniom_Connect_Inbox::table(), Uniom_Connect_Queue::table() ),
			$sql
		);

		$counts_sql = "SELECT
				SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent,
				SUM(CASE WHEN status IN ('failed','retrying') THEN 1 ELSE 0 END) AS failed,
				SUM(CASE WHEN status = 'queued' THEN 1 ELSE 0 END) AS queued,
				SUM(CASE WHEN status = 'canceled' THEN 1 ELSE 0 END) AS canceled,
				SUM(CASE WHEN status = 'received' THEN 1 ELSE 0 END) AS received,
				COUNT(*) AS total
			FROM (" . $sql . ') AS r';
		if ( $params ) {
			$counts_sql = $wpdb->prepare( $counts_sql, $params );
		}
		$counts = $wpdb->get_row( $counts_sql, ARRAY_A );
		$counts = is_array( $counts ) ? $counts : array();

		$sent     = (int) ( isset( $counts['sent'] ) ? $counts['sent'] : 0 );
		$failed   = (int) ( isset( $counts['failed'] ) ? $counts['failed'] : 0 );
		$queued   = (int) ( isset( $counts['queued'] ) ? $counts['queued'] : 0 );
		$canceled = (int) ( isset( $counts['canceled'] ) ? $counts['canceled'] : 0 );
		$received = (int) ( isset( $counts['received'] ) ? $counts['received'] : 0 );
		$total    = (int) ( isset( $counts['total'] ) ? $counts['total'] : 0 );

		$deliverable = $sent + $failed;
		$success     = $deliverable > 0 ? (int) round( ( $sent / $deliverable ) * 100 ) : 0;

		// Breakdown by account.
		$by_account_sql = "SELECT credential_id, platform,
				SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent,
				SUM(CASE WHEN status IN ('failed','retrying') THEN 1 ELSE 0 END) AS failed,
				COUNT(*) AS total
			FROM (" . $sql . ') AS r GROUP BY credential_id, platform ORDER BY total DESC LIMIT 20';
		if ( $params ) {
			$by_account_sql = $wpdb->prepare( $by_account_sql, $params );
		}
		$by_account_rows = $wpdb->get_results( $by_account_sql, ARRAY_A );
		$accounts        = array();

		foreach ( (array) $by_account_rows as $row ) {
			$cid      = (int) $row['credential_id'];
			$view     = $cid ? Uniom_Connect_Accounts::view( $cid ) : null;
			$accounts[] = array(
				'credential_id' => $cid,
				'platform'      => isset( $row['platform'] ) ? (string) $row['platform'] : '',
				'label'         => $view ? Uniom_Connect_Accounts::filter_label( $view ) : __( 'Default account', 'uniom-connect' ),
				'sent'          => (int) $row['sent'],
				'failed'        => (int) $row['failed'],
				'total'         => (int) $row['total'],
			);
		}

		// Breakdown by event: only real events; manual/inbound bucket stays
		// outside because it would dwarf the table on busy inboxes.
		$by_event_sql = "SELECT event,
				SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent,
				SUM(CASE WHEN status IN ('failed','retrying') THEN 1 ELSE 0 END) AS failed,
				COUNT(*) AS total
			FROM (" . $sql . ") AS r WHERE event <> '' GROUP BY event ORDER BY total DESC LIMIT 20";
		if ( $params ) {
			$by_event_sql = $wpdb->prepare( $by_event_sql, $params );
		}
		$by_event_rows = $wpdb->get_results( $by_event_sql, ARRAY_A );
		$labels        = self::event_labels();
		$events        = array();

		foreach ( (array) $by_event_rows as $row ) {
			$key      = (string) $row['event'];
			$events[] = array(
				'event'  => $key,
				'label'  => isset( $labels[ $key ] ) ? $labels[ $key ] : $key,
				'sent'   => (int) $row['sent'],
				'failed' => (int) $row['failed'],
				'total'  => (int) $row['total'],
			);
		}

		return array(
			'sent'        => $sent,
			'failed'      => $failed,
			'queued'      => $queued,
			'canceled'    => $canceled,
			'received'    => $received,
			'total'       => $total,
			'success'     => $success,
			'by_account'  => $accounts,
			'by_event'    => $events,
		);
	}

	/**
	 * One row for the CSV export, shaped like query() items.
	 *
	 * @param array $args Normalised args (page size overridden by filter).
	 * @return array
	 */
	public static function export( $args ) {
		$args['per_page'] = (int) apply_filters( 'uniom_connect_reports_export_limit', 5000 );
		$args['page']     = 1;
		$result           = self::query( $args );
		return $result['items'];
	}

	/**
	 * Human status label used in the CSV (the JS uses its own i18n map).
	 *
	 * @param string $status Raw status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$map = array(
			''         => __( 'Unknown', 'uniom-connect' ),
			'sent'     => __( 'Sent', 'uniom-connect' ),
			'queued'   => __( 'Queued', 'uniom-connect' ),
			'retrying' => __( 'Retrying', 'uniom-connect' ),
			'failed'   => __( 'Failed', 'uniom-connect' ),
			'canceled' => __( 'Canceled', 'uniom-connect' ),
			'received' => __( 'Received', 'uniom-connect' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : $status;
	}
}
