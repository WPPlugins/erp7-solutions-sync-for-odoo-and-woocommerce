/**
 * Subscription Admin JavaScript - ERP7 Sync pricing tab.
 */
(function($) {
	'use strict';
	const OdooSubscription = {
		init: function() { this.bindEvents(); },
		bindEvents: function() {
			$(document).on('submit', '.odoo-plan-form', this.handleFormSubmit);
			$(document).on('submit', '.odoo-cancel-subscription-form', this.handleCancelSubmit);
		},
		// Double-submit guard: disable the submit button once the form posts
		// (the redirect to Stripe checkout can take a couple of seconds).
		handleFormSubmit: function(e) {
			var $form = $(this), $button = $form.find('button[type="submit"]');
			if ($button.hasClass('loading')) { e.preventDefault(); return false; }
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
