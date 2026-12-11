<?php
/**
 * Core qURL service shared by the admin screens and the public REST API.
 *
 * Vocabulary follows the LayerV qURL API:
 * - A resource is the protected thing (here: a page). Its permanent identity
 *   is its CRID. Registering a resource creates no access.
 * - A qURL is an access link to a resource, with its own expiration and
 *   access rules. One resource can have many qURLs; each is revoked separately.
 * - The origin header is a secret LayerV adds to every request it forwards to
 *   the resource's target URL. It is how this site knows a request came
 *   through an authorized qURL.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Registers resources, creates qURLs, and keeps local records in step with LayerV.
 */
class Service {

	/**
	 * Context: WordPress admin UI.
	 */
	const CONTEXT_ADMIN = 'admin';

	/**
	 * Context: frontend block self-service.
	 */
	const CONTEXT_FRONTEND_BLOCK = 'frontend_block';

	/**
	 * Cron hook that sets the origin header on protected pages' resources.
	 */
	const SYNC_HOOK = 'wp_qurl_sync_origin';

	/**
	 * Option holding the outcome of the last origin header sync.
	 */
	const SYNC_OPTION = 'wp_qurl_origin_sync';

	/**
	 * Pages handled per sync run.
	 */
	const SYNC_BATCH = 20;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Constructor.
	 *
	 * @param Api_Client|null $api Optional API client.
	 */
	public function __construct( $api = null ) {
		$this->api = $api ? $api : new Api_Client();
	}

	/**
	 * Create a qURL and store a local record of it.
	 *
	 * The resource is registered first when needed, then the qURL is created
	 * with POST /v1/resources/{crid}/qurls. The returned `qurl_link` is passed
	 * back to the caller once and never stored.
	 *
	 * @param array  $args    Arguments. `target_url` is required. Optional: `crid`,
	 *                        `name`, `expires_in`, `session_duration`, `one_time_use`,
	 *                        `max_sessions`, `label`, `description`, `created_by`, `meta`.
	 * @param string $context Context constant.
	 * @return array|\WP_Error Created qURL data or error.
	 */
	public function create_qurl( array $args, $context = self::CONTEXT_ADMIN ) {
		if ( ! Settings::is_configured() ) {
			return new \WP_Error(
				'wp_qurl_not_configured',
				__( 'Add your API key in Settings first.', 'wp-qurl' )
			);
		}

		$args               = $this->prepare_args( $args, $context );
		$args['target_url'] = self::normalize_target_url( $args['target_url'] );

		/**
		 * Filter the arguments before validation and the API call.
		 *
		 * @param array  $args    Prepared arguments.
		 * @param string $context Context.
		 */
		$args = apply_filters( 'wp_qurl_create_qurl_args', $args, $context );
		$args = apply_filters_deprecated( 'wp_qurl_mint_args', array( $args, $context ), '1.6.0', 'wp_qurl_create_qurl_args' );

		$validation = $this->validate_args( $args, $context );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		/**
		 * Short-circuit qURL creation.
		 *
		 * @param null|\WP_Error|array $preempt Return non-null to skip the API call.
		 * @param array                $args    Arguments.
		 * @param string               $context Context.
		 */
		$preempt = apply_filters( 'wp_qurl_pre_create_qurl', null, $args, $context );
		$preempt = apply_filters_deprecated( 'wp_qurl_pre_mint', array( $preempt, $args, $context ), '1.6.0', 'wp_qurl_pre_create_qurl' );
		if ( null !== $preempt ) {
			return $preempt;
		}

		$page_id = self::resolve_protected_page_id( $args['target_url'] );

		$body = array(
			'expires_in'       => $args['expires_in'],
			'session_duration' => $args['session_duration'],
			'one_time_use'     => (bool) $args['one_time_use'],
			'max_sessions'     => (int) $args['max_sessions'],
		);

		if ( '' !== (string) $args['label'] ) {
			$body['label'] = $args['label'];
		}

		$crid = $this->resource_for( $args, $page_id );
		if ( is_wp_error( $crid ) ) {
			return $crid;
		}

		$result = $this->api->create_qurl( $crid, $body );

		// The remembered resource was revoked or closed elsewhere: register again, once.
		if ( is_wp_error( $result ) && self::is_resource_gone( $result ) ) {
			$crid = $this->resource_for( $args, $page_id, true );
			if ( is_wp_error( $crid ) ) {
				return $crid;
			}
			$result = $this->api->create_qurl( $crid, $body );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! is_array( $result ) || empty( $result['qurl_id'] ) || empty( $result['qurl_link'] ) ) {
			return new \WP_Error(
				'wp_qurl_unexpected_response',
				__( 'LayerV did not return a qURL. Try again.', 'wp-qurl' )
			);
		}

		if ( empty( $result['crid'] ) ) {
			$result['crid'] = $crid;
		}

		return $this->store_created_qurl( $result, $args, $context, $page_id );
	}

	/**
	 * CRID of the resource a qURL should be created for, registering it when needed.
	 *
	 * @param array $args    Prepared arguments.
	 * @param int   $page_id Protected page the target URL belongs to, or 0.
	 * @param bool  $fresh   Ignore remembered CRIDs and register again.
	 * @return string|\WP_Error
	 */
	private function resource_for( array $args, $page_id, $fresh = false ) {
		if ( $page_id ) {
			return $this->ensure_page_resource( $page_id, $fresh );
		}

		$crid = '';
		if ( ! $fresh ) {
			$crid = sanitize_text_field( (string) ( $args['crid'] ?? '' ) );
			if ( '' === $crid ) {
				$crid = Database::get_crid_for_target( $args['target_url'] );
			}
		}

		if ( '' !== $crid ) {
			return $crid;
		}

		return $this->register_resource( $args['target_url'], (string) ( $args['name'] ?? '' ) );
	}

	/**
	 * Register a URL resource (POST /v1/resources) and return its CRID.
	 *
	 * Registering a URL this account already protects returns the existing
	 * active resource. New resources are private: only this account can
	 * create qURLs for them.
	 *
	 * @param string $target_url Target URL.
	 * @param string $name       Public name recipients see.
	 * @return string|\WP_Error CRID.
	 */
	private function register_resource( $target_url, $name ) {
		$resource = $this->api->create_resource(
			array(
				'type'       => 'url',
				'target_url' => $target_url,
				'name'       => self::resource_name( $name, $target_url ),
			)
		);

		if ( is_wp_error( $resource ) ) {
			return $resource;
		}

		$crid = is_array( $resource ) ? sanitize_text_field( $resource['crid'] ?? ( $resource['resource_id'] ?? '' ) ) : '';
		if ( '' === $crid ) {
			return new \WP_Error(
				'wp_qurl_unexpected_response',
				__( 'LayerV did not return a CRID for the resource. Try again.', 'wp-qurl' )
			);
		}

		return $crid;
	}

	/**
	 * Make sure a protected page is registered as a resource and that LayerV
	 * holds its origin header secret.
	 *
	 * @param int  $page_id Page ID.
	 * @param bool $fresh   Ignore the remembered CRID and register again.
	 * @return string|\WP_Error CRID.
	 */
	public function ensure_page_resource( $page_id, $fresh = false ) {
		$page_id = absint( $page_id );
		$target  = $page_id ? self::normalize_target_url( (string) get_permalink( $page_id ) ) : '';

		if ( '' === $target || 'https' !== strtolower( (string) wp_parse_url( $target, PHP_URL_SCHEME ) ) ) {
			return new \WP_Error(
				'wp_qurl_invalid_url',
				__( 'LayerV can only protect a page served over https://.', 'wp-qurl' )
			);
		}

		$crid = $fresh ? '' : Page_Meta::crid( $page_id );

		// A changed permalink means the registered resource points at the old URL.
		if ( '' !== $crid && Page_Meta::target_url( $page_id ) && Page_Meta::target_url( $page_id ) !== $target ) {
			$crid = '';
			Origin::clear( $page_id );
		}

		// Adopt the resource an earlier version created for this page.
		if ( '' === $crid && ! $fresh ) {
			$crid = Database::get_crid_for_target( $target );
		}

		if ( '' === $crid ) {
			$crid = $this->register_resource( $target, (string) get_the_title( $page_id ) );
			if ( is_wp_error( $crid ) ) {
				return $crid;
			}
		}

		Page_Meta::set_resource( $page_id, $crid, $target );

		if ( Origin::is_synced( $page_id, $crid ) ) {
			return $crid;
		}

		$synced = $this->sync_origin_header( $page_id, $crid );
		if ( is_wp_error( $synced ) ) {
			if ( ! $fresh && self::is_resource_gone( $synced ) ) {
				Page_Meta::forget_resource( $page_id );
				Origin::clear( $page_id );
				return $this->ensure_page_resource( $page_id, true );
			}
			return $synced;
		}

		return $crid;
	}

	/**
	 * Set or rotate the origin header on a page's resource
	 * (PATCH /v1/resources/{crid} with `origin_header`).
	 *
	 * The new secret is accepted locally before LayerV is told about it, and
	 * the previous one stays valid for a short grace period, so requests are
	 * not refused during the change.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $crid    Resource CRID.
	 * @return true|\WP_Error
	 */
	public function sync_origin_header( $page_id, $crid ) {
		$secret = Origin::stage( $page_id );
		if ( '' === $secret ) {
			return new \WP_Error(
				'wp_qurl_store_failed',
				__( 'The origin header secret could not be stored. Check that OpenSSL is available.', 'wp-qurl' )
			);
		}

		$result = $this->api->update_resource(
			$crid,
			array(
				'origin_header' => array(
					'name'  => Origin::header_name(),
					'value' => $secret,
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			$status = Api_Client::error_status( $result );

			if ( ( $status >= 400 && $status < 500 ) || 503 === $status ) {
				// LayerV changed nothing: go back to the secret it still holds.
				Origin::rollback( $page_id );
			} elseif ( ! wp_next_scheduled( self::SYNC_HOOK ) ) {
				// Outcome unknown: keep accepting both secrets and settle it shortly.
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SYNC_HOOK );
			}

			return $result;
		}

		Origin::confirm( $page_id, $crid );

		/**
		 * Fires after a page's origin header is set or rotated on LayerV.
		 *
		 * @param int    $page_id Page ID.
		 * @param string $crid    Resource CRID.
		 */
		do_action( 'wp_qurl_origin_header_synced', $page_id, $crid );

		return true;
	}

	/**
	 * Rotate a protected page's origin header secret.
	 *
	 * @param int $page_id Page ID.
	 * @return true|\WP_Error
	 */
	public function rotate_origin_secret( $page_id ) {
		$page_id = absint( $page_id );
		if ( ! $page_id || ! Page_Meta::is_protected( $page_id ) ) {
			return new \WP_Error( 'wp_qurl_not_found', __( 'That page is not protected with qURL.', 'wp-qurl' ) );
		}

		$crid = $this->ensure_page_resource( $page_id );
		if ( is_wp_error( $crid ) ) {
			return $crid;
		}

		return $this->sync_origin_header( $page_id, $crid );
	}

	/**
	 * Register every protected page that is not yet in step with LayerV.
	 *
	 * @param int $limit Maximum pages to process.
	 * @return array{synced: int, remaining: int, failed: array<int, string>}
	 */
	public function sync_protected_pages( $limit = self::SYNC_BATCH ) {
		$report = array(
			'synced'    => 0,
			'remaining' => 0,
			'failed'    => array(),
		);

		if ( ! Settings::is_configured() ) {
			return $report;
		}

		foreach ( Page_Meta::protected_page_ids() as $page_id ) {
			if ( self::page_is_synced( $page_id ) ) {
				continue;
			}

			if ( $limit <= 0 ) {
				++$report['remaining'];
				continue;
			}
			--$limit;

			$crid = $this->ensure_page_resource( $page_id );
			if ( is_wp_error( $crid ) ) {
				$report['failed'][ $page_id ] = $crid->get_error_message();
			} else {
				++$report['synced'];
			}
		}

		return $report;
	}

	/**
	 * Cron handler: sync protected pages and remember the outcome.
	 */
	public static function run_origin_sync() {
		$report         = ( new self() )->sync_protected_pages();
		$report['time'] = time();
		update_option( self::SYNC_OPTION, $report, false );

		if ( $report['remaining'] > 0 && ! wp_next_scheduled( self::SYNC_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SYNC_HOOK );
		}
	}

	/**
	 * Whether a protected page can currently be opened through a qURL:
	 * it is registered as a resource and LayerV holds its origin header.
	 *
	 * @param int $page_id Page ID.
	 * @return bool
	 */
	public static function page_is_synced( $page_id ) {
		$crid = Page_Meta::crid( $page_id );
		if ( '' === $crid || ! Origin::is_synced( $page_id, $crid ) ) {
			return false;
		}

		return Page_Meta::target_url( $page_id ) === self::normalize_target_url( (string) get_permalink( $page_id ) );
	}

	/**
	 * Build a valid public resource name.
	 *
	 * LayerV requires a single-line name of at most 100 characters, without
	 * control characters or surrounding whitespace. Recipients see it.
	 *
	 * @param string $name       Preferred name.
	 * @param string $target_url Target URL used as a fallback.
	 * @return string
	 */
	public static function resource_name( $name, $target_url = '' ) {
		$name = wp_strip_all_tags( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) );
		$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', $name ) );

		if ( '' === $name ) {
			$host = (string) wp_parse_url( $target_url, PHP_URL_HOST );
			$path = trim( (string) wp_parse_url( $target_url, PHP_URL_PATH ), '/' );
			$name = trim( $host . ( '' !== $path ? '/' . $path : '' ) );
		}

		if ( '' === $name ) {
			$name = __( 'Protected page', 'wp-qurl' );
		}

		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );

		return trim( $name );
	}

	/**
	 * Store a created qURL as a local row and build the caller's response.
	 *
	 * @param array  $result  CreateQurlData from LayerV.
	 * @param array  $args    Arguments used.
	 * @param string $context Context.
	 * @param int    $page_id Protected page ID when applicable.
	 * @return array|\WP_Error
	 */
	private function store_created_qurl( array $result, array $args, $context, $page_id = 0 ) {
		$local_id = Database::insert_qurl(
			array(
				'resource_id' => $result['resource_id'] ?? '',
				'crid'        => $result['crid'] ?? '',
				'qurl_id'     => $result['qurl_id'] ?? '',
				'target_url'  => $args['target_url'],
				'label'       => $result['label'] ?? $args['label'],
				'description' => $args['description'],
				'expires_at'  => self::format_storage_datetime( $result['expires_at'] ?? '' ),
				'status'      => 'active',
				'created_by'  => (int) $args['created_by'],
				'meta'        => array_merge(
					(array) $args['meta'],
					array(
						'context'          => $context,
						'type'             => $result['type'] ?? 'url',
						'session_duration' => self::duration_to_seconds( $args['session_duration'] ),
						'one_time_use'     => (bool) $args['one_time_use'],
						'max_sessions'     => (int) $args['max_sessions'],
						'page_id'          => $page_id ? (int) $page_id : 0,
					)
				),
			)
		);

		if ( ! $local_id ) {
			// Do not leave a working qURL nobody here can see or revoke.
			$this->api->revoke_qurl( $result['crid'], $result['qurl_id'] );

			return new \WP_Error(
				'wp_qurl_store_failed',
				__( 'The qURL was created but could not be saved here, so it was revoked. Try again.', 'wp-qurl' )
			);
		}

		$response = array(
			'local_id'       => $local_id,
			'resource_id'    => $result['resource_id'] ?? '',
			'crid'           => $result['crid'] ?? '',
			'qurl_id'        => $result['qurl_id'] ?? '',
			'qurl_link'      => $result['qurl_link'] ?? '',
			'branded_domain' => $result['branded_domain'] ?? '',
			'target_url'     => $args['target_url'],
			'expires_at'     => $result['expires_at'] ?? '',
			'label'          => $result['label'] ?? $args['label'],
			'type'           => $result['type'] ?? 'url',
			'one_time_use'   => (bool) $args['one_time_use'],
			'page_id'        => $page_id ? (int) $page_id : 0,
		);

		/**
		 * Fires after a qURL is created and stored.
		 *
		 * @param array  $response Created qURL data, including the one-time `qurl_link`.
		 * @param array  $args     Arguments used.
		 * @param string $context  Context.
		 */
		do_action( 'wp_qurl_created', $response, $args, $context );
		do_action_deprecated( 'wp_qurl_minted', array( $response, $args, $context ), '1.6.0', 'wp_qurl_created' );

		if ( self::CONTEXT_FRONTEND_BLOCK === $context ) {
			self::record_rate_limit( self::get_rate_limit_actor( $args ), $args['target_url'] );
		}

		return $response;
	}

	/**
	 * Resolve and validate a block's page setting into a target URL.
	 *
	 * @param string $endpoint Relative path or absolute HTTPS URL.
	 * @return string|\WP_Error
	 */
	public static function resolve_endpoint( $endpoint ) {
		$endpoint = trim( (string) $endpoint );
		if ( '' === $endpoint ) {
			return new \WP_Error(
				'wp_qurl_invalid_endpoint',
				__( 'Choose a page first.', 'wp-qurl' )
			);
		}

		if ( preg_match( '#^https?://#i', $endpoint ) ) {
			$url = esc_url_raw( $endpoint );
		} else {
			$path = '/' . ltrim( $endpoint, '/' );
			$url  = home_url( $path );
		}

		if ( ! wp_http_validate_url( $url ) ) {
			return new \WP_Error(
				'wp_qurl_invalid_endpoint',
				__( 'That target URL is not valid.', 'wp-qurl' )
			);
		}

		/**
		 * Filter the resolved target URL before a qURL is created.
		 *
		 * @param string $url      Resolved URL.
		 * @param string $endpoint Raw endpoint from block/settings.
		 */
		$url = apply_filters( 'wp_qurl_resolve_endpoint', $url, $endpoint );

		if ( ! self::is_endpoint_allowed( $url ) ) {
			return new \WP_Error(
				'wp_qurl_endpoint_forbidden',
				__( 'That target URL is not allowed.', 'wp-qurl' )
			);
		}

		return self::normalize_target_url( $url );
	}

	/**
	 * Check whether a target URL is permitted for frontend qURL creation.
	 *
	 * @param string $url Resolved target URL.
	 * @return bool
	 */
	public static function is_endpoint_allowed( $url ) {
		$allowed_hosts = Settings::get_frontend_allowed_hosts();
		$host          = wp_parse_url( $url, PHP_URL_HOST );
		$site_host     = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( empty( $host ) ) {
			return false;
		}

		$hosts = array_unique( array_filter( array_merge( array( $site_host ), $allowed_hosts ) ) );

		/**
		 * Filter the hosts a frontend qURL may target.
		 *
		 * @param array  $hosts Allowed hostnames.
		 * @param string $url   Target URL being checked.
		 */
		$hosts = apply_filters( 'wp_qurl_allowed_target_hosts', $hosts, $url );
		$hosts = apply_filters_deprecated( 'wp_qurl_allowed_mint_hosts', array( $hosts, $url ), '1.6.0', 'wp_qurl_allowed_target_hosts' );

		if ( ! in_array( $host, $hosts, true ) ) {
			return false;
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( 'https' !== strtolower( (string) $scheme ) ) {
			return false;
		}

		/**
		 * Final allow/deny for a frontend target URL.
		 *
		 * @param bool   $allowed Default true if host/scheme checks passed.
		 * @param string $url     Target URL.
		 */
		return (bool) apply_filters( 'wp_qurl_is_endpoint_allowed', true, $url );
	}

	/**
	 * Prepare arguments with context-specific defaults.
	 *
	 * @param array  $args    Input arguments.
	 * @param string $context Context.
	 * @return array
	 */
	private function prepare_args( array $args, $context ) {
		$user = wp_get_current_user();

		$defaults = array(
			'target_url'       => '',
			'crid'             => '',
			'name'             => '',
			'expires_in'       => Settings::get( 'default_expires_in', '24h' ),
			'session_duration' => Settings::get( 'default_session_duration', '1h' ),
			'one_time_use'     => Settings::get( 'default_one_time_use', false ),
			'max_sessions'     => Settings::get( 'default_max_sessions', 0 ),
			'label'            => '',
			'description'      => '',
			'created_by'       => get_current_user_id(),
			'meta'             => array(),
		);

		if ( self::CONTEXT_FRONTEND_BLOCK === $context ) {
			$defaults['expires_in']       = Settings::get( 'frontend_block_expires_in', '24h' );
			$defaults['session_duration'] = Settings::get( 'frontend_block_session_duration', '1h' );
			$defaults['one_time_use']     = true;
			$defaults['max_sessions']     = 1;

			if ( self::is_visitor_meta( $args['meta'] ?? array() ) ) {
				$defaults['created_by'] = 0;
				$defaults['label']      = __( 'Visitor qURL', 'wp-qurl' );
				$defaults['meta']       = array(
					'source'     => 'frontend_block',
					'visitor'    => true,
				);
			} else {
				$defaults['label'] = $user->exists()
					? sprintf(
						/* translators: 1: user display name, 2: user ID */
						__( 'qURL for %s', 'wp-qurl' ),
						$user->display_name
					)
					: '';
				$defaults['meta'] = array(
					'source' => 'frontend_block',
				);
			}
		}

		return wp_parse_args( $args, $defaults );
	}

	/**
	 * Validate arguments against the limits LayerV documents.
	 *
	 * @param array  $args    Prepared arguments.
	 * @param string $context Context.
	 * @return true|\WP_Error
	 */
	private function validate_args( array $args, $context ) {
		if (
			empty( $args['target_url'] )
			|| ! wp_http_validate_url( $args['target_url'] )
			|| 'https' !== strtolower( (string) wp_parse_url( $args['target_url'], PHP_URL_SCHEME ) )
		) {
			return new \WP_Error(
				'wp_qurl_invalid_url',
				__( 'Enter a target URL that starts with https://.', 'wp-qurl' )
			);
		}

		if ( strlen( $args['target_url'] ) > 2048 ) {
			return new \WP_Error(
				'wp_qurl_invalid_url',
				__( 'The target URL can be at most 2048 characters.', 'wp-qurl' )
			);
		}

		$expires = self::parse_duration( $args['expires_in'] );
		if ( $expires < MINUTE_IN_SECONDS || $expires > 30 * DAY_IN_SECONDS ) {
			return new \WP_Error(
				'wp_qurl_invalid_duration',
				__( 'The qURL must expire in between 1 minute and 30 days, for example 1h or 7d.', 'wp-qurl' )
			);
		}

		$session = self::parse_duration( $args['session_duration'] );
		if ( $session < 1 || $session > DAY_IN_SECONDS ) {
			return new \WP_Error(
				'wp_qurl_invalid_duration',
				__( 'Session duration must be between 1 second and 24 hours, for example 15m or 1h.', 'wp-qurl' )
			);
		}

		if ( (int) $args['max_sessions'] < 0 || (int) $args['max_sessions'] > 1000 ) {
			return new \WP_Error(
				'wp_qurl_invalid_sessions',
				__( 'Max sessions must be between 0 (no limit) and 1000.', 'wp-qurl' )
			);
		}

		if ( strlen( (string) $args['label'] ) > 500 ) {
			return new \WP_Error(
				'wp_qurl_invalid_label',
				__( 'The label can be at most 500 characters.', 'wp-qurl' )
			);
		}

		if ( self::CONTEXT_FRONTEND_BLOCK === $context ) {
			$is_guest = self::is_visitor_meta( $args['meta'] ?? array() );

			if ( $is_guest ) {
				if ( ! Blocks::endpoint_allows_visitors( $args['meta']['endpoint'] ?? '' ) ) {
					return new \WP_Error(
						'wp_qurl_forbidden',
						__( 'Visitors cannot create a qURL for this page.', 'wp-qurl' ),
						array( 'status' => 403 )
					);
				}
			} elseif ( ! Capabilities::current_user_can_self_serve() ) {
				return new \WP_Error(
					'wp_qurl_forbidden',
					__( 'You are not allowed to create a qURL.', 'wp-qurl' ),
					array( 'status' => 403 )
				);
			}

			if ( ! self::is_endpoint_allowed( $args['target_url'] ) ) {
				return new \WP_Error(
					'wp_qurl_endpoint_forbidden',
					__( 'That target URL is not allowed.', 'wp-qurl' ),
					array( 'status' => 403 )
				);
			}

			$rate = self::check_rate_limit( self::get_rate_limit_actor( $args ), $args['target_url'] );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}
		}

		return true;
	}

	/**
	 * Resolve a target URL to a qURL-protected WordPress page.
	 *
	 * @param string $target_url Target URL.
	 * @return int
	 */
	public static function resolve_protected_page_id( $target_url ) {
		$page_id = self::resolve_page_id( $target_url );
		if ( ! $page_id || ! Page_Meta::is_protected( $page_id ) ) {
			return 0;
		}

		return (int) $page_id;
	}

	/**
	 * Resolve a target URL to a WordPress page ID.
	 *
	 * @param string $target_url Target URL.
	 * @return int
	 */
	public static function resolve_page_id( $target_url ) {
		if ( ! self::is_site_url( $target_url ) ) {
			return 0;
		}

		$target_url = self::normalize_target_url( $target_url );
		if ( '' === $target_url ) {
			return 0;
		}

		$parts = wp_parse_url( $target_url );
		if ( ! is_array( $parts ) ) {
			return 0;
		}

		$clean_url = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
		if ( isset( $parts['port'] ) ) {
			$clean_url .= ':' . absint( $parts['port'] );
		}
		$path       = $parts['path'] ?? '/';
		$candidates = array_unique(
			array(
				$clean_url . $path,
				untrailingslashit( $clean_url . $path ),
				trailingslashit( $clean_url . $path ),
			)
		);

		foreach ( $candidates as $candidate ) {
			$page_id = url_to_postid( $candidate );
			if ( $page_id && 'page' === get_post_type( $page_id ) ) {
				return (int) $page_id;
			}
		}

		$slug = trim( (string) $path, '/' );
		if ( '' !== $slug ) {
			$page = get_page_by_path( $slug );
			if ( $page && 'page' === $page->post_type ) {
				return (int) $page->ID;
			}
		}

		return 0;
	}

	/**
	 * Whether a URL is on this WordPress site's host.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_site_url( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$site = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return '' !== $host && $host === $site;
	}

	/**
	 * Normalize a target URL for consistent storage and lookup.
	 *
	 * @param string $url Raw URL.
	 * @return string
	 */
	public static function normalize_target_url( $url ) {
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return '';
		}

		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['path'] ) || '/' === $parsed['path'] ) {
			return $url;
		}

		return untrailingslashit( $url );
	}

	/**
	 * Parse an API duration such as 30s, 5m, 1h, 7d or 1w into seconds.
	 *
	 * @param mixed $duration Duration value.
	 * @return int Seconds, or 0 when the value is not a duration.
	 */
	public static function parse_duration( $duration ) {
		if ( ! is_string( $duration ) || ! preg_match( '/^(\d{1,9})([smhdw])$/', $duration, $matches ) ) {
			return 0;
		}

		$multipliers = array(
			's' => 1,
			'm' => MINUTE_IN_SECONDS,
			'h' => HOUR_IN_SECONDS,
			'd' => DAY_IN_SECONDS,
			'w' => WEEK_IN_SECONDS,
		);

		return (int) $matches[1] * $multipliers[ $matches[2] ];
	}

	/**
	 * Convert an API duration into seconds, defaulting to one hour.
	 *
	 * @param mixed $duration Duration value.
	 * @return int
	 */
	public static function duration_to_seconds( $duration ) {
		$seconds = self::parse_duration( $duration );

		return $seconds > 0 ? $seconds : HOUR_IN_SECONDS;
	}

	/**
	 * Parse a date/time value from LayerV or local UTC storage.
	 *
	 * Naive MySQL datetimes are treated as UTC because the plugin stores
	 * timestamps that way. Values with an offset or Z suffix keep that zone.
	 *
	 * @param mixed $value API or MySQL date/time value.
	 * @return int|null Unix timestamp or null when invalid.
	 */
	public static function parse_api_datetime( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			$ts = (int) $value;
			if ( $ts > 9999999999 ) {
				$ts = (int) floor( $ts / 1000 );
			}
			return $ts > 0 ? $ts : null;
		}

		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		if ( preg_match( '/^\d{10,13}$/', $value ) ) {
			$ts = (int) $value;
			if ( $ts > 9999999999 ) {
				$ts = (int) floor( $ts / 1000 );
			}
			return $ts > 0 ? $ts : null;
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $value ) ) {
			$normalized = str_replace( 'T', ' ', $value );
			$dt         = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $normalized, new \DateTimeZone( 'UTC' ) );
			$errors     = \DateTimeImmutable::getLastErrors();
			if ( $dt && ( false === $errors || ( empty( $errors['warning_count'] ) && empty( $errors['error_count'] ) ) ) ) {
				return $dt->getTimestamp();
			}
		}

		try {
			return ( new \DateTimeImmutable( $value ) )->getTimestamp();
		} catch ( \Exception $e ) {
			$timestamp = strtotime( $value );
			return false === $timestamp ? null : $timestamp;
		}
	}

	/**
	 * Combined WordPress date and time format from Settings → General.
	 *
	 * @return string
	 */
	public static function site_datetime_format() {
		return trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	/**
	 * Format an API date/time for database storage.
	 *
	 * @param mixed $value API date/time value.
	 * @return string|null MySQL UTC date/time or null when invalid.
	 */
	public static function format_storage_datetime( $value ) {
		$timestamp = self::parse_api_datetime( $value );

		return null === $timestamp ? null : gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Format a stored or API date/time in the site timezone.
	 *
	 * @param mixed  $value    API or MySQL date/time value.
	 * @param string $format   WordPress date format. Empty uses site date + time.
	 * @param string $fallback Value returned when the date is invalid.
	 * @return string
	 */
	public static function format_display_datetime( $value, $format = '', $fallback = '—' ) {
		$timestamp = self::parse_api_datetime( $value );
		if ( null === $timestamp ) {
			return $fallback;
		}

		if ( '' === $format ) {
			$format = self::site_datetime_format();
		}

		$formatted = wp_date( $format, $timestamp );
		return is_string( $formatted ) && '' !== $formatted ? $formatted : $fallback;
	}

	/**
	 * Labels for LayerV webhook event types.
	 *
	 * @return array<string, string>
	 */
	public static function event_type_labels() {
		return array(
			'qurl.created'         => __( 'qURL created', 'wp-qurl' ),
			'qurl.accessed'        => __( 'Accessed', 'wp-qurl' ),
			'page.served'          => __( 'Page served through qURL', 'wp-qurl' ),
			'qurl.access_denied'   => __( 'Access denied', 'wp-qurl' ),
			'qurl.updated'         => __( 'Updated', 'wp-qurl' ),
			'qurl.expired'         => __( 'qURL expired', 'wp-qurl' ),
			'qurl.revoked'         => __( 'Revoked', 'wp-qurl' ),
			'qurl.token_exhausted' => __( 'One-time qURL consumed', 'wp-qurl' ),
			'resource.closed'      => __( 'Resource closed', 'wp-qurl' ),
			'token.minted'         => __( 'Access token minted', 'wp-qurl' ),
			'token.expired'        => __( 'Access token expired', 'wp-qurl' ),
			'quota.warning'        => __( 'Quota warning', 'wp-qurl' ),
			'quota.exceeded'       => __( 'Quota exceeded', 'wp-qurl' ),
			'consumer.subscribed'  => __( 'Consumer subscribed', 'wp-qurl' ),
			'domain.verified'      => __( 'Domain verified', 'wp-qurl' ),
			'domain.failed'        => __( 'Domain failed', 'wp-qurl' ),
			'domain.deleted'       => __( 'Domain deleted', 'wp-qurl' ),
		);
	}

	/**
	 * Labels for the status of a qURL, as LayerV reports it.
	 *
	 * @return array<string, string>
	 */
	public static function qurl_status_labels() {
		return array(
			'active'   => __( 'Active', 'wp-qurl' ),
			'consumed' => __( 'Consumed', 'wp-qurl' ),
			'expired'  => __( 'Expired', 'wp-qurl' ),
			'revoked'  => __( 'Revoked', 'wp-qurl' ),
		);
	}

	/**
	 * Human label for a qURL status.
	 *
	 * @param string $status Status value.
	 * @return string
	 */
	public static function format_qurl_status( $status ) {
		$labels = self::qurl_status_labels();
		$status = sanitize_key( (string) $status );

		return $labels[ $status ] ?? ucfirst( $status );
	}

	/**
	 * Human label for a LayerV event type.
	 *
	 * @param string $type Event type such as qurl.created.
	 * @return string
	 */
	public static function format_event_type( $type ) {
		$type   = sanitize_text_field( (string) $type );
		$labels = self::event_type_labels();

		return $labels[ $type ] ?? $type;
	}

	/**
	 * Format a LayerV quota percentage for display.
	 *
	 * GET /v1/quota already returns a percent (4.5 means 4.5%), not a 0–1
	 * fraction. It can exceed 100, and null means either "unlimited" or "the
	 * plan could not be determined", so null is shown as nothing.
	 *
	 * @param mixed $value API percent field.
	 * @return string
	 */
	public static function format_quota_percent( $value ) {
		if ( ! is_numeric( $value ) ) {
			return '';
		}

		return number_format_i18n( (float) $value, 1 ) . '%';
	}

	/**
	 * Format used/max quota counts. -1 means unlimited.
	 *
	 * @param mixed $used Current usage.
	 * @param mixed $max  Plan cap.
	 * @return string
	 */
	public static function format_quota_count( $used, $max = null ) {
		if ( ! is_numeric( $used ) ) {
			return '—';
		}

		$used_label = number_format_i18n( (int) $used );
		if ( ! is_numeric( $max ) ) {
			return $used_label;
		}

		$max = (int) $max;
		if ( $max < 0 ) {
			/* translators: %s: current usage count */
			return sprintf( __( '%s (unlimited)', 'wp-qurl' ), $used_label );
		}

		return $used_label . ' / ' . number_format_i18n( $max );
	}

	/**
	 * Enforce the per-actor daily qURL limit for the frontend context.
	 *
	 * @param string $actor_id   User ID or guest actor identifier.
	 * @param string $target_url Target URL.
	 * @return true|\WP_Error
	 */
	public static function check_rate_limit( $actor_id, $target_url ) {
		$limit = (int) Settings::get( 'frontend_mint_daily_limit', 10 );
		if ( $limit <= 0 ) {
			return true;
		}

		$key   = self::rate_limit_key( $actor_id, $target_url );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new \WP_Error(
				'wp_qurl_rate_limit',
				__( 'Daily limit reached. Try again tomorrow.', 'wp-qurl' ),
				array( 'status' => 429 )
			);
		}

		return true;
	}

	/**
	 * Record a frontend qURL creation against the daily rate limit.
	 *
	 * @param string $actor_id   User ID or guest actor identifier.
	 * @param string $target_url Target URL.
	 */
	public static function record_rate_limit( $actor_id, $target_url ) {
		$limit = (int) Settings::get( 'frontend_mint_daily_limit', 10 );
		if ( $limit <= 0 ) {
			return;
		}

		$key   = self::rate_limit_key( $actor_id, $target_url );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, DAY_IN_SECONDS );
	}

	/**
	 * Build a transient key for rate limiting.
	 *
	 * @param string $actor_id   User ID or guest actor identifier.
	 * @param string $target_url Target URL.
	 * @return string
	 */
	private static function rate_limit_key( $actor_id, $target_url ) {
		$actor_id = sanitize_key( (string) $actor_id );

		return 'wp_qurl_mint_rate_' . $actor_id . '_' . md5( self::normalize_target_url( $target_url ) ) . '_' . gmdate( 'Ymd' );
	}

	/**
	 * Resolve the rate-limit actor for a request.
	 *
	 * @param array $args Prepared arguments.
	 * @return string
	 */
	public static function get_rate_limit_actor( array $args ) {
		if ( ! empty( $args['created_by'] ) ) {
			return (string) (int) $args['created_by'];
		}

		if ( ! empty( $args['meta']['guest_key'] ) ) {
			return 'guest_' . sanitize_key( (string) $args['meta']['guest_key'] );
		}

		$remote_addr = ! empty( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: 'unknown';
		return 'guest_' . md5( $remote_addr );
	}

	/**
	 * Whether a qURL's stored meta marks it as created by an anonymous visitor.
	 *
	 * `guest_mint` is the flag written by versions before 1.6.0.
	 *
	 * @param mixed $meta Stored meta.
	 * @return bool
	 */
	public static function is_visitor_meta( $meta ) {
		return is_array( $meta ) && ( ! empty( $meta['visitor'] ) || ! empty( $meta['guest_mint'] ) );
	}

	/**
	 * Cookie name used to identify anonymous visitors.
	 */
	const GUEST_COOKIE_NAME = 'wp_qurl_guest';

	/**
	 * Get the current visitor guest key from cookie.
	 *
	 * @return string
	 */
	public static function get_guest_key() {
		if ( empty( $_COOKIE[ self::GUEST_COOKIE_NAME ] ) ) {
			return '';
		}

		$key = sanitize_text_field( wp_unslash( $_COOKIE[ self::GUEST_COOKIE_NAME ] ) );

		return preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '';
	}

	/**
	 * Ensure an anonymous visitor has a persistent guest key cookie.
	 *
	 * @return string
	 */
	public static function ensure_guest_key() {
		$key = self::get_guest_key();
		if ( '' !== $key ) {
			return $key;
		}

		$key = bin2hex( random_bytes( 16 ) );

		if ( ! headers_sent() ) {
			setcookie(
				self::GUEST_COOKIE_NAME,
				$key,
				array(
					'expires'  => time() + YEAR_IN_SECONDS,
					'path'     => COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}

		$_COOKIE[ self::GUEST_COOKIE_NAME ] = $key;

		return $key;
	}

	/**
	 * Get a user's active frontend qURL for a target URL.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $target_url Target URL.
	 * @return object|null
	 */
	public static function get_user_active_qurl( $user_id, $target_url ) {
		$qurl = Database::get_user_active_qurl_for_target( $user_id, self::normalize_target_url( $target_url ) );
		if ( ! $qurl ) {
			return null;
		}

		$meta = is_array( $qurl->meta ) ? $qurl->meta : array();
		if ( isset( $meta['context'] ) && self::CONTEXT_FRONTEND_BLOCK !== $meta['context'] ) {
			return null;
		}
		if ( ! empty( $qurl->expires_at ) ) {
			$expires_at = self::parse_api_datetime( $qurl->expires_at );
			if ( null === $expires_at || $expires_at < time() ) {
				return null;
			}
		}

		return $qurl;
	}

	/**
	 * Get a visitor's active frontend qURL for a target URL.
	 *
	 * @param string $guest_key  Anonymous visitor identifier.
	 * @param string $target_url Target URL.
	 * @return object|null
	 */
	public static function get_guest_active_qurl( $guest_key, $target_url ) {
		$qurl = Database::get_guest_active_qurl_for_target( $guest_key, self::normalize_target_url( $target_url ) );
		if ( ! $qurl ) {
			return null;
		}

		$meta = is_array( $qurl->meta ) ? $qurl->meta : array();
		if ( ! self::is_visitor_meta( $meta ) ) {
			return null;
		}

		if ( ! empty( $qurl->expires_at ) ) {
			$expires_at = self::parse_api_datetime( $qurl->expires_at );
			if ( null === $expires_at || $expires_at < time() ) {
				return null;
			}
		}

		return $qurl;
	}

	/**
	 * Whether an API error means the resource can no longer be used:
	 * it was revoked, closed, or never existed for this account.
	 *
	 * @param mixed $error Possible WP_Error.
	 * @return bool
	 */
	public static function is_resource_gone( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$status = Api_Client::error_status( $error );
		$code   = Api_Client::error_code( $error );

		if ( in_array( $status, array( 404, 410 ), true ) ) {
			return true;
		}

		return in_array( $code, array( 'resource_not_found', 'not_found', 'revoked', 'gone' ), true );
	}

	/**
	 * Whether a failed revoke still leaves the qURL or resource without access.
	 *
	 * - 404 / 410: it no longer exists.
	 * - 409: the qURL's status does not support revocation (consumed, expired).
	 * - 503 `revocation_pending`: the revocation is saved and enforcement is
	 *   still being applied. Any other 503 changed nothing and is a failure.
	 *
	 * @param mixed $error Possible WP_Error.
	 * @return bool
	 */
	public static function is_revoked_already( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$status = Api_Client::error_status( $error );
		$code   = Api_Client::error_code( $error );

		if ( in_array( $status, array( 404, 409, 410 ), true ) ) {
			return true;
		}

		return 'revocation_pending' === $code;
	}

	/**
	 * Candidate path IDs for a resource: CRID first, public key as fallback.
	 *
	 * Older resources can lack a CRID; LayerV accepts their `resource_id`
	 * public key in the same path position.
	 *
	 * @param string $crid        CRID.
	 * @param string $resource_id Public key.
	 * @return string[]
	 */
	private static function path_ids( $crid, $resource_id ) {
		$ids = array();
		foreach ( array( $crid, $resource_id ) as $id ) {
			$id = sanitize_text_field( (string) $id );
			if ( $id && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Call LayerV with each path ID until one answers.
	 *
	 * Only a 400 or 404 moves on to the next ID; any other answer is final.
	 *
	 * @param callable $callback Receives one path ID.
	 * @param array    $ids      Candidate IDs.
	 * @return mixed|\WP_Error Result of the last call.
	 */
	private static function with_path_ids( callable $callback, array $ids ) {
		$result = new \WP_Error( 'wp_qurl_invalid_resource', __( 'A CRID is required.', 'wp-qurl' ) );

		foreach ( $ids as $id ) {
			$result = $callback( $id );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}

			if ( ! in_array( Api_Client::error_status( $result ), array( 400, 404 ), true ) ) {
				return $result;
			}
		}

		return $result;
	}

	/**
	 * Revoke one qURL. Its live sessions end; other qURLs of the resource keep working.
	 *
	 * @param int $local_id Local row ID.
	 * @return true|\WP_Error
	 */
	public static function revoke_qurl( $local_id ) {
		$qurl = Database::get_qurl( absint( $local_id ) );
		if ( ! $qurl ) {
			return new \WP_Error( 'wp_qurl_not_found', __( 'No qURL found to revoke.', 'wp-qurl' ) );
		}

		$api    = new Api_Client();
		$result = self::with_path_ids(
			static function ( $id ) use ( $api, $qurl ) {
				return $api->revoke_qurl( $id, $qurl->qurl_id );
			},
			self::path_ids( $qurl->crid, $qurl->resource_id )
		);

		if ( is_wp_error( $result ) && ! self::is_revoked_already( $result ) ) {
			return $result;
		}

		Database::mark_qurls( '', $qurl->qurl_id, 'revoked' );

		/**
		 * Fires after a qURL is revoked.
		 *
		 * @param object $qurl Local qURL row.
		 */
		do_action( 'wp_qurl_revoked', $qurl );

		return true;
	}

	/**
	 * Revoke a resource and all its qURLs.
	 *
	 * A page that was registered as this resource stays protected; it gets a
	 * new resource and CRID the next time a qURL is created for it.
	 *
	 * @param string $resource_id CRID or resource public key.
	 * @return true|\WP_Error
	 */
	public static function revoke_resource( $resource_id ) {
		$resource_id = sanitize_text_field( (string) $resource_id );
		$ids         = self::path_ids( Database::path_id( $resource_id ), $resource_id );
		if ( ! $ids ) {
			return new \WP_Error( 'wp_qurl_invalid_resource', __( 'A CRID is required.', 'wp-qurl' ) );
		}

		$api    = new Api_Client();
		$result = self::with_path_ids(
			static function ( $id ) use ( $api ) {
				return $api->revoke_resource( $id );
			},
			$ids
		);

		if ( is_wp_error( $result ) && ! self::is_revoked_already( $result ) ) {
			return $result;
		}

		foreach ( $ids as $id ) {
			Database::mark_qurls( $id, '', 'revoked' );

			foreach ( Page_Meta::page_ids_for_crid( $id ) as $page_id ) {
				Page_Meta::forget_resource( $page_id );
				Origin::clear( $page_id );
			}
		}

		/**
		 * Fires after a resource and all its qURLs are revoked.
		 *
		 * @param string $crid CRID or resource public key.
		 */
		do_action( 'wp_qurl_resource_revoked', $ids[0] );

		return true;
	}

	/**
	 * Extend one qURL's expiration (PATCH with `extend_by`).
	 *
	 * The shared link stays the same. Sessions that are already open keep
	 * their original lifetime.
	 *
	 * @param int    $local_id  Local row ID.
	 * @param string $extend_by Duration such as 24h or 7d.
	 * @return true|\WP_Error
	 */
	public static function extend_qurl( $local_id, $extend_by ) {
		$qurl      = Database::get_qurl( absint( $local_id ) );
		$extend_by = sanitize_text_field( (string) $extend_by );

		if ( ! $qurl ) {
			return new \WP_Error( 'wp_qurl_not_found', __( 'No qURL found to extend.', 'wp-qurl' ) );
		}

		$seconds = self::parse_duration( $extend_by );
		if ( $seconds < MINUTE_IN_SECONDS || $seconds > 30 * DAY_IN_SECONDS ) {
			return new \WP_Error( 'wp_qurl_invalid_duration', __( 'Extend by between 1 minute and 30 days.', 'wp-qurl' ) );
		}

		$api    = new Api_Client();
		$result = self::with_path_ids(
			static function ( $id ) use ( $api, $qurl, $extend_by ) {
				return $api->update_qurl( $id, $qurl->qurl_id, array( 'extend_by' => $extend_by ) );
			},
			self::path_ids( $qurl->crid, $qurl->resource_id )
		);

		if ( is_wp_error( $result ) ) {
			// A consumed, revoked or expired qURL cannot be updated.
			if ( 409 === Api_Client::error_status( $result ) && 'revoked' === Api_Client::error_code( $result ) ) {
				return new \WP_Error(
					'wp_qurl_not_active',
					__( 'This qURL is no longer active, so it cannot be extended. Create a new qURL instead.', 'wp-qurl' )
				);
			}
			return $result;
		}

		$expires_at = is_array( $result ) ? self::format_storage_datetime( $result['expires_at'] ?? '' ) : null;
		if ( $expires_at ) {
			Database::update_qurl(
				$qurl->id,
				array(
					'expires_at' => $expires_at,
					'status'     => 'active',
				)
			);
		}

		return true;
	}

	/**
	 * Bring local qURL rows of a resource in step with LayerV.
	 *
	 * Status, expiry and label come from LayerV's per-qURL summaries, so the
	 * admin screens stay correct even when a webhook was missed.
	 *
	 * @param string $resource_id CRID or resource public key.
	 * @param array  $summaries   QurlSummary list from LayerV.
	 * @return int Rows updated.
	 */
	public static function apply_qurl_summaries( $resource_id, array $summaries ) {
		$updated = 0;

		foreach ( $summaries as $summary ) {
			if ( ! is_array( $summary ) || empty( $summary['qurl_id'] ) ) {
				continue;
			}

			$local = Database::get_qurl_by_qurl_id( $summary['qurl_id'] );
			if ( ! $local ) {
				continue;
			}

			$changes = array();
			$status  = sanitize_key( $summary['status'] ?? '' );
			if ( in_array( $status, array( 'active', 'consumed', 'expired', 'revoked' ), true ) && $status !== $local->status ) {
				$changes['status'] = $status;
			}

			$expires_at = self::format_storage_datetime( $summary['expires_at'] ?? '' );
			if ( $expires_at && $expires_at !== $local->expires_at ) {
				$changes['expires_at'] = $expires_at;
			}

			if ( isset( $summary['label'] ) && is_string( $summary['label'] ) && '' !== $summary['label'] && $summary['label'] !== $local->label ) {
				$changes['label'] = sanitize_text_field( $summary['label'] );
			}

			if ( $changes && Database::update_qurl( $local->id, $changes ) ) {
				++$updated;
			}
		}

		return $updated;
	}
}
