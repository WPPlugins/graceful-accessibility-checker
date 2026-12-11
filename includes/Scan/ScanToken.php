<?php
/**
 * Scan tokens and scan target URLs.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A scan token is a user- and object-bound WordPress nonce.
 */
final class ScanToken {

	const QUERY_TOKEN  = 'graceac_scan';
	const QUERY_TARGET = 'graceac_target';

	/**
	 * Nonce action for an object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return string
	 */
	private static function action( string $object_type, int $object_id ): string {
		return 'graceac_scan_' . $object_type . '_' . $object_id;
	}

	/**
	 * Create a token for the current user.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return string
	 */
	public static function create( string $object_type, int $object_id ): string {
		return wp_create_nonce( self::action( $object_type, $object_id ) );
	}

	/**
	 * Verify a token for the current user.
	 *
	 * @param string $token       Token.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return bool
	 */
	public static function verify( string $token, string $object_type, int $object_id ): bool {
		if ( '' === $token || ! preg_match( '/^[a-f0-9]{10}$/', $token ) ) {
			return false;
		}
		return false !== wp_verify_nonce( $token, self::action( $object_type, $object_id ) );
	}

	/**
	 * Which saved version of an object a scan sees: the latest autosave in a preview (as WordPress shows it),
	 * otherwise the saved post. Changes whenever that content is saved again, including two saves within the same
	 * second (the stamp includes a hash of the saved fields, not only the one-second modified time).
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param bool   $preview     Preview (autosave) view.
	 * @return string
	 */
	public static function stamp( string $object_type, int $object_id, bool $preview ): string {
		if ( 'post' !== $object_type ) {
			return 'front';
		}
		$post = get_post( $object_id );
		if ( ! $post ) {
			return '';
		}
		if ( $preview ) {
			$autosave = wp_get_post_autosave( $object_id );
			if ( $autosave ) {
				return 'a' . (int) $autosave->ID . '.' . self::version( $autosave );
			}
		}
		return 'p' . (int) $post->ID . '.' . self::version( $post );
	}

	/**
	 * Version of a saved post or autosave: modified time plus a hash of the fields that make up the page.
	 *
	 * @param \WP_Post $post Post or autosave.
	 * @return string
	 */
	private static function version( \WP_Post $post ): string {
		$fields = array(
			$post->post_modified_gmt,
			$post->post_title,
			$post->post_content,
			$post->post_excerpt,
			$post->post_status,
			$post->post_password,
			$post->post_name,
			(string) $post->post_parent,
			(string) $post->menu_order,
		);
		return strtotime( $post->post_modified_gmt . ' UTC' ) . '.' . substr( hash( 'sha256', implode( "\0", $fields ) ), 0, 16 );
	}

	/**
	 * Proof that a rendered page is the verified scan target: bound to the user, the token, the target, the view
	 * and the saved version. Printed only on a page that showed that target; required to save results. It is
	 * version-bound, not single-use: it stays valid while all of those inputs are unchanged.
	 *
	 * @param string $token       Scan token.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param bool   $preview     Preview view.
	 * @param string $stamp       Saved version stamp.
	 * @param string $seal        The response's seal (also printed in the sealed content markers).
	 * @return string 32 hex characters.
	 */
	public static function proof( string $token, string $object_type, int $object_id, bool $preview, string $stamp, string $seal ): string {
		$data = implode( '|', array( $token, $object_type, (string) $object_id, $preview ? 'preview' : 'live', $stamp, $seal, (string) get_current_user_id() ) );
		return substr( hash_hmac( 'sha256', $data, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * Encode a target for the query string.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return string
	 */
	public static function encode_target( string $object_type, int $object_id ): string {
		return $object_type . '-' . $object_id;
	}

	/**
	 * Decode a target from the query string.
	 *
	 * @param string $raw Raw value.
	 * @return array{0:string,1:int}|null
	 */
	public static function decode_target( string $raw ): ?array {
		if ( ! preg_match( '/^(post|front_page)-(\d{1,20})$/', $raw, $m ) ) {
			return null;
		}
		return array( $m[1], (int) $m[2] );
	}

	/**
	 * Resolve a requested target. A static front page becomes its page.
	 *
	 * @param string $object_type Requested type.
	 * @param int    $object_id   Requested ID.
	 * @return array{object_type:string,object_id:int}|null
	 */
	public static function resolve( string $object_type, int $object_id ): ?array {
		if ( 'front_page' === $object_type ) {
			$front = (int) get_option( 'page_on_front' );
			if ( 'page' === get_option( 'show_on_front' ) && $front > 0 && get_post( $front ) ) {
				return array(
					'object_type' => 'post',
					'object_id'   => $front,
				);
			}
			return array(
				'object_type' => 'front_page',
				'object_id'   => 0,
			);
		}
		if ( 'post' !== $object_type ) {
			return null;
		}
		$post = get_post( $object_id );
		if ( ! $post || 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return null;
		}
		if ( ! in_array( $post->post_type, Settings::scannable_post_types(), true ) ) {
			return null;
		}
		return array(
			'object_type' => 'post',
			'object_id'   => (int) $post->ID,
		);
	}

	/**
	 * The URL to load in the scan iframe, with the token attached.
	 *
	 * @param string $object_type Resolved object type.
	 * @param int    $object_id   Resolved object ID.
	 * @param bool   $preview     Use the preview (latest autosave) instead of the published version.
	 * @return string
	 */
	public static function url( string $object_type, int $object_id, bool $preview = false ): string {
		if ( 'front_page' === $object_type ) {
			$url = home_url( '/' );
		} else {
			$post = get_post( $object_id );
			if ( ! $post ) {
				return '';
			}
			if ( 'publish' === $post->post_status && ! $preview ) {
				$url = (string) get_permalink( $post );
			} else {
				$url = (string) get_preview_post_link(
					$post,
					array(
						'preview_id'    => $post->ID,
						'preview_nonce' => wp_create_nonce( 'post_preview_' . $post->ID ),
					)
				);
			}
		}
		if ( '' === $url ) {
			return '';
		}
		return add_query_arg(
			array(
				self::QUERY_TOKEN  => self::create( $object_type, $object_id ),
				self::QUERY_TARGET => self::encode_target( $object_type, $object_id ),
				'graceac_nc'       => wp_rand( 100000, 999999 ),
			),
			$url
		);
	}
}
