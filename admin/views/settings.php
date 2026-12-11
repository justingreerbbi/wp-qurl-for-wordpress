<?php
/**
 * Settings view — API key, qURL defaults and block settings.
 *
 * @package WP_QURL
 *
 * @var array $settings   Plugin settings.
 * @var bool  $configured Whether API is configured.
 * @var array|null $quota Quota data from API.
 * @var string $quota_error API error when fetching quota.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wp-qurl-wrap">
	<h1><?php esc_html_e( 'qURL settings', 'wp-qurl' ); ?></h1>

	<?php if ( $configured ) : ?>
		<h2><?php esc_html_e( 'Quota', 'wp-qurl' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Plan and usage for the LayerV account this API key belongs to.', 'wp-qurl' ); ?></p>

		<?php if ( $quota_error ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $quota_error ); ?></p></div>
		<?php elseif ( $quota ) : ?>
			<div class="wp-qurl-quota-card">
				<?php if ( ! empty( $quota['plan'] ) ) : ?>
					<p>
						<strong><?php esc_html_e( 'Plan:', 'wp-qurl' ); ?></strong>
						<?php echo esc_html( ucfirst( (string) $quota['plan'] ) ); ?>
					</p>
				<?php endif; ?>

				<?php if ( ! empty( $quota['period_start'] ) || ! empty( $quota['period_end'] ) ) : ?>
					<p>
						<strong><?php esc_html_e( 'Billing period:', 'wp-qurl' ); ?></strong>
						<?php
						echo esc_html(
							\WP_QURL\Service::format_display_datetime( $quota['period_start'] ?? '', get_option( 'date_format' ) )
							. ' – '
							. \WP_QURL\Service::format_display_datetime( $quota['period_end'] ?? '', get_option( 'date_format' ) )
						);
						?>
					</p>
				<?php endif; ?>

				<?php
				$usage       = ( isset( $quota['usage'] ) && is_array( $quota['usage'] ) ) ? $quota['usage'] : array();
				$limits      = ( isset( $quota['rate_limits'] ) && is_array( $quota['rate_limits'] ) ) ? $quota['rate_limits'] : array();
				$active_used = $usage['active_resources'] ?? ( $usage['active_qurls'] ?? null );
				$active_max  = $limits['max_active_resources'] ?? ( $limits['max_active_qurls'] ?? null );
				$active_pct  = $usage['active_resources_percent'] ?? ( $usage['active_qurls_percent'] ?? null );
				?>
				<?php if ( $usage ) : ?>
					<table class="widefat striped" style="margin-top:1em;">
						<tbody>
							<?php if ( isset( $usage['qurls_created'] ) ) : ?>
								<tr>
									<th scope="row"><?php esc_html_e( 'qURLs created', 'wp-qurl' ); ?></th>
									<td><?php echo esc_html( \WP_QURL\Service::format_quota_count( $usage['qurls_created'], $limits['max_qurls'] ?? null ) ); ?></td>
								</tr>
							<?php endif; ?>
							<?php if ( null !== $active_used ) : ?>
								<tr>
									<th scope="row"><?php esc_html_e( 'Active resources', 'wp-qurl' ); ?></th>
									<td><?php echo esc_html( \WP_QURL\Service::format_quota_count( $active_used, $active_max ) ); ?></td>
								</tr>
							<?php endif; ?>
							<?php if ( is_numeric( $active_pct ) ) : ?>
								<tr>
									<th scope="row"><?php esc_html_e( 'Active resources used', 'wp-qurl' ); ?></th>
									<td><?php echo esc_html( \WP_QURL\Service::format_quota_percent( $active_pct ) ); ?></td>
								</tr>
							<?php endif; ?>
							<?php if ( isset( $usage['total_accesses'] ) ) : ?>
								<tr>
									<th scope="row"><?php esc_html_e( 'Total accesses', 'wp-qurl' ); ?></th>
									<td><?php echo esc_html( \WP_QURL\Service::format_quota_count( $usage['total_accesses'] ) ); ?></td>
								</tr>
							<?php endif; ?>
						</tbody>
					</table>
				<?php endif; ?>

			</div>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'LayerV returned no quota details.', 'wp-qurl' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>

		<form method="post" action="" autocomplete="off">
		<?php wp_nonce_field( 'wp_qurl_save_settings' ); ?>
		<input type="hidden" name="wp_qurl_action" value="save_settings" />
		<input type="text" name="wp_qurl_username" value="" autocomplete="username" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;height:0;width:0;opacity:0;" />

		<h2><?php esc_html_e( 'LayerV API', 'wp-qurl' ); ?></h2>
		<p class="description">
			<?php
			printf(
				/* translators: %s: LayerV API documentation URL */
				esc_html__( 'Create an API key with the qurl:read and qurl:write scopes in your LayerV account. Documentation: %s', 'wp-qurl' ),
				'<a href="https://layerv.ai/docs/" target="_blank" rel="noopener">layerv.ai/docs</a>'
			);
			?>
		</p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="api_base_url"><?php esc_html_e( 'API base URL', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="url" name="api_base_url" id="api_base_url" class="regular-text"
						value="<?php echo esc_attr( $settings['api_base_url'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Keep https://api.layerv.ai unless LayerV gave you another one.', 'wp-qurl' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="wp_qurl_api_key"><?php esc_html_e( 'API key', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="password" name="wp_qurl_api_key" id="wp_qurl_api_key" class="regular-text"
						autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other"
						readonly onfocus="this.removeAttribute('readonly');"
						placeholder="<?php echo $configured ? esc_attr__( 'Leave blank to keep the current key', 'wp-qurl' ) : esc_attr__( 'Paste your LayerV API key', 'wp-qurl' ); ?>" />
					<p class="description">
						<?php esc_html_e( 'Stored encrypted. Leave blank to keep the saved key.', 'wp-qurl' ); ?>
					</p>
					<?php if ( $configured ) : ?>
						<p class="description" style="color:green;">&#10003; <?php esc_html_e( 'An API key is saved.', 'wp-qurl' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'qURL defaults', 'wp-qurl' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Starting values on the Create qURL screen. Durations are a number and a unit: s, m, h or d, for example 30m, 24h or 7d.', 'wp-qurl' ); ?></p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="default_expires_in"><?php esc_html_e( 'Expires in', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="text" name="default_expires_in" id="default_expires_in" class="regular-text"
						value="<?php echo esc_attr( $settings['default_expires_in'] ); ?>" placeholder="24h" />
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="default_session_duration"><?php esc_html_e( 'Session duration', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="text" name="default_session_duration" id="default_session_duration" class="regular-text"
						value="<?php echo esc_attr( $settings['default_session_duration'] ); ?>" placeholder="1h" />
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'One-time use', 'wp-qurl' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="default_one_time_use" value="1"
							<?php checked( $settings['default_one_time_use'] ); ?> />
						<?php esc_html_e( 'New qURLs are consumed the first time they are used', 'wp-qurl' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="default_max_sessions"><?php esc_html_e( 'Max sessions', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="number" name="default_max_sessions" id="default_max_sessions" min="0" max="1000"
						value="<?php echo esc_attr( $settings['default_max_sessions'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Sessions that can be open at the same time, 0 to 1000. 0 means no limit.', 'wp-qurl' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Create qURL block', 'wp-qurl' ); ?></h2>
		<p class="description"><?php esc_html_e( 'The Create qURL block lets visitors or logged-in users create a one-time qURL for themselves. These settings apply to every qURL the block creates.', 'wp-qurl' ); ?></p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="frontend_block_expires_in"><?php esc_html_e( 'Expires in', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="text" name="frontend_block_expires_in" id="frontend_block_expires_in" class="regular-text"
						value="<?php echo esc_attr( $settings['frontend_block_expires_in'] ); ?>" placeholder="24h" />
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="frontend_block_session_duration"><?php esc_html_e( 'Session duration', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="text" name="frontend_block_session_duration" id="frontend_block_session_duration" class="regular-text"
						value="<?php echo esc_attr( $settings['frontend_block_session_duration'] ); ?>" placeholder="1h" />
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="frontend_mint_daily_limit"><?php esc_html_e( 'Daily limit', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<input type="number" name="frontend_mint_daily_limit" id="frontend_mint_daily_limit" min="0" max="1000"
						value="<?php echo esc_attr( $settings['frontend_mint_daily_limit'] ); ?>" />
					<p class="description"><?php esc_html_e( 'qURLs one person can create per day for the same target URL. 0 means no limit.', 'wp-qurl' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="frontend_allowed_hosts"><?php esc_html_e( 'Allowed target hosts', 'wp-qurl' ); ?></label>
				</th>
				<td>
					<textarea name="frontend_allowed_hosts" id="frontend_allowed_hosts" class="large-text" rows="3"><?php echo esc_textarea( $settings['frontend_allowed_hosts'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Hosts other than this site that the block may use as a target URL. One host per line.', 'wp-qurl' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Roles that can use the block', 'wp-qurl' ); ?></th>
				<td>
					<?php
					$self_service_roles = \WP_QURL\Settings::get_self_service_roles();
					foreach ( wp_roles()->roles as $role_slug => $role_data ) :
						?>
						<label style="display:block;margin-bottom:4px;">
							<input type="checkbox" name="frontend_mint_roles[]" value="<?php echo esc_attr( $role_slug ); ?>"
								<?php checked( in_array( $role_slug, $self_service_roles, true ) ); ?> />
							<?php echo esc_html( translate_user_role( $role_data['name'] ) ); ?>
						</label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Administrators, editors and authors can always create qURLs.', 'wp-qurl' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Access log', 'wp-qurl' ); ?></h2>
		<p class="description">
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: %s: Link to the Webhooks administration page. */
					__( 'The access log is filled by LayerV webhook events. Register the webhook on the %s screen.', 'wp-qurl' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wp-qurl-webhooks' ) ) . '">' . esc_html__( 'Webhooks', 'wp-qurl' ) . '</a>'
				)
			);
			?>
		</p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Event payloads', 'wp-qurl' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="enable_webhook_logging" value="1"
							<?php checked( $settings['enable_webhook_logging'] ); ?> />
						<?php esc_html_e( 'Store the full payload of each webhook event', 'wp-qurl' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Webhook URL', 'wp-qurl' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="regenerate_webhook_token" value="1" />
						<?php esc_html_e( 'Generate a new private webhook URL and update it on LayerV', 'wp-qurl' ); ?>
					</label>
				</td>
			</tr>
		</table>

		<?php submit_button( __( 'Save settings', 'wp-qurl' ) ); ?>
	</form>

	<form method="post" class="wp-qurl-test-form">
		<?php wp_nonce_field( 'wp_qurl_test_connection' ); ?>
		<input type="hidden" name="wp_qurl_action" value="test_connection" />
		<?php submit_button( __( 'Test connection', 'wp-qurl' ), 'secondary', 'submit', false ); ?>
		<p class="description"><?php esc_html_e( 'Calls LayerV with the saved API key.', 'wp-qurl' ); ?></p>
	</form>
</div>
