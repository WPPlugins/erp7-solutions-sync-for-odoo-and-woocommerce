<?php
/**
 * Unified middleware API backend (historically named “JSON-2”).
 *
 * Odoo Unified Connector ships this file only: WordPress always talks to the Node connector
 * via this class. There is no separate legacy backend in this plugin.
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Middleware / JSON-RPC API client (class name kept for compatibility with the rest of the codebase).
 */
class ERP7Sync_API_JSON2 extends ERP7Sync_API_Base {

	/**
	 * Cache of Odoo res.country.state by country_id: id => name/code, and by_code, by_name, by_iso for lookup.
	 *
	 * @var array
	 */
	private $_odoo_states_map_cache = array();

	/**
	 * Request-level Odoo country ids by ISO code: "GB" => 233, or false for a
	 * code this Odoo has no country for.
	 *
	 * @var array<string,int|false>
	 */
	private $erp7sync_country_ids_by_code = array();

	/**
	 * The company hierarchy, id => parent id. Null until it has been worked
	 * out, so several dropdowns in one request share the one answer instead of
	 * asking Odoo each.
	 *
	 * @var array<int,int>|null
	 */
	protected $company_parents = null;

	/**
	 * A tick's existing contacts, looked up in one call: lowercase email =>
	 * partner row, or false for an email this Odoo has no contact for.
	 *
	 * Null until the batch lookup has run, so a single customer synced on its
	 * own still asks for itself rather than reading an empty map as "no match".
	 *
	 * @var array<string,array|false>|null
	 */
	private $erp7sync_batch_partner_by_email = null;

	/**
	 * A tick's child contacts by parent id: parent id => rows. An entry that
	 * exists and is empty means "asked, and this parent has none" — which is
	 * true of every customer created during the tick, and saves asking.
	 *
	 * @var array<int,array>
	 */
	private $erp7sync_batch_contacts_by_parent = array();

	/**
	 * Request-level Odoo product.category index: id => row.
	 *
	 * @var array<int,array>
	 */
	protected $erp7sync_odoo_categories_by_id = array();

	/**
	 * Request-level lookup: "lowercase-name|parent_id" => Odoo category id.
	 *
	 * @var array<string,int>
	 */
	protected $erp7sync_odoo_categories_by_key = array();

	/**
	 * Odoo root product.category id (parent_id empty), typically "All".
	 *
	 * @var int
	 */

	/**
	 * Request-level Woo term_id => Odoo category id.
	 *
	 * @var array<int,int>
	 */
	protected $erp7sync_term_odoo_cache = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct();

		$this->api_url = function_exists( 'erp7sync_get_connector_api_url' )
			? untrailingslashit( erp7sync_get_connector_api_url() )
			: untrailingslashit( (string) erp7sync_get_setting( 'api_url', defined( 'ERP7SYNC_MIDDLEWARE_URL' ) ? ERP7SYNC_MIDDLEWARE_URL : '' ) );
		$this->token    = get_option( 'erp7sync_api_token', '' );
	}

	/**
	 * Test connection for JSON-2 backend.
	 *
	 * @return array
	 */
	public function test_connection() {
		$domain = erp7sync_get_setting( 'domain', get_site_url() );

		$missing = array();
		if ( empty( $domain ) ) {
			$missing[] = __( 'Domain', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
		if ( empty( $this->api_url ) ) {
			$missing[] = __( 'API URL (Connector/Middleware)', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}

		if ( ! empty( $missing ) ) {
			return array(
				'success' => false,
				/* translators: %s: comma-separated list of missing fields */
				'message' => sprintf( __( 'Missing required fields for JSON-2 connection: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( ', ', $missing ) ),
			);
		}

		// Same approach as Legacy backend:
		// 1) Authenticate/register with the middleware using the provided Odoo URL, DB, username, password.
		// 2) Middleware connects to Odoo and returns/records the detected Odoo version.
		$auth_result = $this->authenticate();
		if ( is_wp_error( $auth_result ) ) {
			return array(
				'success' => false,
				'message' => $auth_result->get_error_message(),
			);
		}

		// Use the effective version (detected or configured) for the success message.
		$version_info = $this->get_effective_odoo_version();
		$version      = ! empty( $version_info['normalized'] ) ? $version_info['normalized'] : __( 'version unknown', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		$major        = isset( $version_info['major'] ) ? absint( $version_info['major'] ) : 0;

		// Odoo 19+ needs a working JSON-2 API key for Configuration dropdowns (callmethod).
		// Authenticate alone can succeed with a login password via XML-RPC — verify callmethod too.
		if ( $major >= 19 || ( ! $major && false !== strpos( (string) $version, '19' ) ) ) {
			$probe = $this->get_companies();
			if ( is_wp_error( $probe ) ) {
				$msg = $probe->get_error_message();
				if ( preg_match( '/api\s*key|apikey/i', $msg ) ) {
					$msg = __( 'Odoo 19 requires an API key, not your login password. In Odoo go to Preferences → Account Security → New API Key, paste it in Password / API Key, then test again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				return array(
					'success' => false,
					'message' => $msg,
				);
			}
		}

		// Say which version Odoo ITSELF reports. get_effective_odoo_version()
		// falls back to the version picked in the settings dropdown, so a store
		// running 19.3 with 19.0 selected was told "connected to Odoo 19.0"
		// while the badge beside it read 19.3 — two numbers for one database,
		// and the wrong one was the reassuring sentence.
		$erp7sync_detected = (string) get_option( 'erp7sync_version', (string) get_option( 'erp7sync_odoo_version', '' ) );
		$erp7sync_detected_norm = '' !== $erp7sync_detected ? $this->normalize_version( $erp7sync_detected ) : array();
		if ( ! empty( $erp7sync_detected_norm['normalized'] ) ) {
			return array(
				'success' => true,
				'message' => sprintf(
					/* translators: %s: Odoo version reported by the server */
					__( 'Successfully connected to Odoo %s via JSON-2.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$erp7sync_detected_norm['normalized']
				),
			);
		}

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %s: Odoo version selected in settings */
				__( 'Successfully connected via JSON-2. Odoo did not report its version, so the selected version (%s) is being used.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$version
			),
		);
	}

	/**
	 * Intent headers attached to every outgoing connector request while set.
	 * The service uses them to route free-tier metering correctly:
	 *  - X-ERP7-Order-Flow: partner/product creates that are part of order
	 *    export ride free on the order allowance
	 *  - X-ERP7-Import-Product / X-ERP7-Import-Customer: the per-record
	 *    import read that consumes one product/customer credit
	 *  - X-ERP7-Import-List: candidate listing for import (free browsing)
	 *
	 * @var array
	 */
	protected $intent_headers = array();

	/**
	 * Set an intent header for subsequent requests (until cleared).
	 *
	 * @param string $name  Header name.
	 * @param string $value Header value.
	 */
	public function set_intent_header( $name, $value = '1' ) {
		$this->intent_headers[ $name ] = (string) $value;
	}

	/**
	 * Remove one intent header, or all when no name given.
	 *
	 * @param string|null $name Header name or null for all.
	 */
	public function clear_intent_header( $name = null ) {
		if ( null === $name ) {
			$this->intent_headers = array();
			return;
		}
		unset( $this->intent_headers[ $name ] );
	}

	/**
	 * Make API request.
	 *
	 * @param string $method HTTP method.
	 * @param string $endpoint API endpoint.
	 * @param array  $data Request data.
	 * @param int    $retry_count Current retry count (for compatibility).
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function request( $method, $endpoint, $data = array(), $retry_count = 0 ) {
		// Convert legacy endpoint to JSON-2 format and make request.
		return $this->request_json2( $method, $endpoint, $data );
	}

	/**
	 * Convert legacy endpoint to JSON-2 format and make request.
	 *
	 * @param string $method HTTP method (usually POST).
	 * @param string $endpoint Legacy endpoint (e.g., /products/search).
	 * @param array  $data Request data.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	private function request_json2( $method, $endpoint, $data = array() ) {
		// Map legacy endpoints to JSON-2 model/method
		$endpoint_map = array(
			'/products/search' => array(
				'model' => 'product.product',
				'method' => 'search_read',
				'convert_data' => function( $data ) {
					// Convert legacy format to JSON-2 format
					$domain = isset( $data['domain'] ) ? $data['domain'] : array();
					$fields = isset( $data['fields'] ) ? $data['fields'] : array();
					$limit = isset( $data['limit'] ) ? $data['limit'] : 1000;
					$offset = isset( $data['offset'] ) ? $data['offset'] : 0;
					
					return array(
						'domain' => $domain,
						'fields' => $fields,
						'limit' => $limit,
						'offset' => $offset,
					);
				},
			),
		);

		// Check if endpoint is mapped
		if ( isset( $endpoint_map[ $endpoint ] ) ) {
			$mapping = $endpoint_map[ $endpoint ];
			$model = $mapping['model'];
			$json2_method = $mapping['method'];
			
			// Convert data if converter function exists
			$payload = $data;
			if ( isset( $mapping['convert_data'] ) && is_callable( $mapping['convert_data'] ) ) {
				$payload = $mapping['convert_data']( $data );
			}

			// Make JSON-2 request
			$result = $this->json2_request( $model, $json2_method, $payload );
			
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			// Convert JSON-2 response to legacy format for compatibility
			return array(
				'success' => true,
				'data' => is_array( $result ) ? $result : array(),
			);
		}

		// Endpoint not mapped - return error
		$this->logger->error( sprintf( erp7sync_log_text( 'JSON-2 endpoint mapping not found for: %s' ), $endpoint ), 'api' );
		/* translators: %s: API endpoint name */
		return new WP_Error( 'endpoint_not_mapped', sprintf( __( 'Endpoint %s is not supported in JSON-2 mode. Please use direct JSON-2 methods.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $endpoint ) );
	}

	/**
	 * Fetch Odoo version via HTTP request to /web/version endpoint.
	 *
	 * @return string|WP_Error Odoo version string or WP_Error on failure.
	 */
	private function fetch_odoo_version_via_http() {
		$api_url = $this->get_middleware_api_url();

		if ( empty( $api_url ) ) {
			return new WP_Error( 'missing_api_url', __( 'API URL (Connector) is required to fetch version.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Same base URL as all other requests: e.g. http://localhost:3000/api/web/version
		$version_url = $api_url . '/web/version';

		$response = wp_remote_get(
			$version_url,
			array(
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to fetch Odoo version: %s' ), $response->get_error_message() ), 'api' );
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code >= 400 ) {
			/* translators: %d: HTTP status code */
			$error_message = sprintf( __( 'Failed to fetch Odoo version: HTTP %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $status_code );
			$this->logger->error( $error_message, 'api' );
			return new WP_Error( 'version_fetch_failed', $error_message );
		}

		$body_raw = wp_remote_retrieve_body( $response );
		$body     = json_decode( $body_raw, true );
		$raw_version = '';

		if ( is_array( $body ) ) {
			// Try various possible version field names
			if ( isset( $body['result'] ) && is_array( $body['result'] ) ) {
				$result = $body['result'];
				if ( isset( $result['server_version'] ) ) {
					$raw_version = $result['server_version'];
				} elseif ( isset( $result['server_serie'] ) ) {
					$raw_version = $result['server_serie'];
				} elseif ( isset( $result['version_info'] ) && is_array( $result['version_info'] ) && count( $result['version_info'] ) >= 2 ) {
					$raw_version = absint( $result['version_info'][0] ) . '.' . absint( $result['version_info'][1] );
				} elseif ( isset( $result['server_version_info'] ) && is_array( $result['server_version_info'] ) && count( $result['server_version_info'] ) >= 2 ) {
					$raw_version = absint( $result['server_version_info'][0] ) . '.' . absint( $result['server_version_info'][1] );
				}
			}
			// Legacy format: direct fields
			elseif ( isset( $body['server_version'] ) ) {
				$raw_version = $body['server_version'];
			} elseif ( isset( $body['server_serie'] ) ) {
				$raw_version = $body['server_serie'];
			} elseif ( isset( $body['server_version_info'] ) && is_array( $body['server_version_info'] ) && count( $body['server_version_info'] ) >= 2 ) {
				$raw_version = absint( $body['server_version_info'][0] ) . '.' . absint( $body['server_version_info'][1] );
			}
		}

		// Only try to extract from raw payload if we have a valid JSON structure but no version field
		// This is a last resort and should be very strict to avoid false matches
		if ( empty( $raw_version ) && is_array( $body ) && ! empty( $body_raw ) && is_string( $body_raw ) ) {
			// Very strict pattern: only match if it looks like a version number (8-25.x.x format)
			if ( preg_match( '/\\b(1[89]|2[0-5]|[89])\\.(\\d{1,2})(?:\\.(\\d+))?\\b/', $body_raw, $matches ) ) {
				$raw_version = $matches[1] . '.' . $matches[2];
			}
		}

		if ( empty( $raw_version ) ) {
			// Unable to parse version from response
			$this->logger->error( sprintf( erp7sync_log_text( 'Unable to extract version from Odoo /web/version response. Response structure may be unexpected. Response: %s' ), substr( wp_json_encode( $body ), 0, 500 ) ), 'api' );
			// Don't fall back to configured - user wants version from Odoo directly
			return new WP_Error( 'odoo_version_invalid', __( 'Unable to parse Odoo version from /web/version response. Please verify your Odoo installation and that the endpoint returns the expected format.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$normalized = $this->normalize_version( $raw_version );
		if ( empty( $normalized['normalized'] ) || $normalized['major'] < 8 || $normalized['major'] > 25 ) {
			// Invalid or out-of-range version detected
			$this->logger->error( sprintf( erp7sync_log_text( 'Detected invalid version from Odoo: %s (normalized: %s, major: %d). Version must be between 8 and 25.' ), $raw_version, $normalized['normalized'] ?? 'empty', $normalized['major'] ?? 0 ), 'api' );
			// Don't fall back to configured - user wants version from Odoo directly
			return new WP_Error( 'odoo_version_invalid', __( 'Invalid Odoo version detected from /web/version endpoint. Please verify your Odoo installation.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$this->save_detected_version( $normalized['normalized'] );

		return $normalized['normalized'];
	}

	/**
	 * Get middleware base URL (same as Legacy: e.g. http://localhost:3000/api).
	 *
	 * @return string
	 */
	private function get_middleware_api_url() {
		return ! empty( $this->api_url ) ? rtrim( $this->api_url, '/' ) : '';
	}

	/**
	 * The error for a web page where Odoo's data should be, or null.
	 *
	 * An odoo.com database whose trial or subscription has ended answers every
	 * call with its "Database blocked" page. A connector before its own fix
	 * passed that page on as the result, and it reached callers as if it were
	 * the records they asked for (seen on 14 Dec 2026). Only a whole HTML
	 * document counts: a text field that merely contains markup is data.
	 *
	 * @param mixed  $value  The result the connector passed on.
	 * @param string $model  Odoo model, for the log.
	 * @param string $method Odoo method, for the log.
	 * @return WP_Error|null
	 */
	private function web_page_instead_of_data( $value, $model, $method ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\s*(?:<!DOCTYPE\s+html|<html[\s>])/i', $value ) ) {
			return null;
		}
		$blocked = (bool) preg_match( '/Database blocked|database\s+(?:<[^>]*>\s*)*has expired|\/_odoo\/upgrade\//i', substr( $value, 0, 8000 ) );
		$this->logger->warning( sprintf( erp7sync_log_text( 'Odoo answered %s/%s with a web page instead of data%s.' ), $model, $method, $blocked ? erp7sync_log_text( ' (database blocked)' ) : '' ), 'api' );
		return new WP_Error(
			$blocked ? 'odoo_database_blocked' : 'odoo_web_page',
			$blocked
				? __( 'Odoo has blocked this database: its trial or subscription has ended, and Odoo answers every call with its upgrade page. Nothing was read or written. Renew the database in Odoo, then try again.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				: __( 'Odoo answered with a web page instead of data. Nothing was read or written. Check the Odoo URL and database in the connection settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			array( 'status' => $blocked ? 503 : 502 )
		);
	}

	/**
	 * Ask the connector what became of a queued job.
	 *
	 * Read-only companion to the queued flows: rows the plugin parks as
	 * awaiting_webhook reference a middleware job id, and when the callback for
	 * that job is lost — store fatal, WAF, connector restart mid-delivery — this
	 * is how the sweep finds out whether the job finished, failed, or is still
	 * running, instead of the row waiting forever.
	 *
	 * @param string $job_id Middleware job id.
	 * @return array|WP_Error array( 'state' => ..., 'failed_reason' => ... ),
	 *                        'state' => 'not_found' for a vanished job.
	 */
	public function get_middleware_job( $job_id ) {
		$job_id  = trim( (string) $job_id );
		$api_url = $this->get_middleware_api_url();
		if ( '' === $job_id || empty( $api_url ) ) {
			return new WP_Error( 'missing_job_id', __( 'A middleware job id is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		if ( empty( $this->token ) ) {
			$this->token = get_option( 'erp7sync_api_token', '' );
		}
		if ( empty( $this->token ) || $this->is_token_expired( $this->token ) ) {
			$auth_result = $this->authenticate();
			if ( is_wp_error( $auth_result ) ) {
				return $auth_result;
			}
			if ( empty( $this->token ) ) {
				$this->token = get_option( 'erp7sync_api_token', '' );
			}
		}

		$response = wp_remote_get(
			$api_url . '/queue/jobs/' . rawurlencode( $job_id ),
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $this->token ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		// The connector answers 404 for a job that expired out of its queue —
		// and, deliberately, for one belonging to another store. Both mean the
		// same thing here: this row's result is not coming.
		if ( 404 === $status ) {
			return array( 'state' => 'not_found' );
		}
		if ( 200 !== $status || ! is_array( $body ) || empty( $body['job'] ) ) {
			return new WP_Error(
				'job_status_unavailable',
				sprintf( 'Job status returned HTTP %d', $status ),
				array( 'status' => $status )
			);
		}

		$job    = $body['job'];
		$answer = array(
			'state'         => isset( $job['state'] ) ? (string) $job['state'] : '',
			'failed_reason' => isset( $job['failedReason'] ) ? (string) $job['failedReason'] : '',
		);
		// The callback carrying this job's result, from a connector that reports
		// it: its delivery state, and the body once delivery failed for good.
		if ( isset( $job['callback'] ) && is_array( $job['callback'] ) ) {
			$callback           = $job['callback'];
			$answer['callback'] = array(
				'state'         => isset( $callback['state'] ) ? (string) $callback['state'] : '',
				'attempts'      => isset( $callback['attempts'] ) ? (int) $callback['attempts'] : 0,
				'failed_reason' => isset( $callback['failed_reason'] ) ? (string) $callback['failed_reason'] : '',
				'body'          => isset( $callback['body'] ) && is_array( $callback['body'] ) ? $callback['body'] : null,
			);
		}
		return $answer;
	}

	/**
	 * Whether an Odoo method only reads, so sending it twice changes nothing.
	 *
	 * A list of reads rather than of writes: a method missing from it is not
	 * replayed, which costs a failed call, while a write missing from a list of
	 * writes would be applied twice.
	 *
	 * @param string $method Odoo method name.
	 * @return bool
	 */
	private static function is_read_method( $method ) {
		return in_array(
			(string) $method,
			array( 'read', 'search', 'search_read', 'search_count', 'read_group', 'fields_get', 'name_search', 'name_get', 'web_read', 'web_search_read', 'default_get', 'check_access_rights' ),
			true
		);
	}

	/**
	 * Send JSON-2 request directly to Odoo.
	 *
	 * @param string $model Odoo model.
	 * @param string $method Method name.
	 * @param array  $payload Request payload.
	 * @param int    $retry_count Current retry count.
	 * @param int    $queue       1 to send X-Queue: 1 (async job on connector).
	 * @param string $request_context Optional. When `order_import`, logs outbound Node/connector request to WC logs.
	 * @param bool   $retry_transport Whether a timeout, dropped connection or 5xx may be replayed. Even
	 *                                when true, only a read is: see is_read_method().
	 * @return array|bool|WP_Error Result (array or bool on success), or WP_Error on failure.
	 */
	private function json2_request( $model, $method, $payload = array(), $retry_count = 0, $queue = 0, $request_context = '', $retry_transport = true ) {
		// Same retry limit as Legacy.
		if ( $retry_count > 3 ) {
			$this->logger->error( erp7sync_log_text( 'JSON-2 request failed after max retries' ), 'api' );
			return new WP_Error( 'max_retries_exceeded', __( 'API request failed after maximum retries', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$api_url = $this->get_middleware_api_url();
		if ( empty( $api_url ) ) {
			return new WP_Error( 'missing_api_url', __( 'API URL (Connector) is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Same token handling as Legacy: load from options, re-auth if empty or expired.
		if ( empty( $this->token ) ) {
			$this->token = get_option( 'erp7sync_api_token', '' );
		}
		if ( empty( $this->token ) || $this->is_token_expired( $this->token ) ) {
			if ( $this->is_token_expired( $this->token ) ) {
				$this->logger->info( erp7sync_log_text( 'Token expired, clearing and re-authenticating' ), 'api' );
				$this->token = '';
				delete_option( 'erp7sync_api_token' );
			}
			$auth_result = $this->authenticate();
			if ( is_wp_error( $auth_result ) ) {
				return $auth_result;
			}
			if ( empty( $this->token ) ) {
				$this->token = get_option( 'erp7sync_api_token', '' );
			}
		}
		if ( empty( $this->token ) ) {
			$this->logger->error( erp7sync_log_text( 'No token available for API request' ), 'api' );
			return new WP_Error( 'no_token', __( 'Authentication token is missing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$version = $this->get_odoo_server_version_formatted();
		$headers = array(
			'Content-Type'           => 'application/json',
			'Authorization'          => 'Bearer ' . $this->token,
			'X-Odoo-Server-Version'  => $version,
		);
		if ( 1 ==  $queue ) {
			$headers['X-Queue'] = '1';
		}
		if ( ! empty( $this->intent_headers ) ) {
			$headers = array_merge( $headers, $this->intent_headers );
		}
		$body_data = array(
			'model'  => $model,
			'method' => $method,
			'params' => $payload,
		);
		if ( ! empty( $version ) ) {
			$body_data['odoo_server_version'] = $version;
		}

		$url = $api_url . '/odoo/callmethod';
		$args = array(
			'method'  => 'POST',
			'headers' => $headers,
			'timeout' => 60,
			'body'    => erp7sync_json_encode( $body_data ),
		);

		if ( 'order_import' === $request_context ) {
			$this->log_order_import_node_request( $url, $headers, $body_data, $queue, $model, $method );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();

			// Retry transport errors (timeouts, connection resets, DNS hiccups) with
			// exponential backoff: 1s, 2s, 4s.
			//
			// Only reads, and not for a caller that asked not to be replayed. A
			// timeout says nothing about whether Odoo ran the call: replaying a
			// write that did land applies it twice, which for an order line
			// means the line appears two, three or four times, and a create
			// makes a second record.
			if ( $retry_count < 3 && $retry_transport && self::is_read_method( $method ) ) {
				$delay = min( 2 ** $retry_count, 8 );
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'JSON-2 request failed for %s/%s (%s). Retrying in %ds (attempt %d/3)' ),
						$model,
						$method,
						$error_message,
						$delay,
						$retry_count + 1
					),
					'api'
				);
				sleep( $delay );

				return $this->json2_request( $model, $method, $payload, $retry_count + 1, $queue, $request_context, $retry_transport );
			}

			$this->logger->error( sprintf( erp7sync_log_text( 'JSON-2 request failed: %s' ), $error_message ), 'api' );
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body_raw    = wp_remote_retrieve_body( $response );
		$body        = json_decode( $body_raw, true );

		// Same as Legacy: on 401, clear token and retry with re-auth.
		if ( 401 === $status_code ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Token expired, attempting re-authentication (attempt %s/4)' ), ( $retry_count + 1 ) ), 'api' );
			delete_option( 'erp7sync_api_token' );
			$this->token = '';
			if ( $retry_count > 0 ) {
				sleep( min( $retry_count, 2 ) );
			}
			return $this->json2_request( $model, $method, $payload, $retry_count + 1, $queue, $request_context, $retry_transport );
		}

		// 403 is an answer, not an auth failure — do not re-authenticate.
		//
		// 401 means "this token is no longer good", which a fresh login fixes,
		// and that is handled above. 403 means the service recognised us and
		// said no: a feature gate, a lapsed subscription, an entitlement the
		// plan does not carry. Logging in again cannot change that answer.
		//
		// This branch used to discard the token, log in again and retry anyway.
		// For a store whose every call is gated, that turned one refused request
		// into a permanent loop — login, 403, login, 403 — roughly once a second
		// per store, each iteration paying a full authentication round trip. It
		// filled the connector's log with 2.9 GB of the pair
		//
		//     POST /api/auth/login   -> 200
		//     POST /odoo/callmethod  -> 403 "Feature gate denied"
		//
		// and none of it could ever succeed. The token is kept (it is valid;
		// the permission is what is missing) and the service's own message is
		// returned so the store owner sees why.
		if ( 403 === $status_code ) {
			$detail = is_array( $body ) && isset( $body['message'] ) ? $body['message'] : '';
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'API refused %s/%s with 403%s — not retrying; this is a permissions answer, not an expired session.' ), $model, $method, $detail ? ': ' . $detail : '' ),
				'api'
			);

			return new WP_Error(
				'api_forbidden',
				__( 'API request forbidden', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . ( $detail ? ' (' . $detail . ')' : '' ),
				array( 'status' => 403 )
			);
		}

		// Rate limited (Odoo Online throttles bursts, e.g. during a bulk import).
		// Back off harder than for 5xx and honor Retry-After when the server sends it.
		if ( 429 === $status_code && $retry_count < 4 ) {
			$retry_after = 0;
			if ( ! is_wp_error( $response ) ) {
				$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			}
			$delay = $retry_after > 0 ? min( $retry_after, 30 ) : min( 5 * ( 2 ** $retry_count ), 30 );

			// Tell the dispatcher to stop starting new work until the window
			// passes. Without this, the rest of the run keeps hitting the same
			// wall and every row burns its own backoff.
			set_transient( 'erp7sync_api_rate_limited_until', time() + $delay, $delay + MINUTE_IN_SECONDS );

			// Sleeping here holds a PHP worker doing nothing. A short wait is
			// worth it to avoid re-queueing; a long one is not — the queue is
			// itself the retry mechanism, and release_for_retry() defers the row
			// without occupying anything.
			$max_inline = max( 0, (int) apply_filters( 'erp7sync_api_max_inline_retry_sleep', 8 ) );
			if ( $delay > $max_inline ) {
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'JSON-2 rate limited (429) for %s/%s. Deferring to the queue for %ds instead of blocking.' ), $model, $method, $delay ),
					'api'
				);
				return new WP_Error(
					'odoo_rate_limited',
					sprintf(
						/* translators: %d: seconds until the rate limit window clears */
						__( 'Too Many Requests — rate limited by Odoo. Retrying in %d seconds.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$delay
					),
					array( 'retry_after' => $delay, 'status' => 429 )
				);
			}

			$this->logger->warning(
				sprintf( erp7sync_log_text( 'JSON-2 rate limited (429) for %s/%s. Waiting %ds before retry (attempt %d/4).' ), $model, $method, $delay, $retry_count + 1 ),
				'api'
			);
			sleep( $delay );
			return $this->json2_request( $model, $method, $payload, $retry_count + 1, $queue, $request_context, $retry_transport );
		}

		// Retry transient upstream errors with exponential backoff before giving up.
		// Do not retry "Invalid field" — that is a bad payload, not a blip, and
		// repeating it four times only fills connector logs.
		//
		// Only reads. A 5xx says nothing about whether Odoo did the work: Odoo 20
		// answers a refused value with 500, and a proxy answers 502 or 504 while
		// Odoo may still be applying the call. Replaying a write sent it up to
		// four times, which for an order line adds it again and makes any rule
		// in Odoo that acts on the change act again. The caller gets the error
		// and decides, as it does after a timeout.
		if ( in_array( $status_code, array( 500, 502, 503, 504 ), true ) && $retry_count < 3 && $retry_transport && self::is_read_method( $method ) ) {
			$probe = '';
			if ( is_array( $body ) ) {
				if ( isset( $body['error']['message'] ) ) {
					$probe = $body['error']['message'];
				} elseif ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
					$probe = $body['error'];
				} elseif ( isset( $body['message'] ) ) {
					$probe = $body['message'];
				}
			}
			$is_invalid_field = is_string( $probe ) && false !== stripos( $probe, 'Invalid field' );
			if ( ! $is_invalid_field ) {
				$delay = min( 2 ** $retry_count, 8 );
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'JSON-2 got %d for %s/%s. Retrying in %ds (attempt %d/3)' ), $status_code, $model, $method, $delay, $retry_count + 1 ),
					'api'
				);
				sleep( $delay );
				return $this->json2_request( $model, $method, $payload, $retry_count + 1, $queue, $request_context, $retry_transport );
			}
		}

		if ( $status_code >= 400 ) {
			$message = __( 'Odoo request failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			$code    = 'odoo_json2_error';
			$detail  = '';
			if ( is_array( $body ) ) {
				if ( isset( $body['error']['message'] ) ) {
					$detail = $body['error']['message'];
				} elseif ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
					// The connector reports Odoo's own message as a plain string,
					// e.g. "Record does not exist or has been deleted." Reading
					// only ['error']['message'] discarded it and left operators
					// chasing a phantom endpoint/version problem.
					$detail = $body['error'];
				} elseif ( isset( $body['message'] ) ) {
					$detail = $body['message'];
				}
			}
			$detail = is_string( $detail ) ? trim( preg_replace( '/\s+/', ' ', $detail ) ) : '';

			if ( 404 === $status_code ) {
				$code = 'endpoint_not_found';
				// A 404 carrying a specific Odoo message is not a missing
				// endpoint — the call arrived and Odoo rejected it. Say what it
				// actually said instead of blaming the version or model name.
				$message = '' !== $detail
					? $detail
					: __( 'Requested endpoint or model was not found. Verify the Odoo version and model name.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			} elseif ( 429 === $status_code ) {
				$code    = 'odoo_rate_limited';
				$message = __( 'Odoo is rate limiting requests. The sync will retry automatically — reduce the batch size if this keeps happening.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			} elseif ( $status_code >= 500 ) {
				$code    = 'odoo_server_error';
				$message = __( 'Odoo server returned an error.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			if ( $detail && false === strpos( $message, $detail ) ) {
				$message .= ' (' . $detail . ')';
			}
			$this->logger->error( sprintf( erp7sync_log_text( 'JSON-2 error %d for %s/%s: %s' ), $status_code, $model, $method, $message ), 'api' );
			return new WP_Error( $code, $message, array( 'status' => $status_code ) );
		}

		if ( null === $body ) {
			// HTTP 200: some Odoo action endpoints (e.g. action_apply_inventory) return 200 with empty or non-JSON body on success.
			if ( 200 === $status_code ) {
				$body_trimmed = trim( $body_raw );
				if ( '' === $body_trimmed || 0 === strlen( $body_trimmed ) ) {
					$this->logger->debug( sprintf( 'JSON-2 %s/%s returned 200 with empty body, treating as success.', $model, $method ), 'api' );
					return true;
				}
				// Action methods: treat 200 + non-JSON as success (e.g. Odoo returns plain text or different format).
				if ( strpos( $method, 'action_' ) === 0 ) {
					$this->logger->debug( sprintf( 'JSON-2 %s/%s returned 200 with non-JSON body, treating as success.', $model, $method ), 'api' );
					return true;
				}
			}
			// Non-empty, invalid JSON, and not 200 or not an action: report error.
			if ( ! empty( trim( $body_raw ) ) ) {
				$is_html = ( false !== strpos( $body_raw, '<html' ) || false !== strpos( $body_raw, '<!DOCTYPE' ) );
				if ( $is_html ) {
					$this->logger->warning( sprintf( erp7sync_log_text( 'JSON-2 response for %s/%s is HTML (likely error page). Status: %d' ), $model, $method, $status_code ), 'api' );
					return new WP_Error( 'json_decode_error', __( 'Odoo returned an HTML error page instead of JSON. Please verify the endpoint URL and that JSON-2 API is enabled.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
				}
				$this->logger->warning( sprintf( erp7sync_log_text( 'JSON-2 response for %s/%s is not valid JSON. Status: %d, Response preview: %s' ), $model, $method, $status_code, substr( $body_raw, 0, 200 ) ), 'api' );
				return new WP_Error( 'json_decode_error', __( 'Unexpected response format from Odoo. Please verify your API settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			if ( $status_code >= 400 ) {
				return new WP_Error( 'odoo_json2_error', __( 'Odoo request failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), array( 'status' => $status_code ) );
			}
			$this->logger->warning( sprintf( erp7sync_log_text( 'JSON-2 %s/%s empty response. Status: %d' ), $model, $method, $status_code ), 'api' );
			return new WP_Error( 'json_decode_error', __( 'Unexpected response format from Odoo. Please verify your API settings.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Middleware /odoo/callmethod response: { result } (Odoo JSON-RPC) or { success, data } / { success, queued, job }
		if ( is_array( $body ) && isset( $body['result'] ) ) {
			$erp7sync_page = $this->web_page_instead_of_data( $body['result'], $model, $method );
			if ( $erp7sync_page ) {
				return $erp7sync_page;
			}
			$this->logger->debug( sprintf( 'JSON-2 %s/%s request succeeded.', $model, $method ), 'api' );
			return $body['result'];
		}
		if ( is_array( $body ) && ! empty( $body['success'] ) ) {
			// Connector format: return full response so callers can handle queued/job or data
			if ( ! empty( $body['queued'] ) && ! empty( $body['job']['id'] ) ) {
				return $body;
			}
			if ( array_key_exists( 'data', $body ) ) {
				$erp7sync_page = $this->web_page_instead_of_data( $body['data'], $model, $method );
				if ( $erp7sync_page ) {
					return $erp7sync_page;
				}
				return $body['data'];
			}
			return $body;
		}

		$this->logger->debug( sprintf( 'JSON-2 %s/%s request succeeded.', $model, $method ), 'api' );

		return $body;
	}

	/**
	 * Log outbound HTTP request to Node/connector during order import (WooCommerce log file + plugin logger).
	 *
	 * Authorization header is redacted. Body is JSON-encoded request payload (no bearer in body).
	 *
	 * @param string $url     Full URL (e.g. …/odoo/callmethod).
	 * @param array  $headers Request headers (Authorization redacted in log output).
	 * @param array  $body_data JSON body array before wp_json_encode.
	 * @param int    $queue   Queue flag (1 = X-Queue sent).
	 * @param string $model   Odoo model.
	 * @param string $method  Odoo method.
	 * @return void
	 */
	private function log_order_import_node_request( $url, $headers, $body_data, $queue, $model, $method ) {
		$safe_headers = $headers;
		if ( isset( $safe_headers['Authorization'] ) ) {
			$safe_headers['Authorization'] = 'Bearer ***redacted***';
		}
		$body_json = wp_json_encode( $body_data );
		if ( strlen( $body_json ) > 8000 ) {
			$body_json = substr( $body_json, 0, 8000 ) . '…';
		}
		$message = sprintf(
			'[Order import → Node/connector] POST %s | model=%s method=%s | X-Queue=%d | headers=%s | body=%s',
			$url,
			$model,
			$method,
			(int) (bool) $queue,
			wp_json_encode( $safe_headers ),
			$body_json
		);
		// Debug level, not info. This is a full HTTP dump — URL, headers and
		// body — useful only when tracing a connector problem. At info it also
		// reached the live sync console, where one wall-of-text line per order
		// buried the readable "order 975 queued (job_id: …)" trail.
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug( $message, array( 'source' => 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$this->logger->debug( $message, 'order-import' );
	}

	/**
	 * Sync products to Odoo.
	 *
	 * @param array $products Array of WC_Product objects or product IDs.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function sync_products( $products ) {
		return $this->sync_products_json2( $products );
	}

	/**
	 * Queue product export using the connector's legacy bulk endpoint.
	 *
	 * This is required for the async flow used by the API queue worker:
	 *  - send X-Queue: 1
	 *  - middleware responds with a job_id
	 *  - cron stores job_id into wp_odoo_api_queue
	 *  - webhook updates Woo meta when callback arrives
	 *
	 * @param array $products Array of WC_Product objects or product IDs.
	 * @return array|WP_Error Connector response (queued + job id) or error.
	 */
	public function sync_products_bulk_sync_queued( $products ) {
		if ( empty( $products ) || ! is_array( $products ) ) {
			return new WP_Error( 'invalid_products', __( 'Products must be provided as an array', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Single request: prepare everything into one chunk, preserving the exact
		// wire format callers relied on before chunking existed.
		$prepared = $this->prepare_product_export_chunks( $products, count( $products ), 0 );
		$chunks   = $prepared['chunks'];

		if ( empty( $chunks ) || empty( $chunks[0] ) ) {
			return new WP_Error( 'no_valid_products', __( 'No valid products to sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		return $this->sync_prepared_products_bulk_sync_queued( $chunks[0] );
	}

	/**
	 * Prepare products for export and split them into request-sized chunks.
	 *
	 * Lives here rather than in the worker because prepare_product_data() is
	 * protected and only its OUTPUT can be measured: a product's encoded size is
	 * unbounded (images travel as base64), so a fixed item count says nothing
	 * about how many bytes the request will carry.
	 *
	 * Chunks close on item count OR byte budget. The connector caps request
	 * bodies at 10 MB; the default budget here is well under that to leave room
	 * for the payload wrapper and any reverse proxy with a lower limit. A single
	 * oversized product gets a chunk of its own so a 413 is attributable to it
	 * and can be failed permanently, instead of poisoning a whole batch that
	 * would then retry the same impossible body until attempts run out.
	 *
	 * @param array $products   WC_Product objects or numeric IDs.
	 * @param int   $max_items  Max products per chunk.
	 * @param int   $max_bytes  Max encoded bytes per chunk; 0 disables the size split.
	 * @return array{chunks: array<int,array>, skipped: array<int,string>, unchanged: array<int,string>}
	 *         skipped maps woo_id => reason; unchanged maps woo_id => payload hash.
	 */
	public function prepare_product_export_chunks( $products, $max_items = 10, $max_bytes = 4194304 ) {
		$chunks    = array();
		$skipped   = array();
		$unchanged = array();
		$left_out  = array();

		// Re-exporting a product whose payload is byte-identical to the one Odoo
		// already accepted costs ~10 Odoo requests and changes nothing. Most syncs
		// are re-runs over a mostly-static catalogue, so this is the difference
		// between thousands of requests and none.
		$skip_unchanged = (bool) apply_filters( 'erp7sync_product_export_skip_unchanged', true );

		if ( empty( $products ) || ! is_array( $products ) ) {
			return array( 'chunks' => $chunks, 'skipped' => $skipped, 'unchanged' => $unchanged, 'left_out' => $left_out );
		}

		$max_items = max( 1, (int) $max_items );
		$max_bytes = max( 0, (int) $max_bytes );

		$current       = array();
		$current_bytes = 0;

		foreach ( $products as $product ) {
			$requested_id = is_numeric( $product ) ? absint( $product ) : 0;
			if ( is_numeric( $product ) ) {
				$product = wc_get_product( $product );
			}
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$this->logger->warning( erp7sync_log_text( 'Invalid product object encountered during queued bulk sync' ), 'api' );
				// Report it so the caller can fail that queue row rather than
				// leave it reserved with nothing explaining the silence.
				$skipped[ $requested_id ] = __( 'Invalid product', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				continue;
			}

			$product_id = $product->get_id();

			// Never send a placeholder the order import made back to Odoo as a
			// new product: it stands for one Odoo already has (QA BUG-05).
			if ( function_exists( 'erp7sync_is_partial_order_import_product' ) && erp7sync_is_partial_order_import_product( $product_id ) ) {
				// Left out on purpose, not failed.
				$left_out[ $product_id ] = $product->get_name();
				continue;
			}

			try {
				$prepared = $this->prepare_product_data( $product );
			} catch ( Exception $e ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Error preparing product data for bulk queued sync: %s' ), $e->getMessage() ), 'api' );
				$skipped[ $product_id ] = $e->getMessage();
				continue;
			}

			// Measure what will actually be transmitted.
			$encoded = wp_json_encode( $prepared );
			$size    = false === $encoded ? 0 : strlen( $encoded );

			// Hash the content only. Hashing the transmitted bytes seemed safer, but
			// the payload carries the Odoo ids, and those are written back by the
			// webhook after a successful export — so every product looked changed on
			// the run straight after it was exported.
			$payload_hash = function_exists( 'erp7sync_export_payload_hash' )
				? erp7sync_export_payload_hash( $prepared )
				: ( ( false === $encoded ) ? '' : md5( $encoded ) );
			if ( $skip_unchanged && '' !== $payload_hash ) {
				$already = (string) get_post_meta( $product_id, '_erp7sync_export_hash', true );
				$mapped  = (string) get_post_meta( $product_id, '_odoo_product_id', true );
				// Only skip when Odoo genuinely has it: a matching hash with no
				// Odoo id means a previous run recorded the hash but never landed.
				if ( '' !== $already && $already === $payload_hash && '' !== $mapped ) {
					$unchanged[ $product_id ] = $payload_hash;
					continue;
				}
			}
			// Remember what this dispatch is sending; promoted to the real hash
			// only once the webhook confirms Odoo accepted it.
			if ( '' !== $payload_hash ) {
				update_post_meta( $product_id, '_erp7sync_export_hash_pending', $payload_hash );
			}

			$over_items = count( $current ) >= $max_items;
			$over_bytes = $max_bytes > 0 && ! empty( $current ) && ( $current_bytes + $size ) > $max_bytes;
			if ( $over_items || $over_bytes ) {
				$chunks[]      = $current;
				$current       = array();
				$current_bytes = 0;
			}

			$current[]      = $prepared;
			$current_bytes += $size;
		}

		if ( ! empty( $current ) ) {
			$chunks[] = $current;
		}

		return array( 'chunks' => $chunks, 'skipped' => $skipped, 'unchanged' => $unchanged, 'left_out' => $left_out );
	}

	/**
	 * Send one already-prepared chunk of products to the connector, queued.
	 *
	 * @param array $product_data Output of prepare_product_export_chunks()['chunks'][n].
	 * @return array|WP_Error Connector response (job id when queued).
	 */
	public function sync_prepared_products_bulk_sync_queued( array $product_data ) {
		if ( empty( $product_data ) ) {
			return new WP_Error( 'no_valid_products', __( 'No valid products to sync', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$payload = array(
			'products'             => $product_data,
			'odoo_server_version' => $this->get_odoo_server_version_formatted(),
		);

		$this->log_product_export_payload_before_request( 'POST /products/bulk-sync (queued)', $payload );

		// Send queued request to connector: it will respond with middleware job id.
		return $this->middleware_request( 'POST', '/products/bulk-sync', $payload, 1 );
	}

	/**
	 * Log prepared product export JSON before sending to middleware (debugging).
	 *
	 * Disable: `add_filter( 'erp7sync_log_product_export_payload', '__return_false' );`
	 * Max size: filter `erp7sync_log_product_export_payload_max_chars` (default 100000).
	 *
	 * @param string $label   Context label for the log line.
	 * @param array  $payload Data to JSON-encode (e.g. bulk-sync body or single product array).
	 */
	protected function log_product_export_payload_before_request( $label, array $payload ) {
		if ( ! apply_filters( 'erp7sync_log_product_export_payload', true, $label, $payload ) ) {
			return;
		}
		$json = erp7sync_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Pre-export log: could not JSON-encode payload — %s' ), $label ), 'product' );
			return;
		}
		$max   = max( 5000, (int) apply_filters( 'erp7sync_log_product_export_payload_max_chars', 100000 ) );
		$len   = strlen( $json );
		$suffix = '';
		if ( $len > $max ) {
			$json   = substr( $json, 0, $max );
			$suffix = sprintf( ' …[truncated, original %d bytes]', $len );
		}
		$this->logger->info( sprintf( erp7sync_log_text( 'Pre-export %s (%s bytes)%s: %s' ), $label, $len, $suffix, $json ), 'product' );
	}

	/**
	 * Queue a single order export via connector POST /orders/sync with X-Queue: 1.
	 *
	 * Used by the API queue worker (same async contract as legacy): middleware returns job_id,
	 * WordPress stores it on the queue row, webhook completes _odoo_order_id / meta updates.
	 *
	 * Do not use this for interactive JSON-RPC order creation (use {@see sync_order()} / sync_order_json2).
	 *
	 * @param int|WC_Order $order Order ID or object.
	 * @return array|WP_Error Connector response (queued + job id) or error.
	 */
	private function sync_products_json2( $products ) {
		if ( empty( $products ) || ! is_array( $products ) ) {
			return new WP_Error( 'invalid_products', __( 'Products must be provided as an array', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$results = array(
			'success' => true,
			'data'    => array(),
			'errors'  => array(),
		);

		// Do NOT send X-Queue on every callmethod during product sync: the flow needs synchronous Odoo IDs
		// (create/search/read/write). Queued RPC responses are not record IDs — create_record would mis-read them.

		foreach ( $products as $product ) {
			if ( is_numeric( $product ) ) {
				$product = wc_get_product( $product );
			}

			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
				$this->logger->warning( erp7sync_log_text( 'Invalid product object encountered during sync' ), 'api' );
				continue;
			}

			// When a variation is saved, sync the parent variable product so we have variation-level price/stock
			// and update the correct product.product in Odoo (not template or wrong record).
			if ( $product->is_type( 'variation' ) ) {
				$parent_id = $product->get_parent_id();
				if ( $parent_id ) {
					$parent = wc_get_product( $parent_id );
					if ( $parent && $parent->is_type( 'variable' ) ) {
						$product = $parent;
						$this->logger->info( sprintf( erp7sync_log_text( '[Sync] Variation save: syncing parent variable product %d for correct variant price/stock' ), $product->get_id() ), 'api' );
					}
				}
			}

			try {
				$product_data = $this->prepare_product_data( $product );
				$this->log_product_export_payload_before_request(
					sprintf( 'product WC #%d (%s) before sync_single_product_json2', $product->get_id(), $product->get_type() ),
					$product_data
				);
				$result = $this->sync_single_product_json2( $product, $product_data );

				if ( is_wp_error( $result ) ) {
					// Log it here, where the reason is still known. Collecting it
					// into 'errors' was not enough: callers read 'message', which
					// this method never sets, so the reason reached nobody.
					$this->logger->error(
						sprintf(
							erp7sync_log_text( 'Product export failed for WC #%d: [%s] %s' ),
							$product->get_id(),
							$result->get_error_code(),
							$result->get_error_message()
						),
						'api'
					);
					$results['errors'][] = $result->get_error_message();
					$results['success']  = false;
					continue;
				}

				// Fixed: Only set _odoo_product_id on parent products, not variations
				// Variations should only have _odoo_variation_id
				$is_variation = $product->is_type( 'variation' );
				
				// Odoo took the template but refused some variants. The links
				// below are still right and are kept, but the product is not
				// recorded as exported: with the hash stored, the next bulk export
				// skipped it as "unchanged since last sync" and the refused
				// variants were never sent again.
				$erp7sync_variant_errors = ! empty( $result['variant_errors'] ) && is_array( $result['variant_errors'] ) ? $result['variant_errors'] : array();

				if ( isset( $result['template_id'] ) && ! $is_variation ) {
					update_post_meta( $product->get_id(), '_odoo_product_id', absint( $result['template_id'] ) );
					update_post_meta( $product->get_id(), '_odoo_synced', 'yes' );
					update_post_meta( $product->get_id(), '_odoo_synced_date', current_time( 'mysql' ) );

					if ( $erp7sync_variant_errors ) {
						// Odoo no longer holds what the last accepted export sent,
						// so neither the hash nor the price and stock baselines may
						// stand for it.
						delete_post_meta( $product->get_id(), '_erp7sync_export_hash' );
						delete_post_meta( $product->get_id(), '_erp7sync_export_hash_pending' );
						delete_post_meta( $product->get_id(), '_erp7sync_export_sent_values' );
					} else {
						// Odoo has confirmed this push, so record it the same way the
						// queued path does once its webhook lands.
						//
						// Only the queued path ever wrote this, and the dashboard
						// counts exports by it — so a store exporting synchronously
						// showed "0 exported" however many products it had sent, and
						// the unchanged-payload check had no baseline to compare
						// against either.
						if ( function_exists( 'erp7sync_export_payload_hash' ) ) {
							$erp7sync_sync_hash = erp7sync_export_payload_hash( $product_data );
							if ( '' !== $erp7sync_sync_hash ) {
								update_post_meta( $product->get_id(), '_erp7sync_export_hash', $erp7sync_sync_hash );
								delete_post_meta( $product->get_id(), '_erp7sync_export_hash_pending' );
							}
						}
						// Same reasoning for the per-field baselines the export uses
						// to decide whether price and stock are worth sending again.
						if ( function_exists( 'erp7sync_remember_exported_values' ) ) {
							$erp7sync_sent = get_post_meta( $product->get_id(), '_erp7sync_export_sent_values', true );
							if ( is_array( $erp7sync_sent ) && $erp7sync_sent ) {
								erp7sync_remember_exported_values( $product->get_id(), $erp7sync_sent );
								delete_post_meta( $product->get_id(), '_erp7sync_export_sent_values' );
							}
						}
					}

					// Clean up any incorrect _odoo_variation_id on parent products (should only be on variations)
					if ( $product->is_type( 'variable' ) ) {
						delete_post_meta( $product->get_id(), '_odoo_variation_id' );
					}
				}

				if ( isset( $result['variant_id'] ) ) {
					update_post_meta( $product->get_id(), '_odoo_variation_id', absint( $result['variant_id'] ) );
					
					// Fixed: Clean up any incorrect _odoo_product_id from variations
					if ( $is_variation ) {
						delete_post_meta( $product->get_id(), '_odoo_product_id' );
					}
				}

				if ( isset( $result['variations'] ) && is_array( $result['variations'] ) ) {
					foreach ( $result['variations'] as $variation_result ) {
						if ( isset( $variation_result['woo_id'] ) && isset( $variation_result['variant_id'] ) ) {
							update_post_meta( $variation_result['woo_id'], '_odoo_variation_id', absint( $variation_result['variant_id'] ) );
							update_post_meta( $variation_result['woo_id'], '_odoo_synced', 'yes' );
							update_post_meta( $variation_result['woo_id'], '_odoo_synced_date', current_time( 'mysql' ) );
						}
					}
				}

				if ( $erp7sync_variant_errors ) {
					$erp7sync_variant_message = sprintf(
						/* translators: 1: product name, 2: product id, 3: what Odoo said for each variant */
						__( 'Odoo refused some variants of %1$s (#%2$d): %3$s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$product->get_name(),
						$product->get_id(),
						implode( '; ', $erp7sync_variant_errors )
					);
					$this->logger->error( $erp7sync_variant_message, 'api' );
					$results['errors'][] = $erp7sync_variant_message;
					$results['success']  = false;
				}

				$results['data'][] = $result;
			} catch ( Exception $e ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Error preparing product data: %s' ), $e->getMessage() ), 'api' );
				$results['errors'][] = $e->getMessage();
				$results['success']  = false;
				continue;
			}
		}

		return $results;
	}

	/**
	 * JSON-2: Sync customers directly to Odoo.
	 *
	 * @param array $customers Customer objects or IDs.
	 * @return array|WP_Error
	 */

	/**
	 * Queue a single order export via connector POST /orders/sync with X-Queue: 1.
	 *
	 * Used by the API queue worker (same async contract as legacy): middleware returns job_id,
	 * WordPress stores it on the queue row, webhook completes _odoo_order_id / meta updates.
	 *
	 * Do not use this for interactive JSON-RPC order creation (use {@see sync_order()} / sync_order_json2).
	 *
	 * @param int|WC_Order $order Order ID or object.
	 * @return array|WP_Error Connector response (queued + job id) or error.
	 */
	/**
	 * Send several WooCommerce orders to the connector in one queued request.
	 *
	 * One order per request costs about eight Odoo calls — customer, two
	 * duplicate checks, SKUs, create, read back, confirm — and Odoo Online
	 * answers "Too Many Requests" long before a few thousand orders are through.
	 * A batch does each lookup once for all of them.
	 *
	 * @param WC_Order[] $orders   Orders to export.
	 * @param int[]      $sent     Filled with the WooCommerce ids actually sent.
	 * @param array      $rejected Filled with id => reason for orders left out.
	 * @return array|WP_Error Job wrapper when queued, or WP_Error.
	 */
	public function sync_orders_middleware_queued_bulk( array $orders, &$sent = null, &$rejected = null ) {
		$payloads = array();
		$sent     = array();
		$rejected = array();
		foreach ( $orders as $order ) {
			if ( is_numeric( $order ) ) {
				$order = wc_get_order( $order );
			}
			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				continue;
			}
			try {
				$order_data = $this->prepare_order_data( $order );
			} catch ( Exception $e ) {
				// Reported per order: the caller must not mark this one as sent.
				$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: prepare_order_data failed: %s' ), $order->get_id(), $e->getMessage() ), 'order' );
				$rejected[ $order->get_id() ] = $e->getMessage();
				continue;
			}
			$order_data = $this->normalize_order_datetime_fields( $order_data );
			$order_data = $this->sanitize_order_datetime_fields( $order_data );
			$order_data['odoo_server_version'] = $this->get_odoo_server_version_formatted();
			$payloads[] = $order_data;
			$sent[]     = $order->get_id();
		}

		if ( empty( $payloads ) ) {
			return new WP_Error( 'no_orders', __( 'No orders could be prepared for export', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$payloads = $this->drop_missing_mapped_ids_from_payloads( $payloads );

		$this->logger->info( sprintf( erp7sync_log_text( 'Preparing %d orders to send to Odoo…' ), count( $payloads ) ), 'order' );
		return $this->middleware_request( 'POST', '/orders/sync/bulk', array( 'orders' => $payloads ), 1 );
	}

	public function sync_order_middleware_queued( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return new WP_Error( 'invalid_order', __( 'Invalid order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$order_id = $order->get_id();
		$this->logger->info( sprintf( erp7sync_log_text( 'Preparing order #%d to send to Odoo…' ), $order_id ), 'order' );

		try {
			$order_data = $this->prepare_order_data( $order );
		} catch ( Exception $e ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: prepare_order_data failed: %s' ), $order_id, $e->getMessage() ), 'order' );
			return new WP_Error( 'prepare_order_failed', $e->getMessage() );
		}

		$order_data = $this->normalize_order_datetime_fields( $order_data );
		$order_data = $this->sanitize_order_datetime_fields( $order_data );
		// Legacy connector merges version into JSON body for /orders/sync.
		$order_data['odoo_server_version'] = $this->get_odoo_server_version_formatted();
		$order_data = $this->drop_missing_mapped_ids_from_payloads( array( $order_data ) )[0];

		return $this->middleware_request( 'POST', '/orders/sync', $order_data, 1 );
	}

	/**
	 * The mapped fields of order payloads, less the ids Odoo does not have.
	 *
	 * @param array[] $payloads Order payloads as prepare_order_data() builds them.
	 * @return array[] The same payloads, in the same order.
	 */
	private function drop_missing_mapped_ids_from_payloads( array $payloads ) {
		$sets = array();
		foreach ( $payloads as $i => $payload ) {
			if ( ! empty( $payload['custom_fields'] ) && is_array( $payload['custom_fields'] ) ) {
				$sets[ (int) ( $payload['woo_id'] ?? 0 ) . '#' . $i ] = $payload['custom_fields'];
			}
		}
		if ( empty( $sets ) ) {
			return $payloads;
		}
		foreach ( $this->drop_missing_mapped_ids( 'sale.order', $sets ) as $key => $fields ) {
			$i = (int) substr( (string) $key, strpos( (string) $key, '#' ) + 1 );
			if ( empty( $fields ) ) {
				unset( $payloads[ $i ]['custom_fields'] );
			} else {
				$payloads[ $i ]['custom_fields'] = $fields;
			}
		}
		return $payloads;
	}

	/**
	 * Mapped fields less the record ids that do not exist in Odoo.
	 *
	 * A mapping can send a fixed id, such as the salesperson's user id, and the
	 * id can be wrong: a user that was deleted, or one typed from another
	 * database. Odoo then refuses the whole order, with a message about a
	 * record being deleted that says nothing about the mapping, and the order
	 * never reaches Odoo. Leaving the field out lets Odoo fill in its own value
	 * and the order goes through; the log names the field and the id.
	 *
	 * Odoo is asked once per model the ids belong to, for every set at once, so
	 * a batch of orders costs one read and not one per order. Archived records
	 * count as existing: Odoo accepts them. Whatever cannot be checked, because
	 * Odoo did not answer or the field types are unknown, is sent as before.
	 *
	 * @param string $model Odoo model the fields belong to, e.g. sale.order.
	 * @param array  $sets  Field => value arrays, keyed by what the log calls them (an order id).
	 * @return array The same sets, with the same keys.
	 */
	public function drop_missing_mapped_ids( $model, array $sets ) {
		$wanted = array();
		foreach ( $sets as $fields ) {
			foreach ( (array) $fields as $field => $value ) {
				if ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 ) {
					$wanted[ (string) $field ] = true;
				}
			}
		}
		if ( empty( $wanted ) ) {
			return $sets;
		}

		$relations = array_intersect_key( $this->many2one_relations( $model ), $wanted );
		if ( empty( $relations ) ) {
			return $sets;
		}

		$ids = array();
		foreach ( $sets as $fields ) {
			foreach ( $relations as $field => $relation ) {
				if ( isset( $fields[ $field ] ) && isset( $wanted[ $field ] ) && is_scalar( $fields[ $field ] ) && ctype_digit( (string) $fields[ $field ] ) ) {
					$ids[ $relation ][ (int) $fields[ $field ] ] = true;
				}
			}
		}

		$missing = array();
		foreach ( $ids as $relation => $asked ) {
			$asked = array_keys( $asked );
			sort( $asked );
			// Naming "active" in the domain is what makes Odoo count archived
			// records too: the connector passes no context but the language.
			// A model with no such field refuses that domain, so it is asked
			// whether it has one; not knowing, nothing is checked.
			$relation_fields = $this->model_fields( $relation );
			if ( null === $relation_fields ) {
				continue;
			}
			$domain = array( array( 'id', 'in', $asked ) );
			if ( isset( $relation_fields['active'] ) ) {
				$domain[] = array( 'active', 'in', array( true, false ) );
			}
			$found = $this->id_list( $this->call_method( $relation, 'search', array( $domain ) ) );
			// No clear answer: nothing is left out on a guess.
			if ( null === $found ) {
				continue;
			}
			$missing[ $relation ] = array_flip( array_diff( $asked, $found ) );
		}

		foreach ( $sets as $label => $fields ) {
			foreach ( $relations as $field => $relation ) {
				if ( ! isset( $fields[ $field ], $missing[ $relation ] ) || ! is_scalar( $fields[ $field ] ) ) {
					continue;
				}
				$id = (int) $fields[ $field ];
				if ( isset( $missing[ $relation ][ $id ] ) ) {
					unset( $sets[ $label ][ $field ] );
					$this->logger->warning(
						sprintf(
							/* translators: 1: WooCommerce order id, 2: Odoo field, 3: record id, 4: Odoo model */
							erp7sync_log_text( 'Order %1$s: the Field Mapping sends %2$s = %3$d, but Odoo has no %4$s with that id, so it is left out and Odoo fills in its own. Correct the id in the mapping rule.' ),
							strtok( (string) $label, '#' ),
							$field,
							$id,
							$relation
						),
						'order'
					);
				}
			}
		}
		return $sets;
	}

	/**
	 * A search's answer as a list of ids, or null when it is not one.
	 *
	 * An error can come back as something other than a WP_Error, and read as
	 * "none of these exist" it would leave out ids that do.
	 *
	 * @param mixed $answer What call_method() returned.
	 * @return int[]|null
	 */
	private function id_list( $answer ) {
		if ( ! is_array( $answer ) || array_values( $answer ) !== $answer ) {
			return null;
		}
		foreach ( $answer as $id ) {
			if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) {
				return null;
			}
		}
		return array_map( 'intval', $answer );
	}

	/**
	 * Many2one fields of a model and the model each points to.
	 *
	 * @param string $model Odoo model.
	 * @return array<string,string> Field => related model; empty when unknown.
	 */
	private function many2one_relations( $model ) {
		$relations = array();
		foreach ( (array) $this->model_fields( $model ) as $field => $meta ) {
			if ( 'many2one' === ( $meta['type'] ?? '' ) && ! empty( $meta['relation'] ) ) {
				$relations[ (string) $field ] = (string) $meta['relation'];
			}
		}
		return $relations;
	}

	/**
	 * A model's fields with their type, and for a many2one its model.
	 *
	 * Read once with fields_get and kept for a day, against the connection it
	 * was read from, like the field picker's list. That list is not reused:
	 * it keeps only the fields offered for mapping, and a mapping made before
	 * it existed may name any field.
	 *
	 * @param string $model Odoo model.
	 * @return array<string,array>|null Field => array( type, relation ); null when Odoo could not say.
	 */
	private function model_fields( $model ) {
		$cache_key   = 'erp7sync_model_fields_' . md5( (string) $model );
		$fingerprint = function_exists( 'erp7sync_odoo_connection_fingerprint' ) ? erp7sync_odoo_connection_fingerprint() : '';
		$cached      = get_transient( $cache_key );
		if ( is_array( $cached ) && ( $cached['fingerprint'] ?? null ) === $fingerprint && isset( $cached['fields'] ) && is_array( $cached['fields'] ) ) {
			return $cached['fields'];
		}

		$result = $this->call_method( $model, 'fields_get', array( array(), array( 'attributes' => array( 'type', 'relation' ) ) ) );
		if ( is_wp_error( $result ) || ! is_array( $result ) || empty( $result ) || array_values( $result ) === $result ) {
			return null;
		}
		$fields = array();
		foreach ( $result as $field => $meta ) {
			if ( is_array( $meta ) && isset( $meta['type'] ) ) {
				$fields[ (string) $field ] = array_filter( array( 'type' => (string) $meta['type'], 'relation' => (string) ( $meta['relation'] ?? '' ) ), 'strlen' );
			}
		}
		if ( empty( $fields ) ) {
			return null;
		}
		set_transient( $cache_key, array( 'fingerprint' => $fingerprint, 'fields' => $fields ), DAY_IN_SECONDS );
		return $fields;
	}

	/**
	 * Get customer by email only (without updating customer data).
	 *
	 * @param string $email Customer email.
	 * @return array|WP_Error Customer data with odoo_id or WP_Error.
	 */
	private function get_customer_by_email_only( $email ) {
		if ( empty( $email ) ) {
			return new WP_Error( 'missing_email', __( 'Customer email is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$conditions = array( array( 'email', '=', $email ) );

		// Add company condition if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$existing_ids = $this->search_records( 'res.partner', $conditions, 1 );
		if ( is_wp_error( $existing_ids ) ) {
			return $existing_ids;
		}

		if ( ! empty( $existing_ids ) ) {
			$partner_id = absint( $existing_ids[0] );
			return array(
				'success' => true,
				'odoo_id' => $partner_id,
			);
		}

		// Customer doesn't exist
		return array(
			'success' => true,
			'odoo_id' => 0,
		);
	}

	/**
	 * The company an order was placed for, and the person under it.
	 *
	 * A checkout's "Company name" used to be dropped: the person became a
	 * private customer and took the invoice, so a pharmacy got invoices in an
	 * employee's name — no use for its books or for Peppol. With "Invoice the
	 * billing company" on, the company is found by VAT number, then by name
	 * ignoring case, or created; the person is found or added under it; and the
	 * caller gives the company the invoice. The connector's queued export does
	 * the same (services/companyPartner.js there), so both paths agree.
	 *
	 * The person is looked up under the company only. A private contact they
	 * already have is left alone: it holds their private orders, and they may
	 * still place some.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $email       The customer's email.
	 * @param string   $person_name First and last name.
	 * @return array{company_id:int,person_id:int}|null|WP_Error Null when this is not a company order.
	 */
	private function resolve_order_company_partner( $order, $email, $person_name ) {
		return $this->resolve_company_partner(
			array(
				'company'   => (string) $order->get_billing_company(),
				'vat'       => function_exists( 'erp7sync_order_billing_vat' ) ? erp7sync_order_billing_vat( $order ) : '',
				'address_1' => $order->get_billing_address_1(),
				'address_2' => $order->get_billing_address_2(),
				'city'      => $order->get_billing_city(),
				'postcode'  => $order->get_billing_postcode(),
				'country'   => $order->get_billing_country(),
				'state'     => $order->get_billing_state(),
				'phone'     => $order->get_billing_phone(),
				'label'     => sprintf( 'Order %d', $order->get_id() ),
			),
			$email,
			$person_name
		);
	}

	/**
	 * Find or create a company and the person under it, from a billing address.
	 *
	 * Shared by the order export and the Customers export, so a customer and
	 * their orders land on the same company and the same contact in Odoo.
	 *
	 * @param array  $billing     Keys: company, vat (as typed), address_1, address_2,
	 *                            city, postcode, country, state, phone, and label
	 *                            ("Order 12", "Customer a@b.c") for the log.
	 * @param string $email       The person's email.
	 * @param string $person_name First and last name.
	 * @return array{company_id:int,person_id:int}|null|WP_Error Null when the setting is off or there is no company name.
	 */
	private function resolve_company_partner( array $billing, $email, $person_name ) {
		if ( ! function_exists( 'erp7sync_customer_company_from_billing' ) || ! erp7sync_customer_company_from_billing() ) {
			return null;
		}
		$name = trim( preg_replace( '/\s+/', ' ', (string) ( $billing['company'] ?? '' ) ) );
		if ( '' === $name ) {
			return null;
		}
		$label = (string) ( $billing['label'] ?? '' );
		// As Odoo compares it: upper case, without the spaces and dots a checkout lets through.
		$vat = strtoupper( preg_replace( '/[\s.\-\/]+/', '', (string) ( $billing['vat'] ?? '' ) ) );

		$company_scope = array();
		if ( class_exists( 'ERP7Sync_Company_Helper' ) && 1 == get_option( '_erp7sync_is_multi_company' ) ) {
			$erp7sync_cid = ERP7Sync_Company_Helper::get_current_company_id();
			if ( ! empty( $erp7sync_cid ) ) {
				$company_scope = array( 'company_id' => (int) $erp7sync_cid );
			}
		}
		// Top-level partners, not only those flagged is_company: Odoo 20 sets the
		// flag itself (read-only there, true once a partner has a VAT number), so
		// a company created without a VAT number stays false, and demanding the
		// flag created it again on every order. Flagged rows are preferred.
		$companies_only = array( array( 'parent_id', '=', false ) );
		$companies_first = static function ( $rows ) {
			$rows = is_array( $rows ) ? $rows : array();
			usort(
				$rows,
				static function ( $a, $b ) {
					return (int) ! empty( $b['is_company'] ) - (int) ! empty( $a['is_company'] );
				}
			);
			return $rows;
		};
		// Odoo answers false for an empty VAT; a namesake with a different number is someone else.
		$row_vat = static function ( $row ) {
			return empty( $row['vat'] ) ? '' : strtoupper( preg_replace( '/[\s.\-\/]+/', '', (string) $row['vat'] ) );
		};

		$company = null;
		if ( '' !== $vat ) {
			$rows = $this->search_read( 'res.partner', array_merge( array( array( 'vat', '=', $vat ) ), $companies_only ), array( 'id', 'vat', 'is_company' ), 10 );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$rows = $companies_first( $rows );
			if ( ! empty( $rows[0]['id'] ) ) {
				$company = array( 'id' => absint( $rows[0]['id'] ), 'vat' => $row_vat( $rows[0] ) );
			}
		}
		if ( ! $company ) {
			$rows = $this->search_read( 'res.partner', array_merge( array( array( 'name', '=ilike', $name ) ), $companies_only ), array( 'id', 'vat', 'is_company' ), 10 );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$rows = $companies_first( $rows );
			foreach ( $rows as $row ) {
				if ( '' === $vat || '' === $row_vat( $row ) || $row_vat( $row ) === $vat ) {
					$company = array( 'id' => absint( $row['id'] ), 'vat' => $row_vat( $row ) );
					break;
				}
			}
		}

		if ( ! $company ) {
			$vals = array_merge(
				array(
					'name'          => $name,
					'is_company'    => true,
					'customer_rank' => 1,
					'street'        => (string) ( $billing['address_1'] ?? '' ),
					'street2'       => (string) ( $billing['address_2'] ?? '' ),
					'city'          => (string) ( $billing['city'] ?? '' ),
					'zip'           => (string) ( $billing['postcode'] ?? '' ),
				),
				$company_scope
			);
			$country_code = (string) ( $billing['country'] ?? '' );
			$country_id   = $country_code ? $this->get_country_id_by_code( $country_code ) : null;
			if ( $country_id ) {
				$vals['country_id'] = (int) $country_id;
				$state_id = ! empty( $billing['state'] ) ? $this->get_state_id_by_code( $billing['state'], $country_id, $country_code ) : null;
				if ( $state_id ) {
					$vals['state_id'] = (int) $state_id;
				}
			}
			$created = $this->create_record( 'res.partner', $vals );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$company = array( 'id' => absint( $created ), 'vat' => '' );
			$this->logger->info( sprintf( erp7sync_log_text( '%1$s: created company "%2$s" in Odoo as %3$d' ), $label, $name, $company['id'] ), 'api' );
		}

		// Written apart from the create: Odoo validates the number, and one it
		// refuses must not stop the company, or the order, existing.
		//
		// A refused number is remembered for a day. Every failed call counts
		// toward the connector's failing-store Slack digest and the store's alert
		// email, and the company stays without a number after a refusal, so each
		// later order offered the same typo again and failed again. A timeout,
		// rate limit or 5xx says nothing about the number and is not remembered.
		$erp7sync_refused_key = 'erp7sync_vat_refused_' . md5( $company['id'] . '|' . $vat );
		if ( '' !== $vat && '' === $company['vat'] && get_transient( $erp7sync_refused_key ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( '%1$s: VAT number %2$s was refused by Odoo for company %3$d in the last day; not offered again' ), $label, $vat, $company['id'] ), 'api' );
		} elseif ( '' !== $vat && '' === $company['vat'] ) {
			$written = $this->update_record( 'res.partner', array( $company['id'] ), array( 'vat' => $vat ) );
			if ( is_wp_error( $written ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( '%1$s: Odoo did not accept VAT number %2$s for company %3$d (%4$s); the company was kept without it' ), $label, $vat, $company['id'], $written->get_error_message() ), 'api' );
				$erp7sync_data   = $written->get_error_data();
				$erp7sync_status = is_array( $erp7sync_data ) && isset( $erp7sync_data['status'] ) ? (int) $erp7sync_data['status'] : 0;
				$erp7sync_brief  = 429 === $erp7sync_status || $erp7sync_status >= 500
					|| preg_match( '/timed? ?out|socket hang up|ECONN|cURL error (6|7|28|35|52|56)|Too Many Requests|Bad Gateway|Service Unavailable|Gateway Time/i', $written->get_error_message() );
				if ( ! $erp7sync_brief ) {
					set_transient( $erp7sync_refused_key, 1, DAY_IN_SECONDS );
				}
			}
		}

		$person_id = 0;
		$phone     = (string) ( $billing['phone'] ?? '' );
		if ( '' !== (string) $email ) {
			$rows = $this->search_read(
				'res.partner',
				array( array( 'parent_id', '=', $company['id'] ), array( 'type', '=', 'contact' ), array( 'email', '=ilike', $email ) ),
				array( 'id' ),
				1
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$person_id = ! empty( $rows[0]['id'] ) ? absint( $rows[0]['id'] ) : 0;
		} elseif ( '' !== erp7sync_phone_suffix( $phone ) ) {
			// No email on the order: their number says which of the company's
			// people they are. Compared on digits, as Odoo holds it however it was
			// typed; one that two of them share is neither.
			$rows = $this->search_read(
				'res.partner',
				array( array( 'parent_id', '=', $company['id'] ), array( 'type', '=', 'contact' ), array( 'phone', '!=', false ) ),
				array( 'id', 'phone' ),
				0
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$erp7sync_same = array();
			foreach ( $rows as $row ) {
				if ( erp7sync_phone_suffix( $row['phone'] ?? '' ) === erp7sync_phone_suffix( $phone ) ) {
					$erp7sync_same[] = absint( $row['id'] ?? 0 );
				}
			}
			$person_id = 1 === count( $erp7sync_same ) ? $erp7sync_same[0] : 0;
		}
		if ( ! $person_id ) {
			$person_vals = array(
				'name'      => '' !== $person_name ? $person_name : ( '' !== (string) $email ? (string) $email : $phone ),
				'phone'     => $phone,
				'type'      => 'contact',
				'parent_id' => $company['id'],
			);
			if ( '' !== (string) $email ) {
				$person_vals['email'] = (string) $email;
			}
			$created = $this->create_record( 'res.partner', array_merge( $person_vals, $company_scope ) );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$person_id = absint( $created );
			$this->logger->info( sprintf( erp7sync_log_text( '%1$s: added %2$s as contact %3$d of company %4$d' ), $label, '' !== (string) $email ? $email : $phone, $person_id, $company['id'] ), 'api' );
		}

		return array( 'company_id' => $company['id'], 'person_id' => $person_id );
	}

	/**
	 * Create or find an address contact (invoice or delivery) linked to a parent partner.
	 * Used for sale.order partner_invoice_id and partner_shipping_id.
	 *
	 * @param int    $parent_id Odoo res.partner ID of the main customer.
	 * @param string $type      'invoice' or 'delivery'.
	 * @param array  $address   Keys: name, street, street2, city, state, zip, country, phone (optional).
	 * @return int|WP_Error Odoo partner ID or WP_Error.
	 */
	private function ensure_order_address_contact( $parent_id, $type, $address ) {
		if ( empty( $parent_id ) || ! in_array( $type, array( 'invoice', 'delivery' ), true ) ) {
			return new WP_Error( 'invalid_args', __( 'Parent ID and type (invoice/delivery) are required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$name        = isset( $address['name'] ) ? trim( $address['name'] ) : '';
		$street      = isset( $address['street'] ) ? trim( $address['street'] ) : '';
		$street2     = isset( $address['street2'] ) ? trim( $address['street2'] ) : '';
		$city        = isset( $address['city'] ) ? trim( $address['city'] ) : '';
		$zip         = isset( $address['zip'] ) ? trim( $address['zip'] ) : '';
		$country_code = isset( $address['country'] ) ? trim( $address['country'] ) : '';

		$display_name = $name !== '' ? $name : ( 'invoice' === $type ? __( 'Invoice Address', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) : __( 'Delivery Address', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );

		$country_id = ! empty( $country_code ) ? $this->get_country_id_by_code( $country_code ) : null;
		// WC state is a string (code or name); Odoo uses state_id (many2one to res.country.state). Resolve WC → Odoo state ID only; never send WC state value to Odoo.
		$state_id = ( $country_id && ! empty( $address['state'] ) )
			? $this->get_state_id_by_code( trim( $address['state'] ), $country_id, $country_code )
			: null;

		// Same customer, same address: the same contact. Asking Odoo for a
		// contact equal on every field made a new pair of contacts on each
		// order (reported on Odoo 19, Mexico): Odoo's "=" is exact, so an empty
		// street2 sent as '' against the false Odoo holds, a capital letter
		// fixed in Odoo, or a street Odoo saved in its own format, and nothing
		// matched. Now this customer's contacts of the type are read once and
		// compared here, ignoring case, spacing and empty-versus-false; and the
		// contact made for an address is remembered, so it is found again
		// whatever Odoo did to it on save. A different address still gets a
		// contact of its own, so an order already placed keeps pointing at the
		// address it was sent to.
		$want = array(
			'name'       => $display_name,
			'street'     => $street,
			'street2'    => $street2,
			'city'       => $city,
			'zip'        => $zip,
			'country_id' => $country_id ? (int) $country_id : 0,
			'state_id'   => $state_id ? (int) $state_id : 0,
		);
		$remember_key = 'erp7sync_order_addr_' . (int) $parent_id;
		$fingerprint  = md5( strtolower( wp_json_encode( array( $type, $display_name, $street, $street2, $city, $zip, $country_code, isset( $address['state'] ) ? trim( (string) $address['state'] ) : '' ) ) ) );
		$remembered   = get_option( $remember_key, array() );
		$remembered   = is_array( $remembered ) ? $remembered : array();

		$domain = array(
			array( 'parent_id', '=', (int) $parent_id ),
			array( 'type', '=', $type ),
		);
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					$domain[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}
		$candidates = $this->search_read( 'res.partner', $domain, array( 'id', 'name', 'street', 'street2', 'city', 'zip', 'country_id', 'state_id' ), 200, 0, 'id asc' );
		$candidates = is_wp_error( $candidates ) ? array() : (array) $candidates;

		$remember = static function ( $id ) use ( $remember_key, $remembered, $fingerprint ) {
			$remembered[ $fingerprint ] = (int) $id;
			update_option( $remember_key, $remembered, false );
			return absint( $id );
		};

		// The contact made for this address before, if it still exists.
		$known = isset( $remembered[ $fingerprint ] ) ? (int) $remembered[ $fingerprint ] : 0;
		if ( $known ) {
			foreach ( $candidates as $row ) {
				if ( (int) ( $row['id'] ?? 0 ) === $known ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order address: Using existing %s contact ID %d for parent %d (address matches)' ), $type, $known, $parent_id ), 'api' );
					return absint( $known );
				}
			}
		}

		foreach ( $candidates as $row ) {
			if ( $this->address_contact_matches( $row, $want ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order address: Using existing %s contact ID %d for parent %d (address matches)' ), $type, (int) $row['id'], $parent_id ), 'api' );
				return $remember( $row['id'] );
			}
		}

		// The same address with no state yet (made before state sync): give it
		// the state and reuse it, rather than adding a contact beside it.
		if ( $state_id ) {
			foreach ( $candidates as $row ) {
				if ( $this->address_contact_matches( $row, array_merge( $want, array( 'state_id' => 0 ) ) ) ) {
					$this->update_record( 'res.partner', $row['id'], array( 'state_id' => (int) $state_id ) );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order address: Backfilled state_id on existing %s contact ID %d for parent %d' ), $type, (int) $row['id'], $parent_id ), 'api' );
					return $remember( $row['id'] );
				}
			}
		}

		// Name or address different from any existing contact: create new billing/shipping record.
		$vals = array(
			'parent_id' => (int) $parent_id,
			'type'      => $type,
			'name'      => $display_name,
			'street'    => $street,
			'street2'   => $street2,
			'city'      => $city,
			'zip'       => $zip,
		);
		if ( ! empty( $address['phone'] ) ) {
			$vals['phone'] = trim( $address['phone'] );
		}
		if ( $country_id ) {
			$vals['country_id'] = (int) $country_id;
		}
		// Odoo res.partner state_id is many2one to res.country.state; must be integer ID.
		if ( $state_id ) {
			$vals['state_id'] = (int) $state_id;
		}
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		$partner_id = $this->create_record( 'res.partner', $vals );
		if ( is_wp_error( $partner_id ) ) {
			return $partner_id;
		}
		$this->logger->info( sprintf( erp7sync_log_text( 'Order address: Created %s contact ID %d for parent %d' ), $type, $partner_id, $parent_id ), 'api' );
		return $remember( $partner_id );
	}

	/**
	 * The customer's own address book: one invoice and one delivery contact,
	 * kept current.
	 *
	 * Deliberately not ensure_order_address_contact(). That one matches on the
	 * whole address and creates a contact whenever nothing matches, which is
	 * right for an order — a sale order already placed has to keep pointing at
	 * the address it was shipped to. Pointed at a customer save it produced the
	 * behaviour that was reported: every edit of a billing address matched
	 * nothing and added another contact, so one customer reached six of them
	 * and the oldest — the one Odoo showed — held the address they had moved
	 * away from.
	 *
	 * A contact is only rewritten in place while nothing points at it. Once a
	 * sale order or an invoice uses it, it belongs to that document: rewriting
	 * it moved an order's invoice to the customer's new address, the very thing
	 * the order matcher keeps separate contacts to avoid. So a used contact is
	 * left as it is and the new address gets a contact of its own, and a
	 * contact that already holds the new address is reused without a write.
	 *
	 * @param int    $parent_id Odoo res.partner ID of the customer.
	 * @param string $type      'invoice' or 'delivery'.
	 * @param array  $address   name, street, street2, city, state, zip, country, phone.
	 * @return int|WP_Error Contact ID.
	 */
	private function ensure_customer_address_contact( $parent_id, $type, $address ) {
		if ( empty( $parent_id ) || ! in_array( $type, array( 'invoice', 'delivery' ), true ) ) {
			return new WP_Error( 'invalid_args', __( 'Parent ID and type (invoice/delivery) are required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$name         = isset( $address['name'] ) ? trim( $address['name'] ) : '';
		$street       = isset( $address['street'] ) ? trim( $address['street'] ) : '';
		$street2      = isset( $address['street2'] ) ? trim( $address['street2'] ) : '';
		$city         = isset( $address['city'] ) ? trim( $address['city'] ) : '';
		$zip          = isset( $address['zip'] ) ? trim( $address['zip'] ) : '';
		$country_code = isset( $address['country'] ) ? trim( $address['country'] ) : '';

		$display_name = '' !== $name
			? $name
			: ( 'invoice' === $type
				? __( 'Invoice Address', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				: __( 'Delivery Address', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );

		$vals = array(
			'type'    => $type,
			'name'    => $display_name,
			'street'  => $street,
			'street2' => $street2,
			'city'    => $city,
			'zip'     => $zip,
		);
		if ( ! empty( $address['phone'] ) ) {
			$vals['phone'] = trim( $address['phone'] );
		}

		$country_id = '' !== $country_code ? $this->get_country_id_by_code( $country_code ) : null;
		if ( $country_id ) {
			$vals['country_id'] = (int) $country_id;
		}
		// Clear a stale state when the new address has none, rather than leaving
		// the previous one attached to a different country.
		$state_id = ( $country_id && ! empty( $address['state'] ) )
			? $this->get_state_id_by_code( trim( $address['state'] ), $country_id, $country_code )
			: null;
		$vals['state_id'] = $state_id ? (int) $state_id : false;

		// This parent's contacts came back with the tick's batch read,
		// including the common answer "it has none" — true of every customer
		// created during the tick, and what used to cost a call each to learn.
		$erp7sync_existing = null;
		if ( array_key_exists( (int) $parent_id, $this->erp7sync_batch_contacts_by_parent ) ) {
			$erp7sync_existing = array();
			foreach ( $this->erp7sync_batch_contacts_by_parent[ (int) $parent_id ] as $erp7sync_child ) {
				if ( ( $erp7sync_child['type'] ?? '' ) === $type ) {
					$erp7sync_existing[] = $erp7sync_child;
				}
			}
		}
		if ( null === $erp7sync_existing ) {
			$erp7sync_existing = $this->search_read(
				'res.partner',
				array(
					array( 'parent_id', '=', (int) $parent_id ),
					array( 'type', '=', $type ),
				),
				array( 'id', 'name', 'street', 'street2', 'city', 'zip', 'country_id', 'state_id' ),
				50,
				0,
				'id desc'
			);
		}
		$erp7sync_existing = is_wp_error( $erp7sync_existing ) ? array() : (array) $erp7sync_existing;

		if ( ! empty( $erp7sync_existing ) ) {
			// Already there: nothing to write, and nothing to create.
			foreach ( $erp7sync_existing as $erp7sync_row ) {
				if ( $this->address_contact_matches( $erp7sync_row, $vals ) ) {
					return absint( $erp7sync_row['id'] );
				}
			}

			$erp7sync_ids  = array_values( array_filter( array_map( 'absint', wp_list_pluck( $erp7sync_existing, 'id' ) ) ) );
			$erp7sync_used = $this->address_contacts_in_use( $erp7sync_ids, $type );

			// Newest first, so the contact kept current is the latest one the
			// customer's own saves produced, not an old order's.
			foreach ( $erp7sync_existing as $erp7sync_row ) {
				$erp7sync_id = absint( $erp7sync_row['id'] );
				if ( ! $erp7sync_id || isset( $erp7sync_used[ $erp7sync_id ] ) ) {
					continue;
				}
				$erp7sync_done = $this->update_record( 'res.partner', $erp7sync_id, $vals );
				if ( is_wp_error( $erp7sync_done ) ) {
					return $erp7sync_done;
				}
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Customer address: updated the %1$s contact %2$d for parent %3$d in place (no order or invoice uses it)' ), $type, $erp7sync_id, $parent_id ),
					'api'
				);
				return $erp7sync_id;
			}

			$this->logger->info(
				sprintf( erp7sync_log_text( 'Customer address: every %1$s contact of parent %2$d is used by an order or invoice, so the new address gets a contact of its own' ), $type, $parent_id ),
				'api'
			);
		}

		$vals['parent_id'] = (int) $parent_id;
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		$erp7sync_new = $this->create_record( 'res.partner', $vals );
		if ( is_wp_error( $erp7sync_new ) ) {
			return $erp7sync_new;
		}
		$this->logger->info( sprintf( erp7sync_log_text( 'Customer address: created the %1$s contact %2$d for parent %3$d' ), $type, $erp7sync_new, $parent_id ), 'api' );
		return absint( $erp7sync_new );
	}

	/**
	 * Whether an Odoo contact already holds this address.
	 *
	 * @param array $row  res.partner row from search_read.
	 * @param array $vals The address about to be written.
	 * @return bool
	 */
	private function address_contact_matches( $row, $vals ) {
		$text = static function ( $value ) {
			return strtolower( trim( preg_replace( '/\s+/u', ' ', is_string( $value ) ? $value : '' ) ) );
		};
		$m2o = static function ( $value ) {
			return is_array( $value ) ? absint( $value[0] ?? 0 ) : absint( $value );
		};
		foreach ( array( 'name', 'street', 'street2', 'city', 'zip' ) as $field ) {
			if ( $text( $row[ $field ] ?? '' ) !== $text( $vals[ $field ] ?? '' ) ) {
				return false;
			}
		}
		return $m2o( $row['country_id'] ?? 0 ) === absint( $vals['country_id'] ?? 0 )
			&& $m2o( $row['state_id'] ?? 0 ) === absint( $vals['state_id'] ?? 0 );
	}

	/**
	 * Which of these contacts a sale order or an invoice already points at.
	 *
	 * An invoice contact is checked against orders and invoices, a delivery
	 * contact against orders. When Odoo cannot be asked, every contact counts
	 * as used: a contact too many is harmless, an order's address rewritten
	 * is not.
	 *
	 * @param int[]  $ids  res.partner ids.
	 * @param string $type 'invoice' or 'delivery'.
	 * @return array Used ids as keys.
	 */
	private function address_contacts_in_use( array $ids, $type ) {
		$used = array();
		if ( empty( $ids ) ) {
			return $used;
		}
		$checks = 'invoice' === $type
			? array( array( 'sale.order', 'partner_invoice_id' ), array( 'account.move', 'partner_id' ) )
			: array( array( 'sale.order', 'partner_shipping_id' ) );
		foreach ( $checks as $check ) {
			list( $model, $field ) = $check;
			$rows = $this->search_read( $model, array( array( $field, 'in', $ids ) ), array( $field ), 0 );
			if ( is_wp_error( $rows ) ) {
				return array_fill_keys( $ids, true );
			}
			foreach ( (array) $rows as $row ) {
				$ref = $row[ $field ] ?? 0;
				$ref = is_array( $ref ) ? absint( $ref[0] ?? 0 ) : absint( $ref );
				if ( $ref ) {
					$used[ $ref ] = true;
				}
			}
		}
		return $used;
	}

	/**
	 * Which phone columns this Odoo actually has.
	 *
	 * phone_sanitized comes from the phone_validation module, which is not
	 * guaranteed, and Odoo 19 dropped res.partner.mobile. A search naming a
	 * column that is not there is refused outright, so this is asked of Odoo
	 * once and remembered rather than guessed from the version.
	 *
	 * @param bool $required Pass a failed probe on as an error, and do not settle
	 *                       for one remembered from before.
	 * @return array{sanitized:bool,mobile:bool}|WP_Error
	 */
	private function get_partner_phone_fields( $required = false ) {
		$cached = get_transient( 'erp7sync_partner_phone_fields' );
		if ( is_array( $cached ) && ! ( $required && ! empty( $cached['unknown'] ) ) ) {
			return $cached;
		}

		$fields = array(
			'sanitized' => false,
			'mobile'    => false,
		);

		$known = $this->call_method(
			'ir.model.fields',
			'search_read',
			array(
				array(
					array( 'model', '=', 'res.partner' ),
					array( 'name', 'in', array( 'phone_sanitized', 'mobile' ) ),
				),
				array(
					'fields' => array( 'name' ),
					'limit'  => 10,
				),
			)
		);

		if ( is_wp_error( $known ) || ! is_array( $known ) ) {
			// A failed probe is remembered only briefly: a connection that is down
			// for a minute must not cost phone matching for the next six hours, and
			// must not cost one extra call per order either.
			$fields['unknown'] = true;
			set_transient( 'erp7sync_partner_phone_fields', $fields, 5 * MINUTE_IN_SECONDS );
			if ( $required ) {
				return is_wp_error( $known ) ? $known : new WP_Error( 'phone_lookup_failed', __( 'Odoo could not be asked for the customer\'s phone number.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			return $fields;
		}

		foreach ( $known as $row ) {
			$name = is_array( $row ) ? ( $row['name'] ?? '' ) : '';
			if ( 'phone_sanitized' === $name ) {
				$fields['sanitized'] = true;
			}
			if ( 'mobile' === $name ) {
				$fields['mobile'] = true;
			}
		}

		set_transient( 'erp7sync_partner_phone_fields', $fields, 6 * HOUR_IN_SECONDS );
		return $fields;
	}

	/**
	 * The rows of res.partner matching a domain, with every phone column read back.
	 *
	 * @param array $conditions Odoo domain terms, ANDed.
	 * @param array $fields     From get_partner_phone_fields().
	 * @param bool  $required   Pass a failed lookup on as an error, rather than
	 *                          answering "nobody".
	 * @return array|WP_Error
	 */
	private function search_partner_phone_rows( $conditions, $fields, $required = false ) {
		$read = array( 'id', 'name', 'phone' );
		if ( $fields['mobile'] ) {
			$read[] = 'mobile';
		}
		if ( $fields['sanitized'] ) {
			$read[] = 'phone_sanitized';
		}

		$rows = $this->call_method(
			'res.partner',
			'search_read',
			array(
				$conditions,
				array(
					'fields' => $read,
					// Enough to tell one match from several, and to find a name
					// among them.
					'limit'  => 20,
				),
			)
		);

		if ( is_wp_error( $rows ) ) {
			if ( $required ) {
				return $rows;
			}
			// Matching on the phone is a fallback. A failure here means the order
			// creates a contact, which is what used to happen every time.
			$this->logger->warning( sprintf( erp7sync_log_text( 'Customer phone lookup failed, so the order will create a contact: %s' ), $rows->get_error_message() ), 'customer' );
			return array();
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The one Odoo customer carrying this number, or 0.
	 *
	 * Customers only, never their invoice or delivery contacts: the order export
	 * copies the number onto those children, so a lookup without parent_id =
	 * false matches a child, takes it for the customer, and grows the contact
	 * chain on every order.
	 *
	 * @param mixed $raw_phone The number the order carried.
	 * @param bool  $required  The number is all there is to go by, so a lookup
	 *                         that fails is an error. Read as "nobody", it would
	 *                         create the customer again, and a number on two
	 *                         contacts matches neither from then on.
	 * @param string $name     Given only for an order with nothing but its
	 *                         number: the customer's name, to tell apart
	 *                         contacts sharing it. The same name on the same
	 *                         number is not a guess, and without it a number
	 *                         once on two contacts gained another with every
	 *                         order. Of several with that name the oldest is
	 *                         taken, so that every order lands on the same one.
	 * @return int|WP_Error Odoo partner id, or 0 when there is no single answer.
	 */
	protected function find_partner_id_by_phone( $raw_phone, $required = false, $name = '' ) {
		$names = $this->partners_with_phone( $raw_phone, $required );
		if ( is_wp_error( $names ) ) {
			return $names;
		}

		$ids = array_keys( $names );
		if ( 1 === count( $ids ) ) {
			return $ids[0];
		}

		$wanted = $this->partner_name_key( $name );
		if ( '' !== $wanted ) {
			$same = array_keys( array_map( array( $this, 'partner_name_key' ), $names ), $wanted, true );
			if ( ! empty( $same ) ) {
				return min( $same );
			}
		}

		if ( count( $ids ) > 1 ) {
			// Never pick. A couple, a household and an office share a line, and
			// attaching one person's order to the other is invisible to the
			// merchant and cannot be undone, while a duplicate is visible and
			// mergeable. Logged with both ids so support can merge them in Odoo,
			// which is the only place that decision can be made correctly.
			$this->logger->warning( sprintf( erp7sync_log_text( 'A phone number matches more than one Odoo customer (%s), so a new contact was created rather than guessing which of them ordered. Merge them in Odoo to have the number match.' ), implode( ', ', $ids ) ), 'customer' );
		}

		return 0;
	}

	/**
	 * A name as a shop and Odoo would both write it: case and spacing aside.
	 *
	 * @param mixed $name Customer name.
	 * @return string
	 */
	private function partner_name_key( $name ) {
		$name = is_scalar( $name ) ? (string) $name : '';
		if ( function_exists( 'normalizer_normalize' ) ) {
			$name = (string) normalizer_normalize( $name );
		}
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}

	/**
	 * Every Odoo customer carrying this number.
	 *
	 * Separate from find_partner_id_by_phone() because two questions are asked
	 * of it: "who is this customer" wants the single answer, while "may I write
	 * this number onto that contact" needs to know whether anybody else has it
	 * already.
	 *
	 * @param mixed $raw_phone A number as a shop spells it.
	 * @return array Odoo partner id => name, customers only, in the companies
	 *               this store's lookups may match, re-checked on digits.
	 *               WP_Error only when $required.
	 */
	private function partners_with_phone( $raw_phone, $required = false ) {
		$suffix = erp7sync_phone_suffix( $raw_phone );
		if ( '' === $suffix ) {
			return array();
		}

		$fields = $this->get_partner_phone_fields( $required );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$rows = array();

		// The companies this store's lookups may match, as every other
		// res.partner lookup here asks for it. Worked out once and added to
		// each of the three domains below, because they are three ways of
		// asking the same question.
		//
		// Without it a number matched a contact belonging to a company the
		// store does not work in, and an order was attached to a sister
		// branch's customer who happens to share a line. It also made the
		// ambiguity guard below count those contacts: a number held once here
		// and once in another company looked like two matches, so it matched
		// neither and the order got a duplicate contact instead.
		$company = array();
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					$company[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		// Odoo's own E.164 column is the only thing that finds a contact whose
		// number Odoo stored with spaces or brackets.
		if ( $fields['sanitized'] ) {
			$rows = $this->search_partner_phone_rows(
				array_merge(
					array(
						array( 'phone_sanitized', 'like', '%' . $suffix ),
						array( 'parent_id', '=', false ),
					),
					$company
				),
				$fields,
				$required
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
		}

		// Without it, the exact spellings are all that can be asked for.
		if ( empty( $rows ) ) {
			$variants = erp7sync_phone_variants( $raw_phone );
			if ( ! empty( $variants ) ) {
				$rows = $this->search_partner_phone_rows(
					array_merge(
						array(
							array( 'phone', 'in', $variants ),
							array( 'parent_id', '=', false ),
						),
						$company
					),
					$fields,
					$required
				);
				if ( is_wp_error( $rows ) ) {
					return $rows;
				}
				if ( empty( $rows ) && $fields['mobile'] ) {
					$rows = $this->search_partner_phone_rows(
						array_merge(
							array(
								array( 'mobile', 'in', $variants ),
								array( 'parent_id', '=', false ),
							),
							$company
						),
						$fields,
						$required
					);
					if ( is_wp_error( $rows ) ) {
						return $rows;
					}
				}
			}
		}

		// The sanitized search is a suffix match on a string, so it also accepts a
		// longer number that happens to end the same way. Every row is re-checked
		// on its digits alone before it counts.
		$names = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			foreach ( array( 'phone', 'mobile', 'phone_sanitized' ) as $field ) {
				if ( isset( $row[ $field ] ) && erp7sync_phone_suffix( $row[ $field ] ) === $suffix ) {
					$names[ absint( $row['id'] ) ] = $row['name'] ?? '';
					break;
				}
			}
		}
		return $names;
	}

	/**
	 * JSON-2: Create or update a single customer.
	 *
	 * @param array $customer_data Prepared data. 'by_phone_only' marks an order
	 *                             with no email, whose customer goes by the number.
	 * @param bool  $skip_name_update If true, don't update name for existing customers (preserve Odoo name).
	 * @param bool  $address_contacts False when the caller makes its own invoice and delivery
	 *                                contacts (an order export), so none are made here.
	 * @return array|WP_Error
	 */
	protected function sync_single_customer_json2( $customer_data, $skip_name_update = false, $address_contacts = true ) {
		$by_phone_only = ! empty( $customer_data['by_phone_only'] );
		if ( ! $by_phone_only && empty( $customer_data['email'] ) ) {
			return new WP_Error( 'missing_email', __( 'Customer email is required for Odoo sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// With no email the number stands in for it wherever a customer is named,
		// in the log and as the name of one who gave none. It is never searched
		// for, or written, as an email.
		$email = $by_phone_only ? (string) $customer_data['phone'] : $customer_data['email'];
		$conditions = array( array( 'email', '=', $email ) );

		// Add company condition if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		// Answered already for the whole tick, when several customers go out
		// together. Null means no batch ran — a single customer, or a batch
		// call that failed — so ask for this one as before.
		$existing_ids = $by_phone_only ? array() : null;
		if ( ! $by_phone_only && is_array( $this->erp7sync_batch_partner_by_email ) ) {
			$erp7sync_hit = $this->erp7sync_batch_partner_by_email[ strtolower( trim( $email ) ) ] ?? false;
			$existing_ids = ( $erp7sync_hit && ! empty( $erp7sync_hit['id'] ) ) ? array( (int) $erp7sync_hit['id'] ) : array();
		}
		if ( null === $existing_ids ) {
			$existing_ids = $this->search_records( 'res.partner', $conditions, 1 );
		}
		if ( is_wp_error( $existing_ids ) ) {
			return $existing_ids;
		}

		// Email found nobody. A shop whose customers check out with a phone number
		// and an address that does not reach them - something@noemail, or whatever
		// the form accepted - got a new Odoo contact on every order, so one person
		// became five and none of them held the whole history.
		//
		// After email, never instead of it: a number is the weaker identifier, so
		// it never overrides an address that matched. Only when the shop asked,
		// or when the order has no email and the number is all there is.
		$matched_by_phone = false;
		if ( empty( $existing_ids )
			&& ! empty( $customer_data['phone'] )
			&& ( $by_phone_only || ( function_exists( 'erp7sync_customer_match_by_phone' ) && erp7sync_customer_match_by_phone() ) ) ) {
			// A customer who gave no name is called by their number, below.
			$erp7sync_name     = $by_phone_only ? trim( $customer_data['first_name'] . ' ' . $customer_data['last_name'] ) : '';
			$erp7sync_by_phone = $this->find_partner_id_by_phone(
				$customer_data['phone'],
				$by_phone_only,
				$by_phone_only && '' === $erp7sync_name ? $email : $erp7sync_name
			);
			if ( is_wp_error( $erp7sync_by_phone ) ) {
				return $erp7sync_by_phone;
			}
			if ( $erp7sync_by_phone ) {
				$existing_ids     = array( $erp7sync_by_phone );
				$matched_by_phone = true;
				// activity(), not info(): info rows are only kept when the store
				// has turned debug logging on, and this is the plugin deciding
				// which person an order belongs to on weaker evidence than an
				// email address. That is the first thing support is asked about,
				// so it has to be in the log a merchant actually sees.
				$this->logger->activity(
					$by_phone_only
						? sprintf( erp7sync_log_text( 'Customer %s: matched Odoo contact %d by phone number, because the order has no email address.' ), $email, $erp7sync_by_phone )
						: sprintf( erp7sync_log_text( 'Customer %s: matched Odoo contact %d by phone number, because the email address is in no contact.' ), $email, $erp7sync_by_phone ),
					'customer'
				);
			}
		}

		// Build customer name from first_name and last_name
		$customer_name = trim( $customer_data['first_name'] . ' ' . $customer_data['last_name'] );
		
		// If customer already exists, read current name to preserve it if order doesn't have a name
		$existing_name  = '';
		$existing_phone = '';
		if ( ! empty( $existing_ids ) ) {
			$partner_id = absint( $existing_ids[0] );
			// The number comes back in the read that already fetches the name, so
			// knowing what this contact holds costs no extra call to Odoo.
			$existing_partner = $this->call_method( 'res.partner', 'read', array( array( $partner_id ), array( 'name', 'phone' ) ) );
			if ( ! is_wp_error( $existing_partner ) && ! empty( $existing_partner[0]['name'] ) ) {
				$existing_name = $existing_partner[0]['name'];
			}
			if ( ! is_wp_error( $existing_partner ) && ! empty( $existing_partner[0]['phone'] ) ) {
				$existing_phone = (string) $existing_partner[0]['phone'];
			}
		}
		
		// Only update name if order provides a valid name, otherwise preserve existing name.
		// Note: Odoo 19 res.partner has no 'company_name' field; omit to avoid API error.
		$vals = array();

		// The address the order carried is the one already known not to reach
		// them, which is the whole reason the number had to find them. Writing it
		// over the address Odoo holds would lose the only one that does. On every
		// other path the email is what matched, so it is written as before.
		if ( ! $matched_by_phone && ! $by_phone_only ) {
			$vals['email'] = $email;
		}

		// Whether this order may write its number onto the contact.
		//
		// Matched BY the number: it already matches, and rewriting it in the
		// order's spelling only churns the contact and loses the formatting the
		// merchant chose.
		//
		// Matched by email onto a contact with no number of its own: writing
		// this one looks harmless and is how the next order finds them - unless
		// another contact already holds it. Then the number is on two contacts,
		// and a number on two contacts matches neither, so the store silently
		// loses phone matching for both people. Only asked when the contact has
		// no number yet, so it is one lookup once per contact, never per order.
		$erp7sync_order_phone = trim( (string) ( $customer_data['phone'] ?? '' ) );
		$erp7sync_write_phone = true;
		if ( $matched_by_phone ) {
			$erp7sync_write_phone = false;
		} elseif ( ! empty( $existing_ids )
			&& '' === $existing_phone
			&& '' !== $erp7sync_order_phone
			&& function_exists( 'erp7sync_customer_match_by_phone' )
			&& erp7sync_customer_match_by_phone() ) {
			$erp7sync_holders = array_diff( array_keys( $this->partners_with_phone( $erp7sync_order_phone ) ), array( absint( $existing_ids[0] ) ) );
			if ( ! empty( $erp7sync_holders ) ) {
				$erp7sync_write_phone = false;
				// Also activity(): a merchant who sees the number missing from the
				// contact needs to be able to find out why it was left off.
				$this->logger->activity(
					sprintf(
						erp7sync_log_text( 'Customer %1$s: the number on this order already belongs to Odoo contact %2$s, so it was not copied onto contact %3$d as well - a number on two contacts matches neither.' ),
						$email,
						implode( ', ', $erp7sync_holders ),
						absint( $existing_ids[0] )
					),
					'customer'
				);
			}
		}
		if ( $erp7sync_write_phone ) {
			$vals['phone'] = $customer_data['phone'];
		}
		
		// Set name: use order name if valid, otherwise preserve existing name (or use email as fallback for new customers)
		// If skip_name_update is true, always preserve existing name for existing customers
		if ( $matched_by_phone && ! empty( $existing_name ) ) {
			// Found BY the number, so the Odoo record is the one that identifies
			// them. The billing name is whatever was typed into a checkout, and
			// replacing a real contact's name with it is not something the
			// merchant can see happen.
			$vals['name'] = $existing_name;
			$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: keeping the name Odoo holds, "%s", because this contact was found by their phone number.' ), $email, $existing_name ), 'customer' );
		} elseif ( $skip_name_update && ! empty( $existing_ids ) && ! empty( $existing_name ) ) {
			// For mapped customers, preserve existing name from Odoo
			$vals['name'] = $existing_name;
			$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: Preserving existing name "%s" (mapped customer, skipping name update)' ), $email, $existing_name ), 'customer' );
		} elseif ( ! empty( $customer_name ) ) {
			$vals['name'] = $customer_name;
		} elseif ( ! empty( $existing_name ) ) {
			// Preserve existing name if order doesn't have one
			$vals['name'] = $existing_name;
			$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: Preserving existing name "%s" (order has no name)' ), $email, $existing_name ), 'customer' );
		} else {
			// New customer with no name - use email as fallback
			$vals['name'] = $email;
			$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: Using email as name (no name provided)' ), $email ), 'customer' );
		}

		// Add company_id if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		if ( ! empty( $customer_data['address'] ) ) {
			$vals['street']   = $customer_data['address']['street'] ?? '';
			$vals['street2']  = $customer_data['address']['street2'] ?? '';
			$vals['city']     = $customer_data['address']['city'] ?? '';
			$vals['zip']      = $customer_data['address']['zip'] ?? '';

			// Resolve country ID from country code.
			$country_code = $customer_data['address']['country'] ?? '';
			if ( ! empty( $country_code ) ) {
				$country_id = $this->get_country_id_by_code( $country_code );
				if ( $country_id ) {
					$vals['country_id'] = $country_id;
				} else {
					// If country lookup fails, log warning but don't fail the sync.
					$this->logger->warning( sprintf( erp7sync_log_text( 'Could not find Odoo country ID for code: %s' ), $country_code ), 'customer' );
				}
			}

			// Resolve state ID from state code/name (requires country_id to be set first). Pass country_code for ISO 3166-2 (e.g. IN-PB).
			$state_code = $customer_data['address']['state'] ?? '';
			if ( ! empty( $state_code ) && ! empty( $vals['country_id'] ) ) {
				$state_id = $this->get_state_id_by_code( $state_code, $vals['country_id'], $country_code );
				if ( $state_id ) {
					$vals['state_id'] = $state_id;
				} else {
					// State not found in Odoo (e.g. code "PB" not in country). Log at debug to avoid DB spam; sync continues without state_id.
					$this->logger->debug( sprintf( 'Could not find Odoo state ID for code: %s in country: %d', $state_code, $vals['country_id'] ), 'customer' );
				}
			}
		}

		// Mapped custom fields, applied last and never over a key this method
		// computed — name, address and country/state are resolved above and a
		// mapped field replacing one of them would corrupt the contact.
		if ( ! empty( $customer_data['custom_fields'] ) && is_array( $customer_data['custom_fields'] ) ) {
			$erp7sync_applied = 0;
			// A field marked "only when creating" is left out for a contact Odoo
			// already has, so what people changed there stays.
			$erp7sync_skip_on_update = ( ! empty( $existing_ids ) && ! empty( $customer_data['custom_fields_create_only'] ) && is_array( $customer_data['custom_fields_create_only'] ) )
				? array_flip( array_map( 'strval', $customer_data['custom_fields_create_only'] ) )
				: array();
			foreach ( $customer_data['custom_fields'] as $erp7sync_field => $erp7sync_value ) {
				if ( array_key_exists( $erp7sync_field, $vals ) || isset( $erp7sync_skip_on_update[ $erp7sync_field ] ) ) {
					continue;
				}
				$vals[ $erp7sync_field ] = $erp7sync_value;
				$erp7sync_applied++;
			}
			if ( $erp7sync_applied ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Customer %s: applying %d custom mapped field(s) to res.partner' ), $email, $erp7sync_applied ),
					'customer'
				);
			}
		}

		if ( ! empty( $existing_ids ) ) {
			$partner_id = absint( $existing_ids[0] );
			
			// If skip_name_update is true, don't update the customer - but still sync invoice/delivery addresses and return IDs.
			if ( $skip_name_update ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: Skipping customer update (mapped customer, using existing ID: %d)' ), $email, $partner_id ), 'customer' );
				$address_result = $address_contacts ? $this->sync_customer_invoice_delivery_contacts( $partner_id, $customer_data ) : array();
				return array_merge(
					array(
						'success' => true,
						'odoo_id' => $partner_id,
					),
					$address_result
				);
			}
			
			// If order doesn't have a name, preserve existing customer name
			if ( empty( $vals['name'] ) ) {
				$existing_partner = $this->call_method( 'res.partner', 'read', array( array( $partner_id ), array( 'name' ) ) );
				if ( ! is_wp_error( $existing_partner ) && ! empty( $existing_partner[0]['name'] ) ) {
					$vals['name'] = $existing_partner[0]['name'];
					$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: Preserving existing name "%s" (order has no name)' ), $email, $vals['name'] ), 'customer' );
				}
			}
			
			$write = $this->update_record( 'res.partner', $partner_id, $vals );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
		} else {
			// For new customers, if no name provided, use email as fallback
			if ( empty( $vals['name'] ) ) {
				$vals['name'] = $email;
				$this->logger->info( sprintf( erp7sync_log_text( 'Customer %s: Using email as name (no name provided for new customer)' ), $email ), 'customer' );
			}
			
			$partner_id = $this->create_record( 'res.partner', $vals );
			if ( is_wp_error( $partner_id ) ) {
				return $partner_id;
			}

			// A contact created a moment ago has no children, so the two
			// lookups below have nothing to find. Recording that here is what
			// takes a fresh tick of ten from fifty-two calls to thirty-two:
			// the batch read above only covers customers Odoo already had.
			$this->erp7sync_batch_contacts_by_parent[ (int) $partner_id ] = array();
		}

		// Sync default invoice and delivery (billing/shipping) contacts for this customer and get their Odoo IDs.
		$address_result = $address_contacts ? $this->sync_customer_invoice_delivery_contacts( $partner_id, $customer_data ) : array();

		return array_merge(
			array(
				'success' => true,
				'odoo_id' => $partner_id,
			),
			$address_result
		);
	}

	/**
	 * Export a customer who has a billing company: filed under the company.
	 *
	 * The Customers export used to drop the company name and create the person
	 * as a private contact, while their orders - with "Invoice the billing
	 * company" on - went to the company and to a contact under it. Odoo then
	 * held the same person twice and the customer list disagreed with the
	 * orders. This finds or creates the company and the contact exactly as the
	 * order export does.
	 *
	 * The company is the invoice address, so no separate invoice contact is
	 * made. The shipping address goes under the person rather than the company:
	 * Odoo keeps one delivery address per parent here, and colleagues at one
	 * company would otherwise overwrite each other's.
	 *
	 * @param WC_Customer $customer      Customer.
	 * @param array       $customer_data From prepare_customer_data().
	 * @return array|WP_Error|null Null when this customer is not exported this way.
	 */
	private function sync_company_customer_json2( $customer, $customer_data ) {
		$address = isset( $customer_data['address'] ) && is_array( $customer_data['address'] ) ? $customer_data['address'] : array();
		$b2b     = $this->resolve_company_partner(
			array(
				'company'   => (string) ( $customer_data['company'] ?? '' ),
				'vat'       => function_exists( 'erp7sync_customer_billing_vat' ) ? erp7sync_customer_billing_vat( $customer ) : '',
				'address_1' => (string) ( $address['street'] ?? '' ),
				'address_2' => (string) ( $address['street2'] ?? '' ),
				'city'      => (string) ( $address['city'] ?? '' ),
				'postcode'  => (string) ( $address['zip'] ?? '' ),
				'country'   => (string) ( $address['country'] ?? '' ),
				'state'     => (string) ( $address['state'] ?? '' ),
				'phone'     => (string) ( $customer_data['phone'] ?? '' ),
				'label'     => sprintf( 'Customer %s', (string) ( $customer_data['email'] ?? '' ) ),
			),
			(string) ( $customer_data['email'] ?? '' ),
			trim( ( $customer_data['first_name'] ?? '' ) . ' ' . ( $customer_data['last_name'] ?? '' ) )
		);
		if ( null === $b2b || is_wp_error( $b2b ) ) {
			return $b2b;
		}

		$addresses = $this->sync_customer_invoice_delivery_contacts( $b2b['person_id'], array_merge( $customer_data, array( 'address' => array() ) ) );
		return array_merge(
			array(
				'success'         => true,
				'odoo_id'         => $b2b['person_id'],
				'odoo_company_id' => $b2b['company_id'],
			),
			$addresses
		);
	}

	/**
	 * Create or find invoice and delivery contacts for a customer from billing/shipping data; return their Odoo IDs.
	 *
	 * @param int   $partner_id    Odoo res.partner ID of the main customer.
	 * @param array $customer_data From prepare_customer_data (address, shipping, first_name, last_name, company, phone).
	 * @return array Keys odoo_invoice_address_id, odoo_delivery_address_id (only set when created/found).
	 */
	private function sync_customer_invoice_delivery_contacts( $partner_id, $customer_data ) {
		$out = array();
		$billing_name  = trim( ( $customer_data['first_name'] ?? '' ) . ' ' . ( $customer_data['last_name'] ?? '' ) );
		$shipping_name = $billing_name;
		if ( empty( trim( $billing_name ) ) && ! empty( $customer_data['company'] ) ) {
			$billing_name = trim( $customer_data['company'] );
		}
		if ( ! empty( $customer_data['address'] ) ) {
			$billing_address = array(
				'name'    => $billing_name,
				'street'  => $customer_data['address']['street'] ?? '',
				'street2' => $customer_data['address']['street2'] ?? '',
				'city'    => $customer_data['address']['city'] ?? '',
				'state'   => $customer_data['address']['state'] ?? '',
				'zip'     => $customer_data['address']['zip'] ?? '',
				'country' => $customer_data['address']['country'] ?? '',
				'phone'   => $customer_data['phone'] ?? '',
			);
			$has_billing = ( $billing_address['street'] !== '' || $billing_address['city'] !== '' || $billing_address['zip'] !== '' );
			if ( $has_billing ) {
				$invoice_id = $this->ensure_customer_address_contact( $partner_id, 'invoice', $billing_address );
				if ( ! is_wp_error( $invoice_id ) ) {
					$out['odoo_invoice_address_id'] = (int) $invoice_id;
				}
			}
		}
		if ( ! empty( $customer_data['shipping'] ) ) {
			$ship = $customer_data['shipping'];
			$has_shipping = ( ( $ship['street'] ?? '' ) !== '' || ( $ship['city'] ?? '' ) !== '' || ( $ship['zip'] ?? '' ) !== '' );
			if ( $has_shipping ) {
				$shipping_address = array(
					'name'    => $shipping_name,
					'street'  => $ship['street'] ?? '',
					'street2' => $ship['street2'] ?? '',
					'city'    => $ship['city'] ?? '',
					'state'   => $ship['state'] ?? '',
					'zip'     => $ship['zip'] ?? '',
					'country' => $ship['country'] ?? '',
					'phone'   => '',
				);
				$delivery_id = $this->ensure_customer_address_contact( $partner_id, 'delivery', $shipping_address );
				if ( ! is_wp_error( $delivery_id ) ) {
					$out['odoo_delivery_address_id'] = (int) $delivery_id;
				}
			}
		}
		return $out;
	}

	/**
	 * Sync customers to Odoo.
	 *
	 * @param array $customers Customer objects or IDs.
	 * @return array|WP_Error
	 */
	public function sync_customers( $customers ) {
		return $this->sync_customers_json2( $customers );
	}

	/**
	 * JSON-2: Sync customers directly to Odoo.
	 *
	 * @param array $customers Customer objects or IDs.
	 * @return array|WP_Error
	 */
	/**
	 * Read what a tick of customers needs from Odoo, in two calls.
	 *
	 * Asks which of these emails Odoo already has a contact for, and then what
	 * child contacts those contacts already carry. Per customer those are one
	 * search and two search_reads; for ten customers they are two calls here.
	 *
	 * Failure is not fatal and not cached: if either call fails the maps stay
	 * empty and every customer falls back to asking for itself, which is what
	 * the export did before this existed.
	 *
	 * @param array $customers WC_Customer objects or ids.
	 * @return void
	 */
	private function erp7sync_prime_customer_batch( $customers ) {
		$this->erp7sync_batch_partner_by_email  = null;
		$this->erp7sync_batch_contacts_by_parent = array();

		// Not worth a round trip for one customer: the per-customer path makes
		// the same single call.
		if ( ! is_array( $customers ) || count( $customers ) < 2 ) {
			return;
		}

		$emails = array();
		foreach ( $customers as $customer ) {
			$email = '';
			if ( is_a( $customer, 'WC_Customer' ) ) {
				$email = (string) $customer->get_email();
			} elseif ( is_numeric( $customer ) ) {
				$user  = get_userdata( (int) $customer );
				$email = $user ? (string) $user->user_email : '';
			}
			$email = trim( $email );
			if ( '' !== $email ) {
				$emails[ strtolower( $email ) ] = $email;
			}
		}
		if ( empty( $emails ) ) {
			return;
		}

		$conditions = array( array( 'email', 'in', array_values( $emails ) ) );

		// The same company scoping the per-customer lookup applies, or the
		// batch would answer a different question from the one it replaces and
		// hand back a contact belonging to another company.
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) { // phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison -- option is stored as "1" or 1, as the per-customer path reads it.
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$rows = $this->search_read( 'res.partner', $conditions, array( 'id', 'name', 'email' ), 1000 );
		if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
			// Left null, so every customer asks for itself as before.
			return;
		}

		$by_email = array();
		$parents  = array();
		foreach ( $rows as $row ) {
			if ( empty( $row['email'] ) ) {
				continue;
			}
			$key = strtolower( trim( (string) $row['email'] ) );
			// Odoo can hold more than one contact for an address; the per-
			// customer path takes the first, so this does too.
			if ( ! isset( $by_email[ $key ] ) ) {
				$by_email[ $key ] = $row;
				$parents[]        = (int) $row['id'];
			}
		}
		$this->erp7sync_batch_partner_by_email = $by_email;

		if ( empty( $parents ) ) {
			return;
		}

		$children = $this->search_read(
			'res.partner',
			array(
				array( 'parent_id', 'in', $parents ),
				array( 'type', 'in', array( 'invoice', 'delivery' ) ),
			),
			array( 'id', 'name', 'street', 'street2', 'city', 'zip', 'country_id', 'state_id', 'type', 'parent_id' ),
			1000,
			0,
			'id desc'
		);
		if ( is_wp_error( $children ) || ! is_array( $children ) ) {
			return;
		}

		// Every parent asked about gets an entry, so "no contacts" is an answer
		// rather than a gap that sends the caller back to Odoo.
		foreach ( $parents as $parent ) {
			$this->erp7sync_batch_contacts_by_parent[ $parent ] = array();
		}
		foreach ( $children as $child ) {
			$parent = isset( $child['parent_id'] ) ? $child['parent_id'] : null;
			if ( is_array( $parent ) ) {
				$parent = isset( $parent[0] ) ? (int) $parent[0] : 0;
			}
			$parent = (int) $parent;
			if ( $parent > 0 ) {
				$this->erp7sync_batch_contacts_by_parent[ $parent ][] = $child;
			}
		}
	}

	private function sync_customers_json2( $customers ) {
		if ( empty( $customers ) || ! is_array( $customers ) ) {
			return new WP_Error( 'invalid_customers', __( 'Customers must be provided as an array', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$results = array(
			'success' => true,
			'data'    => array(),
			'errors'  => array(),
		);

		// One question for the whole tick instead of one per customer.
		//
		// A 1,035-customer export took 90 minutes, and the connector log showed
		// why: 90 Odoo calls for every 10 customers, at 3.9 calls a second
		// against an ODOO_MAX_RPS of 4. Pinned at the rate budget, the only
		// thing that makes it faster is asking less — thirty of those ninety
		// were the same two reads repeated ten times over.
		//
		// Reads only. A batched create fails as one record, and a create is
		// never replayed here after a timeout, so batching writes is a separate
		// change with its own thinking about partial failure.
		$this->erp7sync_prime_customer_batch( $customers );

		foreach ( $customers as $customer ) {
			if ( is_numeric( $customer ) ) {
				try {
					$customer = new WC_Customer( $customer );
				} catch ( Exception $e ) {
					$this->logger->error( sprintf( erp7sync_log_text( 'Error loading customer: %s' ), $e->getMessage() ), 'api' );
					$results['errors'][] = $e->getMessage();
					$results['success']  = false;
					continue;
				}
			}

			if ( ! $customer || ! is_a( $customer, 'WC_Customer' ) ) {
				$results['errors'][] = __( 'Invalid customer provided', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				$results['success']  = false;
				continue;
			}

			$customer_data = $this->prepare_customer_data( $customer );
			// With "Invoice the billing company" on, a customer with a company
			// is filed under it, as their orders are; otherwise as before.
			$result = $this->sync_company_customer_json2( $customer, $customer_data );
			if ( null === $result ) {
				$result = $this->sync_single_customer_json2( $customer_data );
			}

			if ( is_wp_error( $result ) ) {
				$results['errors'][] = $result->get_error_message();
				$results['success']  = false;
				continue;
			}

			if ( isset( $result['odoo_id'] ) ) {
				update_user_meta( $customer->get_id(), '_odoo_customer_id', absint( $result['odoo_id'] ) );
				update_user_meta( $customer->get_id(), '_odoo_synced', 'yes' );
				update_user_meta( $customer->get_id(), '_odoo_synced_date', current_time( 'mysql' ) );
				if ( ! empty( $result['odoo_invoice_address_id'] ) ) {
					update_user_meta( $customer->get_id(), '_odoo_default_invoice_id', absint( $result['odoo_invoice_address_id'] ) );
				}
				if ( ! empty( $result['odoo_delivery_address_id'] ) ) {
					update_user_meta( $customer->get_id(), '_odoo_default_delivery_id', absint( $result['odoo_delivery_address_id'] ) );
				}
				if ( ! empty( $result['odoo_company_id'] ) ) {
					update_user_meta( $customer->get_id(), '_odoo_company_id', absint( $result['odoo_company_id'] ) );
				}
			}

			$results['data'][] = $result;
		}

		return $results;
	}

	/**
	 * Sync order to Odoo.
	 *
	 * @param int|WC_Order $order Order ID or WC_Order object.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function sync_order( $order ) {
		// Everything inside order export (incl. partner creates and the
		// missing-product fallback) rides free on the order allowance — the
		// service exempts marked requests from product/customer metering.
		$this->set_intent_header( 'X-ERP7-Order-Flow' );
		try {
			return $this->sync_order_json2( $order );
		} finally {
			$this->clear_intent_header( 'X-ERP7-Order-Flow' );
		}
	}

	/**
	 * JSON-2: Sync a single order directly to Odoo (creates sale.order + lines).
	 *
	 * @param int|WC_Order $order Order ID or object.
	 * @return array|WP_Error
	 */
	private function sync_order_json2( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return new WP_Error( 'invalid_order', __( 'Invalid order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$order_id = $order->get_id();
		
		// Apply customer mapping rules based on settings
		$mapped_customer_email = $this->get_mapped_customer_email( $order );
		$is_mapped_customer = ! empty( $mapped_customer_email );
		
		// Use mapped email if available, otherwise use order's billing email
		$customer_email = $is_mapped_customer ? $mapped_customer_email : $order->get_billing_email();
		
		if ( $is_mapped_customer ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using mapped customer email: %s (original: %s)' ), 
				$order_id, 
				$mapped_customer_email,
				$order->get_billing_email()
			), 'api' );
		}

		// Set when the order was placed for a company the store invoices (see
		// resolve_order_company_partner()); null for a private order.
		$erp7sync_b2b = null;

		// For mapped customers (guest orders), just find the customer ID without updating customer data
		// Odoo will automatically use the existing customer name
		if ( $is_mapped_customer ) {
			$partner = $this->get_customer_by_email_only( $customer_email );
			if ( is_wp_error( $partner ) ) {
				return $partner;
			}
			
			// If customer doesn't exist, create it with minimal data (email only, name from email)
			if ( empty( $partner['odoo_id'] ) ) {
				$customer_data = array(
					'email'      => $customer_email,
					'first_name' => '',
					'last_name'  => '',
					'phone'      => '',
					'company'    => '',
					'address'    => array(),
				);
				$partner = $this->sync_single_customer_json2( $customer_data, true ); // Pass flag to skip name update
			} else {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using existing mapped customer ID %d (name will be preserved from Odoo)' ), 
					$order_id, 
					$partner['odoo_id']
				), 'api' );
			}
		} else {
			// For real customers: name from customer record (WP user) when available, else billing name.
			$customer_id = $order->get_customer_id();
			$first_name  = $order->get_billing_first_name();
			$last_name   = $order->get_billing_last_name();
			if ( $customer_id && $customer_id > 0 ) {
				$user = get_userdata( $customer_id );
				if ( $user ) {
					$fn = get_user_meta( $customer_id, 'first_name', true );
					$ln = get_user_meta( $customer_id, 'last_name', true );
					if ( ( $fn !== '' || $ln !== '' ) ) {
						$first_name = trim( $fn );
						$last_name  = trim( $ln );
					} else {
						$display = $user->display_name;
						if ( $display !== '' ) {
							$first_name = $display;
							$last_name  = '';
						}
					}
				}
			}
			$customer_data = array(
				'email'      => $customer_email,
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'phone'      => $order->get_billing_phone(),
				'company'    => $order->get_billing_company(),
				'address'    => array(
					'street'   => $order->get_billing_address_1(),
					'street2'  => $order->get_billing_address_2(),
					'city'     => $order->get_billing_city(),
					'state'    => $order->get_billing_state(),
					'zip'      => $order->get_billing_postcode(),
					'country'  => $order->get_billing_country(),
				),
			);

			// An order with no email, in a store that exports those: its customer
			// goes by the phone number.
			if ( erp7sync_order_goes_by_phone( $order, $customer_email ) ) {
				$customer_email                 = '';
				$customer_data['email']         = '';
				$customer_data['by_phone_only'] = true;
			}

			$erp7sync_b2b = $this->resolve_order_company_partner( $order, $customer_email, trim( $first_name . ' ' . $last_name ) );
			if ( is_wp_error( $erp7sync_b2b ) ) {
				return $erp7sync_b2b;
			}
			// The order makes its own invoice and delivery contacts below, named
			// as it was billed and shipped. Letting the customer sync make its
			// invoice contact too gave a customer whose account name differs from
			// the billing name two contacts with the same address on their first
			// order (seen on Odoo 20): one per name, and the order matcher, which
			// compares the name, could not reuse the account's. The customer's own
			// address contacts are still kept by the customer save and export.
			$partner = $erp7sync_b2b
				? array( 'odoo_id' => $erp7sync_b2b['person_id'] )
				: $this->sync_single_customer_json2( $customer_data, false, false );
		}
		if ( is_wp_error( $partner ) ) {
			return $partner;
		}

		$partner_id = isset( $partner['odoo_id'] ) ? $partner['odoo_id'] : 0;
		if ( ! $partner_id ) {
			return new WP_Error( 'missing_partner', __( 'Could not create or locate customer in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Create or find invoice contact (billing) and delivery contact (shipping) as children of main customer.
		// Invoice contact: name from billing. Delivery contact: name from shipping.
		$billing_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$shipping_name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		if ( $billing_name === '' ) {
			$billing_name = $order->get_billing_company() ? trim( $order->get_billing_company() ) : '';
		}
		if ( $shipping_name === '' ) {
			$shipping_name = $order->get_shipping_company() ? trim( $order->get_shipping_company() ) : $billing_name;
		}

		$partner_invoice_id = null;
		$partner_shipping_id = null;

		$billing_address = array(
			'name'    => $billing_name,
			'street'  => $order->get_billing_address_1(),
			'street2' => $order->get_billing_address_2(),
			'city'    => $order->get_billing_city(),
			'state'   => $order->get_billing_state(),
			'zip'     => $order->get_billing_postcode(),
			'country' => $order->get_billing_country(),
			'phone'   => $order->get_billing_phone(),
		);
		$has_billing = ( $billing_address['street'] !== '' || $billing_address['city'] !== '' || $billing_address['zip'] !== '' );
		if ( $erp7sync_b2b ) {
			// The company carries the billing address itself and takes the invoice.
			$partner_invoice_id = $erp7sync_b2b['company_id'];
		} elseif ( $has_billing ) {
			$invoice_contact = $this->ensure_order_address_contact( $partner_id, 'invoice', $billing_address );
			if ( ! is_wp_error( $invoice_contact ) ) {
				$partner_invoice_id = $invoice_contact;
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not create invoice contact: %s' ), $order_id, $invoice_contact->get_error_message() ), 'api' );
			}
		}

		$shipping_address = array(
			'name'    => $shipping_name,
			'street'  => $order->get_shipping_address_1(),
			'street2' => $order->get_shipping_address_2(),
			'city'    => $order->get_shipping_city(),
			'state'   => $order->get_shipping_state(),
			'zip'     => $order->get_shipping_postcode(),
			'country' => $order->get_shipping_country(),
			'phone'   => '',
		);
		$has_shipping = ( $shipping_address['street'] !== '' || $shipping_address['city'] !== '' || $shipping_address['zip'] !== '' );
		if ( $has_shipping ) {
			// A company's delivery addresses belong to the company, not to whichever
			// of its people happened to place this order.
			$delivery_contact = $this->ensure_order_address_contact( $erp7sync_b2b ? $erp7sync_b2b['company_id'] : $partner_id, 'delivery', $shipping_address );
			if ( ! is_wp_error( $delivery_contact ) ) {
				$partner_shipping_id = $delivery_contact;
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not create delivery contact: %s' ), $order_id, $delivery_contact->get_error_message() ), 'api' );
			}
		}

		$date_order = $this->format_odoo_datetime( $order->get_date_created() );

		// Get order creation state setting
		$unified_settings = $this->get_unified_settings();
		$order_creation_state = $unified_settings['order_creation_state'] ?? 'quotation';
		$order_export_invoice = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
		$order_invoice_create_for = $unified_settings['order_invoice_create_for'] ?? array();
		$order_default_discount_product = $unified_settings['order_default_discount_product'] ?? '';

		// Where does a coupon go in Odoo — a Disc.% on each product line, or its
		// own negative line? "Map discount to product line" chooses. The separate
		// line used to need a discount product configured, and without one the
		// discount was simply lost; it now falls back to a service product created
		// on demand, exactly as shipping and fees do.
		// A named discount product wins, as the Orders tab says and the queued
		// export already does: the coupon goes to Odoo as its own line. This
		// path kept discounting the product lines whenever the switch was still
		// on underneath, so the store got neither what the screen promised nor
		// a discount line (QA 19 Oct, A8).
		//
		// Answered by the shared helper, because "Update Odoo Order" has to
		// price a line it adds later exactly as this export priced its siblings.
		// Two copies of the rule would take a discount off twice, or not at all.
		$erp7sync_discount_as_line          = erp7sync_order_discount_as_own_line( $unified_settings );
		$order_map_discount_to_product_line = ! $erp7sync_discount_as_line;
		$order_default_shipping_product = $unified_settings['order_default_shipping_product'] ?? '';
		$default_tax_id = $unified_settings['default_tax'] ?? '';
		$shipping_tax_id = $unified_settings['shipping_tax'] ?? '';
		
		// Log discount mapping setting
		if ( $order_map_discount_to_product_line ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: "Map Discount to Product Line Item" is ENABLED - discounts will be applied directly to product line prices' ), $order->get_id() ), 'api' );
		} else {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: "Map Discount to Product Line Item" is DISABLED - discounts will be added as separate line items' ), $order->get_id() ), 'api' );
		}
		
		// A tax that has been deleted in Odoo stops the whole export, and Odoo's
		// own words for it are "Record does not exist or has been deleted.
		// (Record: account.tax(284,), User: 2)" — which tells a merchant nothing
		// about which of their settings is at fault. Checked once here, up
		// front, so the failure names the field they need to open.
		if ( ! empty( $default_tax_id ) || ! empty( $shipping_tax_id ) ) {
			$erp7sync_tax_ids = array_values( array_unique( array_filter( array_map( 'absint', array( $default_tax_id, $shipping_tax_id ) ) ) ) );
			if ( $erp7sync_tax_ids ) {
				$erp7sync_found = $this->search_records( 'account.tax', array( array( 'id', 'in', $erp7sync_tax_ids ) ), count( $erp7sync_tax_ids ) );
				$erp7sync_found = is_wp_error( $erp7sync_found ) ? array() : array_map( 'absint', (array) $erp7sync_found );
				$erp7sync_gone  = array_diff( $erp7sync_tax_ids, $erp7sync_found );
				if ( $erp7sync_gone && ! is_wp_error( $erp7sync_found ) ) {
					$erp7sync_which = array();
					if ( $default_tax_id && in_array( absint( $default_tax_id ), $erp7sync_gone, true ) ) {
						$erp7sync_which[] = __( 'Order tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					if ( $shipping_tax_id && in_array( absint( $shipping_tax_id ), $erp7sync_gone, true ) ) {
						$erp7sync_which[] = __( 'Shipping tax', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
					}
					$erp7sync_msg = sprintf(
						/* translators: 1: WooCommerce order id, 2: setting name(s), 3: Odoo tax id(s) */
						__( 'Order %1$d not exported: the tax chosen under %2$s no longer exists in Odoo (id %3$s). Pick one again on Settings → Configuration.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$order->get_id(),
						implode( __( ' and ', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $erp7sync_which ),
						implode( ', ', $erp7sync_gone )
					);
					$this->logger->error( $erp7sync_msg, 'api' );
					return new WP_Error( 'odoo_tax_missing', $erp7sync_msg );
				}
			}
		}

		// Log tax settings for debugging
		if ( ! empty( $default_tax_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using configured default tax ID: %s' ), $order->get_id(), $default_tax_id ), 'api' );
		} else {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: No default tax configured in settings. Taxes will be mapped from WooCommerce or use product defaults.' ), $order->get_id() ), 'api' );
		}
		
		// Determine Odoo state based on setting
		// If setting is 'quotation' → use state 'draft'
		// If setting is 'sale' → use state 'sale'
		$odoo_state = 'draft'; // Default to draft (quotation)
		if ( 'sale' === $order_creation_state ) {
			$odoo_state = 'sale';
		}
		
		// Check if invoice should be created for this order status
		$order_status = $order->get_status();
		$should_create_invoice = false;
		if ( $order_export_invoice && ! empty( $order_invoice_create_for ) ) {
			// Normalize status key (WooCommerce uses 'wc-' prefix)
			$status_key = 'wc-' . $order_status;
			if ( in_array( $status_key, $order_invoice_create_for, true ) || in_array( $order_status, $order_invoice_create_for, true ) ) {
				$should_create_invoice = true;
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation enabled for status "%s"' ), $order->get_id(), $order_status ), 'api' );
			}
		}
		
		// Get order number settings
		$order_use_wc_order_number = ( $unified_settings['order_use_wc_order_number'] ?? 'no' ) === 'yes';
		$order_wc_number_prefix = $unified_settings['order_wc_number_prefix'] ?? '';
		$order_wc_number_suffix = $unified_settings['order_wc_number_suffix'] ?? '';
		
		// Format order number with prefix/suffix if enabled
		$order_number = sanitize_text_field( $order->get_order_number() );
		if ( $order_use_wc_order_number ) {
			$order_number = $order_wc_number_prefix . $order_number . $order_wc_number_suffix;
		}
		
		// Always set invoice and shipping partner on the order (Odoo shows these in the form).
		// When no separate contact was created, use main customer for both.
		$order_invoice_id  = $partner_invoice_id ? $partner_invoice_id : $partner_id;
		$order_shipping_id = $partner_shipping_id ? $partner_shipping_id : $partner_id;

		$order_vals = array(
			'partner_id'          => $partner_id,
			'partner_invoice_id'  => $order_invoice_id,
			'partner_shipping_id' => $order_shipping_id,
			'date_order'         => $date_order,
			'origin'             => 'Woo #' . $order->get_id(),
			'client_order_ref'   => $order_number, // What the connector path stamps; see find_existing_odoo_order_by_origin().
			'state'              => $odoo_state, // Set state based on setting
		);
		// The team chosen under Sales Team Mapping. Only the connector path sent
		// it, so orders exported from here landed in Odoo's default team.
		$order_vals += $this->order_sales_team_vals( $unified_settings );
		// The carrier the shipping method is mapped to, so the delivery Odoo
		// creates from this order is picked and labelled by that carrier.
		$order_vals += $this->order_carrier_vals( $order );
		// The warehouse the store chose to ship orders from.
		$order_vals += $this->order_warehouse_vals( $unified_settings, $order );
		// The customer's note from checkout, then the coupons used, so whoever
		// reads the order in Odoo sees both. Neither ever reached Odoo from this
		// path (QA 19 Oct).
		$erp7sync_note_lines = array();
		$erp7sync_customer_note = trim( sanitize_textarea_field( (string) $order->get_customer_note() ) );
		if ( '' !== $erp7sync_customer_note ) {
			$erp7sync_note_lines[] = $erp7sync_customer_note;
		}
		$erp7sync_coupons = array_values( array_filter( array_map( 'sanitize_text_field', (array) $order->get_coupon_codes() ) ) );
		if ( $erp7sync_coupons ) {
			/* translators: %s: comma-separated coupon codes */
			$erp7sync_note_lines[] = sprintf( __( 'Coupons used: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( ', ', $erp7sync_coupons ) );
		}
		if ( $erp7sync_note_lines ) {
			$order_vals['note'] = implode( "\n", $erp7sync_note_lines );
		}

		// Set order name (number) if using WooCommerce order number
		if ( $order_use_wc_order_number && ! empty( $order_number ) ) {
			$order_vals['name'] = $order_number;
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using WooCommerce order number "%s" as Odoo order name' ), $order->get_id(), $order_number ), 'api' );
		}
		
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Creating order with state "%s" (creation_state setting: %s)' ), $order_id, $odoo_state, $order_creation_state ), 'api' );

		// Add company_id if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$order_vals['company_id'] = (int) $company_id;
				}
			}
		}

		// Custom order field mapping. Applied last so it cannot overwrite a key
		// this method computed — partner, dates, state and totals are derived
		// from the order and a mapped field silently replacing one of them would
		// corrupt the sale rather than annotate it.
		$erp7sync_custom = erp7sync_order_mapped_fields( $order, array_keys( $order_vals ) );
		if ( ! empty( $erp7sync_custom ) ) {
			$erp7sync_custom = $this->drop_missing_mapped_ids( 'sale.order', array( $order_id => $erp7sync_custom ) )[ $order_id ];
		}
		if ( ! empty( $erp7sync_custom ) ) {
			$order_vals = array_merge( $order_vals, $erp7sync_custom );
			$this->logger->info(
				sprintf( erp7sync_log_text( 'Order %d: applying %d mapped field(s)' ), $order->get_id(), count( $erp7sync_custom ) ),
				'api'
			);
		}

		$order_line_values = array();
		// Each line's unit price with WooCommerce's tax, by its place in
		// $order_line_values, for a line whose Odoo tax turns out to be
		// "included in price" (see reprice_lines_with_included_tax()).
		$erp7sync_prices_with_tax = array();
		$all_items = $order->get_items();
		$total_items_count = count( $all_items );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d has %d total items to process (JSON2)' ), $order_id, $total_items_count ), 'api' );

		foreach ( $all_items as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Skipping non-product item (type: %s)' ), $order_id, get_class( $item ) ), 'api' );
				continue;
			}

			$product  = $item->get_product();
			$quantity = $item->get_quantity();
			$woo_product_id = absint( $item->get_product_id() );
			$woo_variation_id = absint( $item->get_variation_id() );
			$item_name = $item->get_name();
			// A product sold in another language is a WPML or Polylang copy,
			// which carries no Odoo ids; the line is the original product.
			if ( function_exists( 'erp7sync_ml_order_item_source' ) ) {
				list( $woo_product_id, $woo_variation_id, $product ) = erp7sync_ml_order_item_source( $woo_product_id, $woo_variation_id, $product );
			}
			
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Processing item "%s" (product_id: %d, variation_id: %d, quantity: %s)' ), $order_id, $item_name, $woo_product_id, $woo_variation_id, $quantity ), 'api' );
			
			if ( $quantity <= 0 ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" has invalid quantity (%s), skipping' ), $order_id, $item_name, $quantity ), 'api' );
				continue;
			}

			// Try to get SKU for Odoo lookup if product is missing.
			$item_sku = '';
			if ( $product ) {
				$item_sku = $product->get_sku();
			} else {
				$item_sku = $item->get_meta( '_sku' );
				if ( empty( $item_sku ) && $woo_product_id > 0 ) {
					$item_sku = get_post_meta( $woo_product_id, '_sku', true );
				}
			}

			$product_id = $this->find_odoo_product_id_for_item( $item, $product );
			
			// If product not found via find_odoo_product_id_for_item, try to find it in Odoo by SKU or stored Odoo ID.
			if ( ! $product_id ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Product not found in WooCommerce (product_id: %d). Attempting to find in Odoo...' ), $order_id, $item_name, $woo_product_id ), 'api' );
				
				// Try stored Odoo IDs first.
				$stored_odoo_variant_id = function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $woo_product_id, '_erp7sync_variation_id', true ) : get_post_meta( $woo_product_id, '_erp7sync_variation_id', true );
				$stored_odoo_id = function_exists( 'erp7sync_get_product_meta' ) ? erp7sync_get_product_meta( $woo_product_id, '_erp7sync_product_id', true ) : get_post_meta( $woo_product_id, '_erp7sync_product_id', true );
				
				// Try to find product in Odoo by SKU.
				$odoo_product_id = null;
				if ( ! empty( $item_sku ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Searching for product in Odoo by SKU "%s"...' ), $order_id, $item_sku ), 'api' );
					$odoo_product_id = $this->find_product_in_odoo_by_sku( $item_sku );
					if ( $odoo_product_id && $odoo_product_id > 0 ) {
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: ✓ Found product in Odoo by SKU "%s" (Odoo ID: %d)' ), $order_id, $item_sku, $odoo_product_id ), 'api' );
						$product_id = $odoo_product_id;
					} else {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: ✗ Product not found in Odoo by SKU "%s"' ), $order_id, $item_sku ), 'api' );
					}
				}
				
				// If not found by SKU, try stored Odoo ID.
				if ( ! $product_id && ! empty( $stored_odoo_variant_id ) ) {
					$product_id = absint( $stored_odoo_variant_id );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using stored Odoo variant ID: %d' ), $order_id, $product_id ), 'api' );
				} elseif ( ! $product_id && ! empty( $stored_odoo_id ) ) {
					$product_id = absint( $stored_odoo_id );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Using stored Odoo template ID: %d' ), $order_id, $product_id ), 'api' );
				}
			}

			if ( ! $product_id ) {
				// Last resort: create the product in Odoo so the order arrives complete
				// (free-plan stores have no product sync; the catalog fills in lazily).
				$product_id = $this->create_missing_product_for_order_item( $item, $product, $order_id );
			}

			if ( ! $product_id ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Could not find or create product in Odoo (product_id: %d, SKU: %s). Skipping item.' ), $order_id, $item_name, $woo_product_id, $item_sku ? $item_sku : 'N/A' ), 'api' );
				continue;
			}

			// Calculate line price (handle discounts based on mapping setting)
			// IMPORTANT: get_subtotal() returns original price BEFORE discount
			// get_total() returns price AFTER discount
			$line_total = (float) $item->get_total(); // Price after discount
			$line_subtotal = (float) $item->get_subtotal(); // Original price before discount
			
			// Additional verification: get regular price if available
			$product_regular_price = 0;
			if ( $product && method_exists( $product, 'get_regular_price' ) ) {
				$product_regular_price = (float) $product->get_regular_price();
			}
			
			// Calculate discount amount (can be fixed amount or percentage-based in WooCommerce)
			$line_discount = $line_subtotal - $line_total;
			
			// Verify: if subtotal equals total, there's no discount (or get_subtotal might be wrong)
			// In that case, try to get original price from product or item meta
			if ( abs( $line_subtotal - $line_total ) < 0.01 && $line_discount > 0.01 ) {
				// get_subtotal() might be returning discounted price, try alternative
				if ( $product_regular_price > 0 ) {
					$line_subtotal = $product_regular_price * $quantity;
					$line_discount = $line_subtotal - $line_total;
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - get_subtotal() may be incorrect. Using product regular price: %s' ), 
						$order_id, 
						$item_name,
						$product_regular_price
					), 'api' );
				}
			}
			
			// CRITICAL: Calculate discount percentage BEFORE creating line data
			// WooCommerce discounts can be fixed amounts or percentages, but Odoo only accepts percentages
			// Convert discount amount to percentage: (discount_amount / original_subtotal) * 100
			$discount_percentage = 0;
			if ( $line_subtotal > 0 && $line_discount > 0 ) {
				$discount_percentage = ( $line_discount / $line_subtotal ) * 100;
			}
			
			// Log raw values for debugging
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Raw WC values: get_subtotal()=%s, get_total()=%s, product_regular_price=%s, discount_amount=%s, discount_percentage=%.2f%%' ), 
				$order_id, 
				$item_name,
				$line_subtotal,
				$line_total,
				$product_regular_price > 0 ? $product_regular_price : 'N/A',
				$line_discount,
				$discount_percentage
			), 'api' );
			
			// If we're adding discount as separate line, use original subtotal for product line
			// If we're mapping discount to product line, add discount percentage to line item
			if ( $order_map_discount_to_product_line ) {
				// Discount should be shown in the "Disc.%" column of the line item
				// CRITICAL: Use original price (subtotal) for price_unit, NOT the discounted total
				// Example: Original price = 100, Discount = 10, Final = 90
				// price_unit MUST be 100 (original), discount = 10%, Odoo will calculate: 100 * (1 - 10%) = 90
				
				// Calculate price_unit from original subtotal
				$price_unit = $line_subtotal / max( 1, absint( $quantity ) );
				
				// Double-check: if subtotal seems wrong (equals total when discount exists), recalculate
				// This handles cases where get_subtotal() might return discounted price
				if ( abs( $line_subtotal - $line_total ) < 0.01 && $line_discount > 0.01 ) {
					// get_subtotal() returned discounted price, recalculate original
					// Use the discount_percentage we already calculated
					if ( $discount_percentage > 0 && $discount_percentage < 100 ) {
						$price_unit = $line_total / ( 1 - ( $discount_percentage / 100 ) ) / max( 1, absint( $quantity ) );
						$line_subtotal = $price_unit * $quantity;
						$line_discount = $line_subtotal - $line_total;
						// Recalculate discount percentage with corrected values
						$discount_percentage = ( $line_discount / $line_subtotal ) * 100;
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - get_subtotal() returned discounted price. Recalculated original: %s, discount_percentage: %.2f%%' ), 
							$order_id, 
							$item_name,
							erp7sync_format_price( $line_subtotal ),
							$discount_percentage
						), 'api' );
					}
				}
				
				// Verify calculation: price_unit * (1 - discount%) should equal line_total
				$calculated_total = $price_unit * ( 1 - ( $discount_percentage / 100 ) ) * $quantity;
				$difference = abs( $calculated_total - $line_total );
				
				if ( $line_discount > 0 ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Adding discount to line item. Original Subtotal: %s, Discount Amount: %s, Discount %%: %.2f%%, Final Total: %s, Unit Price (original): %s, Calculated Total: %s, Difference: %s' ), 
						$order_id, 
						$item_name, 
						erp7sync_format_price( $line_subtotal ),
						erp7sync_format_price( $line_discount ),
						$discount_percentage,
						erp7sync_format_price( $line_total ),
						erp7sync_format_price( $price_unit ),
						erp7sync_format_price( $calculated_total ),
						erp7sync_format_price( $difference )
					), 'api' );
					
					// Warn if there's a significant difference (more than 0.01)
					if ( $difference > 0.01 ) {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Price calculation mismatch! Expected: %s, Calculated: %s, Difference: %s' ), 
							$order_id, 
							$item_name,
							erp7sync_format_price( $line_total ),
							erp7sync_format_price( $calculated_total ),
							erp7sync_format_price( $difference )
						), 'api' );
					}
				} else {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - No discount, using price: %s (unit: %s)' ), 
						$order_id, 
						$item_name,
						erp7sync_format_price( $line_total ),
						erp7sync_format_price( $price_unit )
					), 'api' );
				}
			} else {
				// Discount goes on a separate line, so this line carries the full price.
				$price_unit = $line_subtotal / max( 1, absint( $quantity ) );
				$discount_percentage = 0; // No discount on line item when using separate discount line

				// ...but that separate line only exists when a discount product is
				// configured. Without one, the discount was dropped entirely: the
				// product lines went out at full price and no compensating line
				// followed, so Odoo billed more than WooCommerce charged. A 10%
				// coupon on a 12,688 order left Odoo 1,268.80 too high.
				//
				// With nowhere to put it, put it on the line it came from.
				// Only when the discount will not appear as its own line. Both at
				// once would take it off twice.
				if ( $line_discount > 0.01 && ! $erp7sync_discount_as_line ) {
					$discount_percentage = ( $line_subtotal > 0 )
						? min( 100, round( ( $line_discount / $line_subtotal ) * 100, 4 ) )
						: 0;
					$this->logger->info(
						sprintf(
							erp7sync_log_text( 'Order %1$d: Item "%2$s" — no discount product configured, so the %3$s discount is applied to the line itself (%4$s%%).' ),
							$order_id,
							$item_name,
							erp7sync_format_price( $line_discount ),
							$discount_percentage
						),
						'api'
					);
				}
				if ( $line_discount > 0 ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" will have discount of %s added as separate line (using original price: %s, unit price: %s)' ), 
						$order_id, 
						$item_name, 
						erp7sync_format_price( $line_discount ), 
						erp7sync_format_price( $line_subtotal ),
						erp7sync_format_price( $price_unit )
					), 'api' );
				}
			}
			
			// Get tax IDs for this line item - prioritize configured default tax
			$tax_ids = array();
			
			// First, try to use configured default tax from settings
			if ( ! empty( $default_tax_id ) ) {
				$tax_id_int = absint( $default_tax_id );
				if ( $tax_id_int > 0 ) {
					// Verify tax exists in Odoo before using it
					$tax_check = $this->call_method( 'account.tax', 'read', array( array( $tax_id_int ), array( 'id', 'name', 'amount', 'active' ) ) );
					if ( is_wp_error( $tax_check ) || empty( $tax_check ) ) {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Tax ID %d does not exist in Odoo or is invalid. Falling back to WooCommerce tax mapping.' ), $order_id, $item_name, $tax_id_int ), 'api' );
						$tax_ids = $this->get_odoo_tax_ids_for_item( $item, $order_id );
						if ( ! empty( $tax_ids ) ) {
							$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Mapped taxes from WooCommerce: %s' ), $order_id, $item_name, implode( ', ', $tax_ids ) ), 'api' );
						}
					} else {
						$tax_name = isset( $tax_check[0]['name'] ) ? $tax_check[0]['name'] : 'Unknown';
						$tax_amount = isset( $tax_check[0]['amount'] ) ? $tax_check[0]['amount'] : 0;
						$tax_active = isset( $tax_check[0]['active'] ) ? $tax_check[0]['active'] : false;
						if ( ! $tax_active ) {
							$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Tax ID %d ("%s") is INACTIVE in Odoo. Tax may not calculate.' ), $order_id, $item_name, $tax_id_int, $tax_name ), 'api' );
						}
						$tax_ids[] = $tax_id_int;
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Using configured default tax ID: %d ("%s", %.2f%%, active: %s)' ), 
							$order_id, 
							$item_name, 
							$tax_id_int,
							$tax_name,
							// Odoo's account.tax.amount for a percent tax IS the
							// percentage: 10 means 10%. Scaling it logged the
							// store's 10% tax as "1000.00%", which reads like a
							// misconfiguration to whoever is chasing a tax total.
							$tax_amount,
							$tax_active ? 'yes' : 'no'
						), 'api' );
					}
				} else {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Invalid default tax ID in settings: "%s". Falling back to WooCommerce tax mapping.' ), $order_id, $item_name, $default_tax_id ), 'api' );
					// Fallback: try to map from WooCommerce tax rates
					$tax_ids = $this->get_odoo_tax_ids_for_item( $item, $order_id );
					if ( ! empty( $tax_ids ) ) {
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Mapped taxes from WooCommerce: %s' ), $order_id, $item_name, implode( ', ', $tax_ids ) ), 'api' );
					}
				}
			} else {
				// Fallback: try to map from WooCommerce tax rates
				$tax_ids = $this->get_odoo_tax_ids_for_item( $item, $order_id );
				if ( ! empty( $tax_ids ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Mapped taxes from WooCommerce: %s' ), $order_id, $item_name, implode( ', ', $tax_ids ) ), 'api' );
				}
			}
			
			// "VAT from WooCommerce on each line": the rate WooCommerce charged wins
			// over the default tax, so a 5.5% book and a 20% gift card each get
			// theirs, and an untaxed line stays untaxed. A rate Odoo has no tax
			// for keeps what was chosen above.
			$erp7sync_line_untaxed = false;
			$erp7sync_rates        = function_exists( 'erp7sync_order_item_tax_rates' ) ? erp7sync_order_item_tax_rates( $item ) : null;
			if ( null !== $erp7sync_rates ) {
				if ( array() === $erp7sync_rates ) {
					$tax_ids               = array();
					$erp7sync_line_untaxed = true;
				} else {
					$erp7sync_from_wc = $this->get_odoo_tax_ids_for_item( $item, $order_id );
					if ( count( $erp7sync_from_wc ) === count( $erp7sync_rates ) ) {
						$tax_ids = $erp7sync_from_wc;
					} else {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: Item "%2$s" — no Odoo sales tax matches WooCommerce\'s %3$s%%; keeping the tax chosen without it.' ), $order_id, $item_name, implode( ' + ', $erp7sync_rates ) ), 'api' );
					}
				}
			}

			// Build line data - ensure price_unit is explicitly set to original price when discount mapping is enabled
			$line_data = array(
				'product_id'     => $product_id,
				'product_uom_qty'=> $quantity,
				'price_unit'     => (float) erp7sync_format_price( $price_unit ),
				'name'           => sanitize_text_field( $item->get_name() ),
			);
			
			// Log the price_unit being sent to Odoo for debugging
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Sending to Odoo: price_unit=%s (original), quantity=%s, discount_percentage=%s, expected_final=%s' ), 
				$order_id, 
				$item_name,
				erp7sync_format_price( $price_unit ),
				$quantity,
				$discount_percentage > 0 ? sprintf( '%.2f%%', $discount_percentage ) : '0%',
				$discount_percentage > 0 ? erp7sync_format_price( $price_unit * ( 1 - ( $discount_percentage / 100 ) ) ) : erp7sync_format_price( $price_unit )
			), 'api' );
			
			// Send the discount whenever we computed one — either because the store
			// maps discounts onto product lines, or because the fallback above had
			// nowhere else to put it.
			if ( $discount_percentage > 0 && $line_discount > 0 ) {
				// Add standard Odoo discount field (percentage)
				$line_data['discount'] = (float) round( $discount_percentage, 2 );
				
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Added discount to line item. Percentage: %.2f%%, Discount Amount: %s' ), 
					$order_id, 
					$item_name, 
					$discount_percentage,
					erp7sync_format_price( $line_discount )
				), 'api' );
			}
			
			// Add taxes if we have any - check which field name to use based on Odoo version
			// Odoo < 19 uses 'tax_id', Odoo 19+ uses 'tax_ids'
			if ( ! empty( $tax_ids ) ) {
				// Try to determine the correct field name
				$tax_field_name = $this->get_tax_field_name_for_sale_order_line();
				if ( $tax_field_name ) {
					// Format: [6, 0, [ids]] - replace all taxes with these IDs
					$line_data[ $tax_field_name ] = array( array( 6, 0, $tax_ids ) );
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Added %d tax(es) to line using field "%s": %s' ), $order_id, $item_name, count( $tax_ids ), $tax_field_name, implode( ', ', $tax_ids ) ), 'api' );
				} else {
					// Fallback: Based on earlier error "Invalid field 'tax_id'", default to tax_ids (Odoo 19+)
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - Could not determine tax field name, using tax_ids (Odoo 19+) as fallback' ), $order_id, $item_name ), 'api' );
					$line_data['tax_ids'] = array( array( 6, 0, $tax_ids ) );
				}
			} elseif ( $erp7sync_line_untaxed ) {
				// WooCommerce charged no tax on this line, so Odoo must not either.
				$tax_field_name = $this->get_tax_field_name_for_sale_order_line();
				$line_data[ $tax_field_name ? $tax_field_name : 'tax_ids' ] = array( array( 6, 0, array() ) );
			} else {
				// If no taxes configured or found, let Odoo use product's default taxes automatically
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Item "%s" - No taxes configured or found! Check settings for "Select Tax Type". Odoo will use product default taxes if available.' ), $order_id, $item_name ), 'api' );
			}

			// The same unit price with the tax WooCommerce charged on it. The
			// price above is the line's before any coupon, so is its tax.
			$erp7sync_item_subtotal = (float) $item->get_subtotal();
			if ( $erp7sync_item_subtotal > 0 && abs( (float) $item->get_subtotal_tax() ) > 0.00001 ) {
				$erp7sync_prices_with_tax[ count( $order_line_values ) ] = (float) erp7sync_format_price( $price_unit * ( 1 + (float) $item->get_subtotal_tax() / $erp7sync_item_subtotal ) );
			}
			$order_line_values[] = array(
				0,
				0,
				$line_data,
			);
		}

		// Add discount as separate line item if default_discount_product is set and not mapping to product lines
		$discount_total = abs( (float) $order->get_total_discount() );
		if ( $discount_total > 0 && $erp7sync_discount_as_line ) {
			// Fall back to a dedicated SKU when the store has not named one, so
			// the discount always has somewhere to live.
			$erp7sync_discount_sku = '' !== $order_default_discount_product ? $order_default_discount_product : 'wc-discount';

			// Find discount product in Odoo by SKU
			$discount_product_id = $this->find_product_in_odoo_by_sku( $erp7sync_discount_sku );

			// If not found, create the discount product
			if ( ! $discount_product_id ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Discount product with SKU "%s" not found. Creating discount product in Odoo...' ), $order_id, $order_default_discount_product ), 'api' );
				$discount_product_id = $this->create_or_get_discount_product( $erp7sync_discount_sku );
				
				if ( is_wp_error( $discount_product_id ) ) {
					// Carrying on without the line would export an order whose
					// total is higher than the customer paid, and nothing
					// downstream would notice. Stop instead — the queue retries.
					$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Failed to create discount product: %s' ), $order_id, $discount_product_id->get_error_message() ), 'api' );
					return new WP_Error(
						'discount_product_failed',
						sprintf(
							/* translators: %1$d: WooCommerce order id, %2$s: underlying error */
							__( 'Order %1$d not exported: the discount of this order could not be represented in Odoo (%2$s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$order_id,
							$discount_product_id->get_error_message()
						)
					);
				}
			}
			
			// One discount line per VAT rate, each with that rate's Odoo tax, so
			// the coupon takes the tax down as it does in WooCommerce. A single
			// untaxed line left Odoo taxing the full price (QA 19 Oct, A8: 56.47
			// against 55.80). Falls back to the one line below when the store has
			// no tax, or a rate has no Odoo tax to match.
			$erp7sync_discount_lines = array();
			$erp7sync_discount_split = $discount_product_id && function_exists( 'erp7sync_order_discount_by_rate' ) ? erp7sync_order_discount_by_rate( $order ) : null;
			// The same groups, in the same order, with what each took off with tax.
			$erp7sync_discount_with_tax = $erp7sync_discount_split && function_exists( 'erp7sync_order_discount_by_rate_with_tax' ) ? erp7sync_order_discount_by_rate_with_tax( $order ) : array();
			if ( $erp7sync_discount_split ) {
				$tax_field_name = $this->get_tax_field_name_for_sale_order_line();
				foreach ( $erp7sync_discount_split as $erp7sync_group ) {
					$erp7sync_group_taxes = empty( $erp7sync_group['odoo_tax_ids'] ) ? array() : $erp7sync_group['odoo_tax_ids'];
					foreach ( ( $erp7sync_group_taxes ? array() : $erp7sync_group['rates'] ) as $erp7sync_rate ) {
						$erp7sync_tax = $this->find_odoo_tax_by_rate( $erp7sync_rate, $order_id );
						if ( ! $erp7sync_tax ) {
							$erp7sync_discount_lines = array();
							$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: no Odoo sales tax matches %2$s%% for the discount; sending it as one line instead.' ), $order_id, $erp7sync_rate ), 'api' );
							break 2;
						}
						$erp7sync_group_taxes[] = $erp7sync_tax;
					}
					$erp7sync_discount_lines[] = array(
						'product_id'      => $discount_product_id,
						'product_uom_qty' => 1,
						'price_unit'      => (float) erp7sync_format_price( -$erp7sync_group['amount'] ),
						'name'            => count( $erp7sync_discount_split ) > 1 && $erp7sync_group['rates']
							/* translators: %s: VAT rate(s), e.g. 20% */
							? sprintf( __( 'Discount (%s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), implode( ' + ', array_map( static function ( $r ) { return rtrim( rtrim( number_format( $r, 4, '.', '' ), '0' ), '.' ) . '%'; }, $erp7sync_group['rates'] ) ) )
							: __( 'Discount', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						( $tax_field_name ? $tax_field_name : 'tax_ids' ) => array( array( 6, 0, array_values( array_unique( $erp7sync_group_taxes ) ) ) ),
					);
				}
			}
			if ( $erp7sync_discount_lines ) {
				foreach ( $erp7sync_discount_lines as $erp7sync_discount_index => $erp7sync_discount_line ) {
					$erp7sync_off_with_tax = isset( $erp7sync_discount_with_tax[ $erp7sync_discount_index ]['amount_incl_tax'] ) ? (float) $erp7sync_discount_with_tax[ $erp7sync_discount_index ]['amount_incl_tax'] : 0.0;
					if ( abs( $erp7sync_off_with_tax - (float) ( $erp7sync_discount_split[ $erp7sync_discount_index ]['amount'] ?? 0 ) ) > 0.005 ) {
						$erp7sync_prices_with_tax[ count( $order_line_values ) ] = (float) erp7sync_format_price( -$erp7sync_off_with_tax );
					}
					$order_line_values[] = array( 0, 0, $erp7sync_discount_line );
				}
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d: discount sent as %2$d line(s), one per VAT rate.' ), $order_id, count( $erp7sync_discount_lines ) ), 'api' );
			} elseif ( $discount_product_id ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Adding discount line using product SKU "%s" (Odoo ID: %d)' ), $order_id, $order_default_discount_product, $discount_product_id ), 'api' );
				
				$discount_line_data = array(
					'product_id'     => $discount_product_id,
					'product_uom_qty'=> 1,
					'price_unit'     => (float) erp7sync_format_price( -$discount_total ), // Negative for discount
					'name'           => __( 'Discount', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				);
				
				// Add default tax to discount line if configured
				if ( ! empty( $default_tax_id ) ) {
					$tax_field_name = $this->get_tax_field_name_for_sale_order_line();
					if ( $tax_field_name ) {
						$discount_line_data[ $tax_field_name ] = array( array( 6, 0, array( absint( $default_tax_id ) ) ) );
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Added default tax to discount line' ), $order_id ), 'api' );
					}
				}
				// What the coupon took off with tax, for when that tax is included
				// in price, as the lines split by rate above carry it.
				if ( abs( (float) $order->get_discount_tax() ) > 0.00001 ) {
					$erp7sync_prices_with_tax[ count( $order_line_values ) ] = (float) erp7sync_format_price( -( $discount_total + abs( (float) $order->get_discount_tax() ) ) );
				}
				
				$order_line_values[] = array(
					0,
					0,
					$discount_line_data,
				);
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not find or create discount product with SKU "%s". Discount will not be added as separate line.' ), $order_id, $order_default_discount_product ), 'api' );
			}
		} elseif ( $discount_total > 0 && empty( $order_default_discount_product ) && ! $order_map_discount_to_product_line ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Order has discount of %s but default discount product is not configured. Discount will not be added as separate line.' ), $order_id, erp7sync_format_price( $discount_total ) ), 'api' );
		}

		// Add shipping as line item: use Default Shipping Product Mapping if set; otherwise create a service product named after the shipping method.
		$shipping_total = (float) $order->get_shipping_total();
		$raw_shipping_method_name = $order->get_shipping_method();
		$has_shipping_method      = ! empty( $raw_shipping_method_name );
		// Some WC configurations return an empty value from get_shipping_method() even when shipping exists,
		// so also check get_shipping_methods() for a stronger signal.
		if ( ! $has_shipping_method && method_exists( $order, 'get_shipping_methods' ) ) {
			$shipping_methods = $order->get_shipping_methods();
			if ( ! empty( $shipping_methods ) && is_array( $shipping_methods ) ) {
				$has_shipping_method = true;
			}
		}
		$has_shipping_details    = false;
		if ( method_exists( $order, 'get_items' ) ) {
			$shipping_items    = $order->get_items( 'shipping' );
			$has_shipping_details = ! empty( $shipping_items );
		}
		// Add shipping line even when shipping is free (shipping_total == 0),
		// as long as WooCommerce has a shipping method/details.
		if ( $has_shipping_method || $has_shipping_details ) {
			$shipping_product_id = null;
			$shipping_method_name = $raw_shipping_method_name;
			if ( empty( $shipping_method_name ) ) {
				$shipping_method_name = __( 'Shipping', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			}
			$shipping_method_name = sanitize_text_field( $shipping_method_name );

			if ( ! empty( $order_default_shipping_product ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Adding shipping line using configured product SKU "%s" (shipping total: %s)' ), $order_id, $order_default_shipping_product, erp7sync_format_price( $shipping_total ) ), 'api' );
				$shipping_product_id = $this->find_product_in_odoo_by_sku( $order_default_shipping_product );
				if ( ! $shipping_product_id ) {
					$shipping_product_id = $this->create_or_get_shipping_product( $order_default_shipping_product );
				}
				if ( is_wp_error( $shipping_product_id ) ) {
					// Dropping the shipping line understates the Odoo total.
					$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Failed to create shipping product: %s' ), $order_id, $shipping_product_id->get_error_message() ), 'api' );
					return new WP_Error(
						'shipping_product_failed',
						sprintf(
							/* translators: %1$d: WooCommerce order id, %2$s: underlying error */
							__( 'Order %1$d not exported: its shipping charge could not be represented in Odoo (%2$s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$order_id,
							$shipping_product_id->get_error_message()
						)
					);
				}
			} else {
				// Default Shipping Product Mapping is empty: create a service product with the name of the shipping method and attach to order.
				$shipping_info = $this->get_order_shipping_method_name_and_sku( $order );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Default shipping product not set; creating/finding service product for "%s" (SKU: %s)' ), $order_id, $shipping_info['name'], $shipping_info['sku'] ), 'api' );
				$shipping_product_id = $this->create_or_get_shipping_product_by_name( $shipping_info['sku'], $shipping_info['name'] );
				if ( is_wp_error( $shipping_product_id ) ) {
					// Dropping the shipping line understates the Odoo total.
					$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Failed to create shipping product by name: %s' ), $order_id, $shipping_product_id->get_error_message() ), 'api' );
					return new WP_Error(
						'shipping_product_failed',
						sprintf(
							/* translators: %1$d: WooCommerce order id, %2$s: underlying error */
							__( 'Order %1$d not exported: its shipping charge could not be represented in Odoo (%2$s).', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$order_id,
							$shipping_product_id->get_error_message()
						)
					);
				}
			}

			if ( $shipping_product_id ) {
				$shipping_line_data = array(
					'product_id'     => $shipping_product_id,
					'product_uom_qty'=> 1,
					'price_unit'     => (float) erp7sync_format_price( $shipping_total ),
					'name'           => $shipping_method_name,
				);
				$erp7sync_ship_rates = function_exists( 'erp7sync_order_shipping_tax_rates' ) ? erp7sync_order_shipping_tax_rates( $order ) : null;
				$erp7sync_ship_taxes = function_exists( 'erp7sync_order_shipping_mapped_tax_ids' ) ? erp7sync_order_shipping_mapped_tax_ids( $order ) : null;
				if ( null === $erp7sync_ship_taxes && null !== $erp7sync_ship_rates ) {
					$erp7sync_ship_taxes = array();
					foreach ( $erp7sync_ship_rates as $erp7sync_ship_rate ) {
						$erp7sync_ship_tax = $this->find_odoo_tax_by_rate( $erp7sync_ship_rate, $order_id );
						if ( ! $erp7sync_ship_tax ) {
							$erp7sync_ship_taxes = null; // no match: fall back to the shipping tax setting
							break;
						}
						$erp7sync_ship_taxes[] = $erp7sync_ship_tax;
					}
				}
				if ( null !== $erp7sync_ship_taxes ) {
					// The rate WooCommerce charged on shipping, as with product lines.
					$tax_field_name = $this->get_tax_field_name_for_sale_order_line();
					$shipping_line_data[ $tax_field_name ? $tax_field_name : 'tax_ids' ] = array( array( 6, 0, array_values( array_unique( $erp7sync_ship_taxes ) ) ) );
				} elseif ( ! empty( $shipping_tax_id ) ) {
					$tax_field_name = $this->get_tax_field_name_for_sale_order_line();
					if ( $tax_field_name ) {
						$shipping_line_data[ $tax_field_name ] = array( array( 6, 0, array( absint( $shipping_tax_id ) ) ) );
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Added shipping tax ID %s to shipping line' ), $order_id, $shipping_tax_id ), 'api' );
					}
				} else {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Shipping tax not configured. Shipping line created without tax.' ), $order_id ), 'api' );
				}
				if ( abs( (float) $order->get_shipping_tax() ) > 0.00001 ) {
					$erp7sync_prices_with_tax[ count( $order_line_values ) ] = (float) erp7sync_format_price( $shipping_total + (float) $order->get_shipping_tax() );
				}
				$order_line_values[] = array( 0, 0, $shipping_line_data );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Shipping line added (Odoo product ID: %d)' ), $order_id, $shipping_product_id ), 'api' );
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not find or create shipping product. Shipping will not be added as separate line.' ), $order_id ), 'api' );
			}
		}

		// Fee lines (WooCommerce "fee" items: handling, gift wrap, surcharges).
		//
		// These were dropped entirely. Shipping got a line, products got lines,
		// and anything the store charged as a fee simply vanished — so Odoo
		// under-billed by the fee amount on every order carrying one.
		//
		// Reuses the same service-product helper as shipping: find or create a
		// product named after the fee, then add it as a one-unit line.
		if ( method_exists( $order, 'get_items' ) ) {
			foreach ( $order->get_items( 'fee' ) as $erp7sync_fee ) {
				$erp7sync_fee_total = (float) $erp7sync_fee->get_total();
				$erp7sync_fee_name  = sanitize_text_field( $erp7sync_fee->get_name() );
				if ( '' === $erp7sync_fee_name ) {
					$erp7sync_fee_name = __( 'Fee', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
				}
				// A zero fee is not worth a line; a negative one is a discount and
				// Odoo accepts it as a negative price.
				if ( abs( $erp7sync_fee_total ) < 0.01 ) {
					continue;
				}

				$erp7sync_fee_sku = 'wc-fee-' . sanitize_title( $erp7sync_fee_name );
				$erp7sync_fee_product = $this->create_or_get_shipping_product_by_name( $erp7sync_fee_sku, $erp7sync_fee_name );
				if ( is_wp_error( $erp7sync_fee_product ) || ! $erp7sync_fee_product ) {
					// Skipping the fee understates the Odoo total by its amount.
					$this->logger->error(
						sprintf( erp7sync_log_text( 'Order %1$d: could not create a product for fee "%2$s".' ), $order_id, $erp7sync_fee_name ),
						'api'
					);
					return new WP_Error(
						'fee_product_failed',
						sprintf(
							/* translators: %1$d: WooCommerce order id, %2$s: fee name */
							__( 'Order %1$d not exported: the fee "%2$s" could not be represented in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
							$order_id,
							$erp7sync_fee_name
						)
					);
				}

				$erp7sync_fee_line = array(
					'product_id'      => $erp7sync_fee_product,
					'product_uom_qty' => 1,
					'price_unit'      => (float) erp7sync_format_price( $erp7sync_fee_total ),
					'name'            => $erp7sync_fee_name,
				);
				// Fees are taxed in WooCommerce, so carry the same tax the product
				// lines use rather than leaving Odoo to guess.
				if ( ! empty( $default_tax_id ) ) {
					$erp7sync_fee_tax_field = $this->get_tax_field_name_for_sale_order_line();
					if ( $erp7sync_fee_tax_field ) {
						$erp7sync_fee_line[ $erp7sync_fee_tax_field ] = array( array( 6, 0, array( absint( $default_tax_id ) ) ) );
					}
				}
				if ( abs( (float) $erp7sync_fee->get_total_tax() ) > 0.00001 ) {
					$erp7sync_prices_with_tax[ count( $order_line_values ) ] = (float) erp7sync_format_price( $erp7sync_fee_total + (float) $erp7sync_fee->get_total_tax() );
				}
				$order_line_values[] = array( 0, 0, $erp7sync_fee_line );
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Order %1$d: exported fee "%2$s" (%3$s) as an order line.' ), $order_id, $erp7sync_fee_name, erp7sync_format_price( $erp7sync_fee_total ) ),
					'api'
				);
			}
		}

		if ( empty( $order_line_values ) ) {
			return new WP_Error( 'empty_lines', __( 'Order has no valid line items.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$order_vals['order_line'] = $order_line_values;

		// Log complete order data before sending to Odoo API
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: ========== COMPLETE ORDER DATA BEFORE SENDING TO ODOO API ==========' ), $order_id ), 'api' );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: %s' ), $order_id, wp_json_encode( $order_vals, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), 'api' );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: ========== END ORDER DATA ==========' ), $order_id ), 'api' );

		// Check if order already exists in Odoo
		$existing_odoo_order_id = erp7sync_get_order_meta( $order, '_erp7sync_order_id', true );
		$created_order_id = 0;
		
		if ( ! empty( $existing_odoo_order_id ) ) {
			// Order already exists in Odoo, use existing ID and update invoice/shipping contacts if needed
			$created_order_id = absint( $existing_odoo_order_id );
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Order already exists in Odoo (ID: %d), updating invoice/shipping contacts' ), $order->get_id(), $created_order_id ), 'api' );
			$update_vals = array(
				'partner_invoice_id'  => $order_invoice_id,
				'partner_shipping_id' => $order_shipping_id,
			);
			$write = $this->update_record( 'sale.order', $created_order_id, $update_vals );
			if ( is_wp_error( $write ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Failed to update invoice/shipping on existing Odoo order: %s' ), $order_id, $write->get_error_message() ), 'api' );
			}
		} else {
			// The local meta is not proof the order was never exported: a create
			// can succeed in Odoo while the confirmation back to WordPress is
			// lost (timeout, dropped callback), leaving no meta — and the next
			// attempt would create the order a second time. Every export stamps
			// origin with 'Woo #<id>', so ask Odoo before creating and adopt the
			// existing order instead of duplicating it. A failed lookup falls
			// through to create: duplicating on a broken connection is the
			// lesser evil to silently exporting nothing.
			$erp7sync_adopted = $this->find_existing_odoo_order_by_origin( $order_id, $order_number );
			if ( $erp7sync_adopted > 0 ) {
				$created_order_id = $erp7sync_adopted;
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: An Odoo order with origin "Woo #%d" already exists (ID: %d) — adopting it instead of creating a duplicate. The previous export likely succeeded without its confirmation reaching WordPress.' ), $order_id, $order_id, $created_order_id ), 'order' );
			} else {
				// Create new order in Odoo
				$created_order_id = $this->create_record( 'sale.order', $order_vals );
				if ( is_wp_error( $created_order_id ) ) {
					return $created_order_id;
				}
				$erp7sync_created_here = true;
			}
		}

		// If state was set to 'sale' but Odoo didn't accept it (workflow restriction),
		// try to confirm the order using action_confirm as fallback
		if ( 'sale' === $order_creation_state ) {
			// Check if order was actually created with 'sale' state
			// If not, confirm it using action_confirm
			$check_order = $this->call_method( 'sale.order', 'read', array( array( $created_order_id ), array( 'state' ) ) );
			if ( ! is_wp_error( $check_order ) && isset( $check_order[0]['state'] ) ) {
				$actual_state = $check_order[0]['state'];
				if ( 'sale' !== $actual_state ) {
					// State wasn't set to 'sale', so confirm it
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: State is "%s" instead of "sale", confirming order...' ), $order_id, $actual_state ), 'api' );
					$confirm_result = $this->call_method( 'sale.order', 'action_confirm', array( array( $created_order_id ) ) );
					if ( is_wp_error( $confirm_result ) ) {
						$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Failed to confirm order in Odoo: %s' ), $order_id, $confirm_result->get_error_message() ), 'api' );
					} else {
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Confirmed in Odoo (state changed to sale)' ), $order_id ), 'api' );
					}
				} else {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Created with state "sale" as requested' ), $order_id ), 'api' );
				}
			}
		} else {
			// Created as draft/quotation
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Created as quotation in Odoo (state: draft)' ), $order_id ), 'api' );
		}

		// CRITICAL: In Odoo, taxes are computed fields that recalculate when:
		// 1. Order lines are created/updated with tax_ids
		// 2. Order is confirmed (action_confirm)
		// 3. Order is saved after line changes
		// Since we're creating via API, we need to ensure tax calculation is triggered
		// The most reliable way is to confirm the order, which triggers all computed fields including taxes
		// `name` rides along on a read this method already makes, so the order's
		// Odoo reference costs nothing extra. Without it the only thing stored
		// was the internal row id, and every screen that wanted to name the
		// order could say "#1141" — a number that appears nowhere in Odoo's own
		// interface and means nothing to the person being asked about it.
		// Before the read below, so the total it checks is the corrected one.
		if ( ! empty( $erp7sync_created_here ) ) {
			$this->reprice_lines_with_included_tax( $order_id, absint( $created_order_id ), $order_line_values, $erp7sync_prices_with_tax );
		}
		$order_state_check = $this->call_method( 'sale.order', 'read', array( array( $created_order_id ), array( 'state', 'amount_tax', 'amount_total', 'name' ) ) );

		// Odoo's total against WooCommerce's, on the read just made: a few cents
		// of rounding (a Disc.% kept to two decimals, a unit price to the cent)
		// get a line of their own; a real difference is logged, not covered.
		if ( ! empty( $erp7sync_created_here ) && ! is_wp_error( $order_state_check ) && isset( $order_state_check[0]['amount_total'] ) ) {
			$this->match_order_total_to_woocommerce( $order, absint( $created_order_id ), (float) $order_state_check[0]['amount_total'] );
		}
		$needs_confirmation = false;
		$original_state = 'draft';
		if ( ! is_wp_error( $order_state_check ) && ! empty( $order_state_check ) && ! empty( $order_state_check[0]['name'] ) ) {
			erp7sync_update_order_meta( $order, '_erp7sync_order_name', sanitize_text_field( (string) $order_state_check[0]['name'] ) );
		}
		if ( ! is_wp_error( $order_state_check ) && ! empty( $order_state_check ) && isset( $order_state_check[0]['state'] ) ) {
			$original_state = $order_state_check[0]['state'];
			$current_tax = isset( $order_state_check[0]['amount_tax'] ) ? (float) $order_state_check[0]['amount_tax'] : 0;
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Order state: %s, Current tax amount: %s' ), $order_id, $original_state, erp7sync_format_price( $current_tax ) ), 'api' );
			
			// Confirm order if it's in draft/sent state to trigger tax calculation.
			//
			// Only when the store asked for a confirmed order, or when it asked
			// for an invoice — Odoo cannot invoice a quotation, so that request
			// genuinely requires confirmation and the conflict is logged rather
			// than resolved silently.
			//
			// This block used to run unconditionally "to trigger tax
			// calculation", which quietly confirmed every quotation and made
			// "Odoo Order Creation State: Quotation" a setting that did nothing.
			// Odoo computes amount_tax on a draft order from the lines' own
			// taxes, so the confirmation was never what produced the figure.
			$erp7sync_may_confirm = ( 'sale' === $order_creation_state ) || $should_create_invoice;
			if ( ! $erp7sync_may_confirm && ( 'draft' === $original_state || 'sent' === $original_state ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Left as a quotation in Odoo, as configured. Taxes are computed on the draft from the order lines.' ), $order_id ), 'api' );
			}
			if ( $erp7sync_may_confirm && 'sale' !== $order_creation_state && $should_create_invoice ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: "Quotation" is set, but an invoice was requested for this status and Odoo cannot invoice a quotation — confirming the order.' ), $order_id ), 'api' );
			}
			if ( $erp7sync_may_confirm && ( 'draft' === $original_state || 'sent' === $original_state ) ) {
				$needs_confirmation = true;
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Order is in "%s" state, confirming to trigger tax calculation' ), $order_id, $original_state ), 'api' );
				$confirm_result = $this->call_method( 'sale.order', 'action_confirm', array( array( $created_order_id ) ) );
				if ( is_wp_error( $confirm_result ) ) {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Failed to confirm order for tax calculation: %s' ), $order_id, $confirm_result->get_error_message() ), 'api' );
				} else {
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Order confirmed to trigger tax calculation' ), $order_id ), 'api' );
					// Re-read to check if tax was calculated
					$order_after_confirm = $this->call_method( 'sale.order', 'read', array( array( $created_order_id ), array( 'amount_tax', 'amount_total', 'state' ) ) );
					if ( ! is_wp_error( $order_after_confirm ) && ! empty( $order_after_confirm ) ) {
						$tax_after = isset( $order_after_confirm[0]['amount_tax'] ) ? (float) $order_after_confirm[0]['amount_tax'] : 0;
						$total_after = isset( $order_after_confirm[0]['amount_total'] ) ? (float) $order_after_confirm[0]['amount_total'] : 0;
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: After confirmation - Tax: %s, Total: %s' ), $order_id, erp7sync_format_price( $tax_after ), erp7sync_format_price( $total_after ) ), 'api' );
					}
				}
			} elseif ( 'sale' === $original_state && $current_tax <= 0 ) {
				// Order is already confirmed but tax is 0 - this means tax_ids might not be triggering calculation
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Order is confirmed but tax is 0. Tax IDs may not be set correctly or taxes may not be configured properly in Odoo.' ), $order_id ), 'api' );
			}
		}

		// Read the lines back to log the taxes Odoo put on each, and check the
		// order's tax total below.
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Triggering tax recalculation for Odoo order %d' ), $order_id, $created_order_id ), 'api' );
		
		// Read all order lines to get their IDs and values.
		// One tax field name, detected — not both. Requesting tax_id and tax_ids
		// together meant the read carried a field the instance does not have,
		// whichever major it runs, and Odoo rejects a read for an unknown field.
		$erp7sync_tax_field = $this->get_tax_field_name_for_sale_order_line();
		$order_lines_read = $this->search_then_read(
			'sale.order.line',
			array( array( 'order_id', '=', $created_order_id ) ),
			array( 'id', 'product_id', 'product_uom_qty', 'price_unit', $erp7sync_tax_field ? $erp7sync_tax_field : 'tax_ids' )
		);
		
		if ( ! is_wp_error( $order_lines_read ) && ! empty( $order_lines_read ) ) {
			// Log what tax_ids are currently on each line
			foreach ( $order_lines_read as $line ) {
				$line_tax_ids = isset( $line['tax_ids'] ) ? (array) $line['tax_ids'] : ( isset( $line['tax_id'] ) ? (array) $line['tax_id'] : array() );
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Line %d (product_id: %s) - Current tax_ids: %s' ), 
					$order_id, 
					$line['id'],
					isset( $line['product_id'] ) ? $line['product_id'][0] : 'N/A',
					! empty( $line_tax_ids ) ? implode( ', ', $line_tax_ids ) : 'NONE'
				), 'api' );
			}
			
			// Odoo computes each line's taxes when the line is created, so the
			// lines are not written back. A per-line write of price_unit and taxes
			// once sat here: it wrote back the values it had just read, one call
			// per line.
			//
			// The order's date is written back, though: when the order was confirmed
			// with action_confirm above, Odoo set date_order to the moment of
			// confirmation, and the order should carry the date the customer
			// ordered on.
			$order_update = $this->call_method( 'sale.order', 'write', array(
				array( $created_order_id ),
				array( 'date_order' => $date_order )
			) );
			if ( is_wp_error( $order_update ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Failed to update order for tax recalculation: %s' ), $order_id, $order_update->get_error_message() ), 'api' );
			} else {
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Order updated to trigger final tax recalculation' ), $order_id ), 'api' );
			}
			
			// Verify tax calculation worked by reading order totals
			$order_final_check = $this->call_method( 'sale.order', 'read', array( 
				array( $created_order_id ),
				array( 'amount_untaxed', 'amount_tax', 'amount_total', 'state' )
			) );
			if ( ! is_wp_error( $order_final_check ) && ! empty( $order_final_check ) ) {
				$amount_untaxed = isset( $order_final_check[0]['amount_untaxed'] ) ? (float) $order_final_check[0]['amount_untaxed'] : 0;
				$amount_tax = isset( $order_final_check[0]['amount_tax'] ) ? (float) $order_final_check[0]['amount_tax'] : 0;
				$amount_total = isset( $order_final_check[0]['amount_total'] ) ? (float) $order_final_check[0]['amount_total'] : 0;
				$final_state = isset( $order_final_check[0]['state'] ) ? $order_final_check[0]['state'] : 'unknown';
				
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Final tax check - Untaxed: %s, Tax: %s, Total: %s, State: %s' ), 
					$order_id,
					erp7sync_format_price( $amount_untaxed ),
					erp7sync_format_price( $amount_tax ),
					erp7sync_format_price( $amount_total ),
					$final_state
				), 'api' );
				
				if ( $amount_tax <= 0 && ! empty( $order_lines_read ) ) {
					// Tax is still 0, log warning with tax IDs from lines
					foreach ( $order_lines_read as $line ) {
						$line_tax_ids = isset( $line['tax_ids'] ) ? (array) $line['tax_ids'] : ( isset( $line['tax_id'] ) ? (array) $line['tax_id'] : array() );
						// A line with no tax ids and a line Odoo would not apply
						// its ids to are different problems; say which this is.
						$this->logger->warning( sprintf(
							erp7sync_log_text( 'Order %1$d: %2$s' ),
							$order_id,
							erp7sync_zero_tax_line_notice( $line['id'], $line_tax_ids )
						), 'api' );
					}
				}
			}
		} else {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not read order lines to trigger tax recalculation' ), $order_id ), 'api' );
		}

		// Create invoice if enabled and order status matches
		if ( $should_create_invoice ) {
			$this->create_invoice_for_order( $order, $created_order_id, $order_status );
		}

		erp7sync_update_order_meta( $order, '_erp7sync_synced', 'yes' );
		erp7sync_update_order_meta( $order, '_erp7sync_synced_date', current_time( 'mysql' ) );
		erp7sync_update_order_meta( $order, '_erp7sync_order_id', $created_order_id );

		// The one guaranteed choke point every successful export passes through —
		// log it here so the Logs tab and Dashboard history always show exports,
		// regardless of which path (checkout, status change, manual, scheduled)
		// triggered the sync.
		$this->logger->success(
			sprintf( erp7sync_log_text( 'Order #%s exported to Odoo as sale order %s.' ), $order->get_order_number(), $created_order_id ),
			'order-export'
		);

		return array(
			'success'       => true,
			'odoo_order_id' => $created_order_id,
			// Callers (ERP7Sync_Order_Sync::sync_order) read data.odoo_order_id;
			// provide both shapes so their success handling gets the real ID.
			'data'          => array( 'odoo_order_id' => $created_order_id ),
		);
	}

	/**
	 * Register the payment of the invoice an Odoo sale order already has.
	 *
	 * create_invoice_for_order() returns as soon as the order has an invoice,
	 * so it never pays one. The connector answers an invoice request for an
	 * invoiced order with that invoice, and pays it when asked.
	 *
	 * @param WC_Order $order         Order.
	 * @param int      $odoo_order_id Odoo sale.order id.
	 * @return array|WP_Error Invoice data from the connector, or the error.
	 */
	public function pay_existing_invoice( $order, $odoo_order_id ) {
		$odoo_order_id = absint( $odoo_order_id );
		if ( ! $odoo_order_id ) {
			return new WP_Error( 'invalid_odoo_order_id', __( 'Invalid Odoo order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		$response = $this->middleware_request(
			'POST',
			'/orders/' . $odoo_order_id . '/invoice',
			array(
				'post'             => true,
				'register_payment' => true,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( empty( $response['success'] ) ) {
			$message = isset( $response['message'] ) ? (string) $response['message'] : __( 'The connector did not register the payment', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			return new WP_Error( 'payment_failed', $message );
		}
		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		$this->logger->info(
			sprintf(
				erp7sync_log_text( 'Order %1$d: payment registered on existing invoice %2$s; Odoo reports payment_state "%3$s"' ),
				$order ? $order->get_id() : 0,
				isset( $data['name'] ) ? (string) $data['name'] : '?',
				isset( $data['payment_state'] ) ? (string) $data['payment_state'] : '?'
			),
			'api'
		);
		return $data;
	}

	/**
	 * Create invoice for an existing Odoo order.
	 *
	 * @param WC_Order $order WooCommerce order object.
	 * @param int      $odoo_order_id Odoo sale.order ID.
	 * @param string   $order_status WooCommerce order status.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function create_invoice_for_order( $order, $odoo_order_id, $order_status = null ) {
		$this->logger->debug( sprintf( '[ERP7 Sync] ========== create_invoice_for_order METHOD CALLED ==========' ), 'api' );
		
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			$this->logger->debug( sprintf( '[ERP7 Sync] ERROR: Invalid order object' ), 'api' );
			return new WP_Error( 'invalid_order', __( 'Invalid order', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$order_id = $order->get_id();
		
		// Get tax settings for invoice lines
		$unified_settings = $this->get_unified_settings();
		$default_tax_id = $unified_settings['default_tax'] ?? '';
		$shipping_tax_id = $unified_settings['shipping_tax'] ?? '';
		
		if ( ! empty( $default_tax_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation - Using configured default tax ID: %s' ), $order_id, $default_tax_id ), 'api' );
		}
		
		// Ensure Odoo order ID is an integer
		$odoo_order_id = absint( $odoo_order_id );
		if ( empty( $odoo_order_id ) ) {
			$this->logger->debug( sprintf( '[ERP7 Sync] Order %d: Invalid Odoo order ID provided: %s', $order_id, $odoo_order_id ), 'api' );
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Invalid Odoo order ID provided' ), $order_id ), 'api' );
			return new WP_Error( 'invalid_odoo_order_id', __( 'Invalid Odoo order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		
		$this->logger->debug( sprintf( '[ERP7 Sync] Order %d: create_invoice_for_order called with Odoo order ID: %d', $order_id, $odoo_order_id ), 'api' );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: create_invoice_for_order called with Odoo order ID: %d' ), $order_id, $odoo_order_id ), 'api' );
		
		if ( null === $order_status ) {
			$order_status = $order->get_status();
		}
		$this->logger->debug( sprintf( '[ERP7 Sync] Order %d: Order status: %s', $order_id, $order_status ), 'api' );

		$unified_settings = $this->get_unified_settings();
		$this->logger->debug( sprintf( '[ERP7 Sync] Order %d: Loaded unified settings', $order_id ), 'api' );

		// Check if invoice creation is enabled
		$order_export_invoice = ( $unified_settings['order_export_invoice'] ?? 'no' ) === 'yes';
		if ( ! $order_export_invoice ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation is disabled in settings' ), $order_id ), 'api' );
			return new WP_Error( 'invoice_disabled', __( 'Invoice creation is disabled', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Check if invoice should be created for this status
		$order_invoice_create_for = $unified_settings['order_invoice_create_for'] ?? array();
		if ( empty( $order_invoice_create_for ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: No statuses selected for invoice creation' ), $order_id ), 'api' );
			return new WP_Error( 'no_statuses_selected', __( 'No statuses selected for invoice creation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$status_key = 'wc-' . $order_status;
		$should_create_invoice = false;
		if ( in_array( $status_key, $order_invoice_create_for, true ) || in_array( $order_status, $order_invoice_create_for, true ) ) {
			$should_create_invoice = true;
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice creation enabled for status "%s"' ), $order_id, $order_status ), 'api' );
		} else {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Status "%s" is not selected for invoice creation' ), $order_id, $order_status ), 'api' );
			/* translators: %s: WooCommerce order status */
			return new WP_Error( 'status_not_selected', sprintf( __( 'Status "%s" is not selected for invoice creation', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_status ) );
		}

		if ( ! $should_create_invoice ) {
			return new WP_Error( 'invoice_not_needed', __( 'Invoice creation not needed for this status', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Check if invoice already exists
		$existing_invoice_id = erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true );
		
		if ( ! empty( $existing_invoice_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice already exists in Odoo (Invoice ID: %d), skipping creation' ), $order_id, $existing_invoice_id ), 'api' );
			return true; // Return true since invoice already exists
		}

		// First, verify the order exists by reading it directly (more efficient than search)
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Verifying Odoo order %d exists...' ), $order_id, $odoo_order_id ), 'api' );
		$order_check = $this->call_method( 'sale.order', 'read', array( array( $odoo_order_id ), array( 'id' ) ) );
		
		if ( is_wp_error( $order_check ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Failed to verify Odoo order %d: %s' ), $order_id, $odoo_order_id, $order_check->get_error_message() ), 'api' );
			/* translators: %s: error message */
			return new WP_Error( 'order_verification_failed', sprintf( __( 'Failed to verify Odoo order: %s', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_check->get_error_message() ) );
		}
		
		if ( empty( $order_check ) || ! isset( $order_check[0] ) || ! isset( $order_check[0]['id'] ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: Odoo order %d not found in Odoo. Response: %s' ), $order_id, $odoo_order_id, wp_json_encode( $order_check ) ), 'api' );
			/* translators: %d: Odoo sale order ID */
			return new WP_Error( 'order_not_found', sprintf( __( 'Odoo order %d not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $odoo_order_id ) );
		}
		
		// Let Odoo invoice the order.
		//
		// This used to assemble the account.move here: read the sale order, read
		// its lines, rebuild them as invoice lines, hunt for a journal (falling
		// back to a hardcoded id 1 that does not exist in every database), then
		// create the move. That skipped everything Odoo knows — each product's
		// invoicing policy, qty_to_invoice, and the link from invoice line back to
		// sale order line. The invoice existed but the ORDER never knew: it stayed
		// "to invoice" with invoice_count 0, so Odoo would happily let someone
		// create a second invoice for the same order.
		//
		// The service now drives Odoo's own invoicing wizard — the one behind the
		// Create Invoice button — so the policy applies, the link is made, and a
		// second attempt is refused by Odoo rather than by us.
		$erp7sync_invoice_payload = array();

		$erp7sync_journal = get_option( 'erp7sync_invoice_journal', '' );
		if ( '' === $erp7sync_journal ) {
			$erp7sync_journal = $unified_settings['invoice_journal'] ?? '';
		}
		if ( absint( $erp7sync_journal ) > 0 ) {
			$erp7sync_invoice_payload['journal_id'] = absint( $erp7sync_journal );
		}

		if ( ( $unified_settings['order_force_invoice_date_to_order_date'] ?? 'no' ) === 'yes' ) {
			$erp7sync_order_date = $order->get_date_created();
			if ( $erp7sync_order_date ) {
				$erp7sync_invoice_payload['invoice_date'] = $erp7sync_order_date->date( 'Y-m-d' );
			}
		}

		// Always post: a draft invoice cannot be paid, and every payment option
		// below needs a posted one.
		$erp7sync_invoice_payload['post'] = true;

		// Decide payment up front so the service can create, post and pay in one
		// operation. All three settings lead to the same Odoo action — registering
		// a payment through the payment wizard. What Odoo then SHOWS is its own
		// call: "In Payment" until the payment is reconciled against a bank
		// statement, "Paid" after. The plugin cannot choose between those, and the
		// old code's attempt to — writing state = 'in_payment' onto the move — was
		// never valid: account.move.state accepts only draft/posted/cancel, and
		// payment_state is computed from reconciliation, not writable.
		// NOT ltrim($status, 'wc-'): that strips any leading w, c or - characters,
		// so "completed" becomes "ompleted" and no status ever matches.
		$erp7sync_status_raw = (string) $order_status;
		if ( 0 === strpos( $erp7sync_status_raw, 'wc-' ) ) {
			$erp7sync_status_raw = substr( $erp7sync_status_raw, 3 );
		}
		$erp7sync_status_key = 'wc-' . $erp7sync_status_raw;
		$erp7sync_paid_statuses = $unified_settings['order_invoice_paid_for_statuses'] ?? array();
		$erp7sync_in_payment_statuses = $unified_settings['order_invoice_in_payment_for_statuses'] ?? array();
		$erp7sync_mark_paid = ( $unified_settings['order_mark_invoice_paid'] ?? 'no' ) === 'yes';
		$erp7sync_auto_pay = ( $unified_settings['order_auto_register_payment'] ?? 'no' ) === 'yes';

		$erp7sync_should_pay = $erp7sync_auto_pay;
		if ( $erp7sync_mark_paid ) {
			foreach ( array( $erp7sync_paid_statuses, $erp7sync_in_payment_statuses ) as $erp7sync_list ) {
				if ( is_array( $erp7sync_list )
					&& ( in_array( $erp7sync_status_key, $erp7sync_list, true ) || in_array( $erp7sync_status_raw, $erp7sync_list, true ) ) ) {
					$erp7sync_should_pay = true;
					break;
				}
			}
		}
		if ( $erp7sync_should_pay ) {
			$erp7sync_invoice_payload['register_payment'] = true;
		}

		// A Completed order has been delivered. Odoo cannot know that for a
		// virtual product: a service has no delivery order, so its delivered
		// quantity stays 0 and a product invoiced on delivered quantities is
		// never invoiceable ("nothing to invoice yet"). The connector then sets
		// it on those lines only; stocked products still wait for their
		// delivery. An older connector ignores the field.
		if ( 'completed' === $erp7sync_status_raw ) {
			$erp7sync_invoice_payload['mark_delivered'] = true;
		}

		$erp7sync_invoice_response = $this->middleware_request( 'POST', '/orders/' . $odoo_order_id . '/invoice', $erp7sync_invoice_payload );

		if ( is_wp_error( $erp7sync_invoice_response ) ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Order %d: invoice creation failed — %s' ), $order_id, $erp7sync_invoice_response->get_error_message() ),
				'api'
			);
			return $erp7sync_invoice_response;
		}

		$erp7sync_invoice_data = isset( $erp7sync_invoice_response['data'] ) && is_array( $erp7sync_invoice_response['data'] )
			? $erp7sync_invoice_response['data']
			: array();
		$invoice_id = isset( $erp7sync_invoice_data['invoice_id'] ) ? absint( $erp7sync_invoice_data['invoice_id'] ) : 0;

		if ( ! $invoice_id ) {
			$erp7sync_reason = isset( $erp7sync_invoice_response['message'] ) ? (string) $erp7sync_invoice_response['message'] : __( 'Odoo created no invoice', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			$this->logger->error( sprintf( erp7sync_log_text( 'Order %d: %s' ), $order_id, $erp7sync_reason ), 'api' );
			return new WP_Error( 'invoice_not_created', $erp7sync_reason );
		}

		$this->logger->info(
			sprintf(
				erp7sync_log_text( 'Order %1$d: Odoo invoice %2$s created (id %3$d, %4$s); sale order is now "%5$s"' ),
				$order_id,
				isset( $erp7sync_invoice_data['name'] ) ? (string) $erp7sync_invoice_data['name'] : '?',
				$invoice_id,
				isset( $erp7sync_invoice_data['state'] ) ? (string) $erp7sync_invoice_data['state'] : '?',
				isset( $erp7sync_invoice_data['sale_order_invoice_status'] ) ? (string) $erp7sync_invoice_data['sale_order_invoice_status'] : '?'
			),
			'api'
		);

		if ( $erp7sync_should_pay ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( 'Order %1$d: payment registered on invoice %2$d; Odoo reports payment_state "%3$s"' ),
					$order_id,
					$invoice_id,
					isset( $erp7sync_invoice_data['payment_state'] ) ? (string) $erp7sync_invoice_data['payment_state'] : '?'
				),
				'api'
			);
		}

		// Store invoice ID in WooCommerce order meta (for tracking and future reference)
		erp7sync_update_order_meta( $order, '_erp7sync_invoice_id', $invoice_id );
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Invoice ID %d stored in WooCommerce order meta' ), $order_id, $invoice_id ), 'api' );
		
		// No action_post here: the service posts it as part of creating it, and
		// posting an already-posted move is an error in Odoo.

		// Payment was handled with the invoice above.

		return true;
	}



	/**
	 * Get Odoo journal ID for a WooCommerce payment gateway.
	 *
	 * @param string $payment_gateway_id WooCommerce payment gateway ID.
	 * @param array  $invoice Invoice data from Odoo.
	 * @param array  $unified_settings Unified settings array.
	 * @return int|WP_Error Journal ID or WP_Error on failure.
	 */
	private function get_journal_for_payment_gateway( $payment_gateway_id, $invoice, $unified_settings ) {
		$company_id = is_array( $invoice['company_id'] ) ? $invoice['company_id'][0] : $invoice['company_id'];
		
		// Get payment gateway to journal mapping from settings
		$payment_gateway_mapping = $unified_settings['payment_gateway_journal_mapping'] ?? array();
		
		if ( ! empty( $payment_gateway_mapping[ $payment_gateway_id ] ) ) {
			$journal_id = absint( $payment_gateway_mapping[ $payment_gateway_id ] );
			if ( $journal_id > 0 ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Using mapped journal ID %d for payment gateway %s' ), $journal_id, $payment_gateway_id ), 'api' );
				return $journal_id;
			}
		}
		
		// Fallback: Try to find a default bank/cash journal
		$this->logger->info( sprintf( erp7sync_log_text( 'No mapping found for payment gateway %s, searching for default bank journal...' ), $payment_gateway_id ), 'api' );
		
		// The invoice's company may be a branch, and a branch rarely has a bank
		// journal of its own — the parent's is the one to use. Asking for the
		// branch alone found nothing and fell through to the last resort below,
		// journal id 1, which on a multi-company Odoo is somebody else's.
		$journal_conditions = array(
			array( 'type', 'in', array( 'bank', 'cash' ) ),
			$this->company_lookup_condition( $company_id ? $company_id : 1 ),
		);
		
		$journals = $this->search_read( 'account.journal', $journal_conditions, array( 'id', 'name', 'type' ), 1 );
		
		if ( ! is_wp_error( $journals ) && ! empty( $journals ) ) {
			$journal_id = is_array( $journals[0]['id'] ) ? $journals[0]['id'][0] : $journals[0]['id'];
			$this->logger->info( sprintf( erp7sync_log_text( 'Found default journal ID %d (%s) for payment gateway %s' ), $journal_id, $journals[0]['name'], $payment_gateway_id ), 'api' );
			return $journal_id;
		}
		
		// Last resort: use company default journal (usually ID 1)
		$this->logger->warning( sprintf( erp7sync_log_text( 'Could not find bank/cash journal, using default journal ID 1 for payment gateway %s' ), $payment_gateway_id ), 'api' );
		return 1;
	}


	/**
	 * Sync order refund to Odoo by creating a credit note (out_refund).
	 *
	 * @param array $refund_data Refund data array.
	 * @return array|WP_Error Response data or error.
	 */
	public function sync_refund( $refund_data ) {
		if ( empty( $refund_data ) || ! is_array( $refund_data ) ) {
			$this->logger->error( erp7sync_log_text( 'Invalid refund data provided to sync_refund' ), 'order' );
			return new WP_Error( 'invalid_refund_data', __( 'Invalid refund data', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$refund_id = isset( $refund_data['woo_refund_id'] ) ? absint( $refund_data['woo_refund_id'] ) : 0;

		// Settings the credit note needs: the same sale tax the invoice used.
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$unified_settings = is_array( $unified_settings ) ? $unified_settings : array();
		$default_tax_id   = $unified_settings['default_tax'] ?? '';
		$order_id = isset( $refund_data['woo_order_id'] ) ? absint( $refund_data['woo_order_id'] ) : 0;
		$odoo_order_id = isset( $refund_data['odoo_order_id'] ) ? absint( $refund_data['odoo_order_id'] ) : 0;

		$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Creating credit note for refund %d (Odoo Order ID: %d)...' ), $order_id, $refund_id, $odoo_order_id ), 'api' );

		// Check if WooCommerce is available
		if ( ! function_exists( 'wc_get_order' ) ) {
			$this->logger->error( erp7sync_log_text( 'WooCommerce functions not available' ), 'api' );
			return new WP_Error( 'woocommerce_not_available', __( 'WooCommerce is not available', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Get WooCommerce order and refund objects
		$order = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			/* translators: %d: WooCommerce order ID */
			return new WP_Error( 'invalid_order', sprintf( __( 'Invalid WooCommerce order ID: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ) );
		}

		if ( ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) ) {
			/* translators: %d: WooCommerce refund ID */
			return new WP_Error( 'invalid_refund', sprintf( __( 'Invalid WooCommerce refund ID: %d', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $refund_id ) );
		}

		// Check if invoice exists in Odoo
		$odoo_invoice_id = erp7sync_get_order_meta( $order, '_erp7sync_invoice_id', true );
		if ( empty( $odoo_invoice_id ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: No invoice found in Odoo for refund %d, cannot create credit note' ), $order_id, $refund_id ), 'api' );
			return new WP_Error( 'no_invoice', __( 'No invoice found in Odoo for this order. Please create an invoice first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Check if credit note already exists
		$existing_credit_note_id = erp7sync_get_order_meta( $refund, '_erp7sync_refund_id', true );
		if ( ! empty( $existing_credit_note_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Credit note already exists for refund %d (Credit Note ID: %d)' ), $order_id, $refund_id, $existing_credit_note_id ), 'api' );
			return array(
				'success' => true,
				'data' => array(
					'odoo_refund_id' => $existing_credit_note_id,
				),
			);
		}

		// Everything Odoo-side now happens on the connector.
		//
		// This used to build the whole credit note here — which document type
		// to raise, which ledger and currency to reuse, how to carry the
		// original invoice's taxes, how to link it back and how to settle it
		// against what was owed. That sequence IS this integration's accounting
		// knowledge, and a GPL plugin published it to anyone who downloaded the
		// zip. It is deliberately not restated here either: a comment naming
		// those fields would republish exactly what moving the code removed.
		//
		// What goes out now describes the shop — an order, a refund, the lines
		// and amounts — and names no Odoo field at all. The connector decides
		// what Odoo sees.
		$erp7sync_refund_lines = $this->refund_lines( $refund, (string) ( $unified_settings['order_default_shipping_product'] ?? '' ) );

		$erp7sync_refund_date = gmdate( 'Y-m-d' );
		if ( ! empty( $refund_data['date_created'] ) ) {
			$erp7sync_refund_date = substr( (string) $refund_data['date_created'], 0, 10 );
		} elseif ( is_callable( array( $refund, 'get_date_created' ) ) ) {
			$erp7sync_created = $refund->get_date_created();
			if ( $erp7sync_created && is_a( $erp7sync_created, 'WC_DateTime' ) ) {
				$erp7sync_refund_date = $erp7sync_created->date( 'Y-m-d' );
			}
		}

		$erp7sync_auto_reconcile = 'no' !== ( $unified_settings['order_refund_auto_reconcile'] ?? 'yes' );

		$erp7sync_payload = array(
			'woo_order_id'    => $order_id,
			'woo_refund_id'   => $refund_id,
			'odoo_order_id'   => $odoo_order_id,
			'odoo_invoice_id' => absint( $odoo_invoice_id ),
			'refund_date'     => $erp7sync_refund_date,
			'reason'          => (string) $refund->get_reason(),
			'amount'          => abs( (float) $refund->get_amount() ),
			'currency'        => $order->get_currency(),
			'lines'           => $erp7sync_refund_lines,
			'reconcile'       => $erp7sync_auto_reconcile,
		);

		$erp7sync_response = $this->middleware_request( 'POST', '/orders/' . $order_id . '/refund', $erp7sync_payload );
		if ( is_wp_error( $erp7sync_response ) ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Order %1$d: credit note for refund %2$d failed — %3$s' ), $order_id, $refund_id, $erp7sync_response->get_error_message() ),
				'api'
			);
			return $erp7sync_response;
		}

		$erp7sync_result = isset( $erp7sync_response['data'] ) && is_array( $erp7sync_response['data'] )
			? $erp7sync_response['data']
			: ( is_array( $erp7sync_response ) ? $erp7sync_response : array() );

		$credit_note_id = isset( $erp7sync_result['credit_note_id'] ) ? absint( $erp7sync_result['credit_note_id'] ) : 0;
		if ( $credit_note_id <= 0 ) {
			$this->logger->error(
				sprintf( erp7sync_log_text( 'Order %1$d: the connector returned no credit note id for refund %2$d' ), $order_id, $refund_id ),
				'api'
			);
			return new WP_Error( 'no_credit_note_id', __( 'Failed to create the credit note in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		erp7sync_update_order_meta( $refund, '_erp7sync_refund_id', $credit_note_id );
		erp7sync_update_order_meta( $refund, '_erp7sync_refund_synced', 'yes' );

		$this->logger->success(
			sprintf(
				erp7sync_log_text( 'Order %1$d: credit note %2$d created for refund %3$d%4$s.' ),
				$order_id,
				$credit_note_id,
				$refund_id,
				! empty( $erp7sync_result['reconciled'] ) ? ' and reconciled' : ''
			),
			'order'
		);

		return array(
			'success' => true,
			'data'    => array(
				'odoo_refund_id' => $credit_note_id,
				'reconciled'     => ! empty( $erp7sync_result['reconciled'] ),
			),
		);
	}


	/**
	 * Get Odoo country ID from country code.
	 *
	 * @param string $country_code ISO country code (e.g., 'IN', 'US').
	 * @return int|false Country ID or false if not found.
	 */
	/**
	 * Every country Odoo knows, keyed by code, cached for a day.
	 *
	 * Stored under the cache manager's own key so the Cache tab lists it beside
	 * the other lookups and "Refresh" clears it. Filled from this connection
	 * rather than through the cache manager's own refresh, because the caller
	 * is already holding an authenticated backend and building a second one
	 * would be a second connection to do the same work.
	 *
	 * A failed fetch is not cached: a timeout must be retried, not turned into
	 * a standing answer that this Odoo has no countries at all.
	 *
	 * @since 2.3.7
	 *
	 * @return array|false Code => id, or false when the list could not be read.
	 */
	private function country_ids_by_code_cached() {
		$cached = get_transient( ERP7Sync_Cache_Manager::CACHE_PREFIX . 'countries' );
		$rows   = false;

		if ( is_array( $cached ) ) {
			$rows = $cached;
		} else {
			$rows = $this->get_countries();
			if ( is_wp_error( $rows ) || ! is_array( $rows ) || empty( $rows ) ) {
				return false;
			}
			set_transient( ERP7Sync_Cache_Manager::CACHE_PREFIX . 'countries', $rows, DAY_IN_SECONDS );
		}

		$map = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['code'] ) || empty( $row['id'] ) ) {
				continue;
			}
			$map[ strtoupper( (string) $row['code'] ) ] = absint( $row['id'] );
		}

		return $map;
	}

	private function get_country_id_by_code( $country_code ) {
		if ( empty( $country_code ) || ! is_string( $country_code ) ) {
			return false;
		}

		$code = strtoupper( $country_code );

		// Exporting one customer writes three partner records — the customer,
		// its invoice contact and its delivery contact — and each of them used
		// to resolve the same country again. On a 1,000-customer export that
		// was 3,000 identical searches, a third of every Odoo call the run
		// made. A tick of the export works through one instance of this class,
		// so caching here covers every customer in the tick.
		if ( array_key_exists( $code, $this->erp7sync_country_ids_by_code ) ) {
			return $this->erp7sync_country_ids_by_code[ $code ];
		}

		// The per-object cache above covers one tick. The export builds a new
		// instance for every tick of ten, so on a 1,000-customer run that was
		// still a hundred rounds of the same question — measured at two or
		// three `search res.country` calls per tick, roughly three hundred
		// calls asking something whose answer has not changed since 2011.
		//
		// The whole list is small and fixed, so it is fetched once and kept for
		// a day under the cache manager's own key, which is what lets the Cache
		// tab show and clear it.
		$erp7sync_map = $this->country_ids_by_code_cached();
		if ( is_array( $erp7sync_map ) && array_key_exists( $code, $erp7sync_map ) ) {
			$this->erp7sync_country_ids_by_code[ $code ] = $erp7sync_map[ $code ];
			return $erp7sync_map[ $code ];
		}

		// Not in the cached list. That is NOT taken as "Odoo has no such
		// country": the merchant may have added it since, and believing the
		// day-old list would write contacts with no country until it expired.
		// So the code is searched for directly — one call, and only for a code
		// the cached list does not already answer.
		$conditions = array( array( 'code', '=', $code ) );
		$country_ids = $this->search_records( 'res.country', $conditions, 1 );

		if ( is_wp_error( $country_ids ) || empty( $country_ids ) || ! is_array( $country_ids ) ) {
			// Odoo answering "no such country" is remembered, so a store with a
			// code Odoo does not have stops paying for three failed searches
			// per customer. A call that failed to complete is not: a timeout or
			// a refused call has to be retried, not turned into a standing
			// answer that this Odoo has no such country.
			if ( ! is_wp_error( $country_ids ) ) {
				$this->erp7sync_country_ids_by_code[ $code ] = false;
			}
			return false;
		}

		$this->erp7sync_country_ids_by_code[ $code ] = absint( $country_ids[0] );

		return $this->erp7sync_country_ids_by_code[ $code ];
	}

	/**
	 * Get Odoo product ID from WooCommerce product ID.
	 *
	 * @param int $wc_product_id WooCommerce product ID.
	 * @param int $wc_variation_id WooCommerce variation ID (optional).
	 * @return int|false Odoo product ID or false if not found.
	 */
	/**
	 * The refunded lines, as the connector is told them.
	 *
	 * Products, shipping and fees. $refund->get_items() alone returns product
	 * lines only, so refunded shipping never reached Odoo: a full refund of
	 * MXN 6,762.80 became a credit note of 6,438.00, the shipping and its VAT
	 * missing. Shipping and fees go marked with their kind and the SKU the
	 * order export gave them, and name no Odoo product; the connector finds
	 * the invoice's line and its taxes. Amounts are before tax, as for
	 * products, since Odoo applies the invoice line's taxes.
	 *
	 * @param WC_Order_Refund $refund       The refund.
	 * @param string          $shipping_sku The store's default shipping product SKU, if set.
	 * @return array[]
	 */
	private function refund_lines( $refund, $shipping_sku = '' ) {
		$lines = array();
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$qty   = abs( (float) $item->get_quantity() );
			$total = abs( (float) $item->get_total() );
			if ( $item instanceof WC_Order_Item_Product ) {
				if ( $qty <= 0 && $total <= 0 ) {
					continue;
				}
				$lines[] = array(
					'odoo_product_id' => $this->get_odoo_product_id( $item->get_product_id(), $item->get_variation_id() ),
					'name'            => $item->get_name(),
					'quantity'        => $qty > 0 ? $qty : 1,
					'unit_amount'     => $qty > 0 ? ( $total / $qty ) : $total,
				);
				continue;
			}
			// A shipping or fee line refunded for nothing has nothing to credit.
			// One refunded upward (a negative fee given back) would be credited
			// the wrong way round, so it is left to the refund's amount.
			if ( $total < 0.005 || (float) $item->get_total() > 0 ) {
				continue;
			}
			$is_shipping = $item instanceof WC_Order_Item_Shipping;
			$name        = sanitize_text_field( (string) $item->get_name() );
			$line        = array(
				'kind'        => $is_shipping ? 'shipping' : 'fee',
				'name'        => $name,
				'quantity'    => 1,
				'unit_amount' => $total,
			);
			if ( $is_shipping && '' !== trim( $shipping_sku ) ) {
				$line['sku'] = sanitize_text_field( $shipping_sku );
			} elseif ( ! $is_shipping ) {
				// The SKU the order export makes for a fee, so the same product is found.
				$line['sku'] = sanitize_text_field( 'wc-fee-' . sanitize_title( '' !== trim( $name ) ? $name : __( 'Fee', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
			}
			$lines[] = $line;
		}
		return $lines;
	}

	private function get_odoo_product_id( $wc_product_id, $wc_variation_id = 0 ) {
		if ( empty( $wc_product_id ) ) {
			return false;
		}
		// A WPML or Polylang copy is refunded as its original, which holds the ids.
		if ( function_exists( 'erp7sync_ml_order_item_source' ) ) {
			list( $wc_product_id, $wc_variation_id ) = erp7sync_ml_order_item_source( $wc_product_id, $wc_variation_id, null );
		}

		// Check if WooCommerce is available
		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		// Try to get from product meta
		$product = wc_get_product( $wc_variation_id > 0 ? $wc_variation_id : $wc_product_id );
		if ( ! $product ) {
			return false;
		}

		// For variations, try variation ID first, then parent
		if ( $wc_variation_id > 0 ) {
			$odoo_variation_id = get_post_meta( $wc_variation_id, '_odoo_variation_id', true );
			if ( ! empty( $odoo_variation_id ) && is_numeric( $odoo_variation_id ) ) {
				return absint( $odoo_variation_id );
			}
		}

		// Try parent product's Odoo ID
		$parent_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $wc_product_id;
		$odoo_product_id = get_post_meta( $parent_id, '_odoo_product_id', true );

		if ( ! empty( $odoo_product_id ) && is_numeric( $odoo_product_id ) ) {
			// _odoo_product_id holds a product.template id, but every caller
			// feeds this into a product.product field (credit note lines, the
			// sale.order.line lookup). Handing back the template made Odoo
			// reject the whole credit note with "Record does not exist".
			$variant_id = $this->resolve_variant_id_from_template(
				absint( $odoo_product_id ),
				$product,
				$wc_variation_id > 0 ? $wc_variation_id : $wc_product_id
			);
			if ( $variant_id ) {
				return $variant_id;
			}
		}

		return false;
	}

	/**
	 * Fetch Odoo states for a country via search_read and build maps (by id, code, name, ISO code) for lookup.
	 * Cached per country per request to avoid repeated API calls.
	 *
	 * @param int    $country_id   Odoo country ID.
	 * @param string $country_code Optional. ISO country code (e.g. "IN") for ISO 3166-2 keys.
	 * @return array Keys: 'by_id' => [id => ['name'=>,'code'=>]], 'by_code'=>[code=>id], 'by_name'=>[name=>id], 'by_iso'=>[iso=>id].
	 */
	private function get_country_states_map( $country_id, $country_code = '' ) {
		$cid = (int) $country_id;
		$cache_key = $cid . ( $country_code !== '' ? '_' . strtoupper( trim( $country_code ) ) : '' );
		if ( isset( $this->_odoo_states_map_cache[ $cache_key ] ) ) {
			return $this->_odoo_states_map_cache[ $cache_key ];
		}

		$conditions = array( array( 'country_id', '=', $cid ) );
		$result     = $this->search_read( 'res.country.state', $conditions, array( 'id', 'name', 'code' ), 500, 0 );
		$states     = is_array( $result ) ? $result : array();
		if ( is_wp_error( $result ) ) {
			$this->_odoo_states_map_cache[ $cache_key ] = array( 'by_id' => array(), 'by_code' => array(), 'by_name' => array(), 'by_iso' => array() );
			return $this->_odoo_states_map_cache[ $cache_key ];
		}
		if ( empty( $states ) ) {
			$this->_odoo_states_map_cache[ $cache_key ] = array( 'by_id' => array(), 'by_code' => array(), 'by_name' => array(), 'by_iso' => array() );
			return $this->_odoo_states_map_cache[ $cache_key ];
		}

		$by_id   = array();
		$by_code = array();
		$by_name = array();
		$by_iso  = array();
		$iso_prefix = ( $country_code !== '' ) ? strtoupper( trim( $country_code ) ) . '-' : '';

		foreach ( $states as $state ) {
			$id   = isset( $state['id'] ) ? (int) $state['id'] : 0;
			$name = isset( $state['name'] ) ? (string) $state['name'] : '';
			$code = isset( $state['code'] ) ? (string) $state['code'] : '';
			if ( $id <= 0 ) {
				continue;
			}
			$by_id[ $id ] = array( 'name' => $name, 'code' => $code );
			if ( $code !== '' ) {
				$by_code[ $code ] = $id;
				if ( $iso_prefix !== '' ) {
					// Odoo may store code as "IN-PB" or "PB"; normalize so "PB" and "IN-PB" both map.
					$iso_key = ( strpos( $code, $iso_prefix ) === 0 ) ? $code : $iso_prefix . $code;
					$by_iso[ $iso_key ] = $id;
				}
			}
			if ( $name !== '' ) {
				$by_name[ $name ] = $id;
			}
		}

		$this->_odoo_states_map_cache[ $cache_key ] = array(
			'by_id'   => $by_id,
			'by_code' => $by_code,
			'by_name' => $by_name,
			'by_iso'  => $by_iso,
		);
		return $this->_odoo_states_map_cache[ $cache_key ];
	}

	/**
	 * Get Odoo state ID from WooCommerce state (code or name).
	 * Uses search_read-based state map (like Odoo state id/name map) for reliable lookup; falls back to search if needed.
	 *
	 * @param string $state_code   WooCommerce state code or name (e.g. "CA", "California", "PB", "Punjab").
	 * @param int    $country_id   Odoo country ID (state is looked up within this country).
	 * @param string $country_code Optional. ISO country code (e.g. "IN") for ISO 3166-2 state code (e.g. "IN-PB").
	 * @return int|false Odoo state ID (res.country.state) or false if not found.
	 */
	private function get_state_id_by_code( $state_code, $country_id, $country_code = '' ) {
		if ( empty( $state_code ) || ! is_string( $state_code ) || empty( $country_id ) ) {
			return false;
		}

		$state_code = trim( $state_code );
		$code_upper = strtoupper( $state_code );
		$map        = $this->get_country_states_map( $country_id, $country_code );

		// Lookup from map (by code, name, ISO code).
		if ( ! empty( $map['by_code'][ $state_code ] ) ) {
			return (int) $map['by_code'][ $state_code ];
		}
		if ( ! empty( $map['by_code'][ $code_upper ] ) ) {
			return (int) $map['by_code'][ $code_upper ];
		}
		if ( ! empty( $map['by_name'][ $state_code ] ) ) {
			return (int) $map['by_name'][ $state_code ];
		}
		if ( $country_code !== '' && ! empty( $map['by_iso'][ strtoupper( trim( $country_code ) ) . '-' . $code_upper ] ) ) {
			return (int) $map['by_iso'][ strtoupper( trim( $country_code ) ) . '-' . $code_upper ];
		}

		// Case-insensitive / ilike match on name.
		foreach ( $map['by_id'] as $id => $data ) {
			if ( ! empty( $data['name'] ) && stripos( $data['name'], $state_code ) !== false ) {
				return (int) $id;
			}
		}

		return false;
	}

	/**
	 * Find Odoo product_id to use in order lines.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @param WC_Product            $product Product object.
	 * @return int|null
	 */
	/**
	 * Create a minimal Odoo product for an order line whose product has no match
	 * in Odoo (free-plan stores never run product sync). The product is created
	 * as a plain good WITHOUT inventory tracking (no is_storable), so Odoo does
	 * not start managing stock for it. The new product.product id is written
	 * back to WooCommerce meta so later orders reuse it instead of duplicating.
	 *
	 * @param WC_Order_Item_Product $item     Order line item.
	 * @param WC_Product|false      $product  WooCommerce product (may be deleted/false).
	 * @param int                   $order_id Order ID (for logging).
	 * @return int|null New product.product ID, or null on failure.
	 */
	protected function create_missing_product_for_order_item( $item, $product, $order_id ) {
		$item_name = $item->get_name();
		if ( '' === trim( (string) $item_name ) ) {
			return null;
		}

		// SKU from product or item meta (deleted products keep it in meta).
		$sku = '';
		if ( $product && method_exists( $product, 'get_sku' ) ) {
			$sku = (string) $product->get_sku();
		}
		if ( '' === $sku ) {
			$sku = (string) $item->get_meta( '_sku' );
		}

		// Price: prefer the product's regular price; fall back to the line unit price.
		$price    = 0.0;
		$quantity = max( 1, (float) $item->get_quantity() );
		if ( $product && method_exists( $product, 'get_regular_price' ) && '' !== (string) $product->get_regular_price() ) {
			$price = (float) $product->get_regular_price();
		}
		if ( $price <= 0 ) {
			$price = (float) $item->get_subtotal() / $quantity;
		}

		$vals = array(
			'name'       => sanitize_text_field( $item_name ),
			'list_price' => round( max( 0, $price ), 2 ),
			'sale_ok'    => true,
		);
		// Respect the configured SKU mapping field (default_code or barcode).
		if ( '' !== $sku ) {
			$sku_field          = ( 'barcode' === erp7sync_get_setting( 'sku_mapping', 'default_code' ) ) ? 'barcode' : 'default_code';
			$vals[ $sku_field ] = sanitize_text_field( $sku );
		}

		$new_id = $this->create_record( 'product.product', $vals );
		if ( is_wp_error( $new_id ) || ! is_numeric( $new_id ) || (int) $new_id <= 0 ) {
			$this->logger->error( sprintf(
				erp7sync_log_text( 'Order %d: Failed to auto-create Odoo product for "%s"%s: %s' ),
				$order_id,
				$item_name,
				$sku ? ' (SKU ' . $sku . ')' : '',
				is_wp_error( $new_id ) ? $new_id->get_error_message() : 'unexpected response'
			), 'api' );
			return null;
		}
		$new_id = (int) $new_id;

		// Write the mapping back so the next order resolves instantly (variation
		// meta wins in find_odoo_product_id_for_item, and product.product is the
		// id sale.order.line needs).
		$woo_variation_id = absint( $item->get_variation_id() );
		$woo_product_id   = absint( $item->get_product_id() );
		$meta_target      = $woo_variation_id ? $woo_variation_id : $woo_product_id;
		if ( $meta_target > 0 ) {
			update_post_meta( $meta_target, '_odoo_variation_id', $new_id );
		} else {
			// A line with no product of its own: on the line, or the next time
			// this order is sent another product is made for it.
			$item->update_meta_data( '_erp7sync_odoo_product_id', $new_id );
			$item->save_meta_data();
		}

		// Also record the template id. Creating a product.product implicitly
		// creates its product.template, and inventory sync matches on the
		// template — without this the product is created here and then silently
		// skipped by every inventory run, which is what stranded ~400 products.
		// _odoo_product_id belongs on the parent product, never on a variation.
		if ( $woo_product_id > 0 ) {
			$erp7sync_tmpl_rows = $this->search_read(
				'product.product',
				array( array( 'id', '=', $new_id ) ),
				array( 'id', 'product_tmpl_id' ),
				1
			);
			if ( ! is_wp_error( $erp7sync_tmpl_rows ) && ! empty( $erp7sync_tmpl_rows[0]['product_tmpl_id'] ) ) {
				$erp7sync_tmpl    = $erp7sync_tmpl_rows[0]['product_tmpl_id'];
				$erp7sync_tmpl_id = is_array( $erp7sync_tmpl ) ? absint( reset( $erp7sync_tmpl ) ) : absint( $erp7sync_tmpl );
				if ( $erp7sync_tmpl_id > 0 ) {
					update_post_meta( $woo_product_id, '_odoo_product_id', (string) $erp7sync_tmpl_id );
				}
			}
		}

		$this->logger->info( sprintf(
			erp7sync_log_text( 'Order %d: Auto-created Odoo product %d for "%s"%s (no inventory tracking). Pro product sync can enrich it later.' ),
			$order_id,
			$new_id,
			$item_name,
			$sku ? ' (SKU ' . $sku . ')' : ''
		), 'api' );

		return $new_id;
	}

	private function find_odoo_product_id_for_item( $item, $product ) {
		$woo_product_id   = absint( $item->get_product_id() );
		$woo_variation_id = absint( $item->get_variation_id() );
		// A WPML or Polylang copy is sent as its original, which holds the ids.
		if ( function_exists( 'erp7sync_ml_order_item_source' ) ) {
			list( $woo_product_id, $woo_variation_id, $product ) = erp7sync_ml_order_item_source( $woo_product_id, $woo_variation_id, $product );
		}

		// Try stored Odoo IDs first (fastest). sale.order.line expects product.product (variant) ID, not template.
		$odoo_variant_id = $woo_variation_id ? absint( get_post_meta( $woo_variation_id, '_odoo_variation_id', true ) ) : 0;
		if ( ! $odoo_variant_id && $woo_product_id ) {
			$odoo_variant_id = absint( get_post_meta( $woo_product_id, '_odoo_variation_id', true ) );
		}
		$odoo_template_id = $woo_product_id ? absint( get_post_meta( $woo_product_id, '_odoo_product_id', true ) ) : 0;

		// Prefer variant ID (product.product) - required for sale.order.line; template ID can cause "Record does not exist".
		if ( $odoo_variant_id ) {
			return $odoo_variant_id;
		}

		// Only the template is mapped (the usual case for a simple product —
		// nothing writes _odoo_variation_id for those). Returning it here put a
		// product.template id into product_id, which is a product.product field:
		// Odoo answered "Record does not exist" for every export as soon as the
		// two id sequences diverged, and matched the wrong product while they
		// still happened to line up. Resolve the template's variant instead.
		if ( $odoo_template_id ) {
			$resolved = $this->resolve_variant_id_from_template( $odoo_template_id, $product, $woo_variation_id ? $woo_variation_id : $woo_product_id );
			if ( $resolved ) {
				return $resolved;
			}
		}

		// A line with no product: the one made for it before (see
		// create_missing_product_for_order_item()).
		if ( ! $woo_product_id && ! $woo_variation_id ) {
			$made_for_line = absint( $item->get_meta( '_erp7sync_odoo_product_id' ) );
			if ( $made_for_line ) {
				return $made_for_line;
			}
		}

		// Fallback: search by SKU.
		// Try to get SKU from product, item meta, or deleted product meta.
		$sku = '';
		if ( $product ) {
			$sku = $product->get_sku();
		} else {
			// Product is missing, try to get SKU from item meta or deleted product meta.
			$sku = $item->get_meta( '_sku' );
			if ( empty( $sku ) && $woo_product_id > 0 ) {
				$sku = get_post_meta( $woo_product_id, '_sku', true );
			}
		}
		
		if ( ! empty( $sku ) ) {
			$found_variant = $this->find_product_variant_id_by_sku( $sku );
			if ( $found_variant ) {
				return $found_variant;
			}
			
			// Also try using the new find_product_in_odoo_by_sku method (searches product.product directly).
			$found_product = $this->find_product_in_odoo_by_sku( $sku );
			if ( $found_product ) {
				return $found_product;
			}
		}

		return null;
	}

	/**
	 * Resolve the product.product (variant) id for a product.template id.
	 *
	 * Order lines reference variants, but most of the plugin stores template ids
	 * in _odoo_product_id. A single-variant template has exactly one answer; a
	 * multi-variant one is disambiguated by SKU.
	 *
	 * @param int             $template_id  Odoo product.template id.
	 * @param WC_Product|null $product      Woo product, used for its SKU.
	 * @param int             $cache_post_id Post to cache the result on (0 to skip).
	 * @return int Variant id, or 0 when it cannot be resolved.
	 */
	private function resolve_variant_id_from_template( $template_id, $product = null, $cache_post_id = 0 ) {
		$template_id = absint( $template_id );
		if ( ! $template_id ) {
			return 0;
		}

		$sku = ( $product && is_callable( array( $product, 'get_sku' ) ) ) ? (string) $product->get_sku() : '';

		// With a SKU, ask for that exact variant — the only safe choice when the
		// template has several.
		if ( '' !== $sku ) {
			$exact = $this->search_read(
				'product.product',
				array(
					array( 'product_tmpl_id', '=', $template_id ),
					array( $this->get_sku_mapping_field(), '=', sanitize_text_field( $sku ) ),
				),
				array( 'id' ),
				1
			);
			if ( ! is_wp_error( $exact ) && ! empty( $exact[0]['id'] ) ) {
				return $this->cache_resolved_variant_id( absint( $exact[0]['id'] ), $cache_post_id );
			}
		}

		$variants = $this->search_read( 'product.product', array( array( 'product_tmpl_id', '=', $template_id ) ), array( 'id' ), 2 );
		if ( is_wp_error( $variants ) || empty( $variants[0]['id'] ) ) {
			// Stale mapping (template deleted, or a leftover from another Odoo
			// database). Let the caller fall through to the SKU search.
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Odoo template %d has no variants — the stored mapping is stale. Falling back to a SKU lookup.' ), $template_id ),
				'api'
			);
			return 0;
		}

		if ( count( $variants ) > 1 ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Odoo template %d has multiple variants and the item has no SKU to pick one; using variant %d.' ), $template_id, absint( $variants[0]['id'] ) ),
				'api'
			);
		}

		return $this->cache_resolved_variant_id( absint( $variants[0]['id'] ), $cache_post_id );
	}

	/**
	 * Remember a resolved variant id so the lookup happens once per product.
	 *
	 * @param int $variant_id Odoo product.product id.
	 * @param int $post_id    Woo product/variation post id.
	 * @return int The variant id, unchanged.
	 */
	private function cache_resolved_variant_id( $variant_id, $post_id ) {
		if ( $variant_id && $post_id ) {
			update_post_meta( absint( $post_id ), '_odoo_variation_id', $variant_id );
		}
		return $variant_id;
	}

	/**
	 * Find product in Odoo by SKU.
	 * Implements the abstract method from base class.
	 *
	 * @param string $sku Product SKU.
	 * @return int|null Odoo product ID or null if not found.
	 */
	/**
	 * Odoo product this store has already created for a service SKU.
	 *
	 * Shipping, fee and discount lines have no product in WooCommerce, so the
	 * export makes one in Odoo and finds it again by its reference. When that
	 * search comes back empty for any reason — a reference that never reached the
	 * variant, a company filter, a customisation — the export creates another
	 * one, on every order and every retry. One store ended up with the same
	 * shipping product 135 times for 10 orders.
	 *
	 * So the id is remembered here as well, per Odoo database, and checked before
	 * anything is created. The entry is dropped if the product is no longer there.
	 *
	 * @param string $sku Service product reference.
	 * @return int Odoo product.product id, or 0.
	 */
	protected function recall_service_product_id( $sku ) {
		$map = get_option( 'erp7sync_service_product_ids', array() );
		$key = $this->service_product_key( $sku );
		if ( ! is_array( $map ) || empty( $map[ $key ] ) ) {
			return 0;
		}

		$id  = absint( $map[ $key ] );
		$row = $this->search_read( 'product.product', array( array( 'id', '=', $id ) ), array( 'id' ), 1 );
		if ( ! is_wp_error( $row ) && ! empty( $row[0]['id'] ) ) {
			return $id;
		}
		if ( is_wp_error( $row ) ) {
			// Could not ask Odoo. Keep what we know rather than create a duplicate.
			return $id;
		}

		unset( $map[ $key ] );
		update_option( 'erp7sync_service_product_ids', $map, false );
		return 0;
	}

	/**
	 * Remember the Odoo product created or found for a service SKU.
	 *
	 * @param string $sku        Service product reference.
	 * @param int    $product_id Odoo product.product id.
	 * @return void
	 */
	protected function remember_service_product_id( $sku, $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id || '' === (string) $sku ) {
			return;
		}
		$map = get_option( 'erp7sync_service_product_ids', array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		$key = $this->service_product_key( $sku );
		if ( isset( $map[ $key ] ) && absint( $map[ $key ] ) === $product_id ) {
			return;
		}
		// Bounded: one entry per shipping method, fee and discount the store uses.
		if ( count( $map ) > 200 ) {
			$map = array_slice( $map, -100, null, true );
		}
		$map[ $key ] = $product_id;
		update_option( 'erp7sync_service_product_ids', $map, false );
	}

	/**
	 * Key for the remembered-service-product map: the SKU, scoped to the Odoo database.
	 *
	 * @param string $sku Service product reference.
	 * @return string
	 */
	private function service_product_key( $sku ) {
		$erp7sync_db = '';
		if ( method_exists( $this, 'get_odoo_db_name' ) ) {
			$erp7sync_db = (string) $this->get_odoo_db_name();
		}
		if ( '' === $erp7sync_db ) {
			$erp7sync_db = (string) erp7sync_get_setting( 'odoo_db', '' );
		}
		return md5( $erp7sync_db ) . '|' . sanitize_text_field( (string) $sku );
	}

	protected function find_product_in_odoo_by_sku( $sku ) {
		if ( empty( $sku ) ) {
			return null;
		}

		$sku_field = $this->get_sku_mapping_field();
		$conditions = array( array( $sku_field, '=', sanitize_text_field( $sku ) ) );

		// Add company condition if multi-company enabled.
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$ids = $this->search_records( 'product.product', $conditions, 1 );
		if ( ! is_wp_error( $ids ) && ! empty( $ids ) && is_array( $ids ) ) {
			return absint( $ids[0] );
		}

		// Nothing among the variants. Two things still hide a product that IS
		// there, and both end the same way: the order export decides the product
		// does not exist and creates another one. A store reported the same
		// shipping product created 135 times for 10 orders.
		//
		// 1. The reference sits on the template but not on its variant. The
		//    export creates these service products on product.template, and
		//    whether the reference reaches the variant depends on the Odoo
		//    version and on any customisation of the field.
		// 2. The company filter above does not match the company the product was
		//    created in.
		$erp7sync_sku       = sanitize_text_field( $sku );
		$erp7sync_fallbacks = array( array( array( $sku_field, '=', $erp7sync_sku ) ) );
		if ( count( $conditions ) > 1 ) {
			// Same search as above, company filter and all, but on the template.
			$erp7sync_template_conditions = $conditions;
			array_unshift( $erp7sync_fallbacks, $erp7sync_template_conditions );
		}
		foreach ( $erp7sync_fallbacks as $erp7sync_conditions ) {
			$erp7sync_templates = $this->search_records( 'product.template', $erp7sync_conditions, 1 );
			if ( is_wp_error( $erp7sync_templates ) || empty( $erp7sync_templates ) || ! is_array( $erp7sync_templates ) ) {
				continue;
			}
			$erp7sync_variant = $this->resolve_variant_id_from_template( absint( $erp7sync_templates[0] ) );
			if ( $erp7sync_variant ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product with SKU "%s" found on template %d (its variant carries no reference)' ), $erp7sync_sku, absint( $erp7sync_templates[0] ) ),
					'api'
				);
				return absint( $erp7sync_variant );
			}
		}

		// Last resort before creating a duplicate: the same variant search without
		// the company filter.
		if ( count( $conditions ) > 1 ) {
			$erp7sync_any_company = $this->search_records( 'product.product', array( array( $sku_field, '=', $erp7sync_sku ) ), 1 );
			if ( ! is_wp_error( $erp7sync_any_company ) && ! empty( $erp7sync_any_company ) && is_array( $erp7sync_any_company ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( 'Product with SKU "%s" found in another company (ID: %d)' ), $erp7sync_sku, absint( $erp7sync_any_company[0] ) ), 'api' );
				return absint( $erp7sync_any_company[0] );
			}
		}

		return null;
	}

	/**
	 * Create or get discount product in Odoo.
	 *
	 * @param string $sku SKU for the discount product (e.g., "DISC-001").
	 * @return int|WP_Error Odoo product ID or error.
	 */
	protected function create_or_get_discount_product( $sku, $name = '' ) {
		if ( empty( $sku ) ) {
			return new WP_Error( 'empty_sku', __( 'Discount product SKU is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// First, try to find existing product
		$existing_product_id = $this->find_product_in_odoo_by_sku( $sku );
		if ( ! $existing_product_id ) {
			// Odoo's answer was empty; use the id this store created last time.
			$existing_product_id = $this->recall_service_product_id( $sku );
		}
		if ( $existing_product_id ) {
			$this->remember_service_product_id( $sku, $existing_product_id );
			$this->logger->info( sprintf( erp7sync_log_text( 'Discount product with SKU "%s" already exists (ID: %d)' ), $sku, $existing_product_id ), 'api' );
			return $existing_product_id;
		}

		// Get SKU mapping field (default_code or barcode)
		$sku_field = $this->get_sku_mapping_field();
		
		// Prepare product template data for discount product
		/* translators: %s: product SKU */
		$product_name = '' !== (string) $name ? (string) $name : sprintf( __( 'Discount Product (%s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sku );
		
		$vals = array(
			'name'         => $product_name,
			$sku_field     => sanitize_text_field( $sku ),
			'list_price'   => 0.0, // Discount products typically have 0 base price
			'type'         => 'service', // Service type (non-stockable, non-consumable)
			'sale_ok'      => true, // Can be sold
			'purchase_ok'  => false, // Not for purchase
		);

		// Add company_id if multi-company enabled
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		// Create product template
		$this->logger->info( sprintf( erp7sync_log_text( 'Creating discount product template with SKU "%s"...' ), $sku ), 'api' );
		$template_id = $this->create_record( 'product.template', $vals );
		
		if ( is_wp_error( $template_id ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to create discount product template: %s' ), $template_id->get_error_message() ), 'api' );
			return $template_id;
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Created discount product template %d with SKU "%s"' ), $template_id, $sku ), 'api' );

		// Get the product.product ID (variant) from the template
		// In Odoo, product.template creates a product.product automatically
		// Try to read the template to get variant IDs
		$template_data = $this->call_method( 'product.template', 'read', array( 
			array( $template_id ), 
			array( 'product_variant_ids' ) 
		) );
		
		$product_id = null;
		if ( ! is_wp_error( $template_data ) && ! empty( $template_data ) && isset( $template_data[0]['product_variant_ids'] ) && ! empty( $template_data[0]['product_variant_ids'] ) ) {
			// Use the first variant ID
			$product_id = absint( $template_data[0]['product_variant_ids'][0] );
		} else {
			// Fallback: search for the variant
			$product_variants = $this->search_records( 'product.product', array( array( 'product_tmpl_id', '=', $template_id ) ), 1 );
			
			if ( ! is_wp_error( $product_variants ) && ! empty( $product_variants ) && is_array( $product_variants ) ) {
				$product_id = absint( $product_variants[0] );
			}
		}
		
		if ( ! $product_id ) {
			$product_id = $this->resolve_variant_id_from_template( $template_id );
		}

		if ( ! $product_id ) {
			// Never hand back a template id: order lines reference
			// product.product, so Odoo would reject the whole order with
			// "Record does not exist" and name a product nobody can find.
			return new WP_Error(
				'variant_not_resolved',
				sprintf(
					/* translators: %d: Odoo product template id */
					__( 'Created discount product template %d but could not resolve its variant.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id
				)
			);
		}

		$this->remember_service_product_id( $sku, $product_id );
		$this->logger->info( sprintf( erp7sync_log_text( 'Discount product created successfully: template=%d, variant=%d, SKU="%s"' ), $template_id, $product_id, $sku ), 'api' );
		
		return $product_id;
	}

	/**
	 * Create or get shipping product in Odoo by SKU.
	 * If product doesn't exist, creates a service product with the given SKU.
	 *
	 * @param string $sku Product SKU (e.g., "SHIP-001").
	 * @return int|WP_Error Product ID (variant) or WP_Error on failure.
	 */
	protected function create_or_get_shipping_product( $sku ) {
		if ( empty( $sku ) ) {
			return new WP_Error( 'empty_sku', __( 'Shipping product SKU is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// First, try to find existing product
		$existing_product_id = $this->find_product_in_odoo_by_sku( $sku );
		if ( ! $existing_product_id ) {
			// Odoo's answer was empty; use the id this store created last time.
			$existing_product_id = $this->recall_service_product_id( $sku );
		}
		if ( $existing_product_id ) {
			$this->remember_service_product_id( $sku, $existing_product_id );
			$this->logger->info( sprintf( erp7sync_log_text( 'Shipping product with SKU "%s" already exists (ID: %d)' ), $sku, $existing_product_id ), 'api' );
			return $existing_product_id;
		}

		// Get SKU mapping field (default_code or barcode)
		$sku_field = $this->get_sku_mapping_field();
		
		// Prepare product template data for shipping product
		/* translators: %s: product SKU */
		$product_name = sprintf( __( 'Shipping Product (%s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sku );
		
		$vals = array(
			'name'         => $product_name,
			$sku_field     => sanitize_text_field( $sku ),
			'list_price'   => 0.0, // Shipping products typically have 0 base price (price set per order)
			'type'         => 'service', // Service type (non-stockable, non-consumable)
			'sale_ok'      => true, // Can be sold
			'purchase_ok'  => false, // Not for purchase
		);

		// Add company_id if multi-company enabled
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		// Create product template
		$this->logger->info( sprintf( erp7sync_log_text( 'Creating shipping product template with SKU "%s"...' ), $sku ), 'api' );
		$template_id = $this->create_record( 'product.template', $vals );
		
		if ( is_wp_error( $template_id ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to create shipping product template: %s' ), $template_id->get_error_message() ), 'api' );
			return $template_id;
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Created shipping product template %d with SKU "%s"' ), $template_id, $sku ), 'api' );

		// Get the product.product ID (variant) from the template
		// In Odoo, product.template creates a product.product automatically
		// Try to read the template to get variant IDs
		$template_data = $this->call_method( 'product.template', 'read', array( 
			array( $template_id ), 
			array( 'product_variant_ids' ) 
		) );
		
		$product_id = null;
		if ( ! is_wp_error( $template_data ) && ! empty( $template_data ) && isset( $template_data[0]['product_variant_ids'] ) && ! empty( $template_data[0]['product_variant_ids'] ) ) {
			// Use the first variant ID
			$product_id = absint( $template_data[0]['product_variant_ids'][0] );
		} else {
			// Fallback: search for the variant
			$product_variants = $this->search_records( 'product.product', array( array( 'product_tmpl_id', '=', $template_id ) ), 1 );
			
			if ( ! is_wp_error( $product_variants ) && ! empty( $product_variants ) && is_array( $product_variants ) ) {
				$product_id = absint( $product_variants[0] );
			}
		}
		
		if ( ! $product_id ) {
			$product_id = $this->resolve_variant_id_from_template( $template_id );
		}

		if ( ! $product_id ) {
			// See create_or_get_discount_product(): a template id in product_id
			// fails the entire order export, so say so instead.
			return new WP_Error(
				'variant_not_resolved',
				sprintf(
					/* translators: %d: Odoo product template id */
					__( 'Created shipping product template %d but could not resolve its variant.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id
				)
			);
		}

		$this->remember_service_product_id( $sku, $product_id );
		$this->logger->info( sprintf( erp7sync_log_text( 'Shipping product created successfully: template=%d, variant=%d, SKU="%s"' ), $template_id, $product_id, $sku ), 'api' );
		
		return $product_id;
	}

	/**
	 * Create or get a shipping service product in Odoo by SKU and display name.
	 * Used when Default Shipping Product Mapping is empty: create a product named after the WC shipping method.
	 *
	 * @param string $sku  Product SKU (e.g., "SHIP-flat_rate").
	 * @param string $name Product name in Odoo (e.g., "Flat rate").
	 * @return int|WP_Error Product ID (variant) or WP_Error on failure.
	 */
	protected function create_or_get_shipping_product_by_name( $sku, $name ) {
		if ( empty( $sku ) ) {
			return new WP_Error( 'empty_sku', __( 'Shipping product SKU is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$existing_product_id = $this->find_product_in_odoo_by_sku( $sku );
		if ( ! $existing_product_id ) {
			// Odoo's answer was empty; use the id this store created last time.
			$existing_product_id = $this->recall_service_product_id( $sku );
		}
		if ( $existing_product_id ) {
			$this->remember_service_product_id( $sku, $existing_product_id );
			$this->logger->info( sprintf( erp7sync_log_text( 'Shipping product with SKU "%s" already exists (ID: %d)' ), $sku, $existing_product_id ), 'api' );
			return $existing_product_id;
		}

		$sku_field   = $this->get_sku_mapping_field();
		/* translators: %s: product SKU */
		$product_name = ! empty( $name ) ? sanitize_text_field( $name ) : sprintf( __( 'Shipping (%s)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sku );

		$vals = array(
			'name'        => $product_name,
			$sku_field    => sanitize_text_field( $sku ),
			'list_price'  => 0.0,
			'type'        => 'service',
			'sale_ok'     => true,
			'purchase_ok' => false,
		);

		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Creating shipping service product "%s" with SKU "%s"...' ), $product_name, $sku ), 'api' );
		$template_id = $this->create_record( 'product.template', $vals );

		if ( is_wp_error( $template_id ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to create shipping product template: %s' ), $template_id->get_error_message() ), 'api' );
			return $template_id;
		}

		$template_data = $this->call_method( 'product.template', 'read', array(
			array( $template_id ),
			array( 'product_variant_ids' ),
		) );

		$product_id = null;
		if ( ! is_wp_error( $template_data ) && ! empty( $template_data ) && isset( $template_data[0]['product_variant_ids'] ) && ! empty( $template_data[0]['product_variant_ids'] ) ) {
			$product_id = absint( $template_data[0]['product_variant_ids'][0] );
		} else {
			$product_variants = $this->search_records( 'product.product', array( array( 'product_tmpl_id', '=', $template_id ) ), 1 );
			if ( ! is_wp_error( $product_variants ) && ! empty( $product_variants ) && is_array( $product_variants ) ) {
				$product_id = absint( $product_variants[0] );
			}
		}

		if ( ! $product_id ) {
			$product_id = $this->resolve_variant_id_from_template( $template_id );
		}

		if ( ! $product_id ) {
			// See create_or_get_discount_product(): a template id in product_id
			// fails the entire order export, so say so instead.
			return new WP_Error(
				'variant_not_resolved',
				sprintf(
					/* translators: %d: Odoo product template id */
					__( 'Created service product template %d but could not resolve its variant.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$template_id
				)
			);
		}

		$this->remember_service_product_id( $sku, $product_id );
		$this->logger->info( sprintf( erp7sync_log_text( 'Shipping service product created: variant=%d, name="%s", SKU="%s"' ), $product_id, $product_name, $sku ), 'api' );
		return $product_id;
	}

	/**
	 * Get shipping method name and a stable SKU from the order for creating a per-method shipping product.
	 *
	 * @param WC_Order $order Order.
	 * @return array{ 'name': string, 'sku': string } Name and SKU for the shipping product.
	 */
	private function get_order_shipping_method_name_and_sku( $order ) {
		$name = $order->get_shipping_method();
		$method_id = '';

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Shipping' ) ) {
				continue;
			}
			$method_id = $item->get_method_id();
			if ( empty( $name ) && method_exists( $item, 'get_method_title' ) ) {
				$name = $item->get_method_title();
			}
			if ( empty( $name ) ) {
				$name = $item->get_name();
			}
			break; // Use first shipping item
		}

		if ( empty( $name ) ) {
			$name = __( 'Shipping', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
		}
		$name = sanitize_text_field( $name );

		// Stable SKU: SHIP- + method_id or sanitized name (max ~40 chars for default_code).
		$base = $method_id ? $method_id : $name;
		$sku = 'SHIP-' . preg_replace( '/[^a-zA-Z0-9_-]/', '-', substr( $base, 0, 45 ) );
		$sku = trim( $sku, '-' );
		if ( empty( $sku ) ) {
			$sku = 'SHIP-' . str_replace( '.', '-', uniqid( '', true ) );
		}

		return array( 'name' => $name, 'sku' => $sku );
	}

	/**
	 * Get Odoo tax IDs for a WooCommerce order item.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @param int                   $order_id Order ID for logging.
	 * @return array Array of Odoo tax IDs.
	 */
	protected function get_odoo_tax_ids_for_item( $item, $order_id = 0 ) {
		$tax_ids = array();
		
		if ( ! function_exists( 'WC' ) || ! class_exists( 'WC_Tax' ) ) {
			return $tax_ids;
		}
		
		// Get taxes applied to this item
		$item_taxes = $item->get_taxes();
		if ( empty( $item_taxes ) || ! isset( $item_taxes['total'] ) || empty( $item_taxes['total'] ) ) {
			return $tax_ids;
		}
		
		// Get the order to access tax rates
		$order = $item->get_order();
		if ( ! $order ) {
			return $tax_ids;
		}
		
		// Process each tax applied to this item
		foreach ( $item_taxes['total'] as $tax_rate_id => $tax_amount ) {
			if ( empty( $tax_amount ) || (float) $tax_amount <= 0 ) {
				continue;
			}
			
			// Get tax rate ID (might be prefixed with 'total:' or 'subtotal:')
			$clean_tax_rate_id = str_replace( array( 'total:', 'subtotal:' ), '', $tax_rate_id );
			$clean_tax_rate_id = absint( $clean_tax_rate_id );
			
			if ( ! $clean_tax_rate_id ) {
				continue;
			}

			// The Odoo tax the store mapped this rate to, ahead of matching by
			// percentage, which cannot tell two taxes of the same rate apart.
			$erp7sync_map = function_exists( 'erp7sync_tax_rate_map' ) ? erp7sync_tax_rate_map() : array();
			if ( isset( $erp7sync_map[ $clean_tax_rate_id ] ) ) {
				$tax_ids[] = $erp7sync_map[ $clean_tax_rate_id ];
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d: WooCommerce tax rate %2$d is mapped to Odoo tax ID %3$d' ), $order_id, $clean_tax_rate_id, $erp7sync_map[ $clean_tax_rate_id ] ), 'api' );
				continue;
			}
			
			// Find the tax rate details from WooCommerce tax rates
			// WC_Tax::_get_tax_rate() returns the database row: tax_rate,
			// tax_rate_name and so on. This read 'rate' and 'name', keys that row
			// never has, so every lookup failed, the loop hit `continue`, and
			// find_odoo_tax_by_rate() was never reached — automatic WooCommerce ->
			// Odoo tax mapping could not work on any store. Both spellings are
			// accepted so a caller passing a normalised array still works.
			$tax_rate = erp7sync_normalize_wc_tax_rate( WC_Tax::_get_tax_rate( $clean_tax_rate_id ) );
			if ( ! $tax_rate || ! isset( $tax_rate['rate'] ) ) {
				// Try alternative method: get from order tax items
				$order_tax_items = $order->get_items( 'tax' );
				foreach ( $order_tax_items as $tax_item ) {
					$tax_item_rate_id = $tax_item->get_rate_id();
					if ( $tax_item_rate_id == $clean_tax_rate_id ) {
						$tax_rate = erp7sync_normalize_wc_tax_rate( WC_Tax::_get_tax_rate( $tax_item_rate_id ) );
						break;
					}
				}
			}
			
			if ( ! $tax_rate || ! isset( $tax_rate['rate'] ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not find tax rate details for tax rate ID %d' ), $order_id, $clean_tax_rate_id ), 'api' );
				continue;
			}
			
			$tax_rate_percentage = (float) $tax_rate['rate'];
			$tax_rate_name = isset( $tax_rate['name'] ) ? $tax_rate['name'] : ( isset( $tax_rate['label'] ) ? $tax_rate['label'] : sprintf( 'Tax %.2f%%', $tax_rate_percentage ) );
			
			// Find matching Odoo tax by rate percentage
			$odoo_tax_id = $this->find_odoo_tax_by_rate( $tax_rate_percentage, $order_id );
			
			if ( $odoo_tax_id ) {
				$tax_ids[] = $odoo_tax_id;
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Mapped WooCommerce tax "%s" (%.2f%%) to Odoo tax ID %d' ), $order_id, $tax_rate_name, $tax_rate_percentage, $odoo_tax_id ), 'api' );
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Could not find Odoo tax matching WooCommerce tax "%s" (%.2f%%)' ), $order_id, $tax_rate_name, $tax_rate_percentage ), 'api' );
			}
		}
		
		// Remove duplicates
		$tax_ids = array_unique( $tax_ids );
		$tax_ids = array_values( $tax_ids );
		
		return $tax_ids;
	}
	
	/**
	 * Give the lines whose Odoo tax is "included in price" WooCommerce's price with tax.
	 *
	 * Lines go to Odoo at WooCommerce's price without tax. An Odoo tax set to
	 * "included in price" counts that price as already holding the tax and
	 * takes it out again, so a 1,000 + 16% line charged at 1,160 came out at
	 * 1,000 in Odoo (tenganimanje.shop, Odoo 19.4). Whichever tax the line got
	 * (the Order tax, a matched or mapped one, or the product's own), the
	 * lines are read back with the taxes Odoo applied, and a line whose every
	 * tax is included gets its price with tax. A line with an excluded tax, or
	 * with both kinds, keeps its price.
	 *
	 * Costs nothing on an order WooCommerce did not tax. Never fails the
	 * export: the order then keeps the price without tax, as before, and the
	 * total check after it logs the difference.
	 *
	 * @param int   $order_id        WooCommerce order id, for the log.
	 * @param int   $odoo_id         The sale order just created.
	 * @param array $line_values     The (0, 0, vals) lines it was created with.
	 * @param array $prices_with_tax Unit price with tax, by place in $line_values.
	 * @return int Lines repriced.
	 */
	protected function reprice_lines_with_included_tax( $order_id, $odoo_id, $line_values, $prices_with_tax ) {
		$wanted = array();
		foreach ( (array) $prices_with_tax as $index => $price ) {
			$sent = isset( $line_values[ $index ][2]['price_unit'] ) ? (float) $line_values[ $index ][2]['price_unit'] : null;
			if ( null !== $sent && abs( (float) $price - $sent ) > 0.005 ) {
				$wanted[ $index ] = (float) $price;
			}
		}
		if ( ! $odoo_id || empty( $wanted ) ) {
			return 0;
		}

		$tax_field = $this->get_tax_field_name_for_sale_order_line();
		$tax_field = $tax_field ? $tax_field : 'tax_ids';
		$lines     = $this->search_read( 'sale.order.line', array( array( 'order_id', '=', absint( $odoo_id ) ) ), array( 'id', $tax_field ), count( $line_values ) + 10, 0, 'id asc' );
		// Lines are matched to what was sent by their place, so only when Odoo
		// has exactly the lines sent.
		if ( is_wp_error( $lines ) || count( $lines ) !== count( $line_values ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: could not check which lines have a tax included in price (%2$s); they keep their price without tax.' ), $order_id, is_wp_error( $lines ) ? $lines->get_error_message() : 'line count differs' ), 'api' );
			return 0;
		}
		usort( $lines, static function ( $a, $b ) { return (int) $a['id'] - (int) $b['id']; } );

		$line_taxes = array();
		foreach ( $wanted as $index => $price ) {
			$taxes = isset( $lines[ $index ][ $tax_field ] ) && is_array( $lines[ $index ][ $tax_field ] ) ? array_map( 'absint', $lines[ $index ][ $tax_field ] ) : array();
			if ( $taxes ) {
				$line_taxes[ $index ] = $taxes;
			}
		}
		if ( empty( $line_taxes ) ) {
			return 0;
		}
		$rows = $this->call_method( 'account.tax', 'read', array( array_values( array_unique( array_merge( ...array_values( $line_taxes ) ) ) ), array( 'id', 'price_include' ) ) );
		if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: could not read the lines\' Odoo taxes (%2$s); they keep their price without tax.' ), $order_id, is_wp_error( $rows ) ? $rows->get_error_message() : 'no answer' ), 'api' );
			return 0;
		}
		$included = array();
		foreach ( $rows as $row ) {
			$included[ absint( $row['id'] ?? 0 ) ] = ! empty( $row['price_include'] );
		}

		$commands = array();
		foreach ( $line_taxes as $index => $taxes ) {
			$all_included = true;
			foreach ( $taxes as $tax_id ) {
				$all_included = $all_included && ! empty( $included[ $tax_id ] );
			}
			if ( $all_included ) {
				$commands[] = array( 1, absint( $lines[ $index ]['id'] ), array( 'price_unit' => $wanted[ $index ] ) );
			}
		}
		if ( empty( $commands ) ) {
			return 0;
		}
		$written = $this->update_record( 'sale.order', absint( $odoo_id ), array( 'order_line' => $commands ) );
		if ( is_wp_error( $written ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: could not give the lines with a tax included in price their price with tax (%2$s).' ), $order_id, $written->get_error_message() ), 'api' );
			return 0;
		}
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d: %2$d line(s) have an Odoo tax included in price, so they carry WooCommerce\'s price with tax.' ), $order_id, count( $commands ) ), 'api' );
		return count( $commands );
	}

	/**
	 * Bring a new Odoo order's total to WooCommerce's when only rounding differs.
	 *
	 * Discounts on product lines go to Odoo as a Disc.% kept to two decimals,
	 * and unit prices to the cent, so a few cents can drift from what
	 * WooCommerce charged. One untaxed line on a service product covers the
	 * gap, so the total moves by exactly that. A wider gap is a real
	 * difference — a missing line, a wrong tax — and is logged, not covered.
	 *
	 * @param WC_Order $order       The WooCommerce order.
	 * @param int      $odoo_id     The sale order just created.
	 * @param float    $odoo_total  Its amount_total.
	 * @return float The gap covered (0 when none was).
	 */
	protected function match_order_total_to_woocommerce( $order, $odoo_id, $odoo_total ) {
		$expected = (float) $order->get_total();
		$gap      = round( $expected - (float) $odoo_total, 2 );
		if ( ! $odoo_id || abs( $gap ) < 0.005 ) {
			return 0.0;
		}
		$units = 0;
		foreach ( $order->get_items() as $erp7sync_item ) {
			$units += max( 1, absint( $erp7sync_item->get_quantity() ) );
		}
		$tolerance = min( 1.0, max( 0.02, round( 0.01 + $units * 0.005, 2 ) ) );
		if ( abs( $gap ) > $tolerance + 1e-9 ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: Odoo total %2$s differs from WooCommerce %3$s by %4$s — more than rounding, so it is left as it is.' ), $order->get_id(), erp7sync_format_price( $odoo_total ), erp7sync_format_price( $expected ), erp7sync_format_price( $gap ) ), 'order' );
			return 0.0;
		}
		$product_id = $this->create_or_get_discount_product( 'wc-rounding', __( 'Rounding (WooCommerce total)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		if ( is_wp_error( $product_id ) || ! $product_id ) {
			return 0.0;
		}
		$tax_field = $this->get_tax_field_name_for_sale_order_line();
		$created   = $this->create_record(
			'sale.order.line',
			array(
				'order_id'        => absint( $odoo_id ),
				'product_id'      => absint( $product_id ),
				'product_uom_qty' => 1,
				'price_unit'      => $gap,
				'name'            => __( 'Rounding (WooCommerce total)', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				( $tax_field ? $tax_field : 'tax_ids' ) => array( array( 6, 0, array() ) ),
			)
		);
		if ( is_wp_error( $created ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: could not add the rounding line (%2$s); the totals differ by %3$s.' ), $order->get_id(), $created->get_error_message(), erp7sync_format_price( $gap ) ), 'order' );
			return 0.0;
		}
		$this->logger->info( sprintf( erp7sync_log_text( 'Order %1$d: covered a rounding gap of %2$s so the Odoo total matches WooCommerce.' ), $order->get_id(), erp7sync_format_price( $gap ) ), 'order' );
		return $gap;
	}

	/**
	 * Find Odoo tax by rate percentage.
	 *
	 * @param float $rate Tax rate percentage (e.g., 18.0 for 18%).
	 * @param int   $order_id Order ID for logging.
	 * @return int|null Odoo tax ID or null if not found.
	 */
	protected function find_odoo_tax_by_rate( $rate, $order_id = 0 ) {
		if ( empty( $rate ) || $rate <= 0 ) {
			return null;
		}
		
		// Build search conditions
		$conditions = array(
			array( 'type_tax_use', '=', 'sale' ), // Only sales taxes
			array( 'amount_type', '=', 'percent' ), // Percentage-based taxes
		);
		
		// Add company condition if multi-company enabled
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$conditions[] = array( 'company_id', 'in', array( $company_id, false ) );
				}
			}
		}
		
		// Search for taxes with matching rate (allow small tolerance for floating point)
		$tolerance = 0.01; // 0.01% tolerance
		$min_rate = $rate - $tolerance;
		$max_rate = $rate + $tolerance;
		
		// Search for taxes
		// Read once per request: this ran a search for every rate on every line.
		$erp7sync_key = md5( (string) wp_json_encode( $conditions ) );
		if ( ! isset( $this->erp7sync_sale_tax_rows[ $erp7sync_key ] ) ) {
			$this->erp7sync_sale_tax_rows[ $erp7sync_key ] = $this->search_read(
				'account.tax',
				$conditions,
				array( 'id', 'name', 'amount', 'amount_type', 'price_include' ),
				100
			);
		}
		$tax_records = $this->erp7sync_sale_tax_rows[ $erp7sync_key ];

		if ( is_wp_error( $tax_records ) || empty( $tax_records ) ) {
			return null;
		}
		// Lines are sent without tax, so at a given rate the excluded tax is
		// preferred; an included one is used when it is all Odoo has at that
		// rate, and the line is then given its price with tax after the order
		// is created (reprice_lines_with_included_tax()). The preference used
		// to be applied across every rate, so one excluded tax at another rate
		// (a 0% or 8%, which most Odoo databases have) hid a 16% VAT that is
		// only "included in price", and coupon and shipping lines went untaxed.
		$erp7sync_at_rate = array_values(
			array_filter(
				$tax_records,
				static function ( $r ) use ( $rate, $tolerance ) {
					return isset( $r['amount'] ) && abs( (float) $r['amount'] - $rate ) <= $tolerance;
				}
			)
		);
		$erp7sync_excluded = array_values( array_filter( $erp7sync_at_rate, static function ( $r ) { return empty( $r['price_include'] ); } ) );
		$tax_records       = $erp7sync_excluded ? $erp7sync_excluded : $erp7sync_at_rate;
		
		// Find the closest matching tax by rate
		$best_match = null;
		$best_diff = PHP_FLOAT_MAX;
		
		foreach ( $tax_records as $tax_record ) {
			if ( ! isset( $tax_record['amount'] ) ) {
				continue;
			}
			
			$tax_amount = (float) $tax_record['amount'];
			$diff = abs( $tax_amount - $rate );
			
			// If within tolerance and better match, use it
			if ( $diff <= $tolerance && $diff < $best_diff ) {
				$best_match = $tax_record;
				$best_diff = $diff;
			}
		}
		
		if ( $best_match && isset( $best_match['id'] ) ) {
			return absint( $best_match['id'] );
		}
		
		return null;
	}
	
	/**
	 * Unit of measure field on sale.order.line for this Odoo.
	 *
	 * Odoo 19 renamed product_uom to product_uom_id, in the same release that
	 * renamed tax_id to tax_ids, so an unknown version follows the tax field
	 * answer instead of asking Odoo a second time.
	 *
	 * @return string product_uom_id or product_uom.
	 */
	protected function get_uom_field_name_for_sale_order_line() {
		$version = $this->get_effective_odoo_version();
		$major   = isset( $version['major'] ) ? absint( $version['major'] ) : 0;
		if ( $major >= 19 ) {
			return 'product_uom_id';
		}
		if ( $major > 0 ) {
			return 'product_uom';
		}
		return 'tax_ids' === $this->get_tax_field_name_for_sale_order_line() ? 'product_uom_id' : 'product_uom';
	}

	/**
	 * Get the correct tax field name for sale.order.line based on Odoo version.
	 *
	 * @return string|null Field name ('tax_id' or 'tax_ids') or null if cannot determine.
	 */
	protected function get_tax_field_name_for_sale_order_line() {
		// Cache the result to avoid repeated API calls
		static $cached_field_name = null;
		if ( $cached_field_name !== null ) {
			return $cached_field_name;
		}

		// The answer is a property of the Odoo version, not of this order, and
		// the version is already known — so normally nothing needs asking.
		//
		// static caching only lasts one PHP request, and every order in a queue
		// run is its own request, so this probed on every single order: two
		// fields_get calls each (the second asks for EVERY field on
		// sale.order.line, because the two-field form had failed), against a
		// 4 req/s budget, for an answer that cannot change between orders.
		$erp7sync_version_info = $this->get_effective_odoo_version();
		$erp7sync_major        = isset( $erp7sync_version_info['major'] ) ? absint( $erp7sync_version_info['major'] ) : 0;
		if ( $erp7sync_major >= 19 ) {
			// Proven live: Odoo 19 rejects tax_id with "Invalid field".
			$cached_field_name = 'tax_ids';
			return $cached_field_name;
		}
		if ( $erp7sync_major > 0 && $erp7sync_major <= 17 ) {
			$cached_field_name = 'tax_id';
			return $cached_field_name;
		}
		// Major 18 (or unknown): the rename may already apply there, and no 18
		// instance has been available to prove it either way — so fall through
		// to the probe below and let the instance answer for itself. The result
		// is remembered in a transient, so it costs one call per install.

		// Version unknown: fall back to asking Odoo, but remember the answer
		// across requests so it costs one call per install, not one per order.
		$erp7sync_probe_key = 'erp7sync_sol_tax_field';
		$erp7sync_remembered = get_transient( $erp7sync_probe_key );
		if ( 'tax_ids' === $erp7sync_remembered || 'tax_id' === $erp7sync_remembered ) {
			$cached_field_name = $erp7sync_remembered;
			return $cached_field_name;
		}

		// Try to check fields_get to see which field exists
		// fields_get can take an array of field names or empty array for all fields
		$fields = $this->call_method( 'sale.order.line', 'fields_get', array( array( 'tax_id', 'tax_ids' ) ) );
		
		if ( is_wp_error( $fields ) ) {
			// If fields_get fails with specific fields, try getting all fields
			$fields = $this->call_method( 'sale.order.line', 'fields_get', array() );
		}
		
		if ( is_wp_error( $fields ) ) {
			// If fields_get still fails, try tax_ids first (Odoo 19+), then tax_id
			// Based on the earlier error "Invalid field 'tax_id'", it's likely Odoo 19+
			$this->logger->warning( sprintf( erp7sync_log_text( 'Could not determine tax field name via fields_get: %s. Will try tax_ids (Odoo 19+) first.' ), $fields->get_error_message() ), 'api' );
			$cached_field_name = 'tax_ids'; // Default to Odoo 19+ format
			return 'tax_ids';
		}
		
		if ( ! empty( $fields ) && is_array( $fields ) ) {
			// Check which field exists
			if ( isset( $fields['tax_ids'] ) ) {
				$cached_field_name = 'tax_ids'; // Odoo 19+
				set_transient( $erp7sync_probe_key, 'tax_ids', WEEK_IN_SECONDS );
				$this->logger->info( erp7sync_log_text( 'Detected Odoo 19+ format: using tax_ids field for sale.order.line' ), 'api' );
				return 'tax_ids';
			} elseif ( isset( $fields['tax_id'] ) ) {
				$cached_field_name = 'tax_id'; // Odoo < 19
				set_transient( $erp7sync_probe_key, 'tax_id', WEEK_IN_SECONDS );
				$this->logger->info( erp7sync_log_text( 'Detected Odoo < 19 format: using tax_id field for sale.order.line' ), 'api' );
				return 'tax_id';
			}
		}
		
		// Fallback: Based on earlier error, default to tax_ids (Odoo 19+)
		$this->logger->warning( erp7sync_log_text( 'Could not detect tax field name from fields_get. Defaulting to tax_ids (Odoo 19+ format).' ), 'api' );
		$cached_field_name = 'tax_ids';
		return 'tax_ids';
	}

	/**
	 * Get default taxes for a product from Odoo.
	 *
	 * @param int $product_id Odoo product ID.
	 * @return array Array of tax IDs.
	 */
	protected function get_product_default_taxes( $product_id ) {
		if ( ! $product_id ) {
			return array();
		}
		
		// Read product to get taxes_id field
		$product_data = $this->call_method( 'product.product', 'read', array( 
			array( $product_id ), 
			array( 'taxes_id' ) 
		) );
		
		if ( is_wp_error( $product_data ) || empty( $product_data ) || ! isset( $product_data[0]['taxes_id'] ) ) {
			return array();
		}
		
		$tax_ids = array();
		foreach ( $product_data[0]['taxes_id'] as $tax ) {
			$tax_ids[] = is_array( $tax ) ? $tax[0] : $tax;
		}
		
		return $tax_ids;
	}

	/**
	 * Find product.product by SKU only.
	 *
	 * @param string $sku SKU.
	 * @return int|null
	 */
	private function find_product_variant_id_by_sku( $sku ) {
		if ( empty( $sku ) ) {
			return null;
		}

		$sku_field = $this->get_sku_mapping_field();
		$conditions = array( array( $sku_field, '=', $sku ) );

		// Add company condition if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					// The helper decides which companies may match: the
					// store's own, the ones above it, and the records no
					// company owns. Passed through as it comes, so one place
					// answers this for every lookup.
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$ids = $this->search_records( 'product.product', $conditions, 1 );
		if ( is_wp_error( $ids ) || empty( $ids ) ) {
			return null;
		}

		return absint( $ids[0] );
	}

	/**
	 * Execute generic callmethod requests
	 *
	 * @param string $model Odoo model name.
	 * @param string $method Method name.
	 * @param array  $params Method parameters.
	 * @param array  $options Additional options.
	 * @param int    $queue Optional queue flag for connector.
	 * @param string $request_context Optional. Pass `order_import` to log outbound Node requests to WC logs.
	 * @return array|WP_Error Response data or WP_Error on failure.
	 */
	public function call_method( $model, $method, $params = array(), $options = array(), $queue = 0, $request_context = '' ) {
		return $this->call_method_json2( $model, $method, $params, $options, $queue, $request_context );
	}

	/**
	 * JSON-2 callmethod equivalent.
	 *
	 * @param string $model Odoo model.
	 * @param string $method Method name.
	 * @param array  $params Parameters from legacy-style calls.
	 * @param array  $options Additional options.
	 * @param int    $queue Queue flag.
	 * @param string $request_context Optional context for logging (e.g. order_import).
	 * @return array|WP_Error
	 */
	private function call_method_json2( $model, $method, $params = array(), $options = array(), $queue = 0, $request_context = '' ) {
		if ( empty( $model ) || empty( $method ) ) {
			return new WP_Error( 'invalid_callmethod', __( 'Model and method are required for callmethod requests.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$payload = $this->prepare_json2_payload( $method, $params, $options );
		$response = $this->json2_request( $model, $method, $payload, 0, $queue, $request_context );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $response;
	}

	/**
	 * Prepare payload for JSON-2 endpoints from legacy callmethod params.
	 *
	 * @param string $method Method name.
	 * @param array  $params Params passed to call_method.
	 * @param array  $options Additional options.
	 * @return array
	 */
	/**
	 * Re-index arrays that are lists with gaps, recursively.
	 *
	 * An array whose keys are all integers is a list as far as Odoo is
	 * concerned. If those keys are not sequential from zero, JSON encoding
	 * turns it into an object and the call fails. Arrays with any string key
	 * are left exactly as they are — those are argument maps such as
	 * array( 'fields' => ... ), and re-indexing one would destroy it.
	 *
	 * @param mixed $value Value to normalize.
	 * @return mixed
	 */
	private static function reindex_lists( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::reindex_lists( $item );
		}

		if ( array() === $value ) {
			return $value;
		}

		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_int( $key ) ) {
				return $value;
			}
		}

		return array_values( $value );
	}

	private function prepare_json2_payload( $method, $params, $options = array() ) {
		$method = sanitize_text_field( $method );
		$payload = array();
		$options = is_array( $options ) ? $options : array();

		// Re-index every list before it can be encoded.
		//
		// array_unique() and array_filter() preserve keys, so a caller that
		// filtered an id list hands over an array with holes; wp_json_encode()
		// writes that as a JSON object, and Odoo answers "Invalid falsy real
		// id" because the gaps read as false. Fixing it per call site is
		// whack-a-mole — every future filter is the same bug — so normalize
		// here, where every JSON-2 request passes.
		$params = self::reindex_lists( $params );

		switch ( $method ) {
			case 'search':
				$domain = $this->extract_domain_from_params( $params );
				$payload = array(
					'domain' => $domain,
				);
				$search_options = $this->extract_options_from_params( $params );
				if ( isset( $search_options['limit'] ) ) {
					$payload['limit'] = absint( $search_options['limit'] );
				}
				if ( isset( $search_options['offset'] ) ) {
					$payload['offset'] = absint( $search_options['offset'] );
				}
				if ( ! empty( $search_options['order'] ) ) {
					$payload['order'] = sanitize_text_field( $search_options['order'] );
				}
				break;
			case 'search_read':
				$domain = $this->extract_domain_from_params( $params );
				$search_options = $this->extract_options_from_params( $params );
				$payload = array(
					'domain' => $domain,
					'fields' => array(),
				);

				if ( isset( $search_options['fields'] ) && is_array( $search_options['fields'] ) ) {
					$payload['fields'] = array_map( 'sanitize_text_field', $search_options['fields'] );
				}
				if ( isset( $search_options['limit'] ) ) {
					$payload['limit'] = absint( $search_options['limit'] );
				}
				if ( isset( $search_options['offset'] ) ) {
					$payload['offset'] = absint( $search_options['offset'] );
				}
				if ( ! empty( $search_options['order'] ) ) {
					$payload['order'] = sanitize_text_field( $search_options['order'] );
				}
				break;
			case 'search_count':
				$domain = $this->extract_domain_from_params( $params );
				$payload = array(
					'domain' => $domain,
				);
				break;
			case 'read':
				$payload = array(
					'ids' => $this->extract_ids_from_params( $params ),
				);
				$read_options = $this->extract_options_from_params( $params );
				$read_fields  = array();
				if ( isset( $read_options['fields'] ) && is_array( $read_options['fields'] ) ) {
					$read_fields = $read_options['fields'];
				} elseif ( is_array( $read_options ) && ! empty( $read_options ) && ! $this->is_assoc_array( $read_options ) ) {
					// Every caller in this plugin writes read( [ids], ['a','b'] ) —
					// a bare list of field names, not [ 'fields' => [...] ]. Only the
					// latter was recognised, so no field list ever reached Odoo and
					// every read returned the full record: 18 fields where one was
					// wanted, including image_1920, which on a catalogue with real
					// photos is the entire base64 image per row.
					$read_fields = $read_options;
				}
				$read_fields = array_values( array_filter( array_map( 'sanitize_text_field', (array) $read_fields ), 'strlen' ) );
				if ( ! empty( $read_fields ) ) {
					$payload['fields'] = $read_fields;
				}
				break;
			case 'create':
				// JSON-2 API expects vals_list (array of dictionaries), not vals (single dictionary).
				// create_record passes array( array( $data ) ), so params[0] = [$data]
				// We need to extract the array [$data] directly, not just $data.
				$vals_list = $this->extract_vals_list_from_params( $params );
				$payload = array(
					'vals_list' => $vals_list,
				);
				break;
			case 'write':
				$payload = array(
					'ids'  => $this->extract_ids_from_params( $params ),
					'vals' => $this->extract_vals_from_params( $params, 1 ),
				);
				break;
			case 'unlink':
				$payload = array(
					'ids' => $this->extract_ids_from_params( $params ),
				);
				break;
			case 'action_post':
				// JSON-2 expects ids for action_post (not args)
				$payload = array(
					'ids' => $this->extract_ids_from_params( $params ),
				);
				break;
			case 'action_apply_inventory':
				// JSON-2 expects ids for stock.quant action_apply_inventory (not args)
				$payload = array(
					'ids' => $this->extract_ids_from_params( $params ),
				);
				break;
			case 'fields_get':
				return $this->fields_get_payload( $params, $options );
			case 'action_confirm':
				// Confirming a sale order went as {args: [[id]]}, which the
				// connector drops, so Odoo got no order: 16-18 answered with an
				// error and 19+ confirmed nothing while reporting success. Sent
				// as ids, as action_post is, every connector passes the order on.
				$payload = array(
					'ids' => $this->extract_ids_from_params( $params ),
				);
				break;
			default:
				// No connector reads `args` from an object: /callmethod keeps
				// only ids, fields, domain, vals, vals_list and the paging keys.
				// A method whose arguments matter needs a case of its own above.
				if ( is_array( $params ) ) {
					if ( $this->is_assoc_array( $params ) ) {
						$payload = $params;
					} else {
						$payload['args'] = $params;
					}
				}
		}

		if ( isset( $options['context'] ) && is_array( $options['context'] ) ) {
			$payload['context'] = $options['context'];
		}

		return $payload;
	}

	/**
	 * A fields_get the connector passes to every Odoo version: every field,
	 * with only the attributes asked for.
	 *
	 * Sent as {args: [...]} like other methods, it reached Odoo with no
	 * arguments, because the connector keeps only the named keys it knows from
	 * an object. Odoo 19+ (JSON-2) then answered with every field, which hid
	 * the problem; Odoo 16-18 (XML-RPC) refused it with "missing argument
	 * 'args'", so on those versions no check for a field ever got an answer.
	 * This is the shape the connector uses for its own fields_get and has
	 * understood since its first release, for both transports.
	 *
	 * The field names a caller passes are not sent: the connector reads them
	 * differently per transport. Every field is asked for and callers look up
	 * the ones they want, which they already do. Without attributes only the
	 * type is asked for, enough to say a field exists; Odoo otherwise sends
	 * each field's help text and selection values too.
	 *
	 * @param array $params  Legacy params: array( names, attributes ), where
	 *                       attributes is a list or array( 'attributes' => list ).
	 * @param array $options Additional options; a context goes into the kwargs.
	 * @return array Positional params: array( array(), array( 'attributes' => ... ) ).
	 */
	private function fields_get_payload( $params, $options = array() ) {
		$second     = is_array( $params ) && isset( $params[1] ) && is_array( $params[1] ) ? $params[1] : array();
		$attributes = isset( $second['attributes'] ) && is_array( $second['attributes'] ) ? $second['attributes'] : ( $this->is_assoc_array( $second ) ? array() : $second );
		$attributes = array_values( array_filter( array_map( 'strval', $attributes ), 'strlen' ) );

		$kwargs = array( 'attributes' => $attributes ? $attributes : array( 'type' ) );
		if ( isset( $options['context'] ) && is_array( $options['context'] ) ) {
			$kwargs['context'] = $options['context'];
		}

		return array( array(), $kwargs );
	}

	/**
	 * Extract domain array from legacy params.
	 *
	 * @param array $params Params.
	 * @return array
	 */
	private function extract_domain_from_params( $params ) {
		if ( empty( $params ) || ! is_array( $params ) ) {
			return array();
		}

		$first = isset( $params[0] ) ? $params[0] : array();

		if ( is_array( $first ) && isset( $first[0] ) && is_array( $first[0] ) ) {
			// Unwrap when domain is wrapped in an extra array: [ [ domain ], ... ].
			// A domain of one condition, [ [ 'order_id', '=', 16 ] ], looks the
			// same from outside; unwrapping it sent Odoo the bare condition,
			// which it rejects. A condition starts with a field and an operator.
			$single_condition = 3 === count( $first[0] ) && isset( $first[0][0], $first[0][1] ) && is_string( $first[0][0] ) && is_string( $first[0][1] );
			if ( 1 === count( $first ) && ! $single_condition ) {
				$domain = $first[0];
			} else {
				$domain = $first;
			}
			// Normalize to ensure all arrays are indexed
			return $this->normalize_domain_array( $domain );
		}

		if ( is_array( $first ) ) {
			$domain = array_values( $first );
			// Normalize nested arrays
			return $this->normalize_domain_array( $domain );
		}

		return array();
	}

	/**
	 * Extract options (fields/limit/order) from params.
	 *
	 * @param array $params Params.
	 * @return array
	 */
	private function extract_options_from_params( $params ) {
		if ( ! is_array( $params ) ) {
			return array();
		}

		if ( isset( $params[1] ) && is_array( $params[1] ) ) {
			return $params[1];
		}

		if ( isset( $params['options'] ) && is_array( $params['options'] ) ) {
			return $params['options'];
		}

		return array();
	}

	/**
	 * Extract IDs from params (supports [ [ids], ... ]).
	 *
	 * @param array $params Params.
	 * @return array
	 */
	private function extract_ids_from_params( $params ) {
		if ( ! is_array( $params ) ) {
			return array();
		}

		if ( isset( $params[0] ) && is_array( $params[0] ) ) {
			if ( isset( $params[0][0] ) && is_array( $params[0][0] ) ) {
				return array_map( 'absint', $params[0][0] );
			}
			return array_map( 'absint', $params[0] );
		}

		return array();
	}

	/**
	 * Extract vals payload from params.
	 *
	 * @param array $params Params.
	 * @param int   $index Index to read from nested arrays (defaults to first position).
	 * @return array
	 */
	private function extract_vals_from_params( $params, $index = 0 ) {
		if ( ! is_array( $params ) ) {
			return array();
		}

		if ( ! isset( $params[0] ) || ! is_array( $params[0] ) ) {
			return array();
		}

		$first = $params[0];

		// call_method( $model, $method, array( $vals ) )
		if ( $this->is_assoc_array( $first ) ) {
			return $first;
		}

		// Nested: array( array( $ids, $vals ) ) — $params[0][0] is the id list,
		// the same signal extract_ids_from_params() keys off.
		if ( isset( $first[0] ) && is_array( $first[0] ) ) {
			return ( isset( $first[ $index ] ) && is_array( $first[ $index ] ) ) ? $first[ $index ] : array();
		}

		// Flat: array( $ids, $vals ) — $params[0] is the id list itself, so the
		// vals sit at the top level. Reading only inside $params[0] here sent
		// Odoo an empty vals dict, which it accepts and answers `true` to, so
		// the write looked like it succeeded and changed nothing.
		return ( isset( $params[ $index ] ) && is_array( $params[ $index ] ) ) ? $params[ $index ] : array();
	}

	/**
	 * Extract vals_list (array of dictionaries) from params for JSON-2 create method.
	 *
	 * @param array $params Params from create_record call.
	 * @return array Array of dictionaries (vals_list).
	 */
	private function extract_vals_list_from_params( $params ) {
		if ( ! is_array( $params ) || empty( $params ) ) {
			return array();
		}

		// create_record passes array( array( $data ) ), so params[0] = [$data]
		if ( isset( $params[0] ) && is_array( $params[0] ) ) {
			$first = $params[0];
			// If first element is already an array of dictionaries, return it.
			if ( isset( $first[0] ) && is_array( $first[0] ) ) {
				return $first;
			}
			// If first element is a single dictionary, wrap it in an array.
			if ( $this->is_assoc_array( $first ) ) {
				return array( $first );
			}
		}

		return array();
	}

	/**
	 * Run a search query.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $conditions Search conditions.
	 * @param int    $limit Result limit.
	 * @param int    $offset Result offset.
	 * @return array|WP_Error Array of IDs or WP_Error on failure.
	 */
	public function search_records( $model, $conditions = array(), $limit = 0, $offset = 0, $queue = 0 ) {
		$domain = $this->build_domain( $conditions );

		// Log search details for product.template searches
		if ( 'product.template' === $model ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( 'search_records called for model=%s, domain=%s, limit=%d, offset=%d' ),
					$model,
					json_encode( $domain ),
					$limit,
					$offset
				),
				'api'
			);
		}

		$params = array(
			array( $domain ),
		);

		if ( $limit > 0 || $offset > 0 ) {
			$params[] = array(
				'limit'  => absint( $limit ),
				'offset' => absint( $offset ),
			);
		}

		$result = $this->call_method( $model, 'search', $params, $queue );

		if ( is_wp_error( $result ) ) {
			if ( 'product.template' === $model ) {
				$this->logger->error(
					sprintf( erp7sync_log_text( 'search_records failed for %s: %s' ), $model, $result->get_error_message() ),
					'api'
				);
			}
			return $result;
		}

		$result_array = is_array( $result ) ? $result : array();

		// Log results for product.template searches
		if ( 'product.template' === $model ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( 'search_records returned %d IDs for %s: %s' ),
					count( $result_array ),
					$model,
					json_encode( $result_array )
				),
				'api'
			);
		}

		return $result_array;
	}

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
	public function search_read( $model, $conditions = array(), $fields = array(), $limit = 100, $offset = 0, $order = '' ) {
		$domain = $this->build_domain( $conditions );

		$params = array(
			array( $domain ),
			array(
				'fields' => ! empty( $fields ) ? array_values( $fields ) : array(),
				'limit'  => absint( $limit ),
				'offset' => absint( $offset ),
			),
		);

		if ( ! empty( $order ) ) {
			$params[1]['order'] = sanitize_text_field( $order );
		}

		$result = $this->call_method( $model, 'search_read', $params );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Create a record.
	 *
	 * @param string $model Odoo model name.
	 * @param array  $data Record data.
	 * @return int|WP_Error Created record ID or WP_Error on failure.
	 */
	public function create_record( $model, $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return new WP_Error( 'invalid_data', __( 'Data is required to create a record.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$result = $this->call_method( $model, 'create', array( array( $data ) ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Middleware may return { success, queued, job } instead of Odoo's [id] when X-Queue is used.
		if ( is_array( $result ) && ! empty( $result['queued'] ) ) {
			return new WP_Error(
				'middleware_queued',
				__( 'Create was queued by middleware; product sync needs a synchronous record id.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				$result
			);
		}

		// JSON-2 API returns an array of IDs [id1, id2, ...] for create method.
		// Since we're creating a single record, extract the first ID.
		if ( is_array( $result ) && array_key_exists( 0, $result ) && is_numeric( $result[0] ) ) {
			return absint( $result[0] );
		}

		// Unexpected response format.
		return new WP_Error( 'unexpected_response', __( 'Unexpected response format from create method.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
	}

	/**
	 * Update records.
	 *
	 * @param string    $model Odoo model name.
	 * @param int|array $ids Record ID(s).
	 * @param array     $data Update data.
	 * @return array|WP_Error Updated record count or WP_Error on failure.
	 */
	public function update_record( $model, $ids, $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return new WP_Error( 'invalid_data', __( 'Data is required to update a record.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$record_ids = is_array( $ids ) ? array_map( 'absint', $ids ) : array( absint( $ids ) );

		return $this->call_method( $model, 'write', array( array( $record_ids, $data ) ) );
	}

	/**
	 * Write a record, and never send the same write twice.
	 *
	 * The transport no longer replays any write, update_record() above
	 * included, after a timeout or 5xx. This stays the way to say so at the
	 * call site, for a write that ADDS something — `order_line` with (0, 0,
	 * vals) commands appends lines, so sending it again after Odoo had in fact
	 * applied it appends them again.
	 *
	 * A timeout here comes back as an error with the work possibly done. The
	 * caller must re-read Odoo to find out, and must not simply try again.
	 *
	 * @param string    $model Odoo model.
	 * @param int|int[] $ids   Record id(s).
	 * @param array     $data  Values to write.
	 * @return array|bool|WP_Error
	 */
	public function write_record_once( $model, $ids, $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return new WP_Error( 'invalid_data', __( 'Data is required to update a record.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$record_ids = is_array( $ids ) ? array_map( 'absint', $ids ) : array( absint( $ids ) );

		// Straight to the transport, so that call_method() keeps the signature
		// every subclass and test double already overrides. Only the replay
		// behaviour differs from update_record() above.
		$payload = $this->prepare_json2_payload( 'write', array( array( $record_ids, $data ) ), array() );

		return $this->json2_request( $model, 'write', $payload, 0, 0, '', false );
	}

	/**
	 * Delete records.
	 *
	 * @param string    $model Odoo model name.
	 * @param int|array $ids Record ID(s).
	 * @return array|WP_Error Deleted record count or WP_Error on failure.
	 */
	public function delete_record( $model, $ids ) {
		$record_ids = is_array( $ids ) ? array_map( 'absint', $ids ) : array( absint( $ids ) );

		return $this->call_method( $model, 'unlink', array( array( $record_ids ) ) );
	}

	/**
	 * Get sale order IDs for import (same flow as product import: uses search_records).
	 *
	 * @param array $conditions Search conditions (e.g. [ ['state', 'in', ['cancel','done','draft','sale','sent']] ]).
	 * @param int   $limit      Max number of IDs to return.
	 * @param int   $offset     Pagination offset.
	 * @return array|WP_Error Array of order IDs or WP_Error on failure.
	 */
	public function get_sale_order_ids_for_import( $conditions = array(), $limit = 50, $offset = 0 ) {
		if ( empty( $conditions ) ) {
			$conditions = array( array( 'state', 'in', array( 'cancel', 'done', 'draft', 'sale', 'sent' ) ) );
		}
		$limit  = (int) $limit;
		$offset = (int) $offset;
		// Support $limit=0 as "fetch all IDs in one call" (no pagination).
		$result = $this->search_records( 'sale.order', $conditions, $limit > 0 ? absint( $limit ) : 0, $limit > 0 ? absint( $offset ) : 0 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return is_array( $result ) ? array_map( 'absint', array_filter( $result ) ) : array();
	}

	/**
	 * The fields the product import reads for each template.
	 *
	 * Single source of truth so prefetch_templates() asks for exactly what the
	 * per-product path needs; a prefetched row missing any of them is rejected
	 * and re-read live, which would silently undo the batching.
	 *
	 * @return array
	 */
	public function get_product_import_template_fields() {
		$fields = array(
			'id',
			'name',
			'default_code',
			'barcode',
			'list_price',
			'standard_price',
			'type',
			'categ_id',
			'description',
			'description_sale',
			'active',
			'product_variant_count',
			'product_variant_ids',
			'attribute_line_ids',
		);

		$erp7sync_tag_field = $this->product_import_tag_field();
		if ( '' !== $erp7sync_tag_field ) {
			$fields[] = $erp7sync_tag_field;
		}

		// The importer judges the ready field again per product, from this read.
		$erp7sync_ready_field = $this->product_import_ready_field();
		if ( '' !== $erp7sync_ready_field && ! in_array( $erp7sync_ready_field, $fields, true ) ) {
			$fields[] = $erp7sync_ready_field;
		}

		return $fields;
	}

	/**
	 * The Odoo tag field a product import must read, or '' for none.
	 *
	 * Only when tags are needed — to import them, or to refuse a product for
	 * carrying one. The per-product guard reads them from the payload, so
	 * without the field a callback would have nothing to judge. Reading a field
	 * this Odoo does not have fails the whole read, and product.tag arrived in
	 * Odoo 17.
	 *
	 * @return string
	 */
	public function product_import_tag_field() {
		$wants = function_exists( 'erp7sync_product_tag_sync_enabled' )
			&& ( erp7sync_product_tag_sync_enabled( 'import' ) || ! empty( erp7sync_product_excluded_tags( 'import' ) ) );
		if ( ! $wants || ! function_exists( 'erp7sync_odoo_supports_product_tags' ) || ! erp7sync_odoo_supports_product_tags() ) {
			return '';
		}
		return erp7sync_odoo_product_tag_field();
	}

	/**
	 * The store's "ready for the website" field a product import must read, or ''.
	 *
	 * @return string
	 */
	public function product_import_ready_field() {
		return function_exists( 'erp7sync_product_import_ready_field_to_read' ) ? erp7sync_product_import_ready_field_to_read() : '';
	}

	/**
	 * Company context for a batch prefetch, matching the per-product read.
	 *
	 * @return array
	 */
	public function get_import_call_options() {
		$context = $this->get_company_context_for_read();
		return empty( $context ) ? array() : array( 'context' => $context );
	}

	/**
	 * Templates fetched ahead of a bulk import, keyed by template id.
	 *
	 * Empty unless prefetch_templates() has been called for the batch in hand.
	 *
	 * @var array<int,array>
	 */
	protected $erp7sync_template_prefetch = array();

	/**
	 * Image blobs fetched ahead of a bulk import, keyed by template id.
	 *
	 * Held apart from the main record because images are read separately (older
	 * Odoo instances have no image_* fields, and a failed image read must not
	 * fail the import).
	 *
	 * @var array<int,string>
	 */
	protected $erp7sync_image_prefetch = array();

	/**
	 * Main images for the image step, read a few products per Odoo call.
	 *
	 * The step used to read each product's image with its own call, and those
	 * calls queue behind the connector's per-Odoo request rate — on a catalogue
	 * with photos that was most of the step's time. plan_featured_image_reads()
	 * groups the batch by count and by the byte size Odoo reports for each image;
	 * read_planned_featured_image() fetches a group when its first product comes
	 * up and hands the rows out one by one, so memory holds one group at a time.
	 *
	 * @var array
	 */
	protected $erp7sync_featured_plan = array();

	/** @var array<int,int[]> Group index => template IDs. */
	protected $erp7sync_featured_chunks = array();

	/** @var array<int,array> Template ID => row read for the current group. */
	protected $erp7sync_featured_rows = array();

	/** @var array<int,bool> Template ID => whether its main image has to be fetched. */
	protected $erp7sync_featured_needed = array();

	/** @var array<int,int> Template ID => size of its main image in bytes, from the checksum lookup. */
	protected $erp7sync_image_sizes = array();

	/** @var array<string,int>|null Lowercase Odoo product.tag name => id, read once per request. */
	protected $erp7sync_tag_map = null;

	/** @var array<string,bool> Lowercase tag names Odoo would not create and that the re-read did not find. */
	protected $erp7sync_tag_failed = array();

	/**
	 * Odoo sales taxes read for find_odoo_tax_by_rate(), once per request.
	 *
	 * @var array<string, array|WP_Error>
	 */
	protected $erp7sync_sale_tax_rows = array();

	/** @var array<int,string> Template ID => Odoo attachment checksum of the original image. */
	protected $erp7sync_odoo_image_checksums = array();

	/** @var array<int,array> Template ID => its extra images in Odoo, main image left out, read for a whole batch. */
	protected $erp7sync_gallery_listing = array();

	/**
	 * Variants fetched ahead of a bulk import, keyed by product.product id.
	 *
	 * @var array<int,array>
	 */
	protected $erp7sync_variant_prefetch = array();

	/**
	 * The fields the import reads for each variant.
	 *
	 * Mirrors the list built inline in import_product_via_callmethod so a batch
	 * prefetch asks for exactly the same thing; a cached row missing any of
	 * them is rejected and re-read live.
	 *
	 * @param array $warehouses Warehouse ids; when empty the quantity fields
	 *                          come from product.product directly.
	 * @return array
	 */
	public function get_product_import_variant_fields( $warehouses = array() ) {
		$fields = array(
			'id',
			'name',
			'default_code',
			'barcode',
			'list_price',
			'lst_price',
			'price_extra',
			'standard_price',
			'active',
			'product_template_attribute_value_ids',
		);
		if ( empty( $warehouses ) ) {
			$fields[] = 'qty_available';
			$fields[] = 'virtual_available';
		}
		return $fields;
	}

	/**
	 * Read every variant of an already-prefetched batch in one call.
	 *
	 * The template prefetch has product_variant_ids for the whole batch, so the
	 * variants can be fetched together rather than one call per template —
	 * which, after the template reads were batched, was the largest remaining
	 * cost of an import (80 of 85 calls on a 40-template run).
	 *
	 * @param array $fields       Variant fields to read.
	 * @param array $call_options Context options.
	 * @return int Number of variants prefetched.
	 */
	public function prefetch_variants_for_batch( array $fields = array(), $call_options = array() ) {
		$ids = array();
		foreach ( $this->erp7sync_template_prefetch as $row ) {
			if ( empty( $row['product_variant_ids'] ) || ! is_array( $row['product_variant_ids'] ) ) {
				continue;
			}
			foreach ( $row['product_variant_ids'] as $vid ) {
				$vid = absint( is_array( $vid ) ? ( $vid[0] ?? 0 ) : $vid );
				if ( $vid > 0 ) {
					$ids[ $vid ] = true;
				}
			}
		}
		$ids = array_keys( $ids );
		// Variants already held from an earlier pass do not need re-reading.
		$ids = array_values( array_filter( $ids, function ( $id ) {
			return ! isset( $this->erp7sync_variant_prefetch[ $id ] );
		} ) );
		if ( count( $ids ) < 2 ) {
			return 0;
		}
		if ( empty( $fields ) ) {
			$fields = $this->get_product_import_variant_fields();
		}

		$stored = 0;
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$rows = $this->call_method(
				'product.product',
				'read',
				array( $chunk, array( 'fields' => array_values( array_unique( $fields ) ) ) ),
				$call_options,
				0
			);
			if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Variant prefetch failed for %d ids; falling back to per-template reads.' ), count( $chunk ) ),
					'api'
				);
				continue;
			}
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && isset( $row['id'] ) ) {
					$this->erp7sync_variant_prefetch[ absint( $row['id'] ) ] = $row;
					++$stored;
				}
			}
		}
		if ( $stored > 0 ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Variant prefetch: %d variants for the batch.' ), $stored ), 'api' );
		}
		return $stored;
	}

	/**
	 * Prefetched variant rows for these ids, or null when the batch cannot
	 * satisfy all of them with all the fields asked for.
	 *
	 * All-or-nothing on purpose: a partial answer would mean merging cached and
	 * live rows, and the live read is cheap enough that correctness wins.
	 * Rows are NOT consumed — a variant can belong to more than one read.
	 *
	 * @param array $ids    Variant ids.
	 * @param array $fields Fields the caller needs.
	 * @return array|null
	 */
	protected function take_prefetched_variants( array $ids, array $fields = array() ) {
		if ( empty( $ids ) || empty( $this->erp7sync_variant_prefetch ) ) {
			return null;
		}
		$out = array();
		foreach ( $ids as $id ) {
			$id = absint( $id );
			if ( ! isset( $this->erp7sync_variant_prefetch[ $id ] ) ) {
				return null;
			}
			$row = $this->erp7sync_variant_prefetch[ $id ];
			foreach ( $fields as $field ) {
				if ( 'id' !== $field && ! array_key_exists( $field, $row ) ) {
					return null;
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Fetch a whole batch of templates in two calls instead of two per product.
	 *
	 * A bulk import previously cost 2N round trips: one read for the record and
	 * one for its image, per product, strictly in sequence. Each of those pays a
	 * fresh TLS handshake because WordPress opens a new connection per request,
	 * so on a live store 66 calls took 36 seconds while Odoo itself accounted
	 * for about 12 of them. Odoo is happy to read many ids at once, so the same
	 * work is two calls for the entire batch.
	 *
	 * Best-effort by design: anything not prefetched (a failed call, an id the
	 * batch missed) simply falls through to the original per-product read, so a
	 * prefetch failure costs speed and never correctness.
	 *
	 * @param array $template_ids  Odoo product.template ids.
	 * @param array $fields        Fields to read for each template.
	 * @param bool  $include_images Also fetch image_1920 for the batch.
	 * @param array $call_options  Context options (company, etc.) to pass through.
	 * @return int Number of templates successfully prefetched.
	 */
	public function prefetch_templates( array $template_ids, array $fields = array(), $include_images = true, $call_options = array() ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) );

		// Anything still sitting in the cache from an earlier pass does not need
		// fetching again. This matters in the real import flow, not the tests:
		// a batch cut short by the time budget is saved with its remainder, and
		// the next request prefetches that remainder — which is still held here,
		// unconsumed. Without this filter those templates were read from Odoo
		// once per resumed pass.
		$ids = array_values( array_filter( $ids, function ( $id ) {
			return ! isset( $this->erp7sync_template_prefetch[ $id ] );
		} ) );

		if ( empty( $ids ) ) {
			return 0;
		}

		$read_options = array();
		if ( ! empty( $fields ) ) {
			$read_options['fields'] = array_values( array_unique( $fields ) );
		}

		$rows = $this->call_method(
			'product.template',
			'read',
			array( $ids, $read_options ),
			$call_options,
			0
		);
		if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
			$this->logger->warning(
				sprintf(
					erp7sync_log_text( 'Template prefetch failed for %d ids (%s); falling back to per-product reads.' ),
					count( $ids ),
					is_wp_error( $rows ) ? $rows->get_error_message() : 'unexpected response'
				),
				'api'
			);
			return 0;
		}

		$stored = 0;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$this->erp7sync_template_prefetch[ absint( $row['id'] ) ] = $row;
				++$stored;
			}
		}

		if ( $include_images && $stored > 0 ) {
			$image_field = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';
			$images = $this->call_method(
				'product.template',
				'read',
				array( $ids, array( 'fields' => array( $image_field ) ) ),
				$call_options,
				0
			);
			if ( ! is_wp_error( $images ) && is_array( $images ) ) {
				foreach ( $images as $row ) {
					if ( is_array( $row ) && isset( $row['id'] ) ) {
						$blob = function_exists( 'erp7sync_odoo_row_image_base64' ) ? erp7sync_odoo_row_image_base64( $row ) : ( isset( $row['image_1920'] ) ? erp7sync_odoo_binary_base64( $row['image_1920'] ) : '' );
						if ( '' !== $blob ) {
							$this->erp7sync_image_prefetch[ absint( $row['id'] ) ] = $blob;
						}
					}
				}
			}
			// An image failure is not an import failure: the per-product path
			// will try again for anything missing here.
		}

		$this->logger->info(
			sprintf( erp7sync_log_text( 'Template prefetch: %d of %d templates in 2 calls instead of %d.' ), $stored, count( $ids ), count( $ids ) * ( $include_images ? 2 : 1 ) ),
			'api'
		);
		return $stored;
	}

	/**
	 * Drop the prefetch caches. Call when a batch finishes so a long-running
	 * process does not hold a whole catalogue in memory.
	 *
	 * @return void
	 */
	public function clear_template_prefetch() {
		$this->erp7sync_template_prefetch = array();
		$this->erp7sync_image_prefetch = array();
		$this->erp7sync_variant_prefetch = array();
	}

	/**
	 * A prefetched template record, or null when the batch did not include it.
	 *
	 * Consumed once: a record handed out here is removed, so memory falls as the
	 * batch is processed and a re-import within the same run re-reads live.
	 *
	 * @param int   $template_id Template id.
	 * @param array $fields      Fields the caller needs; a cached row missing any
	 *                           of them is rejected so the caller reads live.
	 * @return array|null
	 */
	protected function take_prefetched_template( $template_id, array $fields = array() ) {
		$template_id = absint( $template_id );
		if ( ! isset( $this->erp7sync_template_prefetch[ $template_id ] ) ) {
			return null;
		}
		$row = $this->erp7sync_template_prefetch[ $template_id ];
		foreach ( $fields as $field ) {
			if ( 'id' !== $field && ! array_key_exists( $field, $row ) ) {
				return null;
			}
		}
		unset( $this->erp7sync_template_prefetch[ $template_id ] );
		return $row;
	}

	/**
	 * Whether this template is in the prefetch cache, without consuming it.
	 *
	 * Used to skip the "is this id really a template?" probe: holding the
	 * record already answers that question.
	 *
	 * @param int $template_id Template id.
	 * @return bool
	 */
	protected function has_prefetched_template( $template_id ) {
		return isset( $this->erp7sync_template_prefetch[ absint( $template_id ) ] );
	}

	/**
	 * A prefetched image blob, or null. Consumed like the template record.
	 *
	 * @param int $template_id Template id.
	 * @return string|null
	 */
	protected function take_prefetched_image( $template_id ) {
		$template_id = absint( $template_id );
		if ( ! array_key_exists( $template_id, $this->erp7sync_image_prefetch ) ) {
			return null;
		}
		$blob = $this->erp7sync_image_prefetch[ $template_id ];
		unset( $this->erp7sync_image_prefetch[ $template_id ] );
		return $blob;
	}

	/**
	 * Whether any local product is already linked to this Odoo template.
	 *
	 * Checks both link keys the plugin has ever written (product import uses
	 * _odoo_product_id, order import _erp7sync_product_id). get_posts, not
	 * wc_get_products: the latter silently drops raw meta_query.
	 *
	 * @param int $template_id Odoo product.template id.
	 * @return bool
	 */
	protected function template_already_imported( $template_id ) {
		$template_id = absint( $template_id );
		if ( $template_id <= 0 ) {
			return false;
		}
		$found = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					array(
						'key'   => '_odoo_product_id',
						'value' => (string) $template_id,
					),
					array(
						'key'   => '_erp7sync_product_id',
						'value' => (string) $template_id,
					),
				),
			)
		);
		return ! empty( $found );
	}

	/**
	 * The carrier a new Odoo order ships with, as sale.order values.
	 *
	 * Empty when the order's shipping method is not mapped to a carrier, so
	 * the order is created as it always was.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	protected function order_carrier_vals( $order ) {
		$carrier = function_exists( 'erp7sync_order_shipping_carrier_id' ) ? erp7sync_order_shipping_carrier_id( $order ) : 0;
		if ( $carrier <= 0 || ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			return array();
		}
		// Only a carrier Odoo still lists. Odoo refuses the whole order over a
		// carrier it cannot find, and a mapping can outlive its carrier.
		$known = ERP7Sync_Cache_Manager::get_data( 'shipping_carriers' );
		foreach ( is_array( $known ) ? $known : array() as $item ) {
			if ( isset( $item['id'] ) && absint( $item['id'] ) === $carrier ) {
				return array( 'carrier_id' => $carrier );
			}
		}
		$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: shipping carrier %2$d is not among the Odoo carriers; the order is sent without one. Refresh the carrier list under Health → Cache, or map the shipping method again.' ), $order->get_id(), $carrier ), 'order' );
		return array();
	}

	/**
	 * The warehouse a new Odoo order ships from, as sale.order values.
	 *
	 * Empty when none is chosen, so Odoo picks as it always has. Only a
	 * warehouse in the cached Odoo list, and in the store's company when it is
	 * held to one: Odoo refuses the whole order over a warehouse of another
	 * company, and the choice can outlive a change of company.
	 *
	 * @param array    $settings Unified settings.
	 * @param WC_Order $order    Order, for the log.
	 * @return array
	 */
	protected function order_warehouse_vals( $settings, $order ) {
		$warehouse = absint( $settings['order_ship_warehouse'] ?? 0 );
		if ( $warehouse <= 0 || ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			return array();
		}
		$company = 0;
		if ( class_exists( 'ERP7Sync_Company_Helper' ) && 1 == get_option( '_erp7sync_is_multi_company' ) ) {
			$company = absint( ERP7Sync_Company_Helper::get_current_company_id() );
		}
		$known = ERP7Sync_Cache_Manager::get_data( 'warehouses' );
		foreach ( is_array( $known ) ? $known : array() as $item ) {
			if ( ! isset( $item['id'] ) || absint( $item['id'] ) !== $warehouse ) {
				continue;
			}
			$owner = isset( $item['company']['id'] ) ? absint( $item['company']['id'] ) : 0;
			if ( $company && $owner && $owner !== $company ) {
				break;
			}
			return array( 'warehouse_id' => $warehouse );
		}
		$this->logger->warning( sprintf( erp7sync_log_text( 'Order %1$d: warehouse %2$d is not among the Odoo warehouses of the store\'s company; Odoo picks the warehouse. Choose it again under Orders, or refresh the warehouse list under Health → Cache.' ), $order->get_id(), $warehouse ), 'order' );
		return array();
	}

	/**
	 * The sales team a new Odoo order goes to, as sale.order values.
	 *
	 * Empty when none is chosen, so Odoo picks its default as it always has.
	 * The setting holds the team's id; an older store may hold a typed name,
	 * which was never a team id and is not sent.
	 *
	 * @param array $settings Unified settings.
	 * @return array
	 */
	protected function order_sales_team_vals( $settings ) {
		$team = isset( $settings['order_sales_team'] ) ? trim( (string) $settings['order_sales_team'] ) : '';
		if ( '' === $team || ! ctype_digit( $team ) || 0 === absint( $team ) ) {
			return array();
		}
		return array( 'team_id' => absint( $team ) );
	}

	/**
	 * Look for a sale order this WooCommerce order already created in Odoo.
	 *
	 * Exports stamp origin with 'Woo #<order id>' (see prepare_order_data), so
	 * that field is the durable link when the local sync meta is missing. Only
	 * non-cancelled orders count: a cancelled Odoo order is not a duplicate to
	 * adopt, and re-exporting over it is the intended behaviour.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @param string $client_ref The order's client_order_ref as the connector path stamps it (optional).
	 * @return int Odoo sale.order ID, or 0 when none found or the lookup failed.
	 */
	protected function find_existing_odoo_order_by_origin( $order_id, $client_ref = '' ) {
		// origin is this path's stamp. client_order_ref is the connector path's:
		// an order created there before it also wrote origin carries only that,
		// and a check blind to it let one WooCommerce order become two Odoo
		// orders. Asked one after the other, stopping at the first match.
		$lookups = array( array( 'origin', '=', 'Woo #' . absint( $order_id ) ) );
		if ( '' !== (string) $client_ref ) {
			$lookups[] = array( 'client_order_ref', '=', (string) $client_ref );
		}
		foreach ( $lookups as $lookup ) {
			$result = $this->search_records(
				'sale.order',
				array(
					$lookup,
					array( 'state', '!=', 'cancel' ),
				),
				1
			);
			if ( is_wp_error( $result ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Pre-create duplicate check failed (%s); proceeding with create.' ), $order_id, $result->get_error_message() ), 'order' );
				return 0;
			}
			if ( is_array( $result ) && ! empty( $result[0] ) ) {
				return absint( $result[0] );
			}
		}
		return 0;
	}


	/**
	 * Add the lines an exported order has in WooCommerce but not in Odoo.
	 *
	 * The export cannot do this. Once an order carries an Odoo id, sync_order()
	 * only refreshes its contacts and tax, and the connector adopts an order
	 * that already has lines and stops — both deliberately, so that re-exporting
	 * cannot duplicate an order. The cost is that a line dropped during the
	 * first export (a zero quantity, a product that had been deleted from
	 * WooCommerce and could not be found in Odoo) stays missing for good, and
	 * the merchant's only recourse was to type it into Odoo by hand.
	 *
	 * This adds the shortfall and nothing else. It never edits and never
	 * removes a line already in Odoo, so a line that has been invoiced or
	 * delivered cannot be rewritten from here, and a second click adds nothing.
	 *
	 * A line is priced as its siblings were: price_unit before any coupon, with
	 * the coupon either on a line of its own or in this line's Disc.% field,
	 * whichever the store's discount setting chose for this order. Taxes follow
	 * the line's own mapping, then the store's default tax, then Odoo's product
	 * default — the same ladder the export walks.
	 *
	 * @param WC_Order $order         WooCommerce order.
	 * @param int      $odoo_order_id Odoo sale.order id.
	 * @return array|WP_Error {added:int, skipped:string[], sale_order:string} or WP_Error.
	 */
	public function add_missing_lines_to_odoo_order( $order, $odoo_order_id ) {
		$odoo_order_id = absint( $odoo_order_id );
		if ( ! is_a( $order, 'WC_Order' ) || $odoo_order_id <= 0 ) {
			return new WP_Error( 'erp7sync_no_order', __( 'This order is not linked to a sale order in Odoo yet.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// What state is the sale order in? Asked before anything is built, so a
		// cancelled or locked order costs one read and a clear answer.
		$header = $this->call_method( 'sale.order', 'read', array( array( $odoo_order_id ), array( 'state', 'name' ) ) );
		if ( is_wp_error( $header ) ) {
			return $header;
		}
		$header_row = ( is_array( $header ) && isset( $header[0] ) && is_array( $header[0] ) ) ? $header[0] : array();
		$odoo_state = isset( $header_row['state'] ) ? (string) $header_row['state'] : '';
		$sale_order = isset( $header_row['name'] ) ? (string) $header_row['name'] : (string) $odoo_order_id;

		$blocked = erp7sync_odoo_order_update_blocked_reason( $odoo_state );
		if ( '' !== $blocked ) {
			return new WP_Error(
				'erp7sync_order_not_updatable',
				/* translators: 1: Odoo sale order name, 2: why it cannot be changed. */
				sprintf( __( 'Nothing was changed: %1$s cannot be updated because %2$s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $sale_order, $blocked )
			);
		}

		// The lines WooCommerce has, built by the export's own builder so that
		// prices, quantities and per-line VAT are decided exactly once.
		try {
			$payload = $this->prepare_order_data( $order );
		} catch ( Exception $e ) {
			return new WP_Error( 'erp7sync_prepare_failed', $e->getMessage() );
		}
		$wc_lines = ( isset( $payload['line_items'] ) && is_array( $payload['line_items'] ) ) ? $payload['line_items'] : array();
		if ( empty( $wc_lines ) ) {
			return new WP_Error( 'erp7sync_no_lines', __( 'This order has no product lines to send.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// A line the store has never synced carries no Odoo product id; the
		// export leaves it at 0 for the connector to resolve. Resolve it here by
		// SKU, because an unresolved line cannot be compared against Odoo's and
		// would be added blind on every click.
		foreach ( $wc_lines as $key => $wc_line ) {
			if ( absint( $wc_line['product_id'] ?? 0 ) > 0 ) {
				continue;
			}
			$sku = trim( (string) ( $wc_line['sku'] ?? '' ) );
			if ( '' === $sku ) {
				continue;
			}
			$found = $this->find_product_in_odoo_by_sku( $sku );
			if ( ! is_wp_error( $found ) && absint( $found ) > 0 ) {
				$wc_lines[ $key ]['product_id'] = absint( $found );
			}
		}

		$odoo_lines = $this->search_then_read(
			'sale.order.line',
			array( array( 'order_id', '=', $odoo_order_id ) ),
			array( 'id', 'product_id' )
		);
		if ( is_wp_error( $odoo_lines ) ) {
			return $odoo_lines;
		}

		$diff    = erp7sync_missing_odoo_order_lines( $wc_lines, is_array( $odoo_lines ) ? $odoo_lines : array() );
		$skipped = array();
		foreach ( $diff['unknown'] as $key ) {
			$skipped[] = sprintf(
				/* translators: %s: order line name. */
				__( '"%s" was left alone: it has no Odoo product yet, so it cannot be told apart from a line Odoo may already hold. Sync the product first.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				(string) ( $wc_lines[ $key ]['name'] ?? '' )
			);
		}

		if ( empty( $diff['missing'] ) ) {
			return array(
				'added'      => 0,
				'skipped'    => $skipped,
				'sale_order' => $sale_order,
			);
		}

		$erp7sync_settings = $this->get_unified_settings();
		$discount_as_line  = erp7sync_order_discount_as_own_line( $erp7sync_settings );
		$tax_field         = $this->get_tax_field_name_for_sale_order_line();
		$default_tax_id    = absint( $erp7sync_settings['default_tax'] ?? 0 );
		$commands          = array();
		$added             = array();

		foreach ( $diff['missing'] as $key ) {
			$wc_line  = $wc_lines[ $key ];
			$quantity = max( 1, absint( $wc_line['quantity'] ?? 1 ) );
			// Before any coupon: what every product line of this order carries.
			$unit_price = (float) ( $wc_line['price_before_discount'] ?? $wc_line['price'] ?? 0 );
			$paid_price = (float) ( $wc_line['price'] ?? $unit_price );

			$vals = array(
				'product_id'      => absint( $wc_line['product_id'] ),
				'name'            => (string) ( $wc_line['name'] ?? '' ),
				'product_uom_qty' => $quantity,
				'price_unit'      => $unit_price,
			);

			// With no discount line on this order the coupon belongs on the line,
			// as the export puts it there. Both at once would take it off twice.
			if ( ! $discount_as_line && $unit_price > 0 && $paid_price < $unit_price ) {
				$vals['discount'] = round( ( ( $unit_price - $paid_price ) / $unit_price ) * 100, 4 );
			}

			$mapped_tax_ids = array();
			if ( isset( $wc_line['odoo_tax_ids'] ) && is_array( $wc_line['odoo_tax_ids'] ) ) {
				$mapped_tax_ids = array_values( array_filter( array_map( 'absint', $wc_line['odoo_tax_ids'] ) ) );
			}
			if ( empty( $mapped_tax_ids ) && $default_tax_id > 0 ) {
				$mapped_tax_ids = array( $default_tax_id );
			}
			if ( ! empty( $mapped_tax_ids ) && $tax_field ) {
				$vals[ $tax_field ] = array( array( 6, 0, $mapped_tax_ids ) );
			}

			$commands[] = array( 0, 0, $vals );
			$added[]    = (string) $vals['name'];
		}

		// One write, and never replayed. (0, 0, vals) APPENDS to order_line, so
		// a retry after a timeout Odoo had already applied would append the same
		// lines a second time. write_record_once() returns the error instead and
		// leaves the re-reading to whoever clicked.
		$write = $this->write_record_once( 'sale.order', $odoo_order_id, array( 'order_line' => $commands ) );
		if ( is_wp_error( $write ) ) {
			$this->logger->error(
				sprintf(
					erp7sync_log_text( 'Order %1$d: could not add %2$d missing line(s) to %3$s: %4$s' ),
					$order->get_id(),
					count( $commands ),
					$sale_order,
					$write->get_error_message()
				),
				'order'
			);
			return $write;
		}

		$this->logger->success(
			sprintf(
				erp7sync_log_text( 'Order #%1$s: added %2$d missing line(s) to Odoo sale order %3$s (%4$s).' ),
				$order->get_order_number(),
				count( $commands ),
				$sale_order,
				implode( ', ', $added )
			),
			'order'
		);

		return array(
			'added'      => count( $commands ),
			'skipped'    => $skipped,
			'sale_order' => $sale_order,
		);
	}

	/**
	 * Ask the connector to drop this store's queued work of the given kinds.
	 *
	 * Stop used to clear only this site's queue. Batches already handed to the
	 * connector stayed in its queue and ran to their last record, so a stopped
	 * export went on creating products and stock in Odoo for minutes. The
	 * connector removes the batches it has not started and ends a running one
	 * before its next record.
	 *
	 * One request with the token this site already holds, not
	 * middleware_request(): that signs in again, or registers the site, when the
	 * token is missing or refused, and a Stop button must not. Without a usable
	 * token this site has handed the connector nothing recently. The wait is
	 * short: an older connector answers 404, an unreachable one times out, and
	 * neither may hold the Stop button.
	 *
	 * @param string[] $groups Kinds of work: product_export, inventory,
	 *                         order_export, customer_export, product_import,
	 *                         order_import.
	 * @return int|WP_Error Batches the connector removed.
	 */
	public function cancel_connector_work( array $groups ) {
		$groups = array_values( array_unique( array_filter( array_map( 'strval', $groups ), 'strlen' ) ) );
		if ( empty( $groups ) ) {
			return 0;
		}
		if ( empty( $this->token ) ) {
			$this->token = get_option( 'erp7sync_api_token', '' );
		}
		$api_url = $this->get_middleware_api_url();
		if ( empty( $this->token ) || $this->is_token_expired( $this->token ) || empty( $api_url ) ) {
			return 0;
		}

		$response = wp_remote_request(
			$api_url . '/queue/cancel',
			array(
				'method'  => 'POST',
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $this->token,
				),
				'timeout' => 10,
				'body'    => erp7sync_json_encode( array( 'groups' => $groups ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 400 ) {
			$message = is_array( $body ) && ! empty( $body['message'] ) ? (string) $body['message'] : __( 'API request failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			return new WP_Error( 'api_error', $message, array( 'status' => $status ) );
		}
		return is_array( $body ) && isset( $body['removed'] ) ? (int) $body['removed'] : 0;
	}

	/**
	 * Call a middleware REST endpoint directly (non-callmethod).
	 *
	 * @param string $method  HTTP method.
	 * @param string $endpoint Endpoint path starting with /.
	 * @param array  $data    Body data.
	 * @param int    $queue   1 to add X-Queue header.
	 * @return array|WP_Error
	 */
	protected function middleware_request( $method, $endpoint, $data = array(), $queue = 0, $retry_count = 0 ) {
		// Ensure token.
		if ( empty( $this->token ) ) {
			$this->token = get_option( 'erp7sync_api_token', '' );
		}
		if ( empty( $this->token ) || $this->is_token_expired( $this->token ) ) {
			if ( $this->is_token_expired( $this->token ) ) {
				$this->token = '';
				delete_option( 'erp7sync_api_token' );
			}
			$auth_result = $this->authenticate();
			if ( is_wp_error( $auth_result ) ) {
				return $auth_result;
			}
			if ( empty( $this->token ) ) {
				$this->token = get_option( 'erp7sync_api_token', '' );
			}
		}
		if ( empty( $this->token ) ) {
			return new WP_Error( 'no_token', __( 'Authentication token is missing', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$api_url = $this->get_middleware_api_url();
		if ( empty( $api_url ) ) {
			return new WP_Error( 'missing_api_url', __( 'API URL (Connector) is required.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$url     = $api_url . $endpoint;
		$version = $this->get_odoo_server_version_formatted();
		$headers = array(
			'Content-Type'          => 'application/json',
			'Authorization'         => 'Bearer ' . $this->token,
			'X-Odoo-Server-Version' => $version,
		);
		if ( $queue == 1 ) {
			$headers['X-Queue'] = '1';
		}
		if ( ! empty( $this->intent_headers ) ) {
			$headers = array_merge( $headers, $this->intent_headers );
		}

		$args = array(
			'method'  => strtoupper( $method ),
			'headers' => $headers,
			'timeout' => 60,
		);
		if ( ! empty( $data ) && is_array( $data ) ) {
			$args['body'] = erp7sync_json_encode( $data );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		// A token that expired mid-run is not a failure of this order.
		//
		// json2_request has always re-authenticated on 401; this path did not, so
		// once the JWT aged out every remaining order came back "Your token has
		// expired. Please login again" and was recorded as permanently FAILED —
		// 789 queued orders can outlive a token easily, and the message is not one
		// the transient classifier recognises, so none of them were retried.
		//
		// Bounded at one re-auth: if a fresh token is refused as well, the problem
		// is the credentials, and retrying would only spin.
		if ( 401 === $status_code && $retry_count < 1 ) {
			$this->logger->info( erp7sync_log_text( 'The connector asked this site to sign in again; retrying once.' ), 'api' );
			$this->token = '';
			delete_option( 'erp7sync_api_token' );
			return $this->middleware_request( $method, $endpoint, $data, $queue, $retry_count + 1 );
		}

		if ( $status_code >= 400 ) {
			$message = ( is_array( $body ) && isset( $body['message'] ) ) ? $body['message'] : __( 'API request failed', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			$error_code = ( is_array( $body ) && ! empty( $body['code'] ) ) ? (string) $body['code'] : 'api_error';
			if ( 'api_error' === $error_code && is_array( $body ) && ! empty( $body['error'] ) && is_string( $body['error'] ) ) {
				$error_code = sanitize_key( $body['error'] );
			}
			if ( function_exists( 'erp7sync_is_service_quota_error' ) && erp7sync_is_service_quota_error( $body ) ) {
				$error_code = 'quota_exceeded';
				if ( function_exists( 'erp7sync_service_quota_exceeded_message' ) ) {
					$erp7sync_quota_bucket = is_array( $body ) && ! empty( $body['bucket'] ) ? (string) $body['bucket'] : 'orders';
					$message = wp_strip_all_tags( erp7sync_service_quota_exceeded_message( $erp7sync_quota_bucket ) );
				}
				if ( function_exists( 'erp7sync_flush_usage_cache' ) ) {
					erp7sync_flush_usage_cache();
				}
			}
			return new WP_Error(
				$error_code,
				$message,
				array(
					'status' => $status_code,
					'code'   => $error_code,
					'body'   => is_array( $body ) ? $body : array(),
				)
			);
		}

		return is_array( $body ) ? $body : array( 'success' => true, 'data' => $body );
	}

	/**
	 * Get company context for read operations (multi-company support).
	 *
	 * @return array Company context array or empty array if not needed.
	 */
	protected function get_company_context_for_read() {
		$context = array();

		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company', 0 );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$context['company_id'] = (int) $company_id;
					$this->logger->debug(
						sprintf( 'Using company context for read operations: company_id=%d', $company_id ),
						'api'
					);
				} else {
					$this->logger->warning(
						erp7sync_log_text( 'Multi-company is enabled but no company ID is configured. Product SKUs may be missing.' ),
						'api'
					);
				}
			}
		}

		return $context;
	}

	/**
	 * The company filter a configuration lookup should use.
	 *
	 * A branch company in Odoo owns its warehouse but shares its parent's
	 * accounting: the journals, taxes and fiscal positions belong to the
	 * company above it and are the branch's to use. Asking for company_id =
	 * the selected company exactly found the branch's warehouse and left every
	 * accounting dropdown empty, with nothing on screen saying why.
	 *
	 * So the filter accepts the selected company, every company above it, and
	 * records belonging to no company at all — Odoo shares those with
	 * everybody, and the old filter dropped them too, hiding a shared
	 * pricelist or sales team from any store that had selected a company.
	 *
	 * Written as one `in` rather than an `or` on purpose: build_domain() drops
	 * anything that is not a condition, so a bare '|' in the list would vanish
	 * and leave an AND domain that matches nothing.
	 *
	 * @param int|string $company_id Selected company id.
	 * @return array Condition for build_domain().
	 */
	protected function company_lookup_condition( $company_id ) {
		$company_id = absint( $company_id );
		$ids        = ERP7Sync_Company_Helper::company_and_ancestor_ids( $company_id, $this->company_parent_map() );

		if ( empty( $ids ) ) {
			$ids = array( $company_id );
		}

		// Odoo reads false in an `in` list as "and the ones with no company".
		$ids[] = false;

		return array( 'company_id', 'in', $ids );
	}

	/**
	 * id => parent id for the companies this store can see.
	 *
	 * Taken from the company list the settings screen already caches, so the
	 * dropdowns — which are served from that same cache — cost no extra call.
	 * Only a store that has never fetched its companies pays for a read, and
	 * that answer is kept for a day: a company hierarchy changes about as
	 * often as the Odoo database itself.
	 *
	 * An empty map is the honest answer when the hierarchy cannot be read, and
	 * company_lookup_condition() then filters by the selected company alone —
	 * exactly what the plugin did before branches were understood, rather than
	 * a guess at a parent.
	 *
	 * @return array id => parent id.
	 */
	protected function company_parent_map() {
		if ( is_array( $this->company_parents ) ) {
			return $this->company_parents;
		}

		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			$this->company_parents = array();
			return $this->company_parents;
		}

		// The company list the settings screen caches is free to read and
		// exactly as fresh as that list, so it comes first and is never kept a
		// second time: a hierarchy remembered separately would outlive the list
		// it was read from and go on hiding a branch added since.
		$companies = ERP7Sync_Cache_Manager::peek_cache( 'companies' );
		if ( is_array( $companies ) && ! empty( $companies ) ) {
			$this->company_parents = ERP7Sync_Company_Helper::parent_map( $companies );
			return $this->company_parents;
		}

		// Only an answer read from Odoo is worth keeping, and it is cleared
		// with the company list it belongs to.
		$cached = get_transient( ERP7Sync_Cache_Manager::COMPANY_PARENTS_TRANSIENT );
		if ( is_array( $cached ) ) {
			$this->company_parents = $cached;
			return $this->company_parents;
		}

		// parent_id alone, not the whole company record: this is a lookup for
		// the hierarchy, and a single company's row carries the id of its
		// parent whether or not that parent's own row comes back.
		$records = $this->search_read( 'res.company', array(), array( 'id', 'parent_id' ), 250 );
		if ( is_wp_error( $records ) || ! is_array( $records ) ) {
			// Not cached: a read that failed is worth retrying on the next
			// request, unlike an answer.
			$this->company_parents = array();
			return $this->company_parents;
		}

		$this->company_parents = ERP7Sync_Company_Helper::parent_map( $records );
		set_transient( ERP7Sync_Cache_Manager::COMPANY_PARENTS_TRANSIENT, $this->company_parents, DAY_IN_SECONDS );

		return $this->company_parents;
	}

	/**
	 * Fetch list of companies from Odoo.
	 *
	 * @return array|WP_Error Array of companies or WP_Error on failure.
	 */
	public function get_companies() {
		$records = $this->search_read( 'res.company', array(), array( 'id', 'name', 'currency_id', 'parent_id' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'             => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'           => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'currency'       => $this->format_many2one_value( isset( $record['currency_id'] ) ? $record['currency_id'] : null ),
				'parent_company' => $this->format_many2one_value( isset( $record['parent_id'] ) ? $record['parent_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch the languages installed (active) in Odoo.
	 *
	 * @return array|WP_Error Array of languages or WP_Error on failure.
	 */
	/**
	 * Every country Odoo knows, as the cache manager stores a lookup.
	 *
	 * The limit is explicit and generous. search_read defaults to 100 and there
	 * are roughly 250 countries, so taking the default would quietly return a
	 * partial list — and a partial list cached for a day is worse than none,
	 * because the countries missing from it would resolve to nothing all day
	 * without any error to show for it.
	 *
	 * @since 2.3.7
	 *
	 * @return array|WP_Error Rows of id, code and name, or WP_Error.
	 */
	public function get_countries() {
		$records = $this->search_read( 'res.country', array(), array( 'id', 'code', 'name' ), 500 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();
		foreach ( (array) $records as $record ) {
			$code = isset( $record['code'] ) ? strtoupper( trim( (string) $record['code'] ) ) : '';
			$id   = isset( $record['id'] ) ? absint( $record['id'] ) : 0;
			if ( '' === $code || 0 === $id ) {
				continue;
			}
			$items[] = array(
				'id'   => $id,
				'code' => $code,
				'name' => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : $code,
			);
		}

		return $items;
	}

	public function get_languages() {
		$records = $this->search_read( 'res.lang', array( array( 'active', '=', true ) ), array( 'id', 'code', 'name' ), 100 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();
		foreach ( (array) $records as $record ) {
			$code = erp7sync_odoo_lang_code( isset( $record['code'] ) ? $record['code'] : '' );
			if ( '' === $code ) {
				continue;
			}
			$items[] = array(
				'id'   => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'code' => $code,
				'name' => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : $code,
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch warehouses.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of warehouses or WP_Error on failure.
	 */
	public function get_warehouses( $company_id = null ) {
		$conditions = array();

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		$records = $this->search_read( 'stock.warehouse', $conditions, array( 'id', 'name', 'company_id', 'lot_stock_id' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'             => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'           => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'company'        => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
				'stock_location' => $this->format_many2one_value( isset( $record['lot_stock_id'] ) ? $record['lot_stock_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch Odoo shipping carriers (delivery.carrier), for the shipping method
	 * to carrier mapping on the Orders tab. The model comes with Odoo's
	 * Delivery app; without it Odoo answers with an error and the list is
	 * empty.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error
	 */
	public function get_shipping_carriers( $company_id = null ) {
		$conditions = array();
		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}
		$records = $this->search_read( 'delivery.carrier', $conditions, array( 'id', 'name', 'company_id' ), 250 );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$items = array();
		foreach ( $records as $record ) {
			$items[] = array(
				'id'      => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'    => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'company' => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}
		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch Odoo sales teams (crm.team).
	 *
	 * Added so the Orders tab can offer a list instead of a free-text box. The
	 * connector runs the saved value through normalizeId() and writes it to
	 * sale.order.team_id, so only a numeric id ever worked — a typed team name,
	 * which is exactly what the field's placeholder invited, resolved to null
	 * and the order was created with no team at all.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of sales teams or WP_Error on failure.
	 */
	public function get_sales_teams( $company_id = null ) {
		$conditions = array();

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		$records = $this->search_read( 'crm.team', $conditions, array( 'id', 'name', 'company_id' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'      => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'    => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'company' => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch price lists.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of price lists or WP_Error on failure.
	 */
	public function get_price_lists( $company_id = null ) {
		// Use 1 instead of true for boolean values in Odoo domains.
		$conditions = array( array( 'active', '=', 1 ) );

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		$records = $this->search_read( 'product.pricelist', $conditions, array( 'id', 'name', 'currency_id', 'company_id' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'       => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'     => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'currency' => $this->format_many2one_value( isset( $record['currency_id'] ) ? $record['currency_id'] : null ),
				'company'  => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch currencies.
	 *
	 * @return array|WP_Error Array of currencies or WP_Error on failure.
	 */
	public function get_currencies() {
		$records = $this->search_read( 'res.currency', array(), array( 'id', 'name' ), 500 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'   => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name' => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch accounts.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param array    $types Account types to filter by.
	 * @return array|WP_Error Array of accounts or WP_Error on failure.
	 */
	public function get_accounts( $company_id = null, $types = array() ) {
		$requested_company = absint( $company_id );
		$conditions = array();
		// Note: account.account doesn't have company_id field in Odoo 19.0.
		// We'll filter by company after fetching if needed.

		// internal_type was removed in Odoo 16. Requesting it on 16+ returns
		// "Invalid field" (often as HTTP 500), then json2_request retries the
		// same payload three more times. JSON-2 is 19+, so default to omitting it.
		$version = $this->get_effective_odoo_version();
		$major   = isset( $version['major'] ) ? (int) $version['major'] : 0;
		$fields  = array( 'id', 'name', 'code', 'internal_group', 'account_type' );
		if ( $major > 0 && $major < 16 ) {
			$fields[] = 'internal_type';
		}
		$missing_company_field = true; // company_id doesn't exist on account.account.
		$records = $this->search_read( 'account.account', $conditions, $fields, 500 );

		if ( is_wp_error( $records ) ) {
			$message = $records->get_error_message();
			$needs_retry = false;

			// Drop a field Odoo rejected, then retry once (not the HTTP 500 loop).
			if ( false !== strpos( $message, 'internal_type' ) || false !== strpos( $message, 'internal_group' ) ) {
				$fields = array( 'id', 'name', 'code', 'account_type' );
				$needs_retry = true;
			}

			if ( $needs_retry ) {
				$records = $this->search_read( 'account.account', $conditions, $fields, 500 );
				if ( is_wp_error( $records ) ) {
					$fields = array( 'id', 'name', 'code' );
					$records = $this->search_read( 'account.account', $conditions, $fields, 500 );
				}
			}
		}

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$item_company = $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null );

			if ( $missing_company_field ) {
				$item_company = $requested_company > 0
					? array(
						'id' => $requested_company,
						'name' => '',
					)
					: ( is_array( $item_company ) ? $item_company : array(
						'id' => 0,
						'name' => '',
					) );
			}

			if ( ! $missing_company_field && $requested_company > 0 && ( ! isset( $item_company['id'] ) || (int) $item_company['id'] !== $requested_company ) ) {
				continue;
			}

			$items[] = array(
				'id'             => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'           => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'code'           => isset( $record['code'] ) ? sanitize_text_field( $record['code'] ) : '',
				'internal_type'  => isset( $record['internal_type'] ) ? sanitize_text_field( $record['internal_type'] ) : '',
				'internal_group' => isset( $record['internal_group'] ) ? sanitize_text_field( $record['internal_group'] ) : '',
				'account_type'   => isset( $record['account_type'] ) ? $this->format_many2one_value( $record['account_type'] ) : array(
					'id' => 0,
					'name' => '',
				),
				'company'        => $item_company,
			);
		}

		$filtered_items = $items;
		if ( ! empty( $types ) ) {
			$types = array_map( 'sanitize_text_field', (array) $types );
			$types_count = count( $types );
			$filtered_items = array_filter(
				$items,
				function ( $item ) use ( $types, $types_count ) {
					$type_value = $item['internal_type'];
					if ( empty( $type_value ) && ! empty( $item['internal_group'] ) ) {
						$type_value = $item['internal_group'];
					}
					if ( empty( $type_value ) && ! empty( $item['account_type']['name'] ) ) {
						$type_value = sanitize_title( $item['account_type']['name'] );
					}
					if ( 0 === $types_count ) {
						return true;
					}
					if ( empty( $type_value ) ) {
						return false;
					}
					return in_array( $type_value, $types, true );
				}
			);
		}

		return $this->prepare_success_response( array_values( $filtered_items ) );
	}

	/**
	 * Fetch analytic accounts/cost centers.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of cost centers or WP_Error on failure.
	 */
	public function get_cost_centers( $company_id = null ) {
		// Use 1 instead of true for boolean values in Odoo domains.
		$conditions = array( array( 'active', '=', 1 ) );

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		$records = $this->search_read( 'account.analytic.account', $conditions, array( 'id', 'name', 'company_id' ) );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'      => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'    => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'company' => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch taxes.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param string   $usage Tax usage type (sale, purchase, etc.).
	 * @return array|WP_Error Array of taxes or WP_Error on failure.
	 */
	public function get_tax_templates( $company_id = null, $usage = 'sale' ) {
		$conditions = array();

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		if ( ! empty( $usage ) ) {
			$conditions[] = array( 'type_tax_use', '=', sanitize_text_field( $usage ) );
		}

		$records = $this->search_read( 'account.tax', $conditions, array( 'id', 'name', 'amount', 'amount_type', 'type_tax_use', 'company_id' ), 500 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'           => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'         => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'amount'       => isset( $record['amount'] ) ? floatval( $record['amount'] ) : 0,
				'amount_type'  => isset( $record['amount_type'] ) ? sanitize_text_field( $record['amount_type'] ) : '',
				'type_tax_use' => isset( $record['type_tax_use'] ) ? sanitize_text_field( $record['type_tax_use'] ) : '',
				'company'      => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch territories (states).
	 *
	 * @return array|WP_Error Array of territories or WP_Error on failure.
	 */
	public function get_territories() {
		$records = $this->search_read( 'res.country.state', array(), array( 'id', 'name', 'country_id' ), 1000 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'      => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'    => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'country' => $this->format_many2one_value( isset( $record['country_id'] ) ? $record['country_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch customer groups.
	 *
	 * @return array|WP_Error Array of customer groups or WP_Error on failure.
	 */
	public function get_customer_groups() {
		$records = $this->search_read( 'res.partner.category', array(), array( 'id', 'name' ), 500 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'   => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name' => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch item/product categories.
	 *
	 * @return array|WP_Error Array of product categories or WP_Error on failure.
	 */
	public function get_item_groups() {
		$records = $this->search_read( 'product.category', array(), array( 'id', 'name', 'parent_id' ), 500 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'     => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'   => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'parent' => $this->format_many2one_value( isset( $record['parent_id'] ) ? $record['parent_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch units of measure.
	 *
	 * @return array|WP_Error Array of UOMs or WP_Error on failure.
	 */
	public function get_uoms() {
		// Note: uom.uom doesn't have category_id field in Odoo 19.0.
		// Start with safe fields that exist in all versions.
		$fields = array( 'id', 'name' );
		$missing_category_field = true; // category_id doesn't exist on uom.uom in Odoo 19.0.
		$records = $this->search_read( 'uom.uom', array(), $fields, 500 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$category_value = isset( $record['category_id'] ) ? $record['category_id'] : null;
			if ( $missing_category_field ) {
				$category_value = array(
					'id' => 0,
					'name' => '',
				);
			}

			$items[] = array(
				'id'       => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'     => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'category' => $this->format_many2one_value( $category_value ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch fiscal positions.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @return array|WP_Error Array of fiscal positions or WP_Error on failure.
	 */
	public function get_fiscal_positions( $company_id = null ) {
		$conditions = array();

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		$records = $this->search_read( 'account.fiscal.position', $conditions, array( 'id', 'name', 'company_id' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'      => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'    => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'company' => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch journals.
	 *
	 * @param int|null $company_id Company ID to filter by.
	 * @param string   $type Journal type.
	 * @return array|WP_Error Array of journals or WP_Error on failure.
	 */
	public function get_journals( $company_id = null, $type = 'sale' ) {
		$conditions = array();

		if ( ! empty( $company_id ) ) {
			$conditions[] = $this->company_lookup_condition( $company_id );
		}

		if ( ! empty( $type ) ) {
			$conditions[] = array( 'type', '=', sanitize_text_field( $type ) );
		}

		$records = $this->search_read( 'account.journal', $conditions, array( 'id', 'name', 'type', 'company_id' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'      => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name'    => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
				'type'    => isset( $record['type'] ) ? sanitize_text_field( $record['type'] ) : '',
				'company' => $this->format_many2one_value( isset( $record['company_id'] ) ? $record['company_id'] : null ),
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Fetch payment terms.
	 *
	 * @return array|WP_Error Array of payment terms or WP_Error on failure.
	 */
	public function get_payment_terms() {
		$records = $this->search_read( 'account.payment.term', array(), array( 'id', 'name' ), 250 );

		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$items = array();

		foreach ( $records as $record ) {
			$items[] = array(
				'id'   => isset( $record['id'] ) ? absint( $record['id'] ) : 0,
				'name' => isset( $record['name'] ) ? sanitize_text_field( $record['name'] ) : '',
			);
		}

		return $this->prepare_success_response( $items );
	}

	/**
	 * Import a product template from Odoo.
	 *
	 * @param int    $template_id   Product template ID.
	 * @param array  $warehouses    Warehouse IDs (optional).
	 * @param string $quantity_type on_hand or available.
	 * @return array|WP_Error
	 */
	public function import_product( $template_id, $warehouses = array(), $quantity_type = 'available' ) {
		// The per-record import read is the metered event on the free tier —
		// one imported product = one product credit (server-enforced). Only a
		// FIRST import is marked: a template already linked to a local product
		// is a re-sync, and re-syncs ride free, mirroring the export rule that
		// only creates consume credits. Otherwise a store whose products keep
		// changing in Odoo would burn its whole monthly allowance on the same
		// few products re-importing every hour.
		if ( ! $this->template_already_imported( $template_id ) ) {
			$this->set_intent_header( 'X-ERP7-Import-Product', (string) absint( $template_id ) );
		}
		try {
			// Run direct, never queued. X-Queue: 1 makes the connector answer
			// 202 { success: true, queued: true, message: "Job queued. Poll …" }
			// with no `data`, and every caller of this method reads the record
			// out of the response straight away — none of them polls the job.
			// Inventory sync therefore logged "Product N fetch failed: Job
			// queued. Poll GET /api/queue/jobs/…" for all 1,019 products and
			// updated nothing. Same reasoning as the callmethod note above:
			// a queued RPC response is not a record.
			return $this->import_product_internal( $template_id, $warehouses, $quantity_type, 0 );
		} finally {
			$this->clear_intent_header( 'X-ERP7-Import-Product' );
		}
	}

	/**
	 * Import a product template from Odoo (middleware / JSON-2).
	 *
	 * @param int    $template_id   Product template ID.
	 * @param array  $warehouses    Warehouse IDs (optional).
	 * @param string $quantity_type on_hand or available.
	 * @param int    $queue         Queue flag for middleware.
	 * @return array|WP_Error
	 */
	private function import_product_internal( $template_id, $warehouses = array(), $quantity_type = 'available', $queue = 0 ) {
		$template_id = absint( $template_id );

		$this->logger->info(
			sprintf(
				erp7sync_log_text( 'import_product called with ID: %d, warehouses: %s, quantity_type: %s' ),
				$template_id,
				! empty( $warehouses ) ? implode( ',', array_map( 'absint', $warehouses ) ) : 'none',
				$quantity_type
			),
			'api'
		);

		if ( ! $template_id ) {
			return new WP_Error( 'invalid_template_id', __( 'Invalid product template ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		if ( ! in_array( $quantity_type, array( 'on_hand', 'available' ), true ) ) {
			$quantity_type = 'available';
			$this->logger->warning( sprintf( erp7sync_log_text( 'Invalid quantity_type "%s", defaulting to "available"' ), $quantity_type ), 'api' );
		}

		// CRITICAL: Check product.template FIRST (prioritize template over variant).
		//
		// A batch prefetch has already read this record, and holding it is proof
		// the id is a template — which is the only thing this probe establishes.
		// Skipping it removes the third of three per-template reads a bulk
		// import used to make.
		if ( $this->has_prefetched_template( $template_id ) ) {
			return $this->import_product_via_callmethod( $template_id, $warehouses, $quantity_type, $queue );
		}

		$template_check = $this->call_method(
			'product.template',
			'read',
			array(
				array( $template_id ),
				array( 'fields' => array( 'id', 'name', 'default_code', 'barcode', 'list_price', 'standard_price', 'qty_available', 'type', 'categ_id', 'description', 'description_sale', 'active' ) ),
			),
			array(),
			$queue
		);

		// A successful read here only establishes that the id IS a template.
		// Returning it was the bug: callers got a bare product.template read —
		// no stock, no variants, and no { success, data } envelope — so every
		// product that actually existed was reported as "fetch failed" by
		// inventory sync. Fall through to the full import instead.
		$erp7sync_is_template = ( ! is_wp_error( $template_check ) && ! empty( $template_check ) && isset( $template_check[0]['id'] ) );

		if ( ! $erp7sync_is_template ) {
			$this->logger->debug(
				sprintf( 'ID %d is not a product.template, checking if it is a product.product (variant) ID', $template_id ),
				'api'
			);

			$variant_check = $this->call_method(
				'product.product',
				'read',
				array(
					array( $template_id ),
					// product_tmpl_id is the whole point of this read — the branch
					// below resolves the variant to its template through it. It was
					// missing from the field list, so the isset() check never passed
					// and every variant id fell through to "not a valid product
					// template or variant ID". Products mapped only by variant id
					// (order-line auto-creation does exactly that) could not be
					// imported or inventory-synced at all.
					array( 'fields' => array( 'id', 'name', 'default_code', 'barcode', 'list_price', 'standard_price', 'qty_available', 'type', 'categ_id', 'description', 'description_sale', 'active', 'product_tmpl_id' ) ),
				),
				array(),
				$queue
			);

			if ( ! is_wp_error( $variant_check ) && ! empty( $variant_check ) && isset( $variant_check[0]['product_tmpl_id'] ) ) {
				$variant_data       = $variant_check[0];
				$actual_template_id = is_array( $variant_data['product_tmpl_id'] )
					? absint( $variant_data['product_tmpl_id'][0] )
					: absint( $variant_data['product_tmpl_id'] );

				if ( $actual_template_id && $actual_template_id !== $template_id ) {
					$template_id = $actual_template_id;
				}
			} else {
				// "The read came back empty" and "the read failed" are different
				// answers, and only the first one means the id is wrong. A DNS
				// blip or a 500 from Odoo made both reads return WP_Error, and
				// this branch then reported the record as non-existent:
				//
				//   JSON-2 error 500 for product.template/read (getaddrinfo ENOTFOUND)
				//   -> "ID 247 is neither a valid product.template nor product.product ID"
				//
				// while templates 247, 407 and 410 were all present in Odoo.
				// "Invalid id" reads as permanent, so the caller drops the
				// product instead of retrying — the transient classifier never
				// sees the real error. Propagate the original failure instead.
				$erp7sync_read_error = is_wp_error( $template_check ) ? $template_check : ( is_wp_error( $variant_check ) ? $variant_check : null );
				if ( $erp7sync_read_error ) {
					$this->logger->warning(
						sprintf(
							erp7sync_log_text( 'Could not read Odoo product %d: %s. Treating as a temporary failure, not an invalid id.' ),
							$template_id,
							$erp7sync_read_error->get_error_message()
						),
						'api'
					);
					return $erp7sync_read_error;
				}

				$this->logger->error(
					sprintf( erp7sync_log_text( 'ID %d is neither a valid product.template nor product.product ID' ), $template_id ),
					'api'
				);
				return new WP_Error(
					'invalid_product_id',
					sprintf(
						/* translators: %d: Odoo product template or variant ID */
						__( 'ID %d is not a valid product template or variant ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
						$template_id
					)
				);
			}
		}

		return $this->import_product_via_callmethod( $template_id, $warehouses, $quantity_type, $queue );
	}

	/**
	 * Get company context for read operations (multi-company support).
	 *
	 * @return array Company context array or empty array if not needed.
	 */
	private function import_product_via_callmethod( $template_id, $warehouses = array(), $quantity_type = 'available', $queue = 0 ) {
		$this->logger->info( 
			sprintf( erp7sync_log_text( 'Importing product template ID via callmethod: %d (warehouses: %s, qty_type: %s)' ), 
				$template_id,
				! empty( $warehouses ) ? implode( ',', array_map( 'absint', $warehouses ) ) : 'none',
				$quantity_type
			), 
			'api' 
		);

		// Get company context for multi-company support
		$company_context = $this->get_company_context_for_read();
		$read_options = array(
			'fields' => array(
				'id',
				'name',
				'default_code',
				'barcode',
				'list_price',
				'standard_price',
				'type',
				'categ_id',
				'description',
				'description_sale',
				'active',
				'product_variant_count',
				'product_variant_ids',
				'attribute_line_ids',
			),
		);
		// Fields the field mapping rules import.
		$read_options['fields'] = array_values( array_unique( array_merge( $read_options['fields'], $this->mapped_import_fields( 'product.template' ) ) ) );
		// And the ready field, so the importer can refuse a product unticked
		// since the run listed it. The batch prefetch asks for it too, so a
		// prefetched row still satisfies this read.
		$erp7sync_ready_field = $this->product_import_ready_field();
		if ( '' !== $erp7sync_ready_field && ! in_array( $erp7sync_ready_field, $read_options['fields'], true ) ) {
			$read_options['fields'][] = $erp7sync_ready_field;
		}

		// Use callmethod to read product.template directly.
		// Format: [[ids], {fields: [...]}].
		// Pass company context via options parameter for proper JSON-2 handling
		$call_options = array();
		$variant_call_options = array();
		if ( ! empty( $company_context ) ) {
			$call_options['context'] = $company_context;
			$variant_call_options['context'] = $company_context;
			$this->logger->debug(
				sprintf( 'Reading product template %d with company context: %s', $template_id, json_encode( $company_context ) ),
				'api'
			);
		}

		// A bulk import fills this ahead of the loop, turning 2N round trips into
		// two for the whole batch. A miss falls straight through to the live read.
		$erp7sync_prefetched = $this->take_prefetched_template(
			$template_id,
			isset( $read_options['fields'] ) ? (array) $read_options['fields'] : array()
		);
		if ( null !== $erp7sync_prefetched ) {
			$template_result = array( $erp7sync_prefetched );
		} else {
			$template_result = $this->call_method(
				'product.template',
				'read',
				array(
					array( $template_id ),
					$read_options,
				),
				$call_options,
				$queue
			);
		}

		if ( is_wp_error( $template_result ) ) {
			// The id goes in this line: the one above that names the product is
			// an info line, and the log keeps those only at the debug level.
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to read product template %1$d: %2$s' ), $template_id, $template_result->get_error_message() ), 'api' );
			return $template_result;
		}

		if ( empty( $template_result ) || ! is_array( $template_result ) || ! isset( $template_result[0] ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Product template not found: %s' ), $template_id ), 'api' );
			return new WP_Error( 'product_not_found', __( 'Product template not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$product_template = $template_result[0];
		$this->logger->info(
			sprintf( erp7sync_log_text( 'Fetched template %d via callmethod: %s' ), $template_id, isset( $product_template['name'] ) ? $product_template['name'] : '' ),
			'api'
		);

		// Optionally fetch template image (base64) for product import.
		// Done as a separate call so older Odoo instances without image_* fields won't break import.
		// The setting lives in erp7sync_integration_settings, where the settings
		// screen saves it. wc_odoo_integration_settings is an old name that never
		// holds this key, so reading it there always meant "on": with Include
		// Images off every product still downloaded its image, only to discard it.
		$unified_settings = get_option( 'wc_odoo_integration_settings', array() );
		$include_images   = 'yes' === erp7sync_get_setting( 'product_import_include_images', 'yes' );
		if ( $include_images ) {
			// Prefetched with the batch where possible — this is the second of the
			// two calls per product that a bulk import used to pay.
			$erp7sync_prefetched_image = $this->take_prefetched_image( $template_id );
			if ( null !== $erp7sync_prefetched_image ) {
				$product_template['image_1920'] = $erp7sync_prefetched_image;
			} else {
				$image_field = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';
				$image_result = $this->call_method(
					'product.template',
					'read',
					array(
						array( $template_id ),
						array( 'fields' => array( $image_field ) ),
					),
					$call_options,
					$queue
				);
				if ( ! is_wp_error( $image_result ) && is_array( $image_result ) && isset( $image_result[0] ) ) {
					$image_b64 = function_exists( 'erp7sync_odoo_row_image_base64' ) ? erp7sync_odoo_row_image_base64( $image_result[0] ) : '';
					if ( '' !== $image_b64 ) {
						$product_template['image_1920'] = $image_b64;
					}
				}
			}
		}

		// Fetch template's pricelist price if pricelist is configured (not "Default", empty, or ID "1")
		$selected_pricelist = isset( $unified_settings['price_list'] ) ? $unified_settings['price_list'] : '';
		$is_default_pricelist = empty( $selected_pricelist ) || 
		                         strtolower( trim( $selected_pricelist ) ) === 'default' ||
		                         absint( $selected_pricelist ) === 1;
		$has_pricelist_setting = ! $is_default_pricelist;
		if ( $has_pricelist_setting ) {
			$pricelist_id = absint( $selected_pricelist );
			if ( $pricelist_id > 0 ) {
				try {
					$template_pricelist_result = $this->call_method(
						'product.pricelist.item',
						'search_read',
						array(
							array(
								array( 'product_tmpl_id', '=', $template_id ),
								array( 'applied_on', '=', '1_product' ),
								array( 'pricelist_id', '=', $pricelist_id ),
							),
							array( 'fields' => array( 'product_tmpl_id', 'fixed_price', 'pricelist_id' ) ),
						),
						$call_options
					);

					if ( ! is_wp_error( $template_pricelist_result ) && ! empty( $template_pricelist_result ) ) {
						$template_pricelist_item = $template_pricelist_result[0];
						$template_pricelist_price = floatval( $template_pricelist_item['fixed_price'] ?? 0 );
						if ( $template_pricelist_price > 0 ) {
							$product_template['pricelist_price'] = $template_pricelist_price;
							$this->logger->debug( sprintf( 'Found template pricelist price %.2f for template %d in pricelist %d', $template_pricelist_price, $template_id, $pricelist_id ), 'api' );
						}
					}
				} catch ( \Exception $e ) {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to fetch template pricelist price: %s' ), $e->getMessage() ), 'api' );
				}
			}
		}

		// Get attribute line values if available.
		if ( ! empty( $product_template['attribute_line_ids'] ) ) {
			$attr_line_result = $this->call_method(
				'product.template.attribute.line',
				'read',
				array(
					array( $product_template['attribute_line_ids'] ),
					array( 'fields' => array( 'id', 'attribute_id', 'value_ids' ) ),
				),
				array(),
				$queue
			);

			if ( ! is_wp_error( $attr_line_result ) && ! empty( $attr_line_result ) ) {
				// One read for every line's values together, not one per line.
				// A product with three attributes cost four calls here; Odoo
				// Online throttles a busy import and answers 429, and each extra
				// call is another chance for this step to be the one that loses —
				// which is how a product ends up with no attributes at all.
				$attribute_line_values = array();
				$erp7sync_value_ids    = array();
				foreach ( $attr_line_result as $attr_line ) {
					if ( empty( $attr_line['value_ids'] ) || ! is_array( $attr_line['value_ids'] ) ) {
						continue;
					}
					foreach ( $attr_line['value_ids'] as $erp7sync_value_id ) {
						$erp7sync_value_id = absint( is_array( $erp7sync_value_id ) ? ( $erp7sync_value_id[0] ?? 0 ) : $erp7sync_value_id );
						if ( $erp7sync_value_id > 0 ) {
							$erp7sync_value_ids[ $erp7sync_value_id ] = true;
						}
					}
				}
				// array_keys() rather than array_unique(): a gapped list encodes
				// as a JSON object and Odoo refuses it as a falsy id.
				$erp7sync_value_ids = array_keys( $erp7sync_value_ids );

				if ( ! empty( $erp7sync_value_ids ) ) {
					$values = $this->call_method(
						'product.attribute.value',
						'read',
						array(
							array( $erp7sync_value_ids ),
							array( 'fields' => array( 'id', 'name', 'attribute_id' ) ),
						),
						array(),
						$queue
					);
					if ( ! is_wp_error( $values ) && ! empty( $values ) ) {
						$attribute_line_values = $values;
					} else {
						$this->logger->warning(
							sprintf(
								erp7sync_log_text( 'Template %1$d: could not read the %2$d value(s) of its attribute lines (%3$s). Its options will be rebuilt from the variants.' ),
								$template_id,
								count( $erp7sync_value_ids ),
								is_wp_error( $values ) ? $values->get_error_message() : erp7sync_log_text( 'Odoo returned no rows' )
							),
							'api'
						);
					}
				}
				$product_template['attribute_line_values'] = $attribute_line_values;
				// Use expanded attribute lines so downstream variation builder has attribute_id/value_ids.
				$product_template['attribute_line_ids'] = $attr_line_result;
			} else {
				// Leaving this silent cost a customer weeks: the lines stay as bare
				// ids, the importer finds no options to put on the parent, and the
				// product arrives as a variable product whose variations cannot be
				// chosen — with nothing in the log to say why. The importer rebuilds
				// the options from the variants now, but the failed read is still
				// what a support request needs to see.
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Template %1$d: could not expand its %2$d attribute line(s) (%3$s). Its options will be rebuilt from the variants.' ),
						$template_id,
						is_array( $product_template['attribute_line_ids'] ) ? count( $product_template['attribute_line_ids'] ) : 0,
						is_wp_error( $attr_line_result ) ? $attr_line_result->get_error_message() : erp7sync_log_text( 'Odoo returned no rows' )
					),
					'api'
				);
			}
		}

		// Track warehouse location IDs and variant quantities for reuse.
		$location_ids = array();
		$variant_quantities = array();
		$use_on_hand = ( $quantity_type === 'on_hand' );

		// If it's a variable product, fetch variants.
		$has_attribute_lines = ! empty( $product_template['attribute_line_ids'] );
		$variant_count       = isset( $product_template['product_variant_count'] ) ? (int) $product_template['product_variant_count'] : 0;

		// Some templates have attributes but only 1 generated variant; those variants can carry the `default_code`
		// while the parent template `default_code` remains empty. In that case we still need to fetch variants.
		//
		// Also, if parent SKU is missing we fetch variant records so Woo can use variant-level SKUs.
		$variant_ids = isset( $product_template['product_variant_ids'] ) ? $product_template['product_variant_ids'] : array();
		if ( ! is_array( $variant_ids ) ) {
			$variant_ids = array();
		}
		$variant_ids_normalized = array();
		foreach ( $variant_ids as $vid ) {
			if ( is_array( $vid ) ) {
				$vid = $vid[0] ?? 0;
			}
			$vid = absint( $vid );
			if ( $vid > 0 ) {
				$variant_ids_normalized[] = $vid;
			}
		}
		$variant_ids_count = count( $variant_ids_normalized );

		$template_sku_missing    = empty( $product_template['default_code'] ) || empty( $product_template['barcode'] );
		$should_fetch_variants   = $variant_ids_count > 1 || ( 1 === $variant_ids_count && ( $has_attribute_lines || $template_sku_missing ) );

		if ( $should_fetch_variants ) {
			$this->logger->info( sprintf( erp7sync_log_text( 'Fetching variants for template %s' ), $template_id ), 'api' );

				// Determine which fields to fetch based on quantity type and warehouse settings
				$variant_fields = array(
					'id',
					'name',
					'default_code',
					'barcode',
					'list_price',      // Base price (often 1.00 for variants)
					'lst_price',       // Computed price (list_price + price_extra) - actual sales price
					'price_extra',     // Additional price from attribute values
					'standard_price',
					'active',
					'product_template_attribute_value_ids',
				);

				// Add quantity fields based on whether warehouses are specified
				if ( empty( $warehouses ) ) {
					// Without warehouses: fetch both qty_available and virtual_available
					$variant_fields[] = 'qty_available';
					$variant_fields[] = 'virtual_available';
				}
				// With warehouses: quantities will be fetched from stock.quant separately

				// Fields the field mapping rules import.
				$variant_fields = array_values( array_unique( array_merge( $variant_fields, $this->mapped_import_fields( 'product.product' ) ) ) );

				$variant_read_options = array(
					'fields' => $variant_fields,
				);

				// Served from the batch prefetch when the whole set is held with
				// every field this read needs; otherwise straight to Odoo.
				$variants_result = $this->take_prefetched_variants( $variant_ids_normalized, $variant_fields );
				if ( null === $variants_result ) {
					$variants_result = $this->call_method(
						'product.product',
						'read',
							array(
								array( $variant_ids_normalized ),
								$variant_read_options,
							),
						$variant_call_options,
						$queue
					);
				}

				if ( ! is_wp_error( $variants_result ) && ! empty( $variants_result ) ) {
					$variant_ids_for_pricing = array();
					foreach ( $variants_result as $variant ) {
						if ( isset( $variant['id'] ) ) {
							$variant_ids_for_pricing[] = absint( $variant['id'] );
						}
					}

					// Fetch pricelist prices for variants only if pricelist is configured (not "Default")
					$pricelist_prices = array();
					if ( $has_pricelist_setting ) {
						$pricelist_prices = $this->get_variants_pricelist_prices( $variant_ids_for_pricing, $variant_call_options );
					}

					// Fetch variant quantities from stock.quant when warehouses are set.
					if ( ! empty( $warehouses ) ) {
						$location_ids = $this->get_location_ids_for_warehouses( $warehouses, $variant_call_options );
						if ( ! empty( $location_ids ) ) {
							$variant_quantities = $this->get_variant_quantities_from_quants( $variant_ids_for_pricing, $location_ids, $variant_call_options );
							if ( is_wp_error( $variant_quantities ) ) {
								$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to fetch variant quantities: %s' ), $variant_quantities->get_error_message() ), 'api' );
								$variant_quantities = array();
							}
						} else {
							$this->logger->warning( erp7sync_log_text( 'No valid stock locations found for warehouses' ), 'api' );
						}
					}

					foreach ( $variants_result as &$variant ) {
						$variant_id = isset( $variant['id'] ) ? absint( $variant['id'] ) : 0;
						if ( ! $variant_id ) {
							continue;
						}

						if ( ! empty( $pricelist_prices[ $variant_id ] ) ) {
							$variant['pricelist_price'] = $pricelist_prices[ $variant_id ];
							$this->logger->debug( sprintf( 'Found pricelist price %s for variant %d', $pricelist_prices[ $variant_id ], $variant_id ), 'api' );
						}

						// Add per-variant quantity from stock.quant when warehouses are set.
						if ( ! empty( $variant_quantities[ $variant_id ] ) ) {
							$variant_qty = $use_on_hand
								? $variant_quantities[ $variant_id ]['on_hand']
								: $variant_quantities[ $variant_id ]['available'];
							$variant['qty_available'] = max( 0, $variant_qty );
						}
					}
					unset( $variant ); // Break reference.

					$product_template['product_variants'] = $variants_result;
					$this->logger->info( sprintf( erp7sync_log_text( 'Found %s variants.' ), count( $variants_result ) ), 'api' );
				} else {
					$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to fetch variants: %s' ), ( is_wp_error( $variants_result ) ? $variants_result->get_error_message() : 'Unknown error' ) ), 'api' );
				}
		}

		// Get stock quantity based on warehouse and quantity type settings (Shopify-Odoo approach)
		if ( isset( $product_template['product_variant_ids'] ) && ! empty( $product_template['product_variant_ids'] ) ) {
			$first_variant_id = $product_template['product_variant_ids'][0];
			
			if ( ! empty( $warehouses ) && is_array( $warehouses ) ) {
				// WITH LOCATION MAPPING: Use stock.quant (Shopify-Odoo approach)
				$this->logger->info( 
					sprintf( erp7sync_log_text( 'Fetching stock from warehouses: %s for variant %d (qty_type: %s)' ), 
						implode( ', ', array_map( 'absint', $warehouses ) ), 
						$first_variant_id,
						$quantity_type
					), 
					'api' 
				);
				
				if ( empty( $location_ids ) ) {
					$location_ids = $this->get_location_ids_for_warehouses( $warehouses, $variant_call_options );
				}

				if ( ! empty( $location_ids ) ) {
					if ( empty( $variant_quantities ) ) {
						$variant_quantities = $this->get_variant_quantities_from_quants( array( $first_variant_id ), $location_ids, $variant_call_options );
					}

					if ( is_wp_error( $variant_quantities ) ) {
						$this->logger->warning( 
							sprintf( erp7sync_log_text( 'Failed to fetch stock.quant for variant %d: %s' ), 
								$first_variant_id,
								$variant_quantities->get_error_message()
							), 
							'api' 
						);
						$product_template['qty_available'] = 0;
					} else {
						$variant_totals = $variant_quantities[ $first_variant_id ] ?? array(
							'on_hand' => 0,
							'available' => 0,
							'reserved' => 0,
						);

						if ( $use_on_hand ) {
							$product_template['qty_available'] = $variant_totals['on_hand'];
							$this->logger->info( 
								sprintf( erp7sync_log_text( 'Stock (On Hand) from warehouses: %s (locations: %s)' ), 
									$product_template['qty_available'],
									implode( ', ', $location_ids )
								), 
								'api' 
							);
						} else {
							$product_template['qty_available'] = $variant_totals['available'];
							$this->logger->info( 
								sprintf( erp7sync_log_text( 'Stock (Available) from warehouses: %s (On Hand: %s, Reserved: %s, locations: %s)' ), 
									$product_template['qty_available'], 
									$variant_totals['on_hand'],
									$variant_totals['reserved'],
									implode( ', ', $location_ids )
								), 
								'api' 
							);
						}
					}
				} else {
					$this->logger->warning( erp7sync_log_text( 'No valid stock locations found for warehouses' ), 'api' );
					$product_template['qty_available'] = 0;
				}
			} else {
				// WITHOUT LOCATION MAPPING: Use product.product fields (Shopify-Odoo approach)
				$this->logger->info( 
					sprintf( erp7sync_log_text( 'Fetching stock from product.product (no warehouse filter, qty_type: %s)' ), $quantity_type ), 
					'api' 
				);
				
				// Fetch both quantity fields
				$variant_fields = array( 'qty_available', 'virtual_available' );
				
				// Served from the batch prefetch when held; otherwise read live.
				$variant_result = $this->take_prefetched_variants( array( $first_variant_id ), $variant_fields );
				if ( null === $variant_result ) {
					$variant_result = $this->call_method(
						'product.product',
						'read',
						array(
							array( $first_variant_id ),
							array( 'fields' => $variant_fields ),
						),
						array(),
						$queue
					);
				}

				if ( ! is_wp_error( $variant_result ) && ! empty( $variant_result ) ) {
					$variant_data = $variant_result[0];
					
					// Use appropriate field based on quantity type setting (Shopify-Odoo approach)
					if ( $use_on_hand ) {
						// Quantity On Hand: use qty_available
						$product_template['qty_available'] = isset( $variant_data['qty_available'] ) 
							? floatval( $variant_data['qty_available'] ) 
							: 0;
						$this->logger->info( 
							sprintf( erp7sync_log_text( 'Stock (On Hand) from product.product: %s' ), $product_template['qty_available'] ), 
							'api' 
						);
					} else {
						// Quantity Available: use virtual_available
						$product_template['qty_available'] = isset( $variant_data['virtual_available'] ) 
							? floatval( $variant_data['virtual_available'] ) 
							: 0;
						$this->logger->info( 
							sprintf( erp7sync_log_text( 'Stock (Available) from product.product: %s' ), $product_template['qty_available'] ), 
							'api' 
						);
					}
					
					// Ensure non-negative (clamp to 0)
					$product_template['qty_available'] = max( 0, $product_template['qty_available'] );
				} else {
					$this->logger->warning( 
						sprintf( erp7sync_log_text( 'Failed to fetch variant stock: %s' ), 
							is_wp_error( $variant_result ) ? $variant_result->get_error_message() : 'Unknown error' 
						), 
						'api' 
					);
					$product_template['qty_available'] = 0;
				}
			}
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Successfully fetched product template: %s' ), $product_template['name'] ), 'api' );

		return array(
			'success' => true,
			'data' => $product_template,
		);
	}

	/**
	 * Fetch list of companies from Odoo.
	 *
	 * @return array|WP_Error Array of companies or WP_Error on failure.
	 */
	private function get_location_ids_for_warehouses( $warehouses, $call_options = array() ) {
		// array_values(): a gapped array JSON-encodes as an object, which Odoo rejects.
		$warehouse_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) $warehouses ) ) ) );
		if ( empty( $warehouse_ids ) ) {
			return array();
		}

		$warehouse_data = $this->call_method(
			'stock.warehouse',
			'read',
			array(
				array( $warehouse_ids ),
				array( 'fields' => array( 'id', 'lot_stock_id' ) ),
			),
			$call_options
		);

		if ( is_wp_error( $warehouse_data ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to read warehouses: %s' ), $warehouse_data->get_error_message() ), 'api' );
			return array();
		}

		$location_ids = array();
		$found_ids = array();

		foreach ( (array) $warehouse_data as $warehouse ) {
			$warehouse_id = isset( $warehouse['id'] ) ? absint( $warehouse['id'] ) : 0;
			if ( $warehouse_id ) {
				$found_ids[] = $warehouse_id;
			}

			$location_id = 0;
			if ( isset( $warehouse['lot_stock_id'] ) ) {
				$location_id = is_array( $warehouse['lot_stock_id'] )
					? absint( $warehouse['lot_stock_id'][0] )
					: absint( $warehouse['lot_stock_id'] );
			}

			if ( $location_id ) {
				$location_ids[] = $location_id;
			} else {
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Warehouse %d has no lot_stock_id' ), $warehouse_id ),
					'api'
				);
			}
		}

		$missing_ids = array_diff( $warehouse_ids, $found_ids );
		foreach ( $missing_ids as $missing_id ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( 'Warehouse %d not found in Odoo' ), $missing_id ),
				'api'
			);
		}

		return array_values( array_unique( array_filter( $location_ids ) ) );
	}

	/**
	 * Get variant quantities from stock.quant for specific locations.
	 *
	 * @param array $variant_ids Variant (product.product) IDs.
	 * @param array $location_ids Location IDs.
	 * @param array $call_options Optional call options (for company context).
	 * @return array|WP_Error Map of variant_id => quantities or WP_Error.
	 */
	private function get_variant_quantities_from_quants( $variant_ids, $location_ids, $call_options = array() ) {
		// array_values(): a gapped array JSON-encodes as an object, which Odoo rejects.
		$variant_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) $variant_ids ) ) ) );
		// array_values(): a gapped array JSON-encodes as an object, which Odoo rejects.
		$location_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) $location_ids ) ) ) );

		if ( empty( $variant_ids ) || empty( $location_ids ) ) {
			return array();
		}

		$quants_result = $this->call_method(
			'stock.quant',
			'search_read',
			array(
				array(
					array( 'product_id', 'in', $variant_ids ),
					array( 'location_id', 'in', $location_ids ),
				),
				array(
					'fields' => array(
						'product_id',
						'location_id',
						'inventory_quantity_auto_apply',
						'reserved_quantity',
					),
				),
			),
			$call_options
		);

		if ( is_wp_error( $quants_result ) ) {
			return $quants_result;
		}

		$quantities = array();
		foreach ( $variant_ids as $variant_id ) {
			$quantities[ $variant_id ] = array(
				'on_hand' => 0,
				'available' => 0,
				'reserved' => 0,
			);
		}

		foreach ( (array) $quants_result as $quant ) {
			$product_id = 0;
			if ( isset( $quant['product_id'] ) ) {
				$product_id = is_array( $quant['product_id'] )
					? absint( $quant['product_id'][0] )
					: absint( $quant['product_id'] );
			}

			if ( ! $product_id ) {
				continue;
			}

			if ( ! isset( $quantities[ $product_id ] ) ) {
				$quantities[ $product_id ] = array(
					'on_hand' => 0,
					'available' => 0,
					'reserved' => 0,
				);
			}

			$on_hand = floatval( $quant['inventory_quantity_auto_apply'] ?? 0 );
			$reserved = floatval( $quant['reserved_quantity'] ?? 0 );
			$available = max( 0, $on_hand - $reserved );

			$quantities[ $product_id ]['on_hand'] += $on_hand;
			$quantities[ $product_id ]['reserved'] += $reserved;
			$quantities[ $product_id ]['available'] += $available;
		}

		return $quantities;
	}

	/**
	 * Get pricelist ID to use when syncing variant price to Odoo (like shared Shopify sync).
	 * Returns an ID only when admin has set a pricelist in settings (price_list); otherwise null (no pricelist items will be set).
	 *
	 * @return int|null Pricelist ID, or null if no pricelist is configured in settings.
	 */
	private function get_pricelist_id_for_sync() {
		$unified_settings = get_option( 'wc_odoo_integration_settings', array() );
		$selected = isset( $unified_settings['price_list'] ) ? trim( (string) $unified_settings['price_list'] ) : '';
		if ( $selected === '' || strtolower( $selected ) === 'default' ) {
			return null;
		}
		$as_int = absint( $selected );
		if ( $as_int > 0 ) {
			return $as_int;
		}
		return null;
	}

	/**
	 * Create or update product.pricelist.item for a variant so Odoo shows the synced price in the pricelist (like shared Shopify sync).
	 *
	 * @param int   $variant_id Odoo product.product (variant) ID.
	 * @param float $price      Price to set (fixed_price).
	 */
	private function update_variant_pricelist_item( $variant_id, $price ) {
		$variant_id = absint( $variant_id );
		if ( ! $variant_id || $price < 0 ) {
			return;
		}
		$pricelist_id = $this->get_pricelist_id_for_sync();
		if ( ! $pricelist_id ) {
			return; // Pricelist is set only when admin has a value in price_list setting.
		}
		$search = $this->call_method( 'product.pricelist.item', 'search_read', array(
			array(
				array( 'product_id', '=', $variant_id ),
				array( 'pricelist_id', '=', $pricelist_id ),
				array( 'applied_on', '=', '0_product_variant' ),
			),
			array( 'fields' => array( 'id', 'fixed_price', 'pricelist_id', 'product_id' ) ),
		) );
		if ( is_wp_error( $search ) || ! is_array( $search ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Pricelist] Could not search pricelist items for variant %d: %s' ), $variant_id, is_wp_error( $search ) ? $search->get_error_message() : 'invalid response' ), 'api' );
			return;
		}
		$price = (float) $price;
		if ( count( $search ) > 1 ) {
			$keep = array_shift( $search );
			$keep_id = isset( $keep['id'] ) ? absint( $keep['id'] ) : 0;
			foreach ( $search as $dup ) {
				$dup_id = isset( $dup['id'] ) ? absint( $dup['id'] ) : 0;
				if ( $dup_id ) {
					$this->call_method( 'product.pricelist.item', 'unlink', array( array( $dup_id ) ) );
				}
			}
			if ( $keep_id && ( abs( (float) ( $keep['fixed_price'] ?? 0 ) - $price ) > 0.001 ) ) {
				$this->update_record( 'product.pricelist.item', $keep_id, array( 'fixed_price' => $price ) );
			}
			return;
		}
		if ( count( $search ) === 1 ) {
			$item = $search[0];
			$item_id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			$current = (float) ( $item['fixed_price'] ?? 0 );
			if ( $item_id && abs( $current - $price ) > 0.001 ) {
				$this->update_record( 'product.pricelist.item', $item_id, array( 'fixed_price' => $price ) );
				$this->logger->debug( sprintf( '[Pricelist] Updated pricelist item %d for variant %d to %.2f', $item_id, $variant_id, $price ), 'api' );
			}
			return;
		}
		$create = $this->call_method( 'product.pricelist.item', 'create', array( array(
			'applied_on'   => '0_product_variant',
			'pricelist_id' => $pricelist_id,
			'product_id'   => $variant_id,
			'fixed_price'  => $price,
		) ) );
		if ( ! is_wp_error( $create ) && ! empty( $create ) ) {
			$this->logger->debug( sprintf( '[Pricelist] Created pricelist item for variant %d, price %.2f, pricelist %d', $variant_id, $price, $pricelist_id ), 'api' );
		} else {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Pricelist] Failed to create pricelist item for variant %d: %s' ), $variant_id, is_wp_error( $create ) ? $create->get_error_message() : 'unknown' ), 'api' );
		}
	}

	/**
	 * Get pricelist prices for variants (product.product IDs).
	 *
	 * @param array $variant_ids Variant IDs.
	 * @param array $call_options Optional call options (for company context).
	 * @return array Map of variant_id => price.
	 */
	private function get_variants_pricelist_prices( $variant_ids, $call_options = array() ) {
		// array_values(): a gapped array JSON-encodes as an object, which Odoo rejects.
		$variant_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) $variant_ids ) ) ) );
		if ( empty( $variant_ids ) ) {
			return array();
		}

		// Get configured pricelist from settings
		$unified_settings = get_option( 'wc_odoo_integration_settings', array() );
		$selected_pricelist = isset( $unified_settings['price_list'] ) ? $unified_settings['price_list'] : '';
		
		// If no pricelist is configured, set to "Default", or pricelist ID is "1" (Odoo's default), return empty array (will fallback to list_price/sales price)
		$is_default_pricelist = empty( $selected_pricelist ) || 
		                         strtolower( trim( $selected_pricelist ) ) === 'default' ||
		                         absint( $selected_pricelist ) === 1;
		if ( $is_default_pricelist ) {
			$this->logger->debug( sprintf( 'No pricelist configured in settings (value: "%s", treated as Default), skipping pricelist price fetch - will use sales price (list_price)', $selected_pricelist ? $selected_pricelist : 'empty' ), 'api' );
			return array();
		}

		$pricelist_id = absint( $selected_pricelist );
		if ( ! $pricelist_id ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Invalid pricelist ID in settings: %s' ), $selected_pricelist ), 'api' );
			return array();
		}

		try {
			// Filter by configured pricelist ID
			$search_result = $this->call_method(
				'product.pricelist.item',
				'search_read',
				array(
					array(
						array( 'product_id', 'in', $variant_ids ),
						array( 'applied_on', '=', '0_product_variant' ),
						array( 'pricelist_id', '=', $pricelist_id ),
					),
					array( 'fields' => array( 'product_id', 'fixed_price', 'pricelist_id' ) ),
				),
				$call_options
			);

			if ( is_wp_error( $search_result ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to fetch pricelist prices for pricelist %d: %s' ), $pricelist_id, $search_result->get_error_message() ), 'api' );
				return array();
			}

			if ( empty( $search_result ) ) {
				$this->logger->debug( sprintf( 'No pricelist prices found for variants in pricelist %d', $pricelist_id ), 'api' );
				return array();
			}

			$prices = array();
			foreach ( (array) $search_result as $item ) {
				$product_id = 0;
				if ( isset( $item['product_id'] ) ) {
					$product_id = is_array( $item['product_id'] )
						? absint( $item['product_id'][0] )
						: absint( $item['product_id'] );
				}

				if ( ! $product_id || isset( $prices[ $product_id ] ) ) {
					continue;
				}

				$fixed_price = floatval( $item['fixed_price'] ?? 0 );
				if ( $fixed_price > 0 ) {
					$prices[ $product_id ] = $fixed_price;
					$this->logger->debug( sprintf( 'Found pricelist price %.2f for variant %d in pricelist %d', $fixed_price, $product_id, $pricelist_id ), 'api' );
				}
			}

			$this->logger->debug( sprintf( 'Fetched %d pricelist prices for %d variants from pricelist %d', count( $prices ), count( $variant_ids ), $pricelist_id ), 'api' );
			return $prices;
		} catch ( \Exception $e ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Failed to fetch pricelist prices: %s' ), $e->getMessage() ), 'api' );
		}

		return array();
	}

	/**
	 * Get pricelist price for a variant (product.product ID)
	 * Since variant list_price is now 1, we need to fetch from product.pricelist.item
	 *
	 * @param int   $variant_id Variant ID (product.product ID)
	 * @param array $call_options Optional call options (for company context)
	 * @return float Price from pricelist item, or 0 if not found
	 */
	private function get_variant_pricelist_price( $variant_id, $call_options = array() ) {
		$variant_id = absint( $variant_id );
		if ( ! $variant_id ) {
			return 0;
		}

		$prices = $this->get_variants_pricelist_prices( array( $variant_id ), $call_options );
		return $prices[ $variant_id ] ?? 0;
	}

	/**
	 * Import a single order from Odoo by sale order ID.
	 *
	 * @param int $order_id Sale order ID from Odoo.
	 * @return array|WP_Error Order data or error.
	 */

	/**
	 * Import a single order from Odoo by sale order ID.
	 *
	 * @param int $order_id Sale order ID from Odoo.
	 * @return array|WP_Error Order data or error.
	 */
	public function import_order( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return new WP_Error( 'invalid_order_id', __( 'Invalid order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// The per-order import read is the metered event on the free tier —
		// one imported order = one order credit (server-enforced).
		$this->set_intent_header( 'X-ERP7-Import-Order', (string) $order_id );
		try {
			return $this->import_order_metered( $order_id );
		} finally {
			$this->clear_intent_header( 'X-ERP7-Import-Order' );
		}
	}

	/**
	 * Inner body of import_order (wrapped by the metering header).
	 *
	 * @param int $order_id Odoo sale order ID.
	 * @return array|WP_Error
	 */
	private function import_order_metered( $order_id ) {
		$this->logger->info( sprintf( erp7sync_log_text( 'Importing order ID via JSON-2: %s' ), $order_id ), 'api' );

		// Get company context for multi-company support.
		$company_context = $this->get_company_context_for_read();
		$read_options = array(
			'fields' => array(
				'id',
				'name',
				'partner_id',
				'date_order',
				'state',
				'amount_total',
				'amount_untaxed',
				'amount_tax',
				'order_line',
				'origin',
				'note',
				'user_id',
				'team_id',
			),
		);
		// Fields the order field mapping rules import. Without this the rules
		// would have nothing to read: Odoo returns only what it was asked for,
		// and a mapped field absent from the reply is skipped rather than
		// blanking what WooCommerce holds.
		$read_options['fields'] = array_values( array_unique( array_merge( $read_options['fields'], $this->mapped_import_fields( 'sale.order' ) ) ) );

		// Pass company context via options parameter for JSON-2.
		$call_options = array();
		if ( ! empty( $company_context ) ) {
			$call_options['context'] = $company_context;
		}

		// Read sale.order record.
		$order_data = $this->call_method( 'sale.order', 'read', array( array( $order_id ), $read_options['fields'] ), $call_options, 0, 'order_import' );

		if ( is_wp_error( $order_data ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to read sale.order %s: %s' ), $order_id, $order_data->get_error_message() ), 'api' );
			return $order_data;
		}

		if ( empty( $order_data ) || ! is_array( $order_data ) || ! isset( $order_data[0] ) ) {
			/* translators: %d: Odoo sale order ID */
			return new WP_Error( 'order_not_found', sprintf( __( 'Order %d not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ) );
		}

		$order = $order_data[0];

		// Read order lines.
		$order_line_ids = isset( $order['order_line'] ) ? $order['order_line'] : array();
		$order_lines = array();

		if ( ! empty( $order_line_ids ) ) {
			// Check if order_line already contains full line objects (has product_id, product_uom_qty, etc.)
			$first_line = is_array( $order_line_ids ) && ! empty( $order_line_ids ) ? reset( $order_line_ids ) : null;
			$has_full_data = is_array( $first_line ) && isset( $first_line['product_id'] ) && isset( $first_line['product_uom_qty'] );
			
			if ( $has_full_data ) {
				// order_line already contains full data, use it directly
				$this->logger->debug( 'Order lines already contain full data, using directly', 'api' );
				$order_lines = $order_line_ids;
			} else {
				// Extract IDs and read line data
				$line_ids = array();
				if ( is_array( $order_line_ids ) ) {
					foreach ( $order_line_ids as $line_item ) {
						if ( is_array( $line_item ) && isset( $line_item['id'] ) ) {
							// It's an object with 'id' key
							$line_ids[] = absint( $line_item['id'] );
						} elseif ( is_array( $line_item ) && isset( $line_item[0] ) ) {
							// It's a tuple [id, name]
							$line_ids[] = absint( $line_item[0] );
						} elseif ( is_numeric( $line_item ) ) {
							// It's just an ID
							$line_ids[] = absint( $line_item );
						}
					}
				} else {
					$line_ids = array( absint( $order_line_ids ) );
				}
				
				if ( ! empty( $line_ids ) ) {
					$line_data = $this->call_method(
						'sale.order.line',
						'read',
						array(
							$line_ids,
							array(
								'id',
								'product_id',
								'product_uom_qty',
								'price_unit',
								'name',
								// Renamed in Odoo 19 (product_uom_id, tax_ids): the old names fail the read.
								$this->get_uom_field_name_for_sale_order_line(),
								'discount',
								$this->get_tax_field_name_for_sale_order_line(),
							),
						),
						$call_options,
						0,
						'order_import'
					);

					if ( ! is_wp_error( $line_data ) && ! empty( $line_data ) ) {
						$order_lines = $line_data;
					} else {
						$this->logger->warning( 
							sprintf( erp7sync_log_text( 'Failed to read order lines: %s' ), is_wp_error( $line_data ) ? $line_data->get_error_message() : 'Empty response' ),
							'api'
						);
					}
				} else {
					$this->logger->warning( erp7sync_log_text( 'Could not extract line IDs from order_line data' ), 'api' );
				}
			}
		}

		// Read partner (customer) data.
		$partner_id = 0;
		if ( isset( $order['partner_id'] ) ) {
			$partner_id = is_array( $order['partner_id'] ) ? absint( $order['partner_id'][0] ) : absint( $order['partner_id'] );
		}

		$partner_data = array();
		if ( $partner_id ) {
			$partner_read = $this->call_method(
				'res.partner',
				'read',
				array(
					array( $partner_id ),
					array(
						'id',
						'name',
						'email',
						'phone',
						// 'mobile' is deliberately absent: Odoo 19 removed it from
						// res.partner, so asking for it makes the whole read fail
						// with "Invalid field 'mobile'" — and the partner block came
						// back empty while the import still reported success. Nothing
						// in the plugin ever read the value, so dropping it costs
						// nothing on older Odoo and fixes the read on 19+.
						'street',
						'street2',
						'city',
						'state_id',
						'zip',
						'country_id',
						'vat',
						'is_company',
					),
				),
				$call_options,
				0,
				'order_import'
			);

			if ( ! is_wp_error( $partner_read ) && ! empty( $partner_read ) && isset( $partner_read[0] ) ) {
				$partner_data = $partner_read[0];
			}
		}

		// Format order data for import.
		$formatted_order = array(
			'id' => $order['id'],
			'name' => isset( $order['name'] ) ? $order['name'] : '',
			'date_order' => isset( $order['date_order'] ) ? $order['date_order'] : '',
			'state' => isset( $order['state'] ) ? $order['state'] : '',
			'amount_total' => isset( $order['amount_total'] ) ? floatval( $order['amount_total'] ) : 0,
			'amount_untaxed' => isset( $order['amount_untaxed'] ) ? floatval( $order['amount_untaxed'] ) : 0,
			'amount_tax' => isset( $order['amount_tax'] ) ? floatval( $order['amount_tax'] ) : 0,
			'origin' => isset( $order['origin'] ) ? $order['origin'] : '',
			'note' => isset( $order['note'] ) ? $order['note'] : '',
			'order_line' => $order_lines,
			'partner' => $partner_data,
		);

		return array(
			'success' => true,
			'data' => $formatted_order,
		);
	}

	/**
	 * Queue a read of several Odoo sale orders, formatted for WooCommerce.
	 *
	 * One connector job for the group: the connector reads each Odoo model once
	 * for all of them and answers with one callback, instead of one job and about
	 * eight Odoo calls per order. Each order still consumes one order credit.
	 *
	 * @param int[] $order_ids Odoo sale.order IDs.
	 * @return array|WP_Error Job wrapper when queued, or WP_Error.
	 */
	public function import_orders_bulk( array $order_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $order_ids ) ) ) );
		if ( empty( $ids ) ) {
			return new WP_Error( 'invalid_order_ids', __( 'No valid order IDs provided', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}
		return $this->middleware_request( 'POST', '/orders/import/bulk', array( 'order_ids' => $ids ), 1 );
	}

	/**
	 * Queue only the initial `sale.order.read` call for an order import.
	 *
	 * This is the piece that will run asynchronously in the connector via `X-Queue: 1`.
	 * The webhook will then apply the full order by calling the existing import_order().
	 *
	 * @param int $order_id Odoo sale order ID.
	 * @return array|WP_Error Middleware response (queued job wrapper or immediate response).
	 */
	public function import_order_sale_order_read_queued( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return new WP_Error( 'invalid_order_id', __( 'Invalid order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Queueing sale.order.read for order ID via JSON-2: %s' ), $order_id ), 'api' );

		// Get company context for multi-company support.
		$company_context = $this->get_company_context_for_read();
		$read_options    = array(
			'fields' => array(
				'id',
				'name',
				'partner_id',
				// Billing and shipping partners must ride on this FIRST read. The
				// connector's worker checks for them and re-reads the whole order
				// when they are absent (ensureOrderPartnerIds) — and since this
				// list never included them, that "only if needed" fallback fired
				// on every single order: a measured, structural 2.0 sale.order.read
				// per import instead of 1.
				'partner_invoice_id',
				'partner_shipping_id',
				'date_order',
				'state',
				'amount_total',
				'amount_untaxed',
				'amount_tax',
				'order_line',
				'origin',
				'note',
				'user_id',
				'team_id',
			),
		);

		$call_options = array();
		if ( ! empty( $company_context ) ) {
			$call_options['context'] = $company_context;
		}

		// The per-order import read is the metered event on the free tier —
		// the connector carries this intent into the queued job and its worker
		// counts one order credit when the read executes.
		$this->set_intent_header( 'X-ERP7-Import-Order', (string) $order_id );
		try {
			// CRITICAL: $queue=1 so middleware returns a job wrapper + job_id.
			return $this->call_method(
				'sale.order',
				'read',
				array( array( $order_id ), $read_options['fields'] ),
				$call_options,
				1,
				'order_import'
			);
		} finally {
			$this->clear_intent_header( 'X-ERP7-Import-Order' );
		}
	}

	/**
	 * Import minimal order data (only orderline IDs and amounts) for product checking.
	 *
	 * @param int $order_id Sale order ID from Odoo.
	 * @return array|WP_Error Minimal order data or error.
	 */
	public function import_order_minimal( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return new WP_Error( 'invalid_order_id', __( 'Invalid order ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Importing minimal order data for ID: %s' ), $order_id ), 'api' );

		// Get company context for multi-company support.
		$company_context = $this->get_company_context_for_read();
		$read_options = array(
			'fields' => array(
				'id',
				'name',
				'amount_total',
				'amount_untaxed',
				'amount_tax',
				'order_line',
			),
		);

		// Pass company context via options parameter for JSON-2.
		$call_options = array();
		if ( ! empty( $company_context ) ) {
			$call_options['context'] = $company_context;
		}

		// Read sale.order record with minimal fields.
		$order_data = $this->call_method( 'sale.order', 'read', array( array( $order_id ), $read_options['fields'] ), $call_options );

		if ( is_wp_error( $order_data ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( 'Failed to read minimal sale.order %s: %s' ), $order_id, $order_data->get_error_message() ), 'api' );
			return $order_data;
		}

		if ( empty( $order_data ) || ! is_array( $order_data ) || ! isset( $order_data[0] ) ) {
			/* translators: %d: Odoo sale order ID */
			return new WP_Error( 'order_not_found', sprintf( __( 'Order %d not found in Odoo', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $order_id ) );
		}

		$order = $order_data[0];

		// Extract order line IDs only (no full line data).
		$order_line_ids = isset( $order['order_line'] ) ? $order['order_line'] : array();
		$line_ids = array();

		if ( ! empty( $order_line_ids ) ) {
			if ( is_array( $order_line_ids ) ) {
				foreach ( $order_line_ids as $line_item ) {
					if ( is_array( $line_item ) && isset( $line_item['id'] ) ) {
						$line_ids[] = absint( $line_item['id'] );
					} elseif ( is_array( $line_item ) && isset( $line_item[0] ) ) {
						$line_ids[] = absint( $line_item[0] );
					} elseif ( is_numeric( $line_item ) ) {
						$line_ids[] = absint( $line_item );
					}
				}
			} else {
				$line_ids = array( absint( $order_line_ids ) );
			}
		}

		// Fetch minimal line data (only product_id and amounts).
		$order_lines = array();
		if ( ! empty( $line_ids ) ) {
			$line_data = $this->call_method(
				'sale.order.line',
				'read',
				array(
					$line_ids,
					array(
						'id',
						'product_id',
						'product_uom_qty',
						'price_unit',
						'price_subtotal',
					),
				),
				$call_options
			);

			if ( ! is_wp_error( $line_data ) && ! empty( $line_data ) ) {
				$order_lines = $line_data;
			}
		}

		// Format minimal order data.
		$formatted_order = array(
			'id' => $order['id'],
			'name' => isset( $order['name'] ) ? $order['name'] : '',
			'amount_total' => isset( $order['amount_total'] ) ? floatval( $order['amount_total'] ) : 0,
			'amount_untaxed' => isset( $order['amount_untaxed'] ) ? floatval( $order['amount_untaxed'] ) : 0,
			'amount_tax' => isset( $order['amount_tax'] ) ? floatval( $order['amount_tax'] ) : 0,
			'order_line' => $order_lines,
		);

		return array(
			'success' => true,
			'data' => $formatted_order,
		);
	}

	/**
	 * Get mapped customer email based on order mapping settings.
	 *
	 * @param WC_Order $order WooCommerce order object.
	 * @return string|false Mapped customer email or false if no mapping applies.
	 */
	public function get_mapped_customer_email( $order ) {
		$unified_settings = $this->get_unified_settings();
		$order_id = $order->get_id();
		
		// Priority 1: Check tag-based customer mapping
		$order_map_customer_by_tag = ( $unified_settings['order_map_customer_by_tag'] ?? 'no' ) === 'yes';
		if ( $order_map_customer_by_tag ) {
			$order_tag_customer_mappings = $unified_settings['order_tag_customer_mappings'] ?? array();
			if ( ! empty( $order_tag_customer_mappings ) && is_array( $order_tag_customer_mappings ) ) {
				// Get order tags from various sources
				$order_tags = array();
				
				// Method 1: Check for order tags taxonomy (if plugin adds it)
				$order_tag_taxonomies = array( 'order_tag', 'shop_order_tag', 'wc_order_tag' );
				foreach ( $order_tag_taxonomies as $taxonomy ) {
					if ( taxonomy_exists( $taxonomy ) ) {
						$terms = wp_get_post_terms( $order_id, $taxonomy, array( 'fields' => 'names' ) );
						if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
							$order_tags = array_merge( $order_tags, $terms );
						}
					}
				}
				
				// Method 2: Check WooCommerce order tags function (if available)
				if ( function_exists( 'wc_get_order_tags' ) ) {
					$wc_order_tags = wc_get_order_tags( $order_id );
					if ( ! empty( $wc_order_tags ) ) {
						foreach ( $wc_order_tags as $tag ) {
							if ( is_object( $tag ) && isset( $tag->name ) ) {
								$order_tags[] = $tag->name;
							} elseif ( is_string( $tag ) ) {
								$order_tags[] = $tag;
							}
						}
					}
				}
				
				// Method 3: Check order meta for tags
				$order_tags_meta = $order->get_meta( '_order_tags' );
				if ( ! empty( $order_tags_meta ) ) {
					if ( is_array( $order_tags_meta ) ) {
						$order_tags = array_merge( $order_tags, $order_tags_meta );
					} elseif ( is_string( $order_tags_meta ) ) {
						$tags_array = explode( ',', $order_tags_meta );
						$order_tags = array_merge( $order_tags, array_map( 'trim', $tags_array ) );
					}
				}
				
				// Remove duplicates and normalize
				$order_tags = array_unique( array_map( 'trim', $order_tags ) );
				
				$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Found order tags: %s' ), 
					$order_id, 
					! empty( $order_tags ) ? implode( ', ', $order_tags ) : 'none'
				), 'api' );
				
				// Match order tags to configured mappings
				foreach ( $order_tag_customer_mappings as $mapping ) {
					if ( ! is_array( $mapping ) || empty( $mapping['tag'] ) || empty( $mapping['email'] ) ) {
						continue;
					}
					
					$mapping_tag = strtolower( trim( $mapping['tag'] ) );
					foreach ( $order_tags as $order_tag ) {
						$order_tag_lower = strtolower( trim( $order_tag ) );
						if ( $mapping_tag === $order_tag_lower ) {
							$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Matched tag "%s" to customer email: %s' ), 
								$order_id, 
								$mapping['tag'],
								$mapping['email']
							), 'api' );
							return sanitize_email( $mapping['email'] );
						}
					}
				}
			}
		}
		
		// Priority 2: Check single customer mapping
		$order_map_to_single_customer = ( $unified_settings['order_map_to_single_customer'] ?? 'no' ) === 'yes';
		if ( $order_map_to_single_customer ) {
			$order_single_customer_type = $unified_settings['order_single_customer_type'] ?? 'guest_only';
			$order_single_customer_email = $unified_settings['order_single_customer_email'] ?? '';
			
			if ( ! empty( $order_single_customer_email ) ) {
				// Check if we should map this order
				$should_map = false;
				
				if ( 'all' === $order_single_customer_type ) {
					// Map all orders
					$should_map = true;
					$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Mapping all orders to single customer: %s' ), 
						$order_id, 
						$order_single_customer_email
					), 'api' );
				} elseif ( 'guest_only' === $order_single_customer_type ) {
					// Map only guest orders (orders without a registered user)
					$customer_id = $order->get_customer_id();
					if ( empty( $customer_id ) || $customer_id === 0 ) {
						$should_map = true;
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Mapping guest order to single customer: %s' ), 
							$order_id, 
							$order_single_customer_email
						), 'api' );
					} else {
						$this->logger->info( sprintf( erp7sync_log_text( 'Order %d: Skipping single customer mapping (order has registered customer ID: %d)' ), 
							$order_id, 
							$customer_id
						), 'api' );
					}
				}
				
				if ( $should_map ) {
					return sanitize_email( $order_single_customer_email );
				}
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Order %d: Single customer mapping enabled but no customer email configured' ), $order_id ), 'api' );
			}
		}
		
		// No mapping applies
		return false;
	}


	// -----------------------------------------------------------------------
	// Catalog methods folded in from the retired Pro add-on
	// (ERP7Sync_API_JSON2_Pro): product export/import plumbing, attributes,
	// variants, stock, and image export.
	// -----------------------------------------------------------------------

	/**
	 * The price part of a variant's log line: the price written, or that none was.
	 *
	 * @param bool  $written Whether lst_price is in the write.
	 * @param float $price   The price written.
	 * @return string
	 */
	private function variant_price_log_text( $written, $price ) {
		return $written
			? sprintf( 'lst_price %.2f', (float) $price )
			: 'price left as it is in Odoo';
	}

	/**
	 * Add a variant's mapped custom fields to its product.product write.
	 *
	 * The template gets its mapped fields where $vals is built; variants are
	 * written separately, so without this a field mapping rule on the Odoo
	 * variant model never reached Odoo from a store that syncs over JSON-2.
	 * Same rule as the template: never over a key the sync computed itself.
	 *
	 * @param array      $vals          The product.product values about to be written.
	 * @param array|null $custom_fields Mapped fields from prepare_product_data().
	 * @param int        $woo_id        WooCommerce product or variation ID, for the log.
	 * @param mixed      $drop          Fields marked "only when creating", left out
	 *                                  because the variant was not created by this sync.
	 * @return array
	 */
	private function merge_variant_custom_fields( array $vals, $custom_fields, $woo_id, $drop = array() ) {
		if ( empty( $custom_fields ) || ! is_array( $custom_fields ) ) {
			return $vals;
		}
		$drop    = is_array( $drop ) ? array_flip( array_map( 'strval', $drop ) ) : array();
		$applied = 0;
		foreach ( $custom_fields as $field => $value ) {
			if ( array_key_exists( $field, $vals ) || isset( $drop[ $field ] ) ) {
				continue;
			}
			$vals[ $field ] = $value;
			$applied++;
		}
		if ( $applied && $this->logger ) {
			$this->logger->info(
				sprintf( erp7sync_log_text( 'WooCommerce #%d: applying %d custom mapped field(s) to product.product' ), absint( $woo_id ), $applied ),
				'api'
			);
		}
		return $vals;
	}

	/**
	 * Build attribute_line_ids for Odoo product template from WooCommerce attributes.
	 *
	 * @param array $attributes Array of attribute data from prepare_attributes_data.
	 * @return array|WP_Error Array of attribute_line_ids in Odoo format or WP_Error on failure.
	 */
	private function build_attribute_line_ids( $attributes ) {
		if ( empty( $attributes ) || ! is_array( $attributes ) ) {
			return array();
		}

		$attribute_line_ids = array();

		foreach ( $attributes as $attr ) {
			$attr_name = isset( $attr['name'] ) ? sanitize_text_field( $attr['name'] ) : '';
			$attr_options = isset( $attr['options'] ) && is_array( $attr['options'] ) ? $attr['options'] : array();

			if ( empty( $attr_name ) || empty( $attr_options ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Skipping invalid attribute: name=%s, options=%d' ), $attr_name, count( $attr_options ) ), 'api' );
				continue;
			}

			// Find or create attribute.
			$attribute_id = $this->find_or_create_attribute( $attr_name );
			if ( is_wp_error( $attribute_id ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Failed to find/create attribute "%s": %s' ), $attr_name, $attribute_id->get_error_message() ), 'api' );
				continue;
			}

			// Find or create attribute values.
			$value_ids = array();
			foreach ( $attr_options as $option_name ) {
				$option_name = sanitize_text_field( $option_name );
				if ( empty( $option_name ) ) {
					continue;
				}

				$value_id = $this->find_or_create_attribute_value( $attribute_id, $option_name );
				if ( is_wp_error( $value_id ) ) {
					$this->logger->error( sprintf( erp7sync_log_text( 'Failed to find/create attribute value "%s" for attribute "%s": %s' ), $option_name, $attr_name, $value_id->get_error_message() ), 'api' );
					continue;
				}

				$value_ids[] = absint( $value_id );
			}

			if ( ! empty( $value_ids ) ) {
				// Odoo format: [0, 0, {attribute_id: X, value_ids: [[6, 0, [Y, Z]]]}]
				$attribute_line_ids[] = array(
					0,
					0,
					array(
						'attribute_id' => absint( $attribute_id ),
						'value_ids'    => array( array( 6, 0, $value_ids ) ),
					),
				);
				$this->logger->info( sprintf( erp7sync_log_text( 'Created attribute line for "%s" (ID: %d) with %d values' ), $attr_name, $attribute_id, count( $value_ids ) ), 'api' );
			}
		}

		return $attribute_line_ids;
	}


	/**
	 * Find or create product attribute in Odoo.
	 *
	 * @param string $attribute_name Attribute name.
	 * @return int|WP_Error Attribute ID or WP_Error on failure.
	 */
	private function find_or_create_attribute( $attribute_name ) {
		// Search for existing attribute.
		$search_result = $this->search_read( 'product.attribute', array( array( 'name', '=', $attribute_name ) ), array( 'id' ), 1 );

		if ( is_wp_error( $search_result ) ) {
			return $search_result;
		}

		if ( ! empty( $search_result ) && isset( $search_result[0]['id'] ) ) {
			return absint( $search_result[0]['id'] );
		}

		// Create new attribute.
		$attribute_id = $this->create_record(
			'product.attribute',
			array(
				'name'          => sanitize_text_field( $attribute_name ),
				'create_variant' => 'always',
			)
		);

		if ( is_wp_error( $attribute_id ) ) {
			return $attribute_id;
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Created new attribute "%s" (ID: %d)' ), $attribute_name, $attribute_id ), 'api' );
		return absint( $attribute_id );
	}


	/**
	 * Find or create product attribute value in Odoo.
	 *
	 * @param int    $attribute_id Attribute ID.
	 * @param string $value_name   Value name.
	 * @return int|WP_Error Value ID or WP_Error on failure.
	 */
	private function find_or_create_attribute_value( $attribute_id, $value_name ) {
		// Search for existing value.
		$search_result = $this->search_read(
			'product.attribute.value',
			array(
				array( 'attribute_id', '=', absint( $attribute_id ) ),
				array( 'name', '=', sanitize_text_field( $value_name ) ),
			),
			array( 'id' ),
			1
		);

		if ( is_wp_error( $search_result ) ) {
			return $search_result;
		}

		if ( ! empty( $search_result ) && isset( $search_result[0]['id'] ) ) {
			return absint( $search_result[0]['id'] );
		}

		// Create new value.
		$value_id = $this->create_record(
			'product.attribute.value',
			array(
				'name'         => sanitize_text_field( $value_name ),
				'attribute_id' => absint( $attribute_id ),
			)
		);

		if ( is_wp_error( $value_id ) ) {
			return $value_id;
		}

		$this->logger->info( sprintf( erp7sync_log_text( 'Created new attribute value "%s" (ID: %d) for attribute %d' ), $value_name, $value_id, $attribute_id ), 'api' );
		return absint( $value_id );
	}


	/**
	 * Find product.template by SKU.
	 *
	 * @param string $sku SKU.
	 * @return int|null
	 */
	private function find_product_template_id_by_sku( $sku ) {
		if ( empty( $sku ) ) {
			return null;
		}

		$sku_field = $this->get_sku_mapping_field();
		$conditions = array( array( $sku_field, '=', $sku ) );

		// Add company condition if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					// The helper decides which companies may match: the
					// store's own, the ones above it, and the records no
					// company owns. Passed through as it comes, so one place
					// answers this for every lookup.
					$conditions[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$ids = $this->search_records( 'product.template', $conditions, 1 );
		if ( is_wp_error( $ids ) || empty( $ids ) ) {
			return null;
		}

		return absint( $ids[0] );
	}


	/**
	 * Find product.product variant by template and SKU.
	 *
	 * @param int    $template_id Template ID.
	 * @param string $sku SKU.
	 * @return int|null
	 */
	private function find_product_variant_id_by_template_and_sku( $template_id, $sku ) {
		if ( empty( $template_id ) ) {
			return null;
		}

		$domain = array( array( 'product_tmpl_id', '=', absint( $template_id ) ) );
		if ( ! empty( $sku ) ) {
			$sku_field = $this->get_sku_mapping_field();
			$domain[] = array( $sku_field, '=', $sku );
		}

		// Add company condition if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					// The helper decides which companies may match: the
					// store's own, the ones above it, and the records no
					// company owns. Passed through as it comes, so one place
					// answers this for every lookup.
					$domain[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$ids = $this->search_records( 'product.product', $domain, 1 );
		if ( is_wp_error( $ids ) || empty( $ids ) ) {
			return null;
		}

		return absint( $ids[0] );
	}


	/**
	 * Match variant by attribute combinations (for auto-generated variants).
	 * 
	 * This method matches WooCommerce variation attributes to Odoo variants by comparing
	 * attribute value combinations, not by SKU. This is needed because Odoo auto-generates
	 * variants from attributes before SKUs are assigned.
	 *
	 * @param int   $template_id Odoo template ID.
	 * @param array $variation_attributes WooCommerce variation attributes (attribute_name => value).
	 * @param array $product_attributes Product attributes data from prepare_attributes_data.
	 * @return int|null Matched variant ID or null if not found.
	 */
	private function find_variant_by_attributes( $template_id, $variation_attributes, $product_attributes ) {
		if ( empty( $template_id ) || empty( $variation_attributes ) || empty( $product_attributes ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Missing data for attribute matching: template=%d, var_attrs=%d, prod_attrs=%d' ), $template_id, count( $variation_attributes ), count( $product_attributes ) ), 'api' );
			return null;
		}

		$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Starting attribute matching for template %d. WC attributes: %s' ), $template_id, json_encode( $variation_attributes ) ), 'api' );

		// Get all variants for this template.
		$domain = array( array( 'product_tmpl_id', '=', absint( $template_id ) ) );

		// Add company condition if multi-company enabled (OPMC pattern)
		if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
				if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
					// The helper decides which companies may match: the
					// store's own, the ones above it, and the records no
					// company owns. Passed through as it comes, so one place
					// answers this for every lookup.
					$domain[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
				}
			}
		}

		$all_variant_ids = $this->search_records( 'product.product', $domain, 100 );

		// After creating a new template, Odoo may not yet expose variants via search; get them from the template.
		if ( ( is_wp_error( $all_variant_ids ) || empty( $all_variant_ids ) ) && ! empty( $template_id ) ) {
			$this->logger->info( sprintf( erp7sync_log_text( '[Variant] No variants from search for template %d, reading template product_variant_ids' ), $template_id ), 'api' );
			$template_read = $this->call_method( 'product.template', 'read', array(
				array( absint( $template_id ) ),
				array( 'fields' => array( 'product_variant_ids' ) ),
			) );
			if ( ! is_wp_error( $template_read ) && ! empty( $template_read[0]['product_variant_ids'] ) ) {
				$all_variant_ids = $template_read[0]['product_variant_ids'];
				$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Got %d variant ID(s) from template %d' ), count( $all_variant_ids ), $template_id ), 'api' );
			}
		}

		if ( is_wp_error( $all_variant_ids ) || empty( $all_variant_ids ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] No variants found for template %d' ), $template_id ), 'api' );
			return null;
		}

		$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Found %d variants for template %d' ), count( $all_variant_ids ), $template_id ), 'api' );

		// Read variants with their attribute value IDs.
		$variants = $this->search_read(
			'product.product',
			array( array( 'id', 'in', $all_variant_ids ) ),
			array( 'id', 'product_template_attribute_value_ids', 'display_name' ),
			count( $all_variant_ids )
		);

		if ( is_wp_error( $variants ) || empty( $variants ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Failed to read variants for template %d' ), $template_id ), 'api' );
			return null;
		}

		// CRITICAL FIX: We need to use product.template.attribute.value IDs, NOT product.attribute.value IDs!
		// Collect all product_template_attribute_value_ids from all variants.
		$all_template_value_ids = array();
		foreach ( $variants as $variant ) {
			$variant_value_ids = isset( $variant['product_template_attribute_value_ids'] ) && is_array( $variant['product_template_attribute_value_ids'] )
				? $variant['product_template_attribute_value_ids']
				: array();
			$all_template_value_ids = array_merge( $all_template_value_ids, $variant_value_ids );
		}
		// array_values(): a gapped array JSON-encodes as an object, which Odoo rejects.
		$all_template_value_ids = array_values( array_unique( $all_template_value_ids ) );
		
		$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Collected %d unique product.template.attribute.value IDs: %s' ), count( $all_template_value_ids ), implode( ', ', $all_template_value_ids ) ), 'api' );

		// Read product.template.attribute.value records to get their names.
		$template_value_map = array(); // Maps template value ID => name (lowercase).
		$template_value_names = array(); // Maps template value ID => original name (for logging).
		if ( ! empty( $all_template_value_ids ) ) {
			$template_values = $this->call_method(
				'product.template.attribute.value',
				'read',
				array(
					array( $all_template_value_ids ),
					array( 'fields' => array( 'id', 'name', 'attribute_id' ) ),
				)
			);

			if ( ! is_wp_error( $template_values ) && ! empty( $template_values ) && is_array( $template_values ) ) {
				foreach ( $template_values as $tv ) {
					if ( isset( $tv['id'] ) && isset( $tv['name'] ) ) {
						$tv_id = absint( $tv['id'] );
						$tv_name = trim( $tv['name'] );
						$template_value_map[ $tv_id ] = strtolower( $tv_name );
						$template_value_names[ $tv_id ] = $tv_name;
						$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Template value ID %d = "%s"' ), $tv_id, $tv_name ), 'api' );
					}
				}
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Failed to read product.template.attribute.value records. Error: %s' ), is_wp_error( $template_values ) ? $template_values->get_error_message() : 'Unknown' ), 'api' );
			}
		}

		// Build expected template value IDs from WooCommerce variation attributes.
		// Match WooCommerce attribute values to product.template.attribute.value names.
		$expected_value_ids = array();
		foreach ( $variation_attributes as $wc_attr_name => $wc_attr_value ) {
			$wc_attr_name_clean = strtolower( str_replace( 'pa_', '', $wc_attr_name ) );
			$wc_attr_value_clean = is_string( $wc_attr_value ) ? strtolower( trim( $wc_attr_value ) ) : '';
			$wc_attr_value_original = is_string( $wc_attr_value ) ? trim( $wc_attr_value ) : '';

			$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Mapping WC attr: name="%s" (clean="%s"), value="%s" (clean="%s")' ), $wc_attr_name, $wc_attr_name_clean, $wc_attr_value_original, $wc_attr_value_clean ), 'api' );

			// Try to get term name from slug if it's a term slug.
			$term_name = null;
			foreach ( $product_attributes as $attr_data ) {
				$attr_slug = isset( $attr_data['slug'] ) ? $attr_data['slug'] : '';
				$attr_name_clean = isset( $attr_data['name'] ) ? strtolower( $attr_data['name'] ) : '';
				
				if ( ! empty( $attr_slug ) && taxonomy_exists( $attr_slug ) && $attr_name_clean === $wc_attr_name_clean ) {
					// Try to find term by slug.
					$term = get_term_by( 'slug', $wc_attr_value_original, $attr_slug );
					if ( $term && ! is_wp_error( $term ) ) {
						$term_name = $term->name;
						$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Found term name "%s" for slug "%s"' ), $term_name, $wc_attr_value_original ), 'api' );
					}
					break;
				}
			}

			// Match against template value names (case-insensitive).
			$matched_template_value_id = null;
			$search_values = array();
			if ( $term_name ) {
				$search_values[] = strtolower( $term_name );
				$search_values[] = $term_name;
			}
			$search_values[] = $wc_attr_value_clean;
			$search_values[] = $wc_attr_value_original;
			$search_values = array_unique( $search_values );

			foreach ( $template_value_map as $template_value_id => $template_value_name ) {
				foreach ( $search_values as $search_value ) {
					if ( strtolower( $search_value ) === $template_value_name ) {
						$matched_template_value_id = $template_value_id;
						$original_name = isset( $template_value_names[ $template_value_id ] ) ? $template_value_names[ $template_value_id ] : $template_value_name;
						$this->logger->info( sprintf( erp7sync_log_text( '[Variant] ✓ Matched template value ID %d (name="%s") to WC value "%s"' ), $template_value_id, $original_name, $search_value ), 'api' );
						break 2;
					}
				}
			}

			if ( $matched_template_value_id ) {
				$expected_value_ids[] = $matched_template_value_id;
			} else {
				$available_names = array();
				foreach ( $template_value_names as $id => $name ) {
					$available_names[] = sprintf( '%d:"%s"', $id, $name );
				}
				$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Could not match WC attr "%s" = "%s" to any template value. Searched: %s. Available template values: %s' ), $wc_attr_name_clean, $wc_attr_value_original, implode( ', ', $search_values ), implode( ', ', $available_names ) ), 'api' );
			}
		}

		if ( empty( $expected_value_ids ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Could not map WooCommerce attributes to Odoo value IDs for template %d. WC attrs: %s' ), $template_id, json_encode( $variation_attributes ) ), 'api' );
			return null;
		}

		$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Expected value IDs: %s' ), implode( ', ', $expected_value_ids ) ), 'api' );

		// Sort for comparison (case-insensitive matching).
		sort( $expected_value_ids );

		// Match variants by comparing attribute value ID sets.
		foreach ( $variants as $variant ) {
			$variant_id = absint( $variant['id'] );
			$variant_display_name = isset( $variant['display_name'] ) ? $variant['display_name'] : 'Unknown';
			$variant_value_ids = isset( $variant['product_template_attribute_value_ids'] ) && is_array( $variant['product_template_attribute_value_ids'] )
				? $variant['product_template_attribute_value_ids']
				: array();

			if ( empty( $variant_value_ids ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Variant %d (%s) has no attribute value IDs' ), $variant_id, $variant_display_name ), 'api' );
				continue;
			}

			// Sort for comparison.
			$variant_value_ids_sorted = array_map( 'absint', $variant_value_ids );
			sort( $variant_value_ids_sorted );

			$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Checking variant %d (%s): value IDs=%s' ), $variant_id, $variant_display_name, implode( ', ', $variant_value_ids_sorted ) ), 'api' );

			// Compare arrays (both should have same length and same values).
			if ( count( $expected_value_ids ) === count( $variant_value_ids_sorted ) ) {
				$match = true;
				foreach ( $expected_value_ids as $idx => $expected_id ) {
					if ( ! isset( $variant_value_ids_sorted[ $idx ] ) || absint( $variant_value_ids_sorted[ $idx ] ) !== absint( $expected_id ) ) {
						$match = false;
						break;
					}
				}

				if ( $match ) {
					$matched_id = absint( $variant['id'] );
					$this->logger->info( sprintf( erp7sync_log_text( '[Variant] ✓ Matched variant %d (%s) by attributes (value IDs: %s)' ), $matched_id, $variant_display_name, implode( ',', $expected_value_ids ) ), 'api' );
					return $matched_id;
				}
			}
		}

		$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] No matching variant found. Expected IDs: %s. Checked %d variants.' ), implode( ', ', $expected_value_ids ), count( $variants ) ), 'api' );
		return null;
	}


	/**
	 * Get default stock location ID from warehouse setting.
	 *
	 * @return int|false Stock location ID or false on failure.
	 */
	private function get_default_stock_location_id() {
		// Get warehouse from unified settings
		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		$warehouse_id = $unified_settings['warehouse'] ?? '';
		
		$this->logger->info( 
			sprintf( erp7sync_log_text( '[Warehouse] Setting value: %s' ), $warehouse_id ? $warehouse_id : 'not set' ), 
			'product' 
		);
		
		if ( empty( $warehouse_id ) ) {
			$this->logger->info( erp7sync_log_text( '[Warehouse] No warehouse setting found, trying to get default warehouse' ), 'product' );
			
			// Try to get first available warehouse.
			$warehouses_result = $this->get_warehouses();
			if ( ! is_wp_error( $warehouses_result ) && isset( $warehouses_result['data'] ) && ! empty( $warehouses_result['data'] ) ) {
				$first_warehouse = $warehouses_result['data'][0];
				if ( isset( $first_warehouse['stock_location'] ) && isset( $first_warehouse['stock_location']['id'] ) ) {
					$location_id = absint( $first_warehouse['stock_location']['id'] );
					$this->logger->info( 
						sprintf( erp7sync_log_text( '[Warehouse] Using default warehouse location ID: %d' ), $location_id ), 
						'product' 
					);
					return $location_id;
				}
			}
			$this->logger->warning( erp7sync_log_text( '[Warehouse] Could not find default warehouse location' ), 'product' );
			return false;
		}

		$this->logger->info( sprintf( erp7sync_log_text( '[Warehouse] Fetching location for warehouse ID: %s' ), $warehouse_id ), 'product' );

		// Get warehouse details to extract stock location.
		$warehouse_data = $this->search_read( 
			'stock.warehouse', 
			array( array( 'id', '=', absint( $warehouse_id ) ) ),
			array( 'lot_stock_id' ),
			1
		);

		if ( is_wp_error( $warehouse_data ) ) {
			$this->logger->error( 
				sprintf( erp7sync_log_text( '[Warehouse] Error fetching warehouse %d: %s' ), $warehouse_id, $warehouse_data->get_error_message() ), 
				'product' 
			);
			return false;
		}

		if ( empty( $warehouse_data ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Warehouse] Warehouse %d not found in Odoo' ), $warehouse_id ), 'product' );
			return false;
		}

		if ( isset( $warehouse_data[0]['lot_stock_id'] ) ) {
			$location_id = is_array( $warehouse_data[0]['lot_stock_id'] ) 
				? absint( $warehouse_data[0]['lot_stock_id'][0] ) 
				: absint( $warehouse_data[0]['lot_stock_id'] );
			
			$this->logger->info( 
				sprintf( erp7sync_log_text( '[Warehouse] Found location ID %d from warehouse %d' ), $location_id, $warehouse_id ), 
				'product' 
			);
			return $location_id;
		}

		$this->logger->warning( sprintf( erp7sync_log_text( '[Warehouse] Warehouse %d has no lot_stock_id' ), $warehouse_id ), 'product' );
		return false;
	}


	/**
	 * Import inventory data for a product template (stock/price use-cases).
	 *
	 * Separate entry-point so inventory-specific middleware request options
	 * (like headers) can be applied without impacting full product imports.
	 *
	 * @param int    $template_id   Product template ID.
	 * @param array  $warehouses    Array of warehouse IDs (optional).
	 * @param string $quantity_type 'on_hand' or 'available' (optional, defaults to 'available').
	 * @return array|WP_Error Product/inventory data or WP_Error on failure.
	 */
	public function import_inventory( $template_id, $warehouses = array(), $quantity_type = 'available' ) {
		$template_id = absint( $template_id );
		if ( ! $template_id ) {
			return new WP_Error( 'invalid_template_id', __( 'Invalid product template ID', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$payload = array(
			'warehouses'    => is_array( $warehouses ) ? array_values( array_filter( array_map( 'absint', $warehouses ) ) ) : array(),
			'quantity_type' => is_string( $quantity_type ) ? $quantity_type : 'available',
		);

		// Use dedicated middleware stock endpoint for inventory.
		$query    = http_build_query( $payload, '', '&', PHP_QUERY_RFC3986 );
		$endpoint = '/products/' . $template_id . '/stock' . ( $query ? ( '?' . $query ) : '' );
		return $this->middleware_request( 'GET', $endpoint, array(), 1 );
	}

	/**
	 * Read stock for MANY templates in one request.
	 *
	 * The per-template endpoint costs a full Odoo round trip each — measured at
	 * ~400ms with almost no variance, so the trip, not the work, is the cost. The
	 * service answers a whole batch from a single Odoo read, which turns a
	 * catalogue sync from N round trips into a handful.
	 *
	 * @param int[]  $template_ids  Odoo product.template IDs.
	 * @param array  $warehouses    Warehouse IDs to scope quantities to.
	 * @param string $quantity_type Quantity field to read.
	 * @return array|WP_Error Connector response (job id when queued).
	 */
	/**
	 * Read MANY product templates for import in one request.
	 *
	 * The per-template path costs about eight Odoo round trips per product — the
	 * template, its variants, attribute lines, attribute values and a pricelist
	 * lookup. The service answers a whole batch from two reads instead, and omits
	 * products this plugin cannot import (variable products whose variants have no
	 * default_code), so their payloads — base64 images included — never cross the
	 * wire only to be refused here.
	 *
	 * @param int[] $template_ids Odoo product.template IDs.
	 * @return array|WP_Error Connector response (job id when queued).
	 */
	/**
	 * Odoo write_date at the last successful import, keyed by Odoo template id.
	 *
	 * Only products that already carry their image are listed: a matching
	 * write_date on a product with no image would skip the one fetch that would
	 * have given it one.
	 *
	 * @param int[] $template_ids Odoo template ids being imported.
	 * @return array<string,string> template id => write_date
	 */
	protected function collect_image_state_for_templates( array $template_ids ) {
		global $wpdb;
		if ( empty( $template_ids ) ) {
			return array();
		}
		$ids_sql = implode( ',', array_map( 'absint', $template_ids ) );

		// One query: the mapping, the stored write_date and whether a featured
		// image exists. Doing this per product would be 3 meta reads each.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			"SELECT tpl.meta_value AS template_id, wd.meta_value AS write_date
			 FROM {$wpdb->postmeta} tpl
			 INNER JOIN {$wpdb->postmeta} wd
			     ON wd.post_id = tpl.post_id AND wd.meta_key = '_erp7sync_odoo_write_date'
			 INNER JOIN {$wpdb->postmeta} img
			     ON img.post_id = tpl.post_id AND img.meta_key = '_thumbnail_id' AND img.meta_value <> ''
			 WHERE tpl.meta_key = '_odoo_product_id'
			   AND tpl.meta_value IN ({$ids_sql})
			   AND wd.meta_value <> ''",
			ARRAY_A
		);

		$state = array();
		foreach ( (array) $rows as $row ) {
			$tid = absint( $row['template_id'] );
			if ( $tid > 0 ) {
				$state[ (string) $tid ] = sanitize_text_field( (string) $row['write_date'] );
			}
		}
		return $state;
	}

	/**
	 * Odoo fields the field mapping rules need an import to read.
	 *
	 * Only fields Odoo is known to have, from the cached field list, are asked
	 * for: one unknown name makes Odoo reject the whole read, and with it the
	 * batch. Media fields are left out; the import extras step reads those.
	 *
	 * @param string $model product.template or product.product.
	 * @return string[]
	 */
	protected function mapped_import_fields( $model ) {
		if ( ! function_exists( 'erp7sync_fm_import_fields' ) ) {
			return array();
		}
		$wanted = erp7sync_fm_import_fields( $model, false );
		if ( empty( $wanted ) ) {
			return array();
		}
		$known = function_exists( 'erp7sync_get_odoo_fields' ) ? erp7sync_get_odoo_fields( $model ) : array();
		if ( empty( $known ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Field mapping: the %s field list is unavailable, so mapped fields are not read on this import.' ), $model ), 'product-import' );
			return array();
		}
		return array_values( array_intersect( $wanted, array_keys( $known ) ) );
	}

	public function import_products_bulk( $template_ids ) {
		$template_ids = is_array( $template_ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) ) : array();
		if ( empty( $template_ids ) ) {
			return new WP_Error( 'invalid_template_ids', __( 'No valid product template IDs provided', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Images do not travel in the import callback. Odoo returns image_1920 as
		// base64, so ten products with real photos make a callback of several
		// megabytes, and a store behind nginx's default client_max_body_size (1 MB)
		// or a low post_max_size turns it away before WordPress sees it. The
		// callback never lands, its rows wait for ever, and a live store's import
		// stalled at the same batches on every run. The main image is fetched
		// afterwards by the import extras step instead, as the response to a
		// request this site makes, which those limits do not apply to.
		//
		// erp7sync_import_images_inline restores the single pass for a store whose
		// server is known to accept large requests.
		$include_images = 'yes' === erp7sync_get_setting( 'product_import_include_images', 'yes' )
			&& erp7sync_import_images_inline();

		// Images are the most expensive thing this integration moves: Odoo returns
		// them base64, so re-fetching one that has not changed wastes the transfer
		// and the Odoo response time even though WordPress will discard it.
		//
		// Tell the connector what we already hold — the Odoo write_date at the last
		// successful import, for products that actually have their image — so it can
		// read the templates (cheap) and then fetch images only for the ones whose
		// write_date has moved. The comparison has to happen there, because until
		// the templates are read nobody knows the current write_date.
		$image_state = array();
		if ( $include_images ) {
			$image_state = $this->collect_image_state_for_templates( $template_ids );
		}

		// Price and stock are not asked for: the product import does not write
		// them, the inventory sync owns them, and a field nobody reads is payload
		// on every template and every variant of every batch. The one use the
		// import has for a price, "Hide Products Priced 0", asks for the product's
		// own price below, with the other extra fields. A connector that
		// predates this flag ignores it and returns the fields anyway, which is
		// harmless — they are simply unused.
		$body = array(
			'template_ids'    => $template_ids,
			'include_images'  => $include_images,
			'image_field'     => function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920',
			'image_state'     => (object) $image_state,
			'include_pricing' => false,
			// Which products have a main image, and which one, so the image step
			// only downloads what is new. Ignored by a connector that predates it.
			'image_checksums' => ! $include_images && function_exists( 'erp7sync_deferred_image_import_enabled' ) && erp7sync_deferred_image_import_enabled(),
		);

		// The Odoo field holding a product's other categories, when this store
		// has one. A connector that predates this ignores it and sends the main
		// category only, exactly as before.
		$erp7sync_category_field = function_exists( 'erp7sync_product_import_extra_category_field' )
			? erp7sync_product_import_extra_category_field()
			: '';
		// Unless Odoo is known not to have it: an Odoo without the Website app
		// has no public_categ_ids, refuses the whole read, and the connector
		// reads again without every extra field, the ready field and the tags
		// included. Left out, the products simply keep the categories they have,
		// as they do whenever the extra categories are not known. When nobody
		// could ask Odoo, it is sent as before.
		if ( '' !== $erp7sync_category_field && function_exists( 'erp7sync_odoo_has_product_template_field' )
			&& false === erp7sync_odoo_has_product_template_field( $erp7sync_category_field ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( 'Product import: Odoo has no field %s, so extra categories are not read. Install the Website app in Odoo, or change the Extra Category Field.' ), $erp7sync_category_field ), 'product-import' );
			$erp7sync_category_field = '';
		}
		if ( '' !== $erp7sync_category_field ) {
			$body['category_field'] = $erp7sync_category_field;
		}

		// Fields the field mapping rules import. A connector that predates this
		// ignores it and the mapped fields simply are not read.
		$extra_template = $this->mapped_import_fields( 'product.template' );
		$extra_variant  = $this->mapped_import_fields( 'product.product' );
		// The tags, asked for the same way. The connector's field list has never
		// held them, so a batched import brought no tags at all, new products or
		// updates. A connector that predates extra_fields still sends none.
		$erp7sync_tag_field = $this->product_import_tag_field();
		if ( '' !== $erp7sync_tag_field && ! in_array( $erp7sync_tag_field, $extra_template, true ) ) {
			$extra_template[] = $erp7sync_tag_field;
		}
		// The ready field too, so each product is judged when it is written and
		// not only when the run listed it. A connector that predates
		// extra_fields leaves it out, and the list decides alone, as before.
		$erp7sync_ready_field = $this->product_import_ready_field();
		if ( '' !== $erp7sync_ready_field && ! in_array( $erp7sync_ready_field, $extra_template, true ) ) {
			$extra_template[] = $erp7sync_ready_field;
		}
		// The product's price, only to decide whether "Hide Products Priced 0"
		// hides it: without it, a product set to 0 in Odoo stayed on sale until
		// the price sync ran. Asked for only where Odoo's price is the shop's
		// price, and not for the sizes, because only simple products are hidden.
		// The import still never writes it.
		if ( 'yes' === erp7sync_get_setting( 'product_import_hide_zero_price', 'no' )
			&& function_exists( 'erp7sync_odoo_price_is_shop_price' ) && erp7sync_odoo_price_is_shop_price()
			&& ! in_array( 'list_price', $extra_template, true ) ) {
			$extra_template[] = 'list_price';
		}
		if ( ! empty( $extra_template ) || ! empty( $extra_variant ) ) {
			$body['extra_fields'] = array(
				'template' => $extra_template,
				'variant'  => $extra_variant,
			);
		}

		// Odoo's text in the shop's other languages, for a WPML or Polylang shop
		// that asked for it. A connector that predates this ignores it and the
		// import is the same as before, in one language.
		$erp7sync_translation_langs = function_exists( 'erp7sync_ml_language_pairs' ) ? array_values( array_unique( erp7sync_ml_language_pairs() ) ) : array();
		if ( ! empty( $erp7sync_translation_langs ) ) {
			$body['translation_langs'] = $erp7sync_translation_langs;
		}

		return $this->middleware_request( 'POST', '/products/import/bulk', $body, 1 );
	}

	/**
	 * Stock and price for a batch of templates.
	 *
	 * The sync queues the request and takes the answer by callback. Health →
	 * Compare with Odoo cannot wait for a callback, so it passes $queue = 0 and
	 * the connector answers in the same request; the read is the same either way.
	 *
	 * @param int[]  $template_ids  Odoo product.template ids.
	 * @param int[]  $warehouses    Warehouses to count stock in.
	 * @param string $quantity_type available|on_hand.
	 * @param int    $queue         1 to queue (the sync), 0 to answer now.
	 * @return array|WP_Error
	 */
	public function import_inventory_bulk( $template_ids, $warehouses = array(), $quantity_type = 'available', $queue = 1 ) {
		$template_ids = is_array( $template_ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) ) : array();
		if ( empty( $template_ids ) ) {
			return new WP_Error( 'invalid_template_ids', __( 'No valid product template IDs provided', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$payload = array(
			'template_ids'  => $template_ids,
			'warehouses'    => is_array( $warehouses ) ? array_values( array_filter( array_map( 'absint', $warehouses ) ) ) : array(),
			'quantity_type' => is_string( $quantity_type ) ? $quantity_type : 'available',
		);

		return $this->middleware_request( 'POST', '/products/stock/bulk', $payload, $queue ? 1 : 0 );
	}


	/**
	 * The featured image an export has to send, or null when there is nothing to send.
	 *
	 * Settings (Products → Media):
	 * - product_export_images ('yes' default): master toggle for image export.
	 * - product_export_images_update ('yes' default): also refresh the image on
	 *   re-exports; when 'no', the image is only set for newly created templates.
	 *
	 * Re-uploads are skipped when the same attachment was already exported
	 * (tracked via _erp7sync_exported_image_id product meta).
	 *
	 * @param WC_Product $product              WooCommerce product.
	 * @param int        $template_id          Odoo product.template ID.
	 * @param bool       $template_was_created Whether the template was just created.
	 * @return array|null|WP_Error array( 'attachment' => int, 'data' => string ), null, or WP_Error when it cannot be read.
	 */
	protected function featured_image_to_export( $product, $template_id, $template_was_created ) {
		if ( ! $product || ! $template_id ) {
			return null;
		}

		$unified_settings = get_option( 'erp7sync_integration_settings', array() );
		if ( ( $unified_settings['product_export_images'] ?? 'yes' ) !== 'yes' ) {
			return null;
		}
		$update_on_reexport = ( $unified_settings['product_export_images_update'] ?? 'yes' ) === 'yes';
		if ( ! $template_was_created && ! $update_on_reexport ) {
			return null;
		}

		$attachment_id = (int) $product->get_image_id();
		if ( $attachment_id <= 0 ) {
			return null; // No featured image.
		}

		// Skip when this exact attachment was already exported (unless the
		// template is brand new — a fresh template always needs its image).
		if ( ! $template_was_created && (int) get_post_meta( $product->get_id(), '_erp7sync_exported_image_id', true ) === $attachment_id ) {
			return null;
		}

		$data = $this->read_image_for_export( $attachment_id );
		if ( null === $data ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Image] Could not read featured image (attachment %d) for product %d; skipping image export.' ), $attachment_id, $product->get_id() ), 'api' );
			return new WP_Error(
				'image_unreadable',
				sprintf( 'Could not read featured image (attachment %d) for product %d', $attachment_id, $product->get_id() )
			);
		}
		if ( is_int( $data ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( '[Image] Featured image (attachment %d) for product %d is still too large after resize (%d bytes); skipping.' ), $attachment_id, $product->get_id(), $data ),
				'api'
			);
			return null;
		}

		return array(
			'attachment' => $attachment_id,
			'data'       => $data,
		);
	}

	/**
	 * An attachment's bytes as an export sends them, shrunk when they are large.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|int|null The bytes, their size when still too large to send, or null when unreadable.
	 */
	protected function read_image_for_export( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		$data = ( $file && file_exists( $file ) ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.

		if ( false === $data || '' === $data ) {
			$image_url = wp_get_attachment_image_url( $attachment_id, 'full' );
			if ( $image_url ) {
				$response = wp_remote_get( $image_url, array( 'timeout' => 20 ) );
				if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
					$data = wp_remote_retrieve_body( $response );
				}
			}
		}
		if ( empty( $data ) ) {
			return null;
		}

		$data = $this->maybe_shrink_image_payload( $data );
		$max  = max( 1024, (int) apply_filters( 'erp7sync_product_export_image_max_bytes', 4 * 1024 * 1024 ) );

		return strlen( $data ) > $max ? strlen( $data ) : $data;
	}

	/**
	 * Export the WooCommerce featured image to the Odoo template as image_1920,
	 * as a SEPARATE write call after the template create/update.
	 *
	 * See featured_image_to_export() for when there is something to send.
	 *
	 * @param WC_Product $product              WooCommerce product.
	 * @param int        $template_id          Odoo product.template ID.
	 * @param bool       $template_was_created Whether the template was just created.
	 * @return true|WP_Error True when written or skipped; WP_Error when a write was needed and failed.
	 */
	protected function maybe_export_product_image( $product, $template_id, $template_was_created ) {
		$featured = $this->featured_image_to_export( $product, $template_id, $template_was_created );
		if ( null === $featured || is_wp_error( $featured ) ) {
			return null === $featured ? true : $featured;
		}

		return $this->write_product_images( $product, $template_id, $featured, array() );
	}

	/**
	 * Send images to a template in one write: the main image, gallery changes, or both.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $template_id Odoo product.template ID.
	 * @param array|null $featured    From featured_image_to_export(). On Odoo 20 with a gallery change it
	 *                                says where it goes: 'row', the product.image to update, or
	 *                                'sequence', to add it as a new first image.
	 * @param array      $commands    Odoo x2many commands for product_template_image_ids.
	 * @return true|WP_Error
	 */
	protected function write_product_images( $product, $template_id, $featured, array $commands ) {
		$vals = array();
		if ( $featured ) {
			$image = base64_encode( $featured['data'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Odoo expects base64 image payloads.
			if ( isset( $featured['row'] ) ) {
				array_unshift( $commands, array( 1, (int) $featured['row'], array( 'image_1920' => $image ) ) );
			} elseif ( isset( $featured['sequence'] ) ) {
				array_unshift(
					$commands,
					array(
						0,
						0,
						array(
							'name'       => $this->gallery_image_name( $featured['attachment'], $product ),
							'sequence'   => (int) $featured['sequence'],
							'image_1920' => $image,
						),
					)
				);
			} else {
				$vals['image_1920'] = $image;
			}
		}
		if ( $commands ) {
			$vals['product_template_image_ids'] = $commands;
		}
		if ( ! $vals ) {
			return true;
		}

		// Sent once: a (0, 0, vals) command adds an image, and sending it again
		// after a lost answer would add it twice.
		$write = $commands
			? $this->write_record_once( 'product.template', $template_id, $vals )
			: $this->update_record( 'product.template', $template_id, $vals );
		if ( is_wp_error( $write ) ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Image] Failed to set image on template %d: %s' ), $template_id, $write->get_error_message() ), 'api' );
			return $write;
		}

		if ( $featured ) {
			update_post_meta( $product->get_id(), '_erp7sync_exported_image_id', $featured['attachment'] );
			$this->remember_exported_main_image( $product->get_id(), $template_id, $featured['data'] );
			$this->logger->info( sprintf( erp7sync_log_text( '[Image] Exported featured image (attachment %d) to template %d.' ), $featured['attachment'], $template_id ), 'api' );
		}
		return true;
	}

	/**
	 * Record that Odoo's main image is the one this store just sent.
	 *
	 * In the terms the import compares by. Without it the next import took the
	 * picture for a new one, downloaded it and put the copy in the shop's own
	 * image's place, and the next export then sent that copy back.
	 *
	 * @param int    $product_id  WooCommerce product ID.
	 * @param int    $template_id Odoo product.template ID.
	 * @param string $data        The image as sent.
	 * @return void
	 */
	private function remember_exported_main_image( $product_id, $template_id, $data ) {
		$checksum = sha1( $data );

		// Odoo shrinks a picture over 1920 pixels and keeps the result, so its
		// checksum has to be read back. Only where an import would compare it.
		$size = getimagesizefromstring( $data );
		if ( ( ! $size || max( $size[0], $size[1] ) > 1920 )
			&& erp7sync_deferred_image_import_enabled()
			&& 'yes' === erp7sync_get_setting( 'product_import_update', 'no' )
			&& erp7sync_product_update_field_on( 'images' ) ) {
			$kept = $this->fetch_image_checksums( array( $template_id ) );
			if ( ! empty( $kept[ $template_id ] ) ) {
				$checksum = $kept[ $template_id ];
			}
		}

		update_post_meta( $product_id, '_erp7sync_image_checksum', $checksum );
		update_post_meta( $product_id, '_erp7sync_image_size', erp7sync_product_import_image_field() );
		update_post_meta( $product_id, '_odoo_image_hash', md5( base64_encode( $data ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Compared with Odoo's base64 image data.
	}

	/**
	 * Send the WooCommerce product gallery to Odoo's extra product images.
	 *
	 * Built to cost the API as little as possible:
	 * - A gallery that has not changed since it was sent is recognised from a
	 *   fingerprint kept on the product: no call at all.
	 * - A new product's featured image and gallery go in one write, then one small
	 *   read learns the ids Odoo gave them.
	 * - A gallery that changed adds one small read before the write. Only images
	 *   that are new or were edited are uploaded; removing or reordering sends none.
	 *
	 * Images someone added in Odoo are never removed. On Odoo 20 the first extra
	 * image is the product's main image, so the gallery always goes after it.
	 *
	 * @param WC_Product $product              WooCommerce product.
	 * @param int        $template_id          Odoo product.template ID.
	 * @param bool       $template_was_created Whether the template was just created.
	 * @return bool|WP_Error True when it wrote, the featured image included if that was due;
	 *                       false when there was nothing to do; WP_Error to try again later.
	 */
	protected function maybe_export_product_gallery( $product, $template_id, $template_was_created ) {
		if ( ! $product || ! $template_id || ! erp7sync_gallery_export_enabled() ) {
			return false;
		}
		if ( ! $template_was_created && 'yes' !== erp7sync_get_setting( 'product_export_images_update', 'yes' ) ) {
			return false;
		}
		// Without a featured image there is no main image to put the gallery
		// after, and Odoo 20 would make the first gallery picture the main one.
		$featured_id = (int) $product->get_image_id();
		if ( $featured_id <= 0 ) {
			return false;
		}

		$product_id = $product->get_id();
		$files      = $this->gallery_files_to_export( $product, $featured_id );
		$signature  = md5( (string) wp_json_encode( array( (int) $template_id, $files ) ) );
		if ( hash_equals( $signature, (string) get_post_meta( $product_id, '_erp7sync_exported_gallery', true ) ) ) {
			return false;
		}

		$map = get_post_meta( $product_id, '_erp7sync_gallery_map', true );
		$map = is_array( $map ) ? $map : array();
		if ( ! $files && ! array_filter( array_column( $map, 'exported' ) ) ) {
			update_post_meta( $product_id, '_erp7sync_exported_gallery', $signature );
			return false;
		}

		$fields = $this->detect_ecommerce_fields();
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( '' === $fields['gallery'] ) {
			// Not recorded as sent: the gallery goes once the module is installed.
			if ( ! get_transient( 'erp7sync_gallery_export_no_module' ) ) {
				set_transient( 'erp7sync_gallery_export_no_module', 1, 12 * HOUR_IN_SECONDS );
				$this->logger->warning( erp7sync_log_text( 'Product galleries are not sent: this Odoo has no extra product images. They need the eCommerce (Website Sale) module.' ), 'product' );
			}
			return false;
		}

		$pending = get_post_meta( $product_id, '_erp7sync_exported_gallery_pending', true );
		$pending = is_array( $pending ) ? $pending : array();

		// A template created a moment ago holds nothing yet, unless an earlier
		// attempt was cut off before its answer arrived.
		$rows = array();
		if ( ! $template_was_created || $pending ) {
			$rows = $this->read_gallery_rows( $template_id );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
		}

		$leads = $this->main_image_leads_gallery();
		$main  = $leads && $rows ? (int) array_key_first( $rows ) : 0;
		$map   = $this->claim_exported_gallery_rows( array_intersect_key( $map, $rows ), $rows, $pending, $main );
		if ( $pending ) {
			// Kept before anything else is sent: the note below is about to be
			// written over, and these images must not be added a second time.
			update_post_meta( $product_id, '_erp7sync_gallery_map', $map );
		}

		// Someone deleted the main image in Odoo 20, so one of the pictures we sent
		// moved up in its place. Setting image_1920 would overwrite that picture:
		// the featured image goes in as a new first row instead.
		$main_lost  = $main && ! empty( $map[ $main ]['exported'] );
		$needs_main = $leads && ( ! $rows || $main_lost );
		$featured   = $this->featured_image_to_export( $product, $template_id, $template_was_created || $needs_main );
		if ( is_wp_error( $featured ) ) {
			return $featured;
		}
		if ( $needs_main && ! $featured ) {
			return false;
		}
		if ( $main_lost ) {
			$featured['sequence'] = $rows[ $main ]['sequence'] - 1;
		} elseif ( $main && $featured ) {
			// Odoo 20 given image_1920 together with gallery changes adds a second
			// main image and leaves the old one behind as an extra picture. The row
			// that holds it is updated instead.
			$featured['row'] = $main;
		}

		// Which of the gallery images Odoo already has.
		$row_of = array();
		foreach ( $map as $odoo_id => $entry ) {
			$attachment = absint( $entry['attachment'] ?? 0 );
			if ( ! $attachment || ! isset( $files[ $attachment ] ) ) {
				continue;
			}
			if ( (int) $odoo_id === $main && ! $main_lost ) {
				// A copy of the main image an earlier version imported into the gallery.
				unset( $files[ $attachment ] );
			} elseif ( ! isset( $row_of[ $attachment ] ) ) {
				$row_of[ $attachment ] = (int) $odoo_id;
			}
		}
		$this->adopt_matching_gallery_rows( $map, $row_of, $files, $rows, $main );

		$commands = array();
		foreach ( $map as $odoo_id => $entry ) {
			if ( ! empty( $entry['exported'] ) && ! isset( $files[ absint( $entry['attachment'] ) ] ) ) {
				$commands[] = array( 2, (int) $odoo_id, 0 );
				unset( $map[ $odoo_id ] );
			}
		}

		// Our images follow the main one, or whatever is there when none is ours yet.
		$last = array( 0, 0 );
		if ( $rows && ! $row_of ) {
			$last = array( max( array_column( $rows, 'sequence' ) ), PHP_INT_MAX );
		} elseif ( $main ) {
			$last = array( $rows[ $main ]['sequence'] - ( $main_lost ? 1 : 0 ), $main_lost ? 0 : $main );
		}

		$featured_file = get_attached_file( $featured_id );
		$featured_sum  = $featured_file && file_exists( $featured_file ) ? sha1_file( $featured_file ) : '';
		$image_field   = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';
		$max_request   = max( MB_IN_BYTES, (int) apply_filters( 'erp7sync_gallery_export_request_bytes', 5 * MB_IN_BYTES ) );
		$bytes         = $featured ? strlen( $featured['data'] ) : 0;
		$pending       = array();
		$changed       = (bool) $commands;
		$sent          = 0;

		foreach ( $files as $attachment => $file ) {
			$row  = $row_of[ $attachment ] ?? 0;
			$vals = array();
			$here = $row ? array( $rows[ $row ]['sequence'], $row ) : null;
			if ( ! $here || $here <= $last ) {
				$here             = array( $last[0] + 10, PHP_INT_MAX );
				$vals['sequence'] = $here[0];
			}

			// Upload it only when Odoo does not have it, or has it from before an edit.
			if ( ! $row || ( isset( $map[ $row ]['file'] ) && $map[ $row ]['file'] !== $file ) ) {
				$path = get_attached_file( $attachment );
				if ( ! $row && '' !== $featured_sum && $path && file_exists( $path ) && sha1_file( $path ) === $featured_sum ) {
					continue; // The featured image again: Odoo has it as the main image.
				}
				$data = $this->read_image_for_export( $attachment );
				if ( ! is_string( $data ) ) {
					$this->logger->warning(
						sprintf( erp7sync_log_text( '[Image] Gallery image (attachment %1$d) of product %2$d was not sent: %3$s.' ), $attachment, $product_id, null === $data ? 'the file could not be read' : 'still too large after resizing' ),
						'api'
					);
					continue;
				}
				// The connector refuses a request over 10 MB, so a large gallery
				// goes in a few writes rather than one.
				if ( $bytes && $bytes + strlen( $data ) > $max_request ) {
					$write = $this->write_gallery_batch( $product, $template_id, $featured, $commands, $pending );
					if ( is_wp_error( $write ) ) {
						return $write;
					}
					$featured = null;
					$commands = array();
					$bytes    = 0;
				}
				$vals['image_1920'] = base64_encode( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Odoo expects base64 image payloads.
				$bytes             += strlen( $data );
				++$sent;
			}

			$last = $here;
			if ( $row ) {
				if ( $vals ) {
					$commands[] = array( 1, $row, $vals );
					$changed    = true;
				}
				$map[ $row ]['file'] = $file;
				continue;
			}

			$vals['name'] = $this->gallery_image_name( $attachment, $product );
			$commands[]   = array( 0, 0, $vals );
			$changed      = true;
			$pending[]    = array(
				'name'       => $vals['name'],
				'sequence'   => $vals['sequence'],
				'attachment' => $attachment,
				'file'       => $file,
				'image_size' => $image_field,
			);
		}

		$write = $this->write_gallery_batch( $product, $template_id, $featured, $commands, $pending );
		if ( is_wp_error( $write ) ) {
			return $write;
		}

		if ( $changed ) {
			// Learn the new ids, and the new write dates so that an import knows
			// these pictures came from here and does not fetch them back.
			$rows = $this->read_gallery_rows( $template_id );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$main = $leads && $rows ? (int) array_key_first( $rows ) : 0;
			$map  = $this->claim_exported_gallery_rows( array_intersect_key( $map, $rows ), $rows, $pending, $main );
			foreach ( $map as $odoo_id => $entry ) {
				$map[ $odoo_id ]['write_date'] = $rows[ $odoo_id ]['write_date'];
			}
		}
		update_post_meta( $product_id, '_erp7sync_gallery_map', $map );
		update_post_meta( $product_id, '_erp7sync_exported_gallery', $signature );
		delete_post_meta( $product_id, '_erp7sync_exported_gallery_pending' );

		if ( $changed ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( '[Image] Gallery of product %1$d matches template %2$d: %3$d image(s) uploaded, %4$d in the gallery.' ),
					$product_id,
					$template_id,
					$sent,
					count( $files )
				),
				'api'
			);
		}
		return true;
	}

	/**
	 * Send one part of a gallery export, noting first what it is about to add.
	 *
	 * The note is what stops a duplicate: when the answer is lost, the next try
	 * finds the images by it instead of adding them again.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $template_id Odoo product.template ID.
	 * @param array|null $featured    Featured image to send along, or null.
	 * @param array      $commands    Gallery commands.
	 * @param array      $pending     Every image added so far in this export, this part included.
	 * @return true|WP_Error
	 */
	private function write_gallery_batch( $product, $template_id, $featured, array $commands, array $pending ) {
		if ( ! $featured && ! $commands ) {
			return true;
		}
		if ( $pending ) {
			update_post_meta( $product->get_id(), '_erp7sync_exported_gallery_pending', $pending );
		}
		return $this->write_product_images( $product, $template_id, $featured, $commands );
	}

	/**
	 * The gallery images to have in Odoo, in gallery order.
	 *
	 * Local only. The file goes with the id because editing a picture in the media
	 * library keeps its id and gives it a new file.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $featured_id Featured image, which is not repeated.
	 * @return array<int,string> Attachment ID => file, relative to the uploads folder.
	 */
	private function gallery_files_to_export( $product, $featured_id ) {
		$files = array();
		foreach ( array_map( 'absint', (array) $product->get_gallery_image_ids() ) as $attachment ) {
			if ( ! $attachment || $attachment === $featured_id || isset( $files[ $attachment ] ) || 'attachment' !== get_post_type( $attachment ) ) {
				continue;
			}
			$files[ $attachment ] = (string) get_post_meta( $attachment, '_wp_attached_file', true );
			if ( count( $files ) >= $this->gallery_max_images() ) {
				break;
			}
		}
		return $files;
	}

	/**
	 * A template's extra images in Odoo, the main one included on Odoo 20.
	 *
	 * @param int $template_id Odoo product.template ID.
	 * @return array<int,array>|WP_Error Image ID => name, sequence, write_date, in Odoo's order.
	 */
	private function read_gallery_rows( $template_id ) {
		$found = $this->search_read(
			'product.image',
			array( array( 'product_tmpl_id', '=', absint( $template_id ) ) ),
			array( 'id', 'name', 'sequence', 'write_date' ),
			200,
			0,
			'sequence asc, id asc'
		);
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$rows = array();
		foreach ( (array) $found as $row ) {
			if ( ! empty( $row['id'] ) ) {
				$rows[ absint( $row['id'] ) ] = array(
					'name'       => (string) ( $row['name'] ?? '' ),
					'sequence'   => (int) ( $row['sequence'] ?? 0 ),
					'write_date' => (string) ( $row['write_date'] ?? '' ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Match images an export added to the rows Odoo made for them.
	 *
	 * Every added image gets a sequence of its own, so name and sequence point at
	 * one row.
	 *
	 * @param array $map     Odoo image id => entry, as far as known.
	 * @param array $rows    From read_gallery_rows().
	 * @param array $pending Images that were added.
	 * @param int   $main    Row holding the main image, or 0.
	 * @return array The map with the matched rows added.
	 */
	private function claim_exported_gallery_rows( array $map, array $rows, array $pending, $main ) {
		foreach ( $pending as $added ) {
			foreach ( $rows as $odoo_id => $row ) {
				if ( isset( $map[ $odoo_id ] ) || (int) $odoo_id === (int) $main
					|| $row['sequence'] !== (int) $added['sequence'] || $row['name'] !== $added['name'] ) {
					continue;
				}
				$map[ $odoo_id ] = array(
					'attachment' => absint( $added['attachment'] ),
					'write_date' => $row['write_date'],
					'image_size' => $added['image_size'],
					'file'       => $added['file'],
					// The picture is the shop's own upload, and the row in Odoo is ours.
					'own_file'   => 1,
					'exported'   => 1,
				);
				break;
			}
		}
		return $map;
	}

	/**
	 * Recognise gallery images that were put in Odoo by hand before galleries were exported.
	 *
	 * Asks Odoo for the checksums of the images it holds, one call and no image
	 * data, and only when there are images on both sides that could match.
	 *
	 * @param array $map    Odoo image id => entry. Matches are added.
	 * @param array $row_of Attachment ID => Odoo image id. Matches are added.
	 * @param array $files  From gallery_files_to_export().
	 * @param array $rows   From read_gallery_rows().
	 * @param int   $main   Row holding the main image, or 0.
	 * @return void
	 */
	private function adopt_matching_gallery_rows( array &$map, array &$row_of, array $files, array $rows, $main ) {
		$unknown = array_diff( array_keys( $rows ), array_keys( $map ), array( (int) $main ) );
		$missing = array_diff_key( $files, $row_of );
		if ( ! $unknown || ! $missing ) {
			return;
		}
		$found = $this->call_method(
			'ir.attachment',
			'search_read',
			array(
				array(
					array( 'res_model', '=', 'product.image' ),
					array( 'res_field', '=', 'image_1920' ),
					array( 'res_id', 'in', array_values( $unknown ) ),
				),
				array( 'fields' => array( 'res_id', 'checksum' ) ),
			)
		);
		if ( is_wp_error( $found ) || ! is_array( $found ) ) {
			return;
		}
		$by_sum = array();
		foreach ( $found as $row ) {
			if ( ! empty( $row['checksum'] ) && is_string( $row['checksum'] ) ) {
				$by_sum[ strtolower( $row['checksum'] ) ][] = absint( $row['res_id'] ?? 0 );
			}
		}
		foreach ( $missing as $attachment => $file ) {
			$path = get_attached_file( $attachment );
			$sum  = $path && file_exists( $path ) ? sha1_file( $path ) : '';
			$row  = '' !== $sum && ! empty( $by_sum[ $sum ] ) ? array_shift( $by_sum[ $sum ] ) : 0;
			if ( ! $row || ! isset( $rows[ $row ] ) ) {
				continue;
			}
			$row_of[ $attachment ] = $row;
			$map[ $row ]           = array(
				'attachment' => $attachment,
				'write_date' => $rows[ $row ]['write_date'],
				'image_size' => 'image_1920',
				'file'       => $file,
				'own_file'   => 1,
			);
		}
	}

	/**
	 * The name an image gets in Odoo: its title in the media library, or the product's.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param WC_Product $product       WooCommerce product.
	 * @return string
	 */
	private function gallery_image_name( $attachment_id, $product ) {
		$name = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) get_post_field( 'post_title', $attachment_id, 'raw' ) ) ) );
		return '' !== $name ? $name : $product->get_name();
	}

	/**
	 * Sync single product to Odoo (JSON-2 implementation).
	 *
	 * @param WC_Product $product Product object.
	 * @param array      $product_data Prepared product data.
	 * @return array|WP_Error
	 */
	private function sync_single_product_json2( $product, $product_data ) {
		$sku  = isset( $product_data['sku'] ) ? $product_data['sku'] : '';
		$name = isset( $product_data['name'] ) ? $product_data['name'] : '';

		if ( empty( $name ) ) {
			return new WP_Error( 'missing_name', __( 'Product name is required for Odoo sync.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		// Prefer stored Odoo template ID to avoid creating duplicate templates on re-export (and for variable products without template-level SKU).
		$template_id = null;
		$stored_template_id = $product ? absint( get_post_meta( $product->get_id(), '_odoo_product_id', true ) ) : 0;
		if ( $stored_template_id > 0 ) {
			$exists = $this->search_records( 'product.template', array( array( 'id', '=', $stored_template_id ) ), 1 );
			if ( ! is_wp_error( $exists ) && ! empty( $exists ) ) {
				$template_id = $stored_template_id;
				$this->logger->info( sprintf( erp7sync_log_text( 'Using existing Odoo template ID %d (from _odoo_product_id) for product %d' ), $template_id, $product->get_id() ), 'api' );
			}
		}
		if ( ! $template_id && ! empty( $sku ) ) {
			$template_id = $this->find_product_template_id_by_sku( $sku );
		}

		// In Odoo 19, use 'consu' type with is_storable=true for storable products
		$manage_stock = isset( $product_data['manage_stock'] ) ? $product_data['manage_stock'] : false;
		// A variable product tracks stock when the parent does or any variation
		// does. Stock is usually managed per variation, and asking the parent
		// alone created the template without inventory tracking — so every
		// variant quantity was refused by Odoo and read 0 (QA BUG-26).
		if ( ! $manage_stock && $product->is_type( 'variable' ) ) {
			$manage_stock = (bool) $product->get_manage_stock();
			if ( ! $manage_stock ) {
				foreach ( $product->get_children() as $erp7sync_child_id ) {
					$erp7sync_child = wc_get_product( $erp7sync_child_id );
					if ( $erp7sync_child && true === $erp7sync_child->get_manage_stock() ) {
						$manage_stock = true;
						break;
					}
				}
			}
		}
		$product_type = $product->is_virtual() ? 'service' : 'consu';

		// Get SKU mapping field (default_code or barcode)
		$sku_field = $this->get_sku_mapping_field();

		$vals = array(
			'name'         => $name,
			$sku_field    => $sku,
			// The price a customer actually pays: the sale price when one is
			// set, otherwise the regular price.
			//
			// This read 'price' alone, so a product on sale in WooCommerce at
			// 150 with a regular price of 200 reached Odoo as 200 — while the
			// help text said both prices are sent. The variation path has
			// always used the sale price when there is one, so simple products
			// were the odd ones out.
			//
			// When the sale ends WooCommerce clears sale_price and the next
			// export sends the regular price again.
			'type'         => $product_type,
		);

		// Only when the export is actually sending a price. Price export can be
		// switched off, and an unchanged price is withheld on purpose; either
		// way the key is absent and this used to write 0 over Odoo's figure.
		if ( isset( $product_data['price'] ) || isset( $product_data['sale_price'] ) ) {
			$vals['list_price'] = erp7sync_effective_export_price( $product_data );
		}

		// A new product goes to the store's company. One Odoo already has keeps
		// the company it is in: a shared product (no company) with stock moves
		// in another company cannot be moved, and Odoo refused the whole update,
		// prices and variants included. Moving it silently was no better.
		if ( ! $template_id && class_exists( 'ERP7Sync_Company_Helper' ) ) {
			$multi_company = get_option( '_erp7sync_is_multi_company' );
			if ( 1 == $multi_company ) {
				$company_id = ERP7Sync_Company_Helper::get_current_company_id();
				if ( ! empty( $company_id ) ) {
					$vals['company_id'] = (int) $company_id;
				}
			}
		}

		// Add is_storable flag for Odoo 19+ when product manages stock
		if ( $manage_stock && $product_type === 'consu' ) {
			$vals['is_storable'] = true;
			$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Product %d manages stock - setting is_storable=true' ), $product->get_id() ), 'api' );
		}

		if ( ! empty( $product_data['description'] ) ) {
			$vals['description'] = wp_strip_all_tags( $product_data['description'] );
		}
		if ( ! empty( $product_data['short_description'] ) ) {
			$vals['description_sale'] = wp_strip_all_tags( $product_data['short_description'] );
		}

		// CRITICAL FIX: Add attributes for variable products.
		if ( isset( $product_data['is_variable'] ) && $product_data['is_variable'] && ! empty( $product_data['attributes'] ) ) {
			$attribute_line_ids = $this->build_attribute_line_ids( $product_data['attributes'] );
			if ( is_wp_error( $attribute_line_ids ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( 'Failed to build attribute_line_ids: %s' ), $attribute_line_ids->get_error_message() ), 'api' );
			} elseif ( ! empty( $attribute_line_ids ) ) {
				$vals['attribute_line_ids'] = $attribute_line_ids;
				$this->logger->info( sprintf( erp7sync_log_text( 'Adding %d attribute line(s) to template' ), count( $attribute_line_ids ) ), 'api' );
				
				// Add is_storable for variable products so stock can be managed.
				if ( $manage_stock ) {
					$vals['is_storable'] = true;
				}
			} else {
				$this->logger->warning( erp7sync_log_text( 'No attribute_line_ids built from attributes data' ), 'api' );
			}
		}

		// Variable products: do NOT use parent price on template — set base 1.0 on CREATE only;
		// each variant gets its own lst_price (Odoo derives price_extra from it against this base).
		// Never rewrite the base on UPDATE: variants that fail to match this pass (e.g. missing SKU)
		// keep their old price_extra, and moving the base would silently change their effective price.
		if ( isset( $product_data['is_variable'] ) && $product_data['is_variable'] && ! empty( $product_data['variations'] ) ) {
			if ( $template_id ) {
				unset( $vals['list_price'] );
				$this->logger->info( sprintf( erp7sync_log_text( '[Template] Variable product %d: existing template %d — leaving template list_price untouched to preserve unmatched variant prices' ), $product->get_id(), $template_id ), 'api' );
			} else {
				$vals['list_price'] = 1.0;
				$this->logger->info( sprintf( erp7sync_log_text( '[Template] Variable product %d: template list_price set to 1.0; variant prices will be set on product.product' ), $product->get_id() ), 'api' );
			}
		}

		// Mapped custom fields, applied last and never over a key this method
		// computed. prepare_product_data() collects them; this is the only place
		// they can reach Odoo, because $vals — not the prepared array — is what
		// gets written.
		if ( ! empty( $product_data['custom_fields'] ) && is_array( $product_data['custom_fields'] ) ) {
			$erp7sync_applied = 0;
			// A template Odoo already has does not get the fields marked "only
			// when creating", so what people changed there stays.
			$erp7sync_existing_template = (bool) $template_id;
			$erp7sync_skip              = $erp7sync_existing_template ? array_flip( array_map( 'strval', (array) ( $product_data['custom_fields_create_only'] ?? array() ) ) ) : array();
			foreach ( $product_data['custom_fields'] as $erp7sync_field => $erp7sync_value ) {
				if ( array_key_exists( $erp7sync_field, $vals ) || isset( $erp7sync_skip[ $erp7sync_field ] ) ) {
					continue;
				}
				$vals[ $erp7sync_field ] = $erp7sync_value;
				$erp7sync_applied++;
			}
			if ( $erp7sync_applied ) {
				$this->logger->info(
					sprintf( erp7sync_log_text( 'Product %d: applying %d custom mapped field(s) to product.template' ), $product->get_id(), $erp7sync_applied ),
					'api'
				);
			}
		}

		$template_was_created = false;
		if ( $template_id ) {
			// When UPDATING an existing template, do NOT write attribute_line_ids.
			// Writing attribute_line_ids on update would ADD new lines in Odoo and create duplicate variants.
			// Only new templates get attribute_line_ids; existing templates keep their current attributes.
			if ( isset( $vals['attribute_line_ids'] ) ) {
				unset( $vals['attribute_line_ids'] );
				$this->logger->info( sprintf( erp7sync_log_text( 'Template %d: skipping attribute_line_ids on update to avoid duplicate variants' ), $template_id ), 'api' );
			}
			// The price of a product Odoo already has is only changed when the
			// shop has asked for that. Creation is unaffected: a product being
			// created has no price to protect.
			if ( isset( $vals['list_price'] )
				&& function_exists( 'erp7sync_export_updates_existing_price' )
				&& ! erp7sync_export_updates_existing_price() ) {
				unset( $vals['list_price'] );
				$this->logger->info( sprintf( erp7sync_log_text( 'Template %d: price left as Odoo has it — "Update price on existing products" is off' ), $template_id ), 'api' );
			}
			$write = $this->update_record( 'product.template', $template_id, $vals );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
		} else {
			// A product Odoo is only now getting has no price there to keep, and
			// with none sent Odoo fills in its own 1.00. It gets the shop's
			// price, which is 0 when the shop has none.
			if ( 'yes' === erp7sync_get_setting( 'product_export_price', 'yes' ) ) {
				$vals += array(
					'list_price' => erp7sync_effective_export_price(
						array(
							'price'      => $product->get_regular_price(),
							'sale_price' => $product->get_sale_price(),
						)
					),
				);
				foreach ( isset( $product_data['variations'] ) ? array_keys( (array) $product_data['variations'] ) : array() as $erp7sync_i ) {
					$product_data['variations'][ $erp7sync_i ] += array( 'price' => 0.0 );
				}
			}
			$template_id = $this->create_record( 'product.template', $vals );
			if ( is_wp_error( $template_id ) ) {
				return $template_id;
			}
			$template_was_created = true;
			$this->logger->info( sprintf( erp7sync_log_text( 'Created template %d with %d attribute line(s)' ), $template_id, isset( $vals['attribute_line_ids'] ) ? count( $vals['attribute_line_ids'] ) : 0 ), 'api' );
		}

		$result = array(
			'success'     => true,
			'template_id' => $template_id,
		);

		// Category + featured image run as a background extras job so this
		// synchronous product write is not blocked by image upload.
		if ( function_exists( 'erp7sync_queue_product_export_extras' ) ) {
			erp7sync_queue_product_export_extras( $product->get_id(), (int) $template_id, $template_was_created );
		}

		// Proof data – variant CREATE (product.product create). For variant use lst_price only; do not set list_price.
		// Example create payload: array( 'product_tmpl_id' => $template_id, 'lst_price' => 29.99, 'default_code' => 'SKU-001', 'barcode' => '', 'standard_price' => 0 );

		// Handle variable products with variations.
		if ( isset( $product_data['is_variable'] ) && $product_data['is_variable'] && ! empty( $product_data['variations'] ) ) {
			$variation_results = array();
			// Variant writes Odoo refused. The template write succeeded, so the
			// export carries on, but the caller must not record the product as
			// exported: the next run would skip it as unchanged and never retry.
			$variant_errors = array();
			$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Processing %d variations for template %d' ), count( $product_data['variations'] ), $template_id ), 'api' );

			// Get product attributes for attribute-based matching.
			$product_attributes = isset( $product_data['attributes'] ) && is_array( $product_data['attributes'] ) ? $product_data['attributes'] : array();

			foreach ( $product_data['variations'] as $variation_data ) {
				$variation_sku = isset( $variation_data['sku'] ) ? $variation_data['sku'] : '';
				$woo_variation_id = isset( $variation_data['woo_id'] ) ? absint( $variation_data['woo_id'] ) : 0;
				$variation_attributes = isset( $variation_data['attributes'] ) && is_array( $variation_data['attributes'] ) ? $variation_data['attributes'] : array();
				
				if ( empty( $variation_sku ) ) {
					$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Skipping variation %d - no SKU' ), $woo_variation_id ), 'api' );
					continue;
				}

				$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Looking for variant: template=%d, SKU="%s"' ), $template_id, $variation_sku ), 'api' );
				
				$variation_id = null;

				// Step 0: Use stored Odoo variant ID if it exists and belongs to this template (avoids duplicate variants on re-export).
				$stored_variant_id = $woo_variation_id ? absint( get_post_meta( $woo_variation_id, '_odoo_variation_id', true ) ) : 0;
				if ( $stored_variant_id > 0 && $template_id > 0 ) {
					$variant_check = $this->call_method( 'product.product', 'read', array( array( $stored_variant_id ), array( 'product_tmpl_id' ) ) );
					if ( ! is_wp_error( $variant_check ) && ! empty( $variant_check ) && isset( $variant_check[0]['product_tmpl_id'] ) ) {
						$actual_tmpl = is_array( $variant_check[0]['product_tmpl_id'] ) ? absint( $variant_check[0]['product_tmpl_id'][0] ) : absint( $variant_check[0]['product_tmpl_id'] );
						if ( $actual_tmpl === $template_id ) {
							$variation_id = $stored_variant_id;
							$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Using existing Odoo variant ID %d (from _odoo_variation_id)' ), $variation_id ), 'api' );
						}
					}
				}
				if ( ! $variation_id ) {
					// Step 1: Try to find variant by SKU first (for existing variants that already have SKU).
					$variation_id = $this->find_product_variant_id_by_template_and_sku( $template_id, $variation_sku );
					if ( $variation_id ) {
						$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Found variant %d by SKU' ), $variation_id ), 'api' );
					}
				}
				if ( ! $variation_id ) {
					// Step 2: Variants are auto-generated by Odoo from attributes.
					// Match by attribute combinations instead of SKU.
					$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Not found by SKU, matching by attributes for template %d' ), $template_id ), 'api' );
					
					if ( ! empty( $variation_attributes ) && ! empty( $product_attributes ) ) {
						$variation_id = $this->find_variant_by_attributes( $template_id, $variation_attributes, $product_attributes );
						
						if ( $variation_id ) {
							$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Matched variant %d by attributes' ), $variation_id ), 'api' );
						} else {
							$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Could not match variant by attributes for SKU %s (woo_id: %d)' ), $variation_sku, $woo_variation_id ), 'api' );
						}
					} else {
						$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Missing attributes for variation %d - cannot match by attributes' ), $woo_variation_id ), 'api' );
					}
				}
				
				if ( $variation_id ) {
					// Step 3: Update matched variant with variation-level price (sale when set, else regular) and SKU.
					// Proof data – variant UPDATE: for variant set lst_price only; do not set list_price.
					// Example update payload: array( 'lst_price' => 29.99, 'default_code' => 'SKU-001' );
					$regular = isset( $variation_data['price'] ) ? (float) $variation_data['price'] : 0;
					$sale    = isset( $variation_data['sale_price'] ) ? (float) $variation_data['sale_price'] : 0;
					$variant_price = ( $sale > 0 ) ? $sale : $regular;
					// A variation carries a price only when the store exports prices.
					// Absent means leave Odoo's price alone — the 0 that $regular falls
					// back to would wipe it, which is the bug already fixed once for
					// simple products a few lines below.
					$erp7sync_variation_has_price = isset( $variation_data['price'] ) || isset( $variation_data['sale_price'] );
					// And only when the shop lets an export change a price Odoo
					// already holds. A template just created is exempt: its
					// variants are new too, so there is nothing to preserve.
					if ( $erp7sync_variation_has_price && ! $template_was_created
						&& function_exists( 'erp7sync_export_updates_existing_price' )
						&& ! erp7sync_export_updates_existing_price() ) {
						$erp7sync_variation_has_price = false;
					}
					$variant_update_data = array(
						'lst_price' => $variant_price,
					);
					if ( ! $erp7sync_variation_has_price ) {
						unset( $variant_update_data['lst_price'] );
					}

					// No company on a variant: it takes its template's. Sending the
					// store's company asked Odoo to move a shared product, and one
					// with stock moves in another company was refused on every
					// variant. The same holds for the retry and by-index writes below.
					
					// Apply SKU to the configured mapping field (default_code or barcode).
					$variant_update_data[ $sku_field ] = $variation_sku;
					
					// Says what is written. It printed the 0 the price falls back to,
					// so a size sent without a price read as if Odoo's had been wiped.
					$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Updating variant %d: SKU "%s", %s (from WC variation %d)' ), $variation_id, $variation_sku, $this->variant_price_log_text( $erp7sync_variation_has_price, $variant_price ), $woo_variation_id ), 'api' );
					
					$variant_update_data = $this->merge_variant_custom_fields( $variant_update_data, $variation_data['custom_fields'] ?? null, (int) ( $variation_data['woo_id'] ?? 0 ), $template_was_created ? array() : ( $variation_data['custom_fields_create_only'] ?? array() ) );
					$update_result = $this->update_record( 'product.product', $variation_id, $variant_update_data );
					
					if ( is_wp_error( $update_result ) ) {
						$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Failed to update variant %d: %s' ), $variation_id, $update_result->get_error_message() ), 'api' );
						$variant_errors[] = sprintf( 'variant %s (%d): %s', $variation_sku, $variation_id, $update_result->get_error_message() );
					} else {
						$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Updated variant %d with SKU (woo_id: %d, field: %s)' ), $variation_id, $woo_variation_id, $sku_field ), 'api' );
						// The pricelist price is the one Odoo charges, so it is held back
						// whenever lst_price is: "Update price on existing products" off.
						if ( $erp7sync_variation_has_price && $variant_price > 0 ) {
							$this->update_variant_pricelist_item( $variation_id, $variant_price );
						}
					}
					
					$variation_results[] = array(
						'woo_id'     => $woo_variation_id,
						'variant_id' => absint( $variation_id ),
					);
				} else {
					$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Could not find or match variant for SKU %s (woo_id: %d)' ), $variation_sku, $woo_variation_id ), 'api' );
				}
			}

			$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Found %d/%d variants for template %d' ), count( $variation_results ), count( $product_data['variations'] ), $template_id ), 'api' );

			// When we just created the template, Odoo variants may not have been findable in the first pass; retry so SKU/price/stock are synced.
			if ( $template_was_created && count( $variation_results ) < count( $product_data['variations'] ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( '[Variant] New template: retrying variant match for %d unmatched variation(s)' ), count( $product_data['variations'] ) - count( $variation_results ) ), 'api' );
				$matched_woo_ids = array();
				foreach ( $variation_results as $vr ) {
					if ( isset( $vr['woo_id'] ) ) {
						$matched_woo_ids[ (int) $vr['woo_id'] ] = true;
					}
				}
				foreach ( $product_data['variations'] as $variation_data ) {
					$woo_variation_id = isset( $variation_data['woo_id'] ) ? absint( $variation_data['woo_id'] ) : 0;
					if ( isset( $matched_woo_ids[ $woo_variation_id ] ) ) {
						continue;
					}
					$variation_sku = isset( $variation_data['sku'] ) ? $variation_data['sku'] : '';
					$variation_attributes = isset( $variation_data['attributes'] ) && is_array( $variation_data['attributes'] ) ? $variation_data['attributes'] : array();
					if ( empty( $variation_sku ) || empty( $variation_attributes ) || empty( $product_attributes ) ) {
						continue;
					}
					$variation_id = $this->find_variant_by_attributes( $template_id, $variation_attributes, $product_attributes );
					if ( ! $variation_id ) {
						continue;
					}
					$regular = isset( $variation_data['price'] ) ? (float) $variation_data['price'] : 0;
					$sale    = isset( $variation_data['sale_price'] ) ? (float) $variation_data['sale_price'] : 0;
					$variant_price = ( $sale > 0 ) ? $sale : $regular;
					// A variation carries a price only when the store exports prices.
					// Absent means leave Odoo's price alone — the 0 that $regular falls
					// back to would wipe it, which is the bug already fixed once for
					// simple products a few lines below.
					$erp7sync_variation_has_price = isset( $variation_data['price'] ) || isset( $variation_data['sale_price'] );
					// And only when the shop lets an export change a price Odoo
					// already holds. A template just created is exempt: its
					// variants are new too, so there is nothing to preserve.
					if ( $erp7sync_variation_has_price && ! $template_was_created
						&& function_exists( 'erp7sync_export_updates_existing_price' )
						&& ! erp7sync_export_updates_existing_price() ) {
						$erp7sync_variation_has_price = false;
					}
					$variant_update_data = array(
						'lst_price' => $variant_price,
						$sku_field => $variation_sku,
					);
					if ( ! $erp7sync_variation_has_price ) {
						unset( $variant_update_data['lst_price'] );
					}
					$variant_update_data = $this->merge_variant_custom_fields( $variant_update_data, $variation_data['custom_fields'] ?? null, (int) ( $variation_data['woo_id'] ?? 0 ), $template_was_created ? array() : ( $variation_data['custom_fields_create_only'] ?? array() ) );
					$update_result = $this->update_record( 'product.product', $variation_id, $variant_update_data );
					if ( ! is_wp_error( $update_result ) ) {
						$this->logger->info( sprintf( erp7sync_log_text( '[Variant] Retry: updated variant %d with SKU "%s", %s' ), $variation_id, $variation_sku, $this->variant_price_log_text( $erp7sync_variation_has_price, $variant_price ) ), 'api' );
						// The pricelist price is the one Odoo charges, so it is held back
						// whenever lst_price is: "Update price on existing products" off.
						if ( $erp7sync_variation_has_price && $variant_price > 0 ) {
							$this->update_variant_pricelist_item( $variation_id, $variant_price );
						}
						$variation_results[] = array( 'woo_id' => $woo_variation_id, 'variant_id' => absint( $variation_id ) );
					} else {
						$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] Retry: failed to update variant %d: %s' ), $variation_id, $update_result->get_error_message() ), 'api' );
						$variant_errors[] = sprintf( 'variant %s (%d): %s', $variation_sku, $variation_id, $update_result->get_error_message() );
					}
				}
				$result['variations'] = $variation_results;
			}

			// When we have no or only partial variant matches (e.g. attribute matching failed), sync by index so Internal Reference, Sales Price, and stock are set.
			$need_by_index = $template_was_created && count( $variation_results ) < count( $product_data['variations'] ) && ! empty( $product_data['variations'] );
			if ( $need_by_index ) {
				$this->logger->info( sprintf( erp7sync_log_text( '[Variant] New template: %d/%d matched; syncing remaining by index' ), count( $variation_results ), count( $product_data['variations'] ) ), 'api' );
				$template_read = $this->call_method( 'product.template', 'read', array(
					array( absint( $template_id ) ),
					array( 'fields' => array( 'product_variant_ids' ) ),
				) );
				if ( ! is_wp_error( $template_read ) && ! empty( $template_read[0]['product_variant_ids'] ) ) {
					$odoo_variant_ids = $template_read[0]['product_variant_ids'];
					$matched_odoo_ids = array();
					foreach ( $variation_results as $vr ) {
						if ( isset( $vr['variant_id'] ) ) {
							$matched_odoo_ids[ (int) $vr['variant_id'] ] = true;
						}
					}
					$matched_woo_ids = array();
					foreach ( $variation_results as $vr ) {
						if ( isset( $vr['woo_id'] ) ) {
							$matched_woo_ids[ (int) $vr['woo_id'] ] = true;
						}
					}
					$remaining_odoo_ids = array();
					foreach ( $odoo_variant_ids as $vid ) {
						$vid = absint( $vid );
						if ( ! isset( $matched_odoo_ids[ $vid ] ) ) {
							$remaining_odoo_ids[] = $vid;
						}
					}
					$remaining_count = count( $remaining_odoo_ids );
					$unmatched_wc_count = count( $product_data['variations'] ) - count( $matched_woo_ids );
					if ( $remaining_count >= $unmatched_wc_count ) {
						$ridx = 0;
						foreach ( $product_data['variations'] as $variation_data ) {
							$woo_variation_id = isset( $variation_data['woo_id'] ) ? absint( $variation_data['woo_id'] ) : 0;
							if ( isset( $matched_woo_ids[ $woo_variation_id ] ) ) {
								continue;
							}
							$odoo_variant_id = isset( $remaining_odoo_ids[ $ridx ] ) ? absint( $remaining_odoo_ids[ $ridx ] ) : 0;
							if ( ! $odoo_variant_id ) {
								break;
							}
							$ridx++;
							$variation_sku = isset( $variation_data['sku'] ) ? $variation_data['sku'] : '';
							$regular = isset( $variation_data['price'] ) ? (float) $variation_data['price'] : 0;
							$sale    = isset( $variation_data['sale_price'] ) ? (float) $variation_data['sale_price'] : 0;
							$variation_price = ( $sale > 0 ) ? $sale : $regular;
							// A variation carries a price only when the store exports prices.
							// Absent means leave Odoo's price alone — the 0 that $regular falls
							// back to would wipe it, which is the bug already fixed once for
							// simple products a few lines below.
							$erp7sync_variation_has_price = isset( $variation_data['price'] ) || isset( $variation_data['sale_price'] );
							// And only when the shop lets an export change a price Odoo
							// already holds. A template just created is exempt: its
							// variants are new too, so there is nothing to preserve.
							if ( $erp7sync_variation_has_price && ! $template_was_created
								&& function_exists( 'erp7sync_export_updates_existing_price' )
								&& ! erp7sync_export_updates_existing_price() ) {
								$erp7sync_variation_has_price = false;
							}
							$variant_update_data = array(
								'lst_price' => $variation_price,
								$sku_field  => $variation_sku ? $variation_sku : '',
							);
							if ( ! $erp7sync_variation_has_price ) {
								unset( $variant_update_data['lst_price'] );
							}
							$variant_update_data = $this->merge_variant_custom_fields( $variant_update_data, $variation_data['custom_fields'] ?? null, (int) ( $variation_data['woo_id'] ?? 0 ), $template_was_created ? array() : ( $variation_data['custom_fields_create_only'] ?? array() ) );
							$update_result = $this->update_record( 'product.product', $odoo_variant_id, $variant_update_data );
							if ( ! is_wp_error( $update_result ) ) {
								$this->logger->info( sprintf( erp7sync_log_text( '[Variant] By-index: variant %d → SKU "%s", %s (woo_id %d)' ), $odoo_variant_id, $variation_sku, $this->variant_price_log_text( $erp7sync_variation_has_price, $variation_price ), $woo_variation_id ), 'api' );
								// The pricelist price is the one Odoo charges, so it is held back
								// whenever lst_price is: "Update price on existing products" off.
								if ( $erp7sync_variation_has_price && $variation_price > 0 ) {
									$this->update_variant_pricelist_item( $odoo_variant_id, $variation_price );
								}
								$variation_results[] = array( 'woo_id' => $woo_variation_id, 'variant_id' => $odoo_variant_id );
							} else {
								$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] By-index: failed to update variant %d: %s' ), $odoo_variant_id, $update_result->get_error_message() ), 'api' );
								$variant_errors[] = sprintf( 'variant %s (%d): %s', $variation_sku, $odoo_variant_id, $update_result->get_error_message() );
							}
						}
						$result['variations'] = $variation_results;
					} elseif ( empty( $variation_results ) && count( $odoo_variant_ids ) === count( $product_data['variations'] ) ) {
						// Full by-index when no matches: same count, use direct index.
						foreach ( $product_data['variations'] as $idx => $variation_data ) {
							$odoo_variant_id = isset( $odoo_variant_ids[ $idx ] ) ? absint( $odoo_variant_ids[ $idx ] ) : 0;
							if ( ! $odoo_variant_id ) {
								continue;
							}
							$variation_sku = isset( $variation_data['sku'] ) ? $variation_data['sku'] : '';
							$regular = isset( $variation_data['price'] ) ? (float) $variation_data['price'] : 0;
							$sale    = isset( $variation_data['sale_price'] ) ? (float) $variation_data['sale_price'] : 0;
							$variation_price = ( $sale > 0 ) ? $sale : $regular;
							// A variation carries a price only when the store exports prices.
							// Absent means leave Odoo's price alone — the 0 that $regular falls
							// back to would wipe it, which is the bug already fixed once for
							// simple products a few lines below.
							$erp7sync_variation_has_price = isset( $variation_data['price'] ) || isset( $variation_data['sale_price'] );
							// And only when the shop lets an export change a price Odoo
							// already holds. A template just created is exempt: its
							// variants are new too, so there is nothing to preserve.
							if ( $erp7sync_variation_has_price && ! $template_was_created
								&& function_exists( 'erp7sync_export_updates_existing_price' )
								&& ! erp7sync_export_updates_existing_price() ) {
								$erp7sync_variation_has_price = false;
							}
							$woo_variation_id = isset( $variation_data['woo_id'] ) ? absint( $variation_data['woo_id'] ) : 0;
							$variant_update_data = array(
								'lst_price' => $variation_price,
								$sku_field  => $variation_sku ? $variation_sku : '',
							);
							if ( ! $erp7sync_variation_has_price ) {
								unset( $variant_update_data['lst_price'] );
							}
							$variant_update_data = $this->merge_variant_custom_fields( $variant_update_data, $variation_data['custom_fields'] ?? null, (int) ( $variation_data['woo_id'] ?? 0 ), $template_was_created ? array() : ( $variation_data['custom_fields_create_only'] ?? array() ) );
							$update_result = $this->update_record( 'product.product', $odoo_variant_id, $variant_update_data );
							if ( ! is_wp_error( $update_result ) ) {
								$this->logger->info( sprintf( erp7sync_log_text( '[Variant] By-index: variant %d → SKU "%s", %s' ), $odoo_variant_id, $variation_sku, $this->variant_price_log_text( $erp7sync_variation_has_price, $variation_price ) ), 'api' );
								// The pricelist price is the one Odoo charges, so it is held back
								// whenever lst_price is: "Update price on existing products" off.
								if ( $erp7sync_variation_has_price && $variation_price > 0 ) {
									$this->update_variant_pricelist_item( $odoo_variant_id, $variation_price );
								}
								$variation_results[] = array( 'woo_id' => $woo_variation_id, 'variant_id' => $odoo_variant_id );
							} else {
								$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] By-index: failed to update variant %d: %s' ), $odoo_variant_id, $update_result->get_error_message() ), 'api' );
								$variant_errors[] = sprintf( 'variant %s (%d): %s', $variation_sku, $odoo_variant_id, $update_result->get_error_message() );
							}
						}
						$result['variations'] = $variation_results;
					} else {
						$this->logger->warning( sprintf( erp7sync_log_text( '[Variant] By-index: Odoo has %d variants (%d remaining), WC has %d unmatched - cannot sync by index' ), count( $odoo_variant_ids ), $remaining_count, $unmatched_wc_count ), 'api' );
					}
				} else {
					$this->logger->warning( erp7sync_log_text( '[Variant] By-index: could not read template product_variant_ids' ), 'api' );
				}
			}

			if ( ! isset( $result['variations'] ) ) {
				$result['variations'] = $variation_results;
			}
			if ( $variant_errors ) {
				$result['variant_errors'] = $variant_errors;
			}
		} else {
			// For simple products, sync main variant as well.
			// Try to find variant - if template was just created, variant might not exist yet, so search by template only
			$variant_id = $this->find_product_variant_id_by_template_and_sku( $template_id, $sku );
			
			// If variant not found by SKU, try finding by template only (for newly created templates)
			if ( ! $variant_id && ! empty( $template_id ) ) {
				$domain = array( array( 'product_tmpl_id', '=', absint( $template_id ) ) );

				// Add company condition if multi-company enabled (OPMC pattern)
						if ( class_exists( 'ERP7Sync_Company_Helper' ) ) {
					$multi_company = get_option( '_erp7sync_is_multi_company' );
					if ( 1 == $multi_company ) {
						$company_condition = ERP7Sync_Company_Helper::get_company_condition( $multi_company );
						if ( ! empty( $company_condition ) && isset( $company_condition['field_key'] ) ) {
							// The helper decides which companies may match: the
							// store's own, the ones above it, and the records no
							// company owns.
							$domain[] = array( $company_condition['field_key'], $company_condition['operator'], $company_condition['field_value'] );
						}
					}
				}

				$variant_ids = $this->search_records( 'product.product', $domain, 1 );
				if ( ! is_wp_error( $variant_ids ) && ! empty( $variant_ids ) ) {
					$variant_id = absint( $variant_ids[0] );
					$this->logger->info( sprintf( erp7sync_log_text( 'Found variant %d for template %d (by template search)' ), $variant_id, $template_id ), 'api' );
				}
			}
			
			if ( $variant_id ) {
				// Update simple product variant with SKU using mapping field; for variant set lst_price only.
				//
				// Two things this read wrong, both found by exporting a real
				// product and reading Odoo back.
				//
				// It took $product_data['price'] — the REGULAR price — so a
				// product on sale at 150 with a regular price of 200 left the
				// template at 150 and then had this line put it back to 200.
				// lst_price on product.product is related to the template's
				// list_price, so this write is the one that lands.
				//
				// And when the price has not changed since the last export,
				// prepare_product_data() withholds it on purpose: this turned a
				// missing key into (float) 0 and wrote a price of zero over
				// whatever Odoo held. The field is omitted now, which is what
				// "leave this to Odoo" has to mean.
				$erp7sync_has_price = isset( $product_data['price'] ) || isset( $product_data['sale_price'] );
				if ( $erp7sync_has_price && ! $template_was_created
					&& function_exists( 'erp7sync_export_updates_existing_price' )
					&& ! erp7sync_export_updates_existing_price() ) {
					$erp7sync_has_price = false;
					$this->logger->info( sprintf( erp7sync_log_text( 'Product %d: price left as Odoo has it — "Update price on existing products" is off' ), $product->get_id() ), 'api' );
				}
				$simple_price       = $erp7sync_has_price ? erp7sync_effective_export_price( $product_data ) : 0;
				$variant_update_data = array(
					'name' => $name,
				);
				if ( $erp7sync_has_price ) {
					$variant_update_data['lst_price'] = $simple_price;
				}
				$variant_update_data[ $sku_field ] = $sku;
				
				$variant_update_data = $this->merge_variant_custom_fields( $variant_update_data, $product_data['variant_custom_fields'] ?? null, $product->get_id(), $template_was_created ? array() : ( $product_data['variant_custom_fields_create_only'] ?? array() ) );
				$this->update_record( 'product.product', $variant_id, $variant_update_data );
				$this->logger->info( sprintf( erp7sync_log_text( 'Updated variant %d for product %d' ), $variant_id, $product->get_id() ), 'api' );
				if ( $simple_price > 0 ) {
					$this->update_variant_pricelist_item( $variant_id, $simple_price );
				}
			} else {
				$this->logger->warning( sprintf( erp7sync_log_text( 'Could not find variant for template %d, SKU %s' ), $template_id, $sku ), 'api' );
			}
			$result['variant_id'] = $variant_id;
		}

		// Update stock if product manages stock and stock quantity is provided.
		$stock_quantity = isset( $product_data['stock_quantity'] ) ? absint( $product_data['stock_quantity'] ) : null;
		$manage_stock = isset( $product_data['manage_stock'] ) ? $product_data['manage_stock'] : false;
		$variant_id = isset( $result['variant_id'] ) ? $result['variant_id'] : null;
		
		$this->logger->info( 
			sprintf( 
				erp7sync_log_text( '[Stock] Product %d: manage=%s, qty=%s, variant=%s, template=%s' ), 
				$product->get_id(), 
				$manage_stock ? 'yes' : 'no',
				$stock_quantity !== null ? $stock_quantity : 'N/A',
				$variant_id ? $variant_id : ( isset( $result['variations'] ) ? count( $result['variations'] ) . ' vars' : 'none' ),
				$template_id
			), 
			'product' 
		);

		// Variable products: update stock for each variant (product.product). Every synced variant in $result['variations'] gets its stock updated from WC variation stock_quantity.
		if ( isset( $result['variations'] ) && ! empty( $result['variations'] ) ) {
			foreach ( $result['variations'] as $variation_result ) {
				if ( ! isset( $variation_result['variant_id'] ) || ! $variation_result['variant_id'] ) {
					continue;
				}
				foreach ( $product_data['variations'] as $var_data ) {
					if ( isset( $var_data['woo_id'] ) && isset( $variation_result['woo_id'] ) && (int) $var_data['woo_id'] === (int) $variation_result['woo_id'] ) {
						$var_stock = isset( $var_data['stock_quantity'] ) ? absint( $var_data['stock_quantity'] ) : null;
						$var_manage = isset( $var_data['manage_stock'] ) ? $var_data['manage_stock'] : false;
						if ( $var_manage && $var_stock !== null ) {
							$erp7sync_stock_result = $this->update_product_stock( $variation_result['variant_id'], $var_stock, $template_id );
							// Said when it did not land, rather than reported as synced.
							if ( is_wp_error( $erp7sync_stock_result ) ) {
								$this->logger->warning( sprintf( erp7sync_log_text( '[Stock] Variation %1$d: stock %2$d was not written to Odoo — %3$s' ), (int) $var_data['woo_id'], $var_stock, $erp7sync_stock_result->get_error_message() ), 'product' );
							}
						} else {
							// Sync 0 when variation manages stock but qty not set, so Odoo reflects WC
							if ( $var_manage ) {
								$this->update_product_stock( $variation_result['variant_id'], 0, $template_id );
							}
						}
						break;
					}
				}
			}
		} elseif ( $manage_stock && $stock_quantity !== null && $variant_id ) {
			// Simple products: update stock
			$this->update_product_stock( $variant_id, $stock_quantity, $template_id );
		} elseif ( $manage_stock && $stock_quantity !== null && ! $variant_id ) {
			$this->logger->warning( sprintf( erp7sync_log_text( '[Stock] No variant ID for product %d' ), $product->get_id() ), 'product' );
		}

		// When a new product was just created in Odoo, ensure price and inventory are synced.
		if ( $template_was_created ) {
			$this->logger->info( sprintf( erp7sync_log_text( '[New product] Template %d was created in Odoo - ensuring price and inventory are synced' ), $template_id ), 'product' );
			// Price is already set in template/variant create and variant update above.
			// For storable products, ensure Odoo has a stock quant even if WC did not send stock (e.g. manage_stock off or qty 0).
			if ( $product_type === 'consu' && ( $manage_stock || ! empty( $vals['is_storable'] ) ) ) {
				if ( isset( $result['variations'] ) && ! empty( $result['variations'] ) ) {
					foreach ( $result['variations'] as $variation_result ) {
						if ( empty( $variation_result['variant_id'] ) ) {
							continue;
						}
						$vid = absint( $variation_result['variant_id'] );
						$qty = 0;
						foreach ( $product_data['variations'] as $var_data ) {
							if ( isset( $var_data['woo_id'] ) && isset( $variation_result['woo_id'] ) && (int) $var_data['woo_id'] === (int) $variation_result['woo_id'] ) {
								$qty = isset( $var_data['stock_quantity'] ) ? absint( $var_data['stock_quantity'] ) : 0;
								break;
							}
						}
						$this->update_product_stock( $vid, $qty, $template_id );
					}
				} elseif ( $variant_id ) {
					$qty = ( $manage_stock && $stock_quantity !== null ) ? absint( $stock_quantity ) : 0;
					$this->update_product_stock( $variant_id, $qty, $template_id );
				}
			}
		}

		return $result;
	}


	/**
	 * Update product stock quantity in Odoo (variant or simple product).
	 * Uses inventory_quantity + action_apply_inventory (same as SyncShopifyInventoryToOdoo) for Odoo 18/19.
	 *
	 * @param int $product_variant_id Odoo product.product variant ID.
	 * @param int $stock_quantity Stock quantity to set.
	 * @param int $template_id Product template ID (unused, kept for compatibility).
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	private function update_product_stock( $product_variant_id, $stock_quantity, $template_id = null ) {
		if ( empty( $product_variant_id ) ) {
			$this->logger->warning( erp7sync_log_text( '[Stock] Variant ID empty, skipping' ), 'product' );
			return false;
		}

		$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Updating variant %d to qty %d' ), $product_variant_id, $stock_quantity ), 'product' );

		$location_id = $this->get_default_stock_location_id();
		if ( ! $location_id ) {
			$this->logger->error( erp7sync_log_text( '[Stock] No location ID found. Configure warehouse in settings.' ), 'product' );
			return new WP_Error( 'no_location', __( 'Stock location not configured', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$qty = max( 0, absint( $stock_quantity ) );

		// Find existing quant
		$existing_quants = $this->search_read(
			'stock.quant',
			array(
				array( 'product_id', '=', absint( $product_variant_id ) ),
				array( 'location_id', '=', absint( $location_id ) ),
			),
			array( 'id' ),
			1
		);

		if ( is_wp_error( $existing_quants ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( '[Stock] Search error: %s' ), $existing_quants->get_error_message() ), 'product' );
			return $existing_quants;
		}

		$quant_id = ! empty( $existing_quants ) && isset( $existing_quants[0]['id'] )
			? absint( $existing_quants[0]['id'] )
			: null;

		$apply_context = array( 'set_inventory_quantity_auto_apply' => true );

		if ( $quant_id ) {
			// Try direct quantity write first (some Odoo/API setups allow it and it updates on-hand immediately).
			$result = $this->update_record( 'stock.quant', $quant_id, array( 'quantity' => $qty ) );
			if ( ! is_wp_error( $result ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Success: updated quant %d (quantity), variant %d, qty %d' ), $quant_id, $product_variant_id, $qty ), 'product' );
				return true;
			}
			// Fallback: inventory_quantity + action_apply_inventory (standard Odoo flow when quantity is readonly).
			$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Updating existing quant %d to inventory_quantity %d' ), $quant_id, $qty ), 'product' );
			$result = $this->update_record( 'stock.quant', $quant_id, array( 'inventory_quantity' => $qty ) );
			if ( is_wp_error( $result ) ) {
				$this->logger->error( sprintf( erp7sync_log_text( '[Stock] Update failed: %s' ), $result->get_error_message() ), 'product' );
				return $result;
			}
			$this->call_method( 'stock.quant', 'action_apply_inventory', array( array( $quant_id ) ), array( 'context' => $apply_context ) );
			$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Success: updated quant %d, variant %d, qty %d' ), $quant_id, $product_variant_id, $qty ), 'product' );
			return true;
		}

		$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Creating quant for variant %d, location %d, qty %d' ), $product_variant_id, $location_id, $qty ), 'product' );
		// Try create with quantity first (some Odoo/API setups allow it).
		$create_payload = array(
			'product_id'  => absint( $product_variant_id ),
			'location_id' => absint( $location_id ),
			'quantity'    => $qty,
		);
		$created_id = $this->create_record( 'stock.quant', $create_payload );
		// Odoo keeps no stock for a product without inventory tracking, and says
		// so ("Quants cannot be created for consumables or services"). A
		// template made before this was decided per variation is in that state,
		// so it is switched to tracked once and the quant tried again (QA BUG-26).
		if ( is_wp_error( $created_id ) && false !== stripos( $created_id->get_error_message(), 'consumable' ) ) {
			$erp7sync_storable = $this->update_record( 'product.product', absint( $product_variant_id ), array( 'is_storable' => true ) );
			if ( ! is_wp_error( $erp7sync_storable ) ) {
				$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Variant %d was not tracked in Odoo; inventory tracking switched on' ), $product_variant_id ), 'product' );
				$created_id = $this->create_record( 'stock.quant', $create_payload );
			}
		}
		if ( ! is_wp_error( $created_id ) ) {
			$created_id = absint( $created_id );
			$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Success: created quant %d (quantity) for variant %d, qty %d' ), $created_id, $product_variant_id, $qty ), 'product' );
			return true;
		}
		// Fallback: inventory_quantity + inventory_quantity_set, then action_apply_inventory.
		$create_payload = array(
			'product_id'             => absint( $product_variant_id ),
			'location_id'            => absint( $location_id ),
			'inventory_quantity'      => $qty,
			'inventory_quantity_set'  => true,
		);
		$created_id = $this->create_record( 'stock.quant', $create_payload );
		if ( is_wp_error( $created_id ) ) {
			$this->logger->error( sprintf( erp7sync_log_text( '[Stock] Create failed: %s' ), $created_id->get_error_message() ), 'product' );
			return $created_id;
		}
		$created_id = absint( $created_id );
		if ( $created_id ) {
			$this->call_method( 'stock.quant', 'action_apply_inventory', array( array( $created_id ) ), array( 'context' => $apply_context ) );
		}
		$this->logger->info( sprintf( erp7sync_log_text( '[Stock] Success: created quant %d for variant %d, qty %d' ), $created_id, $product_variant_id, $qty ), 'product' );
		return true;
	}

	/**
	 * Apply post-export extras: category write, then the product's images.
	 *
	 * JSON-2 writes stay synchronous (queue = 0). The extras queue row is the
	 * async layer. Failures must not fail the original product_export row.
	 *
	 * @param WC_Product $product              WooCommerce product.
	 * @param int        $template_id          Odoo product.template ID.
	 * @param bool       $template_was_created Whether Odoo just created this template.
	 * @return true|WP_Error
	 */
	public function apply_product_export_extras( $product, $template_id, $template_was_created ) {
		$template_id = absint( $template_id );
		if ( ! $product || ! $template_id ) {
			return new WP_Error( 'invalid_extras', __( 'Product and Odoo template ID are required for export extras.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$category = $this->maybe_export_product_category( $product, $template_id );
		if ( is_wp_error( $category ) ) {
			return $category;
		}

		// The gallery takes the featured image along in the same write, so it is
		// asked first; the featured image goes on its own when it had nothing to do.
		$gallery = $this->maybe_export_product_gallery( $product, $template_id, (bool) $template_was_created );
		if ( false !== $gallery ) {
			return $gallery;
		}

		$image = $this->maybe_export_product_image( $product, $template_id, (bool) $template_was_created );
		if ( is_wp_error( $image ) ) {
			return $image;
		}

		return true;
	}

	/**
	 * search_read in two calls, for models whose search_read is broken server-side.
	 *
	 * Some Odoo databases fail search_read on line models — sale.order.line and
	 * account.move.line both return a bare "date_to" error here, while search,
	 * read and search_count on the same model and domain all succeed. The field
	 * is not on either model: it belongs to account_reports, so this is Odoo's
	 * own search_read path failing, not a malformed request.
	 *
	 * search + read returns identical data for two round trips instead of one.
	 * search_read is still tried first, so a healthy database pays nothing.
	 *
	 * @param string $model  Odoo model.
	 * @param array  $domain Search domain.
	 * @param array  $fields Fields to read.
	 * @return array|WP_Error
	 */
	protected function search_then_read( $model, array $domain, array $fields ) {
		// The field list goes under 'fields': as a bare second param the
		// payload dropped it, and search_read read every field of the line.
		$rows = $this->call_method( $model, 'search_read', array( $domain, array( 'fields' => $fields ) ) );
		if ( ! is_wp_error( $rows ) ) {
			return $rows;
		}

		$this->logger->info(
			sprintf( erp7sync_log_text( 'search_read failed on %s (%s); falling back to search + read' ), $model, $rows->get_error_message() ),
			'api'
		);

		$ids = $this->call_method( $model, 'search', array( $domain ) );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( empty( $ids ) || ! is_array( $ids ) ) {
			return array();
		}

		return $this->call_method( $model, 'read', array( $ids, $fields ) );
	}

	/**
	 * Which eCommerce fields this Odoo database actually has.
	 *
	 * `description_ecommerce` and the extra-media gallery come from the Odoo
	 * eCommerce (Website Sale) module, so they are simply absent on databases
	 * that do not have it installed. Probe once and remember the answer:
	 * fields_get is a free read, but it is not free enough to run per product.
	 *
	 * The field was called `website_description` before Odoo 17, so both names
	 * are asked for and whichever exists wins.
	 *
	 * @param bool $force Ignore the cached answer and re-probe.
	 * @return array|WP_Error array( 'description' => field|'', 'gallery' => field|'' )
	 */
	public function detect_ecommerce_fields( $force = false ) {
		$cache_key = 'erp7sync_odoo_ecommerce_fields';

		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && array_key_exists( 'description', $cached ) && array_key_exists( 'gallery', $cached ) ) {
				return $cached;
			}
		}

		$candidates = array( 'description_ecommerce', 'website_description', 'product_template_image_ids' );

		$fields = $this->call_method( 'product.template', 'fields_get', array( $candidates ) );
		if ( is_wp_error( $fields ) ) {
			// Some Odoo builds reject the filtered form; asking for everything is
			// heavier but definitive.
			$fields = $this->call_method( 'product.template', 'fields_get', array() );
		}

		if ( is_wp_error( $fields ) ) {
			// A connection problem is not the same as a missing module — do not
			// cache it, and let the caller retry.
			return $fields;
		}

		$fields = is_array( $fields ) ? $fields : array();

		$detected = array(
			'description' => '',
			'gallery'     => '',
		);

		if ( isset( $fields['description_ecommerce'] ) ) {
			$detected['description'] = 'description_ecommerce';
		} elseif ( isset( $fields['website_description'] ) ) {
			$detected['description'] = 'website_description';
		}

		if ( isset( $fields['product_template_image_ids'] ) ) {
			$detected['gallery'] = 'product_template_image_ids';
		}

		// "Not there" is kept for less time than "there": the module can be installed
		// at any moment, and until this expires no gallery moves either way.
		set_transient( $cache_key, $detected, '' === $detected['gallery'] ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS );

		if ( '' === $detected['description'] && '' === $detected['gallery'] ) {
			$this->logger->warning(
				erp7sync_log_text( 'Odoo has neither an eCommerce description field nor a product image gallery — the eCommerce (Website Sale) module does not look installed.' ),
				'product-import'
			);
		}

		return $detected;
	}

	/**
	 * Whether this Odoo keeps a product's main image as the first of its extra images.
	 *
	 * Odoo 20 does: the template's image_1920 and its first product.image row, by
	 * sequence, are one picture, whichever row that is. Setting the main image
	 * writes to that row, and moving another row to the front makes it the main
	 * image. Up to Odoo 19 product.image held only the extra ones.
	 *
	 * @return bool
	 */
	protected function main_image_leads_gallery() {
		$version = $this->get_effective_odoo_version();
		return isset( $version['major'] ) && (int) $version['major'] >= 20;
	}

	/**
	 * The most extra images carried for one product, in either direction.
	 *
	 * @return int
	 */
	protected function gallery_max_images() {
		return max( 1, (int) apply_filters( 'erp7sync_gallery_max_images', 20 ) );
	}

	/**
	 * List the extra images of a whole batch of templates with one Odoo call.
	 *
	 * The gallery import listed them one product at a time: fifty products with
	 * a gallery were fifty calls on every run, to find that nothing had changed.
	 * The batch check has already read each template's image ids, so a template
	 * with none, or with only the main image on Odoo 20, is settled here without
	 * asking anything.
	 *
	 * Anything that does not add up is left out, and that product then reads its
	 * own list as before.
	 *
	 * @param array<int,array> $ids_by_template Template ID => its product.image ids.
	 * @return void
	 */
	protected function prefetch_gallery_listings( array $ids_by_template ) {
		$main  = $this->main_image_leads_gallery() ? 1 : 0;
		$ask   = array();
		$total = 0;
		foreach ( $ids_by_template as $template_id => $image_ids ) {
			$count = count( (array) $image_ids );
			if ( $count <= $main ) {
				$this->erp7sync_gallery_listing[ $template_id ] = array();
				continue;
			}
			$ask[ $template_id ] = $count;
			$total              += $count;
		}
		// One product on its own costs the same call either way.
		if ( count( $ask ) < 2 ) {
			return;
		}

		$rows = $this->search_read(
			'product.image',
			array( array( 'product_tmpl_id', 'in', array_keys( $ask ) ) ),
			array( 'id', 'name', 'sequence', 'write_date', 'product_tmpl_id' ),
			$total,
			0,
			'sequence asc, id asc'
		);
		if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
			return;
		}

		$by_template = array();
		foreach ( $rows as $row ) {
			$template_id = isset( $row['product_tmpl_id'] ) ? $row['product_tmpl_id'] : 0;
			$template_id = absint( is_array( $template_id ) ? reset( $template_id ) : $template_id );
			$by_template[ $template_id ][] = $row;
		}
		foreach ( $ask as $template_id => $count ) {
			if ( isset( $by_template[ $template_id ] ) && count( $by_template[ $template_id ] ) === $count ) {
				$this->erp7sync_gallery_listing[ $template_id ] = array_slice( $by_template[ $template_id ], $main );
			}
		}
	}

	/**
	 * A template's extra images in Odoo's order, without the main image.
	 *
	 * Ids, order and write stamps only, no image bytes.
	 *
	 * @param int $template_id Odoo product.template ID.
	 * @param int $max_images  Most rows to return.
	 * @return array|WP_Error
	 */
	protected function gallery_listing( $template_id, $max_images ) {
		if ( array_key_exists( $template_id, $this->erp7sync_gallery_listing ) ) {
			$rows = $this->erp7sync_gallery_listing[ $template_id ];
			unset( $this->erp7sync_gallery_listing[ $template_id ] );
			return array_slice( $rows, 0, $max_images );
		}

		$main = $this->main_image_leads_gallery() ? 1 : 0;
		$rows = $this->search_read(
			'product.image',
			array(
				array( 'product_tmpl_id', '=', $template_id ),
			),
			array( 'id', 'name', 'sequence', 'write_date' ),
			$max_images + $main,
			0,
			'sequence asc, id asc'
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		return array_slice( is_array( $rows ) ? $rows : array(), $main );
	}

	/**
	 * Which of these templates actually have eCommerce content to import.
	 *
	 * The per-product path costs two Odoo reads even when a product has neither
	 * a description nor gallery media, which on a full catalogue is thousands of
	 * calls to discover that almost nothing needs doing. One batched read
	 * answers the same question for a whole tick, so only the handful with real
	 * content pay for the detailed work.
	 *
	 * @param array $template_ids Odoo product.template IDs.
	 * @return array|WP_Error template_id => bool, or WP_Error if the read failed.
	 */
	public function filter_templates_needing_import_extras( $template_ids ) {
		$template_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $template_ids ) ) ) );
		if ( empty( $template_ids ) ) {
			return array();
		}

		$settings = get_option( 'erp7sync_integration_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$want_description = 'yes' === ( isset( $settings['product_import_ecommerce_description'] ) ? $settings['product_import_ecommerce_description'] : 'no' );
		$want_gallery     = 'yes' === ( isset( $settings['product_import_ecommerce_gallery'] ) ? $settings['product_import_ecommerce_gallery'] : 'no' );
		$want_image       = function_exists( 'erp7sync_deferred_image_import_enabled' ) && erp7sync_deferred_image_import_enabled();
		$want_media       = function_exists( 'erp7sync_fm_media_import_enabled' ) && erp7sync_fm_media_import_enabled();

		if ( function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run() ) {
			$want_description = false;
			$want_image       = 'yes' === ( isset( $settings['product_import_include_images'] ) ? $settings['product_import_include_images'] : 'yes' );
		}

		$fields = array(
			'description' => '',
			'gallery'     => '',
		);
		if ( $want_description || $want_gallery ) {
			$detected = $this->detect_ecommerce_fields();
			if ( is_wp_error( $detected ) ) {
				// The main image does not need the eCommerce module; only the
				// eCommerce half is lost when detection fails.
				if ( ! $want_image ) {
					return $detected;
				}
			} else {
				$fields = $detected;
			}
		}

		$read = array( 'id' );
		if ( $want_description && '' !== $fields['description'] ) {
			$read[] = $fields['description'];
		}
		if ( $want_gallery && '' !== $fields['gallery'] ) {
			$read[] = $fields['gallery'];
		}
		if ( $want_image || $want_media ) {
			$read[] = 'write_date';
		}

		// Nothing enabled, or the module is absent: no template needs anything.
		if ( 1 === count( $read ) ) {
			return array_fill_keys( $template_ids, false );
		}

		$rows = $this->call_method(
			'product.template',
			'read',
			array( $template_ids, array( 'fields' => $read ) )
		);

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$image_state     = ( $want_image || $want_media ) ? $this->collect_deferred_image_state( $template_ids ) : array();
		$update_existing = ( 'yes' === erp7sync_get_setting( 'product_import_update', 'no' ) && erp7sync_product_update_field_on( 'images' ) )
			|| ( function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run() );
		// One lookup for the batch says which templates have an image and which
		// one; null when Odoo did not answer, and the write_date rule applies.
		$checksums       = $want_image ? $this->fetch_image_checksums( $template_ids ) : null;
		$this->erp7sync_odoo_image_checksums = is_array( $checksums ) ? $checksums : array();
		$image_field     = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';

		// A template Odoo did not return no longer exists; nothing to import.
		$needs = array_fill_keys( $template_ids, false );

		// On Odoo 20 every product with a main image has one extra image: that one.
		$gallery_main = $want_gallery && '' !== $fields['gallery'] && $this->main_image_leads_gallery() ? 1 : 0;
		$gallery_ids  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$tid = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			if ( ! $tid ) {
				continue;
			}

			$has = false;
			if ( $want_description && '' !== $fields['description']
				&& isset( $row[ $fields['description'] ] )
				&& is_string( $row[ $fields['description'] ] )
				&& '' !== trim( $row[ $fields['description'] ] ) ) {
				$has = true;
			}
			if ( $want_gallery && '' !== $fields['gallery'] ) {
				$gallery_ids[ $tid ] = isset( $row[ $fields['gallery'] ] ) && is_array( $row[ $fields['gallery'] ] ) ? $row[ $fields['gallery'] ] : array();
				if ( count( $gallery_ids[ $tid ] ) > $gallery_main ) {
					$has = true;
				}
			}
			if ( $want_image ) {
				$tpl_state  = isset( $image_state[ $tid ] ) ? $image_state[ $tid ] : null;
				$image_need = is_array( $checksums )
					? $this->image_download_needed( $tpl_state, $checksums[ $tid ] ?? '', $update_existing )
					: $this->deferred_image_needed(
						$tpl_state,
						isset( $row['write_date'] ) && is_string( $row['write_date'] ) ? trim( $row['write_date'] ) : '',
						$update_existing
					);
				// Switching size on Media re-fetches even when the original is unchanged.
				if ( ! $image_need && $update_existing && is_array( $tpl_state ) && ! empty( $tpl_state['has_image'] ) ) {
					$stored_size = (string) ( $tpl_state['image_size'] ?? '' );
					if ( '' === $stored_size ) {
						$stored_size = 'image_1920';
					}
					if ( $stored_size !== $image_field ) {
						$image_need = true;
					}
				}
				// Kept for the image reads that follow: only these are fetched.
				$this->erp7sync_featured_needed[ $tid ] = $image_need;
				$has = $has || $image_need;
			}
			// Media from field mapping rules: re-read whenever Odoo changed the
			// template since the media was last read.
			if ( ! $has && $want_media ) {
				$media_state = isset( $image_state[ $tid ] ) ? $image_state[ $tid ] : null;
				$odoo_date   = isset( $row['write_date'] ) && is_string( $row['write_date'] ) ? trim( $row['write_date'] ) : '';
				$has         = ! is_array( $media_state ) || '' === $odoo_date || $odoo_date !== (string) $media_state['media_write_date'];
			}

			$needs[ $tid ] = $has;
		}

		if ( $gallery_ids ) {
			$this->prefetch_gallery_listings( $gallery_ids );
		}

		return $needs;
	}

	/**
	 * Whether a product's main image has to be fetched from Odoo.
	 *
	 * Odoo has no image-only change date, so the template's write_date stands in
	 * for it: an image is re-read when the template changed since the image was
	 * last read. A product with no image in Odoo is read once per change, not on
	 * every run. An existing image is only replaced when updates are allowed,
	 * the same rule the in-callback import followed.
	 *
	 * @param array|null $state           has_image + image_write_date, or null when not linked yet.
	 * @param string     $odoo_write_date Template write_date from Odoo.
	 * @param bool       $update_existing Whether "Update existing products" is on.
	 * @return bool
	 */
	protected function deferred_image_needed( $state, $odoo_write_date, $update_existing ) {
		if ( ! is_array( $state ) ) {
			return true;
		}
		$seen_this_version = '' !== $odoo_write_date && $odoo_write_date === (string) $state['image_write_date'];
		if ( empty( $state['has_image'] ) ) {
			return ! $seen_this_version;
		}
		return $update_existing && ! $seen_this_version;
	}

	/**
	 * Checksums of the main image of each template, without reading any image.
	 *
	 * Odoo stores image_1920 as an attachment that carries a sha1 of its bytes, so
	 * one small read for the batch says which templates have an image and which
	 * one. The image step used to download every product's image to find that
	 * out: on a catalogue where one product in ten had a photo, nine downloads in
	 * ten came back empty.
	 *
	 * @param array $template_ids Odoo product.template IDs.
	 * @return array<int,string>|null Template ID => checksum ('' when it has no image); null when the lookup failed.
	 */
	protected function fetch_image_checksums( array $template_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$rows = $this->call_method(
			'ir.attachment',
			'search_read',
			array(
				array(
					array( 'res_model', '=', 'product.template' ),
					array( 'res_field', '=', 'image_1920' ),
					array( 'res_id', 'in', $ids ),
				),
				array( 'fields' => array( 'res_id', 'checksum', 'file_size' ) ),
			)
		);
		if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
			if ( $this->logger ) {
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Image checksum lookup failed; checking images by Odoo write date instead: %s' ), ( is_wp_error( $rows ) ? $rows->get_error_message() : 'unexpected reply' ) ),
					'product-import'
				);
			}
			return null;
		}
		$checksums = array_fill_keys( $ids, '' );
		foreach ( $rows as $row ) {
			$tid = isset( $row['res_id'] ) ? absint( $row['res_id'] ) : 0;
			if ( $tid && isset( $checksums[ $tid ] ) && ! empty( $row['checksum'] ) && is_string( $row['checksum'] ) ) {
				$checksums[ $tid ] = strtolower( $row['checksum'] );
				// Sizes group the image reads that follow without going over a byte cap.
				$this->erp7sync_image_sizes[ $tid ] = isset( $row['file_size'] ) ? absint( $row['file_size'] ) : 0;
			}
		}
		return $checksums;
	}

	/**
	 * Odoo product.tag ids for these tag names, creating the ones that are new.
	 *
	 * Matched case-insensitively on the name, because "Gift Idea" in WooCommerce
	 * and "gift idea" in Odoo are the same tag to everyone except a database.
	 * One search for the whole set, then one create per genuinely new name.
	 *
	 * @param string[] $names Tag names from WooCommerce.
	 * @return int[]|WP_Error Odoo product.tag ids.
	 */
	public function resolve_product_tag_ids( array $names ) {
		$names = array_values( array_filter( array_map( 'trim', array_map( 'strval', $names ) ), 'strlen' ) );
		if ( empty( $names ) ) {
			return array();
		}

		$known = $this->product_tag_map();
		if ( is_wp_error( $known ) ) {
			return $known;
		}

		$ids = array();
		foreach ( $names as $name ) {
			$key = erp7sync_fm_lower( $name );
			if ( isset( $known[ $key ] ) ) {
				$ids[] = $known[ $key ];
				continue;
			}
			if ( isset( $this->erp7sync_tag_failed[ $key ] ) ) {
				// Already refused once in this request: asking again for every
				// product only repeats the same error in Odoo's log.
				continue;
			}
			$created = $this->create_record( 'product.tag', array( 'name' => $name ) );
			if ( is_wp_error( $created ) ) {
				// The map can be older than the tag. The save hook keeps one API
				// object for a whole process, so a map read before the tag
				// existed answered "new" for every later product, and each one
				// was refused with "Tag name already exists!". Read the list
				// once more and use the tag if it is there now.
				$this->erp7sync_tag_map = null;
				$fresh                  = $this->product_tag_map();
				if ( ! is_wp_error( $fresh ) ) {
					$known = $fresh;
					if ( isset( $known[ $key ] ) ) {
						$ids[] = $known[ $key ];
						continue;
					}
				}
				$this->erp7sync_tag_failed[ $key ] = true;
				$this->erp7sync_tag_map            = $known;
				// One tag that will not create must not fail the product: the
				// rest of the export is still correct without it.
				$this->logger->warning(
					sprintf( erp7sync_log_text( 'Could not create Odoo product tag "%1$s": %2$s' ), $name, $created->get_error_message() ),
					'product'
				);
				continue;
			}
			$known[ $key ] = (int) $created;
			$ids[]         = (int) $created;
			// Keep the cache in step so a later product in this same run reuses
			// the tag instead of trying to create it again.
			$this->erp7sync_tag_map = $known;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Odoo's whole product.tag table as lowercase name => id, once per request.
	 *
	 * Every tag, matched locally. Odoo's `in` operator is case-sensitive, so
	 * asking for "summer" when Odoo holds "Summer" found nothing and the caller
	 * dutifully created a second tag differing only in case. The tag table is
	 * small; one read is cheaper than being wrong.
	 *
	 * Cached for the request because a dispatcher tick exports ten products in
	 * one go and the answer cannot change between them: re-reading it per
	 * product spent 1.4 Odoo calls per product — 8% of an export's entire call
	 * budget — to be told the same thing ten times. Not cached longer than the
	 * request, because another store sharing this Odoo may add a tag and a
	 * stale map would create a duplicate, which is the bug this read exists to
	 * prevent.
	 *
	 * @return array<string,int>|WP_Error
	 */
	private function product_tag_map() {
		if ( null !== $this->erp7sync_tag_map ) {
			return $this->erp7sync_tag_map;
		}

		$rows = $this->call_method(
			'product.tag',
			'search_read',
			array(
				array(),
				array( 'fields' => array( 'id', 'name' ), 'limit' => 2000 ),
			)
		);
		if ( is_wp_error( $rows ) ) {
			// Not cached: a failed read must not become a permanent empty map
			// for the rest of the request.
			return $rows;
		}

		$known = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $row['id'], $row['name'] ) ) {
				$known[ erp7sync_fm_lower( (string) $row['name'] ) ] = (int) $row['id'];
			}
		}

		$this->erp7sync_tag_map = $known;

		return $known;
	}

	/**
	 * Tag names for these Odoo product.tag ids.
	 *
	 * @param int[] $ids Odoo product.tag ids.
	 * @return string[]|WP_Error Names, in the order Odoo returned them.
	 */
	public function read_product_tag_names( array $ids ) {
		// Held for the request, across instances: the importer builds a new API
		// object per product, and a batch of products shares a handful of tags.
		// The first miss reads the whole tag table, so a run of imports costs one
		// Odoo call instead of one per product. Not kept longer, so a tag renamed
		// in Odoo is right on the next run.
		static $erp7sync_known = array();
		static $erp7sync_table_read = false;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$missing = array_values( array_diff( $ids, array_keys( $erp7sync_known ) ) );
		if ( ! empty( $missing ) && ! $erp7sync_table_read ) {
			$rows = $this->call_method( 'product.tag', 'search_read', array( array(), array( 'fields' => array( 'id', 'name' ), 'limit' => 2000 ) ) );
			if ( ! is_wp_error( $rows ) ) {
				$erp7sync_table_read = true;
				foreach ( (array) $rows as $row ) {
					if ( isset( $row['id'], $row['name'] ) && '' !== (string) $row['name'] ) {
						$erp7sync_known[ (int) $row['id'] ] = (string) $row['name'];
					}
				}
			}
			$missing = array_values( array_diff( $ids, array_keys( $erp7sync_known ) ) );
		}

		// Beyond the table read (a larger table, or a tag added since): ask for
		// just those.
		if ( ! empty( $missing ) ) {
			$rows = $this->call_method( 'product.tag', 'read', array( $missing, array( 'id', 'name' ) ) );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			foreach ( (array) $rows as $row ) {
				if ( isset( $row['id'], $row['name'] ) && '' !== (string) $row['name'] ) {
					$erp7sync_known[ (int) $row['id'] ] = (string) $row['name'];
				}
			}
		}

		$names = array();
		foreach ( $ids as $id ) {
			if ( isset( $erp7sync_known[ $id ] ) ) {
				$names[] = $erp7sync_known[ $id ];
			}
		}

		return $names;
	}

	/**
	 * Which of these templates actually have a main image in Odoo.
	 *
	 * Asked before an images-only run queues anything, so a catalogue where most
	 * products have no photo does not queue a job for every one of them. The
	 * dispatcher would settle those jobs without downloading anything — the
	 * checksum check already sees to that — but each one still costs a queue row,
	 * a dispatcher slot and a share of two batched Odoo reads, every run, for an
	 * answer Odoo gave us the first time.
	 *
	 * Read in chunks: `res_id in (...)` with twenty thousand ids is a request
	 * Odoo should not be asked to parse.
	 *
	 * @param int[] $template_ids Odoo product.template IDs.
	 * @return int[]|WP_Error The subset that has an image, or the error that
	 *                        stopped us finding out.
	 */
	public function templates_with_images( array $template_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$chunk_size = max( 1, (int) apply_filters( 'erp7sync_image_presence_chunk', 500 ) );
		$with       = array();

		foreach ( array_chunk( $ids, $chunk_size ) as $chunk ) {
			$rows = $this->call_method(
				'ir.attachment',
				'search_read',
				array(
					array(
						array( 'res_model', '=', 'product.template' ),
						array( 'res_field', '=', 'image_1920' ),
						array( 'res_id', 'in', $chunk ),
					),
					array( 'fields' => array( 'res_id', 'file_size' ) ),
				)
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			if ( ! is_array( $rows ) ) {
				return new WP_Error( 'erp7sync_image_presence', __( 'Odoo returned an unexpected reply when asked which products have images.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
			}
			foreach ( $rows as $row ) {
				$tid = isset( $row['res_id'] ) ? absint( $row['res_id'] ) : 0;
				if ( $tid ) {
					$with[ $tid ] = true;
				}
			}
		}

		return array_values( array_map( 'absint', array_keys( $with ) ) );
	}

	/**
	 * Whether a product's main image has to be downloaded, judged by checksum.
	 *
	 * The rules of deferred_image_needed(), with the checksum of Odoo's image in
	 * place of the template's write_date, which moves on any edit: no image in
	 * Odoo means nothing to fetch (an existing WooCommerce image is left alone),
	 * and an existing image is replaced only when "Update existing products" is
	 * on and the image itself changed.
	 *
	 * @param array|null $state           has_image + image_checksum, or null when not linked yet.
	 * @param string     $odoo_checksum   Checksum of Odoo's image, '' when it has none.
	 * @param bool       $update_existing Whether "Update existing products" is on.
	 * @return bool
	 */
	protected function image_download_needed( $state, $odoo_checksum, $update_existing ) {
		if ( ! is_array( $state ) ) {
			return true;
		}
		if ( '' === (string) $odoo_checksum ) {
			return false;
		}
		if ( empty( $state['has_image'] ) ) {
			return true;
		}
		return $update_existing && ! hash_equals( (string) ( $state['image_checksum'] ?? '' ), (string) $odoo_checksum );
	}

	/**
	 * Image state of the WooCommerce products linked to these templates.
	 *
	 * One query for the batch: whether each has a featured image, and the Odoo
	 * write_date at which its image was last read.
	 *
	 * @param array $template_ids Odoo product.template IDs.
	 * @return array<int,array{has_image:bool,image_write_date:string}>
	 */
	protected function collect_deferred_image_state( array $template_ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $template_ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$ids_sql = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Integer list built above.
		$rows = $wpdb->get_results(
			"SELECT tpl.meta_value AS template_id,
				MAX( img.meta_value ) AS thumbnail_id,
				MAX( iwd.meta_value ) AS image_write_date,
				MAX( mwd.meta_value ) AS media_write_date,
				MAX( ics.meta_value ) AS image_checksum,
				MAX( isz.meta_value ) AS image_size
			 FROM {$wpdb->postmeta} tpl
			 INNER JOIN {$wpdb->posts} p ON p.ID = tpl.post_id AND p.post_type = 'product' AND p.post_status <> 'trash'
			 LEFT JOIN {$wpdb->postmeta} img ON img.post_id = tpl.post_id AND img.meta_key = '_thumbnail_id'
			 LEFT JOIN {$wpdb->postmeta} iwd ON iwd.post_id = tpl.post_id AND iwd.meta_key = '_erp7sync_image_write_date'
			 LEFT JOIN {$wpdb->postmeta} mwd ON mwd.post_id = tpl.post_id AND mwd.meta_key = '_erp7sync_fm_media_write_date'
			 LEFT JOIN {$wpdb->postmeta} ics ON ics.post_id = tpl.post_id AND ics.meta_key = '_erp7sync_image_checksum'
			 LEFT JOIN {$wpdb->postmeta} isz ON isz.post_id = tpl.post_id AND isz.meta_key = '_erp7sync_image_size'
			 WHERE tpl.meta_key = '_odoo_product_id' AND tpl.meta_value IN ({$ids_sql})
			 GROUP BY tpl.meta_value",
			ARRAY_A
		);
		$state = array();
		foreach ( (array) $rows as $row ) {
			$tid = absint( $row['template_id'] );
			if ( $tid ) {
				$state[ $tid ] = array(
					'has_image'        => absint( $row['thumbnail_id'] ) > 0,
					'image_write_date' => (string) $row['image_write_date'],
					'media_write_date' => (string) $row['media_write_date'],
					'image_checksum'   => strtolower( (string) $row['image_checksum'] ),
					'image_size'       => (string) $row['image_size'],
				);
			}
		}
		return $state;
	}

	/**
	 * Apply the deferred Odoo eCommerce import: description then gallery.
	 *
	 * Runs from its own queue row, after the product import has already written
	 * the product. Nothing here is allowed to fail the import that produced it.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $template_id Odoo product.template ID.
	 * @return true|WP_Error
	 */
	public function apply_product_import_extras( $product, $template_id ) {
		$template_id = absint( $template_id );
		if ( ! $product || ! $template_id ) {
			return new WP_Error( 'invalid_import_extras', __( 'Product and Odoo template ID are required for eCommerce import extras.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) );
		}

		$settings = get_option( 'erp7sync_integration_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		$want_description = 'yes' === ( isset( $settings['product_import_ecommerce_description'] ) ? $settings['product_import_ecommerce_description'] : 'no' );
		$want_gallery     = 'yes' === ( isset( $settings['product_import_ecommerce_gallery'] ) ? $settings['product_import_ecommerce_gallery'] : 'no' );

		$want_image       = function_exists( 'erp7sync_deferred_image_import_enabled' ) && erp7sync_deferred_image_import_enabled();
		$want_media       = function_exists( 'erp7sync_fm_media_import_enabled' ) && erp7sync_fm_media_import_enabled();

		if ( function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run() ) {
			$want_description = false;
			$want_image       = 'yes' === ( isset( $settings['product_import_include_images'] ) ? $settings['product_import_include_images'] : 'yes' );
		}

		if ( ! $want_description && ! $want_gallery && ! $want_image && ! $want_media ) {
			return true;
		}

		// The main image first: it is what shoppers see in the catalogue, and it
		// no longer arrives with the product itself.
		if ( $want_image ) {
			$result = $this->maybe_import_featured_image( $product, $template_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		// Media from field mapping rules: base64 again, so read here rather than
		// inside the import callback.
		if ( $want_media && function_exists( 'erp7sync_fm_import_media' ) ) {
			$result = erp7sync_fm_import_media(
				$product,
				$template_id,
				function ( $model, $domain, $fields ) {
					return $this->call_method( $model, 'search_read', array( $domain, array( 'fields' => $fields ) ) );
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$stamp = $this->call_method( 'product.template', 'read', array( array( $template_id ), array( 'fields' => array( 'write_date' ) ) ) );
			if ( ! is_wp_error( $stamp ) && isset( $stamp[0]['write_date'] ) && is_string( $stamp[0]['write_date'] ) ) {
				update_post_meta( $product->get_id(), '_erp7sync_fm_media_write_date', trim( $stamp[0]['write_date'] ) );
			}
		}

		if ( ! $want_description && ! $want_gallery ) {
			return true;
		}

		$fields = $this->detect_ecommerce_fields();
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		if ( $want_description && '' !== $fields['description'] ) {
			$result = $this->maybe_import_ecommerce_description( $product, $template_id, $fields['description'] );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			// Filled in once; from now on it is the store's product like any other.
			delete_post_meta( $product->get_id(), '_erp7sync_created_from_odoo' );
		}

		if ( $want_gallery && '' !== $fields['gallery'] ) {
			$result = $this->maybe_import_ecommerce_gallery( $product, $template_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Group a batch's main image reads into a few Odoo calls.
	 *
	 * Templates the checksum check cleared (no image, or the same one) are left
	 * out: nothing is read for them. A group closes at a count or at a byte size,
	 * whichever comes first, using the sizes Odoo reported with the checksums; an
	 * image bigger than the cap gets a group to itself.
	 *
	 * @param int[] $template_ids Templates in the order the step will import them.
	 * @return array<int,int[]> The groups, for inspection.
	 */
	public function plan_featured_image_reads( array $template_ids ) {
		$this->erp7sync_featured_plan   = array();
		$this->erp7sync_featured_chunks = array();
		$this->erp7sync_featured_rows   = array();

		$count_cap = max( 1, (int) apply_filters( 'erp7sync_import_image_batch_size', 10 ) );
		$byte_cap  = max( 1, (int) apply_filters( 'erp7sync_import_image_batch_bytes', 8 * MB_IN_BYTES ) );

		$chunk = array();
		$bytes = 0;
		foreach ( array_values( array_unique( array_filter( array_map( 'absint', $template_ids ) ) ) ) as $tid ) {
			if ( isset( $this->erp7sync_featured_needed[ $tid ] ) && false === $this->erp7sync_featured_needed[ $tid ] ) {
				continue;
			}
			$size = isset( $this->erp7sync_image_sizes[ $tid ] ) ? (int) $this->erp7sync_image_sizes[ $tid ] : 0;
			if ( $chunk && ( count( $chunk ) >= $count_cap || $bytes + $size > $byte_cap ) ) {
				$this->erp7sync_featured_chunks[] = $chunk;
				$chunk = array();
				$bytes = 0;
			}
			$chunk[] = $tid;
			$bytes  += $size;
		}
		if ( $chunk ) {
			$this->erp7sync_featured_chunks[] = $chunk;
		}
		foreach ( $this->erp7sync_featured_chunks as $index => $ids ) {
			foreach ( $ids as $tid ) {
				$this->erp7sync_featured_plan[ $tid ] = $index;
			}
		}
		return $this->erp7sync_featured_chunks;
	}

	/**
	 * A planned template's image row, reading its whole group on first use.
	 *
	 * @param int $template_id Odoo product.template ID.
	 * @return array|null Rows in the shape of a one-template read, or null when
	 *                    the template was not planned or its group's read failed
	 *                    (the caller then reads it alone).
	 */
	protected function read_planned_featured_image( $template_id ) {
		$template_id = absint( $template_id );
		if ( array_key_exists( $template_id, $this->erp7sync_featured_rows ) ) {
			$row = $this->erp7sync_featured_rows[ $template_id ];
			unset( $this->erp7sync_featured_rows[ $template_id ] );
			return empty( $row ) ? array() : array( $row );
		}
		if ( ! isset( $this->erp7sync_featured_plan[ $template_id ] ) ) {
			return null;
		}

		$index = $this->erp7sync_featured_plan[ $template_id ];
		$ids   = isset( $this->erp7sync_featured_chunks[ $index ] ) ? $this->erp7sync_featured_chunks[ $index ] : array( $template_id );
		foreach ( $ids as $tid ) {
			unset( $this->erp7sync_featured_plan[ $tid ] );
		}
		unset( $this->erp7sync_featured_chunks[ $index ] );
		// The previous group's leftovers belong to products that were skipped;
		// dropping them keeps memory to one group of images.
		$this->erp7sync_featured_rows = array();

		$rows = $this->call_method(
			'product.template',
			'read',
			array(
				$ids,
				array( 'fields' => array( 'id', function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920', 'write_date' ) ),
			)
		);
		if ( is_wp_error( $rows ) || ! is_array( $rows ) ) {
			if ( $this->logger ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Grouped image read for %d product(s) failed, reading them one at a time: %s' ),
						count( $ids ),
						is_wp_error( $rows ) ? $rows->get_error_message() : 'unexpected reply'
					),
					'product-import'
				);
			}
			return null;
		}
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['id'] ) ) {
				$this->erp7sync_featured_rows[ absint( $row['id'] ) ] = $row;
			}
		}
		// A template Odoo did not return no longer exists: an empty answer, as a
		// read of that template alone would give.
		foreach ( $ids as $tid ) {
			if ( ! array_key_exists( $tid, $this->erp7sync_featured_rows ) ) {
				$this->erp7sync_featured_rows[ $tid ] = array();
			}
		}
		return $this->read_planned_featured_image( $template_id );
	}

	/**
	 * Set the product's featured image from Odoo's main image.
	 *
	 * Read here rather than inside the import callback (see
	 * import_products_bulk()), in groups when the image step planned them. Unchanged images are not uploaded again, and an
	 * existing image is only replaced when "Update existing products" is on.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $template_id Odoo product.template ID.
	 * @return true|WP_Error
	 */
	protected function maybe_import_featured_image( $product, $template_id ) {
		$product_id  = $product->get_id();
		$template_id = absint( $template_id );

		$force_images = function_exists( 'erp7sync_image_import_run' ) && erp7sync_image_import_run();
		$update_image = 'yes' === erp7sync_get_setting( 'product_import_update', 'no' ) && erp7sync_product_update_field_on( 'images' );
		if ( ! $force_images && ! $update_image && has_post_thumbnail( $product_id ) ) {
			return true;
		}

		// The batch check compared this image with the one Odoo holds and found
		// nothing to fetch. A product with a gallery still comes through here, and
		// had its main image downloaded again on every run.
		if ( isset( $this->erp7sync_featured_needed[ $template_id ] ) && false === $this->erp7sync_featured_needed[ $template_id ] ) {
			return true;
		}

		// With the rest of its group when the image step planned one: one call for
		// several products instead of one each. Otherwise — or when that group's
		// read failed — this template alone, as before.
		$rows = $this->read_planned_featured_image( $template_id );
		if ( null === $rows ) {
			$rows = $this->call_method(
				'product.template',
				'read',
				array(
					array( $template_id ),
					array( 'fields' => array( function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920', 'write_date' ) ),
				)
			);
		}
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$row        = ( is_array( $rows ) && isset( $rows[0] ) && is_array( $rows[0] ) ) ? $rows[0] : array();
		$image_b64  = function_exists( 'erp7sync_odoo_row_image_base64' ) ? erp7sync_odoo_row_image_base64( $row ) : ( isset( $row['image_1920'] ) ? erp7sync_odoo_binary_base64( $row['image_1920'] ) : '' );
		$write_date = ( isset( $row['write_date'] ) && is_string( $row['write_date'] ) ) ? trim( $row['write_date'] ) : '';
		$image_field = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';

		// Odoo sends false for "no image": nothing to set, and the existing
		// WooCommerce image, if any, is left alone.
		if ( '' !== $image_b64 ) {
			$hash = md5( $image_b64 );
			$prev = (string) get_post_meta( $product_id, '_odoo_image_hash', true );
			if ( ! ( $prev && hash_equals( $prev, $hash ) && has_post_thumbnail( $product_id ) ) ) {
				// Noted before the replacement: afterwards the product points at
				// the new file and the old id is unrecoverable.
				$erp7sync_prev_image = absint( get_post_thumbnail_id( $product_id ) );
				$attach_id = erp7sync_sideload_base64_image( $image_b64, 'odoo-product-' . $template_id . '.jpg', $product_id, 'Odoo Product ' . $template_id );
				if ( is_wp_error( $attach_id ) ) {
					return $attach_id;
				}
				set_post_thumbnail( $product_id, $attach_id );
				// It came from Odoo, so an export has no need to send it back.
				update_post_meta( $product_id, '_erp7sync_exported_image_id', (int) $attach_id );
				if ( function_exists( 'erp7sync_delete_replaced_product_image' ) ) {
					erp7sync_delete_replaced_product_image( $product_id, $erp7sync_prev_image, (int) $attach_id );
				}
				update_post_meta( $product_id, '_odoo_image_hash', $hash );
				$this->logger->activity(
					sprintf( 'Product image imported: %1$s (WooCommerce #%2$d, Odoo template %3$d)', get_the_title( $product_id ), $product_id, $template_id ),
					'product-import'
				);
			}
		}

		// The checksum Odoo keeps for this image is the sha1 of its original
		// bytes (image_1920). A smaller import size still uses that checksum so
		// the next run can skip an unchanged photo. Fall back to hashing the
		// bytes we downloaded when the lookup did not run.
		if ( '' !== $image_b64 ) {
			$odoo_checksum = isset( $this->erp7sync_odoo_image_checksums[ $template_id ] ) ? strtolower( (string) $this->erp7sync_odoo_image_checksums[ $template_id ] ) : '';
			update_post_meta(
				$product_id,
				'_erp7sync_image_checksum',
				'' !== $odoo_checksum ? $odoo_checksum : sha1( (string) base64_decode( $image_b64 ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Odoo image data, hashed only.
			);
			update_post_meta( $product_id, '_erp7sync_image_size', $image_field );
		} else {
			delete_post_meta( $product_id, '_erp7sync_image_checksum' );
			delete_post_meta( $product_id, '_erp7sync_image_size' );
		}

		// Recorded whether or not Odoo had an image, so the next run skips this
		// product until Odoo changes it.
		if ( '' !== $write_date ) {
			update_post_meta( $product_id, '_erp7sync_image_write_date', $write_date );
		}

		return true;
	}

	/**
	 * Copy Odoo's eCommerce description into the WooCommerce long description.
	 *
	 * This is the copy Odoo shows shoppers on its own website, so it outranks
	 * `description` (an internal note on most databases), which the main import
	 * already wrote. An empty value in Odoo changes nothing: the existing
	 * description stands rather than being blanked.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $template_id Odoo product.template ID.
	 * @param string     $field       Detected Odoo field name.
	 * @return true|WP_Error
	 */
	protected function maybe_import_ecommerce_description( $product, $template_id, $field ) {
		// A store that keeps its own descriptions keeps them here too. A product
		// the import has just created is still filled in: it has no text of its
		// own yet, only the sales description the import put there.
		if ( ! erp7sync_product_update_field_on( 'description' )
			&& '' !== trim( (string) $product->get_description() )
			&& '' === (string) get_post_meta( $product->get_id(), '_erp7sync_created_from_odoo', true ) ) {
			return true;
		}

		$rows = $this->call_method(
			'product.template',
			'read',
			array(
				array( $template_id ),
				array( 'fields' => array( $field ) ),
			)
		);

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		// Odoo sends boolean false for an empty HTML field.
		$html = ( is_array( $rows ) && isset( $rows[0][ $field ] ) && is_string( $rows[0][ $field ] ) )
			? $rows[0][ $field ]
			: '';

		if ( '' === trim( $html ) ) {
			return true;
		}

		$clean = wp_kses_post( $html );
		$hash  = md5( $clean );

		$product_id = $product->get_id();

		// Compare against what the product actually shows, not against what was
		// last fetched: the main product import rewrites the long description
		// from Odoo `description` on every run, so a fetch-only hash would skip
		// the re-apply and leave the internal note in place.
		if ( hash_equals( md5( (string) $product->get_description() ), $hash ) ) {
			update_post_meta( $product_id, '_erp7sync_ecommerce_desc_hash', $hash );
			return true;
		}

		$product->set_description( $clean );
		$product->save();
		update_post_meta( $product_id, '_erp7sync_ecommerce_desc_hash', $hash );

		$this->logger->activity(
			sprintf( 'eCommerce description imported: %1$s (WooCommerce #%2$d, Odoo template %3$d)', get_the_title( $product_id ), $product_id, $template_id ),
			'product-import'
		);

		return true;
	}

	/**
	 * Replace the WooCommerce gallery with Odoo's eCommerce extra media.
	 *
	 * Odoo is the source of truth: the gallery ends up as exactly the Odoo
	 * images, in Odoo's sequence order. Images are base64 and are the expensive
	 * part of this job, so they are only fetched once the cheap listing shows
	 * something actually changed, and then only a few at a time.
	 *
	 * The main image is left out: it is the featured image already. Odoo 20 lists
	 * it as the first extra image, which put it in the gallery a second time.
	 *
	 * @param WC_Product $product     WooCommerce product.
	 * @param int        $template_id Odoo product.template ID.
	 * @return true|WP_Error
	 */
	protected function maybe_import_ecommerce_gallery( $product, $template_id ) {
		$product_id  = $product->get_id();
		$max_images  = $this->gallery_max_images();
		$image_field = function_exists( 'erp7sync_product_import_image_field' ) ? erp7sync_product_import_image_field() : 'image_1920';

		// A store that keeps its own images keeps its gallery; an empty one is
		// still filled, as the main image is.
		if ( ! erp7sync_product_update_field_on( 'images' ) && ! empty( $product->get_gallery_image_ids() ) ) {
			return true;
		}

		// Cheap pass: ids, order and write stamps only — no image bytes.
		$listing = $this->gallery_listing( $template_id, $max_images );
		if ( is_wp_error( $listing ) ) {
			return $listing;
		}

		$fingerprint = array( $image_field );
		foreach ( $listing as $row ) {
			$fingerprint[] = array(
				absint( isset( $row['id'] ) ? $row['id'] : 0 ),
				isset( $row['sequence'] ) ? (int) $row['sequence'] : 0,
				isset( $row['write_date'] ) ? (string) $row['write_date'] : '',
			);
		}

		$signature = md5( (string) wp_json_encode( $fingerprint ) );
		$previous  = (string) get_post_meta( $product_id, '_erp7sync_gallery_signature', true );

		if ( '' !== $previous && hash_equals( $previous, $signature ) ) {
			$expected = get_post_meta( $product_id, '_erp7sync_gallery_attachment_ids', true );
			$expected = is_array( $expected ) ? array_map( 'absint', $expected ) : array();
			$current  = array_map( 'absint', (array) $product->get_gallery_image_ids() );

			// Odoo has not moved and the product still carries what we built.
			if ( $expected === $current ) {
				return true;
			}
		}

		// Odoo has no extra media. Only clear the gallery if a previous run of
		// this job set it — never wipe a gallery a shop owner built by hand.
		if ( empty( $listing ) ) {
			if ( '' === $previous ) {
				return true;
			}

			$this->clear_imported_gallery( $product );
			update_post_meta( $product_id, '_erp7sync_gallery_signature', $signature );

			return true;
		}

		$previous_map = get_post_meta( $product_id, '_erp7sync_gallery_map', true );
		$previous_map = is_array( $previous_map ) ? $previous_map : array();

		// The featured image as Odoo last sent it. An extra image with the same
		// bytes is that picture again: a build between Odoo 19 and 20 can list it
		// too without reporting itself as 20.
		$main_hash = (string) get_post_meta( $product_id, '_odoo_image_hash', true );

		// Only fetch the bytes for images that are new or have changed.
		$needed = array();
		foreach ( $listing as $row ) {
			$odoo_image_id = absint( isset( $row['id'] ) ? $row['id'] : 0 );
			if ( ! $odoo_image_id ) {
				continue;
			}

			$known = isset( $previous_map[ $odoo_image_id ] ) ? $previous_map[ $odoo_image_id ] : null;
			$stamp = isset( $row['write_date'] ) ? (string) $row['write_date'] : '';
			$stored_size = is_array( $known ) && ! empty( $known['image_size'] ) ? (string) $known['image_size'] : 'image_1920';

			$unchanged = is_array( $known ) && isset( $known['write_date'] ) && (string) $known['write_date'] === $stamp;

			// Fetched before and found to be the main image, which has not changed since.
			if ( $unchanged && $stored_size === $image_field && ! empty( $known['main_hash'] ) && hash_equals( (string) $known['main_hash'], $main_hash ) ) {
				continue;
			}

			// A picture this store sent to Odoo is the shop's own file: whatever
			// size the import is set to, there is nothing to fetch back.
			$reusable = $unchanged
				&& ! empty( $known['attachment'] )
				&& ( ! empty( $known['own_file'] ) || $stored_size === $image_field )
				&& 'attachment' === get_post_type( absint( $known['attachment'] ) );

			if ( ! $reusable ) {
				$needed[] = $odoo_image_id;
			}
		}

		$blobs = array();
		if ( ! empty( $needed ) ) {
			if ( function_exists( 'erp7sync_set_import_extras_activity' ) ) {
				erp7sync_set_import_extras_activity(
					sprintf(
						/* translators: 1: number of images, 2: product name. */
						_n(
							'Fetching %1$d image for "%2$s"',
							'Fetching %1$d images for "%2$s"',
							count( $needed ),
							'erp7-solutions-sync-for-odoo-and-woocommerce'
						),
						count( $needed ),
						$product->get_name()
					)
				);
			}

			$chunk_size = max( 1, (int) apply_filters( 'erp7sync_gallery_image_chunk', 5 ) );
			foreach ( array_chunk( $needed, $chunk_size ) as $slice ) {
				$rows = $this->call_method(
					'product.image',
					'read',
					array(
						$slice,
						array( 'fields' => array( 'id', $image_field ) ),
					)
				);

				if ( is_wp_error( $rows ) ) {
					return $rows;
				}

				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$row_id = absint( isset( $row['id'] ) ? $row['id'] : 0 );
					$blob   = function_exists( 'erp7sync_odoo_row_image_base64' ) ? erp7sync_odoo_row_image_base64( $row ) : ( isset( $row['image_1920'] ) ? erp7sync_odoo_binary_base64( $row['image_1920'] ) : '' );
					if ( $row_id && '' !== $blob ) {
						$blobs[ $row_id ] = $blob;
					}
				}
			}
		}

		$max_bytes   = max( 1024, (int) apply_filters( 'erp7sync_gallery_image_max_bytes', 8 * 1024 * 1024 ) );
		$new_map     = array();
		$gallery_ids = array();
		$wanted      = array_flip( $needed );

		// An image that was wanted but did not make it into the gallery must not
		// be recorded as done, or the signature check would skip it forever.
		$incomplete = false;

		foreach ( $listing as $row ) {
			$odoo_image_id = absint( isset( $row['id'] ) ? $row['id'] : 0 );
			if ( ! $odoo_image_id ) {
				continue;
			}

			$stamp = isset( $row['write_date'] ) ? (string) $row['write_date'] : '';
			$known = isset( $previous_map[ $odoo_image_id ] ) ? $previous_map[ $odoo_image_id ] : null;

			// Unchanged and still present: keep the attachment we already made.
			if ( ! isset( $blobs[ $odoo_image_id ] ) && is_array( $known ) && ! empty( $known['attachment'] ) ) {
				$attachment_id = absint( $known['attachment'] );
				if ( 'attachment' === get_post_type( $attachment_id ) ) {
					// Wanted fresh bytes but got none — keep the old picture
					// rather than dropping it, and come back for it next time.
					if ( isset( $wanted[ $odoo_image_id ] ) ) {
						$incomplete = true;
					}
					$new_map[ $odoo_image_id ] = array_merge(
						$known,
						array(
							'attachment' => $attachment_id,
							'write_date' => $stamp,
							'image_size' => isset( $wanted[ $odoo_image_id ] ) && ! empty( $known['image_size'] )
								? (string) $known['image_size']
								: $image_field,
						)
					);
					$gallery_ids[] = $attachment_id;
					continue;
				}
			}

			// The main image under another id: it is the featured image already.
			// Remembered, so it is not fetched again to find that out.
			$is_main = isset( $blobs[ $odoo_image_id ] )
				? ( '' !== $main_hash && hash_equals( $main_hash, md5( $blobs[ $odoo_image_id ] ) ) )
				: ( ! isset( $wanted[ $odoo_image_id ] ) && is_array( $known ) && ! empty( $known['main_hash'] ) );
			if ( $is_main ) {
				$new_map[ $odoo_image_id ] = array(
					'attachment' => 0,
					'write_date' => $stamp,
					'image_size' => $image_field,
					'main_hash'  => $main_hash,
				);
				continue;
			}

			if ( ! isset( $blobs[ $odoo_image_id ] ) ) {
				$incomplete = true;
				continue;
			}

			$decoded_size = (int) ( strlen( $blobs[ $odoo_image_id ] ) * 3 / 4 );
			if ( $decoded_size > $max_bytes ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Skipped Odoo gallery image %1$d for product %2$d: %3$d bytes exceeds the %4$d byte ceiling.' ),
						$odoo_image_id,
						$product_id,
						$decoded_size,
						$max_bytes
					),
					'product-import'
				);
				$incomplete = true;
				continue;
			}

			$name     = isset( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '';
			$filename = 'odoo-product-' . $template_id . '-img-' . $odoo_image_id . '.jpg';

			$attachment_id = erp7sync_sideload_base64_image(
				$blobs[ $odoo_image_id ],
				$filename,
				$product_id,
				'' !== $name ? $name : ( 'Odoo Product ' . $template_id . ' image ' . $odoo_image_id )
			);

			if ( is_wp_error( $attachment_id ) ) {
				$this->logger->warning(
					sprintf(
						erp7sync_log_text( 'Could not attach Odoo gallery image %1$d for product %2$d: %3$s' ),
						$odoo_image_id,
						$product_id,
						$attachment_id->get_error_message()
					),
					'product-import'
				);
				$incomplete = true;
				continue;
			}

			$new_map[ $odoo_image_id ] = array(
				'attachment' => (int) $attachment_id,
				'write_date' => $stamp,
				'image_size' => $image_field,
			);
			$gallery_ids[] = (int) $attachment_id;
		}

		// Only the main image was listed. Same as no extra media: a gallery the
		// shop owner built by hand stays.
		if ( ! $gallery_ids && ! $incomplete && '' === $previous ) {
			update_post_meta( $product_id, '_erp7sync_gallery_map', $new_map );
			return true;
		}

		$product->set_gallery_image_ids( $gallery_ids );
		$product->save();

		$this->delete_superseded_gallery_attachments( $product_id, $previous_map, $new_map );

		update_post_meta( $product_id, '_erp7sync_gallery_map', $new_map );
		update_post_meta( $product_id, '_erp7sync_gallery_attachment_ids', $gallery_ids );

		if ( $incomplete ) {
			// Leave the signature stale so the next pass tries the stragglers.
			delete_post_meta( $product_id, '_erp7sync_gallery_signature' );
		} else {
			update_post_meta( $product_id, '_erp7sync_gallery_signature', $signature );
		}

		$this->logger->activity(
			sprintf(
				/* translators: 1: image count, 2: product name, 3: product id, 4: template id */
				_n(
					'%1$d gallery image imported: %2$s (WooCommerce #%3$d, Odoo template %4$d)',
					'%1$d gallery images imported: %2$s (WooCommerce #%3$d, Odoo template %4$d)',
					count( $gallery_ids ),
					'erp7-solutions-sync-for-odoo-and-woocommerce'
				),
				count( $gallery_ids ),
				get_the_title( $product_id ),
				$product_id,
				$template_id
			),
			'product-import'
		);

		return true;
	}

	/**
	 * Empty a gallery this job previously filled.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @return void
	 */
	protected function clear_imported_gallery( $product ) {
		$product_id   = $product->get_id();
		$previous_map = get_post_meta( $product_id, '_erp7sync_gallery_map', true );
		$previous_map = is_array( $previous_map ) ? $previous_map : array();

		$product->set_gallery_image_ids( array() );
		$product->save();

		$this->delete_superseded_gallery_attachments( $product_id, $previous_map, array() );

		update_post_meta( $product_id, '_erp7sync_gallery_map', array() );
		update_post_meta( $product_id, '_erp7sync_gallery_attachment_ids', array() );
	}

	/**
	 * Remove attachments this job created that the new gallery no longer uses.
	 *
	 * Scoped to attachments recorded in our own map and still parented to the
	 * product, so a picture the shop owner uploaded by hand is never touched.
	 * Nor is one the export sent to Odoo: it is in the map too, but the file is
	 * the shop's.
	 *
	 * @param int   $product_id   WooCommerce product ID.
	 * @param array $previous_map Old odoo_image_id => attachment map.
	 * @param array $new_map      New odoo_image_id => attachment map.
	 * @return void
	 */
	protected function delete_superseded_gallery_attachments( $product_id, $previous_map, $new_map ) {
		if ( ! apply_filters( 'erp7sync_gallery_delete_orphans', true, $product_id ) ) {
			return;
		}

		$keep = array();
		foreach ( $new_map as $entry ) {
			if ( ! empty( $entry['attachment'] ) ) {
				$keep[ absint( $entry['attachment'] ) ] = true;
			}
		}

		foreach ( $previous_map as $entry ) {
			$attachment_id = ! empty( $entry['attachment'] ) ? absint( $entry['attachment'] ) : 0;
			if ( ! $attachment_id || isset( $keep[ $attachment_id ] ) || ! empty( $entry['own_file'] ) ) {
				continue;
			}

			if ( 'attachment' !== get_post_type( $attachment_id ) ) {
				continue;
			}

			if ( absint( wp_get_post_parent_id( $attachment_id ) ) !== absint( $product_id ) ) {
				continue;
			}

			if ( absint( get_post_thumbnail_id( $product_id ) ) === $attachment_id ) {
				continue;
			}

			wp_delete_attachment( $attachment_id, true );
		}
	}

	/**
	 * Refresh Woo ↔ Odoo product.category mappings once per export run.
	 *
	 * Fetches the Odoo tree (paginated), repairs stale `_odoo_category_id` term
	 * meta, creates missing parents then children, and fills request cache.
	 *
	 * @return int|WP_Error Number of Woo terms mapped, or error.
	 */
	public function refresh_product_category_mappings() {
		if ( function_exists( 'erp7sync_get_setting' ) && 'yes' !== erp7sync_get_setting( 'product_export_categories', 'yes' ) ) {
			return 0;
		}

		$records = $this->fetch_all_odoo_product_categories();
		if ( is_wp_error( $records ) ) {
			return $records;
		}

		$this->index_odoo_product_categories( $records );

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 0,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		if ( empty( $terms ) || ! is_array( $terms ) ) {
			return 0;
		}

		$mapped = 0;
		foreach ( $this->order_woo_terms_parent_first( $terms ) as $term ) {
			$result = $this->resolve_or_create_odoo_category_for_term( $term, $this->expected_odoo_parent_for_woo_term( $term ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( $result ) {
				++$mapped;
			}
		}

		return $mapped;
	}

	/**
	 * Mapped Odoo category id for a Woo term. Term meta + request cache. No API.
	 *
	 * @param int $term_id WooCommerce product_cat term ID.
	 * @return int
	 */
	public function get_mapped_odoo_category_id( $term_id ) {
		$term_id = absint( $term_id );
		if ( ! $term_id ) {
			return 0;
		}
		if ( isset( $this->erp7sync_term_odoo_cache[ $term_id ] ) ) {
			return (int) $this->erp7sync_term_odoo_cache[ $term_id ];
		}
		$odoo_id = absint( get_term_meta( $term_id, '_odoo_category_id', true ) );
		if ( $odoo_id ) {
			$this->erp7sync_term_odoo_cache[ $term_id ] = $odoo_id;
		}
		return $odoo_id;
	}

	/**
	 * Deepest assigned Woo category (skip default Uncategorized when another exists).
	 *
	 * @param WC_Product $product Product.
	 * @return int Term ID or 0.
	 */
	public function resolve_product_export_leaf_term( $product ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return 0;
		}

		$ids = array_map( 'absint', (array) $product->get_category_ids() );
		$ids = array_values( array_filter( $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$default_id  = (int) get_option( 'default_product_cat', 0 );
		$non_default = array_values(
			array_filter(
				$ids,
				static function ( $id ) use ( $default_id ) {
					return $id && (int) $id !== $default_id;
				}
			)
		);
		$candidates = ! empty( $non_default ) ? $non_default : array();
		if ( empty( $candidates ) ) {
			return 0;
		}

		$best       = 0;
		$best_depth = -1;
		foreach ( $candidates as $term_id ) {
			$ancestors = get_ancestors( $term_id, 'product_cat' );
			$depth     = is_array( $ancestors ) ? count( $ancestors ) : 0;
			if ( $depth > $best_depth || ( $depth === $best_depth && ( 0 === $best || $term_id < $best ) ) ) {
				$best_depth = $depth;
				$best       = $term_id;
			}
		}

		return $best;
	}

	/**
	 * Write product.template categ_id from the persisted Woo mapping.
	 *
	 * @param WC_Product $product     Product.
	 * @param int        $template_id Odoo template ID.
	 * @return true|WP_Error
	 */
	protected function maybe_export_product_category( $product, $template_id ) {
		if ( function_exists( 'erp7sync_get_setting' ) && 'yes' !== erp7sync_get_setting( 'product_export_categories', 'yes' ) ) {
			return true;
		}

		$leaf_id = $this->resolve_product_export_leaf_term( $product );
		if ( ! $leaf_id ) {
			return true;
		}

		$odoo_id = $this->get_mapped_odoo_category_id( $leaf_id );
		if ( ! $odoo_id || $this->category_chain_needs_repair( $leaf_id ) ) {
			$odoo_id = $this->ensure_category_chain_mapped( $leaf_id );
		}
		if ( ! $odoo_id ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( '[Category] No Odoo mapping for Woo term %d on product %d; skipping categ_id write.' ), $leaf_id, $product->get_id() ),
				'api'
			);
			return new WP_Error(
				'category_unmapped',
				sprintf( 'No Odoo category mapping for WooCommerce term %d', $leaf_id )
			);
		}

		$current = absint( get_post_meta( $product->get_id(), '_odoo_category_id', true ) );
		if ( $current === (int) $odoo_id ) {
			return true;
		}

		$write = $this->update_record( 'product.template', $template_id, array( 'categ_id' => (int) $odoo_id ) );
		if ( is_wp_error( $write ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( '[Category] Failed to set categ_id %d on template %d: %s' ), $odoo_id, $template_id, $write->get_error_message() ),
				'api'
			);
			return $write;
		}

		update_post_meta( $product->get_id(), '_odoo_category_id', (int) $odoo_id );
		$this->logger->info(
			sprintf( erp7sync_log_text( '[Category] Set template %d categ_id to %d (Woo term %d) for product %d.' ), $template_id, $odoo_id, $leaf_id, $product->get_id() ),
			'api'
		);
		return true;
	}

	/**
	 * Map a single Woo term chain (parents then leaf). Used when bulk refresh did not run.
	 *
	 * @param int $term_id Woo term ID.
	 * @return int Odoo category ID or 0.
	 */
	/**
	 * Whether a term's mapped Odoo parents disagree with the Woo hierarchy.
	 *
	 * Reads term meta only — no Odoo call — so the per-product export path can
	 * ask this for free and pay for the full fetch-and-repair pass only when
	 * something is actually wrong. Legacy rows are detectable this way: a
	 * top-level Woo category filed under a guessed root recorded that root as
	 * its parent, where the expected parent is now 0.
	 *
	 * @param int $term_id Leaf product_cat term id.
	 * @return bool
	 */
	protected function category_chain_needs_repair( $term_id ) {
		$term_id = absint( $term_id );
		if ( ! $term_id ) {
			return false;
		}

		$chain = array_merge( array_reverse( get_ancestors( $term_id, 'product_cat' ) ), array( $term_id ) );
		foreach ( $chain as $tid ) {
			if ( ! $this->get_mapped_odoo_category_id( $tid ) ) {
				return true; // Never mapped: the chain has to be built anyway.
			}

			$term = get_term( $tid, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}

			// Not absint(): that turns the "parent not mapped" answer of -1 into
			// category 1. Unreachable here, because an unmapped term in the
			// chain has already returned true above — but only by that
			// invariant, so it is checked rather than relied on.
			$expected = (int) $this->expected_odoo_parent_for_woo_term( $term );
			if ( $expected < 0 ) {
				return true;
			}
			$recorded = absint( get_term_meta( $tid, '_odoo_category_parent_id', true ) );
			if ( $expected !== $recorded ) {
				return true;
			}
		}

		return false;
	}

	public function ensure_category_chain_mapped( $term_id ) {
		$term_id = absint( $term_id );
		if ( ! $term_id ) {
			return 0;
		}

		if ( empty( $this->erp7sync_odoo_categories_by_id ) ) {
			$fetched = $this->fetch_all_odoo_product_categories();
			if ( is_wp_error( $fetched ) ) {
				$this->logger->warning( sprintf( erp7sync_log_text( '[Category] Could not fetch Odoo categories for lazy map: %s' ), $fetched->get_error_message() ), 'api' );
				return 0;
			}
			$this->index_odoo_product_categories( $fetched );
		}

		// get_ancestors() returns closest-parent-first, so only that half is
		// reversed. Reversing the merged array instead put the leaf first, and
		// expected_odoo_parent_for_woo_term() only *looks up* a mapped parent —
		// it never creates one — so every child was written with no parent.
		$chain = array_merge( array_reverse( get_ancestors( $term_id, 'product_cat' ) ), array( $term_id ) );
		$last  = 0;
		foreach ( $chain as $tid ) {
			$term = get_term( $tid, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$result = $this->resolve_or_create_odoo_category_for_term( $term, $this->expected_odoo_parent_for_woo_term( $term ) );
			if ( is_wp_error( $result ) || ! $result ) {
				return 0;
			}
			$last = (int) $result;
		}

		return $last;
	}

	/**
	 * Paginated search_read of product.category.
	 *
	 * @return array|WP_Error
	 */
	protected function fetch_all_odoo_product_categories() {
		$page   = max( 50, min( 500, (int) apply_filters( 'erp7sync_product_category_fetch_page_size', 250 ) ) );
		$offset = 0;
		$all    = array();

		do {
			$batch = $this->search_read(
				'product.category',
				array(),
				array( 'id', 'name', 'parent_id' ),
				$page,
				$offset
			);
			if ( is_wp_error( $batch ) ) {
				return $batch;
			}
			if ( ! is_array( $batch ) || empty( $batch ) ) {
				break;
			}
			foreach ( $batch as $row ) {
				$all[] = $row;
			}
			$got     = count( $batch );
			$offset += $got;
		} while ( $got >= $page );

		return $all;
	}

	/**
	 * Build in-memory Odoo category indexes for this request.
	 *
	 * @param array $records Odoo product.category rows.
	 * @return void
	 */
	protected function index_odoo_product_categories( array $records ) {
		$this->erp7sync_odoo_categories_by_id  = array();
		$this->erp7sync_odoo_categories_by_key = array();

		foreach ( $records as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			if ( ! $id ) {
				continue;
			}
			$this->erp7sync_odoo_categories_by_id[ $id ] = $row;
			$name   = isset( $row['name'] ) ? (string) $row['name'] : '';
			$parent = $this->parse_odoo_many2one_id( isset( $row['parent_id'] ) ? $row['parent_id'] : null );
			$this->erp7sync_odoo_categories_by_key[ $this->odoo_category_index_key( $name, $parent ) ] = $id;
		}
	}

	/**
	 * Expected Odoo parent id for a Woo term. 0 means top level in Odoo.
	 *
	 * A top-level Woo category is top-level in Odoo too. This used to return
	 * whichever parentless Odoo category happened to be indexed first, on the
	 * assumption that Odoo has a single "All" root — but product.category
	 * allows many top-level records (Deliveries, Donations, Expenses, Goods,
	 * Services...), so the "root" was really just the first row of an unordered
	 * read, and every top-level Woo category ended up filed under it.
	 *
	 * @param WP_Term $term WooCommerce product_cat term.
	 * @return int
	 */
	protected function expected_odoo_parent_for_woo_term( $term ) {
		$woo_parent = isset( $term->parent ) ? absint( $term->parent ) : 0;
		if ( $woo_parent > 0 ) {
			// -1, not 0, when the Woo parent has no Odoo category yet.
			//
			// Returning 0 said "top level", and the lookup key is name plus
			// parent — so every unmapped child collapsed onto the same key as
			// any other child of the same name under a different parent. A store
			// with "Mujer / Camisetas" and "Hombre / Camisetas" had both of them
			// resolve to one Odoo category and both stamped with its id, which
			// is what let the import place products in the wrong one.
			$erp7sync_parent = $this->get_mapped_odoo_category_id( $woo_parent );
			return $erp7sync_parent > 0 ? $erp7sync_parent : -1;
		}
		return 0;
	}

	/**
	 * Find or create the Odoo category for one Woo term and persist term meta.
	 *
	 * @param WP_Term $term             Woo term.
	 * @param int     $expected_parent  Odoo parent id (0 = Odoo root / false).
	 * @return int|WP_Error
	 */
	protected function resolve_or_create_odoo_category_for_term( $term, $expected_parent ) {
		$term_id = isset( $term->term_id ) ? absint( $term->term_id ) : 0;
		if ( ! $term_id ) {
			return 0;
		}

		// A negative expected parent means the Woo parent has no Odoo category
		// yet, so where this one belongs is not known. Guessing "top level"
		// collided it with same-named children of other parents; absint() would
		// turn it into category 1, which is worse. Leave it for the next run,
		// by which time the parent is mapped.
		if ( (int) $expected_parent < 0 ) {
			$this->logger->info(
				sprintf(
					erp7sync_log_text( '[Category] Skipped Woo category "%1$s" (%2$d): its parent has no Odoo category yet, so where it belongs is not known.' ),
					isset( $term->name ) ? $term->name : '',
					$term_id
				),
				'api'
			);
			return 0;
		}

		$expected_parent = absint( $expected_parent );
		$stored          = $this->get_mapped_odoo_category_id( $term_id );
		if ( $stored && isset( $this->erp7sync_odoo_categories_by_id[ $stored ] ) ) {
			$row           = $this->erp7sync_odoo_categories_by_id[ $stored ];
			$actual_parent = $this->parse_odoo_many2one_id( isset( $row['parent_id'] ) ? $row['parent_id'] : null );
			$stored_name   = isset( $row['name'] ) ? (string) $row['name'] : (string) $term->name;

			if ( $actual_parent === $expected_parent ) {
				// A category an older build created escaped ("Home &amp; Kitchen")
				// is corrected when it is next used, not only when first matched:
				// already-mapped categories were the ones still escaped in Odoo
				// after the fix (QA retest #1).
				$erp7sync_plain = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );
				if ( $stored_name !== $erp7sync_plain
					&& html_entity_decode( $stored_name, ENT_QUOTES, 'UTF-8' ) === $erp7sync_plain ) {
					$erp7sync_renamed = $this->update_record( 'product.category', $stored, array( 'name' => $erp7sync_plain ) );
					if ( ! is_wp_error( $erp7sync_renamed ) ) {
						$this->logger->info( sprintf( erp7sync_log_text( '[Category] Renamed Odoo category %1$d "%2$s" to "%3$s".' ), $stored, $stored_name, $erp7sync_plain ), 'api' );
						$stored_name = $erp7sync_plain;
						$this->erp7sync_odoo_categories_by_id[ $stored ]['name'] = $erp7sync_plain;
					}
				}
				$this->persist_category_term_mapping( $term_id, $stored, $stored_name, $actual_parent );
				return $stored;
			}

			// The mapping is right but the category sits in the wrong place —
			// typically filed under whichever top-level category an older build
			// mistook for the Odoo root. Move the record we already own instead
			// of falling through and creating a second copy of the same name.
			$repair = $this->update_record(
				'product.category',
				$stored,
				array( 'parent_id' => $expected_parent > 0 ? $expected_parent : false )
			);

			if ( ! is_wp_error( $repair ) ) {
				// Re-key the local index: the lookup key embeds the parent, so
				// leaving the old entry would re-match this category to its
				// former position later in the same run.
				unset( $this->erp7sync_odoo_categories_by_key[ $this->odoo_category_index_key( $stored_name, $actual_parent ) ] );
				$row['parent_id'] = $expected_parent ? array( $expected_parent, '' ) : false;
				$this->erp7sync_odoo_categories_by_id[ $stored ]                                                  = $row;
				$this->erp7sync_odoo_categories_by_key[ $this->odoo_category_index_key( $stored_name, $expected_parent ) ] = $stored;

				$this->persist_category_term_mapping( $term_id, $stored, $stored_name, $expected_parent );
				$this->logger->info(
					sprintf(
						erp7sync_log_text( '[Category] Re-parented Odoo category %1$d "%2$s" from %3$d to %4$d for Woo term %5$d.' ),
						$stored,
						$stored_name,
						$actual_parent,
						$expected_parent,
						$term_id
					),
					'api'
				);
				return $stored;
			}

			$this->logger->warning(
				sprintf(
					erp7sync_log_text( '[Category] Could not re-parent Odoo category %1$d "%2$s" (%3$d -> %4$d): %5$s' ),
					$stored,
					$stored_name,
					$actual_parent,
					$expected_parent,
					$repair->get_error_message()
				),
				'api'
			);
		}

		// WordPress stores a term name HTML-escaped ("Home &amp; Kitchen"), and
		// that is how it reached Odoo (QA BUG-11). The name a person reads is the
		// decoded one, and it is the one Odoo gets.
		$erp7sync_term_name = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );

		$key = $this->odoo_category_index_key( $erp7sync_term_name, $expected_parent );
		if ( isset( $this->erp7sync_odoo_categories_by_key[ $key ] ) ) {
			$found = (int) $this->erp7sync_odoo_categories_by_key[ $key ];
			$row   = isset( $this->erp7sync_odoo_categories_by_id[ $found ] ) ? $this->erp7sync_odoo_categories_by_id[ $found ] : array();
			$erp7sync_found_name = isset( $row['name'] ) ? (string) $row['name'] : $erp7sync_term_name;
			// One this plugin created escaped is put right while it is matched.
			if ( $erp7sync_found_name !== $erp7sync_term_name
				&& html_entity_decode( $erp7sync_found_name, ENT_QUOTES, 'UTF-8' ) === $erp7sync_term_name ) {
				$erp7sync_renamed = $this->update_record( 'product.category', $found, array( 'name' => $erp7sync_term_name ) );
				if ( ! is_wp_error( $erp7sync_renamed ) ) {
					$this->logger->info( sprintf( erp7sync_log_text( '[Category] Renamed Odoo category %1$d "%2$s" to "%3$s".' ), $found, $erp7sync_found_name, $erp7sync_term_name ), 'api' );
					$erp7sync_found_name = $erp7sync_term_name;
					if ( isset( $this->erp7sync_odoo_categories_by_id[ $found ] ) ) {
						$this->erp7sync_odoo_categories_by_id[ $found ]['name'] = $erp7sync_term_name;
					}
				}
			}
			$this->persist_category_term_mapping(
				$term_id,
				$found,
				$erp7sync_found_name,
				$expected_parent
			);
			return $found;
		}

		$vals = array(
			'name' => sanitize_text_field( $erp7sync_term_name ),
		);
		if ( $expected_parent > 0 ) {
			$vals['parent_id'] = $expected_parent;
		}

		$created = $this->create_record( 'product.category', $vals );
		if ( is_wp_error( $created ) ) {
			$this->logger->warning(
				sprintf( erp7sync_log_text( '[Category] Failed creating Odoo category "%s": %s' ), $term->name, $created->get_error_message() ),
				'api'
			);
			return $created;
		}

		$created = absint( $created );
		if ( ! $created ) {
			return new WP_Error( 'category_create_failed', sprintf( 'Odoo did not return an id for category "%s"', $term->name ) );
		}

		$this->erp7sync_odoo_categories_by_id[ $created ] = array(
			'id'        => $created,
			'name'      => $erp7sync_term_name,
			'parent_id' => $expected_parent ? array( $expected_parent, '' ) : false,
		);
		$this->erp7sync_odoo_categories_by_key[ $key ] = $created;
		$this->persist_category_term_mapping( $term_id, $created, $erp7sync_term_name, $expected_parent );
		$this->logger->info( sprintf( erp7sync_log_text( '[Category] Created Odoo category %d "%s" (parent %d) for Woo term %d.' ), $created, $term->name, $expected_parent, $term_id ), 'api' );

		return $created;
	}

	/**
	 * Persist Woo term → Odoo category mapping (shared with import's `_odoo_category_id`).
	 *
	 * @param int    $term_id          Woo term ID.
	 * @param int    $odoo_id          Odoo product.category ID.
	 * @param string $odoo_name        Odoo category name.
	 * @param int    $odoo_parent_id   Odoo parent id (0 = root).
	 * @return void
	 */
	protected function persist_category_term_mapping( $term_id, $odoo_id, $odoo_name, $odoo_parent_id ) {
		$term_id        = absint( $term_id );
		$odoo_id        = absint( $odoo_id );
		$odoo_parent_id = absint( $odoo_parent_id );
		if ( ! $term_id || ! $odoo_id ) {
			return;
		}

		// One Odoo category, one Woo term. Nothing used to enforce that, and the
		// import reads this mapping to decide which term a product belongs in —
		// so two terms holding the same id meant it could pick the wrong one.
		// Reported by a store on 2.3.2: products in "Mujer / Chalecos" came back
		// from every sync with "Calzado" attached as well, because both terms
		// carried the same Odoo id and the older row won.
		global $wpdb;
		$erp7sync_others = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = '_odoo_category_id' AND meta_value = %s AND term_id != %d",
				$odoo_id,
				$term_id
			)
		);
		$erp7sync_others = array_values( array_filter( array_map( 'absint', (array) $erp7sync_others ) ) );
		if ( ! empty( $erp7sync_others ) ) {
			foreach ( $erp7sync_others as $erp7sync_other ) {
				delete_term_meta( $erp7sync_other, '_odoo_category_id' );
				unset( $this->erp7sync_term_odoo_cache[ $erp7sync_other ] );
			}
			$this->logger->warning(
				sprintf(
					count( $erp7sync_others ) > 1
						? erp7sync_log_text( '[Category] Odoo category %1$d was also recorded against Woo categories %2$s. Kept the mapping on %3$d and cleared the rest; a product import reads this to place products, and more than one owner let it choose wrongly.' )
						: erp7sync_log_text( '[Category] Odoo category %1$d was also recorded against Woo category %2$s. Kept the mapping on %3$d and cleared the rest; a product import reads this to place products, and more than one owner let it choose wrongly.' ),
					$odoo_id,
					implode( ', ', $erp7sync_others ),
					$term_id
				),
				'api'
			);
		}

		update_term_meta( $term_id, '_odoo_category_id', $odoo_id );
		update_term_meta( $term_id, '_odoo_category_name', sanitize_text_field( $odoo_name ) );
		update_term_meta( $term_id, '_odoo_category_parent_id', $odoo_parent_id );
		$this->erp7sync_term_odoo_cache[ $term_id ] = $odoo_id;
	}

	/**
	 * Parent-first order so children are mapped after their Woo parents.
	 *
	 * @param array $terms WP_Term list.
	 * @return array
	 */
	protected function order_woo_terms_parent_first( array $terms ) {
		$by_id = array();
		foreach ( $terms as $term ) {
			if ( isset( $term->term_id ) ) {
				$by_id[ (int) $term->term_id ] = $term;
			}
		}

		$ordered = array();
		$seen    = array();
		$visit   = static function ( $tid ) use ( &$visit, &$seen, &$ordered, $by_id ) {
			$tid = (int) $tid;
			if ( isset( $seen[ $tid ] ) || ! isset( $by_id[ $tid ] ) ) {
				return;
			}
			$seen[ $tid ] = true;
			$parent       = isset( $by_id[ $tid ]->parent ) ? (int) $by_id[ $tid ]->parent : 0;
			if ( $parent > 0 ) {
				$visit( $parent );
			}
			$ordered[] = $by_id[ $tid ];
		};

		foreach ( $by_id as $tid => $_term ) {
			$visit( $tid );
		}

		return $ordered;
	}

	/**
	 * @param mixed $value Odoo many2one value.
	 * @return int
	 */
	protected function parse_odoo_many2one_id( $value ) {
		if ( empty( $value ) || false === $value ) {
			return 0;
		}
		if ( is_array( $value ) ) {
			return isset( $value[0] ) ? absint( $value[0] ) : 0;
		}
		return absint( $value );
	}

	/**
	 * @param string $name   Category name.
	 * @param int    $parent Odoo parent id.
	 * @return string
	 */
	protected function odoo_category_index_key( $name, $parent ) {
		// Decoded, so "Home & Kitchen" in WooCommerce and an Odoo category saved
		// earlier as "Home &amp; Kitchen" are the same category, not two.
		return strtolower( trim( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ) ) . '|' . absint( $parent );
	}

	/**
	 * Shrink oversized image bytes to a 1920px long edge so JSON-2 write stays under timeout/size limits.
	 *
	 * @param string $data Raw image bytes.
	 * @return string
	 */
	protected function maybe_shrink_image_payload( $data ) {
		$max = max( 1024, (int) apply_filters( 'erp7sync_product_export_image_max_bytes', 4 * 1024 * 1024 ) );
		if ( ! is_string( $data ) || strlen( $data ) <= $max || ! function_exists( 'wp_get_image_editor' ) ) {
			return $data;
		}

		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'erp7sync-img' ) : '';
		if ( ! $tmp ) {
			return $data;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for image editor.
		if ( false === file_put_contents( $tmp, $data ) ) {
			return $data;
		}

		$editor = wp_get_image_editor( $tmp );
		if ( is_wp_error( $editor ) ) {
			wp_delete_file( $tmp );
			return $data;
		}

		$size = $editor->get_size();
		$w    = isset( $size['width'] ) ? (int) $size['width'] : 0;
		$h    = isset( $size['height'] ) ? (int) $size['height'] : 0;
		$long = max( $w, $h );
		if ( $long > 1920 ) {
			if ( $w >= $h ) {
				$editor->resize( 1920, null, false );
			} else {
				$editor->resize( null, 1920, false );
			}
		}

		$saved = $editor->save( $tmp );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
			wp_delete_file( $tmp );
			return $data;
		}

		$shrunk = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Temp resized file.
		if ( ! empty( $saved['path'] ) ) {
			wp_delete_file( $saved['path'] );
		}
		if ( $tmp !== $saved['path'] && file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}

		return ( is_string( $shrunk ) && '' !== $shrunk ) ? $shrunk : $data;
	}

}
