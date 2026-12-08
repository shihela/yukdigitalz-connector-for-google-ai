<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Files\Enums\MediaOrientationEnum;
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
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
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
 * Class Failover_Image_Model
 *
 * WordPress 7.0+ Core AI Client ImageGenerationModelInterface for Google Imagen models (:predict)
 * with multi-key rotation on 429/401/403 and Telemetry logging.
 *
 * @since 2.2.0
 */
class Failover_Image_Model extends AbstractApiBasedModel implements ImageGenerationModelInterface {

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
	 * Generate image result with multi-key rotation and telemetry logging.
	 *
	 * @param list<Message> $prompt Prompt messages.
	 * @return GenerativeAiResult
	 */
	public function generateImageResult( array $prompt ): GenerativeAiResult {
		$model_id = $this->metadata()->getId();

		// Delegate Gemini multimodal image models to Failover_Text_Model.
		if ( strpos( $model_id, 'gemini-' ) === 0 ) {
			$multimodal = new Failover_Text_Model( $this->metadata(), $this->providerMetadata() );
			$multimodal->setConfig( $this->getConfig() );
			$multimodal->setHttpTransporter( $this->getHttpTransporter() );
			$multimodal->setRequestAuthentication( $this->getRequestAuthentication() );
			$req_opts = $this->getRequestOptions();
			if ( $req_opts ) {
				$multimodal->setRequestOptions( $req_opts );
			}
			return $multimodal->generateTextResult( $prompt );
		}

		$params           = $this->prepare_generate_image_params( $prompt );
		$expected_mime    = isset( $params['parameters']['outputOptions']['mimeType'] ) ? (string) $params['parameters']['outputOptions']['mimeType'] : 'image/png';
		$prompt_text      = isset( $params['instances'][0]['prompt'] ) ? (string) $params['instances'][0]['prompt'] : '';
		$http_transporter = $this->getHttpTransporter();
		$all_keys         = $this->resolve_key_pool();
		$start_time       = microtime( true );
		$last_response    = null;
		$attempts         = 0;

		foreach ( $all_keys as $api_key ) {
			$attempts++;
			$request = new Request(
				HttpMethodEnum::POST(),
				Yukdiconfo_Google_Provider::url( 'models/' . rawurlencode( $model_id ) . ':predict' ),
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
						'request_preview'   => $prompt_text,
						'response_preview'  => '[Generated Image: ' . $expected_mime . ']',
						'client_source'     => Telemetry_Logger::detect_caller( 'wp_ai_client_image' ),
					)
				);

				return $this->parse_response_to_result( $response, $expected_mime );
			}

			// Rotate key on 429/401/403 if additional keys are available.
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
				'client_source'     => Telemetry_Logger::detect_caller( 'wp_ai_client_image' ),
			)
		);

		ResponseUtil::throwIfNotSuccessful( $last_response );
		return $this->parse_response_to_result( $last_response, $expected_mime );
	}

	/**
	 * Build Imagen :predict payload.
	 *
	 * @param list<Message> $prompt Prompt messages.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException On invalid prompt or config.
	 */
	protected function prepare_generate_image_params( array $prompt ): array {
		$config = $this->getConfig();
		$params = array(
			'instances'  => array(
				array( 'prompt' => $this->extract_single_prompt( $prompt ) ),
			),
			'parameters' => array(
				'sampleCount' => 1,
			),
		);

		$candidate_count = $config->getCandidateCount();
		if ( null !== $candidate_count ) {
			$params['parameters']['sampleCount'] = $candidate_count;
		}

		if ( $config->getOutputFileType() && $config->getOutputFileType()->isRemote() ) {
			throw new InvalidArgumentException( 'Unsupported output file type: Only inline is supported.' );
		}

		$output_mime_type = $config->getOutputMimeType();
		if ( null !== $output_mime_type ) {
			$params['parameters']['outputOptions'] = array( 'mimeType' => $output_mime_type );
		}

		$orientation  = $config->getOutputMediaOrientation();
		$aspect_ratio = $config->getOutputMediaAspectRatio();
		if ( null !== $orientation || null !== $aspect_ratio ) {
			$params['aspectRatio'] = $this->resolve_aspect_ratio( $orientation, $aspect_ratio );
		}

		foreach ( $config->getCustomOptions() as $key => $value ) {
			if ( strpos( $key, 'parameters.' ) === 0 ) {
				$sub_key                           = substr( $key, strlen( 'parameters.' ) );
				$params['parameters'][ $sub_key ] = $value;
			} else {
				$params[ $key ] = $value;
			}
		}

		return $params;
	}

	/**
	 * Extract single user prompt string for Imagen.
	 *
	 * @param list<Message> $messages Prompt messages.
	 * @return string
	 * @throws InvalidArgumentException If prompt is invalid.
	 */
	protected function extract_single_prompt( array $messages ): string {
		if ( count( $messages ) !== 1 || ! $messages[0]->getRole()->isUser() ) {
			throw new InvalidArgumentException( 'The API requires a single user message as prompt.' );
		}

		foreach ( $messages[0]->getParts() as $part ) {
			$text = $part->getText();
			if ( null !== $text && '' !== trim( $text ) ) {
				return $text;
			}
		}

		throw new InvalidArgumentException( 'The API requires a single text message part as prompt.' );
	}

	/**
	 * Map MediaOrientationEnum or explicit aspect ratio string to Imagen aspectRatio.
	 *
	 * @param MediaOrientationEnum|null $orientation  Orientation enum.
	 * @param string|null               $aspect_ratio Explicit aspect ratio.
	 * @return string
	 */
	protected function resolve_aspect_ratio( ?MediaOrientationEnum $orientation, ?string $aspect_ratio ): string {
		if ( null !== $aspect_ratio && '' !== $aspect_ratio ) {
			return $aspect_ratio;
		}
		if ( null !== $orientation ) {
			if ( $orientation->isLandscape() ) {
				return '16:9';
			}
			if ( $orientation->isPortrait() ) {
				return '9:16';
			}
		}
		return '1:1';
	}

	/**
	 * Parse Imagen :predict response into GenerativeAiResult.
	 *
	 * @param Response $response      HTTP response DTO.
	 * @param string   $expected_mime Default MIME type.
	 * @return GenerativeAiResult
	 * @throws ResponseException On malformed response.
	 */
	protected function parse_response_to_result( Response $response, string $expected_mime ): GenerativeAiResult {
		$data = $response->getData();
		if ( ! isset( $data['predictions'] ) || ! is_array( $data['predictions'] ) || empty( $data['predictions'] ) ) {
			throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'predictions' );
		}

		$candidates = array();
		foreach ( $data['predictions'] as $index => $prediction ) {
			if ( ! is_array( $prediction ) ) {
				throw ResponseException::fromInvalidData( esc_html( $this->providerMetadata()->getName() ), 'predictions[' . absint( $index ) . ']', 'The value must be an associative array.' );
			}

			$mime = isset( $prediction['mimeType'] ) && is_string( $prediction['mimeType'] ) ? $prediction['mimeType'] : $expected_mime;

			if ( isset( $prediction['bytesBase64Encoded'] ) && is_string( $prediction['bytesBase64Encoded'] ) ) {
				$file = new File( 'data:' . $mime . ';base64,' . $prediction['bytesBase64Encoded'], $mime );
			} elseif ( isset( $prediction['url'] ) && is_string( $prediction['url'] ) && preg_match( '/^https?:\/\//i', $prediction['url'] ) ) {
				$file = new File( $prediction['url'], $mime );
			} else {
				throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'predictions[' . absint( $index ) . '].bytesBase64Encoded' );
			}

			$message      = new Message( MessageRoleEnum::model(), array( new MessagePart( $file ) ) );
			$candidates[] = new Candidate( $message, FinishReasonEnum::stop() );
		}

		$id = isset( $data['id'] ) && is_string( $data['id'] ) ? $data['id'] : '';

		return new GenerativeAiResult(
			$id,
			$candidates,
			new TokenUsage( 0, 0, 0 ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}

	/**
	 * Resolve active API key pool (AI Client auth key first, followed by YukDigitalz backup pool).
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

		$pool = Settings::get_instance()->get_all_gemini_api_keys();
		foreach ( $pool as $k ) {
			if ( ! empty( $k ) && ! in_array( $k, $keys, true ) ) {
				$keys[] = $k;
			}
		}

		return ! empty( $keys ) ? $keys : array( '' );
	}
}
