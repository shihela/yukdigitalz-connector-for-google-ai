<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Providers\ApiBasedImplementation\Contracts\ApiBasedModelInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\Contracts\WithHttpTransporterInterface;
use WordPress\AiClient\Providers\Http\Contracts\WithRequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Failover_Text_And_Image_Model
 *
 * Composition wrapper for multimodal Gemini models capable of both text and image generation
 * (e.g. Nano Banana / gemini-*-image). Delegates through Failover_Text_Model so both modalities
 * benefit from YukDigitalz 503/429 auto-failover, multi-key rotation, and telemetry.
 *
 * @since 2.2.0
 */
class Failover_Text_And_Image_Model implements
	ApiBasedModelInterface,
	WithHttpTransporterInterface,
	WithRequestAuthenticationInterface,
	TextGenerationModelInterface,
	ImageGenerationModelInterface {

	/**
	 * Inner failover-backed text/multimodal generation model.
	 *
	 * @var Failover_Text_Model
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @param ModelMetadata    $metadata          Model metadata DTO.
	 * @param ProviderMetadata $provider_metadata Provider metadata DTO.
	 */
	public function __construct( ModelMetadata $metadata, ProviderMetadata $provider_metadata ) {
		$this->model = new Failover_Text_Model( $metadata, $provider_metadata );
	}

	/**
	 * {@inheritDoc}
	 */
	public function metadata(): ModelMetadata {
		return $this->model->metadata();
	}

	/**
	 * {@inheritDoc}
	 */
	public function providerMetadata(): ProviderMetadata {
		return $this->model->providerMetadata();
	}

	/**
	 * {@inheritDoc}
	 */
	public function setConfig( ModelConfig $config ): void {
		$this->model->setConfig( $config );
	}

	/**
	 * {@inheritDoc}
	 */
	public function getConfig(): ModelConfig {
		return $this->model->getConfig();
	}

	/**
	 * {@inheritDoc}
	 */
	public function setRequestOptions( RequestOptions $requestOptions ): void {
		$this->model->setRequestOptions( $requestOptions );
	}

	/**
	 * {@inheritDoc}
	 */
	public function getRequestOptions(): ?RequestOptions {
		return $this->model->getRequestOptions();
	}

	/**
	 * {@inheritDoc}
	 */
	public function setHttpTransporter( HttpTransporterInterface $httpTransporter ): void {
		$this->model->setHttpTransporter( $httpTransporter );
	}

	/**
	 * {@inheritDoc}
	 */
	public function getHttpTransporter(): HttpTransporterInterface {
		return $this->model->getHttpTransporter();
	}

	/**
	 * {@inheritDoc}
	 */
	public function setRequestAuthentication( RequestAuthenticationInterface $requestAuthentication ): void {
		$this->model->setRequestAuthentication( $requestAuthentication );
	}

	/**
	 * {@inheritDoc}
	 */
	public function getRequestAuthentication(): RequestAuthenticationInterface {
		return $this->model->getRequestAuthentication();
	}

	/**
	 * {@inheritDoc}
	 */
	public function generateTextResult( array $prompt ): GenerativeAiResult {
		return $this->model->generateTextResult( $prompt );
	}

	/**
	 * {@inheritDoc}
	 */
	public function generateImageResult( array $prompt ): GenerativeAiResult {
		return $this->model->generateTextResult( $prompt );
	}
}
