/* global jQuery, erp7sync_ajax */
/**
 * Field mapping editor: rules that carry Odoo fields to WooCommerce products
 * and back.
 *
 * Drawn with the settings screens' own pieces (subcard, setting rows, toggles,
 * buttons) so it reads as part of the plugin. State lives here and is saved in
 * one request; nothing is written until Save.
 */
( function ( $ ) {
	'use strict';

	var root = document.getElementById( 'erp7sync-fm-app' );
	if ( ! root ) {
		return;
	}
	var content = root.querySelector( '.erp7sync-fm-content' );
	var bar = root.querySelector( '.erp7sync-fm-savebar' );
	var configEl = document.getElementById( 'erp7sync-fm-config' );
	var C = null;
	try {
		C = JSON.parse( configEl ? configEl.textContent : '' );
	} catch ( e ) {
		C = null;
	}
	if ( ! content || ! bar ) {
		return;
	}
	if ( ! C || ! Array.isArray( C.rules ) || ! C.strings ) {
		content.textContent = ( C && C.strings && C.strings.loadFailed ) || 'The field mapping editor could not start. Reload the page.';
		return;
	}
	var S = C.strings;
	var uid = 0;

	// The levels and models this tab offers come from the entity it is editing:
	// Products has two of each, Orders and Customers one, so those selects are
	// rendered but locked rather than inviting a choice that does not exist.
	function defaultLevel() {
		return ( C.levels && C.levels.length ) ? C.levels[ 0 ] : 'product';
	}

	function levelChoices() {
		return ( C.levels || [ 'product' ] ).map( function ( level ) {
			return [ level, S.levelLabels && S.levelLabels[ level ] ? S.levelLabels[ level ] : level ];
		} );
	}

	function modelChoices() {
		var seen = {};
		var out = [];
		( C.levels || [] ).forEach( function ( level ) {
			var model = C.models && C.models[ level ];
			if ( model && ! seen[ model ] ) {
				seen[ model ] = true;
				out.push( [ model, S.modelLabels && S.modelLabels[ model ] ? S.modelLabels[ model ] : model ] );
			}
		} );
		return out.length ? out : [ [ 'product.template', 'product.template' ] ];
	}

	function esc( value ) {
		return String( value === null || value === undefined ? '' : value ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	function valueless( cmp ) {
		return cmp === 'empty' || cmp === 'not_empty';
	}

	// A copied value can carry a prefix; a fixed value is typed whole, and an
	// image or an import has nothing to put it in front of.
	function prefixApplies( r ) {
		return r.direction === 'export' && ( r.wc_kind === 'standard' || r.wc_kind === 'meta' || r.wc_kind === 'acf' );
	}

	function decorate( rule ) {
		var r = $.extend( true, {}, rule );
		var clauses = r.condition && Array.isArray( r.condition.clauses ) ? r.condition.clauses : [];
		r.odoo_kind = r.odoo_field ? ( r.odoo_field.indexOf( 'x_' ) === 0 ? 'custom' : 'standard' ) : ( r.odoo_kind || 'custom' );
		// Every clause, not only the first: a rule saved with two conditions
		// used to lose the second the next time anything on the tab was saved.
		r.conds = clauses.map( function ( clause ) {
			return {
				path: clause.path || '',
				cmp: clause.cmp || 'eq',
				value: Array.isArray( clause.value ) ? clause.value.join( ', ' ) : ( clause.value || '' )
			};
		} );
		r.condOp = r.condition && r.condition.op === 'or' ? 'or' : 'and';
		r.condEnabled = r.conds.length > 0;
		r.prefix = r.prefix || '';
		r.create_only = !! r.create_only;
		return r;
	}

	function strip( r ) {
		var condition = null;
		var clauses = r.condEnabled ? r.conds.filter( function ( c ) {
			return c.path;
		} ).map( function ( c ) {
			var value = c.value;
			if ( c.cmp === 'in' ) {
				value = String( c.value ).split( ',' ).map( function ( v ) {
					return v.trim();
				} ).filter( Boolean );
			} else if ( valueless( c.cmp ) ) {
				value = '';
			}
			return { path: c.path, cmp: c.cmp, value: value };
		} ) : [];
		if ( clauses.length ) {
			condition = { op: r.condOp === 'or' ? 'or' : 'and', clauses: clauses };
		}
		return {
			id: r.id,
			enabled: !! r.enabled,
			direction: r.direction,
			wc_level: r.wc_level,
			wc_kind: r.wc_kind,
			wc_key: r.wc_key,
			odoo_model: r.odoo_model,
			odoo_field: r.odoo_field,
			odoo_ttype: r.odoo_ttype || '',
			condition: condition,
			prefix: prefixApplies( r ) ? r.prefix || '' : '',
			create_only: r.direction === 'export' && !! r.create_only
		};
	}

	var state = {
		saved: C.rules,
		rules: C.rules.map( decorate ),
		baseline: '',
		editingId: null,
		snapshot: null,
		saving: false,
		notice: null,
		noticeTimer: null,
		catalogs: {}
	};
	state.baseline = JSON.stringify( state.rules.map( strip ) );
	Object.keys( C.odooCatalogs || {} ).forEach( function ( model ) {
		state.catalogs[ model ] = C.odooCatalogs[ model ];
	} );

	function complete( r ) {
		return !! ( r && r.wc_key && r.odoo_field );
	}

	function isDirty() {
		return JSON.stringify( state.rules.filter( complete ).map( strip ) ) !== state.baseline;
	}

	function findRule( id ) {
		for ( var i = 0; i < state.rules.length; i++ ) {
			if ( state.rules[ i ].id === id ) {
				return state.rules[ i ];
			}
		}
		return null;
	}

	function standardFields( level ) {
		return ( C.standardFields && C.standardFields[ level ] ) || {};
	}

	function mediaTargets( level ) {
		return ( C.mediaTargets && C.mediaTargets[ level ] ) || {};
	}

	function wcLabel( r ) {
		if ( ! r.wc_key ) {
			return S.emptySlot;
		}
		if ( r.wc_kind === 'standard' ) {
			return ( standardFields( r.wc_level )[ r.wc_key ] || {} ).label || r.wc_key;
		}
		if ( r.wc_kind === 'media' ) {
			return mediaTargets( r.wc_level )[ r.wc_key ] || r.wc_key;
		}
		if ( r.wc_kind === 'acf' ) {
			return ( C.acfFields && C.acfFields[ r.wc_key ] ) || r.wc_key;
		}
		if ( r.wc_kind === 'fixed' ) {
			return '"' + r.wc_key + '"';
		}
		return r.wc_key;
	}

	function odooLabel( r ) {
		var cat = state.catalogs[ r.odoo_model ];
		if ( ! cat || ! r.odoo_field ) {
			return '';
		}
		var list = ( cat.fields || [] ).concat( cat.binary || [] );
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].name === r.odoo_field ) {
				return list[ i ].label || '';
			}
		}
		return '';
	}

	function side( system, label, code ) {
		return '<span class="erp7sync-fm-flow__side"><span class="erp7sync-fm-flow__sys">' + esc( system ) + '</span> ' +
			esc( label ) + ( code ? ' <code class="erp7sync-map-grid__code">' + esc( code ) + '</code>' : '' ) + '</span>';
	}

	function flow( r ) {
		var label = odooLabel( r );
		var odoo = side( S.odoo, label || r.odoo_field || S.emptySlot, label ? r.odoo_field : '' );
		var wc = side( r.wc_level === 'variation' ? S.badgeVariation : S.wooCommerce, wcLabel( r ), r.wc_kind === 'acf' && C.acfFields && C.acfFields[ r.wc_key ] ? r.wc_key : '' );
		var arrow = '<span class="erp7sync-fm-flow__arrow" aria-hidden="true">→</span><span class="screen-reader-text">' + esc( S.to ) + '</span>';
		return r.direction === 'export' ? wc + arrow + odoo : odoo + arrow + wc;
	}

	function conditionSummary( r ) {
		if ( ! r.condEnabled ) {
			return '';
		}
		var parts = r.conds.filter( function ( c ) {
			return c.path;
		} ).map( function ( c ) {
			var text = c.path + ' ' + ( ( C.operators && C.operators[ c.cmp ] ) || c.cmp );
			return valueless( c.cmp ) ? text : text + ' ' + c.value;
		} );
		if ( ! parts.length ) {
			return '';
		}
		return S.conditionLabel.replace( '%s', parts.join( ' ' + ( r.condOp === 'or' ? S.joinOr : S.joinAnd ) + ' ' ) );
	}

	function tag( text, tone ) {
		return '<span class="erp7sync-fm-tag' + ( tone ? ' ' + tone : '' ) + '">' + esc( text ) + '</span>';
	}

	function tags( r ) {
		var out = '';
		if ( ! r.enabled ) {
			out += tag( S.off, 'is-off' );
		}
		out += tag( r.direction === 'export' ? S.dirExport : S.dirImport, 'is-accent' );
		out += tag( ( S.kindBadge && S.kindBadge[ r.wc_kind ] ) || r.wc_kind, '' );
		if ( r.odoo_kind === 'custom' ) {
			out += tag( S.badgeOdooCustom, '' );
		}
		if ( prefixApplies( r ) && r.prefix ) {
			out += tag( S.prefixTag.replace( '%s', r.prefix ), '' );
		}
		if ( r.direction === 'export' && r.create_only ) {
			out += tag( S.badgeCreateOnly, '' );
		}
		var cond = conditionSummary( r );
		if ( cond ) {
			out += '<span class="erp7sync-fm-cond"><span class="dashicons dashicons-filter" aria-hidden="true"></span>' + esc( cond ) + '</span>';
		}
		return out;
	}

	function options( list, value ) {
		return list.map( function ( o ) {
			return '<option value="' + esc( o[ 0 ] ) + '"' + ( String( o[ 0 ] ) === String( value ) ? ' selected' : '' ) + ( o[ 2 ] ? ' disabled' : '' ) + '>' + esc( o[ 1 ] ) + '</option>';
		} ).join( '' );
	}

	function field( id, label, control ) {
		return '<div class="erp7sync-fm-field"><label for="' + esc( id ) + '">' + esc( label ) + '</label>' + control + '</div>';
	}

	function selectEl( id, key, list, value, disabled ) {
		return '<select id="' + esc( id ) + '" data-key="' + key + '"' + ( disabled ? ' disabled' : '' ) + '>' + options( list, value ) + '</select>';
	}

	function inputEl( id, key, value, placeholder, listId ) {
		return '<input type="text" id="' + esc( id ) + '" data-key="' + key + '" value="' + esc( value ) + '"' +
			( placeholder ? ' placeholder="' + esc( placeholder ) + '"' : '' ) +
			( listId ? ' list="' + esc( listId ) + '"' : '' ) + ' autocomplete="off">';
	}

	// One condition's controls: the same elements, told apart by their index.
	function condInputEl( id, key, idx, value, placeholder ) {
		return inputEl( id, 'cond-' + key, value, placeholder ).replace( '<input ', '<input data-idx="' + idx + '" ' );
	}

	function condSelectEl( id, key, idx, list, value ) {
		return selectEl( id, 'cond-' + key, list, value ).replace( '<select ', '<select data-idx="' + idx + '" ' );
	}

	function conditionsBlock( r, p ) {
		var ops = Object.keys( C.operators || {} ).map( function ( k ) {
			return [ k, C.operators[ k ] ];
		} );
		var html = '<div class="erp7sync-fm-conditions">';
		if ( r.conds.length > 1 ) {
			html += '<div class="erp7sync-fm-grid erp7sync-fm-grid--condition">' +
				field( p + 'condOp', S.conditionMatch, selectEl( p + 'condOp', 'condOp', [ [ 'and', S.matchAll ], [ 'or', S.matchAny ] ], r.condOp ) ) +
			'</div>';
		}
		r.conds.forEach( function ( c, i ) {
			var q = p + 'cond' + i + '-';
			// Between two conditions, say how they combine, so the boxes read as one rule.
			if ( i > 0 ) {
				html += '<div class="erp7sync-fm-join" aria-hidden="true">' + esc( r.condOp === 'or' ? S.joinOr : S.joinAnd ) + '</div>';
			}
			html += '<div class="erp7sync-fm-grid erp7sync-fm-clause">' +
				field( q + 'path', S.conditionPath, condInputEl( q + 'path', 'path', i, c.path, r.direction === 'export' ? 'categories' : 'categ_id' ) ) +
				field( q + 'cmp', S.operator, condSelectEl( q + 'cmp', 'cmp', i, ops, c.cmp ) ) +
				( valueless( c.cmp ) ? '<div class="erp7sync-fm-field"></div>' : field( q + 'value', c.cmp === 'in' ? S.valuesCommaSeparated : S.value, condInputEl( q + 'value', 'value', i, c.value ) ) ) +
				( r.conds.length > 1 ? '<button type="button" class="button-link erp7sync-fm-remove erp7sync-fm-clause__remove" data-act="remove-cond" data-idx="' + i + '"><span class="dashicons dashicons-trash" aria-hidden="true"></span>' + esc( S.removeCondition ) + '</button>' : '' ) +
			'</div>';
		} );
		html += '<p class="erp7sync-fm-add-cond"><button type="button" class="button" data-act="add-cond"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' + esc( S.addCondition ) + '</button></p>';
		html += '<p class="description">' + esc( r.direction === 'export' ? S.conditionHelpExport : S.conditionHelpImport ) + '</p>';
		return html + '</div>';
	}

	function ruleRow( r ) {
		return '<div class="erp7sync-setting-row erp7sync-fm-rule' + ( r.enabled ? '' : ' is-off' ) + '" data-id="' + esc( r.id ) + '">' +
			'<div class="erp7sync-setting-row__text">' +
				'<span class="erp7sync-setting-row__label erp7sync-fm-flow">' + flow( r ) + '</span>' +
				'<span class="erp7sync-setting-row__desc erp7sync-fm-tags">' + tags( r ) + '</span>' +
			'</div>' +
			'<div class="erp7sync-setting-row__control">' +
				'<label class="erp7sync-fm-switch" title="' + esc( S.enabled ) + '"><input type="checkbox" data-act="toggle"' + ( r.enabled ? ' checked' : '' ) + '><span class="screen-reader-text">' + esc( S.enabled ) + '</span></label>' +
				'<button type="button" class="button" data-act="edit">' + esc( S.edit ) + '</button>' +
				'<button type="button" class="button-link erp7sync-fm-remove" data-act="remove">' + esc( S.remove ) + '</button>' +
			'</div>' +
		'</div>';
	}

	function wcFieldControl( r, p ) {
		var id = p + 'wc_key';
		var list = [ [ '', S.selectPlaceholder ] ];
		if ( r.wc_kind === 'standard' ) {
			var sf = standardFields( r.wc_level );
			Object.keys( sf ).forEach( function ( k ) {
				list.push( [ k, sf[ k ].label ] );
			} );
			return field( id, S.wcField, selectEl( id, 'wc_key', list, r.wc_key ) );
		}
		if ( r.wc_kind === 'media' ) {
			var mt = mediaTargets( r.wc_level );
			Object.keys( mt ).forEach( function ( k ) {
				list.push( [ k, mt[ k ] ] );
			} );
			return field( id, S.mediaTarget, selectEl( id, 'wc_key', list, r.wc_key ) );
		}
		if ( r.wc_kind === 'acf' ) {
			var acf = C.acfFields || {};
			var keys = Object.keys( acf );
			if ( ! keys.length ) {
				return field( id, S.acfField, inputEl( id, 'wc_key', r.wc_key, 'field_name' ) );
			}
			keys.forEach( function ( k ) {
				list.push( [ k, acf[ k ] + ' (' + k + ')' ] );
			} );
			return field( id, S.acfField, selectEl( id, 'wc_key', list, r.wc_key ) );
		}
		if ( r.wc_kind === 'fixed' ) {
			return field( id, S.fixedValue, inputEl( id, 'wc_key', r.wc_key, S.fixedPlaceholder ) + '<p class="description">' + esc( S.fixedHelp ) + '</p>' );
		}
		return field( id, S.metaKey, inputEl( id, 'wc_key', r.wc_key, '_my_custom_field', 'erp7sync-fm-meta-' + r.wc_level ) );
	}

	function ensureCatalog( model, refresh ) {
		var current = state.catalogs[ model ];
		if ( current && current.status === 'loading' ) {
			return;
		}
		if ( current && current.status === 'ready' && ! refresh ) {
			return;
		}
		state.catalogs[ model ] = {
			fields: current ? current.fields || [] : [],
			binary: current ? current.binary || [] : [],
			status: 'loading'
		};
		$.post( erp7sync_ajax.ajax_url, {
			action: 'erp7sync_fm_odoo_fields',
			nonce: erp7sync_ajax.nonce,
			model: model,
			refresh: refresh ? 1 : 0
		} ).done( function ( res ) {
			if ( res && res.success && res.data ) {
				state.catalogs[ model ] = { fields: res.data.fields || [], binary: res.data.binary || [], status: 'ready' };
			} else {
				state.catalogs[ model ] = { fields: [], binary: [], status: 'error', message: ( res && res.data && res.data.message ) || S.fieldsUnavailable };
			}
		} ).fail( function () {
			state.catalogs[ model ] = { fields: [], binary: [], status: 'error', message: S.fieldsUnavailable };
		} ).always( renderKeepFocus );
	}

	function ttypeOf( model, name, media ) {
		var cat = state.catalogs[ model ];
		if ( ! cat ) {
			return media ? 'binary' : '';
		}
		var list = media ? cat.binary || [] : cat.fields || [];
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].name === name ) {
				return list[ i ].ttype || '';
			}
		}
		return media ? 'binary' : '';
	}

	function odooFieldControl( r, p ) {
		var id = p + 'odoo_field';
		var label = r.wc_kind === 'media' ? S.odooImageField : S.odooField;
		var cat = state.catalogs[ r.odoo_model ];
		var refresh = '<button type="button" class="button-link erp7sync-fm-refresh" data-act="refresh-fields" data-model="' + esc( r.odoo_model ) + '"><span class="dashicons dashicons-update" aria-hidden="true"></span>' + esc( S.refreshFields ) + '</button>';
		if ( ! cat || cat.status === 'loading' ) {
			if ( ! cat ) {
				window.setTimeout( function () {
					ensureCatalog( r.odoo_model, false );
				}, 0 );
			}
			return field( id, label, '<select id="' + esc( id ) + '" disabled><option>' + esc( S.loadingFields ) + '</option></select>' );
		}
		if ( cat.status === 'error' ) {
			return field( id, label, inputEl( id, 'odoo_field', r.odoo_field, r.odoo_kind === 'custom' ? 'x_studio_material' : 'hs_code' ) +
				'<p class="description is-error">' + esc( cat.message || S.fieldsUnavailable ) + ' ' + refresh + '</p>' );
		}
		var source = r.wc_kind === 'media' ? cat.binary || [] : cat.fields || [];
		var list = [ [ '', S.selectPlaceholder ] ];
		var found = false;
		source.forEach( function ( f ) {
			var custom = f.name.indexOf( 'x_' ) === 0;
			if ( ( r.odoo_kind === 'custom' ) !== custom ) {
				return;
			}
			var importOnly = r.direction === 'export' && f.writable === false;
			if ( f.name === r.odoo_field ) {
				found = true;
			}
			list.push( [ f.name, f.label + ' (' + f.name + ')' + ( importOnly ? ' — ' + S.importOnly : '' ), importOnly ] );
		} );
		if ( r.odoo_field && ! found ) {
			list.push( [ r.odoo_field, r.odoo_field + ' — ' + S.notFoundInOdoo ] );
		}
		if ( list.length === 1 ) {
			list[ 0 ][ 1 ] = r.odoo_kind === 'custom' ? S.noCustomFields : S.noFields;
		}
		return field( id, label, selectEl( id, 'odoo_field', list, r.odoo_field ) + '<p class="description">' + refresh + '</p>' );
	}

	function editorActions( r ) {
		var ok = complete( r );
		return ( ok ? '<button type="button" class="button" data-act="done">' + esc( S.done ) + '</button>' : '' ) +
			'<button type="button" class="button-link" data-act="cancel">' + esc( ok ? S.cancel : S.discard ) + '</button>';
	}

	function editor( r ) {
		var p = 'erp7sync-fm-' + r.id + '-';
		var kinds = [ [ 'standard', S.kindStandard ], [ 'meta', S.kindMeta ] ];
		if ( C.acfActive || r.wc_kind === 'acf' ) {
			kinds.push( [ 'acf', S.kindAcf ] );
		}
		// Only where there is somewhere to put an image: an order has none.
		if ( S.hasMedia || r.wc_kind === 'media' ) {
			kinds.push( [ 'media', S.kindMedia ] );
		}
		// A value typed once and sent with every record ("Always set"), or only
		// with those that meet the condition below ("Set when").
		kinds.push( [ 'fixed', S.kindFixed ] );
		var html = '<div class="erp7sync-fm-editor" data-id="' + esc( r.id ) + '">';
		html += '<div class="erp7sync-fm-editor__head"><h4>' + esc( state.snapshot ? S.editMapping : S.newMapping ) + '</h4>' +
			'<label class="erp7sync-fm-inline-check"><input type="checkbox" data-key="enabled"' + ( r.enabled ? ' checked' : '' ) + '> ' + esc( S.enabled ) + '</label></div>';
		html += '<div class="erp7sync-fm-grid">' +
			field( p + 'direction', S.syncDirection, selectEl( p + 'direction', 'direction', [ [ 'import', S.dirImport ], [ 'export', S.dirExport ] ], r.direction, r.wc_kind === 'fixed' ) ) +
		'</div>';
		html += '<p class="erp7sync-fm-section">' + esc( S.wooCommerce ) + '</p>';
		html += '<div class="erp7sync-fm-grid">' +
			field( p + 'wc_level', S.wcLevel, selectEl( p + 'wc_level', 'wc_level', levelChoices(), r.wc_level, levelChoices().length < 2 ) ) +
			field( p + 'wc_kind', S.wcFieldType, selectEl( p + 'wc_kind', 'wc_kind', kinds, r.wc_kind ) ) +
			wcFieldControl( r, p ) +
			( prefixApplies( r ) ? field( p + 'prefix', S.prefix, inputEl( p + 'prefix', 'prefix', r.prefix, 'WRC-' ) + '<p class="description">' + esc( S.prefixHelp ) + '</p>' ) : '' ) +
		'</div>';
		html += '<p class="erp7sync-fm-section">' + esc( S.odoo ) + '</p>';
		html += '<div class="erp7sync-fm-grid">' +
			field( p + 'odoo_model', S.odooModel, selectEl( p + 'odoo_model', 'odoo_model', modelChoices(), r.odoo_model, modelChoices().length < 2 || r.wc_level === 'variation' ) ) +
			field( p + 'odoo_kind', S.odooFieldType, selectEl( p + 'odoo_kind', 'odoo_kind', [ [ 'standard', S.odooKindStandard ], [ 'custom', S.odooKindCustom ] ], r.odoo_kind ) ) +
			odooFieldControl( r, p ) +
		'</div>';
		html += '<div class="erp7sync-fm-preview"><span class="erp7sync-fm-section erp7sync-fm-preview__label">' + esc( S.preview ) + '</span><span class="erp7sync-fm-flow">' + flow( r ) + '</span></div>';
		if ( r.direction === 'export' ) {
			html += '<div class="erp7sync-fm-option"><label class="erp7sync-fm-inline-check"><input type="checkbox" data-key="create_only"' + ( r.create_only ? ' checked' : '' ) + '> ' + esc( S.createOnly ) + '</label>' +
				'<p class="description">' + esc( S.createOnlyHelp ) + '</p></div>';
		}
		html += '<div class="erp7sync-fm-option"><label class="erp7sync-fm-inline-check"><input type="checkbox" data-key="condEnabled"' + ( r.condEnabled ? ' checked' : '' ) + '> ' + esc( S.optionalCondition ) + '</label></div>';
		if ( r.condEnabled ) {
			html += conditionsBlock( r, p );
		}
		html += '<div class="erp7sync-fm-editor__actions"><span class="erp7sync-fm-editor__main">' + editorActions( r ) + '</span>' +
			'<button type="button" class="button-link erp7sync-fm-remove" data-act="remove">' + esc( S.remove ) + '</button></div>';
		html += '</div>';
		return html;
	}

	function footer() {
		var current = state.editingId ? findRule( state.editingId ) : null;
		var blocked = !! ( current && ! complete( current ) );
		return '<button type="button" class="button" data-act="add"' + ( blocked ? ' disabled' : '' ) + '><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' + esc( S.addMapping ) + '</button>' +
			( blocked ? '<p class="description">' + esc( S.addAnotherHint ) + '</p>' : '' );
	}

	function render() {
		var html = '<div class="erp7sync-fm-list">';
		if ( ! state.rules.length ) {
			html += '<p class="erp7sync-fm-empty">' + esc( S.emptyRules ) + '</p>';
		}
		state.rules.forEach( function ( r ) {
			html += state.editingId === r.id ? editor( r ) : ruleRow( r );
		} );
		html += '</div><div class="erp7sync-fm-footer">' + footer() + '</div>';
		content.innerHTML = html;
		renderSaveBar();
	}

	function renderKeepFocus() {
		var active = document.activeElement && document.activeElement.id;
		render();
		if ( active ) {
			var el = document.getElementById( active );
			if ( el ) {
				el.focus();
			}
		}
	}

	function renderSaveBar() {
		var dirty = isDirty();
		var html = '<button type="button" class="button button-primary" data-act="save"' + ( dirty && ! state.saving ? '' : ' disabled' ) + '>' + esc( state.saving ? S.saving : S.save ) + '</button>';
		if ( dirty && ! state.saving ) {
			html += '<button type="button" class="button-link" data-act="discard-all">' + esc( S.discardChanges ) + '</button>';
		}
		// A failed save leaves the changes unsaved, so its message has to win
		// over "unsaved changes" or the failure would look like nothing happened.
		if ( state.notice ) {
			html += '<span class="erp7sync-fm-notice is-' + state.notice.tone + '" role="' + ( state.notice.tone === 'error' ? 'alert' : 'status' ) + '">' + esc( state.notice.text ) + '</span>';
		} else if ( dirty && ! state.saving ) {
			html += '<span class="erp7sync-fm-status">' + esc( S.unsaved ) + '</span>';
		}
		bar.innerHTML = html;
	}

	function refreshLive( r ) {
		var card = content.querySelector( '.erp7sync-fm-editor[data-id="' + ( window.CSS && CSS.escape ? CSS.escape( r.id ) : r.id ) + '"]' );
		if ( card ) {
			var pv = card.querySelector( '.erp7sync-fm-preview .erp7sync-fm-flow' );
			if ( pv ) {
				pv.innerHTML = flow( r );
			}
			var main = card.querySelector( '.erp7sync-fm-editor__main' );
			if ( main ) {
				main.innerHTML = editorActions( r );
			}
		}
		var foot = content.querySelector( '.erp7sync-fm-footer' );
		if ( foot ) {
			foot.innerHTML = footer();
		}
		renderSaveBar();
	}

	function addRule() {
		var current = state.editingId ? findRule( state.editingId ) : null;
		if ( current && ! complete( current ) ) {
			return;
		}
		uid++;
		var r = decorate( {
			id: 'new' + Date.now().toString( 36 ) + uid,
			enabled: true,
			direction: 'import',
			wc_level: defaultLevel(),
			wc_kind: 'meta',
			wc_key: '',
			odoo_model: C.models[ defaultLevel() ],
			odoo_field: '',
			odoo_ttype: '',
			condition: null,
			prefix: '',
			create_only: false
		} );
		state.rules.push( r );
		state.editingId = r.id;
		state.snapshot = null;
		render();
		var first = document.getElementById( 'erp7sync-fm-' + r.id + '-direction' );
		if ( first ) {
			first.focus();
		}
	}

	function openEditor( id ) {
		var current = state.editingId ? findRule( state.editingId ) : null;
		if ( current && current.id !== id && ! complete( current ) ) {
			state.rules.splice( state.rules.indexOf( current ), 1 );
		}
		var r = findRule( id );
		if ( ! r ) {
			return;
		}
		state.snapshot = JSON.stringify( r );
		state.editingId = id;
		render();
	}

	function cancelEditing() {
		var r = findRule( state.editingId );
		if ( r ) {
			if ( state.snapshot ) {
				state.rules[ state.rules.indexOf( r ) ] = JSON.parse( state.snapshot );
			} else {
				state.rules.splice( state.rules.indexOf( r ), 1 );
			}
		}
		state.editingId = null;
		state.snapshot = null;
		render();
	}

	function removeRule( id ) {
		var r = findRule( id );
		if ( ! r ) {
			return;
		}
		state.rules.splice( state.rules.indexOf( r ), 1 );
		if ( state.editingId === id ) {
			state.editingId = null;
			state.snapshot = null;
		}
		render();
	}

	function showNotice( tone, text ) {
		state.notice = { tone: tone, text: text };
		window.clearTimeout( state.noticeTimer );
		state.noticeTimer = window.setTimeout( function () {
			state.notice = null;
			renderSaveBar();
		}, 6000 );
	}

	function save() {
		if ( state.saving ) {
			return;
		}
		state.saving = true;
		renderSaveBar();
		$.post( erp7sync_ajax.ajax_url, {
			action: 'erp7sync_fm_save',
			nonce: erp7sync_ajax.nonce,
			entity: C.entity,
			rules: JSON.stringify( state.rules.filter( complete ).map( strip ) )
		} ).done( function ( res ) {
			if ( res && res.success && res.data && Array.isArray( res.data.rules ) ) {
				state.saved = res.data.rules;
				state.rules = res.data.rules.map( decorate );
				state.baseline = JSON.stringify( state.rules.map( strip ) );
				state.editingId = null;
				state.snapshot = null;
				showNotice( 'success', res.data.message || S.saved );
			} else {
				showNotice( 'error', ( res && res.data && res.data.message ) || S.saveFailed );
			}
		} ).fail( function () {
			showNotice( 'error', S.saveFailed );
		} ).always( function () {
			state.saving = false;
			render();
		} );
	}

	function update( el, rerender ) {
		var r = findRule( $( el ).closest( '[data-id]' ).attr( 'data-id' ) );
		if ( ! r ) {
			return;
		}
		var key = el.getAttribute( 'data-key' );
		var value = el.type === 'checkbox' ? el.checked : el.value;
		if ( key.indexOf( 'cond-' ) === 0 ) {
			var clause = r.conds[ parseInt( el.getAttribute( 'data-idx' ), 10 ) ];
			if ( clause ) {
				clause[ key.slice( 5 ) ] = value;
			}
			if ( rerender ) {
				renderKeepFocus();
			} else {
				refreshLive( r );
			}
			return;
		}
		if ( key === 'condEnabled' && value && ! r.conds.length ) {
			r.conds.push( { path: '', cmp: 'eq', value: '' } );
		}
		if ( key === 'wc_level' && r.wc_level !== value ) {
			r.wc_key = '';
			if ( C.models[ value ] && C.models[ value ] !== r.odoo_model ) {
				r.odoo_model = C.models[ value ];
				r.odoo_field = '';
				r.odoo_ttype = '';
			}
		}
		if ( key === 'wc_kind' && r.wc_kind !== value ) {
			if ( ( value === 'media' ) !== ( r.wc_kind === 'media' ) ) {
				r.odoo_field = '';
				r.odoo_ttype = '';
			}
			r.wc_key = '';
			if ( value === 'fixed' ) {
				r.direction = 'export';
			}
		}
		if ( ( key === 'odoo_model' && r.odoo_model !== value ) || ( key === 'odoo_kind' && r.odoo_kind !== value ) ) {
			r.odoo_field = '';
			r.odoo_ttype = '';
		}
		r[ key ] = value;
		if ( key === 'odoo_field' ) {
			r.odoo_ttype = ttypeOf( r.odoo_model, value, r.wc_kind === 'media' );
		}
		if ( rerender ) {
			renderKeepFocus();
		} else {
			refreshLive( r );
		}
	}

	$( root ).on( 'click', '[data-act]', function () {
		var act = this.getAttribute( 'data-act' );
		var id = $( this ).closest( '[data-id]' ).attr( 'data-id' );
		switch ( act ) {
			case 'add':
				addRule();
				break;
			case 'edit':
				openEditor( id );
				break;
			case 'done':
				state.editingId = null;
				state.snapshot = null;
				render();
				break;
			case 'cancel':
				cancelEditing();
				break;
			case 'remove':
				removeRule( id );
				break;
			case 'add-cond':
			case 'remove-cond':
				var editing = findRule( id );
				if ( editing ) {
					if ( act === 'add-cond' ) {
						editing.conds.push( { path: '', cmp: 'eq', value: '' } );
					} else {
						editing.conds.splice( parseInt( this.getAttribute( 'data-idx' ), 10 ), 1 );
					}
					render();
				}
				break;
			case 'refresh-fields':
				ensureCatalog( this.getAttribute( 'data-model' ), true );
				render();
				break;
			case 'save':
				save();
				break;
			case 'discard-all':
				state.rules = state.saved.map( decorate );
				state.editingId = null;
				state.snapshot = null;
				render();
				break;
		}
	} );

	$( root ).on( 'change', '[data-act="toggle"]', function () {
		var r = findRule( $( this ).closest( '[data-id]' ).attr( 'data-id' ) );
		if ( r ) {
			r.enabled = this.checked;
			render();
		}
	} );

	// Selects and checkboxes change the shape of the form, so the editor redraws.
	// Text inputs only update the preview while typing: redrawing on blur would
	// swallow the click that caused the blur.
	$( root ).on( 'change', 'select[data-key], input[type="checkbox"][data-key]', function () {
		update( this, true );
	} );
	$( root ).on( 'input', 'input[type="text"][data-key]', function () {
		update( this, false );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( isDirty() ) {
			e.preventDefault();
			e.returnValue = S.leaveWarning;
		}
	} );

	render();
}( jQuery ) );
