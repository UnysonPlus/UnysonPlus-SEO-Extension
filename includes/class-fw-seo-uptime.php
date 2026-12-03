<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Server errors — being told when pages start failing.
 *
 * Once an hour the site fetches its own home page and the pages in its menus.
 * A page that answers with a server error (5xx), or does not answer within
 * the time limit, twice in a row, is "failing": it raises an alert at the top
 * of the Alerts list and on the dashboard, and (unless switched off) one email
 * goes out. One more email goes out when it recovers. Never more than that:
 * an alert that repeats every hour gets filtered as noise.
 *
 * What it cannot see, said plainly in the report: a server that is down
 * completely. The check runs on the site itself, so when the whole server is
 * off, nothing runs to notice. It catches the common case instead — a plugin
 * update, a PHP error or a database problem that breaks pages while the
 * server is still up. An outside uptime monitor covers the rest.
 *
 * An address the site cannot reach at all (connection refused, DNS) is "could
 * not check", not failing: some hosts block a site from calling itself, and
 * that is not an outage.
 *
 * Nothing reads settings during startup (the option-types trap).
 *
 * @since 2.0.63
 */
class FW_SEO_Uptime {

	const OPTION = 'fw_seo_uptime';
	const CRON   = 'fw_seo_uptime_check';

	/** Swapped for report_html() when the settings page is drawn. */
	const PLACEHOLDER = '<!--fw-seo-uptime-report-->';

	/** Pages watched: the home page plus menu pages, at most this many. */
	const MAX_PAGES = 10;

	/** Seconds a page may take before it counts as not answering. */
	const TIMEOUT = 20;

	/** Failures in a row before a page is called failing. */
	const STRIKES = 2;

	/** Events kept for the report. */
	const KEEP_EVENTS = 40;

	public static function init() {
		add_action( self::CRON, [ __CLASS__, 'run' ] );
		add_action( 'admin_init', [ __CLASS__, '_schedule' ] );
		add_action( 'admin_post_fw_seo_uptime_run', [ __CLASS__, '_action_run' ] );
	}

	/** @return bool */
	public static function enabled() {
		return class_exists( 'FW_SEO_Settings' ) && FW_SEO_Settings::flag( 'uptime_on', true );
	}

	/** @internal */
	public static function _schedule() {
		$next = wp_next_scheduled( self::CRON );

		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::CRON );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Judgements — pure
	 * ------------------------------------------------------------------ */

	/**
	 * What one answer means.
	 *
	 * @param int    $code  HTTP status, 0 when there was none.
	 * @param string $error The transport error, if any.
	 *
	 * @return string ok|fail|unknown
	 */
	public static function classify( $code, $error = '' ) {
		$code = (int) $code;

		if ( $code >= 500 ) {
			return 'fail';
		}
		if ( $code > 0 ) {
			return 'ok'; // 2xx, 3xx, and 4xx: a 404 is reported elsewhere, not an outage.
		}
		// No answer: a timeout is a page that hangs; anything else is usually
		// the host not letting the site call itself.
		return preg_match( '/timed out|timeout|operation timed/i', (string) $error ) ? 'fail' : 'unknown';
	}

	/**
	 * Fold one round of answers into the state, and say what changed. Pure.
	 *
	 * @param array $state   { pages: { url: { strikes, failing, since, last_code, last_error, last_ok } }, events: [] }
	 * @param array $answers url => [ code, error ]
	 * @param int   $now
	 *
	 * @return array{state: array, down: array, up: array}
	 */
	public static function step( array $state, array $answers, $now ) {
		$pages = (array) ( $state['pages'] ?? [] );
		$down  = [];
		$up    = [];

		foreach ( $answers as $url => $a ) {
			$code  = (int) ( $a[0] ?? 0 );
			$error = (string) ( $a[1] ?? '' );
			$kind  = self::classify( $code, $error );
			$p     = (array) ( $pages[ $url ] ?? [ 'strikes' => 0, 'failing' => false, 'since' => 0, 'last_ok' => 0 ] );

			$p['last_code']  = $code;
			$p['last_error'] = $error;
			$p['last_kind']  = $kind;
			$p['checked']    = $now;

			if ( 'fail' === $kind ) {
				$p['strikes'] = (int) $p['strikes'] + 1;
				if ( ! $p['failing'] && $p['strikes'] >= self::STRIKES ) {
					$p['failing'] = true;
					$p['since']   = $now;
					$down[]       = [ 'url' => $url, 'code' => $code, 'error' => $error ];
				}
			} elseif ( 'ok' === $kind ) {
				if ( $p['failing'] ) {
					$up[] = [ 'url' => $url, 'code' => $code, 'since' => (int) $p['since'] ];
				}
				$p['strikes'] = 0;
				$p['failing'] = false;
				$p['since']   = 0;
				$p['last_ok'] = $now;
			}
			// 'unknown' changes nothing: no answer from a blocked call is no news.

			$pages[ $url ] = $p;
		}

		// Pages no longer watched (taken out of the menu) are forgotten.
		$pages = array_intersect_key( $pages, $answers );

		$events = (array) ( $state['events'] ?? [] );
		foreach ( $down as $d ) {
			$events[] = [ 'time' => $now, 'url' => $d['url'], 'kind' => 'down', 'code' => $d['code'], 'error' => $d['error'] ];
		}
		foreach ( $up as $u ) {
			$events[] = [ 'time' => $now, 'url' => $u['url'], 'kind' => 'up', 'code' => $u['code'], 'lasted' => $now - $u['since'] ];
		}

		return [
			'state' => [ 'pages' => $pages, 'events' => array_slice( $events, -self::KEEP_EVENTS ), 'checked' => $now ],
			'down'  => $down,
			'up'    => $up,
		];
	}

	/* ------------------------------------------------------------------ *
	 * The check
	 * ------------------------------------------------------------------ */

	/**
	 * The home page and the internal pages linked from the site's menus.
	 *
	 * @return string[]
	 */
	public static function watched() {
		$urls = [ trailingslashit( home_url( '/' ) ) ];
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		foreach ( (array) get_nav_menu_locations() as $menu_id ) {
			foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
				$url = isset( $item->url ) ? (string) $item->url : '';
				if ( '' === $url || '#' === $url[0] || wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
					continue;
				}
				$url = strtok( $url, '#' );
				if ( ! in_array( $url, $urls, true ) ) {
					$urls[] = $url;
				}
				if ( count( $urls ) >= self::MAX_PAGES ) {
					break 2;
				}
			}
		}

		/** Filters the addresses the hourly server-error check fetches. */
		return array_slice( array_values( array_unique( (array) apply_filters( 'fw_seo_uptime_urls', $urls ) ) ), 0, self::MAX_PAGES );
	}

	/**
	 * Fetch every watched page once, record, alert.
	 *
	 * @return array The stored state.
	 */
	public static function run() {
		$answers = [];

		foreach ( self::watched() as $url ) {
			$r = wp_remote_get( $url, [
				'timeout'     => self::TIMEOUT,
				'redirection' => 3,
				'sslverify'   => false, // the site calling itself; local certificates are often self-signed
				'user-agent'  => 'Mozilla/5.0 (compatible; UnysonPlusUptime/1.0)',
				'headers'     => [ 'Cache-Control' => 'no-cache' ],
			] );
			$answers[ $url ] = is_wp_error( $r ) ? [ 0, $r->get_error_message() ] : [ (int) wp_remote_retrieve_response_code( $r ), '' ];
		}

		$result = self::step( (array) get_option( self::OPTION, [] ), $answers, time() );
		update_option( self::OPTION, $result['state'], false );

		if ( $result['down'] || $result['up'] ) {
			self::email( $result['down'], $result['up'] );
			// The Alerts list is rebuilt daily; a failing page should not wait for that.
			if ( class_exists( 'FW_SEO_Alerts' ) ) {
				FW_SEO_Alerts::collect();
			}
		}

		return $result['state'];
	}

	/**
	 * One email per change, never per hour.
	 *
	 * @param array $down
	 * @param array $up
	 *
	 * @return bool
	 */
	protected static function email( array $down, array $up ) {
		if ( ! FW_SEO_Settings::flag( 'uptime_email', true ) ) {
			return false;
		}

		$to    = trim( (string) FW_SEO_Settings::get( 'alerts_email_to', '' ) ) ?: (string) get_option( 'admin_email' );
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = [];

		foreach ( $down as $d ) {
			$lines[] = '✗ ' . $d['url'] . "\n  " . self::describe( (int) $d['code'], (string) $d['error'] );
		}
		foreach ( $up as $u ) {
			$lines[] = '✓ ' . $u['url'] . "\n  " . __( 'Working again.', 'fw' );
		}

		$subject = $down
			/* translators: %s: site name */
			? sprintf( __( '[%s] Pages are failing', 'fw' ), $site )
			/* translators: %s: site name */
			: sprintf( __( '[%s] Pages are working again', 'fw' ), $site );

		$body = implode( "\n\n", $lines ) . "\n\n";
		if ( $down ) {
			$body .= __( 'Checked twice, an hour apart. Common causes: a plugin or theme update, a PHP error, or a database problem. Your host\'s error log usually names it.', 'fw' ) . "\n\n";
		}
		$body .= sprintf(
			/* translators: %s: settings URL */
			__( 'You get one email when pages start failing and one when they recover. Turn it off under SEO → Alerts: %s', 'fw' ),
			admin_url( 'admin.php?page=fw-seo-settings&view=alerts_tab' )
		);

		return (bool) wp_mail( $to, $subject, $body );
	}

	/**
	 * A failure in words.
	 *
	 * @param int    $code
	 * @param string $error
	 *
	 * @return string
	 */
	public static function describe( $code, $error = '' ) {
		if ( $code >= 500 ) {
			/* translators: %d: HTTP status code */
			return sprintf( __( 'Answers with a server error (%d).', 'fw' ), $code );
		}

		/* translators: %d: seconds */
		return sprintf( __( 'Does not answer within %d seconds.', 'fw' ), self::TIMEOUT );
	}

	/**
	 * Failing pages as alerts, for FW_SEO_Alerts::collect().
	 *
	 * @return array
	 */
	public static function alerts() {
		if ( ! self::enabled() ) {
			return [];
		}

		$out = [];
		foreach ( (array) ( get_option( self::OPTION, [] )['pages'] ?? [] ) as $url => $p ) {
			if ( empty( $p['failing'] ) ) {
				continue;
			}
			$post_id = (int) url_to_postid( $url );
			$out[]   = [
				'url'      => $url,
				'post_id'  => $post_id,
				'title'    => $post_id ? get_the_title( $post_id ) : $url,
				'link'     => admin_url( 'admin.php?page=fw-seo-settings&view=alerts_tab' ),
				'type'     => 'server',
				'priority' => -2,
				'message'  => self::describe( (int) ( $p['last_code'] ?? 0 ), (string) ( $p['last_error'] ?? '' ) )
					. ' ' . sprintf(
						/* translators: %s: how long ago */
						__( 'Failing for %s.', 'fw' ),
						human_time_diff( (int) $p['since'], time() )
					),
			];
		}

		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * The report
	 * ------------------------------------------------------------------ */

	/** @internal "Check now". */
	public static function _action_run() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fw' ) );
		}
		check_admin_referer( 'fw_seo_uptime_run' );
		// Twice, so a page can reach "failing" without waiting an hour.
		self::run();
		self::run();
		wp_safe_redirect( admin_url( 'admin.php?page=fw-seo-settings&view=alerts_tab' ) );
		exit;
	}

	/** @return string */
	public static function report_html() {
		$state = (array) get_option( self::OPTION, [] );
		$pages = (array) ( $state['pages'] ?? [] );
		$run   = wp_nonce_url( admin_url( 'admin-post.php?action=fw_seo_uptime_run' ), 'fw_seo_uptime_run' );

		$html  = '<div class="fw-seo-report fw-seo-uptime">';
		if ( ! self::enabled() ) {
			return $html . '<p>' . esc_html__( 'The hourly check is off.', 'fw' ) . '</p></div>';
		}
		if ( ! $pages ) {
			$html .= '<p>' . esc_html__( 'Not checked yet. The first check runs within the hour.', 'fw' ) . ' <a class="button" href="' . esc_url( $run ) . '">' . esc_html__( 'Check the pages now', 'fw' ) . '</a></p>';
			return $html . '</div>';
		}

		$failing = array_filter( $pages, static function ( $p ) { return ! empty( $p['failing'] ); } );
		$unknown = array_filter( $pages, static function ( $p ) { return 'unknown' === ( $p['last_kind'] ?? '' ); } );

		$html .= '<p><strong>' . ( $failing
			/* translators: %d: number of pages */
			? esc_html( sprintf( _n( '%d page is failing.', '%d pages are failing.', count( $failing ), 'fw' ), count( $failing ) ) )
			/* translators: %d: number of pages */
			: esc_html( sprintf( _n( 'The %d page watched is working.', 'All %d pages watched are working.', count( $pages ), 'fw' ), count( $pages ) ) ) )
			. '</strong> ' . esc_html( sprintf(
				/* translators: %s: time ago */
				__( 'Last checked %s ago.', 'fw' ),
				human_time_diff( (int) ( $state['checked'] ?? time() ), time() )
			) ) . ' <a class="button" href="' . esc_url( $run ) . '">' . esc_html__( 'Check the pages now', 'fw' ) . '</a></p>';

		if ( $unknown && count( $unknown ) === count( $pages ) ) {
			$html .= '<p class="description">' . esc_html__( 'The site could not reach its own pages at all. Some hosts block a site from calling itself; if pages open normally in a browser, ask the host to allow it, or use an outside uptime monitor instead.', 'fw' ) . '</p>';
		}

		$html .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Page', 'fw' ) . '</th><th>' . esc_html__( 'Last answer', 'fw' ) . '</th><th>' . esc_html__( 'Status', 'fw' ) . '</th></tr></thead><tbody>';
		foreach ( $pages as $url => $p ) {
			$kind  = (string) ( $p['last_kind'] ?? '' );
			$label = ! empty( $p['failing'] ) ? __( 'Failing', 'fw' ) : ( 'unknown' === $kind ? __( 'Could not check', 'fw' ) : ( 'fail' === $kind ? __( 'Failed once', 'fw' ) : __( 'Working', 'fw' ) ) );
			$code  = (int) ( $p['last_code'] ?? 0 );
			$html .= '<tr><td><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $url ) . '</a></td><td>'
				. esc_html( $code ? (string) $code : ( (string) ( $p['last_error'] ?? '' ) ?: '—' ) ) . '</td><td>' . esc_html( $label ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		$events = array_reverse( (array) ( $state['events'] ?? [] ) );
		if ( $events ) {
			$html .= '<h3 style="margin-top:24px">' . esc_html__( 'History', 'fw' ) . '</h3><ul>';
			foreach ( array_slice( $events, 0, 15 ) as $e ) {
				$when  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $e['time'] );
				$what  = 'down' === $e['kind']
					? self::describe( (int) $e['code'], (string) ( $e['error'] ?? '' ) )
					/* translators: %s: duration */
					: sprintf( __( 'Working again after %s.', 'fw' ), human_time_diff( 0, (int) ( $e['lasted'] ?? 0 ) ) );
				$html .= '<li><strong>' . esc_html( $when ) . '</strong> ' . esc_html( $e['url'] ) . ': ' . esc_html( $what ) . '</li>';
			}
			$html .= '</ul>';
		}

		$html .= '<p class="description">' . esc_html__( 'The check runs on the site itself, so it catches pages that break while the server is up (a plugin update, a PHP or database error). A server that is down completely cannot report itself: an outside uptime monitor covers that.', 'fw' ) . '</p>';

		return $html . '</div>';
	}
}
