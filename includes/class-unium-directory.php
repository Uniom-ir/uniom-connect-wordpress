<?php
/**
 * Directory: every chat and contact of each linked account, with ownership.
 *
 * One row per account + chat. Built from getDialogs (paged) and getContacts,
 * then getChatMember tells whether the account may write there (creator or
 * administrator). The last two days of history are backfilled per chat into
 * the inbox table using the same dedupe rules as live updates.
 *
 * Design notes:
 *  - Nothing in here is tuned to a specific account count. The daily cron
 *    syncs every linked account; the manual button syncs one account per
 *    AJAX request so large installs never hit a PHP timeout.
 *  - Chat ids differ per platform (raw, -100<raw>, or a form with a dropped
 *    leading zero on Rubika). id_key() gives one comparable form so a chat
 *    stored by a live update and the same chat returned by getDialogs land
 *    on the same thread.
 *  - Capabilities differ per platform (Bale has no contact list, Eitaa
 *    cannot create member-less groups, Soroush Plus can be down). The sync
 *    reports what happened per account; the UI shows it honestly.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Directory {

	const TABLE_SUFFIX     = 'uniom_connect_directory';
	const STATE_OPTION     = 'unium_connect_directory_state';
	const DAYS_HISTORY     = 2;   // Backfill window.
	const MAX_DIALOGS      = 500; // Same cap the API exposes.
	const MEMBER_BUDGET    = 40;  // getChatMember calls per sync run.
	const BACKFILL_CHATS   = 30;  // Chats refreshed per run.
	const BACKFILL_DEPTH   = 200; // Messages per chat, newest first.
	const TIME_BUDGET      = 22;  // Seconds per sync run (PHP-safe).

	/** Transient holding every account's ownership map (array keyed by credential id). */
	const ACCESS_CACHE = 'unium_connect_access_maps';
	/** Transient holding every account's picker dialogs (array keyed by credential id). */
	const DIALOGS_CACHE = 'unium_connect_dialogs_cache';
	/** Lifetime of both picker caches. */
	const CACHE_TTL = 300;

	/** @var Uniom_Connect_Directory */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'unium_connect_directory_sync', array( __CLASS__, 'cron_sync' ) );
			add_action( 'unium_connect_directory_continue', array( __CLASS__, 'cron_sync' ) );
		}
		return self::$instance;
	}

	/**
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Create/upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();

		$sql = "CREATE TABLE {$table} (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 platform VARCHAR(24) NOT NULL DEFAULT '',
 chat_id VARCHAR(64) NOT NULL DEFAULT '',
 chat_key VARCHAR(64) NOT NULL DEFAULT '',
 chat_type VARCHAR(24) NOT NULL DEFAULT '',
 title VARCHAR(190) NOT NULL DEFAULT '',
 username VARCHAR(120) NOT NULL DEFAULT '',
 is_admin TINYINT(1) NOT NULL DEFAULT 0,
 member_status VARCHAR(24) NOT NULL DEFAULT '',
 source VARCHAR(32) NOT NULL DEFAULT '',
 synced_at DATETIME NOT NULL,
 backfilled_at DATETIME NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY account_chat (credential_id, chat_key),
 KEY title (title),
 KEY account_admin (credential_id, is_admin),
 KEY account_type (credential_id, chat_type),
 KEY backfilled (credential_id, backfilled_at)
			) {$charset};";

		dbDelta( $sql );
	}

	/* ---------------------------------------------------------------------
	 * Chat-id normalization.
	 * ------------------------------------------------------------------- */

	/**
	 * One comparable key for the chat-id shapes the platforms use:
	 * "123", "-100123", "-1000123" (a 100-prefix group id with a dropped
	 * zero) all compare by their underlying digits.
	 *
	 * @param string $chat_id Raw chat id.
	 * @return string
	 */
	public static function id_key( $chat_id ) {
		$id = trim( (string) $chat_id );
		if ( '' === $id ) {
			return '';
		}
		$digits = preg_replace( '/\D/', '', $id );
		if ( '' === $digits ) {
			return $id;
		}
		$negative = 0 === strpos( $id, '-' );
		// Supergroup/channel form: -100<raw>. Maybe stored without a zero.
		if ( $negative && 0 === strpos( $digits, '100' ) && strlen( $digits ) > 6 ) {
			$core = ltrim( substr( $digits, 3 ), '0' );
			return '' !== $core ? $core : $digits;
		}
		$digits = ltrim( $digits, '0' );
		return ( $negative ? '-' : '' ) . ( '' !== $digits ? $digits : '0' );
	}

	/**
	 * The id form stored in the directory for this chat, so a live update and
	 * a backfilled message share one thread. Falls back to the given id.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Raw chat id.
	 * @return string
	 */
	public static function canonical_chat_id( $credential_id, $chat_id ) {
		global $wpdb;
		static $memo = array();

		$credential_id = (int) $credential_id;
		$chat_id       = (string) $chat_id;
		$key           = self::id_key( $chat_id );
		if ( '' === $key ) {
			return $chat_id;
		}
		$memo_key = $credential_id . '|' . $key;
		if ( isset( $memo[ $memo_key ] ) ) {
			return $memo[ $memo_key ];
		}
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT chat_id FROM ' . self::table() . ' WHERE credential_id = %d AND chat_key = %s LIMIT 1',
				$credential_id,
				$key
			)
		);
		$memo[ $memo_key ] = $found ? (string) $found : $chat_id;
		return $memo[ $memo_key ];
	}

	/**
	 * May this account write in the chat? True only for owned groups/channels.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 * @return bool
	 */
	public static function is_admin_chat( $credential_id, $chat_id ) {
		global $wpdb;
		static $memo = array();

		$key = self::id_key( $chat_id );
		if ( '' === $key ) {
			return false;
		}
		$memo_key = (int) $credential_id . '|' . $key;
		if ( isset( $memo[ $memo_key ] ) ) {
			return $memo[ $memo_key ];
		}
		$admin                = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT is_admin FROM ' . self::table() . ' WHERE credential_id = %d AND chat_key = %s LIMIT 1',
				(int) $credential_id,
				$key
			)
		);
		$memo[ $memo_key ] = '1' === (string) $admin;
		return $memo[ $memo_key ];
	}

	/**
	 * Ownership map for an account's groups/channels: chat_key => {is_admin,
	 * member_status}. The send-target picker uses it to flag channels the
	 * account definitively cannot post to. One cheap query, cached for 5
	 * minutes per account inside one transient array.
	 *
	 * @param int $credential_id Account.
	 * @return array<string,array{is_admin:int,member_status:string}>
	 */
	public static function access_map( $credential_id ) {
		global $wpdb;
		$credential_id = (int) $credential_id;
		$maps          = get_transient( self::ACCESS_CACHE );
		$maps          = is_array( $maps ) ? $maps : array();
		if ( isset( $maps[ $credential_id ] ) && is_array( $maps[ $credential_id ] ) ) {
			return $maps[ $credential_id ];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT chat_key, is_admin, member_status FROM ' . self::table() . " WHERE credential_id = %d AND chat_type IN ('group','supergroup','channel')",
				$credential_id
			),
			ARRAY_A
		);
		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$map[ (string) $r['chat_key'] ] = array(
				'is_admin'      => (int) $r['is_admin'],
				'member_status' => (string) $r['member_status'],
			);
		}

		$maps[ $credential_id ] = $map;
		set_transient( self::ACCESS_CACHE, $maps, self::CACHE_TTL );
		return $map;
	}

	/**
	 * Drop cached ownership maps and cached dialog lists (one account, or
	 * every account when 0). Call after directory sync, on account
	 * add/remove and after an inbox poll that may have discovered new chats.
	 *
	 * @param int $credential_id Account (0 = everything).
	 */
	public static function forget_caches( $credential_id = 0 ) {
		$credential_id = (int) $credential_id;

		if ( ! $credential_id ) {
			delete_transient( self::ACCESS_CACHE );
			delete_transient( self::DIALOGS_CACHE );
			return;
		}

		$maps = get_transient( self::ACCESS_CACHE );
		if ( is_array( $maps ) && isset( $maps[ $credential_id ] ) ) {
			unset( $maps[ $credential_id ] );
			if ( $maps ) {
				set_transient( self::ACCESS_CACHE, $maps, self::CACHE_TTL );
			} else {
				delete_transient( self::ACCESS_CACHE );
			}
		}

		$dialogs = get_transient( self::DIALOGS_CACHE );
		if ( is_array( $dialogs ) && isset( $dialogs[ $credential_id ] ) ) {
			unset( $dialogs[ $credential_id ] );
			if ( $dialogs ) {
				set_transient( self::DIALOGS_CACHE, $dialogs, self::CACHE_TTL );
			} else {
				delete_transient( self::DIALOGS_CACHE );
			}
		}
	}

	/**
	 * @param string $status ChatMember status.
	 * @return bool
	 */
	public static function is_admin_status( $status ) {
		return in_array( strtolower( (string) $status ), array( 'creator', 'administrator' ), true );
	}

	/**
	 * The account's own user id (for getChatMember).
	 *
	 * @param int $credential_id Account.
	 * @return int
	 */
	public static function identity_id( $credential_id ) {
		$credential_id = (int) $credential_id;
		$account       = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;
		if ( $account && ! empty( $account['identity_id'] ) ) {
			return (int) $account['identity_id'];
		}
		if ( ! $credential_id || $credential_id === (int) Uniom_Connect_Settings::get( 'credential_id' ) ) {
			return (int) Uniom_Connect_Settings::get( 'bot_identity_id' );
		}
		return 0;
	}

	/* ---------------------------------------------------------------------
	 * Sync state (per account, small option).
	 * ------------------------------------------------------------------- */

	/**
	 * @return array<int,array>
	 */
	public static function states() {
		$states = get_option( self::STATE_OPTION, array() );
		return is_array( $states ) ? $states : array();
	}

	/**
	 * @param int   $credential_id Account.
	 * @param array $state         New state.
	 */
	public static function set_state( $credential_id, $state ) {
		$states                          = self::states();
		$states[ (int) $credential_id ] = $state;
		update_option( self::STATE_OPTION, $states, false );
	}

	/**
	 * What the platforms support — shown next to each account so a missing
	 * feature reads as a platform limit, never as plugin randomness.
	 *
	 * @param string $platform Platform slug.
	 * @return array{contacts:bool,history:bool,ownership:bool}
	 */
	public static function platform_capabilities( $platform ) {
		$map = array(
			'telegram'    => array( 'contacts' => true, 'history' => true, 'ownership' => true ),
			'eitaa'       => array( 'contacts' => true, 'history' => true, 'ownership' => true ),
			'bale'        => array( 'contacts' => false, 'history' => true, 'ownership' => true ),
			'rubika'      => array( 'contacts' => true, 'history' => true, 'ownership' => true ),
			'soroushplus' => array( 'contacts' => false, 'history' => false, 'ownership' => false ),
			'whatsapp'    => array( 'contacts' => false, 'history' => false, 'ownership' => false ),
		);
		$slug  = strtolower( (string) $platform );
		$caps  = isset( $map[ $slug ] ) ? $map[ $slug ] : array( 'contacts' => true, 'history' => true, 'ownership' => true );
		/**
		 * Filter per-platform directory capabilities.
		 *
		 * @param array  $caps     { contacts, history, ownership }.
		 * @param string $platform Platform slug.
		 */
		return apply_filters( 'unium_directory_capabilities', $caps, $slug );
	}

	/* ---------------------------------------------------------------------
	 * Sync.
	 * ------------------------------------------------------------------- */

	/**
	 * Sync one account: dialogs, contacts, ownership checks, then backfill.
	 *
	 * @param int   $credential_id Account (0 = legacy bare-key install).
	 * @param array $opts          { backfill: bool, time_budget: int, member_budget: int }
	 * @return array|WP_Error Stats on success.
	 */
	public static function sync( $credential_id = 0, $opts = array() ) {
		global $wpdb;

		$credential_id = (int) $credential_id;
		$opts          = wp_parse_args(
			$opts,
			array(
				'backfill'      => true,
				'time_budget'   => self::TIME_BUDGET,
				'member_budget' => self::MEMBER_BUDGET,
			)
		);

		if ( $credential_id ? ! Uniom_Connect_Settings::has_account_key( $credential_id ) : ! Uniom_Connect_Settings::is_connected() ) {
			return new WP_Error( 'uniom_dir_no_key', __( 'This account has no API key yet.', 'uniom-connect' ) );
		}

		if ( ! self::acquire_lock( $credential_id ) ) {
			return new WP_Error( 'uniom_dir_busy', __( 'A directory sync is already running for this account.', 'uniom-connect' ) );
		}

		$started = microtime( true );
		$account = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;
		$stats   = array(
			'credential_id'     => $credential_id,
			'platform'          => $account && ! empty( $account['platform'] ) ? (string) $account['platform'] : '',
			'dialogs'           => 0,
			'contacts'          => 0,
			'member_checked'    => 0,
			'admins'            => 0,
			'backfill_chats'    => 0,
			'backfill_messages' => 0,
			'errors'            => array(),
			'status'            => 'ok',
			'pending'           => false,
		);

		$api = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();

		// Refresh runs of the same chain (the UI loops while work remains)
		// reuse the lists fetched moments ago; otherwise the large accounts
		// would spend the whole budget re-reading dialogs and never reach
		// ownership checks or history.
		$states        = self::states();
		$last_ts       = isset( $states[ $credential_id ]['last_sync_ts'] ) ? (int) $states[ $credential_id ]['last_sync_ts'] : 0;
		$refresh_lists = isset( $opts['refresh_lists'] ) ? (bool) $opts['refresh_lists'] : ! ( $last_ts && ( time() - $last_ts ) < 5 * MINUTE_IN_SECONDS );
		// Once the first entry has resolved every group/channel, the account
		// only keeps the ones it owns; later syncs skip channels and groups
		// entirely instead of re-listing and re-checking hundreds of them.
		$entry_done = ! empty( $states[ $credential_id ]['entry_done'] );

		try {
			// 1. Dialogs, paged up to the API cap.
			if ( $refresh_lists ) {
				$offset = 0;
				while ( $offset < self::MAX_DIALOGS && microtime( true ) - $started < $opts['time_budget'] * 0.5 ) {
					$dialogs = $api->get_dialogs( 100, '', $offset );
					if ( is_wp_error( $dialogs ) ) {
						$stats['errors'][] = $dialogs->get_error_message();
						break;
					}
					if ( empty( $dialogs ) ) {
						break;
					}
					foreach ( $dialogs as $dialog ) {
						$dtype = isset( $dialog['type'] ) ? strtolower( (string) $dialog['type'] ) : '';
						if ( $entry_done && in_array( $dtype, array( 'group', 'supergroup', 'channel' ), true ) ) {
							continue;
						}
						if ( self::upsert_dialog( $credential_id, $stats['platform'], $dialog ) ) {
							$stats['dialogs']++;
						}
					}
					if ( count( $dialogs ) < 100 ) {
						break;
					}
					$offset += 100;
				}
			}

			// 2. Ownership: one getChatMember per group/channel, bounded per
			//    run (the next run continues where this stopped). Ownership is
			//    checked before contacts because it decides what is stored and
			//    where the Inbox may post.
			$unknown_cutoff = gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS );
			$me_id          = self::identity_id( $credential_id );
			if ( $me_id ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT * FROM ' . self::table() . " WHERE credential_id = %d AND chat_type IN ('group','supergroup','channel') AND ( member_status = '' OR ( member_status = 'unknown' AND synced_at < %s ) ) ORDER BY (member_status = '') DESC, id ASC LIMIT %d",
						$credential_id,
						$unknown_cutoff,
						(int) $opts['member_budget']
					),
					ARRAY_A
				);
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					// Stop early enough to leave a guaranteed slice for the
					// history backfill below: member checks used to eat the
					// whole budget, so backfill never ran and recent messages
					// stayed missing from the inbox.
					if ( microtime( true ) - $started > $opts['time_budget'] * 0.55 ) {
						break;
					}
					self::refresh_member( $api, $row, $me_id );
					$stats['member_checked']++;
				}
			} else {
				$stats['errors'][] = __( 'The account identity is unknown on this site, so ownership checks were skipped.', 'uniom-connect' );
			}

			// 2b. Drop every group/channel the account definitively does not
			//     own, and close the first entry once no row is still waiting
			//     for its first ownership answer.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM ' . self::table() . " WHERE credential_id = %d AND chat_type IN ('group','supergroup','channel') AND is_admin = 0 AND member_status NOT IN ('', 'unknown')",
					$credential_id
				)
			);
			$unasked = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM ' . self::table() . " WHERE credential_id = %d AND chat_type IN ('group','supergroup','channel') AND member_status = ''",
					$credential_id
				)
			);
			if ( $me_id && 0 === $unasked ) {
				$entry_done = true;
			}

			// 3. Contacts (platforms that expose them; Bale returns an empty list).
			if ( $refresh_lists ) {
				$contacts = $api->get_contacts();
				if ( is_wp_error( $contacts ) ) {
					$stats['errors'][] = $contacts->get_error_message();
				} else {
					foreach ( $contacts as $user ) {
						if ( self::upsert_contact( $credential_id, $stats['platform'], $user ) ) {
							$stats['contacts']++;
						}
					}
				}
			}

			// 4. History backfill (private chats + owned groups/channels).
			if ( ! empty( $opts['backfill'] ) ) {
				$backfill = self::run_backfill( $api, $credential_id, $started, $opts['time_budget'] );
				$stats['backfill_chats']    = $backfill['chats'];
				$stats['backfill_messages'] = $backfill['messages'];
				if ( $backfill['errors'] ) {
					$stats['errors'] = array_merge( $stats['errors'], $backfill['errors'] );
				}
			}

			$stats['admins'] = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE credential_id = %d AND is_admin = 1', $credential_id )
			);
			$stats['pending'] = self::has_pending( $credential_id, ! empty( $opts['backfill'] ) );
			if ( $stats['errors'] ) {
				$stats['status'] = 'partial';
			}
		} catch ( Exception $e ) {
			$stats['errors'][] = $e->getMessage();
			$stats['status']   = 'error';
		}

		self::release_lock( $credential_id );

		self::set_state(
			$credential_id,
			array(
				'last_sync'    => current_time( 'mysql', true ),
				'last_sync_ts' => time(),
				'status'       => $stats['status'],
				'error'        => implode( ' | ', array_slice( $stats['errors'], 0, 3 ) ),
				'entry_done'   => $entry_done,
				'counts'       => array(
					'dialogs'  => (int) $wpdb->get_var(
						$wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE credential_id = %d AND chat_type <> 'bot'", $credential_id )
					),
					'contacts' => (int) $wpdb->get_var(
						$wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE credential_id = %d AND source LIKE %s', $credential_id, '%contact%' )
					),
					'admins'   => $stats['admins'],
				),
			)
		);

		// Ownership rows and dialog titles changed: the picker caches are stale.
		self::forget_caches( $credential_id );

		return $stats;
	}

	/**
	 * Is there work left for another sync run? Keeps the UI loop honest:
	 * the button continues only while ownership or history rows remain.
	 *
	 * @param int  $credential_id Account.
	 * @param bool $with_backfill Whether history is part of this run.
	 * @return bool
	 */
	private static function has_pending( $credential_id, $with_backfill ) {
		global $wpdb;

		$table          = self::table();
		$unknown_cutoff = gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS );
		$members        = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE credential_id = %d AND chat_type IN ('group','supergroup','channel') AND ( member_status = '' OR ( member_status = 'unknown' AND synced_at < %s ) )",
				(int) $credential_id,
				$unknown_cutoff
			)
		);
		if ( $members > 0 ) {
			return true;
		}
		if ( ! $with_backfill ) {
			return false;
		}
		$backfill = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE credential_id = %d AND chat_type <> 'bot' AND ( chat_type IN ('private','user') OR ( chat_type IN ('group','supergroup','channel') AND is_admin = 1 ) ) AND ( backfilled_at IS NULL OR backfilled_at < %s )",
				(int) $credential_id,
				gmdate( 'Y-m-d H:i:s', time() - 20 * HOUR_IN_SECONDS )
			)
		);
		return $backfill > 0;
	}

	/**
	 * Background sync: one account per tick, then a chained continuation so a
	 * site with many accounts or long histories drains over the day without
	 * any single request running past a normal PHP time limit.
	 */
	public static function cron_sync() {
		$ids      = array();
		$accounts = Uniom_Connect_Settings::get_accounts();
		if ( $accounts ) {
			foreach ( $accounts as $id => $account ) {
				$id = (int) $id;
				if ( Uniom_Connect_Settings::has_account_key( $id ) ) {
					$ids[] = $id;
				}
			}
		} elseif ( Uniom_Connect_Settings::is_connected() ) {
			$ids[] = 0;
		}
		if ( ! $ids ) {
			return;
		}

		// Pick the account synced longest ago (never synced counts as oldest).
		$states  = self::states();
		$pick    = $ids[0];
		$pick_ts = PHP_INT_MAX;
		foreach ( $ids as $id ) {
			$ts = isset( $states[ $id ]['last_sync_ts'] ) ? (int) $states[ $id ]['last_sync_ts'] : 0;
			if ( $ts < $pick_ts ) {
				$pick_ts = $ts;
				$pick    = $id;
			}
		}

		$result  = self::sync( $pick );
		$pending = ! is_wp_error( $result ) && ! empty( $result['pending'] );

		$states = self::states();
		$now    = time();
		$stale  = false;
		foreach ( $ids as $id ) {
			$ts = isset( $states[ $id ]['last_sync_ts'] ) ? (int) $states[ $id ]['last_sync_ts'] : 0;
			if ( $now - $ts > 20 * HOUR_IN_SECONDS ) {
				$stale = true;
				break;
			}
		}
		if ( ( $pending || $stale ) && ! wp_next_scheduled( 'unium_connect_directory_continue' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'unium_connect_directory_continue' );
		}
	}

	/**
	 * @param int $credential_id Account.
	 * @return bool
	 */
	private static function acquire_lock( $credential_id ) {
		$key = 'unium_connect_dir_lock_' . (int) $credential_id;
		if ( get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, 3 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * @param int $credential_id Account.
	 */
	private static function release_lock( $credential_id ) {
		delete_transient( 'unium_connect_dir_lock_' . (int) $credential_id );
	}

	/* ---------------------------------------------------------------------
	 * Row upserts.
	 * ------------------------------------------------------------------- */

	/**
	 * @param int    $credential_id Account.
	 * @param string $platform      Platform slug.
	 * @param array  $dialog        Dialog object from getDialogs.
	 * @return bool
	 */
	private static function upsert_dialog( $credential_id, $platform, $dialog ) {
		$chat_id = isset( $dialog['id'] ) ? (string) $dialog['id'] : '';
		if ( '' === $chat_id ) {
			return false;
		}
		$type = isset( $dialog['type'] ) ? strtolower( (string) $dialog['type'] ) : '';
		if ( ! empty( $dialog['is_bot'] ) || 'bot' === $type ) {
			$type = 'bot';
		} elseif ( '' === $type ) {
			$type = 'private';
		}
		$title = '';
		if ( isset( $dialog['title'] ) ) {
			$title = (string) $dialog['title'];
		} else {
			$title = trim( ( isset( $dialog['first_name'] ) ? $dialog['first_name'] : '' ) . ' ' . ( isset( $dialog['last_name'] ) ? $dialog['last_name'] : '' ) );
		}
		if ( '' === $title && ! empty( $dialog['username'] ) ) {
			$title = '@' . $dialog['username'];
		}
		return self::upsert_row(
			$credential_id,
			$platform,
			$chat_id,
			$type,
			$title,
			isset( $dialog['username'] ) ? (string) $dialog['username'] : '',
			'dialog'
		);
	}

	/**
	 * @param int    $credential_id Account.
	 * @param string $platform      Platform slug.
	 * @param array  $user          Contact user object from getContacts.
	 * @return bool
	 */
	private static function upsert_contact( $credential_id, $platform, $user ) {
		$chat_id = isset( $user['id'] ) ? (string) $user['id'] : '';
		if ( '' === $chat_id ) {
			return false;
		}
		$type  = ! empty( $user['is_bot'] ) ? 'bot' : 'private';
		$title = trim( ( isset( $user['first_name'] ) ? $user['first_name'] : '' ) . ' ' . ( isset( $user['last_name'] ) ? $user['last_name'] : '' ) );
		if ( '' === $title && ! empty( $user['username'] ) ) {
			$title = '@' . $user['username'];
		}
		return self::upsert_row(
			$credential_id,
			$platform,
			$chat_id,
			$type,
			$title,
			isset( $user['username'] ) ? (string) $user['username'] : '',
			'contact'
		);
	}

	/**
	 * Insert or merge one directory row. Ownership columns are kept — they
	 * are only written by refresh_member(). Source is a merged set.
	 *
	 * @param int    $credential_id Account.
	 * @param string $platform      Platform slug.
	 * @param string $chat_id       Chat id.
	 * @param string $chat_type     Dialog type.
	 * @param string $title         Display title.
	 * @param string $username      Public username.
	 * @param string $source        dialog|contact.
	 * @return bool
	 */
	private static function upsert_row( $credential_id, $platform, $chat_id, $chat_type, $title, $username, $source ) {
		global $wpdb;

		$chat_id = (string) $chat_id;
		$key     = self::id_key( $chat_id );
		if ( '' === $key ) {
			return false;
		}
		$table = self::table();
		$now   = current_time( 'mysql', true );

		$existing = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE credential_id = %d AND chat_key = %s LIMIT 1", (int) $credential_id, $key )
		);

		if ( $existing ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT chat_id, chat_type, title, username, source FROM {$table} WHERE id = %d", (int) $existing ), ARRAY_A );
			$sources = $row && $row['source'] ? explode( ',', $row['source'] ) : array();
			if ( ! in_array( $source, $sources, true ) ) {
				$sources[] = $source;
			}
			$data = array(
				'source'    => implode( ',', array_unique( array_filter( $sources ) ) ),
				'synced_at' => $now,
			);
			// Dialog data wins over a bare contact entry, but never erase a
			// better title with an empty one.
			if ( 'dialog' === $source || ! $row || '' === $row['title'] ) {
				if ( '' !== $title ) {
					$data['title'] = mb_substr( sanitize_text_field( $title ), 0, 190 );
				}
			}
			if ( '' !== $username ) {
				$data['username'] = mb_substr( sanitize_text_field( $username ), 0, 120 );
			}
			if ( '' !== $chat_type && ( ! $row || 'private' !== $row['chat_type'] || 'dialog' === $source ) ) {
				$data['chat_type'] = mb_substr( sanitize_text_field( $chat_type ), 0, 24 );
			}
			// The stored id form is the one threads are keyed on; keep it.
			$wpdb->update( $table, $data, array( 'id' => (int) $existing ) );
			return true;
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'credential_id' => (int) $credential_id,
				'platform'      => mb_substr( sanitize_key( $platform ), 0, 24 ),
				'chat_id'       => mb_substr( $chat_id, 0, 64 ),
				'chat_key'      => mb_substr( $key, 0, 64 ),
				'chat_type'     => mb_substr( sanitize_text_field( $chat_type ), 0, 24 ),
				'title'         => mb_substr( sanitize_text_field( $title ), 0, 190 ),
				'username'      => mb_substr( sanitize_text_field( $username ), 0, 120 ),
				'is_admin'      => 0,
				'member_status' => '',
				'source'        => mb_substr( $source, 0, 32 ),
				'synced_at'     => $now,
				'backfilled_at' => null,
			)
		);
		return (bool) $inserted;
	}

	/**
	 * Ask getChatMember who this account is in the chat and store the result.
	 *
	 * @param Uniom_Connect_Api $api  Client bound to the account.
	 * @param array             $row  Directory row.
	 * @param int               $me_id Account identity id.
	 */
	private static function refresh_member( $api, $row, $me_id ) {
		global $wpdb;

		$result = $api->get_chat_member( $row['chat_id'], $me_id );
		if ( is_wp_error( $result ) ) {
			$msg = strtolower( (string) $result->get_error_message() );
			// A missing, invalid, or unpageable chat is a final answer ("not
			// owned"); any other error is inconclusive and retried later.
			if ( false !== strpos( $msg, 'chat not found' ) || false !== strpos( $msg, 'peer_id_invalid' ) || false !== strpos( $msg, 'inconclusive' ) ) {
				$status = 'notfound';
			} else {
				$status = 'unknown';
			}
			$admin = 0;
		} else {
			$member = isset( $result['member'] ) && is_array( $result['member'] ) ? $result['member'] : $result;
			$status = isset( $member['status'] ) ? strtolower( (string) $member['status'] ) : 'unknown';
			$admin  = self::is_admin_status( $status ) ? 1 : 0;
		}
		$wpdb->update(
			self::table(),
			array(
				'member_status' => mb_substr( $status, 0, 24 ),
				'is_admin'      => $admin,
				'synced_at'     => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] )
		);
	}

	/* ---------------------------------------------------------------------
	 * History backfill.
	 * ------------------------------------------------------------------- */

	/**
	 * Walk the newest history of eligible chats until the cutoff. Only
	 * private chats and chats the account owns are eligible.
	 *
	 * @param Uniom_Connect_Api $api           Client bound to the account.
	 * @param int               $credential_id Account.
	 * @param float             $started       Sync start (microtime).
	 * @param int               $time_budget   Seconds.
	 * @return array{chats:int,messages:int,errors:array}
	 */
	private static function run_backfill( $api, $credential_id, $started, $time_budget ) {
		global $wpdb;

		$out = array(
			'chats'    => 0,
			'messages' => 0,
			'errors'   => array(),
		);

		// Chats that already have rows in the inbox come first, newest
		// activity first: those are the conversations the operator sees, so
		// their missing history gets repaired before the long tail of
		// never-opened channels is paged through. Among chats with no inbox
		// activity, private conversations win over channels and groups so a
		// big account's personal chats are not stuck behind hundreds of
		// broadcast channels.
		$inbox = Uniom_Connect_Inbox::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.* FROM ' . self::table() . " d
				 LEFT JOIN ( SELECT credential_id, chat_id, MAX(created) AS last_at FROM {$inbox} GROUP BY credential_id, chat_id ) i
				   ON i.credential_id = d.credential_id AND i.chat_id = d.chat_id
				 WHERE d.credential_id = %d
				   AND d.chat_type <> 'bot'
				   AND ( d.chat_type IN ('private','user') OR ( d.chat_type IN ('group','supergroup','channel') AND d.is_admin = 1 ) )
				   AND ( d.backfilled_at IS NULL OR d.backfilled_at < %s )
				 ORDER BY (i.last_at IS NULL), i.last_at DESC, (d.chat_type NOT IN ('private','user')), d.id ASC
				 LIMIT %d",
				(int) $credential_id,
				gmdate( 'Y-m-d H:i:s', time() - 20 * HOUR_IN_SECONDS ),
				self::BACKFILL_CHATS
			),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( microtime( true ) - $started > $time_budget - 3 ) {
				break; // Leave headroom for the commit work.
			}
			$stored = self::backfill_chat( $api, $credential_id, $row, $out['errors'] );
			$out['chats']++;
			$out['messages'] += $stored;

			$wpdb->update(
				self::table(),
				array( 'backfilled_at' => current_time( 'mysql', true ) ),
				array( 'id' => (int) $row['id'] )
			);
		}

		return $out;
	}

	/**
	 * Pull one chat's history page by page until the 2-day cutoff.
	 *
	 * @param Uniom_Connect_Api $api           Client bound to the account.
	 * @param int               $credential_id Account.
	 * @param array             $row           Directory row.
	 * @param array             $errors        Error collector (by reference).
	 * @return int Newly stored messages.
	 */
	private static function backfill_chat( $api, $credential_id, $row, &$errors ) {
		$cutoff = time() - self::DAYS_HISTORY * DAY_IN_SECONDS;
		$offset = 0;
		$stored = 0;
		$depth  = 0;

		while ( $depth < self::BACKFILL_DEPTH ) {
			$messages = $api->get_chat_history( $row['chat_id'], 100, $offset );
			if ( is_wp_error( $messages ) ) {
				$errors[] = sprintf(
					/* translators: 1: chat title, 2: error message */
					__( '%1$s: %2$s', 'uniom-connect' ),
					'' !== $row['title'] ? $row['title'] : $row['chat_id'],
					$messages->get_error_message()
				);
				break;
			}
			if ( empty( $messages ) ) {
				break;
			}

			$reached_cutoff = false;
			$last_id        = 0;
			foreach ( $messages as $message ) {
				if ( ! is_array( $message ) || empty( $message['message_id'] ) ) {
					continue;
				}
				$last_id = (int) $message['message_id'];
				$date    = isset( $message['date'] ) ? (int) $message['date'] : 0;
				if ( $date > 0 && $date < $cutoff ) {
					$reached_cutoff = true;
					continue; // Older than the window; keep scanning this page for id ordering only.
				}
				// The API returns messages, not updates: wrap one so the
				// normal ingest path (dedupe, timestamps, direction) applies.
				$message['chat'] = array(
					'id'    => $row['chat_id'],
					'type'  => $row['chat_type'],
					'title' => $row['title'],
				);
				if ( Uniom_Connect_Inbox::ingest_update( array( 'message' => $message ), $credential_id ) ) {
					$stored++;
				}
			}

			$depth += count( $messages );
			if ( $reached_cutoff || $last_id <= 0 || count( $messages ) < 100 ) {
				break;
			}
			$offset = $last_id;
		}

		return $stored;
	}

	/* ---------------------------------------------------------------------
	 * Search + lookup for the UI.
	 * ------------------------------------------------------------------- */

	/**
	 * Directory search: title, username or chat id. Returns rows ready for
	 * the sidebar (account labels, type group, thread presence).
	 *
	 * @param array $args { search, credential_id, limit }
	 * @return array[]
	 */
	public static function search( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'search'        => '',
				'credential_id' => 0,
				'limit'         => 30,
			)
		);

		$search = trim( (string) $args['search'] );
		if ( mb_strlen( $search ) < 2 ) {
			return array();
		}

		$table  = self::table();
		$like   = '%' . $wpdb->esc_like( $search ) . '%';
		$where  = '(title LIKE %s OR username LIKE %s OR chat_id LIKE %s)';
		$params = array( $like, $like, $like );

		if ( (int) $args['credential_id'] > 0 ) {
			$where   .= ' AND credential_id = %d';
			$params[] = (int) $args['credential_id'];
		}
		$limit    = max( 1, min( 50, (int) $args['limit'] ) );
		$params[] = $limit;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY is_admin DESC, title ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		// One cheap query tells which results already have a conversation.
		$threads = self::threads_exist( $rows );
		$views   = Uniom_Connect_Accounts::views();

		$out = array();
		foreach ( $rows as $row ) {
			$id   = (int) $row['credential_id'];
			$view = isset( $views[ $id ] ) ? $views[ $id ] : null;
			$out[] = array(
				'credential_id'  => $id,
				'platform'       => $row['platform'] ? (string) $row['platform'] : ( $view ? $view['platform'] : '' ),
				'platform_label' => $view ? $view['platform_label'] : Uniom_Connect_Accounts::platform_label( (string) $row['platform'] ),
				'account_label'  => $view ? Uniom_Connect_Accounts::filter_label( $view ) : '',
				'chat_id'        => (string) $row['chat_id'],
				'chat_title'     => (string) $row['title'],
				'chat_type'      => (string) $row['chat_type'],
				'type_group'     => Uniom_Connect_Inbox::type_group( (string) $row['chat_type'] ),
				'username'       => (string) $row['username'],
				'is_admin'       => (int) $row['is_admin'],
				'has_thread'     => isset( $threads[ $id . '|' . (string) $row['chat_id'] ] ),
			);
		}
		return $out;
	}

	/**
	 * Which of these directory rows already have inbox rows?
	 *
	 * @param array[] $rows Directory rows.
	 * @return array "credential|chat_id" => true
	 */
	private static function threads_exist( $rows ) {
		global $wpdb;

		$by_account = array();
		foreach ( $rows as $row ) {
			$by_account[ (int) $row['credential_id'] ][] = (string) $row['chat_id'];
		}

		$found = array();
		$inbox = Uniom_Connect_Inbox::table();
		foreach ( $by_account as $credential_id => $chat_ids ) {
			$chat_ids = array_values( array_unique( $chat_ids ) );
			if ( ! $chat_ids ) {
				continue;
			}
			$placeholders = implode( ',', array_fill( 0, count( $chat_ids ), '%s' ) );
			$params       = array_merge( array( (int) $credential_id ), $chat_ids );
			$matches      = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT chat_id FROM {$inbox} WHERE credential_id = %d AND chat_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$params
				)
			);
			foreach ( is_array( $matches ) ? $matches : array() as $chat_id ) {
				$found[ (int) $credential_id . '|' . (string) $chat_id ] = true;
			}
		}
		return $found;
	}
}

Uniom_Connect_Directory::instance();
