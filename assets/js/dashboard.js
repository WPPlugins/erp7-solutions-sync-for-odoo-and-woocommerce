/* global jQuery, erp7sync_ajax */
/**
 * Dashboard order table.
 *
 * Filters, search, sort and paging are plain links and GET forms, so the table
 * works without this file and every view has a URL. This adds only what needs
 * a request: exporting unsynced orders and retrying a failed one.
 */
( function ( $ ) {
	'use strict';

	var S = window.erp7syncDash || {};

	function showNotice( $root, text, kind ) {
		var $n = $root.find( '.erp7sync-dash__notice' );
		$n.removeClass( 'is-error is-success' )
			.addClass( 'error' === kind ? 'is-error' : 'is-success' )
			.text( text )
			.prop( 'hidden', false );
	}

	function errorText( res ) {
		if ( res && res.data && res.data.message ) {
			return res.data.message;
		}
		return S.genericError || 'Something went wrong. Please try again.';
	}

	$( function () {
		var $root = $( '.erp7sync-dash__orders' );
		if ( ! $root.length ) {
			return;
		}

		// Page size lives in the URL like every other filter here.
		$root.on( 'change', '.erp7sync-dash__per', function () {
			if ( this.form ) {
				this.form.submit();
			}
		} );

		$root.on( 'click', '[data-erp7sync-search-toggle]', function () {
			var $form = $root.find( '.erp7sync-dash__search' );
			var opening = $form.prop( 'hidden' );
			$form.prop( 'hidden', ! opening );
			$( this ).attr( 'aria-expanded', opening ? 'true' : 'false' );
			if ( opening ) {
				$form.find( 'input[type="search"]' ).trigger( 'focus' );
			}
		} );

		$root.on( 'click', '[data-erp7sync-export]', function () {
			var $btn = $( this );
			var label = $btn.text();
			$btn.prop( 'disabled', true ).text( S.exporting || 'Exporting…' );

			$.post( erp7sync_ajax.ajax_url, {
				action: 'erp7sync_export_orders',
				nonce: erp7sync_ajax.nonce
			} )
				.done( function ( res ) {
					if ( res && res.success ) {
						showNotice( $root, ( res.data && res.data.message ) || S.exportStarted, 'success' );
					} else {
						showNotice( $root, errorText( res ), 'error' );
					}
				} )
				.fail( function () {
					showNotice( $root, S.genericError, 'error' );
				} )
				.always( function () {
					$btn.prop( 'disabled', false ).text( label );
				} );
		} );

		$root.on( 'click', '[data-erp7sync-retry]', function () {
			var $btn = $( this );
			var $row = $btn.closest( 'tr' );
			$btn.prop( 'disabled', true ).attr( 'aria-busy', 'true' );

			$.post( erp7sync_ajax.ajax_url, {
				action: 'erp7sync_retry_order_export',
				nonce: erp7sync_ajax.nonce,
				order_id: $btn.data( 'erp7sync-retry' )
			} )
				.done( function ( res ) {
					if ( res && res.success ) {
						var $badge = $( '<span class="erp7sync-dash__badge is-queued"></span>' ).text( S.queued || 'Queued' );
						$row.find( '.erp7sync-dash__status' ).empty().append( $badge );
						$btn.remove();
						showNotice( $root, res.data.message, 'success' );
					} else {
						$btn.prop( 'disabled', false ).removeAttr( 'aria-busy' );
						showNotice( $root, errorText( res ), 'error' );
					}
				} )
				.fail( function () {
					$btn.prop( 'disabled', false ).removeAttr( 'aria-busy' );
					showNotice( $root, S.genericError, 'error' );
				} );
		} );
	} );
}( jQuery ) );
