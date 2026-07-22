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
			$(document).on('click', '.odoo-plan-button', this.handleButtonClick);
			$(document).on('click', 'a[href="#odoo-pricing-plans"]', this.handleSmoothScroll);
		},
		handleFormSubmit: function(e) {
			var $form = $(this), $button = $form.find('.odoo-plan-button');
			if ($button.hasClass('loading')) { e.preventDefault(); return false; }
			$button.addClass('loading').prop('disabled', true);
		},
		handleCancelSubmit: function(e) {
			var msg = $(this).data('confirm') || 'Are you sure you want to cancel your subscription?';
			if (!window.confirm(msg)) {
				e.preventDefault();
				return false;
			}
		},
		handleButtonClick: function(e) {
			var $button = $(this);
			if ($button.hasClass('loading') || $button.prop('disabled')) { e.preventDefault(); return false; }
		},
		handleSmoothScroll: function(e) {
			e.preventDefault();
			var target = $('#odoo-pricing-plans');
			if (target.length) { $('html, body').animate({ scrollTop: target.offset().top - 100 }, 500, 'swing'); }
		}
	};
	$(document).ready(function() { OdooSubscription.init(); });
})(jQuery);
