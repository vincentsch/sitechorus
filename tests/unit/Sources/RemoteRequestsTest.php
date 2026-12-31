<?php
/**
 * Cutting runs into requests to a remote job source.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Security\SecretBox;
use SiteChorus\Sources\RemoteEstimate;
use SiteChorus\Sources\RemoteRequests;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\UnSpar\Client;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Segment;

/**
 * Batches stay whole and in order and fill as few requests as the limits
 * allow, the bytes of a request body included; later requests of a run
 * are priced with the free words the earlier ones use.
 */
final class RemoteRequestsTest extends TestCase {

	private const LIMITS = array(
		'batches'    => 200,
		'segments'   => 5000,
		'words'      => 250000,
		'characters' => 20000,
		'context'    => 4000,
	);

	public function test_a_run_within_the_limits_is_one_request(): void {
		$batches = array();

		for ( $i = 1; $i <= 12; $i++ ) {
			$batches[] = self::batch( 'item-' . $i, 3, 40 );
		}

		$groups = RemoteRequests::group( $batches, self::LIMITS );

		$this->assertCount( 1, $groups );
		$this->assertSame( array_map( static fn ( TranslationBatch $batch ): string => $batch->id(), $batches ), array_map( static fn ( TranslationBatch $batch ): string => $batch->id(), $groups[0] ) );
	}

	public function test_more_than_two_hundred_batches_make_two_requests_in_order(): void {
		$batches = array();

		for ( $i = 1; $i <= 201; $i++ ) {
			$batches[] = self::batch( 'item-' . $i, 1, 5 );
		}

		$groups = RemoteRequests::group( $batches, self::LIMITS );

		$this->assertCount( 2, $groups );
		$this->assertCount( 200, $groups[0] );
		$this->assertSame( 'item-201', $groups[1][0]->id() );
	}

	public function test_parts_and_words_start_a_new_request_before_the_limit_is_passed(): void {
		$limits = array(
			'segments' => 5,
			'words'    => 100,
		) + self::LIMITS;

		$by_parts = RemoteRequests::group( array( self::batch( 'a', 3, 1 ), self::batch( 'b', 3, 1 ) ), $limits );
		$by_words = RemoteRequests::group( array( self::batch( 'a', 1, 60 ), self::batch( 'b', 1, 60 ), self::batch( 'c', 1, 30 ) ), $limits );

		$this->assertSame( array( 1, 1 ), array_map( 'count', $by_parts ) );
		$this->assertSame( array( array( 'a' ), array( 'b', 'c' ) ), array_map( static fn ( array $group ): array => array_map( static fn ( TranslationBatch $batch ): string => $batch->id(), $group ), $by_words ) );
	}

	public function test_a_batch_larger_than_a_request_still_goes_whole(): void {
		$limits = array( 'words' => 10 ) + self::LIMITS;

		$groups = RemoteRequests::group( array( self::batch( 'big', 1, 50 ), self::batch( 'small', 1, 2 ) ), $limits );

		$this->assertSame( array( 1, 1 ), array_map( 'count', $groups ) );
	}

	public function test_the_byte_budget_starts_a_new_request_before_it_would_be_passed_and_the_counts_still_apply(): void {
		$sizes   = array(
			'a' => 100,
			'b' => 100,
			'c' => 100,
			'd' => 40,
		);
		$measure = static fn ( TranslationBatch $batch ): int => $sizes[ $batch->id() ];
		$batches = array( self::batch( 'a', 1, 1 ), self::batch( 'b', 1, 1 ), self::batch( 'c', 1, 1 ), self::batch( 'd', 1, 1 ) );
		// The request's own fields, then a and b with their commas (202 bytes); c would take it to 303.
		$limits = array( 'bytes' => RemoteRequests::REQUEST_FIELDS_BYTES + 250 ) + self::LIMITS;

		$this->assertSame( array( array( 'a', 'b' ), array( 'c', 'd' ) ), self::ids( RemoteRequests::group( $batches, $limits, $measure ) ) );

		// Exactly at the budget still fits.
		$limits = array( 'bytes' => RemoteRequests::REQUEST_FIELDS_BYTES + 303 ) + self::LIMITS;
		$this->assertSame( array( array( 'a', 'b', 'c' ), array( 'd' ) ), self::ids( RemoteRequests::group( $batches, $limits, $measure ) ) );

		// The counts apply as well: two batches per request, though the bytes would allow more.
		$limits = array(
			'batches' => 2,
			'bytes'   => 1000000,
		) + self::LIMITS;
		$this->assertSame( array( array( 'a', 'b' ), array( 'c', 'd' ) ), self::ids( RemoteRequests::group( $batches, $limits, $measure ) ) );

		// Without a measure, no bytes are counted.
		$limits = array( 'bytes' => RemoteRequests::REQUEST_FIELDS_BYTES + 250 ) + self::LIMITS;
		$this->assertSame( array( array( 'a', 'b', 'c', 'd' ) ), self::ids( RemoteRequests::group( $batches, $limits ) ) );
	}

	public function test_a_batch_larger_than_the_byte_budget_goes_alone_in_order(): void {
		$sizes   = array(
			'first' => 10,
			'huge'  => 5000,
			'last'  => 10,
		);
		$measure = static fn ( TranslationBatch $batch ): int => $sizes[ $batch->id() ];
		$limits  = array( 'bytes' => RemoteRequests::REQUEST_FIELDS_BYTES + 100 ) + self::LIMITS;

		$groups = RemoteRequests::group( array( self::batch( 'first', 1, 1 ), self::batch( 'huge', 1, 1 ), self::batch( 'last', 1, 1 ) ), $limits, $measure );

		$this->assertSame( array( array( 'first' ), array( 'huge' ), array( 'last' ) ), self::ids( $groups ) );
	}

	public function test_unspar_measures_a_batch_as_exactly_the_bytes_it_adds_to_the_body_it_sends(): void {
		sitechorus_fake_reset();
		$GLOBALS['sitechorus_fake_home'] = 'https://example.org';
		update_option(
			Connection::OPTION,
			array(
				'connection' => array(
					'kind'              => Connection::KIND_KEY,
					'api_key'           => 'sealed',
					'connected_site_id' => 'cs_01JD8Q2W3E4R5T6Y7U8I9O0PAS',
					'site_url'          => 'https://example.org',
				),
			)
		);

		$connection = new Connection();
		$source     = new UnSparSource( $connection, null, null, new Client( null, $connection, new SecretBox( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) ) );
		// Text, context and a note with characters JSON may escape: slashes, quotes and letters outside ASCII.
		$first  = TranslationBatch::of( self::document( 'item-1' ) + array( 'notes' => array( 'instructions' => 'Keep "Hochbeet" / raised bed.' ) ), array( self::segment( 'p1', 'Größe: 1/2 m² "groß" – über <b>Beete</b>.' ) ) );
		$second = TranslationBatch::of( self::document( 'item-2' ), array( self::segment( 'p2', 'Ein ganz normaler Absatz.' ), self::segment( 'p3', 'Noch einer, mit ü.' ) ) );
		$empty  = strlen( $source->request_body( array(), null, array() ) );
		$one    = $source->request_body( array( $first ), null, array() );
		$two    = $source->request_body( array( $first, $second ), 'est_01', array() );

		$this->assertSame( $empty + $source->batch_bytes( $first ), strlen( $one ), 'The measure is the bytes the batch adds to the body as sent.' );
		$this->assertSame( strlen( Client::encode( json_decode( $one, true )['batches'][0] ) ), $source->batch_bytes( $first ), 'Measured with the encoder every body is sent with.' );
		$this->assertLessThanOrEqual(
			RemoteRequests::REQUEST_FIELDS_BYTES + $source->batch_bytes( $first ) + 1 + $source->batch_bytes( $second ) + 1,
			strlen( $two ),
			'The request\'s own fields, an estimate ID included, fit the allowance.'
		);
		$this->assertSame( UnSparSource::LIMITS['bytes'], $source->request_limits()['bytes'] );
		$this->assertSame( 1000000, UnSparSource::LIMITS['bytes'], 'Under the 1 MiB nginx accepts by default.' );
	}

	public function test_parts_longer_than_the_provider_accepts_are_named(): void {
		$batch = TranslationBatch::of( self::document( 'x' ), array( self::segment( 'short', 'Hello world.' ), self::segment( 'long', str_repeat( 'a', 21 ) ) ) );

		$this->assertSame( array( 'long' ), RemoteRequests::too_long( $batch, 20 ) );
		$this->assertSame( array( 'short' ), $batch->without( array( 'long' ) )->keys() );
		$this->assertSame( 'item-7', $batch->with_id( 'item-7' )->id() );
	}

	public function test_later_requests_pay_for_the_free_words_the_earlier_ones_use(): void {
		$rate     = array(
			'credits'   => 1,
			'per_words' => 2000,
		);
		$estimate = new RemoteEstimate(
			array(
				self::request( 'r1', 4000, 3000, 0 ),
				self::request( 'r2', 6000, 3000, 2 ),
				self::request( 'r3', 1000, 1000, 0 ),
			),
			10,
			0,
			null,
			'economy',
			$rate,
			5000
		);

		$shared = $estimate->with_shared_allowance();

		// 3,000 free words for the first request, 2,000 left for the second (4,000 billable: 2 credits), none for the third (1 credit).
		$this->assertSame( array( 3000, 2000, 0 ), array_column( $shared->requests, 'free_words' ) );
		$this->assertSame( array( 0, 2, 1 ), array_column( $shared->requests, 'credits' ) );
		$this->assertSame( 3, $shared->cost() );
		$this->assertSame( 0, $shared->credits_missing );
	}

	public function test_one_request_keeps_the_providers_price(): void {
		$estimate = new RemoteEstimate(
			array( self::request( 'r1', 9800, 5000, 3 ) ),
			0,
			3,
			'https://app.unspar.com/credits/purchase',
			'economy',
			array(
				'credits'   => 1,
				'per_words' => 2000,
			),
			5000
		);

		$this->assertSame( $estimate, $estimate->with_shared_allowance() );
		$this->assertSame( 3, $estimate->cost() );
	}

	public function test_credits_are_rounded_up_once(): void {
		$rate = array(
			'credits'   => 1,
			'per_words' => 2000,
		);

		$this->assertSame( 0, RemoteEstimate::credits_for( 0, $rate ) );
		$this->assertSame( 1, RemoteEstimate::credits_for( 1, $rate ) );
		$this->assertSame( 1, RemoteEstimate::credits_for( 2000, $rate ) );
		$this->assertSame( 2, RemoteEstimate::credits_for( 2001, $rate ) );
		$this->assertNull( RemoteEstimate::credits_for( 2001, null ) );
	}

	/**
	 * A priced request.
	 *
	 * @param string $id       ID.
	 * @param int    $billable Billable words.
	 * @param int    $free     Free words UnSpar applied.
	 * @param int    $credits  Credits after the free words.
	 * @return array{batches:list<string>,source_words:int,billable_words:int,free_words:int,credits:int,estimate_id:string,expires_at:string,fingerprint:string}
	 */
	private static function request( string $id, int $billable, int $free, int $credits ): array {
		return array(
			'batches'        => array( $id ),
			'source_words'   => $billable,
			'billable_words' => $billable,
			'free_words'     => $free,
			'credits'        => $credits,
			'estimate_id'    => 'est_' . $id,
			'expires_at'     => '2030-01-01 00:00:00',
			'fingerprint'    => 'f',
		);
	}

	/**
	 * The batch IDs of each request.
	 *
	 * @param list<list<TranslationBatch>> $groups Requests.
	 * @return list<list<string>>
	 */
	private static function ids( array $groups ): array {
		return array_map( static fn ( array $group ): array => array_map( static fn ( TranslationBatch $batch ): string => $batch->id(), $group ), $groups );
	}

	/**
	 * A batch with so many parts of so many words each.
	 *
	 * @param string $id    Batch ID.
	 * @param int    $parts Parts.
	 * @param int    $words Words per part.
	 * @return TranslationBatch
	 */
	private static function batch( string $id, int $parts, int $words ): TranslationBatch {
		$segments = array();

		for ( $i = 1; $i <= $parts; $i++ ) {
			$segments[] = self::segment( 'p' . $i, trim( str_repeat( 'word ', $words ) ) );
		}

		return TranslationBatch::of( self::document( $id ), $segments );
	}

	/**
	 * A part.
	 *
	 * @param string $key  Key.
	 * @param string $text Text.
	 * @return Segment
	 */
	private static function segment( string $key, string $text ): Segment {
		return new Segment( $key, 'paragraph', 'content', $text, 'h-' . $key, 0, 0, Destination::HtmlText );
	}

	/**
	 * A document with every part of these keys.
	 *
	 * @param string $id Batch ID.
	 * @return array<string,mixed>
	 */
	private static function document( string $id ): array {
		$segments = array();

		foreach ( array( 'p1', 'p2', 'p3', 'short', 'long' ) as $key ) {
			$segments[] = array(
				'key'  => $key,
				'hash' => 'h-' . $key,
				'text' => '',
			);
		}

		return array(
			'format'          => 'sitechorus.segments.v1',
			'batch_id'        => $id,
			'source_language' => 'de',
			'target_language' => 'en',
			'segments'        => $segments,
		);
	}
}
