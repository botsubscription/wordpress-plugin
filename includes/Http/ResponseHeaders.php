<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Http;

use BotSubscription\Checkout\Config\PluginConfiguration;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ResponseHeaders {
	public function register(): void {
		add_filter( 'rest_post_dispatch', array( $this, 'apply' ), 10, 3 );
	}

	public function apply( WP_HTTP_Response $response, WP_REST_Server $server, WP_REST_Request $request ): WP_HTTP_Response {
		$route_prefix = '/' . PluginConfiguration::REST_NAMESPACE . '/';

		if ( ! str_starts_with( $request->get_route(), $route_prefix ) ) {
			return $response;
		}

		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		$data        = $response->get_data();
		$error_data  = is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		$retry_after = $error_data['retry_after_seconds'] ?? null;

		if ( is_numeric( $retry_after ) ) {
			$response->header( 'Retry-After', (string) max( 1, min( 3600, (int) $retry_after ) ) );
		}

		return $response;
	}
}
