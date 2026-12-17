/**
 * ERP7 Sync Admin JavaScript
 */

(function($) {
    'use strict';

    const OdooAdmin = {
        metadataCache: {},

        /**
         * Health → Overview: run every check and show the results. The server
         * renders (and escapes) the list; it is put in as it comes.
         */
        bindHealthCheck: function() {
            $('#erp7sync-run-health-check').on('click', function() {
                const $btn = $(this);
                const $out = $('#erp7sync-health-check-results');
                const label = $btn.text();
                $btn.prop('disabled', true).text(erp7sync_ajax.strings.health_running);
                $.post(erp7sync_ajax.ajax_url, { action: 'erp7sync_run_health_check', nonce: erp7sync_ajax.nonce })
                    .done(function(response) {
                        if (response && response.success && response.data && typeof response.data.html === 'string') {
                            $out.html(response.data.html);
                        } else {
                            $out.empty().append($('<p class="erp7sync-health-check__failed"></p>').text((response && response.data && response.data.message) || erp7sync_ajax.strings.health_failed));
                        }
                    })
                    .fail(function() {
                        $out.empty().append($('<p class="erp7sync-health-check__failed"></p>').text(erp7sync_ajax.strings.health_failed));
                    })
                    .always(function() {
                        $btn.prop('disabled', false).text(label);
                    });
            });
        },

        /**
         * Text made safe to put into HTML. Labels come from translations,
         * which can hold quotes and ampersands.
         */
        escapeHtml: function(value) {
            return String(value === undefined || value === null ? '' : value)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        },

        /**
         * Initialize all event handlers
         */
        init: function() {
            this.metadataCache = {};
            this.bindConnectionTest();
            this.bindSyncButtons();
            this.bindCacheManagement();
            this.bindLogManagement();
            this.loadCacheStatus();
            this.bindHealthCheck();
            this.bindConfigurationDropdowns();
            this.bindFieldMapping();
            this.bindSettingsTransfer();
            this.bindOrderSyncSettings();
            this.bindLogPagination();
            this.initLastSyncTimer();
            this.bindUpgradeModal();
            this.bindUpdateModal();
            this.loadBillingHistory();
            this.loadPaymentMethod();
            this.bindPeriodSwitch();
            this.loadPlanChange();
            this.bindLimitIntercept();
            this.scrollActiveTabIntoView();
            this.bindHelpMenu();
        },


        /**
         * Header help menu: <details> handles the toggle; this only closes it
         * when clicking elsewhere or pressing Escape.
         */
        bindHelpMenu: function() {
            const help = document.querySelector('.erp7sync-help');
            if (!help) {
                return;
            }
            document.addEventListener('click', function(e) {
                if (help.open && !help.contains(e.target)) {
                    help.open = false;
                }
            });
            document.addEventListener('keydown', function(e) {
                if ('Escape' === e.key && help.open) {
                    help.open = false;
                }
            });
        },

        /**
         * The tab bar scrolls horizontally — center the active pill so the
         * current tab is always visible (e.g. Plans at the far end).
         */
        scrollActiveTabIntoView: function() {
            const wrapper = document.querySelector('.wc-odoo-settings .nav-tab-wrapper');
            const active = wrapper ? wrapper.querySelector('.nav-tab-active') : null;
            if (!wrapper || !active || wrapper.scrollWidth <= wrapper.clientWidth) {
                return;
            }
            wrapper.scrollLeft = Math.max(
                0,
                active.offsetLeft - (wrapper.clientWidth - active.offsetWidth) / 2
            );
        },

        /**
         * Show loading state
         */
        showLoading: function($element, message) {
            $element.prop('disabled', true).addClass('wc-odoo-loading');
            if (message) {
                // Check if message contains HTML tags
                if (/<[^>]+>/.test(message)) {
                    $element.html(message);
                } else {
                    $element.text(message);
                }
            }
        },

        /**
         * Hide loading state
         */
        hideLoading: function($element, originalText) {
            $element.prop('disabled', false).removeClass('wc-odoo-loading');
            if (originalText) {
                $element.html(originalText);
            }
        },

        /**
         * Validate that API connection is configured
         */
        validateConnection: function() {
            const apiUrl = $('#erp7sync_api_url').val() || '';
            const odooUrl = $('#erp7sync_odoo_url').val() || '';
            const database = $('#erp7sync_database').val() || '';
            const username = $('#erp7sync_username').val() || '';
            // The password field renders empty when a credential is already saved (data-saved="1").
            const password = $('#erp7sync_password').val() || ($('#erp7sync_password').data('saved') == 1 ? 'saved' : '');

            if (!apiUrl || !odooUrl || !database || !username || !password) {
                this.notify(erp7sync_ajax.strings.configure_first, 'error');
                // Redirect to API settings tab
                if (typeof erp7sync_settings_tabs !== 'undefined') {
                    erp7sync_settings_tabs.showTab('api');
                }
                return false;
            }

            return true;
        },

        /**
         * Show message
         */
        showMessage: function($container, message, type) {
            const icon = type === 'success' ? 'yes-alt' : (type === 'error' ? 'dismiss' : 'info');
            const $wrapper = $('<div>').addClass('wc-odoo-message ' + type);
            $('<span>').addClass('dashicons dashicons-' + icon).attr('aria-hidden', 'true').appendTo($wrapper);
            $('<div>').text(message).appendTo($wrapper);

            // Announce updates to assistive tech.
            $container.attr({ 'role': 'status', 'aria-live': 'polite' });
            $container.empty().append($wrapper).show();

            if (type === 'success') {
                setTimeout(function() {
                    $container.fadeOut();
                }, 5000);
            }
        },

        /**
         * Show a message in a page-level toast region (replaces alert()).
         */
        notify: function(message, type) {
            let $region = $('#erp7sync-toast-region');
            if (!$region.length) {
                $region = $('<div>', { id: 'erp7sync-toast-region' });
                $('.wrap').first().prepend($region);
            }
            this.showMessage($region, message, type || 'info');
            $region.get(0).scrollIntoView({ block: 'nearest' });
        },

        /**
         * Bind connection test button
         */
        bindConnectionTest: function() {
            const self = this;
            
            $('#test-connection-btn, #header-test-connection, #erp7sync-health-test-connection').on('click', function(e) {
                e.preventDefault();
                
                const $button = $(this);
                const $result = $('#connection-test-result');
                const originalHtml = $button.html();

                // The Health tab has no credentials form to read. Omitting
                // `settings` makes the handler test the SAVED credentials, which
                // is what that button means, and avoids re-persisting them.
                const useSaved = $button.data('use-saved') == 1;
                
                // Read form values
                const formData = {
                    api_url: $('#erp7sync_api_url').val() || '',
                    odoo_url: $('#erp7sync_odoo_url').val() || '',
                    database: $('#erp7sync_database').val() || '',
                    username: $('#erp7sync_username').val() || '',
                    password: $('#erp7sync_password').val() || '',
                };
                
                // Validate. A blank password is OK when one is already saved (server
                // falls back to it). Username is optional here: Odoo 19+ works with
                // an API key only, and the version is auto-detected server-side —
                // 16-18 sites missing a username get a clear error from the service.
                const hasSavedPassword = $('#erp7sync_password').data('saved') == 1;
                if (!useSaved && (!formData.api_url || !formData.odoo_url || !formData.database || (!formData.password && !hasSavedPassword))) {
                    self.showMessage($result, erp7sync_ajax.strings.error + ' ' + erp7sync_ajax.strings.fill_required, 'error');
                    return;
                }
                
                self.showLoading($button, erp7sync_ajax.strings.connection_testing);
                $result.empty().hide();
                
                $.ajax({
                    url: erp7sync_ajax.ajax_url,
                    type: 'POST',
                    data: useSaved
                        ? {
                            action: 'erp7sync_test_connection',
                            nonce: erp7sync_ajax.nonce
                        }
                        : {
                            action: 'erp7sync_test_connection',
                            nonce: erp7sync_ajax.nonce,
                            settings: formData
                        },
                    success: function(response) {
                        self.hideLoading($button, originalHtml);

                        if (response.success) {
                            self.showMessage($result, response.data.message || erp7sync_ajax.strings.connection_success, 'success');
                            // Update the page in place (no reload): unlock nav tabs,
                            // flip the connection panel/badge, show the Odoo version.
                            self.applyConnectionState(true, response.data);
                            // The Health overview's banner and stat cards are
                            // rendered server-side, so re-read them once the
                            // result has been on screen long enough to notice.
                            if (useSaved) {
                                setTimeout(function() { window.location.reload(); }, 1200);
                            }
                        } else {
                            self.applyConnectionState(false, response.data || {});
                            let errorMessage = response.data.message || erp7sync_ajax.strings.connection_failed;

                            if (response.data.message && response.data.message.includes('401')) {
                                errorMessage = erp7sync_ajax.strings.auth_failed;
                            } else if (response.data.message && response.data.message.includes('404')) {
                                errorMessage = erp7sync_ajax.strings.endpoint_not_found;
                            } else if (response.data.message && response.data.message.includes('connection')) {
                                errorMessage = erp7sync_ajax.strings.cannot_connect;
                            } else if (response.data.message && response.data.message.includes('database')) {
                                errorMessage = erp7sync_ajax.strings.db_connection_failed;
                            }

                            self.showMessage($result, errorMessage, 'error');
                        }
                    },
                    error: function(xhr, status, error) {
                        self.hideLoading($button, originalHtml);

                        let errorMessage = erp7sync_ajax.strings.error + ' ' + error;

                        // Provide specific error messages based on HTTP status
                        if (xhr.status === 0) {
                            errorMessage = erp7sync_ajax.strings.cannot_connect;
                        } else if (xhr.status === 401) {
                            errorMessage = erp7sync_ajax.strings.auth_failed;
                        } else if (xhr.status === 404) {
                            errorMessage = erp7sync_ajax.strings.endpoint_not_found;
                        } else if (xhr.status >= 500) {
                            errorMessage = erp7sync_ajax.strings.server_error;
                        }

                        self.showMessage($result, errorMessage, 'error');
                    }
                });
            });
        },

        /**
         * Reflect a connection test result across the page without a reload:
         * nav tabs, connection panel pill, header badge, Odoo version chip.
         *
         * @param {boolean} connected Whether the test succeeded.
         * @param {Object}  data      AJAX response data (status_text, odoo_version, last_test).
         */
        applyConnectionState: function(connected, data) {
            data = data || {};

            // 1. Nav tabs: a successful connection unlocks the gated tabs.
            if (connected) {
                $('.nav-tab-disabled').removeClass('nav-tab-disabled');
            }

            // 2. Connection panel status pill.
            const $pill = $('.erp7sync-connection-panel__status');
            if ($pill.length) {
                $pill.removeClass('is-connected is-failed is-pending')
                    .addClass(connected ? 'is-connected' : 'is-failed');
                $pill.find('.dashicons')
                    .attr('class', 'dashicons dashicons-' + (connected ? 'yes-alt' : 'warning'));
                if (data.status_text) {
                    // Replace the pill's text node while keeping the icon span.
                    $pill.contents().filter(function() { return this.nodeType === 3; }).remove();
                    $pill.append(document.createTextNode(' ' + data.status_text));
                }
            }

            // 3. "Last tested" meta.
            if (data.last_test) {
                const $lastTest = $('#erp7sync-panel-last-test');
                if ($lastTest.length) {
                    $lastTest.text(data.last_test);
                } else if ($pill.length) {
                    $('<span class="erp7sync-connection-panel__meta" id="erp7sync-panel-last-test"></span>')
                        .text(data.last_test)
                        .insertAfter($pill);
                }
            }

            // 4. Odoo version chip in the panel.
            if (connected && data.odoo_version) {
                const $chip = $('#erp7sync-panel-odoo-version');
                if ($chip.length) {
                    $chip.find('.erp7sync-connection-panel__version-text').text(erp7sync_ajax.strings.odoo_version.replace('%s', data.odoo_version));
                    $chip.show();
                }
            }

            // 5. Global header badge (same DOM writes as erp7sync-settings-connection.js).
            const badge = document.querySelector('.wc-odoo-connection-badge');
            if (badge) {
                const style = connected
                    ? 'background: #d4edda; color: #155724; border: 1px solid #c3e6cb;'
                    : 'background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;';
                badge.setAttribute('style', 'display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 4px; font-size: 13px; font-weight: 500; ' + style);
                const icon = badge.querySelector('.wc-odoo-connection-badge-icon');
                if (icon) {
                    icon.className = 'wc-odoo-connection-badge-icon dashicons dashicons-' + (connected ? 'yes-alt' : 'warning');
                }
                const text = badge.querySelector('.wc-odoo-connection-badge-text');
                if (text && data.status_text) {
                    text.textContent = data.status_text;
                }
            }
        },

        /**
         * Bind sync buttons
         */
        bindSyncButtons: function() {
            const self = this;
            // Sync Orders
            $('#sync-recent-orders, #header-sync-orders').on('click', function(e) {
                e.preventDefault();
                if (self.validateConnection()) {
                    self.performSync($(this), 'erp7sync_sync_orders', erp7sync_ajax.strings.loading);
                }
            });

            // Manual Order Export
            $('#manual-export-orders').on('click', function(e) {
                e.preventDefault();
                self.performSync($(this), 'erp7sync_export_orders', erp7sync_ajax.strings.exporting_orders);
            });
        },

        /**
         * Perform sync operation
         */
        performSync: function($button, action, loadingText) {
            const self = this;
            const originalHtml = $button.html();
            const $progress = $('#sync-progress, #header-sync-progress').first();
            
            self.showLoading($button, loadingText);
            $progress.empty().hide();
            
            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: action,
                    nonce: erp7sync_ajax.nonce
                },
                success: function(response) {
                    self.hideLoading($button, originalHtml);

                    if (response.success) {
                        self.showMessage($progress, response.data.message || erp7sync_ajax.strings.sync_completed, 'success');
                    } else {
                        // Free-plan quota: the upgrade modal is the primary message.
                        if (response.data && response.data.code === 'quota_exceeded' && typeof window.erp7syncShowLimitModal === 'function') {
                            const quotaBuckets = {
                                erp7sync_export_orders: 'orders',
                                erp7sync_sync_orders: 'orders',
                                erp7sync_export_customers: 'customers',
                                erp7sync_sync_customers: 'customers',
                                erp7sync_sync_products: 'products'
                            };
                            window.erp7syncShowLimitModal(quotaBuckets[action] || 'orders');
                        }

                        // Provide more helpful error messages based on response
                        let errorMessage = response.data.message || erp7sync_ajax.strings.sync_failed;

                        if (response.data.message && response.data.message.includes('401')) {
                            errorMessage = erp7sync_ajax.strings.err_auth_odoo;
                        } else if (response.data.message && response.data.message.includes('connection')) {
                            errorMessage = erp7sync_ajax.strings.err_connection_odoo;
                        } else if (response.data.message && response.data.message.includes('timeout')) {
                            errorMessage = erp7sync_ajax.strings.err_timeout;
                        }

                        self.showMessage($progress, errorMessage, 'error');
                    }
                },
                error: function(xhr, status, error) {
                    self.hideLoading($button, originalHtml);

                    let errorMessage = erp7sync_ajax.strings.error + ' ' + error;

                    // Provide more specific error messages based on HTTP status
                    if (xhr.status === 401) {
                        errorMessage = erp7sync_ajax.strings.err_auth_api;
                    } else if (xhr.status === 403) {
                        errorMessage = erp7sync_ajax.strings.err_forbidden;
                    } else if (xhr.status === 404) {
                        errorMessage = erp7sync_ajax.strings.err_not_found;
                    } else if (xhr.status === 500) {
                        errorMessage = erp7sync_ajax.strings.err_server_odoo;
                    } else if (xhr.status === 0) {
                        errorMessage = erp7sync_ajax.strings.err_connection;
                    }

                    self.showMessage($progress, errorMessage, 'error');
                }
            });
        },

        /**
         * Bind cache management buttons
         */
        bindCacheManagement: function() {
            const self = this;
            
            // Refresh all cache
            $('#refresh-all-cache-btn, #config-refresh-cache').on('click', function(e) {
                e.preventDefault();
                self.refreshCache($(this), null);
            });
            
            // Clear all cache
            $('#clear-all-cache-btn').on('click', function(e) {
                e.preventDefault();
                
                if (!confirm(erp7sync_ajax.strings.confirm_clear_cache)) {
                    return;
                }
                
                self.clearCache($(this), null);
            });
            
            // Individual cache actions (delegated events)
            $(document).on('click', '.refresh-cache-btn', function(e) {
                e.preventDefault();
                const type = $(this).data('type');
                self.refreshCache($(this), type);
            });
            
            $(document).on('click', '.clear-cache-btn', function(e) {
                e.preventDefault();
                const type = $(this).data('type');
                self.clearCache($(this), type);
            });
        },

        /**
         * Refresh cache
         */
        refreshCache: function($button, type) {
            const self = this;
            const originalHtml = $button.html();
            const $result = $('#cache-action-result, #config-cache-progress').first();
            
            self.showLoading($button, '<span class="dashicons dashicons-update"></span> ' + erp7sync_ajax.strings.loading);
            $result.empty().hide();
            
            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_refresh_cache',
                    nonce: erp7sync_ajax.nonce,
                    type: type
                },
                success: function(response) {
                    self.hideLoading($button, originalHtml);
                    
                    if (response.success) {
                        self.showMessage($result, response.data.message, 'success');
                        // Reload cache status
                        setTimeout(function() {
                            self.loadCacheStatus();
                        }, 1000);
                    } else {
                        self.showMessage($result, response.data.message, 'error');
                    }
                },
                error: function(xhr, status, error) {
                    self.hideLoading($button, originalHtml);
                    self.showMessage($result, erp7sync_ajax.strings.error + ' ' + error, 'error');
                }
            });
        },

        /**
         * Clear cache
         */
        clearCache: function($button, type) {
            const self = this;
            const originalHtml = $button.html();
            const $result = $('#cache-action-result').first();
            
            self.showLoading($button, '<span class="dashicons dashicons-trash"></span> ' + erp7sync_ajax.strings.loading);
            $result.empty().hide();
            
            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_clear_cache',
                    nonce: erp7sync_ajax.nonce,
                    type: type
                },
                success: function(response) {
                    self.hideLoading($button, originalHtml);
                    
                    if (response.success) {
                        self.showMessage($result, response.data.message, 'success');
                        // Reload cache status
                        setTimeout(function() {
                            self.loadCacheStatus();
                        }, 1000);
                    } else {
                        self.showMessage($result, response.data.message, 'error');
                    }
                },
                error: function(xhr, status, error) {
                    self.hideLoading($button, originalHtml);
                    self.showMessage($result, erp7sync_ajax.strings.error + ' ' + error, 'error');
                }
            });
        },

        /**
         * Load cache status
         */
        loadCacheStatus: function() {
            const self = this;
            const $tbody = $('#cache-status-tbody');
            if ($tbody.length === 0) {
                return;
            }
            
            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_get_cache_status',
                    nonce: erp7sync_ajax.nonce
                },
                success: function(response) {
                    if (response.success && response.data.status) {
                        $tbody.empty();
                        
                        const status = response.data.status;
                        $.each(status, function(type, info) {
                            const strings = erp7sync_ajax.strings;
                            const statusBadge = info.exists ?
                                '<span class="cache-status-badge cached">' + self.escapeHtml(strings.cache_cached) + '</span>' :
                                '<span class="cache-status-badge empty">' + self.escapeHtml(strings.cache_empty) + '</span>';

                            const expiresIn = info.expires_in > 0 ?
                                strings.cache_hours_minutes
                                    .replace('%1$d', Math.floor(info.expires_in / 3600))
                                    .replace('%2$d', Math.floor((info.expires_in % 3600) / 60)) :
                                strings.cache_expired;

                            const typeLabel = info.label || type.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
                            const row = `<tr>
                                <td>${self.escapeHtml(typeLabel)}</td>
                                <td>${statusBadge}</td>
                                <td>${info.count}</td>
                                <td>${expiresIn}</td>
                                <td>
                                    <button type="button" class="button button-small refresh-cache-btn" data-type="${type}">
                                        <span class="dashicons dashicons-update"></span> ${self.escapeHtml(strings.refresh)}
                                    </button>
                                    <button type="button" class="button button-small clear-cache-btn" data-type="${type}">
                                        <span class="dashicons dashicons-trash"></span> ${self.escapeHtml(strings.clear)}
                                    </button>
                                </td>
                            </tr>`;
                            
                            $tbody.append(row);
                        });
                    }
                },
                error: function() {
                    $tbody.html('<tr><td colspan="5" style="text-align: center;"></td></tr>').find('td').text(erp7sync_ajax.strings.cache_status_failed);
                }
            });
        },

        /**
         * Bind log management
         */
        bindLogManagement: function() {
            const self = this;
            
            // Download logs
            $('#download-logs-btn').on('click', function(e) {
                e.preventDefault();
                
                const $button = $(this);
                const originalHtml = $button.html();
                
                self.showLoading($button, '<span class="dashicons dashicons-download"></span> Downloading...');
                
                $.ajax({
                    url: erp7sync_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'erp7sync_download_logs',
                        nonce: erp7sync_ajax.nonce
                    },
                    success: function(response) {
                        self.hideLoading($button, originalHtml);
                        
                        if (response.success) {
                            // Create download link and trigger download
                            const content = atob(response.data.content);
                            const blob = new Blob([content], { type: 'text/csv' });
                            const url = window.URL.createObjectURL(blob);
                            const a = document.createElement('a');
                            a.href = url;
                            a.download = response.data.filename;
                            document.body.appendChild(a);
                            a.click();
                            window.URL.revokeObjectURL(url);
                            document.body.removeChild(a);
                        } else {
                            self.notify(response.data.message || erp7sync_ajax.strings.download_logs_failed, 'error');
                        }
                    },
                    error: function(xhr, status, error) {
                        self.hideLoading($button, originalHtml);
                        self.notify(erp7sync_ajax.strings.download_logs_error + ' ' + error, 'error');
                    }
                });
            });
            
            // Clear logs — button is now a nonce link (server-side clear). Keep handler as no-op safety.
            $('#clear-logs-btn').on('click', function(e) {
                // Allow normal navigation after confirm (confirm is on the anchor onclick).
                if ($(this).is('a[href]')) {
                    return;
                }
                e.preventDefault();
                
                if (!confirm(erp7sync_ajax.strings.confirm_clear_logs)) {
                    return;
                }

                const $button = $(this);
                const originalHtml = $button.html();

                self.showLoading($button, '<span class="dashicons dashicons-trash" aria-hidden="true"></span> ' + erp7sync_ajax.strings.clearing);
                
                $.ajax({
                    url: erp7sync_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'erp7sync_clear_logs',
                        nonce: erp7sync_ajax.nonce
                    },
                    success: function(response) {
                        self.hideLoading($button, originalHtml);
                        
                        if (response.success) {
                            self.notify(response.data.message, 'success');
                            // Reload page to show empty logs
                            setTimeout(function() {
                                location.reload();
                            }, 1000);
                        } else {
                            self.notify((response.data && response.data.message) || erp7sync_ajax.strings.clear_logs_failed, 'error');
                        }
                    },
                    error: function(xhr, status, error) {
                        self.hideLoading($button, originalHtml);
                        self.notify(erp7sync_ajax.strings.clear_logs_error + ' ' + error, 'error');
                    }
                });
            });
            
            // Apply log filter
            $('#erp7sync-logs-per-page').on('change', function() {
                const url = new URL(window.location.href);
                url.searchParams.set('per_page', $(this).val());
                url.searchParams.delete('paged');
                window.location.href = url.toString();
            });

            $('#apply-log-filter-btn').on('click', function(e) {
                e.preventDefault();
                
                const filterType = $('#log-filter-type').val() || '';
                const filterContext = $('#log-filter-context').val() || '';
                
                // Build URL with filter parameters
                const url = new URL(window.location.href);
                
                // Remove existing filter params
                url.searchParams.delete('log_type');
                url.searchParams.delete('log_context');
                url.searchParams.delete('paged'); // Reset to page 1 when filtering
                
                // Add new filter params if selected
                if (filterType) {
                    url.searchParams.set('log_type', filterType);
                }
                if (filterContext) {
                    url.searchParams.set('log_context', filterContext);
                }
                
                // Reload page with filters
                window.location.href = url.toString();
            });
        },

        /**
         * Bind configuration dropdown logic
         */
        /**
         * Field-mapping card: add/remove rows, refresh the Odoo field list, and
         * enhance the pickers.
         *
         * Deliberately its own method rather than living in
         * bindConfigurationDropdowns(), which returns early when the page has no
         * select[data-source]. The mapping card sits on Sync defaults and does
         * not own any of those, so sharing that function made every control here
         * depend on an unrelated dropdown happening to be rendered nearby.
         */
        /**
         * Move settings: download this store's, or apply another store's.
         *
         * The file is read in the browser and posted as text, so the server
         * never grows upload handling — the same shape the field mapping
         * editor already posts its rules in.
         */
        bindSettingsTransfer: function () {
            const self = this;
            const $export = $('#erp7sync-transfer-export');
            const $file = $('#erp7sync-transfer-file');

            if (!$export.length && !$file.length) {
                return;
            }

            const esc = function (value) {
                return $('<span>').text(value === null || value === undefined ? '' : String(value)).html();
            };

            $export.on('click', function (e) {
                e.preventDefault();
                const $button = $(this);
                const original = $button.html();
                self.showLoading($button, erp7sync_ajax.strings.transfer_preparing || 'Preparing…');
                $.ajax({
                    url: erp7sync_ajax.ajax_url,
                    type: 'POST',
                    data: { action: 'erp7sync_transfer_export', nonce: erp7sync_ajax.nonce },
                    success: function (response) {
                        self.hideLoading($button, original);
                        if (!response.success) {
                            self.notify((response.data && response.data.message) || '', 'error');
                            return;
                        }
                        // Decoded as TEXT, not with atob(). atob() is
                        // byte-oriented, which never mattered for the ASCII
                        // log CSV beside this — a settings file carries
                        // translated labels and merchant-typed values, and
                        // atob() would mangle every one of them.
                        const binary = window.atob(response.data.content);
                        const bytes = new Uint8Array(binary.length);
                        for (let i = 0; i < binary.length; i++) {
                            bytes[i] = binary.charCodeAt(i);
                        }
                        const text = new TextDecoder('utf-8').decode(bytes);
                        const blob = new Blob([text], { type: 'application/json' });
                        const url = window.URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url;
                        a.download = response.data.filename;
                        document.body.appendChild(a);
                        a.click();
                        window.URL.revokeObjectURL(url);
                        document.body.removeChild(a);
                    },
                    error: function () {
                        self.hideLoading($button, original);
                        self.notify(erp7sync_ajax.strings.transfer_failed || '', 'error');
                    }
                });
            });

            let chosen = '';

            const renderPreview = function (data) {
                const $out = $('#erp7sync-transfer-preview');
                let html = '';

                if (data.no_odoo) {
                    html += '<div class="notice notice-info inline"><p>'
                        + esc(erp7sync_ajax.strings.transfer_no_odoo || '')
                        + '</p></div>';
                } else if (data.different_odoo) {
                    html += '<div class="notice notice-warning inline"><p>'
                        + esc(erp7sync_ajax.strings.transfer_other_odoo || '')
                        + '</p></div>';
                }

                // Shown the way the settings screens are laid out, under the
                // tab each setting lives on. A list of storage keys is not
                // something a merchant can check: they have never seen
                // product_import_frequency, only "Sync Frequency" on Products.
                const show = function (value) {
                    if (value === '' || value === null || value === undefined) {
                        return erp7sync_ajax.strings.transfer_empty || '—';
                    }
                    if (typeof value === 'object') {
                        return JSON.stringify(value);
                    }
                    return String(value);
                };

                const changes = data.changes || [];
                if (!changes.length) {
                    html += '<p>' + esc(erp7sync_ajax.strings.transfer_nothing || '') + '</p>';
                } else {
                    // One setting, not one settings.
                    const changeWord = changes.length === 1
                        ? (erp7sync_ajax.strings.transfer_will_change_one || '')
                        : (erp7sync_ajax.strings.transfer_will_change || '');
                    html += '<p><strong>' + esc(changes.length) + '</strong> ' + esc(changeWord) + '</p>';

                    const groups = {};
                    const order = [];
                    changes.forEach(function (row) {
                        const where = [row.tab, row.subtab].filter(Boolean).join(' → ');
                        if (!groups[where]) {
                            groups[where] = [];
                            order.push(where);
                        }
                        groups[where].push(row);
                    });

                    order.forEach(function (where) {
                        if (where) {
                            html += '<h4 class="erp7sync-transfer-group">' + esc(where) + '</h4>';
                        }
                        html += '<table class="widefat striped"><tbody>';
                        groups[where].forEach(function (row) {
                            html += '<tr><td>' + esc(row.label || row.key)
                                + '<div class="muted erp7sync-transfer-key">' + esc(row.key) + '</div></td>'
                                + '<td class="muted">' + esc(show(row.from)) + ' &rarr; </td>'
                                + '<td><strong>' + esc(show(row.to)) + '</strong></td></tr>';
                        });
                        html += '</tbody></table>';
                    });
                }

                const skipped = data.skipped || [];
                if (skipped.length) {
                    html += '<p><strong>' + esc(erp7sync_ajax.strings.transfer_skipped || '') + '</strong></p><ul>';
                    skipped.forEach(function (row) {
                        // Named the way the screen names it: this is the one
                        // the merchant has to go and set by hand.
                        html += '<li><strong>' + esc(row.label || row.key) + '</strong>'
                            + (row.tab ? ' <span class="muted">(' + esc([row.tab, row.subtab].filter(Boolean).join(' → ')) + ')</span>' : '')
                            + ' — ' + esc(row.reason) + '</li>';
                    });
                    html += '</ul>';
                }

                const ignored = data.ignored || [];
                if (ignored.length) {
                    html += '<p class="description">' + esc(erp7sync_ajax.strings.transfer_ignored || '')
                        + ' ' + esc(ignored.map(function (row) { return row.label || row.key; }).join(', ')) + '</p>';
                }

                $out.html(html);
                $('#erp7sync-transfer-actions').toggle(changes.length > 0);
            };

            // Choosing a file is not instant. The file is read, then the
            // preview checks every Odoo record it names — filling any
            // catalogue this store has not loaded yet, which on a newly
            // connected store is several requests to Odoo. Without this the
            // page looks like it ignored the file.
            const busy = function (message) {
                $('#erp7sync-transfer-preview').html(
                    '<p class="erp7sync-transfer-busy"><span class="spinner is-active"></span>'
                    + esc(message) + '</p>'
                );
            };

            $file.on('change', function () {
                const file = this.files && this.files[0];
                const $picker = $(this);
                $('#erp7sync-transfer-result').empty();
                $('#erp7sync-transfer-actions').hide();
                if (!file) {
                    $('#erp7sync-transfer-preview').empty();
                    return;
                }
                busy(erp7sync_ajax.strings.transfer_reading || '');
                // Closed while the check runs: choosing a second file now
                // would leave two previews racing, and the slower would win.
                $picker.prop('disabled', true);
                const done = function () { $picker.prop('disabled', false); };

                const reader = new FileReader();
                reader.onerror = function () {
                    done();
                    $('#erp7sync-transfer-preview').html(
                        '<div class="notice notice-error inline"><p>'
                        + esc(erp7sync_ajax.strings.transfer_unreadable || '') + '</p></div>'
                    );
                };
                reader.onload = function () {
                    chosen = String(reader.result || '');
                    busy(erp7sync_ajax.strings.transfer_checking || '');
                    $.ajax({
                        url: erp7sync_ajax.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'erp7sync_transfer_preview',
                            nonce: erp7sync_ajax.nonce,
                            file: chosen
                        },
                        success: function (response) {
                            done();
                            if (!response.success) {
                                chosen = '';
                                $('#erp7sync-transfer-actions').hide();
                                $('#erp7sync-transfer-preview').html(
                                    '<div class="notice notice-error inline"><p>'
                                    + esc((response.data && response.data.message) || '') + '</p></div>'
                                );
                                return;
                            }
                            renderPreview(response.data);
                        },
                        error: function () {
                            done();
                            $('#erp7sync-transfer-preview').empty();
                            self.notify(erp7sync_ajax.strings.transfer_failed || '', 'error');
                        }
                    });
                };
                reader.readAsText(file);
            });

            $('#erp7sync-transfer-apply').on('click', function (e) {
                e.preventDefault();
                if (!chosen) {
                    return;
                }
                const $button = $(this);
                const original = $button.html();
                self.showLoading($button, erp7sync_ajax.strings.transfer_applying || '');
                $.ajax({
                    url: erp7sync_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'erp7sync_transfer_apply',
                        nonce: erp7sync_ajax.nonce,
                        file: chosen
                    },
                    success: function (response) {
                        self.hideLoading($button, original);
                        if (!response.success) {
                            self.notify((response.data && response.data.message) || '', 'error');
                            return;
                        }
                        $('#erp7sync-transfer-actions').hide();
                        $('#erp7sync-transfer-preview').empty();
                        $('#erp7sync-transfer-result').html(
                            '<div class="notice notice-success inline"><p>'
                            + esc(response.data.message || '') + '</p></div>'
                        );
                    },
                    error: function () {
                        self.hideLoading($button, original);
                        self.notify(erp7sync_ajax.strings.transfer_failed || '', 'error');
                    }
                });
            });
        },

        bindFieldMapping: function () {
            const self = this;
            const $cards = $('.erp7sync-field-map-card');

            if (!$cards.length) {
                return;
            }

            $cards.each(function () {
                self.initOdooFieldSelects($(this));
            });

            // The switch decides both what is shown and what the sync applies;
            // the server is the authority on the latter, this only keeps the
            // card from displaying a table the merchant has turned off.
            $(document).on('change', '.erp7sync-field-map-card input[name="erp7sync_field_map_enabled"]', function () {
                var $card = $(this).closest('.erp7sync-field-map-card');
                var on = $(this).is(':checked');

                $card.find('.erp7sync-field-map__body').prop('hidden', !on);

                // Rendered off, the card has no Odoo list to offer. Fetch one the
                // first time it is switched on rather than making the merchant
                // save and reload to see any fields.
                if (on && !$card.find('select.erp7sync-map-odoo').length && !$card.data('erp7syncFetched')) {
                    $card.data('erp7syncFetched', true);
                    self.refreshOdooFields($card);
                }
            });

            // "Fixed value" changes what the key column means and constrains the
            // direction, so reflect both the moment the source changes rather
            // than leaving a row that reads as something it is not.
            $(document).on('change', '.erp7sync-map-source, select.erp7sync-map-odoo', function () {
                self.applyMapSourceMode($(this).closest('.erp7sync-field-map__row'));
            });
            $cards.find('.erp7sync-field-map__row').each(function () {
                self.applyMapSourceMode($(this));
            });

            $(document).on('click', '.erp7sync-field-map-add', function () {
                var $card = $(this).closest('.erp7sync-field-map-card');
                var $body = $card.find('.erp7sync-field-map');
                var $last = $body.find('.erp7sync-field-map__row').last();
                if (!$last.length) { return; }

                // selectWoo replaces the <select> with its own markup, and a
                // clone of that is inert. Tear it down to a plain <select>,
                // clone that, then re-enhance both rows.
                self.destroyOdooFieldSelects($last);
                var $clone = $last.clone();
                var nextIndex = Date.now();
                $clone.find('select, input').each(function () {
                    var name = $(this).attr('name');
                    if (name) { $(this).attr('name', name.replace(/\[\d+\]/, '[' + nextIndex + ']')); }
                    // A cloned row must start empty, or "Add mapping" silently
                    // duplicates the row above it.
                    if (this.tagName === 'INPUT') { $(this).val(''); }
                    else { this.selectedIndex = 0; }
                });
                $body.append($clone);
                self.applyMapSourceMode($clone);
                self.initOdooFieldSelects($card);
                $clone.find('select, input').first().trigger('focus');
            });

            $(document).on('click', '.erp7sync-map-remove', function () {
                var $card = $(this).closest('.erp7sync-field-map-card');
                var $body = $card.find('.erp7sync-field-map');
                var $row = $(this).closest('.erp7sync-field-map__row');
                if ($body.find('.erp7sync-field-map__row').length > 1) {
                    self.destroyOdooFieldSelects($row);
                    $row.remove();
                } else {
                    // Never remove the last row: emptying it is how a mapping is
                    // cleared, and a table with no rows cannot be added to.
                    $row.find('input').val('');
                    $row.find('select').each(function () { this.selectedIndex = 0; });
                    // selectWoo mirrors the <select> into its own markup, so it
                    // has to be told the value changed.
                    $row.find('select.erp7sync-map-odoo').trigger('change');
                }
            });

            $(document).on('click', '.erp7sync-refresh-odoo-fields', function (e) {
                e.preventDefault();
                self.refreshOdooFields($(this).closest('.erp7sync-field-map-card'), $(this));
            });
        },

        /**
         * Puts one mapping row into the mode its source column implies.
         *
         * A fixed row carries a literal rather than a meta key, and can only
         * travel outward — the server enforces both, this keeps the row from
         * displaying choices that would be silently overridden on save.
         */
        applyMapSourceMode: function ($row) {
            var $source = $row.find('.erp7sync-map-source');
            if (!$source.length) {
                return;
            }

            var fixed = $source.val() === 'fixed';
            var $key = $row.find('input[name*="[wc]"]');
            var $dir = $row.find('.erp7sync-map-direction');

            $key.attr('placeholder', fixed
                ? ($key.data('fixed-placeholder') || '')
                : ($key.data('key-placeholder') || ''));

            // Odoo discards a write to a non-stored field, so a row pointed at
            // one can only travel inward — the mirror of the fixed-value rule.
            var $chosen = $row.find('select.erp7sync-map-odoo option:selected');
            var importOnly = !fixed && $chosen.length > 0 && $chosen.attr('data-writable') === '0';

            $dir.find('option').each(function () {
                if (fixed) {
                    this.disabled = this.value !== 'export';
                } else if (importOnly) {
                    this.disabled = this.value !== 'import';
                } else {
                    this.disabled = false;
                }
            });
            if (fixed) {
                $dir.val('export');
            } else if (importOnly) {
                $dir.val('import');
            }
        },

        /**
         * Re-reads one card's Odoo field list and rebuilds its pickers.
         */
        refreshOdooFields: function ($card, $button) {
            const self = this;
            $button = $button && $button.length ? $button : $card.find('.erp7sync-refresh-odoo-fields');
            var $status = $card.find('.erp7sync-odoo-fields-status');

            if ($button.prop('disabled')) {
                return;
            }
            $button.prop('disabled', true);
            $status.text(erp7sync_ajax.strings.loading);

            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_refresh_odoo_fields',
                    nonce: erp7sync_ajax.nonce,
                    model: $button.data('model') || ''
                },
                success: function (response) {
                    if (!response || !response.success || !response.data || !response.data.fields) {
                        var msg = (response && response.data && response.data.message)
                            ? response.data.message
                            : erp7sync_ajax.strings.error;
                        $status.text(msg);
                        return;
                    }
                    self.applyOdooFieldList($card, response.data.fields, response.data.groups);
                    $status.text(response.data.message || '');
                },
                error: function () {
                    $status.text(erp7sync_ajax.strings.error);
                },
                complete: function () {
                    $button.prop('disabled', false);
                }
            });
        },

        bindConfigurationDropdowns: function() {
            const self = this;
            const $selects = $('select[data-source]');

            if ($selects.length === 0) {
                return;
            }

            $selects.each(function() {
                const $select = $(this);
                if ($select.is('#erp7sync_fiscal_position') && !self.isFiscalPositionsEnabled()) {
                    return true;
                }
                
                // Initialize placeholder text if not already set
                if (!$select.data('placeholder-text')) {
                    const firstOption = $select.find('option').first();
                    if (firstOption.length && firstOption.val() === '') {
                        $select.data('placeholder-text', firstOption.text());
                    }
                }
                
                // Check if already preloaded from server
                if (String($select.data('preloaded')) === 'true') {
                    // Still check cache to avoid unnecessary reloads
                    const source = $select.data('source');
                    const requiresCompany = String($select.data('company-filter')) === 'true';
                    const companyId = self.getSelectedCompany();
                    const accountType = $select.data('account-type') || '';
                    const taxUsage = $select.data('tax-usage') || '';
                    const journalType = $select.data('journal-type') || '';
                    const cacheKey = self.buildCacheKey(source, {
                        companyId: requiresCompany ? companyId : '',
                        accountType: accountType,
                        taxUsage: taxUsage,
                        journalType: journalType
                    });
                    
                    // If we have cached data, use it instead of reloading
                    if (cacheKey && self.metadataCache[cacheKey]) {
                        // Only populate if select is empty or only has placeholder
                        const options = $select.find('option');
                        if (options.length <= 1 || (options.length === 1 && options.first().val() === '')) {
                            self.populateSelect($select, self.metadataCache[cacheKey]);
                        }
                    }
                    return true;
                }
                
                // Check if select already has options loaded (more than just placeholder)
                const options = $select.find('option');
                const hasOptions = options.length > 1 || (options.length === 1 && options.first().val() !== '');
                
                // Only load if select is empty or only has placeholder
                if (!hasOptions) {
                    self.loadSelectOptions($select);
                }
            });

            $selects.on('change', function() {
                const $select = $(this);
                const newValue = $select.val();
                $select.data('current-value', newValue);
                // Also update the option group if this is the company selector
                if ($select.is('#erp7sync_company')) {
                    // Trigger reload of dependent dropdowns
                    const selectors = [
                        '#erp7sync_invoice_journal',
                        '#erp7sync_fiscal_position',
                        '#erp7sync_default_tax',
                        '#erp7sync_shipping_tax',
                    ];
                    selectors.forEach(function(selector) {
                        const $target = $(selector);
                        if ($target.length) {
                            if ($target.is('#erp7sync_fiscal_position') && !self.isFiscalPositionsEnabled()) {
                                return;
                            }
                            // Clear current value temporarily to force reload
                            $target.data('current-value', $target.val());
                            self.loadSelectOptions($target, true);
                        }
                    });
                }
            });

            $('#refresh-invoice-journals-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_invoice_journal'), true, true);
            });

            $('#refresh-odoo-lang-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_odoo_lang'), true, true);
            });

            $('#refresh-company-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_company'), true, true);
            });

            $('#refresh-warehouse-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_warehouse'), true, true);
            });

            $('#refresh-price-list-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_price_list'), true, true);
            });

            // ---- Prices by customer group ----------------------------------
            // Five pairs fit, but most stores use one or two, and ten dropdowns
            // in a column read as noise on a phone. Show the pairs in use and one
            // empty pair; the rest wait behind "Add another group". Without this
            // script every pair simply stays on screen.
            const $gpPairs = $('#erp7sync-group-prices-row tr[data-erp7sync-gp-empty]');
            const $gpAdd = $('#erp7sync-group-prices-add');
            let gpShownEmpty = false;
            $gpPairs.each(function() {
                if ($(this).attr('data-erp7sync-gp-empty') !== '1') {
                    return;
                }
                if (gpShownEmpty) {
                    $(this).addClass('erp7sync-gp-folded').hide();
                } else {
                    gpShownEmpty = true;
                }
            });
            const gpUpdateAdd = function() {
                $gpAdd.prop('hidden', $gpPairs.filter('.erp7sync-gp-folded').length === 0);
            };
            gpUpdateAdd();
            $gpAdd.on('click', function(e) {
                e.preventDefault();
                $gpPairs.filter('.erp7sync-gp-folded').first().removeClass('erp7sync-gp-folded').show().find('select').first().trigger('focus');
                gpUpdateAdd();
            });

            // Labels for the price list dropdowns, told apart when names repeat:
            // Odoo makes a "Default" list in every company. The same rule as
            // erp7sync_price_list_labels() in group-prices.php, which draws the
            // page; keep the two alike.
            const priceListLabels = function(items, $btn) {
                const many2oneName = function(value) {
                    if (value && typeof value === 'object') {
                        if (value.name) { return String(value.name); }
                        if (Array.isArray(value) && value.length > 1) { return String(value[1]); }
                    }
                    return '';
                };
                const lists = [];
                const nameCount = {};
                const detailCount = {};
                (items || []).forEach(function(item) {
                    const id = parseInt(item && item.id, 10);
                    if (!id) {
                        return;
                    }
                    let name = String((item && item.name) || '').trim();
                    if (!name) {
                        name = String($btn.data('unnamed') || '#%d').replace('%d', id);
                    }
                    const details = [many2oneName(item.company) || String($btn.data('all-companies') || '')];
                    const currency = many2oneName(item.currency);
                    if (currency) {
                        details.push(currency);
                    }
                    const detail = name + ' — ' + details.join(', ');
                    lists.push({ id: String(id), name: name, detail: detail });
                    nameCount[name] = (nameCount[name] || 0) + 1;
                    detailCount[detail] = (detailCount[detail] || 0) + 1;
                });
                const labels = {};
                lists.forEach(function(list) {
                    if (nameCount[list.name] === 1) {
                        labels[list.id] = list.name;
                    } else if (detailCount[list.detail] === 1) {
                        labels[list.id] = list.detail;
                    } else {
                        labels[list.id] = list.detail + ' (#' + list.id + ')';
                    }
                });
                return labels;
            };

            // The price lists come from a cache refreshed daily, so a list made
            // in Odoo today is missing. Refresh it here and rebuild each list
            // dropdown in place, keeping what is chosen and anything unsaved.
            $('#erp7sync-group-prices-refresh').on('click', function(e) {
                e.preventDefault();
                const $btn = $(this);
                const $status = $('#erp7sync-group-prices-refresh-status');
                const label = $btn.text();
                $btn.prop('disabled', true).text($btn.data('loading'));
                $.post(erp7sync_ajax.ajax_url, {
                    action: 'erp7sync_get_price_lists',
                    nonce: erp7sync_ajax.nonce,
                    force_refresh: '1',
                    company_id: String($btn.data('company') || '')
                }).done(function(response) {
                    if (!response || !response.success) {
                        $status.text($btn.data('error'));
                        return;
                    }
                    const items = self.extractItemsFromResponse(response);
                    const labels = priceListLabels(items, $btn);
                    $('#erp7sync-group-prices-row select[id$="_pricelist"]').each(function() {
                        const $select = $(this);
                        const current = String($select.val() || '');
                        const $placeholder = $select.find('option[value=""]').first().clone();
                        let found = false;
                        $select.empty().append($placeholder);
                        items.forEach(function(item) {
                            const id = String(item && item.id ? item.id : '');
                            if (!id) {
                                return;
                            }
                            const $option = $('<option>').val(id).text(labels[id] || id);
                            if (id === current) {
                                $option.prop('selected', true);
                                found = true;
                            }
                            $select.append($option);
                        });
                        if (current && !found) {
                            $select.append($('<option>').val(current).text(String($btn.data('missing')).replace('%d', current)).prop('selected', true));
                        }
                    });
                    if (items.length) {
                        $('#erp7sync-group-prices-none').remove();
                    }
                    $status.text($btn.data('done'));
                }).fail(function() {
                    $status.text($btn.data('error'));
                }).always(function() {
                    $btn.prop('disabled', false).text(label);
                });
            });

            // ---- Custom field mapping: add / remove rows ------------------
            // Row indexes only group each row's inputs; the save handler drops
            // blanks and renumbers, so gaps from removed rows are harmless.
            $('#refresh-fiscal-positions-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_fiscal_position'), true, true);
            });

            $('#refresh-taxes-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_default_tax'), true, true);
            });

            $('#refresh-shipping-taxes-btn').on('click', function(e) {
                e.preventDefault();
                self.loadSelectOptions($('#erp7sync_shipping_tax'), true, true);
            });

            $('#erp7sync_company').on('change', function() {
                const selectors = [
                    '#erp7sync_warehouse',
                    '#erp7sync_price_list',
                    '#erp7sync_invoice_journal',
                    '#erp7sync_fiscal_position',
                    '#erp7sync_default_tax',
                    '#erp7sync_shipping_tax',
                ];

                selectors.forEach(function(selector) {
                    const $target = $(selector);
                    if ($target.length) {
                        if ($target.is('#erp7sync_fiscal_position') && !self.isFiscalPositionsEnabled()) {
                            return;
                        }
                        self.loadSelectOptions($target, true);
                    }
                });
            });
            this.toggleFiscalPosition();
            $('#erp7sync_use_fiscal_positions').on('change', function() {
                self.toggleFiscalPosition();
                if (self.isFiscalPositionsEnabled()) {
                    self.loadSelectOptions($('#erp7sync_fiscal_position'), true, true);
                }
            });
        },

        /**
         * Turns the Odoo field pickers into searchable selectWoo dropdowns.
         *
         * selectWoo is WooCommerce's own select2 fork, already present in
         * wp-admin, so the picker matches every other WooCommerce dropdown and
         * the 90-entry list becomes type-ahead searchable. If WooCommerce is not
         * providing it, this does nothing and the plain <select> remains — a
         * longer list to scroll, but fully functional.
         */
        initOdooFieldSelects: function ($scope) {
            if (!$.fn.selectWoo) {
                return;
            }
            var placeholder = (erp7sync_ajax.strings && erp7sync_ajax.strings.search_odoo_fields) || '';

            ($scope || $('.erp7sync-field-map-card')).find('select.erp7sync-map-odoo').each(function () {
                var $select = $(this);
                if ($select.data('select2')) {
                    return;
                }
                $select.selectWoo({
                    width: '100%',
                    placeholder: $select.data('placeholder') || placeholder,
                    allowClear: false
                });
            });
        },

        /**
         * Returns the pickers in $scope to plain <select> elements.
         */
        destroyOdooFieldSelects: function ($scope) {
            if (!$.fn.selectWoo || !$scope || !$scope.length) {
                return;
            }
            $scope.find('select.erp7sync-map-odoo').each(function () {
                if ($(this).data('select2')) {
                    $(this).selectWoo('destroy');
                }
            });
        },

        /**
         * Rebuilds every Odoo-field picker from a freshly fetched field list.
         *
         * Two shapes have to be handled. Normally each row holds a <select>,
         * and only its options are replaced. But when the page was rendered
         * while Odoo was unreachable the rows hold free-text inputs instead,
         * and those are promoted to selects here — otherwise a successful
         * refresh would report new fields the merchant still could not pick
         * without reloading the page.
         *
         * A value already saved is always kept, even when the new list does not
         * contain it: silently dropping a mapping on refresh would corrupt the
         * configuration rather than describe it.
         */
        applyOdooFieldList: function ($card, fields, groups) {
            // Grouped when Odoo told us which module declares each field; a single
            // unnamed group otherwise, which renders as a plain flat list.
            if (!groups || !Object.keys(groups).length) {
                groups = { '': fields };
            }

            $card = ($card && $card.length) ? $card : $('.erp7sync-field-map-card').first();

            // Tear the widgets down first: replaceWith() on an enhanced select
            // leaves selectWoo's own markup orphaned next to the new one.
            this.destroyOdooFieldSelects($card);

            $card.find('.erp7sync-field-map__row').each(function () {
                var $row = $(this);
                var $select = $row.find('select.erp7sync-map-odoo');
                var $input = $row.find('input[name*="[odoo]"]');
                var fieldName = $select.length ? $select.attr('name') : $input.attr('name');
                var current = $select.length ? ($select.val() || '') : ($input.val() || '');

                if (!fieldName) {
                    return;
                }

                var $fresh = $('<select/>', { name: fieldName, 'class': 'erp7sync-map-odoo' });
                $fresh.append($('<option/>', { value: '', text: '\u2014 select \u2014' }));

                Object.keys(groups).forEach(function (groupName) {
                    var groupFields = groups[groupName] || {};
                    var $target = groupName
                        ? $('<optgroup/>', { label: groupName })
                        : $fresh;

                    Object.keys(groupFields).forEach(function (name) {
                        $target.append($('<option/>', {
                            value: name,
                            text: name + ' \u00b7 ' + groupFields[name]
                        }));
                    });

                    if (groupName) {
                        $fresh.append($target);
                    }
                });

                if (current && !Object.prototype.hasOwnProperty.call(fields, current)) {
                    $fresh.append($('<option/>', { value: current, text: current }));
                }
                $fresh.val(current);

                if ($select.length) {
                    $select.replaceWith($fresh);
                } else {
                    $input.replaceWith($fresh);
                }
            });

            // The old widgets described the old list; rebuild them over the new
            // options so a refreshed picker is searchable straight away.
            this.initOdooFieldSelects($card);
        },

        toggleFiscalPosition: function() {
            const isEnabled = this.isFiscalPositionsEnabled();
            const $select = $('#erp7sync_fiscal_position');
            if (!$select.length) {
                return;
            }
            // Hide the whole row, not just disable the field: a greyed-out
            // "Select Fiscal Position" with a refresh button next to it reads
            // as broken rather than as not-applicable.
            const $row = $('#erp7sync-fiscal-position-row');
            if ($row.length) {
                isEnabled ? $row.show() : $row.hide();
            }
            // Kept disabled as well, so the value is not submitted while the
            // feature is off — that is the existing save behaviour.
            $select.prop('disabled', !isEnabled);
        },

        isFiscalPositionsEnabled: function() {
            const $toggle = $('#erp7sync_use_fiscal_positions');
            return $toggle.length ? $toggle.is(':checked') : false;
        },

        // forceRefresh: bypass the in-page JS cache. serverRefresh: also tell the
        // server to re-fetch from Odoo and rebuild its stored cache (used by the
        // per-field refresh buttons; company-change reloads keep the server cache).
        loadSelectOptions: function($select, forceRefresh = false, serverRefresh = false) {
            const self = this;
            const source = $select.data('source');

            if (!source) {
                return;
            }

            if ($select.is('#erp7sync_fiscal_position') && !this.isFiscalPositionsEnabled()) {
                return;
            }

            const action = this.getAjaxActionForSource(source);
            if (!action) {
                return;
            }

            const requiresCompany = String($select.data('company-filter')) === 'true';
            const companyId = this.getSelectedCompany();

            if (requiresCompany && !companyId) {
                const msg = $select.data('requires-company-text') || erp7sync_ajax.strings.select_company;
                this.resetSelect($select, msg, true);
                return;
            }

            const accountType = $select.data('account-type') || '';
            const taxUsage = $select.data('tax-usage') || '';
            const journalType = $select.data('journal-type') || '';
            const cacheKey = this.buildCacheKey(source, {
                companyId: requiresCompany ? companyId : '',
                accountType: accountType,
                taxUsage: taxUsage,
                journalType: journalType
            });

            // Check cache first (unless force refresh)
            if (!forceRefresh && cacheKey && this.metadataCache[cacheKey]) {
                // Only populate if select is empty or only has placeholder
                const options = $select.find('option');
                const hasOptions = options.length > 1 || (options.length === 1 && options.first().val() !== '');
                if (!hasOptions) {
                    this.populateSelect($select, this.metadataCache[cacheKey]);
                    return;
                }
            }
            
            // Check if select already has options loaded (more than just placeholder)
            if (!forceRefresh) {
                const options = $select.find('option');
                const hasOptions = options.length > 1 || (options.length === 1 && options.first().val() !== '');
                if (hasOptions) {
                    // Already loaded, don't reload
                    return;
                }
            }

            this.showSelectLoading($select);

            const ajaxData = {
                action: action,
                nonce: erp7sync_ajax.nonce,
            };

            if (serverRefresh) {
                ajaxData.force_refresh = '1';
            }

            if (requiresCompany) {
                ajaxData.company_id = companyId;
            }

            if (accountType) {
                ajaxData.account_type = accountType;
            }

            if (taxUsage) {
                ajaxData.tax_usage = taxUsage;
            }

            if (journalType) {
                ajaxData.journal_type = journalType;
            }

            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: ajaxData,
                success: function(response) {
                    if (response.success) {
                        const payload = self.extractItemsFromResponse(response);
                        
                        // Debug: Log if payload is empty or doesn't have name fields
                        if (payload.length > 0 && !payload[0].name && !payload[0].label) {
                            console.warn('Odoo Admin: Response items missing name field', {
                                source: source,
                                firstItem: payload[0],
                                fullResponse: response
                            });
                        }
                        
                        if (cacheKey) {
                            self.metadataCache[cacheKey] = payload;
                        }
                        self.populateSelect($select, payload);
                    } else {
                        const message = self.getErrorMessage(response);
                        if (message) {
                            self.showMessage($('#config-cache-progress'), message, 'error');
                        }
                    }
                },
                error: function(xhr, status, error) {
                    self.showMessage($('#config-cache-progress'), erp7sync_ajax.strings.error + ' ' + error, 'error');
                },
                complete: function() {
                    self.hideSelectLoading($select);
                }
            });
        },

        extractItemsFromResponse: function(response) {
            if (!response) {
                return [];
            }

            if (Array.isArray(response.data)) {
                return response.data;
            }

            if (response.data && Array.isArray(response.data.data)) {
                return response.data.data;
            }

            if (response.success && response.data && typeof response.data === 'object') {
                const items = [];
                Object.keys(response.data).forEach(function(key) {
                    const value = response.data[key];
                    if (value && typeof value === 'object') {
                        items.push(value);
                    }
                });
                if (items.length) {
                    return items;
                }
            }

            return [];
        },

        getErrorMessage: function(response) {
            if (!response) {
                return '';
            }

            if (response.data) {
                if (typeof response.data === 'string') {
                    return response.data;
                }

                if (response.data.message) {
                    return response.data.message;
                }
            }

            return '';
        },

        populateSelect: function($select, items) {
            if (!$select.length) {
                return;
            }

            $select.prop('disabled', false);
            const currentValue = $select.data('current-value') ? String($select.data('current-value')) : '';
            let placeholder = $select.data('placeholder-text');

            if (!placeholder) {
                const initialOption = $select.find('option').first();
                placeholder = initialOption.length ? initialOption.text() : '';
                $select.data('placeholder-text', placeholder);
            }

            const filteredItems = this.applyFiltersToItems($select, items || []);

            $select.empty();

            if (placeholder) {
                $select.append(new Option(placeholder, '', '' === currentValue, '' === currentValue));
            }

            // Most lists are chosen by Odoo id; a list can name another field
            // (languages are chosen by code).
            const valueField = $select.data('value-field') || 'id';
            filteredItems.forEach(function(item) {
                const value = item[valueField] ? String(item[valueField]) : '';
                // Try multiple possible name fields
                const label = item.name || item.label || item.display_name || (item.id ? erp7sync_ajax.strings.item_number.replace('%d', item.id) : value);
                const selected = currentValue === value;
                $select.append(new Option(label, value, selected, selected));
            });

            $select.trigger('change');
        },

        applyFiltersToItems: function($select, items) {
            const source = $select.data('source');
            const selectedCompany = this.getSelectedCompany();
            const needsCompanyFilter = ['journals', 'fiscal_positions', 'tax_templates'];
            const accountType = $select.data('account-type');
            const taxUsage = $select.data('tax-usage');

            return (items || []).filter(function(item) {
                if (needsCompanyFilter.includes(source) && selectedCompany) {
                    const company = item.company || item.parent_company || null;
                    const companyId = company && company.id ? String(company.id) : '';
                    if (companyId && companyId !== String(selectedCompany)) {
                        return false;
                    }
                }

                if (accountType) {
                    const normalizedType =
                        item.internal_type ||
                        item.internal_group ||
                        (item.account_type && item.account_type.name ? item.account_type.name.toLowerCase().replace(/\s+/g, '-') : '');
                    if (!normalizedType || normalizedType !== accountType) {
                        return false;
                    }
                }

                if (taxUsage && item.type_tax_use && item.type_tax_use !== taxUsage) {
                    return false;
                }

                return true;
            });
        },

        getAjaxActionForSource: function(source) {
            const map = {
                companies: 'erp7sync_get_companies',
                warehouses: 'erp7sync_get_warehouses',
                price_lists: 'erp7sync_get_price_lists',
                accounts: 'erp7sync_get_accounts',
                tax_templates: 'erp7sync_get_taxes',
                journals: 'erp7sync_get_journals',
                fiscal_positions: 'erp7sync_get_fiscal_positions',
                payment_terms: 'erp7sync_get_payment_terms',
                categories: 'erp7sync_get_categories',
                languages: 'erp7sync_get_languages',
            };

            return map[source] || null;
        },

        getSelectedCompany: function() {
            const $company = $('#erp7sync_company');
            return $company.length ? $company.val() : '';
        },

        showSelectLoading: function($select) {
            if (!$select.length) {
                return;
            }

            // Save the current placeholder if not already saved
            let placeholder = $select.data('placeholder-text');
            if (!placeholder) {
                // Try to get it from the first option
                const firstOption = $select.find('option').first();
                if (firstOption.length && firstOption.val() === '') {
                    placeholder = firstOption.text();
                }
                // If still no placeholder, try to get it from the select's initial HTML
                if (!placeholder) {
                    const selectId = $select.attr('id');
                    if (selectId === 'erp7sync_default_tax') {
                        placeholder = erp7sync_ajax.strings.select_tax_type;
                    } else if (selectId === 'erp7sync_shipping_tax') {
                        placeholder = erp7sync_ajax.strings.select_shipping_tax_type;
                    }
                }
                $select.data('placeholder-text', placeholder);
            }
            
            $select.prop('disabled', true);
            const loadingText = erp7sync_ajax.strings.loading;
            $select.html('<option value="">' + loadingText + '</option>');
        },

        hideSelectLoading: function($select) {
            if (!$select.length) {
                return;
            }

            $select.prop('disabled', false);
            
            // If select only has "Loading..." option, restore the placeholder
            const options = $select.find('option');
            if (options.length === 1 && options.first().text() === erp7sync_ajax.strings.loading) {
                const placeholder = $select.data('placeholder-text') || '';
                if (placeholder) {
                    $select.html('<option value="">' + placeholder + '</option>');
                } else {
                    // Fallback to default placeholders based on select ID
                    const selectId = $select.attr('id');
                    let defaultPlaceholder = '';
                    if (selectId === 'erp7sync_default_tax') {
                        defaultPlaceholder = erp7sync_ajax.strings.select_tax_type;
                    } else if (selectId === 'erp7sync_shipping_tax') {
                        defaultPlaceholder = erp7sync_ajax.strings.select_shipping_tax_type;
                    }
                    if (defaultPlaceholder) {
                        $select.html('<option value="">' + defaultPlaceholder + '</option>');
                        $select.data('placeholder-text', defaultPlaceholder);
                    }
                }
            }
        },

        resetSelect: function($select, placeholder, disabled = false) {
            if (!$select.length) {
                return;
            }

            const message = placeholder || $select.data('placeholder-text') || '';
            $select.html('<option value="">' + message + '</option>');
            $select.prop('disabled', !!disabled);
        },

        buildCacheKey: function(source, params) {
            if (!source) {
                return '';
            }

            const parts = [source];
            if (params && typeof params === 'object') {
                parts.push(params.companyId || '');
                parts.push(params.accountType || '');
                parts.push(params.taxUsage || '');
                parts.push(params.journalType || '');
            }

            return parts.join('::');
        },

        /**
         * Bind order sync settings progressive disclosure
         */
        bindOrderSyncSettings: function() {
            const self = this;
            
            // Only bind if we're on the orders settings tab
            if ($('#erp7sync_order_sync_enabled').length === 0) {
                return;
            }
            
            // Find manual export containers
            const $manualExportDisabled = $('#wc-odoo-manual-export-disabled');
            const $manualExportEnabled = $('#wc-odoo-manual-export-enabled');
            
            // Master switch - show/hide auto sync settings and manual export
            $('#erp7sync_order_sync_enabled').on('change', function() {
                const enabled = $(this).is(':checked');
                const $autoSyncRow = $('#wc-odoo-auto-sync-row');
                const $checkoutRow = $('#wc-odoo-checkout-row');
                const $frequencyRow = $('#wc-odoo-frequency-row');
                
                // Toggle manual export visibility
                if (enabled) {
                    $manualExportDisabled.slideUp();
                    $manualExportEnabled.slideDown();
                } else {
                    $manualExportEnabled.slideUp();
                    $manualExportDisabled.slideDown();
                }
                
                if (enabled) {
                    $autoSyncRow.slideDown();
                    // Show auto sync dependent rows if auto sync is checked
                    if ($('#erp7sync_order_auto_sync').is(':checked')) {
                        $checkoutRow.slideDown();
                        $frequencyRow.slideDown();
                    }
                } else {
                    // Disable and hide dependent settings
                    $('#erp7sync_order_auto_sync').prop('checked', false);
                    $('#erp7sync_order_export_on_checkout').prop('checked', false);
                    $autoSyncRow.slideUp();
                    $checkoutRow.slideUp();
                    $frequencyRow.slideUp();
                }
            });
            
            // Auto sync - show/hide checkout and frequency
            $('#erp7sync_order_auto_sync').on('change', function() {
                const enabled = $(this).is(':checked');
                const $checkoutRow = $('#wc-odoo-checkout-row');
                const $frequencyRow = $('#wc-odoo-frequency-row');
                
                if (enabled) {
                    $checkoutRow.slideDown();
                    $frequencyRow.slideDown();
                } else {
                    $('#erp7sync_order_export_on_checkout').prop('checked', false);
                    $checkoutRow.slideUp();
                    $frequencyRow.slideUp();
                }
            });
        },

        /**
         * Bind log pagination controls
         */
        bindLogPagination: function() {
            const self = this;
            
            // Handle page input field - navigate on Enter key
            $('#current-page-selector').on('keypress', function(e) {
                if (e.which === 13) { // Enter key
                    e.preventDefault();
                    const pageInput = $(this);
                    const page = parseInt(pageInput.val(), 10);
                    const totalPages = parseInt($('.total-pages').text().replace(/,/g, ''), 10);
                    
                    if (isNaN(page) || page < 1) {
                        pageInput.val(1);
                        return;
                    }
                    
                    if (page > totalPages) {
                        pageInput.val(totalPages);
                        return;
                    }
                    
                    // Build URL with current filters and new page
                    const url = new URL(window.location.href);
                    url.searchParams.set('paged', page);
                    
                    // Navigate to the new page
                    window.location.href = url.toString();
                }
            });
            
            // Prevent non-numeric input in page field
            $('#current-page-selector').on('keydown', function(e) {
                // Allow: backspace, delete, tab, escape, enter
                if ([8, 9, 27, 13, 46].indexOf(e.keyCode) !== -1 ||
                    // Allow: Ctrl+A, Ctrl+C, Ctrl+V, Ctrl+X
                    (e.keyCode === 65 && e.ctrlKey === true) ||
                    (e.keyCode === 67 && e.ctrlKey === true) ||
                    (e.keyCode === 86 && e.ctrlKey === true) ||
                    (e.keyCode === 88 && e.ctrlKey === true) ||
                    // Allow: home, end, left, right
                    (e.keyCode >= 35 && e.keyCode <= 39)) {
                    return;
                }
                // Ensure that it is a number and stop the keypress
                if ((e.shiftKey || (e.keyCode < 48 || e.keyCode > 57)) && (e.keyCode < 96 || e.keyCode > 105)) {
                    e.preventDefault();
                }
            });
        },

        /**
         * Initialize real-time last sync timer update
         */
        /**
         * Limit-reached intercept: when a free bucket is exhausted, clicking
         * its import/export action opens the limit modal instead of firing a
         * request the service is guaranteed to reject. Uses a capture-phase
         * native listener so it runs before every other click handler.
         * Fails open when usage is unknown (erp7sync_ajax.usage null).
         */
        bindLimitIntercept: function() {
            const $overlay = $('#erp7sync-limit-modal-overlay');
            if (!$overlay.length || !window.erp7sync_ajax) {
                return;
            }
            const usage = erp7sync_ajax.usage;
            const $dialog = $overlay.find('.erp7sync-upgrade-modal');
            const bucketSelectors = {
                orders: '#wc-odoo-export-orders-btn, #manual-export-orders, #wc-odoo-import-all-orders-btn',
                products: '#manual-import-products, #wc-odoo-export-products-btn, #wc-odoo-realtime-sync-products-btn, #wc-odoo-import-products-btn, #wc-odoo-import-images-btn',
                customers: '#wc-odoo-export-customers-btn, #manual-export-customers'
            };
            const bucketLabels = {
                orders: (erp7sync_ajax.strings && erp7sync_ajax.strings.bucket_order) || 'order',
                products: (erp7sync_ajax.strings && erp7sync_ajax.strings.bucket_product) || 'product',
                customers: (erp7sync_ajax.strings && erp7sync_ajax.strings.bucket_customer) || 'customer'
            };
            let previousFocus = null;

            const showLimitModal = function(bucket) {
                const $headline = $dialog.find('.erp7sync-upgrade-modal__headline');
                const template = $headline.data('template');
                if (template) {
                    $headline.text(template.replace('%s', bucketLabels[bucket]));
                }
                previousFocus = document.activeElement;
                $overlay.addClass('open').attr('aria-hidden', 'false');
                $dialog.trigger('focus');
            };
            const closeModal = function() {
                $overlay.removeClass('open').attr('aria-hidden', 'true');
                if (previousFocus) {
                    $(previousFocus).trigger('focus');
                }
            };

            // Other scripts (e.g. orders-tab.js) open the modal when the
            // server rejects a request with quota_exceeded — the localized
            // usage snapshot can be stale mid-session.
            window.erp7syncShowLimitModal = showLimitModal;

            $overlay.on('click', function(e) {
                if (e.target === this) {
                    closeModal();
                }
            });
            $overlay.on('click', '.erp7sync-upgrade-modal__close, .erp7sync-upgrade-modal__later', closeModal);
            $(document).on('keydown.erp7syncLimitModal', function(e) {
                if ('Escape' === e.key && $overlay.hasClass('open')) {
                    closeModal();
                }
            });

            // Click interception needs a usage snapshot; without one we fail
            // open and let the server be the enforcer.
            if (!usage) {
                return;
            }

            document.addEventListener('click', function(e) {
                for (const bucket in bucketSelectors) {
                    if (!Object.prototype.hasOwnProperty.call(bucketSelectors, bucket)) {
                        continue;
                    }
                    const target = e.target.closest(bucketSelectors[bucket]);
                    if (!target) {
                        continue;
                    }
                    const info = usage[bucket];
                    if (info && typeof info.remaining === 'number' && info.remaining <= 0) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        showLimitModal(bucket);
                    }
                    return;
                }
            }, true);
        },

        /**
         * Upgrade modal (free stores, Products/Orders/Customers tabs).
         * Server renders the markup only when it should show; JS reveals it
         * after a short delay and snoozes it for 7 days on any dismissal.
         */
        bindUpgradeModal: function() {
            const $overlay = $('#erp7sync-upgrade-modal-overlay');
            if (!$overlay.length) {
                return;
            }
            const $dialog = $overlay.find('.erp7sync-upgrade-modal');
            let previousFocus = null;

            const snooze = function() {
                $.post(erp7sync_ajax.ajax_url, {
                    action: 'erp7sync_snooze_upgrade_modal',
                    nonce: erp7sync_ajax.nonce
                });
            };
            // Casual dismiss (×, overlay, Escape): hide for THIS page only —
            // the modal returns on the next page load. Only the explicit
            // "Maybe later" earns the 7-day snooze.
            const closeOnly = function() {
                $overlay.removeClass('open').attr('aria-hidden', 'true');
                if (previousFocus) {
                    $(previousFocus).trigger('focus');
                }
            };
            const snoozeAndClose = function() {
                snooze();
                closeOnly();
            };

            setTimeout(function() {
                previousFocus = document.activeElement;
                $overlay.addClass('open').attr('aria-hidden', 'false');
                $dialog.trigger('focus');
            }, 1500);

            $overlay.on('click', function(e) {
                if (e.target === this) {
                    closeOnly();
                }
            });
            $overlay.on('click', '.erp7sync-upgrade-modal__close', closeOnly);
            $overlay.on('click', '.erp7sync-upgrade-modal__later', snoozeAndClose);
            $overlay.on('click', '.erp7sync-upgrade-modal__cta', function() {
                snooze(); // Returning from checkout must not re-prompt.
            });
            $(document).on('keydown.erp7syncUpgradeModal', function(e) {
                if ('Escape' === e.key && $overlay.hasClass('open')) {
                    closeOnly();
                }
            });
        },

        /**
         * "Version X is available" modal.
         *
         * Rendered only when WordPress already knows of an update and this user
         * has not settled that version. Closing clears it for the page; heading
         * off to the updater settles it, so a store that stops halfway through
         * is not shown the same modal again.
         */
        /**
         * "Recent payments" in the Pro plan card. Loaded after the page has
         * drawn, so the Plans tab never waits on the connector to open.
         */
        /**
         * "Payment method" in the Pro plan card: the card on file, a warning
         * before it expires, or the failed payment and how to fix it.
         */
        /**
         * Monthly / Yearly on the Plans tab. Every price, trial note and
         * subscribe form on the page carries data-erp7sync-period; they all flip
         * together, so the button in view always buys the plan on show —
         * including the one in the comparison table further down.
         */
        /**
         * Switch to yearly: fetch Stripe's price for the change, then show the
         * amount and the button. A double click must not charge twice.
         */
        loadPlanChange: function() {
            const $section = $('[data-erp7sync-plan-change]');
            if (!$section.length || typeof erp7sync_ajax === 'undefined') {
                return;
            }
            const $body = $section.find('.erp7sync-plan-change__body');
            if ($section.is('[data-erp7sync-unavailable]')) {
                return; // no yearly plan on offer: nothing to price
            }
            $.post(erp7sync_ajax.ajax_url, {
                action: 'erp7sync_plan_change_preview',
                nonce: erp7sync_ajax.nonce
            }).done(function(response) {
                if (response && response.success && response.data && typeof response.data.html === 'string') {
                    $body.html(response.data.html);
                } else {
                    $body.html('<p class="erp7sync-plan-change__problem" role="alert"></p>')
                        .find('p').text(erp7sync_ajax.strings.plan_price_failed);
                }
            }).fail(function() {
                $body.html('<p class="erp7sync-plan-change__problem" role="alert"></p>')
                    .find('p').text(erp7sync_ajax.strings.plan_price_failed);
            });
            $section.on('submit', '.erp7sync-plan-change__form', function() {
                $(this).find('button').prop('disabled', true).attr('aria-busy', 'true');
            });
        },

        bindPeriodSwitch: function() {
            const switches = document.querySelectorAll('.erp7sync-period-switch');
            if (!switches.length) {
                return;
            }
            const choose = function(period, focus) {
                document.querySelectorAll('[data-erp7sync-choose-period]').forEach(function(btn) {
                    const on = btn.getAttribute('data-erp7sync-choose-period') === period;
                    btn.setAttribute('aria-checked', on ? 'true' : 'false');
                    btn.tabIndex = on ? 0 : -1;
                    if (on && focus) {
                        btn.focus();
                    }
                });
                document.querySelectorAll('[data-erp7sync-period]').forEach(function(el) {
                    el.hidden = el.getAttribute('data-erp7sync-period') !== period;
                });
            };
            switches.forEach(function(group) {
                group.addEventListener('click', function(e) {
                    const btn = e.target.closest('[data-erp7sync-choose-period]');
                    if (btn) {
                        choose(btn.getAttribute('data-erp7sync-choose-period'), false);
                    }
                });
                // A radio group moves with the arrow keys.
                group.addEventListener('keydown', function(e) {
                    if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].indexOf(e.key) === -1) {
                        return;
                    }
                    e.preventDefault();
                    const current = group.querySelector('[aria-checked="true"]');
                    const next = current && current.getAttribute('data-erp7sync-choose-period') === 'month' ? 'year' : 'month';
                    choose(next, true);
                });
            });
            choose('month', false);
        },

        loadPaymentMethod: function() {
            const $section = $('[data-erp7sync-payment-method]');
            if (!$section.length || typeof erp7sync_ajax === 'undefined') {
                return;
            }
            $.post(erp7sync_ajax.ajax_url, {
                action: 'erp7sync_payment_method',
                nonce: erp7sync_ajax.nonce
            }).done(function(response) {
                if (response && response.success && response.data && typeof response.data.html === 'string') {
                    $section.find('.erp7sync-card-on-file__body').html(response.data.html);
                    // A failing payment is the one thing on this card that needs
                    // doing now; say so on the section itself.
                    $section.toggleClass('has-failed-payment', $section.find('.erp7sync-card-on-file__alert').length > 0);
                } else {
                    $section.remove();
                }
            }).fail(function() {
                $section.remove();
            });
            // Removing the card details cannot be undone from the plugin, so it
            // asks first; the row comes back redrawn without them.
            $section.on('click', '[data-erp7sync-remove-card-details]', function() {
                const $button = $(this);
                if (!window.confirm($button.attr('data-confirm') || '')) {
                    return;
                }
                $button.prop('disabled', true).attr('aria-busy', 'true');
                $.post(erp7sync_ajax.ajax_url, {
                    action: 'erp7sync_remove_card_details',
                    nonce: erp7sync_ajax.nonce
                }).done(function(response) {
                    if (response && response.success && response.data && typeof response.data.html === 'string') {
                        $section.find('.erp7sync-card-on-file__body').html(response.data.html);
                    } else {
                        $button.prop('disabled', false).removeAttr('aria-busy');
                    }
                }).fail(function() {
                    $button.prop('disabled', false).removeAttr('aria-busy');
                });
            });
            // Stripe's page can take a moment to open; stop a second click
            // from asking for a second page.
            $section.on('submit', '.erp7sync-card-on-file__form', function() {
                $(this).find('button').prop('disabled', true).attr('aria-busy', 'true');
            });
        },

        loadBillingHistory: function() {
            const $section = $('[data-erp7sync-billing-history]');
            if (!$section.length || typeof erp7sync_ajax === 'undefined') {
                return;
            }
            const $body = $section.find('.erp7sync-billing-history__body');
            $.post(erp7sync_ajax.ajax_url, {
                action: 'erp7sync_billing_history',
                nonce: erp7sync_ajax.nonce,
                scope: 'all' === $section.data('scope') ? 'all' : 'card'
            }).done(function(response) {
                if (response && response.success && response.data && typeof response.data.html === 'string') {
                    $body.html(response.data.html);
                } else {
                    $section.remove();
                }
            }).fail(function() {
                $section.remove();
            });

        },

        bindUpdateModal: function() {
            const $overlay = $('#erp7sync-update-modal-overlay');
            if (!$overlay.length) {
                return;
            }
            const $dialog = $overlay.find('.erp7sync-upgrade-modal');
            const version = $overlay.data('erp7sync-update-version');
            let previousFocus = null;

            // Casual dismiss (×, overlay, Escape): this page only. The modal
            // returns on the next load, as the Plugins screen notice would.
            const closeOnly = function() {
                $overlay.removeClass('open').attr('aria-hidden', 'true');
                if (previousFocus) {
                    $(previousFocus).trigger('focus');
                }
            };
            const dismissVersion = function() {
                $.post(erp7sync_ajax.ajax_url, {
                    action: 'erp7sync_dismiss_update_modal',
                    nonce: erp7sync_ajax.nonce,
                    version: version
                });
                closeOnly();
            };

            setTimeout(function() {
                previousFocus = document.activeElement;
                $overlay.addClass('open').attr('aria-hidden', 'false');
                $dialog.trigger('focus');
            }, 1500);

            $overlay.on('click', function(e) {
                if (e.target === this) {
                    closeOnly();
                }
            });
            $overlay.on('click', '.erp7sync-upgrade-modal__close', closeOnly);
            // Off to the updater: this version is dealt with either way.
            $overlay.on('click', '.erp7sync-update-modal__cta', dismissVersion);
            $(document).on('keydown.erp7syncUpdateModal', function(e) {
                if ('Escape' === e.key && $overlay.hasClass('open')) {
                    closeOnly();
                }
            });
        },

        initLastSyncTimer: function() {
            const self = this;
            const $lastSyncElement = $('#last-sync-time');
            
            // Only run on dashboard page
            if ($lastSyncElement.length === 0) {
                return;
            }
            
            // Update immediately on page load
            self.updateLastSyncTime();

            // Once a minute, not every ten seconds. This reports when the last
            // sync happened — a value that only changes when a run finishes, and
            // is rendered as a relative time ("18 hours ago"). Six requests a
            // minute bought nothing except load: each one boots WordPress and
            // queries the database to re-render the same sentence.
            //
            // Paused while the tab is hidden. A dashboard left open in a
            // background tab otherwise polls for as long as the browser is
            // running, which is where most of these requests came from.
            setInterval(function() {
                if (document.hidden) {
                    return;
                }
                self.updateLastSyncTime();
            }, 60000);

            // Catch up on the way back, so returning to the tab does not show a
            // figure that stopped updating when it was hidden.
            document.addEventListener('visibilitychange', function() {
                if (!document.hidden) {
                    self.updateLastSyncTime();
                }
            });
        },

        /**
         * Update last sync time via AJAX
         */
        updateLastSyncTime: function() {
            const self = this;
            const $lastSyncElement = $('#last-sync-time');
            
            // Only update if element exists (dashboard page)
            if ($lastSyncElement.length === 0) {
                return;
            }
            
            $.ajax({
                url: erp7sync_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'erp7sync_get_last_sync_time',
                    nonce: erp7sync_ajax.nonce
                },
                success: function(response) {
                    // Handle both success and error responses gracefully
                    if (response && response.success && response.data) {
                        // Update with last_sync value, or "Never" if not set (fresh install)
                        const lastSync = response.data.last_sync || erp7sync_ajax.strings.never;
                        $lastSyncElement.text(lastSync);
                    } else if (response && response.data && response.data.last_sync) {
                        // Fallback: check if last_sync exists directly
                        $lastSyncElement.text(response.data.last_sync);
                    }
                    // If response is invalid, keep current display (don't update)
                },
                error: function() {
                    // Silently fail - don't disrupt user experience
                    // The display will remain as it was initially loaded
                }
            });
        }
    };

    // Initialize when document is ready
    $(document).ready(function() {
        OdooAdmin.init();

        // Safety net: collapse duplicate identical admin notices. WordPress's
        // notice-relocation script clones notices when a screen ends up with
        // more than one `.wp-header-end` marker (e.g. one from this plugin's
        // header and one injected by another admin component), which showed the
        // same "Settings saved" banner twice. Keep the first of each text.
        // Delayed so it runs AFTER WP core has finished relocating notices.
        setTimeout(function() {
            const seenNoticeTexts = {};
            $('div.notice').each(function() {
                const text = $(this).text().replace(/\s+/g, ' ').trim();
                if (!text) {
                    return;
                }
                if (seenNoticeTexts[text]) {
                    $(this).remove();
                } else {
                    seenNoticeTexts[text] = true;
                }
            });
        }, 100);
    });

    // Setup checklist: remember a manual collapse/expand so the card does not
    // fight the user on every page load. The stored value is tied to the
    // completion state, so when the last area is switched on the PHP default
    // (collapsed) wins again instead of a stale "open" reopening it.
    $(function() {
        const $setup = $('.erp7sync-setup[data-erp7sync-setup-state]');
        if (!$setup.length) {
            return;
        }

        const KEY = 'erp7sync_setup_open';
        const state = $setup.attr('data-erp7sync-setup-state');
        let stored = null;

        try {
            stored = JSON.parse(window.localStorage.getItem(KEY) || 'null');
        } catch (e) {
            stored = null;
        }

        if (stored && stored.state === state && typeof stored.open === 'boolean') {
            $setup.prop('open', stored.open);
        }

        $setup.on('toggle', function() {
            try {
                window.localStorage.setItem(KEY, JSON.stringify({
                    state: state,
                    open: this.open
                }));
            } catch (e) {
                // Private browsing or a full quota — the PHP default still applies.
            }
        });
    });

    // Expose for Pro add-on scripts.
    window.ERP7SyncAdmin = OdooAdmin;

})(jQuery);

// Review prompt: whichever button is pressed, the ask is answered and never
// shown again. The link still opens WordPress.org — the request only records
// that we asked, so a slow or failed call never blocks the review itself.
jQuery(function ($) {
    $(document).on('click', '[data-erp7sync-review]', function () {
        var $card = $('#erp7sync-review-prompt');
        $.post(erp7sync_ajax.ajax_url, {
            action: 'erp7sync_review_done',
            nonce: erp7sync_ajax.nonce
        });
        $card.slideUp(150, function () { $card.remove(); });
    });
});
