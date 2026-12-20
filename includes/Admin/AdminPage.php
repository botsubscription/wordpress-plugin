<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Auth\LoginReadiness;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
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
			'overview'   => __( 'Overview', 'botsubscription-checkout' ),
			'connection' => __( 'Connection', 'botsubscription-checkout' ),
			'website'    => __( 'Website verification', 'botsubscription-checkout' ),
			'checkout'   => __( 'Checkout', 'botsubscription-checkout' ),
			'pages'      => __( 'Account pages', 'botsubscription-checkout' ),
			'health'     => __( 'System health', 'botsubscription-checkout' ),
			'data'       => __( 'Data & privacy', 'botsubscription-checkout' ),
			'support'    => __( 'Support', 'botsubscription-checkout' ),
		);
	}

	private static function slug( string $section ): string {
		return 'overview' === $section ? self::PAGE_SLUG : self::PAGE_SLUG . '-' . $section;
	}

	public static function url( string $section, string $status = '' ): string {
		$url = add_query_arg( 'page', self::slug( $section ), admin_url( 'admin.php' ) );
		return '' === $status ? $url : add_query_arg( 'botsubscription_status', $status, $url );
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
				__( 'Dashboard ↗', 'botsubscription-checkout' ),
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
				<strong><?php esc_html_e( 'Technical details', 'botsubscription-checkout' ); ?></strong>
				<?php esc_html_e( 'Reference information for troubleshooting with BotSubscription support.', 'botsubscription-checkout' ); ?>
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

		$settings               = $this->options->all();
		$login_readiness        = new LoginReadiness( $this->options );
		$login_status           = $login_readiness->status();
		$status                 = isset( $_GET['botsubscription_status'] ) ? sanitize_key( wp_unslash( $_GET['botsubscription_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page_id                = (int) $settings['checkout_page_id'];
		$page_is_valid          = $page_id > 0 && 'page' === get_post_type( $page_id ) && 'trash' !== get_post_status( $page_id );
		$portal                 = new PortalPages( $this->options );
		$links                  = $portal->permalinks();
		$page_url               = $page_is_valid ? (string) get_permalink( $page_id ) : '';
		$page_content           = $page_is_valid ? (string) get_post_field( 'post_content', $page_id ) : '';
		$has_checkout_block     = $page_is_valid && has_block( 'botsubscription/checkout', $page_content );
		$has_checkout_shortcode = $page_is_valid && has_shortcode( $page_content, 'botsubscription_checkout' );
		$has_api_key            = '' !== (string) $settings['api_key'];
		$has_webhook            = '' !== (string) $settings['webhook_id'];
		$webhook_registered     = $this->is_uuid( (string) $settings['webhook_id'] );
		$verified               = $has_api_key && 'OK' === (string) $settings['last_health_check_code'];
		$local_polling          = $this->webhooks->uses_local_polling();
		$webhook_missing        = $verified && ! $webhook_registered && ! $local_polling;
		$webhook_auto_repair    = (bool) $settings['webhook_auto_repair'];
		$webhook_url            = rest_url( PluginConfiguration::REST_NAMESPACE . '/webhooks' );
		$webhook_repair_at      = wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		$reconciliation_at      = wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK );
		$cleanup_at             = wp_next_scheduled( PluginConfiguration::CLEANUP_HOOK );
		$reconciliation_status  = ScheduleReadiness::status( $reconciliation_at, time(), HOUR_IN_SECONDS );
		$cleanup_status         = ScheduleReadiness::status( $cleanup_at, time(), DAY_IN_SECONDS );
		$critical_notices       = array();
		if ( $has_api_key && 'scheduled' !== $reconciliation_status ) {
			$critical_notices[] = __( 'Background payment recovery is missing or overdue. Restore missing schedules in System health, or ask your host to investigate overdue tasks. Use Reconcile pending checkouts for recovery.', 'botsubscription-checkout' );
		}
		if ( 'scheduled' !== $cleanup_status ) {
			$critical_notices[] = __( 'Privacy cleanup is missing or overdue. Restore missing schedules in System health and ask your host to confirm WordPress scheduled tasks are running.', 'botsubscription-checkout' );
		}
		if ( ! $this->protector->is_available() ) {
			$critical_notices[] = __( 'This host does not provide Sodium or AES-256-GCM through OpenSSL. A BotSubscription credential cannot be saved safely.', 'botsubscription-checkout' );
		}
		if ( $webhook_missing ) {
			$critical_notices[] = __( 'Critical readiness problem: no verified webhook is registered.', 'botsubscription-checkout' );
		} elseif ( $has_webhook && ! $webhook_registered ) {
			$critical_notices[] = __( 'Error: saved webhook identifier is invalid', 'botsubscription-checkout' );
		}
		if ( $login_status['blocked'] ) {
			$critical_notices[] = $login_status['message'];
		}
		$payment_updates = match ( true ) {
			$webhook_registered => array( 'is-ok', __( 'Notifications active', 'botsubscription-checkout' ) ),
			$webhook_missing, $has_webhook => array( 'is-attention', __( 'Needs attention', 'botsubscription-checkout' ) ),
			default => array( '', __( 'Scheduled checks', 'botsubscription-checkout' ) ),
		};
		try {
			$api_origin = ApiConfiguration::base_url();
		} catch ( RuntimeException ) {
			$api_origin         = __( 'Invalid development API override. Check BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN in wp-config.php.', 'botsubscription-checkout' );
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
						<span class="bs-admin-version"><span class="screen-reader-text"><?php esc_html_e( 'Plugin version', 'botsubscription-checkout' ); ?> </span><?php echo esc_html( 'v' . BOTSUBSCRIPTION_CHECKOUT_VERSION ); ?></span>
					</span>
					<span class="bs-admin-environment"><?php echo esc_html( $verified && $settings['last_health_check_environment'] ? $settings['last_health_check_environment'] : ApiConfiguration::environment() ); ?></span>
				</div>
				<div class="bs-admin-bar-actions">
					<a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( ApiConfiguration::dashboard_url() ); ?>"><?php esc_html_e( 'BotSubscription Dashboard', 'botsubscription-checkout' ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
					<?php if ( isset( $links['checkout'] ) ) : ?>
						<a class="button bs-admin-view" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $links['checkout'] ); ?>"><?php esc_html_e( 'View checkout', 'botsubscription-checkout' ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
					<?php endif; ?>
				</div>
			</header>
			<h1 class="<?php echo 'overview' === $section ? 'screen-reader-text' : 'bs-admin-title'; ?>"><?php echo esc_html( $screens[ $section ] ); ?></h1>
			<hr class="wp-header-end">
			<?php $this->render_status( $status, $settings ); ?>
			<?php if ( array() !== $critical_notices ) : ?>
				<section class="bs-admin-critical" aria-labelledby="botsubscription-critical-heading">
					<h2 id="botsubscription-critical-heading"><?php esc_html_e( 'Critical issues', 'botsubscription-checkout' ); ?></h2>
					<div class="notice notice-error inline">
						<ul>
							<?php foreach ( $critical_notices as $critical_notice ) : ?>
								<li><strong><?php echo esc_html( $critical_notice ); ?></strong></li>
							<?php endforeach; ?>
						</ul>
						<p><a href="<?php echo esc_url( self::url( 'connection' ) ); ?>"><?php esc_html_e( 'Review connection settings', 'botsubscription-checkout' ); ?></a> &middot; <a href="<?php echo esc_url( self::url( 'health' ) ); ?>"><?php esc_html_e( 'Review readiness and recovery options', 'botsubscription-checkout' ); ?></a></p>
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
		<h2><?php esc_html_e( 'Recent API errors', 'botsubscription-checkout' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Match the customer’s support reference below. If the request is no longer listed, give BotSubscription support the reference and the approximate time of the error.', 'botsubscription-checkout' ); ?></p>
		<?php if ( $errors ) : ?>
			<p><?php esc_html_e( 'Expand an error for selected request and response fields from the last 12 eligible API calls. Credentials, customer identifiers, email addresses and payment links are excluded.', 'botsubscription-checkout' ); ?></p>
			<div class="bs-admin-errors">
				<?php foreach ( $errors as $index => $error ) : ?>
					<details>
						<summary>
							<span class="bs-admin-error-code"><?php echo esc_html( $error['code'] ); ?></span>
							<span class="bs-admin-http"><?php echo $error['status'] ? 'HTTP ' . esc_html( (string) $error['status'] ) : esc_html__( 'No response', 'botsubscription-checkout' ); ?></span>
							<span><?php echo esc_html( $error['time'] ); ?></span>
							<?php if ( '' !== $error['message'] ) : ?>
								<span class="bs-admin-error-message"><?php echo esc_html( $error['message'] ); ?></span>
							<?php endif; ?>
							<span class="bs-admin-reference"><?php esc_html_e( 'Support reference', 'botsubscription-checkout' ); ?> <code><?php echo esc_html( $error['id'] ); ?></code></span>
							<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
						</summary>
						<div class="bs-admin-trace">
							<pre id="<?php echo esc_attr( 'bs-admin-trace-' . $index ); ?>" dir="ltr" tabindex="0"><?php echo esc_html( $error['detail'] ); ?></pre>
							<div class="bs-admin-copy">
								<button type="button" class="button" hidden data-bs-copy="<?php echo esc_attr( 'bs-admin-trace-' . $index ); ?>" data-copied="<?php esc_attr_e( 'Copied', 'botsubscription-checkout' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copy failed. The details are selected; press Ctrl+C or Command+C.', 'botsubscription-checkout' ); ?>">
									<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
									<span><?php esc_html_e( 'Copy details', 'botsubscription-checkout' ); ?></span>
								</button>
								<span class="bs-admin-copy-status" role="status"></span>
							</div>
						</div>
					</details>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<p><?php esc_html_e( 'No errors in the recent API traces.', 'botsubscription-checkout' ); ?></p>
		<?php endif; ?>
		<?php
	}

	private function account_pages_form( PortalPages $portal ): void {
		$ids   = $portal->assigned();
		$links = $portal->permalinks();
		?>
		<h2 id="botsubscription-account-pages"><?php esc_html_e( 'Page assignments', 'botsubscription-checkout' ); ?></h2>
		<p><?php esc_html_e( 'Select a different WordPress page for each section or publish the missing pages with a checkout block. Assigned pages keep their content. You can rename them and edit their permalinks in Pages.', 'botsubscription-checkout' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::PAGES_ACTION ); ?>">
			<?php wp_nonce_field( self::PAGES_ACTION ); ?>
			<table class="form-table" role="presentation">
				<?php foreach ( PortalPages::sections() as $slug => $label ) : ?>
					<tr>
						<th scope="row"><label for="bs-page-<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'id'                => 'bs-page-' . $slug,
									'name'              => 'account_pages[' . $slug . ']',
									'selected'          => $ids[ $slug ] ?? 0,
									'exclude'           => $ids['checkout'],
									'post_status'       => array( 'publish', 'draft', 'pending', 'private', 'future' ),
									'show_option_none'  => esc_html__( 'Use checkout page', 'botsubscription-checkout' ),
									'option_none_value' => '0',
									'show_if_empty'     => true,
								)
							);
							?>
							<?php if ( isset( $ids[ $slug ] ) ) : ?>
								<a href="<?php echo esc_url( (string) get_edit_post_link( $ids[ $slug ], '' ) ); ?>"><?php esc_html_e( 'Edit', 'botsubscription-checkout' ); ?></a>
								<?php if ( isset( $links[ $slug ] ) ) : ?>
									<a href="<?php echo esc_url( $links[ $slug ] ); ?>"><?php esc_html_e( 'View', 'botsubscription-checkout' ); ?></a>
								<?php else : ?>
									<?php esc_html_e( 'Using checkout until published', 'botsubscription-checkout' ); ?>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button( __( 'Save account pages', 'botsubscription-checkout' ), 'primary', 'save_pages', false ); ?>
			<?php if ( current_user_can( 'publish_pages' ) && array_diff_key( PortalPages::sections(), $ids ) ) : ?>
				<?php submit_button( __( 'Publish missing account pages', 'botsubscription-checkout' ), 'primary', 'publish_missing', false ); ?>
			<?php endif; ?>
		</form>
		<?php
	}

	public function save_pages(): void {
		$this->authorize();
		check_admin_referer( self::PAGES_ACTION );
		$portal   = new PortalPages( $this->options );
		$settings = $this->options->all();
		$publish  = isset( $_POST['publish_missing'] );
		if ( ! isset( $portal->permalinks()['checkout'] ) || ( $publish && ! current_user_can( 'publish_pages' ) ) ) {
			$this->redirect( 'invalid_page', 'pages' );
		}
		$ids = array();
		foreach ( PortalPages::sections() as $slug => $label ) {
			$id = isset( $_POST['account_pages'][ $slug ] ) ? absint( $_POST['account_pages'][ $slug ] ) : 0;
			if ( ! $id ) {
				continue;
			}
			if ( $id === (int) $settings['checkout_page_id'] || in_array( $id, $ids, true ) || 'page' !== get_post_type( $id )
				|| 'trash' === get_post_status( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				$this->redirect( 'invalid_account_pages', 'pages' );
			}
			$ids[ $slug ] = $id;
		}
		$settings['account_page_ids'] = $publish ? $ids + $settings['account_page_ids'] : $ids;
		if ( count( array_unique( $settings['account_page_ids'] ) ) !== count( $settings['account_page_ids'] ) ) {
			$this->redirect( 'invalid_account_pages', 'pages' );
		}
		$this->options->save( $settings );
		if ( $publish && ! $portal->publish_missing() ) {
			$this->redirect( 'account_pages_failed', 'pages' );
		}
		$this->redirect( 'account_pages_saved', 'pages' );
	}

	public function save(): void {
		$this->authorize();
		$section = isset( $_POST['settings_section'] ) ? sanitize_key( wp_unslash( $_POST['settings_section'] ) ) : '';
		if ( ! in_array( $section, array( '', 'checkout', 'data', 'connection' ), true ) ) {
			wp_die( esc_html__( 'Unknown settings section.', 'botsubscription-checkout' ) );
		}
		check_admin_referer( self::SAVE_ACTION . ( '' === $section ? '' : '_' . $section ) );

		$current       = $this->options->all();
		$has_api_key   = '' !== (string) $current['api_key'];
		$project       = isset( $_POST['project_id'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) ) ) : '';
		$submitted_key = isset( $_POST['api_key'] ) ? trim( (string) wp_unslash( $_POST['api_key'] ) ) : '';

		$next = $current;
		if ( '' === $section || 'checkout' === $section ) {
			$page_id = isset( $_POST['checkout_page_id'] ) ? absint( $_POST['checkout_page_id'] ) : 0;
			if ( $page_id > 0 && ( in_array( $page_id, $current['account_page_ids'], true ) || 'page' !== get_post_type( $page_id ) || 'trash' === get_post_status( $page_id ) ) ) {
				$this->redirect( 'invalid_page', 'checkout' );
			}
			$next['checkout_page_id']  = $page_id;
			$next['hide_coupon_field'] = isset( $_POST['hide_coupon_field'] );
		}
		if ( '' === $section || 'data' === $section ) {
			$next['debug_enabled']          = isset( $_POST['debug_enabled'] );
			$next['delete_on_uninstall']    = isset( $_POST['delete_on_uninstall'] );
			$next['attempt_retention_days'] = $this->bounded_days( $_POST['attempt_retention_days'] ?? 7 );
			$next['webhook_retention_days'] = $this->bounded_days( $_POST['webhook_retention_days'] ?? 14 );
		}
		if ( 'checkout' === $section || 'data' === $section ) {
			$this->options->save( $next );
			$this->redirect( 'saved', $section );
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
			$next['project_id'] = (string) $current['project_id'];
			$next['api_key']    = (string) $current['api_key'];
			$this->options->save( $next );
			$this->redirect( 'saved' );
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
		$this->options->save( $next );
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
			esc_html_e( 'Error: task is not scheduled', 'botsubscription-checkout' );
			return;
		}

		echo esc_html( 'overdue' === $status ? __( 'Error: task is overdue', 'botsubscription-checkout' ) : __( 'Scheduled; execution not verified', 'botsubscription-checkout' ) );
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
			wp_die( esc_html__( 'You are not allowed to manage BotSubscription.', 'botsubscription-checkout' ) );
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
			'website_project_mismatch'                 => array( 'error', __( 'The saved website proof belongs to another project. Check your project ID or remove the local proof before switching projects.', 'botsubscription-checkout' ) ),
			'saved'                                    => array( 'success', __( 'Settings saved.', 'botsubscription-checkout' ) ),
			'connection_saved'                         => array( 'success', __( 'The connection was verified, the project credentials were saved and locked, and the webhook was registered automatically.', 'botsubscription-checkout' ) ),
			'connection_saved_local'                   => array( 'success', __( 'Connection verified and credentials saved. Local checkout will check payment status by polling.', 'botsubscription-checkout' ) ),
			'connection_saved_webhook_failed'          => array( 'error', __( 'The project credentials were verified, saved, and locked, but webhook registration failed. Event delivery is degraded until the automatic repair or an immediate manual retry succeeds.', 'botsubscription-checkout' ) ),
			'credentials_locked'                       => array( 'error', __( 'The saved project and API key are locked. Use the confirmed removal process before connecting different credentials.', 'botsubscription-checkout' ) ),
			'credentials_removed'                      => array( 'success', __( 'The saved project and API credential were permanently removed from this WordPress site.', 'botsubscription-checkout' ) ),
			'credential_removal_confirmation_required' => array( 'error', __( 'Confirm that you understand the checkout impact before removing saved credentials.', 'botsubscription-checkout' ) ),
			'remove_webhook_before_credentials'        => array( 'error', __( 'Remove the registered webhook before removing the saved credentials.', 'botsubscription-checkout' ) ),
			'invalid_project'                          => array( 'error', __( 'Enter a valid BotSubscription project UUID.', 'botsubscription-checkout' ) ),
			'invalid_page'                             => array( 'error', __( 'Select a valid WordPress page for checkout.', 'botsubscription-checkout' ) ),
			'api_key_required'                         => array( 'error', __( 'Enter a BotSubscription project API key. No connection details were saved.', 'botsubscription-checkout' ) ),
			'invalid_key'                              => array( 'error', __( 'The API key contains unsupported characters or has an unexpected length.', 'botsubscription-checkout' ) ),
			'encryption_unavailable'                   => array( 'error', __( 'The API key could not be protected on this host. No credential was saved.', 'botsubscription-checkout' ) ),
			'connection_ok'                            => array( 'success', $this->connection_result_message( $settings ) ),
			'connection_failed'                        => array( 'error', $this->connection_result_message( $settings ) ),
			'connection_validation_failed'             => array( 'error', sprintf( '%s %s', $this->connection_result_message( $settings ), __( 'The proposed project and API key were not saved; any existing connection was kept.', 'botsubscription-checkout' ) ) ),
			'webhook_registered'                       => array( 'success', __( 'The webhook endpoint was registered and its signing secret was protected.', 'botsubscription-checkout' ) ),
			'webhook_exists'                           => array( 'warning', __( 'A webhook is already registered for this site.', 'botsubscription-checkout' ) ),
			'webhook_url_invalid'                      => array( 'error', __( 'The WordPress webhook URL is not safe for the current environment.', 'botsubscription-checkout' ) ),
			'webhook_registration_failed'              => array( 'error', __( 'The webhook could not be registered.', 'botsubscription-checkout' ) ),
			'webhook_test_scheduled'                   => array( 'success', __( 'The test webhook was scheduled upstream.', 'botsubscription-checkout' ) ),
			'webhook_test_failed'                      => array( 'error', __( 'The test webhook could not be scheduled.', 'botsubscription-checkout' ) ),
			'webhook_missing'                          => array( 'error', __( 'No webhook is registered for this site. Automatic recovery will keep retrying while the verified connection remains active.', 'botsubscription-checkout' ) ),
			'webhook_removed'                          => array( 'warning', __( 'The webhook connection was removed and automatic repair was paused. Register it again, or remove the saved credentials now.', 'botsubscription-checkout' ) ),
			'webhook_deletion_failed'                  => array( 'error', __( 'The upstream webhook could not be removed.', 'botsubscription-checkout' ) ),
			'reconciliation_scheduled'                 => array( 'success', __( 'Pending checkout reconciliation was scheduled.', 'botsubscription-checkout' ) ),
			'reconciliation_failed'                    => array( 'error', __( 'Pending checkout reconciliation could not be scheduled.', 'botsubscription-checkout' ) ),
			'schedules_restored'                       => array( 'success', __( 'Missing local schedules were restored. Existing tasks were preserved; execution still needs to be verified.', 'botsubscription-checkout' ) ),
			'schedules_restore_failed'                 => array( 'error', __( 'One or more local schedules could not be restored. Ask your host to check WordPress cron and retry.', 'botsubscription-checkout' ) ),
			'account_pages_saved'                      => array( 'success', __( 'Account pages saved. Share the published links from the checkout page settings.', 'botsubscription-checkout' ) ),
			'invalid_account_pages'                    => array( 'error', __( 'Choose a different editable page for each account section.', 'botsubscription-checkout' ) ),
			'account_pages_failed'                     => array( 'error', __( 'Some pages could not be published. Review the saved assignments before trying again.', 'botsubscription-checkout' ) ),
			'checkout_page_created'                    => array( 'success', __( 'A draft checkout page was created and selected. Review it before publishing.', 'botsubscription-checkout' ) ),
			'checkout_page_exists'                     => array( 'warning', __( 'The selected checkout page already exists.', 'botsubscription-checkout' ) ),
			'checkout_page_failed'                     => array( 'error', __( 'The checkout page could not be created.', 'botsubscription-checkout' ) ),
			'checkout_design_page_missing'             => array( 'error', __( 'Select a valid checkout page before adding the editable checkout block.', 'botsubscription-checkout' ) ),
			'checkout_design_forbidden'                => array( 'error', __( 'You are not allowed to edit the selected checkout page.', 'botsubscription-checkout' ) ),
			'checkout_design_shortcode'                => array( 'warning', __( 'The selected page already uses the checkout shortcode. Replace that shortcode with the BotSubscription Checkout block in the page editor to avoid rendering checkout twice.', 'botsubscription-checkout' ) ),
			'checkout_design_failed'                   => array( 'error', __( 'The editable checkout block could not be added to the selected page.', 'botsubscription-checkout' ) ),
			'support_report_sent'                      => array( 'success', __( 'The redacted diagnostic report was sent to the BotSubscription team.', 'botsubscription-checkout' ) ),
			'support_report_failed'                    => array( 'error', __( 'The diagnostic report could not be sent. Review the report result and recent API trace below, or download the report instead.', 'botsubscription-checkout' ) ),
			'support_report_confirmation_required'     => array( 'error', __( 'Confirm that you consent to sending the diagnostic report.', 'botsubscription-checkout' ) ),
			'support_report_connection_required'       => array( 'error', __( 'Connect and verify a project before sending a diagnostic report.', 'botsubscription-checkout' ) ),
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
			return __( 'The connection has not been checked yet.', 'botsubscription-checkout' );
		}

		if ( 'OK' === $code ) {
			if ( 'complete' !== (string) $settings['last_health_check_stage'] ) {
				return __( 'The connection was previously verified. Run Check connection to refresh the detailed result.', 'botsubscription-checkout' );
			}

			$mode = match ( $settings['last_health_check_environment'] ?? '' ) {
				'sandbox' => __( 'Sandbox', 'botsubscription-checkout' ),
				'production' => __( 'Production', 'botsubscription-checkout' ),
				default => '',
			};
			if ( '' === $mode ) {
				return __( 'Run Check connection to verify the project payment environment.', 'botsubscription-checkout' );
			}
			$message = sprintf(
				/* translators: 1: project payment environment, 2: plan count, 3: matching merchant count. */
				__( 'Connection verified. Payment environment: %1$s. Plans available: %2$d. Matching payment options: %3$d.', 'botsubscription-checkout' ),
				$mode,
				$plan_count,
				$account_count
			);
			$without_chats = (int) ( $settings['last_health_check_without_chats'] ?? 0 );
			if ( $without_chats > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of plans with no enabled chat targets. */
					__( 'Plans without chat access: %d. If you sell chat access, enable a Telegram group, channel or Discord role in BotSubscription and check the plan’s targets.', 'botsubscription-checkout' ),
					$without_chats
				);
			}
			return $message;
		}

		if ( 401 === $http || in_array( $code, array( 'UNAUTHORIZED', 'INVALID_API_KEY', 'API_KEY_INVALID' ), true ) ) {
			return __( 'The API key was rejected. Confirm that it is active and was copied in full.', 'botsubscription-checkout' );
		}

		if ( 'reconciliation' === (string) $settings['last_health_check_stage'] && 403 === $http ) {
			return __( 'The API key is valid but restricted. Checkout requires unrestricted payment reconciliation access so pending purchases can be recovered safely.', 'botsubscription-checkout' );
		}

		if ( 403 === $http || in_array( $code, array( 'FORBIDDEN', 'INSUFFICIENT_SCOPE' ), true ) ) {
			return sprintf(
				/* translators: %s: connection validation stage. */
				__( 'The API key was recognized but does not have permission to read %s.', 'botsubscription-checkout' ),
				$stage
			);
		}

		if ( 404 === $http ) {
			return __( 'The project could not be found, or this API key cannot access it.', 'botsubscription-checkout' );
		}

		if ( 429 === $http || 'RATE_LIMITED' === $code ) {
			return __( 'BotSubscription temporarily rate-limited the connection check. Wait briefly and try again.', 'botsubscription-checkout' );
		}

		if ( 'UPSTREAM_UNAVAILABLE' === $code ) {
			return __( 'This WordPress server could not reach BotSubscription. Check DNS, firewall, TLS, and outbound HTTPS access.', 'botsubscription-checkout' );
		}

		if ( 'UPSTREAM_TIMEOUT' === $code ) {
			return __( 'The connection to BotSubscription timed out. Check outbound HTTPS access and try again.', 'botsubscription-checkout' );
		}

		if ( 'UPSTREAM_DNS_FAILURE' === $code ) {
			return __( 'This WordPress server could not resolve the BotSubscription API hostname. Check DNS configuration.', 'botsubscription-checkout' );
		}

		if ( 'UPSTREAM_TLS_FAILURE' === $code ) {
			return __( 'This WordPress server could not verify the BotSubscription TLS certificate. Check the host certificate store and HTTPS inspection rules.', 'botsubscription-checkout' );
		}

		if ( 'UPSTREAM_CONNECTION_FAILED' === $code ) {
			return __( 'This WordPress server could not open a connection to BotSubscription. Check outbound firewall and proxy rules.', 'botsubscription-checkout' );
		}

		if ( 'CREDENTIAL_DECRYPTION_FAILED' === $code ) {
			return __( 'The saved API key can no longer be decrypted. Remove the locked credentials, then connect the project again.', 'botsubscription-checkout' );
		}

		if ( 1 === preg_match( '/(?:MALFORMED|INVALID|INCONSISTENT|RESPONSE_TOO_LARGE|CATALOG_LIMIT)/', $code ) ) {
			return sprintf(
				/* translators: %s: connection validation stage. */
				__( 'BotSubscription returned unexpected data while validating %s. Share the request ID below with support.', 'botsubscription-checkout' ),
				$stage
			);
		}

		return sprintf(
			/* translators: %s: connection validation stage. */
			__( 'The connection failed while validating %s. The safe diagnostic details below identify the failure.', 'botsubscription-checkout' ),
			$stage
		);
	}

	private function stage_label( string $stage ): string {
		return match ( $stage ) {
			'health'            => __( 'API health', 'botsubscription-checkout' ),
			'plans'             => __( 'project plans', 'botsubscription-checkout' ),
			'merchant_accounts' => __( 'merchant accounts', 'botsubscription-checkout' ),
			'environment'       => __( 'project payment environment', 'botsubscription-checkout' ),
			'reconciliation'    => __( 'unrestricted payment reconciliation', 'botsubscription-checkout' ),
			'customer_login'    => __( 'customer login platform discovery', 'botsubscription-checkout' ),
			'complete'          => __( 'complete', 'botsubscription-checkout' ),
			'local'             => __( 'local credential storage', 'botsubscription-checkout' ),
			default             => __( 'not started', 'botsubscription-checkout' ),
		};
	}

	/**
	 * @param array<string, mixed> $current Existing settings.
	 */
	private function save_failed_candidate( array $current, ConnectionResult $result, ?string &$api_key ): never {
		$this->options->save( array_merge( $current, $result->option_fields( 'candidate' ) ) );
		$this->logger->debug( 'connection_candidate_rejected', $result->log_context() );
		$this->clear_secret( $api_key );
		$this->redirect( 'connection_validation_failed' );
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

	private function bounded_days( mixed $value ): int {
		return max( 4, min( 30, absint( $value ) ) );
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
