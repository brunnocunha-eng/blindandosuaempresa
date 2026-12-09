<?php
/**
 * Recuperação automática (WP-Cron, de hora em hora), como o processamento agendado do Fórum:
 * - lead que começou o formulário e não concluiu: e-mail após N horas (padrão 2h);
 * - pedido pendente: lembrete com o link de pagamento após N horas (padrão 24h).
 * Desligado por padrão: ative em Checkout Blindar → Configurações.
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_Cron {

	const HOOK = 'gmck_hourly_recovery';

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		}
	}

	public static function unschedule() {
		$ts = wp_next_scheduled( self::HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK );
		}
	}

	public static function run() {
		if ( ! (int) GMCK_Settings::get( 'recovery_enabled' ) ) {
			return array( 'skipped' => true );
		}
		$sent = array(
			'leads'  => 0,
			'orders' => 0,
		);

		foreach ( GMCK_DB::leads_for_recovery( max( 1, (int) GMCK_Settings::get( 'lead_recovery_hours' ) ) ) as $lead ) {
			// Marca antes de enviar: se o envio falhar, não insiste a cada hora.
			GMCK_DB::mark_lead_recovery_sent( $lead['id'] );
			if ( GMCK_DB::has_paid_order( $lead['email'] ) ) {
				continue;
			}
			if ( GMCK_Emails::send_lead_recovery( $lead ) ) {
				$sent['leads']++;
			}
		}

		foreach ( GMCK_DB::pending_orders_for_reminder( max( 1, (int) GMCK_Settings::get( 'order_reminder_hours' ) ) ) as $order ) {
			GMCK_DB::update_order( $order['id'], array( 'reminder_sent_at' => GMCK_DB::now() ) );
			if ( GMCK_DB::has_paid_order( $order['buyer_email'] ) ) {
				continue;
			}
			if ( GMCK_Emails::send_payment_reminder( $order ) ) {
				$sent['orders']++;
				GMCK_DB::log( 'payment_reminder_sent', 'order', $order['id'], 'cron' );
			}
		}
		return $sent;
	}
}
