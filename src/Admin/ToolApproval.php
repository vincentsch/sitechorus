<?php
/**
 * The card a person approves a tool on.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

/**
 * The one card both approval screens use (`ux.md` 5.15 and 5.16): the
 * device approval for command-line tools (`ConnectScreen`) and the consent
 * screen for tools that come through the browser (`AuthorizeScreen`). Same
 * heading, the same facts (the tool, where it connects from, "Command
 * line" or "Browser", and what else is known), the permissions as "Read",
 * "Write", "Translate" and "Manage" with their one-line explanations, ticked
 * exactly as the tool asked, and "Allow" and "Deny". Escapes at output.
 */
final class ToolApproval {

	public const FROM_COMMAND_LINE = 'command_line';
	public const FROM_BROWSER      = 'browser';

	/**
	 * Open the card. The page's title names the screen, so only the
	 * request to decide on has a heading of its own.
	 *
	 * @param string $title Heading of the card; empty for none.
	 * @param string $sub   Sentence under the heading, or the card's first sentence; empty for none.
	 */
	public static function card_start( string $title = '', string $sub = '' ): void {
		if ( '' === $title ) {
			echo '<section class="sc-card sc-card--pad sc-stack">';
			echo '' === $sub ? '' : '<p>' . esc_html( $sub ) . '</p>';
			return;
		}

		echo '<section class="sc-card sc-card--pad sc-stack" aria-labelledby="sitechorus-connect-title">';
		echo '<div><h2 id="sitechorus-connect-title">' . esc_html( $title ) . '</h2>';

		if ( '' !== $sub ) {
			echo '<p class="sc-sub">' . esc_html( $sub ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Close the card.
	 */
	public static function card_end(): void {
		echo '</section>';
	}

	/**
	 * The heading of a request to decide on, the same on both screens.
	 *
	 * @param string $sub The sentence under it.
	 */
	public static function request_start( string $sub ): void {
		self::card_start( __( 'A tool asked to use SiteChorus as you', 'sitechorus' ), $sub );
	}

	/**
	 * Where a tool connects from, in words: "Command line" or "Browser".
	 *
	 * @param string $from `command_line` or `browser`.
	 * @return string
	 */
	public static function from_label( string $from ): string {
		return self::FROM_BROWSER === $from ? __( 'Browser', 'sitechorus' ) : __( 'Command line', 'sitechorus' );
	}

	/**
	 * The facts of a request in one line: "Tool: SiteChorus CLI 0.3.1 ·
	 * From: Command line · …". The extra facts are markup the caller
	 * escaped; only `<b>` is kept.
	 *
	 * @param string   $tool  Name, and version where known, of the tool.
	 * @param string   $from  `command_line` or `browser`.
	 * @param string[] $extra More facts, each a short sentence with `<b>` around its value.
	 * @phpstan-param list<string> $extra
	 */
	public static function facts( string $tool, string $from, array $extra = array() ): void {
		$allowed = array( 'b' => array( 'class' => array() ) );

		echo '<p class="sc-facts-inline" aria-label="' . esc_attr__( 'About this request', 'sitechorus' ) . '">';
		/* translators: %s: Name and version of the tool, such as "SiteChorus CLI 0.3.1". */
		echo '<span>' . wp_kses( sprintf( __( 'Tool: %s', 'sitechorus' ), '<b>' . esc_html( $tool ) . '</b>' ), $allowed ) . '</span>';
		/* translators: %s: Where the tool connects from, "Command line" or "Browser". */
		echo '<span data-sitechorus-tool-from="' . esc_attr( $from ) . '">' . wp_kses( sprintf( __( 'From: %s', 'sitechorus' ), '<b>' . esc_html( self::from_label( $from ) ) . '</b>' ), $allowed ) . '</span>';

		foreach ( $extra as $fact ) {
			echo '<span>' . wp_kses( $fact, $allowed ) . '</span>';
		}

		echo '</p>';
	}

	/**
	 * The permissions to allow: exactly the scopes the tool asked for, each
	 * ticked when the person may grant it, with the help line.
	 *
	 * @param string[] $requested Scopes the tool asked for.
	 * @phpstan-param list<string> $requested
	 * @param string[] $grantable Scopes the person may grant.
	 * @phpstan-param list<string> $grantable
	 * @param string   $error     Why the last choice was refused; empty for none.
	 */
	public static function scopes( array $requested, array $grantable, string $error = '' ): void {
		echo '<fieldset class="sc-connect-scopes"><legend class="sc-label">' . esc_html__( 'What it may do', 'sitechorus' ) . '</legend>';
		ConnectionsTable::scope_choices( $requested, $grantable, '', null, $error );
		echo '<p class="sc-help">' . esc_html__( 'The tool can never do more than your own account can. Untick what it does not need.', 'sitechorus' ) . '</p></fieldset>';
	}

	/**
	 * "Allow" and "Deny".
	 *
	 * @param bool $can_allow Whether to offer "Allow".
	 */
	public static function buttons( bool $can_allow = true ): void {
		echo '<div class="sc-row">';

		if ( $can_allow ) {
			echo '<button type="submit" class="button button-primary button-large" name="sitechorus_decision" value="approve">' . esc_html__( 'Allow', 'sitechorus' ) . '</button>';
		}

		echo '<button type="submit" class="button button-large" name="sitechorus_decision" value="deny">' . esc_html__( 'Deny', 'sitechorus' ) . '</button>';
		echo '</div>';
	}
}
