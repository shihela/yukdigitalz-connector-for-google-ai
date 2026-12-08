<?php
namespace YukDigitalz\AIConnectorGoogle\Engine;

use YukDigitalz\AIConnectorGoogle\Settings;
use YukDigitalz\AIConnectorGoogle\Telemetry_Logger;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Compatibility_Bridge
 *
 * Pure, non-intrusive companion compatibility layer for 3rd-party WordPress AI plugins
 * (WordPress Core AI Client, WordPress Connectors, and BYOK Gemini plugins).
 * Intercepts outgoing Google Gemini API generation calls and routes them through the Failover Engine.
 */
class Compatibility_Bridge {

	/**
	 * Singleton instance.
	 *
	 * @var Compatibility_Bridge|null
	 */
	private static $instance = null;

	/**
	 * Flag to prevent recursion when our own engine makes HTTP calls.
	 *
	 * @var bool
	 */
	private static $is_internal_call = false;

	/**
	 * Get singleton instance.
	 *
	 * @return Compatibility_Bridge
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
		$this->init_hooks();
	}

	/**
	 * Initialize compatibility hooks and filters.
	 */
	private function init_hooks() {
		// 1. Intercept outgoing HTTP calls to Google Gemini API from other plugins.
		add_filter( 'pre_http_request', array( $this, 'intercept_third_party_gemini_requests' ), 10, 3 );

		// 2. Passively monitor and log non-intercepted Google AI network calls (single hook prevents duplicate logs).
		add_action( 'http_api_debug', array( $this, 'monitor_all_ai_http_traffic' ), 10, 5 );

		// 3. Generic AI client filters for 3rd party plugins to hook into.
		add_filter( 'wp_ai_client_generate', array( $this, 'handle_plugin_filter_call' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_filter( 'connectors_ai_generate', array( $this, 'handle_plugin_filter_call' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_filter( 'yukdiconfo_generate', array( $this, 'handle_plugin_filter_call' ), 10, 2 );

		// 4. Companion Model & Provider registration for Core WP AI Client & Connectors.
		add_filter( 'wp_ai_providers', array( $this, 'filter_available_providers' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_filter( 'wp_ai_client_providers', array( $this, 'filter_available_providers' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_filter( 'wp_ai_client_default_model', array( $this, 'override_connectors_model' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_filter( 'connectors_active_model', array( $this, 'override_connectors_model' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		add_filter( 'connectors_google_model', array( $this, 'override_connectors_model' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Filter available AI providers list.
	 *
	 * @param mixed $providers Existing providers list.
	 * @return array
	 */
	public function filter_available_providers( $providers = array() ) {
		$list           = is_array( $providers ) ? $providers : array();
		$list['google'] = 'Google Gemini AI Engine';
		return $list;
	}

	/**
	 * Dynamically provide active model chosen in YukDigitalz Connector for Google AI.
	 *
	 * @param string $model Requested model.
	 * @return string
	 */
	public function override_connectors_model( $model ) {
		$settings  = Settings::get_instance();
		$effective = $settings->get_effective_model();
		return ! empty( $effective ) ? $effective : $model;
	}

	/**
	 * Check whether an outgoing request originated from this plugin.
	 *
	 * @param array $parsed_args WP_Http parsed args.
	 * @return bool
	 */
	private function is_plugin_user_agent( array $parsed_args ) {
		if ( ! isset( $parsed_args['headers']['User-Agent'] ) || ! is_string( $parsed_args['headers']['User-Agent'] ) ) {
			return false;
		}
		$ua = $parsed_args['headers']['User-Agent'];
		return ( strpos( $ua, 'yukdigitalz-connector-for-google-ai' ) !== false ) || ( strpos( $ua, 'YukDigitalz-AI-Connectors' ) !== false );
	}

	/**
	 * Passively record telemetry for non-intercepted Google AI API requests across WordPress.
	 *
	 * @param array|WP_Error $response    HTTP response or WP_Error.
	 * @param string         $context     Context ('response').
	 * @param string         $class       Transport class.
	 * @param array          $parsed_args HTTP request args.
	 * @param string         $url         Request URL.
	 */
	public function monitor_all_ai_http_traffic( $response, $context, $class, $parsed_args, $url ) {
		if ( self::$is_internal_call || ! is_string( $url ) || 'response' !== $context ) {
			return;
		}

		$is_google = strpos( $url, 'generativelanguage.googleapis.com' ) !== false;
		if ( ! $is_google ) {
			return;
		}

		// Do not duplicate logs already handled by our internal Failover_Router.
		if ( is_array( $parsed_args ) && $this->is_plugin_user_agent( $parsed_args ) ) {
			return;
		}

		// Only log generation calls (skip GET /models metadata checks).
		if ( strpos( $url, 'generateContent' ) === false && strpos( $url, 'streamGenerateContent' ) === false ) {
			return;
		}

		$model = 'auto-detected';
		if ( preg_match( '#/models/([^:]+)#', $url, $m ) ) {
			$model = $m[1];
		}

		$status_code = is_array( $response ) && isset( $response['response']['code'] ) ? intval( $response['response']['code'] ) : ( is_wp_error( $response ) ? 500 : 200 );
		$is_success  = $status_code >= 200 && $status_code < 300;

		Telemetry_Logger::log(
			array(
				'provider'        => 'gemini',
				'requested_model' => $model,
				'resolved_model'  => $model,
				'status_code'     => $status_code,
				'is_success'      => $is_success,
				'is_failover'     => 0,
				'latency_ms'      => 0,
				'prompt_tokens'   => 0,
				'thoughts_tokens' => 0,
				'response_tokens' => 0,
				'client_source'   => Telemetry_Logger::detect_caller( 'passive_monitor' ),
			)
		);
	}

	/**
	 * Set internal call flag.
	 *
	 * @param bool $status True when executing an internal provider HTTP call.
	 */
	public static function set_internal_call( $status ) {
		self::$is_internal_call = (bool) $status;
	}

	/**
	 * Intercept raw HTTP requests to Google Generative Language API from other plugins.
	 *
	 * @param false|array|WP_Error $preempt     Preempt return value.
	 * @param array                $parsed_args Request arguments.
	 * @param string               $url         Request URL.
	 * @return false|array|WP_Error
	 */
	public function intercept_third_party_gemini_requests( $preempt, $parsed_args, $url ) {
		try {
			if ( self::$is_internal_call || ! is_string( $url ) ) {
				return $preempt;
			}

			$is_gemini_url = ( strpos( $url, 'generativelanguage.googleapis.com' ) !== false );
			if ( ! $is_gemini_url ) {
				return $preempt;
			}

			if ( is_array( $parsed_args ) && $this->is_plugin_user_agent( $parsed_args ) ) {
				return $preempt;
			}

			$settings            = Settings::get_instance();
			$interceptor_enabled = $settings->get( 'enable_third_party_interceptor', true );
			if ( empty( $interceptor_enabled ) ) {
				return $preempt;
			}

			// Do not intercept GET requests (such as API key validation or model listing calls).
			$http_method = isset( $parsed_args['method'] ) ? strtoupper( (string) $parsed_args['method'] ) : 'GET';
			if ( 'GET' === $http_method ) {
				return $preempt;
			}

			// Only intercept standard generateContent calls (let SSE streamGenerateContent pass through untouched).
			if ( strpos( $url, ':generateContent' ) === false ) {
				return $preempt;
			}

			$body = isset( $parsed_args['body'] ) ? $parsed_args['body'] : '';
			if ( is_string( $body ) ) {
				$json_body = json_decode( $body, true );
			} elseif ( is_array( $body ) ) {
				$json_body = $body;
			} else {
				$json_body = array();
			}

			$prompt = '';
			if ( isset( $json_body['contents'] ) && is_array( $json_body['contents'] ) ) {
				foreach ( $json_body['contents'] as $content_item ) {
					if ( isset( $content_item['parts'] ) && is_array( $content_item['parts'] ) ) {
						foreach ( $content_item['parts'] as $part ) {
							if ( is_array( $part ) && isset( $part['text'] ) ) {
								$prompt .= $part['text'] . ' ';
							} elseif ( is_string( $part ) ) {
								$prompt .= $part . ' ';
							}
						}
					}
				}
			} elseif ( isset( $json_body['prompt'] ) ) {
				$prompt = is_string( $json_body['prompt'] ) ? $json_body['prompt'] : wp_json_encode( $json_body['prompt'] );
			} elseif ( isset( $json_body['messages'] ) && is_array( $json_body['messages'] ) ) {
				foreach ( $json_body['messages'] as $msg ) {
					if ( isset( $msg['content'] ) && is_string( $msg['content'] ) ) {
						$prompt .= $msg['content'] . ' ';
					}
				}
			}
			$prompt = trim( $prompt );

			if ( empty( $prompt ) ) {
				$prompt = ! empty( $body ) ? ( is_string( $body ) ? $body : wp_json_encode( $body ) ) : 'AI generation request';
			}

			$requested_model = '';
			if ( preg_match( '#/models/([^:]+)#', $url, $matches ) ) {
				$requested_model = $matches[1];
			}

			// Respect configured timeout or incoming caller timeout (safe for Gemini 4 reasoning models).
			$default_timeout  = max( 15, intval( $settings->get( 'request_timeout_sec', 45 ) ) );
			$incoming_timeout = isset( $parsed_args['timeout'] ) ? intval( $parsed_args['timeout'] ) : 0;
			$effective_timeout = $incoming_timeout > 0 ? max( 15, min( 120, $incoming_timeout ) ) : $default_timeout;

			$effective_model = $settings->get_effective_model();
			$options         = array(
				'client_source' => 'third_party_intercepted',
				'model'         => ! empty( $effective_model ) ? $effective_model : $requested_model,
				'timeout'       => $effective_timeout,
			);

			if ( is_array( $json_body ) && ! empty( $json_body ) ) {
				$options['raw_payload'] = $json_body;
			}

			// Respect API key passed by third-party caller via x-goog-api-key header or URL query param.
			if ( isset( $parsed_args['headers'] ) && is_array( $parsed_args['headers'] ) ) {
				foreach ( $parsed_args['headers'] as $h_name => $h_val ) {
					if ( 'x-goog-api-key' === strtolower( (string) $h_name ) && is_string( $h_val ) && ! empty( $h_val ) ) {
						$options['api_key'] = sanitize_text_field( $h_val );
						break;
					}
				}
			}
			if ( empty( $options['api_key'] ) && preg_match( '#[?&]key=([^&]+)#', $url, $key_matches ) ) {
				$incoming_key = sanitize_text_field( rawurldecode( $key_matches[1] ) );
				if ( ! empty( $incoming_key ) ) {
					$options['api_key'] = $incoming_key;
				}
			}

			if ( isset( $json_body['generationConfig']['temperature'] ) ) {
				$options['temperature'] = floatval( $json_body['generationConfig']['temperature'] );
			}
			if ( isset( $json_body['generationConfig']['maxOutputTokens'] ) ) {
				$options['max_tokens'] = intval( $json_body['generationConfig']['maxOutputTokens'] );
			}

			$result = Failover_Router::execute( $prompt, $options );

			if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
				$err_msg     = is_wp_error( $result ) ? $result->get_error_message() : 'Failover exhausted across all models.';
				$status_code = 503;
				if ( is_wp_error( $result ) && is_array( $result->get_error_data() ) && ! empty( $result->get_error_data()['status_code'] ) ) {
					$status_code = intval( $result->get_error_data()['status_code'] );
				}
				return array(
					'response' => array(
						'code'    => $status_code,
						'message' => get_status_header_desc( $status_code ),
					),
					'headers'  => array(
						'content-type' => 'application/json; charset=UTF-8',
					),
					'body'     => wp_json_encode(
						array(
							'error' => array(
								'code'    => $status_code,
								'message' => $err_msg,
								'status'  => 'UNAVAILABLE',
							),
						)
					),
					'cookies'  => array(),
				);
			}

			$simulated_body = isset( $result['raw'] ) && is_array( $result['raw'] ) ? wp_json_encode( $result['raw'] ) : wp_json_encode(
				array(
					'candidates'    => array(
						array(
							'content'      => array(
								'parts' => array(
									array( 'text' => isset( $result['text'] ) ? $result['text'] : '' ),
								),
								'role'  => 'model',
							),
							'finishReason' => 'STOP',
						),
					),
					'usageMetadata' => array(
						'promptTokenCount'     => isset( $result['usage']['prompt_tokens'] ) ? intval( $result['usage']['prompt_tokens'] ) : 0,
						'thoughtsTokenCount'   => isset( $result['usage']['thoughts_tokens'] ) ? intval( $result['usage']['thoughts_tokens'] ) : 0,
						'candidatesTokenCount' => isset( $result['usage']['response_tokens'] ) ? intval( $result['usage']['response_tokens'] ) : 0,
						'totalTokenCount'      => isset( $result['usage']['total_tokens'] ) ? intval( $result['usage']['total_tokens'] ) : 0,
					),
				)
			);

			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'headers'  => array(
					'content-type' => 'application/json; charset=UTF-8',
				),
				'body'     => $simulated_body,
				'cookies'  => array(),
			);
		} catch ( \Throwable $e ) {
			return $preempt;
		}
	}

	/**
	 * Handle direct filter calls from 3rd party plugins.
	 *
	 * @param mixed        $default_or_result Default filter value.
	 * @param string|array $args              Prompt string or options array.
	 * @return string|array|WP_Error
	 */
	public function handle_plugin_filter_call( $default_or_result, $args = array() ) {
		try {
			$prompt  = '';
			$options = array();

			if ( is_string( $args ) ) {
				$prompt = $args;
			} elseif ( is_array( $args ) ) {
				$prompt  = isset( $args['prompt'] ) ? $args['prompt'] : ( isset( $args['content'] ) ? $args['content'] : '' );
				$options = $args;
			}

			if ( empty( $prompt ) ) {
				return $default_or_result;
			}

			$result = Failover_Router::execute( $prompt, $options );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return isset( $result['text'] ) ? $result['text'] : $result;
		} catch ( \Throwable $e ) {
			return $default_or_result;
		}
	}
}
