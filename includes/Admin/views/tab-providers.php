<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$yukdiconfo_settings        = \YukDigitalz\AIConnectorGoogle\Settings::get_instance();
$yukdiconfo_gemini_key      = $yukdiconfo_settings->get_gemini_api_key();
$yukdiconfo_key_source      = $yukdiconfo_settings->get_key_source();
$yukdiconfo_is_external_key = in_array( $yukdiconfo_key_source, array( 'wp_connectors', 'wp-config.php', 'environment' ), true );
$yukdiconfo_has_wp_connect  = class_exists( '\WordPress\AiClient\AiClient' );
$yukdiconfo_backup_keys     = $yukdiconfo_settings->get( 'gemini_backup_keys', array() );
$yukdiconfo_primary_model   = $yukdiconfo_settings->get( 'primary_model', \YukDigitalz\AIConnectorGoogle\Settings::DEFAULT_PRIMARY_MODEL );
$yukdiconfo_custom_model_id = $yukdiconfo_settings->get( 'custom_model_id', '' );
$yukdiconfo_dynamic_models  = $yukdiconfo_settings->get_dynamic_models();
$yukdiconfo_last_fetched    = $yukdiconfo_settings->get( 'models_last_fetched', 0 );
$yukdiconfo_thinking_level  = $yukdiconfo_settings->get( 'thinking_level', 'default' );
$yukdiconfo_thinking_levels = yukdiconfo_get_thinking_levels();

// Group models by family for clean enterprise display.
$yukdiconfo_all_models     = yukdiconfo_get_all_models();
$yukdiconfo_grouped_models = array(
	'Gemini 4 Series' => array(),
	'Gemini 3 Series' => array(),
	'Other & Live API Models' => array(),
);

foreach ( $yukdiconfo_all_models as $yukdiconfo_m_id => $yukdiconfo_m_info ) {
	$yukdiconfo_family = is_array( $yukdiconfo_m_info ) && ! empty( $yukdiconfo_m_info['family'] ) ? $yukdiconfo_m_info['family'] : '';
	if ( 'Gemini 4' === $yukdiconfo_family || strpos( $yukdiconfo_m_id, 'gemini-4' ) === 0 ) {
		$yukdiconfo_grouped_models['Gemini 4 Series'][ $yukdiconfo_m_id ] = $yukdiconfo_m_info;
	} elseif ( 'Gemini 3' === $yukdiconfo_family || strpos( $yukdiconfo_m_id, 'gemini-3' ) === 0 ) {
		$yukdiconfo_grouped_models['Gemini 3 Series'][ $yukdiconfo_m_id ] = $yukdiconfo_m_info;
	} else {
		$yukdiconfo_grouped_models['Other & Live API Models'][ $yukdiconfo_m_id ] = $yukdiconfo_m_info;
	}
}
?>

<form id="yuk-ai-settings-form-providers">
	<input type="hidden" name="form_type" value="providers">

	<!-- Section 1: API Keys & Rotation Pool -->
	<div class="yuk-ai-card">
		<div class="yuk-ai-card-header">
			<h2><span class="dashicons dashicons-key"></span> <?php esc_html_e( 'Google AI Studio API Keys', 'yukdigitalz-connector-for-google-ai' ); ?></h2>
		</div>
		<div class="yuk-ai-card-body">
			<div class="yuk-ai-notice-inline yuk-ai-notice-info">
				<span class="dashicons dashicons-lock"></span>
				<div>
					<strong><?php esc_html_e( 'Enterprise Authenticated Encryption (AES-256-GCM)', 'yukdigitalz-connector-for-google-ai' ); ?></strong>
					<p><?php esc_html_e( 'API Keys are encrypted with OpenSSL AES-256-GCM prior to database storage and transmitted exclusively via the x-goog-api-key HTTP header. You can also define YUKDICONFO_API_KEY or GEMINI_API_KEY in wp-config.php.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
				</div>
			</div>

			<div class="yuk-ai-providers-accordion">
				<div class="yuk-ai-provider-box <?php echo esc_attr( ! empty( $yukdiconfo_gemini_key ) ? 'yuk-ai-box-connected' : '' ); ?>">
					<div class="yuk-ai-provider-box-header">
						<div class="yuk-ai-provider-title">
							<span class="dashicons dashicons-admin-network"></span>
							<span><?php esc_html_e( 'Primary Gemini API Key', 'yukdigitalz-connector-for-google-ai' ); ?></span>
							<?php if ( 'wp_connectors' === $yukdiconfo_key_source ) : ?>
								<span class="yuk-ai-badge-secure"><?php esc_html_e( 'Managed via WordPress Connectors', 'yukdigitalz-connector-for-google-ai' ); ?></span>
							<?php elseif ( 'wp-config.php' === $yukdiconfo_key_source ) : ?>
								<span class="yuk-ai-badge-secure"><?php esc_html_e( 'Locked via wp-config.php', 'yukdigitalz-connector-for-google-ai' ); ?></span>
							<?php elseif ( 'environment' === $yukdiconfo_key_source ) : ?>
								<span class="yuk-ai-badge-secure"><?php esc_html_e( 'Managed via Environment Variable', 'yukdigitalz-connector-for-google-ai' ); ?></span>
							<?php endif; ?>
						</div>
						<div class="yuk-ai-input-with-button">
							<?php if ( $yukdiconfo_has_wp_connect ) : ?>
								<a href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>" class="button button-secondary">
									<span class="dashicons dashicons-admin-links" style="margin-top: 3px;"></span> <?php esc_html_e( 'Settings → Connectors', 'yukdigitalz-connector-for-google-ai' ); ?>
								</a>
							<?php endif; ?>
							<a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener noreferrer" class="button button-link">
								Google AI Studio <span class="dashicons dashicons-external"></span>
							</a>
						</div>
					</div>
					<div class="yuk-ai-provider-box-body">
						<?php if ( $yukdiconfo_is_external_key ) : ?>
							<div class="yuk-ai-input-with-button">
								<input type="text" id="gemini_api_key" class="regular-text yuk-ai-input-code" value="<?php echo esc_attr( $yukdiconfo_settings->get_masked_key() ); ?>" readonly="readonly" disabled="disabled">
								<button type="button" id="yuk-ai-btn-test-key" class="button button-secondary">
									<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Test API Key', 'yukdigitalz-connector-for-google-ai' ); ?>
								</button>
							</div>
							<p class="description" style="margin-top: 8px;">
								<?php
								if ( 'wp_connectors' === $yukdiconfo_key_source ) {
									esc_html_e( 'Your primary API key is actively managed by WordPress Connectors (Settings → Connectors). No need to re-enter it here — simply add Backup Keys below for 429 quota rotation.', 'yukdigitalz-connector-for-google-ai' );
								} elseif ( 'wp-config.php' === $yukdiconfo_key_source ) {
									esc_html_e( 'Your primary API key is defined as a constant in wp-config.php. You can still add Backup Keys below for multi-key failover rotation.', 'yukdigitalz-connector-for-google-ai' );
								} else {
									esc_html_e( 'Your primary API key is provided by a server environment variable. You can still add Backup Keys below for multi-key failover rotation.', 'yukdigitalz-connector-for-google-ai' );
								}
								?>
							</p>
						<?php else : ?>
							<div class="yuk-ai-input-with-button">
								<input type="password" name="gemini_api_key" id="gemini_api_key" class="regular-text yuk-ai-secret-input yuk-ai-input-code" value="<?php echo esc_attr( $yukdiconfo_settings->get_masked_key() ); ?>" placeholder="AIzaSy..." autocomplete="off">
								<button type="button" class="button yuk-ai-btn-toggle-mask" data-target="gemini_api_key" aria-label="<?php esc_attr_e( 'Toggle API Key Visibility', 'yukdigitalz-connector-for-google-ai' ); ?>">
									<span class="dashicons dashicons-visibility"></span>
								</button>
								<button type="button" id="yuk-ai-btn-test-key" class="button button-secondary">
									<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Test API Key', 'yukdigitalz-connector-for-google-ai' ); ?>
								</button>
							</div>
							<?php if ( $yukdiconfo_has_wp_connect ) : ?>
								<p class="description" style="margin-top: 8px;">
									<?php esc_html_e( 'Enter your Gemini API key here (encrypted with AES-256-GCM) or manage it centrally in Settings → Connectors.', 'yukdigitalz-connector-for-google-ai' ); ?>
								</p>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				</div>

				<div class="yuk-ai-provider-box">
					<div class="yuk-ai-provider-box-header">
						<div class="yuk-ai-provider-title">
							<span class="dashicons dashicons-update"></span>
							<span><?php esc_html_e( 'Backup Keys (Quota Rotation Pool)', 'yukdigitalz-connector-for-google-ai' ); ?></span>
						</div>
					</div>
					<div class="yuk-ai-provider-box-body">
						<p class="description" style="margin-bottom: 12px;">
							<?php esc_html_e( 'When 429 quota/rate limit or 401/403 authentication errors occur, the failover router automatically rotates to the next available API key in this pool.', 'yukdigitalz-connector-for-google-ai' ); ?>
						</p>

						<div id="yuk-ai-backup-keys-list" class="yuk-ai-sortable-list">
							<?php if ( ! empty( $yukdiconfo_backup_keys ) && is_array( $yukdiconfo_backup_keys ) ) : ?>
								<?php foreach ( $yukdiconfo_backup_keys as $yukdiconfo_bk_enc ) : ?>
									<?php
									$yukdiconfo_raw_key = is_string( $yukdiconfo_bk_enc ) ? \YukDigitalz\AIConnectorGoogle\Security::decrypt( $yukdiconfo_bk_enc ) : ( is_scalar( $yukdiconfo_bk_enc ) ? (string) $yukdiconfo_bk_enc : '' );
									$yukdiconfo_masked  = \YukDigitalz\AIConnectorGoogle\Security::mask_api_key( $yukdiconfo_raw_key );
									?>
									<div class="yuk-ai-fallback-row">
										<span class="yuk-ai-drag-handle dashicons dashicons-menu"></span>
										<input type="password" name="gemini_backup_keys[]" class="regular-text yuk-ai-secret-input yuk-ai-input-code" value="<?php echo esc_attr( $yukdiconfo_masked ); ?>" placeholder="AIzaSy..." autocomplete="off">
										<button type="button" class="button button-link-delete yuk-ai-btn-remove-key" aria-label="<?php esc_attr_e( 'Remove Backup Key', 'yukdigitalz-connector-for-google-ai' ); ?>">
											<span class="dashicons dashicons-trash"></span>
										</button>
									</div>
								<?php endforeach; ?>
							<?php else : ?>
								<div class="yuk-ai-fallback-row">
									<span class="yuk-ai-drag-handle dashicons dashicons-menu"></span>
									<input type="password" name="gemini_backup_keys[]" class="regular-text yuk-ai-secret-input yuk-ai-input-code" value="" placeholder="AIzaSy..." autocomplete="off">
									<button type="button" class="button button-link-delete yuk-ai-btn-remove-key" aria-label="<?php esc_attr_e( 'Remove Backup Key', 'yukdigitalz-connector-for-google-ai' ); ?>">
										<span class="dashicons dashicons-trash"></span>
									</button>
								</div>
							<?php endif; ?>
						</div>

						<button type="button" id="yuk-ai-btn-add-backup-key" class="button button-secondary" style="margin-top: 12px;">
							<span class="dashicons dashicons-plus-alt"></span> <?php esc_html_e( 'Add Another Backup Key', 'yukdigitalz-connector-for-google-ai' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
	</div>

	<!-- Section 2: Model Configuration & Interactive Model Cards -->
	<div class="yuk-ai-card">
		<div class="yuk-ai-card-header">
			<h2><span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Google Gemini AI Models', 'yukdigitalz-connector-for-google-ai' ); ?></h2>
			<div class="yuk-ai-card-actions">
				<button type="button" id="yuk-ai-btn-fetch-models" class="button button-secondary">
					<span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Fetch Latest Models from Google', 'yukdigitalz-connector-for-google-ai' ); ?>
				</button>
			</div>
		</div>
		<div class="yuk-ai-card-body">
			<?php if ( ! empty( $yukdiconfo_last_fetched ) ) : ?>
				<div class="yuk-ai-notice-inline yuk-ai-notice-info">
					<span class="dashicons dashicons-calendar-alt"></span>
					<?php
					printf(
						/* translators: 1: time ago string, 2: number of models */
						esc_html__( 'Last synced with Google AI Studio: %1$s ago (%2$d models available).', 'yukdigitalz-connector-for-google-ai' ),
						esc_html( human_time_diff( $yukdiconfo_last_fetched, time() ) ),
						count( $yukdiconfo_dynamic_models )
					);
					?>
				</div>
			<?php endif; ?>

			<p class="description" style="margin-bottom: 15px;">
				<?php esc_html_e( 'Select the primary model for all WordPress AI generations. All Gemini 4 & Gemini 3 models feature a 1M-token context window and configurable Thinking Levels.', 'yukdigitalz-connector-for-google-ai' ); ?>
			</p>

			<?php foreach ( $yukdiconfo_grouped_models as $yukdiconfo_group_title => $yukdiconfo_group_items ) : ?>
				<?php
				if ( empty( $yukdiconfo_group_items ) ) {
					continue;
				}
				?>
				<h3 class="yuk-ai-model-group-heading"><?php echo esc_html( $yukdiconfo_group_title ); ?></h3>
				<div class="yuk-ai-models-grid">
					<?php
					foreach ( $yukdiconfo_group_items as $yukdiconfo_m_id => $yukdiconfo_m_info ) :
						$yukdiconfo_m_name       = is_array( $yukdiconfo_m_info ) && isset( $yukdiconfo_m_info['name'] ) ? $yukdiconfo_m_info['name'] : $yukdiconfo_m_id;
						$yukdiconfo_m_tier       = is_array( $yukdiconfo_m_info ) && ! empty( $yukdiconfo_m_info['tier'] ) ? $yukdiconfo_m_info['tier'] : ( strpos( $yukdiconfo_m_id, 'flash' ) !== false ? 'FAST / FLASH' : 'GEMINI API' );
						$yukdiconfo_m_desc       = is_array( $yukdiconfo_m_info ) && ! empty( $yukdiconfo_m_info['description'] ) ? $yukdiconfo_m_info['description'] : '';
						$yukdiconfo_m_thinking   = is_array( $yukdiconfo_m_info ) && ! empty( $yukdiconfo_m_info['supports_thinking'] );
						$yukdiconfo_m_deprecated = is_array( $yukdiconfo_m_info ) && ! empty( $yukdiconfo_m_info['is_deprecated'] );
						$yukdiconfo_is_active    = ( $yukdiconfo_m_id === $yukdiconfo_primary_model );
						?>
						<label class="yuk-ai-model-card <?php echo esc_attr( $yukdiconfo_is_active ? 'yuk-ai-model-card-active' : '' ); ?> <?php echo esc_attr( $yukdiconfo_m_deprecated ? 'yuk-ai-model-card-deprecated' : '' ); ?>">
							<div class="yuk-ai-model-card-top">
								<span class="yuk-ai-model-pill <?php echo esc_attr( $yukdiconfo_m_deprecated ? 'yuk-ai-model-pill-warn' : '' ); ?>"><?php echo esc_html( $yukdiconfo_m_tier ); ?></span>
								<?php if ( $yukdiconfo_is_active ) : ?>
									<span class="yuk-ai-speed-tag"><span class="dashicons dashicons-yes"></span> <?php esc_html_e( 'ACTIVE', 'yukdigitalz-connector-for-google-ai' ); ?></span>
								<?php elseif ( $yukdiconfo_m_thinking ) : ?>
									<span class="yuk-ai-thinking-badge"><?php esc_html_e( 'Thinking', 'yukdigitalz-connector-for-google-ai' ); ?></span>
								<?php endif; ?>
							</div>

							<div class="yuk-ai-model-card-body">
								<input type="radio" name="primary_model" value="<?php echo esc_attr( $yukdiconfo_m_id ); ?>" <?php checked( $yukdiconfo_primary_model, $yukdiconfo_m_id ); ?>>
								<div>
									<div class="yuk-ai-model-card-title"><?php echo esc_html( $yukdiconfo_m_name ); ?></div>
									<div class="yuk-ai-model-card-id"><code><?php echo esc_html( $yukdiconfo_m_id ); ?></code></div>
									<?php if ( ! empty( $yukdiconfo_m_desc ) ) : ?>
										<div class="yuk-ai-model-card-desc"><?php echo esc_html( $yukdiconfo_m_desc ); ?></div>
									<?php endif; ?>
								</div>
							</div>
						</label>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>

			<!-- Custom Model ID Field -->
			<div class="yuk-ai-form-group" style="margin-top: 25px;">
				<label for="custom_model_id"><strong><?php esc_html_e( 'Custom / Fine-Tuned Model ID', 'yukdigitalz-connector-for-google-ai' ); ?></strong></label>
				<input type="text" name="custom_model_id" id="custom_model_id" class="large-text yuk-ai-input-code" value="<?php echo esc_attr( $yukdiconfo_custom_model_id ); ?>" placeholder="e.g. tunedModels/my-custom-gemini-123" autocomplete="off" data-lpignore="true" data-1p-ignore="true" spellcheck="false">
				<?php if ( ! empty( $yukdiconfo_custom_model_id ) ) : ?>
					<div class="yuk-ai-notice-inline yuk-ai-notice-warning" style="margin-top: 10px; margin-bottom: 6px;">
						<span class="dashicons dashicons-warning"></span>
						<div>
							<?php
							printf(
								/* translators: %s: custom model ID */
								esc_html__( 'Custom Model Override Active: %s is currently overriding your selected Primary Model above. Clear this field if you want to use the selected Primary Model.', 'yukdigitalz-connector-for-google-ai' ),
								'<code>' . esc_html( $yukdiconfo_custom_model_id ) . '</code>'
							);
							?>
						</div>
					</div>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Optional: Enter a fine-tuned model ID or specific preview checkpoint from Google AI Studio to override the selected primary model.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
			</div>
		</div>
	</div>

	<!-- Section 3: Generation Defaults & Thinking Configuration -->
	<div class="yuk-ai-card">
		<div class="yuk-ai-card-header">
			<h2><span class="dashicons dashicons-sliders"></span> <?php esc_html_e( 'Generation Defaults & Thinking Level', 'yukdigitalz-connector-for-google-ai' ); ?></h2>
		</div>
		<div class="yuk-ai-card-body">
			<div class="yuk-ai-grid yuk-ai-grid-2col">
				<div class="yuk-ai-form-group">
					<label for="thinking_level"><strong><?php esc_html_e( 'Default Thinking Level (Gemini 4 & 3)', 'yukdigitalz-connector-for-google-ai' ); ?></strong></label>
					<select name="thinking_level" id="thinking_level" class="yuk-ai-select-lg" style="width: 100%;">
						<?php foreach ( $yukdiconfo_thinking_levels as $yukdiconfo_lvl_key => $yukdiconfo_lvl_label ) : ?>
							<option value="<?php echo esc_attr( $yukdiconfo_lvl_key ); ?>" <?php selected( $yukdiconfo_thinking_level, $yukdiconfo_lvl_key ); ?>>
								<?php echo esc_html( $yukdiconfo_lvl_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Controls internal reasoning depth via thinkingConfig.thinkingLevel. Ignored automatically for models that do not support thinking levels.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
				</div>

				<div class="yuk-ai-form-group">
					<label for="default_max_tokens"><strong><?php esc_html_e( 'Default Max Output Tokens', 'yukdigitalz-connector-for-google-ai' ); ?></strong></label>
					<input type="number" name="default_max_tokens" id="default_max_tokens" class="regular-text" value="<?php echo esc_attr( $yukdiconfo_settings->get( 'default_max_tokens', 8192 ) ); ?>" min="128" max="65536" step="128">
					<p class="description"><?php esc_html_e( 'Default: 8192 (Max: 65536). Includes both internal thinking tokens and final output tokens.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
				</div>

				<div class="yuk-ai-form-group">
					<label for="default_temperature"><strong><?php esc_html_e( 'Default Temperature (0.0 – 2.0)', 'yukdigitalz-connector-for-google-ai' ); ?></strong></label>
					<input type="number" name="default_temperature" id="default_temperature" class="regular-text" value="<?php echo esc_attr( $yukdiconfo_settings->get( 'default_temperature', 1.0 ) ); ?>" min="0" max="2" step="0.1">
					<p class="description"><?php esc_html_e( 'Google recommends keeping temperature at 1.0 for Gemini 4 & Gemini 3 reasoning models.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
				</div>

				<div class="yuk-ai-form-group">
					<label for="default_top_p"><strong><?php esc_html_e( 'Default Top-P (0.0 – 1.0)', 'yukdigitalz-connector-for-google-ai' ); ?></strong></label>
					<input type="number" name="default_top_p" id="default_top_p" class="regular-text" value="<?php echo esc_attr( $yukdiconfo_settings->get( 'default_top_p', 0.95 ) ); ?>" min="0" max="1" step="0.05">
					<p class="description"><?php esc_html_e( 'Nucleus sampling probability threshold. Default: 0.95.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
				</div>
			</div>

			<div class="yuk-ai-form-group">
				<label for="system_instruction"><strong><?php esc_html_e( 'Default System Instruction', 'yukdigitalz-connector-for-google-ai' ); ?></strong></label>
				<textarea name="system_instruction" id="system_instruction" class="large-text" rows="3"><?php echo esc_textarea( $yukdiconfo_settings->get( 'system_instruction', '' ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Applied to direct yukdiconfo_generate() and REST API calls unless overridden per request. Never modifies third-party plugin prompts.', 'yukdigitalz-connector-for-google-ai' ); ?></p>
			</div>
		</div>
	</div>

	<!-- Save Button -->
	<div class="yuk-ai-input-with-button" style="margin-top: 20px;">
		<button type="submit" class="button button-primary button-hero" id="yuk-ai-btn-save-providers">
			<span class="dashicons dashicons-saved"></span> <?php esc_html_e( 'Save Gemini Settings', 'yukdigitalz-connector-for-google-ai' ); ?>
		</button>
		<span class="spinner" id="yuk-ai-save-spinner"></span>
	</div>
</form>
