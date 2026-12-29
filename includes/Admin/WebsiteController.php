<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\LoginReadiness;
use BotSubscription\Checkout\Auth\OriginReadiness;
use BotSubscription\Checkout\Auth\WebsiteProof;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebsiteController {
	public const ACTION = 'botsubscription_checkout_website';
	private const LOCK  = 'botsubscription_checkout_origin_lock';

	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly Client $client,
		private readonly WebsiteProof $proof,
		private readonly OriginReadiness $readiness
	) {
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION . '_forget', array( $this, 'forget' ) );
	}

	public function forget(): void {
		$record = get_option( WebsiteProof::OPTION );
		if ( ! current_user_can( PluginConfiguration::ADMIN_CAPABILITY ) || $this->options->has_api_key() || ! isset( $record['pending_id'] ) ) {
			wp_die( esc_html__( 'Disconnect checkout before removing the website proof.', 'botsubscription' ) );
		}
		check_admin_referer( self::ACTION . '_forget_' . $record['pending_id'] );
		if ( isset( $_POST['confirm_forget'] ) && '1' === $_POST['confirm_forget'] ) {
			WebsiteProof::clear();
		}
		wp_safe_redirect( AdminPage::url( 'website' ) );
		exit;
	}

	public function handle(): void {
		if ( ! current_user_can( PluginConfiguration::ADMIN_CAPABILITY ) || ! is_ssl() || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::ACTION, '_wpnonce' );
		// Printable punctuation is part of the credential. Reject invalid bytes without rewriting the key.
		$input        = array();
		$input['key'] = filter_var( wp_unslash( $_POST['key'] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[ \t\r\n]*[!-~]{0,512}[ \t\r\n]*$/D' ) ) );
		foreach ( array( 'step', 'operation', 'project', 'confirm_replace', 'replace_host' ) as $field ) {
			$value           = filter_var( wp_unslash( $_POST[ $field ] ?? '' ), FILTER_SANITIZE_FULL_SPECIAL_CHARS );
			$pattern         = 'project' === $field ? '/^[ \t\r\n]*[a-z0-9-]{0,36}[ \t\r\n]*$/iD' : '/^[a-z0-9._-]{0,512}$/iD';
			$input[ $field ] = is_string( $value ) && preg_match( $pattern, $value ) ? $value : false;
		}
		if ( in_array( false, $input, true ) ) {
			wp_send_json_success( $this->failure( __( 'Check the website verification fields for invalid characters.', 'botsubscription' ) ) );
		}
		wp_send_json_success(
			$this->run(
				$input['step'],
				$input['operation'],
				$input['project'],
				$input['key'],
				'1' === $input['confirm_replace'],
				$input['replace_host']
			)
		);
	}

	/** @return array<string,mixed> */
	public function run( string $step, string $operation, string $project, string $key, bool $confirm_replace = false, string $replace_host = '' ): array {
		$saved        = $this->options->has_api_key();
		$project      = $saved ? $this->options->project_id() : strtolower( trim( $project, " \t\r\n" ) );
		$key          = $saved ? null : trim( $key, " \t\r\n" );
		$host         = WebsiteProof::hostname( home_url( '/' ) );
		$url          = ( new LoginReadiness( $this->options ) )->return_url();
		$replace_host = strtolower( $replace_host );
		if ( ! wp_is_uuid( $project ) || ( null !== $key && ! preg_match( '/^[!-~]{20,512}$/D', $key ) ) ) {
			return $this->failure( __( 'Enter a valid project ID and verification key.', 'botsubscription' ) );
		}
		if ( '' === $host || ( '' !== $url && WebsiteProof::hostname( $url ) !== $host ) || ! $this->protector->is_available() ) {
			return $this->failure( __( 'Check the HTTPS site address, checkout page and credential encryption before continuing.', 'botsubscription' ) );
		}
		$write = 'status' !== $step;
		if ( $write && ( ! in_array( $step, array( 'propose', 'replace', 'verify' ), true ) || ! wp_is_uuid( $operation ) ) ) {
			return $this->failure( __( 'Check the website status first.', 'botsubscription' ) );
		}
		if ( 'replace' === $step && ( ! $confirm_replace || '' === $replace_host || WebsiteProof::hostname( 'https://' . $replace_host ) !== $replace_host ) ) {
			return $this->failure( __( 'Confirm that you want to replace the current project domain before continuing.', 'botsubscription' ) );
		}
		if ( $write && ! $this->lock() ) {
			return $this->failure( __( 'A verification request is already in progress. Checking again shortly.', 'botsubscription' ), true );
		}

		try {
			$status = $this->readiness->read( $project, $key, $host );
			$view   = $this->view( $status, $host, $project );
			if ( ! $write || ( $view['next'] ?? '' ) !== $step || ( 'replace' === $step && ( $view['replace_host'] ?? '' ) !== $replace_host ) ) {
				return $view;
			}
			if ( 'propose' === $step || 'replace' === $step ) {
				$data = $this->client->propose_origin( $project, $key, $host, $operation, 'replace' === $step )->data();
				try {
					$this->proof->store( $project, $host, is_array( $data ) ? $data : array() );
				} catch ( RuntimeException ) {
					return $this->failure( __( 'The request was sent but the proof could not be saved. Reject the request and check status before starting over.', 'botsubscription' ) );
				}
			} else {
				$this->client->verify_origin( $project, $key, $status['pending']['pending_id'], $operation );
			}
			return array(
				'message' => 'verify' === $step
					? __( 'Proof submitted. Checking login and payment returns…', 'botsubscription' )
					: ( 'replace' === $step
						? __( 'Replacement requested. Approve in Telegram, Discord or the email we sent. The current domain stays active until activation.', 'botsubscription' )
						: __( 'Approve in Telegram, Discord or the email we sent. We’ll check for your confirmation automatically.', 'botsubscription' ) ),
				'poll'    => true,
			);
		} catch ( ApiException $exception ) {
			$reason = $exception->diagnostic_code();
			if ( 'OWNER_UNREACHABLE' === $reason ) {
				return $this->failure( __( 'The owner could not be reached. Check the bot and billing email, then check status again.', 'botsubscription' ), false, null, $exception );
			}
			if ( in_array( 'HOSTNAME_REPLACEMENT_REQUIRES_CONFIRMATION', array( $reason, $exception->error_code() ), true ) ) {
				$current_host = $exception->current_hostname();
				if ( 'propose' === $step ) {
					if ( '' !== $current_host && $current_host !== $host ) {
						return $this->replacement_prompt( $current_host, $host );
					}
					return $this->failure( __( 'This project already uses a different portal domain. Check status to review it before replacing.', 'botsubscription' ), false, null, $exception );
				}
				if ( '' !== $current_host ) {
					/* translators: %s: current project hostname. */
					return $this->failure( sprintf( __( 'This key cannot replace %s. Use an unrestricted project key with settings permission, or replace the domain in the BotSubscription dashboard.', 'botsubscription' ), $current_host ), false, null, $exception );
				}
				return $this->failure( __( 'This key cannot replace the current project domain. Use an unrestricted project key with settings permission, or replace the domain in the BotSubscription dashboard.', 'botsubscription' ), false, null, $exception );
			}
			if ( in_array( $exception->http_status(), array( 401, 403 ), true ) ) {
				return $this->failure( __( 'Check the project ID and key. Website verification requires oauth:redirect-origin or an unrestricted key.', 'botsubscription' ), false, null, $exception );
			}
			if ( 429 === $exception->http_status() ) {
				return $this->failure( __( 'Too many verification requests. Wait before trying again.', 'botsubscription' ), true, $exception->retry_after_seconds() ?? 60, $exception );
			}
			if ( 'verify' === $step && ( 404 === $exception->http_status() || in_array( $reason, array( 'NOT_CONFIRMED', 'EXPIRED', 'SUPERSEDED', 'AUTHORITY_CHANGED', 'OWNER_CHANGED' ), true ) ) ) {
				return $this->failure( __( 'The approval status changed. Checking for an update…', 'botsubscription' ), true, null, $exception );
			}
			if ( 'verify' === $step && 409 === $exception->http_status() ) {
				return $this->failure( __( 'The website proof failed. Check HTTPS, routing and cache exclusions for the verification URL, then check status to retry.', 'botsubscription' ), false, null, $exception );
			}
			if ( 409 === $exception->http_status() ) {
				return $this->failure( __( 'The project domain status changed or conflicts with another project. Checking its status again…', 'botsubscription' ), true, null, $exception );
			}
			if ( in_array( $step, array( 'propose', 'replace' ), true ) && in_array( $exception->http_status(), array( 400, 422 ), true ) ) {
				return $this->failure( __( 'This website address could not be submitted for verification. Check the site domain and try again.', 'botsubscription' ), false, null, $exception );
			}
			if ( in_array( $step, array( 'propose', 'replace' ), true ) && 500 === $exception->http_status() ) {
				return $this->failure( __( 'BotSubscription could not deliver the approval request and rolled it back. Check status before trying again.', 'botsubscription' ), false, null, $exception );
			}
			return $this->failure( __( 'Could not confirm website status. We’ll check again without sending another approval request.', 'botsubscription' ), true, $exception->retry_after_seconds(), $exception );
		} catch ( RuntimeException ) {
			return $this->failure( __( 'Website status is unavailable. Checking again shortly.', 'botsubscription' ), true );
		} finally {
			if ( $write ) {
				delete_option( self::LOCK );
			}
		}
	}

	private function lock(): bool {
		$until = (int) get_option( self::LOCK, 0 );
		if ( $until && $until < time() ) {
			delete_option( self::LOCK );
		}
		return add_option( self::LOCK, time() + 90, '', false );
	}

	/** @return array<string,mixed> */
	private function failure( string $message, bool $poll = false, ?int $retry = null, ?ApiException $exception = null ): array {
		$result = array(
			'message' => $message,
			'error'   => true,
			'poll'    => $poll,
			'retry'   => $retry,
		);
		if ( null !== $exception ) {
			$code = '' !== $exception->diagnostic_code() ? $exception->diagnostic_code() : $exception->error_code();
			if ( '' !== $exception->request_id() ) {
				$result['reference'] = $exception->request_id();
			}
			if ( '' !== $code ) {
				$result['code'] = $code;
			}
			if ( $exception->http_status() > 0 ) {
				$result['status'] = $exception->http_status();
			}
		}
		return $result;
	}

	/** @return array<string,mixed> */
	private function replacement_prompt( string $current_host, string $host ): array {
		return array(
			'login'        => false,
			'payment'      => false,
			'next'         => 'replace',
			'operation'    => wp_generate_uuid4(),
			'replace_host' => $current_host,
			'message'      => sprintf(
				/* translators: 1: current project hostname, 2: this WordPress website hostname. */
				__( 'This project already uses %1$s. Replacing it with %2$s moves customer login and payment returns to this site. Owner approval is still required.', 'botsubscription' ),
				$current_host,
				$host
			),
		);
	}

	/**
	 * @param array<string,mixed> $status Validated project status.
	 * @return array<string,mixed>
	 */
	private function view( array $status, string $host, string $project ): array {
		$view   = array(
			'login'   => $status['login'],
			'payment' => $status['payment'],
		);
		$record = get_option( WebsiteProof::OPTION );
		if ( $project === $this->options->project_id() ) {
			OriginReadiness::record( $this->options, $status['login'] && $status['payment'] );
		}
		if ( $status['login'] && $status['payment'] ) {
			if ( is_array( $record ) && ( $record['project'] ?? null ) === $project && ( $record['hostname'] ?? null ) !== $host ) {
				return $this->failure( __( 'A local website proof for an earlier domain is blocking checkout. Disconnect any saved credentials, choose Remove local website proof, then reconnect on this domain.', 'botsubscription' ) );
			}
			delete_transient( 'botsubscription_checkout_login_rejection' );
			$view['message'] = __( 'Your website is ready for customer login and payment returns.', 'botsubscription' );
			return $view;
		}

		$ours = WebsiteProof::matches( $project, $host );
		if ( $record && ! $ours ) {
			return $this->failure( __( 'WordPress is already serving a proof for another site or project. Check your connection before proceeding.', 'botsubscription' ) );
		}

		$reasons = $status['reasons'];
		if ( null !== $status['pending'] ) {
			$view['poll'] = true;
			$pending      = $status['pending'];
			if ( null !== $pending['expires_at'] && strtotime( $pending['expires_at'] ) <= time() ) {
				return $this->failure( __( 'The approval request expired. Check again after the project clears it.', 'botsubscription' ), true );
			}
			if ( ! $ours || $pending['hostname'] !== $host || ( $record['pending_id'] ?? null ) !== $pending['pending_id'] ) {
				return $this->failure( __( 'An approval request is pending without a matching proof on this site. Ask the owner to check the request before continuing.', 'botsubscription' ), true );
			}
			if ( $pending['confirmed'] && ! in_array( 'PENDING_CONFIRMATION', $reasons, true ) ) {
				$view['next']      = 'verify';
				$view['operation'] = wp_generate_uuid4();
				$view['message']   = __( 'Owner approval received. Make sure the verification URL reaches WordPress without redirects or caching, then retry the proof.', 'botsubscription' );
			} elseif ( '' !== $status['host'] && $status['host'] !== $host ) {
				/* translators: 1: current project hostname, 2: this WordPress website hostname. */
				$view['message'] = sprintf( __( 'The owner needs to approve replacing %1$s with %2$s in Telegram, Discord or the email we sent. %1$s stays active until activation.', 'botsubscription' ), $status['host'], $host );
			} else {
				$view['message'] = __( 'The owner needs to approve in Telegram, Discord or the email we sent.', 'botsubscription' );
			}
			return $view;
		}

		if ( '' !== $status['host'] && $status['host'] !== $host ) {
			return $this->replacement_prompt( $status['host'], $host );
		}

		$messages        = array(
			'NO_HOSTNAME'                => __( 'Request approval to connect this website to your project.', 'botsubscription' ),
			'PENDING_CONFIRMATION'       => __( 'The owner needs to approve in Telegram, Discord or the email we sent.', 'botsubscription' ),
			'NOT_VERIFIED'               => __( 'Website ownership has not been verified yet.', 'botsubscription' ),
			'VERIFICATION_EXPIRED'       => __( 'Verification expired. Request a new approval.', 'botsubscription' ),
			'OWNER_CHANGED'              => __( 'The project owner changed. The new owner must approve this website.', 'botsubscription' ),
			'PROJECTION_PENDING'         => __( 'Your website is being activated. We’ll check again shortly.', 'botsubscription' ),
			'PAYMENT_RETURN_NOT_ALLOWED' => __( 'Payment returns are not yet allowed for this domain.', 'botsubscription' ),
		);
		$view['message'] = implode( ' ', array_intersect_key( $messages, array_flip( $reasons ) ) );
		if ( '' === $view['message'] ) {
			return $this->failure( __( 'The project did not confirm readiness. Check the status again later.', 'botsubscription' ) );
		}
		if ( in_array( 'PROJECTION_PENDING', $reasons, true ) ) {
			$view['poll'] = true;
		} elseif ( array_intersect( $reasons, array( 'NO_HOSTNAME', 'NOT_VERIFIED', 'VERIFICATION_EXPIRED', 'OWNER_CHANGED' ) ) ) {
			$view['next']      = 'propose';
			$view['operation'] = wp_generate_uuid4();
		} else {
			$view['poll'] = true;
		}
		return $view;
	}
}
