<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Frontend;

use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PortalPages {
	public function __construct( private readonly OptionRepository $options ) {
	}

	public static function posts_page_id(): int {
		return 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
	}

	/** @return array<string, string> */
	public static function sections(): array {
		return array(
			'memberships'      => __( 'Memberships', 'botsubscription' ),
			'payment-methods'  => __( 'Payment methods', 'botsubscription' ),
			'payment-history'  => __( 'Payment history', 'botsubscription' ),
			'documents'        => __( 'Documents', 'botsubscription' ),
			'billing'          => __( 'Billing details', 'botsubscription' ),
			'balance'          => __( 'Balance', 'botsubscription' ),
			'balance-activity' => __( 'Balance activity', 'botsubscription' ),
		);
	}

	public function is_assigned( int $page_id ): bool {
		if ( $page_id <= 0 ) {
			return false;
		}
		return $page_id === $this->checkout_id()
			|| ( in_array( $page_id, $this->configured_account_ids(), true )
				&& 'page' === get_post_type( $page_id ) && 'trash' !== get_post_status( $page_id ) );
	}

	public function checkout_id(): int {
		$home = (int) $this->options->all()['checkout_page_id'];
		return self::posts_page_id() === $home ? 0 : $home;
	}

	/** @return array<string, int> */
	public function configured_account_ids(): array {
		$options = $this->options->all();
		$exclude = array( self::posts_page_id(), (int) $options['checkout_page_id'] );
		$ids     = array();
		foreach ( self::sections() as $slug => $label ) {
			$id = (int) ( $options['account_page_ids'][ $slug ] ?? 0 );
			if ( $id > 0 && ! in_array( $id, $exclude, true ) ) {
				$ids[ $slug ] = $id;
			}
		}
		return array_unique( $ids );
	}

	/** @return array<string, int> */
	public function assigned(): array {
		$ids   = array( 'checkout' => $this->checkout_id() );
		$pages = $this->configured_account_ids();
		if ( count( $pages ) > 1 && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $pages, false, false );
		}
		foreach ( $pages as $slug => $id ) {
			if ( 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
				$ids[ $slug ] = $id;
			}
		}
		return $ids;
	}

	/**
	 * @param array<string,int>|null $assigned Resolved pages for the current render.
	 * @return array<string, string>
	 */
	public function permalinks( ?array $assigned = null ): array {
		$links = array();
		foreach ( $assigned ?? $this->assigned() as $slug => $id ) {
			if ( $id > 0 && 'publish' === get_post_status( $id ) ) {
				$url = get_permalink( $id );
				if ( is_string( $url ) && '' !== $url ) {
					$links[ $slug ] = esc_url_raw( $url );
				}
			}
		}
		return $links;
	}

	public function publish_missing(): bool {
		$ids      = $this->assigned();
		$checkout = $ids['checkout'];
		if ( ! current_user_can( 'publish_pages' ) || $checkout <= 0 || 'publish' !== get_post_status( $checkout ) || 'page' !== get_post_type( $checkout ) ) {
			return false;
		}

		$template = get_page_template_slug( $checkout );
		$attrs    = array( 'align' => 'wide' );
		foreach ( parse_blocks( (string) get_post_field( 'post_content', $checkout, 'raw' ) ) as $block ) {
			if ( 'botsubscription/checkout' === $block['blockName'] ) {
				$attrs = array_intersect_key( $block['attrs'], array_flip( array( 'align', 'style', 'fontSize', 'textColor', 'backgroundColor', 'gradient' ) ) );
				break;
			}
		}
		$content = get_comment_delimited_block_content( 'botsubscription/checkout', $attrs, '' );
		foreach ( self::sections() as $slug => $label ) {
			if ( isset( $ids[ $slug ] ) ) {
				continue;
			}
			$page = array(
				'post_title'   => $label,
				'post_name'    => $slug,
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			);
			// Classic menus can permanently add every new top-level page on publication.
			$priority = has_action( 'transition_post_status', '_wp_auto_add_pages_to_menu' );
			if ( false !== $priority ) {
				remove_action( 'transition_post_status', '_wp_auto_add_pages_to_menu', $priority );
			}
			try {
				$id = wp_insert_post( wp_slash( $page ), true );
			} finally {
				if ( false !== $priority ) {
					add_action( 'transition_post_status', '_wp_auto_add_pages_to_menu', $priority, 3 );
				}
			}
			if ( is_wp_error( $id ) || ! $id ) {
				return false;
			}
			if ( $template ) {
				update_post_meta( $id, '_wp_page_template', $template );
			}
			// Persist each assignment so a partial run can continue without duplicates.
			$options              = $this->options->all();
			$assignments          = $options['account_page_ids'];
			$assignments[ $slug ] = $id;
			if ( ! $this->options->save_result( $options, array( 'account_page_ids' => $assignments ) ) ) {
				return false;
			}
		}
		return true;
	}
}
