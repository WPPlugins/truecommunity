<?php
/**
 * Read access to community posts for the comment, like, reaction, bookmark and sticky endpoints.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Post_Access.
 */
class Post_Access {

	use Singleton;

	/**
	 * Initialize class.
	 *
	 * @return void
	 */
	protected function __construct() {}

	/**
	 * Permission callback helper: login required and the target post must be viewable.
	 *
	 * @param int    $object_id Post ID, or comment ID when $type is 'comment'.
	 * @param string $type      'post' or 'comment'.
	 * @return true|\WP_Error
	 */
	public function check_request( int $object_id, string $type = 'post' ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You must be logged in.', 'truecommunity' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( 'comment' === $type ) {
			$comment = get_comment( $object_id );
			if ( ! $comment ) {
				return $this->not_found();
			}
			// Pending/spam comments are only reachable by their author and moderators.
			if ( '1' !== (string) $comment->comment_approved && (int) $comment->user_id !== get_current_user_id() && ! current_user_can( 'moderate_comments' ) ) {
				return $this->not_found();
			}
			$object_id = (int) $comment->comment_post_ID;
		}

		return $this->current_user_can_view( $object_id );
	}

	/**
	 * Whether the current user may view a post and its comments and reactions.
	 *
	 * @param int $post_id Post ID.
	 * @return true|\WP_Error
	 */
	public function current_user_can_view( int $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return $this->not_found();
		}

		// Site admins see everything except another member's Only Me post.
		if ( current_user_can( 'manage_options' ) && ! $this->is_others_only_me( $post ) ) {
			return true;
		}

		if ( in_array( $post->post_type, array( 'attachment', 'compro_video_embed' ), true ) ) {
			return $this->can_view_media( $post );
		}

		$is_author = get_current_user_id() === (int) $post->post_author;
		if ( 'publish' !== $post->post_status && ! $is_author ) {
			return $this->not_found();
		}

		if ( 'compro-stories' === $post->post_type ) {
			return Stories::get_instance()->check_story_visibility( $post );
		}

		$entity_id = (int) get_post_meta( $post->ID, '_compro_entity_id', true );
		if ( $entity_id > 0 ) {
			if ( ! compro_has_user_group_access_permission( $entity_id, get_current_user_id() ) ) {
				return $this->forbidden();
			}

			// A post in a restricted group folder is limited to admins and moderators, or its author.
			return Media_Folders::can_view_group_post( (int) $post->ID, get_current_user_id() ) ? true : $this->not_found();
		}

		/** This filter is documented in inc/classes/class-post-comment.php */
		$step_post_types = (array) apply_filters( 'compro_course_step_post_types', array( 'compro-lesson' ) );
		if ( in_array( $post->post_type, $step_post_types, true ) ) {
			$section   = get_post( (int) $post->post_parent );
			$course_id = ( $section && 'compro-section' === $section->post_type ) ? (int) $section->post_parent : 0;

			/** This filter is documented in inc/classes/class-post-comment.php */
			$course_id = (int) apply_filters( 'compro_course_step_course_id', $course_id, $post );

			return Courses::get_instance()->current_user_can_view_step( (int) $post->ID, $course_id );
		}

		if ( 'compro_groups' === $post->post_type ) {
			return compro_has_user_group_access_permission( (int) $post->ID, get_current_user_id() ) ? true : $this->forbidden();
		}

		if ( 'compro-courses' === $post->post_type ) {
			return Courses::get_instance()->current_user_can_view_course( (int) $post->ID );
		}

		// Anything that is not community content (core posts, pages, other plugins' types) is out of reach.
		return $this->not_found();
	}

	/**
	 * Media is viewable by its uploader, or when a post or comment that uses it is viewable.
	 *
	 * @param \WP_Post $media Attachment or video embed post.
	 * @return true|\WP_Error
	 */
	private function can_view_media( \WP_Post $media ) {
		if ( get_current_user_id() === (int) $media->post_author ) {
			return true;
		}

		$meta_key = 'attachment' === $media->post_type ? '_compro_post_images' : '_compro_post_video_ids';
		$id       = (int) $media->ID;

		$parents = get_posts(
			array(
				'post_type'        => $this->owner_post_types(),
				'post_status'      => 'any',
				'posts_per_page'   => 20,
				'fields'           => 'ids',
				'suppress_filters' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Media ids are stored in a serialized post meta array.
				'meta_query'       => array(
					'relation' => 'OR',
					array(
						'key'     => $meta_key,
						'value'   => 'i:' . $id . ';',
						'compare' => 'LIKE',
					),
					array(
						'key'     => $meta_key,
						'value'   => '"' . $id . '"',
						'compare' => 'LIKE',
					),
				),
			)
		);

		foreach ( $parents as $parent_id ) {
			if ( true === $this->current_user_can_view( (int) $parent_id ) ) {
				return true;
			}
		}

		if ( 'attachment' === $media->post_type && $this->can_view_attachment_owner( $media ) ) {
			return true;
		}

		return $this->forbidden();
	}

	/**
	 * Whether a comment, parent post or featured-image owner of the attachment is viewable.
	 *
	 * @param \WP_Post $attachment Attachment post.
	 * @return bool
	 */
	private function can_view_attachment_owner( \WP_Post $attachment ): bool {
		$id = (int) $attachment->ID;

		// Comment attachments are stored as a serialized int array in the file_ids comment meta.
		$comment_ids = get_comments(
			array(
				'status'     => 'approve',
				'number'     => 20,
				'fields'     => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- File ids are stored in a serialized comment meta array.
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => 'file_ids',
						'value'   => 'i:' . $id . ';',
						'compare' => 'LIKE',
					),
					array(
						'key'     => 'file_ids',
						'value'   => '"' . $id . '"',
						'compare' => 'LIKE',
					),
				),
			)
		);

		foreach ( (array) $comment_ids as $comment_id ) {
			$comment = get_comment( (int) $comment_id );
			if ( $comment && true === $this->current_user_can_view( (int) $comment->comment_post_ID ) ) {
				return true;
			}
		}

		// Group, course and lesson files: the post the file is attached to, or uses it as featured image.
		$owner_ids = get_posts(
			array(
				'post_type'        => $this->owner_post_types(),
				'post_status'      => 'any',
				'posts_per_page'   => 20,
				'fields'           => 'ids',
				'suppress_filters' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Featured image lookup by attachment id.
				'meta_query'       => array(
					array(
						'key'   => '_thumbnail_id',
						'value' => $id,
					),
				),
			)
		);

		if ( $attachment->post_parent > 0 ) {
			$owner_ids[] = (int) $attachment->post_parent;
		}

		foreach ( array_unique( array_map( 'intval', $owner_ids ) ) as $owner_id ) {
			$owner = get_post( $owner_id );
			if ( $owner && ! in_array( $owner->post_type, array( 'attachment', 'compro_video_embed' ), true ) && true === $this->current_user_can_view( $owner_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Error for a post that does not exist or is not readable.
	 *
	 * @return \WP_Error
	 */
	private function not_found(): \WP_Error {
		return new \WP_Error(
			'rest_post_not_found',
			__( 'Post not found.', 'truecommunity' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Error for a post the current user may not view.
	 *
	 * @return \WP_Error
	 */
	private function forbidden(): \WP_Error {
		return new \WP_Error(
			'rest_cannot_view',
			__( 'Sorry, you are not allowed to view this post.', 'truecommunity' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Post types that can own media: every registered type plus the unregistered
	 * 'compro-stories-group' slug group posts are saved under.
	 *
	 * @return string[]
	 */
	private function owner_post_types(): array {
		return array_values( array_unique( array_merge( array_values( get_post_types() ), array( 'compro-stories-group' ) ) ) );
	}

	/**
	 * Whether a post is set to Only Me by someone other than the current user.
	 *
	 * @param \WP_Post $post Post object.
	 * @return bool
	 */
	private function is_others_only_me( \WP_Post $post ): bool {
		if ( (int) $post->post_author === get_current_user_id() ) {
			return false;
		}
		$visibility = (string) get_post_meta( $post->ID, '_compro_post_visibility', true );
		$group      = (string) get_post_meta( $post->ID, Media_Folders::GROUP_VISIBILITY_META, true );

		return in_array( $visibility, array( 'only_me', '2' ), true ) || 'only_me' === $group;
	}
}
