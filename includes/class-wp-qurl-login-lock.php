<?php
/**
 * Secure WP: open the WordPress sign-in screen only through a qURL.
 *
 * LayerV serves a qURL from its own address and forwards each request to the
 * resource's target URL with the resource's origin header. Signing in through
 * that address cannot work: WordPress's login cookie would belong to LayerV's
 * address, not this site. So the qURL opens a hidden gate instead:
 *
 * 1. The visitor opens a login qURL. LayerV forwards the request to the gate
 *    with the gate resource's origin header.
 * 2. The gate checks the header and hands the browser a one-time pass that
 *    lasts two minutes, then sends it to this site's wp-login.php.
 * 3. wp-login.php accepts the pass once and sets a short-lived sign-in cookie
 *    on this site. The visitor signs in as usual.
 * 4. While the lock is on, a visitor who is not signed in and has no sign-in
 *    cookie gets the theme's 404 page from wp-login.php.
 *
 * The lock never touches existing sessions. It is off until the site owner
 * has registered the gate, created a login qURL, saved a recovery code and
 * reached the sign-in screen through the gate.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Sign-in lock, gate and recovery.
 */
class Login_Lock {

	/**
	 * Option: configuration and gate secret. Autoloaded: read on sign-in requests.
	 */
	const OPTION = 'wp_qurl_login_lock';

	/**
	 * Option: recent activity shown on the Secure WP screen.
	 */
	const ACTIVITY_OPTION = 'wp_qurl_login_lock_activity';

	/**
	 * Constant that turns the lock off from wp-config.php.
	 */
	const DISABLE_CONSTANT = 'WP_QURL_DISABLE_LOGIN_LOCK';

	/**
	 * Sign-in cookie set after a pass or recovery code is accepted.
	 */
	const PASS_COOKIE = 'wp_qurl_login_pass';

	/**
	 * Query argument carrying a one-time pass from the gate to wp-login.php.
	 */
	const PASS_ARG = 'wp_qurl_pass';

	/**
	 * Query argument carrying a recovery code to wp-login.php.
	 */
	const RECOVERY_ARG = 'wp_qurl_recovery';

	/**
	 * Transient prefix for issued passes (keyed by a hash of the pass).
	 */
	const PASS_TRANSIENT_PREFIX = 'wp_qurl_lock_pass_';

	/**
	 * Transient counting failed recovery attempts.
	 */
	const RECOVERY_FAILURES_TRANSIENT = 'wp_qurl_lock_recovery_failures';

	/**
	 * Seconds a pass stays valid between the gate and wp-login.php.
	 */
	const PASS_TTL = 120;

	/**
	 * Default minutes the sign-in cookie lasts.
	 */
	const DEFAULT_COOKIE_MINUTES = 15;

	/**
	 * Seconds a successful test counts towards turning the lock on.
	 */
	const TEST_VALID_FOR = 3600;

	/**
	 * Failed recovery attempts allowed per hour, from any address.
	 */
	const RECOVERY_MAX_FAILURES = 10;

	/**
	 * Login qURL lifetimes offered (LayerV allows at most 30 days).
	 */
	const QURL_LIFETIMES = array( '1d', '7d', '30d' );

	/**
	 * Register front-end hooks.
	 */
	public function init() {
		// After core's own wp_loaded work, so block themes can find their 404 template.
		add_action( 'wp_loaded', array( $this, 'route_request' ), 11 );
		add_action( 'init', array( $this, 'maybe_remove_admin_shortcuts' ) );
		add_filter( 'logout_redirect', array( $this, 'filter_logout_redirect' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'clear_pass_cookie' ) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Configuration
	 * ------------------------------------------------------------------
	 */

	/**
	 * Default configuration.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'          => false,
			'enabled_at'       => 0,
			'enabled_by'       => 0,
			'crid'             => '',
			'gate_slug'        => '',
			'target'           => '',
			'secret'           => '',
			'previous'         => array(),
			'synced'           => '',
			'recovery_hash'    => '',
			'recovery_created' => 0,
			'recovery_saved'   => false,
			'test_passed_at'   => 0,
			'cookie_minutes'   => self::DEFAULT_COOKIE_MINUTES,
			'block_xmlrpc'     => true,
		);
	}

	/**
	 * Current configuration.
	 *
	 * @return array
	 */
	public static function config() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array();

		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Save configuration changes.
	 *
	 * @param array $changes Keys from defaults().
	 */
	public static function save_config( array $changes ) {
		update_option(
			self::OPTION,
			array_merge( self::config(), array_intersect_key( $changes, self::defaults() ) ),
			true
		);
	}

	/**
	 * Whether wp-config.php turns the lock off.
	 *
	 * @return bool
	 */
	public static function is_disabled_by_constant() {
		return defined( self::DISABLE_CONSTANT ) && constant( self::DISABLE_CONSTANT );
	}

	/**
	 * Whether the lock is on and enforced.
	 *
	 * @return bool
	 */
	public static function is_active() {
		$config = self::config();
		return ! empty( $config['enabled'] ) && ! self::is_disabled_by_constant();
	}

	/**
	 * Gate address registered as the LayerV resource's target URL.
	 *
	 * @param array|null $config Configuration, or null to read it.
	 * @return string Empty until a gate slug exists.
	 */
	public static function gate_url( $config = null ) {
		$config = null === $config ? self::config() : $config;
		if ( '' === $config['gate_slug'] ) {
			return '';
		}

		return untrailingslashit( home_url( '/' . $config['gate_slug'] ) );
	}

	/**
	 * This site's own sign-in address, without query arguments.
	 *
	 * @return string
	 */
	public static function login_url() {
		return site_url( 'wp-login.php', 'login' );
	}

	/**
	 * Whether another plugin moved the sign-in screen. The lock guards
	 * wp-login.php only, so it must not be combined with a login-URL changer.
	 *
	 * @return bool
	 */
	public static function login_url_is_default() {
		$filtered = strtok( (string) wp_login_url(), '?' );
		return untrailingslashit( (string) $filtered ) === untrailingslashit( self::login_url() );
	}

	/*
	 * ------------------------------------------------------------------
	 * Gate resource and origin header secret
	 * ------------------------------------------------------------------
	 */

	/**
	 * Whether the gate is registered and LayerV holds its current secret.
	 *
	 * @param array|null $config Configuration, or null to read it.
	 * @return bool
	 */
	public static function is_synced( $config = null ) {
		$config = null === $config ? self::config() : $config;

		return '' !== $config['crid']
			&& '' !== Origin::decrypt_secret( $config['secret'] )
			&& self::sync_marker( $config ) === $config['synced'];
	}

	/**
	 * Register the gate as a LayerV resource and set its origin header.
	 *
	 * Safe to call again: it only does what is missing.
	 *
	 * @param Api_Client $api   API client.
	 * @param bool       $retry Whether a vanished resource may be registered again.
	 * @return true|\WP_Error
	 */
	public static function register_gate( Api_Client $api, $retry = true ) {
		if ( ! Settings::is_configured() ) {
			return new \WP_Error( 'wp_qurl_not_configured', __( 'Save your LayerV API key under qURLs → Settings first.', 'wp-qurl' ) );
		}

		$config = self::config();
		if ( '' === $config['gate_slug'] ) {
			$config['gate_slug'] = 'qurl-signin-' . strtolower( wp_generate_password( 12, false, false ) );
			self::save_config( array( 'gate_slug' => $config['gate_slug'] ) );
		}

		$target = self::gate_url( $config );
		if ( 'https' !== strtolower( (string) wp_parse_url( $target, PHP_URL_SCHEME ) ) ) {
			return new \WP_Error( 'wp_qurl_invalid_url', __( 'The sign-in lock needs this site to use https://.', 'wp-qurl' ) );
		}

		// A changed site address means the resource points at the old gate.
		if ( '' !== $config['crid'] && $config['target'] !== $target ) {
			$config['crid'] = '';
			self::save_config( array( 'crid' => '' ) );
		}

		if ( '' === $config['crid'] ) {
			$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$resource = $api->create_resource(
				array(
					'type'       => 'url',
					'target_url' => $target,
					/* translators: %s: site host name */
					'name'       => Service::resource_name( sprintf( __( 'Sign in to %s', 'wp-qurl' ), $host ), $target ),
				)
			);

			if ( is_wp_error( $resource ) ) {
				return $resource;
			}

			$crid = is_array( $resource ) ? sanitize_text_field( $resource['crid'] ?? ( $resource['resource_id'] ?? '' ) ) : '';
			if ( '' === $crid ) {
				return new \WP_Error( 'wp_qurl_unexpected_response', __( 'LayerV did not return a CRID for the sign-in gate. Try again.', 'wp-qurl' ) );
			}

			self::save_config(
				array(
					'crid'   => $crid,
					'target' => $target,
				)
			);
		}

		if ( self::is_synced() ) {
			return true;
		}

		$synced = self::sync_secret( $api );
		if ( is_wp_error( $synced ) && $retry && Service::is_resource_gone( $synced ) ) {
			self::save_config( array( 'crid' => '' ) );
			return self::register_gate( $api, false );
		}

		return $synced;
	}

	/**
	 * Set or rotate the gate's origin header secret on LayerV.
	 *
	 * The new secret is accepted locally before LayerV is told, and the old
	 * one stays valid for a short grace period.
	 *
	 * @param Api_Client $api API client.
	 * @return true|\WP_Error
	 */
	public static function sync_secret( Api_Client $api ) {
		$config = self::config();
		if ( '' === $config['crid'] ) {
			return new \WP_Error( 'wp_qurl_not_registered', __( 'Register the sign-in gate first.', 'wp-qurl' ) );
		}

		$secret    = Origin::generate_secret();
		$encrypted = Crypto::encrypt( $secret );
		if ( '' === $encrypted ) {
			return new \WP_Error( 'wp_qurl_store_failed', __( 'The gate secret could not be stored. Check that OpenSSL is available.', 'wp-qurl' ) );
		}

		$previous = array();
		if ( '' !== $config['secret'] ) {
			$previous = array(
				'secret' => $config['secret'],
				'until'  => time() + Origin::ROTATION_GRACE,
				'synced' => $config['synced'],
			);
		}

		self::save_config(
			array(
				'secret'   => $encrypted,
				'previous' => $previous,
				'synced'   => '',
			)
		);

		$result = $api->update_resource(
			$config['crid'],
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
				self::save_config(
					array(
						'secret'   => $previous ? $previous['secret'] : '',
						'synced'   => $previous ? $previous['synced'] : '',
						'previous' => array(),
					)
				);
			}
			return $result;
		}

		self::save_config( array( 'synced' => self::sync_marker( self::config() ) ) );

		return true;
	}

	/**
	 * Secrets the gate accepts: the current one, and the previous one while
	 * its grace period lasts.
	 *
	 * @param array $config Configuration.
	 * @return string[]
	 */
	private static function accepted_secrets( array $config ) {
		$secrets = array( Origin::decrypt_secret( $config['secret'] ) );

		$previous = $config['previous'];
		if ( is_array( $previous ) && ! empty( $previous['secret'] ) && (int) ( $previous['until'] ?? 0 ) > time() ) {
			$secrets[] = Origin::decrypt_secret( $previous['secret'] );
		}

		return array_values( array_filter( $secrets ) );
	}

	/**
	 * Marker stored once LayerV holds the current secret for this gate.
	 *
	 * @param array $config Configuration.
	 * @return string
	 */
	private static function sync_marker( array $config ) {
		return $config['crid'] . '|' . strtolower( Origin::header_name() ) . '|' . self::gate_url( $config );
	}

	/*
	 * ------------------------------------------------------------------
	 * Login qURLs
	 * ------------------------------------------------------------------
	 */

	/**
	 * Create a reusable login qURL for the gate.
	 *
	 * @param Api_Client $api        API client.
	 * @param string     $label      Label shown in lists.
	 * @param string     $expires_in One of QURL_LIFETIMES.
	 * @return array|\WP_Error `qurl_link`, `qurl_id`, `expires_at`.
	 */
	public static function create_login_qurl( Api_Client $api, $label, $expires_in ) {
		$config = self::config();
		if ( ! self::is_synced( $config ) ) {
			return new \WP_Error( 'wp_qurl_not_registered', __( 'Register the sign-in gate first.', 'wp-qurl' ) );
		}

		if ( ! in_array( $expires_in, self::QURL_LIFETIMES, true ) ) {
			$expires_in = '30d';
		}

		$label = sanitize_text_field( (string) $label );
		if ( '' === $label ) {
			$user = wp_get_current_user();
			/* translators: %s: user login name */
			$label = sprintf( __( 'Sign-in for %s', 'wp-qurl' ), $user->exists() ? $user->user_login : __( 'site owner', 'wp-qurl' ) );
		}

		$result = $api->create_qurl(
			$config['crid'],
			array(
				'expires_in'   => $expires_in,
				'one_time_use' => false,
				'label'        => function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 100 ) : substr( $label, 0, 100 ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$link = is_array( $result ) ? esc_url_raw( (string) ( $result['qurl_link'] ?? '' ) ) : '';
		if ( '' === $link ) {
			return new \WP_Error( 'wp_qurl_unexpected_response', __( 'LayerV did not return a login qURL. Try again.', 'wp-qurl' ) );
		}

		return array(
			'qurl_link'  => $link,
			'qurl_id'    => sanitize_text_field( (string) ( $result['qurl_id'] ?? '' ) ),
			'expires_at' => sanitize_text_field( (string) ( $result['expires_at'] ?? '' ) ),
		);
	}

	/**
	 * Login qURLs of the gate, as LayerV reports them.
	 *
	 * Also remembers when the soonest active one expires, for the reminder
	 * shown on other admin screens.
	 *
	 * @param Api_Client $api API client.
	 * @return array|\WP_Error List of QurlSummary.
	 */
	public static function list_login_qurls( Api_Client $api ) {
		$config = self::config();
		if ( '' === $config['crid'] ) {
			return array();
		}

		$qurls = $api->list_qurls( $config['crid'], 2 );
		if ( is_wp_error( $qurls ) ) {
			return $qurls;
		}

		$qurls  = is_array( $qurls ) ? array_values( array_filter( $qurls, 'is_array' ) ) : array();
		$active = 0;
		$soon   = 0;
		foreach ( $qurls as $qurl ) {
			if ( 'active' !== ( $qurl['status'] ?? '' ) ) {
				continue;
			}
			++$active;
			$expires = Service::parse_api_datetime( $qurl['expires_at'] ?? '' );
			if ( $expires && ( 0 === $soon || $expires > $soon ) ) {
				// The latest expiry is what keeps the owner able to sign in.
				$soon = $expires;
			}
		}

		self::record(
			'login_qurls',
			array(
				'active'        => $active,
				'latest_expiry' => $soon,
			),
			false
		);

		return $qurls;
	}

	/**
	 * Extend a login qURL to expire 30 days from now.
	 *
	 * @param Api_Client $api     API client.
	 * @param string     $qurl_id qURL ID.
	 * @return true|\WP_Error
	 */
	public static function extend_login_qurl( Api_Client $api, $qurl_id ) {
		$config = self::config();
		if ( '' === $config['crid'] || ! self::is_qurl_id( $qurl_id ) ) {
			return new \WP_Error( 'wp_qurl_not_found', __( 'No login qURL found to extend.', 'wp-qurl' ) );
		}

		$result = $api->update_qurl(
			$config['crid'],
			$qurl_id,
			array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 30 * DAY_IN_SECONDS - HOUR_IN_SECONDS ) )
		);

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Revoke a login qURL.
	 *
	 * @param Api_Client $api     API client.
	 * @param string     $qurl_id qURL ID.
	 * @return true|\WP_Error
	 */
	public static function revoke_login_qurl( Api_Client $api, $qurl_id ) {
		$config = self::config();
		if ( '' === $config['crid'] || ! self::is_qurl_id( $qurl_id ) ) {
			return new \WP_Error( 'wp_qurl_not_found', __( 'No login qURL found to revoke.', 'wp-qurl' ) );
		}

		$result = $api->revoke_qurl( $config['crid'], $qurl_id );
		if ( is_wp_error( $result ) && ! Service::is_revoked_already( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Whether a value looks like a LayerV qURL ID.
	 *
	 * @param mixed $qurl_id Value.
	 * @return bool
	 */
	public static function is_qurl_id( $qurl_id ) {
		return is_string( $qurl_id ) && 1 === preg_match( '/^q_[A-Za-z0-9]{6,40}$/', $qurl_id );
	}

	/*
	 * ------------------------------------------------------------------
	 * Recovery code
	 * ------------------------------------------------------------------
	 */

	/**
	 * Create a new recovery code, replacing any earlier one.
	 *
	 * @return string The code, shown once. Only a hash is stored.
	 */
	public static function new_recovery_code() {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$groups   = array();
		for ( $group = 0; $group < 4; $group++ ) {
			$chunk = '';
			for ( $i = 0; $i < 5; $i++ ) {
				$chunk .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
			}
			$groups[] = $chunk;
		}

		$code = implode( '-', $groups );

		self::save_config(
			array(
				'recovery_hash'    => wp_hash_password( self::normalize_code( $code ) ),
				'recovery_created' => time(),
				'recovery_saved'   => false,
			)
		);

		return $code;
	}

	/**
	 * Normalize a recovery code as typed: case and separators do not matter.
	 *
	 * @param mixed $code Code.
	 * @return string
	 */
	public static function normalize_code( $code ) {
		return is_string( $code ) ? strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $code ) ) : '';
	}

	/**
	 * Sign-in address that uses a recovery code.
	 *
	 * @param string $code Recovery code.
	 * @return string
	 */
	public static function recovery_url( $code ) {
		return add_query_arg( self::RECOVERY_ARG, rawurlencode( $code ), self::login_url() );
	}

	/*
	 * ------------------------------------------------------------------
	 * Turning the lock on and off
	 * ------------------------------------------------------------------
	 */

	/**
	 * What still stands in the way of turning the lock on.
	 *
	 * @return string[] Empty when the lock may be turned on.
	 */
	public static function enable_blockers() {
		$config   = self::config();
		$blockers = array();

		if ( self::is_disabled_by_constant() ) {
			$blockers[] = sprintf(
				/* translators: %s: constant name */
				__( '%s is set in wp-config.php. Remove it first.', 'wp-qurl' ),
				self::DISABLE_CONSTANT
			);
		}
		if ( ! self::login_url_is_default() ) {
			$blockers[] = __( 'Another plugin changes the sign-in address. Turn that feature off first: the lock guards wp-login.php.', 'wp-qurl' );
		}
		if ( ! self::is_synced( $config ) ) {
			$blockers[] = __( 'Register the sign-in gate with LayerV (step 1).', 'wp-qurl' );
		}
		if ( '' === $config['recovery_hash'] || empty( $config['recovery_saved'] ) ) {
			$blockers[] = __( 'Create a recovery code and confirm you saved it (step 3).', 'wp-qurl' );
		}
		if ( (int) $config['test_passed_at'] < time() - self::TEST_VALID_FOR ) {
			$blockers[] = __( 'Reach the sign-in screen through your login qURL in a private window, within the last hour (step 4).', 'wp-qurl' );
		}

		return $blockers;
	}

	/**
	 * Turn the lock on.
	 *
	 * @return true|\WP_Error
	 */
	public static function enable() {
		$blockers = self::enable_blockers();
		if ( $blockers ) {
			return new \WP_Error( 'wp_qurl_lock_not_ready', implode( ' ', $blockers ) );
		}

		self::save_config(
			array(
				'enabled'    => true,
				'enabled_at' => time(),
				'enabled_by' => get_current_user_id(),
			)
		);

		/**
		 * Fires after the sign-in lock is turned on.
		 *
		 * @param int $user_id User who turned it on.
		 */
		do_action( 'wp_qurl_login_lock_enabled', get_current_user_id() );

		return true;
	}

	/**
	 * Turn the lock off.
	 */
	public static function disable() {
		self::save_config( array( 'enabled' => false ) );

		/**
		 * Fires after the sign-in lock is turned off from the Secure WP screen.
		 *
		 * @param int $user_id User who turned it off.
		 */
		do_action( 'wp_qurl_login_lock_disabled', get_current_user_id() );
	}

	/*
	 * ------------------------------------------------------------------
	 * Request handling
	 * ------------------------------------------------------------------
	 */

	/**
	 * Route gate, sign-in and XML-RPC requests.
	 */
	public function route_request() {
		if ( self::is_disabled_by_constant() ) {
			return;
		}

		$config = self::config();

		if ( self::is_gate_request( $config ) ) {
			$this->handle_gate( $config );
			return;
		}

		if ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			$this->handle_login( $config );
			return;
		}

		if ( ! empty( $config['enabled'] ) && ! empty( $config['block_xmlrpc'] ) && defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			self::record( 'blocked', array( 'what' => 'xmlrpc' ) );
			self::no_cache();
			status_header( 404 );
			exit;
		}
	}

	/**
	 * Whether this request is for the gate address.
	 *
	 * @param array $config Configuration.
	 * @return bool
	 */
	private static function is_gate_request( array $config ) {
		if ( '' === $config['gate_slug'] || '' === $config['crid'] || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$path = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$gate = wp_parse_url( self::gate_url( $config ), PHP_URL_PATH );

		return is_string( $path ) && is_string( $gate )
			&& untrailingslashit( rawurldecode( $path ) ) === untrailingslashit( $gate );
	}

	/**
	 * Gate: hand a request LayerV forwarded a one-time pass to wp-login.php.
	 *
	 * Anything else gets the same 404 as an address that does not exist.
	 *
	 * @param array $config Configuration.
	 */
	private function handle_gate( array $config ) {
		self::no_cache();

		if ( ! Origin::request_matches( self::accepted_secrets( $config ) ) ) {
			self::record( 'gate_refused', array( 'reason' => Origin::request_has_header() ? 'header_mismatch' : 'no_header' ) );
			$this->send_not_found();
		}

		if ( 'GET' !== self::request_method() ) {
			// Only a page load gets a pass; LayerV may probe with HEAD.
			status_header( 204 );
			exit;
		}

		$pass = bin2hex( random_bytes( 32 ) );
		set_transient( self::PASS_TRANSIENT_PREFIX . hash( 'sha256', $pass ), time(), self::PASS_TTL );
		self::record( 'pass_issued' );

		$this->send_handoff( add_query_arg( self::PASS_ARG, $pass, self::login_url() ) );
	}

	/**
	 * Decide what a wp-login.php request gets.
	 *
	 * @param array $config Configuration.
	 */
	private function handle_login( array $config ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Passes and codes are their own proof; nothing changes for the visitor without one.
		if ( isset( $_GET[ self::PASS_ARG ] ) ) {
			$this->redeem_pass( $config, sanitize_text_field( wp_unslash( $_GET[ self::PASS_ARG ] ) ) );
		}

		if ( empty( $config['enabled'] ) || is_user_logged_in() ) {
			return;
		}

		if ( isset( $_GET[ self::RECOVERY_ARG ] ) ) {
			$this->redeem_recovery( $config, sanitize_text_field( wp_unslash( $_GET[ self::RECOVERY_ARG ] ) ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( self::has_valid_pass_cookie() || self::is_public_action() ) {
			return;
		}

		/**
		 * Filter whether a sign-in request without a pass may see wp-login.php.
		 *
		 * @param bool $allow Default false.
		 */
		if ( apply_filters( 'wp_qurl_login_lock_allow_request', false ) ) {
			return;
		}

		self::record( 'blocked', array( 'what' => 'login' ) );
		$this->send_not_found();
	}

	/**
	 * Accept a one-time pass from the gate, set the sign-in cookie and load
	 * a clean wp-login.php.
	 *
	 * @param array  $config Configuration.
	 * @param string $pass   Pass from the URL.
	 */
	private function redeem_pass( array $config, $pass ) {
		$issued = false;
		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $pass ) ) {
			$key    = self::PASS_TRANSIENT_PREFIX . hash( 'sha256', $pass );
			$issued = get_transient( $key );
			delete_transient( $key );
		}

		// A pass arriving through LayerV's address would set the cookie there,
		// where it is useless: the redirect from the gate was rewritten.
		$via_proxy = false !== $issued && Origin::request_matches( self::accepted_secrets( $config ) );

		if ( false === $issued || $via_proxy ) {
			self::record( 'pass_rejected', array( 'reason' => $via_proxy ? 'via_proxy' : 'expired' ) );
			if ( ! empty( $config['enabled'] ) && ! is_user_logged_in() ) {
				$this->send_not_found();
			}
			wp_safe_redirect( self::login_url() );
			exit;
		}

		self::set_pass_cookie( $config );
		self::record( 'pass_redeemed' );
		self::save_config( array( 'test_passed_at' => time() ) );

		wp_safe_redirect( self::login_url() );
		exit;
	}

	/**
	 * Accept a recovery code once.
	 *
	 * Wrong codes get the same 404 as everything else, and attempts are
	 * limited per hour for the whole site.
	 *
	 * @param array  $config Configuration.
	 * @param string $code   Code from the URL.
	 */
	private function redeem_recovery( array $config, $code ) {
		$failures = (int) get_transient( self::RECOVERY_FAILURES_TRANSIENT );
		if ( $failures >= self::RECOVERY_MAX_FAILURES ) {
			self::record( 'recovery_failed', array( 'reason' => 'too_many' ) );
			$this->send_not_found();
		}

		$code = self::normalize_code( $code );
		if ( '' === $code || '' === $config['recovery_hash'] || ! wp_check_password( $code, $config['recovery_hash'] ) ) {
			set_transient( self::RECOVERY_FAILURES_TRANSIENT, $failures + 1, HOUR_IN_SECONDS );
			self::record( 'recovery_failed', array( 'reason' => 'wrong_code' ) );
			$this->send_not_found();
		}

		// One use only: the owner creates a new one afterwards.
		self::save_config(
			array(
				'recovery_hash'  => '',
				'recovery_saved' => false,
			)
		);
		self::set_pass_cookie( $config );
		self::record( 'recovery_used' );

		wp_safe_redirect( self::login_url() );
		exit;
	}

	/**
	 * Sign-in requests that must keep working without a pass: the password
	 * form of protected posts, and links WordPress emails (password reset,
	 * personal data request confirmation) when their key is valid.
	 *
	 * @return bool
	 */
	private static function is_public_action() {
		// phpcs:disable WordPress.Security.NonceVerification -- Read-only checks of keys WordPress issued.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';

		switch ( $action ) {
			case 'postpass':
				return 'POST' === self::request_method();

			case 'rp':
			case 'resetpass':
				$login = '';
				$key   = '';
				if ( isset( $_GET['key'], $_GET['login'] ) ) {
					$key   = sanitize_text_field( wp_unslash( $_GET['key'] ) );
					$login = sanitize_text_field( wp_unslash( $_GET['login'] ) );
				} else {
					$cookie = 'wp-resetpass-' . COOKIEHASH;
					$value  = isset( $_COOKIE[ $cookie ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) : '';
					if ( 0 < strpos( $value, ':' ) ) {
						list( $login, $key ) = explode( ':', $value, 2 );
					}
				}
				if ( '' === $login || '' === $key ) {
					return false;
				}
				return check_password_reset_key( $key, $login ) instanceof \WP_User;

			case 'confirmaction':
				if ( ! isset( $_GET['request_id'], $_GET['confirm_key'] ) ) {
					return false;
				}
				return true === wp_validate_user_request_key(
					absint( $_GET['request_id'] ),
					sanitize_text_field( wp_unslash( $_GET['confirm_key'] ) )
				);
		}
		// phpcs:enable WordPress.Security.NonceVerification

		return false;
	}

	/**
	 * Send visitors who signed out to the home page: the default destination,
	 * wp-login.php, is a 404 for them while the lock is on.
	 *
	 * @param string $redirect_to           Destination.
	 * @param string $requested_redirect_to Destination asked for in the request.
	 * @return string
	 */
	public function filter_logout_redirect( $redirect_to, $requested_redirect_to = '' ) {
		if ( '' === (string) $requested_redirect_to && self::is_active() ) {
			return home_url( '/' );
		}

		return $redirect_to;
	}

	/**
	 * Stop /login, /admin and /dashboard from pointing visitors who are not
	 * signed in at the sign-in screen while the lock is on.
	 */
	public function maybe_remove_admin_shortcuts() {
		if ( self::is_active() && ! is_user_logged_in() ) {
			remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Sign-in cookie
	 * ------------------------------------------------------------------
	 */

	/**
	 * Set the sign-in cookie on this site.
	 *
	 * @param array $config Configuration.
	 */
	private static function set_pass_cookie( array $config ) {
		$minutes = max( 5, min( 60, (int) $config['cookie_minutes'] ) );

		/**
		 * Filter how long the sign-in cookie lasts, in seconds.
		 *
		 * @param int $lifetime Seconds.
		 */
		$lifetime = max( 60, (int) apply_filters( 'wp_qurl_login_pass_lifetime', $minutes * MINUTE_IN_SECONDS ) );
		$expires  = time() + $lifetime;
		$nonce    = bin2hex( random_bytes( 8 ) );
		$value    = $expires . '.' . $nonce . '.' . self::cookie_mac( $expires, $nonce );

		if ( ! headers_sent() ) {
			setcookie( self::PASS_COOKIE, $value, self::cookie_options( $expires ) );
		}
		$_COOKIE[ self::PASS_COOKIE ] = $value;
	}

	/**
	 * Whether the request carries a valid, unexpired sign-in cookie.
	 *
	 * @return bool
	 */
	public static function has_valid_pass_cookie() {
		if ( empty( $_COOKIE[ self::PASS_COOKIE ] ) || ! is_string( $_COOKIE[ self::PASS_COOKIE ] ) ) {
			return false;
		}

		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ self::PASS_COOKIE ] ) ) );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || (int) $parts[0] < time() ) {
			return false;
		}

		return hash_equals( self::cookie_mac( (int) $parts[0], $parts[1] ), $parts[2] );
	}

	/**
	 * Remove the sign-in cookie, for example once the visitor has signed in.
	 */
	public static function clear_pass_cookie() {
		if ( isset( $_COOKIE[ self::PASS_COOKIE ] ) && ! headers_sent() ) {
			setcookie( self::PASS_COOKIE, '', self::cookie_options( time() - YEAR_IN_SECONDS ) );
		}
		unset( $_COOKIE[ self::PASS_COOKIE ] );
	}

	/**
	 * Cookie attributes: this site only, HTTPS only, not readable by scripts.
	 *
	 * @param int $expires Expiry timestamp.
	 * @return array
	 */
	private static function cookie_options( $expires ) {
		return array(
			'expires'  => $expires,
			'path'     => SITECOOKIEPATH,
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}

	/**
	 * Signature of a sign-in cookie.
	 *
	 * @param int    $expires Expiry timestamp.
	 * @param string $nonce   Random value.
	 * @return string
	 */
	private static function cookie_mac( $expires, $nonce ) {
		return hash_hmac( 'sha256', 'wp_qurl_login_pass|' . (int) $expires . '|' . $nonce, wp_salt( 'secure_auth' ) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Responses and activity
	 * ------------------------------------------------------------------
	 */

	/**
	 * Send the theme's 404 page and stop.
	 */
	private function send_not_found() {
		self::no_cache();
		status_header( 404 );

		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}

		/**
		 * Filter the template used for blocked sign-in requests.
		 *
		 * @param string $template Theme 404 template path, or empty string.
		 */
		$template = (string) apply_filters( 'wp_qurl_login_lock_404_template', (string) get_404_template() );

		if ( '' !== $template && is_readable( $template ) ) {
			include $template;
		} else {
			echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>' . esc_html__( 'Page not found', 'wp-qurl' ) . '</title></head><body><h1>' . esc_html__( 'Page not found', 'wp-qurl' ) . '</h1></body></html>';
		}
		exit;
	}

	/**
	 * Send the small page that moves the browser from LayerV's address to this
	 * site's wp-login.php with its pass.
	 *
	 * @param string $url wp-login.php address with the pass.
	 */
	private function send_handoff( $url ) {
		status_header( 200 );
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'Referrer-Policy: no-referrer' );
		}

		$title = __( 'Continue to sign in', 'wp-qurl' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta http-equiv="refresh" content="0;url=<?php echo esc_url( $url ); ?>">
<title><?php echo esc_html( $title ); ?></title>
</head>
<body>
<p><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $title ); ?></a></p>
<script>window.location.replace(<?php echo wp_json_encode( esc_url_raw( $url ) ); ?>);</script>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Keep caches and search engines away from lock responses.
	 */
	private static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}

		do_action( 'litespeed_control_set_nocache', 'wp-qurl-login-lock' );
	}

	/**
	 * HTTP method of the current request.
	 *
	 * @return string
	 */
	private static function request_method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Remember the latest event of a kind for the Secure WP screen.
	 *
	 * Refusals are written at most once a minute per kind, so a flood of
	 * blocked requests does not write on every request.
	 *
	 * @param string $kind     Event kind.
	 * @param array  $data     Details.
	 * @param bool   $throttle Whether to skip a repeat within a minute.
	 */
	public static function record( $kind, array $data = array(), $throttle = true ) {
		$all = get_option( self::ACTIVITY_OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$previous = isset( $all[ $kind ] ) && is_array( $all[ $kind ] ) ? $all[ $kind ] : array();
		$repeat   = in_array( $kind, array( 'blocked', 'gate_refused', 'recovery_failed', 'pass_rejected' ), true )
			&& isset( $previous['time'] )
			&& time() - (int) $previous['time'] < MINUTE_IN_SECONDS
			&& array_intersect_key( $previous, $data ) === $data;

		if ( $throttle && $repeat ) {
			return;
		}

		$all[ $kind ] = array_merge( array( 'time' => time() ), $data );
		update_option( self::ACTIVITY_OPTION, $all, false );
	}

	/**
	 * Recent activity.
	 *
	 * @return array
	 */
	public static function activity() {
		$all = get_option( self::ACTIVITY_OPTION, array() );
		return is_array( $all ) ? $all : array();
	}
}
