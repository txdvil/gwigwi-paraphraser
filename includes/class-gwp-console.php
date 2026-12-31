<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GwiGwi Console: aplikasi HP (PWA) di https://situs/gwp-console/.
 *
 * Kotak Masuk → parafrase → review → terbit, tanpa dashboard WordPress. Semua proses berjalan di server
 * (sumber dibaca, artikel ditulis, gambar dipasang, draft disimpan), jadi aplikasi boleh ditutup di tengah jalan.
 * Login memakai sesi WordPress biasa; data lewat admin-ajax dengan nonce yang sama seperti editor.
 */
class GWP_Console {

	const CAP       = 'manage_options';
	const JOBS_META = 'gwp_console_jobs';
	const SITE_META = 'gwp_console_sites';
	const MAX_IMG   = 4;
	const MAX_RSS_IMG = 12;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', function ( $v ) {
			$v[] = 'gwp_console';
			return $v;
		} );
		add_action( 'template_redirect', array( __CLASS__, 'route' ), 0 );
		foreach ( array( 'summary', 'inbox', 'dismiss', 'process', 'post', 'save', 'posts', 'sites', 'plan', 'slot' ) as $a ) {
			add_action( 'wp_ajax_gwp_c_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
	}

	/* ---------- Alamat ---------- */

	public static function url( $file = '' ) {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( '/gwp-console/' . $file );
		}
		$map = array( '' => 'app', 'sw.js' => 'sw', 'manifest.webmanifest' => 'manifest' );
		return add_query_arg( 'gwp_console', $map[ $file ] ?? 'app', home_url( '/' ) );
	}

	public static function rewrite() {
		add_rewrite_rule( '^gwp-console/?$', 'index.php?gwp_console=app', 'top' );
		add_rewrite_rule( '^gwp-console/sw\.js$', 'index.php?gwp_console=sw', 'top' );
		add_rewrite_rule( '^gwp-console/manifest\.webmanifest$', 'index.php?gwp_console=manifest', 'top' );
		if ( get_option( 'gwp_console_rw' ) !== GWP_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'gwp_console_rw', GWP_VERSION, true );
		}
	}

	public static function admin_bar( $bar ) {
		if ( current_user_can( self::CAP ) ) {
			$bar->add_node( array(
				'id'     => 'gwp-console',
				'parent' => 'site-name',
				'title'  => 'GwiGwi Console (HP)',
				'href'   => self::url(),
			) );
		}
	}

	public static function route() {
		$v = (string) get_query_var( 'gwp_console' );
		if ( '' === $v ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // plugin cache halaman jangan menyimpan halaman ini
		}
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'gwp console' ); // LiteSpeed Cache
		if ( 'sw' === $v ) {
			header( 'Content-Type: application/javascript; charset=utf-8' );
			header( 'Service-Worker-Allowed: ' . wp_parse_url( self::url(), PHP_URL_PATH ) );
			echo str_replace( '__VER__', esc_js( GWP_VERSION ), (string) file_get_contents( GWP_DIR . 'assets/console/sw.js' ) ); // phpcs:ignore
			exit;
		}
		if ( 'manifest' === $v ) {
			header( 'Content-Type: application/manifest+json; charset=utf-8' );
			echo wp_json_encode( self::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore
			exit;
		}
		if ( ! is_user_logged_in() ) {
			// Bawa parameter (daftar situs, link yang dibagikan) melewati halaman login.
			$args = array();
			foreach ( array( 'gwpc_sites', 'title', 'text', 'url' ) as $k ) {
				if ( isset( $_GET[ $k ] ) && '' !== $_GET[ $k ] ) { // phpcs:ignore
					$args[ $k ] = rawurlencode( sanitize_textarea_field( wp_unslash( $_GET[ $k ] ) ) ); // phpcs:ignore
				}
			}
			wp_safe_redirect( wp_login_url( add_query_arg( $args, self::url() ) ) );
			exit;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'GwiGwi Console hanya untuk administrator.', 403 );
		}
		self::render();
		exit;
	}

	private static function host() {
		return preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	private static function manifest() {
		$path = wp_parse_url( self::url(), PHP_URL_PATH );
		return array(
			'name'             => 'Console ' . self::host(),
			'short_name'       => ucfirst( strtok( self::host(), '.' ) ),
			'id'               => $path,
			'start_url'        => $path,
			'scope'            => $path,
			'display'          => 'standalone',
			'background_color' => '#F6F7F9',
			'theme_color'      => '#E11D48',
			'icons'            => self::icons(),
			// Muncul di menu "Bagikan" Android: link dari Chrome, Gmail, YouTube langsung masuk ke Console.
			'share_target'     => array(
				'action' => $path,
				'method' => 'GET',
				'params' => array( 'title' => 'title', 'text' => 'text', 'url' => 'url' ),
			),
		);
	}

	/** Ikon aplikasi = Site Icon (favicon) situs ini; ikon bawaan Console bila belum diatur. */
	private static function icons() {
		$i192 = get_site_icon_url( 192 );
		$i512 = get_site_icon_url( 512 );
		if ( $i192 || $i512 ) {
			$out = array();
			foreach ( array( '192' => $i192 ? $i192 : $i512, '512' => $i512 ? $i512 : $i192 ) as $size => $src ) {
				$type  = wp_check_filetype( (string) wp_parse_url( $src, PHP_URL_PATH ) );
				$out[] = array( 'src' => $src, 'sizes' => $size . 'x' . $size, 'type' => $type['type'] ? $type['type'] : 'image/png', 'purpose' => 'any' );
			}
			return $out;
		}
		return array(
			array( 'src' => GWP_URL . 'assets/console/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable' ),
			array( 'src' => GWP_URL . 'assets/console/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable' ),
		);
	}

	private static function logo( $size = 192 ) {
		$u = get_site_icon_url( $size );
		return $u ? $u : GWP_URL . 'assets/console/icon-192.png';
	}

	private static function render() {
		$o     = GWP_Settings::get();
		$share = array();
		foreach ( array( 'title', 'text', 'url' ) as $k ) {
			$share[ $k ] = isset( $_GET[ $k ] ) ? sanitize_textarea_field( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore
		}
		$user = wp_get_current_user();
		$cfg  = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'gwp_nonce' ),
			'host'    => self::host(),
			'logo'    => (string) get_site_icon_url( 64 ),
			'name'    => get_bloginfo( 'name' ),
			'user'    => $user->first_name ? $user->first_name : $user->display_name,
			'admin'   => admin_url(),
			'sw'      => self::url( 'sw.js' ),
			'scope'   => wp_parse_url( self::url(), PHP_URL_PATH ),
			'home'    => self::url(),
			'sites'   => self::sites(),
			// Daftar situs yang dibawa dari Console situs lain (?gwpc_sites=a.com,b.com).
			'incoming' => isset( $_GET['gwpc_sites'] ) ? array_slice( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_GET['gwpc_sites'] ) ) ) ) ), 0, 10 ) : array(), // phpcs:ignore
			'share'   => $share,
			'tone'    => $o['tone'],
			'length'  => $o['length'],
			'opinion' => ! empty( $o['opinion_ai'] ),
			'version' => GWP_VERSION,
			// Ide Artikel & Content Planner memakai endpoint AJAX-nya sendiri (nonce masing-masing).
			'nonceW'  => wp_create_nonce( 'gwp_writer' ),
			'nonceP'  => wp_create_nonce( 'gwp_planner' ),
			'formats' => GWP_Writer::formats(),
			'types'   => GWP_Planner::types(),
			'cats'    => (object) GWP_YouTube::categories(),
			'gsc'     => GWP_Gsc::connected(),
			'anime'   => class_exists( 'GWP_Anime' ) && GWP_Anime::available(),
			'geos'    => (object) GWP_Trends::geo_options(),
			'geo'     => implode( ',', GWP_Settings::trends_geos() ),
			'niche'   => GWP_Settings::niche(),
		);
		$v = GWP_VERSION;
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#F6F7F9">
<script>(function(){var t='auto';try{t=localStorage.getItem('gwpc_theme')||'auto';}catch(e){}document.documentElement.setAttribute('data-theme',t);if(t==='dark'||(t==='auto'&&window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)){document.querySelector('meta[name=theme-color]').setAttribute('content','#0F1115');}})();</script>
<meta name="robots" content="noindex, nofollow">
<meta name="apple-mobile-web-app-capable" content="yes">
<title>Console · <?php echo esc_html( self::host() ); ?></title>
<link rel="manifest" href="<?php echo esc_url( self::url( 'manifest.webmanifest' ) ); ?>">
<link rel="icon" href="<?php echo esc_url( self::logo( 32 ) ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( self::logo( 180 ) ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( GWP_URL . 'assets/console/console.css?ver=' . $v ); ?>">
</head>
<body>
<div id="app"><div class="boot">Memuat…</div></div>
<script>window.GWPC = <?php echo wp_json_encode( $cfg ); ?>;</script>
<script src="<?php echo esc_url( GWP_URL . 'assets/console/console.js?ver=' . $v ); ?>"></script>
</body>
</html>
		<?php
	}

	/* ---------- AJAX ---------- */

	private static function guard() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
	}

	private static function sites() {
		$s = get_user_meta( get_current_user_id(), self::SITE_META, true );
		return is_array( $s ) ? array_values( $s ) : array();
	}

	public static function ajax_summary() {
		self::guard();
		$posts = wp_count_posts( 'post' );
		$upd   = get_site_transient( 'update_plugins' );
		$cm    = wp_count_comments();
		wp_send_json_success( array(
			'inbox'     => GWP_Inbox::count_new() + count( self::yt_rows( array( 'pending' ) ) ),
			'drafts'    => (int) ( $posts->draft ?? 0 ),
			'scheduled' => (int) ( $posts->future ?? 0 ),
			'comments'  => (int) ( $cm->moderated ?? 0 ),
			'updates'   => ( is_object( $upd ) && ! empty( $upd->response ) ) ? count( $upd->response ) : 0,
			'jobs'      => self::jobs(),
			// Draft siap yang benar-benar belum terbit: tanpa yang rilisnya sudah terbit sebagai artikel lain (duplikat).
			'ready'     => class_exists( 'GWP_Ready' ) ? array_slice( array_values( array_filter( GWP_Ready::rows(), function ( $r ) {
				return empty( $r['dup'] );
			} ) ), 0, 6 ) : array(),
		) );
	}

	/** Video YouTube milik sendiri dengan status tertentu (dari pemantau channel). */
	private static function yt_rows( $states ) {
		if ( ! class_exists( 'GWP_YouTube' ) || ! GWP_YouTube::enabled() ) {
			return array();
		}
		return array_values( array_filter( GWP_YouTube::all(), function ( $r ) use ( $states ) {
			return in_array( $r['state'] ?? '', $states, true );
		} ) );
	}

	public static function ajax_inbox() {
		self::guard();
		$out = array();
		foreach ( self::yt_rows( array( 'pending' ) ) as $r ) {
			$out[] = array(
				'id'    => 'yt:' . $r['id'],
				'kind'  => 'youtube',
				'title' => html_entity_decode( (string) ( $r['title'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
				'from'  => ! empty( $r['short'] ) ? 'YouTube Shorts' : 'YouTube',
				'date'  => ! empty( $r['published'] ) ? wp_date( 'd M H:i', (int) $r['published'] ) : '',
				'meta'  => '',
			);
		}
		foreach ( GWP_Inbox::console_items( 60 ) as $it ) {
			$docs = count( array_filter( $it['files'], function ( $f ) {
				return in_array( $f['ext'], array( 'pdf', 'docx' ), true );
			} ) );
			$meta = array();
			if ( $docs ) {
				$meta[] = $docs . ' dokumen';
			}
			if ( $it['videos'] ) {
				$meta[] = count( $it['videos'] ) . ' video';
			}
			if ( $it['links'] ) {
				$meta[] = count( $it['links'] ) . ' link cloud';
			}
			if ( ! empty( $it['published'] ) ) {
				$meta[] = 'mirip artikel yang sudah tayang';
			}
			$out[] = array(
				'id'    => (string) $it['id'],
				'kind'  => $it['kind'],
				'title' => html_entity_decode( (string) $it['subject'], ENT_QUOTES, 'UTF-8' ),
				// Judul asli (Jepang/Korea/Mandarin) bila sudah diterjemahkan; cjk = belum diterjemahkan.
				'orig'  => html_entity_decode( (string) $it['subject_orig'], ENT_QUOTES, 'UTF-8' ),
				'cjk'   => 'rss' === $it['kind'] && '' === (string) $it['subject_orig'] && class_exists( 'GWP_Rss' ) && GWP_Rss::is_cjk( $it['subject'] ),
				'from'  => 'rss' === $it['kind'] ? $it['from'] : preg_replace( '/\s*<[^>]+>$/', '', GWP_Inbox::clean_address( $it['from'] ) ),
				'date'  => $it['date'],
				'meta'  => implode( ' · ', $meta ),
			);
		}
		$tr = null;
		if ( class_exists( 'GWP_Rss' ) ) {
			$st = get_option( 'gwp_rss_tr_status', array() );
			$tr = array(
				'left'   => count( GWP_Rss::untranslated() ),
				'failed' => count( GWP_Rss::untranslated( true ) ),
				'mode'   => GWP_Rss::tr_mode(),
				'error'  => (string) ( $st['error'] ?? '' ),
			);
			GWP_Rss::maybe_translate_later(); // mode "auto": jadwalkan di latar seperti Kotak Masuk desktop
		}
		wp_send_json_success( array( 'items' => $out, 'tr' => $tr ) );
	}

	public static function ajax_dismiss() {
		self::guard();
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore
		if ( 0 === strpos( $id, 'yt:' ) ) {
			$vid = substr( $id, 3 );
			if ( preg_match( '/^[A-Za-z0-9_-]{11}$/', $vid ) && GWP_YouTube::get( $vid ) ) {
				GWP_YouTube::put( $vid, array( 'state' => 'ignored', 'error' => '', 'tries' => 0 ) );
			}
		} elseif ( (int) $id ) {
			GWP_Inbox::mark( (int) $id, 'dismissed' );
		}
		wp_send_json_success();
	}

	public static function ajax_sites() {
		self::guard();
		$raw  = isset( $_POST['sites'] ) ? (array) json_decode( wp_unslash( $_POST['sites'] ), true ) : array(); // phpcs:ignore
		$out  = array();
		$self = self::host();
		foreach ( array_slice( $raw, 0, 10 ) as $u ) {
			$u    = trim( (string) $u );
			$u    = preg_match( '~^https?://~i', $u ) ? $u : 'https://' . $u;
			$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( $u, PHP_URL_HOST ) );
			if ( $host && $host !== $self && false !== strpos( $host, '.' ) ) {
				$out[ $host ] = array( 'host' => $host, 'url' => 'https://' . $host . '/gwp-console/' );
			}
		}
		update_user_meta( get_current_user_id(), self::SITE_META, array_values( $out ) );
		wp_send_json_success( array_values( $out ) );
	}

	/** Rencana Content Planner yang aktif (sama seperti di halaman admin). */
	public static function ajax_plan() {
		self::guard();
		wp_send_json_success( GWP_Planner::view() );
	}

	/* ---------- Proses (job latar belakang) ---------- */

	public static function ajax_process() {
		self::guard();
		$src = isset( $_POST['src'] ) ? sanitize_key( $_POST['src'] ) : ''; // phpcs:ignore
		$id  = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore

		// Video YouTube sendiri: pakai antrian YouTube yang sudah ada (Gemini menonton videonya).
		if ( 'inbox' === $src && 0 === strpos( $id, 'yt:' ) ) {
			$r = GWP_YouTube::queue( substr( $id, 3 ) );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			GWP_YouTube::refill();
			wp_send_json_success( array( 'youtube' => true ) );
		}
		if ( ! in_array( $src, array( 'inbox', 'url', 'text' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Sumber tidak dikenal.' ) );
		}
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi di Pengaturan plugin.' ) );
		}
		$args = array(
			'src'          => $src,
			'id'           => (int) $id,
			'url'          => isset( $_POST['url'] ) ? GWP_Url::clean_url( wp_unslash( $_POST['url'] ) ) : '', // phpcs:ignore
			'text'         => isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '', // phpcs:ignore
			'title'        => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '', // phpcs:ignore
			'tone'         => in_array( $_POST['tone'] ?? '', array( 'santai', 'formal', 'netral' ), true ) ? $_POST['tone'] : '', // phpcs:ignore
			'length'       => in_array( $_POST['length'] ?? '', array( 'pendek', 'sedang', 'panjang' ), true ) ? $_POST['length'] : '', // phpcs:ignore
			'ai_opinion'   => ! empty( $_POST['ai_opinion'] ), // phpcs:ignore
			'instructions' => isset( $_POST['instructions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['instructions'] ) ) : '', // phpcs:ignore
		);
		if ( 'inbox' === $src && ! GWP_Inbox::console_detail( $args['id'] ) ) {
			wp_send_json_error( array( 'message' => 'Rilis tidak ditemukan.' ) );
		}
		if ( 'url' === $src && ! $args['url'] ) {
			wp_send_json_error( array( 'message' => 'URL tidak valid.' ) );
		}
		if ( 'text' === $src && mb_strlen( $args['text'] ) < 200 ) {
			wp_send_json_error( array( 'message' => 'Teks terlalu pendek untuk dijadikan artikel.' ) );
		}

		$label = $args['title'];
		if ( 'inbox' === $src ) {
			$d     = GWP_Inbox::console_detail( $args['id'] );
			$label = html_entity_decode( (string) $d['subject'], ENT_QUOTES, 'UTF-8' );
			GWP_Inbox::mark_opened( $args['id'] ); // hilang dari Kotak Masuk, seperti tombol Proses di editor
		}
		if ( '' === $label ) {
			$label = 'url' === $src ? $args['url'] : mb_strimwidth( $args['text'], 0, 80, '…' );
		}

		$uid = get_current_user_id();
		$job = strtolower( wp_generate_password( 20, false, false ) );
		GWP_Ajax::job_set( $job, array( 'status' => 'running', 'user' => $uid, 'started' => time(), 'step' => 'Menyiapkan sumber…' ) );
		$jobs         = self::job_list();
		$jobs[ $job ] = array( 'label' => $label, 'started' => time() );
		update_user_meta( $uid, self::JOBS_META, array_slice( $jobs, -10, null, true ) );

		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );

		// --- Aplikasi sudah menerima jawaban; proses lanjut di server. ---
		@set_time_limit( 900 ); // phpcs:ignore
		$finished = false;
		register_shutdown_function( function () use ( &$finished, $job, $uid ) {
			if ( $finished ) {
				return;
			}
			$e   = error_get_last();
			$msg = 'Proses di server terhenti sebelum selesai' . ( $e && in_array( $e['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ? ' (' . mb_strimwidth( $e['message'], 0, 200, '…' ) . ')' : ' (kemungkinan batas waktu PHP/server)' ) . '. Coba ulangi.';
			GWP_Ajax::job_set( $job, array( 'status' => 'error', 'message' => $msg, 'user' => $uid ) );
		} );
		try {
			$result = self::run( $args, $job );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() );
		}
		if ( is_wp_error( $result ) && 'inbox' === $args['src'] ) {
			delete_post_meta( $args['id'], '_gwp_opened' ); // gagal: kembalikan ke Inbox supaya bisa diulang
		}
		$state = is_wp_error( $result )
			? array( 'status' => 'error', 'message' => $result->get_error_message() )
			: array( 'status' => 'done', 'data' => $result );
		$state['user'] = $uid;
		GWP_Ajax::job_set( $job, $state );
		$finished = true;
		exit;
	}

	private static function step( $job, $msg ) {
		$st = GWP_Ajax::job_get( $job );
		if ( is_array( $st ) && 'running' === $st['status'] ) {
			$st['step'] = $msg;
			GWP_Ajax::job_set( $job, $st );
		}
	}

	private static function job_list() {
		$j = get_user_meta( get_current_user_id(), self::JOBS_META, true );
		return is_array( $j ) ? $j : array();
	}

	/** Status post langsung dari database (cache objek bisa basi). */
	private static function fresh_status( $pid ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $pid ) ); // phpcs:ignore
	}

	/** Proses yang sedang/baru berjalan (Console + antrian YouTube). */
	private static function jobs() {
		$out  = array();
		$keep = array();
		foreach ( self::job_list() as $job => $j ) {
			$st = GWP_Ajax::job_get( $job );
			if ( ! is_array( $st ) ) {
				continue; // kedaluwarsa (1 jam)
			}
			$keep[ $job ] = $j;
			$row          = array( 'job' => $job, 'label' => $j['label'], 'status' => $st['status'] );
			if ( 'running' === $st['status'] ) {
				$row['elapsed'] = time() - (int) $st['started'];
				$row['step']    = (string) ( $st['step'] ?? '' );
				if ( $row['elapsed'] > 16 * MINUTE_IN_SECONDS ) {
					$row['status']  = 'error';
					$row['message'] = 'Proses berhenti tanpa hasil (lebih dari 15 menit).';
				}
			} elseif ( 'error' === $st['status'] ) {
				$row['message'] = $st['message'];
			} else {
				$row['post_id'] = (int) ( $st['data']['post_id'] ?? 0 );
				// Draft dari proses ini sudah terbit/terjadwal/dibuang: tidak perlu tampil lagi di "Running".
				$pst = $row['post_id'] ? self::fresh_status( $row['post_id'] ) : '';
				if ( in_array( $pst, array( 'publish', 'future', 'trash', '' ), true ) ) {
					unset( $keep[ $job ] );
					continue;
				}
			}
			$out[] = $row;
		}
		update_user_meta( get_current_user_id(), self::JOBS_META, $keep );
		foreach ( self::yt_rows( array( 'queued', 'step1', 'step2' ) ) as $r ) {
			$out[] = array(
				'job'    => 'yt:' . $r['id'],
				'label'  => 'YouTube: ' . html_entity_decode( (string) ( $r['title'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
				'status' => 'running',
				'step'   => (string) ( $r['progress'] ?? '' ),
			);
		}
		return array_reverse( $out );
	}

	/**
	 * Kumpulkan sumber → (ringkas bila panjang) → tulis artikel → simpan draft → pasang gambar.
	 *
	 * @return array|WP_Error {post_id, title, warn[]}
	 */
	private static function run( $a, $job ) {
		$o        = GWP_Settings::get();
		$sources  = array(); // [label, text]
		$b64      = '';
		$videos   = array();
		$img_urls = array();
		$img_path = array();
		$src_urls = array();
		$warn     = array();
		$label    = '';
		$kind     = 'file';
		$inbox_id = 0;
		$hint     = $a['title'];
		$rss      = false;
		$rss_imgs = array(); // url => konteks di halaman sumber

		if ( 'inbox' === $a['src'] ) {
			$inbox_id = $a['id'];
			self::step( $job, 'Mengunduh lampiran & link cloud…' );
			GWP_Inbox::fetch_links( $inbox_id );
			$it   = GWP_Inbox::console_detail( $inbox_id );
			$hint = (string) $it['subject'];
			if ( 'rss' === $it['kind'] ) {
				$rss   = true;
				$kind  = 'web';
				$label = (string) $it['from'];
				if ( $it['url'] ) {
					$src_urls[] = $it['url'];
					self::step( $job, 'Membaca halaman ' . $it['from'] . '…' );
					$page = GWP_Url::fetch_full( $it['url'] );
					if ( is_array( $page ) && ! empty( $page['images'] ) ) {
						foreach ( array_values( (array) $page['images'] ) as $ii => $u ) {
							$rss_imgs[ $u ] = (string) ( $page['img_ctx'][ $ii ] ?? '' );
						}
					}
					$ok   = self::add_page( $page, $it['from'], $sources, $b64, $videos, $img_urls, $warn );
					if ( ( ! $ok || ! empty( $page['thin'] ) ) && '' !== trim( (string) $it['body'] ) ) {
						$sources[] = array( 'RINGKASAN FEED (' . $it['from'] . ')', 'Judul: ' . $it['subject'] . "\nURL: " . $it['url'] . "\n\n" . $it['body'] );
					}
				}
			} else {
				$kind  = 'email';
				$label = 'Press release';
				if ( '' !== trim( (string) $it['body'] ) ) {
					$sources[] = array( 'ISI EMAIL (subjek: ' . $it['subject'] . ')', (string) $it['body'] );
				}
			}
			foreach ( $it['files'] as $f ) {
				$file = GWP_Inbox::console_file( $inbox_id, $f['idx'] );
				if ( ! $file ) {
					continue;
				}
				if ( in_array( $file['ext'], array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
					$img_path[] = $file['path'];
					continue;
				}
				self::step( $job, 'Membaca ' . $file['name'] . '…' );
				$r = self::read_doc( $file['path'], $file['ext'], $b64 );
				if ( is_wp_error( $r ) ) {
					$warn[] = $file['name'] . ': ' . $r->get_error_message();
					continue;
				}
				$videos = array_merge( $videos, $r['videos'] );
				if ( '' !== $r['text'] ) {
					$sources[] = array( ( $f['cloud'] ? 'FILE DARI LINK CLOUD: ' : 'LAMPIRAN: ' ) . $file['name'], $r['text'] );
				} elseif ( $r['b64'] ) {
					$b64 = $r['b64'];
				}
			}
			$videos   = array_merge( $videos, (array) $it['videos'], self::yt_ids( (string) $it['body'] ) );
			$img_urls = array_merge( $img_urls, (array) $it['img_urls'] );
		} elseif ( 'url' === $a['src'] ) {
			$kind       = 'web';
			$src_urls[] = $a['url'];
			self::step( $job, 'Membaca halaman…' );
			$page = GWP_Url::fetch_full( $a['url'] );
			if ( ! self::add_page( $page, '', $sources, $b64, $videos, $img_urls, $warn ) ) {
				return is_wp_error( $page ) ? $page : new WP_Error( 'gwp_c', 'Halaman tidak bisa dibaca.' );
			}
			$label = is_array( $page ) ? (string) ( $page['site'] ?? '' ) : '';
			$hint  = $hint ? $hint : (string) ( $page['title'] ?? '' );
		} else {
			$sources[] = array( 'TEKS', $a['text'] );
			$videos    = self::yt_ids( $a['text'] );
			$label     = '';
		}

		if ( ! $sources && ! $b64 ) {
			return new WP_Error( 'gwp_c', 'Tidak ada teks yang bisa dibaca dari sumber ini. Buka di komputer untuk menambahkan file atau teks.' );
		}

		$multi = count( $sources ) > 1;
		$text  = 1 === count( $sources ) ? $sources[0][1] : implode( "\n\n", array_map( function ( $s ) {
			return '=== ' . $s[0] . " ===\n" . $s[1];
		}, $sources ) );
		$hash     = GWP_Ajax::hash_text( $text ? $text : $b64 );
		$is_notes = false;
		$limit    = max( 10000, (int) $o['chunk_threshold'] );
		if ( mb_strlen( $text ) > $limit ) {
			$chunks = self::chunks( $text, max( 8000, (int) floor( $limit / 2 ) ) );
			$notes  = array();
			foreach ( $chunks as $i => $c ) {
				self::step( $job, 'Meringkas bagian ' . ( $i + 1 ) . '/' . count( $chunks ) . '…' );
				$_POST = wp_slash( array( 'chunk' => $c, 'index' => $i, 'total' => count( $chunks ) ) );
				$n     = GWP_Ajax::do_notes();
				if ( is_wp_error( $n ) ) {
					return $n;
				}
				$notes[] = '## Bagian ' . ( $i + 1 ) . "\n" . $n['notes'];
			}
			$text     = implode( "\n\n", $notes );
			$is_notes = true;
		}

		// RSS: semua gambar dari sumber ikut masuk artikel. Gambar pertama jadi featured image, sisanya
		// ditandai AI dengan [GAMBAR:n] di bagian yang membahasnya.
		$rss_list = array();
		if ( $rss && ! $img_path ) {
			foreach ( (array) $img_urls as $u ) {
				if ( ! isset( $rss_imgs[ $u ] ) ) {
					$rss_imgs[ $u ] = '';
				}
			}
			$rss_list = array_slice( GWP_Url::dedupe_images( array_keys( $rss_imgs ) ), 0, self::MAX_RSS_IMG );
		}
		$inline_ctx = array();
		foreach ( array_slice( $rss_list, 1 ) as $u ) {
			$inline_ctx[] = $rss_imgs[ $u ];
		}

		require_once ABSPATH . 'wp-admin/includes/post.php';
		$post = get_default_post_to_edit( 'post', true );
		$pid  = (int) $post->ID;
		if ( ! $pid ) {
			return new WP_Error( 'gwp_c', 'Gagal membuat draft baru.' );
		}

		self::step( $job, 'Menulis artikel…' );
		$_POST = wp_slash( array(
			'text'          => $text,
			'is_notes'      => $is_notes ? 1 : 0,
			'file_b64'      => $b64,
			'language'      => $o['language'],
			'tone'          => $a['tone'] ? $a['tone'] : $o['tone'],
			'length'        => $a['length'] ? $a['length'] : $o['length'],
			'source'        => $label,
			'opinion'       => '',
			'instructions'  => $a['instructions'],
			'ai_opinion'    => $a['ai_opinion'] ? 1 : 0,
			'multi_source'  => $multi ? 1 : 0,
			'source_auto'   => 1,
			'source_kind'   => $kind,
			'post_id'       => $pid,
			'inbox_id'      => $inbox_id,
			'video_ids'     => array_values( array_unique( $videos ) ),
			'source_urls'   => $src_urls,
			'topic_hint'    => $hint,
			'images_ctx'    => $inline_ctx,
		) );
		$res   = GWP_Ajax::do_generate();
		$_POST = array();
		if ( is_wp_error( $res ) ) {
			wp_delete_post( $pid, true );
			return $res;
		}
		GWP_Ajax::$keep_img_marks = (bool) $inline_ctx;
		$saved                    = GWP_Ajax::server_save( $pid, $res );
		GWP_Ajax::$keep_img_marks = false;
		if ( ! $saved ) {
			wp_delete_post( $pid, true );
			return new WP_Error( 'gwp_c', 'Artikel jadi, tapi gagal disimpan sebagai draft.' );
		}
		update_post_meta( $pid, '_gwp_console', 1 );
		update_post_meta( $pid, '_gwp_source_hash', $hash );
		if ( ! empty( $res['embargo_info']['ts'] ) && ! empty( $res['embargo_info']['future'] ) ) {
			update_post_meta( $pid, '_gwp_embargo_ts', (int) $res['embargo_info']['ts'] );
			update_post_meta( $pid, '_gwp_embargo_label', (string) $res['embargo_info']['label'] );
		}
		$hist   = (array) get_option( 'gwp_history', array() );
		$hist[] = array( 'hash' => $hash, 'file' => '', 'post_id' => $pid, 'time' => time() );
		update_option( 'gwp_history', array_slice( $hist, -300 ), false );

		self::step( $job, 'Memasang gambar…' );
		$n_img = $rss_list
			? self::attach_rss_images( $pid, $res, $rss_list, $src_urls ? $src_urls[0] : '', $label )
			: self::attach_images( $pid, $res, $img_path, $img_urls, $src_urls ? $src_urls[0] : '' );
		if ( ! $n_img ) {
			$warn[] = 'Belum ada gambar unggulan.';
		}
		if ( $inbox_id ) {
			GWP_Inbox::mark( $inbox_id, 'done', $pid ); // juga menghapus file lampiran yang sudah tidak perlu
		}
		foreach ( array( 'source_warn', 'seo_warn' ) as $k ) {
			if ( ! empty( $res[ $k ] ) ) {
				$warn = array_merge( $warn, (array) $res[ $k ] );
			}
		}
		return array( 'post_id' => $pid, 'title' => get_the_title( $pid ), 'warn' => array_values( array_filter( array_map( 'strval', $warn ) ) ) );
	}

	/** Hasil GWP_Url::fetch_full → sumber. */
	private static function add_page( $page, $from, &$sources, &$b64, &$videos, &$img_urls, &$warn ) {
		if ( is_wp_error( $page ) || ! is_array( $page ) ) {
			$warn[] = 'Halaman sumber: ' . ( is_wp_error( $page ) ? $page->get_error_message() : 'gagal dibaca' );
			return false;
		}
		if ( 'file' === ( $page['type'] ?? '' ) ) {
			$ext = strtolower( pathinfo( (string) ( $page['name'] ?? '' ), PATHINFO_EXTENSION ) );
			$tmp = wp_tempnam( 'gwp-c' );
			file_put_contents( $tmp, base64_decode( (string) $page['b64'] ) ); // phpcs:ignore
			$r = self::read_doc( $tmp, $ext, $b64 );
			@unlink( $tmp ); // phpcs:ignore
			if ( is_wp_error( $r ) ) {
				$warn[] = $r->get_error_message();
				return false;
			}
			$videos = array_merge( $videos, $r['videos'] );
			if ( '' !== $r['text'] ) {
				$sources[] = array( 'FILE: ' . $page['name'], $r['text'] );
			} elseif ( $r['b64'] ) {
				$b64 = $r['b64'];
			}
			return true;
		}
		$title     = (string) ( $page['title'] ?? '' );
		$sources[] = array(
			'HALAMAN' . ( $from ? ' (' . $from . ')' : '' ) . ': ' . mb_substr( $title, 0, 120 ),
			'Judul: ' . $title . "\nURL: " . ( $page['url'] ?? '' ) . ( ! empty( $page['date'] ) ? "\nTanggal terbit: " . $page['date'] : '' ) . "\n\n" . (string) ( $page['text'] ?? '' ),
		);
		$videos   = array_merge( $videos, (array) ( $page['videos'] ?? array() ) );
		$img_urls = array_merge( $img_urls, (array) ( $page['images'] ?? array() ) );
		if ( ! empty( $page['via'] ) ) {
			$warn[] = 'Halaman dibaca lewat AI (' . $page['via'] . '). Cek kembali angka & nama.';
		}
		return true;
	}

	/**
	 * Teks dari PDF/DOCX di server.
	 * DOCX: dibaca langsung. PDF: pdftotext bila ada di server; bila tidak, PDF dikirim utuh ke AI (satu file).
	 *
	 * @return array|WP_Error {text, b64, videos}
	 */
	private static function read_doc( $path, $ext, $have_b64 ) {
		if ( 'docx' === $ext ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				return new WP_Error( 'gwp_c', 'Ekstensi PHP zip tidak aktif, DOCX tidak bisa dibaca di server.' );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return new WP_Error( 'gwp_c', 'DOCX rusak atau tidak bisa dibuka.' );
			}
			$xml  = (string) $zip->getFromName( 'word/document.xml' );
			$rels = (string) $zip->getFromName( 'word/_rels/document.xml.rels' );
			$zip->close();
			$xml  = preg_replace( array( '#</w:p>#', '#<w:tab/>#', '#<w:br[^>]*/>#' ), array( "\n\n", "\t", "\n" ), $xml );
			$text = trim( preg_replace( "/\n{3,}/", "\n\n", html_entity_decode( wp_strip_all_tags( $xml ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) ) );
			return array( 'text' => $text, 'b64' => '', 'videos' => self::yt_ids( $text . "\n" . $rels ) );
		}
		if ( 'pdf' !== $ext ) {
			return new WP_Error( 'gwp_c', 'Format ' . $ext . ' belum didukung di Console.' );
		}
		$text = self::pdftotext( $path );
		if ( mb_strlen( preg_replace( '/\s+/u', '', $text ) ) >= 200 ) {
			return array( 'text' => $text, 'b64' => '', 'videos' => self::yt_ids( $text ) );
		}
		if ( $have_b64 ) {
			return new WP_Error( 'gwp_c', 'PDF kedua tidak bisa dibaca di server (hanya satu PDF yang dikirim utuh ke AI). Proses di komputer bila isinya penting.' );
		}
		if ( filesize( $path ) > 15 * MB_IN_BYTES ) {
			return new WP_Error( 'gwp_c', 'PDF lebih dari 15 MB.' );
		}
		return array( 'text' => '', 'b64' => base64_encode( (string) file_get_contents( $path ) ), 'videos' => array() ); // phpcs:ignore
	}

	private static function pdftotext( $path ) {
		static $bin = null;
		if ( null === $bin ) {
			$bin = '';
			if ( function_exists( 'shell_exec' ) && ! in_array( 'shell_exec', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ) ) {
				$bin = trim( (string) @shell_exec( 'command -v pdftotext 2>/dev/null' ) ); // phpcs:ignore
			}
		}
		if ( '' === $bin ) {
			return '';
		}
		return trim( (string) @shell_exec( escapeshellarg( $bin ) . ' -layout -enc UTF-8 ' . escapeshellarg( $path ) . ' - 2>/dev/null' ) ); // phpcs:ignore
	}

	private static function yt_ids( $text ) {
		preg_match_all( '~(?:youtube\.com/(?:watch\?(?:[^\s"\'<>]*&)?v=|shorts/|live/|embed/|v/)|youtu\.be/|youtube-nocookie\.com/embed/)([A-Za-z0-9_-]{11})~i', (string) $text, $m );
		return array_values( array_unique( $m[1] ) );
	}

	/** Pecah teks panjang per paragraf (sama seperti editor). */
	private static function chunks( $text, $size ) {
		$out = array();
		$cur = '';
		foreach ( preg_split( "/\n{2,}/", $text ) as $p ) {
			while ( mb_strlen( $p ) > $size ) {
				if ( '' !== $cur ) {
					$out[] = $cur;
					$cur   = '';
				}
				$out[] = mb_substr( $p, 0, $size );
				$p     = mb_substr( $p, $size );
			}
			if ( '' !== $cur && mb_strlen( $cur . "\n\n" . $p ) > $size ) {
				$out[] = $cur;
				$cur   = $p;
			} else {
				$cur = '' === $cur ? $p : $cur . "\n\n" . $p;
			}
		}
		if ( '' !== $cur ) {
			$out[] = $cur;
		}
		return $out;
	}

	/**
	 * Gambar: lampiran email → gambar dari halaman sumber → pencarian gambar. Yang pertama jadi featured image,
	 * sisanya tetap terlampir sebagai pilihan di layar Review.
	 *
	 * @return int jumlah gambar terpasang.
	 */
	private static function attach_images( $pid, $res, $paths, $urls, $ref ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$title = (string) $res['title'];
		$alt   = (string) ( $res['image_alt'] ? $res['image_alt'] : $title );
		$ids   = array();
		foreach ( array_slice( $paths, 0, self::MAX_IMG ) as $i => $p ) {
			$tmp = wp_tempnam( 'gwp-c' );
			if ( ! @copy( $p, $tmp ) ) { // phpcs:ignore
				continue;
			}
			$ext = strtolower( pathinfo( $p, PATHINFO_EXTENSION ) );
			$id  = media_handle_sideload( array( 'name' => sanitize_title( $title ) . '-' . ( $i + 1 ) . '.' . $ext, 'tmp_name' => $tmp ), $pid, $alt );
			if ( is_wp_error( $id ) ) {
				@unlink( $tmp ); // phpcs:ignore
				continue;
			}
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
			update_post_meta( $id, '_gwp_uploaded', 1 );
			$ids[] = $id;
		}
		foreach ( array_unique( (array) $urls ) as $u ) {
			if ( count( $ids ) >= self::MAX_IMG ) {
				break;
			}
			$id = GWP_Images::sideload( array( $u ), $pid, '', $alt, '', $title, $ref );
			if ( ! is_wp_error( $id ) ) {
				$ids[] = $id;
			}
		}
		if ( count( $ids ) < 2 && ! empty( $res['image_query'] ) ) {
			$found = GWP_Images::search( (string) $res['image_query'] );
			if ( is_array( $found ) ) {
				foreach ( array_slice( $found, 0, 6 ) as $f ) {
					if ( count( $ids ) >= 3 ) {
						break;
					}
					$id = GWP_Images::sideload( array( $f['full'], $f['thumb'] ), $pid, '', $alt, (string) ( $f['credit'] ?? '' ), $title, (string) ( $f['page'] ?? '' ) );
					if ( ! is_wp_error( $id ) ) {
						$ids[] = $id;
					}
				}
			}
		}
		if ( $ids && ! has_post_thumbnail( $pid ) ) {
			GWP_Collage::set_featured( $pid, $ids[0] );
		}
		return count( $ids );
	}

	/**
	 * RSS: semua gambar sumber diunduh. Pertama = featured image, sisanya menggantikan penanda [GAMBAR:n]
	 * yang ditulis AI (yang tidak ditandai disebar sesuai urutan sumber).
	 *
	 * @return int jumlah gambar terpasang.
	 */
	private static function attach_rss_images( $pid, $res, $urls, $ref, $label ) {
		$title = (string) $res['title'];
		$alt   = (string) ( $res['image_alt'] ? $res['image_alt'] : $title );
		$cap   = 'Foto: ' . ( $label ? $label : 'sumber' );
		$figs  = array();
		$n_ok  = 0;
		foreach ( array_values( $urls ) as $i => $u ) {
			$id = GWP_Images::sideload( array( $u ), $pid, '', $alt, $cap, $title, $ref );
			if ( is_wp_error( $id ) ) {
				continue;
			}
			$n_ok++;
			if ( 0 === $i ) {
				if ( ! has_post_thumbnail( $pid ) ) {
					GWP_Collage::set_featured( $pid, $id );
				}
				continue;
			}
			$figs[ $i ] = GWP_Images::figure_html( $id, $cap );
		}
		$content = (string) get_post_field( 'post_content', $pid );
		$new     = $figs ? GWP_Images::place_marks( $content, $figs ) : GWP_Images::strip_marks( $content );
		if ( $new !== $content ) {
			wp_update_post( wp_slash( array( 'ID' => $pid, 'post_content' => $new ) ) );
		}
		if ( ! $n_ok ) { // semua gagal diunduh: coba cara lama (pencarian gambar)
			return self::attach_images( $pid, $res, array(), array(), $ref );
		}
		return $n_ok;
	}

	/* ---------- Review & terbit ---------- */

	private static function post_id() {
		$pid = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0; // phpcs:ignore
		if ( ! $pid || 'post' !== get_post_type( $pid ) || ! current_user_can( 'edit_post', $pid ) ) {
			wp_send_json_error( array( 'message' => 'Artikel tidak ditemukan.' ), 404 );
		}
		return $pid;
	}

	private static function detail( $pid ) {
		$p       = get_post( $pid );
		$content = (string) $p->post_content;
		$plain   = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $content ) ) ) );
		// Versi berparagraf untuk cuplikan panjang di tablet.
		$paras = preg_replace( '~</(p|h[1-6]|li|blockquote)>~i', "\n\n", strip_shortcodes( preg_replace( '~\[caption[^\]]*\].*?\[/caption\]~is', '', $content ) ) );
		$paras = trim( preg_replace( "/\n{3,}/", "\n\n", preg_replace( '/[ \t]+/u', ' ', preg_replace( "/ *\n */", "\n", wp_strip_all_tags( $paras ) ) ) ) );
		$alts    = get_post_meta( $pid, '_gwp_title_alts', true );
		$thumb   = (int) get_post_thumbnail_id( $pid );
		$imgs    = array();
		$atts    = get_children( array( 'post_parent' => $pid, 'post_type' => 'attachment', 'post_mime_type' => 'image', 'orderby' => 'ID', 'order' => 'ASC', 'numberposts' => 12 ) );
		foreach ( $atts as $att ) {
			if ( get_post_meta( $att->ID, '_gwp_wide_of', true ) ) {
				continue; // kanvas lebar otomatis dari featured image: bukan pilihan tersendiri
			}
			$imgs[] = array( 'id' => $att->ID, 'url' => (string) wp_get_attachment_image_url( $att->ID, 'medium' ) );
		}
		$wide_of = $thumb ? (int) get_post_meta( $thumb, '_gwp_wide_of', true ) : 0;
		$emb     = (int) get_post_meta( $pid, '_gwp_embargo_ts', true );
		$cats    = array_map( function ( $c ) {
			return $c->name;
		}, get_the_category( $pid ) );
		return array(
			'id'         => $pid,
			'title'      => html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ),
			'alts'       => is_array( $alts ) ? array_values( $alts ) : array(),
			'status'     => $p->post_status,
			'date'       => 'future' === $p->post_status ? wp_date( 'j M H:i', strtotime( $p->post_date_gmt . ' UTC' ) ) : '',
			'excerpt'    => mb_strimwidth( $plain, 0, 420, '…' ),
			'excerpt_long' => mb_strimwidth( $paras, 0, 1800, '…' ), // tablet: cuplikan lebih panjang
			'words'      => '' === $plain ? 0 : count( preg_split( '/\s+/u', $plain ) ),
			'cek'        => substr_count( $content, '[CEK' ),
			'todo'       => substr_count( $content, '[TAMBAHKAN' ),
			'keyword'    => (string) get_post_meta( $pid, '_gwp_focus_keyword', true ),
			'meta'       => (string) get_post_meta( $pid, '_gwp_meta_description', true ),
			'tags'       => implode( ', ', wp_get_post_tags( $pid, array( 'fields' => 'names' ) ) ),
			'cats'       => $cats,
			'featured'   => $wide_of ? $wide_of : $thumb,
			'images'     => $imgs,
			'embargo'    => $emb > time() ? array( 'ts' => $emb, 'label' => (string) get_post_meta( $pid, '_gwp_embargo_label', true ) ) : null,
			'source'     => (string) get_post_meta( $pid, '_gwp_source', true ),
			'preview'    => get_preview_post_link( $pid ),
			'edit'       => get_edit_post_link( $pid, 'raw' ),
			'link'       => get_permalink( $pid ),
		);
	}

	public static function ajax_post() {
		self::guard();
		$pid = self::post_id();
		if ( class_exists( 'GWP_Ready' ) ) {
			GWP_Ready::mark_seen( array( $pid ) );
		}
		wp_send_json_success( self::detail( $pid ) );
	}

	public static function ajax_save() {
		self::guard();
		$pid   = self::post_id();
		$do    = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : 'draft'; // phpcs:ignore
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : ''; // phpcs:ignore
		$force = ! empty( $_POST['force'] ); // phpcs:ignore
		$p     = get_post( $pid );
		if ( 'publish' === $p->post_status && 'draft' === $do ) {
			wp_send_json_error( array( 'message' => 'Artikel sudah terbit.' ) );
		}

		$arr = array( 'ID' => $pid );
		if ( '' !== $title ) {
			$arr['post_title'] = $title;
		}
		if ( isset( $_POST['tags'] ) ) { // phpcs:ignore
			wp_set_post_tags( $pid, array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_POST['tags'] ) ) ) ) ), false ); // phpcs:ignore
		}
		$feat = isset( $_POST['featured'] ) ? (int) $_POST['featured'] : 0; // phpcs:ignore
		if ( $feat && wp_attachment_is_image( $feat ) && (int) wp_get_post_parent_id( $feat ) === $pid ) {
			$cur  = (int) get_post_thumbnail_id( $pid );
			$base = $cur ? (int) get_post_meta( $cur, '_gwp_wide_of', true ) : 0;
			if ( $feat !== $cur && $feat !== $base ) {
				GWP_Collage::set_featured( $pid, $feat );
			}
		}

		$emb = (int) get_post_meta( $pid, '_gwp_embargo_ts', true );
		if ( 'publish' === $do ) {
			if ( $emb > time() && ! $force ) {
				wp_send_json_error( array( 'code' => 'embargo', 'message' => 'Artikel ini masih EMBARGO sampai ' . get_post_meta( $pid, '_gwp_embargo_label', true ) . '.' ) );
			}
			$arr['post_status']   = 'publish';
			$arr['post_date']     = current_time( 'mysql' );
			$arr['post_date_gmt'] = current_time( 'mysql', true );
			$arr['edit_date']     = true;
		} elseif ( 'schedule' === $do ) {
			// Pakai waktu yang sudah ditampilkan & disetujui di konfirmasi, bila masih masuk akal.
			$want = isset( $_POST['ts'] ) ? (int) $_POST['ts'] : 0; // phpcs:ignore
			$ts   = ( $want > time() + 60 && $want < time() + DAY_IN_SECONDS && $want >= $emb ) ? $want - $want % 60 : GWP_Queue::next_slot( $pid );
			if ( is_wp_error( $ts ) ) {
				wp_send_json_error( array( 'message' => $ts->get_error_message() ) );
			}
			$arr['post_status']   = 'future';
			$arr['post_date']     = wp_date( 'Y-m-d H:i:s', $ts );
			$arr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $ts );
			$arr['edit_date']     = true;
		} elseif ( in_array( $p->post_status, array( 'auto-draft', 'draft' ), true ) ) {
			$arr['post_status'] = 'draft';
		}
		$r = wp_update_post( wp_slash( $arr ), true );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( self::detail( $pid ) );
	}

	/** Perkiraan waktu terbit untuk tombol "Masukkan Antrian" (acak, hari yang sama). */
	public static function ajax_slot() {
		self::guard();
		$pid = self::post_id();
		if ( ! current_user_can( 'publish_posts' ) ) {
			wp_send_json_error( array( 'message' => 'Tidak diizinkan.' ), 403 );
		}
		$ts = GWP_Queue::next_slot( $pid );
		if ( is_wp_error( $ts ) ) {
			wp_send_json_error( array( 'message' => $ts->get_error_message() ) );
		}
		wp_send_json_success( array( 'ts' => $ts, 'label' => GWP_Queue::label( $ts ) ) );
	}

	public static function ajax_posts() {
		self::guard();
		$q   = new WP_Query( array(
			'post_type'        => 'post',
			'post_status'      => array( 'draft', 'pending', 'future' ),
			'posts_per_page'   => 40,
			'orderby'          => 'modified',
			'order'            => 'DESC',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		$out = array();
		foreach ( $q->posts as $p ) {
			$out[] = array(
				'id'     => $p->ID,
				'title'  => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
				'status' => $p->post_status,
				'date'   => 'future' === $p->post_status ? wp_date( 'j M H:i', strtotime( $p->post_date_gmt . ' UTC' ) ) : human_time_diff( strtotime( $p->post_modified_gmt . ' UTC' ), time() ) . ' lalu',
				'thumb'  => (string) get_the_post_thumbnail_url( $p, 'thumbnail' ),
				'cek'    => substr_count( $p->post_content, '[CEK' ) + substr_count( $p->post_content, '[TAMBAHKAN' ),
			);
		}
		wp_send_json_success( $out );
	}
}
