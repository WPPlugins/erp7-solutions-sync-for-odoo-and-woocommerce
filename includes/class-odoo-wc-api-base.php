<?php
/**
 * Base API Class - Shared utilities and abstract interface
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base API Class
 *
 * Abstract base class providing shared utilities and defining the interface
 * that both legacy and JSON-2 backend implementations must follow.
 */
abstract class ERP7Sync_API_Base {

	/**
	 * Logger instance.
	 *
	 * @var ERP7Sync_Logger
	 */
	protected $logger;

	/**
	 * Cached settings array.
	 *
	 * @var array
	 */
	protected $settings;

	/**
	 * Middleware/connector API base URL (e.g. http://localhost:3000/api).
	 * Set by subclasses that use middleware auth (Legacy, JSON2).
	 *
	 * @var string
	 */
	protected $api_url = '';

	/**
	 * JWT token from middleware login/register.
	 * Set by subclasses that use middleware auth (Legacy, JSON2).
	 *
	 * @var string
	 */
	protected $token = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->logger = new ERP7Sync_Logger();
	}

	/**
	 * Check if JWT token is expired.
	 *
	 * @param string $token JWT token.
	 * @return bool True if expired or invalid, false if valid.
	 */
	protected function is_token_expired( $token ) {
		if ( empty( $token ) ) {
			return true;
		}
		try {
			$parts = explode( '.', $token );
			if ( 3 !== count( $parts ) ) {
				return true;
			}
			$payload = json_decode( base64_decode( str_replace( array( '-', '_' ), array( '+', '/' ), $parts[1] ) ), true );
			if ( ! $payload || ! isset( $payload['exp'] ) ) {
				return true;
			}
			return $payload['exp'] < time();
		} catch ( Exception $e ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Error checking token expiration: %s' ), $e->getMessage() ), 'api' );
			return true;
		}
	}

	/**
	 * Authenticate with middleware (login with domain, fallback to register).
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	/**
	 * Whether a registration failure means "these credentials are wrong" as
	 * opposed to "we could not reach the service right now".
	 *
	 * Only the former must block the login fallback — a connector hiccup should
	 * not lock a working store out of its own settings screen.
	 *
	 * @param WP_Error $error Error returned by register().
	 * @return bool
	 */
	protected function is_credential_rejection( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$data       = $error->get_error_data();
		$error_code = is_array( $data ) && isset( $data['error_code'] ) ? (string) $data['error_code'] : '';

		$rejections = array(
			'DATABASE_NOT_FOUND',
			'INVALID_CREDENTIALS',
			'INVALID_API_KEY',
			'INVALID_CREDS',
			'AUTHENTICATION_FAILED',
			'ODOO_HOST_UNREACHABLE',
			'MISSING_REQUIRED_FIELDS',
		);
		if ( in_array( $error_code, $rejections, true ) ) {
			return true;
		}

		// The connector does not always send a machine code; fall back to the
		// message, which is what the admin sees anyway.
		$message = strtolower( $error->get_error_message() );
		foreach ( array( 'invalid', 'not found', 'authentication', 'access denied', 'api key', 'credential', 'unauthor', 'validation', 'missing required' ) as $needle ) {
			if ( false !== strpos( $message, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	public function authenticate() {
		$domain = erp7sync_get_setting( 'domain', get_site_url() );

		if ( empty( $domain ) || empty( $this->api_url ) ) {
			return new WP_Error( 'missing_credentials', __( 'API URL and domain are required', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// If the Odoo credentials (URL/DB/username/password or API key/version) changed since the last
		// successful registration, /auth/login (which only sends the domain) would keep the connector on the
		// old stored key. Force a re-register so the new credentials are pushed with settings_updated=1.
		// Throttle so a persistently failing key doesn't add a slow XML-RPC register to every single
		// API call. The throttle is cleared when settings are saved, so a real key change re-registers
		// immediately; otherwise we retry at most once per window.
		$erp7sync_creds_changed = $this->credentials_changed_since_registration();

		// A copied database carries the original's token and registration, so
		// the copy kept presenting itself to the connector as the store it was
		// cloned from. It then has no store record of its own — which is what
		// left a staging site unable to buy a subscription for its own address
		// — and it holds the original's webhook secret. Re-registering is what
		// gives the copy an identity; the same forced path the credentials use.
		$erp7sync_site_changed  = $this->site_changed_since_registration();
		$erp7sync_must_register = $erp7sync_creds_changed || $erp7sync_site_changed;

		// The throttle stops a persistently failing key adding a slow register to
		// every API call — but it must never turn into a false "Connected". While
		// throttled we still know the last attempt was rejected, so return that
		// instead of falling through to /auth/login, which only sends the domain
		// and therefore succeeds against the previously stored credentials.
		if ( $erp7sync_must_register && false !== get_transient( 'erp7sync_force_register_throttle' ) ) {
			$erp7sync_last_error = get_transient( 'erp7sync_last_register_error' );
			if ( ! empty( $erp7sync_last_error ) && is_array( $erp7sync_last_error ) ) {
				return new WP_Error(
					'registration_failed',
					(string) ( $erp7sync_last_error['message'] ?? __( 'The saved Odoo credentials were rejected.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
					array( 'error_code' => (string) ( $erp7sync_last_error['error_code'] ?? 'INVALID_CREDS' ) )
				);
			}
		}

		if ( $erp7sync_must_register && false === get_transient( 'erp7sync_force_register_throttle' ) ) {
			set_transient( 'erp7sync_force_register_throttle', time(), 120 );
			if ( $erp7sync_site_changed ) {
				// activity(), not info(): info is dropped unless the merchant has
				// turned logging up to debug, and "this site is a copy of another
				// one" is the single line that explains everything else support
				// will be looking at. It happens once per copy, not per call.
				$this->logger->activity(
					sprintf(
						/* translators: 1: host the database was registered for, 2: this site's address */
						erp7sync_log_text( 'This database was registered for %1$s and this site is %2$s, so it is a copy of that store: registering it under its own address.' ),
						$this->registered_site_host_on_file(),
						get_site_url()
					),
					'api'
				);
				// A copy must not go on holding the original's webhook secret.
				// Dropping it here means the registration below generates a new
				// one and pushes it, so the connector learns it on the same call.
				delete_option( 'erp7sync_order_sync_webhook_secret' );
			} else {
				$this->logger->info( erp7sync_log_text( 'Odoo credentials changed since last registration; forcing re-register to push new key' ), 'api' );
			}
			$this->token = '';
			delete_option( 'erp7sync_api_token' );
			$register_result = $this->register();
			if ( ! is_wp_error( $register_result ) ) {
				return $register_result;
			}
			// The re-register failed. Whether we may fall through to /auth/login
			// depends on WHY.
			//
			// /auth/login sends only the domain, so the service answers using the
			// credentials it already has stored — the previous, working ones. If
			// the new credentials were REJECTED, falling through hides that
			// completely: the admin saves a wrong database or API key, gets a
			// token issued against the old credentials, and the UI reports
			// "Connected" while the settings on screen are invalid.
			//
			// So only fall through for transient problems (network, connector
			// down). A rejection must surface.
			if ( $this->is_credential_rejection( $register_result ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Re-register rejected the new Odoo credentials: %s' ), $register_result->get_error_message() ), 'api' );
				// Remember it so calls made while the throttle is active report the
				// real reason instead of silently logging in with the old key.
				$erp7sync_reject_data = $register_result->get_error_data();
				set_transient(
					'erp7sync_last_register_error',
					array(
						'message'    => $register_result->get_error_message(),
						'error_code' => is_array( $erp7sync_reject_data ) && isset( $erp7sync_reject_data['error_code'] )
							? $erp7sync_reject_data['error_code']
							: 'INVALID_CREDS',
					),
					15 * MINUTE_IN_SECONDS
				);
				return $register_result;
			}
			$this->logger->warning( sprintf( erp7sync_log_text( 'Forced re-register failed (transient), falling back to login flow: %s' ), $register_result->get_error_message() ), 'api' );
		}

		$login_payload = array( 'domain' => $domain );
		if ( function_exists( 'erp7sync_get_callback_base_url' ) ) {
			$callback_base_url = erp7sync_get_callback_base_url();
			if ( '' !== $callback_base_url ) {
				$login_payload['callback_base_url'] = $callback_base_url;
			}
		}
		if ( function_exists( 'erp7sync_ensure_order_sync_webhook_secret' ) ) {
			$login_payload['webhook_secret'] = erp7sync_ensure_order_sync_webhook_secret();
		}
		if ( function_exists( 'erp7sync_get_auth_plan_type' ) ) {
			$plan_type = erp7sync_get_auth_plan_type();
			if ( '' !== $plan_type ) {
				$login_payload['plan_type'] = $plan_type;
			}
		}
		// Reported here as well as on register: register only runs when the
		// credentials are saved, so the version the connector shows would
		// otherwise stay at whatever was installed the last time that happened.
		if ( defined( 'ERP7SYNC_VERSION' ) ) {
			$login_payload['odoo_plugin_version'] = ERP7SYNC_VERSION;
		}
		$login_payload = array_merge( $login_payload, $this->get_synced_count_payload() );
		// The company the connector holds every Odoo call to (0: the Odoo
		// user's default). Sent on every login, so a change reaches the
		// connector with the next token.
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$login_payload['odoo_company_id'] = ERP7Sync_Company_Helper::get_restricted_company_id();
		}
		// The language Odoo reads and writes names in ('' for Odoo's default).
		// Sent on every login, like the company, so a change reaches the
		// connector with the next token.
		if ( function_exists( 'erp7sync_get_odoo_lang' ) ) {
			$login_payload['odoo_lang'] = erp7sync_get_odoo_lang();
		}
		// Reported alongside the counts that already travel here, so support can
		// answer "how was this store configured?" without site access. Redacted
		// — see erp7sync_settings_for_support().
		if ( function_exists( 'erp7sync_settings_for_support' ) ) {
			$login_payload['plugin_settings'] = erp7sync_settings_for_support();
		}

		$this->logger->info( erp7sync_log_text( 'Attempting middleware login' ), 'api' );
		$response = $this->post_auth_request( '/auth/login', $login_payload );
		$login_error = $this->parse_auth_response( $response );
		if ( true === $login_error ) {
			return true;
		}

		if ( $this->is_subscription_required_auth_error( $login_error ) && empty( $login_payload['plan_type'] ) ) {
			$login_payload['plan_type'] = 'free';
			$this->logger->info( erp7sync_log_text( 'Retrying middleware login with plan_type free' ), 'api' );
			$response = $this->post_auth_request( '/auth/login', $login_payload );
			$login_error = $this->parse_auth_response( $response );
			if ( true === $login_error ) {
				return true;
			}
		}

		$this->logger->info( erp7sync_log_text( 'Login failed or token expired, falling back to register' ), 'api' );
		return $this->register();
	}

	/**
	 * Register with middleware (same endpoint and payload for Legacy and JSON2).
	 *
	 * @param string|null $forced_plan_type Optional plan_type override (e.g. "free").
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function register( $forced_plan_type = null ) {
		$settings = $this->get_settings();

		$odoo_url      = isset( $settings['odoo_url'] ) ? trim( $settings['odoo_url'] ) : '';
		$odoo_database = isset( $settings['odoo_database'] ) ? trim( $settings['odoo_database'] ) : ( isset( $settings['database'] ) ? trim( $settings['database'] ) : '' );
		$odoo_username = isset( $settings['odoo_username'] ) ? trim( $settings['odoo_username'] ) : '';
		$odoo_password = isset( $settings['odoo_password'] ) ? trim( $settings['odoo_password'] ) : ( isset( $settings['password'] ) ? trim( $settings['password'] ) : '' );

		// Odoo 19+ authenticates with the API key alone — requiring a username
		// there would block registration for a correctly configured store.
		$erp7sync_reg_version    = isset( $settings['version'] ) ? trim( (string) $settings['version'] ) : '';
		$erp7sync_reg_normalized = $this->normalize_version( $erp7sync_reg_version );
		$erp7sync_reg_major      = isset( $erp7sync_reg_normalized['major'] ) ? (int) $erp7sync_reg_normalized['major'] : 0;
		$erp7sync_needs_username = ( $erp7sync_reg_major > 0 && $erp7sync_reg_major < 19 );

		if ( empty( $odoo_url ) || empty( $odoo_database ) || empty( $odoo_password )
			|| ( $erp7sync_needs_username && empty( $odoo_username ) ) ) {
			$missing = array();
			if ( empty( $odoo_url ) ) {
				$missing[] = 'Odoo URL';
			}
			if ( empty( $odoo_database ) ) {
				$missing[] = 'Database';
			}
			if ( $erp7sync_needs_username && empty( $odoo_username ) ) {
				$missing[] = 'Username';
			}
			if ( empty( $odoo_password ) ) {
				$missing[] = 'Password';
			}
			$this->logger->error(
				sprintf(
					/* translators: %s: comma-separated list of missing fields */
					__( 'Cannot register: Missing required fields: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					implode( ', ', $missing )
				),
				'api'
			);
			return new WP_Error( 'missing_required_fields', __( 'Cannot register: missing Odoo URL, database, username or password.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Version is auto-detected. Seed the register payload with the previously
		// DETECTED value when we have one; otherwise send empty — the connector
		// detects the real version from Odoo itself (common version() probe) and
		// its detection is authoritative.
		$version_raw = get_option( 'erp7sync_version', get_option( 'erp7sync_odoo_version', '' ) );
		if ( preg_match( '/^\d+$/', (string) $version_raw ) ) {
			$odoo_server_version = $version_raw . '.0';
		} elseif ( preg_match( '/^\d+\.\d+$/', (string) $version_raw ) ) {
			$odoo_server_version = $version_raw;
		} else {
			$odoo_server_version = '';
		}

		$data = array(
			'domain'               => get_site_url(),
			'callback_base_url'    => function_exists( 'erp7sync_get_callback_base_url' ) ? erp7sync_get_callback_base_url() : untrailingslashit( home_url() ),
			'odoo_host'            => $odoo_url,
			'odoo_db_name'         => $odoo_database,
			'odoo_username'        => $odoo_username,
			'odoo_password'        => $odoo_password,
			'settings_updated'     => 1,
			'admin_email'          => function_exists( 'erp7sync_notification_email' ) ? erp7sync_notification_email() : get_option( 'admin_email' ),
			'odoo_plugin_version'  => defined( 'ERP7SYNC_VERSION' ) ? ERP7SYNC_VERSION : '',
			'odoo_server_version'   => $odoo_server_version,
			'webhook_secret'       => function_exists( 'erp7sync_ensure_order_sync_webhook_secret' ) ? erp7sync_ensure_order_sync_webhook_secret() : '',
		);
		$data = array_merge( $data, $this->get_synced_count_payload() );
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$data['odoo_company_id'] = ERP7Sync_Company_Helper::get_restricted_company_id();
		}
		if ( function_exists( 'erp7sync_get_odoo_lang' ) ) {
			$data['odoo_lang'] = erp7sync_get_odoo_lang();
		}
		if ( function_exists( 'erp7sync_settings_for_support' ) ) {
			$data['plugin_settings'] = erp7sync_settings_for_support();
		}

		// Free tier: product sync without paid subscription (middleware may provision a free plan).
		$plan_type = is_string( $forced_plan_type ) ? $forced_plan_type : '';
		if ( '' === $plan_type && function_exists( 'erp7sync_get_auth_plan_type' ) ) {
			$plan_type = erp7sync_get_auth_plan_type();
		}
		if ( '' !== $plan_type ) {
			$data['plan_type'] = $plan_type;
		}
		$data = apply_filters( 'erp7sync_auth_register_data', $data );

		$response = $this->post_auth_request( '/auth/register', $data );

		if ( is_wp_error( $response ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Registration failed: %s' ), $response->get_error_message() ), 'api' );
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( isset( $body['success'] ) && $body['success'] ) {
			if ( isset( $body['data']['token'] ) ) {
				$this->token = $body['data']['token'];
				update_option( 'erp7sync_api_token', $this->token );
				if ( isset( $body['data']['odoo_version'] ) ) {
					$this->save_detected_version( $body['data']['odoo_version'] );
				}
				if ( isset( $body['data']['odoo_uid'] ) ) {
					update_option( 'erp7sync_odoo_uid', $body['data']['odoo_uid'] );
				}
				// Record which credentials were pushed so future authenticate() calls can detect changes.
				update_option( 'erp7sync_registered_credentials_hash', $this->get_credentials_hash() );
				// And which site pushed them, so a copy of this database can be
				// told from the store it was copied from.
				$this->remember_registered_site();
				// These credentials work now — drop any remembered rejection.
				delete_transient( 'erp7sync_last_register_error' );
				delete_transient( 'erp7sync_suggested_database' );
				$this->logger->info( erp7sync_log_text( 'Registration successful' ), 'api' );
				return true;
			}
		}

		$error_message = isset( $body['message'] ) ? $body['message'] : __( 'Unknown registration error', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$error_code    = isset( $body['data']['error_code'] ) ? $body['data']['error_code'] : 'UNKNOWN_ERROR';
		$database      = isset( $body['data']['database'] ) ? $body['data']['database'] : '';
		$suggestion    = isset( $body['data']['suggestion'] ) ? $body['data']['suggestion'] : '';

		// The service probed the database implied by the Odoo host and confirmed
		// it works. Remember it so the settings screen can offer it as a
		// one-click correction rather than making the admin retype it.
		$suggested_database = isset( $body['data']['suggested_database'] ) ? sanitize_text_field( (string) $body['data']['suggested_database'] ) : '';
		if ( '' !== $suggested_database ) {
			set_transient( 'erp7sync_suggested_database', $suggested_database, 15 * MINUTE_IN_SECONDS );
		} else {
			delete_transient( 'erp7sync_suggested_database' );
		}

		if ( $this->is_subscription_required_auth_error( $error_message ) && 'free' !== $plan_type ) {
			$this->logger->info( erp7sync_log_text( 'Registration rejected for subscription, retrying with plan_type free' ), 'api' );
			return $this->register( 'free' );
		}

		if ( $this->is_subscription_required_auth_error( $error_message ) && function_exists( 'erp7sync_subscription_required_message' ) ) {
			$error_message = erp7sync_subscription_required_message( $this->api_url );
		}

		if ( 'DATABASE_NOT_FOUND' === $error_code && $database ) {
			$error_message = sprintf(
				/* translators: %s: Database name */
				__( 'Database "%s" does not exist on the Odoo server. Please verify the database name in your WordPress settings matches the exact database name in Odoo (case-sensitive).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$database
			);
			if ( $suggestion ) {
				$error_message .= "\n\n" . $suggestion;
			}
		}

		$this->logger->error( sprintf( erp7sync_log_text( 'Registration failed: %s%s' ), $error_message, ( $database ? ' (Database: ' . $database . ')' : '' ) ), 'api' );
		return new WP_Error(
			'registration_failed',
			$error_message,
			array(
				'error_code' => $error_code,
				'database'   => $database,
				'suggestion' => $suggestion,
			)
		);
	}

	/**
	 * POST JSON to a middleware auth endpoint.
	 *
	 * @param string $endpoint Path such as /auth/login.
	 * @param array  $payload  Request body.
	 * @return array|WP_Error
	 */
	protected function post_auth_request( $endpoint, $payload ) {
		return wp_remote_post(
			rtrim( $this->api_url, '/' ) . $endpoint,
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => erp7sync_json_encode( $payload ),
				'timeout' => 30,
			)
		);
	}

	/**
	 * Parse a middleware auth response and persist token metadata.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return true|string|WP_Error True on success, otherwise an error message.
	 */
	protected function parse_auth_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( isset( $body['success'] ) && $body['success'] && isset( $body['data']['token'] ) ) {
			$this->token = $body['data']['token'];
			update_option( 'erp7sync_api_token', $this->token );
			if ( isset( $body['data']['odoo_version'] ) ) {
				$this->save_detected_version( $body['data']['odoo_version'] );
			}
			if ( isset( $body['data']['odoo_uid'] ) ) {
				update_option( 'erp7sync_odoo_uid', $body['data']['odoo_uid'] );
			}
			$this->remember_registered_site();
			return true;
		}

		if ( isset( $body['message'] ) && is_string( $body['message'] ) && '' !== $body['message'] ) {
			return $body['message'];
		}

		return __( 'Authentication failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
	}

	/**
	 * Whether an auth error indicates the connector rejected the site for billing.
	 *
	 * @param string|WP_Error $error Error message or object.
	 * @return bool
	 */
	protected function is_subscription_required_auth_error( $error ) {
		$message = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
		$message = strtolower( $message );
		return false !== strpos( $message, 'subscription required' )
			|| false !== strpos( $message, 'subscription_required' );
	}

	/**
	 * Build a hash of the current Odoo credentials used for registration.
	 *
	 * Used to detect when the connection details (including the API key) have changed so the
	 * plugin can force a re-register and push the new credentials to the connector.
	 *
	 * @return string MD5 hash, or empty string when required credentials are missing.
	 */
	protected function get_credentials_hash() {
		$settings = $this->get_settings();

		$odoo_url      = isset( $settings['odoo_url'] ) ? trim( $settings['odoo_url'] ) : '';
		$odoo_database = isset( $settings['odoo_database'] ) ? trim( $settings['odoo_database'] ) : ( isset( $settings['database'] ) ? trim( $settings['database'] ) : '' );
		$odoo_username = isset( $settings['odoo_username'] ) ? trim( $settings['odoo_username'] ) : ( isset( $settings['username'] ) ? trim( $settings['username'] ) : '' );
		$odoo_password = isset( $settings['odoo_password'] ) ? trim( $settings['odoo_password'] ) : ( isset( $settings['password'] ) ? trim( $settings['password'] ) : '' );
		$version       = isset( $settings['version'] ) ? trim( (string) $settings['version'] ) : '';

		// Require the fields register() actually needs, which depend on version:
		// Odoo 19+ authenticates with the API key alone and legitimately has no
		// username. Demanding one here returned an empty hash for every Odoo 19
		// store, so credentials_changed_since_registration() always answered
		// "unchanged" — no forced re-register, and a wrong URL/database/API key
		// silently fell through to a domain-only login that reported "Connected".
		$normalized = $this->normalize_version( $version );
		$major      = isset( $normalized['major'] ) ? (int) $normalized['major'] : 0;
		$needs_username = ( $major > 0 && $major < 19 );

		if ( '' === $odoo_url || '' === $odoo_database || '' === $odoo_password ) {
			return '';
		}
		if ( $needs_username && '' === $odoo_username ) {
			return '';
		}

		// The notification email travels with the registration payload, so a
		// change to it has to reach the connector too — otherwise the welcome
		// and payment emails keep going to the old address until something else
		// happens to force a re-register.
		$notification_email = function_exists( 'erp7sync_notification_email' ) ? erp7sync_notification_email() : '';

		return md5( implode( '|', array( $odoo_url, $odoo_database, $odoo_username, $odoo_password, $version, $notification_email ) ) );
	}

	/**
	 * Whether the Odoo credentials changed since the last successful registration.
	 *
	 * @return bool
	 */
	protected function credentials_changed_since_registration() {
		$current_hash = $this->get_credentials_hash();
		if ( '' === $current_hash ) {
			return false;
		}

		$registered_hash = get_option( 'erp7sync_registered_credentials_hash', '' );
		return $current_hash !== $registered_hash;
	}

	/**
	 * Whether this database was registered by a different site than the one
	 * reading it — which is to say, whether it is a copy.
	 *
	 * Cloning a shop to a staging host copies the connector credentials with
	 * everything else: the token the original was issued, the registered
	 * credentials hash, the webhook secret. Nothing compared any of that
	 * against the site using it, so the copy went on presenting itself to the
	 * connector as the original. The connector therefore had no store record
	 * for the new address — which is what left a staging site unable to be
	 * sold a subscription of its own.
	 *
	 * The recorded host is new, so no copy that already exists has one. Were
	 * an absent host the end of it, every clone already out there would go on
	 * using the original's token for good and this would only ever catch
	 * copies made after the update — which is no use to the store that
	 * reported it. So an absent host falls back to erp7sync_billing_domain,
	 * written for years whenever the service answered about a subscription,
	 * and on a copy still holding the ORIGINAL's address. It is the same
	 * evidence the subscription manager reads, and the two agree by
	 * construction.
	 *
	 * Either way, only a value that is present AND different counts. A store
	 * with neither recorded is proof of nothing and is left alone: treating
	 * those as copies would put every store in the world through a
	 * re-registration on upgrade. Those are adopted on the next successful
	 * login instead.
	 *
	 * @return bool
	 */
	protected function site_changed_since_registration() {
		$registered = $this->registered_site_host_on_file();
		if ( '' === $registered ) {
			return false;
		}
		$current = $this->comparable_site_host( get_site_url() );
		if ( '' === $current ) {
			return false;
		}
		return $registered !== $current;
	}

	/**
	 * The host this database says it is registered under, '' if it says
	 * nothing. Falls back to the billing domain for a copy made before the
	 * host was recorded — see site_changed_since_registration().
	 *
	 * @return string
	 */
	protected function registered_site_host_on_file() {
		$host = $this->comparable_site_host( (string) get_option( 'erp7sync_registered_site_host', '' ) );
		if ( '' !== $host ) {
			return $host;
		}
		return $this->comparable_site_host( (string) get_option( 'erp7sync_billing_domain', '' ) );
	}

	/**
	 * Remember the site that is registered with the connector.
	 *
	 * Written on every successful login as well as on registration, so a store
	 * that predates this records its host the next time it authenticates and a
	 * copy made after that is caught. Not autoloaded: it is read on the auth
	 * path, not on every page.
	 */
	protected function remember_registered_site() {
		$host = $this->comparable_site_host( get_site_url() );
		if ( '' === $host ) {
			return;
		}
		if ( $host === $this->comparable_site_host( (string) get_option( 'erp7sync_registered_site_host', '' ) ) ) {
			return;
		}
		update_option( 'erp7sync_registered_site_host', $host, false );
	}

	/**
	 * The comparable host of a site URL.
	 *
	 * www and the bare domain are one site, not two: a shop that moved between
	 * them has not been copied and must not be re-registered for it. Mirrors
	 * the same comparison the subscription manager makes.
	 *
	 * @param string $value Host or URL.
	 * @return string Lowercased host without a leading www., or ''.
	 */
	protected function comparable_site_host( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( false === strpos( $value, '//' ) ) {
			$value = 'https://' . $value;
		}
		$host = strtolower( (string) wp_parse_url( $value, PHP_URL_HOST ) );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Get cached settings (single place to pull unified settings).
	 *
	 * @return array
	 */
	protected function get_settings() {
		if ( null === $this->settings ) {
			$this->settings = erp7sync_get_settings();
		}

		return $this->settings;
	}

	/**
	 * Get unified settings (all plugin settings in one array).
	 *
	 * @return array
	 */
	protected function get_unified_settings() {
		return get_option( 'erp7sync_integration_settings', array() );
	}

	/**
	 * Normalize version string to "major.minor".
	 *
	 * @param string $version Raw version string.
	 * @return array { normalized: string, major: int }
	 */
	protected function normalize_version( $version ) {
		$normalized = '';
		$major = 0;

		if ( empty( $version ) ) {
			return array(
				'normalized' => '',
				'major'      => 0,
			);
		}

		if ( is_numeric( $version ) ) {
			$version_int = absint( $version );
			// Validate reasonable version range (Odoo versions are typically 8-25)
			if ( $version_int >= 8 && $version_int <= 25 ) {
				$normalized = $version_int . '.0';
				$major      = $version_int;
			}
		} elseif ( is_string( $version ) ) {
			// Odoo Online reports its rolling releases as "saas~19.4".
			$version = preg_replace( '/^\s*saas~/i', '', $version );
			// First try to match standard version format: X.Y or X.Y.Z
			if ( preg_match( '/^(\\d{1,2})\\.(\\d{1,2})(?:\\.(\\d+))?/', $version, $matches ) ) {
				$major_int = absint( $matches[1] );
				// Validate reasonable version range
				if ( $major_int >= 8 && $major_int <= 25 ) {
					$major      = $major_int;
					$normalized = $matches[1] . '.' . $matches[2];
				}
			} elseif ( preg_match( '/^(\\d{1,2})(?![\\d\\.])/', $version, $matches ) ) {
				// Match standalone version number (not part of larger number)
				// e.g., "19" but not "300" or "19.0.1" (already handled above)
				$major_int = absint( $matches[1] );
				if ( $major_int >= 8 && $major_int <= 25 ) {
					$major      = $major_int;
					$normalized = $matches[1] . '.0';
				}
			}
		}

		return array(
			'normalized' => $normalized,
			'major'      => $major,
		);
	}

	/**
	 * Get effective Odoo version (detected preferred, fallback to configured).
	 *
	 * @return array { detected: string, configured: string, normalized: string, major: int }
	 */
	protected function get_effective_odoo_version() {
		$settings           = $this->get_settings();
		$configured_version = isset( $settings['version'] ) ? $settings['version'] : '';
		$detected_version   = get_option( 'erp7sync_version', '' );

		if ( empty( $detected_version ) ) {
			// Backward compatible key name.
			$detected_version = get_option( 'erp7sync_odoo_version', '' );
		}

		// Try detected version first, but validate it
		$version_to_use = $configured_version; // Default to configured
		$detected_normalized = null;
		$valid_detected_version = ''; // Only store valid detected versions
		
		if ( ! empty( $detected_version ) ) {
			$detected_normalized = $this->normalize_version( $detected_version );
			// Only use detected version if it's valid (has normalized value and reasonable major version)
			if ( ! empty( $detected_normalized['normalized'] ) && $detected_normalized['major'] >= 8 && $detected_normalized['major'] <= 25 ) {
				$version_to_use = $detected_version;
				$valid_detected_version = $detected_version; // Store valid version
			} else {
				// Invalid detected version - log, clear it, and fall back to configured
				$this->logger->warning( sprintf( erp7sync_log_text( 'Invalid detected version "%s" (normalized: %s, major: %d). Clearing invalid version and using configured version instead.' ), $detected_version, $detected_normalized['normalized'] ?? 'empty', $detected_normalized['major'] ?? 0 ), 'api' );
				// Clear invalid detected versions from database
				delete_option( 'erp7sync_version' );
				delete_option( 'erp7sync_odoo_version' );
			}
		}

		// Normalize the version we're actually using
		$normalized = $this->normalize_version( $version_to_use );
		
		// If configured version is also invalid, try to use it anyway but log a warning
		if ( empty( $normalized['normalized'] ) && ! empty( $configured_version ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Configured version "%s" could not be normalized. Backend selection may default to legacy.' ), $configured_version ), 'api' );
		}

		return array(
			'detected'   => $valid_detected_version ? $valid_detected_version : '', // Only return valid detected version
			'configured' => $configured_version,
			'normalized' => $normalized['normalized'],
			'major'      => $normalized['major'],
		);
	}

	/**
	 * Get Odoo server version formatted for connector (e.g. "19.0", "18.0").
	 * Used so the connector can identify version and request type (legacy vs JSON-2).
	 *
	 * Returns "-" when the version is genuinely unknown — which is the normal
	 * state before credentials validate, since detection needs a working
	 * connection. This previously reported "14.0", which was a guess and a
	 * damaging one: the service stores it, and version drives transport
	 * selection (>=19 uses JSON-2, below that XML-RPC), so an Odoo Online store
	 * that never validated was recorded as 14 and would then be talked to over
	 * the wrong protocol. "-" carries no digits, so the service discards it and
	 * runs its own detection instead of trusting a fabricated number.
	 *
	 * @return string Version string in X.0 format, or "-" when unknown.
	 */
	protected function get_odoo_server_version_formatted() {
		$version   = $this->get_effective_odoo_version();
		$normalized = isset( $version['normalized'] ) ? $version['normalized'] : '';
		return is_string( $normalized ) && $normalized !== '' ? $normalized : '-';
	}

	/**
	 * Save detected Odoo version to WordPress options.
	 * 
	 * IMPORTANT: This saves the detected version (from Odoo) separately from user-selected version.
	 * - User-selected version: stays in erp7sync_integration_settings['version']
	 * - Detected version: saved in erp7sync_version (legacy option)
	 *
	 * @param string $version Detected version from Odoo.
	 * @return void
	 */
	protected function save_detected_version( $version ) {
		$detected_version = sanitize_text_field( $version );
		
		// Save detected version to legacy option (erp7sync_version)
		// This is the actual database version detected from Odoo
		update_option( 'erp7sync_version', $detected_version );
		
		// Also save to erp7sync_odoo_version for backward compatibility
		update_option( 'erp7sync_odoo_version', $detected_version );
		
		// NOTE: We do NOT overwrite erp7sync_integration_settings['version']
		// That should remain as the user-selected version from settings
		
		$this->logger->info( sprintf( erp7sync_log_text( 'Detected Odoo version: %s (saved to erp7sync_version, user-selected version preserved in settings)' ), $detected_version ), 'api' );
	}

	/**
	 * Prepare product data for API sync.
	 *
	 * @param WC_Product $product Product object.
	 * @return array Product data array.
	 * @throws Exception If product is invalid.
	 */
	protected function prepare_product_data( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) ) {
			throw new Exception( esc_html__( 'Invalid product object', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$product_id = $product->get_id();
		if ( ! $product_id ) {
			throw new Exception( esc_html__( 'Product ID is missing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Validate required fields.
		$name = $product->get_name();
		if ( empty( $name ) ) {
			/*
			 * Translators: %d: Product ID.
			 */
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.Security.EscapeOutput.OutputNotEscaped -- Exception message, not output
			// phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Translator comment in block above
			throw new Exception( esc_html( sprintf( __( 'Product %d has no name', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $product_id ) ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Translator comment in block above
		}

		// A product with no SKU is not sent to Odoo.
		//
		// SKU is what the two systems match on — it becomes Odoo's Internal
		// Reference (or Barcode, per the SKU mapping setting), and it is how a
		// later export finds the record it already created instead of making a
		// second one. Sending a blank left Odoo with a product nothing could be
		// matched against.
		//
		// Variations were already refused for this reason, with the product and
		// the remedy named. Templates were not, so the same store could export
		// a SKU-less simple product while its SKU-less variations were skipped.
		// This makes the rule one rule.
		//
		// Thrown rather than returned: both callers already catch, log and move
		// to the next product, so one unidentifiable product does not stop a
		// catalogue export.
		$sku = $product->get_sku();
		$sku = is_string( $sku ) ? trim( $sku ) : '';
		if ( '' === $sku ) {
			// A variable product is allowed no reference of its own.
			//
			// That is how Odoo holds them: the reference lives on each
			// product.product, and the template commonly has none, because one
			// field cannot stand for many variants. WooCommerce mirrors it —
			// the parent is a container and each variation carries the SKU. So
			// a missing parent SKU is normal here, not a mistake, and refusing
			// it would reject correctly built catalogues.
			//
			// What is refused is a variable product where nothing underneath
			// carries a reference either: then there is nothing for Odoo to
			// match on at any level.
			$erp7sync_child_has_sku = false;
			if ( $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $erp7sync_child_id ) {
					$erp7sync_child = wc_get_product( $erp7sync_child_id );
					if ( ! $erp7sync_child ) {
						continue;
					}
					$erp7sync_child_sku = $erp7sync_child->get_sku();
					$erp7sync_child_sku = is_string( $erp7sync_child_sku ) ? trim( $erp7sync_child_sku ) : '';
					// Through the same filter the variation payload uses, so a
					// store that supplies SKUs there is not refused here.
					$erp7sync_child_sku = (string) apply_filters( 'erp7sync_variation_sku_for_export', $erp7sync_child_sku, $erp7sync_child, $product );
					if ( '' !== trim( $erp7sync_child_sku ) ) {
						$erp7sync_child_has_sku = true;
						break;
					}
				}
			}

			if ( ! $erp7sync_child_has_sku ) {
				// No quotes around the name on purpose: the message is escaped
				// on the way out, and a product called WooCommerce "Gimme the
				// Money" Zipper Hoodie would otherwise reach the log full of
				// &quot;.
				$erp7sync_reason = $product->is_type( 'variable' )
					/* translators: 1: product name, 2: product ID. */
					? __( 'Variable product %1$s (ID: %2$d) has no SKU and neither does any of its variations. Skipping from export. Add a SKU to each variation so Odoo has an Internal Reference to match on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
					/* translators: 1: product name, 2: product ID. */
					: __( 'Product %1$s (ID: %2$d) has no SKU. Skipping from export. Add a SKU so Odoo has an Internal Reference to match on.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				throw new Exception( esc_html( sprintf( $erp7sync_reason, $product->get_name(), $product_id ) ) );
			}
		}

		$stock_quantity = $product->get_stock_quantity();
		if ( empty( $stock_quantity ) ) {
			$stock_quantity = 0;
		}

		$product_data = array(
			'woo_id' => $product_id,
			'name' => sanitize_text_field( $name ),
			'sku' => sanitize_text_field( $sku ),
			'description' => wp_kses_post( $product->get_description() ),
			'short_description' => wp_kses_post( $product->get_short_description() ),
			'type' => sanitize_text_field( $product->get_type() ),
		);

		// Only when the store syncs inactive products, and only then, because
		// this is the one key here that can archive something in Odoo. A store
		// that never asked for it keeps the old behaviour exactly: nothing in
		// the payload mentions `active`, so Odoo decides for itself.
		if ( function_exists( 'erp7sync_sync_inactive_products' ) && erp7sync_sync_inactive_products( 'export' ) ) {
			$product_data['active'] = ( 'publish' === $product->get_status() );
		}

		// Price and stock are opt-out, defaulting to 'yes': every store that
		// predates these controls keeps exporting both exactly as before.
		//
		// Turned off, the keys are OMITTED rather than sent empty. Sending 0 would
		// overwrite the Odoo value with zero, which is the opposite of "leave this
		// field to Odoo" — and for stock that would zero real on-hand quantities.
		//
		// A field is also withheld when it has not changed in WooCommerce since
		// this store last sent it. Pressing Update on an untouched product used
		// to rewrite Odoo with whatever WooCommerce held — and what it held was
		// stale, because the product import does not write price. The shop was
		// overwriting Odoo with Odoo's own number, minus the updates it had
		// never been told about.
		$erp7sync_pid = (int) $product->get_id();
		// What price and stock are now, sent or not. The export hash covers
		// these rather than the payload's keys: the keys come and go with the
		// baselines, so a product whose price had just been sent looked changed
		// on the very next run, when the same price was left out.
		$erp7sync_current = array();
		if ( 'yes' === erp7sync_get_setting( 'product_export_price', 'yes' ) ) {
			$erp7sync_regular = erp7sync_format_price( $product->get_regular_price() );
			$erp7sync_sale    = erp7sync_format_price( $product->get_sale_price() );
			$erp7sync_current['price']      = $erp7sync_regular;
			$erp7sync_current['sale_price'] = $erp7sync_sale;
			// No price in the shop is not a price of 0. Formatting turned the one
			// into the other, so a product imported without its price and then
			// exported set Odoo's price to 0.
			$erp7sync_has_price = '' !== (string) $product->get_regular_price() || '' !== (string) $product->get_sale_price();
			if ( ! $erp7sync_has_price && ! $product->is_type( 'variable' ) ) {
				// Typing 0 later is a change, though both format to 0. A product
				// with sizes never has a price of its own, so it is not marked:
				// that would send every one of them again.
				$erp7sync_current['no_price'] = true;
			}
			if ( $erp7sync_has_price && ( ! function_exists( 'erp7sync_export_value_changed' )
				|| erp7sync_export_value_changed( $erp7sync_pid, 'price', $erp7sync_regular )
				|| erp7sync_export_value_changed( $erp7sync_pid, 'sale_price', $erp7sync_sale ) ) ) {
				// Sent together: a sale price without its regular price, or the
				// reverse, is not a price Odoo can reason about.
				$product_data['price']      = $erp7sync_regular;
				$product_data['sale_price'] = $erp7sync_sale;
			}
		}

		// manage_stock travels with the quantity: announcing "Woo manages stock"
		// while never sending a quantity would leave Odoo expecting updates that
		// never arrive.
		if ( 'yes' === erp7sync_get_setting( 'product_export_stock', 'yes' ) ) {
			$erp7sync_qty = absint( $stock_quantity );
			$erp7sync_current['stock_quantity'] = $erp7sync_qty;
			$erp7sync_current['manage_stock']   = $product->get_manage_stock() ? true : false;
			if ( ! function_exists( 'erp7sync_export_value_changed' )
				|| erp7sync_export_value_changed( $erp7sync_pid, 'stock', $erp7sync_qty ) ) {
				$product_data['stock_quantity'] = $erp7sync_qty;
				$product_data['manage_stock']   = $product->get_manage_stock() ? true : false;
			}
		}

		if ( function_exists( 'erp7sync_export_current_values' ) ) {
			erp7sync_export_current_values( $erp7sync_pid, $erp7sync_current );
		}

		// Noted for the callback to promote once Odoo accepts the payload. Not
		// written as the baseline here: an export that fails must not leave the
		// shop believing those values are already in Odoo.
		$erp7sync_sending = array();
		if ( array_key_exists( 'price', $product_data ) ) {
			$erp7sync_sending['price']      = $product_data['price'];
			$erp7sync_sending['sale_price'] = isset( $product_data['sale_price'] ) ? $product_data['sale_price'] : '';
		}
		if ( array_key_exists( 'stock_quantity', $product_data ) ) {
			$erp7sync_sending['stock'] = $product_data['stock_quantity'];
		}
		if ( $erp7sync_sending && $erp7sync_pid ) {
			update_post_meta( $erp7sync_pid, '_erp7sync_export_sent_values', $erp7sync_sending );
		}

		// Tell the connector which Odoo records this product already is, so it can
		// update them directly instead of rediscovering identity by SKU on every
		// export. Absent for products never exported, which is the signal to fall
		// back to the SKU search and create.
		//
		// Both ids matter: the template is what most meta records, but order lines
		// and variant writes address product.product, and conflating the two has
		// already broken this integration more than once.
		$erp7sync_template_id = (string) get_post_meta( $product_id, '_odoo_product_id', true );
		$erp7sync_variant_id  = (string) get_post_meta( $product_id, '_odoo_variation_id', true );
		if ( '' !== $erp7sync_template_id && ctype_digit( $erp7sync_template_id ) ) {
			$product_data['odoo_template_id'] = absint( $erp7sync_template_id );
		}
		if ( '' !== $erp7sync_variant_id && ctype_digit( $erp7sync_variant_id ) ) {
			$product_data['odoo_variant_id'] = absint( $erp7sync_variant_id );
		}

		// Handle variable products with variations.
		if ( $product->is_type( 'variable' ) ) {
			$product_data['is_variable'] = true;
			$product_data['variations'] = $this->prepare_variations_data( $product );
			$product_data['attributes'] = $this->prepare_attributes_data( $product );
		}

		// Product tags. Sent through the same custom_fields channel the connector
		// writes onto product.template.
		//
		// Which Odoo command depends on what was asked for, and the difference is
		// the whole point:
		//
		//   sync on  → 6 (replace). Odoo's tags become WooCommerce's, so removing
		//              a tag in the shop removes it in Odoo.
		//   sync off → 4 (link). Only the store's own extra tags are added, and
		//              nothing Odoo already has is touched. Replacing here would
		//              wipe tags the warehouse set, for a store that never asked
		//              to sync tags at all.
		if ( function_exists( 'erp7sync_product_tag_sync_enabled' ) && is_callable( array( $this, 'resolve_product_tag_ids' ) ) ) {
			$erp7sync_tag_sync  = erp7sync_product_tag_sync_enabled( 'export' );
			$erp7sync_tag_extra = function_exists( 'erp7sync_product_extra_tags' ) ? erp7sync_product_extra_tags( 'export' ) : array();
			$erp7sync_tag_names = array();

			if ( $erp7sync_tag_sync ) {
				$erp7sync_own = wp_get_post_terms( $product_id, 'product_tag', array( 'fields' => 'names' ) );
				if ( ! is_wp_error( $erp7sync_own ) ) {
					$erp7sync_tag_names = (array) $erp7sync_own;
				}
			}
			$erp7sync_tag_names = array_merge( $erp7sync_tag_names, $erp7sync_tag_extra );

			if ( $erp7sync_tag_sync || ! empty( $erp7sync_tag_extra ) ) {
				$erp7sync_tag_ids = $this->resolve_product_tag_ids( $erp7sync_tag_names );
				if ( ! is_wp_error( $erp7sync_tag_ids ) ) {
					if ( $erp7sync_tag_sync ) {
						$erp7sync_command = array( array( 6, 0, array_map( 'intval', $erp7sync_tag_ids ) ) );
					} else {
						$erp7sync_command = array();
						foreach ( $erp7sync_tag_ids as $erp7sync_tag_id ) {
							$erp7sync_command[] = array( 4, (int) $erp7sync_tag_id );
						}
					}
					if ( ! empty( $erp7sync_command ) ) {
						$product_data['custom_fields'][ erp7sync_odoo_product_tag_field() ] = $erp7sync_command;
					}
				}
			}
		}

		// Field mapping rules (Settings → Field mapping). Template rules go under
		// custom_fields, which the connector writes onto product.template; a
		// simple product's variant rules go under variant_custom_fields, written
		// onto its product.product. Added last and only for keys the core payload
		// does not already own, so a mapping cannot silently overwrite name, sku,
		// price or stock.
		if ( function_exists( 'erp7sync_fm_export_fields' ) ) {
			$erp7sync_custom = array_diff_key(
				erp7sync_fm_export_fields( $product, 'product.template', 'product' ),
				array_flip( array_keys( $product_data ) )
			);
			if ( ! empty( $erp7sync_custom ) ) {
				// Merge, never replace: the tag block above may already have put
				// product_tag_ids here, and assigning would have thrown it away.
				$product_data['custom_fields'] = array_merge(
					isset( $product_data['custom_fields'] ) && is_array( $product_data['custom_fields'] ) ? $product_data['custom_fields'] : array(),
					$erp7sync_custom
				);
			}
			// Fields to send only when Odoo creates the template. They stay in
			// custom_fields, because only the writer knows whether it is creating:
			// the list beside them says which to leave out of an update. A
			// connector that predates the list writes them every time, as before.
			$erp7sync_create_only = array_values( array_intersect( erp7sync_fm_create_only_keys( 'product.template', 'product' ), array_keys( $erp7sync_custom ) ) );
			if ( ! empty( $erp7sync_create_only ) ) {
				$product_data['custom_fields_create_only'] = $erp7sync_create_only;
			}
			if ( ! $product->is_type( 'variable' ) ) {
				$erp7sync_variant_custom = erp7sync_fm_export_fields( $product, 'product.product', 'product' );
				if ( ! empty( $erp7sync_variant_custom ) ) {
					$product_data['variant_custom_fields'] = $erp7sync_variant_custom;
					$erp7sync_create_only                  = array_values( array_intersect( erp7sync_fm_create_only_keys( 'product.product', 'product' ), array_keys( $erp7sync_variant_custom ) ) );
					if ( ! empty( $erp7sync_create_only ) ) {
						$product_data['variant_custom_fields_create_only'] = $erp7sync_create_only;
					}
				}
			}
		}

		return $product_data;
	}

	/**
	 * Prepare variations data for variable product.
	 *
	 * @param WC_Product_Variable $product Variable product.
	 * @return array Variations data.
	 */
	protected function prepare_variations_data( $product ) {
		if ( ! is_a( $product, 'WC_Product_Variable' ) ) {
			return array();
		}

		// Read once, not per variation: these are the same two settings the
		// simple-product payload consults, and until now this path consulted
		// neither.
		$erp7sync_export_variation_price = 'yes' === erp7sync_get_setting( 'product_export_price', 'yes' );
		$erp7sync_export_variation_stock = 'yes' === erp7sync_get_setting( 'product_export_stock', 'yes' );

		$variations = array();
		$children = $product->get_children();

		if ( empty( $children ) ) {
			$this->logger->warning(
				sprintf(
					/* translators: 1: product name, 2: WC product ID */
					__(
						'Variable product "%1$s" (ID: %2$d) has no variation rows in WooCommerce — only attribute options exist. Open the product → Variations → create variations (e.g. "Generate variations from all attributes") so each combination exists as a variation with its own SKU. Until then, bulk-sync will send an empty "variations" array.',
						'erp7-solutions-sync-for-odoo-and-woocommerce'
					),
					$product->get_name(),
					$product->get_id()
				),
				'product'
			);
		}

		foreach ( $children as $variation_id ) {
			$variation = wc_get_product( $variation_id );

			if ( ! $variation || ! is_a( $variation, 'WC_Product_Variation' ) ) {
				continue;
			}

			// Each variation must have a unique SKU (Odoo default_code). Allow filter to supply or normalize SKU.
			$variation_sku = $variation->get_sku();
			$variation_sku = is_string( $variation_sku ) ? trim( $variation_sku ) : '';
			$variation_sku = apply_filters( 'erp7sync_variation_sku_for_export', $variation_sku, $variation, $product );
			$variation_sku = is_string( $variation_sku ) ? trim( $variation_sku ) : '';

			$parent_sku = $product->get_sku();
			$parent_sku = is_string( $parent_sku ) ? trim( $parent_sku ) : '';

			if ( $variation_sku === '' ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Variation "%s" (ID: %d) of product "%s" (ID: %d) has no SKU. Skipping from export. Add a unique SKU on each variation.' ),
						$variation->get_name(),
						$variation_id,
						$product->get_name(),
						$product->get_id()
					),
					'product'
				);
				continue;
			}

			// Only treat "same as parent" as invalid when the parent actually has a SKU.
			if ( $parent_sku !== '' && $variation_sku === $parent_sku ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Variation "%s" (ID: %d) of product "%s" (ID: %d) has the same SKU as the parent. Skipping from export.' ),
						$variation->get_name(),
						$variation_id,
						$product->get_name(),
						$product->get_id()
					),
					'product'
				);
				continue;
			}

			// Get variation attributes.
			$variation_attributes = array();
			$attributes = $variation->get_attributes();

			foreach ( $attributes as $attr_name => $attr_value ) {
				// Remove 'pa_' prefix if present.
				$clean_attr_name = str_replace( 'pa_', '', $attr_name );
				$variation_attributes[ $clean_attr_name ] = $attr_value;
			}

			$variation_stock = $variation->get_stock_quantity();
			if ( empty( $variation_stock ) ) {
				$variation_stock = 0;
			}

			// CRITICAL: Get variation's own price - MUST read from variation's meta, NOT parent product
			// This ensures each WC variation's price is correctly synced to its corresponding Odoo variant
			$variation_regular_price = get_post_meta( $variation_id, '_regular_price', true );
			$variation_sale_price = get_post_meta( $variation_id, '_sale_price', true );
			
			// If meta is empty, try get_regular_price() as fallback (but log it as a warning)
			if ( empty( $variation_regular_price ) || $variation_regular_price === '' ) {
				$variation_regular_price = $variation->get_regular_price();
				if ( ! empty( $variation_regular_price ) && $variation_regular_price !== '' ) {
					$this->logger->warning( 
						sprintf( 
							erp7sync_log_text( 'Variation %d (SKU: %s) has no _regular_price meta, falling back to get_regular_price() = %s' ), 
							$variation_id, 
							$variation_sku,
							$variation_regular_price
						), 
						'product' 
					);
				} else {
					// If still empty, log error - this variation has no price set
					$this->logger->error( 
						sprintf( 
							erp7sync_log_text( 'Variation %d (SKU: %s) has NO price set - neither _regular_price meta nor get_regular_price() returned a value' ), 
							$variation_id, 
							$variation_sku
						), 
						'product' 
					);
				}
			} else {
				// Log successful price retrieval for debugging
				$this->logger->debug( 
					sprintf( 
						'Variation %d (SKU: %s) price fetched from _regular_price meta = %s', 
						$variation_id, 
						$variation_sku,
						$variation_regular_price
					), 
					'product' 
				);
			}
			
			// If sale price meta is empty, try get_sale_price() as fallback
			if ( empty( $variation_sale_price ) || $variation_sale_price === '' ) {
				$variation_sale_price = $variation->get_sale_price();
			}

			// Format price for Odoo (ensure it's a float with 2 decimal places)
			$formatted_price = erp7sync_format_price( $variation_regular_price );
			$formatted_sale_price = erp7sync_format_price( $variation_sale_price );
			
			// Export Price and Export Stock apply here too.
			//
			// They did not: this path never read either setting, so a store that
			// had turned Export Price off kept sending variation prices while
			// its simple products withheld theirs. The settings quietly meant
			// "simple products only", which is not what they say.
			//
			// Omitted rather than zeroed. The variant write treats a missing
			// price as "leave Odoo's alone", and the stock write is gated on
			// manage_stock, so dropping the keys is what "do not export this"
			// has to mean.
			$variation_data = array(
				'woo_id' => $variation_id,
				'sku' => sanitize_text_field( $variation_sku ),
			);
			if ( $erp7sync_export_variation_price ) {
				// A size with no price in the shop is sent without one, not at 0.
				if ( '' !== (string) $variation_regular_price || '' !== (string) $variation_sale_price ) {
					$variation_data['price']      = $formatted_price;
					$variation_data['sale_price'] = $formatted_sale_price;
				}
			}
			if ( $erp7sync_export_variation_stock ) {
				$variation_data['stock_quantity'] = absint( $variation_stock );
				$variation_data['manage_stock']   = $variation->get_manage_stock() ? true : false;
			}
			$variation_data += array(
				'attributes' => $variation_attributes,
				'image_id' => $variation->get_image_id(),
			);
			
			// Log the price being synced for debugging - explicitly show WC variation → Odoo variant mapping
			if ( isset( $variation_data['price'] ) ) {
				$this->logger->info( 
					sprintf( 
						erp7sync_log_text( '[Price Fetch] WC Variation %d (SKU: %s): Regular price = %s (raw: %s) → Formatted for Odoo = %.2f' ), 
						$variation_id, 
						$variation_sku,
						$variation_regular_price,
						$variation_regular_price,
						$formatted_price
					), 
					'product' 
				);
				$this->logger->debug( 
					sprintf( 
						'Variation %d (SKU: %s) - Regular Price: %s, Sale Price: %s', 
						$variation_id, 
						$variation_sku,
						$variation_data['price'],
						$variation_data['sale_price']
					), 
					'product' 
				);
			}

			// Get Odoo variation ID if synced before.
			$odoo_variation_id = get_post_meta( $variation_id, '_odoo_variation_id', true );
			if ( $odoo_variation_id ) {
				$variation_data['odoo_variation_id'] = absint( $odoo_variation_id );
			}

			// Field mapping rules for this variation, written onto its product.product.
			if ( function_exists( 'erp7sync_fm_export_fields' ) ) {
				$erp7sync_variation_custom = erp7sync_fm_export_fields( $variation, 'product.product', 'variation' );
				if ( ! empty( $erp7sync_variation_custom ) ) {
					$variation_data['custom_fields'] = $erp7sync_variation_custom;
					// As for the template: named, and left out by whoever writes an existing variant.
					$erp7sync_create_only = array_values( array_intersect( erp7sync_fm_create_only_keys( 'product.product', 'variation' ), array_keys( $erp7sync_variation_custom ) ) );
					if ( ! empty( $erp7sync_create_only ) ) {
						$variation_data['custom_fields_create_only'] = $erp7sync_create_only;
					}
				}
			}

			$variations[] = $variation_data;
		}

		// If all variations were skipped, log warning.
		if ( empty( $variations ) && ! empty( $children ) ) {
			$this->logger->warning(
				sprintf(
					/* translators: 1: product name, 2: product ID, 3: number of variation rows */
					__(
						'All %3$d variation row(s) of variable product "%1$s" (ID: %2$d) were skipped (missing or duplicate SKU). Fix SKUs on each variation or use filter erp7sync_variation_sku_for_export.',
						'erp7-solutions-sync-for-odoo-and-woocommerce'
					),
					$product->get_name(),
					$product->get_id(),
					count( $children )
				),
				'product'
			);
		}

		return $variations;
	}

	/**
	 * Prepare attributes data for variable product
	 *
	 * @param WC_Product_Variable $product Variable product.
	 * @return array Attributes data
	 */
	protected function prepare_attributes_data( $product ) {
		if ( ! is_a( $product, 'WC_Product_Variable' ) ) {
			return array();
		}

		$attributes_data = array();
		$attributes = $product->get_attributes();

		foreach ( $attributes as $attribute ) {
			if ( ! $attribute->get_variation() ) {
				continue; // Skip non-variation attributes.
			}

			$attribute_name = $attribute->get_name();
			$clean_name = str_replace( 'pa_', '', $attribute_name );

			$term_names = array();

			if ( ! $attribute->is_taxonomy() ) {
				// A custom attribute (typed on the product rather than set up under
				// Products > Attributes) keeps its values as plain text in the
				// options. They used to be read as term ids here, found nothing, and
				// the attribute was dropped: Odoo got a template with no attribute
				// lines, so not one variation could be matched to a variant.
				foreach ( (array) $attribute->get_options() as $option ) {
					$option = trim( (string) $option );
					if ( '' !== $option ) {
						$term_names[] = $option;
					}
				}
			} else {
				$terms = $attribute->get_terms();
				if ( ! empty( $terms ) ) {
					foreach ( $terms as $term ) {
						$term_names[] = $term->name;
					}
				} else {
					// Get terms from options if terms not loaded (taxonomy attribute).
					$options = $attribute->get_options();
					if ( ! empty( $options ) ) {
						foreach ( $options as $option_id ) {
							$term = get_term( $option_id );
							if ( $term && ! is_wp_error( $term ) ) {
								$term_names[] = $term->name;
							}
						}
					}
				}
			}

			// Fallback: collect unique values from variations (e.g. custom/non-taxonomy attributes).
			if ( empty( $term_names ) ) {
				$term_names = $this->get_attribute_options_from_variations( $product, $attribute_name, $clean_name );
			}

			$attributes_data[] = array(
				'name' => sanitize_text_field( $clean_name ),
				'slug' => sanitize_text_field( $attribute_name ),
				'options' => array_map( 'sanitize_text_field', array_values( array_unique( $term_names ) ) ),
			);
		}

		return $attributes_data;
	}

	/**
	 * Get unique attribute option values from variable product variations.
	 * Used when product attribute has no terms (e.g. custom/non-taxonomy variation attributes).
	 *
	 * @param WC_Product_Variable $product       Variable product.
	 * @param string              $attribute_name Attribute name (e.g. pa_size or size).
	 * @param string              $clean_name    Attribute name without pa_ prefix.
	 * @return array List of unique option values (slugs or names).
	 */
	protected function get_attribute_options_from_variations( $product, $attribute_name, $clean_name ) {
		$values = array();
		$children = $product->get_children();
		// A variation stores a custom attribute under its sanitized name ("zz-size"),
		// not the label the product shows ("ZZ Size"), so try that too.
		$slug          = sanitize_title( $attribute_name );
		$possible_keys = array_unique( array( $attribute_name, $clean_name, $slug, 'pa_' . $clean_name, 'attribute_' . $attribute_name, 'attribute_' . $clean_name, 'attribute_' . $slug ) );

		foreach ( $children as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! is_a( $variation, 'WC_Product_Variation' ) ) {
				continue;
			}
			$attrs = $variation->get_attributes();
			foreach ( $possible_keys as $key ) {
				if ( isset( $attrs[ $key ] ) && $attrs[ $key ] !== '' ) {
					$values[] = $attrs[ $key ];
					break;
				}
			}
		}

		return array_values( array_unique( array_filter( $values ) ) );
	}

	/**
	 * Prepare customer data for API sync.
	 *
	 * @param WC_Customer $customer Customer object.
	 * @return array Customer data array.
	 * @throws Exception If customer is invalid.
	 */
	protected function prepare_customer_data( $customer ) {
		if ( ! is_a( $customer, 'WC_Customer' ) ) {
			throw new Exception( esc_html__( 'Invalid customer object', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$customer_id = $customer->get_id();
		if ( ! $customer_id ) {
			throw new Exception( esc_html__( 'Customer ID is missing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Validate email.
		$email = $customer->get_email();
		if ( empty( $email ) || ! is_email( $email ) ) {
			/*
			 * Translators: %d: Customer ID.
			 */
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.Security.EscapeOutput.OutputNotEscaped -- Exception message, not output
			// phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Translator comment in block above
			throw new Exception( esc_html( sprintf( __( 'Customer %d has invalid or missing email', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $customer_id ) ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Translator comment in block above
		}

		$customer_data = array(
			'woo_id' => $customer_id,
			'email' => sanitize_email( $email ),
			'first_name' => sanitize_text_field( $customer->get_first_name() ),
			'last_name' => sanitize_text_field( $customer->get_last_name() ),
			'phone' => sanitize_text_field( $customer->get_billing_phone() ),
			// Same fallback for the customer export itself: without it, a
			// customer who has no real email is created again on every sync.
			'match_customer_by_phone' => function_exists( 'erp7sync_customer_match_by_phone' ) && erp7sync_customer_match_by_phone(),
			'company' => sanitize_text_field( $customer->get_billing_company() ),
			'address' => array(
				'street' => sanitize_text_field( $customer->get_billing_address_1() ),
				'street2' => sanitize_text_field( $customer->get_billing_address_2() ),
				'city' => sanitize_text_field( $customer->get_billing_city() ),
				'state' => sanitize_text_field( $customer->get_billing_state() ),
				'zip' => sanitize_text_field( $customer->get_billing_postcode() ),
				'country' => sanitize_text_field( $customer->get_billing_country() ),
			),
			'shipping' => array(
				'street' => sanitize_text_field( $customer->get_shipping_address_1() ),
				'street2' => sanitize_text_field( $customer->get_shipping_address_2() ),
				'city' => sanitize_text_field( $customer->get_shipping_city() ),
				'state' => sanitize_text_field( $customer->get_shipping_state() ),
				'zip' => sanitize_text_field( $customer->get_shipping_postcode() ),
				'country' => sanitize_text_field( $customer->get_shipping_country() ),
			),
		);

		// Custom customer field mapping, carried in its own key so the transport
		// can hand it to res.partner without it colliding with the structured
		// address blocks above.
		if ( function_exists( 'erp7sync_get_field_map_for' ) ) {
			$erp7sync_reserved = array_keys( $customer_data );
			$erp7sync_custom   = array();

			foreach ( erp7sync_get_field_map_for( 'customer', 'export' ) as $erp7sync_row ) {
				$erp7sync_odoo_field = (string) ( $erp7sync_row['odoo'] ?? '' );
				if ( '' === $erp7sync_odoo_field || in_array( $erp7sync_odoo_field, $erp7sync_reserved, true ) ) {
					continue;
				}

				$erp7sync_value = erp7sync_read_mapped_value(
					'customer',
					$customer_id,
					(string) ( $erp7sync_row['wc'] ?? '' ),
					(string) ( $erp7sync_row['source'] ?? 'meta' )
				);

				// null means the store has nothing for this field; sending it
				// would blank whatever Odoo already holds.
				if ( null === $erp7sync_value ) {
					continue;
				}
				$erp7sync_custom[ $erp7sync_odoo_field ] = $erp7sync_value;
			}

			if ( ! empty( $erp7sync_custom ) ) {
				$customer_data['custom_fields'] = $erp7sync_custom;
			}
		}

		// Field mapping rules, the same engine products use. Merged into the
		// same key, after the older card's rows and never over a structured
		// address field this method already computed.
		if ( function_exists( 'erp7sync_fm_export_fields' ) && class_exists( 'WC_Customer' ) ) {
			try {
				$erp7sync_fm_customer = new WC_Customer( (int) $customer_id );
			} catch ( Exception $e ) {
				$erp7sync_fm_customer = null;
			}
			if ( $erp7sync_fm_customer && $erp7sync_fm_customer->get_id() ) {
				$erp7sync_fm_fields = array_diff_key(
					erp7sync_fm_export_fields( $erp7sync_fm_customer, 'res.partner', 'customer' ),
					array_flip( array_keys( $customer_data ) )
				);
				if ( ! empty( $erp7sync_fm_fields ) ) {
					$customer_data['custom_fields'] = array_merge(
						isset( $customer_data['custom_fields'] ) && is_array( $customer_data['custom_fields'] ) ? $customer_data['custom_fields'] : array(),
						$erp7sync_fm_fields
					);
					// Left out when the contact is already in Odoo; see the contact write.
					$erp7sync_create_only = array_values( array_intersect( erp7sync_fm_create_only_keys( 'res.partner', 'customer' ), array_keys( $erp7sync_fm_fields ) ) );
					if ( ! empty( $erp7sync_create_only ) ) {
						$customer_data['custom_fields_create_only'] = $erp7sync_create_only;
					}
				}
			}
		}

		return $customer_data;
	}

	/**
	 * Prepare order data for API sync.
	 *
	 * @param WC_Order $order Order object.
	 * @return array Order data array.
	 * @throws Exception If order is invalid.
	 */
	protected function prepare_order_data( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			throw new Exception( esc_html__( 'Invalid order object', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$order_id = $order->get_id();
		if ( ! $order_id ) {
			throw new Exception( esc_html__( 'Order ID is missing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Both queued export paths build their payload here, so this is the last
		// place an order from Odoo can be stopped from going back as a duplicate.
		if ( function_exists( 'erp7sync_order_export_blocked_reason' ) ) {
			$erp7sync_blocked = erp7sync_order_export_blocked_reason( $order );
			if ( '' !== $erp7sync_blocked ) {
				/* translators: %s: why the order is not exported */
				throw new Exception( esc_html( sprintf( __( 'Not exported: %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_blocked ) ) );
			}
		}

		// Validate + choose emails for payload.
		// - billing.email must stay aligned with WooCommerce billing details (address/name/etc).
		// - customer_email may be overridden when mapping to a single Odoo customer is enabled.
		$billing_email  = $order->get_billing_email();
		$customer_email = $billing_email;

		// If the active backend supports mapping orders to a single Odoo customer,
		// override only the outgoing `customer_email` (top-level field) for /orders/sync.
		if ( method_exists( $this, 'get_mapped_customer_email' ) ) {
			$mapped_email = $this->get_mapped_customer_email( $order );
			if ( ! empty( $mapped_email ) && is_email( $mapped_email ) ) {
				$customer_email = $mapped_email;
			}
		}

		// Export requires a valid customer_email for Odoo mapping.
		// (billing.email may be empty/invalid; we still pass it through as-is.)
		// A store may let orders without one go by their phone number instead.
		$by_phone_only = erp7sync_order_goes_by_phone( $order, $customer_email );
		if ( $by_phone_only ) {
			$billing_email  = '';
			$customer_email = '';
		} elseif ( empty( $customer_email ) || ! is_email( $customer_email ) ) {
			throw new Exception( esc_html( erp7sync_order_no_customer_message( $order_id ) ) );
		}

		$line_items = array();
		$all_items = $order->get_items();
		$total_items_count = count( $all_items );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d has %d total items to process' ), $order_id, $total_items_count ), 'api' );

		foreach ( $all_items as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Skipping non-product item (type: %s)' ), $order_id, get_class( $item ) ), 'api' );
				continue;
			}

			$product = $item->get_product();
			$quantity = $item->get_quantity();
			$woo_product_id = absint( $item->get_product_id() );
			$woo_variation_id = absint( $item->get_variation_id() );
			$item_name = $item->get_name();
			// A product sold in another language is a WPML or Polylang copy,
			// which carries no Odoo ids; the line is the original product.
			if ( function_exists( 'erp7sync_ml_order_item_source' ) ) {
				list( $woo_product_id, $woo_variation_id, $product ) = erp7sync_ml_order_item_source( $woo_product_id, $woo_variation_id, $product );
			}
			
			// Try to get SKU from product first, then from item meta, then from deleted product meta.
			$item_sku = '';
			if ( $product ) {
				$item_sku = $product->get_sku();
			} else {
				// Try item meta.
				$item_sku = $item->get_meta( '_sku' );
				// If still empty, try deleted product meta.
				if ( empty( $item_sku ) && $woo_product_id > 0 ) {
					$item_sku = get_post_meta( $woo_product_id, '_sku', true );
				}
			}
			
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Processing item "%s" (product_id: %d, variation_id: %d, quantity: %s, SKU: %s)' ), $order_id, $item_name, $woo_product_id, $woo_variation_id, $quantity, $item_sku ? $item_sku : 'N/A' ), 'api' );

			// Check quantity first - skip if invalid.
			if ( $quantity <= 0 ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" has invalid quantity (%s), skipping' ), $order_id, $item_name, $quantity ), 'api' );
				continue;
			}

			// If product not found in WooCommerce, try to find it in Odoo by SKU or stored Odoo ID.
			if ( ! $product ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Product not found in WooCommerce (product_id: %d). Attempting to find in Odoo...' ), $order_id, $item_name, $woo_product_id ), 'api' );
				
				// Try to get SKU from item if available.
				if ( empty( $item_sku ) ) {
					// Try to get SKU from deleted product meta if available.
					$item_sku = get_post_meta( $woo_product_id, '_sku', true );
				}
				
				// Try to get stored Odoo ID from order item meta or product meta.
				//
				// The ORDER ITEM comes first, because it is the only copy that
				// survives the product being deleted — and a deleted product is
				// precisely why we are in this branch. Order import writes these
				// ids onto every line it creates, so an order whose products were
				// removed (a catalogue rebuild, say) still knows what it sold.
				// Reading them from the product post instead meant every line was
				// skipped and the export failed with "no valid line items" for
				// orders that were perfectly exportable.
				$stored_odoo_id         = $item->get_meta( '_erp7sync_product_id', true );
				$stored_odoo_variant_id = $item->get_meta( '_erp7sync_variation_id', true );

				if ( empty( $stored_odoo_id ) ) {
					$stored_odoo_id = erp7sync_get_order_meta( $order, '_odoo_product_id_' . $woo_product_id, true );
				}
				if ( empty( $stored_odoo_id ) ) {
					$stored_odoo_id = function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $woo_product_id, '_erp7sync_product_id', true ) : get_post_meta( $woo_product_id, '_erp7sync_product_id', true );
				}
				if ( empty( $stored_odoo_variant_id ) ) {
					$stored_odoo_variant_id = function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $woo_product_id, '_erp7sync_variation_id', true ) : get_post_meta( $woo_product_id, '_erp7sync_variation_id', true );
				}
				
				// Try to find product in Odoo by SKU or stored Odoo ID.
				$odoo_product_id = null;
				if ( ! empty( $item_sku ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Searching for product in Odoo by SKU "%s"...' ), $order_id, $item_sku ), 'api' );
					if ( method_exists( $this, 'find_product_in_odoo_by_sku' ) ) {
						$odoo_product_id = $this->find_product_in_odoo_by_sku( $item_sku );
						if ( $odoo_product_id && $odoo_product_id > 0 ) {
							$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: ✓ Found product in Odoo by SKU "%s" (Odoo ID: %d)' ), $order_id, $item_sku, $odoo_product_id ), 'api' );
						} else {
							$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: ✗ Product not found in Odoo by SKU "%s" (returned: %s)' ), $order_id, $item_sku, wp_json_encode( $odoo_product_id ) ), 'api' );
						}
					} else {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: find_product_in_odoo_by_sku method not available in API backend' ), $order_id ), 'api' );
					}
				} else {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: No SKU available to search in Odoo (item_sku: %s)' ), $order_id, wp_json_encode( $item_sku ) ), 'api' );
				}
				
				// If not found by SKU, try stored Odoo ID.
				if ( ( ! $odoo_product_id || $odoo_product_id <= 0 ) && ! empty( $stored_odoo_variant_id ) ) {
					$odoo_product_id = absint( $stored_odoo_variant_id );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using stored Odoo variant ID: %d' ), $order_id, $odoo_product_id ), 'api' );
				} elseif ( ( ! $odoo_product_id || $odoo_product_id <= 0 ) && ! empty( $stored_odoo_id ) ) {
					$odoo_product_id = absint( $stored_odoo_id );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using stored Odoo template ID: %d' ), $order_id, $odoo_product_id ), 'api' );
				}
				
				// If found in Odoo, use it. Otherwise skip.
				if ( ! $odoo_product_id || $odoo_product_id <= 0 ) {
					$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Product not found in WooCommerce and could not be located in Odoo (SKU: %s, Stored Odoo ID: %s, Stored Variant ID: %s). Skipping item.' ), $order_id, $item_name, $item_sku ? $item_sku : 'N/A', $stored_odoo_id ? $stored_odoo_id : 'N/A', $stored_odoo_variant_id ? $stored_odoo_variant_id : 'N/A' ), 'api' );
					continue;
				}
				
				// Use Odoo product ID directly since WooCommerce product is missing.
				$product_id_for_odoo = $odoo_product_id;
				$odoo_template_id = $stored_odoo_id ? absint( $stored_odoo_id ) : 0;
				$odoo_variant_id = $stored_odoo_variant_id ? absint( $stored_odoo_variant_id ) : 0;
				
				// Create a minimal product data structure for the line item.
				$parent_name = $item_name;
				$variation_attributes = array();
				$all_parent_attributes = array();
				$product_regular_price = (float) $item->get_total() / max( 1, absint( $quantity ) ); // Use order line price.
				$item_sku_final = $item_sku ? $item_sku : '';
				
				// Add line item with Odoo product ID.
				$line_items[] = array(
					'product_id' => $product_id_for_odoo,
					'product_template_id' => $odoo_template_id,
					'odoo_variant_id' => $odoo_variant_id,
					'woo_product_id' => $woo_product_id,
					'woo_variation_id' => $woo_variation_id,
					'variation_id' => $woo_variation_id,
					'parent_id' => null,
					'parent_name' => $parent_name,
					'variation_attributes' => $variation_attributes,
					'all_parent_attributes' => $all_parent_attributes,
					'name' => sanitize_text_field( $item_name ),
					'sku' => sanitize_text_field( $item_sku_final ),
					'quantity' => absint( $quantity ),
					'price' => erp7sync_format_price( (float) $item->get_total() / max( 1, absint( $quantity ) ) ),
					// The line's own price before any coupon. With the coupon sent as
					// its own line, the connector prices the product line at this.
					'price_before_discount' => erp7sync_format_price( (float) $item->get_subtotal() / max( 1, absint( $quantity ) ) ),
					'regular_price' => erp7sync_format_price( $product_regular_price ),
					'stock_quantity' => 0, // Unknown since product doesn't exist in WC.
					'total' => erp7sync_format_price( $item->get_total() ),
				) + erp7sync_order_line_tax_field( $item )
					+ erp7sync_order_item_prices_with_tax( $item, $quantity );
				
				continue; // Skip the rest of the loop since we've added the item.
			}

			$odoo_template_id = $woo_product_id ? absint( function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $woo_product_id, '_erp7sync_product_id', true ) : get_post_meta( $woo_product_id, '_erp7sync_product_id', true ) ) : 0;
			$odoo_variant_id = 0;

			if ( $product && $product->is_type( 'variation' ) ) {
				$odoo_variant_id = absint( function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $product->get_id(), '_erp7sync_variation_id', true ) : get_post_meta( $product->get_id(), '_erp7sync_variation_id', true ) );

				// Prefer template mapping from parent for variants.
				$parent_id = $product->get_parent_id();
				if ( $parent_id ) {
					$parent_template_id = absint( function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $parent_id, '_erp7sync_product_id', true ) : get_post_meta( $parent_id, '_erp7sync_product_id', true ) );
					if ( $parent_template_id ) {
						$odoo_template_id = $parent_template_id;
					}
				}
			} else {
				// Some simple products also store _odoo_variation_id as product.product id.
				$odoo_variant_id = $woo_product_id ? absint( function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $woo_product_id, '_erp7sync_variation_id', true ) : get_post_meta( $woo_product_id, '_erp7sync_variation_id', true ) ) : 0;
			}

			// 0, not the WooCommerce id. product_id is read by the connector as an
			// ODOO product.product id, so a product this store has never synced
			// travelled as, say, 125750 — a WooCommerce post id — and Odoo answered
			// "Record does not exist or has been deleted. (Record: product.product
			// (125750,))", failing the whole order. 0 means "no Odoo id known": the
			// connector then finds the product by SKU, or creates it.
			$product_id_for_odoo = 0;
			if ( $odoo_variant_id ) {
				$product_id_for_odoo = $odoo_variant_id;
			} elseif ( $odoo_template_id ) {
				$product_id_for_odoo = $odoo_template_id;
			}

			// Quantity check already done above for missing products, but check again here for existing products.
			if ( $quantity <= 0 ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" has invalid quantity (%s), skipping' ), $order_id, $item_name, $quantity ), 'api' );
				continue;
			}

			// Get parent product name and attributes for variations.
			$parent_name = '';
			$variation_attributes = array();
			$all_parent_attributes = array(); // All attributes from parent product (for proper variant creation).

			if ( $product && $product->is_type( 'variation' ) && is_a( $product, 'WC_Product_Variation' ) ) {
				$parent_product = wc_get_product( $product->get_parent_id() );
				if ( $parent_product && is_a( $parent_product, 'WC_Product_Variable' ) ) {
					$parent_name = $parent_product->get_name();

					// Get this variation's specific attributes.
					$variation_attrs = $product->get_variation_attributes();
					foreach ( $variation_attrs as $attr_name => $attr_value ) {
						$variation_attributes[] = array(
							'name' => wc_attribute_label( str_replace( 'attribute_', '', $attr_name ) ),
							'value' => $attr_value,
							'slug' => $attr_name,
						);
					}

					// Get ALL attributes from parent product (needed for proper variant creation).
					$parent_attrs = $parent_product->get_attributes();
					foreach ( $parent_attrs as $attr ) {
						if ( $attr->get_variation() ) {
							$attr_name = wc_attribute_label( $attr->get_name() );
							$attr_options = $attr->get_options();
							$all_parent_attributes[] = array(
								'name' => $attr_name,
								'values' => $attr_options, // All possible values for this attribute.
								'slug' => $attr->get_name(),
							);
						}
					}
				}
			}

			// Get product's regular price (not order line price) for variant creation.
			$product_regular_price = 0;
			if ( $product ) {
				// For variations, get the variation's regular price.
				// For simple products, get the product's regular price.
				$product_regular_price = $product->get_regular_price();
				if ( empty( $product_regular_price ) || '' === $product_regular_price ) {
					// Fallback to current price if regular price not set.
					$product_regular_price = $product->get_price();
				}
			}

			$line_items[] = array(
				'product_id' => $product_id_for_odoo,
				'product_template_id' => $odoo_template_id,
				'odoo_variant_id' => $odoo_variant_id,
				'woo_product_id' => $woo_product_id,
				'woo_variation_id' => $woo_variation_id,
				'variation_id' => $woo_variation_id, // For connector server.
				'parent_id' => $product && $product->is_type( 'variation' ) ? $product->get_parent_id() : null, // For connector server.
				'parent_name' => $parent_name, // For connector server.
				'variation_attributes' => $variation_attributes, // For connector server - this variation's specific attributes.
				'all_parent_attributes' => $all_parent_attributes, // For connector server - all attributes from parent (for proper variant creation).
				'name' => sanitize_text_field( $item->get_name() ),
				'sku' => $product ? sanitize_text_field( $product->get_sku() ) : '',
				'quantity' => absint( $quantity ),
				'price' => erp7sync_format_price( (float) $item->get_total() / max( 1, absint( $quantity ) ) ), // Order line price (for order line creation).
				// Before any coupon, and including a sale price: what the customer
				// was charged for the line ahead of the discount line below. The
				// product's catalogue regular_price is not that — it ignores a sale
				// price and moves whenever the product is repriced.
				'price_before_discount' => erp7sync_format_price( (float) $item->get_subtotal() / max( 1, absint( $quantity ) ) ),
				'regular_price' => erp7sync_format_price( $product_regular_price ), // Product's regular price (for variant creation).
				'stock_quantity' => absint( $product ? $product->get_stock_quantity() : 0 ), // Stock quantity for variant creation.
				'total' => erp7sync_format_price( $item->get_total() ),
			) + erp7sync_order_line_tax_field( $item )
				// The same prices with tax, for a line whose Odoo tax is included in price.
				+ erp7sync_order_item_prices_with_tax( $item, $quantity );
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Prepared %d valid line items out of %d total items' ), $order_id, count( $line_items ), $total_items_count ), 'api' );

		if ( empty( $line_items ) ) {
			/*
			 * Translators: %d: Order ID.
			 */
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.Security.EscapeOutput.OutputNotEscaped -- Exception message, not output
			// phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Translator comment in block above
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: No valid line items after processing. Total items: %d. All items were skipped.' ), $order_id, $total_items_count ), 'api' );
			throw new Exception( esc_html( sprintf( __( 'Order %d has no valid line items', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ) ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Translator comment in block above
		}

		// Get order date in proper format for Odoo.
		$order_date = $order->get_date_created();
		$date_order = $this->format_odoo_datetime( $order_date );

		// Debug helper: ensure no ISO or milliseconds slip through.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$this->logger->debug( '[ERP7 Sync] order ' . $order_id . ' date_order payload: ' . $date_order, 'api' );
		}

		// Get SKU mapping and customer export settings.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$sku_mapping = $unified_settings['sku_mapping'] ?? 'default_code';
		$customer_export_enabled = ( $unified_settings['customer_export_enabled'] ?? 'no' ) === 'yes';
		$customer_export_guest = ( $unified_settings['customer_export_guest'] ?? 'no' ) === 'yes';

		// Get all order settings.
		$order_use_wc_order_number = ( $unified_settings['order_use_wc_order_number'] ?? 'no' ) === 'yes';
		$order_wc_number_prefix = $unified_settings['order_wc_number_prefix'] ?? '';
		$order_wc_number_suffix = $unified_settings['order_wc_number_suffix'] ?? '';
		$order_export_invoice = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
		$order_invoice_create_for = $unified_settings['order_invoice_create_for'] ?? array();
		$order_mark_invoice_paid = ( $unified_settings['order_mark_invoice_paid'] ?? 'no' ) === 'yes';
		$order_invoice_paid_for_statuses = $unified_settings['order_invoice_paid_for_statuses'] ?? array();
		$order_invoice_in_payment_for_statuses = $unified_settings['order_invoice_in_payment_for_statuses'] ?? array();
		$order_auto_validate = ( $unified_settings['order_auto_validate'] ?? 'no' ) === 'yes';
		$order_auto_register_payment = ( $unified_settings['order_auto_register_payment'] ?? 'no' ) === 'yes';
		$order_auto_confirm_shipment = ( $unified_settings['order_auto_confirm_shipment'] ?? 'no' ) === 'yes';
		$order_force_invoice_date_to_order_date = ( $unified_settings['order_force_invoice_date_to_order_date'] ?? 'no' ) === 'yes';
		$order_creation_state = $unified_settings['order_creation_state'] ?? 'quotation';
		$order_sync_tax_included = ( $unified_settings['order_sync_tax_included'] ?? 'no' ) === 'yes';
		$default_tax_id = absint( $unified_settings['default_tax'] ?? 0 );
		$shipping_tax_id = absint( $unified_settings['shipping_tax'] ?? 0 );
		$order_sync_payment_method_as_line = ( $unified_settings['order_sync_payment_method_as_line'] ?? 'no' ) === 'yes';
		$order_default_discount_product = $unified_settings['order_default_discount_product'] ?? '';
		$order_map_discount_to_product_line = ( $unified_settings['order_map_discount_to_product_line'] ?? 'no' ) === 'yes';
		// If a default discount product mapping is configured, we always send the discount as a separate
		// `is_discount` line item (like shipping). In that mode, we must disable
		// `map_discount_to_product_line` to avoid double-discounting (percent + line item).
		$order_map_discount_to_product_line_effective = $order_map_discount_to_product_line;
		if ( ! empty( $order_default_discount_product ) ) {
			$order_map_discount_to_product_line_effective = false;
		}
		$order_default_shipping_product = $unified_settings['order_default_shipping_product'] ?? '';
		$order_map_to_single_customer = ( $unified_settings['order_map_to_single_customer'] ?? 'no' ) === 'yes';
		$order_map_customer_by_tag = ( $unified_settings['order_map_customer_by_tag'] ?? 'no' ) === 'yes';
		$order_default_warehouse = $unified_settings['order_default_warehouse'] ?? '';
		$order_sales_team = $unified_settings['order_sales_team'] ?? '';

		// Format order number with prefix/suffix if enabled.
		$order_number = sanitize_text_field( $order->get_order_number() );
		if ( $order_use_wc_order_number ) {
			$order_number = $order_wc_number_prefix . $order_number . $order_wc_number_suffix;
		}

		// A day rather than a moment, so it is the day the order was placed in the
		// shop; $date_order is UTC, and near midnight that is another day.
		$invoice_date = $order_date instanceof WC_DateTime ? $order_date->date( 'Y-m-d H:i:s' ) : $date_order;

		// Add shipping as line item when order contains shipping lines (including free shipping).
		$shipping_total       = (float) $order->get_shipping_total();
		$has_shipping_details = false;
		$has_shipping_method   = false;
		$raw_shipping_method_name = '';
		$shipping_method_title    = '';
		if ( method_exists( $order, 'get_items' ) ) {
			$shipping_items       = $order->get_items( 'shipping' );
			$has_shipping_details = ! empty( $shipping_items );
		}
		if ( method_exists( $order, 'get_shipping_method' ) ) {
			$raw_shipping_method_name = (string) $order->get_shipping_method();
		}
		if ( method_exists( $order, 'get_shipping_method_title' ) ) {
			$shipping_method_title = (string) $order->get_shipping_method_title();
		}
		$has_shipping_method = ! empty( $raw_shipping_method_name ) || ! empty( $shipping_method_title );
		// Some Woo configurations return an empty value from get_shipping_method()
		// even when shipping exists, so also check get_shipping_methods() for a stronger signal.
		if ( ! $has_shipping_method && method_exists( $order, 'get_shipping_methods' ) ) {
			$shipping_methods = $order->get_shipping_methods();
			if ( ! empty( $shipping_methods ) && is_array( $shipping_methods ) ) {
				$has_shipping_method = true;
			}
		}
		if ( $has_shipping_details || $has_shipping_method ) {
			$line_items[] = array(
				'product_id' => 0, // May be resolved by connector server using default_shipping_product when provided.
				'product_template_id' => 0,
				'odoo_variant_id' => 0,
				'woo_product_id' => 0,
				'woo_variation_id' => 0,
				'variation_id' => 0,
				'parent_id' => null,
				'parent_name' => '',
				'variation_attributes' => array(),
				'all_parent_attributes' => array(),
				// Prefer method slug; fall back to title (common for free shipping).
				'name' => sanitize_text_field(
					! empty( $raw_shipping_method_name )
						? $raw_shipping_method_name
						: ( ! empty( $shipping_method_title ) ? $shipping_method_title : __( 'Shipping', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) )
				),
				'sku' => sanitize_text_field( $order_default_shipping_product ),
				'quantity' => 1,
				'price' => erp7sync_format_price( $shipping_total ),
				'regular_price' => erp7sync_format_price( $shipping_total ),
				'stock_quantity' => 0,
				'total' => erp7sync_format_price( $shipping_total ),
				'is_shipping' => true,
			) + ( null === erp7sync_order_shipping_tax_rates( $order ) ? array() : array( 'tax_rates' => erp7sync_order_shipping_tax_rates( $order ) ) )
				+ ( null === erp7sync_order_shipping_mapped_tax_ids( $order ) ? array() : array( 'odoo_tax_ids' => erp7sync_order_shipping_mapped_tax_ids( $order ) ) )
				+ erp7sync_line_prices_with_tax( $shipping_total, $order->get_shipping_tax(), $shipping_total, $order->get_shipping_tax(), 1 );
		}

		// The coupon as a line of its own, unless the store chose to take it off
		// the product lines instead. With no discount product named, the line
		// uses wc-discount, as the setting's help text says and as a direct
		// export always has: previously this path sent no line at all, and the
		// coupon reached Odoo only as cheaper product lines.
		$discount_total = abs( (float) $order->get_total_discount() );
		// One line per VAT rate, each carrying its rate, so the coupon takes the
		// tax down as it does in WooCommerce; a store without tax keeps one line.
		$erp7sync_discount_groups = $discount_total > 0 && ! $order_map_discount_to_product_line_effective && function_exists( 'erp7sync_order_discount_by_rate_with_tax' )
			? erp7sync_order_discount_by_rate_with_tax( $order )
			: null;
		if ( $erp7sync_discount_groups ) {
			foreach ( $erp7sync_discount_groups as $erp7sync_group ) {
				$line_items[] = array(
					'product_id' => 0,
					'product_template_id' => 0,
					'odoo_variant_id' => 0,
					'woo_product_id' => 0,
					'woo_variation_id' => 0,
					'variation_id' => 0,
					'parent_id' => null,
					'parent_name' => '',
					'variation_attributes' => array(),
					'all_parent_attributes' => array(),
					'name' => count( $erp7sync_discount_groups ) > 1 && $erp7sync_group['rates']
						/* translators: %s: VAT rate(s), e.g. 20% */
						? sprintf( __( 'Discount (%s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( ' + ', array_map( static function ( $r ) { return rtrim( rtrim( number_format( $r, 4, '.', '' ), '0' ), '.' ) . '%'; }, $erp7sync_group['rates'] ) ) )
						: __( 'Discount', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					'sku' => sanitize_text_field( '' !== $order_default_discount_product ? $order_default_discount_product : 'wc-discount' ),
					'quantity' => 1,
					'price' => erp7sync_format_price( -$erp7sync_group['amount'] ),
					'regular_price' => erp7sync_format_price( -$erp7sync_group['amount'] ),
					'stock_quantity' => 0,
					'total' => erp7sync_format_price( -$erp7sync_group['amount'] ),
					'is_discount' => true,
					'tax_rates' => $erp7sync_group['rates'],
				) + ( empty( $erp7sync_group['odoo_tax_ids'] ) ? array() : array( 'odoo_tax_ids' => $erp7sync_group['odoo_tax_ids'] ) )
					// What the coupon took off with tax, for an Odoo tax included in price.
					+ ( abs( $erp7sync_group['amount_incl_tax'] - $erp7sync_group['amount'] ) < 0.005 ? array() : array( 'price_incl_tax' => erp7sync_format_price( -$erp7sync_group['amount_incl_tax'] ) ) );
			}
		} elseif ( $discount_total > 0 && ! $order_map_discount_to_product_line_effective ) {
			$line_items[] = array(
				'product_id' => 0, // Will be resolved by connector server using default_discount_product.
				'product_template_id' => 0,
				'odoo_variant_id' => 0,
				'woo_product_id' => 0,
				'woo_variation_id' => 0,
				'variation_id' => 0,
				'parent_id' => null,
				'parent_name' => '',
				'variation_attributes' => array(),
				'all_parent_attributes' => array(),
				'name' => __( 'Discount', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				'sku' => sanitize_text_field( '' !== $order_default_discount_product ? $order_default_discount_product : 'wc-discount' ),
				'quantity' => 1,
				'price' => erp7sync_format_price( -$discount_total ), // Negative for discount.
				'regular_price' => erp7sync_format_price( -$discount_total ),
				'stock_quantity' => 0,
				'total' => erp7sync_format_price( -$discount_total ),
				'is_discount' => true,
			);
		}

		// Fee lines: WooCommerce "fee" items — handling, gift wrap, surcharges,
		// shipping protection and anything else a plugin adds at checkout.
		//
		// These reached Odoo only by the direct JSON-RPC export. This payload is
		// what checkout, status changes, the Export Orders button and the
		// schedule all send, and it carried product lines, shipping and the
		// coupon but never fees — so Odoo under-billed by the fee on every order
		// carrying one, silently. A reported order: 294.99 booked in Odoo
		// against the 302.36 the customer actually paid, the difference being
		// 7.37 of shipping protection.
		//
		// The SKU is the one the direct export already uses, so a store
		// exporting by both routes lands on a single Odoo product rather than
		// growing two of everything. The connector creates it as a service when
		// it is missing: a fee is not goods and must not collect stock moves.
		//
		// On unless the merchant turns it off. Most new settings default to the
		// old behaviour; this one cannot, because the old behaviour is a store
		// under-billing its own Odoo with nothing on any screen saying so.
		$erp7sync_export_fees = ( $unified_settings['order_export_fees'] ?? 'yes' ) === 'yes';
		if ( $erp7sync_export_fees && method_exists( $order, 'get_items' ) ) {
			foreach ( $order->get_items( 'fee' ) as $erp7sync_fee_item ) {
				$erp7sync_fee_total = round( (float) $erp7sync_fee_item->get_total(), 2 );

				// A fee of nothing is not worth a line in Odoo. A negative one is
				// a reduction the customer really received, and Odoo accepts it
				// as a negative price, so it is kept.
				if ( abs( $erp7sync_fee_total ) < 0.01 ) {
					continue;
				}

				$erp7sync_fee_name = sanitize_text_field( (string) $erp7sync_fee_item->get_name() );
				if ( '' === trim( $erp7sync_fee_name ) ) {
					// WooCommerce allows a fee with no name. The money is real
					// either way, so it still gets a line and a product to hang on.
					$erp7sync_fee_name = __( 'Fee', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}

				$line_items[] = array(
					'product_id' => 0, // Resolved by the connector from the SKU below.
					'product_template_id' => 0,
					'odoo_variant_id' => 0,
					'woo_product_id' => 0,
					'woo_variation_id' => 0,
					'variation_id' => 0,
					'parent_id' => null,
					'parent_name' => '',
					'variation_attributes' => array(),
					'all_parent_attributes' => array(),
					'name' => $erp7sync_fee_name,
					'sku' => sanitize_text_field( 'wc-fee-' . sanitize_title( $erp7sync_fee_name ) ),
					'quantity' => 1,
					'price' => erp7sync_format_price( $erp7sync_fee_total ),
					'regular_price' => erp7sync_format_price( $erp7sync_fee_total ),
					'stock_quantity' => 0,
					'total' => erp7sync_format_price( $erp7sync_fee_total ),
					'is_fee' => true,
				)
					// WooCommerce taxes a fee like anything else. A fee line
					// arriving untaxed would close this gap and open a smaller
					// one in its place, so the rate rides along as shipping's does.
					+ ( null === erp7sync_order_item_tax_rates( $erp7sync_fee_item ) ? array() : array( 'tax_rates' => erp7sync_order_item_tax_rates( $erp7sync_fee_item ) ) )
					+ ( null === erp7sync_order_item_mapped_tax_ids( $erp7sync_fee_item ) ? array() : array( 'odoo_tax_ids' => erp7sync_order_item_mapped_tax_ids( $erp7sync_fee_item ) ) )
					+ erp7sync_order_item_prices_with_tax( $erp7sync_fee_item, 1 );
			}
		}

		// Add payment method as line item if enabled.
		if ( $order_sync_payment_method_as_line ) {
			$payment_method = $order->get_payment_method();
			$payment_method_title = $order->get_payment_method_title();
			if ( ! empty( $payment_method ) ) {
				$payment_fee = 0; // WooCommerce doesn't track payment fees by default, but this can be extended.
				$line_items[] = array(
					'product_id' => 0,
					'product_template_id' => 0,
					'odoo_variant_id' => 0,
					'woo_product_id' => 0,
					'woo_variation_id' => 0,
					'variation_id' => 0,
					'parent_id' => null,
					'parent_name' => '',
					'variation_attributes' => array(),
					'all_parent_attributes' => array(),
					'name' => sanitize_text_field( $payment_method_title ? $payment_method_title : $payment_method ),
					'sku' => sanitize_text_field( $payment_method ),
					'quantity' => 1,
					'price' => erp7sync_format_price( $payment_fee ),
					'regular_price' => erp7sync_format_price( $payment_fee ),
					'stock_quantity' => 0,
					'total' => erp7sync_format_price( $payment_fee ),
					'is_payment_method' => true,
				);
			}
		}

		// Get order tags for customer mapping.
		$order_tags = array();
		if ( $order_map_customer_by_tag ) {
			$order_tag_terms = wp_get_post_terms( $order_id, 'product_tag', array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $order_tag_terms ) && ! empty( $order_tag_terms ) ) {
				$order_tags = $order_tag_terms;
			}
		}

		// Add tax hints per line item so middleware can attach taxes explicitly.
		if ( ! empty( $line_items ) ) {
			foreach ( $line_items as &$line_item ) {
				if ( ! is_array( $line_item ) ) {
					continue;
				}

				if ( ! empty( $line_item['is_shipping'] ) ) {
					if ( $shipping_tax_id > 0 ) {
						$line_item['shipping_tax'] = $shipping_tax_id;
					}
					if ( $default_tax_id > 0 ) {
						$line_item['default_tax'] = $default_tax_id;
					}
					continue;
				}

				if ( $default_tax_id > 0 ) {
					$line_item['default_tax'] = $default_tax_id;
				}
			}
			unset( $line_item );
		}

		$erp7sync_order_data = array(
			'woo_id' => $order_id,
			'order_number' => $order_number,
			'customer_id' => absint( $order->get_customer_id() ),
			'customer_email' => sanitize_email( $customer_email ),
			'customer_export_enabled' => $customer_export_enabled, // Pass customer export setting.
			// Lets the connector find a customer by the number they ordered
			// with when their email matches nobody. A connector that predates
			// this ignores it and matches on email only, as before.
			'match_customer_by_phone' => function_exists( 'erp7sync_customer_match_by_phone' ) && erp7sync_customer_match_by_phone(),
			// The store exports orders placed without an email, and this is one.
			// A connector that predates this refuses the order, as before.
			'allow_missing_email' => $by_phone_only,
			// Invoice the order's billing company rather than the person. Not
			// for an order mapped to one fixed Odoo customer, which keeps its
			// mapping. A connector that predates this ignores it, as before.
			'create_company_from_billing' => function_exists( 'erp7sync_customer_company_from_billing' )
				&& erp7sync_customer_company_from_billing()
				&& strtolower( (string) $customer_email ) === strtolower( (string) $billing_email ),
			'customer_export_guest' => $customer_export_guest, // Pass guest customer export setting.
			'status' => sanitize_text_field( $order->get_status() ),
			'order_date' => $date_order, // Try different field name.
			'date_order' => $date_order, // Standard Odoo field.
			'create_date' => $date_order, // Alternative field name.
			'invoice_date' => $invoice_date, // Invoice date (may be forced to order date).
			'total' => erp7sync_format_price( $order->get_total() ),
			'subtotal' => erp7sync_format_price( $order->get_subtotal() ),
			'tax_total' => erp7sync_format_price( $order->get_total_tax() ),
			'shipping_total' => erp7sync_format_price( $order->get_shipping_total() ),
			'discount_total' => erp7sync_format_price( $discount_total ),
			// The coupons used, so Odoo's order says which. The connector writes
			// them on the order note; an older connector ignores the field.
			'coupon_codes' => array_values( array_map( 'sanitize_text_field', (array) $order->get_coupon_codes() ) ),
			// The customer's note from checkout. The connector has always read
			// this field for the Odoo note; the plugin never sent it.
			'customer_note' => sanitize_textarea_field( (string) $order->get_customer_note() ),
			'sku_mapping' => sanitize_text_field( $sku_mapping ), // Pass SKU mapping setting to connector.
			'line_items' => $line_items,
			// Order settings.
			'order_settings' => array(
				'use_wc_order_number' => $order_use_wc_order_number,
				'export_invoice' => $order_export_invoice,
				'invoice_create_for' => is_array( $order_invoice_create_for ) ? $order_invoice_create_for : array(),
				'mark_invoice_paid' => $order_mark_invoice_paid,
				'invoice_paid_for_statuses' => is_array( $order_invoice_paid_for_statuses ) ? $order_invoice_paid_for_statuses : array(),
				'invoice_in_payment_for_statuses' => is_array( $order_invoice_in_payment_for_statuses ) ? $order_invoice_in_payment_for_statuses : array(),
				'auto_validate' => $order_auto_validate,
				'auto_register_payment' => $order_auto_register_payment,
				'auto_confirm_shipment' => $order_auto_confirm_shipment,
				'force_invoice_date_to_order_date' => $order_force_invoice_date_to_order_date,
				'creation_state' => sanitize_text_field( $order_creation_state ),
				'sync_tax_included' => $order_sync_tax_included,
				'default_tax' => $default_tax_id,
				'shipping_tax' => $shipping_tax_id,
				'default_discount_product' => sanitize_text_field( $order_default_discount_product ),
				'map_discount_to_product_line' => $order_map_discount_to_product_line_effective,
				'default_shipping_product' => sanitize_text_field( $order_default_shipping_product ),
				'map_to_single_customer' => $order_map_to_single_customer,
				'map_customer_by_tag' => $order_map_customer_by_tag,
				'default_warehouse' => sanitize_text_field( $order_default_warehouse ),
				'sales_team' => sanitize_text_field( $order_sales_team ),
			),
			'order_tags' => $order_tags, // For customer mapping by tag.
			'billing' => array(
				'first_name' => sanitize_text_field( $order->get_billing_first_name() ),
				'last_name' => sanitize_text_field( $order->get_billing_last_name() ),
				'company' => sanitize_text_field( $order->get_billing_company() ),
				'address_1' => sanitize_text_field( $order->get_billing_address_1() ),
				'address_2' => sanitize_text_field( $order->get_billing_address_2() ),
				'city' => sanitize_text_field( $order->get_billing_city() ),
				'state' => sanitize_text_field( $order->get_billing_state() ),
				'postcode' => sanitize_text_field( $order->get_billing_postcode() ),
				'country' => sanitize_text_field( $order->get_billing_country() ),
				// Keep billing.email aligned with WooCommerce billing details.
				'email' => sanitize_email( $billing_email ),
				'phone' => sanitize_text_field( $order->get_billing_phone() ),
				// From the order field named under "VAT number field"; '' when none.
				'vat' => function_exists( 'erp7sync_order_billing_vat' ) ? erp7sync_order_billing_vat( $order ) : '',
			),
			'shipping' => array(
				'first_name' => sanitize_text_field( $order->get_shipping_first_name() ),
				'last_name' => sanitize_text_field( $order->get_shipping_last_name() ),
				'company' => sanitize_text_field( $order->get_shipping_company() ),
				'address_1' => sanitize_text_field( $order->get_shipping_address_1() ),
				'address_2' => sanitize_text_field( $order->get_shipping_address_2() ),
				'city' => sanitize_text_field( $order->get_shipping_city() ),
				'state' => sanitize_text_field( $order->get_shipping_state() ),
				'postcode' => sanitize_text_field( $order->get_shipping_postcode() ),
				'country' => sanitize_text_field( $order->get_shipping_country() ),
			),
		);
		// The Odoo carrier its shipping method is mapped to (Orders tab). Sent only
		// when there is one, so an unmapped order's payload is what it always was;
		// the connector checks the carrier exists before writing it.
		$erp7sync_carrier = function_exists( 'erp7sync_order_shipping_carrier_id' ) ? erp7sync_order_shipping_carrier_id( $order ) : 0;
		if ( $erp7sync_carrier > 0 ) {
			$erp7sync_order_data['carrier_id'] = $erp7sync_carrier;
		}
		// The warehouse the store chose to ship orders from. Sent only when there
		// is one; the connector checks it belongs to the store's company first.
		// A connector that predates this ignores it and Odoo picks, as before.
		$erp7sync_ship_warehouse = absint( $unified_settings['order_ship_warehouse'] ?? 0 );
		if ( $erp7sync_ship_warehouse > 0 ) {
			$erp7sync_order_data['order_warehouse_id'] = $erp7sync_ship_warehouse;
		}
		// The mapped order fields, as the automatic export sends them. The
		// connector keeps any of them from replacing what it works out itself; one
		// that predates this ignores them, as before.
		$erp7sync_custom = erp7sync_order_mapped_fields( $order, array() );
		if ( ! empty( $erp7sync_custom ) ) {
			$erp7sync_order_data['custom_fields'] = $erp7sync_custom;
		}
		return $erp7sync_order_data;
	}

	/**
	 * A moment as Odoo stores it: in UTC, with no milliseconds or timezone suffix.
	 *
	 * Odoo reads every time it is given as UTC. Sent by the shop's own clock, an
	 * order arrived early or late by the shop's offset.
	 *
	 * @param WC_DateTime|null $date Date object.
	 * @return string Formatted date string.
	 */
	protected function format_odoo_datetime( $date ) {
		if ( $date instanceof WC_DateTime ) {
			$formatted = gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
		} else {
			$formatted = gmdate( 'Y-m-d H:i:s' );
		}

		// Safety: remove any leftover 'T' or timezone markers.
		$formatted = str_replace( array( 'T', 'Z' ), ' ', $formatted );
		$formatted = trim( preg_replace( '/[\\+\\-]\\d{2}:?\\d{2}$/', '', $formatted ) );

		// Trim milliseconds if somehow present.
		if ( false !== strpos( $formatted, '.' ) ) {
			$formatted = substr( $formatted, 0, strpos( $formatted, '.' ) );
		}

		return $formatted;
	}

	/**
	 * Final guard: clean any datetime-like strings in order payload to Odoo format.
	 *
	 * @param array $payload Order payload data.
	 * @return array Sanitized payload.
	 */
	protected function sanitize_order_datetime_fields( $payload ) {
		$datetime_keys = array( 'date_order', 'order_date', 'create_date' );

		foreach ( $payload as $key => $value ) {
			if ( is_array( $value ) ) {
				$payload[ $key ] = $this->sanitize_order_datetime_fields( $value );
				continue;
			}

			if ( in_array( $key, $datetime_keys, true ) && is_string( $value ) ) {
				$clean = str_replace( array( 'T', 'Z' ), ' ', $value );
				$clean = trim( preg_replace( '/\\.(\\d+)/', '', $clean ) );
				$clean = trim( preg_replace( '/[\\+\\-]\\d{2}:?\\d{2}$/', '', $clean ) );

				$timestamp = strtotime( $clean );
				if ( $timestamp ) {
					$payload[ $key ] = gmdate( 'Y-m-d H:i:s', $timestamp );
				} else {
					$payload[ $key ] = gmdate( 'Y-m-d H:i:s' );
				}
			}
		}

		return $payload;
	}

	/**
	 * Normalize date fields in order payload (defensive guard even if upstream data is ISO).
	 *
	 * @param array $order_data Order data array.
	 * @return array Normalized order data.
	 */
	protected function normalize_order_datetime_fields( $order_data ) {
		$fields = array( 'date_order', 'order_date', 'create_date' );

		foreach ( $fields as $field ) {
			if ( empty( $order_data[ $field ] ) ) {
				continue;
			}

			$raw = $order_data[ $field ];

			// If already WC_DateTime, format it.
			if ( $raw instanceof WC_DateTime ) {
				$order_data[ $field ] = $this->format_odoo_datetime( $raw );
				continue;
			}

			// If it's a string, strip ISO artifacts and reformat.
			if ( is_string( $raw ) ) {
				// Remove milliseconds and timezone markers.
				$clean = str_replace( array( 'T', 'Z' ), ' ', $raw );
				$clean = trim( preg_replace( '/\\.(\\d+)/', '', $clean ) );
				$clean = trim( preg_replace( '/[\\+\\-]\\d{2}:?\\d{2}$/', '', $clean ) );

				$timestamp = strtotime( $clean );
				if ( $timestamp ) {
					$order_data[ $field ] = gmdate( 'Y-m-d H:i:s', $timestamp );
				} else {
					// If parsing fails, fall back to current time to avoid fatal parse in Odoo.
					$order_data[ $field ] = gmdate( 'Y-m-d H:i:s' );
				}
			}
		}

		return $order_data;
	}

	/**
	 * Build domain for search.
	 *
	 * @param array $conditions Search conditions.
	 * @return array Odoo domain array.
	 */
	protected function build_domain( $conditions ) {
		if ( empty( $conditions ) ) {
			return array();
		}

		// Already formatted domain.
		if ( isset( $conditions[0] ) && is_array( $conditions[0] ) && array_key_exists( 0, $conditions[0] ) ) {
			return $conditions;
		}

		$domain = array();

		foreach ( (array) $conditions as $condition ) {
			if ( is_array( $condition ) && isset( $condition[0], $condition[1] ) && array_key_exists( 2, $condition ) ) {
				$domain[] = array( $condition[0], $condition[1], $condition[2] );
				continue;
			}

			if ( ! is_array( $condition ) ) {
				continue;
			}

			$field    = isset( $condition['field'] ) ? $condition['field'] : ( isset( $condition['field_key'] ) ? $condition['field_key'] : '' );
			$operator = isset( $condition['operator'] ) ? $condition['operator'] : ( isset( $condition['field_operator'] ) ? $condition['field_operator'] : '=' );
			$value    = isset( $condition['value'] ) ? $condition['value'] : ( isset( $condition['field_value'] ) ? $condition['field_value'] : '' );

			if ( empty( $field ) ) {
				continue;
			}

			$domain[] = array( $field, $operator, $value );
		}

		return $domain;
	}

	/**
	 * Format many2one response.
	 *
	 * @param mixed $value Many2one value to format.
	 * @return array Formatted many2one array with id and name.
	 */
	protected function format_many2one_value( $value ) {
		// The same link also arrives as a record — {id, name} once this method
		// has formatted it, {id, display_name} from some reads. Those have two
		// entries and no key 0, so the pair check below took them, raised
		// "Undefined array key 0" on live sites and returned id 0.
		if ( is_array( $value ) && array_key_exists( 'id', $value ) ) {
			$name = isset( $value['name'] ) ? $value['name'] : ( isset( $value['display_name'] ) ? $value['display_name'] : '' );
			return array(
				'id'   => absint( $value['id'] ),
				'name' => sanitize_text_field( (string) $name ),
			);
		}

		if ( is_array( $value ) && array_key_exists( 0, $value ) && array_key_exists( 1, $value ) ) {
			return array(
				'id'   => absint( $value[0] ),
				'name' => sanitize_text_field( $value[1] ),
			);
		}

		if ( is_numeric( $value ) ) {
			return array(
				'id'   => absint( $value ),
				'name' => '',
			);
		}

		return array(
			'id'   => 0,
			'name' => '',
		);
	}

	/**
	 * Prepare success response.
	 *
	 * @param array $items Response items.
	 * @return array Formatted success response.
	 */
	protected function prepare_success_response( $items ) {
		return array(
			'success' => true,
			'data'    => $items,
		);
	}

	/**
	 * Get SKU mapping field name (default_code or barcode).
	 *
	 * @return string SKU mapping field name.
	 */
	protected function get_sku_mapping_field() {
		$sku_mapping = erp7sync_get_setting( 'sku_mapping', 'default_code' );
		return ( $sku_mapping === 'barcode' ) ? 'barcode' : 'default_code';
	}

	/**
	 * Find product in Odoo by SKU.
	 * This is an abstract method that should be implemented by API backends.
	 *
	 * @param string $sku Product SKU.
	 * @return int|null Odoo product ID or null if not found.
	 */
	protected function find_product_in_odoo_by_sku( $sku ) {
		// This should be implemented by API backends.
		// Default implementation returns null.
		return null;
	}

	/**
	 * Check if array is associative.
	 *
	 * @param array $array Array to check.
	 * @return bool True if associative, false otherwise.
	 */
	protected function is_assoc_array( $array ) {
		if ( ! is_array( $array ) || array() === $array ) {
			return false;
		}

		return array_keys( $array ) !== range( 0, count( $array ) - 1 );
	}

	/**
	 * Recursively convert associative arrays to indexed arrays for JSON-2 compatibility.
	 * Odoo requires lists (indexed arrays), not dictionaries (associative arrays).
	 *
	 * @param mixed $data Data to normalize.
	 * @return mixed Normalized data with all arrays as indexed arrays.
	 */
	protected function normalize_domain_array( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		// If it's an associative array, convert to indexed array
		if ( $this->is_assoc_array( $data ) ) {
			$data = array_values( $data );
		}

		// Recursively normalize nested arrays
		$normalized = array();
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$normalized[] = $this->normalize_domain_array( $value );
			} else {
				$normalized[] = $value;
			}
		}

		return $normalized;
	}

	// Abstract methods that must be implemented by backend classes

	/**
	 * Test API connection.
	 *
	 * @return array Connection test result with success status and message.
	 */
	abstract public function test_connection();



	/**
	 * Sync order to Odoo.
	 *
	 * @param int|WC_Order $order Order ID or WC_Order object.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	abstract public function sync_order( $order );

	/**
	 * Sync order refund to Odoo.
	 *
	 * @param array $refund_data Refund data array.
	 * @return array|WP_Error Response data or error.
	 */
	abstract public function sync_refund( $refund_data );

	/**
	 * Execute generic callmethod requests
	 *
	 * @param string $model Odoo model name.
	 * @param string $method Method name.
	 * @param array  $params Method parameters.
	 * @param array  $options Additional options.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	abstract public function call_method( $model, $method, $params = array(), $options = array() );

	/**
	 * Run a search query.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @param int    $limit Result limit.
	 * @param int    $offset Result offset.
	 * @return array|WP_Error Array of IDs or WP_Error on failure.
	 */
	abstract public function search_records( $model, $conditions = array(), $limit = 0, $offset = 0 );

	/**
	 * Search and retrieve records.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @param array  $fields Fields to return.
	 * @param int    $limit Result limit.
	 * @param int    $offset Result offset.
	 * @param string $order Sort order.
	 * @return array|WP_Error Array of records or WP_Error on failure.
	 */
	abstract public function search_read( $model, $conditions = array(), $fields = array(), $limit = 100, $offset = 0, $order = '' );

	/**
	 * Create a record.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $data Record data.
	 * @return int|WP_Error Created record ID or WP_Error on failure.
	 */
	abstract public function create_record( $model, $data );

	/**
	 * Update records.
	 *
	 * @param string    $model Odoo model name.
	 * @param int|array $ids Record ID(s).
	 * @param array     $data Update data.
	 * @return array|WP_Error Updated record count or WP_Error on failure.
	 */
	abstract public function update_record( $model, $ids, $data );

	/**
	 * Delete records.
	 *
	 * @param string    $model Odoo model name.
	 * @param int|array $ids Record ID(s).
	 * @return array|WP_Error Deleted record count or WP_Error on failure.
	 */
	abstract public function delete_record( $model, $ids );


	/**
	 * Normalize product import conditions to standard format and ensure sale_ok/active filters.
	 *
	 * @param array $conditions Raw conditions (may be in field_key format or standard format).
	 * @return array Normalized conditions array with required filters.
	 */
	protected function normalize_product_import_conditions( $conditions = array() ) {
		$normalized = array();
		$has_sale_ok = false;
		$has_active  = false;

		foreach ( $conditions as $condition ) {
			if ( isset( $condition['field_key'] ) ) {
				$field    = $condition['field_key'];
				$operator = isset( $condition['operator'] ) ? $condition['operator'] : '=';
				$value    = $condition['field_value'];
				$normalized[] = array( $field, $operator, $value );
				if ( 'sale_ok' === $field ) {
					$has_sale_ok = true;
				}
				if ( 'active' === $field ) {
					$has_active = true;
				}
			} else {
				$normalized[] = $condition;
				$field = isset( $condition[0] ) ? $condition[0] : '';
				if ( 'sale_ok' === $field ) {
					$has_sale_ok = true;
				}
				if ( 'active' === $field ) {
					$has_active = true;
				}
			}
		}

		if ( ! $has_sale_ok ) {
			array_unshift( $normalized, array( 'sale_ok', '=', true ) );
			$this->logger->debug( 'Added sale_ok filter to product import conditions', 'api' );
		}
		if ( ! $has_active ) {
			// Which term depends on whether the store syncs archived products.
			// Odoo hides archived records unless the domain mentions `active`,
			// so "both" has to be said explicitly.
			$erp7sync_active = function_exists( 'erp7sync_product_import_active_condition' )
				? erp7sync_product_import_active_condition()
				: array( 'active', '=', true );
			array_unshift( $normalized, $erp7sync_active );
			$this->logger->debug( 'Added active filter to product import conditions', 'api' );
		}

		$this->logger->debug(
			sprintf( 'Normalized product import conditions: %s', wp_json_encode( $normalized ) ),
			'api'
		);

		return $normalized;
	}

	/**
	 * Get product template IDs for import.
	 *
	 * Unified implementation used by all backends. Always talks to the middleware
	 * via call_method()/search_records and lets the middleware decide how to
	 * execute the request against Odoo (RPC vs JSON-2), so we avoid maintaining
	 * duplicate logic per backend.
	 *
	 * @param array $conditions Search conditions.
	 * @return array|WP_Error Array of IDs or WP_Error on failure.
	 */
	public function get_product_template_ids_for_import( $conditions = array(), $page_size = 0 ) {
		$this->logger->info(
			sprintf( erp7sync_log_text( 'get_product_template_ids_for_import called with %d initial conditions' ), count( $conditions ) ),
			'api'
		);

		// Normalize conditions and apply required filters (sale_ok, active, etc.).
		$conditions = $this->normalize_product_import_conditions( $conditions );

		$this->logger->info(
			sprintf( erp7sync_log_text( 'After normalization: %d conditions - %s' ), count( $conditions ), json_encode( $conditions ) ),
			'api'
		);

		// Add company condition if multi-company enabled (OPMC pattern).
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					// The helper decides which companies may match: the store's
					// own, the ones above it, and the records no company owns.
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
					$this->logger->info(
						sprintf( erp7sync_log_text( 'Added company condition (company_id in %s)' ), wp_json_encode( $company_condition['field_value'] ) ),
						'api'
					);
				}
			}
		}

		/**
		 * The finished Odoo domain for a product import.
		 *
		 * Every import path arrives here, so this is the one place a store can
		 * narrow what it takes without the plugin being edited. Until this
		 * there was no filter at all: the settings offer exclusions — category,
		 * template id, tag — and a rule they cannot express had nowhere to go.
		 *
		 * @param array $conditions Odoo domain terms.
		 */
		$erp7sync_filtered = apply_filters( 'erp7sync_product_import_conditions', $conditions );
		// A filter that returns something other than a list of terms would
		// otherwise reach Odoo as a malformed domain and lose the whole import,
		// which is a steep price for a third-party snippet returning the wrong
		// thing. Ignored rather than obeyed.
		if ( is_array( $erp7sync_filtered ) ) {
			$conditions = $erp7sync_filtered;
		} else {
			$this->logger->warning(
				erp7sync_log_text( 'A filter on erp7sync_product_import_conditions returned something that is not a list of conditions. It was ignored.' ),
				'api'
			);
		}

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Searching product.template with final conditions (%d total): %s' ), count( $conditions ), json_encode( $conditions ) ),
			'api'
		);

		// Candidate listing for import is free browsing — mark the bulk read
		// so the service doesn't classify it as a paid/metered call.
		if ( method_exists( $this, 'set_intent_header' ) ) {
			$this->set_intent_header( 'X-ERP7-Import-List' );
		}
		try {
			$page_size = max( 0, absint( $page_size ) );
			if ( $page_size > 0 ) {
				// Read the catalogue a page at a time.
				//
				// One unbounded search returned every id in a single response and
				// held the lot in memory before anything was queued — which is how
				// a large catalogue exhausts the PHP memory limit mid-import, with
				// nothing imported and nothing to show for the run. Paging keeps
				// the peak flat whatever the catalogue size.
				$ids    = array();
				$offset = 0;
				do {
					$page = $this->search_records( 'product.template', $conditions, $page_size, $offset );
					if ( is_wp_error( $page ) ) {
						// A failed page with earlier pages in hand is still progress:
						// return what was read rather than losing all of it.
						if ( empty( $ids ) ) {
							return $page;
						}
						$this->logger->warning(
							sprintf( erp7sync_log_text( 'Product id page at offset %1$d failed (%2$s); continuing with the %3$d id(s) already read' ), $offset, $page->get_error_message(), count( $ids ) ),
							'api'
						);
						break;
					}
					$page    = (array) $page;
					$ids     = array_merge( $ids, $page );
					$offset += $page_size;
				} while ( count( $page ) >= $page_size );
			} else {
				$ids = $this->search_records( 'product.template', $conditions );
			}
		} finally {
			if ( method_exists( $this, 'clear_intent_header' ) ) {
				$this->clear_intent_header( 'X-ERP7-Import-List' );
			}
		}

		if ( is_wp_error( $ids ) ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Failed to search product.template: %s' ), $ids->get_error_message() ),
				'api'
			);
			return $ids;
		}

		$result = array_values( array_unique( array_map( 'absint', (array) $ids ) ) );

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Returning %d product.template IDs for import' ), count( $result ) ),
			'api'
		);

		return $result;
	}

	/**
	 * Fetch list of companies from Odoo.
	 *
	 * @return array|WP_Error Array of companies or WP_Error on failure.
	 */
	abstract public function get_companies();

	/**
	 * Fetch warehouses.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of warehouses or WP_Error on failure.
	 */
	abstract public function get_warehouses( $company_id = null );

	/**
	 * Fetch price lists.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of price lists or WP_Error on failure.
	 */
	abstract public function get_price_lists( $company_id = null );

	/**
	 * Fetch currencies.
	 *
	 * @return array|WP_Error Array of currencies or WP_Error on failure.
	 */
	abstract public function get_currencies();

	/**
	 * Fetch accounts.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param array    $types Account types to filter by.
	 * @return array|WP_Error Array of accounts or WP_Error on failure.
	 */
	abstract public function get_accounts( $company_id = null, $types = array() );

	/**
	 * Fetch analytic accounts/cost centers.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of cost centers or WP_Error on failure.
	 */
	abstract public function get_cost_centers( $company_id = null );

	/**
	 * Fetch taxes.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param string   $usage Tax usage type (sale, purchase, etc.).
	 * @return array|WP_Error Array of taxes or WP_Error on failure.
	 */
	abstract public function get_tax_templates( $company_id = null, $usage = 'sale' );

	/**
	 * Fetch territories (states).
	 *
	 * @return array|WP_Error Array of territories or WP_Error on failure.
	 */
	abstract public function get_territories();

	/**
	 * Fetch customer groups.
	 *
	 * @return array|WP_Error Array of customer groups or WP_Error on failure.
	 */
	abstract public function get_customer_groups();

	/**
	 * Fetch item/product categories.
	 *
	 * @return array|WP_Error Array of product categories or WP_Error on failure.
	 */
	abstract public function get_item_groups();

	/**
	 * Fetch units of measure.
	 *
	 * @return array|WP_Error Array of UOMs or WP_Error on failure.
	 */
	abstract public function get_uoms();

	/**
	 * Fetch fiscal positions.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of fiscal positions or WP_Error on failure.
	 */
	abstract public function get_fiscal_positions( $company_id = null );

	/**
	 * Fetch journals.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param string   $type Journal type.
	 * @return array|WP_Error Array of journals or WP_Error on failure.
	 */
	abstract public function get_journals( $company_id = null, $type = 'sale' );

	/**
	 * Fetch payment terms.
	 *
	 * @return array|WP_Error Array of payment terms or WP_Error on failure.
	 */
	abstract public function get_payment_terms();

	/**
	 * Synced-record totals for the connector's admin.
	 *
	 * Sent alongside the existing plugin/Odoo version fields on login and
	 * register. Presentation only for the connector — nothing depends on it, so
	 * a counting failure returns an empty array and the call proceeds unchanged
	 * rather than blocking authentication.
	 *
	 * @return array<string,int>
	 */
	protected function get_synced_count_payload() {
		if ( ! function_exists( 'erp7sync_get_synced_record_counts' ) ) {
			return array();
		}

		try {
			$counts = erp7sync_get_synced_record_counts();
		} catch ( \Exception $e ) {
			return array();
		}

		if ( ! is_array( $counts ) ) {
			return array();
		}

		$payload = array(
			// Sent with the counts because it answers the same kind of question:
			// how long this store has been running, not just how much it holds.
			// The connector otherwise has only its own first-seen date, which is
			// when the store first connected — often long after installing.
			'plugin_installed_at' => function_exists( 'erp7sync_installed_at' ) ? erp7sync_installed_at() : (string) get_option( 'erp7sync_installed_at', '' ),
			'wc_products_synced'  => isset( $counts['products'] ) ? (int) $counts['products'] : 0,
			'wc_orders_synced'    => isset( $counts['orders'] ) ? (int) $counts['orders'] : 0,
			'wc_customers_synced' => isset( $counts['customers'] ) ? (int) $counts['customers'] : 0,
		);

		// Which way the work went. The totals above cannot answer that — a
		// catalogue pulled from Odoo and one pushed to it look identical — and
		// the connector cannot work it out either, because its own logs count
		// API calls and one batched create carries fifty records.
		if ( function_exists( 'erp7sync_get_directional_record_counts' ) ) {
			try {
				$directional = erp7sync_get_directional_record_counts();
			} catch ( \Exception $e ) {
				$directional = array();
			}
			if ( is_array( $directional ) ) {
				foreach ( array( 'products_imported', 'products_exported', 'orders_imported', 'orders_exported', 'customers_exported' ) as $key ) {
					$payload[ 'wc_' . $key ] = isset( $directional[ $key ] ) ? (int) $directional[ $key ] : 0;
				}
			}
		}

		return $payload;
	}
}

