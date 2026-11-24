/**
 * The two order-screen buttons: push this order's missing lines to Odoo, or
 * read the sale order back into WooCommerce.
 *
 * Neither changes the order's status, so neither submits the order form. The
 * page is reloaded only when something actually changed, because "Update WC
 * Order" can move the status and the screen would otherwise show the old one.
 */
jQuery(document).ready(function ($) {
	if (typeof erp7syncOrderUpdate === 'undefined') {
		return;
	}

	var i18n = erp7syncOrderUpdate.strings;
	var messageEl = $('#erp7sync-order-update-message');

	function say(text, ok) {
		messageEl
			.css('color', ok ? '#00a32a' : '#d63638')
			.empty()
			.append($('<strong>').text((ok ? '✓ ' : '✗ ') + text))
			.show();
	}

	function run(button, action, idleLabel, idleIcon) {
		var btn = $(button);
		var orderId = btn.data('order-id');

		// Both buttons are locked while either runs: they touch the same order,
		// and the second would read it before the first had finished writing.
		var buttons = $('#erp7sync-update-odoo-order, #erp7sync-update-wc-order');
		buttons.prop('disabled', true);
		btn.text(i18n.working);
		messageEl.hide();

		function restore() {
			buttons.prop('disabled', false);
			btn.empty()
				.append($('<span>').addClass('dashicons ' + idleIcon + ' erp7sync-icon-inline').attr('aria-hidden', 'true'))
				.append(document.createTextNode(' ' + idleLabel));
		}

		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: action,
				order_id: orderId,
				nonce: erp7syncOrderUpdate.nonce
			},
			success: function (response) {
				restore();
				if (response && response.success) {
					say(response.data.message, true);
					// Only when the screen is now out of date.
					if (response.data.added > 0 || response.data.changed) {
						setTimeout(function () {
							location.reload();
						}, 2500);
					}
				} else {
					say(response && response.data && response.data.message ? response.data.message : i18n.failed, false);
				}
			},
			error: function () {
				restore();
				say(i18n.connect_error, false);
			}
		});
	}

	$('#erp7sync-update-odoo-order').on('click', function (e) {
		e.preventDefault();
		run(this, 'erp7sync_update_odoo_order', i18n.update_odoo, 'dashicons-upload');
	});

	$('#erp7sync-update-wc-order').on('click', function (e) {
		e.preventDefault();
		run(this, 'erp7sync_update_wc_order', i18n.update_wc, 'dashicons-download');
	});
});
