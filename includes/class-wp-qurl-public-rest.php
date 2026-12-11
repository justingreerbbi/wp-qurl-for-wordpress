<?php
/**
 * Public REST API for creating qURLs with the frontend block.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Registers public-facing REST routes for logged-in users and visitors.
 */
class Public_Rest {

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'wp-qurl/v1';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * `/qurls` creates a qURL for the requester; `/qurls/status` reports
	 * whether they already hold an active one. `/mint` and `/mint/status`
	 * are the route names used before 1.6.0 and remain as aliases.
	 */
	public function register_routes() {
		foreach ( array( '/qurls', '/mint' ) as $route ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'create_qurl' ),
						'permission_callback' => array( $this, 'can_create' ),
						'args'                => $this->endpoint_args_schema(),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				$route . '/status',
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, 'qurl_status' ),
						'permission_callback' => array( $this, 'can_create' ),
						'args'                => $this->endpoint_args_schema(),
					),
				)
			);
		}
	}

	/**
	 * Permission check for the frontend qURL routes.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return true|\WP_Error
	 */
	public function can_create( $request ) {
		if ( ! Settings::is_configured() ) {
			return new \WP_Error(
				'wp_qurl_not_configured',
				__( 'qURL is not configured on this site.', 'wp-qurl' ),
				array( 'status' => 503 )
			);
		}

		$endpoint = $request->get_param( 'endpoint' );
		if ( ! is_string( $endpoint ) || '' === trim( $endpoint ) ) {
			return new \WP_Error(
				'wp_qurl_invalid_endpoint',
				__( 'A target page is required.', 'wp-qurl' ),
				array( 'status' => 400 )
			);
		}

		if ( is_user_logged_in() ) {
			if ( ! Capabilities::current_user_can_self_serve() ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'You are not allowed to create a qURL.', 'wp-qurl' ),
					array( 'status' => 403 )
				);
			}

			return true;
		}

		if ( ! Blocks::endpoint_allows_visitors( $endpoint ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Log in to create a qURL.', 'wp-qurl' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * POST /qurls — create a one-time-use qURL for the requester.
	 *
	 * The response carries `qurl_link` once. It is not stored and cannot be
	 * shown again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_qurl( $request ) {
		$endpoint = $request->get_param( 'endpoint' );
		$target   = Service::resolve_endpoint( $endpoint );

		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$is_visitor = ! is_user_logged_in();
		$meta       = array(
			'source'   => 'frontend_block',
			'endpoint' => $endpoint,
		);

		if ( $is_visitor ) {
			$meta['visitor']   = true;
			$meta['guest_key'] = Service::ensure_guest_key();
		}

		$result = ( new Service() )->create_qurl(
			array(
				'target_url' => $target,
				'created_by' => $is_visitor ? 0 : get_current_user_id(),
				'meta'       => $meta,
			),
			Service::CONTEXT_FRONTEND_BLOCK
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response = rest_ensure_response(
			array(
				'success'    => true,
				'qurl_link'  => $result['qurl_link'] ?? '',
				'expires_at' => $result['expires_at'] ?? '',
				'qurl_id'    => $result['qurl_id'] ?? '',
			)
		);

		// The body holds a secret access link.
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * GET /qurls/status — whether the requester holds an active qURL for the target.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function qurl_status( $request ) {
		$endpoint = $request->get_param( 'endpoint' );
		$target   = Service::resolve_endpoint( $endpoint );

		if ( is_wp_error( $target ) ) {
			return $target;
		}

		if ( is_user_logged_in() ) {
			$existing = Service::get_user_active_qurl( get_current_user_id(), $target );
		} else {
			$guest_key = Service::get_guest_key();
			$existing  = $guest_key ? Service::get_guest_active_qurl( $guest_key, $target ) : null;
		}

		if ( ! $existing ) {
			return rest_ensure_response(
				array(
					'has_active' => false,
				)
			);
		}

		return rest_ensure_response(
			array(
				'has_active' => true,
				'expires_at' => $existing->expires_at,
				'qurl_id'    => $existing->qurl_id,
			)
		);
	}

	/**
	 * Schema for the `endpoint` parameter.
	 *
	 * @return array
	 */
	private function endpoint_args_schema() {
		return array(
			'endpoint' => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'Relative path or absolute HTTPS URL of the page the qURL opens.', 'wp-qurl' ),
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => array( $this, 'validate_endpoint' ),
			),
		);
	}

	/**
	 * Validate an endpoint REST parameter before sanitization.
	 *
	 * @param mixed $value Endpoint value.
	 * @return bool
	 */
	public function validate_endpoint( $value ) {
		return is_string( $value ) && '' !== trim( $value ) && strlen( $value ) <= 2048;
	}
}
