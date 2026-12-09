<?php
/**
 * API pública do checkout: /wp-json/gm-checkout/v1/...
 *
 *   GET  /config     disponibilidade, preço, limites (equivale a tickets.getAvailability)
 *   POST /coupon     valida cupom (tickets.validateCoupon)
 *   POST /lead       captura parcial do formulário (checkout.trackLead)
 *   POST /checkout   cria pedido + cobrança no Asaas (checkout.createSession)
 *   GET  /order      status do pedido na volta do pagamento (checkout.getOrderStatus)
 *   POST /webhook    eventos do Asaas (server/webhook.ts)
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_REST {

	const NS = 'gm-checkout/v1';

	public static function register() {
		register_rest_route(
			self::NS,
			'/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'config' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/coupon',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'coupon' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/lead',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'lead' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/checkout',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'checkout' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/order',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'order' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true', // autenticado pelo token do Asaas dentro do callback
			)
		);
	}

	// ─── Endpoints ────────────────────────────────────────────────────

	public static function config() {
		return self::ok( GMCK_Service::availability() );
	}

	public static function coupon( WP_REST_Request $req ) {
		if ( self::rate_limited( 'coupon', 20, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$p      = self::params( $req );
		$result = GMCK_Service::validate_coupon( isset( $p['code'] ) ? $p['code'] : '' );
		if ( ! $result['valid'] ) {
			return self::ok(
				array(
					'valid'   => false,
					'message' => $result['message'],
				)
			);
		}
		return self::ok(
			array(
				'valid'  => true,
				'coupon' => array(
					'code'          => $result['coupon']['code'],
					'discountType'  => $result['coupon']['discount_type'],
					'discountValue' => $result['coupon']['discount_value'],
				),
			)
		);
	}

	public static function lead( WP_REST_Request $req ) {
		if ( self::rate_limited( 'lead', 40, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$r = GMCK_Service::track_lead( self::params( $req ), self::ip() );
		return is_wp_error( $r ) ? $r : self::ok( $r );
	}

	public static function checkout( WP_REST_Request $req ) {
		if ( self::rate_limited( 'checkout', 12, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$r = GMCK_Service::create_checkout( self::params( $req ), self::ip() );
		return is_wp_error( $r ) ? $r : self::ok( $r );
	}

	public static function order( WP_REST_Request $req ) {
		if ( self::rate_limited( 'order', 240, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$r = GMCK_Service::order_status( (string) $req->get_param( 'code' ), (string) $req->get_param( 't' ) );
		return is_wp_error( $r ) ? $r : self::ok( $r );
	}

	public static function webhook( WP_REST_Request $req ) {
		$expected = GMCK_Settings::webhook_token();
		$received = (string) $req->get_header( 'asaas-access-token' );
		if ( '' === $expected || '' === $received || ! hash_equals( $expected, $received ) ) {
			return new WP_Error( 'gmck_invalid_token', 'Token do webhook inválido.', array( 'status' => 401 ) );
		}
		$event = $req->get_json_params();
		if ( ! is_array( $event ) ) {
			return new WP_Error( 'gmck_invalid_payload', 'Payload inválido.', array( 'status' => 400 ) );
		}
		try {
			$r = GMCK_Service::handle_webhook( $event );
		} catch ( Throwable $e ) {
			// Responde 200 para o Asaas não pausar a fila; o erro fica no log do servidor.
			error_log( '[GM Checkout][Webhook] ' . $e->getMessage() ); // phpcs:ignore
			$r = array(
				'received' => true,
				'error'    => 'processing_error',
			);
		}
		return self::ok( $r );
	}

	// ─── Infra ────────────────────────────────────────────────────────

	private static function params( WP_REST_Request $req ) {
		$json = $req->get_json_params();
		return is_array( $json ) ? $json : $req->get_body_params();
	}

	private static function ok( $data ) {
		$res = new WP_REST_Response( $data, 200 );
		$res->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$res->header( 'X-Robots-Tag', 'noindex' );
		return $res;
	}

	private static function too_many() {
		return new WP_Error( 'gmck_rate_limited', 'Muitas tentativas. Aguarde alguns minutos e tente novamente.', array( 'status' => 429 ) );
	}

	public static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/** Atrás de Cloudflare/proxy, use este filtro para informar o IP real do visitante. */
		$ip = (string) apply_filters( 'gmck_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** Limite simples por IP (janela deslizante via transient). */
	private static function rate_limited( $bucket, $max, $window ) {
		if ( ! apply_filters( 'gmck_rate_limit_enabled', true, $bucket ) ) {
			return false;
		}
		$key  = 'gmck_rl_' . $bucket . '_' . md5( self::ip() );
		$hits = (int) get_transient( $key );
		if ( $hits >= $max ) {
			return true;
		}
		set_transient( $key, $hits + 1, $window );
		return false;
	}
}
