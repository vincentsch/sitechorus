<?php
/**
 * Tables of connected tools.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Api\Scope;
use WP_User;

/**
 * The tables of connected tools and personal access tokens and of
 * registered tools on the profile page and in Settings → Connected tools,
 * on the shared table component (rows become cards on phones), and the
 * permission checkboxes of the approval screens. Every helper escapes what
 * it prints.
 */
final class ConnectionsTable {

	/**
	 * A table of connections, each with a Disconnect button, or the empty
	 * state.
	 *
	 * @param list<array<string,mixed>> $connections Connections as the API describes them.
	 * @param bool                      $show_user   Whether to show whose connection it is.
	 * @param string                    $form        ID of the form the buttons submit, empty for the enclosing form.
	 * @param string                    $field       Name of the button field.
	 * @param string                    $command     Command that connects the command-line tool, shown in the empty state; empty for none.
	 */
	public static function render( array $connections, bool $show_user, string $form, string $field, string $command = '' ): void {
		if ( array() === $connections ) {
			echo '<div class="sc-empty"><h3>' . esc_html__( 'No tools are connected.', 'sitechorus' ) . '</h3>';

			if ( '' !== $command ) {
				/* translators: %s: The command, such as "sitechorus login https://example.com". */
				echo '<p>' . sprintf( esc_html__( 'Run %s in a terminal to connect the command-line tool.', 'sitechorus' ), '<code>' . esc_html( $command ) . '</code>' ) . '</p>';
			}

			echo '</div>';
			return;
		}

		$columns = array( array( 'label' => __( 'Tool', 'sitechorus' ) ) );

		if ( $show_user ) {
			$columns[] = array( 'label' => __( 'User', 'sitechorus' ) );
		}

		$columns[] = array( 'label' => __( 'Permissions', 'sitechorus' ) );
		$columns[] = array( 'label' => __( 'Created', 'sitechorus' ) );
		$columns[] = array( 'label' => __( 'Last used', 'sitechorus' ) );
		$columns[] = array( 'label' => __( 'Expires', 'sitechorus' ) );
		$columns[] = array(
			'label'  => __( 'Actions', 'sitechorus' ),
			'hidden' => true,
			'class'  => 'sc-actions',
		);

		Ui::table_start( $columns, $show_user ? __( 'Everyone\'s tools', 'sitechorus' ) : __( 'Your tools', 'sitechorus' ) );

		foreach ( $connections as $connection ) {
			$client = is_array( $connection['client'] ?? null ) ? $connection['client'] : null;
			$name   = (string) ( $connection['name'] ?? '' );
			$from   = is_array( $connection['last_used_from'] ?? null ) ? $connection['last_used_from'] : null;
			$scopes = is_array( $connection['scopes'] ?? null ) ? $connection['scopes'] : array();
			$used   = self::iso( $connection['last_used_at'] ?? null );

			echo '<tr>';
			Ui::cell_start( __( 'Tool', 'sitechorus' ) );
			echo '<strong>' . esc_html( $name ) . '</strong><br /><span class="sc-muted">' . esc_html( null === $client ? __( 'Personal access token', 'sitechorus' ) : (string) ( $client['name'] ?? '' ) ) . '</span></td>';

			if ( $show_user ) {
				$user = get_userdata( (int) ( $connection['user_id'] ?? 0 ) );
				Ui::cell( __( 'User', 'sitechorus' ), $user instanceof WP_User ? $user->display_name : __( 'Unknown user', 'sitechorus' ) );
			}

			Ui::cell( __( 'Permissions', 'sitechorus' ), implode( ', ', array_map( static fn ( mixed $scope ): string => Labels::scope_name( (string) $scope ), $scopes ) ) );
			Ui::cell( __( 'Created', 'sitechorus' ), Labels::time( self::iso( $connection['created_at'] ?? null ) ) );
			Ui::cell_start( __( 'Last used', 'sitechorus' ) );

			$title = null === $used ? '' : Labels::time( $used );

			if ( null !== $from && '' !== (string) ( $from['ip'] ?? '' ) ) {
				/* translators: 1: Date and time, 2: IP address. */
				$title = sprintf( __( '%1$s from %2$s', 'sitechorus' ), $title, (string) $from['ip'] );
			}

			echo '<span class="sc-time"' . ( '' === $title ? '' : ' title="' . esc_attr( $title ) . '"' ) . '>' . esc_html( self::relative( $used ) ) . '</span></td>';
			Ui::cell( __( 'Expires', 'sitechorus' ), Labels::time( self::iso( $connection['expires_at'] ?? null ) ) );
			Ui::cell_start( '', 'sc-actions' );
			echo '<button type="submit" class="button"';

			if ( '' !== $form ) {
				echo ' form="' . esc_attr( $form ) . '"';
			}

			echo ' name="' . esc_attr( $field ) . '" value="' . esc_attr( (string) ( $connection['id'] ?? '' ) ) . '">' . esc_html__( 'Disconnect', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></button></td>';
			echo '</tr>';
		}//end foreach

		Ui::table_end();
	}

	/**
	 * The table of registered tools: name, return addresses, connections,
	 * and "Remove" (the built-in tools are labelled "Built in" instead).
	 *
	 * @param list<array<string,mixed>> $clients Clients as the API describes them.
	 * @param string                    $field   Name of the button field.
	 */
	public static function clients( array $clients, string $field ): void {
		Ui::table_start(
			array(
				array( 'label' => __( 'Tool', 'sitechorus' ) ),
				array( 'label' => __( 'Return addresses', 'sitechorus' ) ),
				array(
					'label' => __( 'Connections', 'sitechorus' ),
					'class' => 'sc-num',
				),
				array( 'label' => __( 'Registered', 'sitechorus' ) ),
				array(
					'label'  => __( 'Actions', 'sitechorus' ),
					'hidden' => true,
					'class'  => 'sc-actions',
				),
			),
			__( 'Registered tools', 'sitechorus' )
		);

		foreach ( $clients as $client ) {
			$name    = (string) ( $client['name'] ?? '' );
			$builtin = true === ( $client['builtin'] ?? false );
			$uris    = is_array( $client['redirect_uris'] ?? null ) ? array_map( 'strval', $client['redirect_uris'] ) : array();

			echo '<tr>';
			Ui::cell_start( __( 'Tool', 'sitechorus' ) );
			echo '<strong>' . esc_html( $name ) . '</strong><br /><code>' . esc_html( (string) ( $client['id'] ?? '' ) ) . '</code></td>';
			Ui::cell_start( __( 'Return addresses', 'sitechorus' ) );

			if ( array() === $uris ) {
				echo '<span class="sc-muted">' . esc_html__( 'None', 'sitechorus' ) . '</span>';
			}

			foreach ( $uris as $index => $uri ) {
				echo ( 0 === $index ? '' : '<br />' ) . '<code>' . esc_html( $uri ) . '</code>';
			}

			echo '</td>';
			Ui::cell( __( 'Connections', 'sitechorus' ), number_format_i18n( (int) ( $client['connections'] ?? 0 ) ), 'sc-num' );
			Ui::cell_start( __( 'Registered', 'sitechorus' ) );

			if ( $builtin ) {
				Ui::chip( 'idle', __( 'Built in', 'sitechorus' ) );
			} else {
				echo esc_html( Labels::time( self::iso( $client['created_at'] ?? null ) ) );
			}

			echo '</td>';
			Ui::cell_start( '', 'sc-actions' );

			if ( ! $builtin ) {
				echo '<button type="submit" class="button" name="' . esc_attr( $field ) . '" value="' . esc_attr( (string) ( $client['id'] ?? '' ) ) . '">' . esc_html__( 'Remove', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></button>';
			}

			echo '</td></tr>';
		}//end foreach

		Ui::table_end();
	}

	/**
	 * Permission checkboxes. Permissions the person may not grant are shown
	 * unchecked and disabled.
	 *
	 * @param string[] $offered   Scopes to show.
	 * @phpstan-param list<string> $offered
	 * @param string[] $grantable Scopes the person may grant.
	 * @phpstan-param list<string> $grantable
	 * @param string   $form      ID of the form the checkboxes belong to, empty for the enclosing form.
	 * @param string[] $checked   Scopes to check, null for every grantable one.
	 * @phpstan-param list<string>|null $checked
	 * @param string   $error     The refusal's sentence for the permissions; empty for none.
	 */
	public static function scope_choices( array $offered, array $grantable, string $form = '', ?array $checked = null, string $error = '' ): void {
		echo '<fieldset class="sitechorus-scopes"><legend class="screen-reader-text">' . esc_html__( 'Permissions', 'sitechorus' ) . '</legend>';

		foreach ( Scope::names() as $scope ) {
			if ( ! in_array( $scope, $offered, true ) ) {
				continue;
			}

			$allowed = in_array( $scope, $grantable, true );

			echo '<label class="sitechorus-scope"><input type="checkbox" name="sitechorus_scopes[]" value="' . esc_attr( $scope ) . '"';

			if ( '' !== $form ) {
				echo ' form="' . esc_attr( $form ) . '"';
			}

			if ( ! $allowed ) {
				echo ' disabled="disabled"';
			} elseif ( null === $checked || in_array( $scope, $checked, true ) ) {
				echo ' checked="checked"';
			}

			if ( '' !== $error ) {
				echo ' aria-invalid="true" aria-describedby="sitechorus-scopes-error"';
			}

			echo ' /> <strong>' . esc_html( Labels::scope_name( $scope ) ) . '</strong>: ' . esc_html( Labels::scope( $scope ) );

			if ( ! $allowed ) {
				echo ' <span class="sitechorus-muted">' . esc_html__( '(your account cannot do this)', 'sitechorus' ) . '</span>';
			}

			echo '</label><br />';
		}//end foreach

		echo '</fieldset>';

		if ( '' !== $error ) {
			echo '<p class="sc-error" id="sitechorus-scopes-error">' . esc_html( $error ) . '</p>';
		}
	}

	/**
	 * A time relative to now: "3 hours ago", "Never".
	 *
	 * @param string|null $iso ISO 8601 time, null for never.
	 * @return string
	 */
	private static function relative( ?string $iso ): string {
		$timestamp = null === $iso ? false : strtotime( $iso );

		if ( false === $timestamp ) {
			return __( 'Never', 'sitechorus' );
		}

		/* translators: %s: Time span, such as "3 hours". */
		return sprintf( __( '%s ago', 'sitechorus' ), human_time_diff( $timestamp ) );
	}

	/**
	 * An ISO time from API data, null when missing.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function iso( mixed $value ): ?string {
		return is_string( $value ) ? $value : null;
	}
}
