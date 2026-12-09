<?php
/**
 * Banco de dados do checkout: pedidos, ingressos, cupons, leads e log de auditoria.
 * Estrutura equivalente às tabelas orders, tickets, coupons, checkout_leads e audit_logs do Fórum.
 * Datas gravadas em UTC.
 */

defined( 'ABSPATH' ) || exit;

final class GMCK_DB {

	const VERSION = '1.0.0';

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'gmck_' . $name;
	}

	public static function now() {
		return current_time( 'mysql', true );
	}

	// ─── Instalação ───────────────────────────────────────────────────

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$orders  = self::table( 'orders' );
		$tickets = self::table( 'tickets' );
		$coupons = self::table( 'coupons' );
		$leads   = self::table( 'leads' );
		$log     = self::table( 'log' );

		dbDelta(
			"CREATE TABLE {$orders} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_code varchar(32) NOT NULL,
  access_token char(32) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  buyer_name varchar(255) NOT NULL,
  buyer_email varchar(320) NOT NULL,
  buyer_cpf varchar(14) NOT NULL,
  buyer_phone varchar(20) NOT NULL,
  buyer_company varchar(255) DEFAULT NULL,
  buyer_role varchar(255) DEFAULT NULL,
  buyer_revenue varchar(100) DEFAULT NULL,
  quantity int(11) NOT NULL DEFAULT 1,
  unit_price_cents int(11) NOT NULL DEFAULT 0,
  discount_cents int(11) NOT NULL DEFAULT 0,
  total_cents int(11) NOT NULL DEFAULT 0,
  coupon_code varchar(50) DEFAULT NULL,
  payment_method varchar(20) NOT NULL DEFAULT 'CREDIT_CARD',
  installments int(11) NOT NULL DEFAULT 1,
  asaas_customer_id varchar(64) DEFAULT NULL,
  asaas_payment_id varchar(64) DEFAULT NULL,
  asaas_installment_id varchar(64) DEFAULT NULL,
  invoice_url varchar(512) DEFAULT NULL,
  billing_type varchar(30) DEFAULT NULL,
  utm_source varchar(100) DEFAULT NULL,
  utm_medium varchar(100) DEFAULT NULL,
  utm_campaign varchar(100) DEFAULT NULL,
  ip_address varchar(45) DEFAULT NULL,
  invoice_viewed_at datetime DEFAULT NULL,
  reminder_sent_at datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_code (order_code),
  KEY buyer_email (buyer_email(191)),
  KEY status (status),
  KEY asaas_payment_id (asaas_payment_id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$tickets} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  ticket_code varchar(64) NOT NULL,
  attendee_name varchar(255) NOT NULL,
  attendee_email varchar(320) NOT NULL,
  attendee_cpf varchar(14) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ticket_code (ticket_code),
  KEY order_id (order_id),
  KEY status (status)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$coupons} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(50) NOT NULL,
  discount_type varchar(20) NOT NULL DEFAULT 'percentage',
  discount_value int(11) NOT NULL DEFAULT 0,
  max_uses int(11) DEFAULT NULL,
  current_uses int(11) NOT NULL DEFAULT 0,
  is_active tinyint(1) NOT NULL DEFAULT 1,
  expires_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$leads} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(320) NOT NULL,
  name varchar(255) DEFAULT NULL,
  phone varchar(20) DEFAULT NULL,
  company varchar(255) DEFAULT NULL,
  role varchar(255) DEFAULT NULL,
  revenue varchar(100) DEFAULT NULL,
  quantity int(11) DEFAULT NULL,
  payment_method varchar(30) DEFAULT NULL,
  coupon_code varchar(50) DEFAULT NULL,
  converted tinyint(1) NOT NULL DEFAULT 0,
  order_code varchar(32) DEFAULT NULL,
  utm_source varchar(100) DEFAULT NULL,
  utm_medium varchar(100) DEFAULT NULL,
  utm_campaign varchar(100) DEFAULT NULL,
  ip_address varchar(45) DEFAULT NULL,
  recovery_sent_at datetime DEFAULT NULL,
  last_activity_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY email (email(191)),
  KEY converted (converted)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  action varchar(100) NOT NULL,
  entity_type varchar(50) NOT NULL,
  entity_id bigint(20) unsigned DEFAULT NULL,
  performed_by varchar(255) DEFAULT NULL,
  details longtext,
  ip_address varchar(45) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY entity (entity_type,entity_id)
) {$charset};"
		);

		update_option( 'gmck_db_version', self::VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'gmck_db_version' ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function drop_all() {
		global $wpdb;
		foreach ( array( 'orders', 'tickets', 'coupons', 'leads', 'log' ) as $t ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( 'gmck_db_version' );
	}

	// ─── Pedidos ──────────────────────────────────────────────────────

	public static function insert_order( array $data ) {
		global $wpdb;
		$now                = self::now();
		$data['created_at'] = $now;
		$data['updated_at'] = $now;
		$ok                 = $wpdb->insert( self::table( 'orders' ), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function update_order( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::now();
		return false !== $wpdb->update( self::table( 'orders' ), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Transição atômica de status. Retorna true só para quem efetivamente mudou o status:
	 * evita emitir ingressos em dobro quando webhook e consulta ao Asaas chegam juntos.
	 */
	public static function transition_order( $id, $from, $to, array $extra = array() ) {
		global $wpdb;
		$table = self::table( 'orders' );
		$sets  = array( 'status = %s', 'updated_at = %s' );
		$args  = array( $to, self::now() );
		foreach ( $extra as $col => $val ) {
			if ( ! preg_match( '/^[a-z_]+$/', $col ) ) {
				continue;
			}
			$sets[] = "{$col} = %s";
			$args[] = $val;
		}
		$from_list = (array) $from;
		$in        = implode( ',', array_fill( 0, count( $from_list ), '%s' ) );
		$args[]    = (int) $id;
		$args      = array_merge( $args, $from_list );
		$sql       = "UPDATE {$table} SET " . implode( ', ', $sets ) . " WHERE id = %d AND status IN ({$in})";
		$affected  = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return 1 === (int) $affected;
	}

	public static function get_order( $id ) {
		global $wpdb;
		$table = self::table( 'orders' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore
	}

	public static function get_order_by_code( $code ) {
		global $wpdb;
		$table = self::table( 'orders' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_code = %s", $code ), ARRAY_A ); // phpcs:ignore
	}

	public static function get_order_by_payment_id( $payment_id ) {
		global $wpdb;
		$table = self::table( 'orders' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE asaas_payment_id = %s", $payment_id ), ARRAY_A ); // phpcs:ignore
	}

	/**
	 * Pedido pendente idêntico criado há pouco (duplo clique, voltar e reenviar).
	 * Reaproveita a mesma cobrança em vez de gerar outra no Asaas.
	 */
	public static function find_reusable_pending_order( $email, $cpf, $quantity, $method, $installments, $coupon, $total, $minutes = 30 ) {
		global $wpdb;
		$table = self::table( 'orders' );
		$since = gmdate( 'Y-m-d H:i:s', time() - $minutes * 60 );
		return $wpdb->get_row( // phpcs:ignore
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'pending' AND buyer_email = %s AND buyer_cpf = %s AND quantity = %d
				 AND payment_method = %s AND installments = %d AND COALESCE(coupon_code,'') = %s AND total_cents = %d
				 AND invoice_url IS NOT NULL AND created_at >= %s ORDER BY id DESC LIMIT 1",
				$email,
				$cpf,
				$quantity,
				$method,
				$installments,
				(string) $coupon,
				$total,
				$since
			),
			ARRAY_A
		);
	}

	/** Pedidos com filtros para o painel. */
	public static function list_orders( $args = array() ) {
		global $wpdb;
		$table  = self::table( 'orders' );
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(order_code LIKE %s OR buyer_email LIKE %s OR buyer_name LIKE %s OR buyer_company LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like ) );
		}
		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$w      = implode( ' AND ', $where );
		$total  = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$w}", $params ) : "SELECT COUNT(*) FROM {$table} WHERE {$w}" ); // phpcs:ignore
		$sql    = "SELECT * FROM {$table} WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $limit, $offset ) ) ), ARRAY_A ); // phpcs:ignore
		return array( 'rows' => $rows ? $rows : array(), 'total' => $total );
	}

	public static function pending_orders_for_reminder( $hours ) {
		global $wpdb;
		$table  = self::table( 'orders' );
		$before = gmdate( 'Y-m-d H:i:s', time() - (int) $hours * 3600 );
		$after  = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		return $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'pending' AND reminder_sent_at IS NULL AND invoice_url IS NOT NULL
				 AND created_at <= %s AND created_at >= %s ORDER BY id ASC LIMIT 50",
				$before,
				$after
			),
			ARRAY_A
		);
	}

	public static function has_paid_order( $email ) {
		global $wpdb;
		$table = self::table( 'orders' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE buyer_email = %s AND status = 'paid' LIMIT 1", $email ) ); // phpcs:ignore
	}

	public static function order_stats() {
		global $wpdb;
		$orders  = self::table( 'orders' );
		$tickets = self::table( 'tickets' );
		$leads   = self::table( 'leads' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'tickets_active'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tickets} WHERE status = 'active'" ),
			'orders_paid'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders} WHERE status = 'paid'" ),
			'orders_pending'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders} WHERE status = 'pending'" ),
			'revenue_cents'    => (int) $wpdb->get_var( "SELECT COALESCE(SUM(total_cents),0) FROM {$orders} WHERE status = 'paid'" ),
			'leads_total'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$leads}" ),
			'leads_open'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$leads} WHERE converted = 0" ),
		);
		// phpcs:enable
	}

	// ─── Ingressos ────────────────────────────────────────────────────

	public static function count_active_tickets() {
		global $wpdb;
		$table = self::table( 'tickets' );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'active'" ); // phpcs:ignore
	}

	public static function create_tickets_for_order( array $order, $prefix ) {
		global $wpdb;
		$table   = self::table( 'tickets' );
		$created = array();
		$qty     = max( 1, (int) $order['quantity'] );
		for ( $i = 0; $i < $qty; $i++ ) {
			for ( $attempt = 0; $attempt < 5; $attempt++ ) {
				$code = GMCK_Rules::generate_code( 'TKT', 10 );
				$ok   = $wpdb->insert(
					$table,
					array(
						'order_id'       => (int) $order['id'],
						'ticket_code'    => $code,
						'attendee_name'  => $order['buyer_name'],
						'attendee_email' => $order['buyer_email'],
						'attendee_cpf'   => $order['buyer_cpf'],
						'status'         => 'active',
						'created_at'     => self::now(),
					)
				);
				if ( $ok ) {
					$created[] = array(
						'ticket_code'   => $code,
						'attendee_name' => $order['buyer_name'],
					);
					break;
				}
			}
		}
		return $created;
	}

	public static function get_tickets_by_order( $order_id ) {
		global $wpdb;
		$table = self::table( 'tickets' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id ASC", $order_id ), ARRAY_A ); // phpcs:ignore
		return $rows ? $rows : array();
	}

	public static function cancel_tickets_by_order( $order_id ) {
		global $wpdb;
		return $wpdb->update( self::table( 'tickets' ), array( 'status' => 'cancelled' ), array( 'order_id' => (int) $order_id ) );
	}

	// ─── Cupons ───────────────────────────────────────────────────────

	public static function get_coupon( $code ) {
		global $wpdb;
		$table = self::table( 'coupons' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code = %s", GMCK_Rules::normalize_coupon_code( $code ) ), ARRAY_A ); // phpcs:ignore
	}

	public static function list_coupons() {
		global $wpdb;
		$table = self::table( 'coupons' );
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A ); // phpcs:ignore
		return $rows ? $rows : array();
	}

	public static function save_coupon( array $data ) {
		global $wpdb;
		$table              = self::table( 'coupons' );
		$data['updated_at'] = self::now();
		$existing           = self::get_coupon( $data['code'] );
		if ( $existing ) {
			return false !== $wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) );
		}
		$data['created_at'] = self::now();
		return (bool) $wpdb->insert( $table, $data );
	}

	public static function set_coupon_active( $id, $active ) {
		global $wpdb;
		return $wpdb->update(
			self::table( 'coupons' ),
			array(
				'is_active'  => $active ? 1 : 0,
				'updated_at' => self::now(),
			),
			array( 'id' => (int) $id )
		);
	}

	public static function delete_coupon( $id ) {
		global $wpdb;
		return $wpdb->delete( self::table( 'coupons' ), array( 'id' => (int) $id ) );
	}

	/** Incrementa o uso respeitando o limite (atômico). */
	public static function increment_coupon_use( $code ) {
		global $wpdb;
		$table = self::table( 'coupons' );
		return $wpdb->query( // phpcs:ignore
			$wpdb->prepare(
				"UPDATE {$table} SET current_uses = current_uses + 1, updated_at = %s WHERE code = %s",
				self::now(),
				GMCK_Rules::normalize_coupon_code( $code )
			)
		);
	}

	// ─── Leads ────────────────────────────────────────────────────────

	/**
	 * Cria ou atualiza o lead não convertido do e-mail (mesma regra do upsertCheckoutLead do Fórum).
	 *
	 * @return array{created:bool,id:int}
	 */
	public static function upsert_lead( array $data ) {
		global $wpdb;
		$table    = self::table( 'leads' );
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s AND converted = 0 ORDER BY id DESC LIMIT 1", $data['email'] ), ARRAY_A ); // phpcs:ignore
		$now      = self::now();
		if ( $existing ) {
			$update = array( 'last_activity_at' => $now );
			foreach ( array( 'name', 'phone', 'company', 'role', 'revenue', 'quantity', 'payment_method', 'coupon_code' ) as $k ) {
				if ( isset( $data[ $k ] ) && '' !== $data[ $k ] && null !== $data[ $k ] ) {
					$update[ $k ] = $data[ $k ];
				}
			}
			$wpdb->update( $table, $update, array( 'id' => (int) $existing['id'] ) );
			return array(
				'created' => false,
				'id'      => (int) $existing['id'],
			);
		}
		$data['last_activity_at'] = $now;
		$data['created_at']       = $now;
		$data['converted']        = 0;
		$wpdb->insert( $table, $data );
		return array(
			'created' => true,
			'id'      => (int) $wpdb->insert_id,
		);
	}

	public static function mark_lead_converted( $email, $order_code ) {
		global $wpdb;
		return $wpdb->update(
			self::table( 'leads' ),
			array(
				'converted'  => 1,
				'order_code' => $order_code,
			),
			array(
				'email'     => $email,
				'converted' => 0,
			)
		);
	}

	public static function list_leads( $args = array() ) {
		global $wpdb;
		$table  = self::table( 'leads' );
		$where  = array( '1=1' );
		$params = array();
		if ( isset( $args['converted'] ) && '' !== $args['converted'] ) {
			$where[]  = 'converted = %d';
			$params[] = (int) $args['converted'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = '(email LIKE %s OR name LIKE %s OR company LIKE %s)';
			$params  = array_merge( $params, array( $like, $like, $like ) );
		}
		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$w      = implode( ' AND ', $where );
		$total  = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$w}", $params ) : "SELECT COUNT(*) FROM {$table} WHERE {$w}" ); // phpcs:ignore
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $limit, $offset ) ) ), ARRAY_A ); // phpcs:ignore
		return array( 'rows' => $rows ? $rows : array(), 'total' => $total );
	}

	public static function leads_for_recovery( $hours ) {
		global $wpdb;
		$table  = self::table( 'leads' );
		$before = gmdate( 'Y-m-d H:i:s', time() - (int) $hours * 3600 );
		$after  = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		return $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE converted = 0 AND recovery_sent_at IS NULL
				 AND last_activity_at <= %s AND last_activity_at >= %s ORDER BY id ASC LIMIT 50",
				$before,
				$after
			),
			ARRAY_A
		);
	}

	public static function mark_lead_recovery_sent( $id ) {
		global $wpdb;
		return $wpdb->update( self::table( 'leads' ), array( 'recovery_sent_at' => self::now() ), array( 'id' => (int) $id ) );
	}

	// ─── Log ──────────────────────────────────────────────────────────

	public static function log( $action, $entity_type, $entity_id, $performed_by, array $details = array(), $ip = null ) {
		global $wpdb;
		$wpdb->insert(
			self::table( 'log' ),
			array(
				'action'       => substr( (string) $action, 0, 100 ),
				'entity_type'  => substr( (string) $entity_type, 0, 50 ),
				'entity_id'    => $entity_id ? (int) $entity_id : null,
				'performed_by' => $performed_by ? substr( (string) $performed_by, 0, 255 ) : null,
				'details'      => wp_json_encode( $details ),
				'ip_address'   => $ip ? substr( (string) $ip, 0, 45 ) : null,
				'created_at'   => self::now(),
			)
		);
	}

	public static function get_log_for( $entity_type, $entity_id ) {
		global $wpdb;
		$table = self::table( 'log' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE entity_type = %s AND entity_id = %d ORDER BY id ASC", $entity_type, $entity_id ), ARRAY_A ); // phpcs:ignore
		return $rows ? $rows : array();
	}
}
