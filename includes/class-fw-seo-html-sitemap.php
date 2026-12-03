<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * HTML sitemap — a page listing the site's content, for visitors.
 *
 * The XML sitemap is for crawlers; this is the one people ask for. Placed with
 * the [seo_sitemap] shortcode in any page (a text element in the builder, or the
 * editor), it lists each content type under its own heading, pages as a
 * nested tree, and leaves out anything kept out of search results: a page you
 * hid from Google is not one to advertise to visitors either.
 *
 *   [seo_sitemap]                          every covered type
 *   [seo_sitemap types="page,post"]        these, in this order
 *   [seo_sitemap limit="50"]               at most 50 per type (newest first)
 *   [seo_sitemap exclude="12,48"]          leave these ids out
 *
 * @since 2.0.47
 */
class FW_SEO_HTML_Sitemap {

	const TAG = 'seo_sitemap';

	public static function init() {
		add_shortcode( self::TAG, [ __CLASS__, 'render' ] );
	}

	/**
	 * Is a post kept out of search results, by its own switch or its type's?
	 *
	 * @param WP_Post $post
	 *
	 * @return bool
	 */
	protected static function hidden( $post ) {
		if ( class_exists( 'FW_SEO_Store' ) && FW_SEO_Store::get_post( $post->ID, 'noindex' ) ) {
			return true;
		}

		$key = 'post:' . $post->post_type;

		return FW_SEO_Settings::flag( FW_SEO_Settings::robots_id( 'noindex', $key ), FW_SEO_Locations::default_noindex( $key ) );
	}

	/**
	 * @param array|string $atts
	 *
	 * @return string
	 */
	public static function render( $atts = [] ) {
		$atts    = shortcode_atts( [ 'types' => '', 'limit' => 500, 'exclude' => '' ], (array) $atts, self::TAG );
		$covered = array_keys( FW_SEO_Locations::post_types() );
		$types   = '' === trim( $atts['types'] ) ? $covered : array_values( array_intersect( array_map( 'trim', explode( ',', $atts['types'] ) ), $covered ) );
		$exclude = array_filter( array_map( 'intval', explode( ',', (string) $atts['exclude'] ) ) );
		$limit   = max( 1, min( 2000, (int) $atts['limit'] ) );

		// The page this is on is not worth listing on itself.
		if ( get_the_ID() ) {
			$exclude[] = (int) get_the_ID();
		}

		$html = '<div class="fw-seo-html-sitemap">';

		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			if ( ! $object || ! $object->public || 'attachment' === $type ) {
				continue;
			}

			// Hidden as a whole type? Then nothing of it is listed.
			$key = 'post:' . $type;
			if ( FW_SEO_Settings::flag( FW_SEO_Settings::robots_id( 'noindex', $key ), FW_SEO_Locations::default_noindex( $key ) ) ) {
				continue;
			}

			// Ids only: builder pages carry large content and meta, and loading hundreds of them whole
			// exhausts PHP's memory. The list needs only the id, title and parent of each.
			$ids = get_posts( [
				'post_type'              => $type,
				'post_status'            => 'publish',
				'numberposts'            => $limit,
				'orderby'                => $object->hierarchical ? 'menu_order title' : 'date',
				'order'                  => $object->hierarchical ? 'ASC' : 'DESC',
				'exclude'                => $exclude,
				'has_password'           => false,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
			] );
			$posts = self::light_rows( array_diff( array_map( 'intval', $ids ), self::noindexed( $ids ) ) );

			if ( ! $posts ) {
				continue;
			}

			$html .= '<section class="fw-seo-html-sitemap__type"><h2>' . esc_html( $object->labels->name ) . '</h2>';
			$html .= $object->hierarchical ? self::tree( $posts ) : self::flat( $posts );
			$html .= '</section>';
		}

		return $html . '</div>';
	}

	/**
	 * The ids among $ids switched to noindex on their own, read in one query for just that field.
	 *
	 * @param int[] $ids
	 *
	 * @return int[]
	 */
	protected static function noindexed( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids || ! class_exists( 'FW_SEO_Store' ) ) {
			return [];
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ($in)", FW_SEO_Store::meta_key( 'noindex' ) ) );
		$out  = [];
		foreach ( (array) $rows as $r ) {
			$v = maybe_unserialize( $r->meta_value );
			if ( (bool) $v ) {
				$out[] = (int) $r->post_id;
			}
		}

		return $out;
	}

	/**
	 * Id, title and parent of each post, in the given order, without loading content or meta.
	 *
	 * @param int[] $ids
	 *
	 * @return object[]
	 */
	protected static function light_rows( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return [];
		}
		$in  = implode( ',', $ids );
		$map = [];
		foreach ( (array) $wpdb->get_results( "SELECT ID, post_title, post_parent FROM {$wpdb->posts} WHERE ID IN ($in)" ) as $r ) {
			$map[ (int) $r->ID ] = $r;
		}
		$out = [];
		foreach ( $ids as $id ) {
			if ( isset( $map[ $id ] ) ) {
				$out[] = $map[ $id ];
			}
		}

		return $out;
	}

	/** One list item's link; the full post is loaded for its permalink and released again. */
	protected static function link( $p ) {
		$id    = (int) $p->ID;
		$url   = get_permalink( $id );
		$title = apply_filters( 'the_title', $p->post_title, $id );
		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_delete( $id, 'posts' );
		}

		return '<a href="' . esc_url( $url ) . '">' . esc_html( '' !== trim( wp_strip_all_tags( $title ) ) ? wp_strip_all_tags( $title ) : __( '(no title)', 'fw' ) ) . '</a>';
	}

	/** @param WP_Post[] $posts */
	protected static function flat( array $posts ) {
		$html = '<ul>';
		foreach ( $posts as $p ) {
			$html .= '<li>' . self::link( $p ) . '</li>';
		}

		return $html . '</ul>';
	}

	/**
	 * Pages as the nested list they are. A child whose parent is not listed
	 * (hidden or excluded) moves up rather than disappearing.
	 *
	 * @param WP_Post[] $posts
	 */
	protected static function tree( array $posts ) {
		$ids      = array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );
		$children = [];
		foreach ( $posts as $p ) {
			$parent                = in_array( (int) $p->post_parent, $ids, true ) ? (int) $p->post_parent : 0;
			$children[ $parent ][] = $p;
		}

		$walk = static function ( $parent ) use ( &$walk, $children ) {
			if ( empty( $children[ $parent ] ) ) {
				return '';
			}
			$html = '<ul>';
			foreach ( $children[ $parent ] as $p ) {
				$html .= '<li>' . self::link( $p ) . $walk( (int) $p->ID ) . '</li>';
			}

			return $html . '</ul>';
		};

		return $walk( 0 );
	}
}
