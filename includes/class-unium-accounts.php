<?php
/**
 * Linked-account service: keeps the local account registry in sync with
 * Uniom and creates one API key per credential.
 *
 * The registry stores metadata only. Raw keys live in the encrypted secrets
 * option (see Uniom_Connect_Settings::set_account_api_key()).
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Accounts {

	/** @var Uniom_Connect_Accounts */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * All accounts, ready for the UI.
	 *
	 * @return array[]
	 */
	public static function views() {
		$accounts = Uniom_Connect_Settings::get_accounts();
		$default  = (int) Uniom_Connect_Settings::get_default_credential_id();
		$out      = array();

		foreach ( $accounts as $id => $account ) {
			$id = (int) $id;
			$platform = isset( $account['platform'] ) ? (string) $account['platform'] : '';

			$out[ $id ] = array(
				'id'             => $id,
				'platform'       => $platform,
				'platform_label' => self::platform_label( $platform ),
				'phone'          => isset( $account['phone'] ) ? (string) $account['phone'] : '',
				'phone_masked'   => isset( $account['phone'] ) ? Uniom_Connect_Api::short_phone( (string) $account['phone'] ) : '',
				'identity_name'  => isset( $account['identity_name'] ) ? (string) $account['identity_name'] : '',
				'identity_id'    => isset( $account['identity_id'] ) ? (int) $account['identity_id'] : 0,
				'api_key_id'     => isset( $account['api_key_id'] ) ? (int) $account['api_key_id'] : 0,
				'is_active'      => ! isset( $account['is_active'] ) || ! empty( $account['is_active'] ),
				'is_on'          => ! empty( $account['is_on'] ),
				'needs_reauth'   => ! empty( $account['needs_reauth'] ),
				'has_key'        => Uniom_Connect_Settings::has_account_key( $id ),
				'is_default'     => $id === $default,
				'connected_at'   => isset( $account['connected_at'] ) ? (string) $account['connected_at'] : '',
			);
		}

		return $out;
	}

	/**
	 * One view.
	 *
	 * @param int $id Credential id.
	 * @return array|null
	 */
	public static function view( $id ) {
		$views = self::views();
		$id    = (int) $id;
		return isset( $views[ $id ] ) ? $views[ $id ] : null;
	}

	/**
	 * Accounts that can send: active and holding an API key.
	 *
	 * @return array[]
	 */
	public static function senders() {
		$out = array();
		foreach ( self::views() as $view ) {
			if ( ! empty( $view['is_active'] ) && ! empty( $view['has_key'] ) ) {
				$out[] = $view;
			}
		}
		return $out;
	}

	/**
	 * Short localized platform name (e.g. "ایتا") for compact sender labels.
	 *
	 * @param string $platform Slug.
	 * @return string
	 */
	public static function platform_short_label( $platform ) {
		static $names = array(
			'eitaa'       => 'ایتا',
			'bale'        => 'بله',
			'soroushplus' => 'سروش‌پلاس',
			'telegram'    => 'تلگرام',
			'rubika'      => 'روبیکا',
			'whatsapp'    => 'واتساپ',
			'instagram'   => 'اینستاگرام',
			'basalam'     => 'باسلام',
		);
		$slug = strtolower( (string) $platform );
		return isset( $names[ $slug ] ) ? $names[ $slug ] : ( $slug ? ucfirst( $slug ) : __( 'Messenger', 'uniom-connect' ) );
	}

	/**
	 * Account handle: "@username" as stored, else the short phone (0902…).
	 *
	 * @param array $view Account view.
	 * @return string
	 */
	public static function sender_handle( $view ) {
		$name = isset( $view['identity_name'] ) ? trim( (string) $view['identity_name'] ) : '';
		if ( '' !== $name ) {
			return $name;
		}
		return isset( $view['phone_masked'] ) ? (string) $view['phone_masked'] : '';
	}

	/**
	 * One-line sender label: "ایتا — @uniom_store" / "ایتا — DM".
	 *
	 * @param array $view Account view.
	 * @return string
	 */
	public static function sender_label( $view ) {
		$platform = self::platform_short_label( isset( $view['platform'] ) ? $view['platform'] : '' );
		$handle   = self::sender_handle( $view );
		return ( '' !== $handle && $handle !== $platform ) ? $platform . ' — ' . $handle : $platform;
	}

	/**
	 * Localized platform name.
	 *
	 * @param string $platform Slug.
	 * @return string
	 */
	public static function platform_label( $platform ) {
		if ( class_exists( 'Uniom_Connect_Woo' ) ) {
			return Uniom_Connect_Woo::platform_display_name( $platform );
		}
		return $platform ? ucfirst( $platform ) : __( 'Messenger', 'uniom-connect' );
	}

	/**
	 * Pull the linked accounts from Uniom into the local registry.
	 * Missing accounts are marked inactive instead of being deleted, so their
	 * history and keys stay intact.
	 *
	 * @param string $pat Optional PAT (defaults to the stored one).
	 * @return array[]|WP_Error Views.
	 */
	public static function sync_from_uniom( $pat = '' ) {
		Uniom_Connect_Settings::migrate_legacy_account();

		$pat = $pat ? (string) $pat : Uniom_Connect_Settings::get_pat();
		if ( ! $pat ) {
			return new WP_Error( 'uniom_no_pat', __( 'Connect with phone login to manage your messenger accounts.', 'uniom-connect' ) );
		}

		$result = Uniom_Connect_Account::instance()->list_credentials( $pat );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$creds = isset( $result['credentials'] ) && is_array( $result['credentials'] ) ? $result['credentials'] : array();
		$seen  = array();
		$now   = current_time( 'mysql' );

		foreach ( $creds as $c ) {
			$id = isset( $c['id'] ) ? (int) $c['id'] : 0;
			if ( ! $id ) {
				continue;
			}
			$seen[ $id ] = true;
			$existing    = Uniom_Connect_Settings::get_account( $id );

			$data = array( 'last_seen' => $now );
			if ( isset( $c['platform_name'] ) && '' !== (string) $c['platform_name'] ) {
				$data['platform'] = (string) $c['platform_name'];
			}
			if ( isset( $c['phone'] ) && '' !== (string) $c['phone'] ) {
				$data['phone'] = (string) $c['phone'];
			}
			foreach ( array( 'is_active', 'is_on', 'needs_reauth' ) as $flag ) {
				if ( array_key_exists( $flag, $c ) ) {
					$data[ $flag ] = ! empty( $c[ $flag ] );
				} elseif ( ! $existing ) {
					// Older API builds omit the flag; a freshly linked account
					// is active by default instead of silently going offline.
					$data[ $flag ] = 'needs_reauth' !== $flag;
				}
			}
			if ( empty( $existing['connected_at'] ) ) {
				$data['connected_at'] = $now;
			}
			Uniom_Connect_Settings::save_account( $id, $data );
		}

		foreach ( Uniom_Connect_Settings::get_accounts() as $id => $account ) {
			$id = (int) $id;
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			if ( empty( $account['is_active'] ) && empty( $account['is_on'] ) ) {
				continue;
			}
			Uniom_Connect_Settings::save_account(
				$id,
				array(
					'is_active' => false,
					'is_on'     => false,
					'last_error' => __( 'Not found in Uniom — it may have been unlinked there.', 'uniom-connect' ),
				)
			);
		}

		$default = (int) Uniom_Connect_Settings::get( 'credential_id' );
		if ( ! $default ) {
			$ids = array_keys( Uniom_Connect_Settings::get_accounts() );
			if ( $ids ) {
				Uniom_Connect_Settings::set_default_account( (int) $ids[0] );
			}
		}

		return self::views();
	}

	/**
	 * Ensure one account has an API key. Existing keys are reused.
	 *
	 * @param int    $id   Credential id.
	 * @param string $pat  Optional PAT.
	 * @param bool   $force Create a new key even when one exists.
	 * @return array|WP_Error { key_id, created }
	 */
	public static function ensure_key( $id, $pat = '', $force = false ) {
		$id  = (int) $id;
		$pat = $pat ? (string) $pat : Uniom_Connect_Settings::get_pat();
		if ( ! $id || ! $pat ) {
			return new WP_Error( 'uniom_bad_account', __( 'Invalid account or PAT.', 'uniom-connect' ) );
		}

		$account = Uniom_Connect_Settings::get_account( $id );
		if ( ! $account ) {
			$result = self::sync_from_uniom( $pat );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$account = Uniom_Connect_Settings::get_account( $id );
		}
		if ( ! $account ) {
			return new WP_Error( 'uniom_unknown_account', __( 'This account is not linked to Uniom.', 'uniom-connect' ) );
		}

		$existing_key = Uniom_Connect_Settings::get_account_api_key( $id );
		if ( $existing_key && ! $force ) {
			return array(
				'key_id'  => isset( $account['api_key_id'] ) ? (int) $account['api_key_id'] : 0,
				'created' => false,
			);
		}

		$detail = Uniom_Connect_Account::instance()->get_credential( $pat, $id );
		if ( is_wp_error( $detail ) ) {
			return $detail;
		}

		$platform = isset( $detail['platform_name'] ) ? (string) $detail['platform_name'] : ( isset( $account['platform'] ) ? $account['platform'] : '' );
		$phone    = isset( $detail['phone'] ) ? (string) $detail['phone'] : ( isset( $account['phone'] ) ? $account['phone'] : '' );
		$label    = self::platform_label( $platform );
		$digits   = preg_replace( '/\D/', '', $phone );
		$suffix   = $digits ? ' ' . substr( $digits, -4 ) : '';
		$name     = mb_substr( 'WordPress — ' . $label . $suffix, 0, 100 );

		$key = Uniom_Connect_Account::instance()->create_api_key( $pat, $name, $id, array( 'read', 'write' ) );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		if ( empty( $key['api_key'] ) ) {
			return new WP_Error( 'uniom_key_missing', __( 'Uniom did not return the new API key.', 'uniom-connect' ) );
		}

		$key_id = isset( $key['id'] ) ? (int) $key['id'] : 0;
		Uniom_Connect_Settings::set_account_api_key( $id, (string) $key['api_key'], array( 'id' => $key_id ) );
		Uniom_Connect_Settings::save_account(
			$id,
			array(
				'platform' => $platform,
				'phone'    => $phone,
			)
		);

		if ( ! (int) Uniom_Connect_Settings::get( 'credential_id' ) ) {
			Uniom_Connect_Settings::set_default_account( $id );
		}

		// Cache the bot identity for labels and self-message detection.
		$me = Uniom_Connect_Api::instance()->with_key( (string) $key['api_key'], $id )->get_me();
		if ( ! is_wp_error( $me ) ) {
			self::store_identity( $id, $me );
		}

		// A forced rotation succeeded: retire the old key when we know its id.
		if ( $force && ! empty( $account['api_key_id'] ) ) {
			Uniom_Connect_Account::instance()->delete_api_key( $pat, (int) $account['api_key_id'] );
		}

		return array(
			'key_id'  => $key_id,
			'created' => true,
		);
	}

	/**
	 * Make an account the default sender and verify its key.
	 *
	 * @param int $id Credential id.
	 * @return array|WP_Error getMe payload.
	 */
	public static function set_default( $id ) {
		$id  = (int) $id;
		$pat = Uniom_Connect_Settings::get_pat();

		$key = self::ensure_key( $id, $pat );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		if ( ! Uniom_Connect_Settings::set_default_account( $id ) ) {
			return new WP_Error( 'uniom_unknown_account', __( 'This account is not linked to Uniom.', 'uniom-connect' ) );
		}

		$me = Uniom_Connect_Api::instance()->for_credential( $id )->get_me();
		if ( is_wp_error( $me ) ) {
			$data   = $me->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			if ( 401 === $status || 403 === $status ) {
				// The stored key was revoked in Uniom — rotate it once.
				$rotated = self::ensure_key( $id, $pat, true );
				if ( is_wp_error( $rotated ) ) {
					return $rotated;
				}
				Uniom_Connect_Settings::set_default_account( $id );
				$me = Uniom_Connect_Api::instance()->for_credential( $id )->get_me();
			}
			if ( is_wp_error( $me ) ) {
				return $me;
			}
		}

		self::store_identity( $id, $me );
		return $me;
	}

	/**
	 * Create missing keys for every active account.
	 *
	 * @return array { activated: int[], reused: int[], errors: array }
	 */
	public static function enable_all() {
		$pat     = Uniom_Connect_Settings::get_pat();
		$out     = array(
			'activated' => array(),
			'reused'    => array(),
			'errors'    => array(),
		);
		if ( ! $pat ) {
			$out['errors'][] = __( 'Connect with phone login first.', 'uniom-connect' );
			return $out;
		}

		foreach ( Uniom_Connect_Settings::get_accounts() as $id => $account ) {
			$id = (int) $id;
			if ( empty( $account['is_active'] ) ) {
				continue;
			}
			$result = self::ensure_key( $id, $pat );
			if ( is_wp_error( $result ) ) {
				$out['errors'][] = self::platform_label( isset( $account['platform'] ) ? $account['platform'] : '' ) . ': ' . $result->get_error_message();
			} elseif ( ! empty( $result['created'] ) ) {
				$out['activated'][] = $id;
			} else {
				$out['reused'][] = $id;
			}
		}
		return $out;
	}

	/**
	 * Save the getMe identity on an account.
	 *
	 * @param int   $id Credential id.
	 * @param array $me getMe result.
	 */
	public static function store_identity( $id, $me ) {
		$name = '';
		if ( isset( $me['first_name'] ) ) {
			$name = trim( (string) $me['first_name'] . ' ' . ( isset( $me['last_name'] ) ? (string) $me['last_name'] : '' ) );
		} elseif ( isset( $me['username'] ) ) {
			$name = '@' . $me['username'];
		}
		Uniom_Connect_Settings::save_account(
			(int) $id,
			array(
				'identity_name' => $name,
				'identity_id'   => isset( $me['id'] ) ? (int) $me['id'] : 0,
			)
		);
	}

	/**
	 * Remove an account from the local registry (history is kept).
	 *
	 * @param int $id Credential id.
	 */
	public static function remove( $id ) {
		$id = (int) $id;
		delete_transient( 'unium_connect_circuit_' . $id );
		delete_transient( 'unium_connect_self_updates_' . $id );
		if ( class_exists( 'Uniom_Connect_Directory' ) ) {
			Uniom_Connect_Directory::forget_caches( $id );
		}
		Uniom_Connect_Settings::delete_account( $id );
	}

	/**
	 * Health snapshot for the Inbox tab.
	 *
	 * @return array { total, ready, missing_key, offline, reauth, inactive }
	 */
	public static function health() {
		$health = array(
			'total'       => 0,
			'ready'       => 0,
			'missing_key' => 0,
			'offline'     => 0,
			'reauth'      => 0,
			'inactive'    => 0,
		);

		foreach ( self::views() as $view ) {
			$health['total']++;
			if ( $view['needs_reauth'] ) {
				$health['reauth']++;
			}
			if ( ! $view['is_active'] ) {
				$health['inactive']++;
				continue;
			}
			if ( ! $view['has_key'] ) {
				$health['missing_key']++;
				continue;
			}
			if ( ! $view['is_on'] ) {
				$health['offline']++;
				continue;
			}
			$health['ready']++;
		}
		return $health;
	}

	/**
	 * Label for one account in the inbox filter.
	 *
	 * @param array $view Account view.
	 * @return string
	 */
	public static function filter_label( $view ) {
		$label = $view['platform_label'];
		$name  = $view['identity_name'] ? $view['identity_name'] : $view['phone_masked'];
		// Do not repeat the platform name when it is also the account identity.
		return ( $name && $name !== $label ) ? $label . ' — ' . $name : $label;
	}
}