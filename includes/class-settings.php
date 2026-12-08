<?php
namespace YukDigitalz\AIConnectorGoogle;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Settings
 *
 * Manages plugin options, Gemini 4 & 3 model catalogs, circuit breaker cooldown registries,
 * retired model auto-migration, and wp-config/env/WordPress Connectors key resolution.
 */
class Settings {

	/**
	 * Option key in wp_options.
	 */
	const OPTION_KEY = 'yukdiconfo_settings';

	/**
	 * Transient key for tracking active circuit breaker cooldown entries.
	 */
	const COOLDOWN_REGISTRY_KEY = 'yukdiconfo_cooldown_registry';

	/**
	 * Default primary model ID (Gemini 4 Hydrogen).
	 */
	const DEFAULT_PRIMARY_MODEL = 'gemini-4-hydrogen';

	/**
	 * Singleton instance.
	 *
	 * @var Settings|null
	 */
	private static $instance = null;

	/**
	 * Cached settings array.
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Flag to prevent recursion loop during WP Connectors option lookup.
	 *
	 * @var bool
	 */
	private static $is_looking_up_wp_connectors = false;

	/**
	 * Get singleton instance.
	 *
	 * @return Settings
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
		$this->load_settings();
	}

	/**
	 * Load settings from database or fallback to defaults.
	 */
	private function load_settings() {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( empty( $stored ) || ! is_array( $stored ) ) {
			$legacy = get_option( 'yukdigitalz_ai_google_settings', array() );
			$stored = is_array( $legacy ) ? $legacy : array();
		}

		$defaults       = $this->get_default_settings();
		$this->settings = wp_parse_args( $stored, $defaults );
	}

	/**
	 * Get default plugin settings.
	 *
	 * @return array
	 */
	public function get_default_settings() {
		return array(
			// Google Gemini API Keys (Encrypted in DB or defined in wp-config.php).
			'default_provider'               => 'gemini',
			'gemini_api_key'                 => '',
			'gemini_backup_keys'             => array(),

			// Primary Model selection (Gemini 4 Series).
			'primary_model'                  => self::DEFAULT_PRIMARY_MODEL,
			'custom_model_id'                => '',

			// Failover & Routing settings (Gemini Model Failover & Key Rotation).
			'enable_failover'                => true,
			'fallback_models'                => array(
				'gemini-4-argon',
				'gemini-3.8-flash',
				'gemini-3.5-flash-lite',
			),

			'enable_auto_retry'              => true,
			'max_retries_per_model'          => 2,
			'retry_delay_ms'                 => 800,
			'failover_on_503'                => true,
			'failover_on_429'                => true,
			'failover_on_500'                => true,
			'failover_on_timeout'            => true,
			'enable_third_party_interceptor' => true,
			'enable_wp_ai_client_provider'   => true,

			// Circuit Breaker Transient Protection (Cooldown on 503).
			'enable_circuit_breaker'         => true,
			'cooldown_duration_sec'          => 120,

			// Request & Reasoning Defaults.
			'request_timeout_sec'            => 45,
			'default_temperature'            => 1.0,
			'default_top_p'                  => 0.95,
			'default_max_tokens'             => 8192,
			'thinking_level'                 => 'default',
			'system_instruction'             => 'You are a helpful, accurate, and concise AI assistant powered by Google Gemini.',

			// Telemetry, Privacy & Logging.
			'enable_telemetry'               => true,
			'log_prompt_previews'            => true,
			'log_retention_days'             => 30,
			'max_log_rows'                   => 1000,

			// Cached dynamically fetched models from Google AI Studio.
			'cached_dynamic_models'          => array(),
			'models_last_fetched'            => 0,
		);
	}

	/**
	 * Map of retired/shut-down or superseded Gemini model IDs to their official replacements.
	 *
	 * @return array<string, string>
	 */
	public static function get_retired_models_map() {
		return array(
			'gemini-1.5-flash'      => 'gemini-3.5-flash-lite',
			'gemini-1.5-flash-8b'   => 'gemini-3.5-flash-lite',
			'gemini-1.5-pro'        => 'gemini-3.8-flash',
			'gemini-2.0-flash'      => 'gemini-4-hydrogen',
			'gemini-2.0-flash-lite' => 'gemini-3.5-flash-lite',
			'gemini-2.5-flash'      => 'gemini-3.5-flash-lite',
			'gemini-2.5-pro'        => 'gemini-3.8-flash',
			'gemini-3.5-flash'      => 'gemini-3.8-flash',
			'gemini-3.6-flash'      => 'gemini-3.8-flash',
			'gemini-3.7-flash'      => 'gemini-4-hydrogen',
		);
	}

	/**
	 * Migrate retired or shut-down models in stored settings to active Gemini 4 / 3 equivalents.
	 *
	 * @return bool True if any migration occurred.
	 */
	public function migrate_retired_models() {
		$stored = get_option( self::OPTION_KEY, false );
		if ( false === $stored || ! is_array( $stored ) ) {
			return false;
		}

		$retired_map = self::get_retired_models_map();
		$changed     = false;
		$updates     = array();

		if ( ! empty( $stored['primary_model'] ) && isset( $retired_map[ $stored['primary_model'] ] ) ) {
			$updates['primary_model'] = $retired_map[ $stored['primary_model'] ];
			$changed                  = true;
		}

		if ( isset( $stored['fallback_models'] ) && is_array( $stored['fallback_models'] ) ) {
			$new_fallbacks = array();
			$fb_changed    = false;

			foreach ( $stored['fallback_models'] as $fb ) {
				if ( isset( $retired_map[ $fb ] ) ) {
					$replacement = $retired_map[ $fb ];
					$fb_changed  = true;
					if ( ! in_array( $replacement, $new_fallbacks, true ) ) {
						$new_fallbacks[] = $replacement;
					}
				} elseif ( ! empty( $fb ) && ! in_array( $fb, $new_fallbacks, true ) ) {
					$new_fallbacks[] = $fb;
				}
			}

			if ( $fb_changed ) {
				if ( empty( $new_fallbacks ) ) {
					$new_fallbacks = array( 'gemini-4-argon', 'gemini-3.8-flash', 'gemini-3.5-flash-lite' );
				}
				$updates['fallback_models'] = $new_fallbacks;
				$changed                    = true;
			}
		}

		if ( $changed ) {
			$this->update( $updates );
		}

		return $changed;
	}

	/**
	 * Check whether a model ID supports Gemini thinkingConfig.thinkingLevel.
	 *
	 * @param string $model_id Model ID.
	 * @return bool
	 */
	public static function model_supports_thinking_level( $model_id ) {
		$model_id = strtolower( trim( (string) $model_id ) );
		if ( strpos( $model_id, 'models/' ) === 0 ) {
			$model_id = substr( $model_id, 7 );
		}

		if ( strpos( $model_id, 'gemini-4-' ) === 0 ) {
			return true;
		}

		if ( strpos( $model_id, 'gemini-3.' ) === 0 || strpos( $model_id, 'gemini-3-' ) === 0 ) {
			return true;
		}

		return false;
	}

	/**
	 * Set model transient cooldown (Circuit Breaker).
	 *
	 * @param string $model_id     Model ID.
	 * @param int    $duration_sec Cooldown duration in seconds.
	 */
	public static function set_model_cooldown( $model_id, $duration_sec = 120 ) {
		$model_id = trim( (string) $model_id );
		if ( empty( $model_id ) ) {
			return;
		}

		$duration      = max( 10, intval( $duration_sec ) );
		$expires_at    = time() + $duration;
		$transient_key = 'yukdiconfo_cd_m_' . md5( $model_id );
		set_transient( $transient_key, $expires_at, $duration );

		// Track in cooldown registry for dashboard observability and manual reset.
		$registry = get_transient( self::COOLDOWN_REGISTRY_KEY );
		if ( ! is_array( $registry ) ) {
			$registry = array();
		}
		$registry[ $model_id ] = array(
			'type'       => 'model',
			'id'         => $model_id,
			'key'        => $transient_key,
			'expires_at' => $expires_at,
		);
		set_transient( self::COOLDOWN_REGISTRY_KEY, $registry, max( $duration, 1800 ) );
	}

	/**
	 * Check if a model is currently cooling down due to recent 503 errors.
	 *
	 * @param string $model_id Model ID.
	 * @return bool
	 */
	public static function is_model_on_cooldown( $model_id ) {
		if ( empty( $model_id ) ) {
			return false;
		}
		$transient_key = 'yukdiconfo_cd_m_' . md5( trim( (string) $model_id ) );
		return (bool) get_transient( $transient_key );
	}

	/**
	 * Set API key transient cooldown (Circuit Breaker).
	 *
	 * @param string $api_key      API key string.
	 * @param int    $duration_sec Cooldown duration in seconds.
	 */
	public static function set_key_cooldown( $api_key, $duration_sec = 120 ) {
		$api_key = trim( (string) $api_key );
		if ( empty( $api_key ) ) {
			return;
		}

		$duration      = max( 10, intval( $duration_sec ) );
		$expires_at    = time() + $duration;
		$transient_key = 'yukdiconfo_cd_k_' . md5( $api_key );
		set_transient( $transient_key, $expires_at, $duration );

		$registry = get_transient( self::COOLDOWN_REGISTRY_KEY );
		if ( ! is_array( $registry ) ) {
			$registry = array();
		}
		$masked                       = Security::mask_api_key( $api_key );
		$registry[ $transient_key ] = array(
			'type'       => 'key',
			'id'         => $masked,
			'key'        => $transient_key,
			'expires_at' => $expires_at,
		);
		set_transient( self::COOLDOWN_REGISTRY_KEY, $registry, max( $duration, 1800 ) );
	}

	/**
	 * Check if an API key is currently cooling down.
	 *
	 * @param string $api_key API key string.
	 * @return bool
	 */
	public static function is_key_on_cooldown( $api_key ) {
		if ( empty( $api_key ) ) {
			return false;
		}
		$transient_key = 'yukdiconfo_cd_k_' . md5( trim( (string) $api_key ) );
		return (bool) get_transient( $transient_key );
	}

	/**
	 * Retrieve all currently active circuit breaker cooldowns.
	 *
	 * @return array
	 */
	public static function get_active_cooldowns() {
		$registry = get_transient( self::COOLDOWN_REGISTRY_KEY );
		if ( ! is_array( $registry ) || empty( $registry ) ) {
			return array();
		}

		$now    = time();
		$active = array();
		foreach ( $registry as $entry_key => $entry ) {
			if ( isset( $entry['expires_at'] ) && intval( $entry['expires_at'] ) > $now && ! empty( $entry['key'] ) && get_transient( $entry['key'] ) ) {
				$entry['remaining_sec'] = intval( $entry['expires_at'] ) - $now;
				$active[ $entry_key ]   = $entry;
			}
		}

		if ( count( $active ) !== count( $registry ) ) {
			if ( empty( $active ) ) {
				delete_transient( self::COOLDOWN_REGISTRY_KEY );
			} else {
				set_transient( self::COOLDOWN_REGISTRY_KEY, $active, 1800 );
			}
		}

		return $active;
	}

	/**
	 * Clear all active circuit breaker cooldowns.
	 *
	 * @return int Number of cooldown entries cleared.
	 */
	public static function clear_all_cooldowns() {
		$registry = get_transient( self::COOLDOWN_REGISTRY_KEY );
		$cleared  = 0;

		if ( is_array( $registry ) ) {
			foreach ( $registry as $entry ) {
				if ( ! empty( $entry['key'] ) ) {
					delete_transient( $entry['key'] );
					$cleared++;
				}
			}
		}

		delete_transient( self::COOLDOWN_REGISTRY_KEY );
		return $cleared;
	}

	/**
	 * Predefined catalog of official active Google Gemini models (per aistudio.google.com/docs/models).
	 *
	 * @return array
	 */
	public static function get_known_all_models() {
		return array(
			'gemini-4-hydrogen' => array(
				'name'              => 'Gemini 4 Hydrogen',
				'provider'          => 'gemini',
				'family'            => 'Gemini 4',
				'tag'               => 'Recommended Default',
				'tier'              => 'FAST / COST-EFFICIENT',
				'description'       => 'High-speed, cost-efficient Gemini 4 model with 1M context window for everyday WordPress generation, coding, and agentic workflows.',
				'speed'             => 'Ultra Fast',
				'context_window'    => '1M tokens',
				'input_limit'       => 1048576,
				'output_limit'      => 65536,
				'supports_thinking' => true,
				'thinking_levels'   => array( 'low', 'medium', 'high', 'xhigh' ),
				'category'          => 'Gemini 4 Series',
			),
			'gemini-4-argon' => array(
				'name'              => 'Gemini 4 Argon',
				'provider'          => 'gemini',
				'family'            => 'Gemini 4',
				'tag'               => 'Efficient Frontier',
				'tier'              => 'EFFICIENT REASONING',
				'description'       => 'Efficient frontier reasoning model engineered for fast responses and lower token spend per turn across math, science, and agent tasks.',
				'speed'             => 'Ultra Fast',
				'context_window'    => '1M tokens',
				'input_limit'       => 1048576,
				'output_limit'      => 65536,
				'supports_thinking' => true,
				'thinking_levels'   => array( 'low', 'medium', 'high' ),
				'category'          => 'Gemini 4 Series',
			),
			'gemini-4-neon' => array(
				'name'              => 'Gemini 4 Neon',
				'provider'          => 'gemini',
				'family'            => 'Gemini 4',
				'tag'               => 'Frontier Speed',
				'tier'              => 'FRONTIER INTELLIGENCE',
				'description'       => 'Frontier-level intelligence optimized for faster end-to-end task completion across enterprise analysis, software engineering, and research.',
				'speed'             => 'Fast',
				'context_window'    => '1M tokens',
				'input_limit'       => 1048576,
				'output_limit'      => 65536,
				'supports_thinking' => true,
				'thinking_levels'   => array( 'low', 'medium', 'high', 'xhigh' ),
				'category'          => 'Gemini 4 Series',
			),
			'gemini-4-carbon' => array(
				'name'              => 'Gemini 4 Carbon',
				'provider'          => 'gemini',
				'family'            => 'Gemini 4',
				'tag'               => 'Deep Frontier',
				'tier'              => 'DEEP REASONING',
				'description'       => 'Flagship deep frontier reasoning model built for long-horizon projects, complex architecture, science, and heavy autonomous workflows.',
				'speed'             => 'Standard',
				'context_window'    => '1M tokens',
				'input_limit'       => 1048576,
				'output_limit'      => 65536,
				'supports_thinking' => true,
				'thinking_levels'   => array( 'low', 'medium', 'high' ),
				'category'          => 'Gemini 4 Series',
			),
			'gemini-3.8-flash' => array(
				'name'              => 'Gemini 3.8 Flash',
				'provider'          => 'gemini',
				'family'            => 'Gemini 3',
				'tag'               => 'Gemini 3 Workhorse',
				'tier'              => 'HIGH SPEED FLASH',
				'description'       => 'Proven Gemini 3 workhorse Flash model for enterprise workflows, autonomous agents, and reliable high-volume fallback.',
				'speed'             => 'Ultra Fast',
				'context_window'    => '1M tokens',
				'input_limit'       => 1048576,
				'output_limit'      => 65536,
				'supports_thinking' => true,
				'thinking_levels'   => array( 'low', 'medium', 'high' ),
				'category'          => 'Gemini 3 Series',
			),
			'gemini-3.5-flash-lite' => array(
				'name'              => 'Gemini 3.5 Flash-Lite',
				'provider'          => 'gemini',
				'family'            => 'Gemini 3',
				'tag'               => 'Cost Optimized',
				'tier'              => 'LIGHTWEIGHT / HIGH VOLUME',
				'description'       => 'Fastest and most cost-effective Gemini model for high-throughput tasks, classification, and resilient final failover.',
				'speed'             => 'Lightning',
				'context_window'    => '1M tokens',
				'input_limit'       => 1048576,
				'output_limit'      => 65536,
				'supports_thinking' => true,
				'thinking_levels'   => array( 'low', 'medium', 'high' ),
				'category'          => 'Gemini 3 Series',
			),
		);
	}

	/**
	 * Get connected status for WordPress Connectors Google Provider.
	 *
	 * @return array
	 */
	public static function get_wp_connectors_status() {
		$gemini_key = self::get_instance()->get_gemini_api_key();

		return array(
			'google' => array(
				'name'      => 'Google (Gemini API)',
				'connected' => ! empty( $gemini_key ),
				'provider'  => 'gemini',
			),
		);
	}

	/**
	 * Get all settings.
	 *
	 * @return array
	 */
	public function get_all() {
		if ( null === $this->settings ) {
			$this->load_settings();
		}
		return $this->settings;
	}

	/**
	 * Get sanitized settings safe for client-side/AJAX responses (never exposes API keys).
	 *
	 * @return array
	 */
	public function get_safe_settings() {
		$safe                       = $this->get_all();
		$safe['gemini_api_key']     = ! empty( $safe['gemini_api_key'] ) ? $this->get_masked_key() : '';
		$safe['gemini_backup_keys'] = is_array( $safe['gemini_backup_keys'] ) ? count( $safe['gemini_backup_keys'] ) : 0;
		return $safe;
	}

	/**
	 * Get single setting by key.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$all = $this->get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Update plugin settings.
	 *
	 * @param array $new_settings Partial or full settings array.
	 * @return bool
	 */
	public function update( array $new_settings ) {
		$current        = $this->get_all();
		$merged         = wp_parse_args( $new_settings, $current );
		$this->settings = $merged;
		$saved          = update_option( self::OPTION_KEY, $merged );
		$this->sync_connectors_options( $merged );
		return $saved;
	}

	/**
	 * Sync settings to plugin-owned Connectors compatibility option.
	 *
	 * @param array|null $settings_data Settings data.
	 */
	public function sync_connectors_options( $settings_data = null ) {
		$data = is_array( $settings_data ) ? $settings_data : $this->get_all();
		update_option( 'yukdiconfo_connectors_settings', $data );
	}

	/**
	 * Helper to passively look up API keys from WordPress Connectors stored options or filters.
	 * Avoids full wp_options table scans for WordPress.org performance and security compliance.
	 *
	 * @param string $provider Default 'google'.
	 * @return string
	 */
	public static function get_key_from_wp_connectors( $provider = 'google' ) {
		if ( self::$is_looking_up_wp_connectors ) {
			return '';
		}

		self::$is_looking_up_wp_connectors = true;
		$provider                          = strtolower( $provider );

		$filtered_key = apply_filters( 'connectors_get_credential', null, $provider ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( ! empty( $filtered_key ) && is_string( $filtered_key ) ) {
			self::$is_looking_up_wp_connectors = false;
			return trim( $filtered_key );
		}

		$filtered_key = apply_filters( 'connectors_google_api_key', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( ! empty( $filtered_key ) && is_string( $filtered_key ) ) {
			self::$is_looking_up_wp_connectors = false;
			return trim( $filtered_key );
		}

		$possible_keys = array(
			'connectors_ai_google_api_key',
			'connectors_ai_yukdigitalz-google_api_key',
			'connectors',
			'options_connectors',
			'connectors_options',
			'connectors_credentials',
			'connectors_settings',
			'google_api_key',
			'gemini_api_key',
			'connectors_google',
			'connectors_gemini',
			'ai_provider_for_google',
		);

		foreach ( $possible_keys as $opt_name ) {
			$val = get_option( $opt_name, null );
			if ( ! empty( $val ) ) {
				$extracted = self::parse_key_from_raw_val( $val );
				if ( ! empty( $extracted ) ) {
					self::$is_looking_up_wp_connectors = false;
					return $extracted;
				}
			}

			if ( is_multisite() ) {
				$site_val = get_site_option( $opt_name, null );
				if ( ! empty( $site_val ) ) {
					$extracted = self::parse_key_from_raw_val( $site_val );
					if ( ! empty( $extracted ) ) {
						self::$is_looking_up_wp_connectors = false;
						return $extracted;
					}
				}
			}
		}

		self::$is_looking_up_wp_connectors = false;
		return '';
	}

	/**
	 * Parse raw option value (string, JSON, or array) to extract valid Google AI key.
	 *
	 * @param mixed $val Raw option value.
	 * @return string
	 */
	private static function parse_key_from_raw_val( $val ) {
		if ( is_string( $val ) ) {
			$json = json_decode( $val, true );
			if ( is_array( $json ) ) {
				$found = self::extract_key_from_array( $json );
				if ( ! empty( $found ) ) {
					return $found;
				}
			}

			if ( strpos( $val, 'AIzaSy' ) === 0 ) {
				return trim( $val );
			}
		} elseif ( is_array( $val ) ) {
			$found = self::extract_key_from_array( $val );
			if ( ! empty( $found ) ) {
				return $found;
			}
		}

		return '';
	}

	/**
	 * Recursively extract API Key from nested arrays.
	 *
	 * @param array $arr Option array.
	 * @return string
	 */
	private static function extract_key_from_array( array $arr ) {
		foreach ( $arr as $k => $v ) {
			$k_lower = strtolower( (string) $k );

			if ( is_array( $v ) ) {
				if ( strpos( $k_lower, 'google' ) !== false || strpos( $k_lower, 'gemini' ) !== false ) {
					if ( isset( $v['api_key'] ) && is_string( $v['api_key'] ) && ! empty( $v['api_key'] ) ) {
						return trim( $v['api_key'] );
					}
					if ( isset( $v['apiKey'] ) && is_string( $v['apiKey'] ) && ! empty( $v['apiKey'] ) ) {
						return trim( $v['apiKey'] );
					}
					if ( isset( $v['key'] ) && is_string( $v['key'] ) && ! empty( $v['key'] ) ) {
						return trim( $v['key'] );
					}
				}

				$nested = self::extract_key_from_array( $v );
				if ( ! empty( $nested ) ) {
					return $nested;
				}
			} elseif ( is_string( $v ) && strpos( $v, 'AIzaSy' ) === 0 ) {
				return trim( $v );
			}
		}

		return '';
	}

	/**
	 * Resolve primary Gemini API key (wp-config -> env -> plugin DB -> WordPress Connectors).
	 *
	 * @return string
	 */
	public function get_gemini_api_key() {
		if ( defined( 'YUKDICONFO_API_KEY' ) && ! empty( YUKDICONFO_API_KEY ) ) {
			return trim( (string) YUKDICONFO_API_KEY );
		}
		if ( defined( 'GOOGLE_API_KEY' ) && ! empty( GOOGLE_API_KEY ) ) {
			return trim( (string) GOOGLE_API_KEY );
		}
		if ( defined( 'GEMINI_API_KEY' ) && ! empty( GEMINI_API_KEY ) ) {
			return trim( (string) GEMINI_API_KEY );
		}

		$env_key = getenv( 'GEMINI_API_KEY' );
		if ( empty( $env_key ) ) {
			$env_key = getenv( 'GOOGLE_API_KEY' );
		}
		if ( ! empty( $env_key ) ) {
			return sanitize_text_field( $env_key );
		}
		if ( isset( $_ENV['GEMINI_API_KEY'] ) && ! empty( $_ENV['GEMINI_API_KEY'] ) ) {
			return sanitize_text_field( wp_unslash( $_ENV['GEMINI_API_KEY'] ) );
		}
		if ( isset( $_ENV['GOOGLE_API_KEY'] ) && ! empty( $_ENV['GOOGLE_API_KEY'] ) ) {
			return sanitize_text_field( wp_unslash( $_ENV['GOOGLE_API_KEY'] ) );
		}
		if ( isset( $_SERVER['GOOGLE_API_KEY'] ) && ! empty( $_SERVER['GOOGLE_API_KEY'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['GOOGLE_API_KEY'] ) );
		}

		$enc = $this->get( 'gemini_api_key', '' );
		if ( ! empty( $enc ) ) {
			return Security::decrypt( $enc );
		}

		return self::get_key_from_wp_connectors( 'google' );
	}

	/**
	 * Identify where the active Gemini API key is sourced from.
	 *
	 * @return string 'wp-config.php'|'environment'|'database'|'wp_connectors'|'none'
	 */
	public function get_key_source() {
		if ( $this->is_api_key_hardcoded() ) {
			return 'wp-config.php';
		}

		if ( ! empty( getenv( 'GEMINI_API_KEY' ) ) || ! empty( getenv( 'GOOGLE_API_KEY' ) ) || ! empty( $_ENV['GEMINI_API_KEY'] ) || ! empty( $_ENV['GOOGLE_API_KEY'] ) || ! empty( $_SERVER['GOOGLE_API_KEY'] ) ) {
			return 'environment';
		}

		$enc = $this->get( 'gemini_api_key', '' );
		if ( ! empty( $enc ) && ! empty( Security::decrypt( $enc ) ) ) {
			return 'database';
		}

		if ( ! empty( self::get_key_from_wp_connectors( 'google' ) ) ) {
			return 'wp_connectors';
		}

		return 'none';
	}

	/**
	 * Get all configured Gemini API keys (primary + backup pool).
	 *
	 * @return array<int, string>
	 */
	public function get_all_gemini_api_keys() {
		$keys    = array();
		$primary = $this->get_gemini_api_key();
		if ( ! empty( $primary ) ) {
			$keys[] = $primary;
		}
		$backup_keys = $this->get( 'gemini_backup_keys', array() );
		if ( is_array( $backup_keys ) ) {
			foreach ( $backup_keys as $enc_key ) {
				$decrypted = Security::decrypt( $enc_key );
				if ( ! empty( $decrypted ) && ! in_array( $decrypted, $keys, true ) ) {
					$keys[] = $decrypted;
				}
			}
		}
		return $keys;
	}

	/**
	 * Check if API key is defined in wp-config.php constant.
	 *
	 * @return bool
	 */
	public function is_api_key_hardcoded() {
		return ( defined( 'YUKDICONFO_API_KEY' ) && ! empty( YUKDICONFO_API_KEY ) ) ||
			( defined( 'GOOGLE_API_KEY' ) && ! empty( GOOGLE_API_KEY ) ) ||
			( defined( 'GEMINI_API_KEY' ) && ! empty( GEMINI_API_KEY ) );
	}

	/**
	 * Get the effective active model ID (custom override takes priority over primary model).
	 *
	 * @return string
	 */
	public function get_effective_model() {
		$custom = trim( (string) $this->get( 'custom_model_id', '' ) );
		if ( ! empty( $custom ) ) {
			return $custom;
		}
		$primary = (string) $this->get( 'primary_model', self::DEFAULT_PRIMARY_MODEL );
		return ! empty( $primary ) ? $primary : self::DEFAULT_PRIMARY_MODEL;
	}

	/**
	 * Get cached dynamic models fetched from Google AI Studio.
	 *
	 * @return array
	 */
	public function get_dynamic_models() {
		$models = $this->get( 'cached_dynamic_models', array() );
		return is_array( $models ) ? $models : array();
	}

	/**
	 * Get masked primary or specified API key.
	 *
	 * @param string|null $key Optional key to mask.
	 * @return string Masked key string.
	 */
	public function get_masked_key( $key = null ) {
		if ( null === $key ) {
			$key = $this->get_gemini_api_key();
		}
		return Security::mask_api_key( $key );
	}

	/**
	 * Ensure default options exist on activation.
	 */
	public function ensure_defaults() {
		if ( false === get_option( self::OPTION_KEY ) ) {
			add_option( self::OPTION_KEY, $this->get_default_settings() );
		}
		$this->sync_connectors_options();
	}
}
