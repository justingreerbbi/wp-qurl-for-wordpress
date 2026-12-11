<?php
/**
 * LayerV webhook receiver.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies, logs, and applies LayerV webhook events.
 *
 * Webhooks keep the local qURL records and the access log current. They do
 * not grant access: a protected page opens only for requests LayerV forwards
 * with the resource's origin header (see Origin).
 *
 * The primary receiver is a front-end query URL so "Disable REST API"
 * and similar plugins cannot block LayerV deliveries.
 */
class Webhook {

	/**
	 * Query argument on the public webhook URL.
	 */
	const QUERY_ARG = 'wp_qurl_hook';

	/**
	 * Seconds a delivery's QURL-Timestamp may differ from this server's clock.
	 */
	const TIMESTAMP_TOLERANCE = 300;

	/**
	 * Option holding the last accepted delivery.
	 */
	const LAST_RECEIVED_OPTION = 'wp_qurl_webhook_last_received';

	/**
	 * Option holding the last rejected delivery.
	 */
	const LAST_REJECTED_OPTION = 'wp_qurl_webhook_last_rejected';

	/**
	 * Singleton.
	 *
	 * @var Webhook|null
	 */
	private static $instance;

	/**
	 * Get the singleton.
	 *
	 * @return Webhook
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register WordPress hooks.
	 */
	public function init() {
		add_action( 'init', array( $this, 'maybe_handle_front_webhook' ), 0 );
		add_action( 'admin_post_nopriv_wp_qurl_hook', array( $this, 'handle_admin_post' ) );
		add_action( 'admin_post_wp_qurl_hook', array( $this, 'handle_admin_post' ) );
		add_filter( 'rest_authentication_errors', array( $this, 'allow_rest_webhook' ), 21 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Accept signed POSTs on ?wp_qurl_hook={token} without using REST.
	 */
	public function maybe_handle_front_webhook() {
		if ( empty( $_GET[ self::QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$token    = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$expected = Settings::get( 'webhook_token', '' );
		if ( ! $expected || ! hash_equals( $expected, $token ) ) {
			status_header( 403 );
			nocache_headers();
			wp_send_json( array( 'error' => 'forbidden' ), 403 );
		}

		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		if ( 'GET' === $method || 'HEAD' === $method ) {
			nocache_headers();
			wp_send_json(
				array(
					'ok'       => true,
					'receiver' => 'wp-qurl',
				),
				200
			);
		}

		if ( 'POST' !== $method ) {
			status_header( 405 );
			nocache_headers();
			wp_send_json( array( 'error' => 'method_not_allowed' ), 405 );
		}

		$this->respond_from_result(
			$this->process_body(
				(string) file_get_contents( 'php://input' ),
				array(
					'signature'    => $this->request_header( 'QURL-Signature' ),
					'signature_v2' => $this->request_header( 'QURL-Signature-V2' ),
					'timestamp'    => $this->request_header( 'QURL-Timestamp' ),
					'event'        => $this->request_header( 'QURL-Event' ),
					'delivery'     => $this->request_header( 'QURL-Delivery' ),
				)
			)
		);
	}

	/**
	 * Alternate receiver at admin-post.php?action=wp_qurl_hook.
	 */
	public function handle_admin_post() {
		$token    = sanitize_text_field( wp_unslash( $_GET['token'] ?? ( $_POST['token'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$expected = Settings::get( 'webhook_token', '' );
		if ( ! $expected || ! hash_equals( $expected, $token ) ) {
			status_header( 403 );
			nocache_headers();
			wp_send_json( array( 'error' => 'forbidden' ), 403 );
		}

		$this->respond_from_result(
			$this->process_body(
				(string) file_get_contents( 'php://input' ),
				array(
					'signature'    => $this->request_header( 'QURL-Signature' ),
					'signature_v2' => $this->request_header( 'QURL-Signature-V2' ),
					'timestamp'    => $this->request_header( 'QURL-Timestamp' ),
					'event'        => $this->request_header( 'QURL-Event' ),
					'delivery'     => $this->request_header( 'QURL-Delivery' ),
				)
			)
		);
	}

	/**
	 * Let the REST webhook through when Disable REST API blocks guests.
	 *
	 * @param mixed $access Current REST auth result.
	 * @return mixed
	 */
	public function allow_rest_webhook( $access ) {
		if ( ! $this->is_rest_webhook_request() ) {
			return $access;
		}

		return true;
	}

	/**
	 * Register the secret webhook route (kept as a fallback).
	 */
	public function register_routes() {
		$token = Settings::get( 'webhook_token', '' );
		if ( ! $token ) {
			return;
		}

		register_rest_route(
			Public_Rest::REST_NAMESPACE,
			'/webhook/' . preg_quote( $token, '/' ),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * REST adapter for one signed LayerV event.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_webhook( $request ) {
		$result = $this->process_body(
			$request->get_body(),
			array(
				'signature'    => (string) $request->get_header( 'QURL-Signature' ),
				'signature_v2' => (string) $request->get_header( 'QURL-Signature-V2' ),
				'timestamp'    => (string) $request->get_header( 'QURL-Timestamp' ),
				'event'        => (string) $request->get_header( 'QURL-Event' ),
				'delivery'     => (string) $request->get_header( 'QURL-Delivery' ),
			)
		);

		if ( ! empty( $result['error'] ) ) {
			return new \WP_Error( $result['error'], $result['message'], array( 'status' => (int) $result['status'] ) );
		}

		return new \WP_REST_Response( $result['body'], (int) $result['status'] );
	}

	/**
	 * Process a raw signed webhook body.
	 *
	 * @param string $body    Raw JSON body.
	 * @param array  $headers Delivery headers: signature, signature_v2, timestamp, event, delivery.
	 * @return array{status:int,body?:array,error?:string,message?:string}
	 */
	private function process_body( $body, array $headers ) {
		$secret = Settings::get_webhook_secret();
		$body   = (string) $body;

		$rejection = $secret ? $this->verify_signature( $body, $headers, $secret ) : 'no_secret';
		if ( '' !== $rejection ) {
			self::record_delivery( 'rejected', $rejection, $headers );
			return array(
				'status'  => 401,
				'error'   => 'invalid_signature',
				'message' => __( 'Invalid webhook signature.', 'wp-qurl' ),
			);
		}

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || empty( $payload['id'] ) || empty( $payload['type'] ) ) {
			return array(
				'status'  => 400,
				'error'   => 'invalid_payload',
				'message' => __( 'Invalid webhook payload.', 'wp-qurl' ),
			);
		}

		$event_id   = sanitize_text_field( $payload['id'] );
		$event_type = sanitize_text_field( $payload['type'] );
		$header     = sanitize_text_field( $headers['event'] ?? '' );
		$delivery   = sanitize_text_field( $headers['delivery'] ?? '' );

		if ( ! $header ) {
			$header = $event_type;
		}
		if ( ! $delivery ) {
			$delivery = $event_id;
		}

		if ( $header !== $event_type ) {
			return array(
				'status'  => 400,
				'error'   => 'invalid_headers',
				'message' => __( 'Invalid webhook headers.', 'wp-qurl' ),
			);
		}

		// Delivery is at least once: an event already stored is acknowledged and skipped.
		if ( Database::event_exists( $event_id ) ) {
			return array(
				'status' => 200,
				'body'   => array(
					'received'  => true,
					'duplicate' => true,
				),
			);
		}

		$data        = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$resource_id = sanitize_text_field( $data['resource_id'] ?? '' );
		$crid        = sanitize_text_field( $data['crid'] ?? '' );
		// qurl.updated and individual revokes name the link in `qurl_display_id`.
		$qurl_id = sanitize_text_field( $data['qurl_id'] ?? ( $data['qurl_display_id'] ?? '' ) );

		// Some events carry only the public key. Store the CRID too when this
		// site knows it, so the event shows on the resource's access log.
		if ( '' === $crid ) {
			$crid = Database::crid_for_event( $resource_id, $qurl_id );
		}

		$this->apply_event( $event_type, $crid ? $crid : $resource_id, $qurl_id, $data );

		$logged = Database::insert_access_log(
			array(
				'event_id'    => $event_id,
				'resource_id' => $resource_id,
				'crid'        => $crid,
				'qurl_id'     => $qurl_id,
				'event_type'  => $event_type,
				'src_ip'      => $data['src_ip'] ?? '',
				'user_agent'  => $data['user_agent'] ?? '',
				'session_id'  => $data['session_id'] ?? '',
				'delivery_id' => $delivery,
				'payload'     => Settings::get( 'enable_webhook_logging', true ) ? $payload : null,
			)
		);

		if ( ! $logged ) {
			return array(
				'status'  => 500,
				'error'   => 'webhook_log_failed',
				'message' => __( 'Webhook event could not be stored.', 'wp-qurl' ),
			);
		}

		self::record_delivery( 'received', $event_type, $headers );

		do_action( 'wp_qurl_webhook_received', $event_type, $payload );

		return array(
			'status' => 200,
			'body'   => array(
				'received'  => true,
				'duplicate' => false,
			),
		);
	}

	/**
	 * Bring local qURL records in step with a LayerV event.
	 *
	 * @param string $event_type  Event type.
	 * @param string $resource_id CRID, or the resource public key when no CRID was sent.
	 * @param string $qurl_id     qURL ID, when the event is about one qURL.
	 * @param array  $data        Event data.
	 */
	private function apply_event( $event_type, $resource_id, $qurl_id, array $data ) {
		switch ( $event_type ) {
			case 'qurl.accessed':
				// `consumed` reports that this access used up a one-time qURL.
				if ( $qurl_id && ! empty( $data['consumed'] ) ) {
					Database::mark_qurls( '', $qurl_id, 'consumed' );
				}
				break;

			case 'qurl.token_exhausted':
				if ( $qurl_id ) {
					Database::mark_qurls( '', $qurl_id, 'consumed' );
				}
				break;

			case 'qurl.expired':
				if ( $qurl_id ) {
					Database::mark_qurls( '', $qurl_id, 'expired' );
				}
				break;

			case 'qurl.revoked':
				// With a qURL ID one link was revoked; without, the whole resource.
				if ( $qurl_id ) {
					Database::mark_qurls( '', $qurl_id, 'revoked' );
				} elseif ( $resource_id ) {
					$this->forget_revoked_resource( $resource_id );
				}
				break;

			case 'resource.closed':
				if ( $resource_id ) {
					$this->forget_revoked_resource( $resource_id );
				}
				break;
		}
	}

	/**
	 * Mark a resource's qURLs revoked and detach pages registered as it.
	 *
	 * @param string $resource_id CRID or resource public key.
	 */
	private function forget_revoked_resource( $resource_id ) {
		Database::mark_qurls( $resource_id, '', 'revoked' );

		$crid = Database::path_id( $resource_id );
		foreach ( array_unique( array( $resource_id, $crid ) ) as $id ) {
			foreach ( Page_Meta::page_ids_for_crid( $id ) as $page_id ) {
				Page_Meta::forget_resource( $page_id );
				Origin::clear( $page_id );
			}
		}
	}

	/**
	 * Send JSON for a processed webhook result and exit.
	 *
	 * @param array $result Processor result.
	 */
	private function respond_from_result( array $result ) {
		nocache_headers();
		status_header( (int) $result['status'] );

		if ( ! empty( $result['error'] ) ) {
			wp_send_json(
				array(
					'error'   => $result['error'],
					'message' => $result['message'] ?? '',
				),
				(int) $result['status']
			);
		}

		wp_send_json( $result['body'], (int) $result['status'] );
	}

	/**
	 * Whether the current REST request is this plugin's webhook.
	 *
	 * @return bool
	 */
	private function is_rest_webhook_request() {
		$token = Settings::get( 'webhook_token', '' );
		if ( ! $token ) {
			return false;
		}

		$route = '';
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$route = (string) $GLOBALS['wp']->query_vars['rest_route'];
		} elseif ( ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$route = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
		}

		$route    = untrailingslashit( strtolower( $route ) );
		$expected = '/wp-qurl/v1/webhook/' . strtolower( $token );

		return '' !== $route && ( hash_equals( $expected, $route ) || str_ends_with( $route, $expected ) );
	}

	/**
	 * Read a request header from REST or raw PHP.
	 *
	 * @param string $name Header name.
	 * @return string
	 */
	private function request_header( $name ) {
		$suffix = strtoupper( str_replace( '-', '_', $name ) );
		foreach ( array( 'HTTP_' . $suffix, 'REDIRECT_HTTP_' . $suffix ) as $server_key ) {
			if ( ! empty( $_SERVER[ $server_key ] ) ) {
				return sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) );
			}
		}

		foreach ( array( 'getallheaders', 'apache_request_headers' ) as $reader ) {
			if ( ! function_exists( $reader ) ) {
				continue;
			}
			$headers = $reader();
			if ( ! is_array( $headers ) ) {
				continue;
			}
			foreach ( $headers as $key => $value ) {
				if ( 0 === strcasecmp( (string) $key, $name ) ) {
					return sanitize_text_field( (string) $value );
				}
			}
		}

		return '';
	}

	/**
	 * Remember the last accepted and the last rejected delivery, so the
	 * Webhooks screen can show whether events are getting through.
	 *
	 * @param string $outcome received|rejected.
	 * @param string $detail  Event type, or the rejection reason.
	 * @param array  $headers Delivery headers.
	 */
	private static function record_delivery( $outcome, $detail, array $headers ) {
		$timestamp = trim( (string) ( $headers['timestamp'] ?? '' ) );

		update_option(
			'received' === $outcome ? self::LAST_RECEIVED_OPTION : self::LAST_REJECTED_OPTION,
			array(
				'time'        => time(),
				'detail'      => sanitize_text_field( (string) $detail ),
				'event'       => sanitize_text_field( (string) ( $headers['event'] ?? '' ) ),
				'clock_skew'  => preg_match( '/^[1-9][0-9]{0,15}$/', $timestamp ) ? time() - (int) $timestamp : null,
				'has_v2'      => '' !== trim( (string) ( $headers['signature_v2'] ?? '' ) ),
				'has_v1'      => '' !== trim( (string) ( $headers['signature'] ?? '' ) ),
			),
			false
		);
	}

	/**
	 * Human explanation of a rejection reason.
	 *
	 * @param string $reason Reason code from verify_signature().
	 * @return string
	 */
	public static function rejection_message( $reason ) {
		$messages = array(
			'no_secret'          => __( 'No signing secret is saved on this site. Regenerate the signing secret.', 'wp-qurl' ),
			'missing_v2'         => __( 'The delivery had no QURL-Signature-V2 or QURL-Timestamp header. A proxy or the web server may be removing QURL-* headers.', 'wp-qurl' ),
			'malformed_v2'       => __( 'The QURL-Signature-V2 or QURL-Timestamp header was not in the documented format.', 'wp-qurl' ),
			'signature_mismatch' => __( 'The signature did not match. The signing secret on this site differs from LayerV’s: regenerate the signing secret.', 'wp-qurl' ),
			'stale_timestamp'    => __( 'The delivery timestamp was more than 5 minutes from this server’s clock. Check the server time.', 'wp-qurl' ),
		);

		return $messages[ $reason ] ?? $reason;
	}

	/**
	 * Verify a delivery's signature.
	 *
	 * LayerV sends two signatures on every delivery:
	 * - `QURL-Signature-V2`: lowercase hex HMAC-SHA256 of `v2.` + the
	 *   `QURL-Timestamp` header + `.` + the raw body. The timestamp must be
	 *   within 300 seconds of this server's clock, which stops replays.
	 * - `QURL-Signature`: hex HMAC-SHA256 of the raw body alone.
	 *
	 * V2 is required. A delivery that carries V2 headers is never accepted on
	 * the body-only signature after its V2 check fails.
	 *
	 * @param string $body    Raw body.
	 * @param array  $headers Delivery headers.
	 * @param string $secret  Webhook signing secret.
	 * @return string Empty string when valid, otherwise the rejection reason.
	 */
	private function verify_signature( $body, array $headers, $secret ) {
		$signature_v2 = strtolower( trim( (string) ( $headers['signature_v2'] ?? '' ) ) );
		$timestamp    = trim( (string) ( $headers['timestamp'] ?? '' ) );

		if ( '' !== $signature_v2 || '' !== $timestamp ) {
			if ( ! preg_match( '/^[0-9a-f]{64}$/', $signature_v2 ) || ! preg_match( '/^[1-9][0-9]{0,15}$/', $timestamp ) ) {
				return 'malformed_v2';
			}

			$expected = hash_hmac( 'sha256', 'v2.' . $timestamp . '.' . $body, $secret );
			if ( ! hash_equals( $expected, $signature_v2 ) ) {
				return 'signature_mismatch';
			}

			return abs( time() - (int) $timestamp ) <= self::TIMESTAMP_TOLERANCE ? '' : 'stale_timestamp';
		}

		/**
		 * Filter whether deliveries must carry the V2 signature and timestamp.
		 *
		 * Return false only for a sender that cannot send `QURL-Signature-V2`.
		 *
		 * @param bool $required Whether V2 is required. Default true.
		 */
		if ( apply_filters( 'wp_qurl_require_webhook_signature_v2', true ) ) {
			return 'missing_v2';
		}

		$signature = (string) ( $headers['signature'] ?? '' );
		if ( str_starts_with( $signature, 'sha256=' ) ) {
			$signature = substr( $signature, 7 );
		}

		$valid = (bool) preg_match( '/^[a-f0-9]{64}$/i', $signature )
			&& hash_equals( hash_hmac( 'sha256', $body, $secret ), strtolower( $signature ) );

		return $valid ? '' : 'signature_mismatch';
	}
}
