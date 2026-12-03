<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Crawler visits — what search engines and AI crawlers actually fetch,
 * read from the server's access log.
 *
 * Every other report says what crawlers *should* see. The access log is the
 * only record of what they did: which pages Google visits and how often,
 * which ones it never reaches, where its visits are wasted (filter and sort
 * addresses, redirects, missing pages) and which AI crawlers come by.
 *
 * The site cannot read the log by itself on most hosts, so the person
 * downloads it from the hosting panel (an Apache or Nginx "combined" access
 * log, plain or .gz) and uploads it on SEO → Crawler visits. The file is read
 * line by line and thrown away; only the totals are kept. A JSON export holds
 * the totals and imports back unchanged, so an analysis can be moved or kept.
 *
 * A request that only *says* it is Googlebot or Bingbot is checked against
 * the address ranges Google and Bing publish; one outside them is counted as
 * an impostor, not as a visit from the search engine.
 *
 * @since 2.0.65
 */
class FW_SEO_Crawl_Log {

	const OPTION    = 'fw_seo_crawl_log';
	const NOTICE    = 'fw_seo_crawl_log_notice_';
	const NONCE     = 'fw_seo_crawl_log';
	const FORMAT    = 'unysonplus-seo-crawl-log';
	const MAX_URLS  = 5000;
	const MAX_LINES = 5000000;

	/** Swapped for report_html() when the settings page is drawn. */
	const PLACEHOLDER = '<!--fw-seo-crawl-log-->';

	/** Published crawler address ranges. */
	const RANGES = [
		'google' => 'https://developers.google.com/static/search/apis/ipranges/googlebot.json',
		'bing'   => 'https://www.bing.com/toolbox/bingbot.json',
	];

	/**
	 * Crawlers by the token in their user agent: key => [label, group].
	 * Group: google, bing, search (other search engines), ai.
	 */
	const BOTS = [
		'googlebot'          => [ 'Googlebot', 'google' ],
		'bingbot'            => [ 'Bingbot', 'bing' ],
		'applebot'           => [ 'Applebot', 'search' ],
		'yandexbot'          => [ 'YandexBot', 'search' ],
		'duckduckbot'        => [ 'DuckDuckBot', 'search' ],
		'baiduspider'        => [ 'Baiduspider', 'search' ],
		'gptbot'             => [ 'GPTBot', 'ai' ],
		'oai-searchbot'      => [ 'OAI-SearchBot', 'ai' ],
		'chatgpt-user'       => [ 'ChatGPT-User', 'ai' ],
		'claudebot'          => [ 'ClaudeBot', 'ai' ],
		'claude-user'        => [ 'Claude-User', 'ai' ],
		'claude-searchbot'   => [ 'Claude-SearchBot', 'ai' ],
		'perplexitybot'      => [ 'PerplexityBot', 'ai' ],
		'perplexity-user'    => [ 'Perplexity-User', 'ai' ],
		'ccbot'              => [ 'CCBot', 'ai' ],
		'bytespider'         => [ 'Bytespider', 'ai' ],
		'amazonbot'          => [ 'Amazonbot', 'ai' ],
		'meta-externalagent' => [ 'meta-externalagent', 'ai' ],
	];

	public static function init() {
		foreach ( [ 'upload', 'export', 'clear' ] as $a ) {
			add_action( 'admin_post_fw_seo_crawl_log_' . $a, [ __CLASS__, '_action_' . $a ] );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Pure parts
	 * ------------------------------------------------------------------ */

	/** An empty analysis. */
	public static function blank() {
		return [ 'version' => 1, 'files' => [], 'from' => 0, 'to' => 0, 'lines' => 0, 'unread' => 0, 'requests' => 0,
			'bots' => [], 'fake' => [], 'days' => [], 'urls' => [], 'verified' => [] ];
	}

	/**
	 * One line of a combined (or common) access log, or null.
	 *
	 * @param string $line
	 *
	 * @return array{ip: string, time: int, method: string, target: string, status: int, ua: string}|null
	 */
	public static function parse_line( $line ) {
		if ( ! preg_match( '/^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) \S+(?: "[^"]*" "([^"]*)")?/', (string) $line, $m ) ) {
			return null;
		}
		$dt = DateTime::createFromFormat( 'd/M/Y:H:i:s O', $m[2] );

		return [
			'ip'     => $m[1],
			'time'   => $dt ? $dt->getTimestamp() : 0,
			'method' => strtoupper( $m[3] ),
			'target' => $m[4],
			'status' => (int) $m[5],
			'ua'     => isset( $m[6] ) ? $m[6] : '',
		];
	}

	/**
	 * The crawler a user agent names, or ''.
	 *
	 * @param string $ua
	 *
	 * @return string A key of BOTS.
	 */
	public static function bot_of( $ua ) {
		$ua = strtolower( (string) $ua );
		if ( '' === $ua ) {
			return '';
		}
		foreach ( array_keys( self::BOTS ) as $token ) {
			if ( false !== strpos( $ua, $token ) ) {
				return $token;
			}
		}

		return '';
	}

	/**
	 * Is an address inside one of these CIDR ranges? IPv4 and IPv6.
	 *
	 * @param string   $ip
	 * @param string[] $ranges
	 *
	 * @return bool
	 */
	public static function ip_in( $ip, array $ranges ) {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a malformed address is just "no".
		if ( false === $bin ) {
			return false;
		}
		foreach ( $ranges as $cidr ) {
			[ $net, $bits ] = array_pad( explode( '/', (string) $cidr, 2 ), 2, null );
			$nbin           = @inet_pton( (string) $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $nbin || strlen( $nbin ) !== strlen( $bin ) ) {
				continue;
			}
			$bits  = null === $bits ? strlen( $bin ) * 8 : (int) $bits;
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $nbin, 0, $bytes ) ) {
				continue;
			}
			if ( 0 === $rest ) {
				return true;
			}
			$mask = chr( ( 0xFF << ( 8 - $rest ) ) & 0xFF );
			if ( ( $bin[ $bytes ] & $mask ) === ( $nbin[ $bytes ] & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The path a request is counted under (no host, no query, no fragment).
	 *
	 * @param string $target
	 *
	 * @return string
	 */
	public static function path_of( $target ) {
		$target = (string) $target;
		if ( preg_match( '#^https?://[^/]+(/.*)?$#i', $target, $m ) ) {
			$target = isset( $m[1] ) ? $m[1] : '/';
		}
		$path = strtok( $target, '?#' );

		return '' === (string) $path ? '/' : (string) $path;
	}

	/**
	 * Count one parsed line into an analysis.
	 *
	 * @param array      $a      As blank() returns.
	 * @param array      $line   As parse_line() returns.
	 * @param array|null $ranges group => CIDR list; a google/bing claim outside its list is an impostor. Null: not checked.
	 * @param string[]   $facets Filter/sort parameter names (FW_SEO_Facets::params()).
	 *
	 * @return array
	 */
	public static function add( array $a, array $line, $ranges = null, array $facets = [] ) {
		$a['lines'] ++;
		$bot = self::bot_of( $line['ua'] );
		if ( '' === $bot || ! in_array( $line['method'], [ 'GET', 'HEAD' ], true ) ) {
			return $a;
		}
		$group = self::BOTS[ $bot ][1];

		// A claim to be Google or Bing from outside their published ranges.
		if ( null !== $ranges && isset( $ranges[ $group ] ) && $ranges[ $group ] && ! self::ip_in( $line['ip'], $ranges[ $group ] ) ) {
			$a['fake'][ $group ] = (int) ( $a['fake'][ $group ] ?? 0 ) + 1;
			return $a;
		}

		$a['requests'] ++;
		$t = (int) $line['time'];
		if ( $t ) {
			$a['from'] = $a['from'] ? min( $a['from'], $t ) : $t;
			$a['to']   = max( $a['to'], $t );
		}

		$class = (int) floor( $line['status'] / 100 ) . 'xx';
		$b     = $a['bots'][ $bot ] ?? [ 'hits' => 0, 'status' => [] ];
		$b['hits'] ++;
		$b['status'][ $class ] = (int) ( $b['status'][ $class ] ?? 0 ) + 1;
		$a['bots'][ $bot ]     = $b;

		if ( $t ) {
			$day                         = gmdate( 'Y-m-d', $t );
			$a['days'][ $day ][ $group ] = (int) ( $a['days'][ $day ][ $group ] ?? 0 ) + 1;
		}

		$path  = self::path_of( $line['target'] );
		$qpos  = strpos( (string) $line['target'], '?' );
		$query = false === $qpos ? '' : (string) strtok( substr( (string) $line['target'], $qpos + 1 ), '#' );
		$u     = $a['urls'][ $path ] ?? [ 'hits' => 0, 'google' => 0, 'bing' => 0, 'search' => 0, 'ai' => 0, 'filtered' => 0, 'last' => 0, 'status' => 0 ];
		$u['hits'] ++;
		$u[ $group ] ++;
		if ( '' !== $query && $facets ) {
			parse_str( $query, $q );
			if ( class_exists( 'FW_SEO_Facets' ) && FW_SEO_Facets::matching( array_keys( (array) $q ), $facets ) ) {
				$u['filtered'] ++;
			}
		}
		if ( $t >= $u['last'] ) {
			$u['last']   = $t;
			$u['status'] = (int) $line['status'];
		}
		$a['urls'][ $path ] = $u;

		return $a;
	}

	/**
	 * Merge two analyses (adding a second log, or importing a JSON export). Pure.
	 *
	 * @param array $a
	 * @param array $b
	 *
	 * @return array
	 */
	public static function merge( array $a, array $b ) {
		$out = $a;
		foreach ( [ 'lines', 'unread', 'requests' ] as $k ) {
			$out[ $k ] = (int) ( $a[ $k ] ?? 0 ) + (int) ( $b[ $k ] ?? 0 );
		}
		$out['files'] = array_values( array_unique( array_merge( (array) ( $a['files'] ?? [] ), (array) ( $b['files'] ?? [] ) ) ) );
		$out['from']  = min( array_filter( [ (int) ( $a['from'] ?? 0 ), (int) ( $b['from'] ?? 0 ) ] ) ?: [ 0 ] );
		$out['to']    = max( (int) ( $a['to'] ?? 0 ), (int) ( $b['to'] ?? 0 ) );
		foreach ( (array) ( $b['fake'] ?? [] ) as $g => $n ) {
			$out['fake'][ $g ] = (int) ( $out['fake'][ $g ] ?? 0 ) + (int) $n;
		}
		foreach ( (array) ( $b['bots'] ?? [] ) as $k => $bb ) {
			$cur         = $out['bots'][ $k ] ?? [ 'hits' => 0, 'status' => [] ];
			$cur['hits'] += (int) ( $bb['hits'] ?? 0 );
			foreach ( (array) ( $bb['status'] ?? [] ) as $c => $n ) {
				$cur['status'][ $c ] = (int) ( $cur['status'][ $c ] ?? 0 ) + (int) $n;
			}
			$out['bots'][ $k ] = $cur;
		}
		foreach ( (array) ( $b['days'] ?? [] ) as $d => $groups ) {
			foreach ( (array) $groups as $g => $n ) {
				$out['days'][ $d ][ $g ] = (int) ( $out['days'][ $d ][ $g ] ?? 0 ) + (int) $n;
			}
		}
		foreach ( (array) ( $b['urls'] ?? [] ) as $p => $ub ) {
			$cur = $out['urls'][ $p ] ?? [ 'hits' => 0, 'google' => 0, 'bing' => 0, 'search' => 0, 'ai' => 0, 'filtered' => 0, 'last' => 0, 'status' => 0 ];
			foreach ( [ 'hits', 'google', 'bing', 'search', 'ai', 'filtered' ] as $k ) {
				$cur[ $k ] += (int) ( $ub[ $k ] ?? 0 );
			}
			if ( (int) ( $ub['last'] ?? 0 ) >= $cur['last'] ) {
				$cur['last']   = (int) ( $ub['last'] ?? 0 );
				$cur['status'] = (int) ( $ub['status'] ?? 0 );
			}
			$out['urls'][ $p ] = $cur;
		}

		return self::trim( $out );
	}

	/**
	 * Keep the most-visited addresses, so a huge log cannot fill the database.
	 *
	 * @param array $a
	 *
	 * @return array
	 */
	public static function trim( array $a ) {
		if ( count( (array) $a['urls'] ) > self::MAX_URLS ) {
			uasort( $a['urls'], static function ( $x, $y ) {
				return $y['hits'] <=> $x['hits'];
			} );
			$a['urls'] = array_slice( $a['urls'], 0, self::MAX_URLS, true );
		}
		ksort( $a['days'] );

		return $a;
	}

	/**
	 * A JSON export, checked, as an analysis; or a WP_Error.
	 *
	 * @param string $json
	 *
	 * @return array|WP_Error
	 */
	public static function from_json( $json ) {
		$j = json_decode( (string) $json, true );
		if ( ! is_array( $j ) || ( $j['format'] ?? '' ) !== self::FORMAT || ! is_array( $j['analysis'] ?? null ) ) {
			return new WP_Error( 'fw_seo_crawl_log', __( 'That JSON file is not a crawler-visits export from this screen.', 'fw' ) );
		}

		return self::merge( self::blank(), $j['analysis'] );
	}

	/**
	 * Per-address rows as CSV. Pure.
	 *
	 * @param array $a
	 *
	 * @return string
	 */
	public static function to_csv( array $a ) {
		$h = fopen( 'php://temp', 'r+' );
		fputcsv( $h, [ 'path', 'visits', 'google', 'bing', 'other_search', 'ai', 'filter_or_sort', 'last_visit', 'last_status' ], ',', '"', '' );
		foreach ( (array) $a['urls'] as $path => $u ) {
			fputcsv( $h, [ $path, $u['hits'], $u['google'], $u['bing'], $u['search'], $u['ai'], $u['filtered'], $u['last'] ? gmdate( 'c', (int) $u['last'] ) : '', $u['status'] ], ',', '"', '' );
		}
		rewind( $h );
		$out = (string) stream_get_contents( $h );
		fclose( $h );

		return $out;
	}

	/**
	 * Pages that should be crawled but never were in this log. Pure.
	 *
	 * @param string[] $paths Paths of published, indexable pages.
	 * @param array    $a
	 * @param string   $group google|bing
	 *
	 * @return string[]
	 */
	public static function never_crawled( array $paths, array $a, $group = 'google' ) {
		$seen = [];
		foreach ( (array) $a['urls'] as $p => $u ) {
			if ( (int) ( $u[ $group ] ?? 0 ) > 0 ) {
				$seen[ rtrim( $p, '/' ) ] = true;
			}
		}

		return array_values( array_filter( $paths, static function ( $p ) use ( $seen ) {
			return ! isset( $seen[ rtrim( $p, '/' ) ] );
		} ) );
	}

	/* ------------------------------------------------------------------ *
	 * Reading a file
	 * ------------------------------------------------------------------ */

	/**
	 * Google's and Bing's published ranges, cached for a week. A failed fetch
	 * leaves that group unchecked rather than calling every visit an impostor.
	 *
	 * @return array group => CIDR[]
	 */
	public static function ranges() {
		$cached = get_transient( 'fw_seo_crawler_ranges' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$out = [];
		foreach ( self::RANGES as $group => $url ) {
			$r = wp_remote_get( $url, [ 'timeout' => 15 ] );
			$j = is_wp_error( $r ) ? null : json_decode( (string) wp_remote_retrieve_body( $r ), true );
			$cidrs = [];
			foreach ( (array) ( $j['prefixes'] ?? [] ) as $p ) {
				$cidr = $p['ipv4Prefix'] ?? ( $p['ipv6Prefix'] ?? '' );
				if ( '' !== $cidr ) {
					$cidrs[] = (string) $cidr;
				}
			}
			$out[ $group ] = $cidrs;
		}
		if ( array_filter( $out ) ) {
			set_transient( 'fw_seo_crawler_ranges', $out, WEEK_IN_SECONDS );
		}

		return $out;
	}

	/**
	 * Read a log file (plain or .gz) into an analysis.
	 *
	 * @param string $file Path.
	 * @param string $name Shown name.
	 * @param array  $into Start from this analysis (adding a second log).
	 *
	 * @return array|WP_Error
	 */
	public static function read_file( $file, $name, array $into ) {
		$h = gzopen( $file, 'rb' ); // gzopen reads uncompressed files too.
		if ( ! $h ) {
			return new WP_Error( 'fw_seo_crawl_log', __( 'The file could not be opened.', 'fw' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$ranges = self::ranges();
		$facets = class_exists( 'FW_SEO_Facets' ) ? FW_SEO_Facets::params() : [];
		$a      = $into;
		$read   = 0;
		$good   = 0;

		while ( ! gzeof( $h ) && $read < self::MAX_LINES ) {
			$line = gzgets( $h, 16384 );
			if ( false === $line ) {
				break;
			}
			$read ++;
			$p = self::parse_line( $line );
			if ( null === $p ) {
				// Counted in the total too: "lines of log" means every line read.
				$a['lines'] ++;
				$a['unread'] ++;
				continue;
			}
			$good ++;
			$a = self::add( $a, $p, $ranges, $facets );
		}
		gzclose( $h );

		if ( ! $good ) {
			return new WP_Error( 'fw_seo_crawl_log', __( 'No line of that file looks like an access log. Download the "access log" (Apache or Nginx combined format) from your hosting panel; error logs and analytics exports do not work.', 'fw' ) );
		}

		$a['files'][]  = $name;
		$a['files']    = array_values( array_unique( $a['files'] ) );
		$a['verified'] = array_keys( array_filter( $ranges ) );

		return self::trim( $a );
	}

	/** @return array The stored analysis. */
	public static function stored() {
		$s = get_option( self::OPTION, [] );

		return is_array( $s ) && isset( $s['urls'] ) ? $s : self::blank();
	}

	/* ------------------------------------------------------------------ *
	 * Actions
	 * ------------------------------------------------------------------ */

	protected static function guard( $field = '_wpnonce' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fw' ) );
		}
		$nonce = isset( $_REQUEST[ $field ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $field ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'The link has expired. Go back and try again.', 'fw' ) );
		}
	}

	protected static function back( $message, $type = 'success' ) {
		set_transient( self::NOTICE . get_current_user_id(), [ 'message' => $message, 'type' => $type ], MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=fw-seo-settings&view=crawl_log_tab' ) );
		exit;
	}

	/** @internal A log (.log, .txt, .gz) or a JSON export. */
	public static function _action_upload() {
		self::guard( 'fw_seo_crawl_log_nonce' );

		$file = $_FILES['fw_seo_crawl_log_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read as data, never stored as a file.
		if ( ! $file || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			$too_big = $file && in_array( (int) $file['error'], [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true );
			self::back( $too_big
				/* translators: %s: size limit */
				? sprintf( __( 'That file is larger than this server accepts (%s). Upload it compressed (.gz), or a shorter period.', 'fw' ), size_format( wp_max_upload_size() ) )
				: __( 'Choose a file to import.', 'fw' ), 'error' );
		}

		// Shown on screen, never used as a path: keep the name as uploaded (sanitize_file_name would turn access.log.gz into access.log_.gz).
		$name  = sanitize_text_field( wp_basename( (string) $file['name'] ) );
		$add   = ! empty( $_POST['fw_seo_crawl_log_add'] ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		$start = $add ? self::stored() : self::blank();

		if ( preg_match( '/\.json$/i', $name ) ) {
			$a = self::from_json( (string) file_get_contents( $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! is_wp_error( $a ) && $add ) {
				$a = self::merge( $start, $a );
			}
		} else {
			$a = self::read_file( $file['tmp_name'], $name, $start );
		}
		if ( is_wp_error( $a ) ) {
			self::back( $a->get_error_message(), 'error' );
		}

		update_option( self::OPTION, $a, false );
		self::back( sprintf(
			/* translators: 1: lines, 2: crawler requests */
			__( 'Read %1$s lines; %2$s were visits from search engines and AI crawlers.', 'fw' ),
			number_format_i18n( (int) $a['lines'] ),
			number_format_i18n( (int) $a['requests'] )
		) );
	}

	/** @internal CSV for people, JSON that imports back unchanged. */
	public static function _action_export() {
		self::guard();
		$a    = self::stored();
		$kind = isset( $_GET['kind'] ) && 'json' === $_GET['kind'] ? 'json' : 'csv';
		nocache_headers();
		header( 'Content-Disposition: attachment; filename="crawler-visits-' . gmdate( 'Y-m-d' ) . '.' . $kind . '"' );
		if ( 'json' === $kind ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( [ 'format' => self::FORMAT, 'version' => 1, 'analysis' => $a ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			exit;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		echo self::to_csv( $a ); // phpcs:ignore WordPress.Security.EscapeOutput -- a file download.
		exit;
	}

	/** @internal */
	public static function _action_clear() {
		self::guard();
		delete_option( self::OPTION );
		self::back( __( 'Analysis removed.', 'fw' ) );
	}

	/* ------------------------------------------------------------------ *
	 * The report
	 * ------------------------------------------------------------------ */

	/**
	 * Paths of published pages the SEO extension keeps indexable (up to 2,000).
	 *
	 * @return string[]
	 */
	protected static function site_paths() {
		$types = class_exists( 'FW_SEO_Locations' ) ? array_keys( FW_SEO_Locations::post_types() ) : [ 'post', 'page' ];
		$ids   = get_posts( [ 'post_type' => $types, 'post_status' => 'publish', 'numberposts' => 2000, 'fields' => 'ids', 'orderby' => 'modified', 'order' => 'DESC' ] );
		$out   = [];
		foreach ( $ids as $id ) {
			if ( class_exists( 'FW_SEO_Store' ) && FW_SEO_Store::get_post( $id, 'noindex' ) ) {
				continue;
			}
			$path = (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH );
			if ( '' !== $path ) {
				$out[] = $path;
			}
		}

		return $out;
	}

	/** @return string */
	public static function report_html() {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		$a   = self::stored();
		$url = static function ( $action, $args = [] ) {
			return wp_nonce_url( add_query_arg( array_merge( [ 'action' => 'fw_seo_crawl_log_' . $action ], $args ), admin_url( 'admin-post.php' ) ), self::NONCE );
		};

		$html = '<div class="fw-seo-report fw-seo-crawl-log">';
		if ( is_array( $notice ) ) {
			$html .= '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' inline"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}

		// Import / Export.
		$html .= '<h3>' . esc_html__( 'Import / Export', 'fw' ) . '</h3>'
			. wp_nonce_field( self::NONCE, 'fw_seo_crawl_log_nonce', false, false )
			. '<p><input type="file" name="fw_seo_crawl_log_file" accept=".log,.txt,.gz,.json,text/plain,application/gzip,application/json"> '
			. '<label style="margin:0 8px"><input type="checkbox" name="fw_seo_crawl_log_add" value="1"> ' . esc_html__( 'Add to the current analysis', 'fw' ) . '</label>'
			. '<button type="submit" class="button button-primary" formaction="' . esc_attr( admin_url( 'admin-post.php' ) ) . '?action=fw_seo_crawl_log_upload" formenctype="multipart/form-data" formnovalidate>' . esc_html__( 'Import', 'fw' ) . '</button>';
		if ( $a['requests'] ) {
			$html .= ' <a class="button" href="' . esc_url( $url( 'export', [ 'kind' => 'csv' ] ) ) . '">' . esc_html__( 'Export CSV', 'fw' ) . '</a>'
				. ' <a class="button" href="' . esc_url( $url( 'export', [ 'kind' => 'json' ] ) ) . '">' . esc_html__( 'Export JSON', 'fw' ) . '</a>'
				. ' <a class="button-link-delete" style="margin-left:8px" href="' . esc_url( $url( 'clear' ) ) . '">' . esc_html__( 'Remove', 'fw' ) . '</a>';
		}
		$html .= '</p><p class="description">' . esc_html( sprintf(
			/* translators: %s: upload size limit */
			__( 'An access log from your hosting panel (Apache or Nginx, plain or .gz, up to %s here), or a JSON export from this screen. The log is read and discarded; only the totals are kept. A week or more of log gives a fair picture.', 'fw' ),
			size_format( wp_max_upload_size() )
		) ) . '</p>';

		if ( ! $a['requests'] ) {
			return $html . '</div>';
		}

		$date = static function ( $t ) {
			return $t ? wp_date( get_option( 'date_format' ), (int) $t ) : '—';
		};
		$days = max( 1, (int) round( ( $a['to'] - $a['from'] ) / DAY_IN_SECONDS ) + 1 );

		$html .= '<p><strong>' . esc_html( sprintf(
			/* translators: 1: first date, 2: last date, 3: crawler requests, 4: lines */
			__( '%1$s to %2$s: %3$s crawler visits in %4$s lines of log.', 'fw' ),
			$date( $a['from'] ),
			$date( $a['to'] ),
			number_format_i18n( (int) $a['requests'] ),
			number_format_i18n( (int) $a['lines'] )
		) ) . '</strong> ' . esc_html( implode( ', ', (array) $a['files'] ) ) . '</p>';

		foreach ( [ 'google' => 'Googlebot', 'bing' => 'Bingbot' ] as $g => $label ) {
			if ( ! empty( $a['fake'][ $g ] ) ) {
				$html .= '<p class="description">' . esc_html( sprintf(
					/* translators: 1: number, 2: crawler name */
					__( '%1$s requests claimed to be %2$s from addresses that are not its own. They are left out of the counts: anyone can write a crawler\'s name into a request.', 'fw' ),
					number_format_i18n( (int) $a['fake'][ $g ] ),
					$label
				) ) . '</p>';
			}
		}
		if ( ! in_array( 'google', (array) $a['verified'], true ) ) {
			$html .= '<p class="description">' . esc_html__( 'Google\'s address list could not be fetched, so visits that only claim to be Googlebot are counted as Googlebot.', 'fw' ) . '</p>';
		}

		// Who visits.
		$bots = (array) $a['bots'];
		uasort( $bots, static function ( $x, $y ) {
			return $y['hits'] <=> $x['hits'];
		} );
		$html .= '<h3 style="margin-top:24px">' . esc_html__( 'Who visits', 'fw' ) . '</h3><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Crawler', 'fw' ) . '</th><th>' . esc_html__( 'Visits', 'fw' ) . '</th><th>' . esc_html__( 'Per day', 'fw' ) . '</th><th>' . esc_html__( 'OK', 'fw' ) . '</th><th>' . esc_html__( 'Redirected', 'fw' ) . '</th><th>' . esc_html__( 'Not found', 'fw' ) . '</th><th>' . esc_html__( 'Server error', 'fw' ) . '</th></tr></thead><tbody>';
		foreach ( $bots as $k => $b ) {
			$s     = (array) $b['status'];
			$html .= '<tr><td>' . esc_html( self::BOTS[ $k ][0] ?? $k ) . ( 'ai' === ( self::BOTS[ $k ][1] ?? '' ) ? ' <span class="description">(' . esc_html__( 'AI', 'fw' ) . ')</span>' : '' ) . '</td><td>' . esc_html( number_format_i18n( (int) $b['hits'] ) ) . '</td><td>' . esc_html( number_format_i18n( $b['hits'] / $days, 1 ) ) . '</td><td>' . esc_html( number_format_i18n( (int) ( $s['2xx'] ?? 0 ) ) ) . '</td><td>' . esc_html( number_format_i18n( (int) ( $s['3xx'] ?? 0 ) ) ) . '</td><td>' . esc_html( number_format_i18n( (int) ( $s['4xx'] ?? 0 ) ) ) . '</td><td>' . esc_html( number_format_i18n( (int) ( $s['5xx'] ?? 0 ) ) ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		$urls   = (array) $a['urls'];
		$google = array_sum( array_column( $urls, 'google' ) );

		// Wasted visits.
		$filtered = 0;
		$errors   = [];
		foreach ( $urls as $p => $u ) {
			if ( $u['google'] > 0 ) {
				$filtered += min( $u['filtered'], $u['google'] );
			}
			if ( ( $u['google'] + $u['bing'] ) > 0 && ( $u['status'] >= 400 ) ) {
				$errors[ $p ] = $u;
			}
		}
		if ( $google ) {
			$html .= '<h3 style="margin-top:24px">' . esc_html__( 'Where Google\'s visits go', 'fw' ) . '</h3><ul>';
			$html .= '<li>' . esc_html( sprintf(
				/* translators: 1: percent, 2: visits */
				__( '%1$s%% of Googlebot\'s visits (%2$s) were to filter or sort addresses (?orderby=, ?filter_…).', 'fw' ),
				number_format_i18n( 100 * $filtered / $google, 1 ),
				number_format_i18n( $filtered )
			) ) . ( $filtered > 0.1 * $google ? ' <a href="' . esc_url( admin_url( 'admin.php?page=fw-seo-settings&view=robots_tab' ) ) . '">' . esc_html__( 'Keep crawlers out of them', 'fw' ) . '</a>' : '' ) . '</li>';
			$html .= '<li>' . esc_html( sprintf(
				/* translators: %d: addresses */
				_n( '%d address Google or Bing visited now answers with an error.', '%d addresses Google or Bing visited now answer with an error.', count( $errors ), 'fw' ),
				count( $errors )
			) ) . '</li></ul>';
		}

		// Most visited.
		uasort( $urls, static function ( $x, $y ) {
			return $y['google'] <=> $x['google'];
		} );
		$html .= '<h3 style="margin-top:24px">' . esc_html__( 'Most visited by Google', 'fw' ) . '</h3><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Address', 'fw' ) . '</th><th>Google</th><th>Bing</th><th>' . esc_html__( 'AI', 'fw' ) . '</th><th>' . esc_html__( 'Last visit', 'fw' ) . '</th><th>' . esc_html__( 'Answer', 'fw' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $urls, 0, 15, true ) as $p => $u ) {
			if ( ! $u['google'] ) {
				break;
			}
			$html .= '<tr><td>' . esc_html( $p ) . '</td><td>' . (int) $u['google'] . '</td><td>' . (int) $u['bing'] . '</td><td>' . (int) $u['ai'] . '</td><td>' . esc_html( $date( $u['last'] ) ) . '</td><td>' . (int) $u['status'] . '</td></tr>';
		}
		$html .= '</tbody></table>';

		if ( $errors ) {
			uasort( $errors, static function ( $x, $y ) {
				return ( $y['google'] + $y['bing'] ) <=> ( $x['google'] + $x['bing'] );
			} );
			$html .= '<h3 style="margin-top:24px">' . esc_html__( 'Visited, but answering with an error', 'fw' ) . '</h3><p class="description">' . esc_html__( 'Redirect the missing ones to the nearest page; a server error needs fixing on the site.', 'fw' ) . '</p><ul>';
			foreach ( array_slice( $errors, 0, 20, true ) as $p => $u ) {
				$html .= '<li>' . esc_html( $p ) . ' — ' . (int) $u['status'] . ' (' . esc_html( sprintf(
					/* translators: %d: visits */
					_n( '%d visit', '%d visits', $u['google'] + $u['bing'], 'fw' ),
					$u['google'] + $u['bing']
				) ) . ')</li>';
			}
			$html .= '</ul>';
		}

		// Never visited.
		$never = self::never_crawled( self::site_paths(), $a, 'google' );
		$html .= '<h3 style="margin-top:24px">' . esc_html__( 'Pages Google did not visit in this log', 'fw' ) . '</h3>';
		if ( ! $never ) {
			$html .= '<p>' . esc_html__( 'Every published page was visited at least once.', 'fw' ) . '</p>';
		} else {
			$html .= '<p>' . esc_html( sprintf(
				/* translators: 1: pages, 2: days */
				_n( '%1$d published page had no visit from Googlebot in these %2$d days.', '%1$d published pages had no visit from Googlebot in these %2$d days.', count( $never ), 'fw' ),
				count( $never ),
				$days
			) ) . ' ' . esc_html__( 'New pages and pages nothing links to are the usual reason: link to them from related pages, and keep them in the sitemap.', 'fw' ) . '</p><ul>';
			foreach ( array_slice( $never, 0, 25 ) as $p ) {
				$html .= '<li>' . esc_html( $p ) . '</li>';
			}
			$html .= count( $never ) > 25 ? '<li>' . esc_html( sprintf( /* translators: %d: count */ __( '… and %d more.', 'fw' ), count( $never ) - 25 ) ) . '</li>' : '';
			$html .= '</ul>';
		}

		return $html . '</div>';
	}
}
