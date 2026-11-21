<?php
/**
 * Email handler.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Traits\Singleton;
use Compro\Classes\Email_Composer;
use Compro\Classes\Settings\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Email.
 * Handles email functionality for the plugin.
 */
class Email {

	use Singleton;

	/**
	 * Initialize class and setup hooks.
	 *
	 * @return void
	 */
	protected function __construct() {
		// Email class doesn't need hooks, it's called on-demand
	}

	/**
	 * Extract user IDs from mentions in HTML content.
	 *
	 * Mentions are elements with the compro-mention class; data-id holds the user ID
	 * (older content may only carry data-email).
	 *
	 * @param string $html_content HTML content containing mentions.
	 * @return array Array of user IDs mentioned in the content.
	 */
	public function extract_mentioned_user_ids( string $html_content ): array {
		$mentioned_user_ids = array();

		if ( empty( $html_content ) || false === strpos( $html_content, 'compro-mention' ) ) {
			return $mentioned_user_ids;
		}

		// Core HTML API, so no dom/mbstring extension is required.
		$tags = new \WP_HTML_Tag_Processor( $html_content );

		while ( $tags->next_tag( array( 'class_name' => 'compro-mention' ) ) ) {
			$user  = null;
			$id    = absint( $tags->get_attribute( 'data-id' ) );
			$email = sanitize_email( (string) $tags->get_attribute( 'data-email' ) );

			if ( $id > 0 ) {
				$user = get_userdata( $id );
			} elseif ( is_email( $email ) ) {
				$user = get_user_by( 'email', $email );
			}

			if ( $user ) {
				$mentioned_user_ids[] = (int) $user->ID;
			}
		}

		// Remove duplicates and the current user (no email to self).
		$current_user_id    = get_current_user_id();
		$mentioned_user_ids = array_filter(
			array_unique( $mentioned_user_ids ),
			function ( $user_id ) use ( $current_user_id ) {
				return $user_id !== $current_user_id;
			}
		);

		return array_values( $mentioned_user_ids );
	}

	/**
	 * Send mention notification emails to mentioned users.
	 *
	 * @param int    $post_id Post ID where the mention occurred.
	 * @param array  $mentioned_user_ids Array of user IDs to send emails to.
	 * @return bool True if emails were sent successfully, false otherwise.
	 */
	public function send_mention_emails( int $post_id, array $mentioned_user_ids ): bool {
		if ( empty( $mentioned_user_ids ) ) {
			return true; // No users to notify
		}

		// Respect the "mention emails" toggle on the Mail settings page.
		if ( ! Mail::is_enabled( 'mention_mail' ) ) {
			return true;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		$author = get_userdata( $post->post_author );
		if ( ! $author ) {
			return false;
		}

		$post_title = compro_plain_title( $post_id );
		// Stories CPT is not publicly queryable, so get_permalink() returns an empty
		// URL. Build the community front-end post URL the same way notifications do.
		$post_url = get_site_url() . '/' . COMPRO_COMMUNITY_SLUG . '/posts/' . $post_id;
		$author_name = $author->display_name;

		$email_sent = true;

		foreach ( $mentioned_user_ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}

			// Send email to this user
			$result = $this->send_mention_email(
				$user->user_email,
				$user->display_name,
				$author_name,
				$post_title,
				$post_url,
				$post_id
			);

			if ( ! $result ) {
				$email_sent = false;
			}
		}

		return $email_sent;
	}

	/**
	 * Send a mention notification email to a single user.
	 *
	 * @param string $to_email Recipient email address.
	 * @param string $to_name Recipient display name.
	 * @param string $author_name Author display name who mentioned the user.
	 * @param string $post_title Post title.
	 * @param string $post_url Post URL.
	 * @param int    $post_id Post ID.
	 * @return bool True if email was sent successfully, false otherwise.
	 */
	protected function send_mention_email(
		string $to_email,
		string $to_name,
		string $author_name,
		string $post_title,
		string $post_url,
		int $post_id
	): bool {
		// Email subject
		$subject = sprintf(
			/* translators: %s: Author name */
			__( '%s mentioned you in a story', 'truecommunity' ),
			$author_name
		);

		// Compose the email body with the shared, branded template.
		$message = $this->build_mention_email_body( $to_name, $author_name, $post_title, $post_url, $post_id );

		// Queue for delivery after the response is sent so a slow SMTP call never
		// delays the request that triggered this notification.
		Deferred_Mailer::queue( $to_email, $subject, $message, self::build_headers() );

		return true;
	}

	/**
	 * Build the mention email body using the block-based composer.
	 *
	 * @param string $to_name     Recipient display name.
	 * @param string $author_name Author display name who mentioned the user.
	 * @param string $post_title  Post title.
	 * @param string $post_url    Post URL.
	 * @param int    $post_id     Post ID.
	 * @return string HTML email body.
	 */
	protected function build_mention_email_body(
		string $to_name,
		string $author_name,
		string $post_title,
		string $post_url,
		int $post_id
	): string {
		$excerpt = $this->get_post_excerpt( $post_id );

		$composer = new Email_Composer();

		$composer
			->set_preheader(
				sprintf(
					/* translators: %s: Author name */
					__( '%s mentioned you in a story', 'truecommunity' ),
					$author_name
				)
			)
			->add_heading(
				sprintf(
					/* translators: %s: Recipient name */
					esc_html__( 'Hi %s,', 'truecommunity' ),
					esc_html( $to_name )
				)
			)
			->add_paragraph(
				sprintf(
					/* translators: %s: Author name */
					esc_html__( '%s mentioned you in a story.', 'truecommunity' ),
					'<strong>' . esc_html( $author_name ) . '</strong>'
				)
			)
			->add_post_box(
				array(
					'title'   => $post_title,
					'excerpt' => $excerpt,
					'url'     => $post_url,
				)
			)
			->add_button( __( 'View Story', 'truecommunity' ), $post_url );

		return $composer->render();
	}

	/**
	 * Get a short plain-text excerpt from a post's content.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	protected function get_post_excerpt( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		$text = wp_strip_all_tags( (string) $post->post_content );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );

		return esc_html( wp_html_excerpt( $text, 200, '…' ) );
	}

	/**
	 * Build wp_mail headers, applying the sender identity from the Mail settings.
	 *
	 * @return string[]
	 */
	public static function build_headers(): array {
		$settings = Mail::get_settings();

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		$from_name  = isset( $settings['send_from_name'] ) ? trim( $settings['send_from_name'] ) : '';
		$from_email = isset( $settings['send_from_email'] ) ? trim( $settings['send_from_email'] ) : '';

		// Fall back to the site name and admin email when no sender is configured.
		if ( '' === $from_email ) {
			$from_email = get_option( 'admin_email' );
		}
		if ( '' === $from_name ) {
			$from_name = get_bloginfo( 'name' );
		}
		if ( '' !== $from_email ) {
			$headers[] = 'From: ' . $from_name . ' <' . $from_email . '>';
		}

		$reply_name  = isset( $settings['reply_to_name'] ) ? trim( $settings['reply_to_name'] ) : '';
		$reply_email = isset( $settings['reply_to_email'] ) ? trim( $settings['reply_to_email'] ) : '';
		if ( '' !== $reply_email ) {
			$headers[] = '' !== $reply_name
				? 'Reply-To: ' . $reply_name . ' <' . $reply_email . '>'
				: 'Reply-To: ' . $reply_email;
		}

		return $headers;
	}
}

