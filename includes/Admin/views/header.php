<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$yukdiconfo_current_tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$yukdiconfo_settings       = \YukDigitalz\AIConnectorGoogle\Settings::get_instance();
$yukdiconfo_active_model   = $yukdiconfo_settings->get_effective_model();
$yukdiconfo_thinking_level = $yukdiconfo_settings->get( 'thinking_level', 'default' );
$yukdiconfo_gemini_key     = $yukdiconfo_settings->get_gemini_api_key();
$yukdiconfo_is_key_set     = ! empty( $yukdiconfo_gemini_key );
?>

<div class="yuk-ai-header-container">
	<!-- Hidden H1 & wp-header-end for WordPress notice placement isolation -->
	<h1 class="wp-heading-inline screen-reader-text"><?php esc_html_e( 'YukDigitalz Connector for Google AI', 'yukdigitalz-connector-for-google-ai' ); ?></h1>
	<hr class="wp-header-end">

	<!-- Top Hero Header & Branding -->
	<div class="yuk-ai-header">
		<div class="yuk-ai-brand">
			<div class="yuk-ai-logo-badge">
				<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
					<path d="M12 2L14.5 9.5L22 12L14.5 14.5L12 22L9.5 14.5L2 12L9.5 9.5L12 2Z" fill="currentColor"/>
				</svg>
			</div>
			<div class="yuk-ai-brand-info">
				<h2>
					<?php esc_html_e( 'YukDigitalz Connector for Google AI', 'yukdigitalz-connector-for-google-ai' ); ?>
					<span class="yuk-ai-version-tag">v<?php echo esc_html( YUKDICONFO_VERSION ); ?></span>
				</h2>
				<p class="yuk-ai-tagline"><?php esc_html_e( 'Enterprise Google AI Studio & Gemini 4/3 Connector with Thinking Levels, Auto-Failover & Key Rotation', 'yukdigitalz-connector-for-google-ai' ); ?></p>
			</div>
		</div>

		<div class="yuk-ai-status-pill-group">
			<div class="yuk-ai-pill <?php echo esc_attr( $yukdiconfo_is_key_set ? 'yuk-ai-pill-active' : 'yuk-ai-pill-warning' ); ?>">
				<span class="yuk-ai-dot"></span>
				<span>
					<?php
					if ( $yukdiconfo_is_key_set ) {
						esc_html_e( 'Gemini API Connected', 'yukdigitalz-connector-for-google-ai' );
					} else {
						esc_html_e( 'API Key Required', 'yukdigitalz-connector-for-google-ai' );
					}
					?>
				</span>
			</div>
			<div class="yuk-ai-pill yuk-ai-pill-model">
				<span class="dashicons dashicons-admin-generic"></span>
				<span><?php echo esc_html( $yukdiconfo_active_model ); ?></span>
			</div>
			<?php if ( 'default' !== $yukdiconfo_thinking_level ) : ?>
				<div class="yuk-ai-pill yuk-ai-pill-thinking">
					<span class="dashicons dashicons-lightbulb"></span>
					<span><?php echo esc_html( sprintf( /* translators: %s: thinking level */ __( 'Thinking: %s', 'yukdigitalz-connector-for-google-ai' ), strtoupper( $yukdiconfo_thinking_level ) ) ); ?></span>
				</div>
			<?php endif; ?>
		</div>
	</div>

	<!-- Main Navigation Tabs -->
	<h2 class="nav-tab-wrapper yuk-ai-nav-tabs">
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=yukdiconfo&tab=overview' ) ); ?>" class="nav-tab <?php echo esc_attr( 'overview' === $yukdiconfo_current_tab ? 'nav-tab-active' : '' ); ?>">
			<span class="dashicons dashicons-dashboard"></span> <?php esc_html_e( 'Overview & Status', 'yukdigitalz-connector-for-google-ai' ); ?>
		</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=yukdiconfo&tab=providers' ) ); ?>" class="nav-tab <?php echo esc_attr( 'providers' === $yukdiconfo_current_tab ? 'nav-tab-active' : '' ); ?>">
			<span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Gemini API & Models', 'yukdigitalz-connector-for-google-ai' ); ?>
		</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=yukdiconfo&tab=failover' ) ); ?>" class="nav-tab <?php echo esc_attr( 'failover' === $yukdiconfo_current_tab ? 'nav-tab-active' : '' ); ?>">
			<span class="dashicons dashicons-shield"></span> <?php esc_html_e( 'Auto-Failover & Cooldown', 'yukdigitalz-connector-for-google-ai' ); ?>
		</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=yukdiconfo&tab=logs' ) ); ?>" class="nav-tab <?php echo esc_attr( 'logs' === $yukdiconfo_current_tab ? 'nav-tab-active' : '' ); ?>">
			<span class="dashicons dashicons-list-view"></span> <?php esc_html_e( 'Telemetry & Logs', 'yukdigitalz-connector-for-google-ai' ); ?>
		</a>
	</h2>
</div>
