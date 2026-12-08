<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use YukDigitalz\AIConnectorGoogle\Engine\Failover_Router;
use YukDigitalz\AIConnectorGoogle\Settings;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Failover_Text_Model
 *
 * WordPress 7.0+ Core AI Client TextGenerationModelInterface implementation backed by
 * YukDigitalz Failover_Router (503/429/404 model fallback, multi-key rotation,
 * circuit breaker cooldown, Thinking Levels, function calling, and telemetry logging).
 *
 * @since 2.1.0
 */
class Failover_Text_Model extends AbstractApiBasedModel implements TextGenerationModelInterface {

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
	 * Execute text generation through YukDigitalz Failover_Router and return a spec-compliant GenerativeAiResult.
	 *
	 * @param list<Message> $prompt Messages to send to Gemini.
	 * @return GenerativeAiResult
	 * @throws RuntimeException If failover fails across all configured models and keys.
	 */
	final public function generateTextResult( array $prompt ): GenerativeAiResult {
		$model_id = $this->metadata()->getId();
		$params   = $this->prepare_generate_text_params( $prompt, $model_id );

		// Build a short text preview for Telemetry Logger without modifying the raw payload.
		$prompt_preview = $this->extract_prompt_preview( $prompt );

		$options = array(
			'model'         => $model_id,
			'raw_payload'   => $params,
			'client_source' => 'wp_ai_client',
		);

		// Pass through API key from Core Connectors/AI Client auth if provided.
		$request_auth = parent::getRequestAuthentication();
		if ( $request_auth instanceof ApiKeyRequestAuthentication ) {
			$auth_key = trim( $request_auth->getApiKey() );
			if ( ! empty( $auth_key ) ) {
				$options['api_key'] = $auth_key;
			}
		}

		$result = Failover_Router::execute( $prompt_preview, $options );

		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( esc_html( $result->get_error_message() ) );
		}

		$raw_data = isset( $result['raw'] ) && is_array( $result['raw'] ) ? $result['raw'] : array();
		if ( empty( $raw_data ) ) {
			throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'candidates' );
		}

		return $this->parse_raw_response_to_result( $raw_data );
	}

	/**
	 * Prepare Gemini generateContent JSON payload from WordPress AI Client Message[] and ModelConfig.
	 *
	 * @param list<Message> $prompt   Messages list.
	 * @param string        $model_id Target Gemini model ID.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException On conflicting custom options.
	 */
	protected function prepare_generate_text_params( array $prompt, string $model_id ): array {
		$config = $this->getConfig();
		$params = array(
			'contents' => $this->prepare_contents_param( $prompt ),
		);

		$system_instruction = $config->getSystemInstruction();
		if ( $system_instruction ) {
			$params['systemInstruction'] = array(
				'parts' => array(
					array( 'text' => $system_instruction ),
				),
			);
		}

		$generation_config = array();

		$output_modalities = $config->getOutputModalities();
		if ( is_array( $output_modalities ) && ! empty( $output_modalities ) ) {
			$resp_modalities = array();
			foreach ( $output_modalities as $mod ) {
				if ( $mod->isText() ) {
					$resp_modalities[] = 'Text';
				} elseif ( $mod->isImage() ) {
					$resp_modalities[] = 'Image';
				} elseif ( $mod->isAudio() ) {
					$resp_modalities[] = 'Audio';
				}
			}
			if ( ! empty( $resp_modalities ) ) {
				$generation_config['responseModalities'] = $resp_modalities;
				if ( in_array( 'Image', $resp_modalities, true ) ) {
					$orientation  = $config->getOutputMediaOrientation();
					$aspect_ratio = $config->getOutputMediaAspectRatio();
					if ( null !== $orientation || null !== $aspect_ratio ) {
						$ratio = ( null !== $aspect_ratio && '' !== $aspect_ratio )
							? $aspect_ratio
							: ( null !== $orientation && $orientation->isLandscape() ? '16:9' : ( null !== $orientation && $orientation->isPortrait() ? '9:16' : '1:1' ) );
						$generation_config['imageConfig'] = array( 'aspectRatio' => $ratio );
					}
				}
			}
		}

		$candidate_count = $config->getCandidateCount();
		if ( null !== $candidate_count ) {
			$generation_config['candidateCount'] = $candidate_count;
		}

		$max_tokens = $config->getMaxTokens();
		if ( null !== $max_tokens ) {
			$generation_config['maxOutputTokens'] = $max_tokens;
		}

		$temperature = $config->getTemperature();
		if ( null !== $temperature ) {
			$generation_config['temperature'] = $temperature;
		}

		$top_p = $config->getTopP();
		if ( null !== $top_p ) {
			$generation_config['topP'] = $top_p;
		}

		$top_k = $config->getTopK();
		if ( null !== $top_k ) {
			$generation_config['topK'] = $top_k;
		}

		$stop_sequences = $config->getStopSequences();
		if ( is_array( $stop_sequences ) ) {
			$generation_config['stopSequences'] = $stop_sequences;
		}

		$presence_penalty = $config->getPresencePenalty();
		if ( null !== $presence_penalty ) {
			$generation_config['presencePenalty'] = $presence_penalty;
		}

		$frequency_penalty = $config->getFrequencyPenalty();
		if ( null !== $frequency_penalty ) {
			$generation_config['frequencyPenalty'] = $frequency_penalty;
		}

		$logprobs = $config->getLogprobs();
		if ( null !== $logprobs ) {
			$generation_config['responseLogprobs'] = $logprobs;
		}

		$top_logprobs = $config->getTopLogprobs();
		if ( null !== $top_logprobs ) {
			$generation_config['logprobs'] = $top_logprobs;
		}

		$output_mime_type = $config->getOutputMimeType();
		if ( $output_mime_type ) {
			$generation_config['responseMimeType'] = $output_mime_type;
			if ( 'application/json' === $output_mime_type ) {
				$output_schema = $config->getOutputSchema();
				if ( $output_schema ) {
					$generation_config['responseSchema'] = $this->remove_additional_properties_key( $output_schema );
				}
			}
		}

		// Apply plugin global Thinking Level if configured and supported by target model.
		$settings       = Settings::get_instance();
		$thinking_level = sanitize_key( (string) $settings->get( 'thinking_level', 'default' ) );
		if ( in_array( $thinking_level, array( 'low', 'medium', 'high', 'xhigh' ), true ) && Settings::model_supports_thinking_level( $model_id ) ) {
			if ( 'xhigh' === $thinking_level && ! in_array( $model_id, array( 'gemini-4-neon', 'gemini-4-hydrogen' ), true ) ) {
				$thinking_level = 'high';
			}
			$generation_config['thinkingConfig'] = array(
				'thinkingLevel' => $thinking_level,
			);
		}

		if ( ! empty( $generation_config ) ) {
			$params['generationConfig'] = $generation_config;
		}

		$tools                 = array();
		$function_declarations = $config->getFunctionDeclarations();
		if ( is_array( $function_declarations ) && ! empty( $function_declarations ) ) {
			$tools[] = array(
				'functionDeclarations' => $this->prepare_function_declarations_param( $function_declarations ),
			);
		}

		$web_search = $config->getWebSearch();
		if ( $web_search ) {
			$tools[] = array( 'googleSearch' => new \stdClass() );
		}

		if ( ! empty( $tools ) ) {
			$params['tools'] = $tools;
		}

		// Apply custom options cleanly.
		$custom_options = $config->getCustomOptions();
		foreach ( $custom_options as $key => $value ) {
			if ( strpos( $key, 'generationConfig.' ) === 0 ) {
				$sub_key = substr( $key, strlen( 'generationConfig.' ) );
				if ( ! isset( $params['generationConfig'] ) || ! is_array( $params['generationConfig'] ) ) {
					$params['generationConfig'] = array();
				}
				$params['generationConfig'][ $sub_key ] = $value;
				continue;
			}
			$params[ $key ] = $value;
		}

		return $params;
	}

	/**
	 * Convert Message[] into Gemini contents array.
	 *
	 * @param list<Message> $messages Messages list.
	 * @return list<array<string, mixed>>
	 */
	protected function prepare_contents_param( array $messages ): array {
		$contents = array();
		foreach ( $messages as $message ) {
			$role  = ( $message->getRole() === MessageRoleEnum::model() ) ? 'model' : 'user';
			$parts = array();

			foreach ( $message->getParts() as $part ) {
				$part_data = $this->get_message_part_data( $part );
				if ( null !== $part_data ) {
					$parts[] = $part_data;
				}
			}

			$contents[] = array(
				'role'  => $role,
				'parts' => $parts,
			);
		}
		return $contents;
	}

	/**
	 * Convert a single MessagePart DTO into a Gemini part array (preserving thoughtSignature).
	 *
	 * @param MessagePart $part MessagePart DTO.
	 * @return array<string, mixed>|null
	 * @throws InvalidArgumentException On unsupported part type.
	 * @throws RuntimeException On missing part data.
	 */
	protected function get_message_part_data( MessagePart $part ): ?array {
		$type              = $part->getType();
		$thought_signature = $part->getThoughtSignature();
		$has_sig           = ( null !== $thought_signature && '' !== $thought_signature );

		if ( $type->isText() ) {
			$data = array( 'text' => $part->getText() );
			if ( $part->getChannel()->isThought() ) {
				$data['thought'] = true;
			}
			if ( $has_sig ) {
				$data['thoughtSignature'] = $thought_signature;
			}
			return $data;
		}

		if ( $type->isFile() ) {
			$file = $part->getFile();
			if ( ! $file ) {
				throw new RuntimeException( 'The file typed message part must contain a file.' );
			}
			if ( $file->isRemote() ) {
				$file_url = $file->getUrl();
				$data     = array(
					'fileData' => array(
						'mimeType' => $file->getMimeType(),
						'fileUri'  => $file_url,
					),
				);
			} else {
				$base64 = $file->getBase64Data();
				$data   = array(
					'inlineData' => array(
						'mimeType' => $file->getMimeType(),
						'data'     => $base64,
					),
				);
			}
			if ( $has_sig ) {
				$data['thoughtSignature'] = $thought_signature;
			}
			return $data;
		}

		if ( $type->isFunctionCall() ) {
			$function_call = $part->getFunctionCall();
			if ( ! $function_call ) {
				throw new RuntimeException( 'The function_call typed message part must contain a function call.' );
			}
			$fc_data = array(
				'name' => $function_call->getName(),
			);
			if ( null !== $function_call->getId() ) {
				$fc_data['id'] = $function_call->getId();
			}
			if ( null !== $function_call->getArgs() ) {
				$fc_data['args'] = $function_call->getArgs();
			}
			$data = array( 'functionCall' => $fc_data );
			if ( $has_sig ) {
				$data['thoughtSignature'] = $thought_signature;
			}
			return $data;
		}

		if ( $type->isFunctionResponse() ) {
			$function_response = $part->getFunctionResponse();
			if ( ! $function_response ) {
				throw new RuntimeException( 'The function_response typed message part must contain a function response.' );
			}
			$fr_data = array(
				'name'     => $function_response->getName(),
				'response' => array(
					'name'    => $function_response->getName(),
					'content' => $function_response->getResponse(),
				),
			);
			if ( null !== $function_response->getId() ) {
				$fr_data['id'] = $function_response->getId();
			}
			return array( 'functionResponse' => $fr_data );
		}

		throw new InvalidArgumentException( sprintf( 'Unsupported message part type "%s".', esc_html( (string) $type ) ) );
	}

	/**
	 * Prepare function declarations using Gemini's parametersJsonSchema field.
	 *
	 * @param list<FunctionDeclaration> $declarations Function declarations.
	 * @return list<array<string, mixed>>
	 */
	protected function prepare_function_declarations_param( array $declarations ): array {
		$prepared = array();
		foreach ( $declarations as $declaration ) {
			$item = array(
				'name'        => $declaration->getName(),
				'description' => $declaration->getDescription(),
			);
			$params = $declaration->getParameters();
			if ( null !== $params ) {
				$item['parametersJsonSchema'] = $this->prepare_json_schema( $params );
			}
			$prepared[] = $item;
		}
		return $prepared;
	}

	/**
	 * Normalize JSON Schema objects so empty maps serialize as {} rather than [].
	 *
	 * @param array<string, mixed> $schema JSON schema array.
	 * @return array<string, mixed>
	 */
	protected function prepare_json_schema( array $schema ): array {
		foreach ( array( 'properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas' ) as $keyword ) {
			if ( isset( $schema[ $keyword ] ) && is_array( $schema[ $keyword ] ) ) {
				foreach ( $schema[ $keyword ] as $key => $child ) {
					$schema[ $keyword ][ $key ] = $this->prepare_json_subschema( $child );
				}
				$schema[ $keyword ] = (object) $schema[ $keyword ];
			}
		}

		foreach ( array( 'additionalProperties', 'not', 'contains', 'propertyNames' ) as $keyword ) {
			if ( isset( $schema[ $keyword ] ) && is_array( $schema[ $keyword ] ) ) {
				$schema[ $keyword ] = $this->prepare_json_subschema( $schema[ $keyword ] );
			}
		}

		foreach ( array( 'anyOf', 'oneOf', 'allOf', 'prefixItems' ) as $keyword ) {
			if ( isset( $schema[ $keyword ] ) && is_array( $schema[ $keyword ] ) ) {
				foreach ( $schema[ $keyword ] as $key => $child ) {
					$schema[ $keyword ][ $key ] = $this->prepare_json_subschema( $child );
				}
			}
		}

		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			if ( ! empty( $schema['items'] ) && $this->is_list_array( $schema['items'] ) ) {
				foreach ( $schema['items'] as $key => $item_schema ) {
					$schema['items'][ $key ] = $this->prepare_json_subschema( $item_schema );
				}
			} else {
				$schema['items'] = $this->prepare_json_subschema( $schema['items'] );
			}
		}

		return $schema;
	}

	/**
	 * Normalize a JSON sub-schema entry.
	 *
	 * @param mixed $schema Sub-schema value.
	 * @return mixed
	 */
	private function prepare_json_subschema( $schema ) {
		if ( ! is_array( $schema ) ) {
			return $schema;
		}
		if ( empty( $schema ) ) {
			return new \stdClass();
		}
		return $this->prepare_json_schema( $schema );
	}

	/**
	 * Strip additionalProperties recursively for Gemini responseSchema compatibility.
	 *
	 * @param array<string, mixed> $schema Schema array.
	 * @return array<string, mixed>
	 */
	protected function remove_additional_properties_key( array $schema ): array {
		if ( isset( $schema['additionalProperties'] ) ) {
			unset( $schema['additionalProperties'] );
		}
		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			foreach ( $schema['properties'] as $key => $child ) {
				if ( is_array( $child ) ) {
					$schema['properties'][ $key ] = $this->remove_additional_properties_key( $child );
				}
			}
		}
		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			if ( $this->is_list_array( $schema['items'] ) ) {
				foreach ( $schema['items'] as $key => $item ) {
					if ( is_array( $item ) ) {
						$schema['items'][ $key ] = $this->remove_additional_properties_key( $item );
					}
				}
			} else {
				$schema['items'] = $this->remove_additional_properties_key( $schema['items'] );
			}
		}
		return $schema;
	}

	/**
	 * Parse raw Gemini API response array into a WordPress AI Client GenerativeAiResult DTO.
	 *
	 * @param array<string, mixed> $response_data Decoded Gemini JSON body.
	 * @return GenerativeAiResult
	 * @throws ResponseException On malformed response data.
	 */
	protected function parse_raw_response_to_result( array $response_data ): GenerativeAiResult {
		if ( ! isset( $response_data['candidates'] ) || ! is_array( $response_data['candidates'] ) || empty( $response_data['candidates'] ) ) {
			throw ResponseException::fromMissingData( esc_html( $this->providerMetadata()->getName() ), 'candidates' );
		}

		$candidates = array();
		foreach ( $response_data['candidates'] as $index => $candidate_data ) {
			if ( ! is_array( $candidate_data ) ) {
				throw ResponseException::fromInvalidData( esc_html( $this->providerMetadata()->getName() ), 'candidates[' . absint( $index ) . ']', 'The value must be an associative array.' );
			}
			$candidates[] = $this->parse_candidate( $candidate_data, (int) $index );
		}

		$id = isset( $response_data['id'] ) && is_string( $response_data['id'] ) ? $response_data['id'] : '';

		if ( isset( $response_data['usageMetadata'] ) && is_array( $response_data['usageMetadata'] ) ) {
			$usage                  = $response_data['usageMetadata'];
			$prompt_token_count     = isset( $usage['promptTokenCount'] ) ? (int) $usage['promptTokenCount'] : 0;
			$candidates_token_count = isset( $usage['candidatesTokenCount'] ) ? (int) $usage['candidatesTokenCount'] : 0;
			$thoughts_token_count   = isset( $usage['thoughtsTokenCount'] ) ? (int) $usage['thoughtsTokenCount'] : 0;
			$completion_token_count = $candidates_token_count + $thoughts_token_count;
			$total_token_count      = isset( $usage['totalTokenCount'] ) ? (int) $usage['totalTokenCount'] : ( $prompt_token_count + $completion_token_count );

			$token_usage = new TokenUsage(
				$prompt_token_count,
				$completion_token_count,
				$total_token_count,
				$thoughts_token_count
			);
		} else {
			$token_usage = new TokenUsage( 0, 0, 0 );
		}

		$additional_data = $response_data;
		unset( $additional_data['id'], $additional_data['candidates'], $additional_data['usageMetadata'] );

		return new GenerativeAiResult(
			$id,
			$candidates,
			$token_usage,
			$this->providerMetadata(),
			$this->metadata(),
			$additional_data
		);
	}

	/**
	 * Parse a single Gemini candidate array into a Candidate DTO.
	 *
	 * @param array<string, mixed> $candidate_data Raw candidate data.
	 * @param int                  $index          Candidate index.
	 * @return Candidate
	 */
	protected function parse_candidate( array $candidate_data, int $index ): Candidate {
		$finish_reason_str = isset( $candidate_data['finishReason'] ) && is_string( $candidate_data['finishReason'] )
			? $candidate_data['finishReason']
			: 'STOP';

		$message_data = isset( $candidate_data['content'] ) && is_array( $candidate_data['content'] ) ? $candidate_data['content'] : array();
		$role         = ( isset( $message_data['role'] ) && 'user' === $message_data['role'] ) ? MessageRoleEnum::user() : MessageRoleEnum::model();
		$parts        = array();

		if ( isset( $message_data['parts'] ) && is_array( $message_data['parts'] ) ) {
			foreach ( $message_data['parts'] as $part_data ) {
				if ( ! is_array( $part_data ) ) {
					continue;
				}
				$parsed_part = $this->parse_message_part( $part_data );
				if ( null !== $parsed_part ) {
					$parts[] = $parsed_part;
				}
			}
		}

		$message = new Message( $role, $parts );

		switch ( $finish_reason_str ) {
			case 'STOP':
				$finish_reason = FinishReasonEnum::stop();
				foreach ( $message->getParts() as $mp ) {
					if ( $mp->getType()->isFunctionCall() ) {
						$finish_reason = FinishReasonEnum::toolCalls();
						break;
					}
				}
				break;
			case 'MAX_TOKENS':
			case 'CONTINUATION':
				$finish_reason = FinishReasonEnum::length();
				break;
			case 'SAFETY':
			case 'RECITATION':
			case 'BLOCKLIST':
			case 'PROHIBITED_CONTENT':
			case 'SPII':
			case 'IMAGE_SAFETY':
			case 'IMAGE_PROHIBITED_CONTENT':
			case 'IMAGE_RECITATION':
			case 'ESCALATION':
				$finish_reason = FinishReasonEnum::contentFilter();
				break;
			default:
				$finish_reason = FinishReasonEnum::error();
				break;
		}

		return new Candidate( $message, $finish_reason );
	}

	/**
	 * Parse a single Gemini response part into a MessagePart DTO.
	 *
	 * @param array<string, mixed> $part_data Raw part array.
	 * @return MessagePart|null
	 */
	protected function parse_message_part( array $part_data ): ?MessagePart {
		$thought_signature = isset( $part_data['thoughtSignature'] ) && is_string( $part_data['thoughtSignature'] )
			? $part_data['thoughtSignature']
			: null;

		if ( isset( $part_data['text'] ) && is_string( $part_data['text'] ) ) {
			if ( ! empty( $part_data['thought'] ) ) {
				return new MessagePart( $part_data['text'], MessagePartChannelEnum::thought(), $thought_signature );
			}
			return new MessagePart( $part_data['text'], null, $thought_signature );
		}

		if ( isset( $part_data['functionCall'] ) && is_array( $part_data['functionCall'] ) && ! empty( $part_data['functionCall']['name'] ) ) {
			$args = isset( $part_data['functionCall']['args'] ) ? $part_data['functionCall']['args'] : null;
			if ( is_array( $args ) && empty( $args ) ) {
				$args = null;
			}
			$fc_id = isset( $part_data['functionCall']['id'] ) && is_string( $part_data['functionCall']['id'] )
				? $part_data['functionCall']['id']
				: null;

			$function_call = new FunctionCall( $fc_id, (string) $part_data['functionCall']['name'], $args );
			return new MessagePart( $function_call, null, $thought_signature );
		}

		if ( isset( $part_data['inlineData']['data'], $part_data['inlineData']['mimeType'] ) && is_string( $part_data['inlineData']['data'] ) && is_string( $part_data['inlineData']['mimeType'] ) ) {
			$mime = $part_data['inlineData']['mimeType'];
			if ( preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9!#$&^_.+-]*\/[a-zA-Z0-9][a-zA-Z0-9!#$&^_.+-]*$/', $mime ) ) {
				return new MessagePart(
					new File( 'data:' . $mime . ';base64,' . $part_data['inlineData']['data'], $mime ),
					null,
					$thought_signature
				);
			}
		}

		if ( isset( $part_data['fileData']['fileUri'] ) && is_string( $part_data['fileData']['fileUri'] ) ) {
			$uri = $part_data['fileData']['fileUri'];
			if ( preg_match( '/^https?:\/\//i', $uri ) ) {
				$mime = isset( $part_data['fileData']['mimeType'] ) && is_string( $part_data['fileData']['mimeType'] ) ? $part_data['fileData']['mimeType'] : null;
				return new MessagePart( new File( $uri, $mime ), null, $thought_signature );
			}
		}

		return null;
	}

	/**
	 * Extract plain text preview from Message[] for telemetry logging.
	 *
	 * @param list<Message> $messages Messages list.
	 * @return string
	 */
	protected function extract_prompt_preview( array $messages ): string {
		$chunks = array();
		foreach ( $messages as $message ) {
			foreach ( $message->getParts() as $part ) {
				if ( $part->getType()->isText() && ! $part->getChannel()->isThought() ) {
					$chunks[] = $part->getText();
				}
			}
		}
		$text = trim( implode( ' ', $chunks ) );
		return ! empty( $text ) ? $text : 'WordPress AI Client request';
	}

	/**
	 * PHP 7.4 compatible array_is_list() helper.
	 *
	 * @param array $arr Input array.
	 * @return bool
	 */
	private function is_list_array( array $arr ): bool {
		if ( function_exists( 'array_is_list' ) ) {
			return array_is_list( $arr );
		}
		$i = 0;
		foreach ( $arr as $k => $v ) {
			if ( $k !== $i ) {
				return false;
			}
			$i++;
		}
		return true;
	}
}
