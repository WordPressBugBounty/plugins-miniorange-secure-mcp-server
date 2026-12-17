<?php
/**
 * WooCommerce tax read abilities.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Woocommerce;

use MoSMCP\Abilities\Naming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This library authors every translatable string under its own fixed text domain
 * ('mosmcp-abilities'), remapped to the host plugin's domain at runtime.
 */
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

use WC_Tax;
use WP_Error;

/**
 * Class Tax_Abilities
 *
 * Registers mosmcp/list-tax-classes and mosmcp/list-tax-rates. Also holds the
 * tax-rate summary that other packs reuse, so every ability describes a rate the
 * same way.
 */
class Tax_Abilities {

	/**
	 * Registers the tax abilities. Called from {@see WooCommerce_Abilities_Loader}.
	 *
	 * @return void
	 */
	public static function register() {
		self::register_list_classes();
		self::register_list_rates();
	}

	/**
	 * Slugs of the store's additional tax classes ("" is the standard class).
	 *
	 * @return string[]
	 */
	public static function class_slugs() {
		return class_exists( 'WC_Tax' ) ? array_values( array_map( 'strval', WC_Tax::get_tax_class_slugs() ) ) : array();
	}

	/**
	 * Output schema of one tax rate.
	 *
	 * @return array<string, mixed>
	 */
	public static function rate_item_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array( 'type' => 'integer' ),
				'country'   => array( 'type' => 'string' ),
				'state'     => array( 'type' => 'string' ),
				'postcodes' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'cities'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'rate'      => array( 'type' => 'string' ),
				'name'      => array( 'type' => 'string' ),
				'priority'  => array( 'type' => 'integer' ),
				'compound'  => array( 'type' => 'boolean' ),
				'shipping'  => array( 'type' => 'boolean' ),
				'order'     => array( 'type' => 'integer' ),
				'class'     => array( 'type' => 'string' ),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Describes one tax rate row, with its postcodes and cities.
	 *
	 * @param int $rate_id Tax rate ID.
	 * @return array<string, mixed>|null Null when no such rate exists.
	 */
	public static function rate_summary( $rate_id ) {
		$row = WC_Tax::_get_tax_rate( (int) $rate_id, ARRAY_A );
		if ( empty( $row ) || ! is_array( $row ) ) {
			return null;
		}

		$locations = self::locations_for( array( (int) $rate_id ) );

		return self::shape_rate( $row, isset( $locations[ (int) $rate_id ] ) ? $locations[ (int) $rate_id ] : array() );
	}

	/**
	 * Shapes a tax rate row with its postcodes and cities.
	 *
	 * @param array<string, mixed>                         $row       Raw tax rate row.
	 * @param array{postcodes?:string[], cities?:string[]} $locations Its locations.
	 * @return array<string, mixed>
	 */
	private static function shape_rate( array $row, array $locations ) {
		return array(
			'id'        => (int) $row['tax_rate_id'],
			'country'   => (string) $row['tax_rate_country'],
			'state'     => (string) $row['tax_rate_state'],
			'postcodes' => isset( $locations['postcodes'] ) ? $locations['postcodes'] : array(),
			'cities'    => isset( $locations['cities'] ) ? $locations['cities'] : array(),
			'rate'      => (string) $row['tax_rate'],
			'name'      => (string) $row['tax_rate_name'],
			'priority'  => (int) $row['tax_rate_priority'],
			'compound'  => (bool) $row['tax_rate_compound'],
			'shipping'  => (bool) $row['tax_rate_shipping'],
			'order'     => (int) $row['tax_rate_order'],
			'class'     => (string) $row['tax_rate_class'],
		);
	}

	/**
	 * Postcodes and cities for a set of rates, keyed by rate ID.
	 *
	 * @param int[] $rate_ids Rate IDs.
	 * @return array<int, array{postcodes:string[], cities:string[]}>
	 */
	private static function locations_for( array $rate_ids ) {
		global $wpdb;

		$rate_ids = array_values( array_filter( array_map( 'absint', $rate_ids ) ) );
		if ( empty( $rate_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $rate_ids ), '%d' ) );
		// WooCommerce has no public getter for rate locations; this mirrors its REST controller.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT tax_rate_id, location_code, location_type FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id IN ( $placeholders ) ORDER BY location_code", $rate_ids ), ARRAY_A );

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id = (int) $row['tax_rate_id'];
			if ( ! isset( $map[ $id ] ) ) {
				$map[ $id ] = array(
					'postcodes' => array(),
					'cities'    => array(),
				);
			}
			$bucket                  = 'postcode' === $row['location_type'] ? 'postcodes' : 'cities';
			$map[ $id ][ $bucket ][] = (string) $row['location_code'];
		}

		return $map;
	}

	/**
	 * Registers mosmcp/list-tax-classes.
	 *
	 * @return void
	 */
	private static function register_list_classes() {
		Naming::register_ability(
			'mosmcp/list-tax-classes',
			array(
				'label'               => __( 'List Tax Classes', 'mosmcp-abilities' ),
				'description'         => __( 'Lists the store\'s WooCommerce tax classes (Standard, Reduced rate, Zero rate and any custom ones) with their slugs, and whether prices are entered with tax. Use a slug as tax_class on products and variations. Read-only. Also known as: VAT classes, tax categories.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'                 => 'object',
						'properties'           => array(
							'taxes_enabled'      => array( 'type' => 'boolean' ),
							'prices_include_tax' => array( 'type' => 'boolean' ),
							'classes'            => array(
								'type'  => 'array',
								'items' => array(
									'type'                 => 'object',
									'properties'           => array(
										'slug'       => array( 'type' => 'string' ),
										'name'       => array( 'type' => 'string' ),
										'rate_count' => array( 'type' => 'integer' ),
									),
									'additionalProperties' => false,
								),
							),
						),
						'additionalProperties' => false,
					)
				),
				'execute_callback'    => array( __CLASS__, 'list_tax_classes' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_manage_settings' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
						'open_world'  => false,
					),
					'required_cap' => WooCommerce_Permissions::MANAGE_SETTINGS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/list-tax-classes.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_tax_classes( $input = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Ability execute callback; the registry passes the input.
		global $wpdb;
		$started_at = microtime( true );

		// One grouped count: loading each class's rates would read every row of a large imported table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count_rows = $wpdb->get_results( "SELECT tax_rate_class, COUNT(*) AS rate_count FROM {$wpdb->prefix}woocommerce_tax_rates GROUP BY tax_rate_class", ARRAY_A );
		$counts     = array();
		foreach ( is_array( $count_rows ) ? $count_rows : array() as $count_row ) {
			$counts[ (string) $count_row['tax_rate_class'] ] = (int) $count_row['rate_count'];
		}

		$classes = array(
			array(
				'slug'       => '',
				'name'       => __( 'Standard', 'mosmcp-abilities' ),
				'rate_count' => isset( $counts[''] ) ? $counts[''] : 0,
			),
		);

		$names = WC_Tax::get_tax_classes();
		$slugs = WC_Tax::get_tax_class_slugs();
		foreach ( $slugs as $index => $slug ) {
			$classes[] = array(
				'slug'       => (string) $slug,
				'name'       => isset( $names[ $index ] ) ? (string) $names[ $index ] : (string) $slug,
				'rate_count' => isset( $counts[ (string) $slug ] ) ? $counts[ (string) $slug ] : 0,
			);
		}

		WooCommerce_Helper::log( 'mosmcp/list-tax-classes', 'success', array() );

		return WooCommerce_Response::success(
			'mosmcp/list-tax-classes',
			array(
				'taxes_enabled'      => wc_tax_enabled(),
				'prices_include_tax' => wc_prices_include_tax(),
				'classes'            => $classes,
			),
			wc_tax_enabled()
				? __( 'Tax classes retrieved.', 'mosmcp-abilities' )
				: __( 'Tax classes retrieved. Taxes are turned off in WooCommerce > Settings > General, so no tax is charged.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/list-tax-rates.
	 *
	 * @return void
	 */
	private static function register_list_rates() {
		Naming::register_ability(
			'mosmcp/list-tax-rates',
			array(
				'label'               => __( 'List Tax Rates', 'mosmcp-abilities' ),
				'description'         => __( 'Lists WooCommerce tax rates with their country, state, postcodes, cities, percentage, name, priority and whether they are compound or apply to shipping. Filter by tax class or country. Read-only. Also known as: VAT rates, sales tax rates, what tax do we charge in California.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'class'    => array(
							'type'        => 'string',
							'description' => __( 'Tax class slug ("" or "standard" for the standard class). Leave out for every class.', 'mosmcp-abilities' ),
						),
						'country'  => array(
							'type'        => 'string',
							'description' => __( 'Two-letter country code, e.g. "US" or "DE". Rates with no country, which apply everywhere, are included too.', 'mosmcp-abilities' ),
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
						),
						'per_page' => array(
							'type'        => 'integer',
							'default'     => 50,
							'description' => __( 'Rates per page, up to 100.', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'  => 'array',
						'items' => self::rate_item_schema(),
					),
					true
				),
				'execute_callback'    => array( __CLASS__, 'list_tax_rates' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_manage_settings' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
						'open_world'  => false,
					),
					'required_cap' => WooCommerce_Permissions::MANAGE_SETTINGS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/list-tax-rates.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_tax_rates( $input = array() ) {
		global $wpdb;
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();
		$paging     = WooCommerce_Validator::validate_pagination( $input, 50, 100 );

		$where = array();
		$args  = array();
		if ( array_key_exists( 'class', $input ) ) {
			$class = sanitize_title( (string) $input['class'] );
			$class = 'standard' === $class ? '' : $class;
			if ( '' !== $class && ! in_array( $class, self::class_slugs(), true ) ) {
				return WooCommerce_Response::error( 'wcab_invalid_tax_class', __( 'Unknown tax class. See mosmcp/list-tax-classes.', 'mosmcp-abilities' ) );
			}
			$where[] = 'tax_rate_class = %s';
			$args[]  = $class;
		}

		$country = isset( $input['country'] ) ? strtoupper( sanitize_text_field( (string) $input['country'] ) ) : '';
		if ( '' !== $country ) {
			// A rate with no country applies to every country, so it belongs in any country's answer.
			$where[] = "( tax_rate_country = %s OR tax_rate_country = '' )";
			$args[]  = $country;
		}

		// Count and page in SQL, as WooCommerce's REST controller does: a store with an
		// imported ZIP-level table can hold tens of thousands of rates.
		$table     = "{$wpdb->prefix}woocommerce_tax_rates";
		$where_sql = $where ? ' WHERE ' . implode( ' AND ', $where ) : '';
		$count_sql = "SELECT COUNT(*) FROM {$table}{$where_sql}";
		$page_sql  = "SELECT * FROM {$table}{$where_sql} ORDER BY tax_rate_order, tax_rate_id LIMIT %d OFFSET %d";
		$page_args = array_merge( $args, array( $paging['per_page'], ( $paging['page'] - 1 ) * $paging['per_page'] ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- the SQL is built only from fixed fragments; every value is a placeholder.
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
		$page_rows = $wpdb->get_results( $wpdb->prepare( $page_sql, $page_args ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$page_rows = is_array( $page_rows ) ? $page_rows : array();
		$locations = self::locations_for( wp_list_pluck( $page_rows, 'tax_rate_id' ) );

		$items = array();
		foreach ( $page_rows as $row ) {
			$id      = (int) $row['tax_rate_id'];
			$items[] = self::shape_rate( $row, isset( $locations[ $id ] ) ? $locations[ $id ] : array() );
		}

		WooCommerce_Helper::log( 'mosmcp/list-tax-rates', 'success', array( 'total' => $total ) );

		return WooCommerce_Response::success(
			'mosmcp/list-tax-rates',
			$items,
			0 === $total ? __( 'No tax rates match.', 'mosmcp-abilities' ) : __( 'Tax rates retrieved.', 'mosmcp-abilities' ),
			WooCommerce_Response::pagination_meta( $total, $paging['page'], $paging['per_page'] ),
			$started_at
		);
	}
}
