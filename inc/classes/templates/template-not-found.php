<?php
/**
 * Template Not Found Error Template
 *
 * @package Compro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

status_header( 404 );
get_header();
?>
<div class="error-container">
	<h1><?php esc_html_e( 'Template not found', 'truecommunity' ); ?></h1>
</div>
<?php
get_footer();
exit;

