<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Filtered and sorted pages — the faceted-navigation problem.
 *
 * A shop with five filters and four sort orders turns one category into
 * hundreds of addresses (?orderby=price&filter_color=red&min_price=10…), each
 * a near copy of the category. Left alone, search engines crawl them instead
 * of the real pages and index thin duplicates.
 *
 * What this does, in the order that is safe:
 *
 *   1. Any address carrying a filter or sort parameter is marked
 *      noindex, follow: it stays out of results, and its links (to the
 *      products) still count. The canonical already points at the page
 *      without the parameters, because the canonical is built from the page's
 *      own address, never from the query string.
 *   2. Optionally, robots.txt stops crawlers fetching them at all, which
 *      saves crawl time on a large shop. Off by default: a crawler that is
 *      kept out cannot see the noindex, so a filtered address that is already
 *      indexed would stay indexed (as a bare link) until it is dropped.
 *
 * Pagination (?paged, /page/2/) is never a filter: page two of a category is
 * a real page and keeps its own canonical.
 *
 * @since 2.0.62
 */
class FW_SEO_Facets {

	/**
	 * Parameters that filter or re-order a listing without making a new page.
	 * A trailing * means "any parameter starting with this".
	 */
	const BUILTIN = [
		'orderby', 'order', 'sort', 'sort_by', 'sortby',
		'min_price', 'max_price', 'rating_filter', 'stock_status', 'on_sale',
		'filter_*', 'query_type_*', 'pa_*',
		'per_page', 'product_view', 'add-to-cart',
	];

	public static function init() {
		add_filter( 'fw_seo_robots', [ __CLASS__, '_filter_robots' ], 20, 2 );
	}

	/**
	 * Is the switch on? Read when needed, never at startup (the option-types trap).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return class_exists( 'FW_SEO_Settings' ) && FW_SEO_Settings::flag( 'facets_noindex', true );
	}

	/**
	 * The parameters treated as filters: the built-in ones plus the site's own.
	 *
	 * @param string|null $extra Comma- or space-separated; null reads the setting.
	 *
	 * @return string[]
	 */
	public static function params( $extra = null ) {
		if ( null === $extra ) {
			$extra = class_exists( 'FW_SEO_Settings' ) ? (string) FW_SEO_Settings::get( 'facets_params', '' ) : '';
		}

		$own = [];
		foreach ( preg_split( '/[\s,]+/', (string) $extra ) as $p ) {
			$p = strtolower( trim( $p ) );
			// A parameter name, optionally ending in * — nothing that could
			// break a robots.txt line or a match.
			if ( '' !== $p && preg_match( '/^[a-z0-9_\-\[\]]+\*?$/', $p ) && ! in_array( $p, [ 'paged', 'page', 'p', 'page_id', 's' ], true ) ) {
				$own[] = $p;
			}
		}

		return array_values( array_unique( array_merge( self::BUILTIN, $own ) ) );
	}

	/**
	 * Which of these query keys are filters. Pure: tested without a request.
	 *
	 * @param string[] $keys   The query string's parameter names.
	 * @param string[] $params As params() returns.
	 *
	 * @return string[]
	 */
	public static function matching( array $keys, array $params ) {
		$hit = [];

		foreach ( $keys as $key ) {
			$key = strtolower( (string) $key );

			foreach ( $params as $p ) {
				$prefix = '*' === substr( $p, -1 );

				if ( ( $prefix && 0 === strpos( $key, substr( $p, 0, -1 ) ) ) || ( ! $prefix && $key === $p ) ) {
					$hit[] = $key;
					break;
				}
			}
		}

		return $hit;
	}

	/**
	 * The filter parameters in the current request.
	 *
	 * @return string[]
	 */
	public static function current() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: deciding a robots tag.
		$keys = array_keys( (array) $_GET );

		return $keys ? self::matching( $keys, self::params() ) : [];
	}

	/**
	 * @internal Adds noindex, keeps follow, on a filtered or sorted address.
	 *
	 * @param string[]       $directives
	 * @param FW_SEO_Context $ctx
	 *
	 * @return string[]
	 */
	public static function _filter_robots( $directives, $ctx = null ) {
		if ( is_admin() || ! self::enabled() || ! self::current() ) {
			return $directives;
		}

		return self::apply( (array) $directives );
	}

	/**
	 * noindex in, index out; nofollow is left as the page had it. Pure.
	 *
	 * @param string[] $directives
	 *
	 * @return string[]
	 */
	public static function apply( array $directives ) {
		$out = array_values( array_diff( $directives, [ 'index', 'noindex' ] ) );
		array_unshift( $out, 'noindex' );

		if ( ! in_array( 'nofollow', $out, true ) && ! in_array( 'follow', $out, true ) ) {
			$out[] = 'follow';
		}

		return $out;
	}

	/**
	 * robots.txt lines for "also keep crawlers out". Pure.
	 *
	 * Each parameter gets two lines, one for when it comes first in the query
	 * string and one for when it follows another (?a=1&orderby=…), because
	 * robots.txt patterns match from the start of the path.
	 *
	 * @param string[] $params
	 * @param string   $base   The home path without a trailing slash.
	 *
	 * @return string[]
	 */
	public static function robots_lines( array $params, $base = '' ) {
		$lines = [];

		foreach ( $params as $p ) {
			$name    = '*' === substr( $p, -1 ) ? substr( $p, 0, -1 ) : $p . '=';
			$lines[] = 'Disallow: ' . $base . '/*?' . $name;
			$lines[] = 'Disallow: ' . $base . '/*&' . $name;
		}

		return $lines;
	}
}
