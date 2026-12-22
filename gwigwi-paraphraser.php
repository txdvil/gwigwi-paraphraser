<?php
/**
 * Plugin Name:       GwiGwi Paraphraser
 * Description:       Upload PDF/DOCX atau ambil dari Gmail &amp; YouTube di Classic Editor, parafrase dengan Gemini atau Claude, lalu isi judul, konten, excerpt, tag, dan meta SEO secara otomatis.
 * Version:           1.68.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            GwiGwi
 * License:           GPL-2.0-or-later
 * Text Domain:       gwigwi-paraphraser
 * Update URI:        https://github.com/txdvil/gwigwi-paraphraser
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GWP_VERSION', '1.68.1' );
define( 'GWP_FILE', __FILE__ );
define( 'GWP_DIR', plugin_dir_path( __FILE__ ) );
define( 'GWP_URL', plugin_dir_url( __FILE__ ) );

require_once GWP_DIR . 'includes/class-gwp-settings.php';
require_once GWP_DIR . 'includes/class-gwp-usage.php';
require_once GWP_DIR . 'includes/class-gwp-admin-menu.php';
require_once GWP_DIR . 'includes/class-gwp-gemini.php';
require_once GWP_DIR . 'includes/class-gwp-claude.php';
require_once GWP_DIR . 'includes/class-gwp-ajax.php';
require_once GWP_DIR . 'includes/class-gwp-images.php';
require_once GWP_DIR . 'includes/class-gwp-inbox.php';
require_once GWP_DIR . 'includes/class-gwp-mailer.php';
require_once GWP_DIR . 'includes/class-gwp-captions.php';
require_once GWP_DIR . 'includes/class-gwp-youtube.php';
require_once GWP_DIR . 'includes/class-gwp-url.php';
require_once GWP_DIR . 'includes/class-gwp-rss.php';
require_once GWP_DIR . 'includes/class-gwp-writer.php';
require_once GWP_DIR . 'includes/class-gwp-promo.php';
require_once GWP_DIR . 'includes/class-gwp-anime.php';
require_once GWP_DIR . 'includes/class-gwp-collage.php';
require_once GWP_DIR . 'includes/class-gwp-queue.php';
require_once GWP_DIR . 'includes/class-gwp-updated.php';
require_once GWP_DIR . 'includes/class-gwp-planner.php';
require_once GWP_DIR . 'includes/class-gwp-gsc.php';
require_once GWP_DIR . 'includes/class-gwp-trends.php';
require_once GWP_DIR . 'includes/class-gwp-report.php';
require_once GWP_DIR . 'includes/class-gwp-updater.php';
require_once GWP_DIR . 'includes/class-gwp-metabox.php';
require_once GWP_DIR . 'includes/class-gwp-sync.php';
require_once GWP_DIR . 'includes/class-gwp-search.php';
require_once GWP_DIR . 'includes/class-gwp-ready.php';
require_once GWP_DIR . 'includes/class-gwp-console.php';
require_once GWP_DIR . 'includes/class-gwp-seo.php';

add_action( 'plugins_loaded', function () {
	GWP_Settings::init();
	GWP_Usage::init();
	GWP_Admin_Menu::init();
	GWP_Ajax::init();
	GWP_Images::init();
	GWP_Inbox::init();
	GWP_Mailer::init();
	GWP_YouTube::init();
	GWP_Url::init();
	GWP_Rss::init();
	GWP_Writer::init();
	GWP_Planner::init();
	GWP_Collage::init();
	GWP_Queue::init();
	GWP_Updated::init();
	GWP_Gsc::init();
	GWP_Report::init();
	GWP_Updater::init();
	GWP_Metabox::init();
	GWP_Sync::init();
	GWP_Ready::init();
	GWP_Console::init();
	GWP_Seo::init();
} );

register_activation_hook( __FILE__, function () {
	if ( false === get_option( GWP_Settings::OPTION ) ) {
		add_option( GWP_Settings::OPTION, GWP_Settings::defaults() );
	}
	GWP_Inbox::key(); // buat kunci rahasia Kotak Masuk bila belum ada.
	if ( false === get_option( 'gwp_history' ) ) {
		add_option( 'gwp_history', array(), '', 'no' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'gwp_inbox_cleanup' );
	wp_clear_scheduled_hook( 'gwp_yt_check' );
	wp_clear_scheduled_hook( 'gwp_rss_check' );
	wp_clear_scheduled_hook( 'gwp_report_cron' );
	wp_clear_scheduled_hook( 'gwp_sync_pull' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( GWP_Admin_Menu::settings_url() ) . '">Pengaturan</a>', '<a href="' . esc_url( GWP_Console::url() ) . '">Console (HP)</a>' );
	return $links;
} );
