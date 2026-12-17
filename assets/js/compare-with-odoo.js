/**
 * Health → Compare with Odoo.
 *
 * Walks the synced catalogue one batch per request, so a large store is never
 * one long request a host would cut off, and lists each product that differs
 * as a card (not a wide table, so it reads on a phone). Every value is put in
 * with .text(): product names and Odoo's figures are never read as HTML.
 */
( function ( $ ) {
	'use strict';

	if ( typeof erp7sync_ajax === 'undefined' || typeof erp7syncCompare === 'undefined' ) {
		return;
	}

	var S = erp7syncCompare;
	var $run = $( '#erp7sync-compare-run' );
	var $fixAll = $( '#erp7sync-compare-fix-all' );
	var $status = $( '#erp7sync-compare-status' );
	var $results = $( '#erp7sync-compare-results' );
	var running = false;

	function format( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return template.replace( /%(\d+)\$[ds]/g, function ( m, n ) {
			return String( args[ parseInt( n, 10 ) - 1 ] );
		} ).replace( /%[ds]/, function () {
			return String( args[ 0 ] );
		} );
	}

	function post( action, data ) {
		return $.post( erp7sync_ajax.ajax_url, $.extend( { action: action, nonce: erp7sync_ajax.nonce }, data ) );
	}

	function errorText( res ) {
		return res && res.data && res.data.message ? res.data.message : S.genericError;
	}

	function productLink( item ) {
		var $name = $( '<strong class="erp7sync-compare__name"></strong>' ).text( item.name || ( '#' + item.product_id ) );
		if ( item.edit_url ) {
			return $( '<a></a>' ).attr( 'href', item.edit_url ).append( $name );
		}
		return $name;
	}

	function card( item ) {
		var $card = $( '<div class="erp7sync-compare__item"></div>' ).attr( 'data-template', item.template_id );
		var $head = $( '<div class="erp7sync-compare__head"></div>' ).append( productLink( item ) );
		var $fix = $( '<button type="button" class="button button-small erp7sync-compare__fix"></button>' ).text( S.fix );
		$head.append( $fix );
		$card.append( $head );

		var $list = $( '<dl class="erp7sync-compare__changes"></dl>' );
		$.each( item.changes || [], function ( i, change ) {
			var label = change.label;
			if ( change.item_id && change.item_id !== item.product_id && change.item_name ) {
				label = change.item_name + ' — ' + label;
			}
			$list.append( $( '<dt></dt>' ).text( label ) );
			$list.append(
				$( '<dd></dd>' )
					.append( $( '<span class="erp7sync-compare__store"></span>' ).text( S.store + ': ' + change.store_text ) )
					.append( $( '<span class="erp7sync-compare__arrow" aria-hidden="true"> → </span>' ) )
					.append( $( '<span class="erp7sync-compare__odoo"></span>' ).text( S.odoo + ': ' + change.odoo_text ) )
			);
		} );
		$card.append( $list );
		$card.append( $( '<p class="erp7sync-compare__note" role="status"></p>' ) );
		return $card;
	}

	function problemCard( problem ) {
		var $card = $( '<div class="erp7sync-compare__item erp7sync-compare__item--problem"></div>' );
		$card.append( $( '<div class="erp7sync-compare__head"></div>' ).append( productLink( problem ) ) );
		$card.append( $( '<p></p>' ).text( problem.message ) );
		return $card;
	}

	function countDiffering() {
		return $results.find( '.erp7sync-compare__item[data-template]' ).not( '.is-fixed' ).length;
	}

	function fix( templateIds, $cards ) {
		$cards.find( '.erp7sync-compare__fix' ).prop( 'disabled', true );
		$cards.find( '.erp7sync-compare__note' ).text( S.fixing );
		return post( 'erp7sync_compare_fix', { template_ids: templateIds } ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				$cards.find( '.erp7sync-compare__note' ).text( errorText( res ) );
				$cards.find( '.erp7sync-compare__fix' ).prop( 'disabled', false );
				return;
			}
			var still = {};
			$.each( res.data.items || [], function ( i, item ) {
				still[ item.template_id ] = item;
			} );
			var problems = {};
			$.each( res.data.problems || [], function ( i, p ) {
				problems[ p.template_id ] = p;
			} );
			$cards.each( function () {
				var $c = $( this );
				var tid = $c.data( 'template' );
				if ( problems[ tid ] ) {
					$c.find( '.erp7sync-compare__note' ).text( problems[ tid ].message );
					$c.find( '.erp7sync-compare__fix' ).prop( 'disabled', false );
				} else if ( still[ tid ] ) {
					$c.find( '.erp7sync-compare__note' ).text( S.stillDiffers );
					$c.find( '.erp7sync-compare__fix' ).prop( 'disabled', false );
				} else {
					$c.addClass( 'is-fixed' );
					$c.find( '.erp7sync-compare__fix' ).remove();
					$c.find( '.erp7sync-compare__note' ).text( S.fixed );
				}
			} );
			if ( ! countDiffering() ) {
				$fixAll.hide();
			}
		} ).fail( function () {
			$cards.find( '.erp7sync-compare__note' ).text( S.genericError );
			$cards.find( '.erp7sync-compare__fix' ).prop( 'disabled', false );
		} );
	}

	function compare( offset, totals ) {
		post( 'erp7sync_compare_with_odoo', { offset: offset } ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				$status.text( errorText( res ) );
				finish();
				return;
			}
			var d = res.data;
			$.each( d.items || [], function ( i, item ) {
				$results.append( card( item ) );
				totals.differ++;
			} );
			$.each( d.problems || [], function ( i, p ) {
				totals.problems.push( p );
			} );
			$.each( d.notes || [], function ( i, n ) {
				if ( totals.notes.indexOf( n ) === -1 ) {
					totals.notes.push( n );
				}
			} );
			totals.excluded = d.excluded || 0;
			totals.filtered = d.filtered || 0;

			if ( d.next !== null && d.next !== undefined && d.next > offset ) {
				$status.text( format( S.checking, d.checked, d.total ) );
				compare( d.next, totals );
				return;
			}

			var lines = [];
			if ( ! d.total ) {
				lines.push( S.none );
			} else if ( ! totals.differ && ! totals.problems.length ) {
				lines.push( S.allMatch );
			} else {
				lines.push( format( S.done, d.total, totals.differ ) );
			}
			if ( totals.excluded ) {
				lines.push( format( S.excluded, totals.excluded ) );
			}
			if ( totals.filtered ) {
				lines.push( format( S.filtered, totals.filtered ) );
			}
			lines = lines.concat( totals.notes );
			$status.text( lines.join( ' ' ) );

			if ( totals.problems.length ) {
				$results.append( $( '<h4 class="erp7sync-compare__problems-title"></h4>' ).text( S.problems ) );
				$.each( totals.problems, function ( i, p ) {
					$results.append( problemCard( p ) );
				} );
			}
			$fixAll.toggle( totals.differ > 0 );
			finish();
		} ).fail( function () {
			$status.text( S.genericError );
			finish();
		} );
	}

	function finish() {
		running = false;
		$run.prop( 'disabled', false );
	}

	$run.on( 'click', function () {
		if ( running ) {
			return;
		}
		running = true;
		$run.prop( 'disabled', true );
		$fixAll.hide();
		$results.empty();
		$status.text( format( S.checking, 0, '…' ) );
		compare( 0, { differ: 0, problems: [], notes: [], excluded: 0, filtered: 0 } );
	} );

	$results.on( 'click', '.erp7sync-compare__fix', function () {
		var $card = $( this ).closest( '.erp7sync-compare__item' );
		fix( [ $card.data( 'template' ) ], $card );
	} );

	// One batch per request, the same size the server compares in.
	$fixAll.on( 'click', function () {
		var $cards = $results.find( '.erp7sync-compare__item[data-template]' ).not( '.is-fixed' );
		var batches = [];
		for ( var i = 0; i < $cards.length; i += 50 ) {
			batches.push( $cards.slice( i, i + 50 ) );
		}
		$fixAll.prop( 'disabled', true );
		var next = function () {
			var $batch = batches.shift();
			if ( ! $batch ) {
				$fixAll.prop( 'disabled', false );
				return;
			}
			var ids = $batch.map( function () {
				return $( this ).data( 'template' );
			} ).get();
			fix( ids, $batch ).always( next );
		};
		next();
	} );
}( jQuery ) );
