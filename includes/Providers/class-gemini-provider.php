<?php
namespace YukDigitalz\AIConnectorGoogle\Providers;

use YukDigitalz\AIConnectorGoogle\Settings;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Gemini_Provider
 *
 * Google Gemini API Connector implementation supporting Gemini 4 & Gemini 3 series,
 * header-based authentication (x-goog-api-key), thinkingConfig (thinkingLevel),
 * structured outputs, tools/grounding, and multi-part reasoning response parsing.
 */
class Gemini_Provider implements Provider_Interface {

	/**
	 * Base API URL for Google Generative Language API.
	 */
	// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Dedicated Google Gemini API provider connector and failover engine.
	const API_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

	/**
	 * Get Provider ID.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'gemini';
	}

	/**
	 * Get Provider Name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Google Gemini';
	}

	/**
	 * Get active API Key.
	 *
	 * @param string|null $override_key Optional key override.
	 * @return string
	 */
	private function get_api_key( $override_key = null ) {
		if ( ! empty( $override_key ) ) {
			return trim( (string) $override_key );
		}

		$settings = Settings::get_instance();
		return $settings->get_gemini_api_key();
	}

	/**
	 * Clean model ID string (strip 'models/' prefix if present).
	 *
	 * @param string $model Model identifier.
	 * @return string
	 */
	public static function clean_model_id( $model ) {
		$model = trim( (string) $model );
		if ( strpos( $model, 'models/' ) === 0 ) {
			return substr( $model, 7 );
		}
		return $model;
	}

	/**
	 * Send generation request to Gemini model.
	 *
	 * @param string $prompt  User prompt text.
	 * @param string $model   Model identifier.
	 * @param array  $options Optional generation overrides.
	 * @return array|WP_Error
	 */
	public function generate( $prompt, $model, array $options = array() ) {
		$api_key = isset( $options['api_key'] ) ? trim( (string) $options['api_key'] ) : $this->get_api_key();

		if ( empty( $api_key ) ) {
			return new WP_Error(
				'yukdiconfo_missing_key',
				__( 'Google Gemini API Key is not configured. Please add your API key in Settings or wp-config.php.', 'yukdigitalz-connector-for-google-ai' ),
				array( 'status_code' => 401 )
			);
		}

		$cleaned_model = self::clean_model_id( $model );
		if ( empty( $cleaned_model ) ) {
			$cleaned_model = Settings::DEFAULT_PRIMARY_MODEL;
		}

		$settings           = Settings::get_instance();
		$timeout            = isset( $options['timeout'] ) ? max( 5, intval( $options['timeout'] ) ) : intval( $settings->get( 'request_timeout_sec', 45 ) );
		$temperature        = isset( $options['temperature'] ) ? floatval( $options['temperature'] ) : floatval( $settings->get( 'default_temperature', 1.0 ) );
		$top_p              = isset( $options['top_p'] ) ? floatval( $options['top_p'] ) : floatval( $settings->get( 'default_top_p', 0.95 ) );
		$max_tokens         = isset( $options['max_tokens'] ) ? intval( $options['max_tokens'] ) : intval( $settings->get( 'default_max_tokens', 8192 ) );
		$system_instruction = isset( $options['system_instruction'] ) ? (string) $options['system_instruction'] : (string) $settings->get( 'system_instruction', '' );
		$thinking_level     = isset( $options['thinking_level'] ) ? sanitize_key( $options['thinking_level'] ) : sanitize_key( (string) $settings->get( 'thinking_level', 'default' ) );

		// Construct payload (preserve raw_payload from 3rd party plugins if available).
		if ( isset( $options['raw_payload'] ) && is_array( $options['raw_payload'] ) && ! empty( $options['raw_payload'] ) ) {
			$payload = $options['raw_payload'];
		} else {
			$generation_config = array(
				'temperature'     => $temperature,
				'topP'            => $top_p,
				'maxOutputTokens' => $max_tokens,
			);

			// Attach thinkingConfig.thinkingLevel for supported Gemini 4 / Gemini 3 models.
			$valid_levels = array( 'low', 'medium', 'high', 'xhigh' );
			if ( in_array( $thinking_level, $valid_levels, true ) && Settings::model_supports_thinking_level( $cleaned_model ) ) {
				// Models without xhigh support safely downgrade xhigh -> high.
				if ( 'xhigh' === $thinking_level && ! in_array( $cleaned_model, array( 'gemini-4-neon', 'gemini-4-hydrogen' ), true ) ) {
					$thinking_level = 'high';
				}
				$generation_config['thinkingConfig'] = array(
					'thinkingLevel' => $thinking_level,
				);
			}

			// Optional Structured Output (JSON Mode / Schema).
			if ( ! empty( $options['response_mime_type'] ) && is_string( $options['response_mime_type'] ) ) {
				$generation_config['responseMimeType'] = sanitize_text_field( $options['response_mime_type'] );
			}
			if ( ! empty( $options['response_schema'] ) && is_array( $options['response_schema'] ) ) {
				$generation_config['responseSchema'] = $options['response_schema'];
			}

			$payload = array(
				'contents'         => array(
					array(
						'role'  => 'user',
						'parts' => array(
							array(
								'text' => (string) $prompt,
							),
						),
					),
				),
				'generationConfig' => $generation_config,
			);

			// Add system instruction if present.
			if ( ! empty( trim( $system_instruction ) ) ) {
				$payload['system_instruction'] = array(
					'parts' => array(
						array(
							'text' => trim( $system_instruction ),
						),
					),
				);
			}

			// Optional tools (e.g. Google Search Grounding: array( array( 'google_search' => new \stdClass() ) ) ).
			if ( ! empty( $options['tools'] ) && is_array( $options['tools'] ) ) {
				$payload['tools'] = $options['tools'];
			}
		}

		// Use header-based authentication (x-goog-api-key) rather than query string to prevent key leakage in access logs.
		$endpoint_url = self::API_BASE_URL . '/models/' . rawurlencode( $cleaned_model ) . ':generateContent';

		$start_time = microtime( true );

		\YukDigitalz\AIConnectorGoogle\Engine\Compatibility_Bridge::set_internal_call( true );

		$response = wp_remote_post(
			$endpoint_url,
			array(
				'timeout'     => $timeout,
				'headers'     => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $api_key,
					'User-Agent'     => 'WordPress/yukdigitalz-connector-for-google-ai/' . YUKDICONFO_VERSION,
				),
				'body'        => wp_json_encode( $payload ),
				'data_format' => 'body',
				'sslverify'   => true,
			)
		);

		\YukDigitalz\AIConnectorGoogle\Engine\Compatibility_Bridge::set_internal_call( false );

		$latency_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'yukdiconfo_http_error',
				$response->get_error_message(),
				array(
					'status_code' => 0,
					'latency_ms'  => $latency_ms,
					'model'       => $cleaned_model,
				)
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body, true );

		if ( 200 !== $status_code ) {
			$error_message = __( 'Unknown error from Gemini API', 'yukdigitalz-connector-for-google-ai' );
			$error_status  = 'ERROR';

			if ( isset( $data['error']['message'] ) ) {
				$error_message = $data['error']['message'];
			}
			if ( isset( $data['error']['status'] ) ) {
				$error_status = $data['error']['status'];
			}

			return new WP_Error(
				'yukdiconfo_api_error_' . $status_code,
				$error_message,
				array(
					'status_code'  => $status_code,
					'api_status'   => $error_status,
					'latency_ms'   => $latency_ms,
					'model'        => $cleaned_model,
					'raw_response' => $data,
				)
			);
		}

		// Parse multi-part response safely, separating internal thought parts from final answer text.
		$text_chunks    = array();
		$thought_chunks = array();

		if ( isset( $data['candidates'][0]['content']['parts'] ) && is_array( $data['candidates'][0]['content']['parts'] ) ) {
			foreach ( $data['candidates'][0]['content']['parts'] as $part ) {
				if ( ! is_array( $part ) || ! isset( $part['text'] ) ) {
					continue;
				}
				if ( ! empty( $part['thought'] ) ) {
					$thought_chunks[] = (string) $part['text'];
				} else {
					$text_chunks[] = (string) $part['text'];
				}
			}
		}

		$generated_text = implode( '', $text_chunks );
		$thoughts_text  = implode( "\n", $thought_chunks );

		// Token usage metadata (including reasoning/thoughts tokens for Gemini 4 & 3).
		$prompt_tokens   = isset( $data['usageMetadata']['promptTokenCount'] ) ? intval( $data['usageMetadata']['promptTokenCount'] ) : 0;
		$thoughts_tokens = isset( $data['usageMetadata']['thoughtsTokenCount'] ) ? intval( $data['usageMetadata']['thoughtsTokenCount'] ) : 0;
		$response_tokens = isset( $data['usageMetadata']['candidatesTokenCount'] ) ? intval( $data['usageMetadata']['candidatesTokenCount'] ) : 0;
		$total_tokens    = isset( $data['usageMetadata']['totalTokenCount'] ) ? intval( $data['usageMetadata']['totalTokenCount'] ) : ( $prompt_tokens + $thoughts_tokens + $response_tokens );

		return array(
			'success'     => true,
			'text'        => $generated_text,
			'thoughts'    => $thoughts_text,
			'model'       => $cleaned_model,
			'provider'    => 'gemini',
			'status_code' => 200,
			'latency_ms'  => $latency_ms,
			'usage'       => array(
				'prompt_tokens'   => $prompt_tokens,
				'thoughts_tokens' => $thoughts_tokens,
				'response_tokens' => $response_tokens,
				'total_tokens'    => $total_tokens,
			),
			'raw'         => $data,
		);
	}

	/**
	 * Fetch available models dynamically from Google Gemini API.
	 *
	 * @param string|null $api_key Optional API key override.
	 * @return array|WP_Error
	 */
	public function fetch_available_models( $api_key = null ) {
		$key = $this->get_api_key( $api_key );

		if ( empty( $key ) ) {
			return new WP_Error( 'yukdiconfo_missing_key', __( 'Cannot fetch models: Gemini API key is missing.', 'yukdigitalz-connector-for-google-ai' ) );
		}

		$url = add_query_arg(
			array( 'pageSize' => 1000 ),
			self::API_BASE_URL . '/models'
		);

		\YukDigitalz\AIConnectorGoogle\Engine\Compatibility_Bridge::set_internal_call( true );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 20,
				'headers'   => array(
					'x-goog-api-key' => $key,
					'User-Agent'     => 'WordPress/yukdigitalz-connector-for-google-ai/' . YUKDICONFO_VERSION,
				),
				'sslverify' => true,
			)
		);

		\YukDigitalz\AIConnectorGoogle\Engine\Compatibility_Bridge::set_internal_call( false );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body, true );

		if ( 200 !== $status_code ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Failed to fetch models from Gemini API.', 'yukdigitalz-connector-for-google-ai' );
			return new WP_Error( 'yukdiconfo_fetch_failed', $msg, array( 'status_code' => $status_code ) );
		}

		$retired_ids = array_keys( Settings::get_retired_models_map() );
		$models_list = array();

		if ( isset( $data['models'] ) && is_array( $data['models'] ) ) {
			foreach ( $data['models'] as $m ) {
				$methods = isset( $m['supportedGenerationMethods'] ) ? (array) $m['supportedGenerationMethods'] : array();
				if ( ! in_array( 'generateContent', $methods, true ) ) {
					continue;
				}

				$raw_id = isset( $m['name'] ) && ! empty( $m['name'] ) ? $m['name'] : ( isset( $m['baseModelId'] ) ? $m['baseModelId'] : '' );
				$id     = self::clean_model_id( $raw_id );
				if ( empty( $id ) ) {
					continue;
				}

				$display_name = isset( $m['displayName'] ) ? $m['displayName'] : $id;
				$description  = isset( $m['description'] ) ? $m['description'] : '';
				$is_retired   = in_array( $id, $retired_ids, true );

				$family = 'Google AI Studio';
				if ( strpos( $id, 'gemini-4' ) === 0 ) {
					$family = 'Gemini 4';
				} elseif ( strpos( $id, 'gemini-3' ) === 0 ) {
					$family = 'Gemini 3';
				} elseif ( strpos( $id, 'gemini-2' ) === 0 ) {
					$family = 'Gemini 2 (Legacy)';
				} elseif ( strpos( $id, 'gemma-' ) === 0 ) {
					$family = 'Gemma';
				}

				$speed = 'Fast';
				if ( strpos( $id, 'hydrogen' ) !== false || strpos( $id, 'argon' ) !== false || strpos( $id, 'flash' ) !== false ) {
					$speed = 'Ultra Fast';
				} elseif ( strpos( $id, 'carbon' ) !== false ) {
					$speed = 'Standard';
				}

				$tag = 'Live API Model';
				if ( $is_retired ) {
					$tag = 'Deprecated / Legacy';
				} elseif ( 'gemini-4-hydrogen' === $id ) {
					$tag = 'Recommended Default';
				} elseif ( strpos( $id, 'gemini-4-' ) === 0 ) {
					$tag = 'Gemini 4 Frontier';
				} elseif ( strpos( $id, '-preview' ) !== false ) {
					$tag = 'Preview';
				} elseif ( strpos( $id, '-exp' ) !== false ) {
					$tag = 'Experimental';
				}

				$models_list[ $id ] = array(
					'id'                => $id,
					'name'              => $display_name,
					'family'            => $family,
					'description'       => $description,
					'tag'               => $tag,
					'speed'             => $speed,
					'category'          => $family,
					'input_limit'       => isset( $m['inputTokenLimit'] ) ? intval( $m['inputTokenLimit'] ) : 0,
					'output_limit'      => isset( $m['outputTokenLimit'] ) ? intval( $m['outputTokenLimit'] ) : 0,
					'supports_thinking' => Settings::model_supports_thinking_level( $id ),
					'is_deprecated'     => $is_retired,
				);
			}
		}

		// Sort models: Gemini 4 element tiers first, then Gemini 3, then newer versions, with preview/exp/deprecated last.
		$gemini4_order = array(
			'gemini-4-hydrogen' => 1,
			'gemini-4-argon'    => 2,
			'gemini-4-neon'     => 3,
			'gemini-4-carbon'   => 4,
		);

		uasort(
			$models_list,
			function ( $a, $b ) use ( $gemini4_order ) {
				$a_id = $a['id'];
				$b_id = $b['id'];

				// Push deprecated models to the bottom.
				if ( ! empty( $a['is_deprecated'] ) && empty( $b['is_deprecated'] ) ) {
					return 1;
				}
				if ( ! empty( $b['is_deprecated'] ) && empty( $a['is_deprecated'] ) ) {
					return -1;
				}

				// Prioritize Gemini 4 flagship models at the very top.
				$a_g4 = isset( $gemini4_order[ $a_id ] ) ? $gemini4_order[ $a_id ] : 99;
				$b_g4 = isset( $gemini4_order[ $b_id ] ) ? $gemini4_order[ $b_id ] : 99;
				if ( $a_g4 !== $b_g4 ) {
					return $a_g4 - $b_g4;
				}

				// Push experimental/preview after stable releases.
				$a_exp = ( strpos( $a_id, '-exp' ) !== false || strpos( $a_id, '-preview' ) !== false );
				$b_exp = ( strpos( $b_id, '-exp' ) !== false || strpos( $b_id, '-preview' ) !== false );
				if ( $a_exp !== $b_exp ) {
					return $a_exp ? 1 : -1;
				}

				// Gemini models before non-Gemini (e.g. Gemma).
				$a_gem = ( strpos( $a_id, 'gemini-' ) === 0 );
				$b_gem = ( strpos( $b_id, 'gemini-' ) === 0 );
				if ( $a_gem !== $b_gem ) {
					return $a_gem ? -1 : 1;
				}

				$a_match = preg_match( '/^gemini-([0-9.]+)(-[a-z0-9-]+)?$/', $a_id, $a_matches );
				$b_match = preg_match( '/^gemini-([0-9.]+)(-[a-z0-9-]+)?$/', $b_id, $b_matches );

				if ( $a_match && $b_match ) {
					$cmp = version_compare( $b_matches[1], $a_matches[1] );
					if ( 0 !== $cmp ) {
						return $cmp;
					}
				}

				return strcmp( $a_id, $b_id );
			}
		);

		return $models_list;
	}

	/**
	 * Test API connection and measure latency.
	 *
	 * @param string|null $api_key Optional API key override.
	 * @return array
	 */
	public function test_connection( $api_key = null ) {
		$key = $this->get_api_key( $api_key );

		if ( empty( $key ) ) {
			return array(
				'success' => false,
				'message' => __( 'Google Gemini API Key is not configured. Please add your key in Settings, wp-config.php, or WordPress Connectors.', 'yukdigitalz-connector-for-google-ai' ),
				'latency' => 0,
			);
		}

		$models = $this->fetch_available_models( $key );
		if ( is_wp_error( $models ) ) {
			return array(
				'success' => false,
				'message' => $models->get_error_message(),
				'latency' => 0,
			);
		}

		$settings     = Settings::get_instance();
		$target_model = $settings->get_effective_model();
		if ( empty( $target_model ) ) {
			$target_model = Settings::DEFAULT_PRIMARY_MODEL;
		}

		$test_options = array(
			'api_key'        => $key,
			'max_tokens'     => 128,
			'thinking_level' => 'low',
			'timeout'        => 20,
		);

		$test_result = $this->generate(
			'Respond with the single word: READY',
			$target_model,
			$test_options
		);

		if ( is_wp_error( $test_result ) && Settings::DEFAULT_PRIMARY_MODEL !== $target_model ) {
			$test_result = $this->generate(
				'Respond with the single word: READY',
				Settings::DEFAULT_PRIMARY_MODEL,
				$test_options
			);
		}

		if ( is_wp_error( $test_result ) ) {
			return array(
				'success'      => false,
				'message'      => $test_result->get_error_message(),
				'latency'      => 0,
				'models_found' => is_array( $models ) ? count( $models ) : 0,
			);
		}

		return array(
			'success'      => true,
			'message'      => __( 'Google Gemini API connection is valid and healthy!', 'yukdigitalz-connector-for-google-ai' ),
			'latency'      => isset( $test_result['latency_ms'] ) ? $test_result['latency_ms'] : 0,
			'model_used'   => isset( $test_result['model'] ) ? $test_result['model'] : $target_model,
			'models_found' => is_array( $models ) ? count( $models ) : 0,
		);
	}
}
