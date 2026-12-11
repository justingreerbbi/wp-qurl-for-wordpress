<?php
/**
 * Plugin settings storage and retrieval.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Manages wp_qurl_settings option.
 */
class Settings {

	/**
	 * Option name in wp_options.
	 */
	const OPTION_KEY = 'wp_qurl_settings';

	/**
	 * Set default settings on first activation.
	 */
	public static function maybe_set_defaults() {
		if ( false !== get_option( self::OPTION_KEY, false ) ) {
			return;
		}

		update_option(
			self::OPTION_KEY,
			array(
				'api_base_url'            => WP_QURL_DEFAULT_API_BASE,
				'api_key'                 => '',
				'default_expires_in'      => '24h',
				'default_session_duration'=> '1h',
				'default_one_time_use'    => false,
				'default_max_sessions'    => 0,
				'enable_webhook_logging'  => true,
				'webhook_secret'          => '',
				'webhook_token'           => wp_generate_password( 24, false ),
				'layerv_webhook_id'       => '',
				'webhook_events'          => Webhook_Manager::DEFAULT_EVENTS,
				'frontend_block_expires_in'       => '24h',
				'frontend_block_session_duration' => '1h',
				'frontend_mint_daily_limit'       => 10,
				'frontend_allowed_hosts'          => '',
				'frontend_mint_roles'             => array( 'subscriber', 'contributor' ),
			)
		);
	}

	/**
	 * Get all settings with defaults applied.
	 *
	 * @return array
	 */
	public static function get_all() {
		$defaults = array(
			'api_base_url'             => WP_QURL_DEFAULT_API_BASE,
			'api_key'                  => '',
			'default_expires_in'       => '24h',
			'default_session_duration' => '1h',
			'default_one_time_use'     => false,
			'default_max_sessions'     => 0,
			'enable_webhook_logging'   => true,
			'webhook_secret'           => '',
			'webhook_token'            => '',
			'layerv_webhook_id'        => '',
			'webhook_events'           => Webhook_Manager::DEFAULT_EVENTS,
			'frontend_block_expires_in'       => '24h',
			'frontend_block_session_duration' => '1h',
			'frontend_mint_daily_limit'       => 10,
			'frontend_allowed_hosts'          => '',
			'frontend_mint_roles'             => array( 'subscriber', 'contributor' ),
		);

		$stored = get_option( self::OPTION_KEY, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$settings = wp_parse_args( $stored, $defaults );

		if ( ! is_array( $settings['webhook_events'] ) ) {
			$settings['webhook_events'] = Webhook_Manager::DEFAULT_EVENTS;
		}

		return $settings;
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::get_all();
		return isset( $all[ $key ] ) ? $all[ $key ] : $default;
	}

	/**
	 * Get the decrypted API key.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		$encrypted = self::get( 'api_key', '' );
		if ( '' === $encrypted ) {
			return '';
		}
		return Crypto::decrypt( $encrypted );
	}

	/**
	 * Get the decrypted LayerV webhook signing secret.
	 *
	 * @return string
	 */
	public static function get_webhook_secret() {
		$encrypted = self::get( 'webhook_secret', '' );
		if ( '' === $encrypted ) {
			return '';
		}
		return Crypto::decrypt( $encrypted );
	}

	/**
	 * Whether a LayerV webhook signing secret is stored.
	 *
	 * @return bool
	 */
	public static function has_webhook_secret() {
		return '' !== self::get( 'webhook_secret', '' );
	}

	/**
	 * Get subscribed webhook event types.
	 *
	 * @return array
	 */
	public static function get_webhook_events() {
		$events = self::get( 'webhook_events', Webhook_Manager::DEFAULT_EVENTS );
		if ( ! is_array( $events ) ) {
			return Webhook_Manager::DEFAULT_EVENTS;
		}

		$events = Webhook_Manager::sanitize_events( $events );

		return empty( $events ) ? Webhook_Manager::DEFAULT_EVENTS : $events;
	}

	/**
	 * Whether a LayerV webhook ID is stored locally.
	 *
	 * @return bool
	 */
	public static function is_webhook_registered() {
		return '' !== self::get( 'layerv_webhook_id', '' );
	}

	/**
	 * Save webhook registration from LayerV.
	 *
	 * @param string $webhook_id LayerV webhook ID.
	 * @param string $secret     Signing secret (empty to keep existing).
	 * @param array  $events     Subscribed events.
	 */
	public static function save_webhook_registration( $webhook_id, $secret, array $events ) {
		$settings = self::get_all();

		$settings['layerv_webhook_id'] = sanitize_text_field( $webhook_id );
		$settings['webhook_events']    = Webhook_Manager::sanitize_events( $events );

		if ( '' !== $secret ) {
			$settings['webhook_secret'] = Crypto::encrypt( $secret );
		}

		update_option( self::OPTION_KEY, $settings );
	}

	/**
	 * Save only the webhook signing secret.
	 *
	 * @param string $secret LayerV signing secret.
	 */
	public static function save_webhook_secret( $secret ) {
		$settings                   = self::get_all();
		$settings['webhook_secret'] = Crypto::encrypt( sanitize_text_field( $secret ) );
		update_option( self::OPTION_KEY, $settings );
	}

	/**
	 * Save subscribed webhook events.
	 *
	 * @param array $events Event types.
	 */
	public static function save_webhook_events( array $events ) {
		$settings                   = self::get_all();
		$settings['webhook_events'] = Webhook_Manager::sanitize_events( $events );
		update_option( self::OPTION_KEY, $settings );
	}

	/**
	 * Clear local webhook registration data.
	 */
	public static function clear_webhook_registration() {
		$settings                      = self::get_all();
		$settings['layerv_webhook_id']   = '';
		$settings['webhook_secret']      = '';
		$settings['webhook_events']      = Webhook_Manager::DEFAULT_EVENTS;
		update_option( self::OPTION_KEY, $settings );
	}

	/**
	 * Save settings from admin form.
	 *
	 * @param array $input Raw form input.
	 * @return bool
	 */
	public static function save( array $input ) {
		$current = self::get_all();

		$settings = array(
			'api_base_url'             => esc_url_raw( $input['api_base_url'] ?? $current['api_base_url'] ),
			'default_expires_in'       => self::sanitize_duration( $input['default_expires_in'] ?? '', $current['default_expires_in'], MINUTE_IN_SECONDS, 30 * DAY_IN_SECONDS ),
			'default_session_duration' => self::sanitize_duration( $input['default_session_duration'] ?? '', $current['default_session_duration'], 1, DAY_IN_SECONDS ),
			'default_one_time_use'     => ! empty( $input['default_one_time_use'] ),
			'default_max_sessions'     => min( 1000, absint( $input['default_max_sessions'] ?? $current['default_max_sessions'] ) ),
			'enable_webhook_logging'   => ! empty( $input['enable_webhook_logging'] ),
			'webhook_secret'           => $current['webhook_secret'],
			'webhook_token'            => sanitize_text_field( $current['webhook_token'] ),
			'layerv_webhook_id'        => $current['layerv_webhook_id'],
			'webhook_events'           => $current['webhook_events'],
			'frontend_block_expires_in'       => self::sanitize_duration( $input['frontend_block_expires_in'] ?? '', $current['frontend_block_expires_in'], MINUTE_IN_SECONDS, 30 * DAY_IN_SECONDS ),
			'frontend_block_session_duration' => self::sanitize_duration( $input['frontend_block_session_duration'] ?? '', $current['frontend_block_session_duration'], 1, DAY_IN_SECONDS ),
			'frontend_mint_daily_limit'       => absint( $input['frontend_mint_daily_limit'] ?? $current['frontend_mint_daily_limit'] ),
			'frontend_allowed_hosts'          => self::sanitize_hosts_text( $input['frontend_allowed_hosts'] ?? $current['frontend_allowed_hosts'] ),
			'frontend_mint_roles'             => self::sanitize_roles( $input['frontend_mint_roles'] ?? array() ),
		);

		$submitted_key = '';
		if ( ! empty( $input['wp_qurl_api_key'] ) ) {
			$submitted_key = sanitize_text_field( (string) $input['wp_qurl_api_key'] );
		} elseif ( ! empty( $input['api_key'] ) ) {
			$submitted_key = sanitize_text_field( (string) $input['api_key'] );
		}

		if ( '' !== $submitted_key && ! self::is_browser_password_autofill( $submitted_key ) ) {
			$settings['api_key'] = Crypto::encrypt( $submitted_key );
		} else {
			$settings['api_key'] = $current['api_key'];
		}

		$token_regenerated = ! empty( $input['regenerate_webhook_token'] );
		if ( $token_regenerated ) {
			$settings['webhook_token'] = wp_generate_password( 24, false );
		}

		$updated = update_option( self::OPTION_KEY, $settings );

		Capabilities::assign_role_caps();

		if ( $token_regenerated && '' !== $settings['layerv_webhook_id'] ) {
			$manager = new Webhook_Manager();
			$manager->sync_url();
		}

		return $updated;
	}

	/**
	 * Public webhook URL LayerV should POST to.
	 *
	 * Uses a front-end query argument rather than /wp-json so plugins
	 * that disable the REST API cannot drop webhook deliveries.
	 *
	 * @return string
	 */
	public static function get_webhook_url() {
		$token = self::get( 'webhook_token', '' );
		if ( '' === $token ) {
			$settings                  = self::get_all();
			$settings['webhook_token'] = wp_generate_password( 24, false );
			update_option( self::OPTION_KEY, $settings );
			$token = $settings['webhook_token'];
		}

		return add_query_arg( Webhook::QUERY_ARG, $token, home_url( '/' ) );
	}

	/**
	 * Check whether API credentials are configured.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::get_api_key();
	}

	/**
	 * Ignore password-manager autofill of the WordPress login password.
	 *
	 * @param string $value Submitted API key field.
	 * @return bool
	 */
	private static function is_browser_password_autofill( $value ) {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID || ! $user->user_pass ) {
			return false;
		}

		return wp_check_password( $value, $user->user_pass, $user->ID );
	}

	/**
	 * Keep a duration only when LayerV would accept it.
	 *
	 * @param mixed  $value    Submitted value such as 15m, 1h or 7d.
	 * @param string $fallback Value used when the submitted one is not valid.
	 * @param int    $min      Minimum seconds.
	 * @param int    $max      Maximum seconds.
	 * @return string
	 */
	public static function sanitize_duration( $value, $fallback, $min, $max ) {
		$value   = sanitize_text_field( (string) $value );
		$seconds = Service::parse_duration( $value );

		return ( $seconds >= $min && $seconds <= $max ) ? $value : (string) $fallback;
	}

	/**
	 * Additional hosts a frontend qURL may target (one hostname per line).
	 *
	 * @return array
	 */
	public static function get_frontend_allowed_hosts() {
		$raw = self::get( 'frontend_allowed_hosts', '' );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}

		$hosts = preg_split( '/\r\n|\r|\n/', $raw );
		$hosts = array_map( 'trim', $hosts );
		$hosts = array_filter( $hosts );

		return array_values( array_unique( array_map( 'sanitize_text_field', $hosts ) ) );
	}

	/**
	 * Roles that may create a qURL for themselves with the frontend block.
	 *
	 * @return array
	 */
	public static function get_self_service_roles() {
		$roles = self::get( 'frontend_mint_roles', array( 'subscriber', 'contributor' ) );
		return self::sanitize_roles( $roles );
	}

	/**
	 * Sanitize role slugs from form input.
	 *
	 * @param mixed $roles Role list or comma-separated string.
	 * @return array
	 */
	public static function sanitize_roles( $roles ) {
		if ( is_string( $roles ) ) {
			$roles = preg_split( '/\s*,\s*/', $roles );
		}
		if ( ! is_array( $roles ) ) {
			return array();
		}

		$valid = array_keys( wp_roles()->roles );
		$roles = array_map( 'sanitize_key', $roles );

		return array_values( array_intersect( $roles, $valid ) );
	}

	/**
	 * Sanitize multiline host list for storage.
	 *
	 * @param string $text Raw textarea input.
	 * @return string
	 */
	public static function sanitize_hosts_text( $text ) {
		$hosts = self::get_frontend_allowed_hosts_from_text( (string) $text );
		return implode( "\n", $hosts );
	}

	/**
	 * Parse hostnames from textarea text.
	 *
	 * @param string $text Raw text.
	 * @return array
	 */
	private static function get_frontend_allowed_hosts_from_text( $text ) {
		if ( '' === trim( $text ) ) {
			return array();
		}
		$hosts = preg_split( '/\r\n|\r|\n|,/', $text );
		$hosts = array_map( 'trim', $hosts );
		$hosts = array_filter( $hosts );
		return array_values( array_unique( array_map( 'sanitize_text_field', $hosts ) ) );
	}
}
