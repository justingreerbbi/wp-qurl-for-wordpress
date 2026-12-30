<?php
/**
 * Origin authentication for qURL-protected pages.
 *
 * LayerV serves a URL resource by forwarding each authorized request to the
 * resource's target URL. A resource can carry an origin header: a secret
 * header LayerV adds to every request it forwards, so the origin can refuse
 * every request that does not carry it. A header with the same name sent by
 * the visitor is replaced by LayerV and never reaches the origin.
 *
 * This class keeps one secret per protected page and answers one question:
 * did this request come through qURL for this page?
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and checks per-page origin header secrets.
 */
class Origin {

	/**
	 * Post meta: encrypted current secret.
	 */
	const META_SECRET = '_wp_qurl_origin_secret';

	/**
	 * Post meta: encrypted previous secret and the time it stops being accepted.
	 */
	const META_PREVIOUS = '_wp_qurl_origin_previous';

	/**
	 * Post meta: "crid|header-name" the current secret was confirmed on at LayerV.
	 */
	const META_SYNCED = '_wp_qurl_origin_synced';

	/**
	 * Default header name. LayerV refuses names starting with X-Qurl-,
	 * X-Forwarded- or Proxy-, and the headers its proxy manages.
	 */
	const DEFAULT_HEADER = 'X-Wp-Origin-Verify';

	/**
	 * How long the previous secret stays valid after a rotation. LayerV can
	 * send the previous value for a short time after a change.
	 */
	const ROTATION_GRACE = 600;

	/**
	 * Header name LayerV adds to forwarded requests.
	 *
	 * @return string
	 */
	public static function header_name() {
		/**
		 * Filter the origin header name registered on LayerV resources.
		 *
		 * Changing it requires re-syncing every protected page.
		 *
		 * @param string $name Header field name.
		 */
		$name = (string) apply_filters( 'wp_qurl_origin_header_name', self::DEFAULT_HEADER );

		return self::is_valid_header_name( $name ) ? $name : self::DEFAULT_HEADER;
	}

	/**
	 * Whether LayerV accepts a header name as an origin header.
	 *
	 * @param string $name Header field name.
	 * @return bool
	 */
	public static function is_valid_header_name( $name ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]{1,256}$/', $name ) ) {
			return false;
		}

		$lower    = strtolower( $name );
		$reserved = array(
			'host',
			'connection',
			'keep-alive',
			'te',
			'trailer',
			'transfer-encoding',
			'upgrade',
			'content-length',
			'content-type',
			'content-encoding',
			'cookie',
			'forwarded',
			'via',
			'expect',
			'x-real-ip',
			'x-request-id',
			// Replaces the visitor's own credentials, which WordPress may need.
			'authorization',
		);

		if ( in_array( $lower, $reserved, true ) ) {
			return false;
		}

		foreach ( array( 'x-forwarded-', 'x-qurl-', 'proxy-' ) as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Create a new secret value.
	 *
	 * @return string 64 hex characters.
	 */
	public static function generate_secret() {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Current secret for a page.
	 *
	 * @param int $page_id Page ID.
	 * @return string
	 */
	public static function secret( $page_id ) {
		return self::read_secret( get_post_meta( absint( $page_id ), self::META_SECRET, true ) );
	}

	/**
	 * Whether the page's current secret is confirmed on its LayerV resource.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $crid    Resource CRID the page is registered as.
	 * @return bool
	 */
	public static function is_synced( $page_id, $crid ) {
		$crid = (string) $crid;
		if ( '' === $crid || '' === self::secret( $page_id ) ) {
			return false;
		}

		return self::sync_marker( $crid ) === (string) get_post_meta( absint( $page_id ), self::META_SYNCED, true );
	}

	/**
	 * Start using a new secret, keeping the current one valid for a grace period.
	 *
	 * Call this before sending the new value to LayerV, so the origin already
	 * accepts it when LayerV starts forwarding it.
	 *
	 * @param int $page_id Page ID.
	 * @return string New secret, or empty string when it could not be stored.
	 */
	public static function stage( $page_id ) {
		$page_id = absint( $page_id );
		if ( ! $page_id ) {
			return '';
		}

		$secret    = self::generate_secret();
		$encrypted = Crypto::encrypt( $secret );
		if ( '' === $encrypted ) {
			return '';
		}

		$current = (string) get_post_meta( $page_id, self::META_SECRET, true );
		if ( '' !== $current ) {
			update_post_meta(
				$page_id,
				self::META_PREVIOUS,
				array(
					'secret' => $current,
					'until'  => time() + self::ROTATION_GRACE,
					'synced' => (string) get_post_meta( $page_id, self::META_SYNCED, true ),
				)
			);
		}

		update_post_meta( $page_id, self::META_SECRET, $encrypted );
		delete_post_meta( $page_id, self::META_SYNCED );

		return $secret;
	}

	/**
	 * Record that LayerV accepted the staged secret for a resource.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $crid    Resource CRID.
	 */
	public static function confirm( $page_id, $crid ) {
		update_post_meta( absint( $page_id ), self::META_SYNCED, self::sync_marker( $crid ) );
	}

	/**
	 * Undo a stage() whose LayerV update failed.
	 *
	 * @param int $page_id Page ID.
	 */
	public static function rollback( $page_id ) {
		$page_id  = absint( $page_id );
		$previous = get_post_meta( $page_id, self::META_PREVIOUS, true );

		delete_post_meta( $page_id, self::META_PREVIOUS );

		if ( is_array( $previous ) && ! empty( $previous['secret'] ) ) {
			// LayerV still holds the earlier secret: restore it and its sync state.
			update_post_meta( $page_id, self::META_SECRET, $previous['secret'] );
			if ( ! empty( $previous['synced'] ) ) {
				update_post_meta( $page_id, self::META_SYNCED, $previous['synced'] );
			} else {
				delete_post_meta( $page_id, self::META_SYNCED );
			}
			return;
		}

		delete_post_meta( $page_id, self::META_SECRET );
		delete_post_meta( $page_id, self::META_SYNCED );
	}

	/**
	 * Forget every stored secret for a page.
	 *
	 * @param int $page_id Page ID.
	 */
	public static function clear( $page_id ) {
		$page_id = absint( $page_id );
		delete_post_meta( $page_id, self::META_SECRET );
		delete_post_meta( $page_id, self::META_PREVIOUS );
		delete_post_meta( $page_id, self::META_SYNCED );
	}

	/**
	 * Whether the current request was forwarded by LayerV for this page.
	 *
	 * True only when the request carries the page's origin header secret.
	 * Nothing the visitor controls (Referer, cookies, query strings, IP
	 * address) is considered.
	 *
	 * @param int $page_id Page ID.
	 * @return bool
	 */
	public static function request_is_authorized( $page_id ) {
		$page_id = absint( $page_id );
		if ( ! $page_id ) {
			return false;
		}

		return self::request_matches( self::accepted_secrets( $page_id ) );
	}

	/**
	 * Whether the current request carries one of the given origin header
	 * secrets.
	 *
	 * Shared by protected pages and the sign-in gate.
	 *
	 * @param string[] $secrets Accepted secrets (64 hex characters each).
	 * @return bool
	 */
	public static function request_matches( array $secrets ) {
		$presented = self::request_value();
		if ( '' === $presented ) {
			return false;
		}

		$authorized = false;
		foreach ( $secrets as $secret ) {
			// No early exit: compare against every accepted secret.
			if ( is_string( $secret ) && '' !== $secret && hash_equals( $secret, $presented ) ) {
				$authorized = true;
			}
		}

		return $authorized;
	}

	/**
	 * Decrypt a stored secret, returning it only when it has the expected shape.
	 *
	 * @param mixed $stored Encrypted value.
	 * @return string
	 */
	public static function decrypt_secret( $stored ) {
		return self::read_secret( $stored );
	}

	/**
	 * Secrets currently accepted for a page: the current one, and the previous
	 * one while its rotation grace period lasts.
	 *
	 * @param int $page_id Page ID.
	 * @return string[]
	 */
	private static function accepted_secrets( $page_id ) {
		$secrets = array();

		$current = self::secret( $page_id );
		if ( '' !== $current ) {
			$secrets[] = $current;
		}

		$previous = get_post_meta( $page_id, self::META_PREVIOUS, true );
		if ( is_array( $previous ) && ! empty( $previous['secret'] ) && (int) ( $previous['until'] ?? 0 ) > time() ) {
			$old = self::read_secret( $previous['secret'] );
			if ( '' !== $old ) {
				$secrets[] = $old;
			}
		}

		return $secrets;
	}

	/**
	 * Whether this request carries the origin header at all, valid or not.
	 *
	 * Used for diagnostics only; access is decided by request_is_authorized().
	 *
	 * @return bool
	 */
	public static function request_has_header() {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', self::header_name() ) );
		return ! empty( $_SERVER[ $key ] );
	}

	/**
	 * The origin header value presented with this request, if it has the
	 * shape of a secret.
	 *
	 * @return string
	 */
	private static function request_value() {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', self::header_name() ) );
		if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return '';
		}

		$value = trim( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with hash_equals only.

		// Secrets are 64 hex characters; anything else cannot match.
		return preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}

	/**
	 * Decrypt a stored secret and check its shape.
	 *
	 * @param mixed $stored Encrypted meta value.
	 * @return string
	 */
	private static function read_secret( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		$secret = Crypto::decrypt( $stored );

		return is_string( $secret ) && preg_match( '/^[a-f0-9]{64}$/', $secret ) ? $secret : '';
	}

	/**
	 * Marker stored once LayerV holds the current secret.
	 *
	 * @param string $crid Resource CRID.
	 * @return string
	 */
	private static function sync_marker( $crid ) {
		return $crid . '|' . strtolower( self::header_name() );
	}
}
