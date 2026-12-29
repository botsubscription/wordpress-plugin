<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\PluginConfiguration;

$settings = get_option( PluginConfiguration::SETTINGS_OPTION, array() );
$page_id  = is_array( $settings ) ? (int) ( $settings['checkout_page_id'] ?? 0 ) : 0;

if ( $page_id <= 0 || 'page' !== get_post_type( $page_id ) ) {
	fwrite( STDERR, "Failed: selected checkout page is missing.\n" );
	exit( 1 );
}

$updated = wp_update_post(
	array(
		'ID'           => $page_id,
		'post_name'    => 'checkout',
		'post_content' => wp_slash( '<p>Selected checkout page content. C:\Example\Files [[botsubscription_checkout]]</p><!-- wp:paragraph {"anchor":"a\u003cb"} /-->' ),
		'post_status'  => 'publish',
	),
	true
);

if ( is_wp_error( $updated ) ) {
	fwrite( STDERR, "Failed: checkout page could not be published.\n" );
	exit( 1 );
}

$shortcode_page = get_page_by_path( 'checkout-shortcode', OBJECT, 'page' );

if ( ! $shortcode_page instanceof WP_Post ) {
	$shortcode_page_id = wp_insert_post(
		array(
			'post_title'   => 'Shortcode Checkout',
			'post_name'    => 'checkout-shortcode',
			'post_content' => '[botsubscription_checkout compact="true" show_title="false"]',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		),
		true
	);

	if ( is_wp_error( $shortcode_page_id ) ) {
		fwrite( STDERR, "Failed: shortcode checkout page could not be created.\n" );
		exit( 1 );
	}
} else {
	$shortcode_page_id = $shortcode_page->ID;
}

update_option( 'botsubscription_checkout_test_shortcode_page_id', $shortcode_page_id, false );

$styled_page = get_page_by_path( 'checkout-styled-block', OBJECT, 'page' );

if ( ! $styled_page instanceof WP_Post ) {
	$styled_page_id = wp_insert_post(
		array(
			'post_title'   => 'Styled Block Checkout',
			'post_name'    => 'checkout-styled-block',
			'post_content' => '<!-- wp:botsubscription/checkout {"align":"wide","className":"designer-checkout","backgroundColor":"black","textColor":"white","style":{"border":{"radius":"23px"}}} /-->',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		),
		true
	);

	if ( is_wp_error( $styled_page_id ) ) {
		fwrite( STDERR, "Failed: styled checkout block page could not be created.\n" );
		exit( 1 );
	}
} else {
	$styled_page_id = $styled_page->ID;
}

update_option( 'botsubscription_checkout_test_styled_page_id', $styled_page_id, false );

// Classic themes load the front-end styles of every registered block on every page.
$unrelated   = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'News',
	)
);
$assignments = array();
foreach ( \BotSubscription\Checkout\Frontend\PortalPages::sections() as $slug => $label ) {
	$assignments[ $slug ] = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => $label,
		)
	);
}
update_option( PluginConfiguration::SETTINGS_OPTION, array_merge( $settings, array( 'account_page_ids' => $assignments ) ), false );
$GLOBALS['wp_query']->query( array( 'page_id' => $unrelated ) );
the_post();
foreach ( $assignments as $assignment ) {
	clean_post_cache( $assignment );
}
$renderer = new \BotSubscription\Checkout\Frontend\Renderer( new \BotSubscription\Checkout\Storage\OptionRepository() );
$renderer->clean_payment_return();
$renderer->enqueue_page_style();
$renderer->append_to_selected_page( 'News' );
$portal = new \BotSubscription\Checkout\Frontend\PortalPages( new \BotSubscription\Checkout\Storage\OptionRepository() );
global $wpdb;
$before   = $wpdb->num_queries;
$excluded = apply_filters( 'wp_list_pages_excludes', array() );
if ( $before !== $wpdb->num_queries || array_diff( $assignments, $excluded ) || in_array( $page_id, $excluded, true ) ) {
	WP_CLI::error( 'Automatic navigation should exclude configured account pages without loading their posts.' );
}
if ( $page_id !== $portal->checkout_id() ) {
	WP_CLI::error( 'Checkout lookup returned the wrong page.' );
}
foreach ( $assignments as $assignment ) {
	if ( false !== wp_cache_get( $assignment, 'posts' ) ) {
		WP_CLI::error( 'Unrelated content loaded account pages.' );
	}
}
$before = $wpdb->num_queries;
$loaded = $portal->assigned();
if ( $wpdb->num_queries > $before + 1 || array_diff_assoc( $assignments, $loaded ) ) {
	WP_CLI::error( 'Assigned account pages should load together.' );
}
foreach ( $assignments as $slug => $assignment ) {
	wp_delete_post( $assignment, true );
	if ( array_key_first( $assignments ) !== $slug && array_key_last( $assignments ) !== $slug ) {
		continue;
	}
	$before = $wpdb->num_queries;
	$loaded = $portal->assigned();
	$limit  = array_key_first( $assignments ) === $slug ? 2 : 8;
	if ( ! $portal->is_assigned( $page_id ) || isset( $loaded[ $slug ] ) || $wpdb->num_queries > $before + $limit ) {
		WP_CLI::error( 'Checkout detection repeated deleted account page lookups.' );
	}
	if ( isset( $portal->permalinks( $loaded )[ $slug ] ) ) {
		WP_CLI::error( 'Deleted account pages must fall back to checkout.' );
	}
}
wp_delete_post( $unrelated, true );
update_option( PluginConfiguration::SETTINGS_OPTION, $settings, false );
$GLOBALS['wp_query']->query( array( 'page_id' => $page_id ) );
the_post();
add_filter( 'post_password_required', '__return_true' );
$locked = $renderer->append_to_selected_page( 'Password form' );
remove_filter( 'post_password_required', '__return_true' );
if ( 'Password form' !== $locked || ! str_contains( $renderer->append_to_selected_page( 'Page' ), '[botsubscription_checkout]' ) ) {
	WP_CLI::error( 'Only unlocked pages may append the checkout.' );
}
add_filter( 'should_load_separate_core_block_assets', '__return_false', PHP_INT_MAX );
add_filter( 'should_load_block_assets_on_demand', '__return_false', PHP_INT_MAX );
$style_pages = array(
	'front page'     => array( array(), false ),
	'selected page'  => array( array( 'page_id' => $page_id ), true ),
	'shortcode page' => array( array( 'page_id' => $shortcode_page_id ), true ),
	'block page'     => array( array( 'page_id' => $styled_page_id ), true ),
);
foreach ( $style_pages as $name => list( $query, $expected ) ) {
	wp_dequeue_style( 'botsubscription-checkout' );
	$GLOBALS['wp_query']->query( $query );
	do_action( 'wp_enqueue_scripts' );

	if ( wp_style_is( 'botsubscription-checkout', 'enqueued' ) !== $expected ) {
		fwrite( STDERR, "Failed: checkout styles are wrong for the {$name} of a classic theme.\n" );
		exit( 1 );
	}
}
wp_dequeue_style( 'botsubscription-checkout' );
$GLOBALS['wp_query']->query( array() );
remove_filter( 'should_load_separate_core_block_assets', '__return_false', PHP_INT_MAX );
remove_filter( 'should_load_block_assets_on_demand', '__return_false', PHP_INT_MAX );

$template_filter = static function ( string $path, array $attributes ): string {
	unset( $path, $attributes );
	return dirname( __DIR__ ) . '/fixtures/theme/checkout.php';
};
$before_hook     = static function ( array $attributes, string $instance_id ): void {
	unset( $attributes, $instance_id );
	echo '<span data-checkout-before="true"></span>';
};
$after_hook      = static function ( array $attributes, string $instance_id ): void {
	unset( $attributes, $instance_id );
	echo '<span data-checkout-after="true"></span>';
};

add_filter( 'botsubscription_checkout_template_path', $template_filter, 10, 2 );
add_action( 'botsubscription_checkout_before', $before_hook, 10, 2 );
add_action( 'botsubscription_checkout_after', $after_hook, 10, 2 );
$customized = do_shortcode( '[botsubscription_checkout]' );
$inline     = implode( '', (array) wp_scripts()->get_data( 'botsubscription-checkout', 'before' ) );
if ( ! str_contains( $inline, 'may start the payment' ) || ! str_contains( $inline, 'may start the top-up' ) || ! str_contains( $inline, 'GB for the United Kingdom' ) ) {
	WP_CLI::error( 'Payment retry and billing guidance must describe the available actions.' );
}
if ( ! str_contains( $inline, 'BotSubscriptionCheckoutConfig' ) || str_contains( $inline, '"siteId":' ) ) {
	WP_CLI::error( 'Single-site checkout must keep the original tab storage names.' );
}
remove_filter( 'botsubscription_checkout_template_path', $template_filter, 10 );
remove_action( 'botsubscription_checkout_before', $before_hook, 10 );
remove_action( 'botsubscription_checkout_after', $after_hook, 10 );

if ( ! str_contains( $customized, 'data-template-override="true"' )
	|| ! str_contains( $customized, 'data-checkout-before="true"' )
	|| ! str_contains( $customized, 'data-checkout-after="true"' )
) {
	fwrite( STDERR, "Failed: checkout theme extension points did not render.\n" );
	exit( 1 );
}

fwrite( STDOUT, "Automatic, shortcode, styled-block, and template-override rendering prepared.\n" );
