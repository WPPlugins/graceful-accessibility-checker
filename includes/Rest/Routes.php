<?php
/**
 * REST routes (graceac/v1). Every route needs cookie auth with the wp_rest nonce plus a capability.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Registers routes. There are no public routes.
 */
final class Routes {

	const NS = 'graceac/v1';

	/**
	 * Register all routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_rest_route(
			self::NS,
			'/scan-token',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( ScanController::class, 'token' ),
				'permission_callback' => array( ScanController::class, 'can_token' ),
				'args'                => array(
					'object_type' => array(
						'type'     => 'string',
						'enum'     => array( 'post', 'front_page' ),
						'required' => true,
					),
					'object_id'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'preview'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'profile'     => array(
						'type'    => 'string',
						'enum'    => array( 'fast', 'full' ),
						'default' => 'full',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/scans',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( ScanController::class, 'save' ),
				'permission_callback' => array( ScanController::class, 'can_save' ),
				'args'                => array(
					'object_type' => array(
						'type'     => 'string',
						'enum'     => array( 'post', 'front_page' ),
						'required' => true,
					),
					'object_id'   => array(
						'type'     => 'integer',
						'minimum'  => 0,
						'required' => true,
					),
					'token'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{10}$',
					),
					'scan_type'   => array(
						'type'    => 'string',
						'enum'    => array( 'editor_fast', 'full', 'content_queue' ),
						'default' => 'full',
					),
					'proof'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{32}$',
					),
					'stamp'       => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 80,
					),
					'seal'        => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{16}$',
					),
					'preview'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'upload'      => array(
						'type'    => 'string',
						'pattern' => '^[a-f0-9]{32}$',
					),
					'parts'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);

		// Large results arrive in parts (each request stays under the size guard) and are saved together by POST /scans.
		register_rest_route(
			self::NS,
			'/scans/parts',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( ScanController::class, 'save_part' ),
				'permission_callback' => array( ScanController::class, 'can_save' ),
				'args'                => array(
					'object_type' => array(
						'type'     => 'string',
						'enum'     => array( 'post', 'front_page' ),
						'required' => true,
					),
					'object_id'   => array(
						'type'     => 'integer',
						'minimum'  => 0,
						'required' => true,
					),
					'token'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{10}$',
					),
					'proof'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{32}$',
					),
					'stamp'       => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 80,
					),
					'seal'        => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{16}$',
					),
					'preview'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'upload'      => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{32}$',
					),
					'index'       => array(
						'type'     => 'integer',
						'minimum'  => 0,
						'maximum'  => 99999,
						'required' => true,
					),
					'nodes'       => array(
						'type'     => 'array',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/objects/(?P<object_type>post|front_page)/(?P<object_id>\d+)/issues',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( IssuesController::class, 'for_object' ),
				'permission_callback' => array( IssuesController::class, 'can_view' ),
				'args'                => array(
					'context' => array(
						'type'    => 'string',
						'enum'    => array( 'block_editor', 'classic_editor', 'admin' ),
						'default' => 'admin',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/issues/(?P<id>\d+)/ignore',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( IssuesController::class, 'ignore' ),
				'permission_callback' => array( IssuesController::class, 'can_ignore' ),
				'args'                => array(
					'scope'      => array(
						'type'     => 'string',
						'enum'     => array( 'element', 'rule_on_object', 'global_rule' ),
						'required' => true,
					),
					'reason'     => array(
						'type'     => 'string',
						'enum'     => array( 'false_positive', 'not_applicable', 'decorative', 'will_fix_later', 'other' ),
						'required' => true,
					),
					'comment'    => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 1000,
					),
					'owner_only' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'context'    => array(
						'type'    => 'string',
						'enum'    => array( 'block_editor', 'classic_editor', 'admin' ),
						'default' => 'admin',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/ignores/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( IssuesController::class, 'unignore' ),
				'permission_callback' => array( IssuesController::class, 'can_unignore' ),
				'args'                => array(
					'context' => array(
						'type'    => 'string',
						'enum'    => array( 'block_editor', 'classic_editor', 'admin' ),
						'default' => 'admin',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/overview',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( AdminController::class, 'overview' ),
				'permission_callback' => array( AdminController::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/queue',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( AdminController::class, 'queue_get' ),
					'permission_callback' => array( AdminController::class, 'can_manage' ),
					'args'                => self::queue_page_args(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( AdminController::class, 'queue_update' ),
					'permission_callback' => array( AdminController::class, 'can_manage' ),
					'args'                => self::queue_page_args() + array(
						'action'     => array(
							'type'     => 'string',
							'enum'     => array( 'start', 'progress', 'pause', 'resume' ),
							'required' => true,
						),
						'post_types' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'days'       => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 3650,
							'default' => 0,
						),
						'id'         => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'ok'         => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'partial'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'message'    => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 300,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( AdminController::class, 'queue_delete' ),
					'permission_callback' => array( AdminController::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/notices/(?P<id>[a-z0-9_-]{1,40})/dismiss',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( AdminController::class, 'dismiss_notice' ),
				'permission_callback' => array( AdminController::class, 'can_dismiss' ),
			)
		);
	}

	/**
	 * A 403 error.
	 *
	 * @return \WP_Error
	 */
	public static function forbidden(): \WP_Error {
		return new \WP_Error( 'graceac_forbidden', __( 'Sorry, you are not allowed to do that.', 'graceful-accessibility-checker' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Which page of the partly checked and failed lists the queue state should include.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function queue_page_args(): array {
		$page = array(
			'type'    => 'integer',
			'minimum' => 1,
			'default' => 1,
		);
		return array(
			'partial_page' => $page,
			'errors_page'  => $page,
		);
	}
}
