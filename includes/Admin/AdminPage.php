<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Auth\LoginReadiness;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Frontend\Renderer;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\TraceDetails;
use BotSubscription\Checkout\Webhooks\WebhookRegistrationService;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminPage {
	private const PAGES_ACTION = 'botsubscription_checkout_account_pages';
	private const PAGE_SLUG    = 'botsubscription-checkout';
	private const SAVE_ACTION  = 'botsubscription_checkout_save_settings';
	private const LOGO_MARK    = 'M625 809l-127 0 0 131 21 0 0 -109 115 0 0 142 -27 0 0 21 49 0c0,-75 0,-150 0,-225 0,0 -25,31 -31,40zm-209 0c0,74 0,147 0,221 0,0 19,-24 28,-35l130 0 0 -131 -21 0 0 109 -115 0 0 -142 27 0 0 -21 -48 0zm173 103l21 0 0 -21 -21 0 0 21zm-127 0l21 0 0 -21 -21 0 0 21z';
	private const LOGO_NAME    = 'M801 887c6,4 8,10 8,18 0,17 -12,24 -27,24l-48 0c-8,10 -20,25 -20,25 0,-35 0,-70 0,-105l67 0c14,0 25,6 25,22 0,6 -2,12 -6,16zm1319 26l-59 -60 -19 0 0 73 13 0 0 -60 59 60 19 0 0 -73 -13 0 0 60zm-141 15c32,0 47,-15 47,-39 0,-23 -15,-39 -47,-39 -32,0 -47,15 -47,39 0,23 15,39 47,39zm0 -12c-21,0 -33,-8 -33,-27 0,-19 12,-27 33,-27 21,0 33,8 33,27 0,19 -12,27 -33,27zm-76 10l13 0 0 -73 -13 0 0 73zm-15 -73l-89 0 0 12 38 0 0 61 13 0 0 -61 38 0 0 -12zm-129 0l-57 0 0 73 13 0 0 -21 43 0c17,0 28,-10 28,-26 0,-16 -11,-26 -28,-26zm-43 40l0 -29 38 0c7,0 19,0 19,14 0,14 -12,14 -19,14l-38 0zm-45 33l13 0 0 -73 -13 0 0 73zm-30 -32c7,-3 12,-9 12,-19 0,-16 -11,-22 -28,-22l-55 0 0 73 13 0 0 -25 45 0c8,0 10,2 10,9l0 15 13 0 0 -19c0,-7 -4,-12 -11,-13zm-20 -29c8,0 17,0 17,12 0,13 -10,13 -17,13l-38 0 0 -25 38 0zm-158 25c0,24 15,39 47,39 28,0 42,-13 44,-29l-14 0c-2,10 -12,17 -30,17 -20,0 -33,-8 -33,-27 0,-19 12,-27 33,-27 18,0 28,6 30,17l14 0c-2,-16 -16,-28 -44,-28 -32,0 -47,15 -47,39zm-106 13c1,20 20,26 49,26 24,0 43,-4 43,-23 0,-18 -18,-20 -46,-22 -24,-2 -30,-4 -30,-11 0,-7 5,-10 27,-10 23,0 32,4 32,13l14 0c0,-17 -17,-25 -44,-25 -26,0 -43,5 -43,21 0,16 13,21 43,23 27,2 32,3 32,11 0,7 -8,11 -29,11 -27,0 -35,-5 -35,-14l-14 0zm-24 -14c5,-4 8,-10 8,-17 0,-10 -5,-19 -22,-19l-64 0 0 73 64 0c17,0 24,-8 24,-21 0,-8 -4,-14 -10,-17zm-19 -24c7,0 13,0 13,10 0,10 -5,10 -13,10l-46 0 0 -19 46 0zm-46 50l0 -20 48 0c7,0 13,0 13,10 0,10 -5,10 -13,10l-48 0zm-31 -62l-13 0 0 37c0,12 -3,26 -33,26 -30,0 -32,-14 -32,-26l0 -37 -13 0 0 38c0,25 14,38 46,38 32,0 46,-12 46,-38l0 -38zm-199 49c1,20 20,26 49,26 24,0 43,-4 43,-23 0,-18 -18,-20 -46,-22 -24,-2 -30,-4 -30,-11 0,-7 5,-10 27,-10 23,0 32,4 32,13l14 0c0,-17 -17,-25 -44,-25 -26,0 -43,5 -43,21 0,16 13,21 43,23 27,2 32,3 32,11 0,7 -8,11 -29,11 -27,0 -35,-5 -35,-14l-14 0zm-166 29c-27,0 -50,-12 -50,-42 0,-30 23,-42 50,-42 27,0 50,12 50,42 0,30 -23,42 -50,42zm-10 -52l20 0 0 20 -20 0 0 -20zm10 34c16,0 29,-5 29,-24 0,-19 -13,-23 -29,-23 -17,0 -30,5 -30,23 0,19 13,24 30,24zm116 -45l0 61 -20 0 0 -61 -38 0 0 -18 96 0 0 18 -38 0zm-254 0l0 13 42 0c6,0 9,1 9,-6 0,-7 -3,-6 -9,-6l-42 0zm0 44l45 0c6,0 9,1 9,-7 0,-7 -3,-7 -9,-7l-45 0 0 13z';

	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly ConnectionValidator $validator,
		private readonly Logger $logger,
		private readonly WebhookRegistrationService $webhooks,
		private readonly ApiTraceRecorder $traces
	) {
	}

	public function register(): void {
		add_action( 'admin_post_' . self::PAGES_ACTION, array( $this, 'save_pages' ) );
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save' ) );
	}

	/** @return array<string,string> */
	public static function screens(): array {
		return array(
			'overview'   => __( 'Overview', 'botsubscription' ),
			'connection' => __( 'Connection', 'botsubscription' ),
			'website'    => __( 'Website verification', 'botsubscription' ),
			'checkout'   => __( 'Checkout', 'botsubscription' ),
			'pages'      => __( 'Account pages', 'botsubscription' ),
			'health'     => __( 'System health', 'botsubscription' ),
			'data'       => __( 'Data & privacy', 'botsubscription' ),
			'support'    => __( 'Support', 'botsubscription' ),
		);
	}

	private static function slug( string $section ): string {
		return 'overview' === $section ? self::PAGE_SLUG : self::PAGE_SLUG . '-' . $section;
	}

	public static function url( string $section, string $status = '' ): string {
		$url = add_query_arg( 'page', rawurlencode( self::slug( $section ) ), admin_url( 'admin.php' ) );
		return '' === $status ? $url : add_query_arg( 'botsubscription_status', rawurlencode( $status ), $url );
	}

	public function add_page(): void {
		$cap = PluginConfiguration::ADMIN_CAPABILITY;
		add_menu_page( 'BotSubscription', 'BotSubscription', $cap, self::PAGE_SLUG, '', self::menu_icon(), 58 );
		foreach ( self::screens() as $section => $label ) {
			$hook = add_submenu_page(
				self::PAGE_SLUG,
				$label . ' ‹ BotSubscription',
				$label,
				$cap,
				self::slug( $section ),
				function () use ( $section ): void {
					$this->render( $section );
				}
			);
			if ( $hook ) {
				add_action(
					'admin_print_styles-' . $hook,
					static function (): void {
						wp_enqueue_style( 'botsubscription-checkout-admin', BOTSUBSCRIPTION_CHECKOUT_URL . 'assets/css/admin.css', array(), BOTSUBSCRIPTION_CHECKOUT_VERSION );
					}
				);
				add_action(
					'admin_print_scripts-' . $hook,
					static function (): void {
						wp_enqueue_script(
							'botsubscription-checkout-admin',
							BOTSUBSCRIPTION_CHECKOUT_URL . 'assets/js/admin.js',
							array(),
							BOTSUBSCRIPTION_CHECKOUT_VERSION,
							array(
								'in_footer' => true,
								'strategy'  => 'defer',
							)
						);
					}
				);
			}
		}
		global $submenu;
		if ( current_user_can( $cap ) && isset( $submenu[ self::PAGE_SLUG ] ) && is_array( $submenu[ self::PAGE_SLUG ] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- External submenu URLs must bypass plugin_basename() path normalization.
			$submenu[ self::PAGE_SLUG ][] = array(
				__( 'Dashboard ↗', 'botsubscription' ),
				$cap,
				ApiConfiguration::dashboard_url(),
			);
		}
	}

	/**
	 * WordPress recolors a single-color base64 SVG to follow the admin color scheme.
	 */
	private static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="406 770 260 260"><path fill="black" fill-rule="evenodd" d="' . self::LOGO_MARK . '"/></svg>';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Menu icons require a base64 data URI.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	private function technical_summary(): void {
		?>
		<summary>
			<span>
				<strong><?php esc_html_e( 'Technical details', 'botsubscription' ); ?></strong>
				<?php esc_html_e( 'Reference information for troubleshooting with BotSubscription support.', 'botsubscription' ); ?>
			</span>
			<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
		</summary>
		<?php
	}

	public function render( string $section = 'overview' ): void {
		$this->authorize();
		$screens = self::screens();
		if ( ! isset( $screens[ $section ] ) ) {
			return;
		}

		$settings              = $this->options->all();
		$login_readiness       = new LoginReadiness( $this->options );
		$login_status          = $login_readiness->status();
		$status                = isset( $_GET['botsubscription_status'] ) ? sanitize_key( wp_unslash( $_GET['botsubscription_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page_id               = (int) $settings['checkout_page_id'];
		$posts_page_id         = PortalPages::posts_page_id();
		$page_is_valid         = $page_id > 0 && $page_id !== $posts_page_id && 'page' === get_post_type( $page_id ) && 'trash' !== get_post_status( $page_id );
		$page_edit_url         = $page_is_valid && current_user_can( 'edit_post', $page_id ) ? (string) get_edit_post_link( $page_id, '' ) : '';
		$portal                = new PortalPages( $this->options );
		$links                 = $portal->permalinks();
		$page_url              = $page_is_valid ? (string) get_permalink( $page_id ) : '';
		$checkout_format       = $page_is_valid && 'checkout' === $section ? Renderer::checkout_format( (string) get_post_field( 'post_content', $page_id, 'raw' ) ) : null;
		$has_api_key           = '' !== (string) $settings['api_key'];
		$has_webhook           = '' !== (string) $settings['webhook_id'];
		$webhook_registered    = $this->is_uuid( (string) $settings['webhook_id'] );
		$verified              = $has_api_key && 'OK' === (string) $settings['last_health_check_code'];
		$local_polling         = $this->webhooks->uses_local_polling();
		$webhook_missing       = $verified && ! $webhook_registered && ! $local_polling;
		$webhook_auto_repair   = (bool) $settings['webhook_auto_repair'];
		$webhook_url           = rest_url( PluginConfiguration::REST_NAMESPACE . '/webhooks' );
		$webhook_repair_at     = wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		$reconciliation_at     = wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK );
		$cleanup_at            = wp_next_scheduled( PluginConfiguration::CLEANUP_HOOK );
		$reconciliation_status = ScheduleReadiness::status( $reconciliation_at, time(), HOUR_IN_SECONDS );
		$cleanup_status        = ScheduleReadiness::status( $cleanup_at, time(), DAY_IN_SECONDS );
		$critical_notices      = array();
		if ( $has_api_key && 'scheduled' !== $reconciliation_status ) {
			$critical_notices[] = __( 'Background payment recovery is missing or overdue. Restore missing schedules in System health, or ask your host to investigate overdue tasks. Use Reconcile pending checkouts for recovery.', 'botsubscription' );
		}
		if ( 'scheduled' !== $cleanup_status ) {
			$critical_notices[] = __( 'Privacy cleanup is missing or overdue. Restore missing schedules in System health and ask your host to confirm WordPress scheduled tasks are running.', 'botsubscription' );
		}
		if ( ! $this->protector->is_available() ) {
			$critical_notices[] = __( 'This host does not provide Sodium or AES-256-GCM through OpenSSL. A BotSubscription credential cannot be saved safely.', 'botsubscription' );
		}
		if ( $webhook_missing ) {
			$critical_notices[] = __( 'Critical readiness problem: no verified webhook is registered.', 'botsubscription' );
		} elseif ( $has_webhook && ! $webhook_registered ) {
			$critical_notices[] = __( 'Error: saved webhook identifier is invalid', 'botsubscription' );
		}
		if ( $login_status['blocked'] ) {
			$critical_notices[] = $login_status['message'];
		}
		$payment_updates = match ( true ) {
			$webhook_registered => array( 'is-ok', __( 'Notifications active', 'botsubscription' ) ),
			$webhook_missing, $has_webhook => array( 'is-attention', __( 'Needs attention', 'botsubscription' ) ),
			default => array( '', __( 'Scheduled checks', 'botsubscription' ) ),
		};
		try {
			$api_origin = ApiConfiguration::base_url();
		} catch ( RuntimeException ) {
			$api_origin         = __( 'Invalid development API override. Check BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN in wp-config.php.', 'botsubscription' );
			$critical_notices[] = $api_origin;
		}

		?>
		<div class="wrap botsubscription-checkout-admin">
			<header class="bs-admin-bar">
				<div class="bs-admin-brand">
					<span class="bs-admin-lockup">
						<a class="bs-admin-logo" href="<?php echo esc_url( self::url( 'overview' ) ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="416 770 1718 260" role="img" aria-label="BotSubscription" focusable="false">
								<defs>
									<linearGradient id="bs-admin-logo-gradient" gradientUnits="userSpaceOnUse" x1="536" y1="1030" x2="536" y2="770">
										<stop offset="0" stop-color="#067EF0"/>
										<stop offset="1" stop-color="#6FDCE9"/>
									</linearGradient>
								</defs>
								<path fill="url(#bs-admin-logo-gradient)" fill-rule="evenodd" d="<?php echo esc_attr( self::LOGO_MARK ); ?>"/>
								<path fill="currentColor" fill-rule="evenodd" d="<?php echo esc_attr( self::LOGO_NAME ); ?>"/>
							</svg>
						</a>
						<span class="bs-admin-version"><span class="screen-reader-text"><?php esc_html_e( 'Plugin version', 'botsubscription' ); ?> </span><?php echo esc_html( 'v' . BOTSUBSCRIPTION_CHECKOUT_VERSION ); ?></span>
					</span>
					<span class="bs-admin-environment"><?php echo esc_html( $verified && $settings['last_health_check_environment'] ? $settings['last_health_check_environment'] : ApiConfiguration::environment() ); ?></span>
				</div>
				<div class="bs-admin-bar-actions">
					<a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( ApiConfiguration::dashboard_url() ); ?>"><?php esc_html_e( 'BotSubscription Dashboard', 'botsubscription' ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
					<?php if ( isset( $links['checkout'] ) ) : ?>
						<a class="button bs-admin-view" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $links['checkout'] ); ?>"><?php esc_html_e( 'View checkout', 'botsubscription' ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
					<?php endif; ?>
				</div>
			</header>
			<h1 class="<?php echo 'overview' === $section ? 'screen-reader-text' : 'bs-admin-title'; ?>"><?php echo esc_html( $screens[ $section ] ); ?></h1>
			<hr class="wp-header-end">
			<?php $this->render_status( $status, $settings ); ?>
			<?php if ( $posts_page_id > 0 && ( $posts_page_id === $page_id || in_array( $posts_page_id, $settings['account_page_ids'], true ) ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'The WordPress posts page cannot display checkout or account content. Choose a different page in the checkout or account page settings.', 'botsubscription' ); ?></p></div>
			<?php endif; ?>
			<?php if ( array() !== $critical_notices ) : ?>
				<section class="bs-admin-critical" aria-labelledby="botsubscription-critical-heading">
					<h2 id="botsubscription-critical-heading"><?php esc_html_e( 'Critical issues', 'botsubscription' ); ?></h2>
					<div class="notice notice-error inline">
						<ul>
							<?php foreach ( $critical_notices as $critical_notice ) : ?>
								<li><strong><?php echo esc_html( $critical_notice ); ?></strong></li>
							<?php endforeach; ?>
						</ul>
						<p><a href="<?php echo esc_url( self::url( 'connection' ) ); ?>"><?php esc_html_e( 'Review connection settings', 'botsubscription' ); ?></a> &middot; <a href="<?php echo esc_url( self::url( 'health' ) ); ?>"><?php esc_html_e( 'Review readiness and recovery options', 'botsubscription' ); ?></a></p>
					</div>
				</section>
			<?php endif; ?>
			<?php require __DIR__ . '/views/' . $section . '.php'; ?>
		</div>
		<?php
	}

	private function recent_errors(): void {
		$errors = array();
		foreach ( $this->traces->entries() as $entry ) {
			$id   = $entry['request']['request_id'] ?? '';
			$code = $entry['response']['result_code'] ?? '';
			$time = $entry['recorded_at'] ?? '';
			if ( ! is_string( $id ) || ! $this->is_uuid( $id ) || ! is_string( $code ) || in_array( $code, array( 'OK', 'PROBE_NOT_FOUND' ), true ) || ! preg_match( '/^[A-Z0-9_]{1,64}$/D', $code ) ) {
				continue;
			}
			$errors[] = array(
				'time'    => is_string( $time ) ? $this->local_time( $time ) : '',
				'id'      => $id,
				'status'  => absint( $entry['response']['http_status'] ?? 0 ),
				'code'    => $code,
				'message' => TraceDetails::error_message( $entry['response']['body'] ?? null ),
				'detail'  => TraceDetails::format( $entry ),
			);
		}
		?>
		<h2><?php esc_html_e( 'Recent API errors', 'botsubscription' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Match the customer’s support reference below. If the request is no longer listed, give BotSubscription support the reference and the approximate time of the error.', 'botsubscription' ); ?></p>
		<?php if ( $errors ) : ?>
			<p><?php esc_html_e( 'Expand an error for selected request and response fields from the last 12 eligible API calls. Credentials, customer identifiers, email addresses and payment links are excluded.', 'botsubscription' ); ?></p>
			<div class="bs-admin-errors">
				<?php foreach ( $errors as $index => $error ) : ?>
					<details>
						<summary>
							<span class="bs-admin-error-code"><?php echo esc_html( $error['code'] ); ?></span>
							<span class="bs-admin-http"><?php echo $error['status'] ? 'HTTP ' . esc_html( (string) $error['status'] ) : esc_html__( 'No response', 'botsubscription' ); ?></span>
							<span><?php echo esc_html( $error['time'] ); ?></span>
							<?php if ( '' !== $error['message'] ) : ?>
								<span class="bs-admin-error-message"><?php echo esc_html( $error['message'] ); ?></span>
							<?php endif; ?>
							<span class="bs-admin-reference"><?php esc_html_e( 'Support reference', 'botsubscription' ); ?> <code><?php echo esc_html( $error['id'] ); ?></code></span>
							<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
						</summary>
						<div class="bs-admin-trace">
							<pre id="<?php echo esc_attr( 'bs-admin-trace-' . $index ); ?>" dir="ltr" tabindex="0"><?php echo esc_html( $error['detail'] ); ?></pre>
							<div class="bs-admin-copy">
								<button type="button" class="button" hidden data-bs-copy="<?php echo esc_attr( 'bs-admin-trace-' . $index ); ?>" data-copied="<?php esc_attr_e( 'Copied', 'botsubscription' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copy failed. The details are selected; press Ctrl+C or Command+C.', 'botsubscription' ); ?>">
									<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
									<span><?php esc_html_e( 'Copy details', 'botsubscription' ); ?></span>
								</button>
								<span class="bs-admin-copy-status" role="status"></span>
							</div>
						</div>
					</details>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<p><?php esc_html_e( 'No errors in the recent API traces.', 'botsubscription' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param int[] $excluded Pages assigned to other sections.
	 * @param int[] $selected Current assignments.
	 * @return array<int, string>
	 */
	private function page_choices( array $excluded, array $selected ): array {
		$excluded[] = PortalPages::posts_page_id();
		$pages      = get_pages(
			array(
				'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			)
		);

		$choices      = array();
		$child_depths = array();
		foreach ( $pages as $page ) {
			// Keep child pages selectable even when their parent is excluded.
			$depth                     = $child_depths[ $page->post_parent ] ?? 0;
			$child_depths[ $page->ID ] = $depth + 1;
			if ( in_array( (int) $page->ID, $excluded, true ) ) {
				continue;
			}
			$title                = get_the_title( $page );
			$choices[ $page->ID ] = str_repeat( '&nbsp;&nbsp;', $depth ) . ( '' === $title ? __( '(no title)', 'botsubscription' ) : $title );
		}
		// Hierarchical queries can omit a page if its parent is missing.
		foreach ( $selected as $id ) {
			if ( $id > 0 && ! isset( $choices[ $id ] ) && ! in_array( $id, $excluded, true ) && 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
				$title          = get_the_title( $id );
				$choices[ $id ] = '' === $title ? __( '(no title)', 'botsubscription' ) : $title;
			}
		}
		return $choices;
	}

	private function account_pages_form( PortalPages $portal ): void {
		$ids   = $portal->assigned();
		$links = $portal->permalinks( $ids );
		?>
		<h2 id="botsubscription-account-pages"><?php esc_html_e( 'Page assignments', 'botsubscription' ); ?></h2>
		<form method="post" data-bs-account-pages action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::PAGES_ACTION ); ?>">
			<?php wp_nonce_field( self::PAGES_ACTION ); ?>
			<input type="hidden" name="page_snapshot" value="<?php echo esc_attr( hash( 'sha256', (string) wp_json_encode( $ids ) ) ); ?>">
			<?php if ( ! isset( $links['checkout'] ) ) : ?>
				<p><?php esc_html_e( 'Select assignments to remove. The pages and their content will stay in WordPress.', 'botsubscription' ); ?></p>
				<?php foreach ( array_intersect_key( PortalPages::sections(), $ids ) as $slug => $label ) : ?>
					<p><label><input type="checkbox" name="account_pages[<?php echo esc_attr( $slug ); ?>]" value="0"> <?php echo esc_html( $label . ' - ' . get_the_title( $ids[ $slug ] ) ); ?></label></p>
				<?php endforeach; ?>
				<?php submit_button( __( 'Remove selected assignments', 'botsubscription' ) ); ?>
			<?php else : ?>
				<?php $this->account_page_selectors( $ids, $links ); ?>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * @param array<string,int>    $ids   Assigned pages.
	 * @param array<string,string> $links Published pages.
	 */
	private function account_page_selectors( array $ids, array $links ): void {
		$choices = $this->page_choices( array( $ids['checkout'] ), $ids );
		?>
			<p><?php esc_html_e( 'Select a different WordPress page for each section or publish the missing pages with a checkout block. Assigned pages keep their content. You can rename them and edit their permalinks in Pages.', 'botsubscription' ); ?></p>
			<table class="form-table" role="presentation">
				<?php foreach ( PortalPages::sections() as $slug => $label ) : ?>
					<tr>
						<th scope="row"><label for="bs-page-<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<select id="bs-page-<?php echo esc_attr( $slug ); ?>" name="account_pages[<?php echo esc_attr( $slug ); ?>]">
								<option value="0"><?php esc_html_e( 'Use checkout page', 'botsubscription' ); ?></option>
								<?php foreach ( $choices as $page_id => $title ) : ?>
									<option value="<?php echo esc_attr( (string) $page_id ); ?>"<?php selected( $ids[ $slug ] ?? 0, $page_id ); ?>><?php echo esc_html( $title ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( isset( $ids[ $slug ] ) ) : ?>
								<?php $edit_url = (string) get_edit_post_link( $ids[ $slug ], '' ); ?>
								<?php if ( '' !== $edit_url ) : ?>
									<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'botsubscription' ); ?></a>
								<?php else : ?>
									<?php esc_html_e( 'Ask a page editor to update this page.', 'botsubscription' ); ?>
								<?php endif; ?>
								<?php if ( isset( $links[ $slug ] ) ) : ?>
									<a href="<?php echo esc_url( $links[ $slug ] ); ?>"><?php esc_html_e( 'View', 'botsubscription' ); ?></a>
								<?php else : ?>
									<?php esc_html_e( 'Using checkout until published', 'botsubscription' ); ?>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button( __( 'Save account pages', 'botsubscription' ), 'primary', 'save_pages', false ); ?>
			<?php if ( current_user_can( 'publish_pages' ) && array_diff_key( PortalPages::sections(), $ids ) ) : ?>
				<?php submit_button( __( 'Publish missing account pages', 'botsubscription' ), 'primary', 'publish_missing', false ); ?>
			<?php endif; ?>
		<?php
	}

	public function save_pages(): void {
		$this->authorize();
		check_admin_referer( self::PAGES_ACTION );
		$portal   = new PortalPages( $this->options );
		$settings = $this->options->all();
		$publish  = isset( $_POST['publish_missing'] );
		$ready    = isset( $portal->permalinks()['checkout'] );
		if ( $publish && ( ! $ready || ! current_user_can( 'publish_pages' ) ) ) {
			$this->redirect( 'invalid_page', 'pages' );
		}
		$snapshot = isset( $_POST['page_snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['page_snapshot'] ) ) : '';
		if ( hash( 'sha256', (string) wp_json_encode( $portal->assigned() ) ) !== $snapshot ) {
			$this->redirect( 'account_pages_changed', 'pages' );
		}
		$ids = $settings['account_page_ids'];
		foreach ( PortalPages::sections() as $slug => $label ) {
			if ( ! isset( $_POST['account_pages'][ $slug ] ) ) {
				continue;
			}
			$id = absint( $_POST['account_pages'][ $slug ] );
			if ( ! $id ) {
				unset( $ids[ $slug ] );
				continue;
			}
			$changed = (int) ( $settings['account_page_ids'][ $slug ] ?? 0 ) !== $id;
			if ( $id === (int) $settings['checkout_page_id'] || PortalPages::posts_page_id() === $id || 'page' !== get_post_type( $id )
				|| 'trash' === get_post_status( $id ) || ( $changed && ( ! $ready || ! current_user_can( 'edit_post', $id ) ) ) ) {
				$this->redirect( 'invalid_account_pages', 'pages' );
			}
			$ids[ $slug ] = $id;
		}
		if ( count( array_unique( $ids ) ) !== count( $ids ) ) {
			$this->redirect( 'invalid_account_pages', 'pages' );
		}
		if ( ! $this->options->save_result( $settings, array( 'account_page_ids' => $ids ) ) ) {
			$this->redirect( 'account_pages_failed', 'pages' );
		}
		if ( $publish && ! $portal->publish_missing() ) {
			$this->redirect( 'account_pages_failed', 'pages' );
		}
		$this->redirect( $ready ? 'account_pages_saved' : 'account_pages_released', 'pages' );
	}

	/** @param array<string,mixed> $settings Current settings. */
	private static function checkout_snapshot( array $settings ): string {
		return hash( 'sha256', (string) wp_json_encode( array( (int) $settings['checkout_page_id'], (bool) $settings['hide_coupon_field'] ) ) );
	}

	/** @param array<string,mixed> $settings Current settings. */
	private static function data_snapshot( array $settings ): string {
		return hash( 'sha256', (string) wp_json_encode( array( $settings['debug_enabled'], $settings['delete_on_uninstall'], $settings['attempt_retention_days'], $settings['webhook_retention_days'] ) ) );
	}

	public function save(): void {
		$this->authorize();
		$section = isset( $_POST['settings_section'] ) ? sanitize_key( wp_unslash( $_POST['settings_section'] ) ) : '';
		if ( ! in_array( $section, array( '', 'checkout', 'data', 'connection' ), true ) ) {
			wp_die( esc_html__( 'Unknown settings section.', 'botsubscription' ) );
		}
		check_admin_referer( self::SAVE_ACTION . ( '' === $section ? '' : '_' . $section ) );

		$current     = $this->options->all();
		$has_api_key = '' !== (string) $current['api_key'];
		$project     = isset( $_POST['project_id'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- valid_secret_input checks the original credential bytes before use.
		$submitted_key = is_string( $_POST['api_key'] ?? null ) ? trim( wp_unslash( $_POST['api_key'] ) ) : '';

		$next = array();
		if ( '' === $section || 'checkout' === $section ) {
			if ( isset( $_POST['checkout_snapshot'] ) && self::checkout_snapshot( $current ) !== sanitize_text_field( wp_unslash( $_POST['checkout_snapshot'] ) ) ) {
				$this->redirect( 'checkout_settings_changed', 'checkout' );
			}
			$page_id = isset( $_POST['checkout_page_id'] ) ? absint( $_POST['checkout_page_id'] ) : (int) $current['checkout_page_id'];
			if ( $page_id > 0 && ( PortalPages::posts_page_id() === $page_id || in_array( $page_id, $current['account_page_ids'], true ) || 'page' !== get_post_type( $page_id ) || 'trash' === get_post_status( $page_id ) ) ) {
				$this->redirect( 'invalid_page', 'checkout' );
			}
			if ( $page_id > 0 && $page_id !== (int) $current['checkout_page_id'] && ! current_user_can( 'edit_post', $page_id ) ) {
				$this->redirect( 'checkout_design_forbidden', 'checkout' );
			}
			$next['checkout_page_id']  = $page_id;
			$next['hide_coupon_field'] = isset( $_POST['hide_coupon_field'] );
		}
		if ( '' === $section || 'data' === $section ) {
			if ( isset( $_POST['data_snapshot'] ) && self::data_snapshot( $current ) !== sanitize_text_field( wp_unslash( $_POST['data_snapshot'] ) ) ) {
				$this->redirect( 'data_settings_changed', 'data' );
			}
			$next['debug_enabled']          = isset( $_POST['debug_enabled'] );
			$next['delete_on_uninstall']    = isset( $_POST['delete_on_uninstall'] );
			$next['attempt_retention_days'] = $this->bounded_days( absint( wp_unslash( $_POST['attempt_retention_days'] ?? 7 ) ) );
			$next['webhook_retention_days'] = $this->bounded_days( absint( wp_unslash( $_POST['webhook_retention_days'] ?? 14 ) ) );
		}
		if ( 'checkout' === $section || 'data' === $section ) {
			$this->redirect( $this->options->save_result( $current, $next ) ? 'saved' : 'settings_not_saved', $section );
		}

		if ( $has_api_key ) {
			$current_project = strtolower( (string) $current['project_id'] );

			if ( '' !== $submitted_key || ( '' !== $project && ! hash_equals( $current_project, $project ) ) ) {
				$this->redirect( 'credentials_locked' );
			}

			$project = $current_project;
		} elseif ( ! $this->is_uuid( $project ) ) {
			$this->redirect( 'invalid_project' );
		}

		if ( $has_api_key ) {
			$this->redirect( $this->options->save_result( $current, $next ) ? 'saved' : 'settings_not_saved' );
		}

		if ( '' === $submitted_key ) {
			$this->redirect( 'api_key_required' );
		}

		if ( '' !== $submitted_key && ! $this->valid_secret_input( $submitted_key ) ) {
			$this->redirect( 'invalid_key' );
		}

		if ( ! $this->protector->is_available() ) {
			$this->redirect( 'encryption_unavailable' );
		}

		$proof = get_option( \BotSubscription\Checkout\Auth\WebsiteProof::OPTION );
		if ( is_array( $proof ) && ( $proof['project'] ?? null ) !== $project ) {
			$this->redirect( 'website_project_mismatch', 'website' );
		}
		$api_key = $submitted_key;
		$result  = $this->validator->validate( $project, $api_key );

		if ( ! $result->successful() ) {
			$this->save_failed_candidate( $current, $result, $api_key );
		}

		try {
			$next['api_key'] = $this->protector->encrypt( $api_key );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'secret_storage_failed', array( 'error_type' => get_class( $exception ) ) );
			$this->clear_secret( $api_key );
			$this->redirect( 'encryption_unavailable' );
		}

		$next                        = array_merge( $next, $result->option_fields() );
		$next['project_id']          = $project;
		$next['webhook_auto_repair'] = true;
		$this->clear_secret( $api_key );
		$changes = array();
		foreach ( $next as $field => $value ) {
			if ( ! array_key_exists( $field, $current ) || $value !== $current[ $field ] ) {
				$changes[ $field ] = $value;
			}
		}
		if ( ! $this->options->save_result( $current, $changes, true ) ) {
			$this->redirect( 'connection_not_saved' );
		}
		delete_transient( 'botsubscription_checkout_storefront' );

		if ( $this->webhooks->uses_local_polling() ) {
			$this->redirect( 'connection_saved_local' );
		}

		try {
			$this->webhooks->register();
			$this->redirect( 'connection_saved' );
		} catch ( ApiException | RuntimeException $exception ) {
			$this->logger->debug(
				'webhook_registration_failed',
				array( 'error_code' => $exception instanceof ApiException ? $exception->error_code() : 'INVALID_RESPONSE' )
			);
			$this->redirect( 'connection_saved_webhook_failed' );
		}
	}

	/**
	 * @param int|false $scheduled_at Next WordPress cron timestamp.
	 */
	private function render_schedule( int|false $scheduled_at, string $status ): void {
		if ( 'missing' === $status ) {
			esc_html_e( 'Error: task is not scheduled', 'botsubscription' );
			return;
		}

		echo esc_html( 'overdue' === $status ? __( 'Error: task is overdue', 'botsubscription' ) : __( 'Scheduled; execution not verified', 'botsubscription' ) );
		echo '<br>' . esc_html( $this->local_time( (int) $scheduled_at ) );
	}

	/**
	 * Stored timestamps are UTC, either ISO 8601 or MySQL format without an offset.
	 * Display them in the site's date format, time format and timezone.
	 */
	public function local_time( int|string $value, string $fallback = '' ): string {
		if ( is_string( $value ) ) {
			if ( '' === $value ) {
				return $fallback;
			}
			try {
				$value = ( new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
			} catch ( \Exception ) {
				return $value;
			}
		}
		$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		$format = '' === $format ? 'Y-m-d H:i' : $format;
		$time   = (string) wp_date( $format, $value );
		// The zone keeps times comparable with BotSubscription support and other sites.
		return 1 === preg_match( '/(?<!\\\\)[eOPpTZ]/', $format ) ? $time : $time . ' ' . $this->zone_label( $value );
	}

	/**
	 * Named zones use their abbreviation. Fixed offsets use the UTC+2 style of Settings > General,
	 * because PHP renders them as GMT+0200.
	 */
	private function zone_label( int $timestamp ): string {
		$zone = wp_timezone_string();
		if ( 1 !== preg_match( '/^([+-])(\d{2}):(\d{2})$/D', $zone, $offset ) ) {
			return (string) wp_date( 'T', $timestamp );
		}
		if ( '00' === $offset[2] && '00' === $offset[3] ) {
			return 'UTC';
		}
		return 'UTC' . $offset[1] . (int) $offset[2] . ( '00' === $offset[3] ? '' : ':' . $offset[3] );
	}

	private function authorize(): void {
		if ( ! current_user_can( PluginConfiguration::ADMIN_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage BotSubscription.', 'botsubscription' ) );
		}
	}

	private function redirect( string $status, string $section = 'connection' ): never {
		wp_safe_redirect( self::url( $section, $status ) );
		exit;
	}

	/**
	 * @param array<string, mixed> $settings Saved settings.
	 */
	private function render_status( string $status, array $settings ): void {
		$messages = array(
			'website_project_mismatch'                 => array( 'error', __( 'The saved website proof belongs to another project. Check your project ID or remove the local proof before switching projects.', 'botsubscription' ) ),
			'saved'                                    => array( 'success', __( 'Settings saved.', 'botsubscription' ) ),
			'settings_not_saved'                       => array( 'error', __( 'WordPress could not save your settings. Review the current values before retrying.', 'botsubscription' ) ),
			'connection_saved'                         => array( 'success', __( 'The connection was verified, the project credentials were saved, and the webhook was registered automatically.', 'botsubscription' ) ),
			'connection_saved_local'                   => array( 'success', __( 'Connection verified and credentials saved. Local checkout will check payment status by polling.', 'botsubscription' ) ),
			'connection_saved_webhook_failed'          => array( 'error', __( 'The project credentials were verified and saved, but webhook registration failed. Event delivery is degraded until the automatic repair or an immediate manual retry succeeds.', 'botsubscription' ) ),
			'credentials_locked'                       => array( 'error', __( 'The saved project and API key are read-only. Use the confirmed removal process before connecting different credentials.', 'botsubscription' ) ),
			'credentials_removed'                      => array( 'success', __( 'The saved project and API credential were permanently removed from this WordPress site.', 'botsubscription' ) ),
			'credential_removal_confirmation_required' => array( 'error', __( 'Confirm that you understand the checkout impact before removing saved credentials.', 'botsubscription' ) ),
			'remove_webhook_before_credentials'        => array( 'error', __( 'Remove the registered webhook before removing the saved credentials.', 'botsubscription' ) ),
			'invalid_project'                          => array( 'error', __( 'Enter a valid BotSubscription project UUID.', 'botsubscription' ) ),
			'invalid_page'                             => array( 'error', __( 'Select a valid WordPress page for checkout.', 'botsubscription' ) ),
			'api_key_required'                         => array( 'error', __( 'Enter a BotSubscription project API key. No connection details were saved.', 'botsubscription' ) ),
			'invalid_key'                              => array( 'error', __( 'The API key contains unsupported characters or has an unexpected length.', 'botsubscription' ) ),
			'encryption_unavailable'                   => array( 'error', __( 'The API key could not be protected on this host. No credential was saved.', 'botsubscription' ) ),
			'connection_ok'                            => array( 'success', $this->connection_result_message( $settings ) ),
			'connection_failed'                        => array( 'error', $this->connection_result_message( $settings ) ),
			'connection_not_saved'                     => array( 'error', __( 'WordPress could not save the connection changes. Review the current settings before retrying.', 'botsubscription' ) ),
			'connection_validation_failed'             => array( 'error', sprintf( '%s %s', $this->connection_result_message( $settings ), __( 'The proposed project and API key were not saved; any existing connection was kept.', 'botsubscription' ) ) ),
			'webhook_registered'                       => array( 'success', __( 'The webhook endpoint was registered and its signing secret was protected.', 'botsubscription' ) ),
			'webhook_exists'                           => array( 'warning', __( 'A webhook is already registered for this site.', 'botsubscription' ) ),
			'webhook_url_invalid'                      => array( 'error', __( 'The WordPress webhook URL is not safe for the current environment.', 'botsubscription' ) ),
			'webhook_registration_failed'              => array( 'error', __( 'The webhook could not be registered.', 'botsubscription' ) ),
			'webhook_test_scheduled'                   => array( 'success', __( 'The test webhook was scheduled upstream.', 'botsubscription' ) ),
			'webhook_test_failed'                      => array( 'error', __( 'The test webhook could not be scheduled.', 'botsubscription' ) ),
			'webhook_missing'                          => array( 'error', __( 'No webhook is registered for this site. Automatic recovery will keep retrying while the verified connection remains active.', 'botsubscription' ) ),
			'webhook_removed'                          => array( 'warning', __( 'The webhook connection was removed and automatic repair was paused. Register it again, or remove the saved credentials now.', 'botsubscription' ) ),
			'webhook_deletion_failed'                  => array( 'error', __( 'Webhook removal could not be confirmed. Check the connection and the saved API key’s webhook deletion permission. If the key was revoked, contact BotSubscription support. You must remove the webhook before disconnecting.', 'botsubscription' ) ),
			'webhook_key_unreadable'                   => array( 'error', __( 'WordPress could not read the saved API key. Restore the original WordPress authentication keys if available, then try again. If recovery is unavailable, contact BotSubscription support. The webhook must be removed before disconnecting.', 'botsubscription' ) ),
			'reconciliation_scheduled'                 => array( 'success', __( 'Pending checkout reconciliation was scheduled.', 'botsubscription' ) ),
			'reconciliation_queued'                    => array( 'info', __( 'A manual check of pending payments is already scheduled.', 'botsubscription' ) ),
			'reconciliation_failed'                    => array( 'error', __( 'Pending checkout reconciliation could not be scheduled.', 'botsubscription' ) ),
			'schedules_restored'                       => array( 'success', __( 'Missing local schedules were restored. Existing tasks were preserved; execution still needs to be verified.', 'botsubscription' ) ),
			'schedules_restore_failed'                 => array( 'error', __( 'One or more local schedules could not be restored. Ask your host to check WordPress cron and retry.', 'botsubscription' ) ),
			'account_pages_saved'                      => array( 'success', __( 'Account pages saved. Share the published links from the checkout page settings.', 'botsubscription' ) ),
			'account_pages_released'                   => array( 'success', __( 'Account page assignments updated.', 'botsubscription' ) ),
			'data_settings_changed'                    => array( 'warning', __( 'Data settings changed while this form was open. Review the current settings before saving again.', 'botsubscription' ) ),
			'account_pages_changed'                    => array( 'warning', __( 'Page assignments changed while this form was open. Review the current selections and try again.', 'botsubscription' ) ),
			'checkout_settings_changed'                => array( 'warning', __( 'Checkout settings changed while this form was open. Review the current page and coupon settings before saving again.', 'botsubscription' ) ),
			'invalid_account_pages'                    => array( 'error', __( 'Choose a different editable page for each account section.', 'botsubscription' ) ),
			'account_pages_failed'                     => array( 'error', __( 'Some pages could not be published or assigned. Assign any pages already published before trying again.', 'botsubscription' ) ),
			'checkout_page_created'                    => array( 'success', __( 'A draft checkout page was created and selected. Review it before publishing.', 'botsubscription' ) ),
			'checkout_page_not_assigned'               => array( 'error', __( 'WordPress created the checkout draft but could not select it. Select the existing draft in checkout settings before publishing.', 'botsubscription' ) ),
			'checkout_page_exists'                     => array( 'warning', __( 'The selected checkout page already exists.', 'botsubscription' ) ),
			'checkout_page_failed'                     => array( 'error', __( 'The checkout page could not be created.', 'botsubscription' ) ),
			'checkout_design_page_missing'             => array( 'error', __( 'Select a valid checkout page before adding the editable checkout block.', 'botsubscription' ) ),
			'checkout_design_forbidden'                => array( 'error', __( 'You are not allowed to edit the selected checkout page.', 'botsubscription' ) ),
			'checkout_design_shortcode'                => array( 'warning', __( 'The selected page already uses the checkout shortcode. Replace that shortcode with the BotSubscription Checkout block in the page editor to avoid rendering checkout twice.', 'botsubscription' ) ),
			'checkout_design_failed'                   => array( 'error', __( 'The editable checkout block could not be added to the selected page.', 'botsubscription' ) ),
			'support_report_sent'                      => array( 'success', __( 'The redacted diagnostic report was sent to the BotSubscription team.', 'botsubscription' ) ),
			'support_report_failed'                    => array( 'error', __( 'The diagnostic report could not be sent. Review the report result and recent API trace below, or download the report instead.', 'botsubscription' ) ),
			'support_report_confirmation_required'     => array( 'error', __( 'Confirm that you consent to sending the diagnostic report.', 'botsubscription' ) ),
			'support_report_connection_required'       => array( 'error', __( 'Connect and verify a project before sending a diagnostic report.', 'botsubscription' ) ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		list($type, $message) = $messages[ $status ];
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	/**
	 * @param array<string, mixed> $settings Saved settings.
	 */
	private function connection_result_message( array $settings ): string {
		$code          = strtoupper( (string) $settings['last_health_check_code'] );
		$http          = (int) $settings['last_health_check_http_status'];
		$stage         = $this->stage_label( (string) $settings['last_health_check_stage'] );
		$plan_count    = max( 0, (int) $settings['last_health_check_plan_count'] );
		$account_count = max( 0, (int) $settings['last_health_check_merchant_account_count'] );

		if ( '' === $code ) {
			return __( 'The connection has not been checked yet.', 'botsubscription' );
		}

		if ( 'OK' === $code ) {
			if ( 'complete' !== (string) $settings['last_health_check_stage'] ) {
				return __( 'The connection was previously verified. Run Check connection to refresh the detailed result.', 'botsubscription' );
			}

			$mode = match ( $settings['last_health_check_environment'] ?? '' ) {
				'sandbox' => __( 'Sandbox', 'botsubscription' ),
				'production' => __( 'Production', 'botsubscription' ),
				default => '',
			};
			if ( '' === $mode ) {
				return __( 'Run Check connection to verify the project payment environment.', 'botsubscription' );
			}
			$message = sprintf(
				/* translators: 1: project payment environment, 2: plan count, 3: matching merchant count. */
				__( 'Connection verified. Payment environment: %1$s. Plans available: %2$d. Matching payment options: %3$d.', 'botsubscription' ),
				$mode,
				$plan_count,
				$account_count
			);
			$without_chats = (int) ( $settings['last_health_check_without_chats'] ?? 0 );
			if ( $without_chats > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of plans with no enabled chat targets. */
					__( 'Plans without chat access: %d. If you sell chat access, enable a Telegram group, channel or Discord role in BotSubscription and check the plan’s targets.', 'botsubscription' ),
					$without_chats
				);
			}
			return $message;
		}

		if ( 401 === $http || in_array( $code, array( 'UNAUTHORIZED', 'INVALID_API_KEY', 'API_KEY_INVALID' ), true ) ) {
			return __( 'The API key was rejected. Confirm that it is active and was copied in full.', 'botsubscription' );
		}

		if ( 'reconciliation' === (string) $settings['last_health_check_stage'] && 403 === $http ) {
			return __( 'The API key is valid but restricted. Checkout requires unrestricted payment reconciliation access so pending purchases can be recovered safely.', 'botsubscription' );
		}

		if ( 403 === $http || in_array( $code, array( 'FORBIDDEN', 'INSUFFICIENT_SCOPE' ), true ) ) {
			return sprintf(
				/* translators: %s: connection validation stage. */
				__( 'The API key was recognized but does not have permission to read %s.', 'botsubscription' ),
				$stage
			);
		}

		if ( 404 === $http ) {
			return __( 'The project could not be found, or this API key cannot access it.', 'botsubscription' );
		}

		if ( 429 === $http || 'RATE_LIMITED' === $code ) {
			return __( 'BotSubscription temporarily rate-limited the connection check. Wait briefly and try again.', 'botsubscription' );
		}

		if ( 'UPSTREAM_UNAVAILABLE' === $code ) {
			return __( 'This WordPress server could not reach BotSubscription. Check DNS, firewall, TLS, and outbound HTTPS access.', 'botsubscription' );
		}

		if ( 'UPSTREAM_TIMEOUT' === $code ) {
			return __( 'The connection to BotSubscription timed out. Check outbound HTTPS access and try again.', 'botsubscription' );
		}

		if ( 'UPSTREAM_DNS_FAILURE' === $code ) {
			return __( 'This WordPress server could not resolve the BotSubscription API hostname. Check DNS configuration.', 'botsubscription' );
		}

		if ( 'UPSTREAM_TLS_FAILURE' === $code ) {
			return __( 'This WordPress server could not verify the BotSubscription TLS certificate. Check the host certificate store and HTTPS inspection rules.', 'botsubscription' );
		}

		if ( 'UPSTREAM_CONNECTION_FAILED' === $code ) {
			return __( 'This WordPress server could not open a connection to BotSubscription. Check outbound firewall and proxy rules.', 'botsubscription' );
		}

		if ( 'CREDENTIAL_DECRYPTION_FAILED' === $code ) {
			return __( 'The saved API key can no longer be decrypted. If a webhook is registered, restore the original WordPress authentication keys or contact BotSubscription support. Remove the webhook before disconnecting and reconnecting the project.', 'botsubscription' );
		}

		if ( 1 === preg_match( '/(?:MALFORMED|INVALID|INCONSISTENT|RESPONSE_TOO_LARGE|CATALOG_LIMIT)/', $code ) ) {
			return sprintf(
				/* translators: %s: connection validation stage. */
				__( 'BotSubscription returned unexpected data while validating %s. Share the request ID below with support.', 'botsubscription' ),
				$stage
			);
		}

		return sprintf(
			/* translators: %s: connection validation stage. */
			__( 'The connection failed while validating %s. The safe diagnostic details below identify the failure.', 'botsubscription' ),
			$stage
		);
	}

	private function stage_label( string $stage ): string {
		return match ( $stage ) {
			'health'            => __( 'API health', 'botsubscription' ),
			'plans'             => __( 'project plans', 'botsubscription' ),
			'merchant_accounts' => __( 'merchant accounts', 'botsubscription' ),
			'environment'       => __( 'project payment environment', 'botsubscription' ),
			'reconciliation'    => __( 'unrestricted payment reconciliation', 'botsubscription' ),
			'customer_login'    => __( 'customer login platform discovery', 'botsubscription' ),
			'complete'          => __( 'complete', 'botsubscription' ),
			'local'             => __( 'local credential storage', 'botsubscription' ),
			default             => __( 'not started', 'botsubscription' ),
		};
	}

	/**
	 * @param array<string, mixed> $current Existing settings.
	 */
	private function save_failed_candidate( array $current, ConnectionResult $result, ?string &$api_key ): never {
		$saved = $this->options->save_result( $current, $result->option_fields( 'candidate' ), true );
		$this->logger->debug( 'connection_candidate_rejected', $result->log_context() );
		$this->clear_secret( $api_key );
		$this->redirect( $saved ? 'connection_validation_failed' : 'connection_not_saved' );
	}

	private function clear_secret( ?string &$secret ): void {
		if ( ! is_string( $secret ) ) {
			return;
		}

		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $secret );
			return;
		}

		$secret = str_repeat( "\0", strlen( $secret ) );
	}

	private function is_uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}

	private function valid_secret_input( string $value ): bool {
		$length = strlen( $value );

		return $length >= 20 && $length <= 512 && 0 === preg_match( '/[\x00-\x20\x7f]/', $value );
	}

	private function bounded_days( int $value ): int {
		return max( 4, min( 30, $value ) );
	}

	private function action_form( string $action, string $label, string $button_class ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<?php submit_button( esc_html( $label ), $button_class, 'submit', false ); ?>
		</form>
		<?php
	}
}
