<?php
/**
 * What a run tells the activity log when it finishes or pauses.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;

/**
 * One activity line per language of a finished run, instead of one line
 * per item: "UnSpar translated "Contact" into German. 310 words, 0
 * credits." or "UnSpar translated 21 items into German. 4,310 words, 3
 * credits. 1 item could not be translated." A run with a translation
 * source names the source as who did it (the entry's `details.subject` is
 * `source`, so the screen shows the sentence as it is); a run by hand
 * names the person ("Lena Hartmann copied 21 items into German as
 * drafts."); an automatic update says "updated … in German", and an
 * automatic translation names what it made as new pages and posts: "UnSpar
 * translated 3 new posts into English." or, when it made exactly one item,
 * "UnSpar translated the new post "Insulin pumps" into English."; the
 * terms it made are counted ("1 new post and 1 tag").
 *
 * Words are those of the items done. The cost is shown for sources that
 * price in money (credits); a source whose unit is words (WordPress AI)
 * reports no price, so its line has the words only. Items that carry
 * their own spending add it up per language; a source that prices whole
 * requests (UnSpar) spent for the run, which is shared by the languages
 * by their words done (all of it for a run into one language). Entries
 * hold IDs and counts, never texts or secrets.
 *
 * A run that pauses because its source is down gets one line: "A run into
 * English paused because UnSpar could not translate." Nothing is written
 * when it goes on; its lines follow when it finishes.
 *
 * @phpstan-type Line array{edition:string,message:string,details:array<string,mixed>}
 */
final class RunActivity {

	/**
	 * Item statuses that count as done, whose words count, as on the
	 * Overview's words of the month.
	 */
	private const DONE = JobItem::TRANSLATED;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Sources.
	 *
	 * @var Registry
	 */
	private Registry $sources;

	/**
	 * Runs as data, for item titles.
	 *
	 * @var JobView
	 */
	private JobView $view;

	/**
	 * Create the writer.
	 *
	 * @param EditionRegistry|null $editions Editions.
	 * @param Registry|null        $sources  Sources.
	 * @param JobView|null         $view     Runs as data.
	 */
	public function __construct( ?EditionRegistry $editions = null, ?Registry $sources = null, ?JobView $view = null ) {
		$this->editions = $editions ?? new EditionRegistry();
		$this->sources  = $sources ?? new Registry();
		$this->view     = $view ?? new JobView( $this->editions, $this->sources );
	}

	/**
	 * The lines of a finished run, one per language with items, in the
	 * run's order of languages.
	 *
	 * @param Job       $job    The finished run.
	 * @param JobItem[] $items  Its items.
	 * @phpstan-param list<JobItem> $items
	 * @param string    $status The status it ended with.
	 * @return list<Line>
	 */
	public function lines( Job $job, array $items, string $status ): array {
		$by_edition = array();

		foreach ( $items as $item ) {
			$by_edition[ $item->edition ][] = $item;
		}

		$order = array_values( array_unique( array_merge( $job->editions, array_keys( $by_edition ) ) ) );
		$order = array_values( array_filter( $order, static fn ( string $edition ): bool => isset( $by_edition[ $edition ] ) ) );
		$words = array();

		foreach ( $order as $edition ) {
			$words[ $edition ] = self::words_done( $by_edition[ $edition ] );
		}

		$own   = array_sum( array_map( static fn ( JobItem $item ): int => $item->spent, $items ) ) > 0;
		$costs = $own ? array() : self::shares( $job->spent, $words );
		$lines = array();

		foreach ( $order as $edition ) {
			$group = $by_edition[ $edition ];
			$spent = $own ? array_sum( array_map( static fn ( JobItem $item ): int => $item->spent, $group ) ) : ( $costs[ $edition ] ?? 0 );

			$lines[] = $this->line( $job, $status, $edition, $group, $words[ $edition ], $spent );
		}

		return $lines;
	}

	/**
	 * The line of a run that pauses because its source is down.
	 *
	 * @param Job $job Run.
	 * @return Line
	 */
	public function paused( Job $job ): array {
		return array(
			'edition' => implode( ',', $job->editions ),
			'message' => sprintf(
				/* translators: 1: Language names, such as "English", 2: Source name, such as "UnSpar". */
				__( 'A run into %1$s paused because %2$s could not translate.', 'sitechorus' ),
				implode( ', ', array_map( fn ( string $id ): string => $this->editions->find( $id )->name ?? $id, $job->editions ) ),
				$this->sources->find( $job->source )?->label() ?? $job->source
			),
			'details' => array(
				'job'     => $job->id,
				'source'  => $job->source,
				// The sentence names the run and its source, so it is shown as it is.
				'subject' => 'source',
			),
		);
	}

	/**
	 * One language's line.
	 *
	 * @param Job       $job     Run.
	 * @param string    $status  The status it ended with.
	 * @param string    $edition Edition ID.
	 * @param JobItem[] $items   The language's items.
	 * @phpstan-param list<JobItem> $items
	 * @param int       $words   Words of the items done.
	 * @param int       $spent   What the language cost, in the source's unit.
	 * @return Line
	 */
	private function line( Job $job, string $status, string $edition, array $items, int $words, int $spent ): array {
		$counts    = array_count_values( array_map( static fn ( JobItem $item ): string => $item->status, $items ) );
		$done      = array_values( array_filter( $items, static fn ( JobItem $item ): bool => $item->was_translated() ) );
		$failed    = (int) ( $counts[ JobItem::FAILED ] ?? 0 );
		$left      = count( $items ) - count( $done ) - $failed;
		$name      = $this->editions->find( $edition )->name ?? $edition;
		$label     = $this->sources->find( $job->source )?->label() ?? $job->source;
		$manual    = ManualSource::ID === $job->source;
		$automatic = $job->automatic();
		$what      = match ( true ) {
			RunRequest::AUTOMATIC_NEW === $automatic => $this->what_new( $done ),
			$job->is_again() => $this->what_again( $done ),
			default => $this->what( $done ),
		};

		if ( $manual ) {
			$sentence = $this->by_hand( $items, $done, $name );
		} elseif ( array() === $done ) {
			/* translators: 1: Source name, 2: Language name. */
			$sentence = sprintf( __( '%1$s translated nothing into %2$s.', 'sitechorus' ), $label, $name );
		} elseif ( RunRequest::AUTOMATIC_UPDATE === $automatic ) {
			/* translators: 1: Source name, 2: What was updated, such as ""Contact"" or "3 items", 3: Language name. */
			$sentence = sprintf( __( '%1$s updated %2$s in %3$s.', 'sitechorus' ), $label, $what, $name );
		} elseif ( $job->is_again() ) {
			/* translators: 1: Source name, 2: What was translated again, such as ""Contact"" or "26 posts", 3: Language name. */
			$sentence = sprintf( __( '%1$s translated %2$s into %3$s again.', 'sitechorus' ), $label, $what, $name );
		} else {
			/* translators: 1: Source name, 2: What was translated, such as ""Contact"" or "21 items", 3: Language name. */
			$sentence = sprintf( __( '%1$s translated %2$s into %3$s.', 'sitechorus' ), $label, $what, $name );
		}

		if ( ! $manual && array() !== $done ) {
			$sentence .= ' ' . self::cost( $job, $words, $spent ) . '.';
		}

		$pending = (int) ( $counts[ JobItem::PENDING_UPDATE ] ?? 0 );

		if ( $pending > 0 ) {
			/* translators: %s: Number of updates. */
			$sentence .= ' ' . sprintf( _n( '%s update waits to be applied.', '%s updates wait to be applied.', $pending, 'sitechorus' ), number_format_i18n( $pending ) );
		}

		if ( $failed > 0 && ! $manual ) {
			/* translators: %s: Number of items. */
			$sentence .= ' ' . sprintf( _n( '%s item could not be translated.', '%s items could not be translated.', $failed, 'sitechorus' ), number_format_i18n( $failed ) );
		}

		if ( $left > 0 ) {
			/* translators: %s: Number of items. */
			$sentence .= ' ' . sprintf( _n( '%s item was left out.', '%s items were left out.', $left, 'sitechorus' ), number_format_i18n( $left ) );
		}

		$details = array(
			'job'    => $job->id,
			'status' => $status,
			'source' => $job->source,
			'counts' => $counts,
			'words'  => $words,
			'spent'  => $spent,
			'unit'   => $job->unit,
		);

		if ( ! $manual ) {
			$details['subject'] = 'source';
		}

		return array(
			'edition' => $edition,
			'message' => $sentence,
			'details' => $details,
		);
	}

	/**
	 * What a run by hand did in a language: copies as drafts, and updates
	 * that needed no new text.
	 *
	 * @param JobItem[] $items The language's items.
	 * @phpstan-param list<JobItem> $items
	 * @param JobItem[] $done  Those of them that were done.
	 * @phpstan-param list<JobItem> $done
	 * @param string    $name  Language name.
	 * @return string
	 */
	private function by_hand( array $items, array $done, string $name ): string {
		$is_update = static fn ( JobItem $item ): bool => JobItem::ACTION_UPDATE === $item->action;
		$updated   = array_values( array_filter( $done, $is_update ) );
		$copied    = array_values( array_filter( $done, static fn ( JobItem $item ): bool => ! $is_update( $item ) ) );
		$failed    = array_filter( $items, static fn ( JobItem $item ): bool => JobItem::FAILED === $item->status );
		$updates   = count( array_filter( $failed, $is_update ) );
		$copies    = count( $failed ) - $updates;
		$sentences = array();

		if ( array() !== $copied ) {
			/* translators: 1: What was copied, such as ""Contact"" or "21 items", 2: Language name. */
			$sentences[] = sprintf( __( 'Copied %1$s into %2$s as drafts.', 'sitechorus' ), $this->what( $copied ), $name );
		}

		if ( array() !== $updated ) {
			/* translators: 1: What was updated, such as ""Contact"" or "3 items", 2: Language name. */
			$sentences[] = sprintf( __( 'Updated %1$s in %2$s.', 'sitechorus' ), $this->what( $updated ), $name );
		}

		if ( array() === $done ) {
			$sentences[] = 0 === $copies && $updates > 0
				/* translators: %s: Language name. */
				? sprintf( __( 'Updated nothing in %s.', 'sitechorus' ), $name )
				/* translators: %s: Language name. */
				: sprintf( __( 'Copied nothing into %s.', 'sitechorus' ), $name );
		}

		if ( $copies > 0 ) {
			/* translators: %s: Number of items. */
			$sentences[] = sprintf( _n( '%s item could not be copied.', '%s items could not be copied.', $copies, 'sitechorus' ), number_format_i18n( $copies ) );
		}

		if ( $updates > 0 ) {
			/* translators: %s: Number of items. */
			$sentences[] = sprintf( _n( '%s item could not be updated.', '%s items could not be updated.', $updates, 'sitechorus' ), number_format_i18n( $updates ) );
		}

		return implode( ' ', $sentences );
	}

	/**
	 * What a run's work came to, as the Activity line and the finished
	 * Translate dialog say it: "4,310 words, 3 credits", "310 words, 0
	 * credits (free start)" when the provider's free start paid for it,
	 * "4,310 words. UnSpar did not charge this run" when the run reserved
	 * credits and was charged none (`Job::uncharged()`), or "310 words" for
	 * a source that reports no price in money. Without the full stop, which
	 * the caller adds.
	 *
	 * @param Job $job   Run.
	 * @param int $words Words of the items done.
	 * @param int $spent What they cost, in the source's unit.
	 * @return string
	 */
	public static function cost( Job $job, int $words, int $spent ): string {
		if ( 'words' === $job->unit || ! $job->paid ) {
			return Labels::amount( $words, 'words' );
		}

		// Reserved and charged nothing: never "0 credits", and no free start.
		if ( Job::uncharged( $job->paid, $job->unit, $job->status, $job->reserved, $job->spent ) ) {
			return sprintf(
				/* translators: 1: Number of words, such as "4,310 words", 2: Source name, such as "UnSpar". The caller adds the full stop. */
				__( '%1$s. %2$s did not charge this run', 'sitechorus' ),
				Labels::amount( $words, 'words' ),
				( new Registry() )->find( $job->source )?->label() ?? $job->source
			);
		}

		$cost = Labels::amount( $spent, $job->unit );

		// Only when the whole run cost nothing: a share of 0 in a paid run is no free start.
		if ( 0 === $spent && 0 === $job->spent && (int) ( $job->estimate['free_words'] ?? 0 ) > 0 ) {
			/* translators: %s: Cost, such as "0 credits". */
			$cost = sprintf( __( '%s (free start)', 'sitechorus' ), $cost );
		}

		/* translators: 1: Number of words, such as "310 words", 2: Cost, such as "3 credits". */
		return sprintf( __( '%1$s, %2$s', 'sitechorus' ), Labels::amount( $words, 'words' ), $cost );
	}

	/**
	 * The words of the items done of a run.
	 *
	 * @param JobItem[] $items Items.
	 * @phpstan-param list<JobItem> $items
	 * @return int
	 */
	public static function words_of( array $items ): int {
		return self::words_done( $items );
	}

	/**
	 * What a language's done items are, in words: the title of one item in
	 * quotes ("\"Contact\""), else their number ("21 items").
	 *
	 * @param JobItem[] $done Items done.
	 * @phpstan-param list<JobItem> $done
	 * @return string
	 */
	private function what( array $done ): string {
		if ( 1 === count( $done ) ) {
			$title = $this->view->item( $done[0], null )['title'];

			if ( is_string( $title ) && '' !== trim( $title ) ) {
				/* translators: %s: Title of a page, post, category, tag or text. */
				return sprintf( __( '"%s"', 'sitechorus' ), trim( $title ) );
			}
		}

		/* translators: %s: Number of items. */
		return sprintf( _n( '%s item', '%s items', count( $done ), 'sitechorus' ), number_format_i18n( count( $done ) ) );
	}

	/**
	 * What a run that translated again did, in words: the page or post in
	 * quotes when it is one, else the pages and posts counted in the words
	 * of their types ("26 posts", "3 pages"), as `JobView::count_phrase()`
	 * counts a selection. The images whose texts came along are not
	 * counted, as the Translate dialog does not count them.
	 *
	 * @param JobItem[] $done Items done.
	 * @phpstan-param list<JobItem> $done
	 * @return string
	 */
	private function what_again( array $done ): string {
		$posts  = array_values( array_filter( $done, static fn ( JobItem $item ): bool => ! $item->is_term() && ! $item->is_string() && ! $item->is_media() ) );
		$images = count( array_filter( $done, static fn ( JobItem $item ): bool => $item->is_media() ) );

		if ( 1 === count( $posts ) ) {
			return $this->what( $posts );
		}

		$types = array();

		foreach ( $posts as $item ) {
			$types[ $item->source_post ] = (string) get_post_type( $item->source_post );
		}

		return JobView::count_phrase( count( $types ), 0, JobView::tally( array_count_values( array_filter( $types ) ) ), array(), false, $images );
	}

	/**
	 * What an automatic translation's done items are, in words: the new
	 * page or post in quotes when it made exactly one ("the new post
	 * "Insulin pumps"", "the new page "Contact""), else the new pages and
	 * posts counted with the terms it made ("3 new posts", "1 new post and
	 * 1 tag"). The images whose texts came along are not counted, as the
	 * Translate dialog does not count them.
	 *
	 * @param JobItem[] $done Items done.
	 * @phpstan-param list<JobItem> $done
	 * @return string
	 */
	private function what_new( array $done ): string {
		$posts  = array_values( array_filter( $done, static fn ( JobItem $item ): bool => ! $item->is_term() && ! $item->is_string() && ! $item->is_media() ) );
		$terms  = array_values( array_filter( $done, static fn ( JobItem $item ): bool => $item->is_term() ) );
		$images = count( array_filter( $done, static fn ( JobItem $item ): bool => $item->is_media() ) );

		if ( 1 === count( $done ) - $images && 1 === count( $posts ) ) {
			$title = $this->view->item( $posts[0], null )['title'];

			if ( is_string( $title ) && '' !== trim( $title ) ) {
				return 'page' === get_post_type( $posts[0]->source_post )
					/* translators: %s: Title of a page. */
					? sprintf( __( 'the new page "%s"', 'sitechorus' ), trim( $title ) )
					/* translators: %s: Title of a post. */
					: sprintf( __( 'the new post "%s"', 'sitechorus' ), trim( $title ) );
			}
		}

		$types      = JobView::tally( array_count_values( array_map( static fn ( JobItem $item ): string => (string) get_post_type( $item->source_post ), $posts ) ) );
		$taxonomies = JobView::tally( array_count_values( array_map( static fn ( JobItem $item ): string => $item->taxonomy(), $terms ) ) );

		return JobView::count_phrase( count( $posts ), count( $terms ), $types, $taxonomies, true, $images );
	}

	/**
	 * Words of the items done.
	 *
	 * @param JobItem[] $items Items.
	 * @phpstan-param list<JobItem> $items
	 * @return int
	 */
	private static function words_done( array $items ): int {
		$words = 0;

		foreach ( $items as $item ) {
			if ( in_array( $item->status, self::DONE, true ) ) {
				$words += $item->words;
			}
		}

		return $words;
	}

	/**
	 * A run's spending shared by its languages by their words, in whole
	 * units that add up to the total (largest remainders get the rest).
	 *
	 * @param int               $total What the run spent.
	 * @param array<string,int> $words Words done per edition.
	 * @return array<string,int>
	 */
	public static function shares( int $total, array $words ): array {
		$sum = array_sum( $words );

		if ( array() === $words ) {
			return array();
		}

		if ( $sum <= 0 ) {
			// Nothing done: what was spent stays with the first language.
			$shares                              = array_fill_keys( array_keys( $words ), 0 );
			$shares[ array_key_first( $words ) ] = $total;

			return $shares;
		}

		$shares     = array();
		$remainders = array();

		foreach ( $words as $edition => $count ) {
			$exact                  = $total * $count / $sum;
			$shares[ $edition ]     = (int) floor( $exact );
			$remainders[ $edition ] = $exact - floor( $exact );
		}

		arsort( $remainders );

		foreach ( array_keys( $remainders ) as $edition ) {
			if ( array_sum( $shares ) >= $total ) {
				break;
			}

			++$shares[ $edition ];
		}

		return $shares;
	}
}
