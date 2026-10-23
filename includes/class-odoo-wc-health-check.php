<?php
/**
 * Health check: one button that checks everything a sync needs.
 *
 * Runs the checks only this site can make (its address is HTTPS and public,
 * WordPress's scheduler runs, the connector answers) and asks the connector
 * for the ones only it can make (Odoo accepts the address, database and key;
 * the chosen company is there; this site's callback address answers from
 * outside). The connector sends a code per check; the words and the fix are
 * here, in the site's language.
 *
 * @package ERP7Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs and renders the Health check.
 */
class ERP7Sync_Health_Check {

	/**
	 * Hook the button's AJAX handler.
	 */
	public static function register_hooks() {
		add_action( 'wp_ajax_erp7sync_run_health_check', array( __CLASS__, 'ajax_run' ) );
	}

	/**
	 * Run every check.
	 *
	 * @param array $args Optional 'cron' => the scheduled events to look at (tests).
	 * @return array{checked_at: string, checks: array}
	 */
	public static function run( $args = array() ) {
		$checks   = array();
		$checks[] = self::check_https();
		$checks[] = self::check_scheduler( isset( $args['cron'] ) ? $args['cron'] : null );

		$response = function_exists( 'erp7sync_connector_request' ) ? erp7sync_connector_request( 'GET', 'store/health-check', null, 30 ) : new WP_Error( 'no_connector', '' );
		$ok       = ! is_wp_error( $response ) && (int) ( $response['code'] ?? 0 ) < 300 && is_array( $response['data'] ?? null );
		if ( ! $ok ) {
			$reason   = is_wp_error( $response ) ? $response->get_error_message() : sprintf( 'HTTP %d %s', (int) ( $response['code'] ?? 0 ), (string) ( $response['message'] ?? '' ) );
			$checks[] = self::item( 'connector', 'error', __( 'OdooConnector service', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'The plugin could not reach the OdooConnector service.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Check the connection on Settings → Connection and click Test Connection. If it keeps failing, contact support with this message.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $reason );
			foreach ( array( 'odoo', 'company', 'callback' ) as $key ) {
				$checks[] = self::item( $key, 'skipped', self::title( $key ), __( 'Not checked: the OdooConnector service did not answer.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '', '' );
			}
		} else {
			$checks[] = self::item( 'connector', 'ok', __( 'OdooConnector service', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'The plugin reaches the OdooConnector service and is logged in.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '', '' );
			foreach ( (array) ( $response['data']['checks'] ?? array() ) as $remote ) {
				if ( is_array( $remote ) && ! empty( $remote['key'] ) ) {
					$checks[] = self::from_connector( $remote );
				}
			}
		}

		return array(
			'checked_at' => current_time( 'mysql' ),
			'checks'     => $checks,
		);
	}

	/**
	 * One result.
	 */
	private static function item( $key, $status, $title, $message, $fix, $detail ) {
		return array(
			'key'     => sanitize_key( $key ),
			'status'  => in_array( $status, array( 'ok', 'warning', 'error', 'skipped' ), true ) ? $status : 'warning',
			'title'   => (string) $title,
			'message' => (string) $message,
			'fix'     => (string) $fix,
			'detail'  => substr( wp_strip_all_tags( (string) $detail ), 0, 300 ),
		);
	}

	/**
	 * A check's title.
	 */
	private static function title( $key ) {
		$titles = array(
			'https'     => __( 'Site address', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'scheduler' => __( 'WordPress scheduler', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'odoo'      => __( 'Odoo access', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'company'   => __( 'Odoo company', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'callback'  => __( 'Results reaching this site', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		return isset( $titles[ $key ] ) ? $titles[ $key ] : $key;
	}

	/**
	 * The site must be on HTTPS and on an address the connector can reach.
	 */
	private static function check_https() {
		$url  = (string) home_url();
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || preg_match( '/\.(local|test|localhost)$/', $host ) ) {
			return self::item( 'https', 'warning', self::title( 'https' ), sprintf( /* translators: %s: site address */ __( '%s is a local development address.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $url ), __( 'The OdooConnector service cannot send results to a site on your own computer. Use a public site with HTTPS for real syncs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' );
		}
		if ( 0 !== stripos( $url, 'https://' ) ) {
			return self::item( 'https', 'error', self::title( 'https' ), sprintf( /* translators: %s: site address */ __( '%s does not use HTTPS.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $url ), __( 'Install an SSL certificate and set the site address to https:// in Settings → General. Odoo results are only sent back to a secure address.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' );
		}
		return self::item( 'https', 'ok', self::title( 'https' ), sprintf( /* translators: %s: site address */ __( '%s uses HTTPS.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $url ), '', '' );
	}

	/**
	 * Background syncs run from WordPress's scheduler; jobs long overdue mean it does not run.
	 *
	 * @param array|null $cron Scheduled events (as _get_cron_array()), or null for the site's.
	 */
	private static function check_scheduler( $cron = null ) {
		$cron    = null === $cron ? ( function_exists( '_get_cron_array' ) ? (array) _get_cron_array() : array() ) : (array) $cron;
		$overdue = 0;
		$oldest  = 0;
		foreach ( $cron as $timestamp => $hooks ) {
			if ( (int) $timestamp > time() - HOUR_IN_SECONDS ) {
				continue;
			}
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'erp7sync_' ) ) {
					++$overdue;
					$oldest = $oldest ? min( $oldest, (int) $timestamp ) : (int) $timestamp;
				}
			}
		}
		if ( $overdue > 0 ) {
			$fix = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
				? __( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so a server cron job must call wp-cron.php every few minutes. Ask your host to check it runs.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
				: __( 'WordPress runs scheduled jobs when the site is visited. On a quiet site, or one behind a cache or password, ask your host for a server cron job that calls wp-cron.php every few minutes.', 'erp7-solutions-sync-for-odoo-and-woocommerce' );
			return self::item(
				'scheduler',
				'warning',
				self::title( 'scheduler' ),
				sprintf(
					/* translators: 1: number of overdue jobs, 2: how long ago the oldest was due */
					_n( '%1$d sync job is overdue, the oldest by %2$s.', '%1$d sync jobs are overdue, the oldest by %2$s.', $overdue, 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
					$overdue,
					human_time_diff( $oldest, time() )
				),
				$fix,
				''
			);
		}
		return self::item( 'scheduler', 'ok', self::title( 'scheduler' ), __( 'Scheduled sync jobs are running on time.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '', '' );
	}

	/**
	 * A check the connector made, worded here.
	 *
	 * @param array $remote key, status, code, detail.
	 */
	private static function from_connector( $remote ) {
		$key    = sanitize_key( $remote['key'] );
		$code   = sanitize_key( $remote['code'] ?? '' );
		$detail = (string) ( $remote['detail'] ?? '' );
		$words  = array(
			'odoo_ok'              => array( __( 'Odoo accepts this store\'s address, database and API key.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' ),
			'odoo_auth'            => array( __( 'Odoo refuses the API key.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'In Odoo, open your user\'s Preferences → Account Security, create a new API key, and paste it on Settings → Connection.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'odoo_unreachable'     => array( __( 'The Odoo address cannot be reached.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Check the Odoo URL on Settings → Connection for a typo (for example "oddo.com" instead of "odoo.com"), and that your Odoo is online.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'odoo_certificate'     => array( __( 'Odoo\'s HTTPS certificate is not valid.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Your Odoo host needs a valid SSL certificate.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'odoo_database'        => array( __( 'Odoo answers, but not with this database.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Check the database name and the Odoo URL on Settings → Connection. Odoo Online URLs end in .odoo.com, without /odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'odoo_rate_limited'    => array( __( 'Odoo is limiting how fast this store can call it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Lower the batch sizes or spread out the sync schedules; calls go through once it slows down.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'odoo_error'           => array( __( 'Odoo returned an error.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'See the detail below, and the Sync Logs tab for more.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'company_ok'           => array( __( 'The selected Odoo company is available.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' ),
			'company_default'      => array( __( 'Syncing uses the Odoo user\'s default company.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' ),
			'company_missing'      => array( __( 'The company selected for syncing is not available to this Odoo user.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Pick the company again on Settings → Configuration, or give the Odoo user access to it in Odoo.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'company_skipped'      => array( __( 'Not checked: Odoo did not answer.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' ),
			'callback_ok'          => array( __( 'The OdooConnector service reaches this site to send results back.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' ),
			'callback_certificate' => array( __( 'This site\'s HTTPS certificate is not trusted, so results from Odoo are refused.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Install a valid certificate (for example a free Let\'s Encrypt one from your host). Self-signed and expired certificates are refused.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'callback_unreachable' => array( __( 'The OdooConnector service cannot reach this site, so results from Odoo never arrive.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'Make sure the site is public (not password-protected or in maintenance mode) and that its firewall lets the OdooConnector service in.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'callback_no_plugin'   => array( __( 'The site answers, but without this plugin\'s address.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'If WordPress is in a sub-folder or on another address, reconnect from Settings → Connection so the right address is registered. Saving Settings → Permalinks once can also restore /wp-json/.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
			'callback_blocked'     => array( __( 'Something in front of WordPress answers instead of the plugin.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), __( 'A security plugin, firewall, login page or "coming soon" page is blocking /wp-json/. Allow /wp-json/odoo-connector/ through it.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ),
		);
		$text = isset( $words[ $code ] ) ? $words[ $code ] : array( __( 'This check did not pass.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), '' );
		// The reached address and the company name are worth showing even when all is well.
		$message = $text[0];
		if ( in_array( $code, array( 'callback_ok', 'company_ok' ), true ) && '' !== $detail ) {
			$message .= ' (' . $detail . ')';
			$detail   = '';
		}
		return self::item( $key, (string) ( $remote['status'] ?? 'warning' ), self::title( $key ), $message, $text[1], 'ok' === ( $remote['status'] ?? '' ) ? '' : $detail );
	}

	/**
	 * The results as HTML.
	 *
	 * @param array $result run()'s answer.
	 * @return string
	 */
	public static function render( $result ) {
		$labels = array(
			'ok'      => __( 'OK', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'warning' => __( 'Warning', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'error'   => __( 'Problem', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			'skipped' => __( 'Not checked', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
		);
		$html = '<ul class="erp7sync-health-check__list">';
		foreach ( (array) ( $result['checks'] ?? array() ) as $check ) {
			$status = isset( $labels[ $check['status'] ] ) ? $check['status'] : 'warning';
			$html  .= '<li class="erp7sync-health-check__item is-' . esc_attr( $status ) . '">';
			$html  .= '<span class="erp7sync-health-check__badge">' . esc_html( $labels[ $status ] ) . '</span>';
			$html  .= '<div class="erp7sync-health-check__body"><strong>' . esc_html( $check['title'] ) . '</strong>';
			$html  .= '<p>' . esc_html( $check['message'] ) . '</p>';
			if ( '' !== $check['fix'] ) {
				$html .= '<p class="erp7sync-health-check__fix"><strong>' . esc_html__( 'How to fix:', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) . '</strong> ' . esc_html( $check['fix'] ) . '</p>';
			}
			if ( '' !== $check['detail'] ) {
				$html .= '<p class="description"><code>' . esc_html( $check['detail'] ) . '</code></p>';
			}
			$html .= '</div></li>';
		}
		$html .= '</ul>';
		if ( ! empty( $result['checked_at'] ) ) {
			/* translators: %s: date and time of the check */
			$html .= '<p class="description">' . esc_html( sprintf( __( 'Checked %s.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ), $result['checked_at'] ) ) . '</p>';
		}
		return $html;
	}

	/**
	 * The button's handler: run, keep the answer for the next page view, return the HTML.
	 */
	public static function ajax_run() {
		check_ajax_referer( 'erp7sync_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}
		$result = self::run();
		update_option( 'erp7sync_last_health_check', $result, false );
		wp_send_json_success( array( 'html' => self::render( $result ) ) );
	}
}

ERP7Sync_Health_Check::register_hooks();
