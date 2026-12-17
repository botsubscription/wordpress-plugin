<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\ApiResponse;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;
use BotSubscription\Checkout\Security\UrlPolicy;
use DateTimeImmutable;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AccountService {
	public function __construct( private readonly Client $client, private readonly UrlPolicy $urls ) {
	}

	/**
	 * @return array{document_id: string, download_url: string|null}
	 */
	public function document_download( CustomerContext $customer, string $id ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id ) ) {
			throw new CheckoutException( 'The document identifier is invalid.', 'INVALID_DOCUMENT_ID', 422 );
		}
		$id   = strtolower( $id );
		$data = $this->client->account_document_download( $customer->token(), $id )->data();
		if ( ! is_array( $data ) || $id !== $this->uuid( $data['document_id'] ?? null ) ) {
			$this->invalid();
		}
		$url = null;
		if ( isset( $data['download_url'] ) ) {
			if ( ! is_string( $data['download_url'] ) ) {
				$this->invalid();
			}
			$url = $this->urls->external_https( $data['download_url'] );
			if ( null === $url ) {
				$this->invalid();
			}
		}
		return array(
			'document_id'  => $id,
			'download_url' => $url,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function history( CustomerContext $customer, int $offset = 0 ): array {
		$this->offset( $offset );
		return $this->page(
			$this->client->account_history( $customer->token(), $offset ),
			$offset,
			function ( array $item ): array {
				$type      = $item['item_type'] ?? null;
				$direction = $item['direction'] ?? null;
				if ( 'balance_top_up' === $direction ) {
					$direction = 'balanceTopUp';
				}
				if ( ! in_array( $type, array( 'paymentRequest', 'balanceTransaction' ), true ) || ! in_array( $direction, array( 'invoice', 'balanceTopUp', 'refund', 'adjustment', 'transfer' ), true ) ) {
					$this->invalid();
				}
				return array(
					'id'           => $this->text( $item['id'] ?? null, 191 ),
					'item_type'    => $type,
					'direction'    => $direction,
					'amount'       => $this->decimal( $item['amount'] ?? null, in_array( $direction, array( 'adjustment', 'transfer' ), true ) ),
					'currency'     => $this->currency( $item['currency'] ?? null ),
					'performed_at' => $this->date( $item['performed_at'] ?? null ),
				);
			},
			false
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function documents( CustomerContext $customer, int $offset = 0 ): array {
		$this->offset( $offset );
		return $this->page(
			$this->client->account_documents( $customer->token(), $offset ),
			$offset,
			function ( array $item ): array {
				$size = $item['file_size'] ?? null;
				if ( ! is_int( $size ) || $size < 0 || $size > 9007199254740991 ) {
					$this->invalid();
				}
				return array(
					'document_id' => $this->uuid( $item['document_id'] ?? null ),
					'kind'        => $this->text( $item['kind'] ?? null, 100 ),
					'filename'    => $this->text( $item['filename'] ?? null, 255 ),
					'file_size'   => $size,
					'created_at'  => $this->date( $item['created_at'] ?? null ),
				);
			}
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function memberships( CustomerContext $customer, int $offset = 0 ): array {
		$this->offset( $offset );
		return $this->page(
			$this->client->account_memberships( $customer->token(), $offset ),
			$offset,
			function ( array $item ): array {
				if ( ! array_key_exists( 'membership_end_date', $item ) ) {
					$this->invalid();
				}
				$result = array(
					'membership_id'         => $this->uuid( $item['membership_id'] ?? null ),
					'plan_id'               => $this->uuid( $item['plan_id'] ?? null ),
					'membership_start_date' => $this->membership_date( $item['membership_start_date'] ?? null ),
					'membership_end_date'   => null === $item['membership_end_date'] ? null : $this->membership_date( $item['membership_end_date'] ),
				);
				foreach ( array(
					'plan_name'           => 255,
					'subscription_status' => 100,
				) as $field => $limit ) {
					if ( array_key_exists( $field, $item ) && null !== $item[ $field ] ) {
						$result[ $field ] = $this->text( $item[ $field ], $limit );
					}
				}
				return $result;
			},
			false
		);
	}

	/**
	 * Purchase restrictions are advisory. Only the payment API can resolve holds and renewal retries.
	 *
	 * @return array{one_time: list<string>, recurring: list<string>}
	 */
	public function plan_restrictions( CustomerContext $customer ): array {
		$one_time  = array();
		$recurring = array();
		$offset    = 0;
		$now       = new DateTimeImmutable();
		do {
			$page = $this->page(
				$this->client->account_memberships( $customer->token(), $offset, 100 ),
				$offset,
				function ( array $row ) use ( $customer ): array {
					if ( ! array_key_exists( 'membership_end_date', $row ) || ( isset( $row['user_id'] ) && ( ! is_scalar( $row['user_id'] ) || (string) $row['user_id'] !== $customer->user_id() ) ) ) {
						$this->invalid();
					}
					return array(
						'plan'         => $this->uuid( $row['plan_id'] ?? null ),
						'end'          => null === $row['membership_end_date'] ? null : new DateTimeImmutable( $this->membership_date( $row['membership_end_date'] ) ),
						'token_grant'  => isset( $row['access_token_id'] ),
						'subscription' => in_array( $row['subscription_status'] ?? null, array( 'ACTIVE', 'PAUSED' ), true ),
					);
				},
				false,
				100
			);
			foreach ( $page['items'] as $row ) {
				if ( $row['token_grant'] || ( null !== $row['end'] && $row['end'] <= $now ) ) {
					continue;
				}
				$one_time[ $row['plan'] ] = true;
				if ( $row['subscription'] ) {
					$recurring[ $row['plan'] ] = true;
				}
			}
			$offset += count( $page['items'] );
			if ( $offset < $page['total'] && ( 100 !== count( $page['items'] ) || $offset >= 500 ) ) {
				$this->invalid();
			}
		} while ( $offset < $page['total'] );

		return array(
			'one_time'  => array_keys( $one_time ),
			'recurring' => array_keys( $recurring ),
		);
	}

	/**
	 * @return array{balance: string, currency: string}
	 */
	public function balance( CustomerContext $customer ): array {
		$data = $this->client->account_balance( $customer->token() )->data();
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			$this->invalid();
		}
		return array(
			'balance'  => $this->decimal( $data['balance'] ?? null, true ),
			'currency' => $this->currency( $data['currency'] ?? null ),
		);
	}

	/** @return array<string, mixed> */
	public function transactions( CustomerContext $customer, int $offset = 0 ): array {
		$this->offset( $offset );
		$seen = array();
		return $this->page(
			$this->client->account_transactions( $customer->token(), $offset ),
			$offset,
			function ( array $item ) use ( $customer, &$seen ): array {
				$id = $this->uuid( $item['balance_txn_id'] ?? null );
				if ( isset( $seen[ $id ] ) || ( $item['user_id'] ?? null ) !== $customer->user_id() ) {
					$this->invalid();
				}
				$seen[ $id ] = true;
				return array(
					'kind'       => $this->text( $item['kind'] ?? null, 100 ),
					'amount'     => $this->decimal( $item['amount'] ?? null, true ),
					'created_at' => $this->date( $item['created_at'] ?? null ),
				);
			},
			false
		);
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $project Display projection.
	 * @return array<string, mixed>
	 */
	private function page( ApiResponse $response, int $offset, callable $project, bool $require_paging_echo = true, int $limit = 10 ): array {
		$payload = $response->payload();
		$data    = $response->data();
		$total   = $payload['total'] ?? null;
		if ( ! is_array( $data ) || ! array_is_list( $data ) || count( $data ) > $limit || ! is_int( $total ) || $total < 0 || $total > 9007199254740991 ) {
			$this->invalid();
		}
		if ( ( $require_paging_echo || array_key_exists( 'limit', $payload ) || array_key_exists( 'offset', $payload ) )
			&& ( ( $payload['limit'] ?? null ) !== $limit || ( $payload['offset'] ?? null ) !== $offset ) ) {
			$this->invalid();
		}
		if ( count( $data ) > 0 && $total < $offset + count( $data ) ) {
			$this->invalid();
		}
		$items = array();
		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || array_is_list( $item ) ) {
				$this->invalid();
			}
			$items[] = $project( $item );
		}
		return array(
			'items'  => $items,
			'total'  => $total,
			'limit'  => $limit,
			'offset' => $offset,
		);
	}

	private function offset( int $offset ): void {
		if ( $offset < 0 || $offset > 1000000 ) {
			throw new CheckoutException( 'The account page is invalid.', 'INVALID_ACCOUNT_OFFSET', 422 );
		}
	}

	private function text( mixed $value, int $limit ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > $limit * 4 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
			$this->invalid();
		}
		$length = preg_match_all( '/./us', $value );
		if ( false === $length || $length > $limit ) {
			$this->invalid();
		}
		return $value;
	}

	private function uuid( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ) ) {
			$this->invalid();
		}
		return strtolower( $value );
	}

	private function currency( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[A-Z0-9]{3,9}$/', $value ) ) {
			$this->invalid();
		}
		return $value;
	}

	private function decimal( mixed $value, bool $signed ): string {
		$pattern = $signed ? '/^-?[0-9]+(?:\.[0-9]{1,18})?$/' : '/^[0-9]+(?:\.[0-9]{1,18})?$/';
		if ( ! is_string( $value ) || strlen( $value ) > 128 || 1 !== preg_match( $pattern, $value ) ) {
			$this->invalid();
		}
		return $value;
	}

	private function membership_date( mixed $value ): string {
		if ( is_int( $value ) && $value >= 0 && $value <= 253402300799999 ) {
			return gmdate( 'Y-m-d\TH:i:s', intdiv( $value, 1000 ) ) . sprintf( '.%03dZ', $value % 1000 );
		}
		return $this->date( $value );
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
		throw new CheckoutException( 'Account information could not be verified.', 'INVALID_ACCOUNT_RESPONSE', 502 );
	}
}
