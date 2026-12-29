<?php

use BotSubscription\Checkout\Admin\ConnectionController;
use BotSubscription\Checkout\Frontend\Renderer;
use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

wp_set_current_user( 1 );
if ( null !== Renderer::checkout_format( '<!-- [botsubscription_checkout] -->' )
	|| 'shortcode' !== Renderer::checkout_format( '<!-- [botsubscription_checkout] --><!-- wp:shortcode -->[botsubscription_checkout]<!-- /wp:shortcode -->' ) ) {
	WP_CLI::error( 'Only executable shortcodes should prevent automatic checkout.' );
}
if ( null !== Renderer::checkout_format( '[[botsubscription_checkout]]' ) ) {
	WP_CLI::error( 'An escaped shortcode is literal text.' );
}
foreach ( array( '[botsubscription_checkout ]', '[botsubscription_checkout /]', '[[botsubscription_checkout]] [botsubscription_checkout compact="true"]', '[group][botsubscription_checkout][/botsubscription_checkout][/group]' ) as $example ) {
	if ( 'shortcode' !== Renderer::checkout_format( $example ) ) {
		WP_CLI::error( 'An executable shortcode was missed.' );
	}
}
$options  = new OptionRepository();
$page     = $options->all()['checkout_page_id'];
$original = get_post_field( 'post_content', $page, 'raw' );
$pattern  = wp_insert_post(
	array(
		'post_type'    => 'wp_block',
		'post_title'   => 'Shared checkout',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:botsubscription/checkout /-->',
	)
);
$content  = '<!-- wp:group --><div class="wp-block-group"><!-- wp:block {"ref":' . $pattern . '} /--></div><!-- /wp:group -->';
$replace  = static function ( int $id, string $value ): void {
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $value,
			)
		)
	);
};
$replace( $page, $content );
$diagnostics = new BotSubscription\Checkout\Support\Diagnostics(
	$options,
	new BotSubscription\Checkout\Security\SecretProtector(),
	new BotSubscription\Checkout\Storage\AttemptRepository(),
	new BotSubscription\Checkout\Storage\WebhookEventRepository(),
	new BotSubscription\Checkout\Support\ApiTraceRecorder( new BotSubscription\Checkout\Support\Redactor() )
);
if ( ! $diagnostics->snapshot()['checkout_page']['has_block'] ) {
	WP_CLI::error( 'Diagnostics missed a synced checkout.' );
}
query_posts( array( 'page_id' => $page ) );
the_post();
if ( 1 !== substr_count( apply_filters( 'the_content', $content ), 'data-botsubscription-checkout' ) ) {
	WP_CLI::error( 'A synced pattern must render exactly one checkout.' );
}
wp_reset_query();

$stop = static function ( string $url ): never {
	throw new RuntimeException( $url );
};
add_filter( 'wp_redirect', $stop, -100 );
$_REQUEST['_wpnonce'] = wp_create_nonce( ConnectionController::PREPARE_DESIGN_ACTION );
$_GET['page_id']      = (string) $page;
try {
	do_action( 'admin_post_' . ConnectionController::PREPARE_DESIGN_ACTION );
} catch ( RuntimeException $exception ) {
	if ( ! str_contains( $exception->getMessage(), 'botsubscription_checkout_design=1' ) || get_post_field( 'post_content', $page, 'raw' ) !== $content ) {
		WP_CLI::error( 'Design preparation duplicated a synced checkout.' );
	}
}
remove_filter( 'wp_redirect', $stop, -100 );
$replace( $pattern, '[botsubscription_checkout]' );
if ( 'shortcode' !== Renderer::checkout_format( $content ) ) {
	WP_CLI::error( 'Missing synced shortcode.' );
}
$replace( $pattern, $content );
if ( null !== Renderer::checkout_format( $content ) ) {
	WP_CLI::error( 'A cyclic reference is not a checkout.' );
}
$replace( $page, $original );
wp_delete_post( $pattern, true );
WP_CLI::success( 'Synced checkout patterns render once.' );
