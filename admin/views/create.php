<?php
/**
 * Create qURL form view.
 *
 * @package WP_QURL
 *
 * @var array  $settings           Plugin settings.
 * @var bool   $configured         Whether an API key is saved.
 * @var string $prefill_target_url Optional target URL from the query string.
 */

defined( 'ABSPATH' ) || exit;

$prefill_target_url = $prefill_target_url ?? '';
$button_attrs       = $configured ? array() : array( 'disabled' => 'disabled' );

$expires_options = array( '1h', '6h', '12h', '24h', '2d', '3d', '7d', '14d', '30d' );
$default_expires = (string) $settings['default_expires_in'];
if ( '' !== $default_expires && ! in_array( $default_expires, $expires_options, true ) ) {
	array_unshift( $expires_options, $default_expires );
}

$session_options = array( '5m', '15m', '30m', '1h', '2h', '4h', '8h', '24h' );
$default_session = (string) $settings['default_session_duration'];
if ( '' !== $default_session && ! in_array( $default_session, $session_options, true ) ) {
	array_unshift( $session_options, $default_session );
}
?>
<div class="wrap wp-qurl-wrap">
	<h1><?php esc_html_e( 'Create qURL', 'wp-qurl' ); ?></h1>

	<?php if ( ! $configured ) : ?>
		<div class="notice notice-warning">
			<p>
				<?php
				printf(
					/* translators: %s: settings page link */
					esc_html__( 'Add your API key in %s first.', 'wp-qurl' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wp-qurl-settings' ) ) . '">' . esc_html__( 'Settings', 'wp-qurl' ) . '</a>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<div class="wp-qurl-card">
		<p class="description">
			<?php esc_html_e( 'A qURL gives one person time-limited access to a resource. The target URL is registered with LayerV as a resource the first time; later qURLs for the same URL reuse it. The qURL link is shown once after you create it.', 'wp-qurl' ); ?>
		</p>

		<form method="post" action="">
			<?php wp_nonce_field( 'wp_qurl_create' ); ?>
			<input type="hidden" name="wp_qurl_action" value="create_qurl" />

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="target_url"><?php esc_html_e( 'Target URL', 'wp-qurl' ); ?> <span class="required">*</span></label>
					</th>
					<td>
						<input type="url" name="target_url" id="target_url" class="regular-text" required maxlength="2048"
							value="<?php echo esc_attr( $prefill_target_url ); ?>"
							placeholder="https://example.com/private-page/" <?php disabled( ! $configured ); ?> />
						<p class="description"><?php esc_html_e( 'The https:// URL the qURL opens. To lock a page on this site, turn on “Protect this page with qURL” in the page editor and use that page’s URL here.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="name"><?php esc_html_e( 'Resource name', 'wp-qurl' ); ?></label>
					</th>
					<td>
						<input type="text" name="name" id="name" class="regular-text" maxlength="100" <?php disabled( ! $configured ); ?> />
						<p class="description"><?php esc_html_e( 'Shown to the people who open the qURL. Used only when the target URL is registered as a new resource; a protected page uses its title. Leave blank to use the URL.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="label"><?php esc_html_e( 'Label', 'wp-qurl' ); ?></label>
					</th>
					<td>
						<input type="text" name="label" id="label" class="regular-text" maxlength="500"
							placeholder="<?php esc_attr_e( 'e.g. Alice, contractor', 'wp-qurl' ); ?>" <?php disabled( ! $configured ); ?> />
						<p class="description"><?php esc_html_e( 'Who this qURL is for. It identifies the qURL in the list and in LayerV.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="description"><?php esc_html_e( 'Description', 'wp-qurl' ); ?></label>
					</th>
					<td>
						<textarea name="description" id="description" class="large-text" rows="3" <?php disabled( ! $configured ); ?>></textarea>
						<p class="description"><?php esc_html_e( 'A private note kept on this site only.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="expires_in"><?php esc_html_e( 'Expires in', 'wp-qurl' ); ?></label>
					</th>
					<td>
						<select name="expires_in" id="expires_in" <?php disabled( ! $configured ); ?>>
							<?php foreach ( $expires_options as $opt ) : ?>
								<option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $default_expires, $opt ); ?>>
									<?php echo esc_html( $opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'How long the qURL can be used to start a session. You can extend it later.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="session_duration"><?php esc_html_e( 'Session duration', 'wp-qurl' ); ?></label>
					</th>
					<td>
						<select name="session_duration" id="session_duration" <?php disabled( ! $configured ); ?>>
							<?php foreach ( $session_options as $opt ) : ?>
								<option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $default_session, $opt ); ?>>
									<?php echo esc_html( $opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'How long access lasts after the qURL is opened.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'One-time use', 'wp-qurl' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="one_time_use" value="1"
								<?php checked( $settings['default_one_time_use'] ); ?> <?php disabled( ! $configured ); ?> />
							<?php esc_html_e( 'The qURL is consumed the first time it is used', 'wp-qurl' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="max_sessions"><?php esc_html_e( 'Max sessions', 'wp-qurl' ); ?></label>
					</th>
					<td>
						<input type="number" name="max_sessions" id="max_sessions" min="0" max="1000"
							value="<?php echo esc_attr( $settings['default_max_sessions'] ); ?>" <?php disabled( ! $configured ); ?> />
						<p class="description"><?php esc_html_e( 'How many sessions can be open at the same time. 0 means no limit.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Create qURL', 'wp-qurl' ), 'primary', 'submit', true, $button_attrs ); ?>
		</form>
	</div>
</div>
