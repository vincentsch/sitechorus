<?php
/**
 * SEO fields with template variables as parts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Segment;

final class TemplateFieldTest extends TestCase {

	private const YOAST = '/%%[A-Za-z0-9_\-]+%%/';

	private const RANK_MATH = '/%[a-z0-9_\-]+(?:\([^)%]*\))?%/i';

	public function test_yoast_variables_become_placeholders_and_come_back(): void {
		$field   = PostSegmenter::template_field( '%%title%% for beginners %%sep%% %%sitename%%', 'seo/title', self::YOAST );
		$segment = $field->segment( 'seo/title' );

		$this->assertNotNull( $segment );
		$this->assertSame( '<1/> for beginners <2/> <3/>', $segment->text );
		$this->assertSame( Segment::KIND_FIELD, $segment->kind );
		$this->assertSame( 'seo/title', $segment->field );
		$this->assertNull( $segment->max_length );
		$this->assertSame( '%%title%% für Anfänger %%sep%% %%sitename%%', $field->rebuild( array( 'seo/title' => '<1/> für Anfänger <2/> <3/>' ) ) );
		$this->assertSame( '%%sitename%%: Anfänger, %%title%% %%sep%%', $field->rebuild( array( 'seo/title' => '<3/>: Anfänger, <1/> <2/>' ) ), 'Variables may change their order.' );
	}

	public function test_rank_math_variables_with_arguments_are_one_placeholder(): void {
		$field = PostSegmenter::template_field( '%title% %sep% %customfield(subtitle)% on %date(F Y)%', 'seo/title', self::RANK_MATH );

		$this->assertSame( '<1/> <2/> <3/> on <4/>', $field->segment( 'seo/title' )?->text );
		$this->assertSame( '%title% %sep% %customfield(subtitle)% am %date(F Y)%', $field->rebuild( array( 'seo/title' => '<1/> <2/> <3/> am <4/>' ) ) );
	}

	public function test_a_lost_variable_is_refused(): void {
		$field = PostSegmenter::template_field( '%%title%% for beginners', 'seo/title', self::YOAST );

		$this->expectException( ServiceError::class );
		$field->rebuild( array( 'seo/title' => 'Für Anfänger' ) );
	}

	public function test_fields_without_variables_or_words(): void {
		$plain = PostSegmenter::template_field( 'Growing tomatoes, 100% organic', 'seo/title', self::YOAST );
		$this->assertSame( 'Growing tomatoes, 100% organic', $plain->segment( 'seo/title' )?->text );

		$none = PostSegmenter::template_field( 'Growing tomatoes', 'seo/description', null );
		$this->assertSame( 'Growing tomatoes', $none->segment( 'seo/description' )?->text );

		$only = PostSegmenter::template_field( '%%title%% %%sep%% %%sitename%%', 'seo/title', self::YOAST );
		$this->assertSame( array(), $only->segments(), 'Variables alone have nothing to translate.' );
	}

	public function test_the_hash_tells_apart_fields_with_different_variables(): void {
		$first  = PostSegmenter::template_field( '%%title%% guide', 'seo/title', self::YOAST )->segment( 'seo/title' );
		$second = PostSegmenter::template_field( '%%sitename%% guide', 'seo/title', self::YOAST )->segment( 'seo/title' );

		$this->assertSame( $first?->text, $second?->text );
		$this->assertNotSame( $first?->hash, $second?->hash );
	}
}
