<?php
/**
 * Detects the environment (SEO and cache plugins) and reports caching in Site Health.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Site_Health {

	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'register_tests' ) );
	}

	/** @return string|null Slug of the active SEO plugin. */
	public static function detect_seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		return null;
	}

	/** @return string|null Name of the detected page cache. */
	public static function detect_cache() {
		if ( defined( 'KINSTAMU_VERSION' ) ) {
			return 'kinsta';
		}
		if ( defined( 'WP_ROCKET_VERSION' ) ) {
			return 'wp-rocket';
		}
		if ( defined( 'LSCWP_V' ) ) {
			return 'litespeed';
		}
		if ( defined( 'W3TC' ) ) {
			return 'w3-total-cache';
		}
		if ( defined( 'WPCACHEHOME' ) ) {
			return 'wp-super-cache';
		}
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			return 'unknown';
		}
		return null;
	}

	public static function register_tests( $tests ) {
		$tests['direct']['horamic_page_cache'] = array(
			'label' => __( 'Horamic page view counting and page caching', 'horamic-connector' ),
			'test'  => array( __CLASS__, 'test_page_cache' ),
		);
		return $tests;
	}

	public static function test_page_cache() {
		$cache  = self::detect_cache();
		$result = array(
			'label'       => __( 'Page views can be counted reliably', 'horamic-connector' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Horamic', 'horamic-connector' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'No page cache was detected, so every visit reaches WordPress and is counted. If your host or a CDN caches whole pages, set the counting method to "Browser" in the Horamic settings.', 'horamic-connector' ) . '</p>',
			'actions'     => '',
			'test'        => 'horamic_page_cache',
		);

		if ( ! Horamic_Settings::is_tracking_enabled() ) {
			return $result;
		}

		if ( 'beacon' === Horamic_Settings::tracking_method() ) {
			$result['label']       = __( 'Page views are counted in the browser', 'horamic-connector' );
			$result['description'] = '<p>' . esc_html__( 'A small script on each page reports the view, so pages served from a page cache are counted too.', 'horamic-connector' ) . '</p>';

			$rejected = Horamic_Beacon::rejected();
			// Only a recent rejection means the problem is still there.
			if ( $rejected['count'] > 0 && $rejected['at'] > time() - WEEK_IN_SECONDS ) {
				$result['label']       = __( 'Some browser counts were rejected', 'horamic-connector' );
				$result['status']      = 'recommended';
				$result['description'] = '<p>' . esc_html(
					sprintf(
						/* translators: %s: time since the last rejection, e.g. "2 hours" */
						__( 'Browser counts were rejected because their security token did not match, the last time %s ago. This usually means a page cache still serves old pages, for example after an update of this plugin. Clear the page cache. Single rejections can also come from automated requests and can be ignored.', 'horamic-connector' ),
						human_time_diff( $rejected['at'] )
					)
				) . '</p>';
			}
		} elseif ( null !== $cache ) {
			$result['label']       = __( 'Page caching may lower the Horamic view counts', 'horamic-connector' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'A page cache was detected, but views are counted on the server. Pages served from the cache never reach WordPress, so their views are not counted and numbers in Horamic can be lower than your real traffic. Set the counting method to "Automatic" or "Browser" in the Horamic settings.', 'horamic-connector' ) . '</p>';
		}

		return $result;
	}
}
