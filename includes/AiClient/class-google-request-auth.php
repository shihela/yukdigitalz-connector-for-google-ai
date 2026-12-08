<?php
namespace YukDigitalz\AIConnectorGoogle\AiClient;

use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Google_Request_Auth
 *
 * Authenticates WordPress AI Client HTTP requests to Google Gemini API
 * using the official X-Goog-Api-Key header.
 *
 * @since 2.1.0
 */
class Google_Request_Auth extends ApiKeyRequestAuthentication {

	/**
	 * Authenticate outgoing request with Google API key header.
	 *
	 * @param Request $request Outgoing HTTP request DTO.
	 * @return Request
	 */
	public function authenticateRequest( Request $request ): Request {
		return $request->withHeader( 'X-Goog-Api-Key', $this->apiKey );
	}
}
