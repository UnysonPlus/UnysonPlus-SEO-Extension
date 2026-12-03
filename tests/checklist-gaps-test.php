<?php
/**
 * Contract tests for filtered and sorted pages, the server-error check,
 * language versions (hreflang) and crawler visits from an access log.
 *
 * Run with:
 *   php wp-cli.phar --path=<install> eval-file \
 *       <install>/wp-content/plugins/unysonplus/framework/extensions/seo/tests/checklist-gaps-test.php
 *
 * The pure parts run without a network. The server-error check fetches the
 * site's own pages, and the crawler ranges are answered by a fake transport.
 */

class FW_SEO_CG_T {
	public static $pass = 0;
	public static $fail = 0;
}

function fw_seo_cg_is( $label, $actual, $expected ) {
	if ( $actual === $expected ) {
		FW_SEO_CG_T::$pass ++;
		printf( "  ok   %s\n", $label );

		return;
	}

	FW_SEO_CG_T::$fail ++;
	printf( "  FAIL %s\n         expected: %s\n         actual:   %s\n", $label, var_export( $expected, true ), var_export( $actual, true ) );
}

/* Filtered and sorted pages --------------------------------------------------- */

$params = FW_SEO_Facets::params( '' );
fw_seo_cg_is( 'orderby is a filter', FW_SEO_Facets::matching( [ 'orderby' ], $params ), [ 'orderby' ] );
fw_seo_cg_is( 'a filter_ prefix matches', FW_SEO_Facets::matching( [ 'filter_color', 'q' ], $params ), [ 'filter_color' ] );
fw_seo_cg_is( 'paging is never a filter', FW_SEO_Facets::matching( [ 'paged', 'page' ], FW_SEO_Facets::params( 'paged, page' ) ), [] );
fw_seo_cg_is( 'a search is not a filter here', FW_SEO_Facets::matching( [ 's' ], FW_SEO_Facets::params( 's' ) ), [] );
fw_seo_cg_is( 'an own parameter is added', FW_SEO_Facets::matching( [ 'colour' ], FW_SEO_Facets::params( 'colour' ) ), [ 'colour' ] );
fw_seo_cg_is( 'an own prefix is added', FW_SEO_Facets::matching( [ 'size_xl' ], FW_SEO_Facets::params( 'size_*' ) ), [ 'size_xl' ] );
fw_seo_cg_is( 'a broken parameter name is ignored', in_array( 'a b', FW_SEO_Facets::params( 'a b, x"y' ), true ), false );
fw_seo_cg_is( 'noindex replaces index, follow is added', FW_SEO_Facets::apply( [ 'index', 'max-snippet:-1' ] ), [ 'noindex', 'max-snippet:-1', 'follow' ] );
fw_seo_cg_is( 'a nofollow page keeps nofollow', FW_SEO_Facets::apply( [ 'index', 'nofollow' ] ), [ 'noindex', 'nofollow' ] );
fw_seo_cg_is( 'robots.txt: two lines per parameter', FW_SEO_Facets::robots_lines( [ 'orderby', 'filter_*' ], '/shop' ), [
	'Disallow: /shop/*?orderby=', 'Disallow: /shop/*&orderby=', 'Disallow: /shop/*?filter_', 'Disallow: /shop/*&filter_',
] );

$built = FW_SEO_Robots::build( [ 'facets_block_crawl' => true, 'facets_params' => '' ] );
fw_seo_cg_is( 'robots.txt carries the lines when asked', in_array( 'Disallow: /*?orderby=', (array) ( $built['groups']['*'] ?? [] ), true ), true );
$built = FW_SEO_Robots::build( [ 'facets_block_crawl' => false ] );
fw_seo_cg_is( 'and not otherwise', in_array( 'Disallow: /*?orderby=', (array) ( $built['groups']['*'] ?? [] ), true ), false );

// The real robots tag on a real address.
$_GET = [ 'orderby' => 'price' ];
fw_seo_cg_is( 'a sorted address is noticed', FW_SEO_Facets::current(), [ 'orderby' ] );
fw_seo_cg_is( 'and gets noindex', FW_SEO_Facets::_filter_robots( [ 'index', 'follow' ] )[0], 'noindex' );
$_GET = [];
fw_seo_cg_is( 'a plain address is left alone', FW_SEO_Facets::_filter_robots( [ 'index', 'follow' ] ), [ 'index', 'follow' ] );

/* Server errors --------------------------------------------------------------- */

fw_seo_cg_is( 'a 200 is ok', FW_SEO_Uptime::classify( 200 ), 'ok' );
fw_seo_cg_is( 'a 404 is not an outage', FW_SEO_Uptime::classify( 404 ), 'ok' );
fw_seo_cg_is( 'a 503 fails', FW_SEO_Uptime::classify( 503 ), 'fail' );
fw_seo_cg_is( 'a timeout fails', FW_SEO_Uptime::classify( 0, 'cURL error 28: Operation timed out after 20001 milliseconds' ), 'fail' );
fw_seo_cg_is( 'a refused connection is unknown', FW_SEO_Uptime::classify( 0, 'cURL error 7: Failed to connect' ), 'unknown' );

$u  = 'https://a.test/';
$r1 = FW_SEO_Uptime::step( [], [ $u => [ 500, '' ] ], 1000 );
fw_seo_cg_is( 'one failure is not an alert', [ $r1['down'], $r1['state']['pages'][ $u ]['failing'] ], [ [], false ] );
$r2 = FW_SEO_Uptime::step( $r1['state'], [ $u => [ 500, '' ] ], 4600 );
fw_seo_cg_is( 'two in a row are', count( $r2['down'] ), 1 );
$r3 = FW_SEO_Uptime::step( $r2['state'], [ $u => [ 500, '' ] ], 8200 );
fw_seo_cg_is( 'a third does not alert again', count( $r3['down'] ), 0 );
$r4 = FW_SEO_Uptime::step( $r3['state'], [ $u => [ 0, 'Failed to connect' ] ], 11800 );
fw_seo_cg_is( 'a blocked check changes nothing', [ count( $r4['up'] ), $r4['state']['pages'][ $u ]['failing'] ], [ 0, true ] );
$r5 = FW_SEO_Uptime::step( $r4['state'], [ $u => [ 200, '' ] ], 15400 );
fw_seo_cg_is( 'recovery is reported once', count( $r5['up'] ), 1 );
fw_seo_cg_is( 'with how long it lasted', end( $r5['state']['events'] )['lasted'], 15400 - 4600 );
$r6 = FW_SEO_Uptime::step( $r5['state'], [ 'https://b.test/' => [ 200, '' ] ], 19000 );
fw_seo_cg_is( 'a page no longer watched is forgotten', array_keys( $r6['state']['pages'] ), [ 'https://b.test/' ] );

// Against the real site: the home page answers.
$watched = FW_SEO_Uptime::watched();
fw_seo_cg_is( 'the home page is watched first', $watched[0], trailingslashit( home_url( '/' ) ) );
$before = get_option( FW_SEO_Uptime::OPTION, null );
$state  = FW_SEO_Uptime::run();
$home   = $state['pages'][ $watched[0] ] ?? [];
fw_seo_cg_is( 'the real home page is working', ( $home['last_kind'] ?? '' ) === 'ok' || ( $home['last_kind'] ?? '' ) === 'unknown', true );
printf( "       (home answered %s %s)\n", $home['last_code'] ?? '?', $home['last_error'] ?? '' );
null === $before ? delete_option( FW_SEO_Uptime::OPTION ) : update_option( FW_SEO_Uptime::OPTION, $before, false );

/* Language versions ----------------------------------------------------------- */

fw_seo_cg_is( 'a language code', FW_SEO_Hreflang::clean_code( 'DE' ), 'de' );
fw_seo_cg_is( 'language and region', FW_SEO_Hreflang::clean_code( 'pt_br' ), 'pt-BR' );
fw_seo_cg_is( 'with a script', FW_SEO_Hreflang::clean_code( 'zh-hant-tw' ), 'zh-Hant-TW' );
fw_seo_cg_is( 'x-default', FW_SEO_Hreflang::clean_code( 'X-Default' ), 'x-default' );
fw_seo_cg_is( 'nonsense is refused', FW_SEO_Hreflang::clean_code( 'english' ), '' );
$rows = FW_SEO_Hreflang::clean_rows( [
	[ 'lang' => 'de', 'url' => 'https://example.de/ueber-uns/' ],
	[ 'lang' => 'de', 'url' => 'https://example.de/other/' ],
	[ 'lang' => 'fr', 'url' => 'javascript:alert(1)' ],
	[ 'lang' => 'x-default', 'url' => 'https://example.com/choose/' ],
] );
fw_seo_cg_is( 'one per language, no bad addresses', array_column( $rows, 'lang' ), [ 'de', 'x-default' ] );
$set = FW_SEO_Hreflang::set( 'https://example.com/about/', 'en-US', $rows );
fw_seo_cg_is( 'the page lists itself first', $set[0], [ 'lang' => 'en-US', 'url' => 'https://example.com/about/' ] );
fw_seo_cg_is( 'then its versions', count( $set ), 3 );
fw_seo_cg_is( 'no versions, no links', FW_SEO_Hreflang::set( 'https://example.com/', 'en', [] ), [] );

$post = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Hreflang test', 'post_content' => 'x' ] );
FW_SEO_Store::set_post( $post, 'hreflang', [ [ 'lang' => 'de', 'url' => 'https://example.de/test/' ], [ 'lang' => '??', 'url' => 'https://x.test/' ] ] );
fw_seo_cg_is( 'stored cleaned', FW_SEO_Store::get_post( $post, 'hreflang' ), [ [ 'lang' => 'de', 'url' => 'https://example.de/test/' ] ] );
$html = (string) wp_remote_retrieve_body( wp_remote_get( get_permalink( $post ), [ 'timeout' => 30, 'sslverify' => false ] ) );
fw_seo_cg_is( 'the page carries the German version', false !== strpos( $html, 'hreflang="de" href="https://example.de/test/"' ), true );
fw_seo_cg_is( 'and itself', 1 === preg_match( '#hreflang="[a-z]{2}(-[A-Z]{2})?" href="' . preg_quote( get_permalink( $post ), '#' ) . '"#', $html ), true );
FW_SEO_Store::set_post( $post, 'hreflang', [] );
fw_seo_cg_is( 'cleared when emptied', metadata_exists( 'post', $post, FW_SEO_Store::meta_key( 'hreflang' ) ), false );
wp_delete_post( $post, true );

/* Crawler visits -------------------------------------------------------------- */

$line = '66.249.66.1 - - [10/Nov/2026:13:55:36 +0000] "GET /shop/?orderby=price HTTP/1.1" 200 5120 "-" "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"';
$p    = FW_SEO_Crawl_Log::parse_line( $line );
fw_seo_cg_is( 'a combined log line', [ $p['ip'], $p['method'], $p['target'], $p['status'] ], [ '66.249.66.1', 'GET', '/shop/?orderby=price', 200 ] );
fw_seo_cg_is( 'its time', $p['time'], 1794318936 );
fw_seo_cg_is( 'not a log line', FW_SEO_Crawl_Log::parse_line( 'PHP Warning: something' ), null );
fw_seo_cg_is( 'Googlebot', FW_SEO_Crawl_Log::bot_of( $p['ua'] ), 'googlebot' );
fw_seo_cg_is( 'an AI crawler', FW_SEO_Crawl_Log::bot_of( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)' ), 'gptbot' );
fw_seo_cg_is( 'a person is no crawler', FW_SEO_Crawl_Log::bot_of( 'Mozilla/5.0 (Windows NT 10.0) Chrome/130' ), '' );
fw_seo_cg_is( 'IPv4 in range', FW_SEO_Crawl_Log::ip_in( '66.249.66.1', [ '66.249.64.0/19' ] ), true );
fw_seo_cg_is( 'IPv4 out of range', FW_SEO_Crawl_Log::ip_in( '1.2.3.4', [ '66.249.64.0/19' ] ), false );
fw_seo_cg_is( 'IPv6 in range', FW_SEO_Crawl_Log::ip_in( '2001:4860:4801:10::1', [ '2001:4860:4801:10::/64' ] ), true );
fw_seo_cg_is( 'a bad address', FW_SEO_Crawl_Log::ip_in( 'nonsense', [ '0.0.0.0/0' ] ), false );
fw_seo_cg_is( 'path without host or query', FW_SEO_Crawl_Log::path_of( 'https://x.test/a/b?c=1#d' ), '/a/b' );

$ranges = [ 'google' => [ '66.249.64.0/19' ], 'bing' => [ '157.55.39.0/24' ] ];
$facets = FW_SEO_Facets::params( '' );
$a      = FW_SEO_Crawl_Log::blank();
foreach ( [
	$line,
	'66.249.66.2 - - [11/Nov/2026:08:00:00 +0000] "GET /about/ HTTP/1.1" 200 1 "-" "Googlebot/2.1"',
	'66.249.66.2 - - [11/Nov/2026:09:00:00 +0000] "GET /old-page/ HTTP/1.1" 404 1 "-" "Googlebot/2.1"',
	'9.9.9.9 - - [11/Nov/2026:09:30:00 +0000] "GET /about/ HTTP/1.1" 200 1 "-" "Googlebot/2.1"',
	'157.55.39.10 - - [11/Nov/2026:10:00:00 +0000] "GET /about/ HTTP/1.1" 200 1 "-" "Mozilla/5.0 (compatible; bingbot/2.0)"',
	'20.1.1.1 - - [11/Nov/2026:11:00:00 +0000] "GET /blog/ HTTP/1.1" 200 1 "-" "Mozilla/5.0 (compatible; GPTBot/1.2)"',
	'5.5.5.5 - - [11/Nov/2026:12:00:00 +0000] "GET /about/ HTTP/1.1" 200 1 "-" "Mozilla/5.0 Chrome/130"',
	'66.249.66.2 - - [11/Nov/2026:12:30:00 +0000] "POST /wp-comments-post.php HTTP/1.1" 200 1 "-" "Googlebot/2.1"',
] as $l ) {
	$a = FW_SEO_Crawl_Log::add( $a, FW_SEO_Crawl_Log::parse_line( $l ), $ranges, $facets );
}
fw_seo_cg_is( 'every line counted', $a['lines'], 8 );
fw_seo_cg_is( 'crawler visits only (no person, no POST, no impostor)', $a['requests'], 5 );
fw_seo_cg_is( 'the impostor is counted apart', $a['fake'], [ 'google' => 1 ] );
fw_seo_cg_is( 'Googlebot visits', $a['bots']['googlebot']['hits'], 3 );
fw_seo_cg_is( 'with their answers', $a['bots']['googlebot']['status'], [ '2xx' => 2, '4xx' => 1 ] );
fw_seo_cg_is( 'the sorted shop page is a filter visit', $a['urls']['/shop/']['filtered'], 1 );
fw_seo_cg_is( 'about: Google and Bing', [ $a['urls']['/about/']['google'], $a['urls']['/about/']['bing'] ], [ 1, 1 ] );
fw_seo_cg_is( 'the period', [ gmdate( 'Y-m-d', $a['from'] ), gmdate( 'Y-m-d', $a['to'] ) ], [ '2026-11-10', '2026-11-11' ] );
fw_seo_cg_is( 'per day, per group', $a['days']['2026-11-11'], [ 'google' => 2, 'bing' => 1, 'ai' => 1 ] );
fw_seo_cg_is( 'never visited by Google', FW_SEO_Crawl_Log::never_crawled( [ '/about/', '/contact/', '/shop' ], $a ), [ '/contact/' ] );

$m = FW_SEO_Crawl_Log::merge( $a, $a );
fw_seo_cg_is( 'merging adds up', [ $m['requests'], $m['urls']['/about/']['google'], $m['fake']['google'] ], [ 10, 2, 2 ] );

$json = wp_json_encode( [ 'format' => FW_SEO_Crawl_Log::FORMAT, 'version' => 1, 'analysis' => $a ] );
$back = FW_SEO_Crawl_Log::from_json( $json );
fw_seo_cg_is( 'the JSON export imports back unchanged', [ $back['requests'], $back['urls'], $back['bots'], $back['days'], $back['fake'] ], [ $a['requests'], $a['urls'], $a['bots'], $a['days'], $a['fake'] ] );
fw_seo_cg_is( 'a foreign JSON file is refused', is_wp_error( FW_SEO_Crawl_Log::from_json( '{"rows":[]}' ) ), true );
$csv = FW_SEO_Crawl_Log::to_csv( $a );
fw_seo_cg_is( 'the CSV has a header and one row per address', count( array_filter( explode( "\n", $csv ) ) ), 1 + count( $a['urls'] ) );

// A real file, gzipped, through read_file() with fake published ranges.
$tmp = wp_tempnam( 'crawl' ) . '.gz';
$gz  = gzopen( $tmp, 'wb' );
gzwrite( $gz, implode( "\n", [ $line, 'garbage line', '66.249.66.3 - - [12/Nov/2026:01:00:00 +0000] "GET /about/ HTTP/1.1" 301 1 "-" "Googlebot/2.1"' ] ) . "\n" );
gzclose( $gz );
$fake = static function ( $pre, $args, $url ) {
	if ( false !== strpos( $url, 'googlebot.json' ) ) {
		return [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => wp_json_encode( [ 'prefixes' => [ [ 'ipv4Prefix' => '66.249.64.0/19' ] ] ] ), 'headers' => [], 'cookies' => [] ];
	}
	if ( false !== strpos( $url, 'bingbot.json' ) ) {
		return [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => '{"prefixes":[]}', 'headers' => [], 'cookies' => [] ];
	}
	return $pre;
};
delete_transient( 'fw_seo_crawler_ranges' );
add_filter( 'pre_http_request', $fake, 10, 3 );
$r = FW_SEO_Crawl_Log::read_file( $tmp, 'access.log.gz', FW_SEO_Crawl_Log::blank() );
remove_filter( 'pre_http_request', $fake, 10 );
delete_transient( 'fw_seo_crawler_ranges' );
@unlink( $tmp );
fw_seo_cg_is( 'a gzipped log is read', [ $r['lines'], $r['unread'], $r['requests'] ], [ 3, 1, 2 ] );
fw_seo_cg_is( 'and Google\'s ranges were checked', $r['verified'], [ 'google' ] );
fw_seo_cg_is( 'a file of no log lines is refused', is_wp_error( FW_SEO_Crawl_Log::read_file( __FILE__, 'x.php', FW_SEO_Crawl_Log::blank() ) ), true );

printf( "\n%d passed, %d failed\n", FW_SEO_CG_T::$pass, FW_SEO_CG_T::$fail );
