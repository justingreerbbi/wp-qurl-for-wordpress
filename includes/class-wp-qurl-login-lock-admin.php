<?php
/**
 * Secure WP admin screen: set up, test and turn on the sign-in lock.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Secure WP screen and handles its actions.
 */
class Login_Lock_Admin {

	/**
	 * Screen slug.
	 */
	const PAGE = 'wp-qurl-secure-wp';

	/**
	 * Capability required: this is a site-wide security setting.
	 */
	const CAP = 'manage_options';

	/**
	 * POST field naming the action.
	 */
	const ACTION_FIELD = 'wp_qurl_lock_action';

	/**
	 * Transient prefix: a new login qURL, shown once.
	 */
	const LINK_FLASH = 'wp_qurl_lock_link_';

	/**
	 * Transient prefix: a new recovery code, shown once.
	 */
	const CODE_FLASH = 'wp_qurl_lock_code_';

	/**
	 * Days before the last login qURL expires when every admin screen
	 * starts showing a reminder.
	 */
	const EXPIRY_WARNING_DAYS = 5;

	/**
	 * Register admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_init', array( $this, 'handle_action' ) );
		add_action( 'admin_notices', array( $this, 'render_reminder' ) );
	}

	/**
	 * Add Secure WP under the qURLs menu.
	 */
	public function register_menu() {
		add_submenu_page(
			Admin::MENU_SLUG,
			__( 'Secure WP', 'wp-qurl' ),
			__( 'Secure WP', 'wp-qurl' ),
			self::CAP,
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Handle a Secure WP form submission.
	 */
	public function handle_action() {
		if ( ! isset( $_POST[ self::ACTION_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified per action below.
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST[ self::ACTION_FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.

		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to change the sign-in lock.', 'wp-qurl' ), 403 );
		}

		check_admin_referer( 'wp_qurl_lock_' . $action );

		$api = new Api_Client();

		switch ( $action ) {
			case 'register_gate':
				$result = Login_Lock::register_gate( $api );
				$this->finish( $result, __( 'Sign-in gate registered with LayerV.', 'wp-qurl' ) );
				break;

			case 'rotate_gate_secret':
				$result = Login_Lock::sync_secret( $api );
				$this->finish( $result, __( 'Gate secret rotated. Existing login qURLs keep working.', 'wp-qurl' ) );
				break;

			case 'create_login_qurl':
				$result = Login_Lock::create_login_qurl(
					$api,
					sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ),
					sanitize_text_field( wp_unslash( $_POST['expires_in'] ?? '30d' ) )
				);
				if ( ! is_wp_error( $result ) ) {
					set_transient( self::LINK_FLASH . get_current_user_id(), $result['qurl_link'], 10 * MINUTE_IN_SECONDS );
					Login_Lock::list_login_qurls( $api );
				}
				$this->finish( $result, __( 'Login qURL created. Save it now: it is shown only once.', 'wp-qurl' ) );
				break;

			case 'extend_login_qurl':
				$result = Login_Lock::extend_login_qurl( $api, sanitize_text_field( wp_unslash( $_POST['qurl_id'] ?? '' ) ) );
				$this->finish( $result, __( 'Login qURL now expires in 30 days.', 'wp-qurl' ) );
				break;

			case 'revoke_login_qurl':
				$result = Login_Lock::revoke_login_qurl( $api, sanitize_text_field( wp_unslash( $_POST['qurl_id'] ?? '' ) ) );
				$this->finish( $result, __( 'Login qURL revoked.', 'wp-qurl' ) );
				break;

			case 'new_recovery_code':
				set_transient( self::CODE_FLASH . get_current_user_id(), Login_Lock::new_recovery_code(), 10 * MINUTE_IN_SECONDS );
				$this->finish( true, __( 'New recovery code created. Save it now: it is shown only once. Any earlier code no longer works.', 'wp-qurl' ) );
				break;

			case 'confirm_recovery_saved':
				if ( empty( $_POST['recovery_saved'] ) ) {
					$this->finish( new \WP_Error( 'wp_qurl_unconfirmed', __( 'Tick the box to confirm you saved the recovery code.', 'wp-qurl' ) ), '' );
				}
				if ( '' === Login_Lock::config()['recovery_hash'] ) {
					$this->finish( new \WP_Error( 'wp_qurl_no_code', __( 'Create a recovery code first.', 'wp-qurl' ) ), '' );
				}
				Login_Lock::save_config( array( 'recovery_saved' => true ) );
				$this->finish( true, __( 'Recovery code confirmed.', 'wp-qurl' ) );
				break;

			case 'enable':
				$this->finish( Login_Lock::enable(), __( 'Sign-in lock is on. wp-login.php now opens only through a login qURL.', 'wp-qurl' ) );
				break;

			case 'disable':
				Login_Lock::disable();
				$this->finish( true, __( 'Sign-in lock is off. wp-login.php is open again.', 'wp-qurl' ) );
				break;

			case 'save_options':
				Login_Lock::save_config(
					array(
						'cookie_minutes' => max( 5, min( 60, absint( $_POST['cookie_minutes'] ?? Login_Lock::DEFAULT_COOKIE_MINUTES ) ) ),
						'block_xmlrpc'   => ! empty( $_POST['block_xmlrpc'] ),
					)
				);
				$this->finish( true, __( 'Options saved.', 'wp-qurl' ) );
				break;
		}
	}

	/**
	 * Store a notice and return to the Secure WP screen.
	 *
	 * @param true|\WP_Error|array $result  Outcome.
	 * @param string               $success Message on success.
	 */
	private function finish( $result, $success ) {
		$error = is_wp_error( $result );

		// Shown by Admin::render_notices() on plugin screens.
		set_transient(
			'wp_qurl_admin_notice_' . get_current_user_id(),
			array(
				'type'    => $error ? 'error' : 'success',
				'message' => $error ? $result->get_error_message() : $success,
			),
			30
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Render the Secure WP screen.
	 */
	public function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to change the sign-in lock.', 'wp-qurl' ), 403 );
		}

		$config = Login_Lock::config();
		$qurls  = array();
		$error  = '';

		if ( Settings::is_configured() && '' !== $config['crid'] ) {
			$listed = Login_Lock::list_login_qurls( new Api_Client() );
			if ( is_wp_error( $listed ) ) {
				$error = $listed->get_error_message();
			} else {
				$qurls = $listed;
			}
		}

		$user_id = get_current_user_id();
		$link    = (string) get_transient( self::LINK_FLASH . $user_id );
		$code    = (string) get_transient( self::CODE_FLASH . $user_id );
		delete_transient( self::LINK_FLASH . $user_id );
		delete_transient( self::CODE_FLASH . $user_id );

		$view = array(
			'config'        => $config,
			'configured'    => Settings::is_configured(),
			'synced'        => Login_Lock::is_synced( $config ),
			'active'        => Login_Lock::is_active(),
			'disabled_by'   => Login_Lock::is_disabled_by_constant(),
			'blockers'      => Login_Lock::enable_blockers(),
			'qurls'         => $qurls,
			'qurls_error'   => $error,
			'activity'      => Login_Lock::activity(),
			'new_link'      => $link,
			'new_code'      => $code,
			'gate_url'      => Login_Lock::gate_url( $config ),
			'login_url'     => Login_Lock::login_url(),
			'constant_line' => "define( '" . Login_Lock::DISABLE_CONSTANT . "', true );",
		);

		$file = WP_QURL_PATH . 'admin/views/secure-wp.php';
		if ( is_readable( $file ) ) {
			include $file;
		}
	}

	/**
	 * Remind administrators on every admin screen when the lock is on and no
	 * login qURL will be valid for much longer.
	 */
	public function render_reminder() {
		if ( ! current_user_can( self::CAP ) || ! Login_Lock::is_active() ) {
			return;
		}

		$screen = get_current_screen();
		if ( $screen && false !== strpos( (string) $screen->id, self::PAGE ) ) {
			return;
		}

		$known  = Login_Lock::activity()['login_qurls'] ?? array();
		$active = (int) ( $known['active'] ?? 0 );
		$latest = (int) ( $known['latest_expiry'] ?? 0 );

		if ( $active > 0 && $latest > time() + self::EXPIRY_WARNING_DAYS * DAY_IN_SECONDS ) {
			return;
		}

		$message = $active > 0
			? sprintf(
				/* translators: %s: date and time */
				__( 'The sign-in lock is on and your last login qURL expires on %s. Extend it or create a new one so you can still sign in.', 'wp-qurl' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $latest )
			)
			: __( 'The sign-in lock is on and there is no active login qURL. Create one now so you can sign in again later.', 'wp-qurl' );

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( $message ),
			esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ),
			esc_html__( 'Open Secure WP', 'wp-qurl' )
		);
	}

	/**
	 * Print a nonce-protected form for one action.
	 *
	 * @param string $action      Action name.
	 * @param string $button      Button label.
	 * @param array  $fields      Hidden fields.
	 * @param string $button_class Button classes.
	 * @param bool   $disabled    Whether the button is disabled.
	 * @param string $confirm     Optional confirmation question.
	 */
	public static function action_form( $action, $button, array $fields = array(), $button_class = 'button', $disabled = false, $confirm = '' ) {
		?>
		<form method="post" class="wp-qurl-inline-form"<?php echo '' !== $confirm ? ' onsubmit="return window.confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : ''; ?>>
			<?php wp_nonce_field( 'wp_qurl_lock_' . $action ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION_FIELD ); ?>" value="<?php echo esc_attr( $action ); ?>" />
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php endforeach; ?>
			<button type="submit" class="<?php echo esc_attr( $button_class ); ?>" <?php disabled( $disabled ); ?>><?php echo esc_html( $button ); ?></button>
		</form>
		<?php
	}
}
