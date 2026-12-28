<?php
/**
 * Which settings can be carried from one store to another, and which cannot.
 *
 * A merchant configures the plugin on a staging store, tests until the sync
 * behaves, then faces retyping 144 settings on the live store. The one they
 * miss is not noticed on the day; it is noticed a week later in the orders.
 *
 * This file is the judgement about each setting. The file handling either side
 * of it is mechanical; this is the part that has to be right.
 *
 * Four answers:
 *
 *   yes       Means the same thing on any site and any Odoo. Switches,
 *             intervals, status lists, strategies, free text.
 *   odoo_ref  Names a record inside one particular Odoo database. The number
 *             means a different record — or nothing — in another, so it is
 *             carried and then checked against the target before it is kept.
 *   wc_ref    Names a row in one particular WordPress site: a term id, a
 *             product id, a tax rate id. Meaningless on the other site.
 *   never     Credentials, the service endpoint, and run state.
 *
 * An ALLOW-list, which is the opposite of erp7sync_settings_for_support() in
 * helpers.php. That one sweeps the options table and removes known secrets,
 * because for a support snapshot the failure is a setting going MISSING. Here
 * the failure is a setting being WRITTEN into a live store, so this fails
 * closed: a setting nobody has classified is simply not exported.
 *
 * Kept honest by tests/suites/settings-transfer-classifies-everything.php,
 * which fails when a setting exists on a screen and is not judged here.
 *
 * @package ERP7Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings that hold an Odoo record id, and how to find out whether that
 * record exists in the store being imported into.
 *
 * The value is the cached catalogue the settings screens already populate
 * their dropdowns from, so the check costs no new Odoo call shape.
 *
 * @return array<string,string> field name => catalogue
 */
function erp7sync_transfer_odoo_catalogues() {
	return array(
		'erp7sync_company'                           => 'companies',
		'erp7sync_warehouse'                         => 'warehouses',
		'erp7sync_order_default_warehouse'           => 'warehouses',
		'erp7sync_order_ship_warehouse'              => 'warehouses',
		'erp7sync_inventory_sync_warehouses'         => 'warehouses',
		'erp7sync_price_list'                        => 'price_lists',
		// Keyed by WordPress role; the values are the Odoo price list ids.
		'erp7sync_group_prices'                      => 'price_lists',
		'erp7sync_invoice_journal'                   => 'journals',
		'erp7sync_default_tax'                       => 'tax_templates',
		'erp7sync_shipping_tax'                      => 'tax_templates',
		'erp7sync_order_tax_rate_map'                => 'tax_templates',
		'erp7sync_fiscal_position'                   => 'fiscal_positions',
		'erp7sync_order_sales_team'                  => 'sales_teams',
		'erp7sync_order_shipping_carrier_map'        => 'shipping_carriers',
		// No cached catalogue: categories and templates are too many to list,
		// so these are reported as needing a look rather than checked one by
		// one. Saying "check these" beats fetching thousands of records to
		// answer a question the merchant can answer faster.
		'erp7sync_product_import_exclude_categories' => '',
		'erp7sync_inventory_sync_categories'         => '',
		'erp7sync_product_import_exclude_template_ids' => '',
	);
}

/**
 * Every setting, judged.
 *
 * Keyed by FORM FIELD name, the same keys erp7sync_settings_layout() uses, so
 * the two can be compared directly. `keys` is where the value actually lives,
 * which is usually the field name without the prefix but not always — and one
 * control can write two settings.
 *
 * @return array<string,array{move:string,keys:string[],check?:string}>
 */
function erp7sync_transfer_fields() {
	// The layout is loaded on demand rather than by the main loader, the same
	// way helpers.php and the diagnostics reach for it.
	if ( ! function_exists( 'erp7sync_settings_layout' ) ) {
		$layout_file = defined( 'ERP7SYNC_PLUGIN_DIR' ) ? ERP7SYNC_PLUGIN_DIR . 'includes/settings-layout.php' : __DIR__ . '/settings-layout.php';
		if ( file_exists( $layout_file ) ) {
			require_once $layout_file;
		}
	}
	$layout = function_exists( 'erp7sync_settings_layout' ) ? erp7sync_settings_layout() : array();

	// Everything in the layout moves unless it is named below. The exceptions
	// are the whole point of the file, so they are listed rather than derived:
	// a rule that infers portability from a key name would quietly start
	// exporting the next credential somebody adds.
	$never = array(
		// Credentials. The same list the support snapshot withholds.
		'erp7sync_odoo_url',
		'erp7sync_database',
		'erp7sync_username',
		'erp7sync_password',
		// The service this store talks to. A staging store points at the
		// staging connector; carried across, a live store would ask a test
		// service about its subscription and send it real orders. It sits
		// between the log level and the notification email with nothing on
		// screen marking it as different, which is exactly why it is named.
		'erp7sync_api_url',
		// Run state wearing a settings label: how far the customer import has
		// read, as an Odoo partner id. Shown read-only on its screen.
		'erp7sync_customer_import_cursor',
		// Real-Time Product Sync's switch stands for automation rules in this
		// store's Odoo and an add-on on this store's plan. Carried to another
		// store it would read "on" where neither exists.
		'erp7sync_realtime_products_enabled',
	);

	// Rows in THIS WordPress site. A term id or a product id from the staging
	// site addresses something else entirely on the live one.
	$wc_refs = array(
		'erp7sync_product_export_exclude_categories',
		'erp7sync_import_exclude_categories',
		// Worse than the others: kept in step with _exclude_from_odoo post
		// meta by erp7sync_save_product_export_excluded_ids(). Carrying the
		// ids without the meta leaves a setting and the products disagreeing,
		// and the ids address different products anyway.
		'erp7sync_product_export_exclude_ids',
	);

	$odoo_refs = erp7sync_transfer_odoo_catalogues();

	$fields = array();
	foreach ( $layout as $field => $entry ) {
		// Where the value is stored. Usually the field name minus the prefix;
		// the layout carries an override where it is not, and a file keyed by
		// field names is one the import could not write back.
		$keys = array( isset( $entry['key'] ) ? $entry['key'] : preg_replace( '/^erp7sync_/', '', $field ) );

		// One control, two settings: the inventory interval drives both.
		if ( 'erp7sync_inventory_sync_frequency' === $field ) {
			$keys = array( 'stock_update_frequency', 'price_update_frequency' );
		}

		if ( in_array( $field, $never, true ) ) {
			$fields[ $field ] = array(
				'move' => 'never',
				'keys' => $keys,
			);
			continue;
		}
		if ( in_array( $field, $wc_refs, true ) ) {
			$fields[ $field ] = array(
				'move' => 'wc_ref',
				'keys' => $keys,
			);
			continue;
		}
		if ( array_key_exists( $field, $odoo_refs ) ) {
			$fields[ $field ] = array(
				'move'  => 'odoo_ref',
				'keys'  => $keys,
				'check' => $odoo_refs[ $field ],
			);
			continue;
		}

		$fields[ $field ] = array(
			'move' => 'yes',
			'keys' => $keys,
		);
	}

	/**
	 * Let a site adjust what travels.
	 *
	 * A store with its own settings added by a filter can classify them here;
	 * without this they are simply not exported, which is the safe default but
	 * not always the wanted one.
	 *
	 * @param array $fields Field name => classification.
	 */
	return (array) apply_filters( 'erp7sync_transfer_fields', $fields );
}

/**
 * The field mapping, which travels as a piece.
 *
 * The rules live in their own option; the per-entity on/off flag lives in the
 * settings blob. Carrying the rules without the flag gives a store rules it
 * can see in the editor and never applies — the worst kind of half-migration,
 * because nothing looks wrong.
 *
 * @return string[] The option and the blob key, in that order.
 */
function erp7sync_transfer_field_map_keys() {
	return array(
		function_exists( 'erp7sync_fm_option_name' ) ? erp7sync_fm_option_name() : 'erp7sync_field_mapping_rules',
		'field_map_enabled',
		// The pre-rules mapping, still read by stores that have not been
		// migrated. Travels so an older staging store carries its mapping too.
		'field_map',
	);
}

/**
 * The schema this file writes and reads.
 *
 * Carried in the file so a later version can tell what it is looking at
 * instead of guessing from the shape.
 */
const ERP7SYNC_TRANSFER_SCHEMA = 1;

/**
 * Read a setting's stored value, whatever it is called.
 *
 * erp7sync_get_setting() answers from the settings blob, then the standalone
 * option, which is exactly the order the rest of the plugin reads in.
 *
 * @param string $key Storage key.
 * @return mixed|null Null when the store has never set it.
 */
function erp7sync_transfer_read( $key ) {
	$sentinel = '__erp7sync_transfer_unset__';
	$value    = erp7sync_get_setting( $key, $sentinel );
	return ( $sentinel === $value ) ? null : $value;
}

/**
 * A fingerprint of the Odoo database this store syncs with.
 *
 * Enough to tell one database from another, and nothing more. The name itself
 * is withheld for the same reason the credentials are: the file travels by
 * email and lands in ticket systems, and a reader who needs the name can ask.
 *
 * @return string Empty when no Odoo is configured.
 */
function erp7sync_transfer_odoo_fingerprint() {
	$database = (string) erp7sync_get_setting( 'database', '' );
	return ( '' === $database ) ? '' : substr( md5( 'erp7sync-odoo-' . $database ), 0, 12 );
}

/**
 * Build the file this store would hand to another.
 *
 * Only settings judged movable are in it. The credentials, the connector URL
 * and the run state are not — not masked, not emptied, absent.
 *
 * The source is recorded so the import can say something useful: which store
 * and which Odoo this came from, and therefore whether the Odoo references
 * inside stand a chance of meaning anything.
 *
 * @return array
 */
function erp7sync_transfer_export() {
	$settings = array();
	foreach ( erp7sync_transfer_fields() as $row ) {
		if ( 'never' === $row['move'] || 'wc_ref' === $row['move'] ) {
			// wc_ref holds ids belonging to THIS WordPress site. They address
			// nothing on the other one, so sending them would only invite the
			// import to write something wrong.
			continue;
		}
		foreach ( $row['keys'] as $key ) {
			$value = erp7sync_transfer_read( $key );
			if ( null === $value ) {
				continue;
			}
			$settings[ $key ] = $value;
		}
	}

	$field_map = array();
	foreach ( erp7sync_transfer_field_map_keys() as $key ) {
		$value = ( 0 === strpos( $key, 'erp7sync_' ) ) ? get_option( $key, null ) : erp7sync_transfer_read( $key );
		if ( null !== $value && false !== $value ) {
			$field_map[ $key ] = $value;
		}
	}

	return array(
		'schema'    => ERP7SYNC_TRANSFER_SCHEMA,
		'generated' => gmdate( 'c' ),
		'source'    => array(
			'site'           => home_url(),
			'plugin_version' => defined( 'ERP7SYNC_VERSION' ) ? ERP7SYNC_VERSION : '',
			// Provenance, not a setting, and a FINGERPRINT rather than the
			// name. The import only needs to answer "is this the same Odoo?",
			// which a hash answers exactly as well — and the file gets emailed
			// between people, so it should not carry the name of a database
			// nobody reading it needs to know.
			'odoo_fingerprint' => erp7sync_transfer_odoo_fingerprint(),
		),
		'settings'  => $settings,
		'field_map' => $field_map,
	);
}

/**
 * What each Odoo catalogue answered during the preview now running.
 *
 * Emptied at the start of every preview, so one unreachable Odoo costs one
 * attempt per catalogue and not one per setting — while a merchant who mends
 * the connection and looks again still gets a fresh try.
 *
 * @param string|null $catalogue Catalogue to record, or null to read the lot.
 * @param mixed       $records   What it answered.
 * @return array
 */
function erp7sync_transfer_catalogue_memo( $catalogue = null, $records = null ) {
	static $memo = array();
	if ( false === $catalogue ) {
		$memo = array();
		return $memo;
	}
	if ( null !== $catalogue ) {
		$memo[ $catalogue ] = $records;
	}
	return $memo;
}

/**
 * Whether an Odoo record named in a file exists in the Odoo this store uses.
 *
 * Answered from the same catalogues the settings screens fill their dropdowns
 * from — and FILLED when they are empty, which is the whole point.
 *
 * Reading the cache without filling it looks cheaper and is wrong here. A
 * store that has just connected its live Odoo has every catalogue empty, and
 * that store is precisely the one importing a file: answering "cannot tell,
 * carry it" would mean the check never runs in the case it was built for. The
 * few reads cost a moment at the one point the merchant is waiting for an
 * answer and expects it to take one.
 *
 * When Odoo cannot be reached the fetch fails, the answer is "cannot tell",
 * and the setting is carried rather than dropped — losing a correct setting
 * for want of a lookup would be the worse mistake.
 *
 * @param string $catalogue Cache type, or '' when there is none to check.
 * @param mixed  $value     The id, or a list or map of them.
 * @return array{known:bool, missing:array}
 */
function erp7sync_transfer_check_odoo( $catalogue, $value ) {
	$unknown = array(
		'known'   => false,
		'missing' => array(),
	);

	// What the file is asking about: a single id, a list of them, or a map
	// whose VALUES are the Odoo ids — the tax rate map is keyed by WooCommerce
	// rate id.
	$wanted = array();
	if ( is_array( $value ) ) {
		foreach ( $value as $entry ) {
			if ( is_scalar( $entry ) && '' !== (string) $entry ) {
				$wanted[] = (string) $entry;
			}
		}
	} elseif ( is_scalar( $value ) && '' !== (string) $value ) {
		$wanted[] = (string) $value;
	}

	// Worked out BEFORE any catalogue is touched. A setting the file leaves
	// empty asks nothing of Odoo, and most of them are empty on most stores —
	// fetching a catalogue to check nothing would make every import pay for
	// settings it is not even carrying.
	if ( empty( $wanted ) ) {
		return array(
			'known'   => true,
			'missing' => array(),
		);
	}

	if ( '' === $catalogue || ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
		return $unknown;
	}

	// Already cached: no call, and no memo either, so a catalogue filled
	// between two checks is seen by the second one.
	$records = ERP7Sync_Cache_Manager::peek_cache( $catalogue );

	if ( ! is_array( $records ) || empty( $records ) ) {
		// Empty, so fill it — that is the whole point. Once per catalogue per
		// preview: a failed refresh is not remembered by the cache, so without
		// this a store whose Odoo is unreachable would wait out a timeout for
		// every one of the fourteen settings that names a record, rather than
		// one per catalogue.
		//
		// Per preview, not for the life of the process, so a merchant who
		// mends the connection and looks again gets a fresh attempt.
		$tried = erp7sync_transfer_catalogue_memo();
		if ( array_key_exists( $catalogue, $tried ) ) {
			$records = $tried[ $catalogue ];
		} else {
			$records = ERP7Sync_Cache_Manager::get_data( $catalogue );
			erp7sync_transfer_catalogue_memo( $catalogue, $records );
		}
	}

	if ( ! is_array( $records ) || empty( $records ) ) {
		return $unknown;
	}

	$have = array();
	foreach ( $records as $record ) {
		if ( is_array( $record ) && isset( $record['id'] ) ) {
			$have[] = (string) $record['id'];
		}
	}

	$missing = array();
	foreach ( $wanted as $id ) {
		if ( ! in_array( $id, $have, true ) ) {
			$missing[] = $id;
		}
	}

	return array(
		'known'   => true,
		'missing' => $missing,
	);
}

/**
 * What a setting is called on screen, and where it lives.
 *
 * The preview listed storage keys — product_import_frequency,
 * order_creation_state. Those are not what any of them is called on the
 * settings screens, and a merchant cannot check a list of names they have
 * never seen. The layout already holds the label, tab and sub-tab for every
 * setting; it is the same map the connector's support view uses to lay a
 * store's settings out the way the merchant's own screens look.
 *
 * The stored name is kept alongside: it is what the file holds and what
 * support asks for. The label is for reading, not instead of.
 *
 * @param string $key Storage key.
 * @return array{label:string, tab:string, subtab:string}
 */
function erp7sync_transfer_describe( $key ) {
	static $by_key = null;

	if ( null === $by_key ) {
		$by_key = array();
		$layout = function_exists( 'erp7sync_settings_layout' ) ? erp7sync_settings_layout() : array();
		foreach ( erp7sync_transfer_fields() as $field => $row ) {
			if ( ! isset( $layout[ $field ] ) ) {
				continue;
			}
			foreach ( $row['keys'] as $stored ) {
				// First wins: one control can write two settings, and the
				// label describes the control.
				if ( ! isset( $by_key[ $stored ] ) ) {
					$by_key[ $stored ] = array(
						'label'  => (string) $layout[ $field ]['label'],
						'tab'    => (string) $layout[ $field ]['tab'],
						'subtab' => (string) $layout[ $field ]['subtab'],
					);
				}
			}
		}
	}

	if ( isset( $by_key[ $key ] ) ) {
		return $by_key[ $key ];
	}

	// A setting this version does not describe — one from a newer build, say.
	// Its stored name is the only thing anyone can call it.
	return array(
		'label'  => $key,
		'tab'    => '',
		'subtab' => '',
	);
}

/**
 * Read a file and say what applying it would do, without doing any of it.
 *
 * The same classification and the same Odoo checks the apply runs, so the two
 * cannot disagree — and nothing is written, not even briefly. A preview that
 * wrote and rolled back would be one power cut away from a half-configured
 * store.
 *
 * @param mixed $file The decoded file.
 * @return array|WP_Error
 */
function erp7sync_transfer_preview( $file ) {
	if ( ! is_array( $file ) || empty( $file['settings'] ) || ! is_array( $file['settings'] ) ) {
		return new WP_Error(
			'erp7sync_transfer_unreadable',
			__( 'That file is not a settings export from this plugin.', 'erp7-solutions-sync-for-odoo-and-woocommerce' )
		);
	}

	// One set of catalogue answers per preview.
	erp7sync_transfer_catalogue_memo( false );

	// Storage key => how it was judged, so the file can be read by key.
	$by_key = array();
	foreach ( erp7sync_transfer_fields() as $field => $row ) {
		foreach ( $row['keys'] as $key ) {
			$by_key[ $key ] = $row + array( 'field' => $field );
		}
	}

	$changes = array();
	$same    = array();
	$skipped = array();
	$ignored = array();

	foreach ( $file['settings'] as $key => $incoming ) {
		if ( ! isset( $by_key[ $key ] ) ) {
			// A setting this version does not know. Listed rather than
			// refused: a staging store running an older build is exactly when
			// this feature is wanted most.
			$ignored[] = erp7sync_transfer_describe( $key ) + array(
				'key'    => $key,
				'reason' => __( 'This version of the plugin has no such setting.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
			continue;
		}

		$row = $by_key[ $key ];
		if ( 'never' === $row['move'] || 'wc_ref' === $row['move'] ) {
			$ignored[] = erp7sync_transfer_describe( $key ) + array(
				'key'    => $key,
				'reason' => __( 'This setting belongs to the store it came from.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
			);
			continue;
		}

		if ( 'odoo_ref' === $row['move'] ) {
			$check = erp7sync_transfer_check_odoo( isset( $row['check'] ) ? $row['check'] : '', $incoming );
			if ( $check['known'] && ! empty( $check['missing'] ) ) {
				$skipped[] = erp7sync_transfer_describe( $key ) + array(
					'key'     => $key,
					'missing' => $check['missing'],
					'reason'  => __( 'Names a record this Odoo does not have. Set it again after importing.', 'erp7-solutions-sync-for-odoo-and-woocommerce' ),
				);
				continue;
			}
		}

		$current = erp7sync_transfer_read( $key );
		if ( $current === $incoming ) {
			$same[] = $key;
			continue;
		}

		$changes[] = erp7sync_transfer_describe( $key ) + array(
			'key'  => $key,
			'from' => $current,
			'to'   => $incoming,
		);
	}

	$from_db = isset( $file['source']['odoo_fingerprint'] ) ? (string) $file['source']['odoo_fingerprint'] : '';
	$here_db = erp7sync_transfer_odoo_fingerprint();

	// No Odoo yet. A brand new store importing a configuration is the whole
	// point of this, so the settings still apply — but the ones naming an Odoo
	// record were carried unchecked, and the merchant should hear that now
	// rather than wonder later why a journal points at nothing.
	$no_odoo = ( '' === (string) erp7sync_get_setting( 'database', '' ) );

	return array(
		'changes'   => $changes,
		'unchanged' => $same,
		'skipped'   => $skipped,
		'ignored'   => $ignored,
		'field_map' => ! empty( $file['field_map'] ),
		// Keyed on the database NAME, the way the plugin already decides an
		// Odoo is a different dataset. A different URL to the same database is
		// the same records; a different database is not.
		'different_odoo' => ( '' !== $from_db && '' !== $here_db && $from_db !== $here_db ),
		// True when this store has no Odoo connection, so nothing naming an
		// Odoo record could be checked.
		'no_odoo'        => $no_odoo,
		'source'    => isset( $file['source'] ) ? $file['source'] : array(),
	);
}

/**
 * Apply a file.
 *
 * Writes a PARTIAL array of only what is changing. save_unified_settings()
 * merges, and every settings screen writes only the fields its own form
 * rendered — a full replacement here would blank every setting the file did
 * not happen to carry, starting with the credentials.
 *
 * @param mixed $file The decoded file.
 * @return array|WP_Error What was done, in the same shape the preview reports.
 */
function erp7sync_transfer_apply( $file ) {
	$preview = erp7sync_transfer_preview( $file );
	if ( is_wp_error( $preview ) ) {
		return $preview;
	}

	$write = array();
	foreach ( $preview['changes'] as $change ) {
		$write[ $change['key'] ] = $change['to'];
	}

	if ( ! empty( $write ) ) {
		$settings = get_option( 'erp7sync_integration_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		update_option( 'erp7sync_integration_settings', array_merge( $settings, $write ) );
	}

	return $preview;
}
