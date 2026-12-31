<?php
/**
 * Rewrite rules written with a language's prefix.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Routing;

use PHPUnit\Framework\TestCase;
use SiteChorus\Routing\PrefixedRewriteRules;

final class PrefixedRewriteRulesTest extends TestCase {

	public function test_rules_with_the_prefix_are_read_without_it_in_their_own_place(): void {
		$rules = array(
			'^de/blog/?$'              => 'index.php?page_id=12&lang=de',
			'de/blog/page/([0-9]+)/?$' => 'index.php?page_id=12&paged=$matches[1]',
			'^fr/blog/?$'              => 'index.php?page_id=13',
			'(.?.+?)(?:/([0-9]+))?/?$' => 'index.php?pagename=$matches[1]&page=$matches[2]',
			'^blog/?$'                 => 'index.php?page_id=11',
			'^design/?$'               => 'index.php?page_id=14',
		);

		$this->assertSame(
			array(
				'^blog/?$'                 => 'index.php?page_id=12&lang=de',
				'blog/page/([0-9]+)/?$'    => 'index.php?page_id=12&paged=$matches[1]',
				'^fr/blog/?$'              => 'index.php?page_id=13',
				'(.?.+?)(?:/([0-9]+))?/?$' => 'index.php?pagename=$matches[1]&page=$matches[2]',
				'^design/?$'               => 'index.php?page_id=14',
			),
			PrefixedRewriteRules::without_prefix( $rules, 'de' ),
			'The earlier rule wins over a later one it now equals; other languages\' rules stay.'
		);
	}

	public function test_rules_without_the_prefix_stay_as_they_are(): void {
		$rules = array(
			'^design/?$' => 'index.php?page_id=14',
			'^dev/?$'    => 'index.php?page_id=15',
		);

		$this->assertSame( $rules, PrefixedRewriteRules::without_prefix( $rules, 'de' ) );
	}
}
