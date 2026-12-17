<?php
/**
 * WooCommerce payment read abilities.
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

use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

/**
 * Class Payments_Abilities
 *
 * Registers mosmcp/list-payment-gateways, get-payment-gateway and
 * get-order-payment-details. Also holds the gateway summary that other packs
 * reuse, so every ability describes a gateway the same way.
 *
 * Gateway settings never leave the site in clear text when they look secret:
 * password fields and any key naming a key, secret, token, password, signature
 * or certificate are reported only as set or not set.
 */
class Payments_Abilities {

	/**
	 * Fragments of a setting key that mark it secret. Gateways use the allowlist in
	 * is_shown_gateway_setting() instead; this backs shipping method settings, where
	 * costs and amounts are free text and must stay visible.
	 */
	const SECRET_KEY_PATTERN = '/(key|secret|token|pass|signature|private|cert|credential|webhook|client_id|merchant_id|api_?user|salt|hash|hmac|login|access_?code|(^|_)pin($|_))/i';

	/**
	 * Gateway text settings that are shown. Every other free-text value is masked.
	 */
	const SHOWN_GATEWAY_KEYS = array( 'enabled', 'title', 'description', 'instructions' );

	/**
	 * Gateway field types whose value is a choice from fixed options, never a credential.
	 */
	const SHOWN_GATEWAY_TYPES = array( 'checkbox', 'select', 'multiselect', 'radio' );

	/**
	 * What a masked setting reports instead of its value.
	 */
	const MASKED_SET   = '[set, hidden]';
	const MASKED_EMPTY = '[not set]';

	/**
	 * Registers the payment abilities. Called from {@see WooCommerce_Abilities_Loader}.
	 *
	 * @return void
	 */
	public static function register() {
		self::register_list_gateways();
		self::register_get_gateway();
		self::register_order_payment();
	}

	/**
	 * Output schema of one gateway.
	 *
	 * @param bool $with_settings Whether the schema includes settings.
	 * @return array<string, mixed>
	 */
	public static function gateway_item_schema( $with_settings = false ) {
		$properties = array(
			'id'                 => array( 'type' => 'string' ),
			'title'              => array( 'type' => 'string' ),
			'description'        => array( 'type' => 'string' ),
			'method_title'       => array( 'type' => 'string' ),
			'method_description' => array( 'type' => 'string' ),
			'enabled'            => array( 'type' => 'boolean' ),
			'order'              => array( 'type' => array( 'integer', 'null' ) ),
			'supports'           => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
		);

		if ( $with_settings ) {
			$properties['settings'] = array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'properties'           => array(
						'key'    => array( 'type' => 'string' ),
						'label'  => array( 'type' => 'string' ),
						'type'   => array( 'type' => 'string' ),
						'value'  => array( 'type' => 'string' ),
						'masked' => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
			);
		}

		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}

	/**
	 * Every gateway WooCommerce knows, keyed by ID, in checkout order.
	 *
	 * @return array<string, WC_Payment_Gateway>
	 */
	public static function gateways() {
		$all = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();

		return is_array( $all ) ? $all : array();
	}

	/**
	 * Fetches a gateway by ID.
	 *
	 * @param mixed $raw_id Gateway ID from input.
	 * @return WC_Payment_Gateway|WP_Error
	 */
	public static function require_gateway( $raw_id ) {
		$id       = sanitize_key( (string) $raw_id );
		$gateways = self::gateways();

		if ( '' === $id || ! isset( $gateways[ $id ] ) ) {
			return WooCommerce_Response::error(
				'wcab_gateway_not_found',
				sprintf(
					/* translators: %s: comma-separated gateway IDs */
					__( 'No payment gateway has that ID. Installed gateways: %s.', 'mosmcp-abilities' ),
					implode( ', ', array_keys( $gateways ) )
				)
			);
		}

		return $gateways[ $id ];
	}

	/**
	 * Describes one gateway, with secret-looking settings masked.
	 *
	 * @param WC_Payment_Gateway $gateway       Gateway.
	 * @param bool               $with_settings Whether to include settings.
	 * @return array<string, mixed>
	 */
	public static function gateway_summary( $gateway, $with_settings = false ) {
		$ordering = (array) get_option( 'woocommerce_gateway_order', array() );

		$summary = array(
			'id'                 => (string) $gateway->id,
			'title'              => wp_strip_all_tags( (string) $gateway->get_title() ),
			'description'        => wp_strip_all_tags( (string) $gateway->get_description() ),
			'method_title'       => wp_strip_all_tags( (string) $gateway->get_method_title() ),
			'method_description' => wp_strip_all_tags( (string) $gateway->get_method_description() ),
			'enabled'            => 'yes' === $gateway->enabled,
			'order'              => isset( $ordering[ $gateway->id ] ) ? (int) $ordering[ $gateway->id ] : null,
			'supports'           => array_values( array_map( 'strval', (array) $gateway->supports ) ),
		);

		if ( $with_settings ) {
			$settings = array();
			foreach ( (array) $gateway->get_form_fields() as $key => $field ) {
				$type = isset( $field['type'] ) ? (string) $field['type'] : 'text';
				if ( in_array( $type, array( 'title', 'sectionend' ), true ) ) {
					continue;
				}

				$raw    = $gateway->get_option( $key );
				$masked = ! self::is_shown_gateway_setting( (string) $key, $type );
				$value  = is_scalar( $raw ) ? (string) $raw : ( $masked ? ( empty( $raw ) ? '' : 'set' ) : wp_json_encode( $raw ) );

				$settings[] = array(
					'key'    => (string) $key,
					'label'  => isset( $field['title'] ) ? wp_strip_all_tags( (string) $field['title'] ) : (string) $key,
					'type'   => $type,
					'value'  => $masked ? ( '' === (string) $value ? self::MASKED_EMPTY : self::MASKED_SET ) : (string) $value,
					'masked' => $masked,
				);
			}
			$summary['settings'] = $settings;
		}

		return $summary;
	}

	/**
	 * Whether a gateway setting must never be shown.
	 *
	 * @param string $key  Setting key.
	 * @param string $type Form field type.
	 * @return bool
	 */
	public static function is_secret( $key, $type ) {
		return 'password' === $type || 1 === preg_match( self::SECRET_KEY_PATTERN, $key );
	}

	/**
	 * Whether a gateway setting's value may be shown. An allowlist, because gateways
	 * name credentials in ways no denylist keeps up with (passphrase, salt, login_id),
	 * and this output reaches the AI provider and the chat transcript.
	 *
	 * @param string $key  Setting key.
	 * @param string $type Form field type.
	 * @return bool
	 */
	public static function is_shown_gateway_setting( $key, $type ) {
		if ( 'password' === $type ) {
			return false;
		}

		return in_array( $type, self::SHOWN_GATEWAY_TYPES, true ) || in_array( $key, self::SHOWN_GATEWAY_KEYS, true );
	}

	/**
	 * Registers mosmcp/list-payment-gateways.
	 *
	 * @return void
	 */
	private static function register_list_gateways() {
		Naming::register_ability(
			'mosmcp/list-payment-gateways',
			array(
				'label'               => __( 'List Payment Gateways', 'mosmcp-abilities' ),
				'description'         => __( 'Lists the WooCommerce payment gateways installed on the store, in checkout order, with whether each is enabled and what it supports (refunds, subscriptions and so on). Read-only; settings and keys are not included. Also known as: payment methods, how can customers pay, is PayPal on, checkout payment options.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'enabled_only' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Only gateways customers can use now.', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'  => 'array',
						'items' => self::gateway_item_schema( false ),
					)
				),
				'execute_callback'    => array( __CLASS__, 'list_payment_gateways' ),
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
	 * Executes mosmcp/list-payment-gateways.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_payment_gateways( $input = array() ) {
		$started_at   = microtime( true );
		$input        = is_array( $input ) ? $input : array();
		$enabled_only = ! empty( $input['enabled_only'] );

		$items = array();
		foreach ( self::gateways() as $gateway ) {
			if ( $enabled_only && 'yes' !== $gateway->enabled ) {
				continue;
			}
			$items[] = self::gateway_summary( $gateway );
		}

		WooCommerce_Helper::log( 'mosmcp/list-payment-gateways', 'success', array( 'count' => count( $items ) ) );

		return WooCommerce_Response::success(
			'mosmcp/list-payment-gateways',
			$items,
			empty( $items ) ? __( 'No payment gateways match.', 'mosmcp-abilities' ) : __( 'Payment gateways retrieved.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/get-payment-gateway.
	 *
	 * @return void
	 */
	private static function register_get_gateway() {
		Naming::register_ability(
			'mosmcp/get-payment-gateway',
			array(
				'label'               => __( 'Get Payment Gateway', 'mosmcp-abilities' ),
				'description'         => __( 'Gets one WooCommerce payment gateway with its settings, such as title, description, test mode and capture behaviour. Only on/off switches, choices from a list, and the title, description and instructions are shown; every other text setting, such as API keys, passphrases, merchant IDs and emails, shows only whether it is set. Read-only. Get the ID from mosmcp/list-payment-gateways. Also known as: is Stripe in test mode, payment settings, gateway configuration.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'id' ),
					'properties'           => array(
						'id' => array(
							'type'        => 'string',
							'description' => __( 'The gateway ID, e.g. "bacs", "cod", "stripe", "ppcp-gateway" (required).', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema( self::gateway_item_schema( true ) ),
				'execute_callback'    => array( __CLASS__, 'get_payment_gateway' ),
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
	 * Executes mosmcp/get-payment-gateway.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_payment_gateway( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$gateway = self::require_gateway( isset( $input['id'] ) ? $input['id'] : '' );
		if ( is_wp_error( $gateway ) ) {
			return $gateway;
		}

		WooCommerce_Helper::log( 'mosmcp/get-payment-gateway', 'success', array( 'id' => $gateway->id ) );

		return WooCommerce_Response::success(
			'mosmcp/get-payment-gateway',
			self::gateway_summary( $gateway, true ),
			__( 'Payment gateway retrieved. Secret settings are hidden.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}

	/**
	 * Registers mosmcp/get-order-payment-details.
	 *
	 * @return void
	 */
	private static function register_order_payment() {
		Naming::register_ability(
			'mosmcp/get-order-payment-details',
			array(
				'label'               => __( 'Get Order Payment Details', 'mosmcp-abilities' ),
				'description'         => __( 'Gets how a WooCommerce order was paid: payment method, gateway transaction ID, paid date, order total, amount refunded, total after refunds and whether payment is still due. Read-only. Also known as: was this order paid, transaction ID, payment status, how did the customer pay.', 'mosmcp-abilities' ),
				'category'            => WooCommerce_Abilities_Loader::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'order_id' ),
					'properties'           => array(
						'order_id' => array(
							'type'        => 'integer',
							'description' => __( 'The order ID (required).', 'mosmcp-abilities' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => WooCommerce_Response::envelope_schema(
					array(
						'type'                 => 'object',
						'properties'           => array(
							'order_id'                 => array( 'type' => 'integer' ),
							'status'                   => array( 'type' => 'string' ),
							'is_paid'                  => array( 'type' => 'boolean' ),
							'needs_payment'            => array( 'type' => 'boolean' ),
							'payment_method'           => array( 'type' => 'string' ),
							'payment_method_title'     => array( 'type' => 'string' ),
							'transaction_id'           => array( 'type' => 'string' ),
							'date_paid'                => array( 'type' => array( 'string', 'null' ) ),
							'currency'                 => array( 'type' => 'string' ),
							'total'                    => array( 'type' => 'string' ),
							'total_refunded'           => array( 'type' => 'string' ),
							'net_total'                => array( 'type' => 'string' ),
							'refund_count'             => array( 'type' => 'integer' ),
							'gateway_supports_refunds' => array( 'type' => 'boolean' ),
						),
						'additionalProperties' => false,
					)
				),
				'execute_callback'    => array( __CLASS__, 'get_order_payment_details' ),
				'permission_callback' => array( WooCommerce_Permissions::class, 'can_read_orders' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
						'open_world'  => false,
					),
					'required_cap' => WooCommerce_Permissions::READ_ORDERS,
					'show_in_rest' => false,
				),
			)
		);
	}

	/**
	 * Executes mosmcp/get-order-payment-details.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_order_payment_details( $input = array() ) {
		$started_at = microtime( true );
		$input      = is_array( $input ) ? $input : array();

		$order_id = WooCommerce_Validator::validate_id( isset( $input['order_id'] ) ? $input['order_id'] : null, __( 'order ID', 'mosmcp-abilities' ) );
		if ( is_wp_error( $order_id ) ) {
			return $order_id;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return WooCommerce_Response::error( 'wcab_order_not_found', __( 'No order was found with that ID.', 'mosmcp-abilities' ) );
		}

		$gateways  = self::gateways();
		$method    = (string) $order->get_payment_method();
		$date_paid = $order->get_date_paid();
		$refunded  = (float) $order->get_total_refunded();

		WooCommerce_Helper::log( 'mosmcp/get-order-payment-details', 'success', array( 'order_id' => $order_id ) );

		return WooCommerce_Response::success(
			'mosmcp/get-order-payment-details',
			array(
				'order_id'                 => $order->get_id(),
				'status'                   => $order->get_status(),
				'is_paid'                  => $order->is_paid(),
				'needs_payment'            => $order->needs_payment(),
				'payment_method'           => $method,
				'payment_method_title'     => (string) $order->get_payment_method_title(),
				'transaction_id'           => (string) $order->get_transaction_id(),
				'date_paid'                => $date_paid ? $date_paid->date( 'c' ) : null,
				'currency'                 => $order->get_currency(),
				'total'                    => WooCommerce_Helper::money( $order->get_total() ),
				'total_refunded'           => WooCommerce_Helper::money( $refunded ),
				'net_total'                => WooCommerce_Helper::money( (float) $order->get_total() - $refunded ),
				'refund_count'             => count( $order->get_refunds() ),
				'gateway_supports_refunds' => isset( $gateways[ $method ] ) && $gateways[ $method ]->supports( 'refunds' ),
			),
			__( 'Order payment details retrieved.', 'mosmcp-abilities' ),
			null,
			$started_at
		);
	}
}
