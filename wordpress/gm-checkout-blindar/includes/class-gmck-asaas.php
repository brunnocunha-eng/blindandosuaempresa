<?php
/**
 * Cliente da API do Asaas (v3), equivalente ao server/asaas.ts do Fórum.
 * Diferenças: chave só por configuração (nunca no código), parcelamento sem juros via totalValue
 * e uso das funções HTTP do WordPress.
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_Asaas {

	const PROD_URL    = 'https://api.asaas.com/v3';
	const SANDBOX_URL = 'https://api-sandbox.asaas.com/v3';

	public static function base_url() {
		if ( defined( 'GMCK_ASAAS_BASE_URL' ) && '' !== (string) GMCK_ASAAS_BASE_URL ) {
			$url = (string) GMCK_ASAAS_BASE_URL; // usado em testes locais
		} else {
			$url = 'production' === GMCK_Settings::asaas_env() ? self::PROD_URL : self::SANDBOX_URL;
		}
		return rtrim( (string) apply_filters( 'gmck_asaas_base_url', $url ), '/' );
	}

	public static function is_configured() {
		return '' !== GMCK_Settings::api_key();
	}

	/**
	 * @return array|WP_Error Corpo decodificado ou erro com a mensagem do Asaas.
	 */
	private static function request( $method, $path, $body = null, $timeout = 30 ) {
		$key = GMCK_Settings::api_key();
		if ( '' === $key ) {
			return new WP_Error( 'gmck_asaas_not_configured', 'Chave do Asaas não configurada.' );
		}
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
				'access_token' => $key,
				'User-Agent'   => 'gm-checkout-blindar/' . GMCK_VERSION . ' (WordPress)',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::base_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			self::log_error( $method, $path, $response->get_error_message() );
			return new WP_Error( 'gmck_asaas_http', 'Não foi possível falar com o Asaas agora.' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = 'Erro no Asaas';
			if ( is_array( $data ) && ! empty( $data['errors'][0]['description'] ) ) {
				$msg = (string) $data['errors'][0]['description'];
			}
			self::log_error( $method, $path, $code . ' ' . $msg );
			return new WP_Error( 'gmck_asaas_api', $msg, array( 'status' => $code ) );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function log_error( $method, $path, $message ) {
		// Nunca registra a chave nem dados pessoais: só rota e mensagem.
		$path = preg_replace( '/cpfCnpj=\d+/', 'cpfCnpj=***', $path );
		error_log( sprintf( '[GM Checkout][Asaas] %s %s → %s', $method, $path, $message ) ); // phpcs:ignore
	}

	/** Localiza o cliente pelo CPF ou cria um novo (notificações do Asaas desligadas). */
	public static function find_or_create_customer( array $buyer ) {
		$cpf      = GMCK_Rules::normalize_cpf( $buyer['cpf'] );
		$existing = self::request( 'GET', '/customers?cpfCnpj=' . rawurlencode( $cpf ) );
		if ( ! is_wp_error( $existing ) && ! empty( $existing['data'][0]['id'] ) ) {
			return (string) $existing['data'][0]['id'];
		}
		$created = self::request(
			'POST',
			'/customers',
			array_filter(
				array(
					'name'                 => $buyer['name'],
					'email'                => $buyer['email'],
					'cpfCnpj'              => $cpf,
					'mobilePhone'          => GMCK_Rules::normalize_phone( $buyer['phone'] ),
					'company'              => isset( $buyer['company'] ) ? $buyer['company'] : null,
					'notificationDisabled' => true,
				),
				function ( $v ) {
					return null !== $v && '' !== $v;
				}
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return empty( $created['id'] ) ? new WP_Error( 'gmck_asaas_customer', 'Cliente não criado no Asaas.' ) : (string) $created['id'];
	}

	/**
	 * Cria a cobrança (PIX ou cartão). Cartão parcelado usa installmentCount + totalValue (sem juros):
	 * o Asaas divide o total e joga a diferença de centavos na última parcela.
	 *
	 * @return array{payment_id:string,invoice_url:string,installment_id:string}|WP_Error
	 */
	public static function create_payment( array $args ) {
		$value   = round( ( (int) $args['total_cents'] ) / 100, 2 );
		$payload = array(
			'customer'          => $args['customer_id'],
			'billingType'       => 'PIX' === $args['method'] ? 'PIX' : 'CREDIT_CARD',
			'dueDate'           => wp_date( 'Y-m-d', null, new DateTimeZone( 'America/Sao_Paulo' ) ),
			'description'       => mb_substr( (string) $args['description'], 0, 500 ),
			'externalReference' => $args['order_code'],
		);
		if ( 'PIX' !== $args['method'] && (int) $args['installments'] > 1 ) {
			$payload['installmentCount'] = (int) $args['installments'];
			$payload['totalValue']       = $value;
		} else {
			$payload['value'] = $value;
		}
		if ( ! empty( $args['success_url'] ) ) {
			$payload['callback'] = array(
				'successUrl'   => $args['success_url'],
				'autoRedirect' => true,
			);
		}
		$payment = self::request( 'POST', '/payments', $payload, 60 );
		if ( is_wp_error( $payment ) ) {
			return $payment;
		}
		if ( empty( $payment['id'] ) || empty( $payment['invoiceUrl'] ) ) {
			return new WP_Error( 'gmck_asaas_payment', 'Cobrança não criada no Asaas.' );
		}
		return array(
			'payment_id'     => (string) $payment['id'],
			'invoice_url'    => (string) $payment['invoiceUrl'],
			'installment_id' => isset( $payment['installment'] ) ? (string) $payment['installment'] : '',
		);
	}

	public static function get_payment( $payment_id ) {
		return self::request( 'GET', '/payments/' . rawurlencode( $payment_id ) );
	}

	/** Teste de conexão usado no painel: consulta 1 cliente. */
	public static function ping() {
		$r = self::request( 'GET', '/customers?limit=1', null, 15 );
		return is_wp_error( $r ) ? $r : true;
	}
}
