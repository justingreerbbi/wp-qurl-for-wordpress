<?php
/**
 * Resource view — one resource, its qURLs and its access log.
 *
 * @package WP_QURL
 *
 * @var string     $resource_id  CRID (or resource public key for older resources).
 * @var array|null $resource     Resource as LayerV returned it, or null.
 * @var array      $local_qurls  qURLs created from this site for the resource.
 * @var array      $use_counts   LayerV use count per qURL ID.
 * @var array      $access_log   Webhook events for the resource.
 * @var string     $tab          Active tab slug.
 * @var string     $api_error    API error message.
 * @var int        $page_id      Protected page registered as this resource, or 0.
 * @var bool       $just_created Whether a qURL was just created.
 * @var string     $qurl_link    One-time qURL link, empty after this view.
 */

defined( 'ABSPATH' ) || exit;

$detail_base     = add_query_arg(
	array(
		'page'        => 'wp-qurl-resource',
		'resource_id' => $resource_id,
	),
	admin_url( 'admin.php' )
);
$resource        = isset( $resource ) && is_array( $resource ) ? $resource : array();
$local_qurls     = isset( $local_qurls ) && is_array( $local_qurls ) ? $local_qurls : array();
$use_counts      = isset( $use_counts ) && is_array( $use_counts ) ? $use_counts : array();
$qurl_link       = isset( $qurl_link ) ? (string) $qurl_link : '';
$page_id         = isset( $page_id ) ? (int) $page_id : 0;
$datetime_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
$target_url      = ! empty( $resource['target_url'] )
	? (string) $resource['target_url']
	: ( ! empty( $local_qurls[0]->target_url ) ? (string) $local_qurls[0]->target_url : '' );
$resource_status = sanitize_key( (string) ( $resource['status'] ?? '' ) );
$is_revoked      = 'revoked' === $resource_status || ( ! $resource && ! $api_error && \WP_QURL\Settings::is_configured() );
$can_create      = ! $is_revoked && '' !== $target_url && \WP_QURL\Settings::is_configured();
?>
<div class="wrap wp-qurl-wrap">
	<h1><?php echo esc_html( ! empty( $resource['name'] ) ? $resource['name'] : __( 'Resource', 'wp-qurl' ) ); ?></h1>

	<p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-qurl' ) ); ?>">&larr; <?php esc_html_e( 'All resources', 'wp-qurl' ); ?></a>
	</p>

	<?php if ( $api_error ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $api_error ); ?></p></div>
	<?php endif; ?>

	<?php if ( $qurl_link ) : ?>
		<div class="notice notice-success">
			<p><strong><?php esc_html_e( 'qURL created. Copy the qURL link now: LayerV returns it once and it is not stored here.', 'wp-qurl' ); ?></strong></p>
			<p>
				<input type="text" readonly class="wp-qurl-link-input large-text" value="<?php echo esc_attr( $qurl_link ); ?>" onclick="this.select();" />
			</p>
			<p>
				<button type="button" class="button button-primary wp-qurl-copy" data-copy="<?php echo esc_attr( $qurl_link ); ?>">
					<?php esc_html_e( 'Copy qURL link', 'wp-qurl' ); ?>
				</button>
			</p>
			<p class="description"><?php esc_html_e( 'Send it only to the person it is for. Opening it yourself counts as a use, and consumes a one-time qURL.', 'wp-qurl' ); ?></p>
		</div>
	<?php elseif ( ! empty( $just_created ) ) : ?>
		<div class="notice notice-warning">
			<p><?php esc_html_e( 'The qURL link was already shown and cannot be shown again. Revoke that qURL and create a new one if the link was lost.', 'wp-qurl' ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( $is_revoked ) : ?>
		<div class="notice notice-warning inline">
			<p><?php esc_html_e( 'This resource is revoked on LayerV. Its qURLs no longer work.', 'wp-qurl' ); ?></p>
		</div>
	<?php endif; ?>

	<div class="wp-qurl-resource-meta">
		<table class="wp-qurl-meta-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'CRID', 'wp-qurl' ); ?></th>
				<td><code><?php echo esc_html( ! empty( $resource['crid'] ) ? $resource['crid'] : $resource_id ); ?></code></td>
			</tr>
			<?php if ( $target_url ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Target URL', 'wp-qurl' ); ?></th>
					<td><?php echo esc_html( $target_url ); ?></td>
				</tr>
			<?php endif; ?>
			<?php if ( $resource_status ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'wp-qurl' ); ?></th>
					<td>
						<span class="wp-qurl-status wp-qurl-status--<?php echo esc_attr( $resource_status ); ?>">
							<?php echo esc_html( \WP_QURL\Service::format_qurl_status( $resource_status ) ); ?>
						</span>
					</td>
				</tr>
			<?php endif; ?>
			<?php if ( isset( $resource['qurl_count'] ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'qURLs', 'wp-qurl' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( (int) $resource['qurl_count'] ) ); ?></td>
				</tr>
			<?php endif; ?>
			<?php if ( $page_id ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Protected page', 'wp-qurl' ); ?></th>
					<td>
						<?php $page_edit_url = get_edit_post_link( $page_id, 'raw' ); ?>
						<?php if ( $page_edit_url ) : ?>
							<a href="<?php echo esc_url( $page_edit_url ); ?>"><?php echo esc_html( get_the_title( $page_id ) ); ?></a>
						<?php else : ?>
							<?php echo esc_html( get_the_title( $page_id ) ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Origin header', 'wp-qurl' ); ?></th>
					<td>
						<?php if ( ! empty( $resource['origin_header_name'] ) && \WP_QURL\Service::page_is_synced( $page_id ) ) : ?>
							<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Set', 'wp-qurl' ); ?></span>
							<code><?php echo esc_html( $resource['origin_header_name'] ); ?></code>
							<p class="description"><?php esc_html_e( 'LayerV adds this header, with a secret only it and this site know, to every request it forwards. The page opens only for requests that carry it.', 'wp-qurl' ); ?></p>
						<?php else : ?>
							<span class="wp-qurl-status wp-qurl-status--revoked"><?php esc_html_e( 'Not set', 'wp-qurl' ); ?></span>
							<p class="description"><?php esc_html_e( 'The page is locked, but a qURL cannot open it until the origin header is set. Use “Register with LayerV” on the qURLs screen.', 'wp-qurl' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			<?php elseif ( $target_url && \WP_QURL\Service::is_site_url( $target_url ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Protection', 'wp-qurl' ); ?></th>
					<td>
						<span class="wp-qurl-status wp-qurl-status--revoked"><?php esc_html_e( 'Not protected', 'wp-qurl' ); ?></span>
						<p class="description"><?php esc_html_e( 'The target is on this site but is not a qURL-protected page, so anyone can open that URL directly. Turn on “Protect this page with qURL” in the page editor.', 'wp-qurl' ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
			<?php if ( ! empty( $resource['description'] ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Description', 'wp-qurl' ); ?></th>
					<td><?php echo esc_html( $resource['description'] ); ?></td>
				</tr>
			<?php endif; ?>
		</table>
	</div>

	<nav class="nav-tab-wrapper wp-qurl-tabs">
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'qurls', $detail_base ) ); ?>"
			class="nav-tab <?php echo 'qurls' === $tab ? 'nav-tab-active' : ''; ?>">
			<?php esc_html_e( 'qURLs', 'wp-qurl' ); ?>
		</a>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'access-log', $detail_base ) ); ?>"
			class="nav-tab <?php echo 'access-log' === $tab ? 'nav-tab-active' : ''; ?>">
			<?php esc_html_e( 'Access log', 'wp-qurl' ); ?>
		</a>
	</nav>

	<?php if ( 'access-log' === $tab ) : ?>
		<div class="wp-qurl-tab-panel">
			<?php if ( empty( $access_log ) ) : ?>
				<p><?php esc_html_e( 'No events yet. Page visits through a qURL are logged here, and LayerV events arrive through the webhook: register it under qURLs → Webhooks.', 'wp-qurl' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Event', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'qURL ID', 'wp-qurl' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $access_log as $entry ) : ?>
							<tr>
								<td><?php echo esc_html( \WP_QURL\Service::format_display_datetime( $entry->created_at ) ); ?></td>
								<td><?php echo esc_html( \WP_QURL\Service::format_event_type( $entry->event_type ) ); ?></td>
								<td><?php echo ! empty( $entry->qurl_id ) ? '<code>' . esc_html( $entry->qurl_id ) . '</code>' : '—'; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

	<?php else : /* qurls tab */ ?>
		<div class="wp-qurl-tab-panel">
			<?php if ( $can_create ) : ?>
				<div class="wp-qurl-actions">
					<h2><?php esc_html_e( 'Create qURL', 'wp-qurl' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Creates another qURL for this resource with your default session settings. Each person should get their own qURL so access can be revoked one person at a time.', 'wp-qurl' ); ?></p>
					<form method="post" class="wp-qurl-inline-form">
						<?php wp_nonce_field( 'wp_qurl_create_resource_qurl' ); ?>
						<input type="hidden" name="wp_qurl_action" value="create_resource_qurl" />
						<input type="hidden" name="resource_id" value="<?php echo esc_attr( $resource_id ); ?>" />
						<label class="screen-reader-text" for="wp-qurl-new-label"><?php esc_html_e( 'Label', 'wp-qurl' ); ?></label>
						<input type="text" name="label" id="wp-qurl-new-label" maxlength="500" placeholder="<?php esc_attr_e( 'Label: who this qURL is for', 'wp-qurl' ); ?>" />
						<label class="screen-reader-text" for="wp-qurl-new-expires"><?php esc_html_e( 'Expires in', 'wp-qurl' ); ?></label>
						<select name="expires_in" id="wp-qurl-new-expires">
							<?php foreach ( array( '1h', '24h', '7d', '30d' ) as $opt ) : ?>
								<option value="<?php echo esc_attr( $opt ); ?>" <?php selected( '24h', $opt ); ?>><?php echo esc_html( $opt ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Create qURL', 'wp-qurl' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'qURLs', 'wp-qurl' ); ?></h2>
			<?php if ( empty( $local_qurls ) ) : ?>
				<p class="description"><?php esc_html_e( 'No qURLs were created from this site for this resource.', 'wp-qurl' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Label', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'qURL ID', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Status', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Uses', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Expires', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'wp-qurl' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $local_qurls as $qurl ) : ?>
							<?php
							$qurl_status = sanitize_key( (string) $qurl->status );
							$one_time    = ! empty( $qurl->meta['one_time_use'] );
							?>
							<tr>
								<td><?php echo esc_html( ! empty( $qurl->label ) ? $qurl->label : '—' ); ?></td>
								<td>
									<code><?php echo esc_html( $qurl->qurl_id ); ?></code>
									<?php if ( $one_time ) : ?>
										<br><span class="description"><?php esc_html_e( 'One-time use', 'wp-qurl' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<span class="wp-qurl-status wp-qurl-status--<?php echo esc_attr( $qurl_status ); ?>">
										<?php echo esc_html( \WP_QURL\Service::format_qurl_status( $qurl_status ) ); ?>
									</span>
								</td>
								<td><?php echo isset( $use_counts[ $qurl->qurl_id ] ) ? esc_html( number_format_i18n( (int) $use_counts[ $qurl->qurl_id ] ) ) : '—'; ?></td>
								<td>
									<?php
									echo $qurl->expires_at
										? esc_html( \WP_QURL\Service::format_display_datetime( $qurl->expires_at, $datetime_format ) )
										: '—';
									?>
								</td>
								<td>
									<?php if ( 'active' === $qurl_status ) : ?>
										<form method="post" class="wp-qurl-row-form" onsubmit="return confirm('<?php echo esc_js( __( 'Revoke this qURL? Its open sessions end and it cannot be restored.', 'wp-qurl' ) ); ?>');">
											<?php wp_nonce_field( 'wp_qurl_revoke_qurl' ); ?>
											<input type="hidden" name="wp_qurl_action" value="revoke_qurl" />
											<input type="hidden" name="resource_id" value="<?php echo esc_attr( $resource_id ); ?>" />
											<input type="hidden" name="local_id" value="<?php echo esc_attr( $qurl->id ); ?>" />
											<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Revoke', 'wp-qurl' ); ?></button>
										</form>
										<form method="post" class="wp-qurl-row-form">
											<?php wp_nonce_field( 'wp_qurl_extend_qurl' ); ?>
											<input type="hidden" name="wp_qurl_action" value="extend_qurl" />
											<input type="hidden" name="resource_id" value="<?php echo esc_attr( $resource_id ); ?>" />
											<input type="hidden" name="local_id" value="<?php echo esc_attr( $qurl->id ); ?>" />
											<label class="screen-reader-text" for="wp-qurl-extend-<?php echo esc_attr( $qurl->id ); ?>"><?php esc_html_e( 'Extend by', 'wp-qurl' ); ?></label>
											<select name="extend_by" id="wp-qurl-extend-<?php echo esc_attr( $qurl->id ); ?>">
												<option value="1h">+1h</option>
												<option value="24h" selected>+24h</option>
												<option value="7d">+7d</option>
											</select>
											<button type="submit" class="button button-small"><?php esc_html_e( 'Extend', 'wp-qurl' ); ?></button>
										</form>
									<?php else : ?>
										—
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( ! $is_revoked && \WP_QURL\Capabilities::current_user_can_manage() ) : ?>
				<div class="wp-qurl-danger-zone">
					<h2><?php esc_html_e( 'Revoke resource', 'wp-qurl' ); ?></h2>
					<p class="description">
						<?php
						echo esc_html(
							$page_id
								? __( 'Revokes the resource and every qURL for it. The page stays locked; creating a new qURL registers it again as a new resource.', 'wp-qurl' )
								: __( 'Revokes the resource and every qURL for it. This cannot be undone.', 'wp-qurl' )
						);
						?>
					</p>
					<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Revoke this resource and all its qURLs? This cannot be undone.', 'wp-qurl' ) ); ?>');">
						<?php wp_nonce_field( 'wp_qurl_revoke_resource' ); ?>
						<input type="hidden" name="wp_qurl_action" value="revoke_resource" />
						<input type="hidden" name="resource_id" value="<?php echo esc_attr( $resource_id ); ?>" />
						<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Revoke resource', 'wp-qurl' ); ?></button>
					</form>
				</div>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>
