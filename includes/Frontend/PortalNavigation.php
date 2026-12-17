<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PortalNavigation {
	public function __construct( private readonly PortalPages $pages ) {
	}

	public function register(): void {
		add_filter( 'wp_list_pages_excludes', array( $this, 'exclude_account_pages' ) );
		add_filter( 'register_block_type_args', array( $this, 'filter_page_list_block' ), 10, 2 );
	}

	/** @return int[] */
	private function account_ids(): array {
		if ( is_admin() || wp_is_serving_rest_request() ) {
			return array();
		}
		$assigned = $this->pages->assigned();
		unset( $assigned['checkout'] );
		return array_values( $assigned );
	}

	/**
	 * @param int[] $excluded Existing exclusions from the theme or other plugins.
	 * @return int[]
	 */
	public function exclude_account_pages( array $excluded ): array {
		return array_merge( $excluded, $this->account_ids() );
	}

	/**
	 * @param array<string, mixed> $args Block registration settings.
	 * @return array<string, mixed>
	 */
	public function filter_page_list_block( array $args, string $name ): array {
		if ( 'core/page-list' !== $name || ! is_callable( $args['render_callback'] ?? null ) ) {
			return $args;
		}

		// The Page List block queries get_pages() directly. Keep the filter local
		// to its renderer so editors, page selectors and other queries stay intact.
		$render                  = $args['render_callback'];
		$args['render_callback'] = function ( ...$arguments ) use ( $render ): string {
			$ids = $this->account_ids();
			if ( ! $ids ) {
				return $render( ...$arguments );
			}
			$filter = static function ( array $pages ) use ( $ids ): array {
				return array_values(
					array_filter(
						$pages,
						static fn( $page ): bool => ! in_array( (int) $page->ID, $ids, true )
					)
				);
			};
			add_filter( 'get_pages', $filter );
			try {
				return $render( ...$arguments );
			} finally {
				remove_filter( 'get_pages', $filter );
			}
		};
		return $args;
	}
}
