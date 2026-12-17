<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;
use BotSubscription\Checkout\Security\UrlPolicy;
use DateTimeImmutable;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ChatAccessService {
	public function __construct( private readonly Client $client, private readonly UrlPolicy $urls ) {
	}

	/**
	 * @return array{plan_id: string, targets: list<array{target_id: string, name: string, kind: string}>}
	 */
	public function targets( CustomerContext $customer, string $plan_id ): array {
		$plan_id = $this->input_uuid( $plan_id );
		$plan    = $this->client->customer_plan( $customer->token(), $plan_id )->data();
		if ( ! is_array( $plan ) || $this->uuid( $plan['plan_id'] ?? null ) !== $plan_id
			|| ! is_array( $plan['plan_targets'] ?? null ) || ! array_is_list( $plan['plan_targets'] ) || count( $plan['plan_targets'] ) > 1000 ) {
			$this->invalid();
		}
		$targets = array();
		foreach ( $plan['plan_targets'] as $target ) {
			if ( ! is_array( $target ) ) {
				$this->invalid();
			}
			$id   = $this->uuid( $target['target_id'] ?? null );
			$kind = $target['kind'] ?? null;
			if ( null === $id || ! in_array( $kind, array( 'role', 'channel', 'group', 'supergroup' ), true ) ) {
				continue;
			}
			$name = $target['target_name'] ?? '';
			if ( ! is_string( $name ) || strlen( $name ) > 1020 || 1 !== preg_match( '//u', $name ) || preg_match_all( '/./us', $name ) > 255 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $name ) ) {
				$this->invalid();
			}
			$targets[ $id ] = array(
				'target_id' => $id,
				'name'      => sanitize_text_field( $name ),
				'kind'      => $kind,
			);
		}
		return array(
			'plan_id' => $plan_id,
			'targets' => array_values( $targets ),
		);
	}

	/**
	 * @return array{plan_id: string, target_id: string, already_joined: bool, link: string|null, expires_at: string|null}
	 */
	public function join( CustomerContext $customer, string $plan_id, string $target_id ): array {
		$target_id = $this->input_uuid( $target_id );
		$targets   = $this->targets( $customer, $plan_id );
		if ( ! in_array( $target_id, array_column( $targets['targets'], 'target_id' ), true ) ) {
			throw new CheckoutException( 'This chat is not available for the selected plan.', 'CHAT_TARGET_UNAVAILABLE', 404 );
		}
		// Plan membership is presentation context; the join endpoint authorizes access.
		$data = $this->client->join_target( $customer->token(), $target_id )->data();
		if ( ! is_array( $data ) || ( array_key_exists( 'already_joined', $data ) && ! is_bool( $data['already_joined'] ) ) ) {
			$this->invalid();
		}
		$joined = $data['already_joined'] ?? false;
		$link   = null;
		if ( isset( $data['link'] ) ) {
			if ( ! is_string( $data['link'] ) ) {
				$this->invalid();
			}
			$link = $this->urls->external_https( $data['link'] );
			if ( null === $link ) {
				$this->invalid();
			}
		}
		if ( ! $joined && null === $link ) {
			$this->invalid();
		}
		$expiry = isset( $data['expires_at'] ) ? $this->date( $data['expires_at'] ) : null;
		return array(
			'plan_id'        => $targets['plan_id'],
			'target_id'      => $target_id,
			'already_joined' => $joined,
			'link'           => $joined ? null : $link,
			'expires_at'     => $joined ? null : $expiry,
		);
	}

	private function input_uuid( string $value ): string {
		$id = $this->uuid( $value );
		if ( null === $id ) {
			throw new CheckoutException( 'The chat access identifier is invalid.', 'INVALID_CHAT_IDENTIFIER', 422 );
		}
		return $id;
	}

	private function uuid( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ) ? strtolower( $value ) : null;
	}

	private function date( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})$/', $value ) ) {
			$this->invalid();
		}
		try {
			new DateTimeImmutable( $value );
			$errors = DateTimeImmutable::getLastErrors();
			if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
				$this->invalid();
			}
		} catch ( Exception ) {
			$this->invalid();
		}
		return $value;
	}

	private function invalid(): never {
		throw new CheckoutException( 'Chat access information could not be verified.', 'INVALID_CHAT_RESPONSE', 502 );
	}
}
