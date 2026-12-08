<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\TextToSpeechConversion\Contracts\TextToSpeechConversionModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use YukDigitalz\AIConnectorGoogle\Settings;
use YukDigitalz\AIConnectorGoogle\Telemetry_Logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Failover_Tts_Model
 *
 * WordPress 7.0+ Core AI Client TextToSpeechConversionModelInterface for Gemini TTS models
 * (e.g. gemini-3.8-flash-tts, gemini-2.5-flash-preview-tts). Wraps returned raw PCM into
 * a playable WAV container with multi-key rotation and Telemetry logging.
 *
 * @since 2.2.0
 */
class Failover_Tts_Model extends AbstractApiBasedModel implements TextToSpeechConversionModelInterface {

	/**
	 * Default prebuilt Gemini voice.
	 */
	const DEFAULT_VOICE = 'Kore';

	/**
	 * Default PCM sample rate in Hz.
	 */
	const DEFAULT_SAMPLE_RATE = 24000;

	/**
	 * Use Google's X-Goog-Api-Key header authentication.
	 *
	 * @return RequestAuthenticationInterface
	 */
	public function getRequestAuthentication(): RequestAuthenticationInterface {
		$request_auth = parent::getRequestAuthentication();
		if ( ! $request_auth instanceof ApiKeyRequestAuthentication ) {
			return $request_auth;
		}
		return new Google_Request_Auth( $request_auth->getApiKey() );
	}

	/**
	 * Convert text prompt to speech (audio/wav) with multi-key rotation and telemetry.
	 *
	 * @param list<Message> $prompt Prompt messages.
	 * @return GenerativeAiResult
	 */
	public function convertTextToSpeechResult( array $prompt ): GenerativeAiResult {
		$model_id         = $this->metadata()->getId();
		$params           = $this->prepare_convert_params( $prompt );
		$prompt_text      = isset( $params['contents'][0]['parts'][0]['text'] ) ? (string) $params['contents'][0]['parts'][0]['text'] : '';
		$http_transporter = $this->getHttpTransporter();
		$all_keys         = $this->resolve_key_pool();
		$start_time       = microtime( true );
		$last_response    = null;
		$attempts         = 0;

		foreach ( $all_keys as $api_key ) {
			$attempts++;
			$request = new Request(
				HttpMethodEnum::POST(),
				Yukdiconfo_Google_Provider::url( 'models/' . rawurlencode( $model_id ) . ':generateContent' ),
				array( 'Content-Type' => 'application/json' ),
				$params,
				$this->getRequestOptions()
			);

			if ( ! empty( $api_key ) ) {
				$auth    = new Google_Request_Auth( $api_key );
				$request = $auth->authenticateRequest( $request );
			} else {
				$request = $this->getRequestAuthentication()->authenticateRequest( $request );
			}

			$response      = $http_transporter->send( $request );
			$last_response = $response;
			$status_code   = $response->getStatusCode();

			if ( $status_code >= 200 && $status_code < 300 ) {
				$result     = $this->parse_response_to_result( $response );
				$latency_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

				Telemetry_Logger::log(
					array(
						'provider'          => 'gemini',
						'requested_model'   => $model_id,
						'resolved_model'    => $model_id,
						'status_code'       => $status_code,
						'is_success'        => 1,
						'is_failover'       => $attempts > 1 ? 1 : 0,
						'failover_attempts' => $attempts,
						'latency_ms'        => $latency_ms,
						'prompt_tokens'     => $result->getTokenUsage()->getPromptTokens(),
						'response_tokens'   => $result->getTokenUsage()->getCompletionTokens(),
						'request_preview'   => $prompt_text,
						'response_preview'  => '[Generated Audio: audio/wav]',
						'client_source'     => Telemetry_Logger::detect_caller( 'wp_ai_client_tts' ),
					)
				);

				return $result;
			}

			if ( ! in_array( $status_code, array( 429, 401, 403 ), true ) ) {
				break;
			}
		}

		$latency_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );
		Telemetry_Logger::log(
			array(
				'provider'          => 'gemini',
				'requested_model'   => $model_id,
				'resolved_model'    => $model_id,
				'status_code'       => $last_response ? $last_response->getStatusCode() : 500,
				'is_success'        => 0,
				'is_failover'       => $attempts > 1 ? 1 : 0,
				'failover_attempts' => $attempts,
				'latency_ms'        => $latency_ms,
				'request_preview'   => $prompt_text,
				'client_source'     => Telemetry_Logger::detect_caller( 'wp_ai_client_tts' ),
			)
		);

		ResponseUtil::throwIfNotSuccessful( $last_response );
		return $this->parse_response_to_result( $last_response );
	}

	/**
	 * Build Gemini TTS generateContent payload.
	 *
	 * @param list<Message> $prompt Prompt messages.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException If prompt text is empty.
	 */
	protected function prepare_convert_params( array $prompt ): array {
		$config = $this->getConfig();
		$voice  = $config->getOutputSpeechVoice();
		if ( null === $voice || '' === $voice ) {
			$voice = self::DEFAULT_VOICE;
		}

		$text = '';
		foreach ( $prompt as $message ) {
			foreach ( $message->getParts() as $part ) {
				$part_text = $part->getText();
				if ( null !== $part_text ) {
					$text .= ( '' === $text ? '' : "\n" ) . $part_text;
				}
			}
		}

		if ( '' === trim( $text ) ) {
			throw new InvalidArgumentException( 'The prompt must contain text to convert to speech.' );
		}

		$generation_config = array(
			'responseModalities' => array( 'AUDIO' ),
			'speechConfig'       => array(
				'voiceConfig' => array(
					'prebuiltVoiceConfig' => array(
						'voiceName' => $voice,
					),
				),
			),
		);

		$params = array(
			'contents' => array(
				array(
					'parts' => array(
						array( 'text' => $text ),
					),
				),
			),
		);

		foreach ( $config->getCustomOptions() as $key => $value ) {
			if ( strpos( $key, 'generationConfig.' ) === 0 ) {
				$sub_key                       = substr( $key, strlen( 'generationConfig.' ) );
				$generation_config[ $sub_key ] = $value;
			} else {
				$params[ $key ] = $value;
			}
		}

		$params['generationConfig'] = $generation_config;
		return $params;
	}

	/**
	 * Parse Gemini TTS response and wrap raw PCM audio into a standard WAV file.
	 *
	 * @param Response $response HTTP response DTO.
	 * @return GenerativeAiResult
	 * @throws ResponseException On missing or malformed audio payload.
	 */
	protected function parse_response_to_result( Response $response ): GenerativeAiResult {
		$data  = $response->getData();
		$parts = isset( $data['candidates'][0]['content']['parts'] ) && is_array( $data['candidates'][0]['content']['parts'] )
			? $data['candidates'][0]['content']['parts']
			: null;

		if ( null === $parts ) {
			throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'candidates[0].content.parts' );
		}

		$inline_audio = null;
		foreach ( $parts as $part ) {
			if ( is_array( $part ) && isset( $part['inlineData']['data'] ) && is_string( $part['inlineData']['data'] ) ) {
				$mime         = isset( $part['inlineData']['mimeType'] ) && is_string( $part['inlineData']['mimeType'] )
					? $part['inlineData']['mimeType']
					: 'audio/L16;codec=pcm;rate=' . self::DEFAULT_SAMPLE_RATE;
				$inline_audio = array(
					'data'     => $part['inlineData']['data'],
					'mimeType' => $mime,
				);
				break;
			}
		}

		if ( null === $inline_audio ) {
			throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'candidates[0].content.parts[0].inlineData' );
		}

		$pcm = base64_decode( $inline_audio['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $pcm ) {
			throw ResponseException::fromInvalidData( esc_html( $this->providerMetadata()->getName() ), 'candidates[0].content.parts[0].inlineData.data', 'The audio data could not be base64-decoded.' );
		}

		$sample_rate = self::DEFAULT_SAMPLE_RATE;
		if ( preg_match( '/rate=(\d+)/i', $inline_audio['mimeType'], $m ) && (int) $m[1] > 0 ) {
			$sample_rate = (int) $m[1];
		}

		$wav        = $this->wrap_pcm_in_wav( $pcm, $sample_rate );
		$audio_file = new File( 'data:audio/wav;base64,' . base64_encode( $wav ), 'audio/wav' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$message    = new Message( MessageRoleEnum::model(), array( new MessagePart( $audio_file ) ) );
		$candidate  = new Candidate( $message, FinishReasonEnum::stop() );

		$usage        = isset( $data['usageMetadata'] ) && is_array( $data['usageMetadata'] ) ? $data['usageMetadata'] : array();
		$prompt_tok   = isset( $usage['promptTokenCount'] ) ? (int) $usage['promptTokenCount'] : 0;
		$response_tok = isset( $usage['candidatesTokenCount'] ) ? (int) $usage['candidatesTokenCount'] : 0;
		$total_tok    = isset( $usage['totalTokenCount'] ) ? (int) $usage['totalTokenCount'] : ( $prompt_tok + $response_tok );
		$token_usage  = new TokenUsage( $prompt_tok, $response_tok, $total_tok );

		return new GenerativeAiResult(
			'yukdiconfo-tts-' . wp_generate_uuid4(),
			array( $candidate ),
			$token_usage,
			$this->providerMetadata(),
			$this->metadata()
		);
	}

	/**
	 * Prepend a 44-byte RIFF/WAVE PCM header (16-bit mono) to raw PCM bytes.
	 *
	 * @param string $pcm         Raw 16-bit signed little-endian PCM data.
	 * @param int    $sample_rate Sample rate in Hz.
	 * @return string Complete WAV binary.
	 */
	protected function wrap_pcm_in_wav( string $pcm, int $sample_rate ): string {
		$channels        = 1;
		$bits_per_sample = 16;
		$byte_rate       = $sample_rate * $channels * ( $bits_per_sample / 8 );
		$block_align     = $channels * ( $bits_per_sample / 8 );
		$data_size       = strlen( $pcm );
		$chunk_size      = 36 + $data_size;

		$header = pack(
			'A4VA4A4VvvVVvvA4V',
			'RIFF',
			$chunk_size,
			'WAVE',
			'fmt ',
			16,
			1,
			$channels,
			$sample_rate,
			(int) $byte_rate,
			(int) $block_align,
			$bits_per_sample,
			'data',
			$data_size
		);

		return $header . $pcm;
	}

	/**
	 * Resolve API key pool for multi-key rotation.
	 *
	 * @return array<int, string>
	 */
	private function resolve_key_pool(): array {
		$keys         = array();
		$request_auth = parent::getRequestAuthentication();
		if ( $request_auth instanceof ApiKeyRequestAuthentication ) {
			$auth_key = trim( $request_auth->getApiKey() );
			if ( ! empty( $auth_key ) ) {
				$keys[] = $auth_key;
			}
		}

		foreach ( Settings::get_instance()->get_all_gemini_api_keys() as $k ) {
			if ( ! empty( $k ) && ! in_array( $k, $keys, true ) ) {
				$keys[] = $k;
			}
		}

		return ! empty( $keys ) ? $keys : array( '' );
	}
}
