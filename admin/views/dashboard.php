<?php
/**
 * Resources view — protected pages and the resources that have qURLs.
 *
 * @package WP_QURL
 *
 * @var array  $rows            One row per resource: path_id, target_url, status, active_qurls, total_qurls, expires_at.
 * @var string $status_filter   Active status filter.
 * @var array  $status_counts   Row counts by status.
 * @var array  $status_labels   Human-readable status filter labels.
 * @var int    $total_row_count Total rows before filtering.
 * @var bool   $configured      Whether an API key is saved.
 * @var array  $protected_pages Protected pages: page_id, title, permalink, edit_url, crid, synced, active_qurls.
 */

defined( 'ABSPATH' ) || exit;

$dashboard_base  = admin_url( 'admin.php?page=wp-qurl' );
$protected_pages = isset( $protected_pages ) && is_array( $protected_pages ) ? $protected_pages : array();
$datetime_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
$unsynced_count  = 0;
foreach ( $protected_pages as $protected_page ) {
	if ( empty( $protected_page['synced'] ) ) {
		++$unsynced_count;
	}
}
?>
<div class="wrap wp-qurl-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'qURLs', 'wp-qurl' ); ?></h1>
	<?php if ( $configured ) : ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-qurl-create' ) ); ?>" class="page-title-action">
			<?php esc_html_e( 'Create qURL', 'wp-qurl' ); ?>
		</a>
	<?php endif; ?>
	<hr class="wp-header-end">

	<?php if ( ! $configured ) : ?>
		<div class="notice notice-warning">
			<p>
				<?php
				printf(
					/* translators: %s: settings page link */
					esc_html__( 'Add your API key in %s to get started.', 'wp-qurl' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wp-qurl-settings' ) ) . '">' . esc_html__( 'Settings', 'wp-qurl' ) . '</a>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( $protected_pages ) : ?>
		<h2><?php esc_html_e( 'Protected pages', 'wp-qurl' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Each protected page is registered with LayerV as a resource. The page opens only for requests LayerV forwards for an authorized qURL, and for logged-in users who can edit it.', 'wp-qurl' ); ?>
		</p>

		<?php if ( $unsynced_count > 0 ) : ?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					printf(
						esc_html(
							/* translators: %d: number of protected pages */
							_n(
								'%d protected page is locked but not registered with LayerV, so no qURL can open it yet.',
								'%d protected pages are locked but not registered with LayerV, so no qURL can open them yet.',
								$unsynced_count,
								'wp-qurl'
							)
						),
						(int) $unsynced_count
					);
					?>
				</p>
				<?php if ( $configured ) : ?>
					<form method="post">
						<?php wp_nonce_field( 'wp_qurl_sync_protection' ); ?>
						<input type="hidden" name="wp_qurl_action" value="sync_protection" />
						<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Register with LayerV', 'wp-qurl' ); ?></button></p>
					</form>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<table class="wp-list-table widefat fixed striped wp-qurl-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Page', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Resource', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Active qURLs', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'wp-qurl' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $protected_pages as $protected_page ) : ?>
					<?php
					$page_crid   = (string) ( $protected_page['crid'] ?? '' );
					$page_synced = ! empty( $protected_page['synced'] );
					$page_detail = $page_crid
						? add_query_arg(
							array(
								'page'        => 'wp-qurl-resource',
								'resource_id' => $page_crid,
							),
							admin_url( 'admin.php' )
						)
						: '';
					$page_create = add_query_arg(
						array(
							'page'       => 'wp-qurl-create',
							'target_url' => rawurlencode( (string) ( $protected_page['permalink'] ?? '' ) ),
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td>
							<strong>
								<?php if ( ! empty( $protected_page['edit_url'] ) ) : ?>
									<a href="<?php echo esc_url( $protected_page['edit_url'] ); ?>"><?php echo esc_html( $protected_page['title'] ? $protected_page['title'] : __( '(no title)', 'wp-qurl' ) ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $protected_page['title'] ? $protected_page['title'] : __( '(no title)', 'wp-qurl' ) ); ?>
								<?php endif; ?>
							</strong>
							<br><span class="description"><?php echo esc_html( (string) ( $protected_page['permalink'] ?? '' ) ); ?></span>
						</td>
						<td>
							<?php if ( $page_synced ) : ?>
								<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Registered', 'wp-qurl' ); ?></span>
							<?php else : ?>
								<span class="wp-qurl-status wp-qurl-status--revoked"><?php esc_html_e( 'Not registered', 'wp-qurl' ); ?></span>
							<?php endif; ?>
							<?php if ( $page_crid ) : ?>
								<br><code title="<?php echo esc_attr( $page_crid ); ?>"><?php echo esc_html( substr( $page_crid, 0, 12 ) . '…' ); ?></code>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( number_format_i18n( (int) ( $protected_page['active_qurls'] ?? 0 ) ) ); ?></td>
						<td>
							<?php if ( $configured ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $page_create ); ?>"><?php esc_html_e( 'Create qURL', 'wp-qurl' ); ?></a>
							<?php endif; ?>
							<?php if ( $page_detail ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $page_detail ); ?>"><?php esc_html_e( 'View resource', 'wp-qurl' ); ?></a>
							<?php endif; ?>
							<?php if ( $configured && $page_synced ) : ?>
								<form method="post" class="wp-qurl-row-form" onsubmit="return confirm('<?php echo esc_js( __( 'Rotate the origin header secret for this page? Existing qURLs keep working.', 'wp-qurl' ) ); ?>');">
									<?php wp_nonce_field( 'wp_qurl_rotate_origin_secret' ); ?>
									<input type="hidden" name="wp_qurl_action" value="rotate_origin_secret" />
									<input type="hidden" name="page_id" value="<?php echo esc_attr( (int) $protected_page['page_id'] ); ?>" />
									<button type="submit" class="button button-small"><?php esc_html_e( 'Rotate secret', 'wp-qurl' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Resources', 'wp-qurl' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'Resources that have qURLs created from this site. A qURL link is shown once, when the qURL is created, and is never stored.', 'wp-qurl' ); ?>
	</p>

	<?php if ( $total_row_count > 0 ) : ?>
		<ul class="subsubsub wp-qurl-status-filters">
			<?php
			$filter_links = array();
			foreach ( $status_labels as $status_key => $status_label ) {
				$count          = isset( $status_counts[ $status_key ] ) ? (int) $status_counts[ $status_key ] : 0;
				$filter_url     = add_query_arg( 'status', $status_key, $dashboard_base );
				$class          = $status_filter === $status_key ? 'current' : '';
				$filter_links[] = sprintf(
					'<li><a href="%1$s" class="%2$s">%3$s <span class="count">(%4$d)</span></a></li>',
					esc_url( $filter_url ),
					esc_attr( $class ),
					esc_html( $status_label ),
					$count
				);
			}
			echo implode( " <span aria-hidden='true'>|</span> ", $filter_links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		</ul>
		<div class="clear"></div>
	<?php endif; ?>

	<?php if ( 0 === $total_row_count ) : ?>
		<div class="wp-qurl-empty-state">
			<p><?php esc_html_e( 'No qURLs yet. Create a qURL to give someone access to a resource.', 'wp-qurl' ); ?></p>
			<?php if ( $configured ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=wp-qurl-create' ) ); ?>">
					<?php esc_html_e( 'Create qURL', 'wp-qurl' ); ?>
				</a>
			<?php endif; ?>
		</div>
	<?php elseif ( empty( $rows ) ) : ?>
		<div class="wp-qurl-empty-state">
			<p>
				<?php
				if ( '' !== $status_filter && isset( $status_labels[ $status_filter ] ) ) {
					printf(
						/* translators: %s: status label */
						esc_html__( 'No resources with the status “%s”.', 'wp-qurl' ),
						esc_html( $status_labels[ $status_filter ] )
					);
				} else {
					esc_html_e( 'No resources match this filter.', 'wp-qurl' );
				}
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( add_query_arg( 'status', '', $dashboard_base ) ); ?>">
					<?php esc_html_e( 'Show all', 'wp-qurl' ); ?>
				</a>
			</p>
		</div>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped wp-qurl-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Target URL', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'qURLs', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Next expiry', 'wp-qurl' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'wp-qurl' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $res ) : ?>
					<?php
					$path_id    = $res['path_id'] ?? '';
					$row_status = sanitize_key( $res['status'] ?? 'revoked' );
					$detail_url = add_query_arg(
						array(
							'page'        => 'wp-qurl-resource',
							'resource_id' => $path_id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td>
							<strong>
								<a href="<?php echo esc_url( $detail_url ); ?>">
									<?php echo esc_html( ! empty( $res['target_url'] ) ? $res['target_url'] : '—' ); ?>
								</a>
							</strong>
							<br><code title="<?php echo esc_attr( $path_id ); ?>"><?php echo esc_html( substr( (string) $path_id, 0, 12 ) . '…' ); ?></code>
						</td>
						<td>
							<span class="wp-qurl-status wp-qurl-status--<?php echo esc_attr( $row_status ); ?>">
								<?php echo esc_html( \WP_QURL\Service::format_qurl_status( $row_status ) ); ?>
							</span>
						</td>
						<td>
							<?php
							printf(
								/* translators: 1: active qURLs, 2: all qURLs */
								esc_html__( '%1$s active of %2$s', 'wp-qurl' ),
								esc_html( number_format_i18n( (int) ( $res['active_qurls'] ?? 0 ) ) ),
								esc_html( number_format_i18n( (int) ( $res['total_qurls'] ?? 0 ) ) )
							);
							?>
						</td>
						<td>
							<?php
							echo ! empty( $res['expires_at'] )
								? esc_html( \WP_QURL\Service::format_display_datetime( $res['expires_at'], $datetime_format ) )
								: '—';
							?>
						</td>
						<td>
							<a class="button button-small" href="<?php echo esc_url( $detail_url ); ?>">
								<?php esc_html_e( 'View resource', 'wp-qurl' ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
