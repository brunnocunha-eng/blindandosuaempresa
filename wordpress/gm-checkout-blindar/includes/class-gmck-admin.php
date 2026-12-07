<?php
/**
 * Painel administrativo: visão geral, pedidos, leads, cupons e configurações.
 * Equivale às telas admin/Dashboard, Participants, Leads, Coupons do Fórum, no formato do WordPress.
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_Admin {

	const CAP = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		foreach ( array( 'save_settings', 'save_coupon', 'coupon_toggle', 'coupon_delete', 'export_orders', 'export_leads', 'order_action', 'test_asaas', 'run_cron' ) as $a ) {
			add_action( 'admin_post_gmck_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	public static function menu() {
		add_menu_page( 'Checkout Blindar', 'Checkout Blindar', self::CAP, 'gmck', array( __CLASS__, 'page_dashboard' ), 'dashicons-tickets-alt', 56 );
		add_submenu_page( 'gmck', 'Visão geral', 'Visão geral', self::CAP, 'gmck', array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( 'gmck', 'Pedidos', 'Pedidos', self::CAP, 'gmck-orders', array( __CLASS__, 'page_orders' ) );
		add_submenu_page( 'gmck', 'Leads', 'Leads', self::CAP, 'gmck-leads', array( __CLASS__, 'page_leads' ) );
		add_submenu_page( 'gmck', 'Cupons', 'Cupons', self::CAP, 'gmck-coupons', array( __CLASS__, 'page_coupons' ) );
		add_submenu_page( 'gmck', 'Configurações', 'Configurações', self::CAP, 'gmck-settings', array( __CLASS__, 'page_settings' ) );
	}

	// ─── Layout ───────────────────────────────────────────────────────

	private static function header( $title ) {
		self::guard();
		echo '<div class="wrap gmck-wrap"><h1>' . esc_html( $title ) . '</h1>';
		echo '<style>
.gmck-wrap .gmck-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin:18px 0}
.gmck-wrap .gmck-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 18px}
.gmck-wrap .gmck-card b{display:block;font-size:26px;line-height:1.2;margin-top:4px}
.gmck-wrap .gmck-card span{color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:.06em}
.gmck-wrap .gmck-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;background:#f0f0f1}
.gmck-wrap .gmck-pill.paid{background:#d1f3dc;color:#0a5d2a}.gmck-wrap .gmck-pill.pending{background:#fff3cd;color:#7a5600}
.gmck-wrap .gmck-pill.cancelled,.gmck-wrap .gmck-pill.refunded{background:#f8d7da;color:#842029}
.gmck-wrap .gmck-warn{border-left:4px solid #dba617;background:#fff;padding:10px 14px;margin:10px 0}
.gmck-wrap .gmck-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px 20px;margin:16px 0;max-width:1100px}
.gmck-wrap code.gmck-copy{user-select:all;padding:4px 6px}
.gmck-wrap .form-table th{width:260px}
.gmck-wrap .gmck-filters{display:flex;gap:8px;align-items:center;margin:12px 0;flex-wrap:wrap}
</style>';
		self::notice();
	}

	private static function footer() {
		echo '</div>';
	}

	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sem permissão.' ) );
		}
	}

	private static function notice() {
		$msgs = array(
			'saved'          => array( 'success', 'Configurações salvas.' ),
			'coupon_saved'   => array( 'success', 'Cupom salvo.' ),
			'coupon_deleted' => array( 'success', 'Cupom excluído.' ),
			'coupon_invalid' => array( 'error', 'Cupom inválido: use letras, números, "-" ou "_" e informe um desconto maior que zero (percentual até 100).' ),
			'asaas_ok'       => array( 'success', 'Conexão com o Asaas funcionando.' ),
			'asaas_fail'     => array( 'error', 'Falha ao conectar no Asaas. Confira a chave e o ambiente.' ),
			'resent'         => array( 'success', 'E-mail de confirmação reenviado.' ),
			'synced'         => array( 'success', 'Status consultado no Asaas.' ),
			'cancelled'      => array( 'success', 'Pedido cancelado.' ),
			'action_fail'    => array( 'error', 'Não foi possível executar a ação.' ),
			'cron_ok'        => array( 'success', 'Rotina de recuperação executada.' ),
		);
		$key = isset( $_GET['gmck_msg'] ) ? sanitize_key( wp_unslash( $_GET['gmck_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $msgs[ $key ] ) ) {
			$extra = isset( $_GET['gmck_detail'] ) ? ' ' . sanitize_text_field( wp_unslash( $_GET['gmck_detail'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-' . esc_attr( $msgs[ $key ][0] ) . ' is-dismissible"><p>' . esc_html( $msgs[ $key ][1] . $extra ) . '</p></div>';
		}
	}

	private static function redirect( $page, $msg, array $extra = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page, 'gmck_msg' => $msg ), $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function pill( $status ) {
		$labels = array(
			'paid'      => 'Pago',
			'pending'   => 'Pendente',
			'cancelled' => 'Cancelado',
			'refunded'  => 'Estornado',
			'expired'   => 'Expirado',
		);
		$label = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
		return '<span class="gmck-pill ' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}

	private static function local_dt( $utc ) {
		if ( empty( $utc ) ) {
			return '—';
		}
		$ts = strtotime( $utc . ' UTC' );
		return $ts ? wp_date( 'd/m/Y H:i', $ts, new DateTimeZone( 'America/Sao_Paulo' ) ) : '—';
	}

	private static function method_label( array $o ) {
		if ( 'PIX' === $o['payment_method'] ) {
			return 'PIX';
		}
		if ( 'COURTESY' === $o['payment_method'] ) {
			return 'Cortesia';
		}
		return 'Cartão ' . ( (int) $o['installments'] > 1 ? (int) $o['installments'] . 'x' : 'à vista' );
	}

	// ─── Visão geral ──────────────────────────────────────────────────

	public static function page_dashboard() {
		self::header( 'Checkout · Como Blindar sua Empresa em 2027' );
		$s      = GMCK_DB::order_stats();
		$avail  = GMCK_Service::availability();
		$cap    = (int) GMCK_Settings::get( 'capacity' );
		$conv   = $s['leads_total'] > 0 ? round( 100 * ( $s['leads_total'] - $s['leads_open'] ) / $s['leads_total'] ) : 0;

		foreach ( self::warnings() as $w ) {
			echo '<div class="gmck-warn">' . wp_kses_post( $w ) . '</div>';
		}

		echo '<div class="gmck-cards">';
		self::card( 'Ingressos emitidos', $s['tickets_active'] . ( $cap ? ' / ' . $cap : '' ) );
		self::card( 'Receita confirmada', GMCK_Rules::format_brl( $s['revenue_cents'] ) );
		self::card( 'Pedidos pagos', $s['orders_paid'] );
		self::card( 'Pedidos pendentes', $s['orders_pending'] );
		self::card( 'Leads no checkout', $s['leads_total'] );
		self::card( 'Leads → pedido', $conv . '%' );
		self::card( 'Vendas', $avail['salesOpen'] ? 'Abertas' : 'Fechadas' );
		echo '</div>';

		echo '<div class="gmck-box"><h2 style="margin-top:0">Webhook do Asaas</h2>';
		echo '<p>No Asaas: <em>Integrações → Webhooks → Adicionar</em>. Versão da API v3, envio <strong>sequencial</strong>, eventos de <strong>cobrança</strong> (Payment).</p>';
		echo '<p><strong>URL:</strong> <code class="gmck-copy">' . esc_html( rest_url( GMCK_REST::NS . '/webhook' ) ) . '</code></p>';
		$token = GMCK_Settings::webhook_token();
		echo '<p><strong>Token de autenticação:</strong> <code class="gmck-copy">' . esc_html( $token ) . '</code>' . ( GMCK_Settings::webhook_token_in_config() ? ' <em>(definido no wp-config.php)</em>' : '' ) . '</p>';
		echo '<p>Ambiente atual: <strong>' . ( 'production' === GMCK_Settings::asaas_env() ? 'Produção' : 'Sandbox (testes)' ) . '</strong>';
		$src = GMCK_Settings::api_key_source();
		echo ' · Chave: <strong>' . esc_html( $src ? 'configurada via ' . $src : 'não configurada' ) . '</strong></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( 'gmck_test_asaas' );
		echo '<input type="hidden" name="action" value="gmck_test_asaas"><button class="button">Testar conexão com o Asaas</button></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
		wp_nonce_field( 'gmck_run_cron' );
		echo '<input type="hidden" name="action" value="gmck_run_cron"><button class="button">Rodar recuperação agora</button></form>';
		echo '</div>';

		echo '<div class="gmck-box"><h2 style="margin-top:0">Últimos pedidos</h2>';
		self::orders_table( GMCK_DB::list_orders( array( 'limit' => 10 ) )['rows'] );
		echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=gmck-orders' ) ) . '">Ver todos</a></p></div>';
		self::footer();
	}

	private static function card( $label, $value ) {
		echo '<div class="gmck-card"><span>' . esc_html( $label ) . '</span><b>' . esc_html( (string) $value ) . '</b></div>';
	}

	private static function warnings() {
		$w = array();
		if ( ! GMCK_Asaas::is_configured() ) {
			$w[] = '<strong>Chave do Asaas não configurada.</strong> Defina <code>GMCK_ASAAS_API_KEY</code> no wp-config.php (com aspas simples) ou em Configurações.';
		} elseif ( 'sandbox' === GMCK_Settings::asaas_env() ) {
			$w[] = '<strong>Modo sandbox:</strong> cobranças de teste, nenhum pagamento real será recebido.';
		}
		if ( ! GMCK_Settings::notify_emails() ) {
			$w[] = 'Nenhum e-mail de notificação do comercial configurado.';
		}
		if ( '' === trim( (string) GMCK_Settings::get( 'lp_url' ) ) ) {
			$w[] = 'Informe a <strong>URL da LP</strong> em Configurações (usada no retorno do pagamento e nos e-mails de recuperação).';
		}
		$labels = GMCK_Settings::get( 'event_location' ) . GMCK_Settings::get( 'event_date_label' );
		if ( false !== strpos( $labels, '[' ) ) {
			$w[] = 'Local e data do evento ainda com marcadores <code>[LOCAL]</code>/<code>[DATA]</code> em Configurações (aparecem nos e-mails).';
		}
		if ( ! is_ssl() && ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
			$w[] = 'O site não está em HTTPS. O checkout exige HTTPS em produção.';
		}
		return $w;
	}

	// ─── Pedidos ──────────────────────────────────────────────────────

	public static function page_orders() {
		// phpcs:disable WordPress.Security.NonceVerification
		$code = isset( $_GET['order'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) : '';
		if ( $code ) {
			self::page_order_detail( $code );
			return;
		}
		self::header( 'Pedidos' );
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable
		$per    = 50;
		$res    = GMCK_DB::list_orders(
			array(
				'status' => $status,
				'search' => $search,
				'limit'  => $per,
				'offset' => ( $paged - 1 ) * $per,
			)
		);

		echo '<form method="get" class="gmck-filters"><input type="hidden" name="page" value="gmck-orders">';
		echo '<select name="status"><option value="">Todos os status</option>';
		foreach ( array( 'paid' => 'Pago', 'pending' => 'Pendente', 'cancelled' => 'Cancelado', 'refunded' => 'Estornado' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $status, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Código, nome, e-mail ou empresa"><button class="button">Filtrar</button>';
		$export = wp_nonce_url( add_query_arg( array( 'action' => 'gmck_export_orders', 'status' => $status ), admin_url( 'admin-post.php' ) ), 'gmck_export_orders' );
		echo ' <a class="button" href="' . esc_url( $export ) . '">Exportar CSV</a></form>';

		self::orders_table( $res['rows'] );
		self::pagination( $res['total'], $per, $paged );
		self::footer();
	}

	private static function orders_table( array $rows ) {
		echo '<table class="widefat striped"><thead><tr><th>Pedido</th><th>Data</th><th>Comprador</th><th>Empresa</th><th>Qtd.</th><th>Total</th><th>Pagamento</th><th>Cupom</th><th>Status</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="9">Nenhum pedido ainda.</td></tr>';
		}
		foreach ( $rows as $o ) {
			$link = admin_url( 'admin.php?page=gmck-orders&order=' . rawurlencode( $o['order_code'] ) );
			echo '<tr><td><a href="' . esc_url( $link ) . '"><strong>' . esc_html( $o['order_code'] ) . '</strong></a></td>';
			echo '<td>' . esc_html( self::local_dt( $o['created_at'] ) ) . '</td>';
			echo '<td>' . esc_html( $o['buyer_name'] ) . '<br><small>' . esc_html( $o['buyer_email'] ) . '</small></td>';
			echo '<td>' . esc_html( (string) $o['buyer_company'] ) . '</td>';
			echo '<td>' . (int) $o['quantity'] . '</td>';
			echo '<td>' . esc_html( GMCK_Rules::format_brl( $o['total_cents'] ) ) . '</td>';
			echo '<td>' . esc_html( self::method_label( $o ) ) . '</td>';
			echo '<td>' . esc_html( (string) $o['coupon_code'] ) . '</td>';
			echo '<td>' . self::pill( $o['status'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
	}

	private static function page_order_detail( $code ) {
		self::header( 'Pedido ' . $code );
		$o = GMCK_DB::get_order_by_code( $code );
		if ( ! $o ) {
			echo '<p>Pedido não encontrado.</p>';
			self::footer();
			return;
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=gmck-orders' ) ) . '">← Voltar aos pedidos</a></p>';
		echo '<div class="gmck-box"><table class="form-table">';
		$fields = array(
			'Status'            => self::pill( $o['status'] ),
			'Criado em'         => esc_html( self::local_dt( $o['created_at'] ) ),
			'Pago em'           => esc_html( self::local_dt( $o['paid_at'] ) ),
			'Comprador'         => esc_html( $o['buyer_name'] ),
			'E-mail'            => esc_html( $o['buyer_email'] ),
			'CPF'               => esc_html( $o['buyer_cpf'] ),
			'WhatsApp'          => esc_html( $o['buyer_phone'] ),
			'Empresa'           => esc_html( (string) $o['buyer_company'] ),
			'Cargo'             => esc_html( (string) $o['buyer_role'] ),
			'Faturamento'       => esc_html( (string) $o['buyer_revenue'] ),
			'Ingressos'         => (int) $o['quantity'] . ' × ' . esc_html( GMCK_Rules::format_brl( $o['unit_price_cents'] ) ),
			'Desconto'          => esc_html( GMCK_Rules::format_brl( $o['discount_cents'] ) . ( $o['coupon_code'] ? ' (' . $o['coupon_code'] . ')' : '' ) ),
			'Total'             => '<strong>' . esc_html( GMCK_Rules::format_brl( $o['total_cents'] ) ) . '</strong>',
			'Pagamento'         => esc_html( self::method_label( $o ) ),
			'Cobrança no Asaas' => esc_html( (string) $o['asaas_payment_id'] ) . ( $o['invoice_url'] ? ' · <a href="' . esc_url( $o['invoice_url'] ) . '" target="_blank" rel="noopener">abrir fatura</a>' : '' ),
			'Fatura visualizada'=> esc_html( self::local_dt( $o['invoice_viewed_at'] ) ),
			'Origem (UTM)'      => esc_html( trim( implode( ' / ', array_filter( array( $o['utm_source'], $o['utm_medium'], $o['utm_campaign'] ) ) ) ) ),
		);
		foreach ( $fields as $k => $v ) {
			echo '<tr><th>' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</table>';

		$actions = array();
		if ( 'paid' === $o['status'] ) {
			$actions['resend'] = 'Reenviar e-mail de confirmação';
		}
		if ( 'pending' === $o['status'] && $o['asaas_payment_id'] ) {
			$actions['sync'] = 'Consultar status no Asaas';
		}
		if ( 'pending' === $o['status'] ) {
			$actions['cancel'] = 'Cancelar pedido';
		}
		foreach ( $actions as $act => $label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			wp_nonce_field( 'gmck_order_action' );
			echo '<input type="hidden" name="action" value="gmck_order_action"><input type="hidden" name="order" value="' . esc_attr( $o['order_code'] ) . '"><input type="hidden" name="do" value="' . esc_attr( $act ) . '">';
			echo '<button class="button' . ( 'cancel' === $act ? '' : ' button-primary' ) . '"' . ( 'cancel' === $act ? ' onclick="return confirm(\'Cancelar este pedido?\')"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
		}
		echo '<p class="description">Estornos são feitos no painel do Asaas; o webhook atualiza o pedido e cancela os ingressos automaticamente.</p></div>';

		echo '<div class="gmck-box"><h2 style="margin-top:0">Ingressos</h2><table class="widefat striped"><thead><tr><th>Código</th><th>Participante</th><th>Status</th></tr></thead><tbody>';
		$tickets = GMCK_DB::get_tickets_by_order( $o['id'] );
		if ( ! $tickets ) {
			echo '<tr><td colspan="3">Os ingressos são emitidos após a confirmação do pagamento.</td></tr>';
		}
		foreach ( $tickets as $t ) {
			echo '<tr><td><code>' . esc_html( $t['ticket_code'] ) . '</code></td><td>' . esc_html( $t['attendee_name'] ) . '</td><td>' . esc_html( 'active' === $t['status'] ? 'Ativo' : 'Cancelado' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<div class="gmck-box"><h2 style="margin-top:0">Histórico</h2><table class="widefat striped"><thead><tr><th>Data</th><th>Ação</th><th>Por</th><th>Detalhes</th></tr></thead><tbody>';
		foreach ( GMCK_DB::get_log_for( 'order', $o['id'] ) as $l ) {
			echo '<tr><td>' . esc_html( self::local_dt( $l['created_at'] ) ) . '</td><td>' . esc_html( $l['action'] ) . '</td><td>' . esc_html( (string) $l['performed_by'] ) . '</td><td><code style="font-size:11px">' . esc_html( (string) $l['details'] ) . '</code></td></tr>';
		}
		echo '</tbody></table></div>';
		self::footer();
	}

	public static function handle_order_action() {
		self::guard();
		check_admin_referer( 'gmck_order_action' );
		$code = isset( $_POST['order'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['order'] ) ) ) : '';
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$o    = GMCK_DB::get_order_by_code( $code );
		$back = array( 'order' => $code );
		if ( ! $o ) {
			self::redirect( 'gmck-orders', 'action_fail' );
		}
		$user = wp_get_current_user()->user_login;
		if ( 'resend' === $do && 'paid' === $o['status'] ) {
			$tickets = array_map(
				function ( $t ) {
					return array(
						'ticket_code'   => $t['ticket_code'],
						'attendee_name' => $t['attendee_name'],
					);
				},
				array_filter(
					GMCK_DB::get_tickets_by_order( $o['id'] ),
					function ( $t ) {
						return 'active' === $t['status'];
					}
				)
			);
			$ok = GMCK_Emails::send_order_confirmation( $o, array_values( $tickets ) );
			GMCK_DB::log( 'confirmation_resent', 'order', $o['id'], $user );
			self::redirect( 'gmck-orders', $ok ? 'resent' : 'action_fail', $back );
		}
		if ( 'sync' === $do && $o['asaas_payment_id'] ) {
			$remote = GMCK_Asaas::get_payment( $o['asaas_payment_id'] );
			if ( is_wp_error( $remote ) ) {
				self::redirect( 'gmck-orders', 'action_fail', $back + array( 'gmck_detail' => $remote->get_error_message() ) );
			}
			if ( isset( $remote['status'] ) && in_array( $remote['status'], GMCK_Service::PAID_STATUSES, true ) ) {
				GMCK_Service::confirm_order( $o, $remote, 'admin_sync:' . $user );
			}
			self::redirect( 'gmck-orders', 'synced', $back + array( 'gmck_detail' => 'Asaas: ' . ( isset( $remote['status'] ) ? $remote['status'] : '?' ) ) );
		}
		if ( 'cancel' === $do && GMCK_DB::transition_order( $o['id'], 'pending', 'cancelled' ) ) {
			GMCK_DB::log( 'order_cancelled', 'order', $o['id'], $user );
			self::redirect( 'gmck-orders', 'cancelled', $back );
		}
		self::redirect( 'gmck-orders', 'action_fail', $back );
	}

	// ─── Leads ────────────────────────────────────────────────────────

	public static function page_leads() {
		self::header( 'Leads do checkout' );
		// phpcs:disable WordPress.Security.NonceVerification
		$conv   = isset( $_GET['converted'] ) ? sanitize_key( wp_unslash( $_GET['converted'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable
		$per = 50;
		$res = GMCK_DB::list_leads(
			array(
				'converted' => $conv,
				'search'    => $search,
				'limit'     => $per,
				'offset'    => ( $paged - 1 ) * $per,
			)
		);
		echo '<p>Pessoas que começaram a preencher o checkout (capturadas 3 segundos após digitar o e-mail). Use para remarketing e follow-up comercial.</p>';
		echo '<form method="get" class="gmck-filters"><input type="hidden" name="page" value="gmck-leads"><select name="converted"><option value="">Todos</option><option value="0"' . selected( $conv, '0', false ) . '>Não converteram</option><option value="1"' . selected( $conv, '1', false ) . '>Geraram pedido</option></select>';
		echo '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Nome, e-mail ou empresa"><button class="button">Filtrar</button>';
		$export = wp_nonce_url( add_query_arg( array( 'action' => 'gmck_export_leads', 'converted' => $conv ), admin_url( 'admin-post.php' ) ), 'gmck_export_leads' );
		echo ' <a class="button" href="' . esc_url( $export ) . '">Exportar CSV</a></form>';

		echo '<table class="widefat striped"><thead><tr><th>Último acesso</th><th>Nome</th><th>E-mail</th><th>WhatsApp</th><th>Empresa</th><th>Faturamento</th><th>Origem</th><th>Situação</th></tr></thead><tbody>';
		if ( ! $res['rows'] ) {
			echo '<tr><td colspan="8">Nenhum lead ainda.</td></tr>';
		}
		foreach ( $res['rows'] as $l ) {
			$sit = (int) $l['converted'] ? 'Pedido ' . $l['order_code'] : ( $l['recovery_sent_at'] ? 'Recuperação enviada' : 'Em aberto' );
			echo '<tr><td>' . esc_html( self::local_dt( $l['last_activity_at'] ) ) . '</td><td>' . esc_html( (string) $l['name'] ) . '</td><td>' . esc_html( $l['email'] ) . '</td><td>' . esc_html( (string) $l['phone'] ) . '</td><td>' . esc_html( (string) $l['company'] ) . '</td><td>' . esc_html( (string) $l['revenue'] ) . '</td><td>' . esc_html( trim( implode( ' / ', array_filter( array( $l['utm_source'], $l['utm_medium'], $l['utm_campaign'] ) ) ) ) ) . '</td><td>' . esc_html( $sit ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $res['total'], $per, $paged );
		self::footer();
	}

	// ─── Exportações ──────────────────────────────────────────────────

	public static function handle_export_orders() {
		self::guard();
		check_admin_referer( 'gmck_export_orders' );
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$rows   = GMCK_DB::list_orders( array( 'status' => $status, 'limit' => 100000 ) )['rows'];
		$out    = array( array( 'pedido', 'status', 'criado_em', 'pago_em', 'nome', 'email', 'cpf', 'whatsapp', 'empresa', 'cargo', 'faturamento', 'quantidade', 'preco_unitario', 'desconto', 'total', 'cupom', 'pagamento', 'parcelas', 'utm_source', 'utm_medium', 'utm_campaign', 'ingressos' ) );
		foreach ( $rows as $o ) {
			$codes = wp_list_pluck( GMCK_DB::get_tickets_by_order( $o['id'] ), 'ticket_code' );
			$out[] = array( $o['order_code'], $o['status'], self::local_dt( $o['created_at'] ), self::local_dt( $o['paid_at'] ), $o['buyer_name'], $o['buyer_email'], $o['buyer_cpf'], $o['buyer_phone'], $o['buyer_company'], $o['buyer_role'], $o['buyer_revenue'], $o['quantity'], number_format( $o['unit_price_cents'] / 100, 2, ',', '' ), number_format( $o['discount_cents'] / 100, 2, ',', '' ), number_format( $o['total_cents'] / 100, 2, ',', '' ), $o['coupon_code'], $o['payment_method'], $o['installments'], $o['utm_source'], $o['utm_medium'], $o['utm_campaign'], implode( ' ', $codes ) );
		}
		self::csv( 'pedidos-blindar-' . gmdate( 'Ymd-His' ) . '.csv', $out );
	}

	public static function handle_export_leads() {
		self::guard();
		check_admin_referer( 'gmck_export_leads' );
		$conv = isset( $_GET['converted'] ) ? sanitize_key( wp_unslash( $_GET['converted'] ) ) : '';
		$rows = GMCK_DB::list_leads( array( 'converted' => $conv, 'limit' => 100000 ) )['rows'];
		$out  = array( array( 'email', 'nome', 'whatsapp', 'empresa', 'cargo', 'faturamento', 'quantidade', 'pagamento', 'cupom', 'converteu', 'pedido', 'utm_source', 'utm_medium', 'utm_campaign', 'primeiro_acesso', 'ultimo_acesso', 'recuperacao_enviada' ) );
		foreach ( $rows as $l ) {
			$out[] = array( $l['email'], $l['name'], $l['phone'], $l['company'], $l['role'], $l['revenue'], $l['quantity'], $l['payment_method'], $l['coupon_code'], (int) $l['converted'] ? 'sim' : 'não', $l['order_code'], $l['utm_source'], $l['utm_medium'], $l['utm_campaign'], self::local_dt( $l['created_at'] ), self::local_dt( $l['last_activity_at'] ), self::local_dt( $l['recovery_sent_at'] ) );
		}
		self::csv( 'leads-blindar-' . gmdate( 'Ymd-His' ) . '.csv', $out );
	}

	private static function csv( $filename, array $rows ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$fh = fopen( 'php://output', 'w' );
		fwrite( $fh, "\xEF\xBB\xBF" ); // BOM para o Excel abrir acentos corretamente
		foreach ( $rows as $r ) {
			fputcsv( $fh, array_map( array( 'GMCK_Rules', 'csv_safe' ), array_map( 'strval', $r ) ), ';' );
		}
		fclose( $fh );
		exit;
	}

	// ─── Cupons ───────────────────────────────────────────────────────

	public static function page_coupons() {
		self::header( 'Cupons de desconto' );
		echo '<p>Um cupom por pedido. O desconto vale por ingresso (ex.: 10% em 3 ingressos = 10% em cada). Cupom de 100% gera inscrição cortesia, sem cobrança. Link com cupom aplicado automaticamente: <code>' . esc_html( trailingslashit( (string) GMCK_Settings::get( 'lp_url' ) ?: home_url( '/' ) ) ) . '?coupon=CODIGO#ingresso</code></p>';

		echo '<div class="gmck-box"><h2 style="margin-top:0">Novo cupom / editar</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'gmck_save_coupon' );
		echo '<input type="hidden" name="action" value="gmck_save_coupon"><table class="form-table">';
		echo '<tr><th><label for="gmck-code">Código</label></th><td><input id="gmck-code" name="code" required pattern="[A-Za-z0-9_-]{2,50}" class="regular-text" style="text-transform:uppercase"><p class="description">Se o código já existir, ele será atualizado.</p></td></tr>';
		echo '<tr><th>Tipo</th><td><label><input type="radio" name="discount_type" value="percentage" checked> Percentual</label> &nbsp; <label><input type="radio" name="discount_type" value="fixed"> Valor fixo (R$ por ingresso)</label></td></tr>';
		echo '<tr><th><label for="gmck-val">Desconto</label></th><td><input id="gmck-val" name="discount_value" required inputmode="decimal" placeholder="10 ou 50,00"></td></tr>';
		echo '<tr><th><label for="gmck-max">Limite de usos</label></th><td><input id="gmck-max" name="max_uses" type="number" min="1" placeholder="sem limite"><p class="description">Conta pedidos pagos.</p></td></tr>';
		echo '<tr><th><label for="gmck-exp">Expira em</label></th><td><input id="gmck-exp" name="expires_at" type="datetime-local"> <span class="description">horário de Brasília</span></td></tr>';
		echo '</table><p><button class="button button-primary">Salvar cupom</button></p></form></div>';

		echo '<table class="widefat striped"><thead><tr><th>Código</th><th>Desconto</th><th>Usos</th><th>Expira</th><th>Ativo</th><th>Ações</th></tr></thead><tbody>';
		$coupons = GMCK_DB::list_coupons();
		if ( ! $coupons ) {
			echo '<tr><td colspan="6">Nenhum cupom cadastrado.</td></tr>';
		}
		foreach ( $coupons as $c ) {
			$disc = 'percentage' === $c['discount_type'] ? (int) $c['discount_value'] . '%' : GMCK_Rules::format_brl( $c['discount_value'] ) . ' por ingresso';
			echo '<tr><td><strong>' . esc_html( $c['code'] ) . '</strong></td><td>' . esc_html( $disc ) . '</td><td>' . (int) $c['current_uses'] . ( null !== $c['max_uses'] ? ' / ' . (int) $c['max_uses'] : '' ) . '</td><td>' . esc_html( self::local_dt( $c['expires_at'] ) ) . '</td><td>' . ( (int) $c['is_active'] ? 'Sim' : 'Não' ) . '</td><td>';
			foreach ( array( 'coupon_toggle' => (int) $c['is_active'] ? 'Desativar' : 'Ativar', 'coupon_delete' => 'Excluir' ) as $act => $label ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:6px">';
				wp_nonce_field( 'gmck_' . $act );
				echo '<input type="hidden" name="action" value="gmck_' . esc_attr( $act ) . '"><input type="hidden" name="id" value="' . (int) $c['id'] . '"><button class="button button-small"' . ( 'coupon_delete' === $act ? ' onclick="return confirm(\'Excluir o cupom?\')"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::footer();
	}

	public static function handle_save_coupon() {
		self::guard();
		check_admin_referer( 'gmck_save_coupon' );
		$code  = GMCK_Rules::normalize_coupon_code( isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '' );
		$type  = ( isset( $_POST['discount_type'] ) && 'fixed' === $_POST['discount_type'] ) ? 'fixed' : 'percentage';
		$raw   = isset( $_POST['discount_value'] ) ? sanitize_text_field( wp_unslash( $_POST['discount_value'] ) ) : '';
		$value = 'fixed' === $type ? self::money_to_cents( $raw ) : (int) round( (float) str_replace( ',', '.', $raw ) );
		if ( ! GMCK_Rules::is_single_coupon_code( $code ) || $value <= 0 || ( 'percentage' === $type && $value > 100 ) ) {
			self::redirect( 'gmck-coupons', 'coupon_invalid' );
		}
		$max = isset( $_POST['max_uses'] ) && '' !== $_POST['max_uses'] ? max( 1, (int) $_POST['max_uses'] ) : null;
		$exp = isset( $_POST['expires_at'] ) ? GMCK_Settings::local_to_timestamp( sanitize_text_field( wp_unslash( $_POST['expires_at'] ) ) ) : null;
		GMCK_DB::save_coupon(
			array(
				'code'           => $code,
				'discount_type'  => $type,
				'discount_value' => $value,
				'max_uses'       => $max,
				'is_active'      => 1,
				'expires_at'     => $exp ? gmdate( 'Y-m-d H:i:s', $exp ) : null,
			)
		);
		self::redirect( 'gmck-coupons', 'coupon_saved' );
	}

	public static function handle_coupon_toggle() {
		self::guard();
		check_admin_referer( 'gmck_coupon_toggle' );
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		foreach ( GMCK_DB::list_coupons() as $c ) {
			if ( (int) $c['id'] === $id ) {
				GMCK_DB::set_coupon_active( $id, ! (int) $c['is_active'] );
			}
		}
		self::redirect( 'gmck-coupons', 'coupon_saved' );
	}

	public static function handle_coupon_delete() {
		self::guard();
		check_admin_referer( 'gmck_coupon_delete' );
		GMCK_DB::delete_coupon( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
		self::redirect( 'gmck-coupons', 'coupon_deleted' );
	}

	// ─── Configurações ────────────────────────────────────────────────

	public static function page_settings() {
		self::header( 'Configurações do checkout' );
		$s = GMCK_Settings::all();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'gmck_save_settings' );
		echo '<input type="hidden" name="action" value="gmck_save_settings">';

		self::section( 'Evento' );
		self::text( 'event_name', 'Nome do evento', $s['event_name'], 'Aparece na fatura do Asaas e nos e-mails.' );
		self::text( 'ticket_label', 'Nome do ingresso', $s['ticket_label'] );
		self::text( 'event_location', 'Local', $s['event_location'] );
		self::text( 'event_date_label', 'Data (texto)', $s['event_date_label'], 'Ex.: 20 de janeiro de 2027 · 8h às 12h' );
		self::dt( 'event_start', 'Início (para agenda)', $s['event_start'] );
		self::dt( 'event_end', 'Fim (para agenda)', $s['event_end'] );
		echo '</table>';

		self::section( 'Vendas' );
		self::check( 'sales_open', 'Vendas abertas', $s['sales_open'] );
		self::text( 'price', 'Preço do ingresso (R$)', number_format( $s['price_cents'] / 100, 2, ',', '' ), 'Valor cobrado pelo servidor. A LP mostra o valor que vier daqui.' );
		self::number( 'capacity', 'Capacidade total', $s['capacity'], '0 = sem limite. Conta ingressos pagos.' );
		self::number( 'max_per_order', 'Máximo de ingressos por pedido', $s['max_per_order'] );
		self::number( 'max_installments', 'Parcelas sem juros no cartão (máx.)', $s['max_installments'], 'Cada parcela precisa ter ao menos R$ 5,00.' );
		self::dt( 'sales_end', 'Encerrar vendas em', $s['sales_end'] );
		self::text( 'order_prefix', 'Prefixo do pedido', $s['order_prefix'], 'Ex.: BLD27 → BLD27-7KQ2M9XA' );
		echo '</table>';

		self::section( 'Asaas' );
		$src = GMCK_Settings::api_key_source();
		echo '<tr><th>Chave da API</th><td>';
		if ( 'wp-config.php' === $src || 'variável de ambiente' === $src ) {
			echo '<p>Definida via <strong>' . esc_html( $src ) . '</strong> (recomendado).</p>';
		} else {
			echo '<input type="password" name="asaas_api_key" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr( $s['asaas_api_key'] ? 'Chave salva · deixe em branco para manter' : '$aact_...' ) . '">';
			echo '<p class="description">Recomendado: <code>define( \'GMCK_ASAAS_API_KEY\', \'$aact_...\' );</code> no wp-config.php, <strong>com aspas simples</strong>.</p>';
		}
		echo '</td></tr>';
		echo '<tr><th>Ambiente</th><td><select name="asaas_env"><option value="sandbox"' . selected( $s['asaas_env'], 'sandbox', false ) . '>Sandbox (testes)</option><option value="production"' . selected( $s['asaas_env'], 'production', false ) . '>Produção</option></select><p class="description">Detectado automaticamente pelo prefixo da chave quando possível. Atual: <strong>' . esc_html( 'production' === GMCK_Settings::asaas_env() ? 'Produção' : 'Sandbox' ) . '</strong></p></td></tr>';
		if ( ! GMCK_Settings::webhook_token_in_config() ) {
			self::text( 'webhook_token', 'Token do webhook', $s['webhook_token'], 'Mesmo valor no campo "Token de autenticação" do webhook no Asaas.' );
		}
		echo '</table>';

		self::section( 'Página de retorno' );
		self::text( 'lp_url', 'URL da LP', $s['lp_url'], 'Ex.: https://www.gomesdematos.com.br/blindar-2027/. Também precisa estar no domínio cadastrado no Asaas (Minha conta → Informações).' );
		self::textarea( 'extra_hosts', 'Domínios extras autorizados', $s['extra_hosts'], 'Um por linha, só se a LP rodar em outro domínio.' );
		echo '</table>';

		self::section( 'E-mails' );
		self::text( 'notify_emails', 'E-mails do comercial', $s['notify_emails'], 'Separados por vírgula. Recebem novo lead e nova venda.' );
		self::text( 'from_name', 'Nome do remetente', $s['from_name'] );
		self::text( 'reply_to', 'Responder para', $s['reply_to'] );
		self::check( 'notify_new_lead', 'Avisar o comercial a cada novo lead', $s['notify_new_lead'] );
		self::check( 'notify_sale', 'Avisar o comercial a cada venda', $s['notify_sale'] );
		self::check( 'recovery_enabled', 'Recuperação automática (lead e pagamento pendente)', $s['recovery_enabled'] );
		self::number( 'lead_recovery_hours', 'Lead: enviar após (horas)', $s['lead_recovery_hours'] );
		self::number( 'order_reminder_hours', 'Pagamento pendente: lembrar após (horas)', $s['order_reminder_hours'] );
		echo '</table>';

		self::section( 'Manutenção' );
		self::check( 'delete_data_on_uninstall', 'Apagar pedidos, leads e cupons ao excluir o plugin', $s['delete_data_on_uninstall'] );
		echo '</table>';

		submit_button( 'Salvar configurações' );
		echo '</form>';
		self::footer();
	}

	public static function handle_save_settings() {
		self::guard();
		check_admin_referer( 'gmck_save_settings' );
		$p   = wp_unslash( $_POST );
		$new = array();
		foreach ( array( 'event_name', 'ticket_label', 'event_location', 'event_date_label', 'order_prefix', 'from_name', 'notify_emails' ) as $k ) {
			$new[ $k ] = isset( $p[ $k ] ) ? sanitize_text_field( $p[ $k ] ) : '';
		}
		$new['order_prefix'] = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $new['order_prefix'] ) );
		$new['order_prefix'] = '' !== $new['order_prefix'] ? substr( $new['order_prefix'], 0, 12 ) : 'BLD27';
		foreach ( array( 'event_start', 'event_end', 'sales_end' ) as $k ) {
			$new[ $k ] = isset( $p[ $k ] ) && GMCK_Settings::local_to_timestamp( $p[ $k ] ) ? sanitize_text_field( $p[ $k ] ) : '';
		}
		foreach ( array( 'sales_open', 'notify_new_lead', 'notify_sale', 'recovery_enabled', 'delete_data_on_uninstall' ) as $k ) {
			$new[ $k ] = empty( $p[ $k ] ) ? 0 : 1;
		}
		$new['price_cents']          = max( 0, self::money_to_cents( isset( $p['price'] ) ? $p['price'] : '0' ) );
		$new['capacity']             = max( 0, (int) ( isset( $p['capacity'] ) ? $p['capacity'] : 0 ) );
		$new['max_per_order']        = max( 1, min( 100, (int) ( isset( $p['max_per_order'] ) ? $p['max_per_order'] : 20 ) ) );
		$new['max_installments']     = max( 1, min( 12, (int) ( isset( $p['max_installments'] ) ? $p['max_installments'] : 3 ) ) );
		$new['lead_recovery_hours']  = max( 1, (int) ( isset( $p['lead_recovery_hours'] ) ? $p['lead_recovery_hours'] : 2 ) );
		$new['order_reminder_hours'] = max( 1, (int) ( isset( $p['order_reminder_hours'] ) ? $p['order_reminder_hours'] : 24 ) );
		$new['asaas_env']            = ( isset( $p['asaas_env'] ) && 'production' === $p['asaas_env'] ) ? 'production' : 'sandbox';
		$new['reply_to']             = isset( $p['reply_to'] ) ? sanitize_email( $p['reply_to'] ) : '';
		$new['lp_url']               = isset( $p['lp_url'] ) ? esc_url_raw( trim( $p['lp_url'] ), array( 'https', 'http' ) ) : '';
		$new['extra_hosts']          = isset( $p['extra_hosts'] ) ? sanitize_textarea_field( $p['extra_hosts'] ) : '';
		if ( ! empty( $p['asaas_api_key'] ) ) {
			$new['asaas_api_key'] = trim( sanitize_text_field( $p['asaas_api_key'] ) );
		}
		if ( isset( $p['webhook_token'] ) && ! GMCK_Settings::webhook_token_in_config() ) {
			$token                = preg_replace( '/[^A-Za-z0-9_-]/', '', $p['webhook_token'] );
			$new['webhook_token'] = strlen( $token ) >= 20 ? $token : GMCK_Settings::get( 'webhook_token' );
		}
		GMCK_Settings::update( $new );
		self::redirect( 'gmck-settings', 'saved' );
	}

	public static function handle_test_asaas() {
		self::guard();
		check_admin_referer( 'gmck_test_asaas' );
		$r = GMCK_Asaas::ping();
		self::redirect( 'gmck', is_wp_error( $r ) ? 'asaas_fail' : 'asaas_ok', is_wp_error( $r ) ? array( 'gmck_detail' => $r->get_error_message() ) : array() );
	}

	public static function handle_run_cron() {
		self::guard();
		check_admin_referer( 'gmck_run_cron' );
		$r = GMCK_Cron::run();
		$d = ! empty( $r['skipped'] ) ? '(desligada em Configurações)' : sprintf( '%d e-mail(s) de lead, %d lembrete(s) de pagamento.', $r['leads'], $r['orders'] );
		self::redirect( 'gmck', 'cron_ok', array( 'gmck_detail' => $d ) );
	}

	// ─── Campos ───────────────────────────────────────────────────────

	private static function section( $title ) {
		echo '<h2>' . esc_html( $title ) . '</h2><table class="form-table" role="presentation">';
	}

	private static function text( $name, $label, $value, $desc = '' ) {
		echo '<tr><th><label for="gmck-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input id="gmck-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="regular-text">' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	private static function textarea( $name, $label, $value, $desc = '' ) {
		echo '<tr><th><label for="gmck-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><textarea id="gmck-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="3" class="regular-text">' . esc_textarea( (string) $value ) . '</textarea>' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	private static function number( $name, $label, $value, $desc = '' ) {
		echo '<tr><th><label for="gmck-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" min="0" id="gmck-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="small-text">' . ( $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>';
	}

	private static function dt( $name, $label, $value ) {
		echo '<tr><th><label for="gmck-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="datetime-local" id="gmck-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"> <span class="description">horário de Brasília</span></td></tr>';
	}

	private static function check( $name, $label, $value ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( (int) $value, 1, false ) . '> Sim</label></td></tr>';
	}

	private static function pagination( $total, $per, $paged ) {
		$pages = (int) ceil( $total / $per );
		if ( $pages <= 1 ) {
			return;
		}
		echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput
			array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			)
		) . '</div></div>';
	}

	private static function money_to_cents( $raw ) {
		$raw = trim( (string) $raw );
		$raw = preg_replace( '/[^\d,.]/', '', $raw );
		if ( false !== strpos( $raw, ',' ) ) {
			$raw = str_replace( '.', '', $raw );
			$raw = str_replace( ',', '.', $raw );
		}
		return (int) round( (float) $raw * 100 );
	}
}
