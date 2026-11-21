<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use YukDigitalz\AIConnectorGoogle\Engine\Failover_Router;
use YukDigitalz\AIConnectorGoogle\Settings;
use YukDigitalz\AIConnectorGoogle\Providers\Provider_Factory;

/**
 * Universal Global Function to generate Google AI text with Gemini model auto-failover & key rotation.
 *
 * Example:
 * $response = yukdiconfo_generate( 'Write a compelling product summary.', array( 'thinking_level' => 'medium' ) );
 * if ( ! is_wp_error( $response ) ) {
 *     echo $response['text'];
 *     echo 'Model: ' . $response['resolved_model'];
 * }
 *
 * @param string $prompt  Prompt string.
 * @param array  $options Optional custom generation parameters (model, temperature, top_p, max_tokens, thinking_level, system_instruction, response_mime_type, response_schema, tools).
 * @return array|WP_Error Standardized result or WP_Error.
 */
function yukdiconfo_generate( $prompt, array $options = array() ) {
	$prompt = apply_filters( 'yukdiconfo_before_prompt', $prompt, $options );
	return Failover_Router::execute( $prompt, $options );
}

/**
 * Get active primary model ID.
 *
 * @return string e.g. 'gemini-4-hydrogen'
 */
function yukdiconfo_get_active_model() {
	return Settings::get_instance()->get_effective_model();
}

/**
 * Get supported thinking levels for Gemini 4 & Gemini 3 reasoning models.
 *
 * @return array<string, string>
 */
function yukdiconfo_get_thinking_levels() {
	return array(
		'default' => __( 'Model Default (Recommended)', 'yukdigitalz-connector-for-google-ai' ),
		'low'     => __( 'Low (Fastest / Lowest Token Spend)', 'yukdigitalz-connector-for-google-ai' ),
		'medium'  => __( 'Medium (Balanced Reasoning)', 'yukdigitalz-connector-for-google-ai' ),
		'high'    => __( 'High (Deep Reasoning)', 'yukdigitalz-connector-for-google-ai' ),
		'xhigh'   => __( 'Extended High / xHigh (Gemini 4 Neon & Hydrogen)', 'yukdigitalz-connector-for-google-ai' ),
	);
}

/**
 * Get combined list of official presets + dynamically fetched Google Gemini models.
 *
 * @return array
 */
function yukdiconfo_get_all_models() {
	$known   = Settings::get_known_all_models();
	$dynamic = Settings::get_instance()->get( 'cached_dynamic_models', array() );

	if ( is_array( $dynamic ) && ! empty( $dynamic ) ) {
		foreach ( $dynamic as $id => $item ) {
			if ( ! isset( $known[ $id ] ) ) {
				$known[ $id ] = array(
					'name'              => isset( $item['name'] ) ? $item['name'] : $id,
					'provider'          => 'gemini',
					'family'            => isset( $item['family'] ) ? $item['family'] : 'Google AI Studio',
					'tag'               => isset( $item['tag'] ) ? $item['tag'] : 'Live API Model',
					'tier'              => ! empty( $item['is_deprecated'] ) ? 'DEPRECATED' : 'LIVE API',
					'description'       => isset( $item['description'] ) ? $item['description'] : '',
					'speed'             => isset( $item['speed'] ) ? $item['speed'] : 'Fast',
					'input_limit'       => isset( $item['input_limit'] ) ? intval( $item['input_limit'] ) : 0,
					'output_limit'      => isset( $item['output_limit'] ) ? intval( $item['output_limit'] ) : 0,
					'supports_thinking' => ! empty( $item['supports_thinking'] ),
					'is_deprecated'     => ! empty( $item['is_deprecated'] ),
					'category'          => isset( $item['category'] ) ? $item['category'] : 'Google AI Studio',
				);
			}
		}
	}

	return apply_filters( 'yukdiconfo_all_models', $known );
}

/**
 * Helper to test connection to Google Gemini API.
 *
 * @param string|null $api_key Optional API key to test.
 * @return array
 */
function yukdiconfo_test_connection( $api_key = null ) {
	$provider = Provider_Factory::get( 'gemini' );
	if ( ! $provider ) {
		return array(
			'success' => false,
			'message' => __( 'Google Gemini Provider not found.', 'yukdigitalz-connector-for-google-ai' ),
		);
	}

	return $provider->test_connection( $api_key );
}
