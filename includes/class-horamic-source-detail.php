<?php
/**
 * The finer source of a view: which search engine, which social network, which referring
 * site and which campaign. `sources` in the page view payload only says "search" or "social".
 *
 * Only the name of the engine or network, the host of a referring site and the value of
 * utm_campaign are stored, never the full referrer URL. Each counted view adds at most one
 * row for its source and one for its campaign to a daily counter per URL.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Source_Detail {

	const SEARCH   = 'search';
	const SOCIAL   = 'social';
	const REFERRAL = 'referral';
	const CAMPAIGN = 'campaign';

	/** @var string[] Every value `kind` can have. */
	const KINDS = array( self::SEARCH, self::SOCIAL, self::REFERRAL, self::CAMPAIGN );

	/** Rows sent per (day, URL) and kind: the busiest ones. The rest follows from sources.<kind> minus their sum. */
	const TOP = array(
		self::SEARCH   => 10,
		self::SOCIAL   => 10,
		self::REFERRAL => 10,
		self::CAMPAIGN => 5,
	);

	/** New referral host and campaign rows stored per day, so spoofed referrers cannot grow the table without limit. */
	const MAX_FREE_ROWS_PER_DAY = 3000;

	// ── Pure helpers (no WordPress calls, unit tested) ──────────────────────

	/** Referral hosts and campaigns are free text; engines and networks are a short fixed list. */
	public static function is_free_text( $kind ) {
		return self::REFERRAL === $kind || self::CAMPAIGN === $kind;
	}

	/**
	 * The detail rows one view adds.
	 *
	 * @param array  $class    Result of Horamic_Source_Classifier::classify().
	 * @param string $campaign Raw utm_campaign value of the request.
	 * @return array[] Pairs of { kind, detail }.
	 */
	public static function entries( array $class, $campaign ) {
		$entries = array();
		$source  = isset( $class['source'] ) ? $class['source'] : '';
		$detail  = isset( $class['detail'] ) ? (string) $class['detail'] : '';

		// AI assistants are already split in `ai`; direct, other and internal have nothing finer to say.
		if ( '' !== $detail && in_array( $source, array( self::SEARCH, self::SOCIAL, self::REFERRAL ), true ) ) {
			$entries[] = array( $source, $detail );
		}

		$campaign = Horamic_Source_Classifier::campaign( $campaign );
		if ( '' !== $campaign && Horamic_Source_Classifier::INTERNAL !== $source ) {
			$entries[] = array( self::CAMPAIGN, $campaign );
		}

		return $entries;
	}

	/**
	 * One entry per (day, URL) with full daily totals, so Horamic can replace instead of add.
	 *
	 * @param array[] $rows Rows from Horamic_Storage::pending_detail().
	 * @return array[] Rows of { url, day, search, social, referral, campaign }, each kind an object of name => views
	 *                 (an object even when empty, so it is sent as `{}` and not as `[]`).
	 */
	public static function build_payload( array $rows ) {
		$grouped = array();

		foreach ( $rows as $row ) {
			if ( ! in_array( $row['kind'], self::KINDS, true ) || (int) $row['views'] < 1 ) {
				continue;
			}
			$id = $row['day'] . '|' . $row['url_hash'];
			if ( ! isset( $grouped[ $id ] ) ) {
				$grouped[ $id ] = array(
					'url'  => $row['url'],
					'day'  => $row['day'],
					'kind' => array_fill_keys( self::KINDS, array() ),
				);
			}
			$grouped[ $id ]['kind'][ $row['kind'] ][ (string) $row['detail'] ] = (int) $row['views'];
		}

		$out = array();
		foreach ( $grouped as $group ) {
			$entry = array(
				'url' => $group['url'],
				'day' => $group['day'],
			);
			foreach ( self::KINDS as $kind ) {
				$entry[ $kind ] = (object) self::top( $group['kind'][ $kind ], self::TOP[ $kind ] );
			}
			$out[] = $entry;
		}
		return $out;
	}

	/** The $limit busiest names; equal counts are ordered by name so a resend gives the same list. */
	private static function top( array $counts, $limit ) {
		$names = array_map( 'strval', array_keys( $counts ) );
		usort(
			$names,
			static function ( $a, $b ) use ( $counts ) {
				if ( $counts[ $a ] !== $counts[ $b ] ) {
					return $counts[ $b ] - $counts[ $a ];
				}
				return strcmp( $a, $b );
			}
		);

		$top = array();
		foreach ( array_slice( $names, 0, $limit ) as $name ) {
			$top[ $name ] = $counts[ $name ];
		}
		return $top;
	}

	// ── Record: called after a view was counted ─────────────────────────────

	/**
	 * Counts the finer source of a view that was just counted.
	 *
	 * @param string $url      Canonical URL of the viewed page.
	 * @param array  $class    Result of Horamic_Source_Classifier::classify().
	 * @param string $campaign Raw utm_campaign value of the request.
	 */
	public static function record( $url, array $class, $campaign ) {
		if ( ! Horamic_Settings::is_source_detail_enabled() ) {
			return;
		}
		foreach ( self::entries( $class, $campaign ) as $entry ) {
			Horamic_Storage::increment_detail( $url, $entry[0], $entry[1] );
		}
	}
}
