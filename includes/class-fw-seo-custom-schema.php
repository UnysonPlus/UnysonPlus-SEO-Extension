<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Your own JSON-LD, merged into the graph instead of printed beside it.
 *
 * SEO people and clients hand over ready-written structured data — a
 * VacationRental with its beds and amenities, an AboutPage with a breadcrumb.
 * Printing it as a second <script> next to the graph this extension already
 * builds describes the site twice: two organisations, two records sharing one
 * `@id` with different types. Search engines read that as conflicting data.
 *
 * So pasted records are MERGED:
 *  - a pasted record whose `@id` matches a built-in one takes its place;
 *  - with "replaces the site identity" on, the first pasted business-like
 *    record stands in for the built-in Organization / Person, and every
 *    built-in reference to the old identity is pointed at it;
 *  - everything else is added to the graph.
 *
 * Two places to paste: site-wide (SEO settings → Structured data) and per page
 * (the page's SEO box → Advanced). A page's record beats a site-wide one with
 * the same `@id`.
 *
 * Broken JSON is kept (so nothing typed is lost) but never published; the box
 * it was pasted into says what is wrong and on which line.
 *
 * @since 2.0.67
 */
class FW_SEO_Custom_Schema {

	/** Types that describe a page, the site or a part of a page — never the business itself. */
	const NOT_IDENTITY = [
		'WebSite', 'WebPage', 'AboutPage', 'ContactPage', 'FAQPage', 'CollectionPage', 'ItemPage',
		'ProfilePage', 'SearchResultsPage', 'CheckoutPage', 'QAPage', 'MedicalWebPage', 'RealEstateListing',
		'BreadcrumbList', 'ImageObject', 'VideoObject', 'ItemList', 'SiteNavigationElement', 'WPHeader',
		'WPFooter', 'WPSideBar', 'Article', 'BlogPosting', 'NewsArticle', 'Question', 'Answer', 'HowTo',
		'Event', 'Product', 'Offer', 'Review', 'Recipe',
	];

	public static function init() {
		// After FW_SEO_Entities (20), so a pasted identity replaces a configured local business too.
		add_filter( 'fw_seo_schema_graph', [ __CLASS__, '_filter_graph' ], 30, 2 );
	}

	/* ---------------------------------------------------------------------- *
	 * Pure — tested without WordPress state
	 * ---------------------------------------------------------------------- */

	/**
	 * Read pasted text: bare JSON, or one or more <script type="application/ld+json">
	 * blocks with HTML comments around them.
	 *
	 * @param string $text
	 *
	 * @return array{ok:bool,nodes:array,error:string,line:int,warnings:array}
	 */
	public static function parse( $text ) {
		$out  = [ 'ok' => true, 'nodes' => [], 'error' => '', 'line' => 0, 'warnings' => [] ];
		$text = trim( (string) $text );

		if ( '' === $text ) {
			return $out;
		}

		// Comments are blanked rather than removed, so line numbers still match the box.
		$text = preg_replace_callback( '/<!--.*?-->/s', static function ( $m ) {
			return preg_replace( '/[^\n]/', ' ', $m[0] );
		}, $text );

		$blocks = [];

		if ( false !== stripos( $text, '<script' ) ) {
			if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script\s*>#is', $text, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
				return self::fail( $out, __( 'A <script> tag is opened but never closed.', 'fw' ), 0 );
			}

			foreach ( $m as $script ) {
				if ( ! preg_match( '#type\s*=\s*["\']?application/ld\+json#i', $script[1][0] ) ) {
					return self::fail( $out, __( 'Only <script type="application/ld+json"> blocks can go here. Scripts that run code are not allowed.', 'fw' ), substr_count( substr( $text, 0, $script[0][1] ), "\n" ) + 1 );
				}
				$blocks[] = [ $script[2][0], substr_count( substr( $text, 0, $script[2][1] ), "\n" ) ];
			}
		} else {
			$blocks[] = [ $text, 0 ];
		}

		foreach ( $blocks as $block ) {
			list( $json, $line_offset ) = $block;

			$data = json_decode( $json, true );

			if ( null === $data && JSON_ERROR_NONE !== json_last_error() ) {
				$at = self::error_at( $json );

				return self::fail( $out, $at['message'], $line_offset + $at['line'] );
			}

			if ( ! is_array( $data ) ) {
				return self::fail( $out, __( 'Expected a JSON object or a list of objects.', 'fw' ), $line_offset + 1 );
			}

			if ( isset( $data['@context'] ) && ! self::is_schema_context( $data['@context'] ) ) {
				$out['warnings'][] = __( 'The @context is not schema.org; the records are published with the schema.org context.', 'fw' );
			}

			if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) {
				$list = $data['@graph'];
			} elseif ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
				$list = $data;
			} else {
				$list = [ $data ];
			}

			foreach ( $list as $node ) {
				if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
					$out['warnings'][] = __( 'A record without an @type was skipped.', 'fw' );
					continue;
				}
				unset( $node['@context'] );
				$out['nodes'][] = $node;
			}
		}

		$seen = [];
		foreach ( $out['nodes'] as $node ) {
			$id = (string) ( $node['@id'] ?? '' );
			if ( '' !== $id && isset( $seen[ $id ] ) ) {
				/* translators: %s: an @id */
				$out['warnings'][] = sprintf( __( 'Two records use the @id %s; only the last one is published.', 'fw' ), $id );
			}
			$seen[ $id ] = true;
		}

		return $out;
	}

	/**
	 * @param array  $out
	 * @param string $message
	 * @param int    $line
	 *
	 * @return array
	 */
	protected static function fail( array $out, $message, $line ) {
		$out['ok']    = false;
		$out['error'] = $message;
		$out['line']  = (int) $line;

		return $out;
	}

	/**
	 * @param mixed $context
	 *
	 * @return bool
	 */
	protected static function is_schema_context( $context ) {
		$check = static function ( $c ) {
			return is_string( $c ) && (bool) preg_match( '#^https?://schema\.org/?$#i', trim( $c ) );
		};

		if ( is_array( $context ) ) {
			foreach ( $context as $c ) {
				if ( $check( $c ) ) {
					return true;
				}
			}

			return false;
		}

		return $check( $context );
	}

	/**
	 * Where a JSON text first goes wrong. json_decode() only says THAT it failed;
	 * a person fixing a pasted block needs the line.
	 *
	 * @param string $json
	 *
	 * @return array{line:int,message:string}
	 */
	public static function error_at( $json ) {
		$s   = (string) $json;
		$n   = strlen( $s );
		$i   = 0;
		$err = null;

		$ws = static function () use ( $s, $n, &$i ) {
			while ( $i < $n && false !== strpos( " \t\r\n", $s[ $i ] ) ) {
				$i++;
			}
		};

		$value = null;
		$value = static function () use ( $s, $n, &$i, &$err, $ws, &$value ) {
			$ws();
			if ( $i >= $n ) {
				$err = __( 'The JSON ends too early: a } or ] is missing.', 'fw' );

				return false;
			}
			$c = $s[ $i ];
			if ( '{' === $c || '[' === $c ) {
				$close = '{' === $c ? '}' : ']';
				$i++;
				$ws();
				if ( $i < $n && $s[ $i ] === $close ) {
					$i++;

					return true;
				}
				while ( true ) {
					$ws();
					if ( '}' === $close ) {
						if ( $i >= $n || '"' !== $s[ $i ] ) {
							$err = __( 'Expected a "quoted" property name here. Look for a comma after the last item, or a missing quote.', 'fw' );

							return false;
						}
						if ( ! $value() ) {
							return false;
						}
						$ws();
						if ( $i >= $n || ':' !== $s[ $i ] ) {
							$err = __( 'Expected a colon after the property name.', 'fw' );

							return false;
						}
						$i++;
					}
					if ( ! $value() ) {
						return false;
					}
					$ws();
					if ( $i < $n && ',' === $s[ $i ] ) {
						$i++;
						continue;
					}
					if ( $i < $n && $s[ $i ] === $close ) {
						$i++;

						return true;
					}
					$err = sprintf(
						/* translators: %s: a bracket character */
						__( 'Expected a comma or a closing %s here.', 'fw' ),
						$close
					);

					return false;
				}
			}
			if ( '"' === $c ) {
				$i++;
				while ( $i < $n ) {
					if ( '\\' === $s[ $i ] ) {
						$i += 2;
						continue;
					}
					if ( '"' === $s[ $i ] ) {
						$i++;

						return true;
					}
					if ( "\n" === $s[ $i ] ) {
						break;
					}
					$i++;
				}
				$err = __( 'A text value is not closed with a straight double quote (").', 'fw' );

				return false;
			}
			if ( preg_match( '/\G(?:-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null)/', $s, $m, 0, $i ) ) {
				$i += strlen( $m[0] );

				return true;
			}
			$err = __( 'This is not valid JSON here. Text needs straight double quotes ("), not curly ones or single quotes.', 'fw' );

			return false;
		};

		if ( $value() ) {
			$ws();
			if ( $i < $n ) {
				$err = __( 'There is extra text after the end of the JSON.', 'fw' );
			}
		}

		return [
			'line'    => substr_count( substr( $s, 0, min( $i, $n ) ), "\n" ) + 1,
			'message' => $err ?: __( 'The JSON could not be read.', 'fw' ),
		];
	}

	/**
	 * Is this record the business / person itself, rather than a page or a part of one?
	 *
	 * @param array $node
	 *
	 * @return bool
	 */
	public static function is_identity_candidate( array $node ) {
		$types = (array) ( $node['@type'] ?? [] );

		foreach ( $types as $t ) {
			if ( in_array( (string) $t, self::NOT_IDENTITY, true ) ) {
				return false;
			}
		}

		return (bool) $types;
	}

	/**
	 * Merge pasted records into the built graph.
	 *
	 * @param array  $built        the graph's nodes so far
	 * @param array  $site_nodes   parsed site-wide records
	 * @param array  $page_nodes   parsed records of this page
	 * @param bool   $identity     the site-wide identity switch
	 * @param string $publisher_id the built-in identity's @id
	 *
	 * @return array
	 */
	public static function merge( array $built, array $site_nodes, array $page_nodes, $identity, $publisher_id ) {
		if ( ! $site_nodes && ! $page_nodes ) {
			return $built;
		}

		$new_identity = '';

		if ( $identity ) {
			foreach ( $site_nodes as $k => $node ) {
				if ( self::is_identity_candidate( $node ) ) {
					if ( empty( $node['@id'] ) ) {
						$site_nodes[ $k ]['@id'] = $publisher_id;
					}
					$new_identity = (string) $site_nodes[ $k ]['@id'];
					break;
				}
			}
		}

		if ( '' !== $new_identity ) {
			$built = array_values( array_filter( $built, static function ( $n ) use ( $publisher_id ) {
				return ! is_array( $n ) || ( $n['@id'] ?? '' ) !== $publisher_id;
			} ) );

			if ( $new_identity !== $publisher_id ) {
				$built = self::repoint( $built, $publisher_id, $new_identity );
			}
		}

		// Index the built graph by @id, then lay the pasted records over it in order:
		// site-wide first, the page's own last, so the page wins.
		$out   = [];
		$by_id = [];

		foreach ( $built as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$id = (string) ( $node['@id'] ?? '' );
			if ( '' !== $id ) {
				$by_id[ $id ] = count( $out );
			}
			$out[] = $node;
		}

		foreach ( array_merge( $site_nodes, $page_nodes ) as $node ) {
			$id = (string) ( $node['@id'] ?? '' );
			if ( '' !== $id && isset( $by_id[ $id ] ) ) {
				$out[ $by_id[ $id ] ] = $node;
				continue;
			}
			if ( '' !== $id ) {
				$by_id[ $id ] = count( $out );
			}
			$out[] = $node;
		}

		return $out;
	}

	/**
	 * Point every { "@id": $from } reference at $to.
	 *
	 * @param mixed  $value
	 * @param string $from
	 * @param string $to
	 *
	 * @return mixed
	 */
	protected static function repoint( $value, $from, $to ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $k => $v ) {
			if ( '@id' === $k && $v === $from ) {
				$value[ $k ] = $to;
			} elseif ( is_array( $v ) ) {
				$value[ $k ] = self::repoint( $v, $from, $to );
			}
		}

		return $value;
	}

	/* ---------------------------------------------------------------------- *
	 * WordPress side
	 * ---------------------------------------------------------------------- */

	/**
	 * @return array parsed site-wide records
	 */
	public static function site() {
		return self::parse( (string) FW_SEO_Settings::get( 'custom_schema', '' ) );
	}

	/** @internal */
	public static function _filter_graph( $nodes, $ctx ) {
		$site = self::site();
		$page = self::parse( (string) FW_SEO_Store::get( $ctx, 'schema' ) );

		return self::merge(
			(array) $nodes,
			$site['ok'] ? $site['nodes'] : [],
			$page['ok'] ? $page['nodes'] : [],
			FW_SEO_Settings::flag( 'custom_schema_identity', false ),
			FW_SEO_Schema::publisher_id()
		);
	}

	/**
	 * The readout under a box: what was found, or what is wrong and where.
	 *
	 * @param string $text
	 * @param bool   $identity show which record becomes the site identity
	 *
	 * @return string HTML
	 */
	public static function status_html( $text, $identity = false ) {
		if ( '' === trim( (string) $text ) ) {
			return '';
		}

		$r = self::parse( $text );

		if ( ! $r['ok'] ) {
			return '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Not published:', 'fw' ) . '</strong> '
				. esc_html( $r['line'] ? sprintf(
					/* translators: 1: line number, 2: what is wrong */
					__( 'line %1$d: %2$s', 'fw' ),
					$r['line'],
					$r['error']
				) : $r['error'] )
				. ' ' . esc_html__( 'Fix it and save again. Your text is kept as it is.', 'fw' ) . '</p></div>';
		}

		$items     = [];
		$picked    = false;
		foreach ( $r['nodes'] as $node ) {
			$label = implode( ', ', array_map( 'strval', (array) $node['@type'] ) );
			$id    = (string) ( $node['@id'] ?? '' );
			$extra = '';
			if ( $identity && ! $picked && self::is_identity_candidate( $node ) ) {
				$picked = true;
				$extra  = ' — <em>' . esc_html__( 'replaces the site identity', 'fw' ) . '</em>';
			}
			$items[] = '<li><code>' . esc_html( $label ) . '</code>' . ( '' !== $id ? ' ' . esc_html( $id ) : '' ) . $extra . '</li>';
		}

		$html = '<div class="notice notice-success inline"><p>' . esc_html( sprintf(
			/* translators: %d: number of records */
			_n( 'Published: %d record.', 'Published: %d records.', count( $r['nodes'] ), 'fw' ),
			count( $r['nodes'] )
		) ) . '</p><ul style="margin:0 0 8px 18px;list-style:disc">' . implode( '', $items ) . '</ul>';

		if ( $identity && ! $picked ) {
			$html .= '<p>' . esc_html__( 'No record here can stand for the business itself (only pages, breadcrumbs and the like), so the built-in site identity stays.', 'fw' ) . '</p>';
		}

		foreach ( $r['warnings'] as $w ) {
			$html .= '<p>' . esc_html( $w ) . '</p>';
		}

		return $html . '</div>';
	}

	/**
	 * Tidy a pasted value for storage: valid JSON is kept as typed (comments,
	 * <script> tags and all, so it reads back exactly as pasted); only the
	 * surrounding whitespace goes.
	 *
	 * @param mixed $value
	 *
	 * @return string
	 */
	public static function clean( $value ) {
		return trim( str_replace( "\r\n", "\n", (string) $value ) );
	}
}
