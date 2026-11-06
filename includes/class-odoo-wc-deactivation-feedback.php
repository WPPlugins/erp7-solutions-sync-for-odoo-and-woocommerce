<?php
/**
 * Asking a store why it is deactivating the plugin.
 *
 * The connector already heard that a store had gone — the goodbye ping has
 * always reported it — but never why, so the only churn signal was the fact of
 * it. This asks on the way out and sends the answer with that same ping: no new
 * call, and nothing sent for a store that never connected.
 *
 * WordPress gives no usable hook for Delete, which is also the wrong moment:
 * a plugin has to be deactivated before it can be deleted, so deactivation is
 * when the merchant is actually leaving and the only place the question can be
 * asked. The answer is stored first and travels on whichever ping goes next,
 * the uninstall one included.
 *
 * Nothing here blocks deactivation. The dialog can be dismissed, skipped, or
 * closed with Escape, and every one of those deactivates the plugin exactly as
 * the link always did.
 *
 * @package ERP7Sync_Integration
 * @since   2.3.7
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The deactivation question on the Plugins screen.
 *
 * @since 2.3.7
 */
class ERP7Sync_Deactivation_Feedback {

	/**
	 * Where the merchant's answer waits for the next goodbye ping.
	 *
	 * @since 2.3.7
	 * @var string
	 */
	const OPTION = 'erp7sync_deactivation_answer';

	/**
	 * Hook the Plugins screen and the handler that records an answer.
	 *
	 * @since 2.3.7
	 */
	public function __construct() {
		add_action( 'admin_footer-plugins.php', array( $this, 'render' ) );
		add_action( 'wp_ajax_erp7sync_deactivation_answer', array( $this, 'record' ) );
	}

	/**
	 * May this user be asked, on this screen?
	 *
	 * Deactivating is what the question is attached to, so the capability that
	 * decides it is the one WordPress itself checks for deactivating a plugin.
	 *
	 * @since 2.3.7
	 * @return bool
	 */
	private function allowed() {
		return current_user_can( 'activate_plugins' ) && function_exists( 'erp7sync_should_ask_why_deactivating' );
	}

	/**
	 * Record what the merchant said.
	 *
	 * Stored rather than sent: deactivation runs moments later and sends it
	 * with the ping it was already going to make. That also means an answer
	 * survives a merchant who submits and then changes their mind — the next
	 * real deactivation carries it.
	 *
	 * @since 2.3.7
	 */
	public function record() {
		check_ajax_referer( 'erp7sync_deactivation_feedback', 'nonce' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'erp7-solutions-sync-for-odoo-and-woocommerce' ) ) );
		}

		$reason  = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		$details = isset( $_POST['details'] ) ? sanitize_textarea_field( wp_unslash( $_POST['details'] ) ) : '';
		$details = trim( $details );

		// Nothing chosen and nothing typed is a skip. Storing it would blank the
		// answer this store gave the last time it left, which is worse than
		// having no answer for this one.
		if ( '' === $reason && '' === $details ) {
			delete_option( self::OPTION );
			wp_send_json_success( array( 'stored' => false ) );
		}

		update_option(
			self::OPTION,
			array(
				'reason'  => $reason,
				'details' => mb_substr( $details, 0, 2000 ),
				'at'      => time(),
			),
			false
		);

		wp_send_json_success( array( 'stored' => true ) );
	}

	/**
	 * Draw the dialog in the Plugins screen footer.
	 *
	 * Printed only for a store that has connected, because the answer leaves on
	 * the goodbye ping and that needs the connector token: asking a store we
	 * cannot hear from would collect an answer and drop it.
	 *
	 * @since 2.3.7
	 */
	public function render() {
		if ( ! $this->allowed() || ! erp7sync_should_ask_why_deactivating() ) {
			return;
		}

		$reasons = function_exists( 'erp7sync_deactivation_reasons' ) ? erp7sync_deactivation_reasons() : array();
		if ( empty( $reasons ) ) {
			return;
		}

		$slug = ERP7SYNC_PLUGIN_BASENAME;
		?>
		<style>
			.erp7sync-df-overlay {
				position: fixed;
				inset: 0;
				z-index: 100100;
				display: none;
				align-items: center;
				justify-content: center;
				padding: 20px;
				background: rgba(20, 16, 24, 0.6);
			}
			.erp7sync-df-overlay.open { display: flex; }
			.erp7sync-df {
				width: 100%;
				max-width: 520px;
				max-height: calc(100vh - 40px);
				overflow-y: auto;
				box-sizing: border-box;
				padding: 24px;
				border-radius: 10px;
				background: #fff;
				box-shadow: 0 18px 50px rgba(0, 0, 0, 0.25);
			}
			.erp7sync-df h2 {
				margin: 0 0 6px;
				font-size: 18px;
				line-height: 1.3;
			}
			.erp7sync-df__sub {
				margin: 0 0 18px;
				color: #50575e;
				font-size: 13px;
			}
			.erp7sync-df__reason {
				display: flex;
				gap: 8px;
				align-items: flex-start;
				margin: 0 0 10px;
				font-size: 14px;
				cursor: pointer;
			}
			.erp7sync-df__reason input { margin: 2px 0 0; }
			.erp7sync-df__details {
				width: 100%;
				box-sizing: border-box;
				margin-top: 6px;
			}
			.erp7sync-df__actions {
				display: flex;
				flex-wrap: wrap;
				gap: 10px;
				align-items: center;
				margin-top: 20px;
			}
			.erp7sync-df__submit.button-primary {
				background: #714B67;
				border-color: #714B67;
			}
			.erp7sync-df__submit.button-primary:hover,
			.erp7sync-df__submit.button-primary:focus {
				background: #5d3d55;
				border-color: #5d3d55;
			}
			.erp7sync-df__skip {
				background: none;
				border: 0;
				padding: 0;
				color: #50575e;
				font-size: 13px;
				text-decoration: underline;
				cursor: pointer;
			}
			/* 375px wide: the buttons stack rather than pushing the dialog sideways. */
			@media screen and (max-width: 480px) {
				.erp7sync-df { padding: 18px; }
				.erp7sync-df__actions { flex-direction: column; align-items: stretch; }
				.erp7sync-df__actions .button { width: 100%; text-align: center; }
			}
		</style>

		<div class="erp7sync-df-overlay" id="erp7sync-df-overlay" role="dialog" aria-modal="true" aria-labelledby="erp7sync-df-title">
			<div class="erp7sync-df">
				<h2 id="erp7sync-df-title"><?php esc_html_e( 'Before you go — what went wrong?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></h2>
				<p class="erp7sync-df__sub">
					<?php esc_html_e( 'One answer, and it goes straight to the people who build this. You can skip it and the plugin still deactivates.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
				</p>

				<?php foreach ( $reasons as $erp7sync_reason ) : ?>
					<label class="erp7sync-df__reason">
						<input type="radio" name="erp7sync_df_reason" value="<?php echo esc_attr( $erp7sync_reason['key'] ); ?>">
						<span><?php echo esc_html( $erp7sync_reason['label'] ); ?></span>
					</label>
				<?php endforeach; ?>

				<label class="erp7sync-df__reason" for="erp7sync-df-details" style="margin-top:14px;display:block">
					<span><?php esc_html_e( 'Anything you can tell us?', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?></span>
				</label>
				<textarea class="erp7sync-df__details" id="erp7sync-df-details" rows="3"
					placeholder="<?php esc_attr_e( 'Optional — the more specific, the more it helps', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>"></textarea>

				<div class="erp7sync-df__actions">
					<button type="button" class="button button-primary erp7sync-df__submit" id="erp7sync-df-submit">
						<?php esc_html_e( 'Submit &amp; deactivate', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" class="button erp7sync-df__cancel" id="erp7sync-df-cancel">
						<?php esc_html_e( 'Cancel', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
					<button type="button" class="erp7sync-df__skip" id="erp7sync-df-skip">
						<?php esc_html_e( 'Skip and deactivate', 'erp7-solutions-sync-for-odoo-and-woocommerce' ); ?>
					</button>
				</div>
			</div>
		</div>

		<script>
		( function () {
			var slug    = <?php echo wp_json_encode( $slug ); ?>;
			var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var nonce   = <?php echo wp_json_encode( wp_create_nonce( 'erp7sync_deactivation_feedback' ) ); ?>;

			var overlay = document.getElementById( 'erp7sync-df-overlay' );
			var details = document.getElementById( 'erp7sync-df-details' );
			var submit  = document.getElementById( 'erp7sync-df-submit' );
			if ( ! overlay || ! submit ) {
				return;
			}

			// The row for THIS plugin only. Matching on the href rather than on a
			// row index keeps it right however the list is sorted or filtered.
			var link = document.querySelector( 'tr[data-plugin="' + slug + '"] span.deactivate a, tr[data-slug] span.deactivate a[href*="' + encodeURIComponent( slug ) + '"]' );
			if ( ! link ) {
				var candidates = document.querySelectorAll( 'span.deactivate a' );
				for ( var i = 0; i < candidates.length; i++ ) {
					if ( candidates[ i ].href.indexOf( encodeURIComponent( slug ) ) !== -1 ) {
						link = candidates[ i ];
						break;
					}
				}
			}
			if ( ! link ) {
				return;
			}

			var target = link.href;
			var leaving = false;

			// Whatever happens next, the plugin deactivates: this question is
			// never allowed to become a way of failing to deactivate.
			function go() {
				leaving = true;
				window.location.href = target;
			}

			function close() {
				overlay.classList.remove( 'open' );
				document.removeEventListener( 'keydown', onKey );
			}

			function onKey( e ) {
				if ( e.key === 'Escape' ) {
					close();
				}
			}

			link.addEventListener( 'click', function ( e ) {
				if ( leaving ) {
					return;
				}
				e.preventDefault();
				overlay.classList.add( 'open' );
				document.addEventListener( 'keydown', onKey );
				var first = overlay.querySelector( 'input[type="radio"]' );
				if ( first ) {
					first.focus();
				}
			} );

			document.getElementById( 'erp7sync-df-cancel' ).addEventListener( 'click', close );
			overlay.addEventListener( 'click', function ( e ) {
				if ( e.target === overlay ) {
					close();
				}
			} );

			document.getElementById( 'erp7sync-df-skip' ).addEventListener( 'click', go );

			submit.addEventListener( 'click', function () {
				var picked = overlay.querySelector( 'input[name="erp7sync_df_reason"]:checked' );
				var body = new URLSearchParams();
				body.append( 'action', 'erp7sync_deactivation_answer' );
				body.append( 'nonce', nonce );
				body.append( 'reason', picked ? picked.value : '' );
				body.append( 'details', details ? details.value : '' );

				submit.disabled = true;

				// Deactivate either way, and do not wait long: a connector or a
				// site that is slow to answer must not leave the merchant stuck
				// on a dialog they are trying to get past.
				var done = false;
				var leave = function () {
					if ( ! done ) {
						done = true;
						go();
					}
				};
				window.setTimeout( leave, 4000 );

				window.fetch( ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString()
				} ).then( leave ).catch( leave );
			} );
		}() );
		</script>
		<?php
	}
}
