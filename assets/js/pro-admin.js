(function($) {
    'use strict';

    $(function() {
        var self = window.ERP7SyncAdmin || null;

        // The fields an update may change only matter while updates are on.
        $('#erp7sync_product_import_update').on('change', function() {
            $('#erp7sync-update-fields-row').prop('hidden', !this.checked);
        });

        $('#sync-all-products, #header-sync-products').on('click', function(e) {
            e.preventDefault();
            if (self && self.validateConnection && self.validateConnection()) {
                self.performSync($(this), 'erp7sync_sync_products', (erp7sync_ajax.strings && erp7sync_ajax.strings.loading) || 'Loading...');
            }
        });

        $('#sync-customers, #header-sync-customers').on('click', function(e) {
            e.preventDefault();
            if (self && self.validateConnection && self.validateConnection()) {
                self.performSync($(this), 'erp7sync_sync_customers', (erp7sync_ajax.strings && erp7sync_ajax.strings.loading) || 'Loading...');
            }
        });

        $('#manual-import-products').on('click', function(e) {
            e.preventDefault();
            if (typeof ERP7SyncProAdmin !== 'undefined' && ERP7SyncProAdmin.performProductImport) {
                ERP7SyncProAdmin.performProductImport($(this));
            }
        });

        // Coming back to the tab while an import runs: pick the run up again
        // instead of showing an idle button next to work in progress.
        if ($('#manual-import-products').length && window.ERP7SyncProAdmin) {
            window.ERP7SyncProAdmin.trackProductImport($('#manual-import-products'), true);
        }

        $('#manual-export-customers').on('click', function(e) {
            e.preventDefault();
            if (self && self.performSync) {
                self.performSync($(this), 'erp7sync_export_customers', erp7sync_ajax.strings.exporting_customers);
            }
        });
    });

    window.ERP7SyncProAdmin = {
        performProductImport: function($button) {
            var $progressContainer = $('#import-progress-container');
            var $progressFill = $('#import-progress-fill');
            var $progressText = $('#import-progress-text');
            var $progressMessage = $('#import-progress-message');

            $button.prop('disabled', true);
            $progressContainer.show();
            $progressFill.css('width', '0%');
            $progressText.text(erp7sync_ajax.strings.import_starting);
            $progressMessage.empty();

            var tracking = false;
            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_import_products',
                    nonce: erp7sync_ajax.nonce
                },
                success: function(response) {
                    if (response.success) {
                        // Queued, not imported: the run happens in the background,
                        // so follow it rather than announcing it finished.
                        tracking = true;
                        $progressMessage.empty().append(
                            $('<div class="wc-odoo-message success"><span class="dashicons dashicons-yes-alt"></span></div>')
                                .append(document.createTextNode(' ' + ((response.data && response.data.message) || erp7sync_ajax.strings.import_started)))
                        );
                        ERP7SyncProAdmin.trackProductImport($button, false);
                    } else {
                        // Free-plan quota: the upgrade modal is the primary
                        // message (localized usage may be stale mid-session).
                        if (response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
                            window.erp7syncShowLimitModal('products');
                        }
                        $progressFill.css('width', '100%');
                        $progressFill.css('background-color', '#dc3232');
                        $progressText.text(erp7sync_ajax.strings.import_failed);
                        $progressMessage.empty().append(
                            $('<div class="wc-odoo-message error"><span class="dashicons dashicons-dismiss"></span></div>')
                                .append(document.createTextNode(' ' + ((response.data && response.data.message) || erp7sync_ajax.strings.import_failed)))
                        );
                    }
                },
                error: function(xhr, status, error) {
                    $progressFill.css('width', '100%');
                    $progressFill.css('background-color', '#dc3232');
                    $progressText.text(erp7sync_ajax.strings.import_failed);
                    $progressMessage.empty().append(
                        $('<div class="wc-odoo-message error"><span class="dashicons dashicons-dismiss"></span></div>')
                            .append(document.createTextNode(' ' + erp7sync_ajax.strings.error + ' ' + error))
                    );
                },
                complete: function() {
                    if (tracking) {
                        return; // trackProductImport() re-enables the button when the run ends.
                    }
                    $button.prop('disabled', false);
                    setTimeout(function() {
                        $progressContainer.fadeOut();
                    }, 5000);
                }
            });
        },

        /**
         * Follow the product import on this tab until it finishes.
         *
         * Reads the same run list as the progress widget, rescheduling only after
         * each response and skipping the request while the tab is hidden.
         *
         * @param {jQuery}  $button     The Import Products button.
         * @param {boolean} quietIfIdle On page load: show nothing when no import runs.
         */
        trackProductImport: function($button, quietIfIdle) {
            var ACTIVE_MS = 10000, PREPARING_MS = 3000;
            var strings = erp7sync_ajax.strings || {};
            var $progressContainer = $('#import-progress-container');
            var $progressFill = $('#import-progress-fill');
            var $progressText = $('#import-progress-text');
            var seenRun = false;
            var self = this;

            if (self.importTimer) {
                clearTimeout(self.importTimer);
                self.importTimer = null;
            }

            function productRun(syncs) {
                return (syncs || []).filter(function(s) {
                    return s.key === 'product_import' || (s.keys || []).indexOf('product_import') !== -1;
                })[0] || null;
            }

            function finish() {
                $button.prop('disabled', false);
                if (!seenRun) {
                    return;
                }
                $progressFill.css('width', '100%');
                $progressText.text(strings.import_finished || 'Import finished');
                setTimeout(function() { $progressContainer.fadeOut(); }, 5000);
            }

            function poll() {
                self.importTimer = null;
                if (document.hidden) {
                    self.importTimer = setTimeout(poll, ACTIVE_MS);
                    return;
                }
                $.post(erp7sync_ajax.ajax_url, { action: 'erp7sync_get_active_syncs', nonce: erp7sync_ajax.nonce })
                    .done(function(res) {
                        var run = res && res.success && res.data ? productRun(res.data.syncs) : null;
                        if (!run) {
                            if (!seenRun && !quietIfIdle) {
                                // The start request answered before the run registered; look once more.
                                seenRun = true;
                                self.importTimer = setTimeout(poll, PREPARING_MS);
                                return;
                            }
                            finish();
                            return;
                        }
                        seenRun = true;
                        $button.prop('disabled', true);
                        $progressContainer.show();
                        $progressFill.css('background-color', '');
                        if (run.preparing) {
                            $progressFill.css('width', '5%');
                            $progressText.text(strings.import_preparing || 'Preparing import — reading products from Odoo…');
                        } else {
                            $progressFill.css('width', (run.percent || 0) + '%');
                            $progressText.text((strings.import_progress || 'Imported %1$d of %2$d')
                                .replace('%1$d', run.completed || 0)
                                .replace('%2$d', run.total || 0) + ' (' + (run.percent || 0) + '%)');
                        }
                        self.importTimer = setTimeout(poll, run.preparing ? PREPARING_MS : ACTIVE_MS);
                    })
                    .fail(function() {
                        // Transient failure: try again on the normal cadence.
                        self.importTimer = setTimeout(poll, ACTIVE_MS);
                    });
            }

            poll();
        }
    };
})(jQuery);
