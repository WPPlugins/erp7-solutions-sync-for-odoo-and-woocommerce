/**
 * ERP7 Sync - connection tab: refresh the connection status badge on load
 * using values passed via data attributes on #erp7sync-connection-badge-data.
 */
document.addEventListener('DOMContentLoaded', function () {
    var dataEl = document.getElementById('erp7sync-connection-badge-data');
    var badge = document.querySelector('.wc-odoo-connection-badge');
    if (!dataEl || !badge) {
        return;
    }

    var badgeStyle = dataEl.getAttribute('data-badge-style') || '';
    var badgeIcon = dataEl.getAttribute('data-badge-icon') || '';
    var badgeText = dataEl.getAttribute('data-badge-text') || '';

    badge.setAttribute('style', 'display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 4px; font-size: 13px; font-weight: 500; ' + badgeStyle);

    var icon = badge.querySelector('.wc-odoo-connection-badge-icon');
    if (icon) {
        icon.className = 'wc-odoo-connection-badge-icon dashicons dashicons-' + badgeIcon;
    }

    var text = badge.querySelector('.wc-odoo-connection-badge-text');
    if (text) {
        text.textContent = badgeText;
    }
});
