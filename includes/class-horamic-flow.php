<?php
/**
 * Navigation between pages: which page a visitor came from when they followed an internal link.
 *
 * Only the referrer of the request is used, so there are no cookies and nothing is kept per visitor. Every
 * counted view adds at most one edge (from URL, to URL) to a daily counter.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Flow {

	/** Edges sent per target URL and day (the busiest ones). */
	const TOP_PER_TARGET = 20;
	/** New edge rows stored per day, so spoofed referrers cannot grow the table without limit. */
	const MAX_ROWS_PER_DAY = 5000;
	const MAX_URL          = 2048;

	/** Query arguments that make WordPress render another page (search, archives, ...). Without them the URL would point to the wrong page. */
	const ROUTING_ARGS = array( 's', 'p', 'page_id', 'page', 'paged', 'cpage', 'cat', 'tag', 'attachment_id', 'post_type', 'preview', 'm', 'author', 'name', 'pagename', 'feed' );

	// ── Pure helpers (no WordPress calls, unit tested) ──────────────────────

	/**
	 * The page the visitor came from, as a URL comparable to $to_url.
	 *
	 * @param string $referrer Raw referrer, percent-encoding intact.
	 * @param string $to_url   Canonical URL of the page that was viewed. Scheme and host are taken from it.
	 * @param string $own_host Host of this site.
	 * @return string The URL, or '' when the referrer is not another page of this site.
	 */
	public static function from_url( $referrer, $to_url, $own_host ) {
		$referrer = trim( (string) $referrer );
		if ( '' === $referrer || strlen( $referrer ) > self::MAX_URL ) {
			return '';
		}

		$from = parse_url( $referrer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress.
		$to   = parse_url( (string) $to_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $from ) || ! is_array( $to ) || empty( $from['scheme'] ) || empty( $from['host'] ) || empty( $to['scheme'] ) || empty( $to['host'] ) ) {
			return '';
		}
		if ( ! in_array( strtolower( $from['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		if ( ! Horamic_Source_Classifier::same_host( Horamic_Source_Classifier::host_of( $referrer ), $own_host ) ) {
			return '';
		}

		if ( ! empty( $from['query'] ) ) {
			parse_str( $from['query'], $args );
			foreach ( self::ROUTING_ARGS as $arg ) {
				if ( array_key_exists( $arg, $args ) ) {
					return '';
				}
			}
		}

		$path = isset( $from['path'] ) && '' !== $from['path'] ? $from['path'] : '/';
		if ( '/' !== $path[0] || preg_match( '#/wp-(admin|login\.php|json)#i', $path ) ) {
			return '';
		}

		$authority = $to['host'] . ( isset( $to['port'] ) ? ':' . $to['port'] : '' );
		$result    = self::normalize_encoding( $to['scheme'] . '://' . $authority . $path );

		// A reload or a link to the same page is not a step.
		if ( rtrim( $result, '/' ) === rtrim( self::normalize_encoding( (string) $to_url ), '/' ) ) {
			return '';
		}
		return $result;
	}

	/** Browsers send %C3%BC, WordPress permalinks may carry %c3%bc. Both must end up as the same key. */
	public static function normalize_encoding( $url ) {
		return preg_replace_callback(
			'/%[0-9a-f]{2}/i',
			static function ( $m ) {
				return strtoupper( $m[0] );
			},
			(string) $url
		);
	}

	/**
	 * One entry per edge with full daily totals, the busiest TOP_PER_TARGET per (day, target).
	 *
	 * @param array[] $rows Rows from Horamic_Storage::pending_flows().
	 * @return array[] Rows of { from, to, day, views }.
	 */
	public static function build_payload( array $rows ) {
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row['day'] . '|' . $row['to_hash'] ][] = $row;
		}

		$out = array();
		foreach ( $groups as $group ) {
			usort(
				$group,
				static function ( $a, $b ) {
					if ( (int) $a['views'] !== (int) $b['views'] ) {
						return (int) $b['views'] - (int) $a['views'];
					}
					return strcmp( $a['from_url'], $b['from_url'] );
				}
			);
			foreach ( array_slice( $group, 0, self::TOP_PER_TARGET ) as $row ) {
				if ( (int) $row['views'] < 1 ) {
					continue;
				}
				$out[] = array(
					'from'  => $row['from_url'],
					'to'    => $row['to_url'],
					'day'   => $row['day'],
					'views' => (int) $row['views'],
				);
			}
		}
		return $out;
	}

	// ── Record: called after a view was counted ─────────────────────────────

	/**
	 * Counts the step from the referrer page to $to_url, when the view came from another page of this site.
	 *
	 * @param string $referrer Raw referrer, percent-encoding intact.
	 * @param string $to_url   Canonical URL of the viewed page.
	 * @param string $own_host Host of this site.
	 */
	public static function record( $referrer, $to_url, $own_host ) {
		if ( ! Horamic_Settings::tracks_flows() ) {
			return;
		}
		$from = self::from_url( $referrer, $to_url, $own_host );
		if ( '' === $from ) {
			return;
		}
		Horamic_Storage::increment_flow( $from, self::normalize_encoding( $to_url ) );
	}
}
