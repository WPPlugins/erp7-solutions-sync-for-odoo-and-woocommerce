/**
 * Subscription Admin JavaScript - ERP7 Sync pricing tab.
 */
(function($) {
	'use strict';
	const OdooSubscription = {
		init: function() { this.bindEvents(); },
		bindEvents: function() {
			// Browsers without SubmitEvent.submitter: remember the button pressed.
			$(document).on('click', '.odoo-plan-form button[type="submit"]', function() {
				$(this).closest('form').data('erp7syncPressed', this);
			});
			$(document).on('submit', '.odoo-plan-form', this.handleFormSubmit);
			$(document).on('submit', '.odoo-cancel-subscription-form', this.handleCancelSubmit);
			// A form that charges or changes billing is sent once: a double click
			// would post twice before the page leaves (the add-on buy and removal).
			$(document).on('submit', 'form[data-erp7sync-submit-once]', function(e) {
				var $form = $(this);
				if ($form.data('erp7syncSent')) { e.preventDefault(); return false; }
				$form.data('erp7syncSent', true);
				$form.find('button[type="submit"]').prop('disabled', true).attr('aria-busy', 'true');
			});
		},
		// Double-submit guard: disable the submit button once the form posts
		// (the redirect to Stripe checkout can take a couple of seconds).
		handleFormSubmit: function(e) {
			var $form = $(this), $button = $form.find('button[type="submit"]');
			if ($button.hasClass('loading')) { e.preventDefault(); return false; }
			// A disabled button is left out of what the form sends, so the
			// pressed button's own value (gateway=paypal on the PayPal button)
			// is copied into a hidden field before the buttons are disabled.
			var pressed = (e.originalEvent && e.originalEvent.submitter) || $form.data('erp7syncPressed');
			if (pressed && pressed.name) {
				$form.find('input[type="hidden"][data-erp7sync-pressed]').remove();
				$('<input type="hidden" data-erp7sync-pressed="1">').attr('name', pressed.name).val(pressed.value).appendTo($form);
			}
			$button.addClass('loading').prop('disabled', true);
		},
		handleCancelSubmit: function(e) {
			var msg = $(this).data('confirm') || 'Are you sure you want to cancel your subscription?';
			if (!window.confirm(msg)) {
				e.preventDefault();
				return false;
			}
		}
	};
	$(document).ready(function() {
		OdooSubscription.init();

		// Collapsible feature groups in the Free vs Pro comparison table.
		$(document).on('click', '.erp7sync-compare-toggle', function() {
			var $btn = $(this);
			var expanded = $btn.attr('aria-expanded') === 'true';
			$btn.attr('aria-expanded', expanded ? 'false' : 'true');
			$btn.closest('tbody.erp7sync-compare-group').toggleClass('is-collapsed', expanded);
		});
	});
})(jQuery);
