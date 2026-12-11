<?php
/**
 * Custom capabilities for qURL management.
 *
 * @package WP_QURL
 */

namespace WP_QURL;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and assigns plugin capabilities.
 */
class Capabilities {

	/**
	 * Capability for full qURL management.
	 */
	const MANAGE = 'manage_qurls';

	/**
	 * Capability for creating qURLs in the admin.
	 */
	const CREATE = 'create_qurls';

	/**
	 * Capability for creating a qURL for yourself with the frontend block.
	 *
	 * The stored capability name predates the current terminology and is kept
	 * so existing roles keep working.
	 */
	const SELF_SERVICE = 'mint_qurl_self';

	/**
	 * Register capabilities on admin init (idempotent).
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'assign_role_caps' ) );
	}

	/**
	 * Assign capabilities to WordPress roles.
	 */
	public static function assign_role_caps() {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::MANAGE );
			$admin->add_cap( self::CREATE );
			$admin->add_cap( self::SELF_SERVICE );
		}

		foreach ( array( 'editor', 'author' ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( $role ) {
				$role->add_cap( self::CREATE );
				$role->add_cap( self::SELF_SERVICE );
			}
		}

		foreach ( Settings::get_self_service_roles() as $role_slug ) {
			$role = get_role( $role_slug );
			if ( $role ) {
				$role->add_cap( self::SELF_SERVICE );
			}
		}
	}

	/**
	 * Check whether the current user can manage all qURLs.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		return current_user_can( self::MANAGE );
	}

	/**
	 * Check whether the current user can create qURLs.
	 *
	 * @return bool
	 */
	public static function current_user_can_create() {
		return current_user_can( self::CREATE ) || current_user_can( self::MANAGE );
	}

	/**
	 * Check whether the current user can create a qURL for themselves with the frontend block.
	 *
	 * @return bool
	 */
	public static function current_user_can_self_serve() {
		$allowed = current_user_can( self::SELF_SERVICE );

		/**
		 * Filter whether the current user may create a frontend qURL.
		 *
		 * @param bool $allowed Default capability check result.
		 */
		$allowed = apply_filters( 'wp_qurl_user_can_self_serve', $allowed );

		return (bool) apply_filters_deprecated( 'wp_qurl_user_can_mint_self', array( $allowed ), '1.6.0', 'wp_qurl_user_can_self_serve' );
	}
}
