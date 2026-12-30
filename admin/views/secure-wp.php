<?php
/**
 * Secure WP view: set up, test and turn on the sign-in lock.
 *
 * @package WP_QURL
 *
 * @var array $view Screen data from Login_Lock_Admin::render().
 */

defined( 'ABSPATH' ) || exit;

use WP_QURL\Login_Lock;
use WP_QURL\Login_Lock_Admin;
use WP_QURL\Service;

$wp_qurl_config   = $view['config'];
$wp_qurl_ready    = empty( $view['blockers'] );
$wp_qurl_activity = $view['activity'];
$wp_qurl_when     = static function ( $timestamp ) {
	return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp ) : '—';
};
$wp_qurl_test_ok  = (int) $wp_qurl_config['test_passed_at'] >= time() - Login_Lock::TEST_VALID_FOR;
$wp_qurl_active_q = array_filter(
	$view['qurls'],
	static function ( $qurl ) {
		return 'active' === ( $qurl['status'] ?? '' );
	}
);
$wp_qurl_events   = array(
	'pass_issued'     => __( 'Gate opened through a login qURL', 'wp-qurl' ),
	'pass_redeemed'   => __( 'Sign-in screen opened with a pass', 'wp-qurl' ),
	'pass_rejected'   => __( 'Pass refused', 'wp-qurl' ),
	'gate_refused'    => __( 'Gate refused a request', 'wp-qurl' ),
	'blocked'         => __( 'Blocked with a 404', 'wp-qurl' ),
	'recovery_used'   => __( 'Recovery code used', 'wp-qurl' ),
	'recovery_failed' => __( 'Wrong recovery code', 'wp-qurl' ),
);
$wp_qurl_reasons  = array(
	'no_header'       => __( 'not forwarded by LayerV', 'wp-qurl' ),
	'header_mismatch' => __( 'LayerV’s header did not match: rotate the gate secret', 'wp-qurl' ),
	'expired'         => __( 'expired or already used', 'wp-qurl' ),
	'via_proxy'       => __( 'arrived through LayerV’s address instead of this site: LayerV rewrote the hand-off', 'wp-qurl' ),
	'wrong_code'      => __( 'wrong code', 'wp-qurl' ),
	'too_many'        => __( 'too many wrong codes in the last hour', 'wp-qurl' ),
	'login'           => __( 'sign-in screen', 'wp-qurl' ),
	'xmlrpc'          => __( 'XML-RPC', 'wp-qurl' ),
);
?>
<div class="wrap wp-qurl-wrap wp-qurl-secure-wp">
	<h1><?php esc_html_e( 'Secure WP', 'wp-qurl' ); ?></h1>

	<p class="description">
		<?php esc_html_e( 'Lock the WordPress sign-in screen so it opens only through a qURL. Everyone else gets a 404 page. You still sign in with your password; the qURL only decides who can see the form. People who are already signed in are never affected.', 'wp-qurl' ); ?>
	</p>

	<?php if ( $view['disabled_by'] ) : ?>
		<div class="notice notice-warning inline">
			<p>
				<?php
				printf(
					/* translators: %s: constant name */
					esc_html__( '%s is set in wp-config.php, so the lock is off whatever this screen says. Remove that line to use the lock.', 'wp-qurl' ),
					'<code>' . esc_html( Login_Lock::DISABLE_CONSTANT ) . '</code>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $view['new_link'] ) : ?>
		<div class="notice notice-success inline">
			<p><strong><?php esc_html_e( 'Your new login qURL. Save it in your password manager or as a bookmark now: it is not shown again.', 'wp-qurl' ); ?></strong></p>
			<p>
				<input type="text" readonly class="wp-qurl-link-input large-text" value="<?php echo esc_attr( $view['new_link'] ); ?>" onclick="this.select();" />
				<button type="button" class="button button-primary wp-qurl-copy" data-copy="<?php echo esc_attr( $view['new_link'] ); ?>"><?php esc_html_e( 'Copy', 'wp-qurl' ); ?></button>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $view['new_code'] ) : ?>
		<div class="notice notice-success inline">
			<p><strong><?php esc_html_e( 'Your recovery code. Save it somewhere safe now: it is not shown again.', 'wp-qurl' ); ?></strong></p>
			<p>
				<input type="text" readonly class="wp-qurl-link-input regular-text" value="<?php echo esc_attr( $view['new_code'] ); ?>" onclick="this.select();" />
				<button type="button" class="button wp-qurl-copy" data-copy="<?php echo esc_attr( $view['new_code'] ); ?>"><?php esc_html_e( 'Copy code', 'wp-qurl' ); ?></button>
			</p>
			<p>
				<?php esc_html_e( 'To use it, open this address. It works once, opens the sign-in screen without LayerV, and then you create a new code:', 'wp-qurl' ); ?><br />
				<code><?php echo esc_html( Login_Lock::recovery_url( $view['new_code'] ) ); ?></code>
			</p>
		</div>
	<?php endif; ?>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( 'Status', 'wp-qurl' ); ?></h2>
		<?php if ( $view['active'] ) : ?>
			<p>
				<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'On', 'wp-qurl' ); ?></span>
				<?php
				printf(
					/* translators: %s: date and time */
					esc_html__( 'Since %s. wp-login.php opens only through a login qURL.', 'wp-qurl' ),
					esc_html( $wp_qurl_when( $wp_qurl_config['enabled_at'] ) )
				);
				?>
			</p>
			<?php Login_Lock_Admin::action_form( 'disable', __( 'Turn the lock off', 'wp-qurl' ), array(), 'button', false, __( 'Turn the sign-in lock off? wp-login.php opens to everyone again.', 'wp-qurl' ) ); ?>
		<?php else : ?>
			<p>
				<span class="wp-qurl-status wp-qurl-status--expired"><?php esc_html_e( 'Off', 'wp-qurl' ); ?></span>
				<?php esc_html_e( 'wp-login.php is open to everyone. Complete the steps below to turn the lock on.', 'wp-qurl' ); ?>
			</p>
		<?php endif; ?>
	</div>

	<?php if ( ! $view['configured'] ) : ?>
		<div class="notice notice-warning inline">
			<p>
				<?php esc_html_e( 'Save your LayerV API key first.', 'wp-qurl' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-qurl-settings' ) ); ?>"><?php esc_html_e( 'Open Settings', 'wp-qurl' ); ?></a>
			</p>
		</div>
	<?php endif; ?>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( '1. Register the sign-in gate', 'wp-qurl' ); ?></h2>
		<p class="description"><?php esc_html_e( 'A hidden address on this site is registered with LayerV as its own resource. LayerV forwards login qURLs there with a secret header only it and this site know.', 'wp-qurl' ); ?></p>
		<?php if ( $view['synced'] ) : ?>
			<p>
				<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Registered', 'wp-qurl' ); ?></span>
				<?php esc_html_e( 'CRID', 'wp-qurl' ); ?> <code><?php echo esc_html( $wp_qurl_config['crid'] ); ?></code>
			</p>
			<?php Login_Lock_Admin::action_form( 'rotate_gate_secret', __( 'Rotate gate secret', 'wp-qurl' ), array(), 'button', ! $view['configured'] ); ?>
		<?php else : ?>
			<?php if ( '' !== $wp_qurl_config['crid'] ) : ?>
				<p><?php esc_html_e( 'The gate is registered but LayerV does not hold its current secret. Register again to fix it.', 'wp-qurl' ); ?></p>
			<?php endif; ?>
			<?php Login_Lock_Admin::action_form( 'register_gate', __( 'Register sign-in gate', 'wp-qurl' ), array(), 'button button-primary', ! $view['configured'] ); ?>
		<?php endif; ?>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( '2. Create your login qURL', 'wp-qurl' ); ?></h2>
		<p class="description"><?php esc_html_e( 'A reusable link you open whenever you want to sign in. LayerV allows at most 30 days, so extend it before it expires. If you lose it, you can also create one for the “Sign in to …” resource in your LayerV dashboard.', 'wp-qurl' ); ?></p>

		<?php if ( '' !== $view['qurls_error'] ) : ?>
			<p class="notice notice-error inline"><?php echo esc_html( $view['qurls_error'] ); ?></p>
		<?php endif; ?>

		<?php if ( $wp_qurl_active_q ) : ?>
			<table class="wp-list-table widefat fixed striped wp-qurl-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Label', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'qURL ID', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'Uses', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'Expires', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'wp-qurl' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $wp_qurl_active_q as $wp_qurl_row ) : ?>
						<?php $wp_qurl_id = (string) ( $wp_qurl_row['qurl_id'] ?? '' ); ?>
						<tr>
							<td><?php echo esc_html( (string) ( $wp_qurl_row['label'] ?? '' ) ); ?></td>
							<td><code><?php echo esc_html( $wp_qurl_id ); ?></code></td>
							<td><?php echo esc_html( number_format_i18n( (int) ( $wp_qurl_row['use_count'] ?? 0 ) ) ); ?></td>
							<td><?php echo esc_html( $wp_qurl_when( Service::parse_api_datetime( $wp_qurl_row['expires_at'] ?? '' ) ) ); ?></td>
							<td class="wp-qurl-actions">
								<?php Login_Lock_Admin::action_form( 'extend_login_qurl', __( 'Extend to 30 days', 'wp-qurl' ), array( 'qurl_id' => $wp_qurl_id ) ); ?>
								<?php Login_Lock_Admin::action_form( 'revoke_login_qurl', __( 'Revoke', 'wp-qurl' ), array( 'qurl_id' => $wp_qurl_id ), 'button button-link-delete', false, __( 'Revoke this login qURL? It stops working at once.', 'wp-qurl' ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php elseif ( $view['synced'] ) : ?>
			<p><?php esc_html_e( 'No active login qURL yet.', 'wp-qurl' ); ?></p>
		<?php endif; ?>

		<form method="post" class="wp-qurl-inline-form">
			<?php wp_nonce_field( 'wp_qurl_lock_create_login_qurl' ); ?>
			<input type="hidden" name="<?php echo esc_attr( Login_Lock_Admin::ACTION_FIELD ); ?>" value="create_login_qurl" />
			<label for="wp-qurl-lock-label" class="screen-reader-text"><?php esc_html_e( 'Label', 'wp-qurl' ); ?></label>
			<input type="text" id="wp-qurl-lock-label" name="label" placeholder="<?php esc_attr_e( 'Label (optional)', 'wp-qurl' ); ?>" maxlength="100" />
			<label for="wp-qurl-lock-expires" class="screen-reader-text"><?php esc_html_e( 'Expires in', 'wp-qurl' ); ?></label>
			<select id="wp-qurl-lock-expires" name="expires_in">
				<option value="30d" selected><?php esc_html_e( 'Expires in 30 days', 'wp-qurl' ); ?></option>
				<option value="7d"><?php esc_html_e( 'Expires in 7 days', 'wp-qurl' ); ?></option>
				<option value="1d"><?php esc_html_e( 'Expires in 1 day', 'wp-qurl' ); ?></option>
			</select>
			<button type="submit" class="button button-primary" <?php disabled( ! $view['synced'] ); ?>><?php esc_html_e( 'Create login qURL', 'wp-qurl' ); ?></button>
		</form>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( '3. Save your ways back in', 'wp-qurl' ); ?></h2>
		<p class="description"><?php esc_html_e( 'If you lose your login qURL or LayerV is unavailable, any of these gets you to the sign-in screen:', 'wp-qurl' ); ?></p>
		<ul class="ul-disc">
			<li><?php esc_html_e( 'A new login qURL created in your LayerV dashboard for the “Sign in to …” resource.', 'wp-qurl' ); ?></li>
			<li><?php esc_html_e( 'The one-time recovery code below.', 'wp-qurl' ); ?></li>
			<li>
				<?php esc_html_e( 'Adding this line to wp-config.php, which turns the lock off:', 'wp-qurl' ); ?>
				<code><?php echo esc_html( $view['constant_line'] ); ?></code>
			</li>
			<li><?php esc_html_e( 'Renaming the wp-qurl plugin folder over SFTP, which turns the whole plugin off.', 'wp-qurl' ); ?></li>
		</ul>

		<?php if ( '' === $wp_qurl_config['recovery_hash'] ) : ?>
			<?php if ( $wp_qurl_config['recovery_created'] ) : ?>
				<p class="notice notice-warning inline"><?php esc_html_e( 'Your recovery code was used or replaced. Create a new one.', 'wp-qurl' ); ?></p>
			<?php endif; ?>
			<?php Login_Lock_Admin::action_form( 'new_recovery_code', __( 'Create recovery code', 'wp-qurl' ), array(), 'button button-primary' ); ?>
		<?php else : ?>
			<p>
				<?php
				printf(
					/* translators: %s: date and time */
					esc_html__( 'Recovery code created %s.', 'wp-qurl' ),
					esc_html( $wp_qurl_when( $wp_qurl_config['recovery_created'] ) )
				);
				?>
				<?php if ( $wp_qurl_config['recovery_saved'] ) : ?>
					<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Saved', 'wp-qurl' ); ?></span>
				<?php endif; ?>
			</p>
			<?php if ( ! $wp_qurl_config['recovery_saved'] ) : ?>
				<form method="post" class="wp-qurl-inline-form">
					<?php wp_nonce_field( 'wp_qurl_lock_confirm_recovery_saved' ); ?>
					<input type="hidden" name="<?php echo esc_attr( Login_Lock_Admin::ACTION_FIELD ); ?>" value="confirm_recovery_saved" />
					<label><input type="checkbox" name="recovery_saved" value="1" /> <?php esc_html_e( 'I saved the recovery code and the wp-config.php line somewhere I can reach without this site.', 'wp-qurl' ); ?></label>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Confirm', 'wp-qurl' ); ?></button>
				</form>
			<?php endif; ?>
			<?php Login_Lock_Admin::action_form( 'new_recovery_code', __( 'Replace recovery code', 'wp-qurl' ), array(), 'button', false, __( 'Create a new recovery code? The current one stops working.', 'wp-qurl' ) ); ?>
		<?php endif; ?>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( '4. Test your login qURL', 'wp-qurl' ); ?></h2>
		<ol>
			<li><?php esc_html_e( 'Open a private window (you are not signed in there).', 'wp-qurl' ); ?></li>
			<li><?php esc_html_e( 'Open your login qURL. You should land on this site’s sign-in screen.', 'wp-qurl' ); ?></li>
			<li><?php esc_html_e( 'Come back here and reload this screen.', 'wp-qurl' ); ?></li>
		</ol>
		<p>
			<?php if ( $wp_qurl_test_ok ) : ?>
				<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Test passed', 'wp-qurl' ); ?></span>
				<?php echo esc_html( $wp_qurl_when( $wp_qurl_config['test_passed_at'] ) ); ?>
			<?php else : ?>
				<span class="wp-qurl-status wp-qurl-status--expired"><?php esc_html_e( 'Not tested in the last hour', 'wp-qurl' ); ?></span>
			<?php endif; ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Login_Lock_Admin::PAGE ) ); ?>" class="button"><?php esc_html_e( 'Reload', 'wp-qurl' ); ?></a>
		</p>
		<?php if ( ! empty( $wp_qurl_activity['pass_rejected']['reason'] ) && 'via_proxy' === $wp_qurl_activity['pass_rejected']['reason'] ) : ?>
			<p class="notice notice-error inline"><?php echo esc_html( $wp_qurl_reasons['via_proxy'] ); ?></p>
		<?php endif; ?>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( '5. Turn the lock on', 'wp-qurl' ); ?></h2>
		<?php if ( $view['active'] ) : ?>
			<p><?php esc_html_e( 'The lock is on.', 'wp-qurl' ); ?></p>
		<?php else : ?>
			<?php if ( ! $wp_qurl_ready ) : ?>
				<p><?php esc_html_e( 'Still to do:', 'wp-qurl' ); ?></p>
				<ul class="ul-disc">
					<?php foreach ( $view['blockers'] as $wp_qurl_blocker ) : ?>
						<li><?php echo esc_html( $wp_qurl_blocker ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'You stay signed in. Next time you sign in, open your login qURL first.', 'wp-qurl' ); ?></p>
			<?php Login_Lock_Admin::action_form( 'enable', __( 'Turn the lock on', 'wp-qurl' ), array(), 'button button-primary', ! $wp_qurl_ready, __( 'Turn the sign-in lock on? From now on wp-login.php opens only through a login qURL.', 'wp-qurl' ) ); ?>
		<?php endif; ?>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( 'Options', 'wp-qurl' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'wp_qurl_lock_save_options' ); ?>
			<input type="hidden" name="<?php echo esc_attr( Login_Lock_Admin::ACTION_FIELD ); ?>" value="save_options" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wp-qurl-lock-minutes"><?php esc_html_e( 'Sign-in window', 'wp-qurl' ); ?></label></th>
					<td>
						<input type="number" id="wp-qurl-lock-minutes" name="cookie_minutes" min="5" max="60" value="<?php echo esc_attr( (string) (int) $wp_qurl_config['cookie_minutes'] ); ?>" class="small-text" />
						<?php esc_html_e( 'minutes', 'wp-qurl' ); ?>
						<p class="description"><?php esc_html_e( 'How long the sign-in screen stays open after you arrive through your login qURL.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'XML-RPC', 'wp-qurl' ); ?></th>
					<td>
						<label><input type="checkbox" name="block_xmlrpc" value="1" <?php checked( ! empty( $wp_qurl_config['block_xmlrpc'] ) ); ?> /> <?php esc_html_e( 'Block xmlrpc.php while the lock is on', 'wp-qurl' ); ?></label>
						<p class="description"><?php esc_html_e( 'XML-RPC is a second place passwords can be tried. Leave this on unless you use the WordPress mobile app, Jetpack or pingbacks.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save options', 'wp-qurl' ), 'secondary' ); ?>
		</form>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( 'Recent activity', 'wp-qurl' ); ?></h2>
		<?php
		$wp_qurl_rows = array();
		foreach ( $wp_qurl_events as $wp_qurl_kind => $wp_qurl_label ) {
			if ( empty( $wp_qurl_activity[ $wp_qurl_kind ]['time'] ) ) {
				continue;
			}
			$wp_qurl_entry  = $wp_qurl_activity[ $wp_qurl_kind ];
			$wp_qurl_detail = $wp_qurl_entry['reason'] ?? ( $wp_qurl_entry['what'] ?? '' );
			$wp_qurl_rows[] = array(
				'time'   => (int) $wp_qurl_entry['time'],
				'label'  => $wp_qurl_label,
				'detail' => $wp_qurl_reasons[ $wp_qurl_detail ] ?? '',
			);
		}
		usort(
			$wp_qurl_rows,
			static function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			}
		);
		?>
		<?php if ( $wp_qurl_rows ) : ?>
			<table class="wp-list-table widefat fixed striped">
				<tbody>
					<?php foreach ( $wp_qurl_rows as $wp_qurl_row ) : ?>
						<tr>
							<td><?php echo esc_html( $wp_qurl_when( $wp_qurl_row['time'] ) ); ?></td>
							<td><?php echo esc_html( $wp_qurl_row['label'] ); ?></td>
							<td><?php echo esc_html( $wp_qurl_row['detail'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'The latest event of each kind. Repeated refusals are recorded at most once a minute.', 'wp-qurl' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Nothing yet.', 'wp-qurl' ); ?></p>
		<?php endif; ?>
	</div>
</div>
