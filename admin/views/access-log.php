<?php
/**
 * Access log view — events LayerV delivered to the webhook.
 *
 * @package WP_QURL
 *
 * @var array  $log        Paginated access log from the database.
 * @var string $filter     Event type filter.
 * @var int    $page       Current page.
 * @var bool   $configured Whether an API key is saved.
 * @var array  $page_requests Last protected-page request served through qURL
 *                            and last one refused (managers only).
 */

defined( 'ABSPATH' ) || exit;

$page_requests = isset( $page_requests ) && is_array( $page_requests ) ? $page_requests : array();

$wp_qurl_request_time = static function ( $entry ) {
	return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] );
};
$wp_qurl_request_page = static function ( $entry ) {
	$title = get_the_title( (int) ( $entry['page_id'] ?? 0 ) );
	return '' !== $title ? $title : '#' . (int) ( $entry['page_id'] ?? 0 );
};
$wp_qurl_log_results = array(
	'written'   => __( 'access log entry written', 'wp-qurl' ),
	'throttled' => __( 'not logged again: the same visitor was logged in the last 10 minutes', 'wp-qurl' ),
	'failed'    => __( 'the access log entry could not be written', 'wp-qurl' ),
	'off'       => __( 'not logged: turned off by the wp_qurl_log_page_served filter', 'wp-qurl' ),
	'skipped'   => __( 'not logged: only page loads (GET and POST) are logged', 'wp-qurl' ),
);
$wp_qurl_block_reasons = array(
	'no_header'       => __( 'the request did not come through LayerV (no origin header)', 'wp-qurl' ),
	'header_mismatch' => __( 'the origin header did not match this page’s secret', 'wp-qurl' ),
);

$event_types = array_merge(
	array( '' => __( 'All events', 'wp-qurl' ) ),
	array_intersect_key(
		\WP_QURL\Service::event_type_labels(),
		array_flip( array_merge( array( 'page.served' ), \WP_QURL\Webhook_Manager::DEFAULT_EVENTS ) )
	)
);
if ( '' !== $filter && ! isset( $event_types[ $filter ] ) ) {
	$event_types[ $filter ] = \WP_QURL\Service::format_event_type( $filter );
}
?>
<div class="wrap wp-qurl-wrap">
	<h1><?php esc_html_e( 'Access log', 'wp-qurl' ); ?></h1>

	<p class="description">
		<?php
		printf(
			/* translators: %s: WordPress timezone string */
			esc_html__( 'Events LayerV sent to this site’s webhook for your resources and qURLs, and each time a protected page was served through a qURL. Times use the site timezone (%s).', 'wp-qurl' ),
			esc_html( wp_timezone_string() )
		);
		?>
	</p>

	<form method="get" class="wp-qurl-filter-form">
		<input type="hidden" name="page" value="wp-qurl-access-log" />
		<label class="screen-reader-text" for="wp-qurl-event-type"><?php esc_html_e( 'Event', 'wp-qurl' ); ?></label>
		<select name="event_type" id="wp-qurl-event-type" onchange="this.form.submit()">
			<?php foreach ( $event_types as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filter, $value ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
	</form>

	<?php if ( $page_requests ) : ?>
		<div class="wp-qurl-page-requests">
			<h2><?php esc_html_e( 'Protected page requests', 'wp-qurl' ); ?></h2>
			<ul>
				<?php if ( ! empty( $page_requests['served']['time'] ) ) : ?>
					<?php $served = $page_requests['served']; ?>
					<li>
						<strong><?php esc_html_e( 'Last served through qURL:', 'wp-qurl' ); ?></strong>
						<?php
						printf(
							/* translators: 1: date and time, 2: page title, 3: what happened to the log entry */
							esc_html__( '%1$s, %2$s — %3$s', 'wp-qurl' ),
							esc_html( $wp_qurl_request_time( $served ) ),
							esc_html( $wp_qurl_request_page( $served ) ),
							esc_html( $wp_qurl_log_results[ $served['log'] ?? '' ] ?? (string) ( $served['log'] ?? '' ) )
						);
						if ( ! empty( $served['error'] ) ) {
							echo ' <code>' . esc_html( $served['error'] ) . '</code>';
						}
						?>
					</li>
				<?php endif; ?>
				<?php if ( ! empty( $page_requests['blocked']['time'] ) ) : ?>
					<?php $blocked = $page_requests['blocked']; ?>
					<li>
						<strong><?php esc_html_e( 'Last refused:', 'wp-qurl' ); ?></strong>
						<?php
						printf(
							/* translators: 1: date and time, 2: page title, 3: why it was refused */
							esc_html__( '%1$s, %2$s — %3$s', 'wp-qurl' ),
							esc_html( $wp_qurl_request_time( $blocked ) ),
							esc_html( $wp_qurl_request_page( $blocked ) ),
							esc_html( $wp_qurl_block_reasons[ $blocked['reason'] ?? '' ] ?? (string) ( $blocked['reason'] ?? '' ) )
						);
						?>
					</li>
				<?php endif; ?>
			</ul>
			<p class="description"><?php esc_html_e( 'Logged-in editors opening the page directly are not listed here.', 'wp-qurl' ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( empty( $log['items'] ) ) : ?>
		<p><?php esc_html_e( 'No events yet. Events arrive through the webhook: register it under qURLs → Webhooks.', 'wp-qurl' ); ?></p>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'wp-qurl' ); ?></th>
					<th><?php esc_html_e( 'Event', 'wp-qurl' ); ?></th>
					<th><?php esc_html_e( 'qURL ID', 'wp-qurl' ); ?></th>
					<th><?php esc_html_e( 'Resource', 'wp-qurl' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $log['items'] as $entry ) : ?>
					<?php
					$entry_resource = ! empty( $entry->crid ) ? (string) $entry->crid : (string) ( $entry->resource_id ?? '' );
					$entry_url      = $entry_resource
						? add_query_arg(
							array(
								'page'        => 'wp-qurl-resource',
								'resource_id' => $entry_resource,
							),
							admin_url( 'admin.php' )
						)
						: '';
					?>
					<tr>
						<td><?php echo esc_html( \WP_QURL\Service::format_display_datetime( $entry->created_at ) ); ?></td>
						<td><?php echo esc_html( \WP_QURL\Service::format_event_type( $entry->event_type ) ); ?></td>
						<td><?php echo ! empty( $entry->qurl_id ) ? '<code>' . esc_html( $entry->qurl_id ) . '</code>' : '—'; ?></td>
						<td>
							<?php if ( $entry_url ) : ?>
								<a href="<?php echo esc_url( $entry_url ); ?>"><code title="<?php echo esc_attr( $entry_resource ); ?>"><?php echo esc_html( substr( $entry_resource, 0, 12 ) . '…' ); ?></code></a>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		$total_pages = (int) ceil( $log['total'] / 50 );
		if ( $total_pages > 1 ) :
			?>
			<div class="tablenav bottom">
				<div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'    => add_query_arg( 'paged', '%#%' ),
								'format'  => '',
								'current' => $page,
								'total'   => $total_pages,
							)
						)
					);
					?>
				</div>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
