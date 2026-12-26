<?php
/**
 * Per-user inbox state: chat flags, hidden messages and the inbox settings.
 *
 * Task 5 of the inbox parity program. Two stores, both keyed by the current
 * user, so one administrator's pins, mutes and settings never leak into
 * another's inbox:
 *
 *  - a small table for anything queried per thread (pinned / muted /
 *    archived, plus the "deleted for me" message set);
 *  - one user-meta array (`uniom_inbox_prefs`) for the settings panel.
 *
 * The table is created through Uniom_Connect_Upgrade, idempotently, and is
 * purely additive: nothing existing is altered or dropped.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Inbox_State {

	const TABLE_SUFFIX = 'uniom_inbox_user_state';
	const META_KEY     = 'uniom_inbox_prefs';

	/** Chat-level flags the client may toggle. `unread` is user-facing state. */
	const CHAT_FLAGS = array( 'pinned', 'muted', 'archived', 'unread' );

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Create the table. Called from the upgrade path only; dbDelta makes a
	 * repeated call harmless.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();

		// One row = one flag for one user on one chat; `message_row_id` is 0
		// for chat flags and the inbox row id for a hidden message. The unique
		// key is what makes a toggle idempotent.
		$sql = "CREATE TABLE {$table} (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 chat_id VARCHAR(64) NOT NULL DEFAULT '',
 message_row_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 flag VARCHAR(16) NOT NULL DEFAULT '',
 created DATETIME NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY user_flag_row (user_id, credential_id, chat_id, message_row_id, flag),
 KEY user_chat (user_id, credential_id, chat_id)
			) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Admin hooks. AJAX only — no page markup lives here, so the inbox keeps
	 * working when the list module is not loaded.
	 */
	public static function init() {
		add_action( 'wp_ajax_unium_inbox_chat_state', array( __CLASS__, 'ajax_chat_state' ) );
		add_action( 'wp_ajax_unium_inbox_set_chat_state', array( __CLASS__, 'ajax_set_chat_state' ) );
		add_action( 'wp_ajax_unium_inbox_prefs', array( __CLASS__, 'ajax_prefs' ) );
		add_action( 'wp_ajax_unium_inbox_save_prefs', array( __CLASS__, 'ajax_save_prefs' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
	}

	/* ---------------------------------------------------------------------
	 * Settings (user meta).
	 * ------------------------------------------------------------------- */

	/**
	 * Defaults. The send key starts from the site-wide composer setting so an
	 * existing install keeps behaving exactly as before the panel existed.
	 *
	 * @return array
	 */
	public static function defaults() {
		$send_key = (string) Uniom_Connect_Settings::get( 'composer_send_key', 'enter' );
		$media    = (string) Uniom_Connect_Settings::get( 'inbox_media_autodownload', 'images' );

		return array(
			'theme'            => 'light',
			'density'          => 'comfortable',
			'fontSize'         => 14,
			'sendKey'          => in_array( $send_key, array( 'enter', 'ctrl-enter' ), true ) ? $send_key : 'enter',
			'showPreview'      => true,
			'showCounts'       => true,
			'sound'            => false,
			'desktopNotify'    => false,
			'mediaAutodownload' => 'none' !== $media,
			'mediaMaxMb'       => 5,
		);
	}

	/**
	 * Sanitise a (partial) preferences array.
	 *
	 * @param array $input Raw values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = array();

		$out['theme']   = isset( $input['theme'] ) && in_array( $input['theme'], array( 'light', 'dark', 'auto' ), true )
			? (string) $input['theme']
			: 'light';
		$out['density'] = isset( $input['density'] ) && in_array( $input['density'], array( 'comfortable', 'compact' ), true )
			? (string) $input['density']
			: 'comfortable';

		$size                = isset( $input['fontSize'] ) ? (int) $input['fontSize'] : 14;
		$out['fontSize']     = max( 12, min( 20, $size ) );
		$out['sendKey']      = isset( $input['sendKey'] ) && in_array( $input['sendKey'], array( 'enter', 'ctrl-enter' ), true )
			? (string) $input['sendKey']
			: 'enter';
		$out['showPreview']  = ! empty( $input['showPreview'] );
		$out['showCounts']   = ! empty( $input['showCounts'] );
		$out['sound']        = ! empty( $input['sound'] );
		$out['desktopNotify'] = ! empty( $input['desktopNotify'] );

		$out['mediaAutodownload'] = ! empty( $input['mediaAutodownload'] );
		$max                      = isset( $input['mediaMaxMb'] ) ? (int) $input['mediaMaxMb'] : 5;
		$out['mediaMaxMb']        = in_array( $max, array( 1, 2, 5, 10, 25, 50 ), true ) ? $max : 5;

		return $out;
	}

	/**
	 * Preferences for a user (defaults merged with what was saved).
	 *
	 * @param int $user_id User id; 0 = current user.
	 * @return array
	 */
	public static function prefs( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$saved   = $user_id ? get_user_meta( $user_id, self::META_KEY, true ) : array();
		$saved   = is_array( $saved ) ? $saved : array();

		return array_merge( self::defaults(), self::sanitize( array_merge( self::defaults(), $saved ) ) );
	}

	/**
	 * Auto-download gate handed to the media module.
	 *
	 * The site-wide setting stays authoritative: when it is `none` the panel
	 * cannot switch fetching back on. Otherwise the user's own choice decides.
	 *
	 * @return array{policy:string,max:int}
	 */
	public static function media_gate() {
		$site   = (string) Uniom_Connect_Settings::get( 'inbox_media_autodownload', 'images' );
		$prefs  = self::prefs();
		$policy = 'none';

		if ( 'none' !== $site ) {
			$policy = $prefs['mediaAutodownload'] ? ( 'all' === $site ? 'all' : 'images' ) : 'none';
		}

		return array(
			'policy' => $policy,
			'max'    => (int) $prefs['mediaMaxMb'] * MB_IN_BYTES,
		);
	}

	/* ---------------------------------------------------------------------
	 * AJAX.
	 * ------------------------------------------------------------------- */

	/**
	 * Shared guard: nonce + capability.
	 */
	private static function guard() {
		check_ajax_referer( 'uniom_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}
	}

	/**
	 * All chat flags and hidden message ids for the current user.
	 */
	public static function ajax_chat_state() {
		self::guard();
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT credential_id, chat_id, message_row_id, flag FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				get_current_user_id()
			),
			ARRAY_A
		);

		$chats  = array();
		$hidden = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = (int) $row['credential_id'] . '|' . (string) $row['chat_id'];
			$flag = (string) $row['flag'];
			if ( 'hidden' === $flag ) {
				$hidden[ $key ][] = (int) $row['message_row_id'];
				continue;
			}
			if ( ! in_array( $flag, self::CHAT_FLAGS, true ) ) {
				continue;
			}
			if ( ! isset( $chats[ $key ] ) ) {
				$chats[ $key ] = array(
					'pinned'   => false,
					'muted'    => false,
					'archived' => false,
					'unread'   => false,
				);
			}
			$chats[ $key ][ $flag ] = true;
		}

		wp_send_json_success(
			array(
				'chats'  => $chats,
				'hidden' => $hidden,
			)
		);
	}

	/**
	 * Toggle one flag. `hidden` also takes `message_row_id`; `unread` is not a
	 * stored flag but the real read marker (see below).
	 */
	public static function ajax_set_chat_state() {
		self::guard();
		global $wpdb;

		$credential_id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$chat_id        = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$flag           = isset( $_POST['flag'] ) ? sanitize_key( wp_unslash( $_POST['flag'] ) ) : '';
		$value          = ! empty( $_POST['value'] );
		$message_row_id = isset( $_POST['message_row_id'] ) ? (int) $_POST['message_row_id'] : 0;

		$allowed = array_merge( self::CHAT_FLAGS, array( 'hidden', 'unread' ) );
		if ( '' === $chat_id || ! in_array( $flag, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'uniom-connect' ) ) );
		}

		// "Mark as unread" is the messenger read marker (latest inbound row back to
		// unread) plus a per-user flag, so an out-only chat can still be marked
		// and the state survives a reload. Opening the chat clears both.
		if ( 'unread' === $flag ) {
			if ( ! $value ) {
				Uniom_Connect_Inbox::mark_read( $credential_id, $chat_id );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM ' . Uniom_Connect_Inbox::table() . " WHERE credential_id = %d AND chat_id = %s AND direction = 'in' ORDER BY created DESC, id DESC LIMIT 1",
						$credential_id,
						$chat_id
					)
				);
				if ( $row_id ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->update( Uniom_Connect_Inbox::table(), array( 'is_read' => 0 ), array( 'id' => $row_id ) );
				}
			}
			self::write_flag( $credential_id, $chat_id, 'unread', $value );
			wp_send_json_success( array( 'flag' => 'unread', 'value' => $value ) );
		}

		if ( 'hidden' === $flag && $value ) {
			if ( $message_row_id <= 0 ) {
				wp_send_json_error( array( 'message' => __( 'Nothing to hide.', 'uniom-connect' ) ) );
			}
			// The row must belong to this conversation, so a crafted id cannot
			// hide someone else's message.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ok = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . Uniom_Connect_Inbox::table() . ' WHERE id = %d AND credential_id = %d AND chat_id = %s',
					$message_row_id,
					$credential_id,
					$chat_id
				)
			);
			if ( ! $ok ) {
				wp_send_json_error( array( 'message' => __( 'Nothing to hide.', 'uniom-connect' ) ) );
			}
		}

		self::write_flag( $credential_id, $chat_id, $flag, $value, 'hidden' === $flag ? $message_row_id : 0 );

		wp_send_json_success(
			array(
				'flag'  => $flag,
				'value' => $value,
			)
		);
	}

	/**
	 * Insert or delete one flag row for the current user.
	 *
	 * @param int    $credential_id  Account.
	 * @param string $chat_id        Chat.
	 * @param string $flag           Flag name.
	 * @param bool   $value          On or off.
	 * @param int    $message_row_id Inbox row id for `hidden`, 0 otherwise.
	 */
	private static function write_flag( $credential_id, $chat_id, $flag, $value, $message_row_id = 0 ) {
		global $wpdb;

		$table = self::table();
		$where = array(
			'user_id'        => get_current_user_id(),
			'credential_id'  => $credential_id,
			'chat_id'        => $chat_id,
			'message_row_id' => (int) $message_row_id,
			'flag'           => $flag,
		);

		if ( $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE user_id = %d AND credential_id = %d AND chat_id = %s AND message_row_id = %d AND flag = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$where['user_id'],
					$where['credential_id'],
					$where['chat_id'],
					$where['message_row_id'],
					$where['flag']
				)
			);
			if ( ! $exists ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->insert(
					$table,
					array_merge( $where, array( 'created' => current_time( 'mysql' ) ) ),
					array( '%d', '%d', '%s', '%d', '%s', '%s' )
				);
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $table, $where, array( '%d', '%d', '%s', '%d', '%s' ) );
		}
	}

	/**
	 * Clear the per-user "mark as unread" flag (called when a chat is opened).
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat.
	 */
	public static function clear_unread( $credential_id, $chat_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			self::table(),
			array(
				'user_id'        => get_current_user_id(),
				'credential_id'  => (int) $credential_id,
				'chat_id'        => (string) $chat_id,
				'message_row_id' => 0,
				'flag'           => 'unread',
			),
			array( '%d', '%d', '%s', '%d', '%s' )
		);
	}

	/**
	 * Current preferences.
	 */
	public static function ajax_prefs() {
		self::guard();

		$site = (string) Uniom_Connect_Settings::get( 'inbox_media_autodownload', 'images' );
		wp_send_json_success(
			array(
				'prefs'        => self::prefs(),
				'mediaAllowed' => 'none' !== $site,
				'mediaSite'    => $site,
				'defaults'     => self::defaults(),
			)
		);
	}

	/**
	 * Save preferences (whole array, whitelisted keys only).
	 */
	public static function ajax_save_prefs() {
		self::guard();

		$raw = isset( $_POST['prefs'] ) ? json_decode( wp_unslash( $_POST['prefs'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! is_array( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'uniom-connect' ) ) );
		}

		$clean = self::sanitize( $raw );
		update_user_meta( get_current_user_id(), self::META_KEY, $clean );

		wp_send_json_success( array( 'prefs' => $clean ) );
	}

	/**
	 * The list module: folder tabs, keyed row renderer, settings drawer.
	 * Optional by file — without it the core keeps its flat thread list.
	 *
	 * @param string $hook Current admin screen.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'uniom-connect' ) ) {
			return;
		}

		$css = UNIOM_CONNECT_DIR . 'admin/css/uniom-inbox-list.css';
		$js  = UNIOM_CONNECT_DIR . 'admin/js/uniom-inbox-list.js';
		if ( ! file_exists( $js ) ) {
			return;
		}
		if ( file_exists( $css ) ) {
			wp_enqueue_style(
				'uniom-connect-inbox-list',
				UNIOM_CONNECT_URL . 'admin/css/uniom-inbox-list.css',
				array( 'uniom-connect-admin' ),
				(string) filemtime( $css )
			);
		}
		wp_enqueue_script(
			'uniom-connect-inbox-list',
			UNIOM_CONNECT_URL . 'admin/js/uniom-inbox-list.js',
			array( 'uniom-connect-admin' ),
			(string) filemtime( $js ),
			true
		);

		// The module reads every string through UniomAdmin.i18n, so the new
		// msgids are merged into that object before the module runs.
		$strings = self::strings();
		if ( $strings ) {
			wp_add_inline_script(
				'uniom-connect-inbox-list',
				'window.UniomAdmin = window.UniomAdmin || {};' .
				'window.UniomAdmin.i18n = Object.assign(window.UniomAdmin.i18n || {}, ' . wp_json_encode( $strings ) . ');',
				'before'
			);
		}
	}

	/**
	 * Strings for the list module and settings drawer.
	 *
	 * @return array
	 */
	private static function strings() {
		return array(
			// Folders and list.
			't5Folders'          => __( 'Inbox folders', 'uniom-connect' ),
			't5All'              => __( 'All', 'uniom-connect' ),
			't5Unread'           => __( 'Unread', 'uniom-connect' ),
			't5Private'          => __( 'Private', 'uniom-connect' ),
			't5Groups'           => __( 'Groups', 'uniom-connect' ),
			't5Channels'         => __( 'Channels', 'uniom-connect' ),
			't5Archived'         => __( 'Archived', 'uniom-connect' ),
			't5ArchivedCount'    => __( 'Archived (%d)', 'uniom-connect' ),
			't5BackInbox'        => __( 'Back to the inbox', 'uniom-connect' ),
			't5ArchivedEmpty'    => __( 'No archived conversations.', 'uniom-connect' ),
			't5EmptyTitle'       => __( 'Your inbox is empty', 'uniom-connect' ),
			't5EmptyBody'        => __( 'Customer replies appear here once an account is linked and the inbox is enabled. Open Accounts to link a messenger, or Contacts and chats below to start a conversation.', 'uniom-connect' ),
			't5OpenAccounts'     => __( 'Open Accounts', 'uniom-connect' ),
			't5FolderEmpty'      => __( 'No conversations in this folder.', 'uniom-connect' ),
			't5Pin'              => __( 'Pin conversation', 'uniom-connect' ),
			't5Unpin'            => __( 'Unpin conversation', 'uniom-connect' ),
			't5Mute'             => __( 'Mute conversation', 'uniom-connect' ),
			't5Unmute'           => __( 'Unmute conversation', 'uniom-connect' ),
			't5Archive'          => __( 'Archive conversation', 'uniom-connect' ),
			't5Unarchive'        => __( 'Unarchive conversation', 'uniom-connect' ),
			't5MarkUnread'       => __( 'Mark as unread', 'uniom-connect' ),
			't5ChatMenu'         => __( 'Conversation actions', 'uniom-connect' ),
			't5Pinned'           => __( 'Pinned', 'uniom-connect' ),
			't5Muted'            => __( 'Muted', 'uniom-connect' ),
			't5Failed'           => __( 'Not sent', 'uniom-connect' ),
			't5Draft'            => __( 'Draft:', 'uniom-connect' ),
			't5PreviewHidden'    => __( 'Preview hidden', 'uniom-connect' ),
			't5UnreadDivider'    => __( 'Unread messages', 'uniom-connect' ),
			/* translators: %d: unread message count */
			't5JumpUnread'       => __( 'Unread: %d', 'uniom-connect' ),
			't5PinnedSaved'      => __( 'Conversation pinned', 'uniom-connect' ),
			't5UnpinnedSaved'    => __( 'Conversation unpinned', 'uniom-connect' ),
			't5MutedSaved'       => __( 'Conversation muted', 'uniom-connect' ),
			't5UnmutedSaved'     => __( 'Conversation unmuted', 'uniom-connect' ),
			't5ArchivedSaved'    => __( 'Conversation archived', 'uniom-connect' ),
			't5UnarchivedSaved'  => __( 'Conversation unarchived', 'uniom-connect' ),
			't5UnreadSaved'      => __( 'Marked as unread', 'uniom-connect' ),
			't5ActionFailed'     => __( 'That change could not be saved.', 'uniom-connect' ),

			// Settings drawer.
			't5Settings'         => __( 'Inbox settings', 'uniom-connect' ),
			't5Close'            => __( 'Close settings', 'uniom-connect' ),
			't5Theme'            => __( 'Theme', 'uniom-connect' ),
			't5Light'            => __( 'Light', 'uniom-connect' ),
			't5Dark'             => __( 'Dark', 'uniom-connect' ),
			't5Auto'             => __( 'Auto', 'uniom-connect' ),
			't5Density'          => __( 'Density', 'uniom-connect' ),
			't5Comfortable'      => __( 'Comfortable', 'uniom-connect' ),
			't5Compact'          => __( 'Compact', 'uniom-connect' ),
			't5FontSize'         => __( 'Message font size', 'uniom-connect' ),
			/* translators: %d: pixel size */
			't5Px'               => __( '%d px', 'uniom-connect' ),
			't5SendKey'          => __( 'Send key', 'uniom-connect' ),
			't5EnterSends'       => __( 'Enter sends', 'uniom-connect' ),
			't5CtrlSends'        => __( 'Ctrl+Enter sends', 'uniom-connect' ),
			't5ShowPreview'      => __( 'Show message preview in the list', 'uniom-connect' ),
			't5ShowCounts'       => __( 'Show folder counts', 'uniom-connect' ),
			't5Notify'           => __( 'Notifications', 'uniom-connect' ),
			't5Sound'            => __( 'Play a sound on a new message', 'uniom-connect' ),
			't5Desktop'          => __( 'Desktop notifications', 'uniom-connect' ),
			't5Permission'       => __( 'Allow notifications', 'uniom-connect' ),
			't5PermissionGranted' => __( 'Desktop notifications are allowed.', 'uniom-connect' ),
			't5PermissionDenied' => __( 'The browser blocked notifications for this site.', 'uniom-connect' ),
			't5PermissionUnsupported' => __( 'This browser does not support desktop notifications.', 'uniom-connect' ),
			't5Media'            => __( 'Media', 'uniom-connect' ),
			't5MediaAuto'        => __( 'Download media automatically', 'uniom-connect' ),
			't5MediaMax'         => __( 'Largest auto-download', 'uniom-connect' ),
			/* translators: %d: size in megabytes */
			't5Mb'               => __( '%d MB', 'uniom-connect' ),
			't5MediaLocked'      => __( 'Media downloading is turned off for the whole site.', 'uniom-connect' ),
			't5Sync'             => __( 'Sync now', 'uniom-connect' ),
			't5SyncStarted'      => __( 'Checking every linked account…', 'uniom-connect' ),
			't5SavedPrefs'       => __( 'Preferences saved', 'uniom-connect' ),
			't5PrefsFailed'      => __( 'Preferences could not be saved.', 'uniom-connect' ),
		);
	}
}