<?php
/**
 * The small autoloaded settings option.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Settings;

use GracefulAC\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Settings stored in graceac_settings (validated, kept well under 4 KB).
 */
final class Settings {

	const OPTION        = 'graceac_settings';
	const GROUP         = 'graceac_settings_group';
	const MAX_SELECTORS = 20;
	const MAX_SEL_LEN   = 200;

	/**
	 * Register the setting.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
	}

	/**
	 * Settings API registration.
	 *
	 * @return void
	 */
	public static function register_setting(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Capability required to save the settings form.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return Capabilities::MANAGE;
	}

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'excluded_post_types'  => array(),
			'prepublish'           => true,
			'prepublish_threshold' => 'serious',
			'editor_profile'       => 'fast',
			'exclude_selectors'    => array(),
			'keep_data'            => false,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), array_intersect_key( $saved, self::defaults() ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Sanitize the submitted settings. Unknown keys are dropped.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$public = array_keys( self::public_post_types() );
		$types  = isset( $input['excluded_post_types'] ) ? (array) $input['excluded_post_types'] : array();
		$types  = array_map( 'sanitize_key', array_map( 'strval', $types ) );

		$out['excluded_post_types']  = array_values( array_intersect( $public, $types ) );
		$out['prepublish']           = ! empty( $input['prepublish'] );
		$threshold                   = isset( $input['prepublish_threshold'] ) ? sanitize_key( (string) $input['prepublish_threshold'] ) : 'serious';
		$out['prepublish_threshold'] = in_array( $threshold, array( 'critical', 'serious', 'any' ), true ) ? $threshold : 'serious';
		$profile                     = isset( $input['editor_profile'] ) ? sanitize_key( (string) $input['editor_profile'] ) : 'fast';
		$out['editor_profile']       = in_array( $profile, array( 'fast', 'full' ), true ) ? $profile : 'fast';
		$out['keep_data']            = ! empty( $input['keep_data'] );

		$raw_selectors = $input['exclude_selectors'] ?? array();
		if ( is_string( $raw_selectors ) ) {
			$raw_selectors = preg_split( '/[\r\n]+/', $raw_selectors );
		}
		$out['exclude_selectors'] = self::sanitize_selectors( is_array( $raw_selectors ) ? $raw_selectors : array() );

		return $out;
	}

	/**
	 * Keep only plausible CSS selectors (no markup, braces, semicolons, backslashes or control characters).
	 *
	 * @param array<int|string, mixed> $raw Raw selectors.
	 * @return string[]
	 */
	public static function sanitize_selectors( array $raw ): array {
		$clean = array();
		foreach ( $raw as $selector ) {
			$selector = trim( sanitize_text_field( (string) $selector ) );
			if ( '' === $selector || strlen( $selector ) > self::MAX_SEL_LEN ) {
				continue;
			}
			if ( preg_match( '/[<{};\\\\]|[\x00-\x1f]/', $selector ) ) {
				continue;
			}
			$clean[] = $selector;
			if ( count( $clean ) >= self::MAX_SELECTORS ) {
				break;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Public post types (minus attachments), keyed by name.
	 *
	 * @return array<string, \WP_Post_Type>
	 */
	public static function public_post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		return $types;
	}

	/**
	 * Post types that are scanned.
	 *
	 * @return string[]
	 */
	public static function scannable_post_types(): array {
		$excluded = (array) self::get( 'excluded_post_types' );
		$types    = array_values( array_diff( array_keys( self::public_post_types() ), $excluded ) );

		/**
		 * Filters the post types that can be scanned.
		 *
		 * @param string[] $types Post type names.
		 */
		$types = apply_filters( 'graceac_scannable_post_types', $types );
		return array_values( array_filter( array_map( 'strval', (array) $types ) ) );
	}

	/**
	 * Selectors excluded from scans.
	 *
	 * @return string[]
	 */
	public static function exclude_selectors(): array {
		/**
		 * Filters the CSS selectors excluded from scans.
		 *
		 * @param string[] $selectors Selectors.
		 */
		$selectors = apply_filters( 'graceac_exclude_selectors', (array) self::get( 'exclude_selectors' ) );
		return self::sanitize_selectors( (array) $selectors );
	}

	/**
	 * Whether upsell and review surfaces may show.
	 *
	 * @return bool
	 */
	public static function show_upsells(): bool {
		/**
		 * Filters whether promotional surfaces (including the review prompt) may show. False removes them all.
		 *
		 * @param bool $show Default true.
		 */
		return (bool) apply_filters( 'graceac_show_upsells', true );
	}
}
