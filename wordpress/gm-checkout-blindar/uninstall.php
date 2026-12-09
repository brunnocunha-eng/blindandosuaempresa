<?php
/**
 * Remoção do plugin. Por segurança, só apaga pedidos, leads e cupons se a opção
 * "Apagar pedidos, leads e cupons ao excluir o plugin" estiver marcada.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$gmck_settings = get_option( 'gmck_settings', array() );
wp_clear_scheduled_hook( 'gmck_hourly_recovery' );

if ( is_array( $gmck_settings ) && ! empty( $gmck_settings['delete_data_on_uninstall'] ) ) {
	global $wpdb;
	foreach ( array( 'orders', 'tickets', 'coupons', 'leads', 'log' ) as $gmck_table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'gmck_' . $gmck_table ); // phpcs:ignore
	}
	delete_option( 'gmck_settings' );
	delete_option( 'gmck_db_version' );
}
