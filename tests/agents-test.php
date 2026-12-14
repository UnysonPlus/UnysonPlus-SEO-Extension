<?php
/**
 * Contract tests for the AI agents pages (FW_SEO_Agents): HTML to Markdown,
 * and which address a Markdown copy has.
 *
 * Run with:
 *   php wp-cli.phar --path=<install> eval-file \
 *       <install>/wp-content/plugins/unysonplus/framework/extensions/seo/tests/agents-test.php
 */

$base = WP_PLUGIN_DIR . '/unysonplus/framework/extensions/seo';

require_once $base . '/includes/class-fw-seo-agents.php';

class FW_SEO_Agents_T {
	public static $pass = 0;
	public static $fail = 0;
}

function fw_seo_ag_is( $label, $actual, $expected ) {
	if ( $actual === $expected ) {
		FW_SEO_Agents_T::$pass ++;
		printf( "  ok   %s\n", $label );

		return;
	}

	FW_SEO_Agents_T::$fail ++;
	printf( "  FAIL %s\n         expected: %s\n         actual:   %s\n", $label, var_export( $expected, true ), var_export( $actual, true ) );
}

$md = static function ( $html ) {
	return FW_SEO_Agents::to_markdown( $html );
};

/* Markdown ----------------------------------------------------------------- */

fw_seo_ag_is( 'nothing in, nothing out', $md( '  ' ), '' );
fw_seo_ag_is( 'headings', $md( '<h1>One</h1><h3> Three </h3>' ), "# One\n\n### Three" );
fw_seo_ag_is( 'an empty heading is dropped', $md( '<h2> </h2><p>x</p>' ), 'x' );
fw_seo_ag_is( 'paragraphs, with the spaces of the markup collapsed', $md( "<p>One\n   two</p>\n<p>Three</p>" ), "One two\n\nThree" );
fw_seo_ag_is( 'bold, italic and code keep the space around them', $md( '<p>a <strong>b</strong> c <em>d</em>, <code>e</code></p>' ), 'a **b** c *d*, `e`' );
fw_seo_ag_is( 'an icon made of an empty <i> leaves nothing', $md( '<p><i class="fa fa-check"></i> Done</p>' ), 'Done' );
fw_seo_ag_is( 'a link', $md( '<p>See <a href="https://x.test/a">the page</a>.</p>' ), 'See [the page](https://x.test/a).' );
fw_seo_ag_is( 'a link to "#" is only its words', $md( '<p><a href="#">Open</a></p>' ), 'Open' );
fw_seo_ag_is( 'a script link is only its words', $md( '<p><a href="javascript:void(0)">Open</a></p>' ), 'Open' );
fw_seo_ag_is( 'a link with no words is dropped', $md( '<p>a<a href="https://x.test/"><img src="https://x.test/i.png" alt=""></a>b</p>' ), 'ab' );
fw_seo_ag_is( 'a picture with alt text is kept', $md( '<p><img src="https://x.test/i.png" alt="A chart"></p>' ), '![A chart](https://x.test/i.png)' );
fw_seo_ag_is( 'a picture without alt text is decoration', $md( '<p>a <img src="https://x.test/i.png"> b</p>' ), 'a b' );
fw_seo_ag_is( 'scripts, styles and forms are left out', $md( '<style>p{color:red}</style><p>Text</p><script>alert(1)</script><form><input value="x"><button>Send</button></form>' ), 'Text' );
fw_seo_ag_is( 'a list', $md( '<ul><li>One</li><li>Two</li></ul>' ), "- One\n- Two" );
fw_seo_ag_is( 'a numbered list', $md( '<ol><li>One</li><li>Two</li></ol>' ), "1. One\n2. Two" );
fw_seo_ag_is( 'a list inside a list is indented', $md( '<ul><li>One<ul><li>Inner</li></ul></li><li>Two</li></ul>' ), "- One\n  - Inner\n- Two" );
fw_seo_ag_is( 'a quote', $md( '<blockquote><p>Said</p><p>Again</p></blockquote>' ), "> Said\n> \n> Again" );
fw_seo_ag_is( 'preformatted text keeps its lines', $md( "<pre>a\n  b</pre>" ), "```\na\n  b\n```" );
fw_seo_ag_is( 'a line break stays a line break', $md( '<p>One<br>Two</p>' ), "One  \nTwo" );
fw_seo_ag_is( 'a table, first row as its heading', $md( '<table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2 | 3</td></tr></table>' ), "| A | B |\n| --- | --- |\n| 1 | 2 \\| 3 |" );
fw_seo_ag_is( 'wrappers add nothing', $md( '<section><div><div><h2>T</h2><div><p>x</p></div></div></div></section>' ), "## T\n\nx" );
fw_seo_ag_is( 'text beside a block becomes its own paragraph', $md( '<div>Loose<p>Para</p>More</div>' ), "Loose\n\nPara\n\nMore" );
fw_seo_ag_is( 'a card that is one big link stays one link', $md( '<a href="https://x.test/p"><div><h3>Title</h3><p>Words</p></div></a>' ), '[Title Words](https://x.test/p)' );
fw_seo_ag_is( 'entities are decoded', $md( '<p>Fish &amp; chips &#8211; &pound;5</p>' ), 'Fish & chips – £5' );
fw_seo_ag_is( 'text in another script is kept', $md( '<p>Привет, 世界</p>' ), 'Привет, 世界' );

/* Addresses ---------------------------------------------------------------- */

$home = untrailingslashit( home_url( '/' ) );

fw_seo_ag_is( 'a page: its address with .md', FW_SEO_Agents::markdown_url_for( $home . '/pricing/' ), $home . '/pricing.md' );
fw_seo_ag_is( 'a page below another', FW_SEO_Agents::markdown_url_for( $home . '/docs/start/' ), $home . '/docs/start.md' );
fw_seo_ag_is( 'the home page', FW_SEO_Agents::markdown_url_for( $home . '/' ), $home . '/index.md' );
fw_seo_ag_is( 'an address with a query string has none', FW_SEO_Agents::markdown_url_for( $home . '/?p=12' ), '' );
fw_seo_ag_is( 'an address that does not end in .md is not a copy', FW_SEO_Agents::resolve( 'pricing' ), 0 );
fw_seo_ag_is( 'nor is ".md" alone', FW_SEO_Agents::resolve( '.md' ), 0 );
fw_seo_ag_is( 'a page that does not exist has no copy', FW_SEO_Agents::resolve( 'no-such-page-' . wp_rand() . '.md' ), 0 );

printf( "\n%d passed, %d failed\n", FW_SEO_Agents_T::$pass, FW_SEO_Agents_T::$fail );
