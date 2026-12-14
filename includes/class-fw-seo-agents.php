<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Pages for AI agents: /llms.txt and a Markdown copy of every page.
 *
 * An AI assistant that is asked about a site reads its pages the way a crawler
 * does, and a built page is mostly markup: a few hundred words inside hundreds
 * of kilobytes of HTML. Two things make that cheaper and more accurate.
 *
 * 1. /llms.txt (the llmstxt.org convention): one plain-text list of the site's
 *    pages and recent posts, each with its description, so an agent gets a map
 *    of the site without crawling it.
 *
 * 2. A Markdown copy of each page at the page's own address with ".md" on the
 *    end (/pricing/ -> /pricing.md, the home page -> /index.md). It is the
 *    page's content only: no header, footer, scripts or styles. The page links
 *    to it from its <head>, and /llms.txt links to it.
 *
 * The Markdown copy has its OWN address on purpose. The other way to offer it
 * is to answer the page's address differently when the request asks for
 * Markdown; a page cache in front of the site keeps one copy per address, and
 * could then hand the Markdown to a person's browser.
 *
 * A copy is never offered for a page that search engines are told to leave
 * out (noindex), a password-protected page, or a shop's cart, checkout and
 * account pages. Each copy carries "noindex" and a canonical link to its page,
 * so it cannot compete with the page in search results.
 *
 * Until 2.0.75 /llms.txt was written by the parent theme. The hooks here run
 * just before the theme's, so a site whose theme still has that code gets this
 * one and no doubled lines.
 *
 * Settings are read at request time, never during startup (the option-types
 * trap, see FW_SEO_Redirects).
 *
 * @since 2.0.75
 */
class FW_SEO_Agents {

	/** How long a built list or Markdown copy is kept. A save clears it sooner. */
	const TTL = 43200; // 12 hours

	/** @var int The post whose Markdown copy this request is for. */
	protected static $serving = 0;

	public static function init() {
		// -1: ahead of a theme that still serves its own /llms.txt at 0.
		add_action( 'parse_request', [ __CLASS__, '_route' ], -1 );
		add_action( 'template_redirect', [ __CLASS__, '_serve_markdown' ], -1 );
		add_action( 'wp_head', [ __CLASS__, '_head_link' ], 3 );
		// After the sitemap line (10), before a theme's own pointer (20), which
		// stands down when the file already mentions llms.txt.
		add_filter( 'robots_txt', [ __CLASS__, '_robots' ], 11, 2 );

		add_action( 'save_post', [ __CLASS__, 'flush' ] );
		add_action( 'deleted_post', [ __CLASS__, 'flush' ] );
		add_action( 'update_option_blogdescription', [ __CLASS__, 'flush' ] );
	}

	/** @return bool */
	public static function llms_enabled() {
		return class_exists( 'FW_SEO_Settings' ) && FW_SEO_Settings::flag( 'agents_llms_txt', true );
	}

	/**
	 * Markdown copies need addresses without a query string, so they are off on
	 * a site that uses plain (?p=123) permalinks.
	 *
	 * @return bool
	 */
	public static function markdown_enabled() {
		return class_exists( 'FW_SEO_Settings' )
			&& FW_SEO_Settings::flag( 'agents_markdown', true )
			&& '' !== (string) get_option( 'permalink_structure' );
	}

	// -------------------------------------------------------------------------
	// Which pages
	// -------------------------------------------------------------------------

	/**
	 * Whether a page stays out of /llms.txt and gets no Markdown copy: anything
	 * search engines are told not to index (per page or per type), a
	 * password-protected page, and a shop's cart, checkout and account pages.
	 *
	 * @param mixed $post
	 *
	 * @return bool
	 */
	public static function skip( $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return true;
		}

		if ( 'attachment' === $post->post_type || ! is_post_type_viewable( $post->post_type ) ) {
			return true;
		}

		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( [ 'cart', 'checkout', 'myaccount' ] as $wc_page ) {
				if ( (int) wc_get_page_id( $wc_page ) === (int) $post->ID ) {
					return true;
				}
			}
		}

		if ( function_exists( 'fw_seo_robots' ) && class_exists( 'FW_SEO_Context' ) ) {
			$ctx = FW_SEO_Context::for_post( $post );
			if ( $ctx && in_array( 'noindex', fw_seo_robots( $ctx ), true ) ) {
				return true;
			}
		}

		/**
		 * Leave a page out of /llms.txt and give it no Markdown copy.
		 * (The name is the one the parent theme used, so existing code keeps working.)
		 *
		 * @param bool    $skip
		 * @param WP_Post $post
		 */
		return (bool) apply_filters( 'unysonplus_llms_txt_skip', false, $post );
	}

	/**
	 * The address of a page's Markdown copy, or '' when it has none.
	 *
	 * @param WP_Post|int $post
	 *
	 * @return string
	 */
	public static function markdown_url( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! self::markdown_enabled() || self::skip( $post ) ) {
			return '';
		}

		return self::markdown_url_for( (string) get_permalink( $post ) );
	}

	/**
	 * /pricing/ -> /pricing.md, the home page -> /index.md.
	 *
	 * @param string $permalink
	 *
	 * @return string '' for an address that cannot carry one (a query string).
	 */
	public static function markdown_url_for( $permalink ) {
		if ( '' === $permalink || false !== strpos( $permalink, '?' ) ) {
			return '';
		}

		if ( untrailingslashit( $permalink ) === untrailingslashit( home_url( '/' ) ) ) {
			return home_url( '/index.md' );
		}

		return untrailingslashit( $permalink ) . '.md';
	}

	/**
	 * The page a ".md" address belongs to.
	 *
	 * @param string $request The requested path, without the site's folder or slashes ("pricing.md").
	 *
	 * @return int 0 when there is none, or the page may not have a copy.
	 */
	public static function resolve( $request ) {
		$request = trim( (string) $request, '/' );
		if ( strlen( $request ) < 4 || '.md' !== strtolower( substr( $request, -3 ) ) ) {
			return 0;
		}

		$path = substr( $request, 0, -3 );
		if ( 'index' === $path ) {
			$id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		} else {
			$id = (int) url_to_postid( home_url( '/' . $path . '/' ) );
		}

		$post = $id ? get_post( $id ) : null;
		if ( ! $post || self::skip( $post ) ) {
			return 0;
		}

		// One address per copy: the one the page itself advertises.
		$own = self::markdown_url_for( (string) get_permalink( $post ) );
		if ( '' === $own || 0 !== strcasecmp( untrailingslashit( $own ), untrailingslashit( home_url( '/' . $request ) ) ) ) {
			return 0;
		}

		return (int) $post->ID;
	}

	// -------------------------------------------------------------------------
	// Requests
	// -------------------------------------------------------------------------

	/**
	 * @internal
	 *
	 * @param WP $wp
	 */
	public static function _route( $wp ) {
		$request = isset( $wp->request ) ? trim( (string) $wp->request, '/' ) : '';

		if ( 'llms.txt' === $request ) {
			if ( self::llms_enabled() ) {
				self::send( self::llms_txt(), 'text/plain' );
			}

			return;
		}

		if ( '.md' !== strtolower( substr( $request, -3 ) ) || ! self::markdown_enabled() ) {
			return;
		}

		$id = self::resolve( $request );
		if ( ! $id ) {
			return; // A normal 404.
		}

		// Let WordPress load the page as usual, so its content is built with the
		// same query a visitor's request has; _serve_markdown() then answers.
		$post            = get_post( $id );
		self::$serving   = $id;
		$wp->query_vars  = 'page' === $post->post_type
			? [ 'page_id' => $id ]
			: [ 'p' => $id, 'post_type' => $post->post_type ];
	}

	/**
	 * @internal
	 */
	public static function _serve_markdown() {
		if ( ! self::$serving ) {
			return;
		}

		$post = get_post( self::$serving );
		if ( ! $post || is_404() ) {
			return;
		}

		$cached = get_transient( 'fw_seo_md_' . $post->ID );
		if ( is_array( $cached ) && isset( $cached['at'], $cached['body'] ) && $cached['at'] === $post->post_modified_gmt ) {
			$body = (string) $cached['body'];
		} else {
			$body = self::markdown_for( $post );
			set_transient( 'fw_seo_md_' . $post->ID, [ 'at' => $post->post_modified_gmt, 'body' => $body ], self::TTL );
		}

		self::send( $body, 'text/markdown', (string) get_permalink( $post ) );
	}

	/**
	 * @param string $body
	 * @param string $type
	 * @param string $canonical The page this is a copy of.
	 */
	protected static function send( $body, $type, $canonical = '' ) {
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: ' . $type . '; charset=utf-8' );
			// A copy for agents, not a second page for search results.
			header( 'X-Robots-Tag: noindex' );
			header( 'Cache-Control: public, max-age=3600' );
			if ( '' !== $canonical ) {
				header( 'Link: <' . esc_url_raw( $canonical ) . '>; rel="canonical"' );
			}
		}

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text, built from stripped titles and converted content.
		exit;
	}

	/**
	 * @internal
	 */
	public static function _head_link() {
		if ( ! is_singular() ) {
			return;
		}

		$url = self::markdown_url( get_queried_object() );
		if ( '' !== $url ) {
			echo '<link rel="alternate" type="text/markdown" href="' . esc_url( $url ) . '" />' . "\n";
		}
	}

	/**
	 * @internal
	 *
	 * @param string $output
	 * @param bool   $public
	 *
	 * @return string
	 */
	public static function _robots( $output, $public ) {
		if ( ! $public || ! self::llms_enabled() || false !== stripos( (string) $output, 'llms.txt' ) ) {
			return $output;
		}

		return rtrim( (string) $output ) . "\n\n# AI agents: a plain-text map of this site is at\n# "
			. esc_url_raw( home_url( '/llms.txt' ) ) . "\n";
	}

	/**
	 * Drop what was built, when content changes.
	 *
	 * @param int $post_id
	 */
	public static function flush( $post_id = 0 ) {
		delete_transient( 'fw_seo_llms_txt_0' );
		delete_transient( 'fw_seo_llms_txt_1' );
		if ( is_numeric( $post_id ) && $post_id ) {
			delete_transient( 'fw_seo_md_' . (int) $post_id );
		}
	}

	// -------------------------------------------------------------------------
	// /llms.txt
	// -------------------------------------------------------------------------

	/**
	 * Plain text from a title or description: no tags, entities decoded.
	 *
	 * @param mixed $text
	 *
	 * @return string
	 */
	protected static function plain( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * A description someone WROTE for the page: its SEO description, else its
	 * excerpt. The automatic description is the page's opening words, which on a
	 * built page are often button labels, and would read as noise here.
	 *
	 * @param WP_Post $post
	 *
	 * @return string
	 */
	protected static function written_description( $post ) {
		if ( class_exists( 'FW_SEO_Store' ) && class_exists( 'FW_SEO_Chain' ) && class_exists( 'FW_SEO_Context' )
			&& '' !== trim( (string) FW_SEO_Store::get_post( $post->ID, 'description' ) ) ) {
			$ctx = FW_SEO_Context::for_post( $post );
			if ( $ctx ) {
				$desc = self::plain( FW_SEO_Chain::resolve( 'description', $ctx ) );
				if ( '' !== $desc ) {
					return $desc;
				}
			}
		}

		return has_excerpt( $post ) ? self::plain( get_the_excerpt( $post ) ) : '';
	}

	/**
	 * One list line: "- [Title](address): description".
	 *
	 * @param WP_Post $post
	 * @param bool    $markdown Link to the Markdown copy.
	 *
	 * @return string '' when the page has no title.
	 */
	protected static function llms_line( $post, $markdown ) {
		$title = self::plain( get_the_title( $post ) );
		if ( '' === $title ) {
			return '';
		}

		$url = $markdown ? self::markdown_url_for( (string) get_permalink( $post ) ) : '';
		if ( '' === $url ) {
			$url = (string) get_permalink( $post );
		}
		$desc = self::written_description( $post );

		return '- [' . str_replace( [ '[', ']' ], [ '(', ')' ], $title ) . '](' . $url . ')' . ( '' !== $desc ? ': ' . $desc : '' );
	}

	/**
	 * The /llms.txt body.
	 *
	 * @return string
	 */
	public static function llms_txt() {
		$markdown = self::markdown_enabled();
		$key      = 'fw_seo_llms_txt_' . ( $markdown ? '1' : '0' );
		$cached   = get_transient( $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$name = self::plain( get_bloginfo( 'name' ) );
		$desc = self::plain( get_bloginfo( 'description' ) );

		// The identity description says who is behind the site in a sentence or
		// two, which is what this summary line is for; the tagline is the fallback.
		$about = self::plain( FW_SEO_Settings::get( 'schema_description', '' ) );
		if ( '' !== $about ) {
			$desc = $about;
		}

		$lines   = [];
		$lines[] = '# ' . ( '' !== $name ? $name : home_url( '/' ) );
		if ( '' !== $desc ) {
			$lines[] = '';
			$lines[] = '> ' . $desc;
		}
		$lines[] = '';
		$lines[] = 'URL: ' . home_url( '/' );

		$sections = [
			'Pages'        => get_pages( [ 'sort_column' => 'menu_order,post_title', 'number' => 50 ] ),
			'Recent posts' => get_posts( [ 'numberposts' => 20, 'post_status' => 'publish' ] ),
		];

		foreach ( $sections as $heading => $posts ) {
			$rows = [];
			foreach ( (array) $posts as $post ) {
				if ( self::skip( $post ) ) {
					continue;
				}
				$line = self::llms_line( $post, $markdown );
				if ( '' !== $line ) {
					$rows[] = $line;
				}
			}
			if ( $rows ) {
				$lines[] = '';
				$lines[] = '## ' . $heading;
				$lines   = array_merge( $lines, $rows );
			}
		}

		/**
		 * The whole /llms.txt body, before it is kept and sent.
		 * (The name is the one the parent theme used, so existing code keeps working.)
		 *
		 * @param string $body
		 */
		$body = (string) apply_filters( 'unysonplus_llms_txt', implode( "\n", $lines ) . "\n" );

		set_transient( $key, $body, self::TTL );

		return $body;
	}

	// -------------------------------------------------------------------------
	// A page as Markdown
	// -------------------------------------------------------------------------

	/**
	 * The Markdown copy of a page. Called inside the page's own request, after
	 * WordPress has run its query.
	 *
	 * @param WP_Post $post
	 *
	 * @return string
	 */
	public static function markdown_for( $post ) {
		$html = '';

		if ( have_posts() ) {
			the_post();
			$html = (string) apply_filters( 'the_content', get_the_content() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			rewind_posts();
		}

		$body  = self::to_markdown( $html );
		$title = self::plain( get_the_title( $post ) );
		$head  = [];

		// A built page usually carries its own top heading; a post does not.
		if ( '' !== $title && ! preg_match( '/^# \S/m', $body ) ) {
			$head[] = '# ' . $title;
		}

		$desc = self::written_description( $post );
		if ( '' !== $desc ) {
			$head[] = '> ' . $desc;
		}
		$head[] = 'URL: ' . get_permalink( $post );

		$out = implode( "\n\n", $head ) . "\n\n" . $body . "\n";

		/**
		 * A page's Markdown copy, before it is kept and sent.
		 *
		 * @param string  $out
		 * @param WP_Post $post
		 */
		return (string) apply_filters( 'fw_seo_markdown', $out, $post );
	}

	/** Tags whose content is never text for a reader. */
	const DROP = [ 'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'video', 'audio', 'object', 'embed', 'form', 'input', 'select', 'textarea', 'head', 'link', 'meta' ];

	/** Tags that start a new block. Anything else is read as part of a line. */
	const BLOCK = [ 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav', 'figure', 'figcaption', 'details', 'summary', 'dl', 'dt', 'dd', 'address', 'fieldset', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'pre', 'blockquote', 'table', 'hr', 'body', 'html' ];

	/**
	 * HTML to Markdown: headings, paragraphs, links, lists, quotes, code,
	 * simple tables and images that have alt text. Everything else is read for
	 * its text, and scripts, styles, forms and embeds are left out.
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	public static function to_markdown( $html ) {
		$html = trim( (string) $html );
		if ( '' === $html ) {
			return '';
		}

		if ( ! class_exists( 'DOMDocument' ) ) {
			return self::plain( $html );
		}

		$doc  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$body = $doc->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body ) {
			return self::plain( $html );
		}

		$out = implode( "\n\n", self::blocks( $body ) );

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $out ) );
	}

	/**
	 * The blocks inside a node, in order.
	 *
	 * @param DOMNode $node
	 *
	 * @return string[]
	 */
	protected static function blocks( $node ) {
		$blocks = [];
		$run    = '';
		$flush  = static function () use ( &$blocks, &$run ) {
			$text = self::tidy( $run );
			if ( '' !== $text ) {
				$blocks[] = $text;
			}
			$run = '';
		};

		foreach ( $node->childNodes as $child ) {
			$tag = XML_ELEMENT_NODE === $child->nodeType ? strtolower( $child->nodeName ) : '';

			if ( '' !== $tag && in_array( $tag, self::DROP, true ) ) {
				continue;
			}

			if ( '' === $tag || ! in_array( $tag, self::BLOCK, true ) ) {
				$run .= self::inline( $child );
				continue;
			}

			$flush();

			if ( preg_match( '/^h([1-6])$/', $tag, $h ) ) {
				$text = str_replace( "\n", ' ', self::tidy( self::inline_children( $child ) ) );
				if ( '' !== $text ) {
					$blocks[] = str_repeat( '#', (int) $h[1] ) . ' ' . $text;
				}
			} elseif ( 'ul' === $tag || 'ol' === $tag ) {
				$list = self::items( $child, 'ol' === $tag );
				if ( '' !== $list ) {
					$blocks[] = $list;
				}
			} elseif ( 'pre' === $tag ) {
				$code = trim( $child->textContent, "\r\n" );
				if ( '' !== trim( $code ) ) {
					$blocks[] = "```\n" . $code . "\n```";
				}
			} elseif ( 'blockquote' === $tag ) {
				$inner = implode( "\n\n", self::blocks( $child ) );
				if ( '' !== $inner ) {
					$blocks[] = '> ' . str_replace( "\n", "\n> ", $inner );
				}
			} elseif ( 'table' === $tag ) {
				$table = self::table( $child );
				if ( '' !== $table ) {
					$blocks[] = $table;
				}
			} elseif ( 'hr' === $tag ) {
				$blocks[] = '---';
			} else {
				foreach ( self::blocks( $child ) as $block ) {
					$blocks[] = $block;
				}
			}
		}

		$flush();

		return $blocks;
	}

	/**
	 * A list, with what is nested in an item indented under it.
	 *
	 * @param DOMNode $list
	 * @param bool    $ordered
	 *
	 * @return string
	 */
	protected static function items( $list, $ordered ) {
		$lines = [];
		$n     = 0;

		foreach ( $list->childNodes as $li ) {
			if ( XML_ELEMENT_NODE !== $li->nodeType || 'li' !== strtolower( $li->nodeName ) ) {
				continue;
			}
			$inner = implode( "\n", self::blocks( $li ) );
			if ( '' === $inner ) {
				continue;
			}
			$n++;
			$mark    = $ordered ? $n . '. ' : '- ';
			$lines[] = $mark . str_replace( "\n", "\n" . str_repeat( ' ', strlen( $mark ) ), $inner );
		}

		return implode( "\n", $lines );
	}

	/**
	 * A table whose first row is its heading row.
	 *
	 * @param DOMNode $table
	 *
	 * @return string
	 */
	protected static function table( $table ) {
		$rows = [];

		foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
			$cells = [];
			foreach ( $tr->childNodes as $cell ) {
				if ( XML_ELEMENT_NODE === $cell->nodeType && in_array( strtolower( $cell->nodeName ), [ 'td', 'th' ], true ) ) {
					$cells[] = str_replace( [ "\n", '|' ], [ ' ', '\\|' ], self::tidy( self::inline_children( $cell ) ) );
				}
			}
			if ( $cells ) {
				$rows[] = $cells;
			}
		}

		if ( ! $rows ) {
			return '';
		}

		$width = max( array_map( 'count', $rows ) );
		$out   = [];
		foreach ( $rows as $i => $cells ) {
			$out[] = '| ' . implode( ' | ', array_pad( $cells, $width, '' ) ) . ' |';
			if ( 0 === $i ) {
				$out[] = '|' . str_repeat( ' --- |', $width );
			}
		}

		return implode( "\n", $out );
	}

	/**
	 * @param DOMNode $node
	 *
	 * @return string
	 */
	protected static function inline_children( $node ) {
		$out = '';
		foreach ( $node->childNodes as $child ) {
			$out .= self::inline( $child );
		}

		return $out;
	}

	/**
	 * A node read as part of a line. A line break is kept as \x01 until tidy().
	 *
	 * @param DOMNode $node
	 *
	 * @return string
	 */
	protected static function inline( $node ) {
		if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) {
			return (string) preg_replace( '/\s+/u', ' ', $node->nodeValue );
		}

		if ( XML_ELEMENT_NODE !== $node->nodeType ) {
			return '';
		}

		$tag = strtolower( $node->nodeName );
		if ( in_array( $tag, self::DROP, true ) ) {
			return '';
		}

		if ( 'br' === $tag ) {
			return "\x01";
		}

		if ( 'img' === $tag ) {
			$alt = trim( (string) $node->getAttribute( 'alt' ) );
			$src = self::address( (string) $node->getAttribute( 'src' ) );

			// A picture with no alt text is decoration, and says nothing here.
			return ( '' !== $alt && '' !== $src ) ? '![' . str_replace( [ '[', ']' ], [ '(', ')' ], $alt ) . '](' . $src . ')' : '';
		}

		$inner = self::inline_children( $node );

		// Something that normally starts a block, met inside a line (a card that is one big link).
		if ( in_array( $tag, self::BLOCK, true ) ) {
			return ' ' . $inner . ' ';
		}

		$text = trim( str_replace( "\x01", ' ', $inner ) );

		switch ( $tag ) {
			case 'a':
				$href = self::address( (string) $node->getAttribute( 'href' ) );
				if ( '' === $text ) {
					return '';
				}

				return '' !== $href ? self::pad( $inner, '[' . $text . '](' . $href . ')' ) : $inner;

			case 'strong':
			case 'b':
				return '' !== $text ? self::pad( $inner, '**' . $text . '**' ) : '';

			case 'em':
			case 'i':
				return '' !== $text ? self::pad( $inner, '*' . $text . '*' ) : '';

			case 'code':
			case 'kbd':
				return '' !== $text ? self::pad( $inner, '`' . $text . '`' ) : '';
		}

		return $inner;
	}

	/**
	 * Keep the space that was around some marked-up words outside the marks.
	 *
	 * @param string $raw    The words as found, with their spaces.
	 * @param string $marked The words trimmed and marked.
	 *
	 * @return string
	 */
	protected static function pad( $raw, $marked ) {
		return ( preg_match( '/^\s/u', $raw ) ? ' ' : '' ) . $marked . ( preg_match( '/\s$/u', $raw ) ? ' ' : '' );
	}

	/**
	 * A link or picture address worth keeping: a full address, with a path on
	 * this site made full. Nothing for "#", scripts and inline data.
	 *
	 * @param string $url
	 *
	 * @return string
	 */
	protected static function address( $url ) {
		$url = trim( $url );
		if ( '' === $url || '#' === $url[0] || preg_match( '#^(javascript|data|blob):#i', $url ) ) {
			return '';
		}

		if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
			$home = wp_parse_url( home_url( '/' ) );
			$url  = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' )
				. ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $url;
		}

		return str_replace( [ ' ', '(', ')' ], [ '%20', '%28', '%29' ], $url );
	}

	/**
	 * One block's text: spaces collapsed, line breaks put back.
	 *
	 * @param string $text
	 *
	 * @return string
	 */
	protected static function tidy( $text ) {
		$text = (string) preg_replace( '/[ \t\r\n\x{00a0}]+/u', ' ', (string) $text );
		$text = (string) preg_replace( '/ ?\x01 ?/', "\x01", $text );
		$text = trim( $text, " \x01" );

		return str_replace( "\x01", "  \n", (string) preg_replace( '/\x01+/', "\x01", $text ) );
	}
}
