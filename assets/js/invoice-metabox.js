jQuery(document).ready(function($) {
	var i18n = erp7syncInvoice.strings;

	$('#wc-odoo-create-invoice-btn').on('click', function(e) {
		e.preventDefault();
		var btn = $(this);
		var orderId = btn.data('order-id');
		var messageEl = $('#wc-odoo-invoice-message');

		btn.prop('disabled', true).text(i18n.creating);
		messageEl.hide();

		$.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'erp7sync_create_invoice',
				order_id: orderId,
				nonce: erp7syncInvoice.nonce
			},
			success: function(response) {
				if (response.success) {
					btn.removeClass('button-primary').addClass('button-secondary').prop('disabled', true).html('<span class="dashicons dashicons-yes-alt" aria-hidden="true" style="vertical-align: middle; margin-top: 3px;"></span> ' + i18n.created);
					messageEl.css('color', '#00a32a').empty().append($('<strong>').text('✓ ' + response.data.message)).show();
					// Reload page after 2 seconds to show invoice ID
					setTimeout(function() {
						location.reload();
					}, 2000);
				} else {
					btn.prop('disabled', false).html('<span class="dashicons dashicons-media-document" aria-hidden="true" style="vertical-align: middle; margin-top: 3px;"></span> ' + i18n.create);
					messageEl.css('color', '#d63638').empty().append($('<strong>').text('✗ ' + (response.data && response.data.message ? response.data.message : i18n.error_creating))).show();
				}
			},
			error: function() {
				btn.prop('disabled', false).html('<span class="dashicons dashicons-media-document" aria-hidden="true" style="vertical-align: middle; margin-top: 3px;"></span> ' + i18n.create);
				messageEl.css('color', '#d63638').empty().append($('<strong>').text('✗ ' + i18n.connect_error)).show();
			}
		});
	});
});
