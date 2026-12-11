<?php
/**
 * Scan token and scan results endpoints.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Rest;

use GracefulAC\Capabilities;
use GracefulAC\Rules\RuleCatalogue;
use GracefulAC\Scan\Builder;
use GracefulAC\Scan\ResultStore;
use GracefulAC\Scan\ScanParts;
use GracefulAC\Scan\ScanToken;
use GracefulAC\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * POST /scan-token, POST /scans/parts and POST /scans.
 */
final class ScanController {

	const FAST_BUDGET_MS = 4000;
	const FULL_BUDGET_MS = 60000;

	/**
	 * Resolve the target from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{object_type:string, object_id:int}|null
	 */
	private static function target( \WP_REST_Request $request ): ?array {
		return ScanToken::resolve( (string) $request->get_param( 'object_type' ), (int) $request->get_param( 'object_id' ) );
	}

	/**
	 * Permission: view capability plus object scope.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_token( \WP_REST_Request $request ) {
		$target = self::target( $request );
		if ( null === $target || ! Capabilities::can_view_object( $target['object_type'], $target['object_id'] ) ) {
			return Routes::forbidden();
		}
		return true;
	}

	/**
	 * Issue a scan token and the iframe URL.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function token( \WP_REST_Request $request ) {
		$target = self::target( $request );
		if ( null === $target ) {
			return Routes::forbidden();
		}
		$preview = (bool) $request->get_param( 'preview' );
		$url     = ScanToken::url( $target['object_type'], $target['object_id'], $preview );
		// The URL is a preview link for unpublished content or when asked; the page then shows the latest autosave.
		$view_preview = 'post' === $target['object_type'] && ( $preview || 'publish' !== get_post_status( $target['object_id'] ) );
		if ( '' === $url ) {
			return new \WP_Error( 'graceac_no_url', __( 'This content has no address that can be scanned yet.', 'graceful-accessibility-checker' ), array( 'status' => 400 ) );
		}
		$profile = 'fast' === $request->get_param( 'profile' ) ? 'fast' : 'full';
		$builder = 'post' === $target['object_type'] ? Builder::detect( $target['object_id'] ) : '';

		return rest_ensure_response(
			array(
				'object_type' => $target['object_type'],
				'object_id'   => $target['object_id'],
				'url'         => $url,
				'token'       => ScanToken::create( $target['object_type'], $target['object_id'] ),
				'builder'     => $builder,
				'preview'     => $view_preview,
				'stamp'       => ScanToken::stamp( $target['object_type'], $target['object_id'], $view_preview ),
				'config'      => self::axe_config( $profile ),
			)
		);
	}

	/**
	 * Scanner configuration for a profile.
	 *
	 * @param string $profile 'fast' or 'full'.
	 * @return array<string, mixed>
	 */
	public static function axe_config( string $profile ): array {
		$options = array(
			'resultTypes' => array( 'violations', 'incomplete' ),
			'iframes'     => false,
			'elementRef'  => true,
			'xpath'       => true,
			'ancestry'    => true,
			'preload'     => array(
				'assets'  => array( 'cssom', 'media' ),
				'timeout' => 2000,
			),
		);
		if ( 'fast' === $profile ) {
			$options['runOnly'] = array(
				'type'   => 'rule',
				'values' => RuleCatalogue::editing_profile_ids(),
			);
		} else {
			$options['runOnly'] = array(
				'type'   => 'tag',
				'values' => array( 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice', 'graceac' ),
			);
		}

		/**
		 * Filters the axe run options. Must not remove the graceac tag or rules.
		 *
		 * @param array<string, mixed> $options Options.
		 * @param string               $profile 'fast' or 'full'.
		 */
		$filtered = apply_filters( 'graceac_axe_options', $options, $profile );
		$options  = is_array( $filtered ) ? $filtered : $options;

		return array(
			'profile'           => $profile,
			'options'           => $options,
			'exclude_selectors' => Settings::exclude_selectors(),
			'budget_ms'         => 'fast' === $profile ? self::FAST_BUDGET_MS : self::FULL_BUDGET_MS,
		);
	}

	/**
	 * Permission for saving results: object scope plus a token bound to this user and object.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_save( \WP_REST_Request $request ) {
		$object_type = (string) $request->get_param( 'object_type' );
		$object_id   = (int) $request->get_param( 'object_id' );
		if ( ! Capabilities::can_view_object( $object_type, $object_id ) ) {
			return Routes::forbidden();
		}
		if ( ! ScanToken::verify( (string) $request->get_param( 'token' ), $object_type, $object_id ) ) {
			return Routes::forbidden();
		}
		return true;
	}

	/**
	 * Refuse a request that is too big, or that did not come from the verified target page showing the version saved now.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error|null Null when the request may be saved.
	 */
	private static function check_page( \WP_REST_Request $request ): ?\WP_Error {
		if ( strlen( (string) $request->get_body() ) > ResultStore::MAX_BYTES ) {
			return new \WP_Error( 'graceac_too_large', __( 'The scan results are too large to save.', 'graceful-accessibility-checker' ), array( 'status' => 413 ) );
		}
		$object_type = (string) $request->get_param( 'object_type' );
		$object_id   = (int) $request->get_param( 'object_id' );
		if ( 'post' === $object_type && null === ScanToken::resolve( 'post', $object_id ) ) {
			return Routes::forbidden();
		}

		// The page that was scanned must be the verified target (it printed the proof), showing the version that is
		// saved now. Otherwise nothing is saved, so earlier results and open issues stay exactly as they were.
		$preview = (bool) $request->get_param( 'preview' );
		$stamp   = (string) $request->get_param( 'stamp' );
		$expect  = ScanToken::proof( (string) $request->get_param( 'token' ), $object_type, $object_id, $preview, $stamp, (string) $request->get_param( 'seal' ) );
		if ( ! hash_equals( $expect, (string) $request->get_param( 'proof' ) ) ) {
			return new \WP_Error( 'graceac_wrong_page', __( 'The scan did not load the page it was asked to check, so nothing was saved.', 'graceful-accessibility-checker' ), array( 'status' => 409 ) );
		}
		if ( ScanToken::stamp( $object_type, $object_id, $preview ) !== $stamp ) {
			return new \WP_Error( 'graceac_stale', __( 'The content was saved again while it was being checked, so nothing was saved. Scan again.', 'graceful-accessibility-checker' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Binding of a request's parts to its user, object, token and page proof.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function binding( \WP_REST_Request $request ): string {
		return ScanParts::binding( get_current_user_id(), (string) $request->get_param( 'object_type' ), (int) $request->get_param( 'object_id' ), (string) $request->get_param( 'token' ), (string) $request->get_param( 'proof' ) );
	}

	/**
	 * Receive one part of a large result. Nothing counts until POST /scans saves all parts together.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_part( \WP_REST_Request $request ) {
		$upload = (string) $request->get_param( 'upload' );
		$error  = self::check_page( $request );
		if ( null !== $error ) {
			if ( 'graceac_stale' === $error->get_error_code() ) {
				ScanParts::discard( $upload, self::binding( $request ) );
			}
			return $error;
		}
		$stored = ScanParts::put( $upload, (int) $request->get_param( 'index' ), self::binding( $request ), get_current_user_id(), (array) $request->get_param( 'nodes' ) );
		if ( is_wp_error( $stored ) ) {
			ScanParts::discard( $upload, self::binding( $request ) );
			return $stored;
		}
		if ( ! $stored ) {
			return new \WP_Error( 'graceac_store_failed', __( 'The scan results could not be saved, so the previous results were kept.', 'graceful-accessibility-checker' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'received' => (int) $request->get_param( 'index' ) ) );
	}

	/**
	 * Store results (sent in one request, or as parts followed by this request).
	 *
	 * The final save of an upload can safely be sent again (after a lost reply, or overlapping): it is saved once,
	 * and every later request for the same upload gets the original result.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( \WP_REST_Request $request ) {
		$upload  = (string) $request->get_param( 'upload' );
		$count   = (int) $request->get_param( 'parts' );
		$binding = self::binding( $request );
		$refused = new \WP_Error( 'graceac_incomplete', __( 'Some of the scan results did not arrive, so nothing was saved and the previous results were kept. Scan again.', 'graceful-accessibility-checker' ), array( 'status' => 409 ) );

		// An upload ID and a part count come together or not at all; anything else is never saved as a clean scan.
		if ( ( '' === $upload ) !== ( null === $request->get_param( 'parts' ) ) || ( '' !== $upload && $count < 1 ) ) {
			return $refused;
		}
		if ( '' !== $upload ) {
			// Already saved (a retry after a lost reply, or a request that overlapped the one that saved it).
			$receipt = ScanParts::receipt( $upload, $binding );
			if ( null !== $receipt ) {
				ScanParts::discard( $upload, $binding );
				return rest_ensure_response( $receipt );
			}
		}

		$error = self::check_page( $request );
		if ( null !== $error ) {
			if ( '' !== $upload ) {
				ScanParts::discard( $upload, $binding );
			}
			return $error;
		}
		$object_type = (string) $request->get_param( 'object_type' );
		$object_id   = (int) $request->get_param( 'object_id' );

		$raw   = $request->get_json_params();
		$claim = null;
		if ( '' !== $upload ) {
			// Join the parts. If any part is missing, extra, unreadable or from another scan, nothing is saved.
			$parts = ScanParts::collect( $upload, $binding, $count );
			if ( null === $parts ) {
				$receipt = ScanParts::receipt( $upload, $binding );
				if ( null !== $receipt ) {
					return rest_ensure_response( $receipt );
				}
				ScanParts::discard( $upload, $binding );
				return $refused;
			}
			$raw          = is_array( $raw ) ? $raw : array();
			$raw['nodes'] = array_merge( $parts, isset( $raw['nodes'] ) && is_array( $raw['nodes'] ) ? array_values( $raw['nodes'] ) : array() );
			$claim        = array(
				'upload'  => $upload,
				'binding' => $binding,
			);
		}

		$payload = ResultStore::normalise( $raw );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$builder = 'post' === $object_type ? Builder::detect( $object_id ) : '';
		$result  = ResultStore::store(
			$payload,
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			(string) $request->get_param( 'scan_type' ),
			get_current_user_id(),
			$builder,
			$claim
		);
		if ( is_wp_error( $result ) ) {
			// Another request saved this upload first: give the same result. On any other failure the parts stay, so
			// a retry can finish the save.
			if ( null !== $claim && 'graceac_already_saved' === $result->get_error_code() ) {
				$receipt = ScanParts::receipt( $upload, $binding );
				if ( null !== $receipt ) {
					ScanParts::discard( $upload, $binding );
					return rest_ensure_response( $receipt );
				}
				return new \WP_Error( 'graceac_saving', __( 'These scan results are being saved. Try again in a moment.', 'graceful-accessibility-checker' ), array( 'status' => 503 ) );
			}
			return $result;
		}
		if ( null !== $claim ) {
			ScanParts::discard( $upload, $binding );
		}
		if ( 'post' === $object_type ) {
			update_post_meta( $object_id, '_graceac_scanned_at', time() );
		}
		return rest_ensure_response( $result );
	}
}
