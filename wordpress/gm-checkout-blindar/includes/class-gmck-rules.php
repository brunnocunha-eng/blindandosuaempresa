<?php
/**
 * Regras de negócio puras do checkout (sem dependência do WordPress).
 *
 * Espelham as regras do checkout do Fórum Novo Mercado:
 * - CPF validado pelos dígitos verificadores (shared/cpf.ts);
 * - um único cupom por pedido (shared/coupon-policy.ts);
 * - desconto calculado por unidade e multiplicado pela quantidade (server/routers.ts);
 * - valores sempre em centavos no servidor.
 *
 * Diferença deliberada: o parcelamento aqui é SEM juros (até 3x, configurável).
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'GMCK_TESTING' ) ) {
	exit;
}

final class GMCK_Rules {

	/** Valor mínimo de cobrança aceito pelo Asaas, em centavos (R$ 5,00). */
	const MIN_CHARGE_CENTS = 500;

	/** Valor mínimo de cada parcela no cartão, em centavos (R$ 5,00). */
	const MIN_INSTALLMENT_CENTS = 500;

	/** Alfabeto dos códigos de pedido e ingresso (sem 0/O, 1/I/L para evitar confusão). */
	const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	// ─── CPF ──────────────────────────────────────────────────────────

	/** Mantém apenas os dígitos do CPF. */
	public static function normalize_cpf( $cpf ) {
		return preg_replace( '/\D/', '', (string) $cpf );
	}

	/** Formata como 000.000.000-00 (aceita entrada parcial). */
	public static function format_cpf( $cpf ) {
		$d = substr( self::normalize_cpf( $cpf ), 0, 11 );
		if ( strlen( $d ) <= 3 ) {
			return $d;
		}
		if ( strlen( $d ) <= 6 ) {
			return substr( $d, 0, 3 ) . '.' . substr( $d, 3 );
		}
		if ( strlen( $d ) <= 9 ) {
			return substr( $d, 0, 3 ) . '.' . substr( $d, 3, 3 ) . '.' . substr( $d, 6 );
		}
		return substr( $d, 0, 3 ) . '.' . substr( $d, 3, 3 ) . '.' . substr( $d, 6, 3 ) . '-' . substr( $d, 9 );
	}

	/** Valida os dígitos verificadores e rejeita sequências repetidas (111.111.111-11). */
	public static function is_valid_cpf( $cpf ) {
		$c = self::normalize_cpf( $cpf );
		if ( strlen( $c ) !== 11 || preg_match( '/^(\d)\1{10}$/', $c ) ) {
			return false;
		}
		for ( $t = 9; $t < 11; $t++ ) {
			$sum = 0;
			for ( $i = 0; $i < $t; $i++ ) {
				$sum += (int) $c[ $i ] * ( ( $t + 1 ) - $i );
			}
			$digit = ( ( 10 * $sum ) % 11 ) % 10;
			if ( (int) $c[ $t ] !== $digit ) {
				return false;
			}
		}
		return true;
	}

	/** Mascara o CPF para exibição (***.456.789-**). */
	public static function mask_cpf( $cpf ) {
		$d = self::normalize_cpf( $cpf );
		if ( strlen( $d ) !== 11 ) {
			return '';
		}
		return '***.' . substr( $d, 3, 3 ) . '.' . substr( $d, 6, 3 ) . '-**';
	}

	// ─── Telefone ─────────────────────────────────────────────────────

	/** Dígitos do telefone, sem o 55 do país quando houver. */
	public static function normalize_phone( $phone ) {
		$d = preg_replace( '/\D/', '', (string) $phone );
		if ( strlen( $d ) >= 12 && substr( $d, 0, 2 ) === '55' ) {
			$d = substr( $d, 2 );
		}
		return $d;
	}

	/** Celular ou fixo brasileiro com DDD (10 ou 11 dígitos). */
	public static function is_valid_phone( $phone ) {
		$d = self::normalize_phone( $phone );
		return (bool) preg_match( '/^[1-9]{2}\d{8,9}$/', $d );
	}

	// ─── E-mail ───────────────────────────────────────────────────────

	public static function normalize_email( $email ) {
		return strtolower( trim( (string) $email ) );
	}

	/** Mascara o e-mail para exibição pública (jo***@empresa.com.br). */
	public static function mask_email( $email ) {
		$email = self::normalize_email( $email );
		$at    = strpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return '';
		}
		$user = substr( $email, 0, $at );
		$keep = min( 2, strlen( $user ) );
		return substr( $user, 0, $keep ) . '***' . substr( $email, $at );
	}

	// ─── Cupom ────────────────────────────────────────────────────────

	public static function normalize_coupon_code( $code ) {
		return strtoupper( trim( (string) $code ) );
	}

	/** Aceita um único código; rejeita listas ("A,B", "A B", "A+B"). */
	public static function is_single_coupon_code( $code ) {
		$c = self::normalize_coupon_code( $code );
		return '' !== $c && strlen( $c ) <= 50 && (bool) preg_match( '/^[A-Z0-9_-]+$/', $c );
	}

	/**
	 * Desconto por unidade, em centavos.
	 *
	 * @param int    $unit_cents Preço unitário.
	 * @param string $type       'percentage' ou 'fixed'.
	 * @param int    $value      Percentual (0-100) ou valor fixo em centavos.
	 */
	public static function unit_discount_cents( $unit_cents, $type, $value ) {
		$unit_cents = max( 0, (int) $unit_cents );
		$value      = max( 0, (int) $value );
		if ( 'percentage' === $type ) {
			$discount = (int) round( $unit_cents * min( 100, $value ) / 100 );
		} else {
			$discount = $value;
		}
		return min( $unit_cents, max( 0, $discount ) );
	}

	/**
	 * Calcula o pedido. O servidor sempre recalcula: nunca confia no total enviado pelo navegador.
	 *
	 * @param int        $unit_cents Preço unitário.
	 * @param int        $quantity   Quantidade de ingressos.
	 * @param array|null $coupon     ['discount_type' => ..., 'discount_value' => ...] ou null.
	 * @return array{unit_cents:int,quantity:int,subtotal_cents:int,unit_discount_cents:int,discount_cents:int,total_cents:int,min_applied:bool,is_free:bool}
	 */
	public static function quote( $unit_cents, $quantity, $coupon = null ) {
		$unit_cents = max( 0, (int) $unit_cents );
		$quantity   = max( 1, (int) $quantity );
		$unit_disc  = 0;
		if ( is_array( $coupon ) && isset( $coupon['discount_type'], $coupon['discount_value'] ) ) {
			$unit_disc = self::unit_discount_cents( $unit_cents, $coupon['discount_type'], $coupon['discount_value'] );
		}
		$subtotal    = $unit_cents * $quantity;
		$discount    = $unit_disc * $quantity;
		$total       = max( 0, $subtotal - $discount );
		$min_applied = false;
		if ( $total > 0 && $total < self::MIN_CHARGE_CENTS ) {
			$total       = self::MIN_CHARGE_CENTS;
			$min_applied = true;
		}
		return array(
			'unit_cents'          => $unit_cents,
			'quantity'            => $quantity,
			'subtotal_cents'      => $subtotal,
			'unit_discount_cents' => $unit_disc,
			'discount_cents'      => $subtotal - $total > 0 ? $subtotal - $total : 0,
			'total_cents'         => $total,
			'min_applied'         => $min_applied,
			'is_free'             => 0 === $total,
		);
	}

	/**
	 * Parcelas disponíveis, sem juros. Limita para que cada parcela tenha ao menos R$ 5,00.
	 *
	 * @return array<int,array{installments:int,installment_cents:int,total_cents:int}>
	 */
	public static function installment_options( $total_cents, $max_installments ) {
		$total_cents = max( 0, (int) $total_cents );
		$max         = max( 1, min( 12, (int) $max_installments ) );
		$options     = array();
		for ( $n = 1; $n <= $max; $n++ ) {
			if ( $n > 1 && intdiv( $total_cents, $n ) < self::MIN_INSTALLMENT_CENTS ) {
				break;
			}
			$options[] = array(
				'installments'      => $n,
				'installment_cents' => (int) round( $total_cents / $n ),
				'total_cents'       => $total_cents,
			);
		}
		return $options;
	}

	/** Maior número de parcelas permitido para um total. */
	public static function max_installments_for( $total_cents, $max_installments ) {
		$opts = self::installment_options( $total_cents, $max_installments );
		return count( $opts );
	}

	// ─── Códigos ──────────────────────────────────────────────────────

	/** Gera um código aleatório criptograficamente seguro, ex.: BLD27-7KQ2M9XA. */
	public static function generate_code( $prefix, $length = 8 ) {
		$alphabet = self::CODE_ALPHABET;
		$max      = strlen( $alphabet ) - 1;
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, $max ) ];
		}
		$prefix = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $prefix ) );
		return '' === $prefix ? $out : $prefix . '-' . $out;
	}

	/** Token de acesso à página de status do pedido (32 caracteres hexadecimais). */
	public static function generate_token() {
		return bin2hex( random_bytes( 16 ) );
	}

	public static function is_valid_order_code( $code ) {
		return (bool) preg_match( '/^[A-Z0-9]{1,12}-[A-Z0-9]{6,16}$/', (string) $code );
	}

	public static function is_valid_token( $token ) {
		return (bool) preg_match( '/^[a-f0-9]{32}$/', (string) $token );
	}

	// ─── Texto ────────────────────────────────────────────────────────

	/** Texto simples: sem tags, sem quebras de linha, com limite de tamanho. */
	public static function clean_text( $value, $max = 255 ) {
		$value = (string) $value;
		$value = strip_tags( $value );
		$value = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = trim( preg_replace( '/\s+/u', ' ', $value ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max );
		}
		return substr( $value, 0, $max );
	}

	/** Formata centavos como R$ 1.234,56. */
	public static function format_brl( $cents ) {
		return 'R$ ' . number_format( ( (int) $cents ) / 100, 2, ',', '.' );
	}

	/** Neutraliza fórmulas em células de CSV (=, +, -, @, tab, CR). */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
