<?php
/**
 * An SEO plugin SiteChorus works with.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Seo\IndexabilityAdapter;
use WP_Post;
use WP_Term;

/**
 * One supported SEO plugin (The SEO Framework, Yoast SEO, Rank Math),
 * through its public filters and APIs only. `SeoPlugins` picks the active
 * one once plugins have loaded; an adapter whose plugin lacks an API it
 * needs (`missing()`) stays off and Site Health says so.
 *
 * Besides the robots answers of `IndexabilityAdapter` (the plugin's own
 * `noindex` rules), an adapter makes the plugin's output follow the
 * request edition (`register_hooks()`: sitemaps per edition, canonical and
 * home addresses, robots, Open Graph locales, the WebSite schema and the
 * homepage texts as site texts) and gives its text fields to the sync
 * engine as parts named `seo/<name>`: `title`, `description`, `og_title`,
 * `og_description`, `twitter_title`, `twitter_description`.
 */
interface SeoPlugin extends IndexabilityAdapter {

	/**
	 * Stable ID: `tsf`, `yoast` or `rank-math`.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * The plugin's name.
	 *
	 * @return string
	 */
	public function name(): string;

	/**
	 * The plugin's version.
	 *
	 * @return string
	 */
	public function version(): string;

	/**
	 * The public functions, classes and methods this adapter uses that the
	 * plugin lacks; empty when the adapter can work.
	 *
	 * @return list<string>
	 */
	public function missing(): array;

	/**
	 * Hook the plugin's output; called once, when the adapter is the active one.
	 */
	public function register_hooks(): void;

	/**
	 * The text fields of posts and terms by stable name, in part order.
	 *
	 * @return list<string>
	 */
	public function fields(): array;

	/**
	 * The post meta keys whose changes make tracking recompute a post: the
	 * storage of the text fields.
	 *
	 * @return list<string>
	 */
	public function tracked_meta_keys(): array;

	/**
	 * A post's text fields with a value, by name.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,string>
	 */
	public function read_post( int $post_id ): array;

	/**
	 * Write a post's text fields through the plugin's storage and clear the
	 * plugin's caches for the post. An empty text removes the field.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $values  Texts by field name.
	 */
	public function write_post( int $post_id, array $values ): void;

	/**
	 * A term's text fields with a value, by name.
	 *
	 * @param WP_Term $term Term.
	 * @return array<string,string>
	 */
	public function read_term( WP_Term $term ): array;

	/**
	 * Write a term's text fields through the plugin's storage or API and
	 * clear the plugin's caches for the term. An empty text removes the field.
	 *
	 * @param WP_Term              $term   Term.
	 * @param array<string,string> $values Texts by field name.
	 */
	public function write_term( WP_Term $term, array $values ): void;

	/**
	 * What a new translation of a post gets, in one place: the text fields
	 * become parts (`fields()`); `copied` meta keys (robots settings and
	 * social images) are copied as they are; the primary term of each
	 * taxonomy (meta key `primary_term` followed by the taxonomy) is mapped
	 * to its translation; the `never` keys (custom canonical address,
	 * redirect, focus keyphrase) are never copied.
	 *
	 * @return array{copied:list<string>,primary_term:string,never:list<string>}
	 */
	public function post_copy_rules(): array;

	/**
	 * Give a new term translation the source's settings under the same
	 * rules as posts (robots settings and social images copied, canonical
	 * address, redirect and focus keyphrase never) and the text fields
	 * given.
	 *
	 * @param WP_Term              $source Source term.
	 * @param WP_Term              $copy   New term.
	 * @param array<string,string> $texts  Text fields by name.
	 */
	public function copy_term( WP_Term $source, WP_Term $copy, array $texts ): void;

	/**
	 * The custom canonical address stored for a post or a term's archive,
	 * as stored: one of the keys the copy rules never copy. Empty when the
	 * plugin prints the page's own address.
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function canonical( WP_Post|WP_Term $item ): string;

	/**
	 * The address a post or a term's archive is redirected to, as stored:
	 * one of the keys the copy rules never copy. Empty for none, and when
	 * the plugin keeps its redirects elsewhere.
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function redirect( WP_Post|WP_Term $item ): string;

	/**
	 * The post meta keys of what can take a post out of its versions'
	 * language links, so the SEO check finds those posts with one query per
	 * key: the custom canonical address, the redirect (null when the plugin
	 * stores none with the post) and the robots setting.
	 *
	 * @return array{canonical:string,redirect:string|null,noindex:string}
	 */
	public function language_link_keys(): array;

	/**
	 * Pattern of the plugin's template variables (such as `%%title%%`),
	 * which become protected placeholders in parts; null when it has none.
	 *
	 * @return string|null
	 */
	public function variables(): ?string;

	/**
	 * The plugin's homepage texts as site texts (`sitechorus_translatable_options`
	 * entries `{ key, label }`).
	 *
	 * @return list<array{key:string,label:string}>
	 */
	public function site_texts(): array;
}
