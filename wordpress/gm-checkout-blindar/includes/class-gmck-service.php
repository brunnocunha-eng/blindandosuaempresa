<?php
/**
 * Regras de negócio do checkout com acesso a banco e Asaas.
 * Fluxo espelhado de server/routers.ts (checkout.createSession / getOrderStatus) e server/webhook.ts do Fórum.
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_Service {

	const PAID_STATUSES = array( 'CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH' );

	// ─── Disponibilidade ──────────────────────────────────────────────

	public static function availability() {
		$price     = max( 0, (int) GMCK_Settings::get( 'price_cents' ) );
		$capacity  = max( 0, (int) GMCK_Settings::get( 'capacity' ) );
		$sold      = GMCK_DB::count_active_tickets();
		$remaining = $capacity > 0 ? max( 0, $capacity - $sold ) : null;
		$end_ts    = GMCK_Settings::local_to_timestamp( GMCK_Settings::get( 'sales_end' ) );

		$reason = null;
		if ( ! (int) GMCK_Settings::get( 'sales_open' ) ) {
			$reason = 'closed';
		} elseif ( $end_ts && time() > $end_ts ) {
			$reason = 'ended';
		} elseif ( null !== $remaining && $remaining <= 0 ) {
			$reason = 'sold_out';
		} elseif ( $price <= 0 ) {
			$reason = 'closed';
		}

		$max_per_order = max( 1, (int) GMCK_Settings::get( 'max_per_order' ) );
		if ( null !== $remaining ) {
			$max_per_order = max( 1, min( $max_per_order, $remaining ) );
		}

		return array(
			'salesOpen'       => null === $reason,
			'closedReason'    => $reason,
			'priceCents'      => $price,
			'ticketLabel'     => (string) GMCK_Settings::get( 'ticket_label' ),
			'eventName'       => (string) GMCK_Settings::get( 'event_name' ),
			'maxPerOrder'     => $max_per_order,
			'maxInstallments' => max( 1, min( 12, (int) GMCK_Settings::get( 'max_installments' ) ) ),
			'minChargeCents'  => GMCK_Rules::MIN_CHARGE_CENTS,
			'remaining'       => $remaining,
			'salesEnd'        => $end_ts ? gmdate( 'c', $end_ts ) : null,
		);
	}

	// ─── Cupons ───────────────────────────────────────────────────────

	/** @return array{valid:bool,coupon?:array,message?:string} */
	public static function validate_coupon( $code ) {
		$code = GMCK_Rules::normalize_coupon_code( $code );
		if ( ! GMCK_Rules::is_single_coupon_code( $code ) ) {
			return array(
				'valid'   => false,
				'message' => 'Informe apenas um cupom de desconto válido.',
			);
		}
		$coupon = GMCK_DB::get_coupon( $code );
		if ( ! $coupon ) {
			return array(
				'valid'   => false,
				'message' => 'Cupom não encontrado.',
			);
		}
		if ( ! (int) $coupon['is_active'] ) {
			return array(
				'valid'   => false,
				'message' => 'Cupom inativo.',
			);
		}
		if ( ! empty( $coupon['expires_at'] ) && strtotime( $coupon['expires_at'] . ' UTC' ) < time() ) {
			return array(
				'valid'   => false,
				'message' => 'Cupom expirado.',
			);
		}
		if ( null !== $coupon['max_uses'] && '' !== $coupon['max_uses'] && (int) $coupon['current_uses'] >= (int) $coupon['max_uses'] ) {
			return array(
				'valid'   => false,
				'message' => 'Cupom esgotado.',
			);
		}
		return array(
			'valid'  => true,
			'coupon' => array(
				'code'           => $coupon['code'],
				'discount_type'  => 'fixed' === $coupon['discount_type'] ? 'fixed' : 'percentage',
				'discount_value' => (int) $coupon['discount_value'],
			),
		);
	}

	// ─── Leads ────────────────────────────────────────────────────────

	public static function track_lead( array $in, $ip ) {
		$email = GMCK_Rules::normalize_email( isset( $in['email'] ) ? $in['email'] : '' );
		if ( ! is_email( $email ) || strlen( $email ) > 320 ) {
			return new WP_Error( 'gmck_invalid_email', 'E-mail inválido.', array( 'status' => 400 ) );
		}
		$data = array(
			'email'          => $email,
			'name'           => self::opt_text( $in, 'name', 255 ),
			'phone'          => self::opt_text( $in, 'phone', 20 ),
			'company'        => self::opt_text( $in, 'company', 255 ),
			'role'           => self::opt_text( $in, 'role', 255 ),
			'revenue'        => self::opt_text( $in, 'revenue', 100 ),
			'quantity'       => isset( $in['quantity'] ) ? max( 1, min( 999, (int) $in['quantity'] ) ) : null,
			'payment_method' => self::opt_text( $in, 'paymentMethod', 30 ),
			'coupon_code'    => self::opt_text( $in, 'couponCode', 50 ),
			'utm_source'     => self::opt_text( $in, 'utmSource', 100 ),
			'utm_medium'     => self::opt_text( $in, 'utmMedium', 100 ),
			'utm_campaign'   => self::opt_text( $in, 'utmCampaign', 100 ),
			'ip_address'     => $ip ? substr( $ip, 0, 45 ) : null,
		);
		$result = GMCK_DB::upsert_lead( $data );

		$notified = false;
		if ( $result['created'] && (int) GMCK_Settings::get( 'notify_new_lead' ) ) {
			// Nunca bloqueia a captura se o e-mail falhar.
			$notified = GMCK_Emails::notify_new_lead( $data );
		}
		return array(
			'tracked'          => true,
			'notificationSent' => $notified,
		);
	}

	// ─── Checkout ─────────────────────────────────────────────────────

	/**
	 * Cria o pedido e a cobrança no Asaas.
	 *
	 * @return array|WP_Error
	 */
	public static function create_checkout( array $in, $ip ) {
		$avail = self::availability();
		if ( ! $avail['salesOpen'] ) {
			return self::error( 'sales_closed', self::closed_message( $avail['closedReason'] ), 409 );
		}

		// 1. Dados do comprador
		$name    = GMCK_Rules::clean_text( isset( $in['name'] ) ? $in['name'] : '', 255 );
		$email   = GMCK_Rules::normalize_email( isset( $in['email'] ) ? $in['email'] : '' );
		$cpf     = GMCK_Rules::normalize_cpf( isset( $in['cpf'] ) ? $in['cpf'] : '' );
		$phone   = GMCK_Rules::normalize_phone( isset( $in['phone'] ) ? $in['phone'] : '' );
		$company = self::opt_text( $in, 'company', 255 );
		$role    = self::opt_text( $in, 'role', 255 );
		$revenue = self::opt_text( $in, 'revenue', 100 );

		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) < 3 : strlen( $name ) < 3 ) {
			return self::error( 'invalid_name', 'Informe seu nome completo.', 400, 'name' );
		}
		if ( ! is_email( $email ) || strlen( $email ) > 320 ) {
			return self::error( 'invalid_email', 'Informe um e-mail válido.', 400, 'email' );
		}
		if ( ! GMCK_Rules::is_valid_cpf( $cpf ) ) {
			return self::error( 'invalid_cpf', 'Informe um CPF válido com 11 dígitos.', 400, 'cpf' );
		}
		if ( ! GMCK_Rules::is_valid_phone( $phone ) ) {
			return self::error( 'invalid_phone', 'Informe um WhatsApp válido com DDD.', 400, 'phone' );
		}

		// 2. Quantidade
		$qty = isset( $in['quantity'] ) ? (int) $in['quantity'] : 1;
		if ( $qty < 1 || $qty > $avail['maxPerOrder'] ) {
			$msg = null !== $avail['remaining'] && $qty > $avail['remaining']
				? sprintf( 'Restam apenas %d vagas.', $avail['remaining'] )
				: sprintf( 'Escolha de 1 a %d ingressos por pedido.', $avail['maxPerOrder'] );
			return self::error( 'invalid_quantity', $msg, 400, 'quantity' );
		}

		// 3. Cupom (um por pedido)
		$coupon     = null;
		$coupon_raw = isset( $in['couponCode'] ) ? trim( (string) $in['couponCode'] ) : '';
		if ( '' !== $coupon_raw ) {
			$check = self::validate_coupon( $coupon_raw );
			if ( ! $check['valid'] ) {
				return self::error( 'invalid_coupon', $check['message'], 400, 'couponCode' );
			}
			$coupon = $check['coupon'];
		}

		// 4. Preço calculado no servidor
		$quote = GMCK_Rules::quote( $avail['priceCents'], $qty, $coupon );

		// 5. Pagamento
		$method       = ( isset( $in['paymentMethod'] ) && 'PIX' === $in['paymentMethod'] ) ? 'PIX' : 'CREDIT_CARD';
		$installments = 'PIX' === $method ? 1 : max( 1, (int) ( isset( $in['installments'] ) ? $in['installments'] : 1 ) );
		if ( ! $quote['is_free'] && $installments > GMCK_Rules::max_installments_for( $quote['total_cents'], $avail['maxInstallments'] ) ) {
			return self::error( 'invalid_installments', 'Número de parcelas indisponível para este valor.', 400, 'installments' );
		}
		if ( $quote['is_free'] ) {
			$method       = 'COURTESY';
			$installments = 1;
		}

		// 6. Página de retorno
		$return_base = self::resolve_return_url( isset( $in['returnUrl'] ) ? $in['returnUrl'] : '' );
		if ( is_wp_error( $return_base ) ) {
			return $return_base;
		}

		$utm = array(
			'utm_source'   => self::opt_text( $in, 'utmSource', 100 ),
			'utm_medium'   => self::opt_text( $in, 'utmMedium', 100 ),
			'utm_campaign' => self::opt_text( $in, 'utmCampaign', 100 ),
		);

		// 7. Reaproveita cobrança idêntica recente (duplo clique / voltar do Asaas)
		if ( ! $quote['is_free'] ) {
			$reuse = GMCK_DB::find_reusable_pending_order( $email, GMCK_Rules::format_cpf( $cpf ), $qty, $method, $installments, $coupon ? $coupon['code'] : '', $quote['total_cents'] );
			if ( $reuse ) {
				return array(
					'checkoutUrl' => $reuse['invoice_url'],
					'orderCode'   => $reuse['order_code'],
					'statusUrl'   => self::status_url( $return_base, $reuse ),
					'reused'      => true,
				);
			}
		}

		// 8. Cria o pedido
		$order_code = self::unique_order_code();
		$token      = GMCK_Rules::generate_token();
		$order_id   = GMCK_DB::insert_order(
			array_merge(
				array(
					'order_code'       => $order_code,
					'access_token'     => $token,
					'status'           => 'pending',
					'buyer_name'       => $name,
					'buyer_email'      => $email,
					'buyer_cpf'        => GMCK_Rules::format_cpf( $cpf ),
					'buyer_phone'      => $phone,
					'buyer_company'    => $company,
					'buyer_role'       => $role,
					'buyer_revenue'    => $revenue,
					'quantity'         => $qty,
					'unit_price_cents' => $quote['unit_cents'],
					'discount_cents'   => $quote['discount_cents'],
					'total_cents'      => $quote['total_cents'],
					'coupon_code'      => $coupon ? $coupon['code'] : null,
					'payment_method'   => $method,
					'installments'     => $installments,
					'ip_address'       => $ip ? substr( $ip, 0, 45 ) : null,
				),
				$utm
			)
		);
		if ( ! $order_id ) {
			return self::error( 'order_failed', 'Não foi possível registrar o pedido. Tente novamente.', 500 );
		}
		$order = GMCK_DB::get_order( $order_id );
		GMCK_DB::log(
			'checkout_created',
			'order',
			$order_id,
			$email,
			array(
				'orderCode'     => $order_code,
				'quantity'      => $qty,
				'totalCents'    => $quote['total_cents'],
				'coupon'        => $coupon ? $coupon['code'] : null,
				'paymentMethod' => $method,
				'installments'  => $installments,
			),
			$ip
		);
		GMCK_DB::mark_lead_converted( $email, $order_code );
		$status_url = self::status_url( $return_base, $order );

		// 9. Cortesia (cupom de 100%): confirma sem passar pelo Asaas
		if ( $quote['is_free'] ) {
			self::confirm_order( $order, array( 'billingType' => 'COURTESY' ), 'courtesy_coupon' );
			return array(
				'checkoutUrl' => $status_url,
				'orderCode'   => $order_code,
				'statusUrl'   => $status_url,
				'free'        => true,
			);
		}

		// 10. Cliente e cobrança no Asaas
		$customer_id = GMCK_Asaas::find_or_create_customer(
			array(
				'name'    => $name,
				'email'   => $email,
				'cpf'     => $cpf,
				'phone'   => $phone,
				'company' => $company,
			)
		);
		if ( is_wp_error( $customer_id ) ) {
			return self::fail_order( $order, $customer_id, $ip );
		}

		$label       = (string) GMCK_Settings::get( 'event_name' );
		$description = $qty > 1 ? sprintf( '%s — %dx %s', $label, $qty, GMCK_Settings::get( 'ticket_label' ) ) : sprintf( '%s — %s', $label, GMCK_Settings::get( 'ticket_label' ) );
		$payment     = GMCK_Asaas::create_payment(
			array(
				'customer_id'  => $customer_id,
				'method'       => $method,
				'installments' => $installments,
				'total_cents'  => $quote['total_cents'],
				'description'  => $description . ' · Pedido ' . $order_code,
				'order_code'   => $order_code,
				'success_url'  => $status_url,
			)
		);
		if ( is_wp_error( $payment ) ) {
			return self::fail_order( $order, $payment, $ip );
		}

		GMCK_DB::update_order(
			$order_id,
			array(
				'asaas_customer_id'    => $customer_id,
				'asaas_payment_id'     => $payment['payment_id'],
				'asaas_installment_id' => $payment['installment_id'] ? $payment['installment_id'] : null,
				'invoice_url'          => $payment['invoice_url'],
				'billing_type'         => 'PIX' === $method ? 'PIX' : 'CREDIT_CARD',
			)
		);
		GMCK_DB::log( 'asaas_payment_created', 'order', $order_id, 'system', array( 'asaasPaymentId' => $payment['payment_id'] ), $ip );

		return array(
			'checkoutUrl' => $payment['invoice_url'],
			'orderCode'   => $order_code,
			'statusUrl'   => $status_url,
		);
	}

	private static function fail_order( array $order, WP_Error $err, $ip ) {
		GMCK_DB::transition_order( $order['id'], 'pending', 'cancelled' );
		GMCK_DB::log( 'asaas_error', 'order', $order['id'], 'system', array( 'error' => $err->get_error_message() ), $ip );
		$msg = 'Não foi possível iniciar o pagamento. Revise seus dados e tente novamente.';
		// Mensagens do Asaas que ajudam o comprador a corrigir o dado.
		if ( 'gmck_asaas_api' === $err->get_error_code() && preg_match( '/cpf|cnpj|e-?mail|telefone|celular/i', $err->get_error_message() ) ) {
			$msg = 'O Asaas recusou os dados: ' . $err->get_error_message();
		}
		return self::error( 'payment_failed', $msg, 502 );
	}

	// ─── Confirmação / estorno ────────────────────────────────────────

	/**
	 * Confirma o pagamento: muda o status (atômico), emite ingressos, contabiliza o cupom,
	 * envia o e-mail de confirmação e avisa o comercial. Idempotente.
	 */
	public static function confirm_order( array $order, array $payment, $source ) {
		$extra = array( 'paid_at' => GMCK_DB::now() );
		if ( ! empty( $payment['billingType'] ) ) {
			$extra['billing_type'] = substr( (string) $payment['billingType'], 0, 30 );
		}
		if ( ! GMCK_DB::transition_order( $order['id'], array( 'pending', 'cancelled', 'expired' ), 'paid', $extra ) ) {
			return false; // já confirmado por outra via
		}
		$order   = GMCK_DB::get_order( $order['id'] );
		$tickets = GMCK_DB::create_tickets_for_order( $order, GMCK_Settings::get( 'order_prefix' ) );
		if ( ! empty( $order['coupon_code'] ) ) {
			GMCK_DB::increment_coupon_use( $order['coupon_code'] );
		}
		GMCK_DB::mark_lead_converted( $order['buyer_email'], $order['order_code'] );
		GMCK_DB::log(
			'payment_completed',
			'order',
			$order['id'],
			$source,
			array(
				'asaasPaymentId' => isset( $payment['id'] ) ? $payment['id'] : null,
				'billingType'    => isset( $payment['billingType'] ) ? $payment['billingType'] : null,
				'value'          => isset( $payment['value'] ) ? $payment['value'] : null,
				'ticketsCreated' => count( $tickets ),
			)
		);
		GMCK_Emails::send_order_confirmation( $order, $tickets );
		if ( (int) GMCK_Settings::get( 'notify_sale' ) ) {
			GMCK_Emails::notify_sale( $order );
		}
		do_action( 'gmck_order_paid', $order, $tickets );
		return true;
	}

	public static function refund_order( array $order, array $payment ) {
		if ( ! GMCK_DB::transition_order( $order['id'], 'paid', 'refunded' ) ) {
			return false;
		}
		GMCK_DB::cancel_tickets_by_order( $order['id'] );
		GMCK_DB::log( 'payment_refunded', 'order', $order['id'], 'asaas_webhook', array( 'asaasPaymentId' => isset( $payment['id'] ) ? $payment['id'] : null ) );
		do_action( 'gmck_order_refunded', $order );
		return true;
	}

	// ─── Webhook ──────────────────────────────────────────────────────

	public static function handle_webhook( array $event ) {
		$type    = isset( $event['event'] ) ? (string) $event['event'] : '';
		$payment = isset( $event['payment'] ) && is_array( $event['payment'] ) ? $event['payment'] : array();
		if ( '' === $type ) {
			return array( 'received' => false, 'reason' => 'missing_event' );
		}
		$order = self::order_from_payment( $payment );
		if ( ! $order ) {
			// Cobrança de outro sistema na mesma conta Asaas: ignora sem erro.
			return array( 'received' => true, 'ignored' => true );
		}

		switch ( $type ) {
			case 'PAYMENT_CONFIRMED':
			case 'PAYMENT_RECEIVED':
				self::confirm_order( $order, $payment, 'asaas_webhook' );
				break;
			case 'PAYMENT_REFUNDED':
			case 'PAYMENT_CHARGEBACK_REQUESTED':
				self::refund_order( $order, $payment );
				break;
			case 'PAYMENT_DELETED':
				if ( GMCK_DB::transition_order( $order['id'], 'pending', 'cancelled' ) ) {
					GMCK_DB::log( 'payment_deleted', 'order', $order['id'], 'asaas_webhook', array( 'asaasPaymentId' => isset( $payment['id'] ) ? $payment['id'] : null ) );
				}
				break;
			case 'PAYMENT_CHECKOUT_VIEWED':
			case 'PAYMENT_BILLING_INFO_VIEWED':
				if ( empty( $order['invoice_viewed_at'] ) ) {
					GMCK_DB::update_order( $order['id'], array( 'invoice_viewed_at' => GMCK_DB::now() ) );
				}
				break;
			default:
				GMCK_DB::log( 'webhook_' . strtolower( $type ), 'order', $order['id'], 'asaas_webhook', array( 'asaasPaymentId' => isset( $payment['id'] ) ? $payment['id'] : null ) );
		}
		return array( 'received' => true );
	}

	private static function order_from_payment( array $payment ) {
		$ref = isset( $payment['externalReference'] ) ? (string) $payment['externalReference'] : '';
		if ( '' !== $ref && GMCK_Rules::is_valid_order_code( $ref ) ) {
			$order = GMCK_DB::get_order_by_code( $ref );
			if ( $order ) {
				return $order;
			}
		}
		if ( ! empty( $payment['id'] ) ) {
			$order = GMCK_DB::get_order_by_payment_id( (string) $payment['id'] );
			if ( $order ) {
				return $order;
			}
		}
		return null;
	}

	// ─── Status do pedido (página de retorno) ─────────────────────────

	/** @return array|WP_Error */
	public static function order_status( $code, $token ) {
		$code = strtoupper( (string) $code );
		if ( ! GMCK_Rules::is_valid_order_code( $code ) || ! GMCK_Rules::is_valid_token( $token ) ) {
			return self::error( 'not_found', 'Pedido não encontrado.', 404 );
		}
		$order = GMCK_DB::get_order_by_code( $code );
		if ( ! $order || ! hash_equals( (string) $order['access_token'], (string) $token ) ) {
			return self::error( 'not_found', 'Pedido não encontrado.', 404 );
		}

		// Plano B do webhook: consulta o Asaas, no máximo a cada 8 s por pedido.
		if ( 'pending' === $order['status'] && ! empty( $order['asaas_payment_id'] ) ) {
			$lock = 'gmck_poll_' . $order['id'];
			if ( ! get_transient( $lock ) ) {
				set_transient( $lock, 1, 8 );
				$remote = GMCK_Asaas::get_payment( $order['asaas_payment_id'] );
				if ( ! is_wp_error( $remote ) && isset( $remote['status'] ) && in_array( $remote['status'], self::PAID_STATUSES, true ) ) {
					self::confirm_order( $order, $remote, 'asaas_polling' );
					$order = GMCK_DB::get_order( $order['id'] );
				}
			}
		}
		return self::public_order( $order );
	}

	public static function public_order( array $order ) {
		$tickets = array();
		if ( 'paid' === $order['status'] ) {
			foreach ( GMCK_DB::get_tickets_by_order( $order['id'] ) as $t ) {
				if ( 'active' === $t['status'] ) {
					$tickets[] = array( 'ticketCode' => $t['ticket_code'] );
				}
			}
		}
		$first = trim( strtok( (string) $order['buyer_name'], ' ' ) );
		return array(
			'orderCode'     => $order['order_code'],
			'status'        => $order['status'],
			'buyerFirstName'=> $first,
			'buyerEmail'    => GMCK_Rules::mask_email( $order['buyer_email'] ),
			'quantity'      => (int) $order['quantity'],
			'totalCents'    => (int) $order['total_cents'],
			'paymentMethod' => $order['payment_method'],
			'installments'  => (int) $order['installments'],
			'invoiceUrl'    => 'pending' === $order['status'] ? $order['invoice_url'] : null,
			'tickets'       => $tickets,
			'event'         => self::event_info(),
		);
	}

	public static function event_info() {
		$start = GMCK_Settings::local_to_timestamp( GMCK_Settings::get( 'event_start' ) );
		$end   = GMCK_Settings::local_to_timestamp( GMCK_Settings::get( 'event_end' ) );
		$cal   = null;
		if ( $start ) {
			$end = $end ? $end : $start + 4 * HOUR_IN_SECONDS;
			$cal = add_query_arg(
				array(
					'action'   => 'TEMPLATE',
					'text'     => rawurlencode( (string) GMCK_Settings::get( 'event_name' ) ),
					'dates'    => gmdate( 'Ymd\THis\Z', $start ) . '/' . gmdate( 'Ymd\THis\Z', $end ),
					'location' => rawurlencode( (string) GMCK_Settings::get( 'event_location' ) ),
					'details'  => rawurlencode( 'Treinamento presencial da Gomes de Matos Consultoria.' ),
				),
				'https://calendar.google.com/calendar/render'
			);
		}
		return array(
			'name'        => (string) GMCK_Settings::get( 'event_name' ),
			'location'    => (string) GMCK_Settings::get( 'event_location' ),
			'dateLabel'   => (string) GMCK_Settings::get( 'event_date_label' ),
			'calendarUrl' => $cal,
		);
	}

	// ─── Utilidades ───────────────────────────────────────────────────

	public static function status_url( $base, array $order ) {
		return add_query_arg(
			array(
				'pedido' => $order['order_code'],
				't'      => $order['access_token'],
			),
			$base
		) . '#ingresso';
	}

	/** Valida a página de retorno: precisa ser HTTPS (exceto localhost) e de um domínio autorizado. */
	public static function resolve_return_url( $candidate ) {
		$configured = trim( (string) GMCK_Settings::get( 'lp_url' ) );
		$url        = '' !== $configured ? $configured : trim( (string) $candidate );
		if ( '' === $url ) {
			$url = home_url( '/' );
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return self::error( 'invalid_return_url', 'Página de origem inválida.', 400 );
		}
		$host     = strtolower( $parts['host'] );
		$is_local = in_array( $host, array( 'localhost', '127.0.0.1' ), true );
		if ( 'https' !== $parts['scheme'] && ! $is_local ) {
			return self::error( 'invalid_return_url', 'A página de origem deve usar HTTPS.', 400 );
		}
		if ( ! in_array( $host, GMCK_Settings::allowed_hosts(), true ) ) {
			return self::error( 'invalid_return_url', 'Página de origem não autorizada.', 400 );
		}
		$base = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
		return esc_url_raw( $base );
	}

	private static function unique_order_code() {
		$prefix = (string) GMCK_Settings::get( 'order_prefix' );
		for ( $i = 0; $i < 10; $i++ ) {
			$code = GMCK_Rules::generate_code( '' !== $prefix ? $prefix : 'GM', 8 );
			if ( ! GMCK_DB::get_order_by_code( $code ) ) {
				return $code;
			}
		}
		return GMCK_Rules::generate_code( 'GM', 12 );
	}

	public static function closed_message( $reason ) {
		switch ( $reason ) {
			case 'sold_out':
				return 'Ingressos esgotados. Capacidade máxima atingida.';
			case 'ended':
				return 'As inscrições para esta edição foram encerradas.';
			default:
				return 'As vendas estão fechadas no momento.';
		}
	}

	private static function opt_text( array $in, $key, $max ) {
		if ( ! isset( $in[ $key ] ) || is_array( $in[ $key ] ) ) {
			return null;
		}
		$v = GMCK_Rules::clean_text( $in[ $key ], $max );
		return '' === $v ? null : $v;
	}

	private static function error( $code, $message, $status, $field = null ) {
		$data = array( 'status' => $status );
		if ( $field ) {
			$data['field'] = $field;
		}
		return new WP_Error( 'gmck_' . $code, $message, $data );
	}
}
