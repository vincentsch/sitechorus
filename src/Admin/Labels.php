<?php
/**
 * Words people read for stored values.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Auth\Clients;
use SiteChorus\Content\ContentObject;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Editions\SiteLanguage;
use SiteChorus\Jobs\Job;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Sources\AgentSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Sync\MarkupChanges;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Segment;
use WP_Post;
use WP_Term;

/**
 * Maps stored values to the words people read. The admin says "language",
 * never "edition".
 */
final class Labels {

	/**
	 * Language state.
	 *
	 * @param string $state `hidden` or `live`.
	 * @return string
	 */
	public static function state( string $state ): string {
		return Edition::STATE_LIVE === $state ? __( 'Live', 'sitechorus' ) : __( 'Hidden', 'sitechorus' );
	}

	/**
	 * Writing direction.
	 *
	 * @param string $direction `ltr` or `rtl`.
	 * @return string
	 */
	public static function direction( string $direction ): string {
		return 'rtl' === $direction ? __( 'Right to left', 'sitechorus' ) : __( 'Left to right', 'sitechorus' );
	}

	/**
	 * Kind of address.
	 *
	 * @param string $mode `root`, `prefix` or `domain`.
	 * @return string
	 */
	public static function address_mode( string $mode ): string {
		return match ( $mode ) {
			EditionAddress::ROOT   => __( 'At the site address', 'sitechorus' ),
			EditionAddress::DOMAIN => __( 'On its own domain', 'sitechorus' ),
			default                => __( 'With a prefix', 'sitechorus' ),
		};
	}

	/**
	 * Where a language lives, for lists.
	 *
	 * @param EditionAddress $address Address.
	 * @return string
	 */
	public static function address( EditionAddress $address ): string {
		return match ( $address->mode ) {
			EditionAddress::ROOT   => __( 'Site address', 'sitechorus' ),
			EditionAddress::DOMAIN => (string) $address->domain,
			default                => '/' . $address->prefix . '/',
		};
	}

	/**
	 * What happens to content that is not translated.
	 *
	 * @param string $policy `hide`, `fallback` or `market_pages`.
	 * @return string
	 */
	public static function content_policy( string $policy ): string {
		return match ( $policy ) {
			'fallback'     => __( 'Show the original, hidden from search engines', 'sitechorus' ),
			'market_pages' => __( 'Show the original as a market page', 'sitechorus' ),
			default        => __( 'Leave it out', 'sitechorus' ),
		};
	}

	/**
	 * What a language's pages show where a page has no version in it, in
	 * one sentence that names the language that stands in
	 * (`FallbackChain::stand_in()`): under `fallback` that language's page
	 * stands in and search engines are asked to leave out the pages that
	 * show only its content; under `market_pages` the chosen kinds of its
	 * pages show at the language's own address, or, when no language of the
	 * chain shares the language's base language, it shows no market pages
	 * yet; under `hide` lists show only the language's own pages. The main
	 * language never falls back, so callers pass `hide` for it.
	 *
	 * @param string $policy   `hide`, `fallback` or `market_pages`.
	 * @param string $name     Language name, such as "German (Austria)".
	 * @param string $stand_in Name of the language that stands in, such as "German", or of each in turn, such as "German (Austria) or German", or "" when none does.
	 * @param string $base     Name of the language's base language, such as "German", for the market sentence without a language that stands in.
	 * @return string
	 */
	public static function content_policy_text( string $policy, string $name, string $stand_in, string $base = '' ): string {
		if ( 'fallback' === $policy ) {
			/* translators: 1: Language name, such as "Dutch", 2: Name of the language that stands in, such as "English". */
			return sprintf( __( '%1$s lists show the %2$s page where a %1$s one is missing. Search engines are asked not to index %1$s pages that show only %2$s content.', 'sitechorus' ), $name, $stand_in );
		}

		if ( 'market_pages' === $policy ) {
			if ( '' === $stand_in ) {
				/* translators: 1: Language name, such as "German (Austria)", 2: Name of its base language, such as "German". */
				return sprintf( __( '%1$s shows no market pages yet: none of the languages it falls back to is in %2$s. Choose one under "Falls back to".', 'sitechorus' ), $name, $base );
			}

			/* translators: 1: Language name, such as "German (Austria)", 2: Name of the language that stands in, such as "German", or "German (Austria) or German". */
			return sprintf( __( '%1$s shows the chosen kinds of %2$s pages at its own address, with its own details, where it has no version of its own. Other pages and posts stay at their %2$s address.', 'sitechorus' ), $name, $stand_in );
		}

		/* translators: %1$s: Language name, such as "Dutch". */
		return sprintf( __( '%1$s lists show only %1$s pages. Where a page has no %1$s version, the switcher links the %1$s home.', 'sitechorus' ), $name );
	}

	/**
	 * A language's policy sentence (`content_policy_text()`) under its own
	 * policy or another one, with the names it needs. Under `market_pages`
	 * it names every language of the language's base language in its chain,
	 * nearest first (`MarketPages::stand_ins()`), as its pages come from the
	 * first one that has a version.
	 *
	 * @param Edition          $edition  Language.
	 * @param EditionsDocument $document Editions.
	 * @param string|null      $policy   Policy to describe; null for the language's own.
	 * @return string
	 */
	public static function policy_text( Edition $edition, EditionsDocument $document, ?string $policy = null ): string {
		$policy = $document->is_main( $edition->id ) ? 'hide' : ( $policy ?? $edition->content_policy );
		$stand  = FallbackChain::stand_in( $edition, $policy, $document );
		$name   = $stand->name ?? ( 'fallback' === $policy ? $document->main()->name : '' );

		if ( 'market_pages' === $policy && null !== $stand ) {
			// Market pages come from every language of its base language in its chain, so the sentence names them all: "German (Austria) or German".
			$name = self::language_alternatives( array_map( static fn ( Edition $other ): string => $other->name, array_slice( FallbackChain::same_language( FallbackChain::of( $edition, $document, true ) ), 1 ) ) );
		}

		return self::content_policy_text( $policy, $edition->name, $name, 'market_pages' === $policy && null === $stand ? self::base_language_name( $edition, $document ) : '' );
	}

	/**
	 * The name of a language's base language, such as "German" for German
	 * (Austria): the name of a language with exactly that tag when the site
	 * has one, else its name from PHP's intl data in the admin's language,
	 * else the tag.
	 *
	 * @param Edition          $edition  Language.
	 * @param EditionsDocument $document Editions.
	 * @return string
	 */
	public static function base_language_name( Edition $edition, EditionsDocument $document ): string {
		$base = strtolower( (string) strtok( $edition->language, '-' ) );

		foreach ( $document->all() as $other ) {
			if ( strtolower( $other->language ) === $base ) {
				return $other->name;
			}
		}

		$in = strtolower( (string) strtok( determine_locale(), '_' ) );

		return SiteLanguage::display_name( $base, '' === $in ? 'en' : $in );
	}

	/**
	 * How automatic updates are saved.
	 *
	 * @param string $rule `publish`, `draft` or `flag_only`.
	 * @return string
	 */
	public static function update_rule( string $rule ): string {
		return match ( $rule ) {
			'draft'     => __( 'Save updates as drafts', 'sitechorus' ),
			'flag_only' => __( 'Only mark as outdated', 'sitechorus' ),
			default     => __( 'Publish updates', 'sitechorus' ),
		};
	}

	/**
	 * What an update rule does, in a sentence or two. A rule applies
	 * whenever a translation source updates a translation, in a run a
	 * person started or in an automatic update.
	 *
	 * @param string $rule `publish`, `draft` or `flag_only`.
	 * @return string
	 */
	public static function update_rule_text( string $rule ): string {
		return match ( $rule ) {
			'draft'     => __( 'When a translation source updates a published page, visitors keep seeing the current text, and the update waits on What changed until you apply it. Drafts are updated directly.', 'sitechorus' ),
			'flag_only' => __( 'Translation sources do not update pages in this language. When the original changes, its translations are marked as outdated, and you update them yourself.', 'sitechorus' ),
			default     => __( 'When a translation source updates a page, the new text replaces the old one right away. Drafts stay drafts.', 'sitechorus' ),
		};
	}

	/**
	 * What an update rule does not cover, in a sentence the API adds to
	 * each language's `update_rule_text`: parts a person or an agent sends
	 * and edits by hand are saved right away, whatever the rule. Runs are
	 * started through the API too and do follow the rule, so the sentence
	 * names translation sources, not the API.
	 *
	 * @return string
	 */
	public static function update_rule_scope(): string {
		return __( 'This rule is only for translation sources. Parts you send yourself, such as with sitechorus segments apply, and edits by hand are saved right away.', 'sitechorus' );
	}

	/**
	 * Whether a language translates new pages and posts by itself, in the
	 * one sentence the language's page, the Translate dialog, the answers
	 * about languages, `GET /status` and the guide share: "New pages and
	 * posts in German are translated into English with UnSpar a few
	 * minutes after they are published." or, when it is off, "New pages and
	 * posts in German are not translated into English automatically."
	 *
	 * @param string      $language Language name, such as "English".
	 * @param string      $main     Main language name, such as "German".
	 * @param string|null $source   The source's name, such as "UnSpar"; null when it is off.
	 * @return string
	 */
	public static function auto_translate_new_text( string $language, string $main, ?string $source ): string {
		return null === $source
			/* translators: 1: Main language name, such as "German", 2: Language name, such as "English". */
			? sprintf( __( 'New pages and posts in %1$s are not translated into %2$s automatically.', 'sitechorus' ), $main, $language )
			/* translators: 1: Main language name, such as "German", 2: Language name, such as "English", 3: Source name, such as "UnSpar". */
			: sprintf( __( 'New pages and posts in %1$s are translated into %2$s with %3$s a few minutes after they are published.', 'sitechorus' ), $main, $language, $source );
	}

	/**
	 * What a language's form of address asks of the translator, in a
	 * sentence. With `default` the site has chosen none, so translation
	 * sources get no instruction about it.
	 *
	 * @param string $form     `default`, `formal` or `informal`.
	 * @param string $language Language name, such as "German".
	 * @return string
	 */
	public static function form_of_address_text( string $form, string $language ): string {
		return match ( $form ) {
			/* translators: %s: Language name, such as "German". */
			'formal'   => sprintf( __( 'Address readers formally in %s, as this site asks.', 'sitechorus' ), $language ),
			/* translators: %s: Language name, such as "German". */
			'informal' => sprintf( __( 'Address readers informally in %s, as this site asks.', 'sitechorus' ), $language ),
			/* translators: %1$s: Language name, such as "German". */
			default    => sprintf( __( 'No form of address is set for %1$s. Use the one the %1$s pages already use, and keep it the same throughout.', 'sitechorus' ), $language ),
		};
	}

	/**
	 * What a post is among its versions. "Adapted version" stands next to
	 * its status, as in "German (Austria) · Adapted version · Outdated".
	 *
	 * @param string $role Role.
	 * @return string
	 */
	public static function role( string $role ): string {
		return match ( $role ) {
			'original'    => __( 'Original', 'sitechorus' ),
			'adaptation'  => __( 'Adapted version', 'sitechorus' ),
			'market_only' => __( 'Only in this region', 'sitechorus' ),
			default       => __( 'Translation', 'sitechorus' ),
		};
	}

	/**
	 * The words for a post kept only in its own language on purpose, on its
	 * rows and chips in the other languages: "Only in German (Austria)".
	 *
	 * @param string $language Name of the post's language.
	 * @return string
	 */
	public static function only_in( string $language ): string {
		/* translators: %s: Language name, such as "German (Austria)". */
		return sprintf( __( 'Only in %s', 'sitechorus' ), $language );
	}

	/**
	 * The action that changes what a post is among its versions
	 * (`Content\PostRoles`), on links and buttons.
	 *
	 * @param string|null $role     The role it gives the post; null ends "Only in …".
	 * @param string      $language Name of the post's language.
	 * @return string
	 */
	public static function role_action( ?string $role, string $language ): string {
		return match ( $role ) {
			'adaptation'  => __( 'Make it an adapted version', 'sitechorus' ),
			'translation' => __( 'Make it a translation', 'sitechorus' ),
			/* translators: %s: Language name, such as "German (Austria)". */
			'market_only' => sprintf( __( 'Keep only in %s', 'sitechorus' ), $language ),
			default       => __( 'Allow other languages again', 'sitechorus' ),
		};
	}

	/**
	 * The same action as the question of its confirm page.
	 *
	 * @param string|null $role     The role it gives the post; null ends "Only in …".
	 * @param string      $language Name of the post's language.
	 * @return string
	 */
	public static function role_question( ?string $role, string $language ): string {
		return match ( $role ) {
			'adaptation'  => __( 'Make it an adapted version?', 'sitechorus' ),
			'translation' => __( 'Make it a translation?', 'sitechorus' ),
			/* translators: %s: Language name, such as "German (Austria)". */
			'market_only' => sprintf( __( 'Keep only in %s?', 'sitechorus' ), $language ),
			default       => __( 'Allow other languages again?', 'sitechorus' ),
		};
	}

	/**
	 * Translation status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status( string $status ): string {
		return match ( $status ) {
			'missing'           => __( 'Missing', 'sitechorus' ),
			'draft'             => __( 'Draft', 'sitechorus' ),
			'up_to_date'        => __( 'Up to date', 'sitechorus' ),
			'outdated'          => __( 'Outdated', 'sitechorus' ),
			'left_untranslated' => __( 'Left untranslated', 'sitechorus' ),
			'market_page'       => __( 'Market page', 'sitechorus' ),
			default             => __( 'Not checked yet', 'sitechorus' ),
		};
	}

	/**
	 * The words for a page or term a market language does not show, on its
	 * rows and chips: "Not in this market". The line next to it says why
	 * (`market_reason()`).
	 *
	 * @return string
	 */
	public static function not_in_market(): string {
		return __( 'Not in this market', 'sitechorus' );
	}

	/**
	 * Why a page or term is not in a market, for the line next to "Not in
	 * this market".
	 *
	 * @param string $reason One of `Markets\MarketReasons::ALL`.
	 * @param string $market Name of the market language.
	 * @param string $kind   The post type or taxonomy as WordPress names it, in plural, such as "Tags" (`content_type()`).
	 * @param string $holder The page or term that has the address, in quotes (`title()`); empty when the reader may not see it.
	 * @return string
	 */
	public static function market_reason( string $reason, string $market, string $kind, string $holder = '' ): string {
		return match ( true ) {
			/* translators: %s: Kind of content as WordPress names it, in plural, such as "Posts" or "Tags". */
			MarketReasons::TYPE === $reason => sprintf( __( '%s are not chosen for market pages.', 'sitechorus' ), $kind ),
			/* translators: %s: Language name, such as "German (Austria)". */
			MarketReasons::LEFT_OUT === $reason => sprintf( __( 'Left out of %s.', 'sitechorus' ), $market ),
			/* translators: %s: Language name, such as "German (Austria)". */
			MarketReasons::NOTHING === $reason => sprintf( __( 'Nothing in it is shown in %s.', 'sitechorus' ), $market ),
			/* translators: %s: Language name, such as "German (Austria)". */
			MarketReasons::ADDRESS === $reason && '' === $holder => sprintf( __( 'Another page has this address in %s.', 'sitechorus' ), $market ),
			/* translators: 1: Title in quotes of the page or term that has the address, such as ""Contact"", 2: Language name, such as "German (Austria)". */
			MarketReasons::ADDRESS === $reason => sprintf( __( '%1$s has this address in %2$s.', 'sitechorus' ), $holder, $market ),
			default => '',
		};
	}

	/**
	 * A language's row of a page or post it shows as a market page or
	 * leaves out, such as "German (Austria) · Market page".
	 *
	 * @param Edition $edition Market language.
	 * @param bool    $shown   Whether the page is shown there as a market page.
	 * @return string
	 */
	public static function market_row( Edition $edition, bool $shown ): string {
		/* translators: 1: Language name, such as "German (Austria)", 2: "Market page" or "Not in this market". */
		return sprintf( __( '%1$s · %2$s', 'sitechorus' ), $edition->name, $shown ? self::status( 'market_page' ) : self::not_in_market() );
	}

	/**
	 * The action that leaves a page out of a market language, or shows it
	 * there again: "Leave out of German (Austria)", "Show in German
	 * (Austria)".
	 *
	 * @param Edition $edition Market language.
	 * @param bool    $shown   Whether the page is shown there now.
	 * @return string
	 */
	public static function market_action( Edition $edition, bool $shown ): string {
		return $shown
			/* translators: %s: Language name, such as "German (Austria)". */
			? sprintf( __( 'Leave out of %s', 'sitechorus' ), $edition->name )
			/* translators: %s: Language name, such as "German (Austria)". */
			: sprintf( __( 'Show in %s', 'sitechorus' ), $edition->name );
	}

	/**
	 * An example language prefix for help texts and placeholders, in a
	 * language the site does not have yet: "/de/" on an English site,
	 * "/en/" on a German one.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @return string
	 */
	public static function example_prefix( ?EditionRegistry $registry = null ): string {
		$taken = array();

		foreach ( ( $registry ?? new EditionRegistry() )->all() as $edition ) {
			$taken[] = strtolower( explode( '-', str_replace( '_', '-', $edition->language ) )[0] );
			$taken[] = (string) $edition->address->prefix;
		}

		foreach ( array( 'de', 'fr', 'es', 'en', 'it', 'nl', 'pt', 'sv' ) as $candidate ) {
			if ( ! in_array( $candidate, $taken, true ) ) {
				return '/' . $candidate . '/';
			}
		}

		return '/xx/';
	}

	/**
	 * The chip of an item left untranslated on purpose, naming its own
	 * language: "Left in English on purpose".
	 *
	 * @param string $language Name of the original's language.
	 * @return string
	 */
	public static function left_in( string $language ): string {
		/* translators: %s: Language name, such as "English". */
		return sprintf( __( 'Left in %s on purpose', 'sitechorus' ), $language );
	}

	/**
	 * The kind of a part, as side by side and What changed label it:
	 * "Title", "Paragraph", "Search title".
	 *
	 * @param string $kind  Segment kind.
	 * @param string $field The field it belongs to, such as `content` or `seo/title`.
	 * @return string
	 */
	public static function part_kind( string $kind, string $field = '' ): string {
		if ( Segment::KIND_FIELD === $kind && str_starts_with( $field, SeoPlugins::FIELD_PREFIX ) ) {
			return str_ends_with( $field, 'description' )
				? ( str_ends_with( $field, '/description' ) ? __( 'Search description', 'sitechorus' ) : __( 'Sharing description', 'sitechorus' ) )
				: ( str_ends_with( $field, '/title' ) ? __( 'Search title', 'sitechorus' ) : __( 'Sharing title', 'sitechorus' ) );
		}

		return match ( $kind ) {
			Segment::KIND_TITLE      => __( 'Title', 'sitechorus' ),
			Segment::KIND_HEADING    => __( 'Heading', 'sitechorus' ),
			Segment::KIND_PARAGRAPH  => __( 'Paragraph', 'sitechorus' ),
			Segment::KIND_LIST_ITEM  => __( 'List item', 'sitechorus' ),
			Segment::KIND_TABLE_CELL => __( 'Table cell', 'sitechorus' ),
			Segment::KIND_QUOTE      => __( 'Quote', 'sitechorus' ),
			Segment::KIND_CAPTION    => __( 'Caption', 'sitechorus' ),
			Segment::KIND_EXCERPT    => __( 'Excerpt', 'sitechorus' ),
			Segment::KIND_SLUG       => __( 'Address', 'sitechorus' ),
			Segment::KIND_IMAGE_TEXT => __( 'Image text', 'sitechorus' ),
			default                  => __( 'Field', 'sitechorus' ),
		};
	}

	/**
	 * What the original changed outside its texts, as What changed labels it.
	 *
	 * @param string $what One of `MarkupChanges`' kinds.
	 * @return string
	 */
	public static function markup_kind( string $what ): string {
		return match ( $what ) {
			MarkupChanges::LINK   => __( 'Link', 'sitechorus' ),
			MarkupChanges::CODE   => __( 'Code', 'sitechorus' ),
			MarkupChanges::IMAGE  => __( 'Image', 'sitechorus' ),
			MarkupChanges::LAYOUT => __( 'Layout', 'sitechorus' ),
			default               => __( 'Element without text', 'sitechorus' ),
		};
	}

	/**
	 * An element without a text, as the editor names its block: "Separator".
	 *
	 * @param string $name A block's name, `core/` left out, or the name of an HTML element or a shortcode.
	 * @return string Empty for one without a name that people know.
	 */
	public static function element( string $name ): string {
		$block = '' === $name ? null : \WP_Block_Type_Registry::get_instance()->get_registered( str_contains( $name, '/' ) ? $name : 'core/' . $name );

		if ( null !== $block && '' !== $block->title ) {
			return $block->title;
		}

		return match ( $name ) {
			'hr'              => __( 'Separator', 'sitechorus' ),
			'form'            => __( 'Form', 'sitechorus' ),
			'video'           => __( 'Video', 'sitechorus' ),
			'iframe', 'embed' => __( 'Embedded content', 'sitechorus' ),
			default           => '',
		};
	}

	/**
	 * A part named in a sentence, with its number among the parts of its
	 * kind: "paragraph 7", "list item 2", "title".
	 *
	 * @param string $kind   Segment kind.
	 * @param string $field  The field it belongs to.
	 * @param int    $number Its number among the parts of its kind, from 1.
	 * @return string
	 */
	public static function part_name( string $kind, string $field, int $number ): string {
		$number = number_format_i18n( $number );

		if ( Segment::KIND_FIELD === $kind && str_starts_with( $field, SeoPlugins::FIELD_PREFIX ) ) {
			return str_ends_with( $field, 'description' )
				? ( str_ends_with( $field, '/description' ) ? __( 'search description', 'sitechorus' ) : __( 'sharing description', 'sitechorus' ) )
				: ( str_ends_with( $field, '/title' ) ? __( 'search title', 'sitechorus' ) : __( 'sharing title', 'sitechorus' ) );
		}

		return match ( $kind ) {
			Segment::KIND_TITLE      => __( 'title', 'sitechorus' ),
			Segment::KIND_EXCERPT    => __( 'excerpt', 'sitechorus' ),
			Segment::KIND_SLUG       => __( 'address', 'sitechorus' ),
			/* translators: %s: Number of the heading. */
			Segment::KIND_HEADING    => sprintf( __( 'heading %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the paragraph. */
			Segment::KIND_PARAGRAPH  => sprintf( __( 'paragraph %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the list item. */
			Segment::KIND_LIST_ITEM  => sprintf( __( 'list item %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the table cell. */
			Segment::KIND_TABLE_CELL => sprintf( __( 'table cell %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the quote. */
			Segment::KIND_QUOTE      => sprintf( __( 'quote %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the caption. */
			Segment::KIND_CAPTION    => sprintf( __( 'caption %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the image text. */
			Segment::KIND_IMAGE_TEXT => sprintf( __( 'image text %s', 'sitechorus' ), $number ),
			/* translators: %s: Number of the field. */
			default                  => sprintf( __( 'field %s', 'sitechorus' ), $number ),
		};//end match
	}

	/**
	 * What the markers of a part stand for, for the sentence that refuses
	 * a text without them: "Keep the markers <1> and </1>; they stand for
	 * the link."
	 *
	 * @param Segment $segment The original part.
	 * @return string Empty when the part has no markers.
	 */
	public static function markers_sentence( Segment $segment ): string {
		$markers = array();
		$kinds   = array();

		foreach ( $segment->placeholders as $placeholder ) {
			$markers = array_merge( $markers, $placeholder->markers() );
			$kinds[] = match ( true ) {
				1 === preg_match( '#^<a[\s>]#i', $placeholder->markup ) => 'link',
				1 === preg_match( '#^<(strong|b|em|i|u|mark|code|span|sup|sub)[\s>]#i', $placeholder->markup ) => 'formatting',
				default => 'content',
			};
		}

		if ( array() === $markers ) {
			return '';
		}

		$list = wp_sprintf_l( '%l', $markers );

		if ( 1 === count( $kinds ) ) {
			return match ( $kinds[0] ) {
				/* translators: %s: Markers such as "<1> and </1>". */
				'link'       => sprintf( __( 'Keep the markers %s; they stand for the link.', 'sitechorus' ), $list ),
				/* translators: %s: Markers such as "<1> and </1>". */
				'formatting' => sprintf( __( 'Keep the markers %s; they stand for the formatting.', 'sitechorus' ), $list ),
				/* translators: %s: Markers such as "<1/>". */
				default      => sprintf( __( 'Keep the markers %s; they stand for content that is not translated.', 'sitechorus' ), $list ),
			};
		}

		/* translators: %s: Markers such as "<1>, </1> and <2/>". */
		return sprintf( __( 'Keep the markers %s; they stand for links, formatting and content that is not translated.', 'sitechorus' ), $list );
	}

	/**
	 * What a translation lost, in plain words for the results of a run: "A
	 * link in 1 part got lost in the translation." Markers are the plugin's
	 * own bookkeeping and never named here; Side by side's help and the
	 * refusal of someone's own text name them, because there the person
	 * sees them.
	 *
	 * @param string $kind  What the part's markers stand for (`Placeholders::kind_of()`), empty when not one thing.
	 * @param int    $parts Parts that lost it; 0 for one part the sentence stands next to ("in this part").
	 * @return string
	 */
	public static function lost_sentence( string $kind, int $parts = 0 ): string {
		if ( 0 === $parts ) {
			return match ( $kind ) {
				Placeholder::KIND_LINK       => __( 'A link in this part got lost in the translation.', 'sitechorus' ),
				Placeholder::KIND_FORMATTING => __( 'The formatting in this part got lost in the translation.', 'sitechorus' ),
				Placeholder::KIND_LINE_BREAK => __( 'A line break in this part got lost in the translation.', 'sitechorus' ),
				Placeholder::KIND_CONTENT    => __( 'Content of this part that stays as it is, such as a shortcode, got lost in the translation.', 'sitechorus' ),
				default                      => __( 'Links or formatting in this part got lost in the translation.', 'sitechorus' ),
			};
		}

		return match ( $kind ) {
			/* translators: %d: Number of parts. */
			Placeholder::KIND_LINK       => sprintf( _n( 'A link in %d part got lost in the translation.', 'Links in %d parts got lost in the translation.', $parts, 'sitechorus' ), $parts ),
			/* translators: %d: Number of parts. */
			Placeholder::KIND_FORMATTING => sprintf( _n( 'The formatting in %d part got lost in the translation.', 'The formatting in %d parts got lost in the translation.', $parts, 'sitechorus' ), $parts ),
			/* translators: %d: Number of parts. */
			Placeholder::KIND_LINE_BREAK => sprintf( _n( 'A line break in %d part got lost in the translation.', 'Line breaks in %d parts got lost in the translation.', $parts, 'sitechorus' ), $parts ),
			/* translators: %d: Number of parts. */
			Placeholder::KIND_CONTENT    => sprintf( _n( 'Content of %d part that stays as it is, such as a shortcode, got lost in the translation.', 'Content of %d parts that stays as it is, such as a shortcode, got lost in the translation.', $parts, 'sitechorus' ), $parts ),
			/* translators: %d: Number of parts. */
			default                      => sprintf( _n( 'Links or formatting in %d part got lost in the translation.', 'Links or formatting in %d parts got lost in the translation.', $parts, 'sitechorus' ), $parts ),
		};
	}

	/**
	 * A translation source by name, for sentences: "WordPress AI", "UnSpar".
	 * People and agents are named as what they are.
	 *
	 * @param string $source Source ID.
	 * @return string Empty for an unknown source.
	 */
	public static function source( string $source ): string {
		if ( ManualSource::ID === $source || '' === $source ) {
			return '';
		}

		if ( AgentSource::ID === $source ) {
			return __( 'a coding agent', 'sitechorus' );
		}

		$found = ( new Registry() )->find( $source );

		return null === $found ? '' : $found->label();
	}

	/**
	 * What a permission (scope) lets a connected tool do, in plain words.
	 *
	 * @param string $scope `read`, `write`, `translate` or `manage`.
	 * @return string
	 */
	public static function scope( string $scope ): string {
		return match ( $scope ) {
			'read'      => __( 'See languages, content and its translation state, settings and activity', 'sitechorus' ),
			'write'     => __( 'Create and link translations', 'sitechorus' ),
			'translate' => __( 'Start and cancel translation runs with any source, including paid ones', 'sitechorus' ),
			'manage'    => __( 'Change languages and settings, and manage connected tools', 'sitechorus' ),
			default     => $scope,
		};
	}

	/**
	 * Short name of a permission, for lists.
	 *
	 * @param string $scope `read`, `write`, `translate` or `manage`.
	 * @return string
	 */
	public static function scope_name( string $scope ): string {
		return match ( $scope ) {
			'read'      => __( 'Read', 'sitechorus' ),
			'write'     => __( 'Write', 'sitechorus' ),
			'translate' => __( 'Translate', 'sitechorus' ),
			'manage'    => __( 'Manage', 'sitechorus' ),
			default     => $scope,
		};
	}

	/**
	 * A time for people, in the site's time zone.
	 *
	 * @param string|null $iso      ISO 8601 time, null for never.
	 * @param string      $fallback Text for no time.
	 * @return string
	 */
	public static function time( ?string $iso, string $fallback = '' ): string {
		$timestamp = null === $iso ? false : strtotime( $iso );

		if ( false === $timestamp ) {
			return '' === $fallback ? __( 'Never', 'sitechorus' ) : $fallback;
		}

		return (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $timestamp );
	}

	/**
	 * A time of day for people, in the site's time zone: "14:20".
	 *
	 * @param string|null $iso ISO 8601 time.
	 * @return string
	 */
	public static function time_of_day( ?string $iso ): string {
		return (string) wp_date( (string) get_option( 'time_format' ), (int) strtotime( (string) $iso ) );
	}

	/**
	 * Title of a setup checklist step.
	 *
	 * @param string $step `add_language`, `translate`, `switcher` or `go_live`.
	 * @return string
	 */
	public static function setup_step( string $step ): string {
		return match ( $step ) {
			'add_language' => __( 'Add a language', 'sitechorus' ),
			'translate'    => __( 'Translate your content', 'sitechorus' ),
			'switcher'     => __( 'Add the language switcher', 'sitechorus' ),
			'go_live'      => __( 'Go live', 'sitechorus' ),
			default        => $step,
		};
	}

	/**
	 * What kind of thing needs a person, for the meta line of an attention row.
	 *
	 * @param string $kind `outdated`, `decision`, `run_stopped`, `run_failed_items`, `run_paused`, `auto_update_blocked`, `auto_update_stopped`, `auto_translate_blocked`, `auto_translate_stopped`, `ready_to_launch` or `language_files`.
	 * @return string
	 */
	public static function attention_kind( string $kind ): string {
		return match ( $kind ) {
			'outdated'         => __( 'Outdated', 'sitechorus' ),
			'decision'         => __( 'Needs a decision', 'sitechorus' ),
			'run_stopped'      => __( 'Run stopped', 'sitechorus' ),
			'run_failed_items' => __( 'Failed', 'sitechorus' ),
			'run_paused'       => __( 'Paused', 'sitechorus' ),
			'auto_update_blocked' => __( 'Automatic update', 'sitechorus' ),
			'auto_update_stopped' => __( 'Automatic updates stopped', 'sitechorus' ),
			'auto_translate_blocked' => __( 'Automatic translation', 'sitechorus' ),
			'auto_translate_stopped' => __( 'Automatic translation stopped', 'sitechorus' ),
			'notes_changed'    => __( 'Translation notes', 'sitechorus' ),
			'ready_to_launch'  => __( 'Ready to go live', 'sitechorus' ),
			'not_checked'      => __( 'Not checked yet', 'sitechorus' ),
			'language_files'   => __( 'Language files', 'sitechorus' ),
			'scheduled_tasks_off' => __( 'Scheduled tasks', 'sitechorus' ),
			default            => $kind,
		};
	}

	/**
	 * The tone of a "Needs attention" row on the Overview (`ux.md` 1,
	 * principle 5): `bad` for background work that stopped, failures and
	 * decisions (scheduled tasks off, every kind of automatic update or
	 * translation that stopped or could not run, whatever the cause, runs
	 * that stopped or have failed items, and decisions), `info` for paused
	 * runs, which go on by themselves, and `''` for the card's own tone.
	 *
	 * @param string $kind Row kind.
	 * @return string `bad`, `info` or `''`.
	 */
	public static function attention_tone( string $kind ): string {
		return match ( $kind ) {
			'scheduled_tasks_off', 'auto_update_stopped', 'auto_update_blocked', 'auto_translate_stopped', 'auto_translate_blocked', 'run_stopped', 'run_failed_items', 'decision' => 'bad',
			'run_paused' => 'info',
			default      => '',
		};
	}

	/**
	 * Where the language switcher was found, for the setup checklist.
	 *
	 * @param string $kind `header`, `menu`, `elsewhere` or `self` (the person places it).
	 * @return string
	 */
	public static function switcher_place( string $kind ): string {
		return match ( $kind ) {
			'header' => __( 'In the header.', 'sitechorus' ),
			'menu'   => __( 'In a menu.', 'sitechorus' ),
			'self'   => __( 'You place it yourself.', 'sitechorus' ),
			default  => __( 'On your site.', 'sitechorus' ),
		};
	}

	/**
	 * State of WordPress's language files for a language.
	 *
	 * @param string $state `installed`, `missing` or `built_in` (English, United States).
	 * @return string
	 */
	public static function language_files( string $state ): string {
		return match ( $state ) {
			'missing' => __( 'WordPress language files are not installed.', 'sitechorus' ),
			default   => __( 'WordPress language files are installed.', 'sitechorus' ),
		};
	}

	/**
	 * An address as people read it: without the scheme, such as
	 * "example.com/en/".
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function readable_address( string $url ): string {
		$readable = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url );

		return '' === $readable ? $url : $readable;
	}

	/**
	 * An address of the site without its host, as sentences name it next to
	 * another one: "…/at/contact/".
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function short_address( string $url ): string {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return '…' . ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Where a language lives and whether visitors see it, as one sentence:
	 * "English, hidden at /en/." or "English, live at example.co.uk."
	 *
	 * @param Edition $edition Language.
	 * @return string
	 */
	public static function address_summary( Edition $edition ): string {
		$address = self::address( $edition->address );

		if ( EditionAddress::ROOT === $edition->address->mode ) {
			return $edition->is_live()
				/* translators: %s: Language name. */
				? sprintf( __( '%s, live at the site address.', 'sitechorus' ), $edition->name )
				/* translators: %s: Language name. */
				: sprintf( __( '%s, hidden at the site address.', 'sitechorus' ), $edition->name );
		}

		return $edition->is_live()
			/* translators: 1: Language name, 2: Address, such as "/en/" or "example.co.uk". */
			? sprintf( __( '%1$s, live at %2$s.', 'sitechorus' ), $edition->name, $address )
			/* translators: 1: Language name, 2: Address, such as "/en/" or "example.co.uk". */
			: sprintf( __( '%1$s, hidden at %2$s.', 'sitechorus' ), $edition->name, $address );
	}

	/**
	 * Where a new language will be, for the add dialog: "English will be at
	 * example.com/en/, hidden until you go live."
	 *
	 * @param string $name    Language name.
	 * @param string $address Readable address.
	 * @return string
	 */
	public static function new_address_summary( string $name, string $address ): string {
		/* translators: 1: Language name, 2: Address, such as "example.com/en/". */
		return sprintf( __( '%1$s will be at %2$s, hidden until you go live.', 'sitechorus' ), $name, $address );
	}

	/**
	 * Number of pages and posts, and of categories and tags.
	 *
	 * @param int $posts Posts of every translatable type.
	 * @param int $terms Terms of every translatable taxonomy.
	 * @return string
	 */
	public static function content_counts( int $posts, int $terms ): string {
		return sprintf(
			/* translators: 1: Number of pages and posts, such as "48 pages and posts", 2: Number of categories and tags. */
			__( '%1$s, %2$s.', 'sitechorus' ),
			/* translators: %s: Number of pages and posts. */
			sprintf( _n( '%s page or post', '%s pages and posts', $posts, 'sitechorus' ), number_format_i18n( $posts ) ),
			/* translators: %s: Number of categories and tags. */
			sprintf( _n( '%s category or tag', '%s categories and tags', $terms, 'sitechorus' ), number_format_i18n( $terms ) )
		);
	}

	/**
	 * A number of terms by the name WordPress has for their kind: "4
	 * categories", "1 tag".
	 *
	 * @param int    $count    Number.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	public static function counted_terms( int $count, string $taxonomy ): string {
		$object = get_taxonomy( $taxonomy );
		$single = false !== $object && is_string( $object->labels->singular_name ?? null ) ? $object->labels->singular_name : $taxonomy;

		return sprintf(
			/* translators: 1: Number, 2: Kind of archive as WordPress names it, such as "categories". */
			__( '%1$s %2$s', 'sitechorus' ),
			number_format_i18n( $count ),
			mb_strtolower( 1 === $count ? $single : self::content_type( 'term', $taxonomy ) )
		);
	}

	/**
	 * Content type of a coverage row, in plural: "Pages", "Posts", "Categories".
	 *
	 * @param string $kind `post` or `term`.
	 * @param string $type Post type or taxonomy.
	 * @return string
	 */
	public static function content_type( string $kind, string $type ): string {
		$object = 'term' === $kind ? get_taxonomy( $type ) : get_post_type_object( $type );

		return false !== $object && null !== $object && is_string( $object->labels->name ?? null ) ? $object->labels->name : $type;
	}

	/**
	 * The word of an activity kind, as its chip and filter show it.
	 *
	 * @param string $kind Kind, a key of `ActivityLog::KINDS` or `other`.
	 * @return string
	 */
	public static function activity_kind( string $kind ): string {
		return match ( $kind ) {
			'languages'      => __( 'Languages', 'sitechorus' ),
			'translations'   => __( 'Translations', 'sitechorus' ),
			'runs'           => __( 'Runs', 'sitechorus' ),
			'settings'       => __( 'Settings', 'sitechorus' ),
			'tools'          => __( 'Tools', 'sitechorus' ),
			'search_engines' => __( 'Search engines', 'sitechorus' ),
			default          => __( 'Other', 'sitechorus' ),
		};
	}

	/**
	 * Who did what an activity entry records: the person, or the connected
	 * tool by name and device ("sitechorus CLI on lena-macbook"), "WP-CLI"
	 * for the trusted command line, and "SiteChorus" for its own background
	 * work and for an automatic run (an automatic update or an automatic
	 * translation of new pages and posts).
	 *
	 * @param array<string,mixed> $entry Entry as `GET /activity` lists it.
	 * @return string
	 */
	public static function activity_actor( array $entry ): string {
		$client = is_string( $entry['client'] ?? null ) ? $entry['client'] : '';

		if ( '' !== $client ) {
			return self::tool( $client, is_string( $entry['connection'] ?? null ) ? $entry['connection'] : '' );
		}

		// An automatic run is SiteChorus's doing; its first line names the person who turned it on.
		if ( 'automatic' === ( $entry['channel'] ?? '' ) ) {
			return __( 'SiteChorus', 'sitechorus' );
		}

		$user = (int) ( $entry['user_id'] ?? 0 ) > 0 ? get_userdata( (int) $entry['user_id'] ) : false;

		if ( false !== $user ) {
			return $user->display_name;
		}

		return match ( $entry['channel'] ?? '' ) {
			'cli'   => __( 'WP-CLI', 'sitechorus' ),
			'api'   => __( 'A connected tool', 'sitechorus' ),
			'admin' => __( 'A removed user', 'sitechorus' ),
			default => __( 'SiteChorus', 'sitechorus' ),
		};
	}

	/**
	 * Where an activity entry came from, as its "Through" names it.
	 *
	 * @param string $channel Stored channel: `admin`, `cli`, `api`, `system` or `automatic`.
	 * @return string
	 */
	public static function channel( string $channel ): string {
		return match ( $channel ) {
			'admin'     => __( 'the admin', 'sitechorus' ),
			'cli'       => __( 'WP-CLI', 'sitechorus' ),
			'api'       => __( 'a connected tool or an application password', 'sitechorus' ),
			'system'    => __( 'SiteChorus in the background', 'sitechorus' ),
			'automatic' => __( 'an automatic run', 'sitechorus' ),
			default     => $channel,
		};
	}

	/**
	 * An activity entry as one sentence that starts with who did it: "Lena
	 * Hartmann added the language English (en)." The stored sentence starts
	 * with its verb; its first letter is lowered after the name. An
	 * automatic run's start is stored as the run's title, and the person
	 * who turned it on follows: "Automatic update of "Pricking out" in
	 * German with WordPress AI (turned on by Lena Hartmann)."
	 *
	 * @param array<string,mixed> $entry Entry as `GET /activity` lists it.
	 * @return string
	 */
	public static function activity_sentence( array $entry ): string {
		$message = trim( (string) ( $entry['message'] ?? '' ) );

		if ( 'automatic' === ( $entry['channel'] ?? '' ) && 'run_started' === ( $entry['action'] ?? '' ) ) {
			$name = self::starter_name( array( 'user' => (int) ( $entry['user_id'] ?? 0 ) ) );

			return '' === $name
				? $message
				/* translators: 1: Run title, such as "Automatic update of "Pricking out" in German with WordPress AI", 2: Name of the person who turned automatic updates or translations on. */
				: sprintf( __( '%1$s (turned on by %2$s).', 'sitechorus' ), rtrim( $message, '.' ), $name );
		}

		// A run's line names the translation source that did the work: "UnSpar translated …",
		// a refusal names the service that refused: "IndexNow refused …", and a repair names
		// the post or term: "The post "Pricking out" had two languages. …", unless it moved
		// the object out of the language visitors saw: "Lena moved the post …".
		$moved = 'extra_language_removed' === ( $entry['action'] ?? null ) && isset( $entry['details']['from'], $entry['details']['to'] ) && $entry['details']['from'] !== $entry['details']['to'];

		if ( 'source' === ( $entry['details']['subject'] ?? null ) || ( ! $moved && in_array( $entry['action'] ?? null, array( 'search_engines_refused', 'extra_language_removed' ), true ) ) ) {
			return $message;
		}

		$first  = mb_substr( $message, 0, 1 );
		$second = mb_substr( $message, 1, 1 );

		// Lower the verb, never a name or an abbreviation ("UnSpar", "SEO").
		if ( '' !== $second && mb_strtolower( $second ) === $second ) {
			$message = mb_strtolower( $first ) . mb_substr( $message, 1 );
		}

		/* translators: 1: Who did it, such as "Lena Hartmann" or "sitechorus CLI on lena-macbook", 2: What they did, a sentence starting with its verb. */
		return sprintf( __( '%1$s %2$s', 'sitechorus' ), self::activity_actor( $entry ), $message );
	}

	/**
	 * Language names as one phrase: "English", "English and French",
	 * "English, French and Dutch".
	 *
	 * @param string[] $names Names.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	public static function language_list( array $names ): string {
		return array() === $names ? '' : wp_sprintf_l( '%l', $names );
	}

	/**
	 * Language names as alternatives, nearest first: "German", "German
	 * (Austria) or German", "German (Switzerland), German (Austria) or
	 * German". For the languages a page may come from or stay in.
	 *
	 * @param string[] $names Names.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	public static function language_alternatives( array $names ): string {
		return self::alternatives( $names );
	}

	/**
	 * Names as alternatives: "WordPress AI", "WordPress AI or DeepL",
	 * "WordPress AI, DeepL or UnSpar".
	 *
	 * @param string[] $names Names.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	public static function alternatives( array $names ): string {
		if ( count( $names ) < 2 ) {
			return $names[0] ?? '';
		}

		$last = (string) array_pop( $names );

		/* translators: 1: Names separated by commas, such as "German (Austria)" or "WordPress AI, DeepL", 2: The last name, such as "German" or "UnSpar". */
		return sprintf( __( '%1$s or %2$s', 'sitechorus' ), implode( wp_get_list_item_separator(), $names ), $last );
	}

	/**
	 * The chip of a run item's status (`ux.md` 5.12): its tone and word.
	 *
	 * @param string $status Item status.
	 * @return array{0:string,1:string}
	 */
	public static function item_status( string $status ): array {
		return match ( $status ) {
			'running'           => array( 'info', __( 'Translating', 'sitechorus' ) ),
			'done'              => array( 'ok', __( 'Done', 'sitechorus' ) ),
			'kept_for_decision' => array( 'bad', __( 'Kept for a decision', 'sitechorus' ) ),
			'pending_update'    => array( 'info', __( 'Update waiting', 'sitechorus' ) ),
			'left_outdated'     => array( 'warn', __( 'Left outdated', 'sitechorus' ) ),
			'skipped'           => array( 'idle', __( 'Skipped', 'sitechorus' ) ),
			'failed'            => array( 'bad', __( 'Failed', 'sitechorus' ) ),
			'cancelled'         => array( 'idle', __( 'Stopped', 'sitechorus' ) ),
			default             => array( 'idle', __( 'Waiting', 'sitechorus' ) ),
		};
	}

	/**
	 * A run's status as a tone and a word for sentences, such as the
	 * personal data export's "Done. 1 of 2 done, 1 failed.": a run that is
	 * done with failed items is amber, never green. Its chip says what
	 * failed instead (`run_chip()`).
	 *
	 * @param string $status Run status.
	 * @param int    $failed Items that failed.
	 * @return array{0:string,1:string}
	 */
	public static function run_status( string $status, int $failed = 0 ): array {
		return match ( $status ) {
			'running'   => array( 'info', __( 'Running', 'sitechorus' ) ),
			'done'      => array( $failed > 0 ? 'warn' : 'ok', __( 'Done', 'sitechorus' ) ),
			'cancelled' => array( 'idle', __( 'Stopped', 'sitechorus' ) ),
			'failed'    => array( 'bad', __( 'Failed', 'sitechorus' ) ),
			default     => array( 'info', __( 'Waiting to start', 'sitechorus' ) ),
		};
	}

	/**
	 * The chip of a run, on the Job screen and in the list of runs: the
	 * tone and word of its status (`run_status()`), except that a run done
	 * with failed items never reads as done. Its chip says how many items
	 * failed, in the problem colour: "1 failed".
	 *
	 * @param string $status Run status.
	 * @param int    $failed Items that failed.
	 * @return array{0:string,1:string}
	 */
	public static function run_chip( string $status, int $failed = 0 ): array {
		if ( 'done' === $status && $failed > 0 ) {
			/* translators: %s: Number of items that failed. */
			return array( 'bad', sprintf( _n( '%s failed', '%s failed', $failed, 'sitechorus' ), number_format_i18n( $failed ) ) );
		}

		return self::run_status( $status, $failed );
	}

	/**
	 * Who started a run and from where: "Lena Hartmann, in the admin",
	 * "Lena Hartmann, sitechorus CLI on lena-macbook", "Lena Hartmann, with
	 * an application password", "WP-CLI", or for an automatic run (an
	 * automatic update or an automatic translation of new pages and posts)
	 * "Automatically (turned on by Lena Hartmann)".
	 *
	 * @param array<string,mixed> $by The run's `by`: `user`, `channel`, `client`, `connection`.
	 * @return string
	 */
	public static function run_starter( array $by ): string {
		$name    = self::starter_name( $by );
		$channel = is_string( $by['channel'] ?? null ) ? $by['channel'] : '';

		if ( 'automatic' === $channel ) {
			return '' === $name
				? __( 'Automatically', 'sitechorus' )
				/* translators: %s: Name of the person who turned automatic updates or translations on. */
				: sprintf( __( 'Automatically (turned on by %s)', 'sitechorus' ), $name );
		}

		$where = match ( true ) {
			is_string( $by['client'] ?? null ) => self::tool( (string) $by['client'], is_string( $by['connection'] ?? null ) ? $by['connection'] : '' ),
			'cli' === $channel                 => __( 'WP-CLI', 'sitechorus' ),
			'system' === $channel              => __( 'SiteChorus', 'sitechorus' ),
			'api' === $channel                 => __( 'with an application password', 'sitechorus' ),
			default                            => __( 'in the admin', 'sitechorus' ),
		};

		/* translators: 1: Person's name, 2: Where the run was started, such as "in the admin". */
		return '' === $name ? $where : sprintf( __( '%1$s, %2$s', 'sitechorus' ), $name, $where );
	}

	/**
	 * The name of the person a run or its entry belongs to, empty when
	 * they no longer exist.
	 *
	 * @param array<string,mixed> $by The run's `by`, with the user ID in `user`.
	 * @return string
	 */
	public static function starter_name( array $by ): string {
		$user = is_int( $by['user'] ?? null ) && $by['user'] > 0 ? get_userdata( $by['user'] ) : false;

		return false === $user ? '' : $user->display_name;
	}

	/**
	 * A connected tool by name, with its device when the login named one:
	 * "sitechorus CLI on lena-macbook".
	 *
	 * @param string $client_id     Client ID.
	 * @param string $connection_id Connection ID.
	 * @return string
	 */
	private static function tool( string $client_id, string $connection_id ): string {
		static $names = array();

		$key = $client_id . '/' . $connection_id;

		if ( isset( $names[ $key ] ) ) {
			return $names[ $key ];
		}

		$names[ $key ] = self::tool_name( $client_id, $connection_id );

		return $names[ $key ];
	}

	/**
	 * A connected tool's name with its device, read from the clients and
	 * connections.
	 *
	 * @param string $client_id     Client ID.
	 * @param string $connection_id Connection ID.
	 * @return string
	 */
	private static function tool_name( string $client_id, string $connection_id ): string {
		$client     = ( new Clients() )->find( $client_id );
		$name       = null === $client ? __( 'A connected tool', 'sitechorus' ) : $client->name;
		$connection = '' === $connection_id ? null : ( new OAuthConnectionsTable() )->find( $connection_id );

		/* translators: 1: Tool name, such as "sitechorus CLI", 2: Device name. */
		return null === $connection || '' === $connection->name || $connection->name === $name ? $name : sprintf( __( '%1$s on %2$s', 'sitechorus' ), $name, $connection->name );
	}

	/**
	 * An amount in a source's unit: "9,800 words", "4 credits".
	 *
	 * @param float|int $amount Amount.
	 * @param string    $unit   Unit as the source names it.
	 * @return string
	 */
	public static function amount( float|int $amount, string $unit ): string {
		$number = number_format_i18n( $amount, floor( (float) $amount ) === (float) $amount ? 0 : 2 );

		return match ( $unit ) {
			/* translators: %s: Number of words. */
			'words'      => sprintf( _n( '%s word', '%s words', (int) $amount, 'sitechorus' ), $number ),
			/* translators: %s: Number of characters. */
			'characters' => sprintf( _n( '%s character', '%s characters', (int) $amount, 'sitechorus' ), $number ),
			/* translators: %s: Number of credits. */
			'credits'    => sprintf( _n( '%s credit', '%s credits', (int) ceil( (float) $amount ), 'sitechorus' ), $number ),
			default      => trim( $number . ' ' . $unit ),
		};
	}

	/**
	 * A post or term named in a sentence by its title, with its kind where
	 * that helps: "the page "Contact"", "the category "Garden"", ""Hammer"
	 * (Product)". Falls back to "post 12" when it has no title or is gone.
	 *
	 * @param ObjectRef $ref Post or term.
	 * @return string
	 */
	public static function object( ObjectRef $ref ): string {
		if ( $ref->is_post() ) {
			$post  = get_post( $ref->id );
			$type  = $post instanceof WP_Post ? $post->post_type : '';
			$title = $post instanceof WP_Post ? self::plain_text( $post->post_title ) : '';
			$kind  = $post instanceof WP_Post ? get_post_type_object( $type ) : null;
		} else {
			$term  = get_term( $ref->id );
			$type  = $term instanceof WP_Term ? $term->taxonomy : '';
			$title = $term instanceof WP_Term ? self::plain_text( $term->name ) : '';
			$kind  = $term instanceof WP_Term ? get_taxonomy( $type ) : null;
		}

		if ( '' === $title ) {
			return $ref->label();
		}

		$singular = is_object( $kind ) && is_string( $kind->labels->singular_name ?? null ) ? $kind->labels->singular_name : $type;

		return match ( $type ) {
			/* translators: %s: Title of the post. */
			'post'     => sprintf( __( 'the post "%s"', 'sitechorus' ), $title ),
			/* translators: %s: Title of the page. */
			'page'     => sprintf( __( 'the page "%s"', 'sitechorus' ), $title ),
			/* translators: %s: Name of the category. */
			'category' => sprintf( __( 'the category "%s"', 'sitechorus' ), $title ),
			/* translators: %s: Name of the tag. */
			'post_tag' => sprintf( __( 'the tag "%s"', 'sitechorus' ), $title ),
			/* translators: 1: Title, 2: Kind of content as WordPress names it, such as "Product". */
			default    => sprintf( __( '"%1$s" (%2$s)', 'sitechorus' ), $title, $singular ),
		};
	}

	/**
	 * A post or term named by its title alone, in quotes: "\"Contact\"".
	 * Falls back to "post 12" when it has no title or is gone.
	 *
	 * @param ObjectRef $ref Post or term.
	 * @return string
	 */
	public static function title( ObjectRef $ref ): string {
		if ( $ref->id < 1 ) {
			return $ref->label();
		}

		if ( $ref->is_post() ) {
			$post  = get_post( $ref->id );
			$title = $post instanceof WP_Post ? self::plain_text( $post->post_title ) : '';
		} else {
			$term  = get_term( $ref->id );
			$title = $term instanceof WP_Term ? self::plain_text( $term->name ) : '';
		}

		/* translators: %s: Title of a page, post, category or tag. */
		return '' === $title ? $ref->label() : sprintf( __( '"%s"', 'sitechorus' ), $title );
	}

	/**
	 * A post's title or a term's name as plain text, without quotes, tags
	 * or HTML entities, for answers that list objects. A loaded object keeps
	 * the title it was loaded with, so a term deleted since is still named.
	 * Null when the object no longer exists. Whether the reader may see it
	 * is the caller's check (`Policy::can_read()`).
	 *
	 * @param ObjectRef|ContentObject $item Post or term, or the object as loaded.
	 * @return string|null
	 */
	public static function plain_title( ObjectRef|ContentObject $item ): ?string {
		if ( $item instanceof ContentObject ) {
			$title = $item->title;
		} elseif ( $item->is_post() ) {
			$post  = $item->id > 0 ? get_post( $item->id ) : null;
			$title = $post instanceof WP_Post ? $post->post_title : null;
		} else {
			$term  = $item->id > 0 ? get_term( $item->id ) : null;
			$title = $term instanceof WP_Term ? $term->name : null;
		}

		return null === $title ? null : self::plain_text( $title );
	}

	/**
	 * A stored title or name as plain text: no tags, no HTML entities
	 * (WordPress stores "&" as "&amp;" when a person without
	 * `unfiltered_html` saves), no surrounding spaces. Plain text goes into
	 * answers of the API, the abilities and WP-CLI as it is; screens escape
	 * it where they print it.
	 *
	 * @param string $title Title or name as stored.
	 * @return string
	 */
	public static function plain_text( string $title ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * A language by its name, for sentences: "German"; its ID when it is
	 * not one of the site's languages.
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	public static function language( string $edition ): string {
		return ( new EditionRegistry() )->find( $edition )->name ?? $edition;
	}

	/**
	 * A translation named by its language and its original: "the German
	 * translation of \"About\"".
	 *
	 * @param int    $source_id The original's post ID.
	 * @param string $edition   Edition ID of the translation.
	 * @return string
	 */
	public static function translation_of( int $source_id, string $edition ): string {
		/* translators: 1: Language name, such as "German", 2: Title of the original in quotes, such as ""About"". */
		return sprintf( __( 'the %1$s translation of %2$s', 'sitechorus' ), self::language( $edition ), self::title( ObjectRef::post( $source_id ) ) );
	}

	/**
	 * A setting named in "Changed …": "the glossary", "who can translate".
	 *
	 * @param string $field Field of the settings, as `GET /settings` names it, or `translatable_types` for both lists of what is translated.
	 * @return string
	 */
	public static function setting( string $field ): string {
		return match ( $field ) {
			'delete_data_on_uninstall'           => __( 'whether deleting SiteChorus deletes its data', 'sitechorus' ),
			'translatable_post_types'            => __( 'which content is translated', 'sitechorus' ),
			'translatable_taxonomies'            => __( 'which categories and tags are translated', 'sitechorus' ),
			'translatable_types'                 => __( 'which content, categories and tags are translated', 'sitechorus' ),
			'untranslated_post_types'            => __( 'which content stays in its own language', 'sitechorus' ),
			'untranslated_taxonomies'            => __( 'which categories and tags stay in their own language', 'sitechorus' ),
			'untranslated_types'                 => __( 'which content, categories and tags stay in their own language', 'sitechorus' ),
			'glossary'                           => __( 'the glossary', 'sitechorus' ),
			'translation_notes'                  => __( 'the translation notes', 'sitechorus' ),
			'translatable_meta_keys'             => __( 'which custom fields are translated', 'sitechorus' ),
			'copied_meta_keys'                   => __( 'which custom fields are copied into translations', 'sitechorus' ),
			'ignored_meta_keys'                  => __( 'which custom fields are left alone', 'sitechorus' ),
			'run_paid_jobs_without_confirmation' => __( 'whether paid runs need a confirmation', 'sitechorus' ),
			'bases'                              => __( 'the words in addresses', 'sitechorus' ),
			'x_default'                          => __( 'the default version for search engines', 'sitechorus' ),
			'indexnow'                           => __( 'whether search engines are told about changes (IndexNow)', 'sitechorus' ),
			'market_page_post_types'             => __( 'which kinds of pages market languages show as market pages', 'sitechorus' ),
			'market_page_taxonomies'             => __( 'which archives of categories and tags market languages show', 'sitechorus' ),
			'suggestion'                         => __( 'the language suggestion', 'sitechorus' ),
			'setup'                              => __( 'the answers of the setup checklist', 'sitechorus' ),
			'roles'                              => __( 'who can translate', 'sitechorus' ),
			'sources'                            => __( 'the translation sources', 'sitechorus' ),
			'keep_activity'                      => __( 'how long activity is kept', 'sitechorus' ),
			'keep_old_change_records'            => __( 'how long old change records are kept', 'sitechorus' ),
			default                              => __( 'other settings', 'sitechorus' ),
		};//end match
	}

	/**
	 * A field of a language named in "Changed …": "how German is updated",
	 * "the address of German".
	 *
	 * @param string $field    Field of the language, as `GET /editions` names it.
	 * @param string $language Language name.
	 * @return string
	 */
	public static function edition_field( string $field, string $language ): string {
		return match ( $field ) {
			/* translators: %s: Language name. */
			'name'             => sprintf( __( 'the name of %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'native_name'      => sprintf( __( 'the name of %s in its own language', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'language'         => sprintf( __( 'the language tag of %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'locale'           => sprintf( __( 'which WordPress language files %s uses', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'fallback_locale'  => sprintf( __( 'which WordPress language files %s falls back to', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'direction'        => sprintf( __( 'the writing direction of %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'address'          => sprintf( __( 'the address of %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'fallback_edition' => sprintf( __( 'the language %s falls back to', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'state'            => sprintf( __( 'whether visitors see %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'flag'             => sprintf( __( 'the flag of %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'market'           => sprintf( __( 'the region and market of %s', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'content_policy'   => sprintf( __( 'what %s shows where content is not translated', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'update_rule'      => sprintf( __( 'how %s is updated', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			'order'            => sprintf( __( 'the position of %s in lists', 'sitechorus' ), $language ),
			/* translators: %s: Language name. */
			default            => sprintf( __( 'other settings of %s', 'sitechorus' ), $language ),
		};//end match
	}

	/**
	 * A word count that is an estimate, rounded the way people say it from
	 * 1,000 on: "about 793 words", "about 9,800 words". Exact counts are
	 * written without "about" (`amount()`).
	 *
	 * @param int $words Words counted.
	 * @return string
	 */
	public static function about_words( int $words ): string {
		$rounded = self::rounded( $words );

		/* translators: %s: Number of words, rounded. */
		return sprintf( _n( 'about %s word', 'about %s words', $rounded, 'sitechorus' ), number_format_i18n( $rounded ) );
	}

	/**
	 * The words an update sends, which are only the parts that changed,
	 * rounded the way people say it: "about 40 words that changed".
	 *
	 * @param int $words Words counted.
	 * @return string
	 */
	public static function about_changed_words( int $words ): string {
		$rounded = self::rounded( $words );

		/* translators: %s: Number of words, rounded. */
		return sprintf( _n( 'about %s word that changed', 'about %s words that changed', $rounded, 'sitechorus' ), number_format_i18n( $rounded ) );
	}

	/**
	 * A character count that is an estimate, rounded the way people say it:
	 * "about 61,000 characters".
	 *
	 * @param int $characters Characters counted.
	 * @return string
	 */
	public static function about_characters( int $characters ): string {
		$rounded = self::rounded( $characters );

		/* translators: %s: Number of characters, rounded. */
		return sprintf( _n( 'about %s character', 'about %s characters', $rounded, 'sitechorus' ), number_format_i18n( $rounded ) );
	}

	/**
	 * A count rounded to two significant digits from 1,000 on (1,234 →
	 * 1,200, 9,812 → 9,800) and kept as it is below that, so the words of a
	 * page or two read the same in an estimate as in the list (793 stays
	 * 793). Never rounds a count above zero down to zero.
	 *
	 * @param int $count Count.
	 * @return int
	 */
	public static function rounded( int $count ): int {
		if ( $count < 1000 ) {
			return max( 0, $count );
		}

		$step = 10 ** max( 1, (int) floor( log10( $count ) ) - 1 );

		return (int) ( round( $count / $step ) * $step );
	}

	/**
	 * What a run costs, for the Jobs list: its price in the source's unit,
	 * what a source that charges in its own unit (UnSpar's credits) has
	 * charged so far, "Not charged" for a finished run that reserved credits
	 * and was charged none (`Job::uncharged()`), "Your key" for a paid source
	 * that reports no price, "None" for a free one.
	 *
	 * @param array<string,mixed> $job Run as `GET /jobs` describes it.
	 * @return string
	 */
	public static function run_cost( array $job ): string {
		if ( true !== ( $job['paid'] ?? false ) ) {
			return __( 'None', 'sitechorus' );
		}

		$unit = (string) ( $job['unit'] ?? '' );

		if ( is_numeric( $job['cost'] ?? null ) ) {
			return self::amount( (float) $job['cost'], $unit );
		}

		// A finished run that reserved credits and was charged none: the source did not charge it, which is no free start.
		if ( Job::uncharged( true, $unit, (string) ( $job['status'] ?? '' ), (int) ( $job['reserved'] ?? 0 ), (int) ( $job['spent'] ?? 0 ) ) ) {
			return __( 'Not charged', 'sitechorus' );
		}

		// Words are what a source that reports no price counts; any other unit is the provider's own charge.
		if ( '' !== $unit && 'words' !== $unit && is_numeric( $job['spent'] ?? null ) ) {
			return self::amount( (int) $job['spent'], $unit );
		}

		return __( 'Your key', 'sitechorus' );
	}
}
