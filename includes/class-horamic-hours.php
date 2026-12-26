<?php
/**
 * When during the day views happen: counters per hour of the day for the whole site, split by traffic source.
 *
 * Only the UTC hour (0-23) of a counted view is kept, never a time per visit, and not per URL, so there
 * is no way to tell which visit happened when. At most 24 hours x 7 sources rows exist per day.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Hours {

	// ── Pure helpers (no WordPress calls, unit tested) ──────────────────────

	/**
	 * The UTC day and hour a point in time falls in. gmdate() ignores the PHP and WordPress time zone.
	 *
	 * @param int $timestamp Unix time.
	 * @return array{0:string,1:int} Day as Y-m-d and hour 0-23.
	 */
	public static function bucket( $timestamp ) {
		return array( gmdate( 'Y-m-d', (int) $timestamp ), (int) gmdate( 'G', (int) $timestamp ) );
	}

	/**
	 * One entry per (day, hour) with full totals, so Horamic can replace instead of add.
	 *
	 * @param array[] $rows Rows from Horamic_Storage::pending_hours().
	 * @return array[] Rows of { day, hour, sources }, ordered by day and hour.
	 */
	public static function build_payload( array $rows ) {
		$grouped = array();

		foreach ( $rows as $row ) {
			$hour = (int) $row['hour'];
			$id   = $row['day'] . '|' . $hour;
			if ( $hour < 0 || $hour > 23 || (int) $row['views'] < 1 ) {
				continue;
			}
			if ( ! isset( $grouped[ $id ] ) ) {
				$grouped[ $id ] = array(
					'day'     => $row['day'],
					'hour'    => $hour,
					'sources' => array_fill_keys( Horamic_Source_Classifier::SOURCES, 0 ),
				);
			}
			$source = in_array( $row['source'], Horamic_Source_Classifier::SOURCES, true ) ? $row['source'] : Horamic_Source_Classifier::OTHER;

			$grouped[ $id ]['sources'][ $source ] += (int) $row['views'];
		}

		$out = array_values( $grouped );
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a['day'], $b['day'] ) ?: $a['hour'] - $b['hour'];
			}
		);
		return $out;
	}

	// ── Record: called after a view was counted ─────────────────────────────

	/**
	 * Counts the view that was just counted in the hour it happened.
	 *
	 * @param string $source One of Horamic_Source_Classifier::SOURCES.
	 */
	public static function record( $source ) {
		list( $day, $hour ) = self::bucket( time() );
		Horamic_Storage::increment_hour( $day, $hour, $source );
	}
}
