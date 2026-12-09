<?php
/**
 * Testes das regras puras do checkout. Rodar: php wordpress/tests/test-rules.php
 */

define( 'GMCK_TESTING', true );
require __DIR__ . '/../gm-checkout-blindar/includes/class-gmck-rules.php';

$fails = 0;
$count = 0;
function check( $label, $actual, $expected ) {
	global $fails, $count;
	$count++;
	if ( $actual !== $expected ) {
		$fails++;
		echo "FALHOU: {$label}\n  esperado: " . var_export( $expected, true ) . "\n  obtido:   " . var_export( $actual, true ) . "\n";
	}
}

// CPF (mesmos casos do server/cpf.test.ts do Fórum)
check( 'CPF válido formatado', GMCK_Rules::is_valid_cpf( '529.982.247-25' ), true );
check( 'CPF válido só dígitos', GMCK_Rules::is_valid_cpf( '52998224725' ), true );
check( 'CPF dígito errado', GMCK_Rules::is_valid_cpf( '529.982.247-24' ), false );
check( 'CPF repetido', GMCK_Rules::is_valid_cpf( '111.111.111-11' ), false );
check( 'CPF curto', GMCK_Rules::is_valid_cpf( '5299822472' ), false );
check( 'CPF longo', GMCK_Rules::is_valid_cpf( '529982247251' ), false );
check( 'CPF com resto 10 → 0', GMCK_Rules::is_valid_cpf( '111.444.777-35' ), true );
check( 'Formata CPF', GMCK_Rules::format_cpf( '52998224725' ), '529.982.247-25' );
check( 'Formata CPF parcial', GMCK_Rules::format_cpf( '5299' ), '529.9' );
check( 'Mascara CPF', GMCK_Rules::mask_cpf( '529.982.247-25' ), '***.982.247-**' );

// Telefone
check( 'Celular com DDD', GMCK_Rules::is_valid_phone( '(86) 99999-0000' ), true );
check( 'Fixo com DDD', GMCK_Rules::is_valid_phone( '(86) 3222-0000' ), true );
check( 'Com +55', GMCK_Rules::is_valid_phone( '+55 86 99999-0000' ), true );
check( 'Sem DDD', GMCK_Rules::is_valid_phone( '99999-0000' ), false );
check( 'DDD 0', GMCK_Rules::is_valid_phone( '(06) 99999-0000' ), false );

// Cupom: um único código
check( 'Cupom simples', GMCK_Rules::is_single_coupon_code( 'blindar10' ), true );
check( 'Cupom com hífen', GMCK_Rules::is_single_coupon_code( 'VIP-TERESINA' ), true );
check( 'Dois cupons com vírgula', GMCK_Rules::is_single_coupon_code( 'A,B' ), false );
check( 'Dois cupons com espaço', GMCK_Rules::is_single_coupon_code( 'A B' ), false );
check( 'Cupom vazio', GMCK_Rules::is_single_coupon_code( '  ' ), false );

// Cotação
$q = GMCK_Rules::quote( 19700, 1 );
check( '1 ingresso sem cupom', array( $q['subtotal_cents'], $q['discount_cents'], $q['total_cents'] ), array( 19700, 0, 19700 ) );
$q = GMCK_Rules::quote( 19700, 3, array( 'discount_type' => 'percentage', 'discount_value' => 10 ) );
check( '3 ingressos 10%', array( $q['unit_discount_cents'], $q['discount_cents'], $q['total_cents'] ), array( 1970, 5910, 53190 ) );
$q = GMCK_Rules::quote( 19700, 2, array( 'discount_type' => 'fixed', 'discount_value' => 5000 ) );
check( '2 ingressos R$50 fixo', $q['total_cents'], 29400 );
$q = GMCK_Rules::quote( 19700, 2, array( 'discount_type' => 'fixed', 'discount_value' => 50000 ) );
check( 'Fixo maior que o preço vira cortesia', array( $q['total_cents'], $q['is_free'] ), array( 0, true ) );
$q = GMCK_Rules::quote( 19700, 1, array( 'discount_type' => 'percentage', 'discount_value' => 100 ) );
check( '100% = cortesia', array( $q['total_cents'], $q['is_free'] ), array( 0, true ) );
$q = GMCK_Rules::quote( 19700, 1, array( 'discount_type' => 'percentage', 'discount_value' => 99 ) );
check( 'Abaixo de R$5 sobe para o mínimo do Asaas', array( $q['total_cents'], $q['min_applied'], $q['discount_cents'] ), array( 500, true, 19200 ) );

// Parcelas sem juros
$o = GMCK_Rules::installment_options( 19700, 3 );
check( '3 opções para R$197', count( $o ), 3 );
check( '3x de R$65,67', $o[2]['installment_cents'], 6567 );
check( 'Sem juros: total igual', $o[2]['total_cents'], 19700 );
check( 'Parcela mínima R$5 limita', GMCK_Rules::max_installments_for( 1200, 3 ), 2 );
check( 'R$5 só à vista', GMCK_Rules::max_installments_for( 500, 3 ), 1 );

// Códigos
$c = GMCK_Rules::generate_code( 'BLD27', 8 );
check( 'Formato do código', (bool) preg_match( '/^BLD27-[A-Z2-9]{8}$/', $c ), true );
check( 'Código validado', GMCK_Rules::is_valid_order_code( $c ), true );
check( 'Código inválido', GMCK_Rules::is_valid_order_code( "BLD27-ab'; DROP" ), false );
check( 'Token', GMCK_Rules::is_valid_token( GMCK_Rules::generate_token() ), true );

// Texto e CSV
check( 'Remove tags', GMCK_Rules::clean_text( '<b>João</b>  da   Silva' ), 'João da Silva' );
check( 'Limite de tamanho', GMCK_Rules::clean_text( str_repeat( 'á', 300 ), 10 ), str_repeat( 'á', 10 ) );
check( 'CSV seguro', GMCK_Rules::csv_safe( '=HYPERLINK("x")' ), "'=HYPERLINK(\"x\")" );
check( 'Formata BRL', GMCK_Rules::format_brl( 123456 ), 'R$ 1.234,56' );
check( 'Mascara e-mail', GMCK_Rules::mask_email( 'Joao@Empresa.com.br' ), 'jo***@empresa.com.br' );

echo $fails ? "\n{$fails} de {$count} testes falharam.\n" : "OK: {$count} testes passaram.\n";
exit( $fails ? 1 : 0 );
