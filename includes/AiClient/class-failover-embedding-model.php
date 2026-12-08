<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\EmbeddingGeneration\Contracts\EmbeddingGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Embedding;
use WordPress\AiClient\Results\DTO\EmbeddingResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use YukDigitalz\AIConnectorGoogle\Settings;
use YukDigitalz\AIConnectorGoogle\Telemetry_Logger;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Failover_Embedding_Model
 *
 * WordPress 7.0+ Core AI Client EmbeddingGenerationModelInterface for Google Embedding models
 * (:batchEmbedContents) supporting text & multimodal inputs, auto-chunking (max 100/batch),
 * multi-key rotation on 429/401/403, and Telemetry logging.
 *
 * @since 2.2.0
 */
class Failover_Embedding_Model extends AbstractApiBasedModel implements EmbeddingGenerationModelInterface {

	/**
	 * Maximum batch size supported by Google's batchEmbedContents endpoint.
	 */
	const MAX_BATCH_SIZE = 100;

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
	 * Generate embeddings with automatic chunking, multi-key rotation, and telemetry.
	 *
	 * @param list<MessagePart> $input List of MessagePart inputs.
	 * @return EmbeddingResult
	 */
	public function generateEmbeddingResult( array $input ): EmbeddingResult {
		$model_id         = $this->metadata()->getId();
		$params           = $this->prepare_embedding_params( $input );
		$requests         = $params['requests'];
		$http_transporter = $this->getHttpTransporter();
		$all_keys         = $this->resolve_key_pool();
		$start_time       = microtime( true );
		$results          = array();
		$total_attempts   = 0;

		foreach ( array_chunk( $requests, self::MAX_BATCH_SIZE ) as $chunk ) {
			$chunk_response = null;

			foreach ( $all_keys as $api_key ) {
				$total_attempts++;
				$request = new Request(
					HttpMethodEnum::POST(),
					Yukdiconfo_Google_Provider::url( 'models/' . rawurlencode( $model_id ) . ':batchEmbedContents' ),
					array( 'Content-Type' => 'application/json' ),
					array( 'requests' => $chunk ),
					$this->getRequestOptions()
				);

				if ( ! empty( $api_key ) ) {
					$auth    = new Google_Request_Auth( $api_key );
					$request = $auth->authenticateRequest( $request );
				} else {
					$request = $this->getRequestAuthentication()->authenticateRequest( $request );
				}

				$response       = $http_transporter->send( $request );
				$chunk_response = $response;
				$status_code    = $response->getStatusCode();

				if ( $status_code >= 200 && $status_code < 300 ) {
					break;
				}

				if ( ! in_array( $status_code, array( 429, 401, 403 ), true ) ) {
					break;
				}
			}

			if ( ! $chunk_response || $chunk_response->getStatusCode() < 200 || $chunk_response->getStatusCode() >= 300 ) {
				$latency_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );
				Telemetry_Logger::log(
					array(
						'provider'          => 'gemini',
						'requested_model'   => $model_id,
						'resolved_model'    => $model_id,
						'status_code'       => $chunk_response ? $chunk_response->getStatusCode() : 500,
						'is_success'        => 0,
						'is_failover'       => $total_attempts > 1 ? 1 : 0,
						'failover_attempts' => $total_attempts,
						'latency_ms'        => $latency_ms,
						'client_source'     => Telemetry_Logger::detect_caller( 'wp_ai_client_embedding' ),
					)
				);
				ResponseUtil::throwIfNotSuccessful( $chunk_response );
			}

			$results[] = $this->parse_response_to_embedding_result( $chunk_response, count( $chunk ) );
		}

		$combined   = $this->combine_embedding_results( $results );
		$latency_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );

		Telemetry_Logger::log(
			array(
				'provider'          => 'gemini',
				'requested_model'   => $model_id,
				'resolved_model'    => $model_id,
				'status_code'       => 200,
				'is_success'        => 1,
				'is_failover'       => $total_attempts > count( $results ) ? 1 : 0,
				'failover_attempts' => $total_attempts,
				'latency_ms'        => $latency_ms,
				'prompt_tokens'     => $combined->getTokenUsage()->getPromptTokens(),
				'request_preview'   => sprintf( '[Embedding Batch: %d inputs]', count( $input ) ),
				'response_preview'  => sprintf( '[%d vectors x %d dims]', count( $combined->getEmbeddings() ), $combined->getDimensions() ),
				'client_source'     => Telemetry_Logger::detect_caller( 'wp_ai_client_embedding' ),
			)
		);

		return $combined;
	}

	/**
	 * Build batchEmbedContents payload.
	 *
	 * @param list<MessagePart> $input MessagePart list.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException On invalid input.
	 */
	protected function prepare_embedding_params( array $input ): array {
		if ( empty( $input ) ) {
			throw new InvalidArgumentException( 'The API requires at least one input.' );
		}

		$model_name     = 'models/' . $this->metadata()->getId();
		$dimensions     = $this->getConfig()->getDimensions();
		$custom_options = $this->getConfig()->getCustomOptions();
		$requests       = array();

		foreach ( $input as $index => $part ) {
			$entry = array(
				'model'   => $model_name,
				'content' => array(
					'parts' => array(
						$this->prepare_part_data( $part, (int) $index ),
					),
				),
			);

			if ( null !== $dimensions ) {
				$entry['outputDimensionality'] = $dimensions;
			}

			foreach ( $custom_options as $key => $value ) {
				$entry[ $key ] = $value;
			}

			$requests[] = $entry;
		}

		return array( 'requests' => $requests );
	}

	/**
	 * Convert a single MessagePart to Gemini embedding part array.
	 *
	 * @param mixed $part  MessagePart instance.
	 * @param int   $index Input index.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException On unsupported part.
	 * @throws RuntimeException On missing file data.
	 */
	protected function prepare_part_data( $part, int $index ): array {
		if ( ! $part instanceof MessagePart ) {
			throw new InvalidArgumentException( sprintf( 'Embedding input at index %d must be a MessagePart.', absint( $index ) ) );
		}

		$type = $part->getType();
		if ( ! $type->isText() && ! $type->isFile() ) {
			throw new InvalidArgumentException( sprintf( 'Google embedding input at index %d must be a text or file part.', absint( $index ) ) );
		}

		if ( $type->isText() ) {
			$text = $part->getText();
			if ( null === $text || '' === trim( $text ) ) {
				throw new InvalidArgumentException( sprintf( 'Google embedding input at index %d must contain non-empty text.', absint( $index ) ) );
			}
			return array( 'text' => $text );
		}

		$file = $part->getFile();
		if ( ! $file ) {
			throw new RuntimeException( 'The file typed message part must contain a file.' );
		}

		if ( $file->isRemote() ) {
			return array(
				'fileData' => array(
					'mimeType' => $file->getMimeType(),
					'fileUri'  => $file->getUrl(),
				),
			);
		}

		return array(
			'inlineData' => array(
				'mimeType' => $file->getMimeType(),
				'data'     => $file->getBase64Data(),
			),
		);
	}

	/**
	 * Parse batchEmbedContents response into EmbeddingResult.
	 *
	 * @param Response $response       HTTP response DTO.
	 * @param int      $expected_count Expected number of embeddings.
	 * @return EmbeddingResult
	 * @throws ResponseException On malformed response.
	 */
	protected function parse_response_to_embedding_result( Response $response, int $expected_count ): EmbeddingResult {
		$data = $response->getData();
		if ( ! isset( $data['embeddings'] ) || ! is_array( $data['embeddings'] ) || empty( $data['embeddings'] ) ) {
			throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'embeddings' );
		}

		$embeddings = array();
		foreach ( $data['embeddings'] as $index => $emb_data ) {
			if ( ! is_array( $emb_data ) || ! isset( $emb_data['values'] ) || ! is_array( $emb_data['values'] ) ) {
				throw ResponseException::fromInvalidData( esc_html( $this->providerMetadata()->getName() ), 'embeddings[' . absint( $index ) . '].values', 'The value must be an embedding vector.' );
			}
			$embeddings[] = new Embedding( $emb_data['values'], count( $emb_data['values'] ) );
		}

		if ( count( $embeddings ) !== $expected_count ) {
			throw ResponseException::fromInvalidData(
				esc_html( $this->providerMetadata()->getName() ),
				'embeddings',
				sprintf( 'Expected %d embeddings, but received %d.', absint( $expected_count ), absint( count( $embeddings ) ) )
			);
		}

		$prompt_tokens = isset( $data['usageMetadata']['promptTokenCount'] ) ? (int) $data['usageMetadata']['promptTokenCount'] : 0;
		$token_usage   = new TokenUsage( $prompt_tokens, 0, $prompt_tokens );

		$additional = $data;
		unset( $additional['embeddings'], $additional['usageMetadata'] );

		return new EmbeddingResult(
			'',
			$embeddings,
			count( $embeddings[0]->getValues() ),
			$token_usage,
			$this->providerMetadata(),
			$this->metadata(),
			$additional
		);
	}

	/**
	 * Combine multiple chunked EmbeddingResult objects into one.
	 *
	 * @param non-empty-list<EmbeddingResult> $results Chunk results.
	 * @return EmbeddingResult
	 */
	protected function combine_embedding_results( array $results ): EmbeddingResult {
		if ( count( $results ) === 1 ) {
			return $results[0];
		}

		$all_embeddings = array();
		$prompt_tokens  = 0;

		foreach ( $results as $res ) {
			foreach ( $res->getEmbeddings() as $emb ) {
				$all_embeddings[] = $emb;
			}
			$prompt_tokens += $res->getTokenUsage()->getPromptTokens();
		}

		return new EmbeddingResult(
			'',
			$all_embeddings,
			$results[0]->getDimensions(),
			new TokenUsage( $prompt_tokens, 0, $prompt_tokens ),
			$this->providerMetadata(),
			$this->metadata()
		);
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
