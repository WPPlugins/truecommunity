<?php
/**
 * Files handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Files.
 * Handles file upload and delete functionality via the REST API.
 */
class Files {

	use Singleton;

	/**
	 * The namespace of this controller's route.
	 *
	 * @var string
	 */
	protected $namespace = COMPRO_REST_NAMESPACE;

	/**
	 * The base of this controller's route.
	 *
	 * @var string
	 */
	protected $rest_base = 'files';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks for file handling.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Register REST API routes
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the REST API routes for files.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Upload endpoint: POST /wp-json/compro/v1/files
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_upload_file' ),
					'permission_callback' => array( $this, 'rest_upload_permissions_check' ),
				),
			)
		);

		// Delete endpoint: DELETE /wp-json/compro/v1/files/(?P<id>\d+)
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_delete_file' ),
					'permission_callback' => array( $this, 'rest_delete_permissions_check' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Attachment ID to delete.', 'truecommunity' ),
							'type'        => 'integer',
							'required'    => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Process file upload: validate, upload, and create attachment.
	 *
	 * @param array $file File array from $_FILES.
	 * @return array|\WP_Error Response data array on success, WP_Error on failure.
	 */
	protected function process_file_upload( array $file ) {
		// Validate file type using allowed extensions from functions
		$file_type = wp_check_filetype( $file['name'] );
		$file_extension = strtolower( $file_type['ext'] );

		// Get allowed extensions (both image and file extensions)
		$allowed_image_extensions = compro_get_allowed_image_extensions();
		$allowed_file_extensions = compro_get_allowed_file_extensions();

		// Merge both arrays and remove dots from extensions for comparison and convert to lowercase
		$all_allowed_extensions = array_merge( $allowed_image_extensions, $allowed_file_extensions );
		$allowed_file_exts = array_map(
			function( $ext ) {
				return strtolower( ltrim( $ext, '.' ) );
			},
			$all_allowed_extensions
		);

		// Check if file extension is in allowed list (files or attachments)
		if ( ! in_array( $file_extension, $allowed_file_exts, true ) ) {
			$allowed_types = implode( ', ', $allowed_file_exts );
			/* translators: %s: comma-separated list of allowed file extensions. */
			return new \WP_Error( 'invalid_file_type', sprintf( __( 'Invalid file type. Allowed file types: %s', 'truecommunity' ), strtoupper( $allowed_types ) ), array( 'status' => 400 ) );
		}

		// Check file size against the "Maximum Upload Size" setting (never above the server limit).
		$max_upload_size = \Compro\Classes\Settings\General::get_max_file_size_bytes();
		if ( $file['size'] > $max_upload_size ) {
			// Show KB below one megabyte, since the setting itself is expressed in KB.
			$readable = $max_upload_size < MB_IN_BYTES
				/* translators: %s: maximum upload size in kilobytes. */
				? sprintf( __( '%s KB', 'truecommunity' ), round( $max_upload_size / KB_IN_BYTES ) )
				/* translators: %s: maximum upload size in megabytes. */
				: sprintf( __( '%s MB', 'truecommunity' ), round( $max_upload_size / MB_IN_BYTES, 2 ) );

			/* translators: %s: maximum allowed upload size, already formatted with its unit. */
			return new \WP_Error( 'file_too_large', sprintf( __( 'File size exceeds the maximum allowed size of %s.', 'truecommunity' ), $readable ), array( 'status' => 400 ) );
		}

		// Handle file upload with the core media handler.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$upload = wp_handle_upload( $file, array( 'test_form' => false ) );

		if ( isset( $upload['error'] ) ) {
			/* translators: %s: upload error message. */
			return new \WP_Error( 'upload_failed', sprintf( __( 'Upload failed: %s', 'truecommunity' ), $upload['error'] ), array( 'status' => 400 ) );
		}

		if ( ! isset( $upload['file'] ) || ! isset( $upload['type'] ) ) {
			return new \WP_Error( 'upload_failed', __( 'Upload failed: Invalid upload response.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		// Create attachment
		$attachment_data = array(
			'post_mime_type' => $upload['type'],
			'post_title'     => sanitize_file_name( pathinfo( $file['name'], PATHINFO_FILENAME ) ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);

		$attachment_id = wp_insert_attachment( $attachment_data, $upload['file'], 0 );

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		// Generate attachment metadata
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$attachment_metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
		wp_update_attachment_metadata( $attachment_id, $attachment_metadata );

		// Get attachment data
		$attachment = get_post( $attachment_id );
		$attachment_url = wp_get_attachment_url( $attachment_id );
		$attachment_metadata = wp_get_attachment_metadata( $attachment_id );

		// Prepare response data
		$response_data = array(
			'id'    => $attachment_id,
			'url'   => $attachment_url,
			'alt'   => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title' => $attachment->post_title,
			'sizes' => array(),
		);

		// Add file sizes if available
		if ( isset( $attachment_metadata['sizes'] ) && isset( $attachment_metadata['file'] ) ) {
			$upload_dir = wp_upload_dir();
			$base_url = $upload_dir['baseurl'] . '/' . dirname( $attachment_metadata['file'] ) . '/';
			
			foreach ( $attachment_metadata['sizes'] as $size_name => $size_data ) {
				if ( isset( $size_data['file'] ) ) {
					$response_data['sizes'][ $size_name ] = array(
						'url'    => $base_url . $size_data['file'],
						'width'  => $size_data['width'],
						'height' => $size_data['height'],
					);
				}
			}
		}

		return $response_data;
	}

	/**
	 * Check if a given request has permission to upload files.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has permission, WP_Error object otherwise.
	 */
	public function rest_upload_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to upload files.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Handle file upload via REST API.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function rest_upload_file( $request ) {
		// Check if file was uploaded
		$files = $request->get_file_params();

		if ( empty( $files ) || ! isset( $files['file'] ) ) {
			return new \WP_Error(
				'rest_no_file',
				__( 'No file uploaded.', 'truecommunity' ),
				array( 'status' => 400 )
			);
		}

		// Process file upload
		$result = $this->process_file_upload( $files['file'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Files sent in messages go to private storage; only the access-checked address leaves the server.
		if ( 'message' === $request->get_param( 'usage' ) ) {
			$files = Message_Files::get_instance();
			if ( ! $files->protect( (int) $result['id'] ) ) {
				wp_delete_attachment( (int) $result['id'], true );
				return new \WP_Error( 'upload_failed', __( 'Upload failed: the file could not be stored privately.', 'truecommunity' ), array( 'status' => 500 ) );
			}
			$result['url']   = $files->file_url( (int) $result['id'] );
			$result['sizes'] = array();
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Check if a given request has permission to delete files.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has permission, WP_Error object otherwise.
	 */
	public function rest_delete_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to delete files.', 'truecommunity' ),
				array( 'status' => 401 )
			);
		}

		$attachment_id = (int) $request['id'];

		// Verify attachment exists
		$attachment = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return new \WP_Error(
				'rest_invalid_attachment',
				__( 'Invalid attachment ID.', 'truecommunity' ),
				array( 'status' => 404 )
			);
		}

		// Check if user owns the attachment or has delete capability
		$current_user_id = get_current_user_id();
		if ( (int) $attachment->post_author !== $current_user_id && ! current_user_can( 'delete_post', $attachment_id ) ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'You do not have permission to delete this file.', 'truecommunity' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle file delete via REST API.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function rest_delete_file( $request ) {
		$attachment_id = (int) $request['id'];

		// Delete the attachment
		$deleted = wp_delete_attachment( $attachment_id, true );

		if ( ! $deleted ) {
			return new \WP_Error(
				'rest_delete_failed',
				__( 'Failed to delete file.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		$response = array(
			'message' => __( 'File deleted successfully.', 'truecommunity' ),
			'deleted' => true,
		);

		return new WP_REST_Response( $response, 200 );
	}
}

