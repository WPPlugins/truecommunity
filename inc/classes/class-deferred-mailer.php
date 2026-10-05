<?php
/**
 * Deferred mailer.
 *
 * Sends notification emails *after* the HTTP response has been delivered to the
 * client, so a slow SMTP transaction never delays the API/page response.
 *
 * This mirrors the approach WooCommerce uses in WC_Background_Emailer: instead
 * of calling wp_mail() inline during the request, callers push the email onto an
 * in-memory queue. A single 'shutdown' hook then flushes the response to the
 * browser (via fastcgi_finish_request(), falling back to a manual flush) and
 * only afterwards runs wp_mail() for each queued message while PHP keeps
 * executing in the background.
 *
 * @package Compro
 */

namespace Compro\Classes;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Deferred_Mailer.
 */
class Deferred_Mailer {

	/**
	 * Pending email jobs collected during the current request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static $queue = array();

	/**
	 * Whether the shutdown dispatcher has been registered.
	 *
	 * @var bool
	 */
	private static $shutdown_registered = false;

	/**
	 * Queue an email for delivery after the response is sent.
	 *
	 * Accepts the same arguments as wp_mail(). The email is not sent during the
	 * current request; it is dispatched on 'shutdown' once the response has been
	 * flushed to the client.
	 *
	 * @param string|string[] $to          Recipient(s).
	 * @param string          $subject     Email subject.
	 * @param string          $message     Email body.
	 * @param string|string[] $headers     Optional. Additional headers.
	 * @param string|string[] $attachments Optional. Files to attach.
	 * @return void
	 */
	public static function queue( $to, string $subject, string $message, $headers = array(), $attachments = array() ): void {
		self::$queue[] = array(
			'to'          => $to,
			'subject'     => $subject,
			'message'     => $message,
			'headers'     => $headers,
			'attachments' => $attachments,
		);

		if ( ! self::$shutdown_registered ) {
			// Priority 100 so this runs after other shutdown work has completed.
			add_action( 'shutdown', array( __CLASS__, 'dispatch' ), 100 );
			self::$shutdown_registered = true;
		}
	}

	/**
	 * Flush the response to the client, then send every queued email.
	 *
	 * @internal Hooked to 'shutdown'.
	 * @return void
	 */
	public static function dispatch(): void {
		if ( empty( self::$queue ) ) {
			return;
		}

		self::close_http_connection();

		$jobs        = self::$queue;
		self::$queue = array();

		foreach ( $jobs as $mail ) {
			try {
				wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'], $mail['attachments'] );
			} catch ( \Throwable $e ) {
				// Never let a single failed email abort the rest of the queue.
				unset( $e );
			}
		}
	}

	/**
	 * Finish replying to the client, but keep the PHP process running so the
	 * queued emails can be sent in the background.
	 *
	 * @see https://core.trac.wordpress.org/ticket/41358
	 * @return void
	 */
	private static function close_http_connection(): void {
		// Only one PHP process can access a session at a time; release it so the
		// next request for this visitor isn't kept waiting.
		if ( \function_exists( 'session_id' ) && session_id() ) {
			session_write_close();
		}

		// fastcgi_finish_request() is the cleanest way to send the response and
		// keep the script running, but it isn't available on every server.
		if ( \is_callable( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
			return;
		}

		// Fallback: send a close header and flush all output buffers.
		if ( ! headers_sent() ) {
			header( 'Connection: close' );
		}

		while ( ob_get_level() > 0 && ob_end_flush() ) {
			continue;
		}

		flush();
	}
}
