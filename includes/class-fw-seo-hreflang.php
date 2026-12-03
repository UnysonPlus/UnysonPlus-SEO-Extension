<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Language versions — hreflang links for a page that exists in other languages.
 *
 * For sites that keep each language as its own page or on its own domain
 * (example.com/about and example.de/ueber-uns), without a translation plugin.
 * In the SEO box's Advanced tab a page lists its other versions — a language
 * code and an address each — and the head then carries one
 * <link rel="alternate" hreflang> per version, plus one for the page itself,
 * which search engines expect in every set.
 *
 * Every version must list the others back, or search engines ignore the set;
 * the rendered-page checks (FW_SEO_Render_Check::unreturned) report a link
 * that is not returned.
 *
 * When a translation plugin is active it writes these links itself, so this
 * stays out of the way rather than printing a second, conflicting set.
 *
 * @since 2.0.64
 */
class FW_SEO_Hreflang {

	const FIELD = 'hreflang';

	public static function init() {
		add_action( 'fw_seo_collect_head', [ __CLASS__, '_collect' ], 25 );
		add_filter( 'fw_seo_object_tabs', [ __CLASS__, '_tabs' ], 10, 2 );
	}

	/**
	 * Is a translation plugin handling language links already?
	 *
	 * @return bool
	 */
	public static function plugin_handles_it() {
		// The Languages extension (8h) prints hreflang for each translation set itself.
		if ( class_exists( 'FW_Languages' ) && count( FW_Languages::languages() ) > 1 ) {
			return true;
		}
		return function_exists( 'pll_the_languages' ) || defined( 'ICL_SITEPRESS_VERSION' ) || class_exists( 'TRP_Translate_Press' ) || defined( 'WEGLOT_VERSION' );
	}

	/**
	 * A valid hreflang value, or ''. Pure.
	 *
	 * Accepts a language (en), a language and region (en-GB, pt_BR) and
	 * x-default; returns it the way search engines document it.
	 *
	 * @param string $code
	 *
	 * @return string
	 */
	public static function clean_code( $code ) {
		$code = str_replace( '_', '-', trim( (string) $code ) );

		if ( 0 === strcasecmp( $code, 'x-default' ) ) {
			return 'x-default';
		}
		if ( ! preg_match( '/^([a-zA-Z]{2,3})(?:-([a-zA-Z]{4}))?(?:-([a-zA-Z]{2}|\d{3}))?$/', $code, $m ) ) {
			return '';
		}

		return strtolower( $m[1] ) . ( ! empty( $m[2] ) ? '-' . ucfirst( strtolower( $m[2] ) ) : '' ) . ( ! empty( $m[3] ) ? '-' . strtoupper( $m[3] ) : '' );
	}

	/**
	 * The stored list, cleaned: [ [lang, url], … ], one per language. Pure.
	 *
	 * @param mixed $rows As the addable box posts it, or as stored.
	 *
	 * @return array<int, array{lang: string, url: string}>
	 */
	public static function clean_rows( $rows ) {
		$out  = [];
		$seen = [];

		foreach ( (array) $rows as $row ) {
			$row  = (array) $row;
			$lang = self::clean_code( $row['lang'] ?? '' );
			$url  = esc_url_raw( trim( (string) ( $row['url'] ?? '' ) ), [ 'http', 'https' ] );

			if ( '' === $lang || '' === $url || isset( $seen[ $lang ] ) ) {
				continue;
			}
			$seen[ $lang ] = true;
			$out[]         = [ 'lang' => $lang, 'url' => $url ];
		}

		return $out;
	}

	/**
	 * The language of the site itself, as an hreflang code.
	 *
	 * @return string
	 */
	public static function own_code() {
		// Settings → General → Site Language; en_US becomes en-US.
		return self::clean_code( get_locale() );
	}

	/**
	 * The full set for a page: itself first, then its versions. Pure.
	 *
	 * @param string $self_url
	 * @param string $own_code
	 * @param array  $rows     As clean_rows() returns.
	 *
	 * @return array<int, array{lang: string, url: string}>
	 */
	public static function set( $self_url, $own_code, array $rows ) {
		if ( ! $rows ) {
			return [];
		}

		$set = [ [ 'lang' => $own_code, 'url' => $self_url ] ];
		foreach ( $rows as $r ) {
			if ( $r['lang'] !== $own_code ) {
				$set[] = $r;
			}
		}

		return count( $set ) > 1 ? $set : [];
	}

	/**
	 * @internal Adds the links to the head of a singular page.
	 *
	 * @param FW_SEO_Context $ctx
	 */
	public static function _collect( $ctx ) {
		if ( ! $ctx instanceof FW_SEO_Context || ! $ctx->is( FW_SEO_Context::SINGULAR ) || self::plugin_handles_it() ) {
			return;
		}

		$post_id = (int) $ctx->post_id();
		$rows    = $post_id ? self::clean_rows( FW_SEO_Store::get_post( $post_id, self::FIELD ) ) : [];
		$self    = function_exists( 'fw_seo_canonical_url' ) ? fw_seo_canonical_url( $ctx ) : get_permalink( $post_id );

		foreach ( self::set( (string) $self, self::own_code(), $rows ) as $i => $r ) {
			FW_SEO_Head::add( 'hreflang_' . $i, [
				'rel'      => 'alternate',
				'hreflang' => $r['lang'],
				'href'     => $r['url'],
			], 'link', 21 );
		}
	}

	/**
	 * @internal The "Language versions" field, in the Advanced tab of a post's SEO box.
	 *
	 * @param array $tabs
	 * @param int   $post_id
	 *
	 * @return array
	 */
	public static function _tabs( $tabs, $post_id = 0 ) {
		if ( ! $post_id || ! isset( $tabs['advanced']['options'] ) ) {
			return $tabs;
		}

		$desc = self::plugin_handles_it()
			? __( 'Your translation plugin already writes the language links for this site, so these are not used.', 'fw' )
			/* translators: %s: this site's language code, e.g. en-GB */
			: sprintf( __( 'Only if this page exists in other languages as separate pages or sites. Add each version with its language code (de, fr-CA, x-default for a language chooser) and its full address. This page is listed as %s automatically. Each version must list this page back.', 'fw' ), self::own_code() );

		$tabs['advanced']['options']['seo_hreflang'] = [
			'label'           => __( 'Language versions', 'fw' ),
			'desc'            => $desc,
			'type'            => 'addable-box',
			'value'           => [],
			'add-button-text' => __( 'Add a language version', 'fw' ),
			'template'        => '{{= o.lang }} — {{= o.url }}',
			'box-options'     => [
				'lang' => [
					'type'  => 'text',
					'label' => __( 'Language code', 'fw' ),
					'value' => '',
				],
				'url'  => [
					'type'  => 'text',
					'label' => __( 'Address', 'fw' ),
					'value' => '',
				],
			],
		];

		return $tabs;
	}
}
