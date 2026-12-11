<?php
/**
 * LayerV qURL API HTTP client.
 *
 * Wraps the qURL Service API (https://layerv.ai/docs/). New integrations use
 * the Resources operations: a resource is registered once and identified by
 * its CRID, and each qURL is an access link created for that resource.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * HTTP client for LayerV API requests.
 */
class Api_Client {

	/**
	 * Largest page size the list operations accept.
	 */
	const MAX_PAGE_SIZE = 100;

	/**
	 * Test API connectivity with stored credentials.
	 *
	 * @return array{success: bool, message: string, data?: array}
	 */
	public function test_connection() {
		$response = $this->get_quota();

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Your API key works.', 'wp-qurl' ),
			'data'    => $response,
		);
	}

	/**
	 * Register a resource (POST /v1/resources).
	 *
	 * URL resources are matched by account and target_url: registering the
	 * same URL again returns the existing active resource. Registration alone
	 * does not create a qURL.
	 *
	 * @param array $body CreateResourceRequest fields.
	 * @return array|\WP_Error ResourceData.
	 */
	public function create_resource( array $body ) {
		$allowed = array(
			'type',
			'target_url',
			'name',
			'description',
			'tags',
			'private',
			'origin_header',
			'custom_domain',
			'alias',
		);

		return $this->post( '/v1/resources', array_intersect_key( $body, array_flip( $allowed ) ) );
	}

	/**
	 * Get a resource by CRID (GET /v1/resources/{id}).
	 *
	 * @param string $id CRID, or the resource_id public key of an older resource.
	 * @return array|\WP_Error ResourceDetailData: `resource` plus a bounded `qurls` preview.
	 */
	public function get_resource( $id ) {
		$data = $this->get( '/v1/resources/' . rawurlencode( $id ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( isset( $data['resource'] ) && is_array( $data['resource'] ) ) {
			return $data;
		}

		// Tolerate a flat ResourceData body.
		return array(
			'resource' => $data,
			'qurls'    => array(),
		);
	}

	/**
	 * Update a resource (PATCH /v1/resources/{id}).
	 *
	 * @param string $id   CRID.
	 * @param array  $body UpdateResourceRequest fields.
	 * @return array|\WP_Error ResourceData.
	 */
	public function update_resource( $id, array $body ) {
		$allowed = array(
			'description',
			'tags',
			'origin_header',
			'link_defaults',
			'access_requests',
			'alias',
			'custom_domain',
		);

		return $this->patch(
			'/v1/resources/' . rawurlencode( $id ),
			array_intersect_key( $body, array_flip( $allowed ) )
		);
	}

	/**
	 * Revoke a resource and all its qURLs (DELETE /v1/resources/{id}).
	 *
	 * @param string $id CRID.
	 * @return true|\WP_Error
	 */
	public function revoke_resource( $id ) {
		return $this->delete( '/v1/resources/' . rawurlencode( $id ) );
	}

	/**
	 * Create a qURL for an existing resource (POST /v1/resources/{id}/qurls).
	 *
	 * @param string $resource_id CRID.
	 * @param array  $body        CreateQurlForResourceRequest fields.
	 * @return array|\WP_Error CreateQurlData. `qurl_link` is returned only here.
	 */
	public function create_qurl( $resource_id, array $body = array() ) {
		$allowed = array(
			'not_before',
			'expires_in',
			'expires_at',
			'one_time_use',
			'max_sessions',
			'session_duration',
			'access_policy',
			'label',
			'target_path',
		);

		$body = array_intersect_key( $body, array_flip( $allowed ) );

		return $this->post(
			'/v1/resources/' . rawurlencode( $resource_id ) . '/qurls',
			// An empty body must still be a JSON object, not an array.
			$body ? $body : new \stdClass(),
			true
		);
	}

	/**
	 * List every qURL of a resource (GET /v1/resources/{id}/qurls).
	 *
	 * @param string $resource_id CRID.
	 * @param int    $max_pages   Upper bound on pages to follow.
	 * @return array|\WP_Error List of QurlSummary.
	 */
	public function list_qurls( $resource_id, $max_pages = 5 ) {
		return $this->get_all( '/v1/resources/' . rawurlencode( $resource_id ) . '/qurls', array(), $max_pages );
	}

	/**
	 * Update one qURL (PATCH /v1/resources/{id}/qurls/{qurl_id}).
	 *
	 * @param string $resource_id CRID.
	 * @param string $qurl_id     qURL ID (q_...).
	 * @param array  $body        UpdateQurlTokenRequest fields.
	 * @return array|\WP_Error QurlSummary.
	 */
	public function update_qurl( $resource_id, $qurl_id, array $body ) {
		$allowed = array(
			'extend_by',
			'expires_at',
			'label',
			'access_policy',
			'max_sessions',
			'session_duration',
		);

		return $this->patch(
			'/v1/resources/' . rawurlencode( $resource_id ) . '/qurls/' . rawurlencode( $qurl_id ),
			array_intersect_key( $body, array_flip( $allowed ) )
		);
	}

	/**
	 * Revoke one qURL and its live sessions (DELETE /v1/resources/{id}/qurls/{qurl_id}).
	 *
	 * @param string $resource_id CRID.
	 * @param string $qurl_id     qURL ID (q_...).
	 * @return true|\WP_Error
	 */
	public function revoke_qurl( $resource_id, $qurl_id ) {
		return $this->delete(
			'/v1/resources/' . rawurlencode( $resource_id ) . '/qurls/' . rawurlencode( $qurl_id )
		);
	}

	/**
	 * Get quota and usage (GET /v1/quota).
	 *
	 * @return array|\WP_Error QuotaData.
	 */
	public function get_quota() {
		return $this->get( '/v1/quota' );
	}

	/**
	 * List webhook endpoints (GET /v1/webhooks).
	 *
	 * @return array|\WP_Error List of WebhookData.
	 */
	public function list_webhooks() {
		return $this->get_all( '/v1/webhooks' );
	}

	/**
	 * Create a webhook endpoint (POST /v1/webhooks).
	 *
	 * This operation has no idempotent replay: after an uncertain result,
	 * list webhooks before creating another.
	 *
	 * @param array $body CreateWebhookRequest fields.
	 * @return array|\WP_Error WebhookData with the one-time `secret`.
	 */
	public function create_webhook( array $body ) {
		return $this->post( '/v1/webhooks', array_intersect_key( $body, array_flip( array( 'url', 'events', 'description' ) ) ) );
	}

	/**
	 * Get a single webhook (GET /v1/webhooks/{id}).
	 *
	 * @param string $webhook_id Webhook ID.
	 * @return array|\WP_Error
	 */
	public function get_webhook( $webhook_id ) {
		return $this->get( '/v1/webhooks/' . rawurlencode( $webhook_id ) );
	}

	/**
	 * Update a webhook (PATCH /v1/webhooks/{id}).
	 *
	 * @param string $webhook_id Webhook ID.
	 * @param array  $body       UpdateWebhookRequest fields.
	 * @return array|\WP_Error
	 */
	public function update_webhook( $webhook_id, array $body ) {
		return $this->patch(
			'/v1/webhooks/' . rawurlencode( $webhook_id ),
			array_intersect_key( $body, array_flip( array( 'url', 'events', 'description', 'status' ) ) )
		);
	}

	/**
	 * Delete a webhook (DELETE /v1/webhooks/{id}).
	 *
	 * @param string $webhook_id Webhook ID.
	 * @return true|\WP_Error
	 */
	public function delete_webhook( $webhook_id ) {
		return $this->delete( '/v1/webhooks/' . rawurlencode( $webhook_id ) );
	}

	/**
	 * List available webhook event types (GET /v1/webhooks/events).
	 *
	 * @return array|\WP_Error
	 */
	public function list_webhook_event_types() {
		return $this->get( '/v1/webhooks/events' );
	}

	/**
	 * Regenerate a webhook signing secret (POST /v1/webhooks/{id}/secret).
	 *
	 * @param string $webhook_id Webhook ID.
	 * @return array|\WP_Error Response includes the new secret.
	 */
	public function regenerate_webhook_secret( $webhook_id ) {
		return $this->post( '/v1/webhooks/' . rawurlencode( $webhook_id ) . '/secret', new \stdClass() );
	}

	/**
	 * List webhook delivery attempts (GET /v1/webhooks/{id}/deliveries).
	 *
	 * @param string $webhook_id Webhook ID.
	 * @param array  $params     Query parameters.
	 * @return array|\WP_Error
	 */
	public function list_webhook_deliveries( $webhook_id, array $params = array() ) {
		return $this->get( '/v1/webhooks/' . rawurlencode( $webhook_id ) . '/deliveries', $params );
	}

	/**
	 * Perform a GET request and return the `data` member.
	 *
	 * @param string $path   API path.
	 * @param array  $params Query parameters.
	 * @return array|\WP_Error
	 */
	private function get( $path, array $params = array() ) {
		$envelope = $this->request( 'GET', $this->build_url( $path, $params ) );
		return is_wp_error( $envelope ) ? $envelope : $envelope['data'];
	}

	/**
	 * Follow cursor pagination and return every item.
	 *
	 * Sends `meta.next_cursor` as `cursor` while `meta.has_more` is true. A
	 * short page does not mean the list is complete.
	 *
	 * @param string $path      API path.
	 * @param array  $params    Query parameters, kept unchanged while paging.
	 * @param int    $max_pages Upper bound on requests.
	 * @return array|\WP_Error
	 */
	private function get_all( $path, array $params = array(), $max_pages = 5 ) {
		$params['limit'] = self::MAX_PAGE_SIZE;
		$items           = array();

		for ( $page = 0; $page < max( 1, (int) $max_pages ); $page++ ) {
			$envelope = $this->request( 'GET', $this->build_url( $path, $params ) );
			if ( is_wp_error( $envelope ) ) {
				return $envelope;
			}

			if ( is_array( $envelope['data'] ) ) {
				foreach ( $envelope['data'] as $item ) {
					if ( is_array( $item ) ) {
						$items[] = $item;
					}
				}
			}

			$meta = $envelope['meta'];
			if ( empty( $meta['has_more'] ) || empty( $meta['next_cursor'] ) ) {
				break;
			}

			$params['cursor'] = (string) $meta['next_cursor'];
		}

		return $items;
	}

	/**
	 * Perform a POST request and return the `data` member.
	 *
	 * @param string          $path       API path.
	 * @param array|\stdClass $body       JSON body.
	 * @param bool            $idempotent Send an Idempotency-Key and retry once after a transport failure.
	 * @return array|\WP_Error
	 */
	private function post( $path, $body, $idempotent = false ) {
		$url     = $this->build_url( $path );
		$headers = array();

		if ( $idempotent ) {
			$headers['Idempotency-Key'] = wp_generate_uuid4();
		}

		$envelope = $this->request( 'POST', $url, $body, $headers );

		// After a timeout the same key, method, path and body replay the first result.
		if ( $idempotent && is_wp_error( $envelope ) && 'http_request_failed' === $envelope->get_error_code() ) {
			$envelope = $this->request( 'POST', $url, $body, $headers );
		}

		return is_wp_error( $envelope ) ? $envelope : $envelope['data'];
	}

	/**
	 * Perform a PATCH request and return the `data` member.
	 *
	 * Never retried automatically: repeating `extend_by` adds the duration again.
	 *
	 * @param string $path API path.
	 * @param array  $body JSON body.
	 * @return array|\WP_Error
	 */
	private function patch( $path, array $body ) {
		$envelope = $this->request( 'PATCH', $this->build_url( $path ), $body );
		return is_wp_error( $envelope ) ? $envelope : $envelope['data'];
	}

	/**
	 * Perform a DELETE request.
	 *
	 * @param string $path API path.
	 * @return true|\WP_Error
	 */
	private function delete( $path ) {
		$envelope = $this->request( 'DELETE', $this->build_url( $path ) );
		return is_wp_error( $envelope ) ? $envelope : true;
	}

	/**
	 * Execute an HTTP request against the LayerV API.
	 *
	 * @param string               $method        HTTP method.
	 * @param string               $url           Full URL.
	 * @param array|\stdClass|null $body          JSON body for POST/PATCH.
	 * @param array                $extra_headers Additional headers.
	 * @return array{data: mixed, meta: array}|\WP_Error
	 */
	private function request( $method, $url, $body = null, array $extra_headers = array() ) {
		$api_key = Settings::get_api_key();
		if ( '' === $api_key ) {
			return new \WP_Error(
				'wp_qurl_not_configured',
				__( 'Add your API key in Settings first.', 'wp-qurl' )
			);
		}

		$headers = array_merge(
			array(
				'Authorization' => 'Bearer ' . $api_key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'WP-qURL/' . WP_QURL_VERSION,
			),
			$extra_headers
		);

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 30,
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		$retry   = wp_remote_retrieve_header( $response, 'retry-after' );
		$retry   = is_numeric( $retry ) ? (int) $retry : 0;

		if ( $code >= 200 && $code < 300 ) {
			if ( ! is_array( $decoded ) ) {
				// 204 and other empty success bodies.
				return array(
					'data' => array(),
					'meta' => array(),
				);
			}

			return array(
				'data' => array_key_exists( 'data', $decoded ) ? $decoded['data'] : $decoded,
				'meta' => isset( $decoded['meta'] ) && is_array( $decoded['meta'] ) ? $decoded['meta'] : array(),
			);
		}

		$error      = is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
		$error_code = sanitize_key( $error['code'] ?? '' );
		$request_id = is_array( $decoded ) ? sanitize_text_field( $decoded['meta']['request_id'] ?? '' ) : '';

		if ( 429 === $code ) {
			return new \WP_Error(
				'wp_qurl_rate_limit',
				$retry
					? sprintf(
						/* translators: %d: seconds until retry */
						__( 'LayerV rate limit reached. Try again in %d seconds.', 'wp-qurl' ),
						$retry
					)
					: __( 'LayerV rate limit reached. Try again shortly.', 'wp-qurl' ),
				array(
					'status'      => 429,
					'error_code'  => $error_code ? $error_code : 'rate_limited',
					'retry_after' => $retry,
					'request_id'  => $request_id,
				)
			);
		}

		$detail = sanitize_text_field( $error['detail'] ?? ( $error['title'] ?? '' ) );
		if ( '' === $detail ) {
			$detail = sprintf(
				/* translators: %d: HTTP status code */
				__( 'The LayerV API request failed with status %d.', 'wp-qurl' ),
				$code
			);
		}

		if ( ! empty( $error['invalid_fields'] ) && is_array( $error['invalid_fields'] ) ) {
			$fields = array();
			foreach ( $error['invalid_fields'] as $field => $message ) {
				$fields[] = sanitize_text_field( $field . ': ' . ( is_scalar( $message ) ? $message : wp_json_encode( $message ) ) );
			}
			$detail .= ' (' . implode( '; ', $fields ) . ')';
		}

		return new \WP_Error(
			'wp_qurl_api_error',
			$detail,
			array(
				'status'      => $code,
				'error_code'  => $error_code,
				'retry_after' => $retry,
				'request_id'  => $request_id,
			)
		);
	}

	/**
	 * Build a full API URL.
	 *
	 * @param string $path   API path.
	 * @param array  $params Query parameters.
	 * @return string
	 */
	private function build_url( $path, array $params = array() ) {
		$base = untrailingslashit( Settings::get( 'api_base_url', WP_QURL_DEFAULT_API_BASE ) );
		$url  = $base . $path;

		$params = array_filter(
			$params,
			static function ( $value ) {
				return null !== $value && '' !== $value;
			}
		);

		if ( $params ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $params ) ), $url );
		}

		return $url;
	}

	/**
	 * HTTP status of an API error.
	 *
	 * @param mixed $error Possible WP_Error.
	 * @return int
	 */
	public static function error_status( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return 0;
		}

		$data = $error->get_error_data();
		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}

	/**
	 * Stable LayerV `error.code` of an API error.
	 *
	 * @param mixed $error Possible WP_Error.
	 * @return string
	 */
	public static function error_code( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}

		$data = $error->get_error_data();
		return is_array( $data ) ? (string) ( $data['error_code'] ?? '' ) : '';
	}
}
