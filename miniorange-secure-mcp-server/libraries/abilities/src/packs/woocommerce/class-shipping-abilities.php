<?php
/**
 * WooCommerce shipping read abilities.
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

use WC_Shipping_Method;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WP_Error;

/**
 * Class Shipping_Abilities
 *
 * Registers mosmcp/list-shipping-zones, get-shipping-zone and
 * list-shipping-classes. Also holds the zone summary that other packs reuse,
 * so every ability describes a zone the same way.
 *
 * Zone 0 is WooCommerce's "Locations not covered by your other zones".
 */
class Shipping_Abilities {

	/**
	 * Registers the shipping abilities. Called from {@see WooCommerce_Abilities_Loader}.
	 *
	 * @return void
	 */
	public static function register() {
		self::register_list_zones();
		self::register_get_zone();
		self::register_list_classes();
	}

	/**
	 * Output schema of one zone.
	 *
	 * @param bool $with_settings Whether methods carry their full settings.
	 * @return array<string, mixed>
	 */
	public static function zone_item_schema( $with_settings = false ) {
		$method_properties = array(
			'instance_id' => array( 'type' => 'integer' ),
			'method_id'   => array( 'type' => 'string' ),
			'title'       => array( 'type' => 'string' ),
			'enabled'     => array( 'type' => 'boolean' ),
			'order'       => array( 'type' => 'integer' ),
			'cost'        => array( 'type' => array( 'string', 'null' ) ),
		);

		if ( $with_settings ) {
			$method_properties['settings'] = array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'properties'           => array(
						'key'     => array( 'type' => 'string' ),
						'label'   => array( 'type' => 'string' ),
						'type'    => array( 'type' => 'string' ),
						'value'   => array( 'type' => 'string' ),
						'masked'  => array( 'type' => 'boolean' ),
						'options' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'additionalProperties' => false,
				),
			);
		}

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array( 'type' => 'integer' ),
				'name'      => array( 'type' => 'string' ),
				'order'     => array( 'type' => 'integer' ),
				'locations' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'code' => array( 'type' => 'string' ),
							'type' => array( 'type' => 'string' ),
						),
						'additionalProperties' => false,
					),
				),
				'methods'   => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => $method_properties,
						'additionalProperties' => false,
					),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Describes one shipping zone.
	 *
	 * @param WC_Shipping_Zone $zone          Zone.
	 * @param bool             $with_settings Whether to include every method setting.
	 * @return array<string, mixed>
	 */
	public static function zone_summary( $zone, $with_settings = false ) {
		$locations = array();
		foreach ( $zone->get_zone_locations( 'edit' ) as $location ) {
			$locations[] = array(
				'code' => (string) $location->code,
				'type' => (string) $location->type,
			);
		}

		$methods = array();
		foreach ( $zone->get_shipping_methods( false, 'admin' ) as $method ) {
			if ( $method instanceof WC_Shipping_Method ) {
				$methods[] = self::method_summary( $method, $with_settings );
			}
		}

		return array(
			'id'        => (int) $zone->get_id(),
			'name'      => (string) $zone->get_zone_name( 'edit' ),
			'order'     => (int) $zone->get_zone_order( 'edit' ),
			'locations' => $locations,
			'methods'   => $methods,
		);
	}

	/**
	 * Describes one shipping method instance.
	 *
	 * @param WC_Shipping_Method $method        Method instance.
	 * @param bool               $with_settings Whether to include every setting.
	 * @return array<string, mixed>
	 */
	public static function method_summary( $method, $with_settings = false ) {
		$summary = array(
			'instance_id' => (int) $method->get_instance_id(),
			'method_id'   => (string) $method->id,
			'title'       => (string) $method->get_title(),
			'enabled'     => 'yes' === $method->enabled,
			'order'       => isset( $method->method_order ) ? (int) $method->method_order : 0,
			'cost'        => isset( $method->instance_settings['cost'] ) ? (string) $method->instance_settings['cost'] : null,
		);

		if ( $with_settings ) {
			$settings = array();
			foreach ( $method->get_instance_form_fields() as $key => $field ) {
				$type = isset( $field['type'] ) ? (string) $field['type'] : 'text';
				if ( in_array( $type, array( 'title', 'sectionend' ), true ) ) {
					continue;
				}
				$options = isset( $field['options'] ) && is_array( $field['options'] ) ? array_map( 'strval', array_keys( $field['options'] ) ) : array();
				$value   = isset( $method->instance_settings[ $key ] ) && is_scalar( $method->instance_settings[ $key ] ) ? (string) $method->instance_settings[ $key ] : '';
				// Carrier plugins can keep API credentials as method settings: mask them as gateways do.
				$masked     = Payments_Abilities::is_secret( (string) $key, $type );
				$settings[] = array(
					'key'     => (string) $key,
					'label'   => isset( $field['title'] ) ? wp_strip_all_tags( (string) $field['title'] ) : (string) $key,
					'type'    => $type,
					'value'   => $masked ? ( '' === $value ? Payments_Abilities::MASKED_EMPTY : Payments_Abilities::MASKED_SET ) : $value,
					'masked'  => $masked,
					'options' => $options,
				);
			}
			$summary['settings'] = $settings;
		}

		return $summary;
	}

	/**
	 * Fetches a zone by ID (0 is the "rest of the world" zone).
	 *
	 * @param mixed $raw_id Zone ID from input.
	 * @return WC_Shipping_Zone|WP_Error
	 */
	public static function require_zone( $raw_id ) {
		if ( null === $raw_id || '' === $raw_id || ! is_numeric( $raw_id ) || (int) $raw_id < 0 ) {
			return WooCommerce_Response::error( 'wcab_invalid_id', __( 'A valid zone ID is required. Get one from mosmcp/list-shipping-zones.', 'mosmcp-abilities' ) );
		}

		$zone = WC_Shipping_Zones::get_zone( (int) $raw_id );
		if ( ! $zone instanceof WC_Shipping_Zone ) {
			return WooCommerce_Response::error( 'wcab_zone_not_found', __( 'No shipping zone was found with that ID. Get zone IDs from mosmcp/list-shipping-zones.', 'mosmcp-abilities' ) );
		}

		return $zone;
	}

	/**
	 * Registers mosmcp/list-shipping-zones.
	 *
	 * @return void
	 */
	private static function register_list_zones() {
		Naming::register_ability(
			'mosmcp/list-shipping-zones',
			array(
				'label'               => __( 'List Shipping Zones', 'mosmcp-abilities' ),
				'description'         => __( 'Lists every WooCommerce shipping zone in matching order, with its regions (countries, states, postcodes) and its shipping methods with their cost. Zone 0 covers locations no other zone matches. Read-only. Also known as: shipping rates, where do we ship, delivery zones, shipping costs.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'  => 'array',
						'items' => self::zone_item_schema( false ),
					)
				),
				'execute_callback'    => array( __CLASS__, 'list_shipping_zones' ),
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
	 * Executes mosmcp/list-shipping-zones.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_shipping_zones( $input = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Ability execute callback; the registry passes the input.
		$started_at = microtime( true );

		$zones = array();
		foreach ( WC_Shipping_Zones::get_zones( 'admin' ) as $data ) {
			$zone = WC_Shipping_Zones::get_zone( (int) $data['id'] );
			if ( $zone instanceof WC_Shipping_Zone ) {
				$zones[] = self::zone_summary( $zone );
			}
		}
		$zones[] = self::zone_summary( new WC_Shipping_Zone( 0 ) );

		WooCommerce_Helper::log( 'mosmcp/list-shipping-zones', 'success', array( 'count' => count( $zones ) ) );

		return WooCommerce_Response::success(
			'mosmcp/list-shipping-zones',
			$zones,
			__( 'Shipping zones retrieved.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/get-shipping-zone.
	 *
	 * @return void
	 */
	private static function register_get_zone() {
		Naming::register_ability(
			'mosmcp/get-shipping-zone',
			array(
				'label'               => __( 'Get Shipping Zone', 'mosmcp-abilities' ),
				'description'         => __( 'Gets one WooCommerce shipping zone with its regions and every setting of each shipping method (cost formula, tax status, free shipping minimum and so on). Use 0 for the zone covering everywhere else. Read-only. Also known as: shipping zone details, how much is shipping to the UK.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'id' ),
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'The zone ID (required). 0 is "Locations not covered by your other zones".', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema( self::zone_item_schema( true ) ),
				'execute_callback'    => array( __CLASS__, 'get_shipping_zone' ),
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
	 * Executes mosmcp/get-shipping-zone.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_shipping_zone( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$zone = self::require_zone( isset( $input['id'] ) ? $input['id'] : null );
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		WooCommerce_Helper::log( 'mosmcp/get-shipping-zone', 'success', array( 'id' => $zone->get_id() ) );

		return WooCommerce_Response::success(
			'mosmcp/get-shipping-zone',
			self::zone_summary( $zone, true ),
			__( 'Shipping zone retrieved.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/list-shipping-classes.
	 *
	 * @return void
	 */
	private static function register_list_classes() {
		Naming::register_ability(
			'mosmcp/list-shipping-classes',
			array(
				'label'               => __( 'List Shipping Classes', 'mosmcp-abilities' ),
				'description'         => __( 'Lists WooCommerce shipping classes with their slug and how many products use each. Use a slug as shipping_class on products and variations. Read-only. Also known as: shipping groups, bulky items class, heavy items.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'properties'           => array(
								'id'          => array( 'type' => 'integer' ),
								'name'        => array( 'type' => 'string' ),
								'slug'        => array( 'type' => 'string' ),
								'description' => array( 'type' => 'string' ),
								'count'       => array( 'type' => 'integer' ),
							),
							'additionalProperties' => false,
						),
					)
				),
				'execute_callback'    => array( __CLASS__, 'list_shipping_classes' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_read_products' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
						'open_world'  => false,
					),
					'required_cap' => WooCommerce_Permissions::READ_PRODUCTS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/list-shipping-classes.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_shipping_classes( $input = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Ability execute callback; the registry passes the input.
		$started_at = microtime( true );

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_shipping_class',
				'hide_empty' => false,
			)
		);

		$classes = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$classes[] = array(
				'id'          => (int) $term->term_id,
				'name'        => (string) $term->name,
				'slug'        => (string) $term->slug,
				'description' => (string) $term->description,
				'count'       => (int) $term->count,
			);
		}

		WooCommerce_Helper::log( 'mosmcp/list-shipping-classes', 'success', array( 'count' => count( $classes ) ) );

		return WooCommerce_Response::success(
			'mosmcp/list-shipping-classes',
			$classes,
			empty( $classes ) ? __( 'This store has no shipping classes.', 'mosmcp-abilities' ) : __( 'Shipping classes retrieved.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}
}
