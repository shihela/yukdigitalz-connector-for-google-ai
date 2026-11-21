<?php
namespace YukDigitalz\AIConnectorGoogle;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Security
 *
 * Handles authenticated encryption (AES-256-GCM with AES-256-CBC+HMAC fallback),
 * backward-compatible decryption, API key masking, nonce checks, and capability verification.
 */
class Security {

	/**
	 * Primary authenticated encryption cipher.
	 */
	const CIPHER_GCM = 'aes-256-gcm';

	/**
	 * Legacy / fallback cipher method.
	 */
	const CIPHER_CBC = 'aes-256-cbc';

	/**
	 * Authentication tag length for AES-256-GCM (bytes).
	 */
	const GCM_TAG_LEN = 16;

	/**
	 * Get encryption secret key derived from WordPress Salt.
	 *
	 * @return string 32-byte binary secret key.
	 */
	private static function get_secret_key() {
		$salt = '';
		if ( defined( 'AUTH_SALT' ) && ! empty( AUTH_SALT ) ) {
			$salt = AUTH_SALT;
		} elseif ( defined( 'NONCE_SALT' ) && ! empty( NONCE_SALT ) ) {
			$salt = NONCE_SALT;
		} elseif ( defined( 'AUTH_KEY' ) && ! empty( AUTH_KEY ) ) {
			$salt = AUTH_KEY;
		} else {
			$salt = 'yukdiconfo_fallback_salt_' . ABSPATH;
		}

		return hash( 'sha256', $salt, true );
	}

	/**
	 * Get dedicated HMAC key derived from the secret key.
	 *
	 * @return string 32-byte binary HMAC key.
	 */
	private static function get_hmac_key() {
		return hash( 'sha256', 'yukdiconfo_hmac|' . self::get_secret_key(), true );
	}

	/**
	 * Encrypt sensitive plain text string (e.g. API key).
	 * Uses AES-256-GCM authenticated encryption when available, falling back to AES-256-CBC + HMAC-SHA256.
	 *
	 * @param string $plain_text Text to encrypt.
	 * @return string Prefixed base64 encoded payload.
	 */
	public static function encrypt( $plain_text ) {
		if ( empty( $plain_text ) || ! is_string( $plain_text ) ) {
			return '';
		}

		if ( ! extension_loaded( 'openssl' ) ) {
			return 'b64:' . base64_encode( $plain_text ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$key     = self::get_secret_key();
		$ciphers = openssl_get_cipher_methods();

		// Prefer AES-256-GCM authenticated encryption.
		if ( is_array( $ciphers ) && in_array( self::CIPHER_GCM, $ciphers, true ) ) {
			$iv_len     = openssl_cipher_iv_length( self::CIPHER_GCM );
			$iv         = random_bytes( $iv_len );
			$tag        = '';
			$ciphertext = openssl_encrypt( $plain_text, self::CIPHER_GCM, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::GCM_TAG_LEN );

			if ( false !== $ciphertext && strlen( $tag ) === self::GCM_TAG_LEN ) {
				return 'gcm:' . base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}

		// Fallback to AES-256-CBC + HMAC-SHA256 (Encrypt-then-MAC).
		$iv_len     = openssl_cipher_iv_length( self::CIPHER_CBC );
		$iv         = random_bytes( $iv_len );
		$ciphertext = openssl_encrypt( $plain_text, self::CIPHER_CBC, $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $ciphertext ) {
			return 'b64:' . base64_encode( $plain_text ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$hmac = hash_hmac( 'sha256', $iv . $ciphertext, self::get_hmac_key(), true );
		return 'enc2:' . base64_encode( $iv . $hmac . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt encrypted text string.
	 * Supports gcm: (AES-256-GCM), enc2: (AES-256-CBC+HMAC), legacy enc: (AES-256-CBC), b64:, and plain text.
	 *
	 * @param string $encrypted_text Encrypted text with prefix.
	 * @return string Decrypted plain text string.
	 */
	public static function decrypt( $encrypted_text ) {
		if ( empty( $encrypted_text ) || ! is_string( $encrypted_text ) ) {
			return '';
		}

		// 1. Authenticated AES-256-GCM format.
		if ( strpos( $encrypted_text, 'gcm:' ) === 0 ) {
			if ( ! extension_loaded( 'openssl' ) ) {
				return '';
			}

			$data   = base64_decode( substr( $encrypted_text, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$iv_len = openssl_cipher_iv_length( self::CIPHER_GCM );

			if ( false === $data || strlen( $data ) <= ( $iv_len + self::GCM_TAG_LEN ) ) {
				return '';
			}

			$iv         = substr( $data, 0, $iv_len );
			$tag        = substr( $data, $iv_len, self::GCM_TAG_LEN );
			$ciphertext = substr( $data, $iv_len + self::GCM_TAG_LEN );

			$plain_text = openssl_decrypt( $ciphertext, self::CIPHER_GCM, self::get_secret_key(), OPENSSL_RAW_DATA, $iv, $tag );
			return false !== $plain_text ? $plain_text : '';
		}

		// 2. Authenticated AES-256-CBC + HMAC-SHA256 format.
		if ( strpos( $encrypted_text, 'enc2:' ) === 0 ) {
			if ( ! extension_loaded( 'openssl' ) ) {
				return '';
			}

			$data   = base64_decode( substr( $encrypted_text, 5 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$iv_len = openssl_cipher_iv_length( self::CIPHER_CBC );
			$mac_len = 32;

			if ( false === $data || strlen( $data ) <= ( $iv_len + $mac_len ) ) {
				return '';
			}

			$iv         = substr( $data, 0, $iv_len );
			$hmac       = substr( $data, $iv_len, $mac_len );
			$ciphertext = substr( $data, $iv_len + $mac_len );
			$calc_hmac  = hash_hmac( 'sha256', $iv . $ciphertext, self::get_hmac_key(), true );

			if ( ! hash_equals( $hmac, $calc_hmac ) ) {
				return '';
			}

			$plain_text = openssl_decrypt( $ciphertext, self::CIPHER_CBC, self::get_secret_key(), OPENSSL_RAW_DATA, $iv );
			return false !== $plain_text ? $plain_text : '';
		}

		// 3. Legacy v1.0.0 AES-256-CBC format.
		if ( strpos( $encrypted_text, 'enc:' ) === 0 ) {
			if ( ! extension_loaded( 'openssl' ) ) {
				return '';
			}

			$data   = base64_decode( substr( $encrypted_text, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$iv_len = openssl_cipher_iv_length( self::CIPHER_CBC );

			if ( false === $data || strlen( $data ) <= $iv_len ) {
				return '';
			}

			$iv         = substr( $data, 0, $iv_len );
			$ciphertext = substr( $data, $iv_len );

			$plain_text = openssl_decrypt( $ciphertext, self::CIPHER_CBC, self::get_secret_key(), OPENSSL_RAW_DATA, $iv );
			return false !== $plain_text ? $plain_text : '';
		}

		// 4. Fallback base64 format.
		if ( strpos( $encrypted_text, 'b64:' ) === 0 ) {
			$decoded = base64_decode( substr( $encrypted_text, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			return false !== $decoded ? $decoded : '';
		}

		// 5. Legacy plain text.
		return $encrypted_text;
	}

	/**
	 * Mask sensitive API Key for display in UI (e.g. AIzaSy••••••••9xyz).
	 *
	 * @param string $api_key Plain or encrypted API Key.
	 * @return string Masked string.
	 */
	public static function mask_api_key( $api_key ) {
		if ( empty( $api_key ) ) {
			return '';
		}

		$plain  = self::decrypt( $api_key );
		$length = strlen( $plain );

		if ( $length <= 8 ) {
			return '••••••••';
		}

		$start = substr( $plain, 0, 6 );
		$end   = substr( $plain, -4 );
		return $start . '••••••••' . $end;
	}

	/**
	 * Verify user permissions for admin actions.
	 *
	 * @param string $capability Default 'manage_options'.
	 * @return bool
	 */
	public static function verify_admin( $capability = 'manage_options' ) {
		return is_user_logged_in() && current_user_can( $capability );
	}

	/**
	 * Verify CSRF Nonce.
	 *
	 * @param string $nonce  Nonce token.
	 * @param string $action Action name.
	 * @return bool
	 */
	public static function verify_nonce( $nonce, $action = 'yukdiconfo_admin_nonce' ) {
		return (bool) wp_verify_nonce( $nonce, $action );
	}
}
