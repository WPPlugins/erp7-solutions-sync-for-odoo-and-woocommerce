(function($) {
    'use strict';

    $(function() {
        var self = window.ERP7SyncAdmin || null;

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

        $('#manual-export-customers').on('click', function(e) {
            e.preventDefault();
            if (self && self.performSync) {
                self.performSync($(this), 'erp7sync_export_customers', 'Exporting customers...');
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
            $progressText.text((erp7sync_ajax.strings && erp7sync_ajax.strings.loading) || 'Starting import...');
            $progressMessage.empty();

            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_import_products',
                    nonce: erp7sync_ajax.nonce
                },
                success: function(response) {
                    if (response.success) {
                        $progressFill.css('width', '100%');
                        $progressText.text('Import completed successfully!');
                        $progressMessage.empty().append(
                            $('<div class="wc-odoo-message success"><span class="dashicons dashicons-yes-alt"></span></div>')
                                .append(document.createTextNode(' ' + ((response.data && response.data.message) || 'Products imported successfully')))
                        );
                    } else {
                        // Free-plan quota: the upgrade modal is the primary
                        // message (localized usage may be stale mid-session).
                        if (response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
                            window.erp7syncShowLimitModal('products');
                        }
                        $progressFill.css('width', '100%');
                        $progressFill.css('background-color', '#dc3232');
                        $progressText.text('Import failed');
                        $progressMessage.empty().append(
                            $('<div class="wc-odoo-message error"><span class="dashicons dashicons-dismiss"></span></div>')
                                .append(document.createTextNode(' ' + ((response.data && response.data.message) || 'Import failed')))
                        );
                    }
                },
                error: function(xhr, status, error) {
                    $progressFill.css('width', '100%');
                    $progressFill.css('background-color', '#dc3232');
                    $progressText.text('Import failed');
                    $progressMessage.empty().append(
                        $('<div class="wc-odoo-message error"><span class="dashicons dashicons-dismiss"></span></div>')
                            .append(document.createTextNode(' Error: ' + error))
                    );
                },
                complete: function() {
                    $button.prop('disabled', false);
                    setTimeout(function() {
                        $progressContainer.fadeOut();
                    }, 5000);
                }
            });
        }
    };
})(jQuery);
