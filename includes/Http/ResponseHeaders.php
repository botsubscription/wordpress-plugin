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
		add_filter( 'rest_jsonp_enabled', array( $this, 'allow_jsonp' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'restrict_cors' ), 100, 3 );
	}

	private function is_checkout_route( string $route ): bool {
		return str_starts_with( strtolower( $route ), '/' . PluginConfiguration::REST_NAMESPACE . '/' );
	}

	public function allow_jsonp( bool $enabled ): bool {
		global $wp;
		// Core selects the response format before it creates the REST request.
		return $enabled && ! $this->is_checkout_route( (string) ( $wp->query_vars['rest_route'] ?? '' ) );
	}

	public function restrict_cors( bool $served, WP_HTTP_Response $response, WP_REST_Request $request ): bool {
		// Core sends these headers directly after rest_post_dispatch, including for errors and OPTIONS.
		if ( $this->is_checkout_route( $request->get_route() ) && ! headers_sent() ) {
			header_remove( 'Access-Control-Allow-Origin' );
			header_remove( 'Access-Control-Allow-Credentials' );
			header_remove( 'Access-Control-Allow-Methods' );
			header_remove( 'Access-Control-Allow-Headers' );
			header_remove( 'Access-Control-Expose-Headers' );
		}
		return $served;
	}

	public function apply( WP_HTTP_Response $response, WP_REST_Server $server, WP_REST_Request $request ): WP_HTTP_Response {
		if ( ! $this->is_checkout_route( $request->get_route() ) ) {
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
