<?php
/**
 * Configurações do checkout.
 *
 * Segredos (chave do Asaas e token do webhook) devem ficar preferencialmente no wp-config.php:
 *
 *   define( 'GMCK_ASAAS_API_KEY', '$aact_prod_...' );      // ASPAS SIMPLES: a chave começa com "$"
 *   define( 'GMCK_ASAAS_WEBHOOK_TOKEN', 'um-token-longo' );
 *
 * Com aspas duplas o PHP tentaria interpretar "$aact_..." como variável e a chave ficaria vazia
 * (foi exatamente esse problema que levou o Fórum a colocar a chave no código-fonte).
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_Settings {

	const OPTION = 'gmck_settings';

	/** Valores padrão: refletem a LP "Como Blindar sua Empresa em 2027 · Edição Teresina". */
	public static function defaults() {
		return array(
			// Evento
			'event_name'         => 'Como blindar sua empresa em 2027 · Edição Teresina',
			'ticket_label'       => 'Ingresso individual',
			'event_location'     => 'Teresina · Corporate Terezina',
			'event_date_label'   => '18 de março de 2027 · manhã · 8h às 12h',
			'event_start'        => '2027-03-18T08:00', // formato 2027-03-18T08:00 (horário de Brasília), usado no "Adicionar à agenda"
			'event_end'          => '2027-03-18T12:00',
			// Vendas
			'price_cents'        => 19700,
			'capacity'           => 0,  // 0 = sem limite
			'max_per_order'      => 20,
			'max_installments'   => 3,  // sem juros
			'sales_open'         => 1,
			'sales_end'          => '', // 2027-01-19T23:59 (horário de Brasília); vazio = sem data
			'order_prefix'       => 'BLD27',
			// Asaas
			'asaas_env'          => 'sandbox', // usado só quando o prefixo da chave não indica o ambiente
			'asaas_api_key'      => '',
			'webhook_token'      => '',
			// Página de retorno
			'lp_url'             => '', // URL da LP; vazio = página de onde o comprador veio (mesmo domínio)
			'extra_hosts'        => '', // domínios extras aceitos como retorno, um por linha
			// Comunicação
			'notify_emails'      => '',
			'from_name'          => 'Gomes de Matos Consultoria',
			'reply_to'           => '',
			'notify_new_lead'    => 1,
			'notify_sale'        => 1,
			'recovery_enabled'   => 0,
			'lead_recovery_hours'=> 2,
			'order_reminder_hours' => 24,
			// Manutenção
			'delete_data_on_uninstall' => 0,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( array $values ) {
		$current = get_option( self::OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		update_option( self::OPTION, array_merge( $current, $values ), false );
	}

	/** Garante que exista um token de webhook. Chamado na ativação. */
	public static function ensure_webhook_token() {
		if ( '' === (string) self::get( 'webhook_token' ) ) {
			self::update( array( 'webhook_token' => wp_generate_password( 40, false, false ) ) );
		}
	}

	// ─── Segredos ─────────────────────────────────────────────────────

	public static function api_key() {
		if ( defined( 'GMCK_ASAAS_API_KEY' ) && '' !== (string) GMCK_ASAAS_API_KEY ) {
			return (string) GMCK_ASAAS_API_KEY;
		}
		$env = getenv( 'GMCK_ASAAS_API_KEY' );
		if ( is_string( $env ) && '' !== $env ) {
			return $env;
		}
		return (string) self::get( 'asaas_api_key' );
	}

	public static function api_key_source() {
		if ( defined( 'GMCK_ASAAS_API_KEY' ) && '' !== (string) GMCK_ASAAS_API_KEY ) {
			return 'wp-config.php';
		}
		$env = getenv( 'GMCK_ASAAS_API_KEY' );
		if ( is_string( $env ) && '' !== $env ) {
			return 'variável de ambiente';
		}
		return '' !== (string) self::get( 'asaas_api_key' ) ? 'configurações do plugin' : '';
	}

	public static function webhook_token() {
		if ( defined( 'GMCK_ASAAS_WEBHOOK_TOKEN' ) && '' !== (string) GMCK_ASAAS_WEBHOOK_TOKEN ) {
			return (string) GMCK_ASAAS_WEBHOOK_TOKEN;
		}
		return (string) self::get( 'webhook_token' );
	}

	public static function webhook_token_in_config() {
		return defined( 'GMCK_ASAAS_WEBHOOK_TOKEN' ) && '' !== (string) GMCK_ASAAS_WEBHOOK_TOKEN;
	}

	/** Ambiente pelo prefixo da chave ($aact_prod_ / $aact_hmlg_); senão, pela configuração. */
	public static function asaas_env() {
		$key = self::api_key();
		if ( 0 === strpos( $key, '$aact_prod_' ) ) {
			return 'production';
		}
		if ( 0 === strpos( $key, '$aact_hmlg_' ) ) {
			return 'sandbox';
		}
		return 'production' === self::get( 'asaas_env' ) ? 'production' : 'sandbox';
	}

	// ─── Datas ────────────────────────────────────────────────────────

	/** Converte "2027-01-19T23:59" (horário de Brasília) em timestamp; null se vazio/ inválido. */
	public static function local_to_timestamp( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		try {
			$dt = new DateTimeImmutable( $value, new DateTimeZone( 'America/Sao_Paulo' ) );
			return $dt->getTimestamp();
		} catch ( Exception $e ) {
			return null;
		}
	}

	/** Lista de e-mails de notificação válidos. */
	public static function notify_emails() {
		$raw  = (string) self::get( 'notify_emails' );
		$list = array_filter( array_map( 'trim', preg_split( '/[\s,;]+/', $raw ) ) );
		return array_values( array_filter( $list, 'is_email' ) );
	}

	/** Hosts aceitos como página de retorno do pagamento. */
	public static function allowed_hosts() {
		$hosts = array();
		$home  = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $home ) {
			$hosts[] = strtolower( $home );
		}
		$lp = (string) self::get( 'lp_url' );
		if ( '' !== $lp ) {
			$h = wp_parse_url( $lp, PHP_URL_HOST );
			if ( $h ) {
				$hosts[] = strtolower( $h );
			}
		}
		foreach ( preg_split( '/[\s,]+/', (string) self::get( 'extra_hosts' ) ) as $h ) {
			$h = strtolower( trim( $h ) );
			if ( '' !== $h ) {
				$hosts[] = preg_replace( '#^https?://#', '', rtrim( $h, '/' ) );
			}
		}
		return array_values( array_unique( $hosts ) );
	}
}
