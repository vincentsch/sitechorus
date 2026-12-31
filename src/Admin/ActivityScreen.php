<?php
/**
 * The Activity screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Api\ActivityController;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;

/**
 * SiteChorus → Activity (`ux.md` 5.13): who or what changed what, newest
 * first, in the sentence each service stored, led by who did it. Chips
 * filter by kind; "By", "Language" and "More filters" (dates and an exact
 * post or term) narrow the list; "Older" pages back. Server-rendered and
 * read-only: every filter is a link or a GET form, so it works without
 * JavaScript and can be bookmarked. People who manage only.
 *
 * @phpstan-import-type Entry from ActivityLog
 */
final class ActivityScreen {

	/**
	 * Entries per page.
	 */
	public const PAGE_SIZE = 50;

	/**
	 * Detail keys never shown, should a service ever store one.
	 */
	private const HIDDEN_DETAILS = '/token|secret|password|api_key/i';

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the activity of SiteChorus.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$actor    = Actor::current();
		$log      = new ActivityLog();
		$registry = new EditionRegistry();
		$view     = self::view( $registry );
		$problem  = null;

		try {
			$filters = ActivityController::filters( $view['filters'] );
		} catch ( ServiceError $error ) {
			$problem = $error;
			$filters = array();
		}

		$page = $log->page( $actor, self::PAGE_SIZE, $view['older'], $filters );

		Ui::page_start(
			__( 'Activity', 'sitechorus' ),
			array( 'intro' => __( 'Everything SiteChorus changed or was told to change, newest first.', 'sitechorus' ) )
		);

		self::render_chips( $view );
		self::render_filters( $log, $actor, $registry, $view, $problem );

		$filtered = array() !== array_filter( $view['args'] );

		echo '<section class="sc-card sc-activity" aria-labelledby="sitechorus-activity-list-title"><h2 id="sitechorus-activity-list-title" class="screen-reader-text">' . esc_html__( 'Entries', 'sitechorus' ) . '</h2>';

		if ( array() === $page['entries'] ) {
			if ( $filtered || $view['older'] > 0 ) {
				Ui::empty_state( __( 'Nothing matches these filters', 'sitechorus' ), __( 'Change the filters, or show every entry.', 'sitechorus' ), Screens::url( Screens::ACTIVITY ), __( 'Show all', 'sitechorus' ) );
			} else {
				Ui::empty_state( __( 'Nothing yet', 'sitechorus' ), __( 'Changes to languages and translations show up here.', 'sitechorus' ) );
			}
		} else {
			echo '<ul class="sc-list sc-activity-list">';

			foreach ( $page['entries'] as $entry ) {
				self::render_entry( $entry, $registry );
			}

			echo '</ul>';
		}

		echo '</section>';

		self::render_pages( $view, $page['next'] );

		$query = array_filter(
			array(
				'kind'    => $view['args']['kind'],
				'edition' => $view['args']['edition'],
			)
		);

		Ui::page_end( array(), array( 'GET /sitechorus/v1/activity' . ( array() === $query ? '' : '?' . http_build_query( $query ) ) ) );
	}

	/**
	 * What the address asks for: the screen's own arguments, the log's
	 * filters as text and the page position.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @return array{args:array{kind:string,by:string,edition:string,from:string,to:string,object_kind:string,object_id:string},filters:array<string,string>,older:int}
	 */
	private static function view( EditionRegistry $registry ): array {
		$kind        = Ui::query_arg( 'kind' );
		$by          = Ui::query_arg( 'by' );
		$edition     = Ui::query_arg( 'edition' );
		$from        = Ui::query_arg( 'from' );
		$to          = Ui::query_arg( 'to' );
		$object_kind = 'term' === Ui::query_arg( 'object_kind' ) ? 'term' : 'post';
		$object_id   = Ui::query_arg( 'object_id' );
		$user        = '';
		$connection  = '';

		if ( str_starts_with( $by, 'user:' ) ) {
			$user = substr( $by, 5 );
		} elseif ( str_starts_with( $by, 'tool:' ) ) {
			$connection = substr( $by, 5 );
		} else {
			$by = '';
		}

		$kind    = isset( ActivityLog::KINDS[ $kind ] ) ? $kind : '';
		$edition = $registry->has( $edition ) ? $edition : '';

		return array(
			'args'    => array(
				'kind'        => $kind,
				'by'          => $by,
				'edition'     => $edition,
				'from'        => $from,
				'to'          => $to,
				'object_kind' => '' === $object_id ? '' : $object_kind,
				'object_id'   => $object_id,
			),
			'filters' => array(
				'kind'       => $kind,
				'user'       => $user,
				'connection' => $connection,
				'edition'    => $edition,
				'object'     => '' === $object_id ? '' : $object_kind . ':' . $object_id,
				'after'      => self::day_start( $from ),
				'before'     => self::day_start( $to, 1 ),
			),
			'older'   => absint( Ui::query_arg( 'older' ) ),
		);
	}

	/**
	 * The start of a day in the site's time zone, as the rows show their
	 * times, so "From" and "To" mean the days people see; `$days` later
	 * for "To", so it includes its whole day. Other values are passed on
	 * as they are and refused there.
	 *
	 * @param string $date Date such as `2026-11-10`.
	 * @param int    $days Days after that date.
	 * @return string An ISO 8601 time with the site's offset, or the value as it was.
	 */
	private static function day_start( string $date, int $days = 0 ): string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return $date;
		}

		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );

		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			return $date;
		}

		return $day->modify( '+' . $days . ' days' )->format( 'Y-m-d\TH:i:sP' );
	}

	/**
	 * The kind chips: All, Languages, Translations, Runs, Settings, Tools.
	 *
	 * @param array{args:array<string,string>,filters:array<string,string>,older:int} $view View.
	 */
	private static function render_chips( array $view ): void {
		$filters = array(
			array(
				'label'   => __( 'All', 'sitechorus' ),
				'url'     => self::url( array( 'kind' => '' ) + $view['args'] ),
				'current' => '' === $view['args']['kind'],
			),
		);

		foreach ( array_keys( ActivityLog::KINDS ) as $kind ) {
			$filters[] = array(
				'label'   => Labels::activity_kind( $kind ),
				'url'     => self::url( array( 'kind' => $kind ) + $view['args'] ),
				'current' => $kind === $view['args']['kind'],
			);
		}

		Ui::chip_filters( __( 'Filter by kind', 'sitechorus' ), $filters );
	}

	/**
	 * The filter form: "By", "Language", and "More filters" with the dates
	 * and an exact post or term. A refused value is marked at its field.
	 *
	 * @param ActivityLog                                                             $log      Activity log.
	 * @param Actor                                                                   $actor    Who reads.
	 * @param EditionRegistry                                                         $registry Editions.
	 * @param array{args:array<string,string>,filters:array<string,string>,older:int} $view     View.
	 * @param ServiceError|null                                                       $problem  Refused filters.
	 */
	private static function render_filters( ActivityLog $log, Actor $actor, EditionRegistry $registry, array $view, ?ServiceError $problem ): void {
		$errors = array();

		foreach ( null === $problem ? array() : (array) ( $problem->details['errors'] ?? array() ) as $error ) {
			if ( is_array( $error ) ) {
				$errors[ (string) ( $error['field'] ?? '' ) ] = (string) ( $error['message'] ?? '' );
			}
		}

		$people = array( '' => __( 'Anyone', 'sitechorus' ) );
		$actors = $log->actors( $actor );

		foreach ( $actors['users'] as $user_id ) {
			$user = get_userdata( $user_id );

			if ( false !== $user ) {
				$people[ 'user:' . $user_id ] = $user->display_name;
			}
		}

		foreach ( $actors['connections'] as $tool ) {
			$name = Labels::activity_actor(
				array(
					'client'     => $tool['client'],
					'connection' => $tool['connection'],
				)
			);
			$user = $tool['user_id'] > 0 ? get_userdata( $tool['user_id'] ) : false;

			/* translators: 1: Tool name, such as "sitechorus CLI on lena-macbook", 2: Person's name. */
			$people[ 'tool:' . $tool['connection'] ] = false === $user ? $name : sprintf( __( '%1$s for %2$s', 'sitechorus' ), $name, $user->display_name );
		}

		$languages = array( '' => __( 'All languages', 'sitechorus' ) );

		foreach ( $registry->all() as $edition ) {
			$languages[ $edition->id ] = $edition->name;
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="sc-filters" role="search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::ACTIVITY ) . '" />';

		if ( '' !== $view['args']['kind'] ) {
			echo '<input type="hidden" name="kind" value="' . esc_attr( $view['args']['kind'] ) . '" />';
		}

		Ui::select( 'by', __( 'By', 'sitechorus' ), $people, $view['args']['by'], '', $errors['user'] ?? $errors['connection'] ?? '' );
		Ui::select( 'edition', __( 'Language', 'sitechorus' ), $languages, $view['args']['edition'] );

		$more = '' !== $view['args']['from'] || '' !== $view['args']['to'] || '' !== $view['args']['object_id'];

		Ui::disclosure_start( 'activity-more-filters', __( 'More filters', 'sitechorus' ), $more || array() !== $errors );
		echo '<div class="sc-filters">';
		Ui::field( 'from', __( 'From', 'sitechorus' ), $view['args']['from'], '', $errors['after'] ?? '', array(), 'date' );
		Ui::field( 'to', __( 'To', 'sitechorus' ), $view['args']['to'], '', $errors['before'] ?? '', array(), 'date' );
		Ui::select(
			'object_kind',
			__( 'Kind', 'sitechorus' ),
			array(
				'post' => __( 'Post or page', 'sitechorus' ),
				'term' => __( 'Category or tag', 'sitechorus' ),
			),
			'' === $view['args']['object_kind'] ? 'post' : $view['args']['object_kind']
		);
		Ui::field(
			'object_id',
			__( 'ID', 'sitechorus' ),
			$view['args']['object_id'],
			__( 'Only entries about this post, page, category or tag.', 'sitechorus' ),
			isset( $errors['object'] ) ? __( 'Use the number WordPress shows as the ID, such as 41.', 'sitechorus' ) : '',
			array(
				'inputmode' => 'numeric',
				'size'      => '8',
			)
		);
		echo '</div>';
		Ui::disclosure_end();

		echo '<div class="sc-field sc-filters-submit"><button type="submit" class="button">' . esc_html__( 'Filter', 'sitechorus' ) . '</button></div>';
		echo '</form>';
	}

	/**
	 * One entry: its sentence led by who did it, its kind, the time
	 * (relative, the full date in `title`) and a closed "Details"
	 * disclosure with IDs and values.
	 *
	 * @param array           $entry    Entry.
	 * @phpstan-param Entry   $entry
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_entry( array $entry, EditionRegistry $registry ): void {
		$time = (int) strtotime( $entry['created_at'] );
		$full = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );

		echo '<li class="sc-activity-entry"><div>';
		echo '<div class="sc-list-title">' . esc_html( Labels::activity_sentence( $entry ) );

		// A run's lines lead to the run on Jobs.
		if ( str_starts_with( $entry['action'], 'run_' ) && is_string( $entry['details']['job'] ?? null ) && '' !== $entry['details']['job'] ) {
			echo ' <a href="' . esc_url( Screens::url( Screens::JOBS, array( 'job' => $entry['details']['job'] ) ) ) . '" data-sitechorus-activity-run>' . esc_html__( 'Open the run', 'sitechorus' ) . '</a>';
		}

		echo '</div>';
		echo '<div class="sc-list-meta">';
		Ui::chip( 'idle', Labels::activity_kind( $entry['kind'] ) );

		$names = array();

		foreach ( array_filter( explode( ',', $entry['edition'] ) ) as $id ) {
			$names[] = $registry->has( $id ) ? $registry->get( $id )->name : $id;
		}

		if ( array() !== $names ) {
			echo ' <span>' . esc_html( Labels::language_list( $names ) ) . '</span>';
		}

		echo '</div>';

		echo '<details class="sc-more sc-activity-details"><summary>' . esc_html__( 'Details', 'sitechorus' ) . '</summary><div class="sc-more-body"><dl class="sc-details">';
		self::detail( __( 'Entry', 'sitechorus' ), $entry['id'] );
		self::detail( __( 'Recorded as', 'sitechorus' ), $entry['action'] );

		if ( null !== $entry['object'] ) {
			self::detail( __( 'About', 'sitechorus' ), $entry['object']['kind'] . ':' . $entry['object']['id'] );
		}

		if ( '' !== $entry['edition'] ) {
			self::detail( __( 'Languages', 'sitechorus' ), $entry['edition'] );
		}

		if ( '' !== $entry['group'] ) {
			self::detail( __( 'Translations of each other', 'sitechorus' ), $entry['group'] );
		}

		if ( $entry['user_id'] > 0 ) {
			self::detail( __( 'User ID', 'sitechorus' ), (string) $entry['user_id'] );
		}

		self::detail( __( 'Through', 'sitechorus' ), Labels::channel( $entry['channel'] ) );

		if ( '' !== $entry['client'] ) {
			self::detail( __( 'Tool', 'sitechorus' ), $entry['client'] );
		}

		if ( '' !== $entry['connection'] ) {
			self::detail( __( 'Connection', 'sitechorus' ), $entry['connection'] );
		}

		foreach ( $entry['details'] as $key => $value ) {
			if ( 1 === preg_match( self::HIDDEN_DETAILS, (string) $key ) ) {
				continue;
			}

			self::detail( (string) $key, self::value( $value ), true );
		}

		echo '</dl></div></details>';
		echo '</div>';
		/* translators: %s: Time span, such as "2 minutes". */
		echo '<time class="sc-time" datetime="' . esc_attr( $entry['created_at'] ) . '" title="' . esc_attr( (string) $full ) . '">' . esc_html( sprintf( __( '%s ago', 'sitechorus' ), human_time_diff( $time ) ) ) . '<span class="screen-reader-text"> (' . esc_html( (string) $full ) . ')</span></time>';
		echo '</li>';
	}

	/**
	 * One line of the details.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param bool   $code  Whether the label is a stored key, shown as code.
	 */
	private static function detail( string $label, string $value, bool $code = false ): void {
		echo '<dt>' . ( $code ? '<code>' . esc_html( $label ) . '</code>' : esc_html( $label ) ) . '</dt><dd><code>' . esc_html( $value ) . '</code></dd>';
	}

	/**
	 * A stored detail value as text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function value( mixed $value ): string {
		return match ( true ) {
			is_bool( $value )   => $value ? 'true' : 'false',
			null === $value     => 'null',
			is_scalar( $value ) => (string) $value,
			default             => (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		};
	}

	/**
	 * "Newest" and "Older".
	 *
	 * @param array{args:array<string,string>,filters:array<string,string>,older:int} $view View.
	 * @param int|null                                                                $next Position of the next page.
	 */
	private static function render_pages( array $view, ?int $next ): void {
		if ( 0 === $view['older'] && null === $next ) {
			return;
		}

		echo '<nav class="sc-actions-bar sc-pages" aria-label="' . esc_attr__( 'Pages', 'sitechorus' ) . '">';

		if ( $view['older'] > 0 ) {
			Ui::link( self::url( $view['args'] ), __( 'Newest', 'sitechorus' ) );
		}

		if ( null !== $next ) {
			Ui::link( self::url( $view['args'] + array( 'older' => (string) $next ) ), __( 'Older', 'sitechorus' ) );
		}

		echo '</nav>';
	}

	/**
	 * Address of the screen with the given arguments, empty ones left out.
	 *
	 * @param array<string,string> $args Arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return Screens::url( Screens::ACTIVITY, array_filter( $args, static fn ( string $value ): bool => '' !== $value ) );
	}
}
