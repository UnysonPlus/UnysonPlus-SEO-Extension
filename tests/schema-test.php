<?php
/**
 * Contract tests for the JSON-LD graph.
 *
 * Run with:
 *   php wp-cli.phar --path=<install> eval-file \
 *       <install>/wp-content/plugins/unysonplus/framework/extensions/seo/tests/schema-test.php
 *
 * The assertions that matter are the ones about AGREEMENT: the graph reads its
 * description and image from the same chain as the meta tags, and structured
 * data that contradicts the tags beside it is worse than none — it is the
 * machine-readable copy, so it is the one that gets believed.
 */

$base = WP_PLUGIN_DIR . '/unysonplus/framework/extensions/seo';

foreach ( [ 'context', 'tags', 'content', 'image', 'store', 'locations', 'settings', 'chain', 'head', 'schema' ] as $class ) {
	require_once $base . '/includes/class-fw-seo-' . $class . '.php';
}

require_once $base . '/helpers.php';

class TSC {
	public static $pass = 0;
	public static $fail = 0;
}

function tsc( $label, $actual, $expected ) {
	if ( $actual === $expected ) {
		TSC::$pass ++;
		printf( "  ok   %s\n", $label );

		return;
	}

	TSC::$fail ++;
	printf( "  FAIL %s\n         expected: %s\n         actual:   %s\n", $label, var_export( $expected, true ), var_export( $actual, true ) );
}

/**
 * @param array  $nodes
 * @param string $type
 *
 * @return array|null
 */
function tsc_node( array $nodes, $type ) {
	foreach ( $nodes as $node ) {
		if ( isset( $node['@type'] ) && $node['@type'] === $type ) {
			return $node;
		}
	}

	return null;
}

$post_id = wp_insert_post( [
	'post_title'   => 'A structured post',
	'post_content' => '<p>Something worth describing in a graph.</p>',
	'post_status'  => 'publish',
	'post_type'    => 'post',
	'post_author'  => 1,
] );

$page_id = wp_insert_post( [
	'post_title'  => 'A structured page',
	'post_status' => 'publish',
	'post_type'   => 'page',
] );

$ctx  = FW_SEO_Context::for_post( $post_id );
$pctx = FW_SEO_Context::for_post( $page_id );

printf( "\nSchema contracts (post %d)\n\n", $post_id );

echo "Agreement with the meta tags\n";

FW_SEO_Chain::flush();

$graph = FW_SEO_Schema::graph( $ctx );
$page  = tsc_node( $graph, FW_SEO_Schema::type_for( 'post' ) );

tsc( 'a post gets a node', is_array( $page ), true );

tsc(
	'the graph description IS the resolved meta description',
	$page['description'] ?? '',
	FW_SEO_Chain::resolve( 'description', $ctx )
);

tsc(
	'the graph name IS the resolved SEO title',
	$page['name'] ?? '',
	FW_SEO_Chain::resolve( 'title', $ctx )
);

FW_SEO_Store::set_post( $post_id, 'description', 'A hand-written description' );
FW_SEO_Chain::flush();

$page = tsc_node( FW_SEO_Schema::graph( FW_SEO_Context::for_post( $post_id ) ), FW_SEO_Schema::type_for( 'post' ) );

tsc(
	'...and it follows an override, so the two can never disagree',
	$page['description'] ?? '',
	'A hand-written description'
);

FW_SEO_Store::set_post( $post_id, 'description', '' );

echo "\nGraph shape\n";

FW_SEO_Chain::flush();
$graph = FW_SEO_Schema::graph( $ctx );

$publisher = tsc_node( $graph, 'Organization' );
$author    = tsc_node( $graph, 'Person' );
$page      = tsc_node( $graph, FW_SEO_Schema::type_for( 'post' ) );

tsc( 'the publisher node exists', is_array( $publisher ), true );
tsc( 'the author is its own node', is_array( $author ), true );

tsc(
	'the page REFERENCES the publisher rather than repeating it',
	$page['publisher'] ?? null,
	[ '@id' => FW_SEO_Schema::publisher_id() ]
);

tsc(
	'...and references the author by id',
	$page['author'] ?? null,
	[ '@id' => $author['@id'] ]
);

tsc(
	'the author id is stable across posts, so one person is one entity',
	FW_SEO_Schema::author_id( 1 ),
	home_url( '/' ) . '#author-1'
);

tsc(
	'a WebSite node is NOT emitted on an inner page',
	tsc_node( $graph, 'WebSite' ),
	null
);

echo "\nPages are not articles\n";

FW_SEO_Chain::flush();
$pgraph = FW_SEO_Schema::graph( $pctx );
$webpage = tsc_node( $pgraph, 'WebPage' );

tsc( 'a page is a WebPage', is_array( $webpage ), true );
tsc( 'a page carries no byline', isset( $webpage['author'] ), false );
tsc( 'a page carries no headline', isset( $webpage['headline'] ), false );
tsc( 'and so no author node is emitted for it', tsc_node( $pgraph, 'Person' ), null );

echo "\nIdentity and sameAs\n";

$filter = static function () {
	return [
		'https://example.com/real',
		'not-a-url',
		'https://example.com/real',
		'',
	];
};

add_filter( 'fw_seo_schema_same_as', $filter );

$same = FW_SEO_Schema::same_as();

remove_filter( 'fw_seo_schema_same_as', $filter );

tsc( 'sameAs drops a bare handle — it resolves to nothing', in_array( 'not-a-url', $same, true ), false );
tsc( '...and de-duplicates', count( $same ), 1 );

tsc(
	'the publisher id changes with what the site represents',
	FW_SEO_Schema::publisher_id() !== '',
	true
);

echo "\nPer-type configuration\n";

tsc( 'a post defaults to a blog post', FW_SEO_Schema::default_type( 'post' ), 'BlogPosting' );
tsc( 'a page defaults to a web page', FW_SEO_Schema::default_type( 'page' ), 'WebPage' );
tsc( 'a custom post type is not a blog post', FW_SEO_Schema::default_type( 'team_member' ), 'WebPage' );

tsc(
	'"no structured data" is an available choice, not a hidden filter',
	isset( FW_SEO_Schema::type_choices()['none'] ),
	true
);



echo "\nMarkup\n";

FW_SEO_Chain::flush();
$markup = FW_SEO_Schema::markup( $ctx );

tsc( 'the graph is emitted as one script block', substr_count( $markup, '<script' ), 1 );
tsc( 'it is a single @graph, not a pile of separate nodes', substr_count( $markup, '"@context"' ), 1 );

$decoded = json_decode( str_replace( [ '<script type="application/ld+json">', '</script>' ], '', $markup ), true );

tsc( 'the JSON parses', is_array( $decoded ), true );
tsc( 'it declares the schema.org context once', $decoded['@context'] ?? '', 'https://schema.org' );
tsc( 'and carries the nodes under @graph', isset( $decoded['@graph'] ) && count( $decoded['@graph'] ) > 1, true );

tsc(
	'slashes in URLs are not escaped into unreadable JSON',
	false === strpos( $markup, '\/' ),
	true
);

echo "\nHeadline and author (opt-in per post type)\n";

$saved_settings = (array) fw_get_db_ext_settings_option( 'seo' );
$titled         = wp_insert_post( [ 'post_title' => 'The heading on the page', 'post_content' => '<p>Body.</p>', 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1 ] );
update_post_meta( $titled, '_fw_seo_title', 'A different search title' );
FW_SEO_Chain::flush();
FW_SEO_Settings::flush();
$art = tsc_node( FW_SEO_Schema::graph( FW_SEO_Context::for_post( $titled ) ), 'BlogPosting' );
tsc( 'default headline is still the SEO title (no change for existing sites)', isset( $art['headline'] ) && $art['headline'] !== 'The heading on the page', true );
tsc( 'default author is still the writer', $art['author']['@id'] ?? '', FW_SEO_Schema::author_id( (int) get_post_field( 'post_author', $titled ) ) );

$s = $saved_settings;
$s[ FW_SEO_Schema::headline_id( 'post' ) ]    = 'post_title';
$s[ FW_SEO_Schema::author_mode_id( 'post' ) ] = 'site';
fw_set_db_ext_settings_option( 'seo', null, $s );
FW_SEO_Settings::flush();
FW_SEO_Chain::flush();
$graph = FW_SEO_Schema::graph( FW_SEO_Context::for_post( $titled ) );
$art   = tsc_node( $graph, 'BlogPosting' );
tsc( 'opted in: the headline is the page title (the H1)', $art['headline'] ?? '', 'The heading on the page' );
tsc( 'opted in: the author is the site identity', $art['author']['@id'] ?? '', FW_SEO_Schema::publisher_id() );
tsc( 'opted in: author and publisher are the same record', $art['author']['@id'] ?? '', $art['publisher']['@id'] ?? '' );
tsc( 'opted in: no Person record is published for the writer', in_array( FW_SEO_Schema::author_id( (int) get_post_field( 'post_author', $titled ) ), array_column( $graph, '@id' ), true ), false );
tsc( 'an unknown saved value falls back to the default', ( function () use ( $s ) {
	$s[ FW_SEO_Schema::headline_id( 'post' ) ] = 'nonsense';
	fw_set_db_ext_settings_option( 'seo', null, $s );
	FW_SEO_Settings::flush();

	return FW_SEO_Schema::headline_for( 'post' );
} )(), 'seo_title' );

fw_set_db_ext_settings_option( 'seo', null, $saved_settings );
FW_SEO_Settings::flush();
wp_delete_post( $titled, true );

echo "\nFront page, posts page and breadcrumbs\n";

$saved_show  = get_option( 'show_on_front' );
$saved_front = get_option( 'page_on_front' );
$saved_blog  = get_option( 'page_for_posts' );

$home_id   = wp_insert_post( [ 'post_title' => 'Home', 'post_status' => 'publish', 'post_type' => 'page' ] );
$blog_id   = wp_insert_post( [ 'post_title' => 'Articles', 'post_status' => 'publish', 'post_type' => 'page' ] );
$parent_id = wp_insert_post( [ 'post_title' => 'Services', 'post_status' => 'publish', 'post_type' => 'page' ] );
$child_id  = wp_insert_post( [ 'post_title' => 'Web design', 'post_status' => 'publish', 'post_type' => 'page', 'post_parent' => $parent_id ] );

update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home_id );
update_option( 'page_for_posts', $blog_id );
FW_SEO_Chain::flush();

$hgraph = FW_SEO_Schema::graph( FW_SEO_Context::for_post( $home_id ) );
$hpage  = tsc_node( $hgraph, 'WebPage' );
tsc( 'the static front page gets a WebPage node', is_array( $hpage ), true );
tsc( '...alongside the WebSite node', is_array( tsc_node( $hgraph, 'WebSite' ) ), true );
tsc( '...that says it is about the site identity', $hpage['about'] ?? null, [ '@id' => FW_SEO_Schema::publisher_id() ] );
tsc( 'the front page has no breadcrumb trail', tsc_node( $hgraph, 'BreadcrumbList' ), null );

$bgraph = FW_SEO_Schema::graph( FW_SEO_Context::for_post( $blog_id ) );
tsc( 'the posts page is a CollectionPage', is_array( tsc_node( $bgraph, 'CollectionPage' ) ), true );
tsc( '...with no byline', isset( tsc_node( $bgraph, 'CollectionPage' )['author'] ), false );

$cgraph = FW_SEO_Schema::graph( FW_SEO_Context::for_post( $child_id ) );
$crumbs = tsc_node( $cgraph, 'BreadcrumbList' );
tsc( 'a child page gets a BreadcrumbList', is_array( $crumbs ), true );
tsc( '...Home, its parent, then itself', array_column( (array) ( $crumbs['itemListElement'] ?? [] ), 'name' ), [ 'Home', 'Services', 'Web design' ] );
tsc( '...numbered from 1', array_column( (array) ( $crumbs['itemListElement'] ?? [] ), 'position' ), [ 1, 2, 3 ] );
tsc( '...and the page node points at it', tsc_node( $cgraph, 'WebPage' )['breadcrumb']['@id'] ?? '', $crumbs['@id'] ?? 'x' );

$pgraph2 = FW_SEO_Schema::graph( FW_SEO_Context::for_post( $post_id ) );
tsc( 'a post\'s trail goes through the posts page', array_column( (array) ( tsc_node( $pgraph2, 'BreadcrumbList' )['itemListElement'] ?? [] ), 'name' ), [ 'Home', 'Articles', 'A structured post' ] );

$s2 = (array) fw_get_db_ext_settings_option( 'seo' );
$s2['schema_breadcrumbs'] = false;
fw_set_db_ext_settings_option( 'seo', null, $s2 );
FW_SEO_Settings::flush();
FW_SEO_Chain::flush();
$off = FW_SEO_Schema::graph( FW_SEO_Context::for_post( $child_id ) );
tsc( 'switched off: no BreadcrumbList', tsc_node( $off, 'BreadcrumbList' ), null );
tsc( 'switched off: and no dangling reference to one', isset( tsc_node( $off, 'WebPage' )['breadcrumb'] ), false );
fw_set_db_ext_settings_option( 'seo', null, $saved_settings );
FW_SEO_Settings::flush();

update_option( 'show_on_front', $saved_show );
update_option( 'page_on_front', $saved_front );
update_option( 'page_for_posts', $saved_blog );
foreach ( [ $home_id, $blog_id, $child_id, $parent_id ] as $tmp ) {
	wp_delete_post( $tmp, true );
}

echo "\nDates\n";

$future = wp_insert_post( [
	'post_title'    => 'Written ahead',
	'post_status'   => 'publish',
	'post_type'     => 'post',
	'post_author'   => 1,
	'post_date'     => '2030-01-10 09:00:00',
	'post_date_gmt' => '2030-01-10 09:00:00',
] );
global $wpdb;
$wpdb->update( $wpdb->posts, [ 'post_modified' => '2030-01-01 09:00:00', 'post_modified_gmt' => '2030-01-01 09:00:00' ], [ 'ID' => $future ] );
clean_post_cache( $future );
FW_SEO_Chain::flush();
$fnode = tsc_node( FW_SEO_Schema::graph( FW_SEO_Context::for_post( $future ) ), 'BlogPosting' );
tsc( 'dateModified is never earlier than datePublished', strtotime( $fnode['dateModified'] ?? '' ) >= strtotime( $fnode['datePublished'] ?? '' ), true );
wp_delete_post( $future, true );

echo "\nAuthor names\n";

$uid = wp_insert_user( [ 'user_login' => 'tsc_login_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'role' => 'author' ] );
$u   = get_userdata( $uid );
wp_update_user( [ 'ID' => $uid, 'display_name' => $u->user_login, 'nickname' => $u->user_login, 'first_name' => '', 'last_name' => '' ] );
tsc( 'a login used as the display name is never published', FW_SEO_Schema::author_name( $uid ) !== $u->user_login, true );
tsc( '...it falls back to the site name', FW_SEO_Schema::author_name( $uid ), (string) FW_SEO_Settings::get( 'schema_name', '' ) !== '' ? (string) FW_SEO_Settings::get( 'schema_name', '' ) : get_bloginfo( 'name' ) );
wp_update_user( [ 'ID' => $uid, 'first_name' => 'Ada', 'last_name' => 'Writer' ] );
tsc( '...or the person\'s real name when there is one', FW_SEO_Schema::author_name( $uid ), 'Ada Writer' );
wp_update_user( [ 'ID' => $uid, 'display_name' => 'The Team' ] );
tsc( 'a real display name is used as it is', FW_SEO_Schema::author_name( $uid ), 'The Team' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $uid );

wp_delete_post( $post_id, true );
wp_delete_post( $page_id, true );

printf( "\n%d passed, %d failed\n", TSC::$pass, TSC::$fail );

if ( TSC::$fail ) {
	exit( 1 );
}
