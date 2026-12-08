<?php
/**
 * Plugin Name:       YukDigitalz Connector for Google AI
 * Plugin URI:        https://yukdigitalz.com/yukdigitalz-connector-for-google-ai
 * Description:       Enterprise Google AI Studio & Gemini API connector for WordPress: Native Gemini 4 & Gemini 3 support with Thinking Levels, 503/429 auto-failover, multi-key rotation, circuit breaker cooldowns, and usage telemetry.
 * Version:           2.2.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            shihela
 * Author URI:        https://yukdigitalz.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       yukdigitalz-connector-for-google-ai
 * Domain Path:       /languages
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define Plugin Constants.
define( 'YUKDICONFO_VERSION', '2.2.1' );
define( 'YUKDICONFO_PLUGIN_FILE', __FILE__ );
define( 'YUKDICONFO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'YUKDICONFO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'YUKDICONFO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Autoloader inclusion.
 */
require_once YUKDICONFO_PLUGIN_DIR . 'includes/class-autoloader.php';

// Register autoloader for YukDigitalz\AIConnectorGoogle namespace.
\YukDigitalz\AIConnectorGoogle\Autoloader::register();

/**
 * Public Helper Functions and Global APIs.
 */
require_once YUKDICONFO_PLUGIN_DIR . 'includes/Api/class-public-helpers.php';

/**
 * Main Plugin Initialization Singleton.
 */
final class Yukdiconfo_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Yukdiconfo_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Yukdiconfo_Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->maybe_upgrade();
		$this->init_hooks();
	}

	/**
	 * Run idempotent database and settings migrations on plugin updates.
	 */
	private function maybe_upgrade() {
		$installed_version = get_option( 'yukdiconfo_db_version', '0.0.0' );
		if ( version_compare( $installed_version, YUKDICONFO_VERSION, '<' ) ) {
			\YukDigitalz\AIConnectorGoogle\Telemetry_Logger::create_table();
			$settings = \YukDigitalz\AIConnectorGoogle\Settings::get_instance();
			$settings->migrate_retired_models();
			update_option( 'yukdiconfo_db_version', YUKDICONFO_VERSION );
		}
	}

	/**
	 * Initialize WordPress hooks.
	 */
	private function init_hooks() {
		// Initialize native WordPress 7.0+ Core AI Client & Connectors provider adapter.
		\YukDigitalz\AIConnectorGoogle\AiClient\Ai_Client_Bootstrap::get_instance();

		// Initialize Compatibility Bridge for 3rd party AI plugins calling Google API.
		\YukDigitalz\AIConnectorGoogle\Engine\Compatibility_Bridge::get_instance();

		// Initialize REST API.
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Initialize Admin Interface if in WP-Admin.
		if ( is_admin() ) {
			\YukDigitalz\AIConnectorGoogle\Admin\Admin_Menu::get_instance();
			\YukDigitalz\AIConnectorGoogle\Admin\Ajax_Handler::get_instance();
		}
	}

	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes() {
		$rest_controller = new \YukDigitalz\AIConnectorGoogle\Api\Rest_Controller();
		$rest_controller->register_routes();
	}

	/**
	 * Activation hook callback.
	 */
	public static function activate() {
		// Set default settings if not already present.
		$settings = \YukDigitalz\AIConnectorGoogle\Settings::get_instance();
		$settings->ensure_defaults();
		$settings->migrate_retired_models();

		// Create or upgrade database table for telemetry logs.
		\YukDigitalz\AIConnectorGoogle\Telemetry_Logger::create_table();
		update_option( 'yukdiconfo_db_version', YUKDICONFO_VERSION );

		// Flush rewrite rules for REST endpoints if needed.
		flush_rewrite_rules();
	}

	/**
	 * Deactivation hook callback.
	 */
	public static function deactivate() {
		// Clear active circuit breaker cooldown transients.
		\YukDigitalz\AIConnectorGoogle\Settings::clear_all_cooldowns();
		flush_rewrite_rules();
	}
}

// Register lifecycle hooks.
register_activation_hook( __FILE__, array( 'Yukdiconfo_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Yukdiconfo_Plugin', 'deactivate' ) );

// Run plugin.
add_action( 'plugins_loaded', array( 'Yukdiconfo_Plugin', 'get_instance' ) );
