<?php
namespace YukDigitalz\AIConnectorGoogle;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Telemetry_Logger
 *
 * Records Google AI / Gemini API requests, auto-failover traces, latency,
 * and token metrics (prompt, thoughts, and response tokens).
 */
class Telemetry_Logger {

	/**
	 * Table name without WP prefix.
	 */
	const TABLE_NAME = 'yukdiconfo_logs';

	/**
	 * Get full table name with prefix.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create or upgrade database table for telemetry logs.
	 */
	public static function create_table() {
		global $wpdb;
		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			timestamp datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			provider varchar(50) NOT NULL DEFAULT 'gemini',
			requested_model varchar(100) NOT NULL,
			resolved_model varchar(100) NOT NULL,
			status_code int(5) NOT NULL DEFAULT 200,
			is_success tinyint(1) NOT NULL DEFAULT 1,
			is_failover tinyint(1) NOT NULL DEFAULT 0,
			failover_attempts int(3) NOT NULL DEFAULT 0,
			failover_trail text NULL,
			latency_ms int(10) NOT NULL DEFAULT 0,
			prompt_tokens int(10) NOT NULL DEFAULT 0,
			thoughts_tokens int(10) NOT NULL DEFAULT 0,
			response_tokens int(10) NOT NULL DEFAULT 0,
			error_message text NULL,
			request_preview text NULL,
			response_preview text NULL,
			client_source varchar(100) NOT NULL DEFAULT 'wordpress',
			PRIMARY KEY  (id),
			KEY idx_timestamp (timestamp),
			KEY idx_resolved_model (resolved_model),
			KEY idx_is_failover (is_failover),
			KEY idx_status_code (status_code)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Log a request execution result.
	 *
	 * @param array $log_data Data to log.
	 * @return int|false Inserted row ID or false.
	 */
	public static function log( array $log_data ) {
		$settings = Settings::get_instance();
		if ( ! $settings->get( 'enable_telemetry', true ) ) {
			return false;
		}

		$log_previews = (bool) $settings->get( 'log_prompt_previews', true );

		global $wpdb;
		$table_name = self::get_table_name();

		$data = array(
			'timestamp'         => current_time( 'mysql' ),
			'provider'          => isset( $log_data['provider'] ) ? sanitize_text_field( $log_data['provider'] ) : 'gemini',
			'requested_model'   => isset( $log_data['requested_model'] ) ? sanitize_text_field( $log_data['requested_model'] ) : '',
			'resolved_model'    => isset( $log_data['resolved_model'] ) ? sanitize_text_field( $log_data['resolved_model'] ) : '',
			'status_code'       => isset( $log_data['status_code'] ) ? intval( $log_data['status_code'] ) : 200,
			'is_success'        => ! empty( $log_data['is_success'] ) ? 1 : 0,
			'is_failover'       => ! empty( $log_data['is_failover'] ) ? 1 : 0,
			'failover_attempts' => isset( $log_data['failover_attempts'] ) ? intval( $log_data['failover_attempts'] ) : 0,
			'failover_trail'    => isset( $log_data['failover_trail'] ) ? maybe_serialize( $log_data['failover_trail'] ) : '',
			'latency_ms'        => isset( $log_data['latency_ms'] ) ? intval( $log_data['latency_ms'] ) : 0,
			'prompt_tokens'     => isset( $log_data['prompt_tokens'] ) ? intval( $log_data['prompt_tokens'] ) : 0,
			'thoughts_tokens'   => isset( $log_data['thoughts_tokens'] ) ? intval( $log_data['thoughts_tokens'] ) : 0,
			'response_tokens'   => isset( $log_data['response_tokens'] ) ? intval( $log_data['response_tokens'] ) : 0,
			'error_message'     => isset( $log_data['error_message'] ) ? sanitize_textarea_field( $log_data['error_message'] ) : '',
			'request_preview'   => $log_previews && isset( $log_data['request_preview'] ) ? wp_strip_all_tags( mb_substr( (string) $log_data['request_preview'], 0, 500 ) ) : '',
			'response_preview'  => $log_previews && isset( $log_data['response_preview'] ) ? wp_strip_all_tags( mb_substr( (string) $log_data['response_preview'], 0, 500 ) ) : '',
			'client_source'     => isset( $log_data['client_source'] ) ? sanitize_text_field( $log_data['client_source'] ) : 'wordpress',
		);

		$format = array(
			'%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s',
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert( $table_name, $data, $format );

		// Periodically clean up old logs if table exceeds retention limits.
		if ( wp_rand( 1, 100 ) === 50 ) {
			self::prune_old_logs();
		}

		return $inserted ? $wpdb->insert_id : false;
	}

	/**
	 * Get recent logs for Admin Dashboard.
	 *
	 * @param int   $limit   Number of rows.
	 * @param int   $offset  Offset.
	 * @param array $filters Filter conditions.
	 * @return array
	 */
	public static function get_logs( $limit = 50, $offset = 0, $filters = array() ) {
		global $wpdb;
		$table_name = self::get_table_name();

		$where  = 'WHERE 1=1';
		$params = array();

		if ( ! empty( $filters['status'] ) ) {
			if ( 'success' === $filters['status'] ) {
				$where .= ' AND is_success = 1';
			} elseif ( 'error' === $filters['status'] ) {
				$where .= ' AND is_success = 0';
			} elseif ( 'failover' === $filters['status'] ) {
				$where .= ' AND is_failover = 1';
			}
		}

		if ( ! empty( $filters['model'] ) ) {
			$where   .= ' AND (requested_model = %s OR resolved_model = %s)';
			$params[] = sanitize_text_field( $filters['model'] );
			$params[] = sanitize_text_field( $filters['model'] );
		}

		if ( ! empty( $filters['source'] ) ) {
			$where   .= ' AND client_source = %s';
			$params[] = sanitize_text_field( $filters['source'] );
		}

		$params[] = intval( $limit );
		$params[] = intval( $offset );

		$query = "SELECT * FROM {$table_name} {$where} ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$prepared = $wpdb->prepare( $query, ...$params );

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		if ( empty( $rows ) ) {
			return array();
		}

		foreach ( $rows as &$row ) {
			if ( ! empty( $row['failover_trail'] ) ) {
				$row['failover_trail'] = maybe_unserialize( $row['failover_trail'] );
			}
		}

		return $rows;
	}

	/**
	 * Get total log count for pagination.
	 *
	 * @param array $filters Filter conditions.
	 * @return int
	 */
	public static function get_logs_count( $filters = array() ) {
		global $wpdb;
		$table_name = self::get_table_name();

		$where  = 'WHERE 1=1';
		$params = array();

		if ( ! empty( $filters['status'] ) ) {
			if ( 'success' === $filters['status'] ) {
				$where .= ' AND is_success = 1';
			} elseif ( 'error' === $filters['status'] ) {
				$where .= ' AND is_success = 0';
			} elseif ( 'failover' === $filters['status'] ) {
				$where .= ' AND is_failover = 1';
			}
		}

		if ( ! empty( $filters['model'] ) ) {
			$where   .= ' AND (requested_model = %s OR resolved_model = %s)';
			$params[] = sanitize_text_field( $filters['model'] );
			$params[] = sanitize_text_field( $filters['model'] );
		}

		if ( ! empty( $filters['source'] ) ) {
			$where   .= ' AND client_source = %s';
			$params[] = sanitize_text_field( $filters['source'] );
		}

		if ( ! empty( $params ) ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$query = $wpdb->prepare( "SELECT COUNT(*) FROM {$table_name} {$where}", ...$params );
		} else {
			$query = "SELECT COUNT(*) FROM {$table_name} {$where}"; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Get aggregated statistics for overview dashboard.
	 *
	 * @return array
	 */
	public static function get_stats() {
		global $wpdb;
		$table_name = self::get_table_name();

		// Check if table exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			self::create_table();
		}

		$sql = "SELECT 
			COUNT(*) AS total_requests,
			SUM(CASE WHEN is_success = 1 THEN 1 ELSE 0 END) AS success_count,
			SUM(CASE WHEN is_failover = 1 THEN 1 ELSE 0 END) AS failover_count,
			SUM(CASE WHEN status_code = 503 THEN 1 ELSE 0 END) AS error_503_count,
			SUM(prompt_tokens + thoughts_tokens + response_tokens) AS total_tokens,
			AVG(CASE WHEN is_success = 1 AND latency_ms > 0 THEN latency_ms ELSE NULL END) AS avg_latency
		FROM {$table_name} 
		WHERE client_source NOT IN ('live_playground', 'admin_test', 'admin_key_test', 'quick_test')"; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row( $sql, ARRAY_A );

		$total_requests  = isset( $row['total_requests'] ) ? (int) $row['total_requests'] : 0;
		$success_count   = isset( $row['success_count'] ) ? (int) $row['success_count'] : 0;
		$failover_count  = isset( $row['failover_count'] ) ? (int) $row['failover_count'] : 0;
		$error_503_count = isset( $row['error_503_count'] ) ? (int) $row['error_503_count'] : 0;
		$total_tokens    = isset( $row['total_tokens'] ) ? (int) $row['total_tokens'] : 0;
		$avg_latency     = isset( $row['avg_latency'] ) && null !== $row['avg_latency'] ? (int) round( $row['avg_latency'] ) : 0;

		$success_rate = $total_requests > 0 ? round( ( $success_count / $total_requests ) * 100, 1 ) : 100;

		return array(
			'total_requests'  => $total_requests,
			'success_count'   => $success_count,
			'success_rate'    => $success_rate,
			'failover_count'  => $failover_count,
			'error_503_count' => $error_503_count,
			'total_tokens'    => $total_tokens,
			'avg_latency_ms'  => $avg_latency,
		);
	}

	/**
	 * Clear all logs with strict capability checks.
	 *
	 * @param string $capability Capability required. Default 'manage_options'.
	 * @return bool
	 */
	public static function clear_logs( $capability = 'manage_options' ) {
		if ( ! current_user_can( $capability ) ) {
			return false;
		}

		global $wpdb;
		$table_name = self::get_table_name();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false !== $wpdb->query( "TRUNCATE TABLE {$table_name}" );
	}

	/**
	 * Prune old logs based on retention days and max rows.
	 */
	public static function prune_old_logs() {
		global $wpdb;
		$table_name = self::get_table_name();
		$settings   = Settings::get_instance();

		$days = max( 1, (int) $settings->get( 'log_retention_days', 30 ) );

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table_name} WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY)", // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$days
			)
		);

		$max_rows = max( 50, (int) $settings->get( 'max_log_rows', 1000 ) );

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );

		if ( $total > $max_rows ) {
			$excess = $total - $max_rows;

			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table_name} ORDER BY id ASC LIMIT %d", // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$excess
				)
			);
		}
	}

	/**
	 * Detect the originating plugin, theme, or component triggering a Gemini API call.
	 *
	 * Uses lightweight stack inspection (no arguments copied) to attribute API usage
	 * to the exact WordPress plugin or theme for enterprise observability.
	 *
	 * @since 2.2.1
	 *
	 * @param string $channel Execution channel (e.g. 'wp_ai_client', 'third_party_intercepted', 'direct', 'rest_api').
	 * @return string Structured source identifier (e.g. 'gitaz-ai|wp_ai_client' or 'live_playground').
	 */
	public static function detect_caller( $channel = 'direct' ) {
		$channel = sanitize_text_field( (string) $channel );

		// Preserve internal test/playground channels unchanged so stats filtering stays exact.
		$internal_channels = array( 'live_playground', 'admin_key_test', 'admin_test', 'quick_test' );
		if ( in_array( $channel, $internal_channels, true ) ) {
			return $channel;
		}

		// Already enriched with caller|channel format.
		if ( strpos( $channel, '|' ) !== false ) {
			return substr( $channel, 0, 100 );
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Lightweight arg-free stack inspection for plugin caller attribution in telemetry logs.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 );

		$own_dir     = defined( 'YUKDICONFO_PLUGIN_DIR' ) ? wp_normalize_path( YUKDICONFO_PLUGIN_DIR ) : '';
		$plugins_dir = defined( 'WP_PLUGIN_DIR' ) ? trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ) : '';
		$mu_dir      = defined( 'WPMU_PLUGIN_DIR' ) ? trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) ) : '';
		$themes_dir  = function_exists( 'get_theme_root' ) ? trailingslashit( wp_normalize_path( get_theme_root() ) ) : '';

		$detected_caller = '';

		foreach ( $trace as $frame ) {
			if ( empty( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}

			$file = wp_normalize_path( $frame['file'] );

			// Skip frames inside this plugin.
			if ( ! empty( $own_dir ) && strpos( $file, $own_dir ) === 0 ) {
				continue;
			}

			// Skip WordPress Core files.
			if ( strpos( $file, '/wp-includes/' ) !== false || strpos( $file, '/wp-admin/' ) !== false ) {
				continue;
			}

			// 1. Standard plugin inside wp-content/plugins/.
			if ( ! empty( $plugins_dir ) && strpos( $file, $plugins_dir ) === 0 ) {
				$rel  = substr( $file, strlen( $plugins_dir ) );
				$slug = explode( '/', $rel )[0];
				$slug = preg_replace( '/\.php$/', '', $slug );
				if ( ! empty( $slug ) ) {
					$detected_caller = sanitize_key( $slug );
					break;
				}
			}

			// 2. Must-use plugin inside wp-content/mu-plugins/.
			if ( ! empty( $mu_dir ) && strpos( $file, $mu_dir ) === 0 ) {
				$rel  = substr( $file, strlen( $mu_dir ) );
				$slug = preg_replace( '/\.php$/', '', explode( '/', $rel )[0] );
				if ( ! empty( $slug ) ) {
					$detected_caller = 'mu:' . sanitize_key( $slug );
					break;
				}
			}

			// 3. Theme inside wp-content/themes/.
			if ( ! empty( $themes_dir ) && strpos( $file, $themes_dir ) === 0 ) {
				$rel  = substr( $file, strlen( $themes_dir ) );
				$slug = explode( '/', $rel )[0];
				if ( ! empty( $slug ) ) {
					$detected_caller = 'theme:' . sanitize_key( $slug );
					break;
				}
			}
		}

		if ( empty( $detected_caller ) ) {
			return substr( $channel, 0, 100 );
		}

		return substr( $detected_caller . '|' . $channel, 0, 100 );
	}

	/**
	 * Parse a stored client_source string into human-readable caller name and channel label.
	 *
	 * @since 2.2.1
	 *
	 * @param string $raw_source Raw client_source column value.
	 * @return array{caller: string, channel: string, raw: string}
	 */
	public static function parse_source_display( $raw_source ) {
		$raw_source = (string) $raw_source;

		$channel_labels = array(
			'wp_ai_client'            => 'WP AI Client',
			'wp_ai_client_image'      => 'WP AI Client (Image)',
			'wp_ai_client_embedding'  => 'WP AI Client (Embed)',
			'wp_ai_client_tts'        => 'WP AI Client (TTS)',
			'third_party_intercepted' => 'Intercepted',
			'passive_network_monitor' => 'Passive Monitor',
			'passive_monitor'         => 'Passive Monitor',
			'rest_api'                => 'REST API',
			'live_playground'         => 'Live Playground',
			'admin_key_test'          => 'Key Test',
			'direct'                  => 'Direct API',
			'wordpress'               => 'WordPress',
		);

		if ( strpos( $raw_source, '|' ) !== false ) {
			list( $caller_slug, $channel_key ) = explode( '|', $raw_source, 2 );
			$caller_label                      = self::format_caller_label( $caller_slug );
			$channel_label                     = isset( $channel_labels[ $channel_key ] ) ? $channel_labels[ $channel_key ] : $channel_key;

			return array(
				'caller'  => $caller_label,
				'channel' => $channel_label,
				'raw'     => $raw_source,
			);
		}

		$fallback_label = isset( $channel_labels[ $raw_source ] ) ? $channel_labels[ $raw_source ] : $raw_source;
		return array(
			'caller'  => $fallback_label,
			'channel' => '',
			'raw'     => $raw_source,
		);
	}

	/**
	 * Convert a caller slug (plugin/theme/mu-plugin) into a readable display name.
	 *
	 * @param string $slug Caller slug.
	 * @return string
	 */
	private static function format_caller_label( $slug ) {
		static $plugin_names = null;

		if ( strpos( $slug, 'theme:' ) === 0 ) {
			$theme_slug = substr( $slug, 6 );
			return 'Theme: ' . ucwords( str_replace( array( '-', '_' ), ' ', $theme_slug ) );
		}

		if ( strpos( $slug, 'mu:' ) === 0 ) {
			$mu_slug = substr( $slug, 3 );
			return 'MU: ' . ucwords( str_replace( array( '-', '_' ), ' ', $mu_slug ) );
		}

		// Resolve real plugin Name from WordPress plugin registry once per request.
		if ( null === $plugin_names ) {
			$plugin_names = array();
			if ( ! function_exists( 'get_plugins' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'get_plugins' ) ) {
				foreach ( get_plugins() as $plugin_file => $plugin_data ) {
					$dir_slug = explode( '/', $plugin_file )[0];
					$dir_slug = sanitize_key( preg_replace( '/\.php$/', '', $dir_slug ) );
					if ( ! empty( $dir_slug ) && ! empty( $plugin_data['Name'] ) ) {
						$plugin_names[ $dir_slug ] = $plugin_data['Name'];
					}
				}
			}
		}

		if ( isset( $plugin_names[ $slug ] ) ) {
			return $plugin_names[ $slug ];
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
	}

	/**
	 * Get distinct client_source values recorded in telemetry logs for filter dropdown.
	 *
	 * @since 2.2.1
	 *
	 * @return array<int, string>
	 */
	public static function get_distinct_sources() {
		global $wpdb;
		$table_name = self::get_table_name();

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_col( "SELECT DISTINCT client_source FROM {$table_name} WHERE client_source != '' ORDER BY client_source ASC LIMIT 100" );

		return is_array( $results ) ? $results : array();
	}
}
