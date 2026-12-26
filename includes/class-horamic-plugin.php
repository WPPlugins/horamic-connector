<?php
/**
 * Bootstrap: wires the components together.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Plugin {

	public static function boot() {
		Horamic_Storage::maybe_upgrade();
		// Cached pages keep the scripts of the old version, so they are rebuilt once. On init, because
		// the cache plugin may load after this one.
		if ( Horamic_Beacon::needs_cache_purge( get_option( Horamic_Beacon::SCRIPT_VERSION_OPTION, '' ) ) ) {
			add_action( 'init', array( __CLASS__, 'refresh_page_cache' ), 99 );
		}
		Horamic_Settings::init();
		Horamic_Tracker::init();
		Horamic_Beacon::init();
		Horamic_Engagement::init();
		Horamic_Ai_Bots::init();
		Horamic_Sync::init();
		// Network activation only schedules the main site, and a lost schedule never comes back by itself.
		Horamic_Sync::schedule();
		Horamic_Site_Health::init();
	}

	public static function refresh_page_cache() {
		Horamic_Beacon::purge_page_cache();
		update_option( Horamic_Beacon::SCRIPT_VERSION_OPTION, Horamic_Beacon::SCRIPT_VERSION, false );
	}

	public static function activate() {
		Horamic_Storage::install();
		// A fresh install has no cached pages with an old script.
		update_option( Horamic_Beacon::SCRIPT_VERSION_OPTION, Horamic_Beacon::SCRIPT_VERSION, false );
		add_option( Horamic_Settings::OPTION, Horamic_Settings::defaults(), '', false );
		Horamic_Sync::schedule();
	}

	public static function deactivate() {
		Horamic_Sync::unschedule();
	}
}
