<?php
/**
 * Scan mode: active only for a token-verified, capability-checked request.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Scan;

use GracefulAC\Capabilities;
use GracefulAC\Integration\WidgetPlugin;

defined( 'ABSPATH' ) || exit;

/**
 * Prints ownership markers as HTML comments and keeps our own output out of the page.
 * Without a valid token nothing here runs beyond one isset() check.
 */
final class ScanMode {

	/**
	 * Whether scan mode is active for this request.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * A token-verified request waiting for its target to be confirmed on template_redirect.
	 *
	 * @var bool
	 */
	private static $pending = false;

	/**
	 * Scan token of this request.
	 *
	 * @var string
	 */
	private static $token = '';

	/**
	 * Whether the identity proof was printed.
	 *
	 * @var bool
	 */
	private static $proof_printed = false;

	/**
	 * Whether the theme's template load was reached (template_include ran).
	 *
	 * @var bool
	 */
	private static $template_reached = false;

	/**
	 * Whether the target's own content was rendered: the post's primary content for a post, the main loop for
	 * the latest-posts front page.
	 *
	 * @var bool
	 */
	private static $target_rendered = false;

	/**
	 * Random value for this response. It goes into the sealed markers around the target's content and into the
	 * proof, so the runner can check that this response's content markers reached the page body.
	 *
	 * @var string
	 */
	private static $seal = '';

	/**
	 * A block theme started the main loop while rendering its template (before the head is printed): the loop seal
	 * goes into the rendered post template block, which ends up in the body.
	 *
	 * @var bool
	 */
	private static $loop_pending = false;

	/**
	 * Target object type.
	 *
	 * @var string
	 */
	private static $object_type = '';

	/**
	 * Target object ID.
	 *
	 * @var int
	 */
	private static $object_id = 0;

	/**
	 * Primary content nesting depth.
	 *
	 * @var int
	 */
	private static $content_depth = 0;

	/**
	 * Whether the current primary content call is being marked.
	 *
	 * @var bool
	 */
	private static $marking = false;

	/**
	 * Top-level block counter within the primary content.
	 *
	 * @var int
	 */
	private static $block_index = 0;

	/**
	 * Register the cheap entry hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'maybe_activate' ), 1 );
	}

	/**
	 * Whether scan mode is active.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::$active;
	}

	/**
	 * Whether the request has a valid token and is waiting for its target to be confirmed.
	 *
	 * @return bool
	 */
	public static function is_pending(): bool {
		return self::$pending;
	}

	/**
	 * Reset state (used by tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$active           = false;
		self::$pending          = false;
		self::$token            = '';
		self::$proof_printed    = false;
		self::$template_reached = false;
		self::$target_rendered  = false;
		self::$seal             = '';
		self::$loop_pending     = false;
		self::$object_type      = '';
		self::$object_id        = 0;
		self::$content_depth    = 0;
		self::$marking          = false;
		self::$block_index      = 0;
	}

	/**
	 * Activate scan mode when the token, target and capability all check out.
	 *
	 * @return void
	 */
	public static function maybe_activate(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The scan token itself is a nonce, verified below.
		if ( ! isset( $_GET[ ScanToken::QUERY_TOKEN ], $_GET[ ScanToken::QUERY_TARGET ] ) ) {
			return;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! is_user_logged_in() ) {
			return;
		}
		$token  = sanitize_key( wp_unslash( $_GET[ ScanToken::QUERY_TOKEN ] ) );
		$target = ScanToken::decode_target( sanitize_text_field( wp_unslash( $_GET[ ScanToken::QUERY_TARGET ] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( null === $target ) {
			return;
		}
		list( $object_type, $object_id ) = $target;
		if ( ! ScanToken::verify( $token, $object_type, $object_id ) ) {
			return;
		}
		if ( ! Capabilities::can_view_object( $object_type, $object_id ) ) {
			return;
		}
		// Nothing scan-specific happens until the rendered page is confirmed to be the target.
		self::$pending     = true;
		self::$token       = $token;
		self::$object_type = $object_type;
		self::$object_id   = $object_id;
		add_action( 'template_redirect', array( __CLASS__, 'verify_target' ), PHP_INT_MIN );
	}

	/**
	 * Confirm the queried page is the token's target, before any scan effect (headers, markers, admin bar).
	 * A redirect, a 404 or a different object leaves the request as a normal page view.
	 *
	 * @return void
	 */
	public static function verify_target(): void {
		if ( ! self::$pending ) {
			return;
		}
		self::$pending = false;
		if ( ! self::is_target_page( self::$object_type, self::$object_id ) ) {
			return;
		}
		self::start( self::$object_type, self::$object_id );
	}

	/**
	 * Whether the main query is the given object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return bool
	 */
	public static function is_target_page( string $object_type, int $object_id ): bool {
		if ( is_404() || is_feed() || is_embed() ) {
			return false;
		}
		if ( 'front_page' === $object_type ) {
			return is_front_page() && is_home();
		}
		return is_singular() && (int) get_queried_object_id() === $object_id;
	}

	/**
	 * Turn scan mode on.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return void
	 */
	public static function start( string $object_type, int $object_id ): void {
		self::$pending     = false;
		self::$active      = true;
		self::$object_type = $object_type;
		self::$object_id   = $object_id;
		self::$seal        = bin2hex( random_bytes( 8 ) );

		add_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX );
		// Headers go out only once the page template is about to load, so a plugin that takes over the request
		// earlier (maintenance mode, a redirect) never sends scan headers.
		add_filter( 'template_include', array( __CLASS__, 'send_headers' ), PHP_INT_MAX );
		// The proof goes in the footer, after the page body, and only if the target's own content was rendered:
		// a maintenance or "coming soon" template that uses the normal theme header never shows it.
		add_action( 'wp_footer', array( __CLASS__, 'print_proof' ), PHP_INT_MAX );
		add_action( 'loop_start', array( __CLASS__, 'loop_started' ) );
		add_filter( 'render_block', array( __CLASS__, 'loop_seal' ), PHP_INT_MAX, 2 );

		add_filter( 'the_content', array( __CLASS__, 'content_open' ), 8 );
		add_filter( 'the_content', array( __CLASS__, 'content_close' ), PHP_INT_MAX );
		add_filter( 'render_block_data', array( __CLASS__, 'block_data' ), 10, 3 );
		add_filter( 'render_block', array( __CLASS__, 'block_markers' ), PHP_INT_MAX, 2 );
		add_filter( 'dynamic_sidebar_params', array( __CLASS__, 'widget_markers' ), PHP_INT_MAX );
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'shortcode_markers' ), PHP_INT_MAX, 2 );

		WidgetPlugin::suppress_for_scan();
	}

	/**
	 * Header lines added to verified scan responses, next to any existing headers. The site keeps control of
	 * framing: no Content-Security-Policy is sent (a CSP frame-ancestors rule would override a site's
	 * X-Frame-Options: DENY in modern browsers). X-Frame-Options: SAMEORIGIN only restricts: with a site's own
	 * DENY the values conflict and browsers refuse framing, and a site's CSP frame-ancestors rule takes precedence
	 * over it. If the site forbids framing, the scan cannot run and the runner explains why.
	 *
	 * @return string[]
	 */
	public static function scan_headers(): array {
		return array(
			'X-Robots-Tag: noindex, nofollow',
			'X-Frame-Options: SAMEORIGIN',
		);
	}

	/**
	 * Send scan headers (template_include filter; returns the template unchanged).
	 *
	 * @param mixed $template Template path.
	 * @return mixed
	 */
	public static function send_headers( $template ) {
		if ( ! self::$active ) {
			return $template;
		}
		self::$template_reached = true;
		if ( headers_sent() ) {
			return $template;
		}
		nocache_headers();
		foreach ( self::scan_headers() as $line ) {
			header( $line, false );
		}
		return $template;
	}

	/**
	 * Note that the main query's loop started (evidence for the latest-posts front page).
	 *
	 * @param mixed $query WP_Query.
	 * @return void
	 */
	public static function loop_started( $query ): void {
		if ( self::$active && 'front_page' === self::$object_type && $query instanceof \WP_Query && $query->is_main_query() && ! self::in_head_or_excerpt() ) {
			self::$target_rendered = true;
			if ( did_action( 'wp_head' ) ) {
				// Classic theme: the template is printing the body now.
				echo '<!-- graceac:seal:loop ' . esc_html( self::$seal ) . ' -->';
			} else {
				// Block theme: the template is rendered before the head; the post template block carries the seal.
				self::$loop_pending = true;
			}
		}
	}

	/**
	 * Put the loop seal at the start of the post template block that ran the main loop (block themes).
	 *
	 * @param string               $block_content Rendered block.
	 * @param array<string, mixed> $block         Parsed block.
	 * @return string
	 */
	public static function loop_seal( $block_content, $block ) {
		if ( ! self::$active || ! self::$loop_pending || ! is_array( $block ) || 'core/post-template' !== ( $block['blockName'] ?? '' ) ) {
			return $block_content;
		}
		self::$loop_pending = false;
		return '<!-- graceac:seal:loop ' . esc_html( self::$seal ) . ' -->' . $block_content;
	}

	/**
	 * Whether output is going to the document head or into an excerpt (where markers never reach the body).
	 *
	 * @return bool
	 */
	private static function in_head_or_excerpt(): bool {
		return doing_action( 'wp_head' ) || doing_filter( 'get_the_excerpt' ) || doing_filter( 'wp_trim_excerpt' ) || doing_filter( 'the_excerpt' );
	}

	/**
	 * Whether this response showed the target: the theme template loaded, the target's content was rendered and
	 * the response is a normal 200 page.
	 *
	 * @return bool
	 */
	public static function showed_target(): bool {
		if ( ! self::$active || ! self::$template_reached || ! self::$target_rendered ) {
			return false;
		}
		$code = http_response_code();
		return false === $code || 200 === $code;
	}

	/**
	 * Print the identity proof the runner needs before it scans or saves: once, at the end of wp_footer, and only
	 * when the page showed the target (see showed_target()).
	 *
	 * @return void
	 */
	public static function print_proof(): void {
		if ( self::$proof_printed || ! self::showed_target() ) {
			return;
		}
		self::$proof_printed = true;
		$preview             = is_preview();
		$stamp               = ScanToken::stamp( self::$object_type, self::$object_id, $preview );
		$value               = implode(
			' ',
			array(
				ScanToken::encode_target( self::$object_type, self::$object_id ),
				$preview ? 'preview' : 'live',
				$stamp,
				self::$seal,
				ScanToken::proof( self::$token, self::$object_type, self::$object_id, $preview, $stamp, self::$seal ),
			)
		);
		echo '<meta name="graceac-scan" content="' . esc_attr( $value ) . '">' . "\n";
	}

	/**
	 * Whether a the_content call is the primary content of the scanned page.
	 *
	 * @return bool
	 */
	private static function is_primary_content(): bool {
		if ( ! is_main_query() ) {
			return false;
		}
		if ( 'front_page' === self::$object_type ) {
			return in_the_loop();
		}
		return (int) get_the_ID() === self::$object_id;
	}

	/**
	 * Before do_blocks: start counting top-level content blocks.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function content_open( $content ) {
		if ( ! self::$active ) {
			return $content;
		}
		++self::$content_depth;
		if ( 1 === self::$content_depth && self::is_primary_content() && ! self::in_head_or_excerpt() ) {
			self::$marking     = true;
			self::$block_index = 0;
		}
		return $content;
	}

	/**
	 * After all content filters: wrap the primary content in markers.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function content_close( $content ) {
		if ( ! self::$active || self::$content_depth < 1 ) {
			return $content;
		}
		--self::$content_depth;
		if ( 0 === self::$content_depth && self::$marking ) {
			self::$marking = false;
			if ( 'post' === self::$object_type ) {
				self::$target_rendered = true;
			}
			// The sealed markers let the runner confirm in the browser that this content reached the page body.
			$seal = esc_html( self::$seal );
			return '<!-- graceac:seal:start ' . $seal . " -->\n<!-- graceac:content:start -->\n" . $content . "\n<!-- graceac:content:end -->\n<!-- graceac:seal:end " . $seal . ' -->';
		}
		return $content;
	}

	/**
	 * Tag top-level blocks of the primary content with their index.
	 *
	 * @param array<string, mixed> $parsed_block Parsed block.
	 * @param array<string, mixed> $source_block Source block.
	 * @param mixed                $parent_block Parent block or null.
	 * @return array<string, mixed>
	 */
	public static function block_data( $parsed_block, $source_block = array(), $parent_block = null ) {
		unset( $source_block );
		if ( ! self::$active || ! self::$marking || 1 !== self::$content_depth || null !== $parent_block ) {
			return $parsed_block;
		}
		if ( is_array( $parsed_block ) && ! empty( $parsed_block['blockName'] ) && ! isset( $parsed_block['graceacIndex'] ) ) {
			$parsed_block['graceacIndex'] = self::$block_index;
			++self::$block_index;
		}
		return $parsed_block;
	}

	/**
	 * Wrap a tagged top-level block.
	 *
	 * @param string               $block_content Rendered block.
	 * @param array<string, mixed> $block         Parsed block.
	 * @return string
	 */
	public static function block_markers( $block_content, $block ) {
		if ( ! self::$active || ! is_array( $block ) || ! isset( $block['graceacIndex'] ) ) {
			return $block_content;
		}
		$name  = self::marker_token( (string) $block['blockName'] );
		$index = (int) $block['graceacIndex'];
		return '<!-- graceac:block:' . $name . ':' . $index . ':start -->' . $block_content . '<!-- graceac:block:' . $name . ':' . $index . ':end -->';
	}

	/**
	 * Wrap each widget in markers.
	 *
	 * @param array<int|string, mixed> $params Sidebar params.
	 * @return array<int|string, mixed>
	 */
	public static function widget_markers( $params ) {
		if ( ! self::$active || ! is_array( $params ) || ! isset( $params[0] ) || ! is_array( $params[0] ) ) {
			return $params;
		}
		$id = self::marker_token( isset( $params[0]['widget_id'] ) ? (string) $params[0]['widget_id'] : 'unknown' );

		$params[0]['before_widget'] = '<!-- graceac:widget:' . $id . ':start -->' . ( $params[0]['before_widget'] ?? '' );
		$params[0]['after_widget']  = ( $params[0]['after_widget'] ?? '' ) . '<!-- graceac:widget:' . $id . ':end -->';
		return $params;
	}

	/**
	 * Wrap shortcode output in markers.
	 *
	 * @param mixed  $output Shortcode output.
	 * @param string $tag    Shortcode tag.
	 * @return mixed
	 */
	public static function shortcode_markers( $output, $tag ) {
		if ( ! self::$active || ! is_string( $output ) || '' === $output ) {
			return $output;
		}
		$tag = self::marker_token( (string) $tag );
		return '<!-- graceac:shortcode:' . $tag . ':start -->' . $output . '<!-- graceac:shortcode:' . $tag . ':end -->';
	}

	/**
	 * Make a value safe inside an HTML comment marker.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function marker_token( string $value ): string {
		$value = strtolower( (string) preg_replace( '/[^A-Za-z0-9\/_.-]/', '', $value ) );
		return '' === $value ? 'unknown' : substr( $value, 0, 100 );
	}
}
