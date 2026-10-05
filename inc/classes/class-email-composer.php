<?php
/**
 * Email composer.
 *
 * A small, block-based HTML email builder. Callers stack content blocks
 * (heading, paragraph, button, post box) and call render() to get a complete,
 * inline-styled HTML document wrapped in the community branding (logo, accent
 * colour and footer pulled from the Mail settings page). This mirrors the
 * structure FluentCommunity uses for its notification emails, but ships a
 * distinct visual design: a coloured header band over a soft rounded card.
 *
 * @package Compro
 */

namespace Compro\Classes;

use Compro\Classes\Settings\Mail;
use Compro\Classes\Settings\Configuration;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Email_Composer.
 */
class Email_Composer {

	/**
	 * Content blocks stacked by the caller.
	 *
	 * @var array<int, array{type: string, content: string, options: array}>
	 */
	private $blocks = array();

	/**
	 * Optional hidden preheader text (inbox preview line).
	 *
	 * @var string
	 */
	private $preheader = '';

	/**
	 * Resolved Mail settings.
	 *
	 * @var array<string, string>
	 */
	private $settings;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = Mail::get_settings();
	}

	/**
	 * Set the hidden preheader (inbox preview) text.
	 *
	 * @param string $text Preheader text.
	 * @return self
	 */
	public function set_preheader( string $text ): self {
		$this->preheader = $text;
		return $this;
	}

	/**
	 * Add a heading block.
	 *
	 * @param string $content Heading text (already escaped/safe).
	 * @return self
	 */
	public function add_heading( string $content ): self {
		$this->blocks[] = array(
			'type'    => 'heading',
			'content' => $content,
			'options' => array(),
		);
		return $this;
	}

	/**
	 * Add a paragraph block.
	 *
	 * @param string $content Paragraph HTML (already escaped/safe).
	 * @return self
	 */
	public function add_paragraph( string $content ): self {
		$this->blocks[] = array(
			'type'    => 'paragraph',
			'content' => $content,
			'options' => array(),
		);
		return $this;
	}

	/**
	 * Add a call-to-action button block.
	 *
	 * @param string $label Button label.
	 * @param string $url   Destination URL.
	 * @return self
	 */
	public function add_button( string $label, string $url ): self {
		$this->blocks[] = array(
			'type'    => 'button',
			'content' => $label,
			'options' => array( 'url' => $url ),
		);
		return $this;
	}

	/**
	 * Add a post preview box (accent-bordered card with title and excerpt).
	 *
	 * @param array $options {
	 *     Post box options.
	 *
	 *     @type string $title   Post title.
	 *     @type string $excerpt Short excerpt HTML.
	 *     @type string $url     Post URL.
	 * }
	 * @return self
	 */
	public function add_post_box( array $options ): self {
		$this->blocks[] = array(
			'type'    => 'post_box',
			'content' => '',
			'options' => $options,
		);
		return $this;
	}

	/**
	 * Render a single block to inline-styled HTML.
	 *
	 * @param array  $block  Block definition.
	 * @param string $accent Accent colour.
	 * @return string
	 */
	private function render_block( array $block, string $accent ): string {
		switch ( $block['type'] ) {
			case 'heading':
				return '<h1 style="margin:0 0 14px; font-size:22px; line-height:1.3; font-weight:700; color:#111827;">'
					. $block['content'] . '</h1>';

			case 'paragraph':
				return '<p style="margin:0 0 16px; font-size:16px; line-height:1.6; color:#374151;">'
					. $block['content'] . '</p>';

			case 'button':
				$url = isset( $block['options']['url'] ) ? esc_url( $block['options']['url'] ) : '#';
				return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin:8px 0 20px;">'
					. '<tr><td style="border-radius:999px; background:' . esc_attr( $accent ) . ';">'
					. '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" '
					. 'style="display:inline-block; padding:13px 30px; font-size:15px; font-weight:600; color:#ffffff; '
					. 'text-decoration:none; border-radius:999px;">' . esc_html( $block['content'] ) . '</a>'
					. '</td></tr></table>';

			case 'post_box':
				$title   = isset( $block['options']['title'] ) ? esc_html( $block['options']['title'] ) : '';
				$excerpt = isset( $block['options']['excerpt'] ) ? wp_kses_post( $block['options']['excerpt'] ) : '';
				$url     = isset( $block['options']['url'] ) ? esc_url( $block['options']['url'] ) : '';

				$inner = '';
				if ( '' !== $title ) {
					$title_html = '<h2 style="margin:0 0 8px; font-size:18px; line-height:1.3; color:#111827;">' . $title . '</h2>';
					$inner     .= '' !== $url
						? '<a href="' . $url . '" style="text-decoration:none;">' . $title_html . '</a>'
						: $title_html;
				}
				if ( '' !== $excerpt ) {
					$inner .= '<div style="font-size:15px; line-height:1.6; color:#4b5563;">' . $excerpt . '</div>';
				}

				return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" '
					. 'style="margin:4px 0 20px; background:#f9fafb; border-radius:8px;">'
					. '<tr><td style="padding:16px 18px;">' . $inner . '</td></tr></table>';

			default:
				return (string) $block['content'];
		}
	}

	/**
	 * Compile the footer HTML from the settings footer text.
	 *
	 * @return string
	 */
	private function render_footer(): string {
		$footer = isset( $this->settings['footer_text'] ) ? $this->settings['footer_text'] : '';
		if ( '' === trim( wp_strip_all_tags( $footer ) ) ) {
			return '';
		}

		$community_name = Configuration::get_community_name();
		$community_url  = home_url( Configuration::get_community_slug() );
		$site_url       = home_url();

		// {{community_name}} links to the community home page; {{site_url}} is the site root.
		$name_link = '<a href="' . esc_url( $community_url ) . '" style="color:#6b7280; text-decoration:underline;">' . esc_html( $community_name ) . '</a>';

		$replacements = array(
			'{{community_name}}' => $name_link,
			'{{site_name}}'      => $name_link, // Backward-compatible alias.
			'{{site_url}}'       => esc_url( $site_url ),
		);

		$footer = strtr( $footer, $replacements );

		return '<p style="margin:0; font-size:13px; line-height:1.6; color:#9ca3af; text-align:center;">' . $footer . '</p>';
	}

	/**
	 * Render the header band (logo or site name over the accent colour).
	 *
	 * @param string $accent Accent colour.
	 * @return string
	 */
	private function render_header( string $accent ): string {
		$logo           = isset( $this->settings['logo'] ) ? $this->settings['logo'] : '';
		$community_name = Configuration::get_community_name();

		$name_span = '<span style="font-size:20px; font-weight:700; color:#ffffff; letter-spacing:0.2px; vertical-align:middle;">'
			. esc_html( $community_name ) . '</span>';

		// Show the logo and the community name side by side (logo | name), centered.
		if ( '' !== $logo ) {
			$inner = '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin:0 auto;">'
				. '<tr>'
				. '<td style="padding-right:12px; vertical-align:middle;">'
				. '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $community_name ) . '" '
				. 'style="max-height:44px; max-width:180px; width:auto; display:block; vertical-align:middle;" />'
				. '</td>'
				. '<td style="vertical-align:middle;">' . $name_span . '</td>'
				. '</tr></table>';
		} else {
			$inner = $name_span;
		}

		return '<tr><td style="background:' . esc_attr( $accent ) . '; padding:24px 28px; text-align:center; '
			. 'border-radius:14px 14px 0 0;">' . $inner . '</td></tr>';
	}

	/**
	 * Render the complete HTML email document.
	 *
	 * @return string
	 */
	public function render(): string {
		$accent    = isset( $this->settings['accent_color'] ) ? $this->settings['accent_color'] : '#6d28d9';
		$site_name = get_bloginfo( 'name' );

		$body = '';
		foreach ( $this->blocks as $block ) {
			$body .= $this->render_block( $block, $accent );
		}

		$footer = $this->render_footer();

		$preheader = '';
		if ( '' !== $this->preheader ) {
			$preheader = '<span style="display:none!important; visibility:hidden; opacity:0; color:transparent; height:0; width:0; overflow:hidden;">'
				. esc_html( $this->preheader ) . '</span>';
		}

		$allowed_html = $this->get_allowed_html();

		ob_start();
		?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
	<title><?php echo esc_html( $site_name ); ?></title>
</head>
<body style="margin:0; padding:0; background-color:#eef0f4; -webkit-font-smoothing:antialiased; font-family:'Segoe UI', Helvetica, Arial, sans-serif;">
<?php echo wp_kses( $preheader, $allowed_html ); ?>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color:#eef0f4;">
	<tr>
		<td align="center" style="padding:32px 12px;">
			<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="600"
			       style="max-width:600px; width:100%; background:#ffffff; border-radius:14px; overflow:hidden; box-shadow:0 6px 24px rgba(17,24,39,0.06);">
				<?php echo wp_kses( $this->render_header( $accent ), $allowed_html ); ?>
				<tr>
					<td style="padding:32px 34px 12px;">
						<?php echo wp_kses( $body, $allowed_html ); ?>
					</td>
				</tr>
			</table>
			<?php if ( '' !== $footer ) : ?>
			<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="600" style="max-width:600px; width:100%;">
				<tr>
					<td style="padding:22px 28px;">
						<?php echo wp_kses( $footer, $allowed_html ); ?>
					</td>
				</tr>
			</table>
			<?php endif; ?>
		</td>
	</tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Tags and attributes allowed in the rendered email markup.
	 *
	 * @return array Allowed HTML for wp_kses().
	 */
	private function get_allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$table   = array(
			'role'        => true,
			'border'      => true,
			'cellpadding' => true,
			'cellspacing' => true,
			'width'       => true,
			'align'       => true,
			'style'       => true,
		);

		$allowed['table'] = array_merge( isset( $allowed['table'] ) ? $allowed['table'] : array(), $table );
		$allowed['td']    = array_merge( isset( $allowed['td'] ) ? $allowed['td'] : array(), $table );
		$allowed['tr']    = array_merge( isset( $allowed['tr'] ) ? $allowed['tr'] : array(), array( 'style' => true ) );
		$allowed['a']     = array_merge( isset( $allowed['a'] ) ? $allowed['a'] : array(), array( 'target' => true, 'rel' => true, 'style' => true ) );

		return $allowed;
	}
}
