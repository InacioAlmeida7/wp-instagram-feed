<?php
/**
 * Criptografia simétrica do token de acesso (AES-256-CBC + HMAC-SHA256).
 *
 * @package WP_Instagram_Feed
 */

defined( 'ABSPATH' ) || exit;

class WPIG_Crypto {

	const CIPHER       = 'aes-256-cbc';
	const PREFIX_ENC   = 'wpig1:';
	const PREFIX_PLAIN = 'wpig0:';

	/**
	 * Indica se a extensão OpenSSL com AES-256-CBC está disponível.
	 *
	 * @return bool
	 */
	public static function is_available() {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_cipher_iv_length' ) ) {
			return false;
		}
		$methods = function_exists( 'openssl_get_cipher_methods' ) ? array_map( 'strtolower', openssl_get_cipher_methods() ) : array();
		return in_array( self::CIPHER, $methods, true );
	}

	/**
	 * Criptografa um texto. Sem OpenSSL, retorna o valor apenas codificado (com prefixo próprio).
	 *
	 * @param string $plain Texto puro.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}

		if ( ! self::is_available() ) {
			return self::PREFIX_PLAIN . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		list( $enc_key, $mac_key ) = self::keys();

		$iv_length = openssl_cipher_iv_length( self::CIPHER );
		$iv        = self::random_bytes( $iv_length );
		$cipher    = openssl_encrypt( $plain, self::CIPHER, $enc_key, OPENSSL_RAW_DATA, $iv );

		if ( false === $cipher ) {
			return self::PREFIX_PLAIN . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$mac = hash_hmac( 'sha256', $iv . $cipher, $mac_key, true );

		return self::PREFIX_ENC . base64_encode( $iv . $mac . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Descriptografa um valor gerado por encrypt().
	 *
	 * @param string $data Valor armazenado.
	 * @return string|false Texto puro ou false se inválido/adulterado/chave alterada.
	 */
	public static function decrypt( $data ) {
		$data = (string) $data;
		if ( '' === $data ) {
			return false;
		}

		if ( 0 === strpos( $data, self::PREFIX_PLAIN ) ) {
			$plain = base64_decode( substr( $data, strlen( self::PREFIX_PLAIN ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			return ( false === $plain || '' === $plain ) ? false : $plain;
		}

		if ( 0 !== strpos( $data, self::PREFIX_ENC ) || ! self::is_available() ) {
			return false;
		}

		$raw = base64_decode( substr( $data, strlen( self::PREFIX_ENC ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return false;
		}

		$iv_length = openssl_cipher_iv_length( self::CIPHER );
		if ( strlen( $raw ) <= $iv_length + 32 ) {
			return false;
		}

		$iv     = substr( $raw, 0, $iv_length );
		$mac    = substr( $raw, $iv_length, 32 );
		$cipher = substr( $raw, $iv_length + 32 );

		list( $enc_key, $mac_key ) = self::keys();

		$calc = hash_hmac( 'sha256', $iv . $cipher, $mac_key, true );
		if ( ! hash_equals( $calc, $mac ) ) {
			return false;
		}

		$plain = openssl_decrypt( $cipher, self::CIPHER, $enc_key, OPENSSL_RAW_DATA, $iv );

		return ( false === $plain || '' === $plain ) ? false : $plain;
	}

	/**
	 * Indica se o valor armazenado está de fato criptografado.
	 *
	 * @param string $data Valor armazenado.
	 * @return bool
	 */
	public static function is_encrypted( $data ) {
		return 0 === strpos( (string) $data, self::PREFIX_ENC );
	}

	/**
	 * Deriva as chaves de criptografia e de autenticação a partir dos salts do wp-config.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function keys() {
		$auth_key = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		$salt     = defined( 'SECURE_AUTH_SALT' ) ? (string) SECURE_AUTH_SALT : '';

		if ( '' === $auth_key && '' === $salt && function_exists( 'wp_salt' ) ) {
			$auth_key = wp_salt( 'auth' );
			$salt     = wp_salt( 'secure_auth' );
		}

		$master = hash( 'sha256', $auth_key . '|' . $salt . '|wp-instagram-feed', true );

		return array(
			hash_hmac( 'sha256', 'wpig_encryption', $master, true ),
			hash_hmac( 'sha256', 'wpig_authentication', $master, true ),
		);
	}

	/**
	 * Bytes aleatórios criptograficamente seguros.
	 *
	 * @param int $length Tamanho.
	 * @return string
	 */
	private static function random_bytes( $length ) {
		try {
			return random_bytes( $length );
		} catch ( Exception $e ) {
			return openssl_random_pseudo_bytes( $length );
		}
	}
}
