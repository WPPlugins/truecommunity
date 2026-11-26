<?php
/**
 * Documents: the files members share, listed across the community, a member's
 * profile and a group, with folders, privacy, rename, delete and folder download.
 *
 * Files live on posts (like BuddyBoss documents live on activity), so every file
 * keeps its post's visibility; the Media_Folders index pages them in SQL.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Documents.
 */
class Documents extends WP_REST_Controller {

	use Singleton;

	/**
	 * Post meta marking a post made by a Documents upload.
	 *
	 * @var string
	 */
	const UPLOAD_META = '_compro_documents_upload';

	/**
	 * Most files a folder download packs.
	 *
	 * @var int
	 */
	const ZIP_MAX_FILES = 500;

	/**
	 * Longest file title allowed.
	 *
	 * @var int
	 */
	const TITLE_MAX = 191;

	/**
	 * Query var of the shareable folder download link.
	 *
	 * @var string
	 */
	const DOWNLOAD_VAR = 'compro_folder_download';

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
	protected $rest_base = 'documents';

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'template_redirect', array( $this, 'maybe_serve_folder_download' ) );
	}

	/**
	 * Register the routes for the objects of the controller.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'file_ids'    => array(
							'description' => __( 'Uploaded files to share.', 'truecommunity' ),
							'type'        => 'array',
							'required'    => true,
							'items'       => array( 'type' => 'integer' ),
						),
						'description' => array(
							'description' => __( 'Optional message shown on the post.', 'truecommunity' ),
							'type'        => 'string',
							'default'     => '',
						),
						'privacy'     => array(
							'description' => __( 'Who can see the files (ignored inside a folder, which sets it).', 'truecommunity' ),
							'type'        => 'string',
							'default'     => 'public',
							'enum'        => Media_Folders::PRIVACY_LEVELS,
						),
						'folder_id'   => array(
							'description' => __( 'Folder of your documents to save into (0 for the top level).', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 0,
							'minimum'     => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'title'   => array(
							'description' => __( 'New file name (without extension).', 'truecommunity' ),
							'type'        => 'string',
						),
						'privacy' => array(
							'description' => __( 'Who can see the file and the post it was shared in.', 'truecommunity' ),
							'type'        => 'string',
							'enum'        => Media_Folders::PRIVACY_LEVELS,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/folders',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_directory_folders' ),
					'permission_callback' => 'compro_rest_logged_in_check',
					'args'                => array(
						'scope'    => array(
							'description' => __( 'all: every folder you can open; groups: your groups\' folders.', 'truecommunity' ),
							'type'        => 'string',
							'default'     => 'all',
							'enum'        => array( 'all', 'groups' ),
						),
						'search'   => array(
							'description' => __( 'Match folder names (any level).', 'truecommunity' ),
							'type'        => 'string',
							'default'     => '',
						),
						'orderby'  => array(
							'description' => __( 'Sort by name or last change.', 'truecommunity' ),
							'type'        => 'string',
							'default'     => 'title',
							'enum'        => array( 'date', 'title' ),
						),
						'order'    => array(
							'description' => __( 'Sort direction.', 'truecommunity' ),
							'type'        => 'string',
							'default'     => 'asc',
							'enum'        => array( 'asc', 'desc' ),
						),
						'last_item_id' => array(
							'description'       => __( 'Last folder ID of the previous page for cursor-based pagination.', 'truecommunity' ),
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page' => array(
							'description' => __( 'Maximum number of folders to return.', 'truecommunity' ),
							'type'        => 'integer',
							'default'     => 24,
							'minimum'     => 1,
							'maximum'     => 100,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/folders/(?P<id>[\d]+)/download',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'download_folder' ),
					'permission_callback' => array( $this, 'download_folder_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Query parameters for the documents collection.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return array(
			'scope'     => array(
				'description' => __( 'all: everything you can see; groups: your groups; user: one member; group: one group.', 'truecommunity' ),
				'type'        => 'string',
				'default'     => 'all',
				'enum'        => array( 'all', 'groups', 'user', 'group' ),
			),
			'entity_id' => array(
				'description' => __( 'Member ID (scope user) or group ID (scope group).', 'truecommunity' ),
				'type'        => 'integer',
				'default'     => 0,
				'minimum'     => 0,
			),
			'folder_id' => array(
				'description' => __( 'Folder to list (0 for the top level). Leave out to list every folder.', 'truecommunity' ),
				'type'        => 'integer',
				'minimum'     => 0,
			),
			'search'    => array(
				'description' => __( 'Match file names (searches every folder).', 'truecommunity' ),
				'type'        => 'string',
				'default'     => '',
			),
			'orderby'   => array(
				'description' => __( 'Sort by name or date shared.', 'truecommunity' ),
				'type'        => 'string',
				'default'     => 'date',
				'enum'        => array( 'date', 'title' ),
			),
			'order'     => array(
				'description' => __( 'Sort direction.', 'truecommunity' ),
				'type'        => 'string',
				'default'     => 'desc',
				'enum'        => array( 'asc', 'desc' ),
			),
			'last_item_id' => array(
				'description'       => __( 'Last file ID of the previous page for cursor-based pagination.', 'truecommunity' ),
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page'  => array(
				'description' => __( 'Maximum number of files to return.', 'truecommunity' ),
				'type'        => 'integer',
				'default'     => 20,
				'minimum'     => 1,
				'maximum'     => 100,
			),
		);
	}

	/**
	 * Check if a given request can list documents.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$scope     = (string) $request['scope'];
		$entity_id = absint( $request['entity_id'] );
		$user_id   = get_current_user_id();

		if ( 'user' === $scope && ! get_userdata( $entity_id ) ) {
			return new WP_Error( 'rest_entity_not_found', __( 'Member not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( 'group' === $scope ) {
			if ( 'compro_groups' !== get_post_type( $entity_id ) ) {
				return new WP_Error( 'rest_entity_not_found', __( 'Group not found.', 'truecommunity' ), array( 'status' => 404 ) );
			}
			if ( ! current_user_can( 'manage_options' ) && ! compro_has_user_group_access_permission( $entity_id, $user_id ) ) {
				return new WP_Error( 'rest_entity_blocked', __( 'You do not have access permission to this group.', 'truecommunity' ), array( 'status' => 403 ) );
			}
		}

		// A folder the viewer may not open looks missing.
		$folder_id = compro_request_has_input( $request, 'folder_id' ) ? absint( $request['folder_id'] ) : 0;
		if ( $folder_id ) {
			$folder = Media_Folders::get_folder( $folder_id );
			if ( ! $folder || 'file' !== $folder->kind || ! Media_Folders::can_view_folder( $folder, $user_id ) ) {
				return new WP_Error( 'rest_folder_not_found', __( 'Folder not found.', 'truecommunity' ), array( 'status' => 404 ) );
			}
		}

		return true;
	}

	/**
	 * List documents for a scope, newest first by default.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$args         = $this->build_documents_query( $request );
		$per_page     = $args['per_page'];
		$last_item_id = $args['last_item_id'];

		$rows     = Media_Folders::query_items( $args );
		$has_more = count( $rows ) > $per_page;

		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $per_page );
		}

		$data = $this->prepare_documents_for_response( $rows );

		// Get metadata using get_metadata method (same pattern as Groups and Courses).
		$meta_data = $this->get_metadata( $last_item_id, $per_page, $args );

		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $data,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Turn request parameters into Media_Folders listing arguments.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return array
	 */
	private function build_documents_query( $request ): array {
		$scope  = (string) $request['scope'];
		$search = trim( sanitize_text_field( (string) $request['search'] ) );

		$types = array(
			'all'    => 'any',
			'groups' => 'group',
			'user'   => 'user',
			'group'  => 'group',
		);

		// Like BuddyBoss, every view opens at the top level; the directory never opens a folder itself.
		$folder_id = 0;
		if ( in_array( $scope, array( 'user', 'group' ), true ) && compro_request_has_input( $request, 'folder_id' ) ) {
			$folder_id = absint( $request['folder_id'] );
		}

		return array(
			'entity_id' => in_array( $scope, array( 'user', 'group' ), true ) ? absint( $request['entity_id'] ) : 0,
			'type'      => $types[ $scope ] ?? 'any',
			'kind'      => 'file',
			'folder_id' => '' === $search ? $folder_id : null,
			'search'    => $search,
			'orderby'   => (string) $request['orderby'],
			'order'     => (string) $request['order'],
			'last_item_id' => absint( $request['last_item_id'] ),
			'per_page'  => min( 100, max( 1, absint( $request['per_page'] ) ) ),
		);
	}

	/**
	 * Number of documents matching a listing.
	 *
	 * @param array $args Result of build_documents_query().
	 * @return int
	 */
	private function get_documents_total( array $args ): int {
		return Media_Folders::count_items( $args );
	}

	/**
	 * Get metadata for documents (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last file ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of files per page.
	 * @param array $args         Optional. Result of build_documents_query().
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_metadata( int $last_item_id = 0, int $per_page = 20, array $args = array() ): array {
		$meta_args = $args;
		unset( $meta_args['last_item_id'], $meta_args['per_page'] );

		$total = $this->get_documents_total( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge(
				$meta_args,
				array(
					'last_item_id' => $last_item_id,
					'per_page'     => $per_page + 1,
				)
			);

			// Fetch per_page + 1 to see if there are more files available.
			$check_rows = Media_Folders::query_items( $query_args );
			$has_more   = count( $check_rows ) > $per_page;

			if ( $has_more && ! empty( $check_rows ) && count( $check_rows ) > $per_page ) {
				$current_page_last_id = isset( $check_rows[ $per_page - 1 ]['id'] )
					? (int) $check_rows[ $per_page - 1 ]['id']
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_rows = Media_Folders::query_items( array_merge( $meta_args, array( 'per_page' => $per_page ) ) );
				if ( ! empty( $check_rows ) ) {
					$last_item            = end( $check_rows );
					$current_page_last_id = $last_item ? (int) $last_item['id'] : null;
				}
			}
		}

		$return_array = array(
			'total_items' => $total,
			'has_more'    => $has_more,
		);

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	/**
	 * Prepare a page of index rows for the REST response.
	 *
	 * @param array[] $rows Rows from Media_Folders::query_items().
	 * @return array[]
	 */
	private function prepare_documents_for_response( array $rows ): array {
		_prime_post_caches( array_merge( array_column( $rows, 'id' ), array_column( $rows, 'post_id' ) ), false, true );
		cache_users( array_unique( array_column( $rows, 'author' ) ) );

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = $this->prepare_document_for_response( $row );
		}

		return $items;
	}

	/**
	 * Prepare one document for the REST response.
	 *
	 * @param array $row Row from Media_Folders::query_items().
	 * @return array
	 */
	private function prepare_document_for_response( array $row ): array {
		$user_id = get_current_user_id();
		$path    = get_attached_file( $row['id'] );
		$url     = (string) wp_get_attachment_url( $row['id'] );
		$file    = wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$folder  = $row['folder_id'] ? Media_Folders::get_folder( $row['folder_id'] ) : null;
		$is_user = 'user' === $row['entity_type'];
		$owner   = (int) $row['author'] === $user_id;
		$staff   = Media_Folders::is_entity_staff( $row['entity_type'], $row['entity_id'], $user_id );

		return array(
			'id'          => $row['id'],
			'url'         => $url,
			'name'        => compro_plain_title( $row['id'] ),
			'filename'    => $file,
			'ext'         => strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ),
			'mime'        => get_post_mime_type( $row['id'] ),
			'size'        => ( $path && file_exists( $path ) ) ? (int) filesize( $path ) : 0,
			'post_id'     => $row['post_id'],
			'author_id'   => $row['author'],
			'author_name' => get_the_author_meta( 'display_name', $row['author'] ),
			'avatar'      => get_avatar_url( $row['author'], array( 'size' => 72 ) ),
			'date'        => $row['date'],
			'modified'    => (string) get_post_field( 'post_modified', $row['id'] ),
			'folder_id'   => $row['folder_id'],
			// Search results and the directory span folders, so each says where it lives.
			'folder_name' => $folder ? $folder->name : '',
			'privacy'     => $is_user ? $this->post_privacy( $row['post_id'] ) : $this->group_post_privacy( $row['post_id'] ),
			'entity'      => $this->prepare_entity_for_response( $row['entity_type'], $row['entity_id'] ),
			'source'      => $this->document_source( $row ),
			'can_edit'    => $owner || $staff,
			'can_delete'  => $owner || $staff,
			'can_move'    => $owner || $staff,
			// Like BuddyBoss, privacy is set on top-level files only; a folder decides it for its files.
			'can_privacy' => $is_user && ( $owner || current_user_can( 'manage_options' ) ) && ! $row['folder_id'],
			'shares_post' => count( (array) get_post_meta( $row['post_id'], '_compro_post_images', true ) ) > 1,
		);
	}

	/**
	 * Who a file belongs to, with what the app needs to link there.
	 *
	 * @param string $type      group or user.
	 * @param int    $entity_id Group or member ID.
	 * @return array
	 */
	private function prepare_entity_for_response( string $type, int $entity_id ): array {
		if ( 'user' === $type ) {
			return array(
				'type'     => 'user',
				'id'       => $entity_id,
				'name'     => get_the_author_meta( 'display_name', $entity_id ),
				'username' => User_Profile::get_instance()->user_id_to_username( $entity_id ),
			);
		}

		return array(
			'type' => $type,
			'id'   => $entity_id,
			'name' => compro_plain_title( $entity_id ),
			'slug' => (string) get_post_field( 'post_name', $entity_id ),
		);
	}

	/**
	 * A group post's privacy: every member, admins and moderators, or only its author.
	 *
	 * @param int $post_id Group post ID.
	 * @return string members, mods or only_me.
	 */
	private function group_post_privacy( int $post_id ): string {
		$value = (string) get_post_meta( $post_id, Media_Folders::GROUP_VISIBILITY_META, true );

		return in_array( $value, Media_Folders::GROUP_PRIVACY_LEVELS, true ) ? $value : 'members';
	}

	/**
	 * A member's post visibility as a privacy slug.
	 *
	 * @param int $post_id Story ID.
	 * @return string public, friends or only_me.
	 */
	private function post_privacy( int $post_id ): string {
		$value = (string) get_post_meta( $post_id, '_compro_post_visibility', true );
		$map   = array(
			'1' => 'public',
			'2' => 'only_me',
			'3' => 'friends',
		);

		if ( isset( $map[ $value ] ) ) {
			return $map[ $value ];
		}

		return in_array( $value, Media_Folders::PRIVACY_LEVELS, true ) ? $value : 'public';
	}

	/**
	 * Check if a given request can upload documents to the current member's Documents.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_cannot_create',
				__( 'You must be logged in to add documents.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$user_id = get_current_user_id();

		// Only files the member just uploaded, and only documents (photos have their own place).
		foreach ( (array) $request['file_ids'] as $file_id ) {
			$file = get_post( absint( $file_id ) );
			if ( ! $file || 'attachment' !== $file->post_type || (int) $file->post_author !== $user_id || wp_attachment_is_image( $file->ID ) ) {
				return new WP_Error( 'rest_invalid_param', __( 'One of the files cannot be added to your documents.', 'truecommunity' ), array( 'status' => 400 ) );
			}
		}

		$folder_id = absint( $request['folder_id'] );
		if ( $folder_id ) {
			$folder = Media_Folders::get_folder( $folder_id );
			if ( ! $folder || 'user' !== $folder->entity_type || (int) $folder->entity_id !== $user_id || 'file' !== $folder->kind ) {
				return new WP_Error( 'rest_folder_not_found', __( 'Folder not found.', 'truecommunity' ), array( 'status' => 404 ) );
			}
		}

		return true;
	}

	/**
	 * Share uploaded files to the member's Documents: like BuddyBoss, this posts them to the feed.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$user_id  = get_current_user_id();
		$file_ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $request['file_ids'] ) ) ) ), 0, \Compro\Classes\Settings\General::get_max_files() );
		if ( ! $file_ids ) {
			return new WP_Error( 'rest_invalid_param', __( 'Choose at least one file.', 'truecommunity' ), array( 'status' => 400 ) );
		}

		$folder  = absint( $request['folder_id'] ) ? Media_Folders::get_folder( absint( $request['folder_id'] ) ) : null;
		$privacy = $folder ? $folder->privacy : (string) $request['privacy'];
		$note    = trim( (string) $request['description'] );
		$names   = array_map( 'compro_plain_title', $file_ids );
		$author  = get_the_author_meta( 'display_name', $user_id );

		$post_id = Stories::get_instance()->create_story(
			array(
				'title'          => sprintf(
					/* translators: 1: member name, 2: number of files. */
					_n( '%1$s shared %2$d file', '%1$s shared %2$d files', count( $file_ids ), 'truecommunity' ),
					$author,
					count( $file_ids )
				),
				// Stories need a body; without a message, name the files.
				'description'    => '' !== $note
					? '<p>' . nl2br( esc_html( $note ) ) . '</p>'
					: '<p>' . esc_html( implode( ', ', $names ) ) . '</p>',
				'visibility'     => $privacy,
				'allow_comments' => true,
				'file_ids'       => $file_ids,
				'post_type'      => 'compro-stories',
			)
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, self::UPLOAD_META, '' !== $note ? 'note' : 'files' );

		if ( $folder ) {
			Media_Folders::assign_post_items( (int) $post_id, (int) $folder->id );
		}

		// Shared files come back like the listing returns them (same pattern as Courses create_item).
		$items = array();
		foreach ( $file_ids as $file_id ) {
			$row = $this->get_viewable_document( $file_id );
			if ( ! is_wp_error( $row ) ) {
				$items[] = $this->prepare_document_for_response( $row );
			}
		}

		$meta = array(
			'total'        => count( $items ),
			'has_more'     => false,
			'last_item_id' => 0,
		);

		$response = rest_ensure_response(
			array(
				'items'   => $items,
				'meta'    => $meta,
				'post_id' => (int) $post_id,
				'message' => __( 'Files added successfully.', 'truecommunity' ),
			)
		);
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * The index row of a document the current user may see, or an error.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|WP_Error Row like Media_Folders::query_items() returns.
	 */
	private function get_viewable_document( int $attachment_id ) {
		global $wpdb;

		Media_Folders::get_instance()->ensure_ready();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; permission check must read fresh.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT entity_type, entity_id, folder_id FROM %i WHERE attachment_id = %d AND kind = 'file'", Media_Folders::items_table(), $attachment_id ) );
		if ( ! $row ) {
			return new WP_Error( 'rest_document_not_found', __( 'File not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		// Look it up through the visibility-aware listing, so privacy rules stay in one place.
		$folder       = (int) $row->folder_id;
		$last_item_id = 0;
		do {
			$rows = Media_Folders::query_items(
				array(
					'entity_id'    => (int) $row->entity_id,
					'type'         => $row->entity_type,
					'kind'         => 'file',
					'folder_id'    => $folder,
					'last_item_id' => $last_item_id,
					'per_page'     => 100,
				)
			);
			foreach ( $rows as $item ) {
				if ( $item['id'] === $attachment_id ) {
					return $item;
				}
			}
			$last_item_id = $rows ? (int) end( $rows )['id'] : 0;
		} while ( count( $rows ) === 100 );

		return new WP_Error( 'rest_document_not_found', __( 'File not found.', 'truecommunity' ), array( 'status' => 404 ) );
	}

	/**
	 * Permission helper: the user may change the document (its sharer, entity staff or a site admin).
	 *
	 * @param WP_REST_Request $request Request with an id.
	 * @param string          $code    Error code: rest_cannot_update or rest_cannot_delete.
	 * @return array|WP_Error Document row.
	 */
	private function get_editable_document( $request, string $code ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				$code,
				__( 'You must be logged in to change documents.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$row = $this->get_viewable_document( absint( $request['id'] ) );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$user_id = get_current_user_id();
		if ( (int) $row['author'] !== $user_id && ! Media_Folders::is_entity_staff( $row['entity_type'], $row['entity_id'], $user_id ) ) {
			return new WP_Error( $code, __( 'Only the member who shared this file, or an admin, can change it.', 'truecommunity' ), array( 'status' => 403 ) );
		}

		return $row;
	}

	/**
	 * Check if a given request can rename a document or change its privacy.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$row = $this->get_editable_document( $request, 'rest_cannot_update' );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		if ( compro_request_has_input( $request, 'privacy' ) ) {
			if ( 'user' !== $row['entity_type'] ) {
				return new WP_Error( 'rest_document_privacy_group', __( 'Files shared in a group are visible to its members.', 'truecommunity' ), array( 'status' => 400 ) );
			}
			if ( $row['folder_id'] ) {
				return new WP_Error( 'rest_folder_privacy_inherited', __( 'This file follows the privacy of the folder it is in.', 'truecommunity' ), array( 'status' => 400 ) );
			}
			if ( (int) $row['author'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'rest_cannot_update',__( 'Only the member who shared this file can change who sees it.', 'truecommunity' ), array( 'status' => 403 ) );
			}
		}

		return true;
	}

	/**
	 * Rename a document and/or change its privacy (which is its post's visibility).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$id = absint( $request['id'] );

		if ( compro_request_has_input( $request, 'title' ) ) {
			$title = mb_substr( trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $request['title'] ) ) ), 0, self::TITLE_MAX );
			if ( '' === $title ) {
				return new WP_Error( 'rest_document_title_required', __( 'Please enter a file name.', 'truecommunity' ), array( 'status' => 400 ) );
			}

			$updated = wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => $title,
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}

		$row = $this->get_viewable_document( $id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		if ( compro_request_has_input( $request, 'privacy' ) ) {
			Media_Folders::set_posts_privacy( array( $row['post_id'] ), (string) $request['privacy'] );
		}

		Media_Folders::bust_cache();

		return rest_ensure_response( array( 'item' => $this->prepare_document_for_response( $row ) ) );
	}

	/**
	 * Check if a given request can delete a document.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		$row = $this->get_editable_document( $request, 'rest_cannot_delete' );

		return is_wp_error( $row ) ? $row : true;
	}

	/**
	 * Delete a document: take it off its post and remove the file. A post left with
	 * nothing but an automatic description goes too, like BuddyBoss removes an empty activity.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$id  = absint( $request['id'] );
		$row = $this->get_viewable_document( $id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$previous     = $this->prepare_document_for_response( $row );
		$post_id      = (int) $row['post_id'];
		$post_deleted = self::delete_file( $id, $post_id );
		if ( null === $post_deleted ) {
			return new WP_Error(
				'rest_cannot_delete',
				__( 'The file cannot be deleted.', 'truecommunity' ),
				array( 'status' => 500 )
			);
		}

		Media_Folders::bust_cache();

		// Files left in the same place (same entity and folder) the deleted one was listed in.
		$total_remaining = $this->get_documents_total(
			array(
				'entity_id' => $row['entity_id'],
				'type'      => $row['entity_type'],
				'kind'      => 'file',
				'folder_id' => $row['folder_id'],
			)
		);

		return rest_ensure_response(
			array(
				'deleted'      => true,
				'previous'     => $previous,
				'message'      => __( 'File deleted successfully.', 'truecommunity' ),
				'post_id'      => $post_id,
				'total_items'  => $total_remaining,
				'post_deleted' => $post_deleted,
			)
		);
	}

	/**
	 * Delete one file: take it off its post, remove the attachment, and remove the
	 * post too when nothing else is left on it (like BuddyBoss removes an empty activity).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $post_id       Post the file was shared in (0 when none).
	 * @return bool|null Whether the post was removed too; null when the file could not be deleted.
	 */
	public static function delete_file( int $attachment_id, int $post_id ): ?bool {
		$left = array();
		if ( $post_id ) {
			$left = array_values( array_diff( array_map( 'absint', (array) get_post_meta( $post_id, '_compro_post_images', true ) ), array( $attachment_id ) ) );
			if ( $left ) {
				update_post_meta( $post_id, '_compro_post_images', $left );
			} else {
				delete_post_meta( $post_id, '_compro_post_images' );
			}
		}

		if ( ! wp_delete_attachment( $attachment_id, true ) ) {
			return null;
		}

		if ( $post_id && ! $left && self::post_is_empty( $post_id ) ) {
			return (bool) wp_delete_post( $post_id, true );
		}

		return false;
	}

	/**
	 * Whether a post has nothing left to show once its files are gone.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function post_is_empty( int $post_id ): bool {
		if ( get_post_meta( $post_id, '_compro_post_videos', true ) || get_post_meta( $post_id, '_compro_post_video_ids', true ) || get_post_meta( $post_id, '_compro_post_poll', true ) ) {
			return false;
		}

		// A Documents upload without a message only described its files.
		if ( 'files' === get_post_meta( $post_id, self::UPLOAD_META, true ) ) {
			return true;
		}

		return '' === trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) ) );
	}

	/**
	 * List the Documents directory folders: every member's and group's top-level folders the viewer may open.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_directory_folders( $request ) {
		$args = array(
			'type'     => 'groups' === $request['scope'] ? 'group' : 'any',
			'search'   => trim( sanitize_text_field( (string) $request['search'] ) ),
			'orderby'  => (string) $request['orderby'],
			'order'    => (string) $request['order'],
			'last_item_id' => absint( $request['last_item_id'] ),
			'per_page' => min( 100, max( 1, absint( $request['per_page'] ) ) ),
		);

		$per_page     = $args['per_page'];
		$last_item_id = $args['last_item_id'];

		$folders  = Media_Folders::query_directory_folders( $args );
		$has_more = count( $folders ) > $per_page;

		if ( $has_more ) {
			$folders = array_slice( $folders, 0, $per_page );
		}

		$items = Media_Folders::prepare_folder_rows( $folders );

		// Each folder says whose it is, so the card can link to the owner's Documents or group Files.
		foreach ( $items as $i => $item ) {
			$items[ $i ]['entity'] = $this->prepare_entity_for_response( $item['entity_type'], $item['entity_id'] );
		}

		// Get metadata using get_folders_meta_data method (same pattern as Groups get_members_meta_data).
		$meta_data = $this->get_folders_meta_data( $last_item_id, $per_page, $args );

		$meta = array(
			'total'    => isset( $meta_data['total_items'] ) ? $meta_data['total_items'] : 0,
			'has_more' => isset( $meta_data['has_more'] ) ? $meta_data['has_more'] : false,
		);
		if ( isset( $meta_data['last_item_id'] ) && ! empty( $meta_data['last_item_id'] ) && $meta['has_more'] ) {
			$meta['last_item_id'] = $meta_data['last_item_id'];
		}

		$total = $meta['total'];

		$response_data = array(
			'items' => $items,
			'meta'  => $meta,
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Get metadata for the Documents directory folders (can be used without API request).
	 *
	 * @param int   $last_item_id Optional. Last folder ID to calculate has_more.
	 * @param int   $per_page     Optional. Number of folders per page.
	 * @param array $args         Optional. Directory listing arguments.
	 * @return array Array with 'total_items', 'has_more', 'last_item_id' on success.
	 */
	public function get_folders_meta_data( int $last_item_id = 0, int $per_page = 24, array $args = array() ): array {
		$meta_args = $args;
		unset( $meta_args['last_item_id'], $meta_args['per_page'] );

		$total = Media_Folders::count_directory_folders( $meta_args );

		$has_more             = false;
		$current_page_last_id = null;

		if ( ! empty( $last_item_id ) && $last_item_id > 0 ) {
			$query_args = array_merge(
				$meta_args,
				array(
					'last_item_id' => $last_item_id,
					'per_page'     => $per_page + 1,
				)
			);

			// Fetch per_page + 1 to see if there are more folders available.
			$check_rows = Media_Folders::query_directory_folders( $query_args );
			$has_more   = count( $check_rows ) > $per_page;

			if ( $has_more && ! empty( $check_rows ) && count( $check_rows ) > $per_page ) {
				$current_page_last_id = isset( $check_rows[ $per_page - 1 ]->id )
					? (int) $check_rows[ $per_page - 1 ]->id
					: null;
			}
		} else {
			$has_more = $total > $per_page;

			if ( $has_more ) {
				$check_rows = Media_Folders::query_directory_folders( array_merge( $meta_args, array( 'per_page' => $per_page ) ) );
				if ( ! empty( $check_rows ) ) {
					$last_item            = end( $check_rows );
					$current_page_last_id = $last_item ? (int) $last_item->id : null;
				}
			}
		}

		$return_array = array(
			'total_items' => $total,
			'has_more'    => $has_more,
		);

		if ( $has_more && ! empty( $current_page_last_id ) ) {
			$return_array['last_item_id'] = $current_page_last_id;
		}

		return $return_array;
	}

	/**
	 * Check if a given request can download a folder.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function download_folder_permissions_check( $request ) {
		$logged_in = compro_rest_logged_in_check();
		if ( is_wp_error( $logged_in ) ) {
			return $logged_in;
		}

		$folder = Media_Folders::get_folder( absint( $request['id'] ) );
		if ( ! $folder || 'file' !== $folder->kind || ! Media_Folders::can_view_folder( $folder, get_current_user_id() ) ) {
			return new WP_Error( 'rest_folder_not_found', __( 'Folder not found.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'rest_zip_unavailable', __( 'Folder downloads are not available on this site.', 'truecommunity' ), array( 'status' => 501 ) );
		}

		return true;
	}

	/**
	 * Send a folder, its subfolders and the files the viewer can see as one ZIP.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_Error|void Streams the file and exits on success.
	 */
	public function download_folder( $request ) {
		return $this->stream_folder_zip( Media_Folders::get_folder( absint( $request['id'] ) ) );
	}

	/**
	 * Shareable address that downloads a folder as a ZIP for anyone signed in who may open it.
	 *
	 * @param int $folder_id Folder ID.
	 * @return string
	 */
	public static function folder_download_url( int $folder_id ): string {
		return add_query_arg( self::DOWNLOAD_VAR, $folder_id, home_url( '/' ) );
	}

	/**
	 * Serve a copied folder download link (the REST route needs a nonce a copied link cannot carry).
	 *
	 * @return void
	 */
	public function maybe_serve_folder_download(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only download, gated by login and folder access.
		if ( ! isset( $_GET[ self::DOWNLOAD_VAR ] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same as above.
		$folder = Media_Folders::get_folder( absint( wp_unslash( $_GET[ self::DOWNLOAD_VAR ] ) ) );
		if ( ! $folder || 'file' !== $folder->kind || ! Media_Folders::can_view_folder( $folder, get_current_user_id() ) ) {
			wp_die( esc_html__( 'This folder is not available.', 'truecommunity' ), esc_html__( 'Folder not found', 'truecommunity' ), array( 'response' => 404 ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( esc_html__( 'Folder downloads are not available on this site.', 'truecommunity' ), '', array( 'response' => 501 ) );
		}

		$result = $this->stream_folder_zip( $folder );
		wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) ( $result->get_error_data()['status'] ?? 500 ) ) );
	}

	/**
	 * Build a folder's ZIP (subfolders and the files the viewer can see) and send it.
	 *
	 * @param object $folder Folder row the viewer may open.
	 * @return WP_Error Only on failure; on success it streams the file and exits.
	 */
	private function stream_folder_zip( $folder ) {
		$entries = array();
		$this->collect_folder_files( $folder, sanitize_file_name( $folder->name ) ?: 'folder', $entries, 0 );

		if ( ! $entries ) {
			return new WP_Error( 'rest_folder_empty', __( 'This folder has no files to download.', 'truecommunity' ), array( 'status' => 404 ) );
		}

		// wp_tempnam() lives in an admin include that front-end requests do not load.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$zip_path = wp_tempnam( 'compro-folder' );
		$zip      = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'rest_zip_failed', __( 'Could not prepare the download. Please try again.', 'truecommunity' ), array( 'status' => 500 ) );
		}

		$used = array();
		foreach ( $entries as $entry ) {
			// Two files with one name in a folder get "name (2).ext".
			$name = $entry['name'];
			for ( $n = 2; isset( $used[ strtolower( $name ) ] ); $n++ ) {
				$name = preg_replace( '/(\.[^.\/]+)?$/', ' (' . $n . ')$1', $entry['name'], 1 );
			}
			$used[ strtolower( $name ) ] = true;
			$zip->addFile( $entry['path'], $name );
		}
		$zip->close();

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( ( sanitize_file_name( $folder->name ) ?: 'folder' ) . '.zip' ) . '"' );
		header( 'Content-Length: ' . filesize( $zip_path ) );
		readfile( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a temp ZIP.
		wp_delete_file( $zip_path );
		exit;
	}

	/**
	 * Gather the files of a folder tree the viewer can see, with their paths inside the ZIP.
	 *
	 * @param object $folder  Folder row.
	 * @param string $prefix  Path of this folder inside the ZIP.
	 * @param array  $entries Collected entries of path and name (by reference).
	 * @param int    $depth   Current depth.
	 * @return void
	 */
	private function collect_folder_files( $folder, string $prefix, array &$entries, int $depth ): void {
		global $wpdb;

		$viewer = get_current_user_id();
		if ( $depth > Media_Folders::MAX_DEPTH || count( $entries ) >= self::ZIP_MAX_FILES || ! Media_Folders::can_view_folder( $folder, $viewer ) ) {
			return;
		}

		$last_item_id = 0;
		do {
			$rows = Media_Folders::query_items(
				array(
					'entity_id'    => (int) $folder->entity_id,
					'type'         => $folder->entity_type,
					'kind'         => 'file',
					'folder_id'    => (int) $folder->id,
					'last_item_id' => $last_item_id,
					'per_page'     => 100,
				)
			);
			foreach ( $rows as $row ) {
				$path = get_attached_file( $row['id'] );
				if ( $path && file_exists( $path ) && count( $entries ) < self::ZIP_MAX_FILES ) {
					// Use the name the member gave the file, like BuddyBoss, keeping its extension.
					$ext   = pathinfo( $path, PATHINFO_EXTENSION );
					$title = sanitize_file_name( get_the_title( $row['id'] ) );
					$name  = $title ? $title . ( $ext && ! str_ends_with( strtolower( $title ), '.' . strtolower( $ext ) ) ? '.' . $ext : '' ) : wp_basename( $path );

					$entries[] = array(
						'path' => $path,
						'name' => $prefix . '/' . $name,
					);
				}
			}
			$last_item_id = $rows ? (int) end( $rows )['id'] : 0;
		} while ( count( $rows ) === 100 && count( $entries ) < self::ZIP_MAX_FILES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table; one-off download.
		$children = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_id = %d ORDER BY name ASC', Media_Folders::folders_table(), (int) $folder->id ) );
		foreach ( $children as $child_id ) {
			$child = Media_Folders::get_folder( (int) $child_id );
			if ( $child ) {
				$this->collect_folder_files( $child, $prefix . '/' . ( sanitize_file_name( $child->name ) ?: 'folder' ), $entries, $depth + 1 );
			}
		}
	}

	/**
	 * Where a file came from: a group post, a course post, a member's feed post or a Documents upload.
	 *
	 * @param array $row Row from Media_Folders::query_items().
	 * @return array { type: group|course|post|documents, name }
	 */
	private function document_source( array $row ): array {
		if ( 'user' !== $row['entity_type'] ) {
			return array(
				'type' => 'course' === $row['entity_type'] ? 'course' : 'group',
				'name' => compro_plain_title( $row['entity_id'] ),
			);
		}

		return array(
			'type' => '' !== (string) get_post_meta( $row['post_id'], self::UPLOAD_META, true ) ? 'documents' : 'post',
			'name' => '',
		);
	}
}
