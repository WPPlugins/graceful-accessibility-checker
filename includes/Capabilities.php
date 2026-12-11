<?php
/**
 * Custom capabilities and the role map.
 *
 * @package GracefulAC
 */

namespace GracefulAC;

defined( 'ABSPATH' ) || exit;

/**
 * Capabilities are always combined with object scope (edit_post) at the call site.
 */
final class Capabilities {

	const VIEW   = 'graceac_view_issues';
	const IGNORE = 'graceac_ignore_issues';
	const MANAGE = 'graceac_manage';

	/**
	 * Default capability => roles map.
	 *
	 * @return array<string, string[]>
	 */
	public static function map(): array {
		$map = array(
			self::VIEW   => array( 'administrator', 'editor', 'author', 'contributor' ),
			self::IGNORE => array( 'administrator', 'editor' ),
			self::MANAGE => array( 'administrator' ),
		);

		/**
		 * Filters the default role map.
		 *
		 * @param array<string, string[]> $map Capability => role slugs.
		 */
		$filtered = apply_filters( 'graceac_capability_map', $map );
		return is_array( $filtered ) ? $filtered : $map;
	}

	/**
	 * Add the mapped capabilities to roles on the current site.
	 *
	 * @return void
	 */
	public static function sync(): void {
		foreach ( self::map() as $cap => $roles ) {
			if ( 0 !== strpos( (string) $cap, 'graceac_' ) ) {
				continue;
			}
			foreach ( (array) $roles as $role_name ) {
				$role = get_role( (string) $role_name );
				if ( $role && ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
	}

	/**
	 * Remove every graceac_* capability from every role on the current site.
	 *
	 * @return void
	 */
	public static function remove_all(): void {
		$wp_roles = wp_roles();
		foreach ( $wp_roles->role_objects as $role ) {
			foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
				if ( 0 === strpos( (string) $cap, 'graceac_' ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Can the current user see results for this post?
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function can_view_post( int $post_id ): bool {
		return $post_id > 0 && current_user_can( self::VIEW ) && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Can the current user see results for an object?
	 *
	 * @param string $object_type 'post' or 'front_page'.
	 * @param int    $object_id   Object ID.
	 * @return bool
	 */
	public static function can_view_object( string $object_type, int $object_id ): bool {
		if ( 'post' === $object_type ) {
			return self::can_view_post( $object_id );
		}
		if ( 'front_page' === $object_type ) {
			return current_user_can( self::VIEW ) && current_user_can( self::MANAGE );
		}
		return false;
	}

	/**
	 * Can the current user ignore issues on an object?
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return bool
	 */
	public static function can_ignore_on( string $object_type, int $object_id ): bool {
		return current_user_can( self::IGNORE ) && self::can_view_object( $object_type, $object_id );
	}
}
