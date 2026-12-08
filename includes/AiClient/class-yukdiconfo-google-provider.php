<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\ApiBasedImplementation\ListModelsApiBasedProviderAvailability;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\EmbeddingGeneration\Contracts\EmbeddingGenerationModelInterface;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Yukdiconfo_Google_Provider
 *
 * Full-parity native WordPress 7.0+ Core AI Client Provider powered by YukDigitalz Failover Engine:
 * Text Generation, Image Generation (Imagen & Gemini Multimodal), Text-to-Speech, and Embeddings.
 *
 * @since 2.1.0
 */
class Yukdiconfo_Google_Provider extends AbstractApiProvider {

	/**
	 * Active provider ID ('google' or 'yukdigitalz-google').
	 *
	 * @var string
	 */
	private static $provider_id = 'google';

	/**
	 * Configure the provider ID before registering with AiClient::defaultRegistry().
	 *
	 * @param string $provider_id Provider slug ('google' or 'yukdigitalz-google').
	 */
	public static function set_provider_id( string $provider_id ) {
		self::$provider_id = sanitize_key( $provider_id );
	}

	/**
	 * Get the active provider ID.
	 *
	 * @return string
	 */
	public static function get_provider_id(): string {
		return self::$provider_id;
	}

	/**
	 * Base URL for Google Generative Language API.
	 *
	 * @return string
	 */
	protected static function baseUrl(): string {
		// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Dedicated Google Gemini API provider connector for WordPress Core AI Client.
		return 'https://generativelanguage.googleapis.com/v1beta';
	}

	/**
	 * Create model instance for the requested capability (Text, Image, Multimodal Text+Image, TTS, Embeddings).
	 *
	 * @param ModelMetadata    $model_metadata    Model metadata DTO.
	 * @param ProviderMetadata $provider_metadata Provider metadata DTO.
	 * @return ModelInterface
	 * @throws RuntimeException If model capability is unsupported.
	 */
	protected static function createModel(
		ModelMetadata $model_metadata,
		ProviderMetadata $provider_metadata
	): ModelInterface {
		$meta_array = $model_metadata->toArray();
		$cap_list   = isset( $meta_array[ ModelMetadata::KEY_SUPPORTED_CAPABILITIES ] ) && is_array( $meta_array[ ModelMetadata::KEY_SUPPORTED_CAPABILITIES ] )
			? $meta_array[ ModelMetadata::KEY_SUPPORTED_CAPABILITIES ]
			: array();

		if ( in_array( 'text_generation', $cap_list, true ) && in_array( 'image_generation', $cap_list, true ) ) {
			return new Failover_Text_And_Image_Model( $model_metadata, $provider_metadata );
		}

		$capabilities = $model_metadata->getSupportedCapabilities();
		foreach ( $capabilities as $capability ) {
			if ( $capability->isTextToSpeechConversion() ) {
				return new Failover_Tts_Model( $model_metadata, $provider_metadata );
			}
			if ( $capability->isTextGeneration() ) {
				return new Failover_Text_Model( $model_metadata, $provider_metadata );
			}
			if ( $capability->isImageGeneration() ) {
				return new Failover_Image_Model( $model_metadata, $provider_metadata );
			}
			if ( $capability->isEmbeddingGeneration() && interface_exists( EmbeddingGenerationModelInterface::class ) ) {
				return new Failover_Embedding_Model( $model_metadata, $provider_metadata );
			}
		}

		throw new RuntimeException(
			'Unsupported model capabilities: ' . esc_html( implode( ', ', $capabilities ) )
		);
	}

	/**
	 * Create provider metadata for WordPress Core AI Client & Settings > Connectors card.
	 *
	 * @return ProviderMetadata
	 */
	protected static function createProviderMetadata(): ProviderMetadata {
		$is_primary_slot = ( 'google' === self::$provider_id );
		$display_name    = $is_primary_slot
			? 'Google'
			: __( 'Google Gemini (YukDigitalz Failover)', 'yukdigitalz-connector-for-google-ai' );

		$args = array(
			self::$provider_id,
			$display_name,
			ProviderTypeEnum::cloud(),
			'https://aistudio.google.com/app/apikey',
			RequestAuthenticationMethod::apiKey(),
		);

		if ( defined( '\WordPress\AiClient\AiClient::VERSION' ) && version_compare( AiClient::VERSION, '1.2.0', '>=' ) ) {
			$args[] = __( 'Text, image, speech and embedding generation with Gemini 4/3 & Imagen — with enterprise 503/429 auto-failover and multi-key rotation (YukDigitalz).', 'yukdigitalz-connector-for-google-ai' );
		}

		if ( defined( '\WordPress\AiClient\AiClient::VERSION' ) && version_compare( AiClient::VERSION, '1.3.0', '>=' ) ) {
			$args[] = YUKDICONFO_PLUGIN_DIR . 'assets/images/google-gemini.svg';
		}

		return new ProviderMetadata( ...$args );
	}

	/**
	 * Create provider availability checker.
	 *
	 * @return ProviderAvailabilityInterface
	 */
	protected static function createProviderAvailability(): ProviderAvailabilityInterface {
		return new ListModelsApiBasedProviderAvailability(
			static::modelMetadataDirectory()
		);
	}

	/**
	 * Create model metadata directory.
	 *
	 * @return ModelMetadataDirectoryInterface
	 */
	protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new Model_Metadata_Directory();
	}
}
