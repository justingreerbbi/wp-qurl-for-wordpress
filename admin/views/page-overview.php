<?php
/**
 * Page editor overview of the qURLs created for a protected page.
 *
 * @package WP_QURL
 *
 * @var array $resources qURLs grouped by resource: path_id, qurls.
 */

defined( 'ABSPATH' ) || exit;

$resources       = isset( $resources ) && is_array( $resources ) ? $resources : array();
$can_open        = \WP_QURL\Capabilities::current_user_can_create();
$datetime_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
?>
<div class="wp-qurl-page-overview">
	<?php if ( empty( $resources ) ) : ?>
		<p class="description"><?php esc_html_e( 'No qURLs for this page yet.', 'wp-qurl' ); ?></p>
	<?php else : ?>
		<?php foreach ( $resources as $group ) : ?>
			<?php
			$path_id    = (string) ( $group['path_id'] ?? '' );
			$qurls      = $group['qurls'] ?? array();
			$has_crid   = '' !== $path_id && 0 !== strpos( $path_id, 'local-' );
			$detail_url = $can_open && $has_crid
				? add_query_arg(
					array(
						'page'        => 'wp-qurl-resource',
						'resource_id' => $path_id,
					),
					admin_url( 'admin.php' )
				)
				: '';
			?>
			<div class="wp-qurl-page-overview__resource">
				<h4>
					<?php esc_html_e( 'Resource', 'wp-qurl' ); ?>
					<?php if ( $has_crid ) : ?>
						<code title="<?php echo esc_attr( $path_id ); ?>"><?php echo esc_html( substr( $path_id, 0, 12 ) . '…' ); ?></code>
					<?php endif; ?>
					<?php if ( $detail_url ) : ?>
						<a class="button button-small" href="<?php echo esc_url( $detail_url ); ?>">
							<?php esc_html_e( 'View resource', 'wp-qurl' ); ?>
						</a>
					<?php endif; ?>
				</h4>

				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Label', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'qURL ID', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Status', 'wp-qurl' ); ?></th>
							<th><?php esc_html_e( 'Expires', 'wp-qurl' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $qurls as $qurl ) : ?>
							<?php $qurl_status = sanitize_key( (string) $qurl->status ); ?>
							<tr>
								<td><?php echo esc_html( ! empty( $qurl->label ) ? $qurl->label : '—' ); ?></td>
								<td><code><?php echo esc_html( $qurl->qurl_id ); ?></code></td>
								<td>
									<span class="wp-qurl-status wp-qurl-status--<?php echo esc_attr( $qurl_status ); ?>">
										<?php echo esc_html( \WP_QURL\Service::format_qurl_status( $qurl_status ) ); ?>
									</span>
								</td>
								<td>
									<?php
									echo ! empty( $qurl->expires_at )
										? esc_html( \WP_QURL\Service::format_display_datetime( $qurl->expires_at, $datetime_format ) )
										: '—';
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
