<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu utama plugin di sidebar admin (bukan di bawah Settings):
 *   <Nama media> Paraphraser
 *     ├ Kotak Masuk
 *     ├ Tulis dari Rilis   → post-new.php
 *     ├ Ide Artikel        → listicle, tips, panduan evergreen (riset web)
 *     ├ Peluang SEO        → data Google Search Console
 *     ├ Laporan SEO        → hasil mingguan/bulanan + email bulanan
 *     ├ YouTube            → pengaturan, tab YouTube
 *     ├ RSS                → pengaturan, tab RSS
 *     ├ Kontak Email
 *     └ Pengaturan
 */
class GWP_Admin_Menu {

	const CAP    = 'manage_options';
	const TOP    = 'gwp-inbox';
	const LEGACY = array( 'gwigwi-paraphraser', 'gwigwi-contacts' );

	/** Hook halaman milik plugin (untuk memuat aset). */
	public static $hooks = array();

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'legacy_redirect' ), 1 ); // sebelum WordPress memeriksa izin halaman
	}

	/** URL halaman pengaturan (opsional langsung ke tab tertentu). */
	public static function settings_url( $tab = '' ) {
		return admin_url( 'admin.php?page=gwigwi-paraphraser' . ( $tab ? '&tab=' . rawurlencode( $tab ) : '' ) );
	}

	public static function inbox_url() {
		return admin_url( 'admin.php?page=' . self::TOP );
	}

	public static function contacts_url() {
		return admin_url( 'admin.php?page=gwigwi-contacts' );
	}

	public static function register() {
		$n     = class_exists( 'GWP_Inbox' ) ? (int) GWP_Inbox::count_new() : 0;
		$badge = $n ? ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . number_format_i18n( $n ) . '</span></span>' : '';
		$title = GWP_Settings::menu_title();

		self::$hooks['inbox'] = add_menu_page( $title, $title . $badge, self::CAP, self::TOP, array( __CLASS__, 'render_inbox' ), 'dashicons-edit-page', '25.7' );
		add_submenu_page( self::TOP, 'Kotak Masuk', 'Kotak Masuk' . $badge, self::CAP, self::TOP, array( __CLASS__, 'render_inbox' ) );
		add_submenu_page( self::TOP, 'Tulis dari Rilis', 'Tulis dari Rilis', self::CAP, 'post-new.php' );
		self::$hooks['ideas'] = add_submenu_page( self::TOP, 'Ide Artikel', 'Ide Artikel' . ( class_exists( 'GWP_Ready' ) ? GWP_Ready::badge() : '' ), self::CAP, 'gwp-ideas', array( 'GWP_Writer', 'render' ) );
		self::$hooks['planner'] = add_submenu_page( self::TOP, 'Content Planner', 'Content Planner', self::CAP, 'gwp-planner', array( 'GWP_Planner', 'render' ) );
		self::$hooks['seo']   = add_submenu_page( self::TOP, 'Peluang SEO', 'Peluang SEO', self::CAP, 'gwp-seo', array( 'GWP_Gsc', 'render' ) );
		self::$hooks['report'] = add_submenu_page( self::TOP, 'Laporan SEO', 'Laporan SEO', self::CAP, 'gwp-report', array( 'GWP_Report', 'render' ) );
		self::$hooks['youtube']  = add_submenu_page( self::TOP, 'YouTube', 'YouTube', self::CAP, 'gwp-youtube', function () {
			GWP_Settings::render( 'youtube' );
		} );
		self::$hooks['rss']      = add_submenu_page( self::TOP, 'RSS', 'RSS', self::CAP, 'gwp-rss', function () {
			GWP_Settings::render( 'rss' );
		} );
		self::$hooks['contacts'] = add_submenu_page( self::TOP, 'Kontak Email', 'Kontak Email', self::CAP, 'gwigwi-contacts', array( 'GWP_Mailer', 'render_page' ) );
		self::$hooks['settings'] = add_submenu_page( self::TOP, 'Pengaturan', 'Pengaturan', self::CAP, 'gwigwi-paraphraser', function () {
			GWP_Settings::render();
		} );
		add_action( 'admin_footer-' . self::$hooks['inbox'], array( 'GWP_Inbox', 'dashboard_assets' ) );
	}

	/** Halaman pengaturan (termasuk YouTube/RSS) yang memerlukan settings.js. */
	public static function is_settings_hook( $hook ) {
		foreach ( array( 'settings', 'youtube', 'rss' ) as $k ) {
			if ( ! empty( self::$hooks[ $k ] ) && $hook === self::$hooks[ $k ] ) {
				return true;
			}
		}
		return false;
	}

	/** Link lama (Settings → …) diarahkan ke menu baru. */
	public static function legacy_redirect() {
		global $pagenow;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore
		if ( 'options-general.php' === $pagenow && in_array( $page, self::LEGACY, true ) ) {
			$args = $_GET; // phpcs:ignore
			wp_safe_redirect( add_query_arg( array_map( 'sanitize_text_field', wp_unslash( $args ) ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/** Halaman Kotak Masuk: versi penuh widget Dashboard (hingga 100 rilis). */
	public static function render_inbox() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		?>
		<div class="wrap gwp-inbox-page">
			<h1 class="wp-heading-inline">Kotak Masuk</h1>
			<a href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>" class="page-title-action">Tulis dari Rilis</a>
			<a href="<?php echo esc_url( self::settings_url( 'gmail' ) ); ?>" class="page-title-action">Gmail</a>
			<a href="<?php echo esc_url( self::settings_url( 'rss' ) ); ?>" class="page-title-action">RSS</a>
			<a href="<?php echo esc_url( self::settings_url( 'youtube' ) ); ?>" class="page-title-action">YouTube</a>
			<hr class="wp-header-end">
			<p class="description">Rilis dari Gmail dan RSS yang belum diproses (<?php echo (int) GWP_Inbox::days(); ?> hari terakhir), plus draft dari video YouTube. Klik <strong>Proses rilis</strong> untuk membuka editor.</p>
			<div id="gwp_inbox_widget" class="postbox" style="max-width:980px;margin-top:12px">
				<div class="inside" style="margin:0;padding:0">
					<?php GWP_Inbox::dashboard_widget( GWP_Inbox::MAX_LIST ); ?>
				</div>
			</div>
		</div>
		<?php
	}
}
