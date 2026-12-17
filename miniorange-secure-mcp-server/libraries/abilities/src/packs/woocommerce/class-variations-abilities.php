<?php
/**
 * WooCommerce product variation abilities.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Woocommerce;

use MoSMCP\Abilities\Naming;
use MoSMCP\Abilities\Packs\Site\Site_Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This library authors every translatable string under its own fixed text domain
 * ('mosmcp-abilities'). The host plugin remaps them to its own text domain at
 * runtime via Abilities_Library::init(), so the domain intentionally does not
 * match any host plugin's slug.
 */
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

use Exception;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Error;

/**
 * Class Variations_Abilities
 *
 * Registers mosmcp/list-product-variations, get-product-variation,
 * create-product-variation, update-product-variation and
 * delete-product-variation. Field names mirror the WooCommerce REST API v3
 * Product Variation object.
 *
 * A variation's attributes must match the parent's variation attributes (the
 * ones set with variation: true through set-product-attributes). Attributes are
 * matched by taxonomy (pa_color), label (Color) or custom name, and options by
 * slug or name, case-insensitively. An attribute left out means "Any".
 */
class Variations_Abilities {

	/**
	 * Variation post statuses: publish is enabled, private is disabled.
	 */
	const STATUSES = array( 'publish', 'private' );

	/**
	 * Registers every variation ability. Called from {@see WooCommerce_Abilities_Loader}.
	 *
	 * @return void
	 */
	public static function register() {
		$item = self::variation_item_schema();

		self::register_list( $item );
		self::register_get( $item );
		self::register_create( $item );
		self::register_update( $item );
		self::register_delete();
	}

	/**
	 * Output schema of one variation.
	 *
	 * @return array<string, mixed>
	 */
	public static function variation_item_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'                => array( 'type' => 'integer' ),
				'parent_id'         => array( 'type' => 'integer' ),
				'name'              => array( 'type' => 'string' ),
				'sku'               => array( 'type' => 'string' ),
				'enabled'           => array( 'type' => 'boolean' ),
				'description'       => array( 'type' => 'string' ),
				'price'             => array( 'type' => 'string' ),
				'regular_price'     => array( 'type' => 'string' ),
				'sale_price'        => array( 'type' => 'string' ),
				'on_sale'           => array( 'type' => 'boolean' ),
				'date_on_sale_from' => array( 'type' => array( 'string', 'null' ) ),
				'date_on_sale_to'   => array( 'type' => array( 'string', 'null' ) ),
				'virtual'           => array( 'type' => 'boolean' ),
				'downloadable'      => array( 'type' => 'boolean' ),
				'manage_stock'      => array( 'type' => array( 'boolean', 'string' ) ),
				'stock_quantity'    => array( 'type' => array( 'integer', 'null' ) ),
				'stock_status'      => array( 'type' => 'string' ),
				'backorders'        => array( 'type' => 'string' ),
				'weight'            => array( 'type' => 'string' ),
				'dimensions'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'length' => array( 'type' => 'string' ),
						'width'  => array( 'type' => 'string' ),
						'height' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'tax_class'         => array( 'type' => 'string' ),
				'shipping_class'    => array( 'type' => 'string' ),
				'image'             => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'id'  => array( 'type' => 'integer' ),
						'src' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'attributes'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'name'   => array( 'type' => 'string' ),
							'label'  => array( 'type' => 'string' ),
							'option' => array( 'type' => 'string' ),
						),
						'additionalProperties' => false,
					),
				),
				'menu_order'        => array( 'type' => 'integer' ),
				'permalink'         => array( 'type' => 'string' ),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Builds the variation summary returned by every variation ability.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @return array<string, mixed>
	 */
	public static function variation_summary( $variation ) {
		$sale_from = $variation->get_date_on_sale_from();
		$sale_to   = $variation->get_date_on_sale_to();
		// 'edit': the default view context falls back to the parent's image, hiding a removal.
		$image_id = (int) $variation->get_image_id( 'edit' );

		$attributes = array();
		foreach ( $variation->get_attributes() as $key => $option ) {
			$attributes[] = array(
				'name'   => (string) $key,
				'label'  => (string) wc_attribute_label( $key, $variation ),
				'option' => '' === (string) $option ? 'any' : (string) $option,
			);
		}

		$shipping_class = '';
		$class_id       = (int) $variation->get_shipping_class_id( 'edit' );
		if ( $class_id > 0 ) {
			$term           = get_term( $class_id, 'product_shipping_class' );
			$shipping_class = ( $term && ! is_wp_error( $term ) ) ? (string) $term->slug : '';
		}

		return array(
			'id'                => $variation->get_id(),
			'parent_id'         => $variation->get_parent_id(),
			'name'              => $variation->get_name(),
			'sku'               => $variation->get_sku( 'edit' ),
			'enabled'           => 'publish' === $variation->get_status(),
			'description'       => $variation->get_description( 'edit' ),
			'price'             => (string) $variation->get_price(),
			'regular_price'     => (string) $variation->get_regular_price( 'edit' ),
			'sale_price'        => (string) $variation->get_sale_price( 'edit' ),
			'on_sale'           => $variation->is_on_sale(),
			'date_on_sale_from' => $sale_from ? $sale_from->date( 'Y-m-d' ) : null,
			'date_on_sale_to'   => $sale_to ? $sale_to->date( 'Y-m-d' ) : null,
			'virtual'           => $variation->is_virtual(),
			'downloadable'      => $variation->is_downloadable(),
			// 'parent' means the parent product manages stock for this variation.
			'manage_stock'      => $variation->get_manage_stock(),
			'stock_quantity'    => $variation->get_manage_stock() ? $variation->get_stock_quantity() : null,
			'stock_status'      => $variation->get_stock_status(),
			'backorders'        => $variation->get_backorders(),
			'weight'            => (string) $variation->get_weight( 'edit' ),
			'dimensions'        => array(
				'length' => (string) $variation->get_length( 'edit' ),
				'width'  => (string) $variation->get_width( 'edit' ),
				'height' => (string) $variation->get_height( 'edit' ),
			),
			'tax_class'         => (string) $variation->get_tax_class( 'edit' ),
			'shipping_class'    => $shipping_class,
			'image'             => $image_id > 0
				? array(
					'id'  => $image_id,
					'src' => (string) wp_get_attachment_url( $image_id ),
				)
				: null,
			'attributes'        => $attributes,
			'menu_order'        => (int) $variation->get_menu_order(),
			'permalink'         => (string) $variation->get_permalink(),
		);
	}

	/**
	 * Input properties shared by create and update.
	 *
	 * @return array<string, mixed>
	 */
	private static function writable_properties() {
		return array(
			'attributes'        => array(
				'type'                 => 'object',
				'description'          => __( 'Which option of each variation attribute this variation is, as a map of attribute to option, e.g. {"Color": "Red", "Size": "L"}. Use the attribute label, taxonomy (pa_color) or custom name, and the option name or slug. Use "any" to match any option. An attribute left out matches any option on a new variation, and keeps its current option on an update.', 'mosmcp-abilities' ),
				'additionalProperties' => array( 'type' => 'string' ),
			),
			'sku'               => array(
				'type'        => 'string',
				'description' => __( 'Stock keeping unit. Must be unique across the store.', 'mosmcp-abilities' ),
			),
			'enabled'           => array(
				'type'        => 'boolean',
				'description' => __( 'Whether customers can buy this variation.', 'mosmcp-abilities' ),
			),
			'description'       => array(
				'type'        => 'string',
				'description' => __( 'Variation description shown when it is selected.', 'mosmcp-abilities' ),
			),
			'regular_price'     => array(
				'type'        => 'string',
				'description' => __( 'Regular price, e.g. "29.99". A variation with no price cannot be bought.', 'mosmcp-abilities' ),
			),
			'sale_price'        => array(
				'type'        => 'string',
				'description' => __( 'Sale price. Must be lower than the regular price. Empty string removes the sale.', 'mosmcp-abilities' ),
			),
			'date_on_sale_from' => array(
				'type'        => 'string',
				'description' => __( 'Sale start date (YYYY-MM-DD). Empty string clears it.', 'mosmcp-abilities' ),
			),
			'date_on_sale_to'   => array(
				'type'        => 'string',
				'description' => __( 'Sale end date (YYYY-MM-DD). Empty string clears it.', 'mosmcp-abilities' ),
			),
			'virtual'           => array(
				'type'        => 'boolean',
				'description' => __( 'Whether the variation is virtual (no shipping).', 'mosmcp-abilities' ),
			),
			'downloadable'      => array(
				'type'        => 'boolean',
				'description' => __( 'Whether the variation is downloadable.', 'mosmcp-abilities' ),
			),
			'manage_stock'      => array(
				'type'        => 'boolean',
				'description' => __( 'Whether WooCommerce tracks stock for this variation on its own.', 'mosmcp-abilities' ),
			),
			'stock_quantity'    => array(
				'type'        => 'integer',
				'description' => __( 'Stock quantity. Turns on manage_stock, so do not send it with manage_stock false.', 'mosmcp-abilities' ),
			),
			'stock_status'      => array(
				'type'        => 'string',
				'enum'        => Products_Abilities::STOCK_STATUSES,
				'description' => __( 'Stock status, used when stock is not managed.', 'mosmcp-abilities' ),
			),
			'backorders'        => array(
				'type'        => 'string',
				'enum'        => Products_Abilities::BACKORDER_OPTIONS,
				'description' => __( 'Whether to allow backorders when out of stock.', 'mosmcp-abilities' ),
			),
			'weight'            => array(
				'type'        => 'string',
				'description' => __( 'Weight in the store\'s weight unit.', 'mosmcp-abilities' ),
			),
			'dimensions'        => array(
				'type'                 => 'object',
				'description'          => __( 'Length, width and height in the store\'s dimension unit.', 'mosmcp-abilities' ),
				'properties'           => array(
					'length' => array( 'type' => 'string' ),
					'width'  => array( 'type' => 'string' ),
					'height' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'tax_class'         => array(
				'type'        => 'string',
				'description' => __( 'Tax class slug, "" for the standard class, or "parent" to use the parent product\'s. See mosmcp/list-tax-classes.', 'mosmcp-abilities' ),
			),
			'shipping_class'    => array(
				'type'        => 'string',
				'description' => __( 'Shipping class slug, or "" to use the parent product\'s. See mosmcp/list-shipping-classes.', 'mosmcp-abilities' ),
			),
			'image_id'          => array(
				'type'        => 'integer',
				'description' => __( 'Media library attachment ID for the variation image. 0 removes it.', 'mosmcp-abilities' ),
			),
			'menu_order'        => array(
				'type'        => 'integer',
				'description' => __( 'Sort position among the product\'s variations.', 'mosmcp-abilities' ),
			),
		);
	}

	/**
	 * Registers mosmcp/list-product-variations.
	 *
	 * @param array<string, mixed> $item Variation schema.
	 * @return void
	 */
	private static function register_list( array $item ) {
		Naming::register_ability(
			'mosmcp/list-product-variations',
			array(
				'label'               => __( 'List Product Variations', 'mosmcp-abilities' ),
				'description'         => __( 'Lists the variations of a variable WooCommerce product with each one\'s attributes, price, stock and SKU. Start here to get the variation IDs the other variation abilities need. Also known as: sizes and colours, product options, variants, what sizes are in stock.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'product_id' ),
					'properties'           => array(
						'product_id'   => array(
							'type'        => 'integer',
							'description' => __( 'The variable product\'s ID (required).', 'mosmcp-abilities' ),
						),
						'stock_status' => array(
							'type'        => 'string',
							'enum'        => Products_Abilities::STOCK_STATUSES,
							'description' => __( 'Only variations with this stock status.', 'mosmcp-abilities' ),
						),
						'page'         => array(
							'type'        => 'integer',
							'default'     => 1,
							'description' => __( 'Page number.', 'mosmcp-abilities' ),
						),
						'per_page'     => array(
							'type'        => 'integer',
							'default'     => 50,
							'description' => __( 'Variations per page, up to 100.', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'  => 'array',
						'items' => $item,
					),
					true
				),
				'execute_callback'    => array( __CLASS__, 'list_variations' ),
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
	 * Executes mosmcp/list-product-variations.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_variations( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$parent = self::require_variable_parent( isset( $input['product_id'] ) ? $input['product_id'] : null );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		// Variations are readable only when their product is.
		if ( ! WooCommerce_Permissions::can_read_product( $parent->get_id() ) ) {
			WooCommerce_Helper::log( 'mosmcp/list-product-variations', 'failure', array( 'product_id' => $parent->get_id() ) );
			return WooCommerce_Response::error( 'wcab_product_forbidden', __( 'This account cannot read that product, because it belongs to another user and is not published.', 'mosmcp-abilities' ) );
		}

		$paging = WooCommerce_Validator::validate_pagination( $input, 50, 100 );
		$args   = array(
			'type'     => 'variation',
			'parent'   => $parent->get_id(),
			'status'   => self::STATUSES,
			'limit'    => $paging['per_page'],
			'page'     => $paging['page'],
			'orderby'  => 'menu_order',
			'order'    => 'ASC',
			'paginate' => true,
		);

		if ( ! empty( $input['stock_status'] ) ) {
			$stock = WooCommerce_Validator::validate_enum( $input['stock_status'], Products_Abilities::STOCK_STATUSES, __( 'stock_status', 'mosmcp-abilities' ) );
			if ( is_wp_error( $stock ) ) {
				return $stock;
			}
			$args['stock_status'] = $stock;
		}

		$results = wc_get_products( $args );
		$items   = array();
		foreach ( $results->products as $variation ) {
			if ( $variation instanceof WC_Product_Variation ) {
				$items[] = self::variation_summary( $variation );
			}
		}

		WooCommerce_Helper::log( 'mosmcp/list-product-variations', 'success', array( 'product_id' => $parent->get_id() ) );

		return WooCommerce_Response::success(
			'mosmcp/list-product-variations',
			$items,
			0 === (int) $results->total
				? __( 'This product has no variations yet. Add one with mosmcp/create-product-variation.', 'mosmcp-abilities' )
				: __( 'Variations retrieved.', 'mosmcp-abilities' ),
			WooCommerce_Response::pagination_meta( (int) $results->total, $paging['page'], $paging['per_page'] ),
			$started_at
		);
	}

	/**
	 * Registers mosmcp/get-product-variation.
	 *
	 * @param array<string, mixed> $item Variation schema.
	 * @return void
	 */
	private static function register_get( array $item ) {
		Naming::register_ability(
			'mosmcp/get-product-variation',
			array(
				'label'               => __( 'Get Product Variation', 'mosmcp-abilities' ),
				'description'         => __( 'Gets one WooCommerce product variation in full: attributes, prices, sale dates, stock, shipping and image. Get the ID from mosmcp/list-product-variations. Also known as: variant details, price of the large size.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'id' ),
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'The variation ID (required).', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema( $item ),
				'execute_callback'    => array( __CLASS__, 'get_variation' ),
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
	 * Executes mosmcp/get-product-variation.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_variation( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$variation = self::require_variation( isset( $input['id'] ) ? $input['id'] : null );
		if ( is_wp_error( $variation ) ) {
			return $variation;
		}
		// Variation IDs can be guessed, so check the product they belong to.
		if ( ! WooCommerce_Permissions::can_read_product( $variation->get_parent_id() ) ) {
			WooCommerce_Helper::log( 'mosmcp/get-product-variation', 'failure', array( 'id' => $variation->get_id() ) );
			return WooCommerce_Response::error( 'wcab_product_forbidden', __( 'This account cannot read that product, because it belongs to another user and is not published.', 'mosmcp-abilities' ) );
		}

		WooCommerce_Helper::log( 'mosmcp/get-product-variation', 'success', array( 'id' => $variation->get_id() ) );

		return WooCommerce_Response::success(
			'mosmcp/get-product-variation',
			self::variation_summary( $variation ),
			__( 'Variation retrieved.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/create-product-variation.
	 *
	 * @param array<string, mixed> $item Variation schema.
	 * @return void
	 */
	private static function register_create( array $item ) {
		Naming::register_ability(
			'mosmcp/create-product-variation',
			array(
				'label'               => __( 'Create Product Variation', 'mosmcp-abilities' ),
				'description'         => __( 'Adds one variation to a variable WooCommerce product, for example Size L in Red at 29.99. The product must already have variation attributes (set with mosmcp/set-product-attributes, variation true). A variation needs a regular price before it can be bought. Also known as: add a size, add a colour, new variant.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'product_id' ),
					'properties'           => array_merge(
						array(
							'product_id' => array(
								'type'        => 'integer',
								'description' => __( 'The variable product\'s ID (required).', 'mosmcp-abilities' ),
							),
						),
						self::writable_properties()
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema( $item ),
				'execute_callback'    => array( __CLASS__, 'create_variation' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_edit_products' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
						'open_world'  => true,
					),
					'required_cap' => WooCommerce_Permissions::EDIT_PRODUCTS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/create-product-variation.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create_variation( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$parent = self::require_variable_parent( isset( $input['product_id'] ) ? $input['product_id'] : null );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		if ( ! WooCommerce_Permissions::can_edit_product( $parent->get_id() ) ) {
			return WooCommerce_Response::error( 'wcab_cannot_edit', __( 'You are not allowed to edit this product.', 'mosmcp-abilities' ) );
		}
		if ( empty( self::variation_attributes( $parent ) ) ) {
			return WooCommerce_Response::error( 'wcab_no_variation_attributes', __( 'This product has no variation attributes yet. Add them with mosmcp/set-product-attributes (variation true) first.', 'mosmcp-abilities' ) );
		}

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_status( 'publish' );

		$applied = self::apply_fields( $variation, $parent, $input );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$variation_id = $variation->save();
		if ( ! $variation_id ) {
			WooCommerce_Helper::log( 'mosmcp/create-product-variation', 'failure', array( 'product_id' => $parent->get_id() ) );
			return WooCommerce_Response::error( 'wcab_variation_create_failed', __( 'The variation could not be created.', 'mosmcp-abilities' ) );
		}
		WC_Product_Variable::sync( $parent->get_id() );

		WooCommerce_Helper::log( 'mosmcp/create-product-variation', 'success', array( 'id' => $variation_id ) );

		return WooCommerce_Response::success(
			'mosmcp/create-product-variation',
			self::variation_summary( wc_get_product( $variation_id ) ),
			'' === (string) $variation->get_regular_price( 'edit' )
				? __( 'Variation created. It has no price yet, so customers cannot buy it until one is set.', 'mosmcp-abilities' )
				: __( 'Variation created.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/update-product-variation.
	 *
	 * @param array<string, mixed> $item Variation schema.
	 * @return void
	 */
	private static function register_update( array $item ) {
		Naming::register_ability(
			'mosmcp/update-product-variation',
			array(
				'label'               => __( 'Update Product Variation', 'mosmcp-abilities' ),
				'description'         => __( 'Changes one WooCommerce product variation: price, sale price and dates, stock, SKU, attributes, weight, dimensions, tax or shipping class, image, or whether it can be bought. Provide the variation ID and at least one field. Also known as: change the price of a size, restock a colour, put a variant on sale, disable a variant.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'id' ),
					'properties'           => array_merge(
						array(
							'id' => array(
								'type'        => 'integer',
								'description' => __( 'The variation ID (required).', 'mosmcp-abilities' ),
							),
						),
						self::writable_properties()
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema( $item ),
				'execute_callback'    => array( __CLASS__, 'update_variation' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_edit_products' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
						'open_world'  => true,
					),
					'required_cap' => WooCommerce_Permissions::EDIT_PRODUCTS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/update-product-variation.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_variation( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$variation = self::require_variation( isset( $input['id'] ) ? $input['id'] : null );
		if ( is_wp_error( $variation ) ) {
			return $variation;
		}
		if ( ! WooCommerce_Permissions::can_edit_product( $variation->get_parent_id() ) ) {
			return WooCommerce_Response::error( 'wcab_cannot_edit', __( 'You are not allowed to edit this product.', 'mosmcp-abilities' ) );
		}

		$fields = array_intersect_key( $input, self::writable_properties() );
		if ( empty( $fields ) ) {
			return WooCommerce_Response::nothing_to_update_error();
		}

		$parent = wc_get_product( $variation->get_parent_id() );
		// Attributes are resolved against the parent; without it they would be skipped silently.
		if ( ! $parent && isset( $input['attributes'] ) ) {
			return WooCommerce_Response::error( 'wcab_parent_not_found', __( 'The parent product of this variation could not be loaded, so its attributes cannot be changed. Other fields can still be updated without attributes.', 'mosmcp-abilities' ) );
		}
		$applied = self::apply_fields( $variation, $parent, $input );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$variation->save();
		WC_Product_Variable::sync( $variation->get_parent_id() );

		WooCommerce_Helper::log( 'mosmcp/update-product-variation', 'success', array( 'id' => $variation->get_id() ) );

		return WooCommerce_Response::success(
			'mosmcp/update-product-variation',
			self::variation_summary( wc_get_product( $variation->get_id() ) ),
			__( 'Variation updated.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/delete-product-variation.
	 *
	 * @return void
	 */
	private static function register_delete() {
		Naming::register_ability(
			'mosmcp/delete-product-variation',
			array(
				'label'               => __( 'Delete Product Variation', 'mosmcp-abilities' ),
				'description'         => __( 'Permanently deletes one WooCommerce product variation. Past orders keep their line items. This cannot be undone; to hide a variation instead, set enabled false with mosmcp/update-product-variation. Also known as: remove a size, remove a colour, delete variant.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'id' ),
					'properties'           => array(
						'id'      => array(
							'type'        => 'integer',
							'description' => __( 'The variation ID (required).', 'mosmcp-abilities' ),
						),
						'confirm' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Must be true. The variation is deleted for good, so confirm with the person first.', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'                 => 'object',
						'properties'           => array(
							'id'        => array( 'type' => 'integer' ),
							'parent_id' => array( 'type' => 'integer' ),
							'deleted'   => array( 'type' => 'boolean' ),
						),
						'additionalProperties' => false,
					)
				),
				'execute_callback'    => array( __CLASS__, 'delete_variation' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_delete_products' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
						'open_world'  => false,
					),
					'required_cap' => WooCommerce_Permissions::DELETE_PRODUCTS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/delete-product-variation.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete_variation( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$variation = self::require_variation( isset( $input['id'] ) ? $input['id'] : null );
		if ( is_wp_error( $variation ) ) {
			return $variation;
		}
		if ( ! WooCommerce_Permissions::can_delete_product( $variation->get_id() ) ) {
			return WooCommerce_Response::error( 'wcab_cannot_delete', __( 'You are not allowed to delete this variation.', 'mosmcp-abilities' ) );
		}
		$unconfirmed = Site_Support::require_confirm(
			$input,
			sprintf(
				/* translators: 1: variation name, 2: variation ID. */
				__( 'variation "%1$s" (ID %2$d) will be deleted permanently', 'mosmcp-abilities' ),
				wp_strip_all_tags( $variation->get_name() ),
				$variation->get_id()
			)
		);
		if ( $unconfirmed instanceof WP_Error ) {
			return $unconfirmed;
		}

		$variation_id = $variation->get_id();
		$parent_id    = $variation->get_parent_id();
		$deleted      = (bool) $variation->delete( true );

		if ( ! $deleted ) {
			WooCommerce_Helper::log( 'mosmcp/delete-product-variation', 'failure', array( 'id' => $variation_id ) );
			return WooCommerce_Response::error( 'wcab_variation_delete_failed', __( 'The variation could not be deleted.', 'mosmcp-abilities' ) );
		}
		WC_Product_Variable::sync( $parent_id );

		WooCommerce_Helper::log( 'mosmcp/delete-product-variation', 'success', array( 'id' => $variation_id ) );

		return WooCommerce_Response::success(
			'mosmcp/delete-product-variation',
			array(
				'id'        => $variation_id,
				'parent_id' => $parent_id,
				'deleted'   => true,
			),
			__( 'Variation deleted.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Fetches a variable product by ID.
	 *
	 * @param mixed $raw_id Product ID from input.
	 * @return WC_Product_Variable|WP_Error
	 */
	public static function require_variable_parent( $raw_id ) {
		$product_id = WooCommerce_Validator::validate_id( $raw_id, __( 'product ID', 'mosmcp-abilities' ) );
		if ( is_wp_error( $product_id ) ) {
			return $product_id;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return WooCommerce_Response::error( 'wcab_product_not_found', __( 'No product was found with that ID.', 'mosmcp-abilities' ) );
		}
		if ( ! $product->is_type( 'variable' ) ) {
			return WooCommerce_Response::error(
				'wcab_not_variable',
				sprintf(
					/* translators: %s: product type, e.g. "simple" */
					__( 'This is a %s product. Only variable products have variations; create one with mosmcp/create-product (type variable).', 'mosmcp-abilities' ),
					$product->get_type()
				)
			);
		}

		return $product;
	}

	/**
	 * Fetches a variation by ID.
	 *
	 * @param mixed $raw_id Variation ID from input.
	 * @return WC_Product_Variation|WP_Error
	 */
	public static function require_variation( $raw_id ) {
		$variation_id = WooCommerce_Validator::validate_id( $raw_id, __( 'variation ID', 'mosmcp-abilities' ) );
		if ( is_wp_error( $variation_id ) ) {
			return $variation_id;
		}

		$variation = wc_get_product( $variation_id );
		if ( ! $variation instanceof WC_Product_Variation ) {
			return WooCommerce_Response::error( 'wcab_variation_not_found', __( 'No variation was found with that ID. Get variation IDs from mosmcp/list-product-variations.', 'mosmcp-abilities' ) );
		}

		return $variation;
	}

	/**
	 * The parent's attributes that define variations, with their allowed options.
	 *
	 * @param WC_Product $parent_product Variable product.
	 * @return array<string, array{key:string, name:string, label:string, options:array<string, string>}>
	 *         Keyed by the attribute key a variation stores; options map stored value => display name.
	 */
	public static function variation_attributes( $parent_product ) {
		$result = array();

		// WooCommerce keys attributes, and the variation meta it reads, by sanitize_title( name ).
		// For a non-Latin name (pa_размер) that is the encoded form, not the raw name.
		foreach ( $parent_product->get_attributes() as $key => $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}

			$key     = (string) $key;
			$name    = $attribute->get_name();
			$options = array();

			if ( $attribute->is_taxonomy() ) {
				$terms = $attribute->get_terms();
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$options[ (string) $term->slug ] = (string) $term->name;
				}
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$options[ (string) $option ] = (string) $option;
				}
			}

			$result[ $key ] = array(
				'key'     => $key,
				'name'    => $name,
				'label'   => (string) wc_attribute_label( $name, $parent_product ),
				'options' => $options,
			);
		}

		return $result;
	}

	/**
	 * Turns {attribute: option} input into the map a variation stores.
	 *
	 * @param WC_Product            $parent_product  Variable product.
	 * @param array<string, mixed>  $raw     Input map.
	 * @param array<string, string> $current The variation's stored attributes; attributes left out keep these (empty for a new variation).
	 * @return array<string, string>|WP_Error
	 */
	public static function resolve_attributes( $parent_product, array $raw, array $current = array() ) {
		$allowed  = self::variation_attributes( $parent_product );
		$resolved = array();

		foreach ( $raw as $raw_name => $raw_option ) {
			$wanted = strtolower( trim( (string) $raw_name ) );
			$match  = null;

			foreach ( $allowed as $attribute ) {
				$names = array(
					strtolower( $attribute['key'] ),
					strtolower( $attribute['name'] ),
					strtolower( $attribute['label'] ),
					sanitize_title( $attribute['label'] ),
				);
				if ( in_array( $wanted, $names, true ) || in_array( sanitize_title( $wanted ), $names, true ) ) {
					$match = $attribute;
					break;
				}
			}

			if ( null === $match ) {
				return WooCommerce_Response::error(
					'wcab_unknown_attribute',
					sprintf(
						/* translators: 1: attribute name given, 2: comma-separated attribute labels */
						__( '"%1$s" is not a variation attribute of this product. Use one of: %2$s.', 'mosmcp-abilities' ),
						(string) $raw_name,
						implode( ', ', wp_list_pluck( $allowed, 'label' ) )
					)
				);
			}

			$option = trim( (string) $raw_option );
			if ( '' === $option || 'any' === strtolower( $option ) ) {
				$resolved[ $match['key'] ] = '';
				continue;
			}

			$stored = null;
			foreach ( $match['options'] as $value => $label ) {
				if ( strtolower( $option ) === strtolower( (string) $value ) || strtolower( $option ) === strtolower( $label ) || sanitize_title( $option ) === (string) $value ) {
					$stored = (string) $value;
					break;
				}
			}

			if ( null === $stored ) {
				return WooCommerce_Response::error(
					'wcab_unknown_attribute_option',
					sprintf(
						/* translators: 1: option given, 2: attribute label, 3: comma-separated options */
						__( '"%1$s" is not an option of %2$s. Use one of: %3$s, or add the option with mosmcp/set-product-attributes.', 'mosmcp-abilities' ),
						$option,
						$match['label'],
						implode( ', ', array_values( $match['options'] ) )
					)
				);
			}

			$resolved[ $match['key'] ] = $stored;
		}

		// Attributes left out keep their current option on an update, and mean "Any"
		// (stored as an empty value) on a new variation. "any" can always be asked for.
		foreach ( array_keys( $allowed ) as $key ) {
			if ( ! array_key_exists( $key, $resolved ) ) {
				$resolved[ $key ] = isset( $current[ $key ] ) ? (string) $current[ $key ] : '';
			}
		}

		return $resolved;
	}

	/**
	 * Applies writable input fields to a variation. Validates before setting.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @param WC_Product|false     $parent_product    Parent product.
	 * @param array<string, mixed> $input     Ability input.
	 * @return true|WP_Error
	 */
	public static function apply_fields( $variation, $parent_product, array $input ) {
		try {
			$raw_attributes = isset( $input['attributes'] ) && is_array( $input['attributes'] ) ? $input['attributes'] : null;
			// A new variation always gets attributes (all "any" when none are given), so the
			// duplicate check below also stops a second identical "any" variation.
			if ( null === $raw_attributes && 0 === $variation->get_id() ) {
				$raw_attributes = array();
			}
			if ( null !== $raw_attributes && $parent_product ) {
				$attributes = self::resolve_attributes( $parent_product, $raw_attributes, $variation->get_attributes() );
				if ( is_wp_error( $attributes ) ) {
					return $attributes;
				}
				$duplicate = self::find_duplicate( $parent_product, $attributes, $variation->get_id() );
				if ( $duplicate > 0 ) {
					return WooCommerce_Response::error(
						'wcab_duplicate_variation',
						sprintf(
							/* translators: %d: existing variation ID */
							__( 'Variation %d already has exactly these attributes. Update that one instead.', 'mosmcp-abilities' ),
							$duplicate
						)
					);
				}
				$variation->set_attributes( $attributes );
			}

			if ( isset( $input['sku'] ) ) {
				$variation->set_sku( wc_clean( (string) $input['sku'] ) );
			}
			if ( isset( $input['enabled'] ) ) {
				$variation->set_status( $input['enabled'] ? 'publish' : 'private' );
			}
			if ( isset( $input['description'] ) ) {
				$variation->set_description( wp_kses_post( (string) $input['description'] ) );
			}

			if ( isset( $input['regular_price'] ) ) {
				$regular = '' === (string) $input['regular_price'] ? '' : WooCommerce_Validator::validate_price( $input['regular_price'], __( 'regular_price', 'mosmcp-abilities' ) );
				if ( is_wp_error( $regular ) ) {
					return $regular;
				}
				$variation->set_regular_price( $regular );
			}
			if ( isset( $input['sale_price'] ) ) {
				$sale = '' === (string) $input['sale_price'] ? '' : WooCommerce_Validator::validate_price( $input['sale_price'], __( 'sale_price', 'mosmcp-abilities' ) );
				if ( is_wp_error( $sale ) ) {
					return $sale;
				}
				$variation->set_sale_price( $sale );
			}
			$regular_now = (string) $variation->get_regular_price( 'edit' );
			$sale_now    = (string) $variation->get_sale_price( 'edit' );
			if ( '' !== $sale_now && '' !== $regular_now && (float) $sale_now >= (float) $regular_now ) {
				return WooCommerce_Response::error( 'wcab_sale_not_lower', __( 'The sale price must be lower than the regular price.', 'mosmcp-abilities' ) );
			}

			$sale_dates = array();
			foreach ( array( 'date_on_sale_from', 'date_on_sale_to' ) as $date_field ) {
				if ( ! isset( $input[ $date_field ] ) ) {
					continue;
				}
				if ( '' === (string) $input[ $date_field ] ) {
					$variation->{'set_' . $date_field}( null );
					continue;
				}
				$date = WooCommerce_Validator::validate_date( $input[ $date_field ], $date_field );
				if ( is_wp_error( $date ) ) {
					return $date;
				}
				$sale_dates[ $date_field ] = $date;
				$variation->{'set_' . $date_field}( 'date_on_sale_to' === $date_field ? WooCommerce_Validator::sale_end( $date ) : $date );
			}
			if ( isset( $sale_dates['date_on_sale_from'], $sale_dates['date_on_sale_to'] ) && $sale_dates['date_on_sale_from'] > $sale_dates['date_on_sale_to'] ) {
				return WooCommerce_Response::error( 'wcab_invalid_date', __( 'date_on_sale_from must not be after date_on_sale_to.', 'mosmcp-abilities' ) );
			}

			if ( isset( $input['virtual'] ) ) {
				$variation->set_virtual( (bool) $input['virtual'] );
			}
			if ( isset( $input['downloadable'] ) ) {
				$variation->set_downloadable( (bool) $input['downloadable'] );
			}

			// A quantity turns stock tracking on, so asking for both would silently drop manage_stock false.
			if ( isset( $input['manage_stock'], $input['stock_quantity'] ) && ! $input['manage_stock'] ) {
				return WooCommerce_Response::error( 'wcab_stock_conflict', __( 'stock_quantity turns stock tracking on, so it cannot be sent with manage_stock false. Send manage_stock false alone to stop tracking stock, or stock_quantity alone to set it.', 'mosmcp-abilities' ) );
			}
			if ( isset( $input['manage_stock'] ) ) {
				$variation->set_manage_stock( (bool) $input['manage_stock'] );
			}
			if ( isset( $input['stock_quantity'] ) ) {
				$variation->set_manage_stock( true );
				$variation->set_stock_quantity( (int) $input['stock_quantity'] );
			}
			if ( isset( $input['stock_status'] ) ) {
				$stock = WooCommerce_Validator::validate_enum( $input['stock_status'], Products_Abilities::STOCK_STATUSES, __( 'stock_status', 'mosmcp-abilities' ) );
				if ( is_wp_error( $stock ) ) {
					return $stock;
				}
				$variation->set_stock_status( $stock );
			}
			if ( isset( $input['backorders'] ) ) {
				$backorders = WooCommerce_Validator::validate_enum( $input['backorders'], Products_Abilities::BACKORDER_OPTIONS, __( 'backorders', 'mosmcp-abilities' ) );
				if ( is_wp_error( $backorders ) ) {
					return $backorders;
				}
				$variation->set_backorders( $backorders );
			}

			if ( isset( $input['weight'] ) ) {
				$variation->set_weight( wc_format_decimal( (string) $input['weight'] ) );
			}
			if ( isset( $input['dimensions'] ) && is_array( $input['dimensions'] ) ) {
				foreach ( array( 'length', 'width', 'height' ) as $dimension ) {
					if ( isset( $input['dimensions'][ $dimension ] ) ) {
						$variation->{'set_' . $dimension}( wc_format_decimal( (string) $input['dimensions'][ $dimension ] ) );
					}
				}
			}

			if ( isset( $input['tax_class'] ) ) {
				$tax_class = sanitize_title( (string) $input['tax_class'] );
				$allowed   = array_merge( array( '', 'parent' ), Tax_Abilities::class_slugs() );
				if ( ! in_array( $tax_class, $allowed, true ) ) {
					return WooCommerce_Response::error(
						'wcab_invalid_tax_class',
						sprintf(
							/* translators: %s: comma-separated tax class slugs */
							__( 'Unknown tax class. Use "" (standard), "parent" or one of: %s.', 'mosmcp-abilities' ),
							implode( ', ', Tax_Abilities::class_slugs() )
						)
					);
				}
				$variation->set_tax_class( $tax_class );
			}

			if ( isset( $input['shipping_class'] ) ) {
				$slug = sanitize_title( (string) $input['shipping_class'] );
				if ( '' === $slug ) {
					$variation->set_shipping_class_id( 0 );
				} else {
					$term = get_term_by( 'slug', $slug, 'product_shipping_class' );
					if ( ! $term ) {
						return WooCommerce_Response::error( 'wcab_invalid_shipping_class', __( 'Unknown shipping class. See mosmcp/list-shipping-classes.', 'mosmcp-abilities' ) );
					}
					$variation->set_shipping_class_id( (int) $term->term_id );
				}
			}

			if ( isset( $input['image_id'] ) ) {
				$image_id = absint( $input['image_id'] );
				if ( $image_id > 0 && ! wp_attachment_is_image( $image_id ) ) {
					return WooCommerce_Response::error( 'wcab_invalid_image', __( 'image_id is not an image in the media library.', 'mosmcp-abilities' ) );
				}
				$variation->set_image_id( $image_id );
			}

			if ( isset( $input['menu_order'] ) ) {
				$variation->set_menu_order( (int) $input['menu_order'] );
			}
		} catch ( Exception $e ) {
			// WC_Data_Exception, e.g. a SKU another product already uses.
			return WooCommerce_Response::error( 'wcab_invalid_variation_field', wp_strip_all_tags( $e->getMessage() ) );
		}

		return true;
	}

	/**
	 * Another variation of the parent with the same attribute map, if any.
	 *
	 * @param WC_Product            $parent_product       Variable product.
	 * @param array<string, string> $attributes   Resolved attribute map.
	 * @param int                   $exclude_id   Variation being edited.
	 * @return int Variation ID, or 0.
	 */
	public static function find_duplicate( $parent_product, array $attributes, $exclude_id = 0 ) {
		ksort( $attributes );

		foreach ( $parent_product->get_children() as $child_id ) {
			if ( (int) $child_id === (int) $exclude_id ) {
				continue;
			}
			$child = wc_get_product( $child_id );
			if ( ! $child instanceof WC_Product_Variation ) {
				continue;
			}
			$existing = array_map( 'strval', $child->get_attributes() );
			ksort( $existing );
			if ( $existing === $attributes ) {
				return (int) $child_id;
			}
		}

		return 0;
	}
}
