<?php
/**
 * Contract tests for pasted JSON-LD (FW_SEO_Custom_Schema): reading pasted
 * text, locating errors, and merging into the built graph without duplicates.
 *
 * Run with:
 *   php wp-cli.phar --path=<install> eval-file \
 *       <install>/wp-content/plugins/unysonplus/framework/extensions/seo/tests/custom-schema-test.php
 */

$base = WP_PLUGIN_DIR . '/unysonplus/framework/extensions/seo';

require_once $base . '/includes/class-fw-seo-custom-schema.php';

class FW_SEO_CS_T {
	public static $pass = 0;
	public static $fail = 0;
}

function fw_seo_cs_is( $label, $actual, $expected ) {
	if ( $actual === $expected ) {
		FW_SEO_CS_T::$pass ++;
		printf( "  ok   %s\n", $label );

		return;
	}

	FW_SEO_CS_T::$fail ++;
	printf( "  FAIL %s\n         expected: %s\n         actual:   %s\n", $label, var_export( $expected, true ), var_export( $actual, true ) );
}

$H = 'https://example.test/';

/* Reading ------------------------------------------------------------------- */

$r = FW_SEO_Custom_Schema::parse( '' );
fw_seo_cs_is( 'empty text is fine and has no records', [ $r['ok'], $r['nodes'] ], [ true, [] ] );

$r = FW_SEO_Custom_Schema::parse( '{"@context":"https://schema.org","@type":"Hotel","name":"A"}' );
fw_seo_cs_is( 'bare JSON object', [ $r['ok'], $r['nodes'] ], [ true, [ [ '@type' => 'Hotel', 'name' => 'A' ] ] ] );

$r = FW_SEO_Custom_Schema::parse( "<!-- note: it's \"quoted\" -->\n<script type=\"application/ld+json\">\n{\"@context\":\"https://schema.org\",\"@graph\":[{\"@type\":\"A\",\"@id\":\"x\"},{\"@type\":\"B\"}]}\n</script>\n<script type='application/ld+json'>[{\"@type\":\"C\"}]</script>" );
fw_seo_cs_is( 'script blocks, a comment, @graph and a list', array_column( $r['nodes'], '@type' ), [ 'A', 'B', 'C' ] );

$r = FW_SEO_Custom_Schema::parse( '<script>alert(1)</script>' );
fw_seo_cs_is( 'a script that runs code is refused', $r['ok'], false );

$r = FW_SEO_Custom_Schema::parse( "{\n  \"@type\": \"Hotel\",\n  \"name\": \"A\",\n}" );
fw_seo_cs_is( 'trailing comma: refused, on the line of the }', [ $r['ok'], $r['line'] ], [ false, 4 ] );

$r = FW_SEO_Custom_Schema::parse( "<!--\n x\n-->\n<script type=\"application/ld+json\">\n{\n  \"@type\": \"Hotel\"\n  \"name\": \"A\"\n}\n</script>" );
fw_seo_cs_is( 'missing comma: the line counts from the top of the box', [ $r['ok'], $r['line'] ], [ false, 7 ] );

$r = FW_SEO_Custom_Schema::parse( "{\n \"@type\": \xE2\x80\x9CHotel\xE2\x80\x9D\n}" );
fw_seo_cs_is( 'curly quotes are refused on their line', [ $r['ok'], $r['line'] ], [ false, 2 ] );

$r = FW_SEO_Custom_Schema::parse( '[{"name":"no type"},{"@type":"Hotel","@id":"a"},{"@type":"Hotel","@id":"a"}]' );
fw_seo_cs_is( 'untyped record skipped, duplicate @id warned', [ count( $r['nodes'] ), count( $r['warnings'] ) ], [ 2, 2 ] );

/* Merging ------------------------------------------------------------------- */

$built = [
	[ '@type' => 'Organization', '@id' => $H . '#organization', 'name' => 'Built' ],
	[ '@type' => 'WebSite', '@id' => $H . '#website', 'publisher' => [ '@id' => $H . '#organization' ] ],
	[ '@type' => 'WebPage', '@id' => $H . 'about/#page', 'isPartOf' => [ '@id' => $H . '#website' ] ],
	[ '@type' => 'Article', '@id' => $H . 'x/#page', 'publisher' => [ '@id' => $H . '#organization' ] ],
];

$m = FW_SEO_Custom_Schema::merge( $built, [], [], true, $H . '#organization' );
fw_seo_cs_is( 'nothing pasted: the graph is untouched', $m, $built );

$site = [
	[ '@type' => 'VacationRental', '@id' => $H . 'about/#villa', 'name' => 'Villa' ],
	[ '@type' => 'WebSite', '@id' => $H . '#website', 'name' => 'Mine', 'publisher' => [ '@id' => $H . 'about/#villa' ] ],
];
$page = [
	[ '@type' => 'AboutPage', '@id' => $H . 'about/#page' ],
	[ '@type' => 'BreadcrumbList', '@id' => $H . 'about/#breadcrumb' ],
];

$m = FW_SEO_Custom_Schema::merge( $built, $site, $page, true, $H . '#organization' );
fw_seo_cs_is( 'identity on: the built Organization is gone', in_array( 'Organization', array_column( $m, '@type' ), true ), false );
fw_seo_cs_is( 'same @id replaces in place (WebSite, the page)', array_column( $m, '@type' ), [ 'WebSite', 'AboutPage', 'Article', 'VacationRental', 'BreadcrumbList' ] );
fw_seo_cs_is( 'the pasted WebSite is the one kept', $m[0]['name'], 'Mine' );
fw_seo_cs_is( 'built references now point at the pasted identity', $m[2]['publisher']['@id'], $H . 'about/#villa' );
fw_seo_cs_is( 'every @id appears once', count( array_unique( array_column( $m, '@id' ) ) ), count( $m ) );

$m = FW_SEO_Custom_Schema::merge( $built, $site, [], false, $H . '#organization' );
fw_seo_cs_is( 'identity off: the built Organization stays beside the pasted one', array_column( $m, '@type' ), [ 'Organization', 'WebSite', 'WebPage', 'Article', 'VacationRental' ] );

$m = FW_SEO_Custom_Schema::merge( $built, [ [ '@type' => 'Hotel', 'name' => 'No id' ] ], [], true, $H . '#organization' );
fw_seo_cs_is( 'an identity without @id takes the built-in @id', [ $m[3]['@type'], $m[3]['@id'], $m[0]['publisher']['@id'] ], [ 'Hotel', $H . '#organization', $H . '#organization' ] );

$m = FW_SEO_Custom_Schema::merge( $built, [ [ '@type' => 'BreadcrumbList', '@id' => 'b' ] ], [], true, $H . '#organization' );
fw_seo_cs_is( 'no business-like record: the built identity stays', $m[0]['@type'], 'Organization' );

$m = FW_SEO_Custom_Schema::merge( $built, [ [ '@type' => 'Hotel', '@id' => 'h', 'v' => 1 ] ], [ [ '@type' => 'Hotel', '@id' => 'h', 'v' => 2 ] ], false, $H . '#organization' );
fw_seo_cs_is( 'a page record beats a site-wide one with the same @id', end( $m )['v'], 2 );

/* The real hand-over: a client's two files -------------------------------- */

$dir = getenv( 'FW_SEO_CS_FIXTURES' );
if ( $dir && is_file( $dir . '/1-sitewide-schema.html' ) ) {
	$s = FW_SEO_Custom_Schema::parse( file_get_contents( $dir . '/1-sitewide-schema.html' ) );
	$p = FW_SEO_Custom_Schema::parse( file_get_contents( $dir . '/2-about-page-schema.html' ) );
	fw_seo_cs_is( 'fixture: site-wide file reads', [ $s['ok'], array_column( $s['nodes'], '@type' ) ], [ true, [ 'VacationRental', 'WebSite' ] ] );
	fw_seo_cs_is( 'fixture: page file reads', [ $p['ok'], array_column( $p['nodes'], '@type' ) ], [ true, [ 'AboutPage', 'BreadcrumbList' ] ] );
}

printf( "\n%d passed, %d failed\n", FW_SEO_CS_T::$pass, FW_SEO_CS_T::$fail );
