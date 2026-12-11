<?php
/**
 * Stable issue fingerprints (doc 03 §5), computed on the server.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

defined( 'ABSPATH' ) || exit;

/**
 * The fingerprint survives builder class and ID churn because it ignores classes and IDs.
 */
final class Fingerprint {

	/**
	 * Compute a fingerprint.
	 *
	 * @param string               $rule_id     Rule ID.
	 * @param string               $object_type Object type.
	 * @param int                  $object_id   Object ID.
	 * @param array<string, mixed> $traits      Element traits from the collector.
	 * @return string 40-char sha1.
	 */
	public static function compute( string $rule_id, string $object_type, int $object_id, array $traits ): string {
		$parts = array(
			$rule_id,
			$object_type,
			(string) $object_id,
			self::token( $traits['tag'] ?? '', 30 ),
			self::token( $traits['role'] ?? '', 40 ),
			self::normalise_name( (string) ( $traits['name'] ?? '' ) ),
			self::normalise_path( (string) ( $traits['path'] ?? '' ) ),
			self::token( $traits['landmark'] ?? '', 40 ),
			self::token( $traits['block_name'] ?? '', 100 ),
			(string) (int) ( $traits['block_index'] ?? -1 ),
			(string) (int) ( $traits['nth'] ?? 0 ),
		);
		return sha1( implode( '|', $parts ) );
	}

	/**
	 * Lower-case, collapse whitespace, replace digits with #, cut to 80 characters.
	 *
	 * @param string $name Accessible name.
	 * @return string
	 */
	public static function normalise_name( string $name ): string {
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		$name = (string) preg_replace( '/\s+/u', ' ', $name );
		$name = (string) preg_replace( '/[0-9]/', '#', $name );
		$name = trim( $name );
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 80, 'UTF-8' ) : substr( $name, 0, 80 );
	}

	/**
	 * URL path without query or fragment; image size suffixes (-300x200) removed. A file on another host keeps its
	 * host (//host/path, as the collector sends it): the same path on two hosts is two different files.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	public static function normalise_path( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return '';
		}
		$path = (string) preg_replace( '/-\d{1,5}x\d{1,5}(?=\.[a-z0-9]{2,5}$)/i', '', $path );
		$path = (string) preg_replace( '/-scaled(?=\.[a-z0-9]{2,5}$)/i', '', $path );
		$host = self::host( $url );
		if ( '' !== $host && self::host( home_url( '/' ) ) !== $host ) {
			$path = '//' . $host . $path;
		}
		return substr( $path, 0, 300 );
	}

	/**
	 * Lower-case host[:port] of a URL, or '' for a relative URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$host = strtolower( (string) $parts['host'] );
		if ( ! empty( $parts['port'] ) ) {
			$host .= ':' . (int) $parts['port'];
		}
		return $host;
	}

	/**
	 * A short lower-case token.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Max length.
	 * @return string
	 */
	private static function token( $value, int $max ): string {
		$value = is_scalar( $value ) ? strtolower( (string) $value ) : '';
		$value = (string) preg_replace( '/[^a-z0-9\/_:-]/', '', $value );
		return substr( $value, 0, $max );
	}
}
