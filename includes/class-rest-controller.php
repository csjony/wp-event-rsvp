<?php
/**
 * REST API: public seat counts and responses for organisers.
 *
 * @package EventRsvp
 */

namespace EventRsvp;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under /wp-json/event-rsvp/v1.
 */
class Rest_Controller {
	const NAMESPACE_V1 = 'event-rsvp/v1';

	/**
	 * Registers the routes.
	 */
	public static function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>\d+)/summary',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'summary' ),
				'permission_callback' => '__return_true',
				'args'                => $id_arg,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>\d+)/responses',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'responses' ),
					// Names and emails are personal data: only people who can edit the event.
					'permission_callback' => static fn( \WP_REST_Request $r ) => current_user_can( 'edit_post', (int) $r['id'] ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create' ),
					// Public, like the form; cookie-authenticated callers still need the REST nonce.
					'permission_callback' => '__return_true',
					'args'                => $id_arg + array(
						'name'   => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 200,
						),
						'email'  => array(
							'type'     => 'string',
							'format'   => 'email',
							'required' => true,
						),
						'guests' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => Rsvp_Service::MAX_GUESTS,
							'default' => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * Seat counts for a published event.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function summary( \WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post || Event_Post_Type::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error( 'rest_not_found', __( 'Event not found.', 'event-rsvp' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( Rsvp_Service::summary( $id ) + array( 'open' => Event_Post_Type::is_open( $id ) ) );
	}

	/**
	 * Responses for organisers.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function responses( \WP_REST_Request $request ) {
		$rows = array_map(
			static fn( $r ) => array(
				'id'         => (int) $r->id,
				'name'       => $r->name,
				'email'      => $r->email,
				'guests'     => (int) $r->guests,
				'status'     => $r->status,
				'created_at' => mysql_to_rfc3339( $r->created_at ),
			),
			Rsvp_Service::responses( (int) $request['id'] )
		);
		return rest_ensure_response( $rows );
	}

	/**
	 * Records a response. The cancel token is only ever sent by email, not returned here.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function create( \WP_REST_Request $request ) {
		$result = Rsvp_Service::respond( (int) $request['id'], (string) $request['name'], (string) $request['email'], (int) $request['guests'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( array( 'status' => $result['status'] ), 201 );
	}
}
