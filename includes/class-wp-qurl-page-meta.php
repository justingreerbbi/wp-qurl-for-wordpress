<?php
/**
 * Page editor meta box for qURL protection settings.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and saves per-page qURL protection metadata, and remembers which
 * LayerV resource (CRID) each protected page is registered as.
 */
class Page_Meta {

	/**
	 * Post meta key: protection enabled.
	 */
	const META_PROTECTED = '_wp_qurl_protected';

	/**
	 * Post meta key: CRID of the resource this page is registered as.
	 */
	const META_CRID = '_wp_qurl_crid';

	/**
	 * Post meta key: target URL that resource was registered with.
	 */
	const META_TARGET = '_wp_qurl_target_url';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_page', array( __CLASS__, 'save_meta' ), 10, 2 );
	}

	/**
	 * Check whether a page is qURL-protected.
	 *
	 * @param int $post_id Page ID.
	 * @return bool
	 */
	public static function is_protected( $post_id ) {
		return '1' === get_post_meta( $post_id, self::META_PROTECTED, true );
	}

	/**
	 * IDs of published pages marked qURL-protected.
	 *
	 * @return int[]
	 */
	public static function protected_page_ids() {
		static $ids = null;
		if ( null !== $ids ) {
			return $ids;
		}

		global $wpdb;

		// Direct SQL so this cannot recurse through pre_get_posts.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND pm.meta_value = %s
				AND p.post_type = 'page' AND p.post_status = 'publish'
				LIMIT 100",
				self::META_PROTECTED,
				'1'
			)
		);

		$ids = array_values( array_filter( array_map( 'absint', (array) $found ) ) );
		return $ids;
	}

	/**
	 * CRID of the LayerV resource a page is registered as.
	 *
	 * @param int $post_id Page ID.
	 * @return string CRID, or empty string when the page is not registered yet.
	 */
	public static function crid( $post_id ) {
		return sanitize_text_field( (string) get_post_meta( absint( $post_id ), self::META_CRID, true ) );
	}

	/**
	 * Target URL the page's resource was registered with.
	 *
	 * @param int $post_id Page ID.
	 * @return string
	 */
	public static function target_url( $post_id ) {
		return (string) get_post_meta( absint( $post_id ), self::META_TARGET, true );
	}

	/**
	 * Remember which resource a page is registered as.
	 *
	 * @param int    $post_id    Page ID.
	 * @param string $crid       Resource CRID.
	 * @param string $target_url Target URL the resource protects.
	 */
	public static function set_resource( $post_id, $crid, $target_url ) {
		$post_id = absint( $post_id );
		update_post_meta( $post_id, self::META_CRID, sanitize_text_field( $crid ) );
		update_post_meta( $post_id, self::META_TARGET, esc_url_raw( $target_url ) );
	}

	/**
	 * Forget a page's resource, for example after the resource was revoked.
	 *
	 * @param int $post_id Page ID.
	 */
	public static function forget_resource( $post_id ) {
		$post_id = absint( $post_id );
		delete_post_meta( $post_id, self::META_CRID );
		delete_post_meta( $post_id, self::META_TARGET );
	}

	/**
	 * Pages registered as a given resource.
	 *
	 * @param string $crid Resource CRID.
	 * @return int[]
	 */
	public static function page_ids_for_crid( $crid ) {
		global $wpdb;

		$crid = sanitize_text_field( (string) $crid );
		if ( '' === $crid ) {
			return array();
		}

		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 20",
				self::META_CRID,
				$crid
			)
		);

		return array_values( array_filter( array_map( 'absint', (array) $found ) ) );
	}

	/**
	 * Register the meta box on the page edit screen.
	 */
	public static function add_meta_box() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return;
		}

		add_meta_box(
			'wp-qurl-protection',
			__( 'qURL protection', 'wp-qurl' ),
			array( __CLASS__, 'render_meta_box' ),
			'page',
			'side',
			'high'
		);

		add_meta_box(
			'wp-qurl-activity',
			__( 'qURLs for this page', 'wp-qurl' ),
			array( __CLASS__, 'render_activity_meta_box' ),
			'page',
			'normal',
			'default'
		);
	}

	/**
	 * Render the meta box HTML.
	 *
	 * @param \WP_Post $post Current page.
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( 'wp_qurl_page_meta', 'wp_qurl_page_meta_nonce' );

		$protected  = self::is_protected( $post->ID );
		$configured = Settings::is_configured();
		$crid       = self::crid( $post->ID );
		$synced     = $protected && Service::page_is_synced( $post->ID );
		$permalink  = get_permalink( $post->ID );
		$create_url = add_query_arg(
			array(
				'page'       => 'wp-qurl-create',
				'target_url' => rawurlencode( $permalink ),
			),
			admin_url( 'admin.php' )
		);
		?>
		<p>
			<label>
				<input type="checkbox" name="wp_qurl_protected" value="1" <?php checked( $protected ); ?> />
				<?php esc_html_e( 'Protect this page with qURL', 'wp-qurl' ); ?>
			</label>
		</p>
		<p class="description">
			<?php esc_html_e( 'Locks this page. It opens only for a visitor who arrives through an authorized qURL, and for logged-in users who can edit it.', 'wp-qurl' ); ?>
		</p>

		<?php if ( $protected ) : ?>
			<p>
				<strong><?php esc_html_e( 'Resource:', 'wp-qurl' ); ?></strong>
				<?php if ( $synced ) : ?>
					<span class="wp-qurl-status wp-qurl-status--active"><?php esc_html_e( 'Registered', 'wp-qurl' ); ?></span>
				<?php else : ?>
					<span class="wp-qurl-status wp-qurl-status--revoked"><?php esc_html_e( 'Not registered', 'wp-qurl' ); ?></span>
				<?php endif; ?>
			</p>
			<?php if ( $crid ) : ?>
				<p class="description">
					<?php esc_html_e( 'CRID:', 'wp-qurl' ); ?>
					<code title="<?php echo esc_attr( $crid ); ?>"><?php echo esc_html( substr( $crid, 0, 12 ) . '…' ); ?></code>
				</p>
			<?php endif; ?>
			<?php if ( ! $synced ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						$configured
							? __( 'The page is locked, but no qURL can open it yet. Update the page to register it with LayerV, or create a qURL for it.', 'wp-qurl' )
							: __( 'The page is locked, but no qURL can open it yet. Add your API key in qURLs → Settings.', 'wp-qurl' )
					);
					?>
				</p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( $protected && Capabilities::current_user_can_create() && $configured ) : ?>
			<p>
				<a href="<?php echo esc_url( $create_url ); ?>" class="button button-secondary" target="_blank" rel="noopener">
					<?php esc_html_e( 'Create qURL for this page', 'wp-qurl' ); ?>
				</a>
			</p>
			<p class="description">
				<?php esc_html_e( 'Opens a new tab ready to create a qURL for this page. Copy the qURL link when it appears — LayerV shows it only once.', 'wp-qurl' ); ?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * List the qURLs created for this page, grouped by resource.
	 *
	 * @param \WP_Post $post Current page.
	 */
	public static function render_activity_meta_box( $post ) {
		if ( ! self::is_protected( $post->ID ) ) {
			echo '<p class="description">' . esc_html__( 'Turn on qURL protection to see the qURLs for this page.', 'wp-qurl' ) . '</p>';
			return;
		}

		$resources = array();

		foreach ( Database::get_qurls_for_page( $post->ID, false ) as $qurl ) {
			$path_id = $qurl->crid ? $qurl->crid : $qurl->resource_id;
			if ( ! $path_id ) {
				$path_id = 'local-' . (int) $qurl->id;
			}
			if ( ! isset( $resources[ $path_id ] ) ) {
				$resources[ $path_id ] = array(
					'path_id' => $path_id,
					'qurls'   => array(),
				);
			}
			$resources[ $path_id ]['qurls'][] = $qurl;
		}

		$template = WP_QURL_PATH . 'admin/views/page-overview.php';
		if ( is_readable( $template ) ) {
			include $template;
		}
	}

	/**
	 * Save meta box values on page save.
	 *
	 * @param int      $post_id Page ID.
	 * @param \WP_Post $post    Page object.
	 */
	public static function save_meta( $post_id, $post ) {
		if ( ! isset( $_POST['wp_qurl_page_meta_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_qurl_page_meta_nonce'] ) ), 'wp_qurl_page_meta' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_page', $post_id ) ) {
			return;
		}

		$protected = ! empty( $_POST['wp_qurl_protected'] );

		if ( ! $protected ) {
			// The resource and its qURLs are left alone; the page is simply public again.
			delete_post_meta( $post_id, self::META_PROTECTED );
			return;
		}

		update_post_meta( $post_id, self::META_PROTECTED, '1' );

		// Register the page as a resource and give LayerV its origin header,
		// so the page can be opened through a qURL. Until this succeeds the
		// page stays locked for everyone but editors.
		if ( 'publish' === $post->post_status && Settings::is_configured() && ! Service::page_is_synced( $post_id ) ) {
			$result = ( new Service() )->ensure_page_resource( $post_id );
			if ( is_wp_error( $result ) ) {
				set_transient(
					'wp_qurl_admin_notice_' . get_current_user_id(),
					array(
						'type'    => 'error',
						'message' => sprintf(
							/* translators: 1: page title, 2: error message */
							__( '“%1$s” is locked, but it could not be registered with LayerV: %2$s', 'wp-qurl' ),
							get_the_title( $post_id ),
							$result->get_error_message()
						),
					),
					5 * MINUTE_IN_SECONDS
				);
			}
		}
	}
}
