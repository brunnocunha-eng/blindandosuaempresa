<?php
/**
 * E-mails transacionais (via wp_mail, usa o SMTP configurado no WordPress).
 * Equivalentes a: sendOrderConfirmationEmail, sendNewLeadNotification, notifyOwner (venda)
 * e aos e-mails de recuperação de lead e de pagamento pendente do Fórum.
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_Emails {

	// ─── Comprador ────────────────────────────────────────────────────

	public static function send_order_confirmation( array $order, array $tickets ) {
		$event = GMCK_Service::event_info();
		$first = trim( strtok( (string) $order['buyer_name'], ' ' ) );
		$rows  = '';
		foreach ( $tickets as $t ) {
			$rows .= '<tr><td style="padding:10px 14px;border-bottom:1px solid #3a1a1a;font-family:Menlo,Consolas,monospace;font-size:15px;color:#F3D9A4;letter-spacing:.06em">' . esc_html( $t['ticket_code'] ) . '</td><td style="padding:10px 14px;border-bottom:1px solid #3a1a1a;color:#EADCD7;font-size:14px">' . esc_html( $t['attendee_name'] ) . '</td></tr>';
		}
		$body  = '<p style="margin:0 0 16px">Olá, ' . esc_html( $first ) . '!</p>';
		$body .= '<p style="margin:0 0 16px">Sua inscrição em <strong style="color:#fff">' . esc_html( $event['name'] ) . '</strong> está confirmada. Guarde este e-mail: os códigos abaixo serão usados no credenciamento.</p>';
		$body .= self::details_table(
			array(
				'Pedido'     => $order['order_code'],
				'Ingressos'  => (int) $order['quantity'] . ' × ' . GMCK_Settings::get( 'ticket_label' ),
				'Total pago' => GMCK_Rules::format_brl( $order['total_cents'] ) . self::payment_label( $order ),
				'Onde'       => $event['location'],
				'Quando'     => $event['dateLabel'],
			)
		);
		if ( $rows ) {
			$body .= '<p style="margin:24px 0 8px;color:#D69D4F;font-size:12px;letter-spacing:.16em;text-transform:uppercase;font-weight:700">Seus ingressos</p>';
			$body .= '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;border:1px solid #3a1a1a;border-radius:10px">' . $rows . '</table>';
		}
		if ( (int) $order['quantity'] > 1 ) {
			$body .= '<p style="margin:16px 0 0;font-size:14px;color:#BFA6A0">Todos os ingressos foram emitidos no seu nome. Para indicar outro participante, responda este e-mail com nome e CPF de cada pessoa.</p>';
		}
		if ( ! empty( $event['calendarUrl'] ) ) {
			$body .= self::button( 'Adicionar à minha agenda', $event['calendarUrl'] );
		}
		$subject = sprintf( '✅ Inscrição confirmada · %s | %s', $event['name'], $order['order_code'] );
		return self::send( $order['buyer_email'], $subject, self::layout( 'Inscrição confirmada', $body ) );
	}

	public static function send_lead_recovery( array $lead ) {
		$event = GMCK_Service::event_info();
		$url   = self::lp_url( array( 'utm_source' => 'email', 'utm_medium' => 'recuperacao', 'utm_campaign' => 'lead_abandonado' ) );
		if ( ! $url ) {
			return false;
		}
		$first = $lead['name'] ? trim( strtok( (string) $lead['name'], ' ' ) ) : '';
		$body  = '<p style="margin:0 0 16px">' . ( $first ? 'Olá, ' . esc_html( $first ) . '!' : 'Olá!' ) . '</p>';
		$body .= '<p style="margin:0 0 16px">Você começou sua inscrição em <strong style="color:#fff">' . esc_html( $event['name'] ) . '</strong> e não concluiu. As vagas são limitadas e a sua ainda pode ser garantida.</p>';
		$body .= '<p style="margin:0 0 16px">Em uma manhã você sai com o diagnóstico dos 5 pilares, o plano de blindagem e uma decisão concreta para os próximos 30 dias.</p>';
		$body .= self::button( 'Concluir minha inscrição', $url );
		return self::send( $lead['email'], '⏰ Sua vaga ainda está disponível · ' . $event['name'], self::layout( 'Sua vaga ainda está disponível', $body ) );
	}

	public static function send_payment_reminder( array $order ) {
		$event = GMCK_Service::event_info();
		$first = trim( strtok( (string) $order['buyer_name'], ' ' ) );
		$body  = '<p style="margin:0 0 16px">Olá, ' . esc_html( $first ) . '!</p>';
		$body .= '<p style="margin:0 0 16px">Seu pedido <strong style="color:#fff">' . esc_html( $order['order_code'] ) . '</strong> para <strong style="color:#fff">' . esc_html( $event['name'] ) . '</strong> ainda aguarda pagamento. A vaga só fica garantida depois da confirmação.</p>';
		$body .= self::details_table(
			array(
				'Ingressos' => (int) $order['quantity'] . ' × ' . GMCK_Settings::get( 'ticket_label' ),
				'Total'     => GMCK_Rules::format_brl( $order['total_cents'] ) . self::payment_label( $order ),
			)
		);
		$body .= self::button( 'Concluir pagamento', $order['invoice_url'] );
		return self::send( $order['buyer_email'], '⏰ Seu pagamento está pendente · ' . $order['order_code'], self::layout( 'Falta só o pagamento', $body ) );
	}

	// ─── Time comercial ───────────────────────────────────────────────

	public static function notify_new_lead( array $lead ) {
		$to = GMCK_Settings::notify_emails();
		if ( ! $to ) {
			return false;
		}
		$body = '<p style="margin:0 0 16px">Novo lead começou a inscrição no checkout:</p>' . self::details_table(
			array(
				'Nome'        => $lead['name'] ? $lead['name'] : '—',
				'E-mail'      => $lead['email'],
				'WhatsApp'    => $lead['phone'] ? $lead['phone'] : '—',
				'Empresa'     => $lead['company'] ? $lead['company'] : '—',
				'Cargo'       => $lead['role'] ? $lead['role'] : '—',
				'Faturamento' => $lead['revenue'] ? $lead['revenue'] : '—',
				'Origem'      => trim( implode( ' / ', array_filter( array( $lead['utm_source'], $lead['utm_medium'], $lead['utm_campaign'] ) ) ) ) ?: 'direto',
			)
		) . self::button( 'Ver leads no painel', admin_url( 'admin.php?page=gmck-leads' ) );
		return self::send( $to, '🟡 Novo lead no checkout · ' . ( $lead['name'] ? $lead['name'] : $lead['email'] ), self::layout( 'Novo lead', $body ) );
	}

	public static function notify_sale( array $order ) {
		$to = GMCK_Settings::notify_emails();
		if ( ! $to ) {
			return false;
		}
		$body = '<p style="margin:0 0 16px">Pagamento confirmado:</p>' . self::details_table(
			array(
				'Pedido'      => $order['order_code'],
				'Ingressos'   => (int) $order['quantity'],
				'Valor'       => GMCK_Rules::format_brl( $order['total_cents'] ) . self::payment_label( $order ),
				'Comprador'   => $order['buyer_name'],
				'E-mail'      => $order['buyer_email'],
				'WhatsApp'    => $order['buyer_phone'],
				'Empresa'     => $order['buyer_company'] ? $order['buyer_company'] : '—',
				'Faturamento' => $order['buyer_revenue'] ? $order['buyer_revenue'] : '—',
				'Cupom'       => $order['coupon_code'] ? $order['coupon_code'] : '—',
			)
		) . self::button( 'Ver pedidos no painel', admin_url( 'admin.php?page=gmck-orders' ) );
		return self::send( $to, '✅ Nova venda · ' . (int) $order['quantity'] . 'x · ' . GMCK_Rules::format_brl( $order['total_cents'] ), self::layout( 'Nova venda', $body ) );
	}

	// ─── Infra ────────────────────────────────────────────────────────

	private static function payment_label( array $order ) {
		if ( 'PIX' === $order['payment_method'] ) {
			return ' via PIX';
		}
		if ( 'COURTESY' === $order['payment_method'] ) {
			return ' (cortesia)';
		}
		$n = (int) $order['installments'];
		return $n > 1 ? ' no cartão em ' . $n . 'x sem juros' : ' no cartão à vista';
	}

	private static function lp_url( array $utm ) {
		$base = trim( (string) GMCK_Settings::get( 'lp_url' ) );
		if ( '' === $base ) {
			return '';
		}
		return add_query_arg( $utm, $base ) . '#ingresso';
	}

	private static function details_table( array $rows ) {
		$html = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;margin:8px 0">';
		foreach ( $rows as $k => $v ) {
			$html .= '<tr><td style="padding:9px 0;border-bottom:1px solid #3a1a1a;color:#D69D4F;font-size:11px;letter-spacing:.14em;text-transform:uppercase;font-weight:700;width:38%">' . esc_html( $k ) . '</td><td style="padding:9px 0;border-bottom:1px solid #3a1a1a;color:#fff;font-size:15px;font-weight:600">' . esc_html( (string) $v ) . '</td></tr>';
		}
		return $html . '</table>';
	}

	private static function button( $label, $url ) {
		return '<p style="margin:28px 0 8px"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#1C0B06;color:#fff;text-decoration:none;font-weight:700;font-size:15px;padding:14px 26px;border-radius:999px;border:1.5px solid #E9B565">' . esc_html( $label ) . ' →</a></p>';
	}

	private static function layout( $title, $content ) {
		return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . esc_html( $title ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#0E0000">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0E0000"><tr><td align="center" style="padding:32px 16px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#1B0000;border:1px solid rgba(214,157,79,.35);border-radius:18px">'
			. '<tr><td style="padding:28px 32px 8px;font-family:Arial,Helvetica,sans-serif;color:#D69D4F;font-size:12px;letter-spacing:.2em;text-transform:uppercase;font-weight:700">Gomes de Matos Consultoria</td></tr>'
			. '<tr><td style="padding:0 32px;font-family:Arial,Helvetica,sans-serif;color:#fff;font-size:24px;font-weight:800;text-transform:uppercase">' . esc_html( $title ) . '</td></tr>'
			. '<tr><td style="padding:20px 32px 32px;font-family:Arial,Helvetica,sans-serif;color:#EADCD7;font-size:16px;line-height:1.6">' . $content . '</td></tr>'
			. '<tr><td style="padding:18px 32px;border-top:1px solid rgba(214,157,79,.22);font-family:Arial,Helvetica,sans-serif;color:#8C7470;font-size:12px">Gomes de Matos Consultoria · www.gomesdematos.com.br</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	private static function send( $to, $subject, $html ) {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply   = sanitize_email( (string) GMCK_Settings::get( 'reply_to' ) );
		if ( $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}
		// Só o nome do remetente é trocado; o endereço continua o do SMTP do site (preserva SPF/DKIM).
		$from_name = str_replace( array( "\r", "\n" ), '', trim( (string) GMCK_Settings::get( 'from_name' ) ) );
		$name_cb   = function ( $name ) use ( $from_name ) {
			return '' !== $from_name ? $from_name : $name;
		};
		add_filter( 'wp_mail_from_name', $name_cb, 99 );
		try {
			$ok = wp_mail( $to, $subject, $html, $headers );
		} catch ( Throwable $e ) {
			$ok = false;
		}
		remove_filter( 'wp_mail_from_name', $name_cb, 99 );
		if ( ! $ok ) {
			error_log( '[GM Checkout] Falha ao enviar e-mail: ' . $subject ); // phpcs:ignore
		}
		return (bool) $ok;
	}
}
