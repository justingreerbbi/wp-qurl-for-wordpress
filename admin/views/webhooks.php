<?php
/**
 * Webhooks management view.
 *
 * @package WP_QURL
 *
 * @var bool   $configured     Whether API key is set.
 * @var string $webhook_url    Local receiver URL.
 * @var array  $status         Combined webhook status from Webhook_Manager.
 * @var array  $event_types    Available event types from LayerV API.
 * @var array  $default_events Default subscribed events.
 */

defined( 'ABSPATH' ) || exit;

$is_registered = ! empty( $status['registered_locally'] );
$remote        = $status['remote'] ?? null;
$subscribed    = $status['events'] ?? $default_events;
$button_attrs  = $configured ? array() : array( 'disabled' => 'disabled' );

// Build a map of event type => description from API.
$event_catalog = array();
foreach ( $event_types as $item ) {
	if ( is_array( $item ) && ! empty( $item['type'] ) ) {
		$event_catalog[ $item['type'] ] = $item['description'] ?? '';
	} elseif ( is_string( $item ) ) {
		$event_catalog[ $item ] = '';
	}
}

// Fallback catalog when API event list is unavailable.
if ( empty( $event_catalog ) ) {
	foreach ( array_unique( array_merge( $default_events, array( 'token.minted', 'token.expired', 'quota.warning', 'quota.exceeded' ) ) ) as $type ) {
		$event_catalog[ $type ] = '';
	}
}
?>
<div class="wrap wp-qurl-wrap">
	<h1><?php esc_html_e( 'Webhooks', 'wp-qurl' ); ?></h1>

	<p class="description">
		<?php esc_html_e( 'LayerV sends an event to this site when a qURL is created, accessed, denied, updated, revoked or consumed. Events fill the access log and keep each qURL’s status current here.', 'wp-qurl' ); ?>
	</p>

	<?php if ( ! $configured ) : ?>
		<div class="notice notice-warning">
			<p>
				<?php
				printf(
					esc_html__( 'Add your API key in %s first.', 'wp-qurl' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wp-qurl-settings' ) ) . '">' . esc_html__( 'Settings', 'wp-qurl' ) . '</a>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( 'Status', 'wp-qurl' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Webhook URL', 'wp-qurl' ); ?></th>
				<td>
					<p><?php esc_html_e( 'A private URL on this site. It is registered with LayerV for you and is not shown here.', 'wp-qurl' ); ?></p>
					<?php if ( 0 !== strpos( $webhook_url, 'https://' ) ) : ?>
						<p class="description" style="color:#d63638;">
							<?php esc_html_e( 'LayerV delivers webhooks only to https:// URLs.', 'wp-qurl' ); ?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Webhook', 'wp-qurl' ); ?></th>
				<td>
					<?php if ( $is_registered ) : ?>
						<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Registered', 'wp-qurl' ); ?></span>
					<?php else : ?>
						<span class="wp-qurl-status wp-qurl-status--revoked"><?php esc_html_e( 'Not registered', 'wp-qurl' ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Signing secret', 'wp-qurl' ); ?></th>
				<td>
					<?php if ( ! empty( $status['has_secret'] ) ) : ?>
						<span style="color:green;">&#10003; <?php esc_html_e( 'Saved', 'wp-qurl' ); ?></span>
					<?php else : ?>
						<span style="color:#d63638;"><?php esc_html_e( 'Missing. Events cannot be verified and are rejected. Register the webhook or regenerate the signing secret.', 'wp-qurl' ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<?php
			$last_received = get_option( \WP_QURL\Webhook::LAST_RECEIVED_OPTION );
			$last_rejected = get_option( \WP_QURL\Webhook::LAST_REJECTED_OPTION );
			$received_time = is_array( $last_received ) ? (int) ( $last_received['time'] ?? 0 ) : 0;
			$rejected_time = is_array( $last_rejected ) ? (int) ( $last_rejected['time'] ?? 0 ) : 0;
			?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last event received', 'wp-qurl' ); ?></th>
				<td>
					<?php if ( $received_time ) : ?>
						<?php
						printf(
							/* translators: 1: event label, 2: date and time */
							esc_html__( '%1$s at %2$s', 'wp-qurl' ),
							esc_html( \WP_QURL\Service::format_event_type( $last_received['detail'] ?? '' ) ),
							esc_html( wp_date( \WP_QURL\Service::site_datetime_format(), $received_time ) )
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'None since version 1.6.1 was installed.', 'wp-qurl' ); ?>
					<?php endif; ?>
				</td>
			</tr>
			<?php if ( $rejected_time && $rejected_time >= $received_time ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last rejected delivery', 'wp-qurl' ); ?></th>
					<td>
						<span style="color:#d63638;">
							<?php
							printf(
								/* translators: 1: date and time, 2: event type */
								esc_html__( '%1$s (%2$s)', 'wp-qurl' ),
								esc_html( wp_date( \WP_QURL\Service::site_datetime_format(), $rejected_time ) ),
								esc_html( ! empty( $last_rejected['event'] ) ? $last_rejected['event'] : __( 'unknown event', 'wp-qurl' ) )
							);
							?>
						</span>
						<p class="description"><?php echo esc_html( \WP_QURL\Webhook::rejection_message( (string) ( $last_rejected['detail'] ?? '' ) ) ); ?></p>
						<?php if ( isset( $last_rejected['clock_skew'] ) && null !== $last_rejected['clock_skew'] ) : ?>
							<p class="description">
								<?php
								printf(
									/* translators: %d: seconds */
									esc_html__( 'Server clock minus delivery timestamp: %d seconds.', 'wp-qurl' ),
									(int) $last_rejected['clock_skew']
								);
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			<?php endif; ?>
			<?php if ( $remote ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status on LayerV', 'wp-qurl' ); ?></th>
					<td>
						<?php echo esc_html( ucfirst( $remote['status'] ?? 'unknown' ) ); ?>
						<?php if ( isset( $remote['failure_count'] ) ) : ?>
							&nbsp;·&nbsp;
							<?php
							printf(
								/* translators: %d: consecutive failure count */
								esc_html__( '%d consecutive failed deliveries', 'wp-qurl' ),
								(int) $remote['failure_count']
							);
							?>
						<?php endif; ?>
						<?php if ( isset( $remote['last_delivery_success'] ) ) : ?>
							&nbsp;·&nbsp;
							<?php echo ! empty( $remote['last_delivery_success'] ) ? esc_html__( 'Last delivery: success', 'wp-qurl' ) : esc_html__( 'Last delivery: failed', 'wp-qurl' ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php elseif ( ! empty( $status['remote_error'] ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'LayerV error', 'wp-qurl' ); ?></th>
					<td><span style="color:#d63638;"><?php echo esc_html( $status['remote_error'] ); ?></span></td>
				</tr>
			<?php endif; ?>
		</table>
	</div>

	<div class="wp-qurl-card">
		<h2><?php esc_html_e( 'Events', 'wp-qurl' ); ?></h2>
		<form method="post">
			<?php if ( $is_registered ) : ?>
				<?php wp_nonce_field( 'wp_qurl_update_webhook_events' ); ?>
				<input type="hidden" name="wp_qurl_action" value="update_webhook_events" />
			<?php else : ?>
				<?php wp_nonce_field( 'wp_qurl_register_webhook' ); ?>
				<input type="hidden" name="wp_qurl_action" value="register_webhook" />
			<?php endif; ?>

			<fieldset class="wp-qurl-event-list">
				<?php foreach ( $event_catalog as $type => $description ) : ?>
					<label class="wp-qurl-event-item">
						<input type="checkbox" name="webhook_events[]" value="<?php echo esc_attr( $type ); ?>"
							<?php checked( in_array( $type, $subscribed, true ) ); ?>
							<?php disabled( ! $configured ); ?> />
						<code><?php echo esc_html( $type ); ?></code>
						<?php if ( $description ) : ?>
							<span class="description">— <?php echo esc_html( $description ); ?></span>
						<?php endif; ?>
					</label>
				<?php endforeach; ?>
			</fieldset>

			<p class="submit">
				<?php if ( $is_registered ) : ?>
					<?php submit_button( __( 'Save events', 'wp-qurl' ), 'primary', 'submit', false, $button_attrs ); ?>
				<?php else : ?>
					<?php submit_button( __( 'Register webhook', 'wp-qurl' ), 'primary', 'submit', false, $button_attrs ); ?>
				<?php endif; ?>
			</p>
		</form>
	</div>

	<?php if ( $is_registered ) : ?>
		<div class="wp-qurl-card">
			<h2><?php esc_html_e( 'Actions', 'wp-qurl' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Sync the webhook URL after the site address changes. Regenerate the signing secret if deliveries fail signature verification.', 'wp-qurl' ); ?></p>

			<form method="post" style="display:inline-block;margin-right:8px;">
				<?php wp_nonce_field( 'wp_qurl_sync_webhook_url' ); ?>
				<input type="hidden" name="wp_qurl_action" value="sync_webhook_url" />
				<?php submit_button( __( 'Sync webhook URL', 'wp-qurl' ), 'secondary', 'submit', false ); ?>
			</form>

			<form method="post" style="display:inline-block;margin-right:8px;" onsubmit="return confirm('<?php echo esc_js( __( 'Regenerate the signing secret? The current one stops working immediately.', 'wp-qurl' ) ); ?>');">
				<?php wp_nonce_field( 'wp_qurl_regenerate_webhook_secret' ); ?>
				<input type="hidden" name="wp_qurl_action" value="regenerate_webhook_secret" />
				<?php submit_button( __( 'Regenerate signing secret', 'wp-qurl' ), 'secondary', 'submit', false ); ?>
			</form>

			<form method="post" style="display:inline-block;" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this webhook from LayerV? Events stop arriving and qURL statuses here are no longer kept current.', 'wp-qurl' ) ); ?>');">
				<?php wp_nonce_field( 'wp_qurl_unregister_webhook' ); ?>
				<input type="hidden" name="wp_qurl_action" value="unregister_webhook" />
				<?php submit_button( __( 'Delete webhook', 'wp-qurl' ), 'delete', 'submit', false ); ?>
			</form>
		</div>
	<?php endif; ?>

	<?php if ( ! empty( $status['deliveries'] ) ) : ?>
		<div class="wp-qurl-card">
			<h2><?php esc_html_e( 'Recent deliveries', 'wp-qurl' ); ?></h2>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Event', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'Status', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'Response code', 'wp-qurl' ); ?></th>
						<th><?php esc_html_e( 'Time', 'wp-qurl' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $status['deliveries'] as $delivery ) : ?>
						<?php if ( ! is_array( $delivery ) ) { continue; } ?>
						<tr>
							<td><?php echo esc_html( \WP_QURL\Service::format_event_type( $delivery['event_type'] ?? ( $delivery['event'] ?? '' ) ) ); ?></td>
							<td><?php echo esc_html( $delivery['status'] ?? '' ); ?></td>
							<td><?php echo esc_html( $delivery['response_code'] ?? ( $delivery['response_status'] ?? ( $delivery['http_status'] ?? '—' ) ) ); ?></td>
							<td>
								<?php
								$ts = $delivery['created_at'] ?? '';
								echo esc_html( \WP_QURL\Service::format_display_datetime( $ts ) );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</div>
