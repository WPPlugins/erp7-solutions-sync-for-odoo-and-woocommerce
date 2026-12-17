<?php
/**
 * Product and category translations from Odoo, for shops that run WPML or
 * Polylang.
 *
 * Odoo keeps every product name and description, and every category name, in
 * each language it has active. A multilingual shop sells the same product in
 * several languages, each a linked copy of the original. When this is on, the
 * product import asks the connector for the text in the shop's other
 * languages (one Odoo read per language per batch) and writes it into those
 * copies, making the copies when they do not exist yet.
 *
 * The copies are WooCommerce products of their own, but they are never
 * separate products as far as Odoo is concerned:
 *
 * - They carry none of the Odoo id meta. Every lookup the plugin makes by Odoo
 *   id (import, stock and price sync, Compare with Odoo) keeps finding the
 *   original only. wpml-config.xml and the Polylang filters below stop the
 *   multilingual plugins copying those ids across.
 * - Saving one never exports it to Odoo (see ERP7Sync_Product_Sync::sync_product).
 * - An order for one is sent to Odoo as the original product
 *   (erp7sync_ml_order_item_source()).
 *
 * Price, stock, SKU and variations stay in step between the languages through
 * WooCommerce Multilingual (WPML) or Polylang for WooCommerce, which is why a
 * product copy is only made where one of them is active. Categories need
 * neither: free WPML and Polylang translate them.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Odoo id meta a translated copy must never carry. */
function erp7sync_ml_private_post_meta() {
	return array(
		'_odoo_product_id',
		'_odoo_variation_id',
		'_odoo_synced',
		'_odoo_category_id',
		'_erp7sync_product_id',
		'_erp7sync_variation_id',
		'_erp7sync_odoo_payload_hash',
		'_erp7sync_assigned_cats',
		'_erp7sync_imported',
		'_erp7sync_awaiting_price',
		'_erp7sync_last_synced',
	);
}

/** Odoo id meta a translated category must never carry. */
function erp7sync_ml_private_term_meta() {
	return array( '_odoo_category_id', '_erp7sync_category_model' );
}

/**
 * Which multilingual plugin this shop runs: 'polylang', 'wpml' or ''.
 *
 * Polylang is asked first because it also answers WPML's filters, for
 * compatibility with plugins written for WPML.
 *
 * @return string
 */
function erp7sync_ml_provider() {
	$provider = '';
	if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' ) ) {
		$provider = 'polylang';
	} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_active_languages' ) ) {
		$provider = 'wpml';
	}
	/**
	 * Which multilingual plugin the translations go through.
	 *
	 * @param string $provider 'polylang', 'wpml' or '' for none.
	 */
	$provider = (string) apply_filters( 'erp7sync_multilingual_provider', $provider );
	return in_array( $provider, array( 'polylang', 'wpml' ), true ) ? $provider : '';
}

/** The multilingual plugin's name, as a merchant knows it. */
function erp7sync_ml_provider_label( $provider = null ) {
	$provider = null === $provider ? erp7sync_ml_provider() : $provider;
	if ( 'wpml' === $provider ) {
		return 'WPML';
	}
	return 'polylang' === $provider ? 'Polylang' : '';
}

/**
 * Whether product copies can be made: WooCommerce Multilingual with WPML,
 * Polylang for WooCommerce with Polylang. Without them a translated product
 * would need a SKU, price, stock and variations of its own that nothing keeps
 * in step, so only categories are translated.
 *
 * @return bool
 */
function erp7sync_ml_products_translatable() {
	$provider = erp7sync_ml_provider();
	$ok       = false;
	if ( 'wpml' === $provider ) {
		$ok = defined( 'WCML_VERSION' ) || class_exists( 'woocommerce_wpml' );
	} elseif ( 'polylang' === $provider ) {
		$ok = defined( 'PLLWC_VERSION' ) || function_exists( 'PLLWC' );
		$ok = $ok && function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( 'product' );
	}
	/**
	 * Whether product copies may be made in the shop's other languages.
	 *
	 * @param bool   $ok       Whether the WooCommerce add-on is active.
	 * @param string $provider 'polylang' or 'wpml'.
	 */
	return (bool) apply_filters( 'erp7sync_multilingual_products_translatable', $ok, $provider );
}

/** Whether categories can be translated: product_cat is a translated taxonomy. */
function erp7sync_ml_categories_translatable() {
	$provider = erp7sync_ml_provider();
	if ( 'polylang' === $provider ) {
		return function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( 'product_cat' );
	}
	if ( 'wpml' === $provider ) {
		return (bool) apply_filters( 'wpml_is_translated_taxonomy', true, 'product_cat' );
	}
	return false;
}

/**
 * The shop's languages.
 *
 * @return array<int,array{code:string,locale:string,name:string,default:bool}>
 */
function erp7sync_ml_languages() {
	$provider = erp7sync_ml_provider();
	$out      = array();
	if ( 'polylang' === $provider ) {
		$default = (string) pll_default_language( 'slug' );
		$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
		$names   = (array) pll_languages_list( array( 'fields' => 'name' ) );
		foreach ( $slugs as $i => $slug ) {
			$out[] = array(
				'code'    => (string) $slug,
				'locale'  => isset( $locales[ $i ] ) ? (string) $locales[ $i ] : '',
				'name'    => isset( $names[ $i ] ) ? (string) $names[ $i ] : (string) $slug,
				'default' => (string) $slug === $default,
			);
		}
	} elseif ( 'wpml' === $provider ) {
		$default = (string) apply_filters( 'wpml_default_language', null );
		foreach ( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) as $code => $lang ) {
			$lang  = (array) $lang;
			$code  = (string) ( $lang['code'] ?? $code );
			$out[] = array(
				'code'    => $code,
				'locale'  => (string) ( $lang['default_locale'] ?? '' ),
				'name'    => (string) ( $lang['native_name'] ?? ( $lang['translated_name'] ?? $code ) ),
				'default' => $code === $default,
			);
		}
	}
	return $out;
}

/** The shop's default language code, or ''. */
function erp7sync_ml_default_language() {
	foreach ( erp7sync_ml_languages() as $lang ) {
		if ( $lang['default'] ) {
			return $lang['code'];
		}
	}
	return '';
}

/**
 * The shop language each Odoo language goes to, for the languages the merchant
 * paired. The default language is never in it: the import itself writes that.
 *
 * @return array<string,string> Shop language code => Odoo language code.
 */
function erp7sync_ml_language_pairs() {
	if ( 'yes' !== erp7sync_get_setting( 'product_import_translations', 'no' ) || '' === erp7sync_ml_provider() ) {
		return array();
	}
	$saved   = erp7sync_get_setting( 'product_import_translation_langs', array() );
	$saved   = is_array( $saved ) ? $saved : array();
	$own     = function_exists( 'erp7sync_get_odoo_lang' ) ? (string) erp7sync_get_odoo_lang() : '';
	$pairs   = array();
	foreach ( erp7sync_ml_languages() as $lang ) {
		if ( $lang['default'] ) {
			continue;
		}
		$odoo = isset( $saved[ $lang['code'] ] ) ? erp7sync_odoo_lang_code( (string) $saved[ $lang['code'] ] ) : '';
		if ( '' !== $odoo && $odoo !== $own ) {
			$pairs[ $lang['code'] ] = $odoo;
		}
	}
	return $pairs;
}

/**
 * The Odoo language a shop language most likely is, from its locale: fr_FR
 * for fr_FR, then the first Odoo language of the same base (fr_BE for fr).
 *
 * @param string   $locale     Shop language locale.
 * @param string[] $odoo_codes Odoo's active language codes.
 * @return string '' when none fits.
 */
function erp7sync_ml_guess_odoo_lang( $locale, array $odoo_codes ) {
	$locale = (string) $locale;
	if ( '' === $locale ) {
		return '';
	}
	if ( in_array( $locale, $odoo_codes, true ) ) {
		return $locale;
	}
	$base = strtolower( (string) strtok( $locale, '_' ) );
	foreach ( $odoo_codes as $code ) {
		if ( strtolower( (string) strtok( (string) $code, '_' ) ) === $base ) {
			return (string) $code;
		}
	}
	return '';
}

// --- posts -------------------------------------------------------------------

/** A post's language, or ''. */
function erp7sync_ml_post_language( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return '';
	}
	$provider = erp7sync_ml_provider();
	if ( 'polylang' === $provider ) {
		return (string) pll_get_post_language( $post_id, 'slug' );
	}
	if ( 'wpml' === $provider ) {
		$details = apply_filters( 'wpml_post_language_details', null, $post_id );
		return is_array( $details ) && ! empty( $details['language_code'] ) ? (string) $details['language_code'] : '';
	}
	return '';
}

/** The post's translation in a language, or 0. */
function erp7sync_ml_post_translation( $post_id, $lang ) {
	$post_id  = absint( $post_id );
	$provider = erp7sync_ml_provider();
	if ( ! $post_id || '' === (string) $lang ) {
		return 0;
	}
	if ( 'polylang' === $provider ) {
		return absint( pll_get_post( $post_id, (string) $lang ) );
	}
	if ( 'wpml' === $provider ) {
		$type = get_post_type( $post_id );
		$id   = apply_filters( 'wpml_object_id', $post_id, $type ? $type : 'post', false, (string) $lang );
		return absint( $id );
	}
	return 0;
}

/**
 * The original of a translated post: its translation in the default language.
 * A post that is not a translation (or a shop without either plugin) is its
 * own original.
 *
 * @param int $post_id Post id.
 * @return int
 */
function erp7sync_ml_source_post_id( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || '' === erp7sync_ml_provider() ) {
		return $post_id;
	}
	$default = erp7sync_ml_default_language();
	$lang    = erp7sync_ml_post_language( $post_id );
	if ( '' === $default || '' === $lang || $lang === $default ) {
		return $post_id;
	}
	$source = erp7sync_ml_post_translation( $post_id, $default );
	return $source ? $source : $post_id;
}

/**
 * Whether a product (or a variation's product) is a translated copy: in
 * another language than the default, with an original in the default one.
 *
 * @param int $post_id Product or variation id.
 * @return bool
 */
function erp7sync_ml_is_translation( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || '' === erp7sync_ml_provider() ) {
		return false;
	}
	if ( 'product_variation' === get_post_type( $post_id ) ) {
		$parent = (int) wp_get_post_parent_id( $post_id );
		$post_id = $parent ? $parent : $post_id;
	}
	return erp7sync_ml_source_post_id( $post_id ) !== $post_id;
}

/**
 * Put a post in a language and link it to its original.
 *
 * @param int    $original_id Post in the default language.
 * @param int    $post_id     The translation.
 * @param string $lang        Its language.
 */
function erp7sync_ml_link_post( $original_id, $post_id, $lang ) {
	$original_id = absint( $original_id );
	$post_id     = absint( $post_id );
	$provider    = erp7sync_ml_provider();
	if ( ! $original_id || ! $post_id ) {
		return;
	}
	if ( 'polylang' === $provider ) {
		$default = erp7sync_ml_default_language();
		if ( '' === (string) pll_get_post_language( $original_id ) && '' !== $default ) {
			pll_set_post_language( $original_id, $default );
		}
		pll_set_post_language( $post_id, (string) $lang );
		$group          = (array) pll_get_post_translations( $original_id );
		$group[ $lang ] = $post_id;
		pll_save_post_translations( $group );
		return;
	}
	if ( 'wpml' === $provider ) {
		$type    = 'post_' . get_post_type( $original_id );
		$details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $original_id, 'element_type' => $type ) );
		$trid    = is_object( $details ) && ! empty( $details->trid ) ? $details->trid : apply_filters( 'wpml_element_trid', null, $original_id, $type );
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $post_id,
				'element_type'         => $type,
				'trid'                 => $trid,
				'language_code'        => (string) $lang,
				'source_language_code' => erp7sync_ml_default_language(),
			)
		);
	}
}

// --- categories --------------------------------------------------------------

/** A category term's translation in a language, or 0. */
function erp7sync_ml_term_translation( $term_id, $lang ) {
	$term_id  = absint( $term_id );
	$provider = erp7sync_ml_provider();
	if ( ! $term_id ) {
		return 0;
	}
	if ( 'polylang' === $provider ) {
		return absint( pll_get_term( $term_id, (string) $lang ) );
	}
	if ( 'wpml' === $provider ) {
		return absint( apply_filters( 'wpml_object_id', $term_id, 'product_cat', false, (string) $lang ) );
	}
	return 0;
}

/** Whether a category term is a translation, not an original. */
function erp7sync_ml_term_is_translation( $term_id ) {
	$term_id  = absint( $term_id );
	$provider = erp7sync_ml_provider();
	$default  = erp7sync_ml_default_language();
	if ( ! $term_id || '' === $provider || '' === $default ) {
		return false;
	}
	if ( 'polylang' === $provider ) {
		$lang = (string) pll_get_term_language( $term_id );
	} else {
		$term    = get_term( $term_id, 'product_cat' );
		$details = $term && ! is_wp_error( $term )
			? apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $term->term_taxonomy_id, 'element_type' => 'tax_product_cat' ) )
			: null;
		$lang = is_object( $details ) && ! empty( $details->language_code ) ? (string) $details->language_code : '';
	}
	return '' !== $lang && $lang !== $default;
}

/**
 * Put a category term in a language and link it to its original.
 *
 * @param int    $original_id Term in the default language.
 * @param int    $term_id     The translation.
 * @param string $lang        Its language.
 */
function erp7sync_ml_link_term( $original_id, $term_id, $lang ) {
	$original_id = absint( $original_id );
	$term_id     = absint( $term_id );
	$provider    = erp7sync_ml_provider();
	if ( ! $original_id || ! $term_id ) {
		return;
	}
	if ( 'polylang' === $provider ) {
		$default = erp7sync_ml_default_language();
		if ( '' === (string) pll_get_term_language( $original_id ) && '' !== $default ) {
			pll_set_term_language( $original_id, $default );
		}
		pll_set_term_language( $term_id, (string) $lang );
		$group          = (array) pll_get_term_translations( $original_id );
		$group[ $lang ] = $term_id;
		pll_save_term_translations( $group );
		return;
	}
	if ( 'wpml' === $provider ) {
		// WPML keys terms by term_taxonomy_id, not term_id.
		$original = get_term( $original_id, 'product_cat' );
		$term     = get_term( $term_id, 'product_cat' );
		if ( ! $original || is_wp_error( $original ) || ! $term || is_wp_error( $term ) ) {
			return;
		}
		$details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $original->term_taxonomy_id, 'element_type' => 'tax_product_cat' ) );
		$trid    = is_object( $details ) && ! empty( $details->trid ) ? $details->trid : apply_filters( 'wpml_element_trid', null, $original->term_taxonomy_id, 'tax_product_cat' );
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $term->term_taxonomy_id,
				'element_type'         => 'tax_product_cat',
				'trid'                 => $trid,
				'language_code'        => (string) $lang,
				'source_language_code' => erp7sync_ml_default_language(),
			)
		);
	}
}

/**
 * The translation of a category, made or renamed to Odoo's name for it.
 *
 * A translation this plugin made is renamed when Odoo's name changes; one the
 * merchant made by hand is used as it is.
 *
 * @param int    $term_id   Original category term.
 * @param string $lang      Shop language.
 * @param string $name      Odoo's name in that language.
 * @param int    $parent_id Translated parent term, or 0.
 * @return int Translated term id, or 0.
 */
function erp7sync_ml_ensure_term_translation( $term_id, $lang, $name, $parent_id = 0 ) {
	$term_id = absint( $term_id );
	$name    = trim( wp_strip_all_tags( (string) $name ) );
	$term    = get_term( $term_id, 'product_cat' );
	if ( ! $term || is_wp_error( $term ) ) {
		return 0;
	}
	if ( '' === $name ) {
		$name = $term->name;
	}

	$existing = erp7sync_ml_term_translation( $term_id, $lang );
	if ( $existing && $existing !== $term_id ) {
		$mine = (int) get_term_meta( $existing, '_erp7sync_translation_of', true ) === $term_id;
		$now  = get_term( $existing, 'product_cat' );
		if ( $mine && $now && ! is_wp_error( $now ) && ( $now->name !== $name || (int) $now->parent !== (int) $parent_id ) ) {
			wp_update_term( $existing, 'product_cat', array( 'name' => $name, 'parent' => (int) $parent_id ) );
		}
		return $existing;
	}

	// Slugs are unique across languages in plain WordPress, so the language
	// goes on the end, as WPML and Polylang do for terms they copy.
	$slug    = sanitize_title( $name . '-' . $lang );
	$created = wp_insert_term(
		$name,
		'product_cat',
		array(
			'slug'   => $slug,
			'parent' => (int) $parent_id,
		)
	);
	if ( is_wp_error( $created ) ) {
		$found = $created->get_error_data( 'term_exists' );
		if ( ! $found ) {
			return 0;
		}
		$new_id = absint( $found );
	} else {
		$new_id = absint( $created['term_id'] );
	}
	update_term_meta( $new_id, '_erp7sync_translation_of', $term_id );
	erp7sync_ml_link_term( $term_id, $new_id, $lang );
	return $new_id;
}

/**
 * Translate one Odoo category the product sits in, with its parents.
 *
 * The import builds the category chain from the path ("All / Office"), so the
 * translated path names each level; when Odoo's path in that language has a
 * different number of levels, only the category itself gets its translated
 * name and its parents keep theirs.
 *
 * @param array  $details Category details from the payload, with translations.
 * @param string $lang    Shop language.
 * @param string $odoo    Odoo language.
 * @return int Translated term id of the category itself, or 0.
 */
function erp7sync_ml_translate_category( array $details, $lang, $odoo ) {
	$odoo_id = isset( $details['id'] ) ? absint( $details['id'] ) : 0;
	$text    = isset( $details['translations'][ $odoo ] ) && is_array( $details['translations'][ $odoo ] ) ? $details['translations'][ $odoo ] : null;
	if ( ! $odoo_id || ! $text ) {
		return 0;
	}
	$model = isset( $details['model'] ) ? (string) $details['model'] : 'product.category';

	$terms = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'fields'     => 'ids',
			'lang'       => '',
			'meta_query' => array( array( 'key' => '_odoo_category_id', 'value' => (string) $odoo_id ) ),
		)
	);
	$leaf = 0;
	foreach ( is_array( $terms ) ? $terms : array() as $candidate ) {
		$candidate_model = (string) get_term_meta( $candidate, '_erp7sync_category_model', true );
		if ( ( '' === $candidate_model ? 'product.category' : $candidate_model ) === $model && ! erp7sync_ml_term_is_translation( $candidate ) ) {
			$leaf = (int) $candidate;
			break;
		}
	}
	if ( ! $leaf ) {
		return 0;
	}

	$chain = array_reverse( array_map( 'intval', get_ancestors( $leaf, 'product_cat', 'taxonomy' ) ) );
	$chain[] = $leaf;
	$names   = array_values( array_filter( array_map( 'trim', explode( '/', (string) ( $text['complete_name'] ?? '' ) ) ), 'strlen' ) );
	if ( count( $names ) !== count( $chain ) ) {
		$names = array();
		foreach ( $chain as $i => $term_id ) {
			$t         = get_term( $term_id, 'product_cat' );
			$names[ $i ] = $term_id === $leaf ? (string) ( $text['name'] ?? '' ) : ( $t && ! is_wp_error( $t ) ? $t->name : '' );
		}
	}

	$parent = 0;
	$made   = 0;
	foreach ( $chain as $i => $term_id ) {
		$made = erp7sync_ml_ensure_term_translation( $term_id, $lang, $names[ $i ] ?? '', $parent );
		if ( ! $made ) {
			return 0;
		}
		$parent = $made;
	}
	return $made;
}

// --- products ----------------------------------------------------------------

/**
 * Remove the Odoo ids from a translated copy and its variations, so nothing
 * finds the copy where it looks for the original.
 *
 * @param int $post_id Translated product.
 */
function erp7sync_ml_strip_private_meta( $post_id ) {
	$ids = array( absint( $post_id ) );
	foreach ( get_children( array( 'post_parent' => absint( $post_id ), 'post_type' => 'product_variation', 'fields' => 'ids', 'post_status' => 'any' ) ) as $child ) {
		$ids[] = absint( $child );
	}
	foreach ( $ids as $id ) {
		foreach ( erp7sync_ml_private_post_meta() as $key ) {
			delete_post_meta( $id, $key );
		}
	}
}

/**
 * Make the copy of a product in another language.
 *
 * WPML copies it through its own API, which WooCommerce Multilingual follows
 * with the product data. Polylang has no such call, so WooCommerce's own
 * Duplicate makes the copy (variations included) and Polylang for WooCommerce
 * keeps it in step from the moment it is linked.
 *
 * @param WC_Product $product The original.
 * @param string     $lang    Shop language.
 * @param string     $name    The name in that language, so the copy's slug is made from it.
 * @return int|WP_Error The copy's id.
 */
function erp7sync_ml_create_product_translation( $product, $lang, $name = '' ) {
	/**
	 * Make a product's translation another way.
	 *
	 * @param int|null   $post_id Return a post id to use it instead.
	 * @param WC_Product $product The original.
	 * @param string     $lang    Shop language.
	 */
	$custom = apply_filters( 'erp7sync_create_product_translation', null, $product, $lang );
	if ( null !== $custom ) {
		return is_wp_error( $custom ) ? $custom : absint( $custom );
	}

	$provider = erp7sync_ml_provider();
	if ( 'wpml' === $provider ) {
		$new_id = absint( apply_filters( 'wpml_copy_post_to_language', $product->get_id(), $lang, false ) );
		if ( ! $new_id ) {
			return new WP_Error( 'erp7sync_ml_copy_failed', 'WPML did not make the copy.' );
		}
		erp7sync_ml_strip_private_meta( $new_id );
		update_post_meta( $new_id, '_erp7sync_translation_of', $product->get_id() );
		return $new_id;
	}

	if ( 'polylang' === $provider ) {
		if ( ! class_exists( 'WC_Admin_Duplicate_Product' ) && defined( 'WC_ABSPATH' ) && file_exists( WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php' ) ) {
			include_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
		}
		if ( ! class_exists( 'WC_Admin_Duplicate_Product' ) ) {
			return new WP_Error( 'erp7sync_ml_copy_failed', 'WooCommerce Duplicate is not available.' );
		}
		$copy = ( new WC_Admin_Duplicate_Product() )->product_duplicate( $product );
		if ( ! $copy instanceof WC_Product ) {
			return new WP_Error( 'erp7sync_ml_copy_failed', 'WooCommerce did not make the copy.' );
		}
		$new_id = $copy->get_id();
		erp7sync_ml_strip_private_meta( $new_id );
		update_post_meta( $new_id, '_erp7sync_translation_of', $product->get_id() );
		erp7sync_ml_link_post( $product->get_id(), $new_id, $lang );

		// Duplicate keeps each variation in the same order, so they pair by position.
		$originals = array_values( $product->get_children() );
		$copies    = array_values( $copy->get_children() );
		foreach ( $originals as $i => $original_variation ) {
			if ( isset( $copies[ $i ] ) ) {
				erp7sync_ml_link_post( $original_variation, $copies[ $i ], $lang );
			}
		}

		// Duplicate leaves a draft called "(Copy)" with no slug, and a SKU it
		// made up by counting the original's up ("DESK-700" becomes
		// "DESK-701"). The name goes on before it is published, because
		// publishing is when WordPress makes the slug from it. The SKU is the
		// original's where Polylang for WooCommerce allows it, and none
		// otherwise: a made-up one is a real code to Odoo, and an import of
		// the product that has it would find this copy instead.
		$copy = wc_get_product( $new_id );
		if ( $copy ) {
			$copy->set_name( '' !== trim( (string) $name ) ? trim( (string) $name ) : $product->get_name() );
			$copy->set_slug( '' );
			$copy->set_status( $product->get_status() );
			try {
				$copy->set_sku( $product->get_sku() );
			} catch ( WC_Data_Exception $erp7sync_sku_taken ) {
				unset( $erp7sync_sku_taken );
				$copy->set_sku( '' );
			}
			$copy->save();
		}
		return $new_id;
	}

	return new WP_Error( 'erp7sync_ml_no_provider', 'No multilingual plugin is active.' );
}

/**
 * Write Odoo's text in each paired language into the product's translations,
 * and its categories'.
 *
 * Called by the import after it saved the original. Names and descriptions
 * follow the same switches as the original: a field the store does not update
 * on existing products is left alone on existing translations too.
 *
 * @param int   $product_id The original, as just imported.
 * @param array $odoo_data  The import payload, with `translations`.
 * @return array{products:int,categories:int} How many translations were written.
 */
function erp7sync_ml_apply_import_translations( $product_id, array $odoo_data ) {
	$done  = array(
		'products'   => 0,
		'categories' => 0,
	);
	$pairs = erp7sync_ml_language_pairs();
	if ( empty( $pairs ) || empty( $odoo_data['translations'] ) || ! is_array( $odoo_data['translations'] ) ) {
		return $done;
	}
	$product = wc_get_product( absint( $product_id ) );
	if ( ! $product || $product->is_type( 'variation' ) ) {
		return $done;
	}

	$categories = array();
	if ( 'yes' === erp7sync_get_setting( 'product_import_categories', 'no' ) && erp7sync_ml_categories_translatable() ) {
		if ( ! empty( $odoo_data['categ_id_details'] ) && is_array( $odoo_data['categ_id_details'] ) ) {
			$categories[] = $odoo_data['categ_id_details'];
		}
		foreach ( ( isset( $odoo_data['extra_categ_details'] ) && is_array( $odoo_data['extra_categ_details'] ) ? $odoo_data['extra_categ_details'] : array() ) as $extra ) {
			if ( is_array( $extra ) ) {
				$categories[] = $extra;
			}
		}
	}

	$products_ok = erp7sync_ml_products_translatable();
	// An existing translation follows "Update Products" and its field choices,
	// as the original does; a new one is written in full.
	$update_on   = 'yes' === erp7sync_get_setting( 'product_import_update', 'no' );
	$internal    = 'yes' === erp7sync_get_setting( 'product_import_internal_notes', 'no' );
	$with_text   = 'yes' === erp7sync_get_setting( 'product_import_include_description', 'yes' );

	foreach ( $pairs as $lang => $odoo ) {
		$text = isset( $odoo_data['translations'][ $odoo ] ) && is_array( $odoo_data['translations'][ $odoo ] ) ? $odoo_data['translations'][ $odoo ] : null;
		if ( ! $text ) {
			continue;
		}

		foreach ( $categories as $details ) {
			if ( erp7sync_ml_translate_category( $details, $lang, $odoo ) ) {
				$done['categories']++;
			}
		}

		if ( ! $products_ok ) {
			continue;
		}

		$translation_id = erp7sync_ml_post_translation( $product->get_id(), $lang );
		$is_new         = false;
		if ( ! $translation_id || $translation_id === $product->get_id() ) {
			$translation_id = erp7sync_ml_create_product_translation( $product, $lang, (string) ( $text['name'] ?? '' ) );
			if ( is_wp_error( $translation_id ) ) {
				if ( class_exists( 'ERP7Sync_Logger' ) ) {
					( new ERP7Sync_Logger() )->warning(
						sprintf( 'Product %1$d: the %2$s translation could not be made: %3$s', $product->get_id(), $lang, $translation_id->get_error_message() ),
						'product-import'
					);
				}
				continue;
			}
			$is_new = true;
		}
		$copy = wc_get_product( $translation_id );
		if ( ! $copy ) {
			continue;
		}
		$writes = static function ( $field ) use ( $is_new, $update_on ) {
			return $is_new || ( $update_on && ( ! function_exists( 'erp7sync_product_update_field_on' ) || erp7sync_product_update_field_on( $field ) ) );
		};

		$name = trim( (string) ( $text['name'] ?? '' ) );
		if ( '' !== $name && $writes( 'name' ) ) {
			$copy->set_name( $name );
		}
		if ( $with_text && function_exists( 'erp7sync_import_description_targets' ) ) {
			$targets = erp7sync_import_description_targets( $text, $internal );
			if ( null !== $targets['long'] && $writes( 'description' ) ) {
				$copy->set_description( wp_kses_post( $targets['long'] ) );
			}
			if ( null !== $targets['short'] && $writes( 'short_description' ) ) {
				$copy->set_short_description( wp_kses_post( $targets['short'] ) );
			}
		}

		// A translation this plugin made is published when the original is,
		// and drafted when it is: a product held back until it has a price is
		// held back in every language.
		$mine = (int) get_post_meta( $copy->get_id(), '_erp7sync_translation_of', true ) === $product->get_id();
		if ( $mine && ( $is_new || $writes( 'status' ) || 'publish' === $product->get_status() ) && $copy->get_status() !== $product->get_status() && in_array( $product->get_status(), array( 'publish', 'draft' ), true ) ) {
			$copy->set_status( $product->get_status() );
		}

		// The copy's categories are the translations of the original's.
		$translated_terms = array();
		foreach ( $product->get_category_ids() as $term_id ) {
			$translated = erp7sync_ml_term_translation( $term_id, $lang );
			if ( $translated ) {
				$translated_terms[] = $translated;
			}
		}
		if ( ! empty( $translated_terms ) && $writes( 'categories' ) ) {
			$copy->set_category_ids( array_values( array_unique( $translated_terms ) ) );
		}

		if ( $copy->get_changes() ) {
			$copy->save();
		}
		$done['products']++;
	}

	return $done;
}

/**
 * The product an order line is, for Odoo: a translated copy is sent as its
 * original, which is the one that carries the Odoo ids.
 *
 * @param int             $product_id   Line product id.
 * @param int             $variation_id Line variation id, or 0.
 * @param WC_Product|null $product      Line product.
 * @return array{0:int,1:int,2:WC_Product|null}
 */
function erp7sync_ml_order_item_source( $product_id, $variation_id, $product ) {
	$product_id   = absint( $product_id );
	$variation_id = absint( $variation_id );
	if ( '' === erp7sync_ml_provider() || ! erp7sync_ml_is_translation( $variation_id ? $variation_id : $product_id ) ) {
		return array( $product_id, $variation_id, $product );
	}
	$source_product   = erp7sync_ml_source_post_id( $product_id );
	$source_variation = $variation_id ? erp7sync_ml_source_post_id( $variation_id ) : 0;
	$source           = wc_get_product( $source_variation ? $source_variation : $source_product );
	return array( $source_product, $source_variation, $source ? $source : $product );
}

// --- keep the Odoo ids on the originals ---------------------------------------

/**
 * Polylang copies a post's meta to the translation it makes, and keeps synced
 * meta in step; the Odoo ids must stay on the original only.
 *
 * @param string[] $keys Meta keys Polylang copies.
 * @return string[]
 */
function erp7sync_ml_polylang_copy_meta( $keys ) {
	return array_values( array_diff( (array) $keys, erp7sync_ml_private_post_meta() ) );
}
add_filter( 'pll_copy_post_metas', 'erp7sync_ml_polylang_copy_meta', 99 );

/**
 * The same for category terms.
 *
 * @param string[] $keys Term meta keys Polylang copies.
 * @return string[]
 */
function erp7sync_ml_polylang_copy_term_meta( $keys ) {
	return array_values( array_diff( (array) $keys, erp7sync_ml_private_term_meta() ) );
}
add_filter( 'pll_copy_term_metas', 'erp7sync_ml_polylang_copy_term_meta', 99 );

// --- settings ----------------------------------------------------------------

/**
 * One row per shop language other than the default, for the settings page:
 * which Odoo language it takes its text from.
 *
 * @param array    $saved      Saved pairs, shop code => Odoo code.
 * @param string[] $odoo_codes Odoo's active language codes, from the cache.
 * @return array<int,array{code:string,name:string,locale:string,odoo:string}>
 */
function erp7sync_ml_settings_rows( array $saved, array $odoo_codes ) {
	$rows = array();
	foreach ( erp7sync_ml_languages() as $lang ) {
		if ( $lang['default'] ) {
			continue;
		}
		$odoo = isset( $saved[ $lang['code'] ] ) ? erp7sync_odoo_lang_code( (string) $saved[ $lang['code'] ] ) : '';
		if ( '' === $odoo && ! array_key_exists( $lang['code'], $saved ) ) {
			// Never chosen: suggest Odoo's language of the same locale, or the
			// locale itself while Odoo's list has not been loaded.
			$odoo = empty( $odoo_codes ) ? erp7sync_odoo_lang_code( $lang['locale'] ) : erp7sync_ml_guess_odoo_lang( $lang['locale'], $odoo_codes );
		}
		$rows[] = array(
			'code'   => $lang['code'],
			'name'   => $lang['name'],
			'locale' => $lang['locale'],
			'odoo'   => $odoo,
		);
	}
	return $rows;
}

/**
 * The pairs posted from the settings page, kept to the shop's languages and to
 * well-formed Odoo codes. An empty choice is kept as '' so it is not guessed
 * again next time.
 *
 * @param mixed $posted Shop code => Odoo code.
 * @return array<string,string>
 */
function erp7sync_ml_sanitize_pairs( $posted ) {
	$posted = is_array( $posted ) ? $posted : array();
	$out    = array();
	foreach ( erp7sync_ml_languages() as $lang ) {
		if ( $lang['default'] || ! isset( $posted[ $lang['code'] ] ) ) {
			continue;
		}
		$out[ $lang['code'] ] = erp7sync_odoo_lang_code( sanitize_text_field( (string) $posted[ $lang['code'] ] ) );
	}
	return $out;
}

/**
 * Publish the translations this plugin made when their original is published
 * outside an import: a product held as a draft until Odoo gives it a price is
 * published by the price or stock sync, and its translations were held with it.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       The post.
 */
function erp7sync_ml_publish_translations_with_original( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
		return;
	}
	if ( '' === erp7sync_ml_provider() || erp7sync_ml_is_translation( $post->ID ) ) {
		return;
	}
	foreach ( erp7sync_ml_languages() as $lang ) {
		if ( $lang['default'] ) {
			continue;
		}
		$translation_id = erp7sync_ml_post_translation( $post->ID, $lang['code'] );
		if ( ! $translation_id || $translation_id === $post->ID || (int) get_post_meta( $translation_id, '_erp7sync_translation_of', true ) !== (int) $post->ID || 'draft' !== get_post_status( $translation_id ) ) {
			continue;
		}
		$copy = wc_get_product( $translation_id );
		if ( $copy ) {
			$copy->set_status( 'publish' );
			$copy->save();
		}
	}
}
add_action( 'transition_post_status', 'erp7sync_ml_publish_translations_with_original', 20, 3 );

/**
 * A product found by SKU from an import, a sync, cron or the admin is the
 * original, not one of its translations.
 *
 * WooCommerce Multilingual and Polylang for WooCommerce give a product's
 * translations its SKU, so one SKU names several products and WooCommerce
 * returns whichever row its query meets first. The plugin finds products by
 * SKU when it imports products and orders, and the translation carries none
 * of the Odoo ids. A shopper's lookup on the storefront is left to the
 * multilingual plugin, which answers in the page's language.
 *
 * @param int    $product_id Product or variation WooCommerce found.
 * @param string $sku        The SKU.
 * @return int
 */
function erp7sync_ml_product_id_by_sku( $product_id, $sku = '' ) {
	$product_id = (int) $product_id;
	if ( $product_id <= 0 || '' === erp7sync_ml_provider() ) {
		return $product_id;
	}
	$back_office = is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	if ( ! $back_office || ! erp7sync_ml_is_translation( $product_id ) ) {
		return $product_id;
	}
	$source = erp7sync_ml_source_post_id( $product_id );
	return $source > 0 ? $source : $product_id;
}
add_filter( 'woocommerce_get_product_id_by_sku', 'erp7sync_ml_product_id_by_sku', 20, 2 );
