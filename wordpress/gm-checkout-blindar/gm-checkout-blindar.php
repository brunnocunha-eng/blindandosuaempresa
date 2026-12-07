<?php
/**
 * Plugin Name:       GM Checkout · Como Blindar sua Empresa em 2027
 * Description:       Checkout da LP "Como Blindar sua Empresa em 2027": cobrança no Asaas (cartão em até 3x sem juros e PIX), cupons, captura de leads, webhook, e-mails e painel de pedidos. Mesmo modelo do checkout do Fórum Novo Mercado.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Gomes de Matos Consultoria
 * License:           Proprietary
 * Text Domain:       gm-checkout-blindar
 */

defined( 'ABSPATH' ) || exit;

define( 'GMCK_VERSION', '1.0.0' );
define( 'GMCK_FILE', __FILE__ );
define( 'GMCK_DIR', plugin_dir_path( __FILE__ ) );

require_once GMCK_DIR . 'includes/class-gmck-rules.php';
require_once GMCK_DIR . 'includes/class-gmck-settings.php';
require_once GMCK_DIR . 'includes/class-gmck-db.php';
require_once GMCK_DIR . 'includes/class-gmck-asaas.php';
require_once GMCK_DIR . 'includes/class-gmck-emails.php';
require_once GMCK_DIR . 'includes/class-gmck-service.php';
require_once GMCK_DIR . 'includes/class-gmck-rest.php';
require_once GMCK_DIR . 'includes/class-gmck-cron.php';
require_once GMCK_DIR . 'includes/class-gmck-admin.php';

register_activation_hook(
	__FILE__,
	function () {
		GMCK_DB::install();
		GMCK_Settings::ensure_webhook_token();
		GMCK_Cron::schedule();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		GMCK_Cron::unschedule();
	}
);

add_action(
	'plugins_loaded',
	function () {
		GMCK_DB::maybe_upgrade();
	}
);

add_action( 'rest_api_init', array( 'GMCK_REST', 'register' ) );
add_action( GMCK_Cron::HOOK, array( 'GMCK_Cron', 'run' ) );

if ( is_admin() ) {
	GMCK_Admin::init();
	add_filter(
		'plugin_action_links_' . plugin_basename( __FILE__ ),
		function ( $links ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=gmck-settings' ) ) . '">Configurações</a>' );
			return $links;
		}
	);
}
