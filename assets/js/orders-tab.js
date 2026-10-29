		jQuery(document).ready(function($) {
			function erp7syncEscapeHtml(str) {
				var div = document.createElement('div');
				div.textContent = (str === null || str === undefined) ? '' : String(str);
				return div.innerHTML;
			}

			// Conditional field visibility
			function toggleOrderNumberFields() {
				if ($('#erp7sync_order_use_wc_order_number').is(':checked')) {
					$('#erp7sync_order_number_prefix_suffix').slideDown();
				} else {
					$('#erp7sync_order_number_prefix_suffix').slideUp();
				}
			}

			function toggleInvoiceCreateForFields() {
				// Registering a payment needs an invoice, so the whole payment row
				// follows the invoice switch rather than sitting there tickable
				// with nothing to act on.
				if ($('#erp7sync_order_export_invoice').is(':checked')) {
					$('#erp7sync_order_invoice_create_for_options').slideDown();
					$('#erp7sync_register_payment_row').slideDown();
				} else {
					$('#erp7sync_order_invoice_create_for_options').slideUp();
					$('#erp7sync_register_payment_row').slideUp();
				}
			}

			// Where tracking comes from only matters while it is being sent.
			function toggleTrackingFields() {
				var $rows = $('#erp7sync_order_tracking_validate_row, #erp7sync_order_tracking_note_line_row, #erp7sync_order_tracking_source_row, #erp7sync_order_tracking_meta_keys_row');
				if ($('#erp7sync_order_tracking_sync').is(':checked')) {
					$rows.slideDown();
				} else {
					$rows.slideUp();
				}
			}

			function toggleInvoicePaidForFields() {
				if ($('#erp7sync_order_mark_invoice_paid').is(':checked')) {
					$('#erp7sync_order_invoice_paid_for_options').slideDown();
				} else {
					$('#erp7sync_order_invoice_paid_for_options').slideUp();
				}
			}

			function toggleStatusSyncFields() {
				if ($('#erp7sync_order_status_sync_enabled').is(':checked')) {
					$('#erp7sync_order_status_sync_options').slideDown();
				} else {
					$('#erp7sync_order_status_sync_options').slideUp();
				}
			}

			function toggleOrderImportFields() {
				if ($('#erp7sync_order_import_enabled').is(':checked')) {
					$('.wc-odoo-order-import-setting-row').slideDown();
				} else {
					$('.wc-odoo-order-import-setting-row').slideUp();
				}
			}

			// The Import Refunds button follows its switch. Flipping the switch
			// shows it straight away, but the ajax handler reads the SAVED
			// option — so until the page is saved the button would refuse with
			// "that is switched off". It is offered disabled instead, saying
			// what to do, rather than looking ready and then declining.
			var erp7syncRefundsSavedOn = $('#wc-odoo-import-refunds-btn-wrap').length
				&& $('#wc-odoo-import-refunds-btn-wrap').css('display') !== 'none';

			function toggleRefundImportButton() {
				var $wrap = $('#wc-odoo-import-refunds-btn-wrap');
				if (!$wrap.length) {
					return;
				}
				var on = $('#erp7sync_import_refunds_toggle').is(':checked');
				var $btn = $('#wc-odoo-import-refunds-btn');
				var $note = $('#wc-odoo-import-refunds-message');

				if (!on) {
					$wrap.slideUp();
					return;
				}
				$wrap.slideDown();
				if (erp7syncRefundsSavedOn) {
					$btn.prop('disabled', false).attr('title', '');
					$note.removeClass('erp7sync-msg--warn').text('');
				} else {
					$btn.prop('disabled', true);
					$note.addClass('erp7sync-msg--warn').text(
						erp7syncOrdersI18n.save_to_enable_refunds || 'Save settings to run this.'
					);
				}
			}

			function toggleOrderExportCronFields() {
				if ($('#erp7sync_order_export_cron_enabled').is(':checked')) {
					$('.wc-odoo-order-export-setting-row').slideDown();
				} else {
					$('.wc-odoo-order-export-setting-row').slideUp();
				}
			}

			// Master switches COLLAPSE their card body rather than just dimming it:
			// a greyed-out wall of settings still occupies the page and still reads
			// as something you ought to be able to reach.
			//
			// jQuery restores a slid-up element to display:block, but these
			// containers are display:flex — that is what orders the manual-run
			// footer last (see .wc-odoo-wc-to-odoo-content in admin.css). Clearing
			// the inline display once the animation finishes hands layout back to
			// the stylesheet; without it the footer jumps above the settings the
			// first time a master is switched on.
			function erp7syncToggleCardBody($body, on, immediate) {
				$body.stop(true, true);
				if (on) {
					if (immediate) {
						$body.css('display', '');
					} else {
						$body.slideDown(200, function () { $(this).css('display', ''); });
					}
				} else {
					if (immediate) {
						$body.hide();
					} else {
						$body.slideUp(200);
					}
				}
				// Dimming is no longer needed, and would fight the collapse.
				$body.removeClass('erp7sync-disabled');
			}

			function toggleOdooToWcContent(immediate) {
				erp7syncToggleCardBody(
					$('#wc-odoo-odoo-to-wc-content'),
					$('#erp7sync_order_odoo_to_wc_enabled').is(':checked'),
					immediate === true
				);
			}
			function toggleWcToOdooContent(immediate) {
				erp7syncToggleCardBody(
					$('#wc-odoo-wc-to-odoo-content'),
					$('#erp7sync_order_wc_to_odoo_enabled').is(':checked'),
					immediate === true
				);
			}
			$('#erp7sync_order_odoo_to_wc_enabled').on('change', toggleOdooToWcContent);
			$('#erp7sync_order_wc_to_odoo_enabled').on('change', toggleWcToOdooContent);

			// Toggle single customer mapping options
			function toggleSingleCustomerOptions() {
				if ($('#erp7sync_order_map_to_single_customer').is(':checked')) {
					$('#erp7sync_order_single_customer_options').slideDown();
				} else {
					$('#erp7sync_order_single_customer_options').slideUp();
				}
			}

			// Bind checkbox change events
			$('#erp7sync_order_map_to_single_customer').on('change', toggleSingleCustomerOptions);

			// Initialize visibility
			toggleOrderNumberFields();
			toggleInvoiceCreateForFields();
			toggleInvoicePaidForFields();
			toggleSingleCustomerOptions();
			toggleStatusSyncFields();
			toggleOrderImportFields();
			toggleOrderExportCronFields();
			toggleOdooToWcContent( true );
			toggleWcToOdooContent( true );

			// Bind change events
			$('#erp7sync_order_use_wc_order_number').on('change', toggleOrderNumberFields);
			$('#erp7sync_order_export_invoice').on('change', toggleInvoiceCreateForFields);
			$('#erp7sync_order_tracking_sync').on('change', toggleTrackingFields);
			$('#erp7sync_order_shipment_import').on('change', function() {
				$('#erp7sync_order_shipment_complete_row')[ $(this).is(':checked') ? 'slideDown' : 'slideUp' ]();
			});
			$('#erp7sync_order_mark_invoice_paid').on('change', toggleInvoicePaidForFields);
			
			// Checkout export statuses only apply while Export on Checkout is enabled
			function toggleCheckoutStatusRow() {
				if ($('#erp7sync_order_export_on_checkout').is(':checked')) {
					$('#erp7sync_checkout_statuses_row').show();
				} else {
					$('#erp7sync_checkout_statuses_row').hide();
				}
			}
			toggleCheckoutStatusRow();
			$('#erp7sync_order_export_on_checkout').on('change', toggleCheckoutStatusRow);

			// Toggle refund options visibility
			function toggleRefundOptions() {
				if ($('#erp7sync_order_refund_sync_enabled').is(':checked')) {
					$('#erp7sync_order_refund_options').show();
				} else {
					$('#erp7sync_order_refund_options').hide();
				}
			}
			toggleRefundOptions();
			$('#erp7sync_order_refund_sync_enabled').on('change', toggleRefundOptions);
			$('#erp7sync_order_status_sync_enabled').on('change', toggleStatusSyncFields);
			$('#erp7sync_order_import_enabled').on('change', toggleOrderImportFields);
			toggleRefundImportButton();
			$('#erp7sync_import_refunds_toggle').on('change', toggleRefundImportButton);
			$('#erp7sync_order_export_cron_enabled').on('change', toggleOrderExportCronFields);

			// Order Import Button
			// Run Queue Now button handler
			var $runQueueNowBtn = $('#wc-odoo-run-queue-now-btn');
			var $queueStatus = $('#wc-odoo-queue-status');
			var $queueStatusMessage = $('#wc-odoo-queue-status-message');
			
			$runQueueNowBtn.on('click', function() {
				var $btn = $(this);
				var originalText = $btn.html();
				
				$btn.prop('disabled', true).html('<span class="spinner is-active" style="float: none; margin: 0 5px 0 0;"></span>' + erp7syncOrdersI18n.processing);
				$queueStatus.hide();
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_run_queue_now',
						nonce: erp7sync_ajax.nonce
					},
					timeout: 120000, // 2 minutes timeout
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							var message = '<strong>' + erp7syncEscapeHtml(data.message) + '</strong><br>';
							message += erp7syncOrdersI18n.orders_queue + ' ' + data.remaining_orders + ' ' + erp7syncOrdersI18n.remaining + '<br>';
							message += erp7syncOrdersI18n.default_queue + ' ' + data.remaining_default + ' ' + erp7syncOrdersI18n.remaining;
							
							$queueStatusMessage.html(message);
							$queueStatus.removeClass('wc-odoo-message error').addClass('wc-odoo-message success').show();
							
							// Refresh batch progress
							loadBatchProgress();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: erp7syncOrdersI18n.an_error_occurred;
							$queueStatusMessage.html('<strong>' + erp7syncEscapeHtml(errorMsg) + '</strong>');
							$queueStatus.removeClass('wc-odoo-message success').addClass('wc-odoo-message error').show();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = erp7syncOrdersI18n.network_error_occurred;
						if (status === 'timeout') {
							errorMsg = erp7syncOrdersI18n.request_timed_out_jobs_may_still_be_proc;
						}
						$queueStatusMessage.html('<strong>' + erp7syncEscapeHtml(errorMsg) + '</strong>');
						$queueStatus.removeClass('wc-odoo-message success').addClass('wc-odoo-message error').show();
					},
					complete: function() {
						$btn.prop('disabled', false).html(originalText);
					}
				});
			});

			// Initial load (polling will start only when UI is visible and there's active work).
			updateUnifiedQueueMonitor();

			// Clear All Queues button handler
			var $clearAllQueuesBtn = $('#wc-odoo-clear-all-queues-btn');
			$clearAllQueuesBtn.on('click', function() {
				if (!confirm(erp7syncOrdersI18n.are_you_sure_you_want_to_clear_all_queue)) {
					return;
				}
				
				var $btn = $(this);
				var originalText = $btn.html();
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span>' + erp7syncOrdersI18n.clearing);
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_clear_all_queues',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							alert(erp7syncOrdersI18n.all_queues_and_running_processes_have_be);
							location.reload();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: erp7syncOrdersI18n.failed_to_clear_queues;
							alert(erp7syncOrdersI18n.error + errorMsg);
							$btn.prop('disabled', false).html(originalText);
						}
					},
					error: function(xhr, status, error) {
						alert(erp7syncOrdersI18n.error_clearing_queues + error);
						$btn.prop('disabled', false).html(originalText);
						console.error('Clear all queues AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});

			// Import refunds: credit notes posted in Odoo become WooCommerce
			// refunds. Its own button rather than a step inside the order import,
			// because a merchant chasing one refund should not have to re-run a
			// catalogue of orders to get it.
			$('#wc-odoo-import-refunds-btn').on('click', function() {
				var $btn = $(this);
				var original = $btn.html();
				var $message = $('#wc-odoo-import-refunds-message');

				$btn.prop('disabled', true).html(
					'<span class="dashicons dashicons-update" aria-hidden="true"></span> ' +
					(erp7syncOrdersI18n.checking_odoo || 'Checking Odoo…')
				);
				$message.removeClass('erp7sync-msg--ok erp7sync-msg--warn erp7sync-msg--error').text('');

				$.post(erp7sync_ajax.ajax_url, {
					action: 'erp7sync_import_refunds_now',
					nonce: erp7sync_ajax.nonce
				}).done(function(response) {
					var msg = (response && response.data && response.data.message) ? response.data.message : '';
					if (response && response.success) {
						var counts = (response.data && response.data.counts) ? response.data.counts : {};
						// Importing nothing is a real answer, not a failure — and
						// not a success either. Saying "done" to a merchant who
						// came here because a refund is missing is the one reply
						// that helps nobody.
						$message
							.addClass(counts.imported > 0 ? 'erp7sync-msg--ok' : 'erp7sync-msg--warn')
							.text(msg);
					} else {
						$message
							.addClass('erp7sync-msg--error')
							.text(msg || (erp7syncOrdersI18n.could_not_import_refunds || 'Could not import refunds.'));
					}
				}).fail(function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
						? xhr.responseJSON.data.message
						: (erp7syncOrdersI18n.could_not_reach_site || 'Could not reach the site to import refunds.');
					$message.addClass('erp7sync-msg--error').text(msg);
				}).always(function() {
					$btn.prop('disabled', false).html(original);
				});
			});

			// Bulk import all orders handler
			var $importAllOrdersBtn = $('#wc-odoo-import-all-orders-btn');
			var $importStopBtn = $('#wc-odoo-stop-order-import-btn');
			var $importAllProgress = $('#wc-odoo-import-all-progress');
			var $importAllProgressBar = $('#wc-odoo-import-all-progress-bar');
			var $importAllStatus = $('#wc-odoo-import-all-status');
			var $orderImportMessage = $('#wc-odoo-import-orders-message');
			var bulkImportRunning = false;
			var bulkImportCancelRequested = false;
			var bulkImportOffset = 0;
			var bulkImportStats = {
				total_imported: 0,
				total_skipped: 0,
				total_failed: 0
			};

			// Check for active import on page load
			function checkImportStatus() {
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_check_import_status',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success && response.data && response.data.active) {
							// Import is active, automatically resume on page load (no alerts)
							var progress = response.data;
							bulkImportStats.total_imported = progress.total_imported || 0;
							bulkImportStats.total_skipped = progress.total_skipped || 0;
							bulkImportStats.total_failed = progress.total_failed || 0;
							bulkImportOffset = progress.current_offset || 0;
							if ($('#wc-odoo-queue-management-wrap').data('queue-section-enabled') === 1) {
								$('#wc-odoo-queue-management-wrap').show();
								if (typeof updateUnifiedQueueMonitor === 'function') {
									updateUnifiedQueueMonitor();
								}
							}
							// Calculate progress percentage
							var totalProcessed = bulkImportStats.total_imported + bulkImportStats.total_skipped + bulkImportStats.total_failed;
							var totalCount = progress.total_count || 0;
							var progressPercent = totalCount > 0 ? Math.min(95, (totalProcessed / totalCount) * 100) : 0;
							
							// Show progress UI
							$importAllProgress.show();
							$importAllProgressBar.css('width', progressPercent + '%');
							
							var statusMsg = erp7syncOrdersI18n.imported + ': ' + bulkImportStats.total_imported + 
								' | ' + erp7syncOrdersI18n.skipped + ': ' + bulkImportStats.total_skipped + 
								' | ' + erp7syncOrdersI18n.failed + ': ' + bulkImportStats.total_failed;
							
							if (totalCount > 0) {
								statusMsg += ' | ' + erp7syncOrdersI18n.total + ': ' + totalCount;
							}
							
							$importAllStatus.html(statusMsg);
							
							// Automatically resume import silently (no alerts, no confirm dialogs)
							$importAllOrdersBtn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span>' + erp7syncOrdersI18n.import_running);
							$importStopBtn.show().prop('disabled', false);
							bulkImportRunning = true;
							
							// Start polling for batch progress
							if (!batchProgressInterval) {
								batchProgressInterval = setInterval(pollBatchProgress, 2000);
							}
							
							// Continue from saved offset
							processBatch();
						}
					}
				});
			}
			
			// Check import status on page load
			checkImportStatus();

			// Define processBatch function outside click handler so it's accessible from resume button
			// Poll for batch progress
			var batchProgressInterval = null;
			function pollBatchProgress() {
				if (!bulkImportRunning) {
					if (batchProgressInterval) {
						clearInterval(batchProgressInterval);
						batchProgressInterval = null;
					}
					return;
				}

				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_batch_progress',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							
							// Update progress bar (allow 100% when finished; cap at 99% while work remains)
							var percent = data.is_finished ? 100 : Math.min(99, data.percent || 0);
							$importAllProgressBar.css('width', percent + '%');
							
							// Update status message
							var statusMsg = erp7syncOrdersI18n.completed + ': ' + data.completed + 
								' | ' + erp7syncOrdersI18n.failed + ': ' + data.failed + 
								' | ' + erp7syncOrdersI18n.pending + ': ' + data.pending;
							
							if (data.total > 0) {
								statusMsg += ' | ' + erp7syncOrdersI18n.total + ': ' + data.total +
									' (' + percent + '%)';
							}

							// Free-plan cap: show the original batch size and the upgrade nudge.
							if (data.quota_skipped > 0 && data.batch_total > 0 && erp7syncOrdersI18n.quota_capped_note) {
								var quotaSyncing = Math.max(0, data.batch_total - data.quota_skipped);
								statusMsg += '<br><span class="erp7sync-quota-note erp7sync-quota-note--inline"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> ' +
									erp7syncOrdersI18n.quota_capped_note.replace('%1$s', data.batch_total).replace('%2$s', quotaSyncing) +
									'</span>';
							}

							$importAllStatus.html(statusMsg);
							
							// Check if finished
							if (data.is_finished) {
								bulkImportRunning = false;
								$importAllProgressBar.css('width', '100%');
								
								// Clear progress transient
								$.ajax({
									url: erp7sync_ajax.ajax_url,
									type: 'POST',
									data: {
										action: 'erp7sync_resume_import',
										nonce: erp7sync_ajax.nonce,
										reset: true
									}
								});
								
								var finalMessage = erp7syncOrdersI18n.bulk_import_completed + ' ' +
									erp7syncOrdersI18n.completed + ': ' + data.completed + ', ' +
									erp7syncOrdersI18n.failed + ': ' + data.failed;
								
								$orderImportMessage.html('<span style="color: #46b450;">✓ ' + finalMessage + '</span>').addClass('notice notice-success');
								$importAllOrdersBtn.prop('disabled', false).html('<span class="dashicons dashicons-download" aria-hidden="true"></span>' + erp7syncOrdersI18n.import_all_orders);
								$importStopBtn.hide();
								$importAllStatus.html(erp7syncOrdersI18n.import_completed);
								
								if (batchProgressInterval) {
									clearInterval(batchProgressInterval);
									batchProgressInterval = null;
								}
								
								// Reload page after 3 seconds
								setTimeout(function() {
									location.reload();
								}, 3000);
							}
						}
					},
					error: function() {
						// Silently fail - will retry on next poll
					}
				});
			}

			// Order import: single request (no batches/pagination). Backend fetches all IDs and enqueues to API queue.
			function processBatch() {
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_import_all_orders',
						nonce: erp7sync_ajax.nonce
					},
					timeout: 300000, // 5 min – backend fetches all order IDs and enqueues in one go
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							
							// Check if import is already running - handle silently
							if (data.already_running) {
								// Import is already running, just update UI and continue polling
								$importAllProgress.show();
								$importStopBtn.show().prop('disabled', false);
								$importAllStatus.html(erp7syncOrdersI18n.import_is_already_running_processing_wil);
								if ($('#wc-odoo-queue-management-wrap').data('queue-section-enabled') === 1) {
									$('#wc-odoo-queue-management-wrap').show();
									if (typeof updateUnifiedQueueMonitor === 'function') {
										updateUnifiedQueueMonitor();
									}
								}
								// Start polling for batch progress if not already polling
								if (!batchProgressInterval) {
									batchProgressInterval = setInterval(pollBatchProgress, 2000); // Poll every 2 seconds
								}
								// Don't show alert, just continue
								return;
							}
							
							// Order import: single request – all orders queued to API queue (no batches, no has_more)
							if ((data.queued && data.queued > 0) || (data.count && data.count > 0)) {
								var queuedCount = data.queued || data.count || 0;
								$importAllProgress.show();
								$importAllProgressBar.css('width', '2%');
								$importAllStatus.text(erp7syncOrdersI18n.queued_orders_processing.replace('%d', queuedCount));
								if ($('#wc-odoo-queue-management-wrap').data('queue-section-enabled') === 1) {
									$('#wc-odoo-queue-management-wrap').show();
									if (typeof updateUnifiedQueueMonitor === 'function') {
										updateUnifiedQueueMonitor();
									}
								}
								if (!batchProgressInterval) {
									batchProgressInterval = setInterval(pollBatchProgress, 2000);
								}
							}
							if (data.note) {
								$orderImportMessage.html('<span style="color: #2271b1;">ℹ ' + erp7syncEscapeHtml(data.note) + '</span>');
							}
						} else {
							// Error - only show alert if not "already running"
							if (!response.data || !response.data.already_running) {
								bulkImportRunning = false;
								var errorMsg = response.data && response.data.message
									? response.data.message
									: erp7syncOrdersI18n.bulk_import_encountered_an_error;

								// Free-plan quota: the upgrade modal is the primary
								// message (the localized usage snapshot may be stale).
								if (response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
									window.erp7syncShowLimitModal('orders');
								}

								$orderImportMessage.html('<span style="color: #d63638;">⚠ ' + erp7syncEscapeHtml(errorMsg) + '</span>').addClass('notice notice-error');
								$importAllOrdersBtn.prop('disabled', false).html('<span class="dashicons dashicons-download" aria-hidden="true"></span>' + erp7syncOrdersI18n.import_all_orders);
								$importStopBtn.hide();
								
								if (batchProgressInterval) {
									clearInterval(batchProgressInterval);
									batchProgressInterval = null;
								}
							} else {
								// Already running - just update status silently
								$importAllProgress.show();
								$importAllStatus.html(erp7syncOrdersI18n.import_is_already_running_processing_wil);
								if (!batchProgressInterval) {
									batchProgressInterval = setInterval(pollBatchProgress, 2000);
								}
							}
						}
					},
					error: function(xhr, status, error) {
						// Handle timeout or network errors
						// Don't stop the import - progress is saved and can continue
						var errorMsg = erp7syncOrdersI18n.network_error_or_timeout_occurred_progre;
						
						if (status === 'timeout') {
							errorMsg = erp7syncOrdersI18n.request_timed_out_progress_saved_continu;
							// On timeout, check if there are more orders and continue automatically
							// The progress is saved, so we can resume from the last offset
							setTimeout(function() {
								// Check import status and continue if needed
								if (bulkImportRunning) {
									// Continue processing after a short delay
									setTimeout(processBatch, 3000);
								}
							}, 2000);
						}
						
						// Show warning but don't stop the import
						$orderImportMessage.html('<span style="color: #f0b849;">⚠ ' + erp7syncEscapeHtml(errorMsg) + '</span>').addClass('notice notice-warning');
						
						// Keep the button disabled and show it's still processing
						$importAllOrdersBtn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span>' + erp7syncOrdersI18n.processing);
						$importAllStatus.html(erp7syncOrdersI18n.continuing_in_background_progress_saved);
						
						// Keep polling for progress
						if (!batchProgressInterval) {
							batchProgressInterval = setInterval(pollBatchProgress, 2000);
						}
					}
				});
			}

			$importAllOrdersBtn.on('click', function() {
				if (bulkImportRunning) {
					return;
				}

				var $btn = $(this);
				var originalText = $btn.html();
				
				// Check if there's an existing import in progress
				// If import is already running, just continue silently without confirm dialog
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_check_import_status',
						nonce: erp7sync_ajax.nonce
					},
					async: false,
					success: function(response) {
						if (response.success && response.data && response.data.active) {
							// Import is already running - just continue silently
							// Don't show confirm dialog, just resume the import
							bulkImportRunning = true;
							bulkImportCancelRequested = false;
							$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span>' + erp7syncOrdersI18n.resuming);
							$importStopBtn.show().prop('disabled', false);
							$importAllProgress.show();
							// Start polling for progress
							if (!batchProgressInterval) {
								batchProgressInterval = setInterval(pollBatchProgress, 2000);
							}
							// Continue from saved offset
							processBatch();
							return false; // Don't proceed with new import
						}
					}
				});
				
				// Reset stats
				bulkImportStats = { total_imported: 0, total_skipped: 0, total_failed: 0 };
				bulkImportOffset = 0;
				bulkImportRunning = true;
				bulkImportCancelRequested = false;
				
				// Clear any existing progress polling
				if (batchProgressInterval) {
					clearInterval(batchProgressInterval);
					batchProgressInterval = null;
				}
				
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-update" style="margin-right: 5px; vertical-align: middle; animation: spin 1s linear infinite;"></span>' + erp7syncOrdersI18n.importing);
				$importStopBtn.show().prop('disabled', false);
				$orderImportMessage.html('').removeClass('notice notice-success notice-error');
				$importAllProgress.show();
				$importAllProgressBar.css('width', '0%');
				$importAllStatus.html(erp7syncOrdersI18n.starting_bulk_import);
				
				// Start the process
				processBatch();
			});

			// Stop order import (cancel stuck or running import)
			$importStopBtn.on('click', function() {
				var $stopBtn = $(this);
				if ($stopBtn.prop('disabled')) return;
				$stopBtn.prop('disabled', true);
				bulkImportCancelRequested = true;
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_cancel_order_import',
						nonce: erp7sync_ajax.nonce
					},
					success: function(response) {
						bulkImportRunning = false;
						if (batchProgressInterval) {
							clearInterval(batchProgressInterval);
							batchProgressInterval = null;
						}
						$importAllOrdersBtn.prop('disabled', false).html('<span class="dashicons dashicons-download" aria-hidden="true"></span>' + erp7syncOrdersI18n.import_all_orders);
						$importStopBtn.hide().prop('disabled', false);
						$importAllStatus.html(erp7syncOrdersI18n.stopped_by_user_pending_orders_were_canc);
						$orderImportMessage.html('<span style="color: #f0b849;">⚠ ' + erp7syncOrdersI18n.import_stopped_you_can_start_a_new_impor + '</span>').addClass('notice notice-warning');
						if (typeof updateUnifiedQueueMonitor === 'function') { updateUnifiedQueueMonitor(); }
					},
					error: function() {
						$stopBtn.prop('disabled', false);
						$orderImportMessage.html('<span style="color: #d63638;">' + erp7syncOrdersI18n.failed_to_stop_import_try_again_or_check + '</span>').addClass('notice notice-error');
					}
				});
			});
			
			// Clean up polling interval on page unload (silent - no dialog)
			// Import continues in background via queue system regardless of page state
			$(window).on('beforeunload', function() {
				if (batchProgressInterval) {
					clearInterval(batchProgressInterval);
					batchProgressInterval = null;
				}
				if (queueStatusInterval) {
					clearInterval(queueStatusInterval);
					queueStatusInterval = null;
				}
				// Explicitly return undefined to prevent any browser dialog
				return undefined;
			});

			// Unified Queue Monitor - Poll queue status and update both summary and table
			var $unifiedQueueMonitor = $('#wc-odoo-unified-queue-monitor');
			var queueStatusInterval = null;
			var queuePollMs = 5500;

			function stopUnifiedQueuePolling() {
				if (queueStatusInterval) {
					clearInterval(queueStatusInterval);
					queueStatusInterval = null;
				}
			}

			function startUnifiedQueuePolling() {
				if (queueStatusInterval) {
					return;
				}
				queueStatusInterval = setInterval(function() {
					updateUnifiedQueueMonitor();
				}, queuePollMs);
			}
			
			function updateUnifiedQueueMonitor() {
				var $monitor = $('#wc-odoo-unified-queue-monitor');
				if (!$monitor.length) {
					stopUnifiedQueuePolling();
					return;
				}

				// Only poll when the queue UI is visible (Orders tab queue panel).
				var $wrap = $('#wc-odoo-queue-management-wrap');
				if (!$wrap.length || !$wrap.is(':visible')) {
					stopUnifiedQueuePolling();
					return;
				}

				var queueFilter = ($monitor && $monitor.length) ? ($monitor.data('queue-filter') || '') : '';
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_get_queue_status',
						nonce: erp7sync_ajax.nonce,
						queue_filter: queueFilter
					},
					success: function(response) {
						if (response.success && response.data) {
							var data = response.data;
							var batches = data.batches || [];
							
							// Calculate totals from batches (completed/failed/active count)
							var totalCompleted = 0;
							var totalFailed = 0;
							var activeBatches = 0;
							
							if (batches.length > 0) {
								batches.forEach(function(batch) {
									if (parseInt(batch.cancelled) === 0) {
										totalCompleted += parseInt(batch.completed_jobs) || 0;
										totalFailed += parseInt(batch.failed_jobs) || 0;
										if (parseInt(batch.pending_jobs) > 0) {
											activeBatches++;
										}
									}
								});
							}
							
							// Pending jobs = actual queue size only (jobs in wp_odoo_wc_jobs).
							// Do NOT add batch.pending_jobs - those are the same jobs; adding both double-counts.
							var pendingJobs = (parseInt(data.orders_queue_size) || 0) + (parseInt(data.default_queue_size) || 0);
							
							// Update summary metrics
							$('#wc-odoo-queue-pending').text(pendingJobs);
							$('#wc-odoo-queue-active-batches').text(activeBatches);
							$('#wc-odoo-queue-completed').text(totalCompleted);
							$('#wc-odoo-queue-failed').text(totalFailed + (parseInt(data.failed_jobs_count) || 0));
							
							// Show/hide process ID
							if (data.process_id) {
								$('#wc-odoo-process-id-value').text(data.process_id);
								$('#wc-odoo-queue-process-id').show();
							} else {
								$('#wc-odoo-queue-process-id').hide();
							}

							// On Orders tab: show when section is enabled and (order queue has jobs, export running, or order batches still processing)
							if ($wrap.length && $wrap.data('queue-section-enabled') === 1) {
								var hasOrderActivity = (parseInt(data.orders_queue_size, 10) || 0) > 0 ||
									(data.order_export_running === true) ||
									(activeBatches > 0);
								$wrap[hasOrderActivity ? 'show' : 'hide']();

								// Poll only while there's active work; otherwise stop to avoid spamming admin-ajax.php.
								if (hasOrderActivity) {
									startUnifiedQueuePolling();
								} else {
									stopUnifiedQueuePolling();
								}
							}
							
							// Update batch table
							var tbody = $('#wc-odoo-batches-tbody');
							if (batches.length === 0) {
								tbody.html('<tr><td colspan="9"><div class="wc-odoo-empty-state"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><p>' + erp7syncOrdersI18n.no_batches_found + '</p></div></td></tr>');
								$('#wc-odoo-overall-progress').hide();
								return;
							}
							
							// Calculate overall progress
							var overallTotal = 0;
							var overallCompleted = 0;
							var overallFailed = 0;
							
							batches.forEach(function(batch) {
								if (parseInt(batch.cancelled) === 0) {
									overallTotal += parseInt(batch.total_jobs) || 0;
									overallCompleted += parseInt(batch.completed_jobs) || 0;
									overallFailed += parseInt(batch.failed_jobs) || 0;
								}
							});
							
							var overallProcessed = overallCompleted + overallFailed;
							var overallPercent = overallTotal > 0 ? Math.round((overallProcessed / overallTotal) * 100) : 0;
							
							// Update overall progress bar
							if (overallTotal > 0) {
								$('#wc-odoo-overall-progress').show();
								$('#wc-odoo-overall-progress-bar').css('width', overallPercent + '%');
								$('#wc-odoo-overall-progress-text').text(overallPercent + '%');
								$('#wc-odoo-overall-progress-inner-text').text(overallPercent >= 10 ? overallPercent + '%' : '');
								$('#wc-odoo-overall-progress-completed').text(overallProcessed);
								$('#wc-odoo-overall-progress-total').text(overallTotal);
							} else {
								$('#wc-odoo-overall-progress').hide();
							}
							
							var rows = '';
							batches.forEach(function(batch) {
								// Icon + text status badge (not color-only)
								var badgeClass = 'sync-status-warning';
								var badgeIcon = 'clock';
								var statusText = erp7syncOrdersI18n.pending;

								// Convert cancelled to boolean/int
								var isCancelled = parseInt(batch.cancelled) === 1 || batch.cancelled === true || batch.cancelled === '1';

								if (isCancelled) {
									badgeClass = 'sync-status-muted';
									badgeIcon = 'no-alt';
									statusText = erp7syncOrdersI18n.cancelled;
								} else if (parseInt(batch.pending_jobs) === 0 && parseInt(batch.total_jobs) > 0) {
									badgeClass = 'sync-status-success';
									badgeIcon = 'yes-alt';
									statusText = erp7syncOrdersI18n.completed;
								} else if (parseInt(batch.pending_jobs) < parseInt(batch.total_jobs) && parseInt(batch.pending_jobs) > 0) {
									badgeClass = 'sync-status-processing';
									badgeIcon = 'update';
									statusText = erp7syncOrdersI18n.processing_2;
								}

								var statusBadge = '<span class="sync-status ' + badgeClass + '"><span class="dashicons dashicons-' + badgeIcon + '" aria-hidden="true"></span>' + statusText + '</span>';

								// Highlight failures
								var rowClass = parseInt(batch.failed_jobs) > 0 ? 'class="erp7sync-row-failed"' : '';

								var createdDate = new Date(batch.created_at);
								var createdFormatted = createdDate.toLocaleString();

								// Determine queue from batch (default to 'orders')
								var queueName = 'orders';

								// Calculate batch progress
								var batchTotal = parseInt(batch.total_jobs) || 0;
								var batchCompleted = parseInt(batch.completed_jobs) || 0;
								var batchFailed = parseInt(batch.failed_jobs) || 0;
								var batchProcessed = batchCompleted + batchFailed;
								var batchPercent = batchTotal > 0 ? Math.round((batchProcessed / batchTotal) * 100) : 0;

								// Full batch ID with copy button
								var batchIdCell = '<div class="erp7sync-flex-row">';
								batchIdCell += '<code class="erp7sync-code">' + batch.id + '</code>';
								batchIdCell += '<button type="button" class="button button-small wc-odoo-copy-batch-id" data-batch-id="' + batch.id + '" title="' + erp7syncOrdersI18n.copy_full_batch_id + '">' + erp7syncOrdersI18n.copy + '</button>';
								batchIdCell += '</div>';

								// Progress bar cell (shared component, slim variant)
								var progressBarCell = '<div class="wc-odoo-progress-bar erp7sync-progress-fluid erp7sync-progress--slim">';
								progressBarCell += '<div class="wc-odoo-progress-fill" style="width: ' + batchPercent + '%;">';
								if (batchPercent >= 15) {
									progressBarCell += '<span class="erp7sync-progress-inner">' + batchPercent + '%</span>';
								}
								progressBarCell += '</div></div>';
								progressBarCell += '<div class="wc-odoo-progress-text">' + batchProcessed + ' / ' + batchTotal + '</div>';

								rows += '<tr ' + rowClass + '>';
								rows += '<td>' + batchIdCell + '</td>';
								rows += '<td>' + queueName + '</td>';
								rows += '<td>' + batch.total_jobs + '</td>';
								rows += '<td>' + batch.pending_jobs + '</td>';
								rows += '<td class="erp7sync-ok">' + batch.completed_jobs + '</td>';
								rows += '<td class="' + (parseInt(batch.failed_jobs) > 0 ? 'erp7sync-fail' : 'erp7sync-muted') + '">' + batch.failed_jobs + '</td>';
								rows += '<td>' + progressBarCell + '</td>';
								rows += '<td>' + statusBadge + '</td>';
								rows += '<td class="erp7sync-code">' + createdFormatted + '</td>';
								rows += '</tr>';
							});
							
							tbody.html(rows);
						}
					},
					error: function() {
						// Silently fail - will retry on next poll
					}
				});
			}
			
			// Copy text to clipboard: async Clipboard API when available (secure
			// contexts), temp-input fallback for plain-http admin hosts.
			function erp7syncCopyText(text, $btn) {
				function flashCopied() {
					$btn.text(erp7syncOrdersI18n.copied);
					setTimeout(function() {
						$btn.text(erp7syncOrdersI18n.copy);
					}, 2000);
				}
				function fallbackCopy() {
					var $temp = $('<input>');
					$('body').append($temp);
					$temp.val(text).select();
					document.execCommand('copy');
					$temp.remove();
					flashCopied();
				}
				if (navigator.clipboard && window.isSecureContext) {
					navigator.clipboard.writeText(text).then(flashCopied, fallbackCopy);
				} else {
					fallbackCopy();
				}
			}

			// Copy process ID handler
			$(document).on('click', '#wc-odoo-copy-process-id', function() {
				var processId = $('#wc-odoo-process-id-value').text();
				if (processId) {
					erp7syncCopyText(processId, $(this));
				}
			});

			// Copy batch ID handler
			$(document).on('click', '.wc-odoo-copy-batch-id', function() {
				var batchId = $(this).data('batch-id');
				if (batchId) {
					erp7syncCopyText(batchId, $(this));
				}
			});
			

			var $orderExportBtn = $('#wc-odoo-export-orders-btn');
			var $orderExportStopBtn = $('#wc-odoo-stop-order-export-btn');

			$orderExportBtn.on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-upload" aria-hidden="true"></span>' + erp7syncOrdersI18n.export_running);
				$orderExportStopBtn.show();
				
				// Show progress container if it exists
				var $progressContainer = $('#wc-odoo-order-export-progress');
				if ($progressContainer.length) {
					$progressContainer.show();
					$('#wc-odoo-order-export-status').text(erp7syncOrdersI18n.running);
				}
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_export_orders',
						nonce: erp7sync_ajax.nonce
					},
					timeout: 60000, // 1 min (export runs in background; handler returns immediately)
					success: function(response) {
						if (response.success) {
							var data = response.data || {};
							var total = data.total || 0;
							var isBackground = data.background === true;
							
							// Update progress display
							if ($progressContainer.length) {
								$('#wc-odoo-order-export-status').text(isBackground ? erp7syncOrdersI18n.running : erp7syncOrdersI18n.completed);
								$('#wc-odoo-order-export-count').text(data.successful || 0);
								$('#wc-odoo-order-export-total').text(total);
								var progress = total > 0 ? Math.round(((data.successful || 0) / total) * 100) : 0;
								$('#wc-odoo-order-export-progress-fill').css('width', progress + '%');
							}
							
							var message = data.message || erp7syncOrdersI18n.export_completed_successfully;
							alert(message);
							// Start the background processor immediately (otherwise it can take up to 5 min on local/cron)
							if (isBackground) {
								$.post(erp7sync_ajax.ajax_url, { action: 'erp7sync_wake_order_export', nonce: erp7sync_ajax.nonce });
							}
							// Reload so progress polling and "Running" state are active
							setTimeout(function() {
								location.reload();
							}, isBackground ? 800 : 1500);
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: erp7syncOrdersI18n.export_failed;
							if (response.data && response.data.error) {
								errorMsg += '\n\nError: ' + response.data.error;
							}
							alert(errorMsg);
							$btn.prop('disabled', false).html('<span class="dashicons dashicons-upload" aria-hidden="true"></span>' + erp7syncOrdersI18n.start_export);
							$orderExportStopBtn.hide();
							// A run that was declined never started, so the panel must not
							// report the last one as Failed: "an order import is running"
							// showed as "Status: Failed  80 / 275".
							var declined = response.data && (response.data.already_running
								|| response.data.code === 'other_flow_running'
								|| response.data.code === 'flow_disabled'
								|| response.data.code === 'quota_exceeded'
								|| response.data.code === 'nothing_queued'
								|| response.data.code === 'nothing_to_export');
							if (!declined && $progressContainer.length) {
								$('#wc-odoo-order-export-status').text(erp7syncOrdersI18n.failed);
							}
							console.error('Order export error:', response);
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = erp7syncOrdersI18n.error_during_export;
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (error) {
							errorMsg += ': ' + error;
						}
						if (status === 'timeout') {
							errorMsg = erp7syncOrdersI18n.export_timed_out_the_export_may_still_be;
						}
						alert(errorMsg);
						$btn.prop('disabled', false).html('<span class="dashicons dashicons-upload" aria-hidden="true"></span>' + erp7syncOrdersI18n.start_export);
						$orderExportStopBtn.hide();
						if ($progressContainer.length) {
							$('#wc-odoo-order-export-status').text(erp7syncOrdersI18n.error_2);
						}
						console.error('Order export AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});

			// Wake the export processor so it starts within seconds (fallback if the
		// first wake after "Start Export" didn't run). Progress and the live log
		// now come from the shared sync poller at the bottom of this file.
		if (erp7syncOrdersData.isRunning) {
			setTimeout(function() {
				$.post(erp7sync_ajax.ajax_url, { action: 'erp7sync_wake_order_export', nonce: erp7sync_ajax.nonce });
			}, 1500);
			}

			$orderExportStopBtn.on('click', function() {
				var $btn = $(this);
				$btn.prop('disabled', true).text(erp7syncOrdersI18n.stopping);
				$orderExportBtn.prop('disabled', true);
				
				$.ajax({
					url: erp7sync_ajax.ajax_url,
					type: 'POST',
					data: {
						action: 'erp7sync_stop_order_export',
						nonce: erp7sync_ajax.nonce
					},
					headers: {
						'X-WP-Nonce': erp7sync_ajax.nonce
					},
					success: function(response) {
						if (response.success) {
							location.reload();
						} else {
							var errorMsg = response.data && response.data.message 
								? response.data.message 
								: erp7syncOrdersI18n.failed_to_stop_export;
							alert(errorMsg);
							$btn.prop('disabled', false).text(erp7syncOrdersI18n.stop_export);
							$orderExportBtn.prop('disabled', false);
							$orderExportStopBtn.hide();
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = erp7syncOrdersI18n.error_stopping_export;
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (error) {
							errorMsg += ': ' + error;
						}
						alert(errorMsg);
						$btn.prop('disabled', false).text(erp7syncOrdersI18n.stop_export);
						$orderExportBtn.prop('disabled', false);
						$orderExportStopBtn.hide();
						console.error('Order export stop AJAX error:', {xhr: xhr, status: status, error: error});
					}
				});
			});
			
					// ---------------------------------------------------------------
			// Shared sync panel: progress + live log + Stop for order export
			// and order import, driven by the flow-agnostic snapshot the global
			// widget already uses. This is what makes a run started by cron —
			// or from another browser tab — appear here without a reload; the
			// old pollers only ran when the server had rendered isRunning=true.
			//
			// Replaces two duplicate order-export pollers. pollBatchProgress()
			// and the queue monitor are deliberately left alone.
			// ---------------------------------------------------------------
			(function () {
				var PANELS = {
					order_export: {
						panel: '#wc-odoo-order-export-progress',
						fill:  '#wc-odoo-order-export-progress-fill',
						count: '#wc-odoo-order-export-count',
						total: '#wc-odoo-order-export-total',
						percent: '#wc-odoo-order-export-percent',
						state: '#wc-odoo-order-export-status',
						stop:  '#wc-odoo-stop-order-export-btn',
						log:   '#wc-odoo-order-export-log'
					},
					order_import: {
						panel: '#wc-odoo-import-all-progress',
						fill:  '#wc-odoo-import-all-progress-bar',
						status:'#wc-odoo-import-all-status',
						stop:  '#wc-odoo-stop-order-import-btn',
						log:   '#wc-odoo-order-import-log'
					}
				};

				// Nothing to drive on this render (both master switches off).
				if (!$(PANELS.order_export.panel).length && !$(PANELS.order_import.panel).length) {
					return;
				}

				var seen = { order_export: false, order_import: false };

				function renderLog(sel, entries) {
					var $log = $(sel);
					if (!$log.length) { return; }
					if (!entries || !entries.length) { return; }
					// Rebuilt with text nodes, never innerHTML: these lines carry
					// Odoo-supplied order and customer names.
					var el = $log[0];
					var atBottom = (el.scrollHeight - el.scrollTop - el.clientHeight) < 40;
					el.textContent = '';
					entries.forEach(function (entry) {
						var line = document.createElement('div');
						line.className = 'erp7sync-log-console__line is-' + (entry.type || 'info');
						var time = document.createElement('span');
						time.className = 'erp7sync-log-console__time';
						time.textContent = '[' + String(entry.time || '').split(' ').pop() + '] ';
						line.appendChild(time);
						line.appendChild(document.createTextNode(String(entry.message || '')));
						el.appendChild(line);
					});
					$log.prop('hidden', false);
					// Only follow the tail if the admin was already at the bottom,
					// so scrolling back through history is not yanked away.
					if (atBottom) { el.scrollTop = el.scrollHeight; }
				}

				function apply(data) {
					var rows = {};
					(data.syncs || []).forEach(function (s) {
						(s.keys || [s.key]).forEach(function (k) { rows[k] = s; });
					});

					Object.keys(PANELS).forEach(function (flow) {
						var cfg = PANELS[flow];
						var row = rows[flow];
						if (row) {
							seen[flow] = true;
							$(cfg.panel).show();
							$(cfg.fill).css('width', (row.percent || 0) + '%');
							if (cfg.count) { $(cfg.count).text(row.completed); }
							if (cfg.total) { $(cfg.total).text(row.total); }
							// The percentage used to be printed once, server-side, and
							// never updated: the count climbed to 59/3996 beside a
							// frozen "(0%)".
							if (cfg.percent) { $(cfg.percent).text(row.percent || 0); }
							if (cfg.state) { $(cfg.state).text(erp7syncOrdersI18n.running); }
							if (cfg.status) {
								$(cfg.status).text(
									erp7syncOrdersI18n.progress + ' ' + row.completed + ' / ' + row.total +
									' (' + (row.percent || 0) + '%)'
								);
							}
							// Visibility only — the global widget owns disabled
							// state via data-erp7sync-lock.
							$(cfg.stop).show();
						} else if (seen[flow]) {
							// Finished while we watched: settle at 100% and leave
							// the log up so the outcome stays readable. No reload —
							// this page holds unsaved settings forms.
							seen[flow] = false;
							$(cfg.fill).css('width', '100%');
							if (cfg.percent) { $(cfg.percent).text(100); }
							// The count was left at whatever the last poll saw while
							// the run was still live, so a three-order export settled
							// at "2 / 3 (100%)": polling is every ten seconds and the
							// last item to finish is routinely missed. 100% and the
							// total are the same statement.
							if (cfg.count && cfg.total) { $(cfg.count).text($(cfg.total).text()); }
							if (cfg.state) { $(cfg.state).text(erp7syncOrdersI18n.completed); }
							$(cfg.stop).hide();
						}
						if (data.logs && data.logs[flow]) { renderLog(cfg.log, data.logs[flow]); }
					});
				}

				// Adaptive: every poll occupies a PHP worker, and hosts commonly
				// allow very few. Fast only while a run is live, slow otherwise,
				// and nothing at all while the tab is in the background.
				var ACTIVE_MS = 10000, IDLE_MS = 20000, timer = null;
				function delay() { return (seen.order_export || seen.order_import) ? ACTIVE_MS : IDLE_MS; }
				function poll() {
					if (document.hidden) { timer = setTimeout(poll, delay()); return; }
					$.ajax({
						url: erp7sync_ajax.ajax_url,
						type: 'POST',
						data: {
							action: 'erp7sync_get_active_syncs',
							nonce: erp7sync_ajax.nonce,
							log_channels: 'order_export,order_import'
						},
						success: function (response) {
							if (response && response.success && response.data) { apply(response.data); }
						},
						// Reschedule after the response, never on a fixed interval,
						// so a slow host cannot stack overlapping requests.
						complete: function () { timer = setTimeout(poll, delay()); }
					});
				}

				poll();
			})();

		});
