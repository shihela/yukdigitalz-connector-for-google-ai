<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use YukDigitalz\AIConnectorGoogle\Settings;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ai_Client_Bootstrap
 *
 * Bridges YukDigitalz Connector for Google AI with the WordPress 7.0+ Core AI Client SDK
 * (`WordPress\AiClient\AiClient`) and Settings > Connectors API.
 *
 * - Runs conditionally only when WordPress Core AI Client is available (WP 7.0+).
 * - Claims the official 'google' provider slot if `ai-provider-for-google` is not active.
 * - Falls back cleanly to 'yukdigitalz-google' if 'google' is already registered.
 * - Syncs configured API key into the AI Client registry so third-party plugins work immediately.
 *
 * @since 2.1.0
 */
class Ai_Client_Bootstrap {

	/**
	 * Singleton instance.
	 *
	 * @var Ai_Client_Bootstrap|null
	 */
	private static $instance = null;

	/**
	 * Current registration status metadata.
	 *
	 * @var array<string, mixed>
	 */
	private $registration_status = array(
		'supported'   => false,
		'enabled'     => true,
		'registered'  => false,
		'provider_id' => '',
		'mode'        => 'standby',
	);

	/**
	 * Get singleton instance.
	 *
	 * @return Ai_Client_Bootstrap
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		// Priority 10 runs right after official ai-provider-for-google (priority 5).
		add_action( 'init', array( $this, 'register_provider' ), 10 );
	}

	/**
	 * Register Yukdiconfo_Google_Provider with WordPress Core AI Client if available.
	 */
	public function register_provider() {
		$settings = Settings::get_instance();
		$enabled  = (bool) $settings->get( 'enable_wp_ai_client_provider', true );

		$this->registration_status['enabled'] = $enabled;

		if ( ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			$this->registration_status['supported'] = false;
			$this->registration_status['mode']      = 'wp_legacy';
			return;
		}

		$this->registration_status['supported'] = true;

		if ( ! $enabled ) {
			$this->registration_status['mode'] = 'disabled';
			return;
		}

		try {
			$registry = \WordPress\AiClient\AiClient::defaultRegistry();

			// Claim official 'google' slot when unoccupied; otherwise register companion 'yukdigitalz-google' slot.
			if ( ! $registry->hasProvider( 'google' ) ) {
				$target_slot = 'google';
				$mode        = 'primary_google';
			} elseif ( ! $registry->hasProvider( 'yukdigitalz-google' ) ) {
				$target_slot = 'yukdigitalz-google';
				$mode        = 'companion_slot';
			} else {
				return;
			}

			Yukdiconfo_Google_Provider::set_provider_id( $target_slot );
			$registry->registerProvider( Yukdiconfo_Google_Provider::class );

			// Inject plugin-managed API key (wp-config, env, or encrypted DB) only when Core Connectors doesn't already own this slot's key.
			$slot_connector_key = get_option( 'connectors_ai_' . $target_slot . '_api_key', '' );
			$key_source         = $settings->get_key_source();
			if ( empty( $slot_connector_key ) && in_array( $key_source, array( 'wp-config.php', 'environment', 'database' ), true ) ) {
				$api_key = $settings->get_gemini_api_key();
				if ( ! empty( $api_key ) && method_exists( $registry, 'setProviderRequestAuthentication' ) ) {
					$registry->setProviderRequestAuthentication(
						$target_slot,
						new Google_Request_Auth( $api_key )
					);
				}
			}

			$this->registration_status['registered']  = true;
			$this->registration_status['provider_id'] = $target_slot;
			$this->registration_status['mode']        = $mode;
		} catch ( \Throwable $e ) {
			$this->registration_status['registered'] = false;
			$this->registration_status['mode']       = 'error';
		}
	}

	/**
	 * Get live WordPress Core AI Client registration status for dashboard & REST /status.
	 *
	 * @return array<string, mixed>
	 */
	public function get_registration_status(): array {
		return $this->registration_status;
	}
}
