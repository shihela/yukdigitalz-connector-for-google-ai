<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Files\Enums\MediaOrientationEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\EmbeddingGeneration\Contracts\EmbeddingGenerationModelInterface;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Model_Metadata_Directory
 *
 * Full-parity Google model discovery for WordPress 7.0+ Core AI Client SDK:
 * discovers Gemini 4 & 3 text models, multimodal text+image models (Nano Banana),
 * Imagen image generation models, Gemini TTS models, and Google embedding models.
 *
 * @since 2.1.0
 */
class Model_Metadata_Directory extends AbstractOpenAiCompatibleModelMetadataDirectory {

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
	 * Build request to Google's native /v1beta/models endpoint.
	 *
	 * @param HttpMethodEnum       $method  HTTP method.
	 * @param string               $path    Endpoint path.
	 * @param array<string, mixed> $headers Request headers.
	 * @param mixed                $data    Query or body data.
	 * @return Request
	 */
	protected function createRequest( HttpMethodEnum $method, string $path, array $headers = array(), $data = null ): Request {
		if ( 'models' === $path && null === $data ) {
			$data = array( 'pageSize' => 1000 );
		}

		return new Request(
			$method,
			Yukdiconfo_Google_Provider::url( $path ),
			$headers,
			$data
		);
	}

	/**
	 * Parse Google's models API response into WordPress AI Client ModelMetadata list.
	 *
	 * @param Response $response API response DTO.
	 * @return list<ModelMetadata>
	 * @throws ResponseException If models payload is missing.
	 */
	protected function parseResponseToModelMetadataList( Response $response ): array {
		$response_data = $response->getData();
		if ( ! isset( $response_data['models'] ) || ! is_array( $response_data['models'] ) ) {
			throw ResponseException::fromMissingData( 'Google', 'models' );
		}

		$all_text_modalities = array(
			array( ModalityEnum::text() ),
			array( ModalityEnum::text(), ModalityEnum::image() ),
			array( ModalityEnum::text(), ModalityEnum::audio() ),
			array( ModalityEnum::text(), ModalityEnum::document() ),
			array( ModalityEnum::text(), ModalityEnum::image(), ModalityEnum::audio() ),
			array( ModalityEnum::text(), ModalityEnum::image(), ModalityEnum::document() ),
			array( ModalityEnum::text(), ModalityEnum::audio(), ModalityEnum::document() ),
			array( ModalityEnum::text(), ModalityEnum::image(), ModalityEnum::audio(), ModalityEnum::document() ),
		);

		$aspect_ratios = array( '1:1', '16:9', '4:3', '3:2', '5:4', '9:16', '3:4', '2:3', '4:5', '21:9' );

		$gemini_capabilities = array(
			CapabilityEnum::textGeneration(),
			CapabilityEnum::chatHistory(),
		);

		$gemini_multimodal_image_caps = array(
			CapabilityEnum::textGeneration(),
			CapabilityEnum::imageGeneration(),
			CapabilityEnum::chatHistory(),
		);

		$gemini_base_options = array(
			new SupportedOption( OptionEnum::systemInstruction() ),
			new SupportedOption( OptionEnum::candidateCount() ),
			new SupportedOption( OptionEnum::maxTokens() ),
			new SupportedOption( OptionEnum::temperature() ),
			new SupportedOption( OptionEnum::topP() ),
			new SupportedOption( OptionEnum::topK() ),
			new SupportedOption( OptionEnum::stopSequences() ),
			new SupportedOption( OptionEnum::presencePenalty() ),
			new SupportedOption( OptionEnum::frequencyPenalty() ),
			new SupportedOption( OptionEnum::logprobs() ),
			new SupportedOption( OptionEnum::topLogprobs() ),
			new SupportedOption( OptionEnum::outputMimeType(), array( 'text/plain', 'application/json' ) ),
			new SupportedOption( OptionEnum::outputSchema() ),
			new SupportedOption( OptionEnum::functionDeclarations() ),
			new SupportedOption( OptionEnum::customOptions() ),
		);

		$gemini_text_options = array_merge(
			$gemini_base_options,
			array(
				new SupportedOption( OptionEnum::inputModalities(), $all_text_modalities ),
				new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::webSearch() ),
			)
		);

		$gemini_multimodal_image_options = array_merge(
			$gemini_base_options,
			array(
				new SupportedOption( OptionEnum::outputFileType(), array( FileTypeEnum::inline() ) ),
				new SupportedOption(
					OptionEnum::outputMediaOrientation(),
					array(
						MediaOrientationEnum::square(),
						MediaOrientationEnum::landscape(),
						MediaOrientationEnum::portrait(),
					)
				),
				new SupportedOption( OptionEnum::outputMediaAspectRatio(), $aspect_ratios ),
				new SupportedOption( OptionEnum::inputModalities(), $all_text_modalities ),
				new SupportedOption(
					OptionEnum::outputModalities(),
					array(
						array( ModalityEnum::text() ),
						array( ModalityEnum::image() ),
						array( ModalityEnum::text(), ModalityEnum::image() ),
					)
				),
			)
		);

		$imagen_capabilities = array( CapabilityEnum::imageGeneration() );
		$imagen_options      = array(
			new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
			new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::image() ) ) ),
			new SupportedOption( OptionEnum::candidateCount() ),
			new SupportedOption( OptionEnum::outputMimeType(), array( 'image/png', 'image/jpeg', 'image/webp' ) ),
			new SupportedOption( OptionEnum::outputFileType(), array( FileTypeEnum::inline() ) ),
			new SupportedOption(
				OptionEnum::outputMediaOrientation(),
				array(
					MediaOrientationEnum::square(),
					MediaOrientationEnum::landscape(),
					MediaOrientationEnum::portrait(),
				)
			),
			new SupportedOption( OptionEnum::outputMediaAspectRatio(), $aspect_ratios ),
			new SupportedOption( OptionEnum::customOptions() ),
		);

		$tts_capabilities = array( CapabilityEnum::textToSpeechConversion() );
		$tts_options      = array(
			new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
			new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::audio() ) ) ),
			new SupportedOption( OptionEnum::outputMimeType(), array( 'audio/wav' ) ),
			new SupportedOption( OptionEnum::outputFileType(), array( FileTypeEnum::inline() ) ),
			new SupportedOption( OptionEnum::outputSpeechVoice() ),
			new SupportedOption( OptionEnum::customOptions() ),
		);

		$supports_embedding   = interface_exists( EmbeddingGenerationModelInterface::class );
		$embedding_caps       = array();
		$embedding_options    = array();
		$mm_embedding_options = array();

		if ( $supports_embedding ) {
			$embedding_caps       = array( CapabilityEnum::embeddingGeneration() );
			$embedding_options    = array(
				new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::dimensions() ),
				new SupportedOption( OptionEnum::customOptions() ),
			);
			$mm_embedding_options = array(
				new SupportedOption(
					OptionEnum::inputModalities(),
					self::build_modality_combinations(
						array(
							ModalityEnum::text(),
							ModalityEnum::image(),
							ModalityEnum::audio(),
							ModalityEnum::video(),
							ModalityEnum::document(),
						)
					)
				),
				new SupportedOption( OptionEnum::dimensions() ),
				new SupportedOption( OptionEnum::customOptions() ),
			);
		}

		$models = array();

		foreach ( $response_data['models'] as $model_data ) {
			if ( ! is_array( $model_data ) ) {
				continue;
			}

			$methods = isset( $model_data['supportedGenerationMethods'] ) && is_array( $model_data['supportedGenerationMethods'] )
				? $model_data['supportedGenerationMethods']
				: array();

			$raw_id = isset( $model_data['baseModelId'] ) && ! empty( $model_data['baseModelId'] )
				? (string) $model_data['baseModelId']
				: ( isset( $model_data['name'] ) ? (string) $model_data['name'] : '' );

			if ( strpos( $raw_id, 'models/' ) === 0 ) {
				$raw_id = substr( $raw_id, 7 );
			}

			if ( empty( $raw_id ) ) {
				continue;
			}

			$model_caps    = array();
			$model_options = array();

			if ( strpos( $raw_id, '-tts' ) !== false ) {
				$model_caps    = $tts_capabilities;
				$model_options = $tts_options;
			} elseif ( in_array( 'generateContent', $methods, true ) ) {
				$is_image_output = (
					substr( $raw_id, -6 ) === '-image' ||
					substr( $raw_id, -14 ) === '-image-preview' ||
					substr( $raw_id, -17 ) === '-image-generation'
				);
				if ( $is_image_output ) {
					$model_caps    = $gemini_multimodal_image_caps;
					$model_options = $gemini_multimodal_image_options;
				} else {
					$model_caps    = $gemini_capabilities;
					$model_options = $gemini_text_options;
				}
			} elseif ( in_array( 'predict', $methods, true ) ) {
				$model_caps    = $imagen_capabilities;
				$model_options = $imagen_options;
			} elseif ( $supports_embedding && in_array( 'embedContent', $methods, true ) ) {
				$model_caps    = $embedding_caps;
				$model_options = ( strpos( $raw_id, 'gemini-embedding-2' ) === 0 ) ? $mm_embedding_options : $embedding_options;
			}

			if ( empty( $model_caps ) ) {
				continue;
			}

			$display_name = isset( $model_data['displayName'] ) && is_string( $model_data['displayName'] )
				? $model_data['displayName']
				: $raw_id;

			$models[] = new ModelMetadata(
				$raw_id,
				$display_name,
				$model_caps,
				$model_options
			);
		}

		usort( $models, array( $this, 'model_sort_callback' ) );

		return $models;
	}

	/**
	 * Build all non-empty subsets of input modalities for multimodal embedding models.
	 *
	 * @param list<ModalityEnum> $modalities Supported modalities.
	 * @return list<list<ModalityEnum>>
	 */
	private static function build_modality_combinations( array $modalities ): array {
		$combinations = array();
		$count        = 1 << count( $modalities );
		for ( $mask = 1; $mask < $count; $mask++ ) {
			$subset = array();
			foreach ( $modalities as $pos => $modality ) {
				if ( $mask & ( 1 << $pos ) ) {
					$subset[] = $modality;
				}
			}
			$combinations[] = $subset;
		}
		return $combinations;
	}

	/**
	 * Sort discovered models with Gemini 4 flagship models first, then Gemini 3, then newer versions.
	 *
	 * @param ModelMetadata $a First model.
	 * @param ModelMetadata $b Second model.
	 * @return int
	 */
	protected function model_sort_callback( ModelMetadata $a, ModelMetadata $b ): int {
		$a_id = $a->getId();
		$b_id = $b->getId();

		$gemini4_order = array(
			'gemini-4-hydrogen' => 1,
			'gemini-4-argon'    => 2,
			'gemini-4-neon'     => 3,
			'gemini-4-carbon'   => 4,
		);

		$a_g4 = isset( $gemini4_order[ $a_id ] ) ? $gemini4_order[ $a_id ] : 99;
		$b_g4 = isset( $gemini4_order[ $b_id ] ) ? $gemini4_order[ $b_id ] : 99;
		if ( $a_g4 !== $b_g4 ) {
			return $a_g4 - $b_g4;
		}

		$a_exp = ( strpos( $a_id, '-exp' ) !== false || strpos( $a_id, '-preview' ) !== false );
		$b_exp = ( strpos( $b_id, '-exp' ) !== false || strpos( $b_id, '-preview' ) !== false );
		if ( $a_exp !== $b_exp ) {
			return $a_exp ? 1 : -1;
		}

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
}
