=== YukDigitalz Connector for Google AI ===
Contributors: shihela
Tags: gemini, google ai, gemini 4, ai connector, failover
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Enterprise Google AI Studio & Gemini 4/3 API connector for WordPress with Thinking Levels, 503/429 auto-failover, multi-key rotation, and telemetry.


== Description ==

Solves the primary challenges faced by Google Gemini API users on WordPress: **Error 503 (Service Unavailable - Capacity / High Demand)**, **Error 429 (Rate Limit / Quota Exceeded)**, and **Error 404 (Retired Model Endpoints)**.

As a **pure, non-intrusive provider connector & failover engine**, **YukDigitalz Connector for Google AI** brings the full **Gemini 4** (`gemini-4-hydrogen`, `gemini-4-argon`, `gemini-4-neon`, `gemini-4-carbon`) and **Gemini 3** (`gemini-3.8-flash`, `gemini-3.5-flash-lite`) lineup into WordPress and integrates seamlessly with the **WordPress Core AI Client framework** (`wp_ai_providers`, `wp_ai_client_generate`, `wp_ai_client_default_model`). It works alongside WordPress Connectors and 3rd-party BYOK AI plugins without taking over database options, altering prompts, or blocking API keys.

### Key Features:
* **Native Gemini 4 & Gemini 3 Architecture**: Built-in support for `gemini-4-hydrogen`, `gemini-4-argon`, `gemini-4-neon`, `gemini-4-carbon`, `gemini-3.8-flash`, `gemini-3.5-flash-lite`, plus live model syncing from Google AI Studio and custom fine-tuned model IDs.
* **Configurable Thinking Levels (`thinkingConfig.thinkingLevel`)**: Control internal reasoning depth (`default`, `low`, `medium`, `high`, `xhigh`) globally, per REST API call, or via `yukdiconfo_generate()`, with multi-part thought separation and `thoughtsTokenCount` tracking.
* **Pure Non-Intrusive Companion Architecture**: Zero option hijacking, zero prompt manipulation, and 100% raw payload pass-through for multi-turn chats and system instructions.
* **WordPress Core AI Client & Connectors Integration**: Built-in support for WordPress Core AI Client (`wp_ai_providers`, `wp_ai_client_generate`) to register Google Gemini as an active provider for core and third-party plugins.
* **Smart Error Classification & Dual-Layer Auto-Failover**: Intelligently distinguishes `400` (fail fast), `401/403` (instant API key rotation), `404` (instant retired-model failover), `429` (key pool rotation then model fallback), and `503/500/timeout` (circuit breaker + backoff retry).
* **Circuit Breaker Cooldown & One-Click Reset**: Prevents repeated request stalls by placing capacity-constrained models (503) on temporary transient cooldowns, with live visibility and manual reset from the dashboard.
* **Enterprise Security**: Authenticated **AES-256-GCM** encryption (with AES-256-CBC+HMAC fallback), header-based authentication (`x-goog-api-key` — never exposing keys in URL query strings), and `wp-config.php` constants (`YUKDICONFO_API_KEY`, `GEMINI_API_KEY`, `GOOGLE_API_KEY`).
* **Developer & REST API**: Global function `yukdiconfo_generate()`, Structured Output (`response_mime_type` / `response_schema`), Tools/Grounding support, filter hooks, and REST API namespace (`/wp-json/yukdiconfo/v1/generate`, `/models`, `/status`).
* **Enterprise Telemetry & GDPR Privacy Controls**: Track request metrics, latency, prompt/thoughts/output token breakdown, expandable failover trails, and optional zero-content-retention logging.

== External Services ==

This plugin relies on third-party external services to process artificial intelligence (AI) models and text generation. Details of the external service used by this plugin are provided below:

* **Service Name**: Google AI Studio & Gemini API (provided by Google LLC)
* **What the Service Does**: Used for fetching available Google Gemini AI models, testing API key credential connectivity, and processing artificial intelligence (AI) text generation requests.
* **Data Transmitted**: API Key credentials provided by the website admin (sent via `x-goog-api-key` HTTP header), user-provided text prompts, system instructions, and selected model generation parameters (e.g. temperature, top_p, max_tokens, thinking_level).
* **When Data is Transmitted**: Data is transmitted to Google AI servers ONLY when an admin, user, or active WordPress plugin explicitly triggers an AI text generation request, performs an API key connectivity test, or clicks the button to fetch available Gemini models.
* **Terms of Service**: https://ai.google.dev/terms and https://policies.google.com/terms
* **Privacy Policy**: https://policies.google.com/privacy

== Installation ==

1. Upload the `yukdigitalz-connector-for-google-ai` plugin folder to the `/wp-content/plugins/` directory, or install via the WordPress Plugins menu.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Open the **YukDigitalz Connector AI** menu in the admin sidebar.
4. Enter your Gemini API Key under the **Gemini API & Models** tab (or define `YUKDICONFO_API_KEY` / `GEMINI_API_KEY` in `wp-config.php`, or use the official Connectors plugin).
5. Select your Primary Model (e.g. `gemini-4-hydrogen`), configure Thinking Level and Generation Defaults, and arrange Fallback Models under **Auto-Failover & Cooldown**.

== Frequently Asked Questions ==

= How does this connector plugin interact with WordPress Connectors and BYOK plugins? =
It operates as a pure companion connector. It never overwrites database options of other plugins or modifies prompt contents. It only intercepts outgoing Gemini `generateContent` calls when enabled and handles failover retries seamlessly.

= How do I use YukDigitalz Connector for Google AI in my theme or another plugin? =
Simply call the global function `yukdiconfo_generate( 'Your prompt here', array( 'thinking_level' => 'medium' ) )`. The engine will automatically manage model selection, thinking configuration, and failover.

= Is it safe to store API Keys in the database? =
Yes. All API keys are encrypted using authenticated **OpenSSL AES-256-GCM** encryption tied to your WordPress salt keys, and transmitted via the `x-goog-api-key` HTTP header. You can also define keys in `wp-config.php` for enterprise-grade immutability.

= What happens to retired Gemini 1.5 or Gemini 2.0 models when upgrading to 2.0.0? =
Version 2.0.0 includes an automatic migration routine that safely maps shut-down or superseded model IDs (`gemini-1.5-*`, `gemini-2.0-*`, `gemini-2.5-*`, `gemini-3.7-flash`) to their active Gemini 4 / Gemini 3 equivalents so your site never experiences 404 outages.

== Upgrade Notice ==

= 2.2.1 =
Adds automatic Caller / Plugin Attribution & Source filtering in Telemetry Logs so you can see exactly which plugin or theme calls Gemini, plus anti-autofill protection for Custom Model ID.

= 2.2.0 =
Full feature parity with AI Provider for Google! Adds native WordPress AI Client support for Image Generation (Imagen & Gemini Multimodal), Text-to-Speech (WAV), and Embeddings — all with multi-key rotation & telemetry.

= 2.1.0 =
Universal WordPress 7.0-7.2+ AI Client & Connectors Provider! Registers natively with WordPress Core AI Client so any plugin using wp_ai_client_prompt() gets Gemini 4/3 failover, key rotation, and telemetry.

= 2.0.1 =
WordPress 7.2 compatibility release with explicit Dashicons enqueue dependency, modern jQuery 4-ready admin script initialization, mysql2date() log formatting, and WordPress.org Plugin Check (PCP) compliance improvements.

= 2.0.0 =
Major Enterprise Architecture Upgrade: Native Gemini 4 & Gemini 3 model catalog, Thinking Levels (`thinkingConfig`), AES-256-GCM encryption, `x-goog-api-key` header auth, smart error classification, and critical AJAX bug fixes. Retired Gemini 1.5/2.0 models are automatically migrated.

== Changelog ==

= 2.2.1 =
* **Automatic Caller / Plugin Attribution**: Added lightweight stack-based caller detection (`Telemetry_Logger::detect_caller()`) that identifies the exact WordPress plugin or theme triggering each Gemini API request (across WP AI Client, Third-Party Interceptor, Direct API, Image, Embedding, and TTS).
* **Telemetry & Logs Source Filtering**: Upgraded the Telemetry Logs table to show human-readable plugin/theme caller names with execution channel badges, plus a new **Filter by Source** dropdown.
* **Anti-Autofill Protection for Custom Model ID**: Added `autocomplete="off"` and password-manager ignore attributes on the Custom / Fine-Tuned Model ID input, along with a clear active-override warning banner to prevent browser username autofill from overriding the primary model.

= 2.2.0 =
* **Full Multi-Modality Feature Parity (WordPress 7.0+ AI Client)**:
  * **Image Generation**: Added `Failover_Image_Model` (Imagen `:predict` endpoint) and `Failover_Text_And_Image_Model` (multimodal Gemini image output / Nano Banana) with aspect ratio & orientation support, multi-key rotation, and telemetry (`wp_ai_client_image`).
  * **Embedding Generation**: Added `Failover_Embedding_Model` (`:batchEmbedContents`) with automatic 100-item batch chunking, text & multimodal embeddings (`gemini-embedding-2*`), custom dimensions, multi-key rotation, and telemetry (`wp_ai_client_embedding`).
  * **Text-to-Speech (TTS)**: Added `Failover_Tts_Model` for Gemini TTS models (`*-tts`) with prebuilt voice selection, automatic PCM-to-WAV RIFF wrapping, multi-key rotation, and telemetry (`wp_ai_client_tts`).
* **Smart Adaptive Primary Key UI**: Automatically detects when the primary API key is managed by WordPress Connectors (`Settings → Connectors`), `wp-config.php`, or environment variables, displaying clear status badges and read-only protection while keeping Backup Keys editable for quota rotation.

= 2.1.0 =
* **Universal WordPress 7.0+ Core AI Client Provider**: Implemented native `WordPress\AiClient\AiClient` provider adapter (`Yukdiconfo_Google_Provider`, `Model_Metadata_Directory`, `Failover_Text_Model`, `Google_Request_Auth`) that registers automatically with `AiClient::defaultRegistry()` and appears in **Settings > Connectors**.
* **Zero-Conflict Dual-Mode Registration**: Automatically claims the official `google` provider slot when `ai-provider-for-google` is not active (making all plugins calling `wp_ai_client_prompt()` use our failover engine out of the box), or registers safely as `yukdigitalz-google` alongside `ai-provider-for-google`.
* **Two-Way Connectors Keychain Sync**: Reads API keys stored in WordPress 7.0+ *Settings > Connectors* (`connectors_ai_google_api_key`) and injects plugin-configured keys into the Core AI Client registry automatically.
* **Full AI Client Spec Support**: Supports multi-turn chat history, multimodal inputs, Structured JSON Output (`outputSchema`), Function Calling / Abilities API (`parametersJsonSchema` + `thoughtSignature` preservation), Web Search Grounding, and `thoughtsTokenCount` reporting.
* **Dashboard Visibility & Control**: Added WordPress Core AI Client registration status indicator in Overview & REST `/status`, plus an admin toggle under Auto-Failover & Cooldown.

= 2.0.1 =
* **WordPress 7.2 Compatibility**: Verified full compatibility with WordPress 7.2 and PHP 7.4–8.6; updated `Tested up to` to `7.2`.
* **Admin UI Future-Proofing**: Added explicit `dashicons` stylesheet dependency for admin views alongside the inline SVG admin menu icon.
* **JavaScript Modernization**: Updated admin script initialization to jQuery 4-ready `$(function () { ... })` shorthand for jQuery Migrate 3.6.0+ compatibility.
* **Telemetry Log Formatting**: Replaced `date_i18n( ..., strtotime() )` with `mysql2date()` for accurate local site timestamp formatting in audit logs.
* **WordPress.org Plugin Check (PCP) Compliance**: Removed duplicate `Tested up to` header from the main plugin PHP file and documented the dedicated Gemini API provider constant cleanly.

= 2.0.0 =
* **Architecture & AI Models**: Added native support for the official **Gemini 4** lineup (`gemini-4-hydrogen`, `gemini-4-argon`, `gemini-4-neon`, `gemini-4-carbon`) and active **Gemini 3** models (`gemini-3.8-flash`, `gemini-3.5-flash-lite`), removing shut-down Gemini 1.5 and 2.0 defaults with automatic upgrade migration.
* **Thinking Levels & Reasoning Parser**: Added full `thinkingConfig.thinkingLevel` (`default`, `low`, `medium`, `high`, `xhigh`) support, multi-part response parsing that separates internal thought parts from final text, and `thoughts_tokens` telemetry tracking.
* **Developer & REST API**: Standardized REST namespace to `yukdiconfo/v1` for strict WordPress.org compliance; added `thinking_level`, `top_p`, `response_mime_type`, `response_schema`, and `tools` support.
* **Security Hardening**: Upgraded API key encryption to authenticated **AES-256-GCM** (with backward-compatible decryption for v1.0.0 keys), migrated API requests from `?key=` query strings to `x-goog-api-key` headers, removed encrypted key payloads from AJAX responses, and removed uncached `wp_options` wildcard scans.
* **Critical Fixes**: Fixed fatal errors in `ajax_test_key()` and `ajax_fetch_models()`, fixed boolean toggle persistence for Third-Party Interceptor and Circuit Breaker, fixed duplicate passive telemetry logging, and fixed hardcoded 8-second timeout on intercepted requests.
* **Admin UX & Observability**: Added Generation Defaults & Thinking Level panel, Retry/Backoff tuning controls, active Circuit Breaker Cooldown viewer with one-click reset, expandable Failover Trails in Telemetry Logs, and GDPR privacy toggle to disable prompt/response preview storage.

= 1.0.0 =
* Initial official release of YukDigitalz Connector for Google AI for WordPress.
* Includes Intelligent 503/429 Auto-Failover, Multi-Key Rotation Pool, Circuit Breaker Transient Cooldown, Dynamic Model Fetcher, Pure Non-Intrusive Network Interceptor, Raw Payload Pass-Through, and Telemetry Audit Logs.
