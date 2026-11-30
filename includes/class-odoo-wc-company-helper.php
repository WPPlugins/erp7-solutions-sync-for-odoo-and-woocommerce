<?php
/**
 * Company Helper for Odoo Integration
 *
 * @package ERP7Sync_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Company Helper Class
 *
 * Handles company ID retrieval and multi-company detection (OPMC-style).
 */
class ERP7Sync_Company_Helper {

	/**
	 * Where the last company hierarchy Odoo gave is kept, for the sync paths
	 * that cannot wait for a cache to be refreshed. See sync_parent_map().
	 */
	const PARENT_MAP_OPTION = 'erp7sync_company_parents';

	/**
	 * Which company the store works in: the Odoo user's default, or the one it selected.
	 *
	 * 'default' leaves the choice to Odoo: new records go to the API user's
	 * default company, and searches cover every company that user can reach.
	 * 'selected' holds every call to the company chosen in Configuration.
	 *
	 * A store that has never made the choice keeps what it had before there
	 * was one: a company already selected was being stamped on records, so it
	 * reads as 'selected'; no company reads as 'default'.
	 *
	 * @return string 'default' or 'selected'.
	 */
	public static function get_company_mode() {
		$settings = erp7sync_get_settings();
		$mode     = isset( $settings['company_mode'] ) ? (string) $settings['company_mode'] : '';
		if ( 'default' === $mode || 'selected' === $mode ) {
			return $mode;
		}
		return ! empty( $settings['company'] ) ? 'selected' : 'default';
	}

	/**
	 * Get current company ID from settings
	 *
	 * Empty when the store uses the Odoo user's default company: nothing is
	 * stamped or filtered by company then, and Odoo decides.
	 *
	 * @return int|string Company ID or empty string if not set
	 */
	public static function get_current_company_id() {
		if ( 'selected' !== self::get_company_mode() ) {
			return '';
		}
		$settings = erp7sync_get_settings();
		return isset( $settings['company'] ) && ! empty( $settings['company'] )
			? absint( $settings['company'] )
			: '';
	}

	/**
	 * The company the connector should hold every Odoo call to, or 0 for none.
	 *
	 * Sent on login and register. Only on a multi-company Odoo: with a single
	 * company there is nothing to hold a call to, and a stale id would make
	 * Odoo refuse every call as an "unauthorized or invalid company".
	 *
	 * @return int
	 */
	public static function get_restricted_company_id() {
		if ( 1 !== (int) get_option( '_erp7sync_is_multi_company', 0 ) ) {
			return 0;
		}
		return (int) self::get_current_company_id();
	}

	/**
	 * Get company condition for search operations (OPMC-style)
	 *
	 * Every record a sync in this company may match: the records its own
	 * company owns, the records the companies above it own, and the records no
	 * company owns.
	 *
	 * It used to be company_id = the selected company, exactly. In Odoo a
	 * contact belongs to no company unless somebody restricts it to one, which
	 * is how nearly every contact is stored — so that filter matched almost no
	 * existing contact and the export created a second one for the same person
	 * on every order. The product lookups had each been widened to
	 * [ company, false ] on their own; the contact lookups never were, and
	 * neither was ever widened for a branch company. This is the one place
	 * that decides it now, for every lookup.
	 *
	 * Widening the domain cannot reach another company's records. A sibling is
	 * never in the list, and on top of that the connector holds every call to
	 * the selected company (get_restricted_company_id), so Odoo's own record
	 * rules still decide what a search may see — this only narrows that
	 * further.
	 *
	 * The operator is 'in' and the value a list, because Odoo reads false in
	 * an 'in' list as "company_id IS NULL": one term says all of the above
	 * without an OR domain, which the connector would have to parse. Callers
	 * pass the field, the operator and the value through as they are given
	 * here.
	 *
	 * @param int $multi_company Multi-company flag (1 = enabled, 0 = disabled).
	 * @return array Company condition array or empty array
	 */
	public static function get_company_condition( $multi_company ) {
		$conditions = array();

		if ( 1 == $multi_company ) {
			$company_id = self::get_current_company_id();
			if ( ! empty( $company_id ) ) {
				$company_ids = self::company_and_ancestor_ids( $company_id, self::sync_parent_map() );
				// The records no company owns. Odoo shares those with every
				// company, and its own access rules include them.
				$company_ids[] = false;
				$conditions    = array(
					'field_key'   => 'company_id',
					'field_value' => $company_ids,
					'operator'    => 'in',
				);
			}
		}

		return $conditions;
	}

	/**
	 * The company hierarchy a sync may rely on.
	 *
	 * cached_parent_map() is enough for a settings screen: the dropdowns are
	 * served from that same cache, so when they have something to show the
	 * hierarchy is there too. A sync is different. Nothing on its path ever
	 * refreshes the company list, and the cache lasts a day — so a branch
	 * store would match its parent's contacts for a day and then quietly stop,
	 * which is this bug coming back with nothing on screen to say so. The last
	 * hierarchy Odoo gave is therefore kept, and used when the cache has
	 * expired.
	 *
	 * Stored with autoload off: it is read on sync paths, not on every admin
	 * page load.
	 *
	 * @return array id => parent id. Empty until the store has read its
	 *               companies once, which leaves a lookup matching its own
	 *               company's records and the shared ones.
	 */
	private static function sync_parent_map() {
		$cached = self::cached_parent_map();
		if ( ! empty( $cached ) ) {
			return $cached;
		}

		$remembered = get_option( self::PARENT_MAP_OPTION, array() );

		return is_array( $remembered ) ? $remembered : array();
	}

	/**
	 * Keep the hierarchy out of a company list Odoo has just answered.
	 *
	 * Called where that list is stored rather than where it is read: a
	 * transient is not somewhere a sync can rely on finding it — a store with
	 * a persistent object cache loses every transient when something flushes
	 * the cache, and the company list is then gone until an admin screen asks
	 * for it again. The hierarchy itself barely ever changes, so it is kept
	 * until Odoo says otherwise.
	 *
	 * @param array $companies Company rows, in either shape parent_map() reads.
	 * @return void
	 */
	public static function remember_parent_map( $companies ) {
		$map = self::parent_map( $companies );
		if ( empty( $map ) ) {
			// An answer with no companies in it says nothing about the
			// hierarchy, and must not erase what the store already knows.
			return;
		}

		if ( $map !== get_option( self::PARENT_MAP_OPTION, array() ) ) {
			update_option( self::PARENT_MAP_OPTION, $map, false );
		}
	}

	/**
	 * Detect and store multi-company flag
	 *
	 * @return bool True if multi-company enabled, false otherwise
	 */
	public static function detect_multi_company() {
		$api = new ERP7Sync_API();
		$companies_result = $api->get_companies();

		if ( is_wp_error( $companies_result ) || empty( $companies_result['data'] ) ) {
			return false;
		}

		$companies = $companies_result['data'];
		$company_count = count( $companies );

		// The same answer says which company is a branch of which, and this
		// runs when the store connects - before any sync asks.
		self::remember_parent_map( $companies );

		// Store multi-company flag (similar to OPMC)
		if ( $company_count > 1 ) {
			update_option( '_erp7sync_is_multi_company', 1 );
			return true;
		} else {
			update_option( '_erp7sync_is_multi_company', 0 );
			return false;
		}
	}

	/**
	 * The companies whose records the selected company may use: itself, and
	 * every company above it.
	 *
	 * A branch company in Odoo owns little of its own. The warehouse is the
	 * branch's; the journals, taxes and fiscal positions belong to the parent
	 * and are the branch's to use, which is what Odoo's own access domains say
	 * — a record whose company sits above the active one counts as the active
	 * company's. Asking for company_id = the selected company exactly found
	 * the branch's warehouse and nothing else, so a merchant running a branch
	 * was shown empty tax and journal dropdowns with nothing to explain them.
	 *
	 * Ancestors only, never children. A record belonging to a branch is not
	 * the parent's to use, and a sibling branch's records must never appear in
	 * another branch's list: offering a merchant a record Odoo will refuse
	 * later is worse than the empty dropdown this replaces.
	 *
	 * @param int|string $company_id Selected company id.
	 * @param array|null $parents    id => parent id. Read from the cached
	 *                               company list when not given.
	 * @return array Company ids, the selected one first. Empty when no company
	 *               is selected, which filters nothing.
	 */
	public static function company_and_ancestor_ids( $company_id, $parents = null ) {
		$company_id = absint( $company_id );
		if ( $company_id < 1 ) {
			return array();
		}

		if ( ! is_array( $parents ) ) {
			$parents = self::cached_parent_map();
		}

		$chain  = array( $company_id );
		$seen   = array( $company_id => true );
		$cursor = $company_id;

		while ( isset( $parents[ $cursor ] ) ) {
			$parent = absint( $parents[ $cursor ] );
			// 0 is the top of the tree. A parent already walked is a loop:
			// Odoo will not make one, but a bad import can, and following it
			// would never return — the settings screen would hang mid-load.
			if ( $parent < 1 || isset( $seen[ $parent ] ) ) {
				break;
			}
			$chain[]        = $parent;
			$seen[ $parent ] = true;
			$cursor          = $parent;
		}

		return $chain;
	}

	/**
	 * id => parent id, from company rows in either shape the plugin holds
	 * them: raw res.company rows carry parent_id as a many2one, while the
	 * company list the settings screen caches carries parent_company already
	 * formatted. Both call sites pass their own rows, and a shape missed here
	 * would silently read as "no hierarchy".
	 *
	 * @param array $rows Company rows.
	 * @return array id => parent id, 0 for a company with no parent.
	 */
	public static function parent_map( $rows ) {
		$map = array();

		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) ) {
				continue;
			}
			$id = absint( $row['id'] );
			if ( $id < 1 ) {
				continue;
			}

			$parent = 0;
			if ( array_key_exists( 'parent_company', $row ) ) {
				$parent = self::row_id( $row['parent_company'] );
			} elseif ( array_key_exists( 'parent_id', $row ) ) {
				$parent = self::row_id( $row['parent_id'] );
			}

			$map[ $id ] = $parent;
		}

		return $map;
	}

	/**
	 * The id out of a many2one in any of the shapes Odoo and the connector
	 * send it: [id, name], {id, name}, a bare id, or false for none.
	 *
	 * @param mixed $value Many2one value.
	 * @return int Id, or 0.
	 */
	private static function row_id( $value ) {
		if ( is_array( $value ) ) {
			if ( array_key_exists( 'id', $value ) ) {
				return absint( $value['id'] );
			}
			if ( array_key_exists( 0, $value ) ) {
				return absint( $value[0] );
			}
			return 0;
		}

		return is_numeric( $value ) ? absint( $value ) : 0;
	}

	/**
	 * The hierarchy out of the company list the settings screen already
	 * caches, so working it out costs no Odoo call on the path that needs it
	 * most: the dropdowns, which are themselves served from that cache.
	 *
	 * @return array id => parent id. Empty when nothing is cached, which
	 *               leaves a lookup filtering by the selected company alone.
	 */
	private static function cached_parent_map() {
		if ( ! class_exists( 'ERP7Sync_Cache_Manager' ) ) {
			return array();
		}

		$companies = ERP7Sync_Cache_Manager::peek_cache( 'companies' );

		return is_array( $companies ) ? self::parent_map( $companies ) : array();
	}
}

