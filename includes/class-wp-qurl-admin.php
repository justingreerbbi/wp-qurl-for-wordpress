<?php
/**
 * WordPress admin interface for qURL management.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Registers admin menus, handles form actions, and renders pages.
 */
class Admin {

	/**
	 * Menu slug prefix.
	 */
	const MENU_SLUG = 'wp-qurl';

	/**
	 * User meta key for the persisted dashboard status filter.
	 */
	const DASHBOARD_STATUS_FILTER_META = 'wp_qurl_dashboard_status_filter';

	/**
	 * Transient prefix for the one-time display of a new qURL link.
	 */
	const QURL_LINK_FLASH_PREFIX = 'wp_qurl_link_flash_';

	/**
	 * Singleton instance.
	 *
	 * @var Admin|null
	 */
	private static $instance = null;

	/**
	 * API client instance.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Get singleton instance.
	 *
	 * @return Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->api = new Api_Client();
	}

	/**
	 * Register admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
	}

	/**
	 * Register admin menu pages.
	 */
	public function register_menus() {
		if ( ! Capabilities::current_user_can_create() ) {
			return;
		}

		$cap = Capabilities::current_user_can_manage() ? Capabilities::MANAGE : Capabilities::CREATE;

		add_menu_page(
			__( 'qURLs', 'wp-qurl' ),
			__( 'qURLs', 'wp-qurl' ),
			$cap,
			self::MENU_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-admin-links',
			30
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Resources', 'wp-qurl' ),
			__( 'Resources', 'wp-qurl' ),
			$cap,
			self::MENU_SLUG,
			array( $this, 'render_dashboard' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Create qURL', 'wp-qurl' ),
			__( 'Create qURL', 'wp-qurl' ),
			Capabilities::CREATE,
			self::MENU_SLUG . '-create',
			array( $this, 'render_create' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Access log', 'wp-qurl' ),
			__( 'Access log', 'wp-qurl' ),
			$cap,
			self::MENU_SLUG . '-access-log',
			array( $this, 'render_access_log' )
		);

		if ( Capabilities::current_user_can_manage() ) {
			add_submenu_page(
				self::MENU_SLUG,
				__( 'Webhooks', 'wp-qurl' ),
				__( 'Webhooks', 'wp-qurl' ),
				Capabilities::MANAGE,
				self::MENU_SLUG . '-webhooks',
				array( $this, 'render_webhooks' )
			);

			add_submenu_page(
				self::MENU_SLUG,
				__( 'Settings', 'wp-qurl' ),
				__( 'Settings', 'wp-qurl' ),
				Capabilities::MANAGE,
				self::MENU_SLUG . '-settings',
				array( $this, 'render_settings' )
			);
		}

		// Hidden page for resource detail (linked from dashboard).
		add_submenu_page(
			null,
			__( 'Resource', 'wp-qurl' ),
			__( 'Resource', 'wp-qurl' ),
			$cap,
			self::MENU_SLUG . '-resource',
			array( $this, 'render_resource_detail' )
		);
	}

	/**
	 * Enqueue admin CSS and JS on plugin pages.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		$is_plugin = false !== strpos( (string) $hook, self::MENU_SLUG );
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : (string) get_post_type(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_page_editor = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && 'page' === $post_type;
		if ( ! $is_plugin && ! $is_page_editor ) {
			return;
		}

		wp_enqueue_style(
			'wp-qurl-admin',
			WP_QURL_URL . 'admin/css/admin.css',
			array(),
			WP_QURL_VERSION
		);

		wp_enqueue_script(
			'wp-qurl-admin',
			WP_QURL_URL . 'admin/js/admin.js',
			array( 'jquery' ),
			WP_QURL_VERSION,
			true
		);

		wp_localize_script(
			'wp-qurl-admin',
			'wpQurlAdmin',
			array(
				'copySuccess' => __( 'Copied.', 'wp-qurl' ),
				'copyFail'    => __( 'Copy failed. Select the qURL link and copy it yourself.', 'wp-qurl' ),
			)
		);
	}

	/**
	 * Handle POST form actions before page render.
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['wp_qurl_action'] ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['wp_qurl_action'] ) );

		switch ( $action ) {
			case 'save_settings':
				$this->action_save_settings();
				break;
			case 'create_qurl':
				$this->action_create_qurl();
				break;
			case 'create_resource_qurl':
				$this->action_create_resource_qurl();
				break;
			case 'revoke_resource':
				$this->action_revoke_resource();
				break;
			case 'revoke_qurl':
				$this->action_revoke_qurl();
				break;
			case 'extend_qurl':
				$this->action_extend_qurl();
				break;
			case 'sync_protection':
				$this->action_sync_protection();
				break;
			case 'rotate_origin_secret':
				$this->action_rotate_origin_secret();
				break;
			case 'test_connection':
				$this->action_test_connection();
				break;
			case 'register_webhook':
				$this->action_register_webhook();
				break;
			case 'update_webhook_events':
				$this->action_update_webhook_events();
				break;
			case 'sync_webhook_url':
				$this->action_sync_webhook_url();
				break;
			case 'regenerate_webhook_secret':
				$this->action_regenerate_webhook_secret();
				break;
			case 'unregister_webhook':
				$this->action_unregister_webhook();
				break;
		}
	}

	/**
	 * Save plugin settings.
	 */
	private function action_save_settings() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_save_settings' );

		Settings::save( wp_unslash( $_POST ) );

		$this->redirect_with_notice(
			admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ),
			'settings_saved',
			'success'
		);
	}

	/**
	 * Test API connection from settings page.
	 */
	private function action_test_connection() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_test_connection' );

		$result = $this->api->test_connection();
		$this->notice( $result['success'] ? 'success' : 'error', $result['message'] );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ) );
		exit;
	}

	/**
	 * Register webhook with LayerV.
	 */
	private function action_register_webhook() {
		$this->handle_webhook_manager_action(
			'wp_qurl_register_webhook',
			function () {
				$events  = isset( $_POST['webhook_events'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['webhook_events'] ) ) : null;
				$manager = new Webhook_Manager();
				return $manager->register( $events );
			},
			self::MENU_SLUG . '-webhooks'
		);
	}

	/**
	 * Update webhook event subscriptions.
	 */
	private function action_update_webhook_events() {
		$this->handle_webhook_manager_action(
			'wp_qurl_update_webhook_events',
			function () {
				$events  = isset( $_POST['webhook_events'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['webhook_events'] ) ) : array();
				$manager = new Webhook_Manager();
				return $manager->update_events( $events );
			},
			self::MENU_SLUG . '-webhooks'
		);
	}

	/**
	 * Sync webhook URL with LayerV.
	 */
	private function action_sync_webhook_url() {
		$this->handle_webhook_manager_action(
			'wp_qurl_sync_webhook_url',
			function () {
				$manager = new Webhook_Manager();
				return $manager->sync_url();
			},
			self::MENU_SLUG . '-webhooks'
		);
	}

	/**
	 * Regenerate webhook signing secret.
	 */
	private function action_regenerate_webhook_secret() {
		$this->handle_webhook_manager_action(
			'wp_qurl_regenerate_webhook_secret',
			function () {
				$manager = new Webhook_Manager();
				return $manager->regenerate_secret();
			},
			self::MENU_SLUG . '-webhooks'
		);
	}

	/**
	 * Unregister webhook from LayerV.
	 */
	private function action_unregister_webhook() {
		$this->handle_webhook_manager_action(
			'wp_qurl_unregister_webhook',
			function () {
				$manager = new Webhook_Manager();
				return $manager->unregister();
			},
			self::MENU_SLUG . '-webhooks'
		);
	}

	/**
	 * Run a webhook manager action and redirect with notice.
	 *
	 * @param string   $nonce_action Nonce action name.
	 * @param callable $callback     Returns array{success:bool,message:string}.
	 * @param string   $page         Admin page slug.
	 */
	private function handle_webhook_manager_action( $nonce_action, $callback, $page ) {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( $nonce_action );

		$result = call_user_func( $callback );
		$this->notice( $result['success'] ? 'success' : 'error', $result['message'] );
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}

	/**
	 * Create a qURL for a target URL, registering its resource when needed.
	 */
	private function action_create_qurl() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_create' );

		$target_url = esc_url_raw( wp_unslash( $_POST['target_url'] ?? '' ) );

		$args = array(
			'target_url'       => $target_url,
			'name'             => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'expires_in'       => sanitize_text_field( wp_unslash( $_POST['expires_in'] ?? Settings::get( 'default_expires_in' ) ) ),
			'session_duration' => sanitize_text_field( wp_unslash( $_POST['session_duration'] ?? Settings::get( 'default_session_duration' ) ) ),
			'one_time_use'     => ! empty( $_POST['one_time_use'] ),
			'max_sessions'     => absint( $_POST['max_sessions'] ?? Settings::get( 'default_max_sessions' ) ),
			'label'            => sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ),
			'description'      => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ),
		);

		$result = ( new Service() )->create_qurl( $args, Service::CONTEXT_ADMIN );

		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'       => self::MENU_SLUG . '-create',
						'target_url' => rawurlencode( $target_url ),
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		// A qURL to a page on this site that is not protected does not lock anything.
		if ( empty( $result['page_id'] ) && Service::is_site_url( $target_url ) ) {
			$this->notice(
				'warning',
				__( 'The qURL was created, but its target is not a qURL-protected page on this site, so anyone can still open that URL directly. Turn on “Protect this page with qURL” in the page editor.', 'wp-qurl' )
			);
		}

		self::stash_qurl_link( $result['qurl_link'] ?? '' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG . '-resource',
					'resource_id' => rawurlencode( Database::path_id( $result['crid'] ?? ( $result['resource_id'] ?? '' ) ) ),
					'created'     => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Create another qURL for an existing resource.
	 *
	 * Uses POST /v1/resources/{id}/qurls, so every qURL shares the resource's CRID.
	 */
	private function action_create_resource_qurl() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_create_resource_qurl' );

		$resource_id = sanitize_text_field( wp_unslash( $_POST['resource_id'] ?? '' ) );

		if ( ! $this->current_user_can_access_resource( $resource_id ) ) {
			wp_die( esc_html__( 'You do not have permission to access this resource.', 'wp-qurl' ), '', array( 'response' => 403 ) );
		}

		$redirect_args = array(
			'page'        => self::MENU_SLUG . '-resource',
			'resource_id' => rawurlencode( $resource_id ),
		);

		// The target URL comes from this site's own records, never from the form.
		$known      = Database::get_qurls(
			array(
				'resource_id' => $resource_id,
				'per_page'    => 1,
			)
		);
		$target_url = ! empty( $known['items'][0]->target_url ) ? $known['items'][0]->target_url : '';

		if ( '' === $target_url ) {
			$this->notice( 'error', __( 'This resource has no qURL created from this site, so its target URL is unknown here.', 'wp-qurl' ) );
			wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
			exit;
		}

		$args = array(
			'target_url' => $target_url,
			'crid'       => Database::path_id( $resource_id ),
		);
		if ( ! empty( $_POST['expires_in'] ) ) {
			$args['expires_in'] = sanitize_text_field( wp_unslash( $_POST['expires_in'] ) );
		}
		if ( ! empty( $_POST['label'] ) ) {
			$args['label'] = sanitize_text_field( wp_unslash( $_POST['label'] ) );
		}

		$result = ( new Service() )->create_qurl( $args, Service::CONTEXT_ADMIN );

		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
		} else {
			$path_id = Database::path_id( $result['crid'] ?? ( $result['resource_id'] ?? $resource_id ) );
			if ( $path_id ) {
				$redirect_args['resource_id'] = rawurlencode( $path_id );
			}
			self::stash_qurl_link( $result['qurl_link'] ?? '' );
			$redirect_args['created'] = '1';
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Extend an existing qURL's expiration.
	 */
	private function action_extend_qurl() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_extend_qurl' );

		$resource_id = sanitize_text_field( wp_unslash( $_POST['resource_id'] ?? '' ) );
		$local_id    = absint( $_POST['local_id'] ?? 0 );
		$extend_by   = sanitize_text_field( wp_unslash( $_POST['extend_by'] ?? '24h' ) );

		if ( ! $this->current_user_can_access_resource( $resource_id ) || ! $this->current_user_owns_qurl( $local_id, $resource_id ) ) {
			wp_die( esc_html__( 'You do not have permission to change this qURL.', 'wp-qurl' ), '', array( 'response' => 403 ) );
		}

		$result = Service::extend_qurl( $local_id, $extend_by );
		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
		} else {
			$this->notice( 'success', __( 'qURL extended. The qURL link itself did not change.', 'wp-qurl' ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG . '-resource',
					'resource_id' => rawurlencode( $resource_id ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Revoke a resource and all its qURLs.
	 */
	private function action_revoke_resource() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_revoke_resource' );

		$resource_id = sanitize_text_field( wp_unslash( $_POST['resource_id'] ?? '' ) );
		$result      = Service::revoke_resource( $resource_id );

		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
		} else {
			$this->notice( 'success', __( 'Resource revoked. All its qURLs stopped working.', 'wp-qurl' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Revoke a single qURL.
	 */
	private function action_revoke_qurl() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_revoke_qurl' );

		$resource_id = sanitize_text_field( wp_unslash( $_POST['resource_id'] ?? '' ) );
		$local_id    = absint( $_POST['local_id'] ?? 0 );

		if ( ! $this->current_user_can_access_resource( $resource_id ) || ! $this->current_user_owns_qurl( $local_id, $resource_id ) ) {
			wp_die( esc_html__( 'You do not have permission to change this qURL.', 'wp-qurl' ), '', array( 'response' => 403 ) );
		}

		$result = Service::revoke_qurl( $local_id );
		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
		} else {
			$this->notice( 'success', __( 'qURL revoked. Its open sessions were ended.', 'wp-qurl' ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG . '-resource',
					'resource_id' => rawurlencode( $resource_id ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Register every protected page that LayerV cannot serve yet.
	 */
	private function action_sync_protection() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_sync_protection' );

		$report = ( new Service() )->sync_protected_pages();
		update_option( Service::SYNC_OPTION, array_merge( $report, array( 'time' => time() ) ), false );

		if ( $report['failed'] ) {
			$this->notice(
				'error',
				sprintf(
					/* translators: 1: number of pages registered, 2: number of pages that failed, 3: first error message */
					__( '%1$d page(s) registered with LayerV, %2$d failed. First error: %3$s', 'wp-qurl' ),
					$report['synced'],
					count( $report['failed'] ),
					reset( $report['failed'] )
				)
			);
		} else {
			$this->notice(
				'success',
				sprintf(
					/* translators: %d: number of pages registered */
					__( '%d protected page(s) registered with LayerV.', 'wp-qurl' ),
					$report['synced']
				)
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Rotate the origin header secret of one protected page.
	 */
	private function action_rotate_origin_secret() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-qurl' ) );
		}

		check_admin_referer( 'wp_qurl_rotate_origin_secret' );

		$result = ( new Service() )->rotate_origin_secret( absint( $_POST['page_id'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			$this->notice( 'error', $result->get_error_message() );
		} else {
			$this->notice( 'success', __( 'Origin header secret rotated. Existing qURLs keep working.', 'wp-qurl' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Whether the current user may change a qURL: managers, or its creator.
	 *
	 * @param int    $local_id    Local qURL row ID.
	 * @param string $resource_id CRID or public key the request names.
	 * @return bool
	 */
	private function current_user_owns_qurl( $local_id, $resource_id ) {
		$qurl = Database::get_qurl( $local_id );
		if ( ! $qurl ) {
			return false;
		}

		// The qURL must belong to the resource the request was authorized for.
		if ( ! in_array( $resource_id, array( $qurl->crid, $qurl->resource_id ), true ) ) {
			return false;
		}

		return Capabilities::current_user_can_manage() || get_current_user_id() === (int) $qurl->created_by;
	}

	/**
	 * Redirect with a notice stored in a transient.
	 *
	 * @param string $url     Redirect URL.
	 * @param string $key     Notice message key.
	 * @param string $type    Notice type (success|error|warning).
	 */
	private function redirect_with_notice( $url, $key, $type ) {
		$messages = $this->get_notice_messages();
		$this->notice( $type, $messages[ $key ] ?? $key );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Store a one-shot admin notice.
	 *
	 * @param string $type    success|error|warning.
	 * @param string $message Message.
	 */
	private function notice( $type, $message ) {
		set_transient(
			'wp_qurl_admin_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			30
		);
	}

	/**
	 * Check whether the current user may access a LayerV resource.
	 *
	 * Managers may access all resources. Other users may access only resources
	 * they created a qURL for.
	 *
	 * @param string $resource_id CRID or resource public key.
	 * @return bool
	 */
	private function current_user_can_access_resource( $resource_id ) {
		if ( Capabilities::current_user_can_manage() ) {
			return true;
		}

		return Database::user_owns_resource( get_current_user_id(), $resource_id );
	}

	/**
	 * Render admin notices from transients.
	 */
	public function render_notices() {
		$screen = get_current_screen();
		if ( ! $screen || ( false === strpos( $screen->id, self::MENU_SLUG ) && 'page' !== $screen->id ) ) {
			return;
		}

		$key    = 'wp_qurl_admin_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}

		delete_transient( $key );

		$class = 'notice notice-' . esc_attr( $notice['type'] );
		printf(
			'<div class="%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $notice['message'] )
		);
	}

	/**
	 * Get predefined notice messages.
	 *
	 * @return array
	 */
	private function get_notice_messages() {
		return array(
			'settings_saved' => __( 'Settings saved.', 'wp-qurl' ),
			'invalid_url'    => __( 'Enter a target URL that starts with https://.', 'wp-qurl' ),
		);
	}

	/**
	 * Render the dashboard page.
	 */
	public function render_dashboard() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-qurl' ) );
		}

		$local_args = array( 'per_page' => 1000 );
		if ( ! Capabilities::current_user_can_manage() ) {
			$local_args['created_by'] = get_current_user_id();
		}
		$local_groups   = Database::get_grouped_by_resource( $local_args );
		$status_filter  = $this->get_dashboard_status_filter();
		$dashboard_rows = $this->build_dashboard_rows( $local_groups );
		$status_counts  = $this->count_dashboard_statuses( $dashboard_rows );
		$filtered_rows  = $this->filter_dashboard_rows_by_status( $dashboard_rows, $status_filter );

		$this->render_view(
			'dashboard',
			array(
				'rows'            => $filtered_rows,
				'status_filter'   => $status_filter,
				'status_counts'   => $status_counts,
				'status_labels'   => $this->get_dashboard_status_labels(),
				'total_row_count' => count( $dashboard_rows ),
				'configured'      => Settings::is_configured(),
				'protected_pages' => Capabilities::current_user_can_manage() ? $this->get_protected_page_rows() : array(),
			)
		);
	}

	/**
	 * Protected pages and whether LayerV can currently serve each one.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_protected_page_rows() {
		$rows = array();

		foreach ( Page_Meta::protected_page_ids() as $page_id ) {
			$rows[] = array(
				'page_id'      => $page_id,
				'title'        => get_the_title( $page_id ),
				'permalink'    => get_permalink( $page_id ),
				'edit_url'     => get_edit_post_link( $page_id, 'raw' ),
				'crid'         => Page_Meta::crid( $page_id ),
				'synced'       => Service::page_is_synced( $page_id ),
				'active_qurls' => count( Database::get_active_qurls_for_page( $page_id ) ),
			);
		}

		return $rows;
	}

	/**
	 * Render resource detail page (accessed via query arg on dashboard).
	 */
	public function render_resource_detail() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-qurl' ), '', array( 'response' => 403 ) );
		}

		$resource_id = sanitize_text_field( wp_unslash( $_GET['resource_id'] ?? '' ) );
		$tab         = sanitize_key( wp_unslash( $_GET['tab'] ?? 'qurls' ) );
		if ( ! in_array( $tab, array( 'qurls', 'access-log' ), true ) ) {
			$tab = 'qurls';
		}

		if ( empty( $resource_id ) ) {
			wp_die( esc_html__( 'A CRID is required.', 'wp-qurl' ) );
		}

		if ( ! $this->current_user_can_access_resource( $resource_id ) ) {
			wp_die( esc_html__( 'You do not have permission to access this resource.', 'wp-qurl' ), '', array( 'response' => 403 ) );
		}

		$resource     = null;
		$remote_qurls = array();
		$api_error    = '';
		$path_id      = Database::path_id( $resource_id );

		if ( Settings::is_configured() ) {
			$detail = $this->api->get_resource( $path_id );
			if ( is_wp_error( $detail ) ) {
				if ( ! Service::is_resource_gone( $detail ) ) {
					$api_error = $detail->get_error_message();
				}
			} else {
				$resource     = is_array( $detail['resource'] ?? null ) ? $detail['resource'] : null;
				$remote_qurls = is_array( $detail['qurls'] ?? null ) ? $detail['qurls'] : array();

				// The detail response previews at most 100 qURLs; page through the rest.
				if ( count( $remote_qurls ) >= 100 ) {
					$all = $this->api->list_qurls( $path_id );
					if ( ! is_wp_error( $all ) ) {
						$remote_qurls = $all;
					}
				}

				Service::apply_qurl_summaries( $path_id, $remote_qurls );

				// A revoked resource has no working qURLs, whatever a missed webhook left here.
				if ( $resource && 'revoked' === ( $resource['status'] ?? '' ) ) {
					Database::mark_qurls( $path_id, '', 'revoked' );
				}
			}
		}

		$local_args = array(
			'resource_id' => $resource_id,
			'per_page'    => 100,
		);
		if ( ! Capabilities::current_user_can_manage() ) {
			$local_args['created_by'] = get_current_user_id();
		}
		$local_qurls = Database::get_qurls( $local_args );

		$use_counts = array();
		foreach ( $remote_qurls as $summary ) {
			if ( is_array( $summary ) && ! empty( $summary['qurl_id'] ) && isset( $summary['use_count'] ) ) {
				$use_counts[ $summary['qurl_id'] ] = (int) $summary['use_count'];
			}
		}

		$access_log = Database::get_access_log(
			array(
				'resource_id' => $resource_id,
				'per_page'    => 50,
			)
		);

		$page_ids = Page_Meta::page_ids_for_crid( $path_id );

		$this->render_view(
			'resource-detail',
			array(
				'resource_id'  => $resource_id,
				'resource'     => $resource,
				'local_qurls'  => $local_qurls['items'],
				'use_counts'   => $use_counts,
				'access_log'   => $access_log['items'],
				'tab'          => $tab,
				'api_error'    => $api_error,
				'page_id'      => $page_ids ? (int) $page_ids[0] : 0,
				'just_created' => ! empty( $_GET['created'] ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'qurl_link'    => self::take_qurl_link(),
			)
		);
	}

	/**
	 * Hold a new qURL link until the next admin screen for this user.
	 *
	 * LayerV returns `qurl_link` once. It is shown once here and never stored
	 * with the qURL's record.
	 *
	 * @param string $link qURL link.
	 */
	public static function stash_qurl_link( $link ) {
		$link = esc_url_raw( (string) $link );
		if ( '' === $link || ! is_user_logged_in() ) {
			return;
		}

		set_transient( self::QURL_LINK_FLASH_PREFIX . get_current_user_id(), Crypto::encrypt( $link ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Read and delete the one-time qURL link for this user.
	 *
	 * @return string
	 */
	public static function take_qurl_link() {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$key  = self::QURL_LINK_FLASH_PREFIX . get_current_user_id();
		$link = get_transient( $key );
		delete_transient( $key );

		$link = is_string( $link ) && '' !== $link ? Crypto::decrypt( $link ) : '';

		return 0 === strpos( $link, 'https://' ) ? $link : '';
	}

	/**
	 * Render the Create qURL page.
	 */
	public function render_create() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'You do not have permission to create qURLs.', 'wp-qurl' ) );
		}

		$this->render_view(
			'create',
			array(
				'settings'           => Settings::get_all(),
				'configured'         => Settings::is_configured(),
				'prefill_target_url' => isset( $_GET['target_url'] ) ? esc_url_raw( wp_unslash( $_GET['target_url'] ) ) : '',
			)
		);
	}

	/**
	 * Render access log page.
	 */
	public function render_access_log() {
		if ( ! Capabilities::current_user_can_create() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-qurl' ) );
		}

		$page       = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$raw_filter = sanitize_text_field( wp_unslash( $_GET['event_type'] ?? '' ) );
		$filters    = Webhook_Manager::sanitize_events( array( $raw_filter ) );
		$filter     = isset( $filters[0] ) ? $filters[0] : '';

		$log_args = array(
			'event_type' => $filter,
			'per_page'   => 50,
			'page'       => $page,
		);

		if ( ! Capabilities::current_user_can_manage() ) {
			$log_args['resource_ids'] = Database::get_user_resource_ids( get_current_user_id() );
		}

		$log = Database::get_access_log( $log_args );

		$this->render_view(
			'access-log',
			array(
				'log'           => $log,
				'filter'        => $filter,
				'page'          => $page,
				'configured'    => Settings::is_configured(),
				'page_requests' => Capabilities::current_user_can_manage() ? (array) get_option( Protector::LAST_REQUESTS_OPTION, array() ) : array(),
			)
		);
	}

	/**
	 * Render webhooks management page.
	 */
	public function render_webhooks() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage webhooks.', 'wp-qurl' ) );
		}

		$manager = new Webhook_Manager();

		$this->render_view(
			'webhooks',
			array(
				'configured'     => Settings::is_configured(),
				'webhook_url'    => Settings::get_webhook_url(),
				'status'         => $manager->get_status(),
				'event_types'    => $manager->get_available_event_types(),
				'default_events' => Webhook_Manager::DEFAULT_EVENTS,
			)
		);
	}

	/**
	 * Render settings page.
	 */
	public function render_settings() {
		if ( ! Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to manage settings.', 'wp-qurl' ) );
		}

		$quota       = null;
		$quota_error = '';
		if ( Settings::is_configured() ) {
			$quota_response = $this->api->get_quota();
			if ( is_wp_error( $quota_response ) ) {
				$quota_error = $quota_response->get_error_message();
			} else {
				$quota = $quota_response;
			}
		}

		$this->render_view(
			'settings',
			array(
				'settings'    => Settings::get_all(),
				'configured'  => Settings::is_configured(),
				'quota'       => $quota,
				'quota_error' => $quota_error,
			)
		);
	}

	/**
	 * Allowed dashboard status filter values.
	 *
	 * @return string[]
	 */
	private function get_dashboard_status_filters() {
		return array( '', 'active', 'consumed', 'expired', 'revoked' );
	}

	/**
	 * Human-readable labels for dashboard status filters.
	 *
	 * @return array<string, string>
	 */
	private function get_dashboard_status_labels() {
		return array_merge(
			array( '' => __( 'All', 'wp-qurl' ) ),
			Service::qurl_status_labels()
		);
	}

	/**
	 * Read the persisted dashboard status filter for the current user.
	 *
	 * @return string
	 */
	private function get_dashboard_status_filter() {
		$allowed = $this->get_dashboard_status_filters();

		if ( isset( $_GET['status'] ) ) {
			$status = sanitize_key( wp_unslash( $_GET['status'] ) );
			if ( in_array( $status, $allowed, true ) ) {
				update_user_meta( get_current_user_id(), self::DASHBOARD_STATUS_FILTER_META, $status );
				return $status;
			}
		}

		$saved = get_user_meta( get_current_user_id(), self::DASHBOARD_STATUS_FILTER_META, true );
		return in_array( $saved, $allowed, true ) ? $saved : '';
	}

	/**
	 * Build dashboard rows, one per resource, from locally stored qURLs.
	 *
	 * A resource row is "active" while it has at least one active qURL;
	 * otherwise it takes the status of its qURLs (consumed, expired, revoked).
	 *
	 * @param array $local_groups qURLs grouped by resource.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_dashboard_rows( array $local_groups ) {
		$rows = array();
		$rank = array(
			'revoked'  => 0,
			'expired'  => 1,
			'consumed' => 2,
			'active'   => 3,
		);

		foreach ( $local_groups as $group ) {
			$path_id = sanitize_text_field( $group['crid'] ? $group['crid'] : ( $group['resource_id'] ?? '' ) );
			if ( ! $path_id ) {
				continue;
			}

			$status     = 'revoked';
			$expires_at = '';
			$active     = 0;
			foreach ( $group['qurls'] as $qurl ) {
				$qurl_status = isset( $rank[ $qurl->status ] ) ? $qurl->status : 'revoked';
				if ( $rank[ $qurl_status ] > $rank[ $status ] ) {
					$status = $qurl_status;
				}
				if ( 'active' === $qurl_status ) {
					++$active;
					if ( $qurl->expires_at && ( ! $expires_at || $qurl->expires_at < $expires_at ) ) {
						$expires_at = $qurl->expires_at;
					}
				}
			}

			$rows[] = array(
				'path_id'      => $path_id,
				'target_url'   => $group['target_url'],
				'status'       => $status,
				'active_qurls' => $active,
				'total_qurls'  => count( $group['qurls'] ),
				'expires_at'   => $expires_at,
			);
		}

		return $rows;
	}

	/**
	 * Count dashboard rows by normalized status.
	 *
	 * @param array $rows Dashboard rows.
	 * @return array<string, int>
	 */
	private function count_dashboard_statuses( array $rows ) {
		$counts = array(
			'' => count( $rows ),
		);

		foreach ( array_keys( Service::qurl_status_labels() ) as $status ) {
			$counts[ $status ] = 0;
		}

		foreach ( $rows as $row ) {
			$status = sanitize_key( $row['status'] ?? 'unknown' );
			if ( ! isset( $counts[ $status ] ) ) {
				$counts[ $status ] = 0;
			}
			++$counts[ $status ];
		}

		return $counts;
	}

	/**
	 * Filter dashboard rows by status.
	 *
	 * @param array  $rows   Dashboard rows.
	 * @param string $status Status filter.
	 * @return array
	 */
	private function filter_dashboard_rows_by_status( array $rows, $status ) {
		if ( '' === $status ) {
			return $rows;
		}

		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $status ) {
					return sanitize_key( $row['status'] ?? 'unknown' ) === $status;
				}
			)
		);
	}

	/**
	 * Load and render a view template.
	 *
	 * @param string $view View filename without extension.
	 * @param array  $vars Variables to extract into the view scope.
	 */
	private function render_view( $view, array $vars = array() ) {
		$file = WP_QURL_PATH . 'admin/views/' . $view . '.php';

		if ( ! is_readable( $file ) ) {
			wp_die( esc_html__( 'View not found.', 'wp-qurl' ) );
		}

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Controlled template vars.
		extract( $vars, EXTR_SKIP );
		include $file;
	}
}
