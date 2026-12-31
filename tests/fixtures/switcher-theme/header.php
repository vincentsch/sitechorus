<?php
/**
 * Harbor Notes: the header of a fictional theme that prints the language
 * switcher from PHP (test fixture).
 *
 * @package SiteChorus\Tests
 */

defined( 'ABSPATH' ) || exit;
?>
<header class="harbor-notes-header">
	<p class="harbor-notes-title"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
	<?php
	if ( function_exists( 'sitechorus_switcher' ) ) {
		echo sitechorus_switcher( array( 'layout' => 'dropdown' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SiteChorus escapes the switcher's markup.
	}
	?>
</header>
