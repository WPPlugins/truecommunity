<?php
/**
 * Notification email dispatcher.
 *
 * Bridges the in-app notification system (Notifications::add) to branded email
 * delivery. Every notification created through Notifications::add is passed to
 * maybe_send(); only the notification types that are considered "email-worthy"
 * (direct, actionable, low-frequency events) are turned into an email, and only
 * when their per-type toggle on the Mail settings page is enabled.
 *
 * High-frequency, low-signal notifications (like, reaction, poll_vote, a member
 * joining, or a new story in a followed entity) are intentionally excluded — they
 * would flood inboxes and are not listed here.
 *
 * The email content is built generically from the notification's own title
 * template and token map ({{actor}}, {{item}}, {{entity}}, ...), so a single
 * code path renders every supported type.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Classes\Email;
use Compro\Classes\Email_Composer;
use Compro\Classes\Settings\Mail;
use Compro\Classes\Settings\Configuration;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Notification_Email.
 */
class Notification_Email {

	/**
	 * Notification type => Mail settings toggle key.
	 *
	 * Only the types listed here ever produce an email. Invite types
	 * (group_invite, course_invite) and mentions are handled by
	 * their own dedicated senders and are gated by their own toggles, so they
	 * are deliberately absent from this map to avoid duplicate emails.
	 *
	 * @var array<string, string>
	 */
	const TYPE_TOGGLE_MAP = array(
		// Mentions (in a post/story or in a comment).
		'mention'              => 'mention_mail',

		// Comments on your content.
		'comment'              => 'comment_mail',
		'comment_reply'        => 'comment_reply_mail',

		// Group membership lifecycle.
		'group_join_request'   => 'group_request_mail',
		'group_join_accepted'  => 'group_accepted_mail',
		'group_role_change'    => 'group_role_mail',

		// Course membership lifecycle.
		'course_join_request'  => 'course_request_mail',
		'course_join_accepted' => 'course_accepted_mail',
		'course_role_change'   => 'course_role_mail',
		'course_enrolled'      => 'course_enrolled_mail',
	);

	/**
	 * Entity type => CTA button label.
	 *
	 * @var array<string, string>
	 */
	private static function button_labels(): array {
		return array(
			'post'    => __( 'View Post', 'truecommunity' ),
			'story'   => __( 'View Post', 'truecommunity' ),
			'comment' => __( 'View Comment', 'truecommunity' ),
			'group'   => __( 'View Group', 'truecommunity' ),
			'course'  => __( 'View Course', 'truecommunity' ),
		);
	}

	/**
	 * Token keys, in priority order, used to resolve the primary CTA URL.
	 *
	 * @var string[]
	 */
	const URL_TOKEN_PRIORITY = array( 'entity', 'item', 'post', 'target', 'group', 'course', 'actor' );

	/**
	 * Maybe send an email for a freshly created notification.
	 *
	 * Called from Notifications::add() with the original (pre-encoded) data array.
	 *
	 * @param array $data Notification data (recipient_user_id, actor_user_id, type,
	 *                    title, entity_type, entity_id, meta_data[]).
	 * @return void
	 */
	public static function maybe_send( array $data ): void {
		$type = isset( $data['type'] ) ? (string) $data['type'] : '';

		// Only known, email-worthy types continue.
		if ( '' === $type || ! isset( self::TYPE_TOGGLE_MAP[ $type ] ) ) {
			return;
		}

		// Respect the per-type toggle on the Mail settings page.
		if ( ! Mail::is_enabled( self::TYPE_TOGGLE_MAP[ $type ] ) ) {
			return;
		}

		$recipient_id = isset( $data['recipient_user_id'] ) ? absint( $data['recipient_user_id'] ) : 0;
		$actor_id     = isset( $data['actor_user_id'] ) ? absint( $data['actor_user_id'] ) : 0;

		if ( $recipient_id <= 0 || $recipient_id === $actor_id ) {
			return;
		}

		$recipient = get_userdata( $recipient_id );
		if ( ! $recipient || empty( $recipient->user_email ) ) {
			return;
		}

		$template = isset( $data['title'] ) ? (string) $data['title'] : '';
		$tokens   = ( isset( $data['meta_data'] ) && is_array( $data['meta_data'] ) ) ? $data['meta_data'] : array();

		if ( '' === $template ) {
			return;
		}

		$subject   = self::render_plain( $template, $tokens );
		$body_html = Notifications::render_title( $template, $tokens );
		$cta_url   = self::resolve_url( $tokens );
		$cta_label = self::button_label( isset( $data['entity_type'] ) ? (string) $data['entity_type'] : '' );

		$message = self::build_body( $recipient->display_name, $subject, $body_html, $cta_url, $cta_label );

		// Queue for delivery after the response is sent so a slow SMTP call never
		// delays the request that triggered this notification.
		Deferred_Mailer::queue( $recipient->user_email, $subject, $message, Email::build_headers() );
	}

	/**
	 * Render a title template to plain text, replacing {{token}} with the token label.
	 *
	 * Used for the email subject line.
	 *
	 * @param string $template Title template with {{token}} placeholders.
	 * @param array  $tokens   Token map: [ key => [ 'label' => ..., 'url' => ... ] ].
	 * @return string Plain-text string.
	 */
	private static function render_plain( string $template, array $tokens ): string {
		$text = preg_replace_callback(
			'/\{\{(\w+)\}\}/',
			static function ( $matches ) use ( $tokens ) {
				$key = $matches[1];
				if ( isset( $tokens[ $key ]['label'] ) ) {
					return (string) $tokens[ $key ]['label'];
				}
				return $matches[0];
			},
			$template
		);

		return trim( wp_strip_all_tags( $text ) );
	}

	/**
	 * Resolve the primary CTA URL from the notification tokens.
	 *
	 * @param array $tokens Token map.
	 * @return string URL (falls back to the community home page).
	 */
	private static function resolve_url( array $tokens ): string {
		foreach ( self::URL_TOKEN_PRIORITY as $key ) {
			if ( ! empty( $tokens[ $key ]['url'] ) ) {
				return (string) $tokens[ $key ]['url'];
			}
		}

		return home_url( Configuration::get_community_slug() );
	}

	/**
	 * Pick a CTA button label for the given entity type.
	 *
	 * @param string $entity_type Notification entity type.
	 * @return string
	 */
	private static function button_label( string $entity_type ): string {
		$labels = self::button_labels();
		return $labels[ $entity_type ] ?? __( 'View', 'truecommunity' );
	}

	/**
	 * Build the branded HTML email body.
	 *
	 * @param string $to_name   Recipient display name.
	 * @param string $preheader Plain-text summary (inbox preview + accessible intro).
	 * @param string $body_html Rendered title HTML (contains anchor links).
	 * @param string $cta_url   Primary call-to-action URL.
	 * @param string $cta_label Call-to-action button label.
	 * @return string
	 */
	private static function build_body(
		string $to_name,
		string $preheader,
		string $body_html,
		string $cta_url,
		string $cta_label
	): string {
		$composer = new Email_Composer();

		$composer
			->set_preheader( $preheader )
			->add_heading(
				sprintf(
					/* translators: %s: Recipient name */
					esc_html__( 'Hi %s,', 'truecommunity' ),
					esc_html( $to_name )
				)
			)
			->add_paragraph( $body_html );

		if ( '' !== $cta_url ) {
			$composer->add_button( $cta_label, $cta_url );
		}

		return $composer->render();
	}
}
