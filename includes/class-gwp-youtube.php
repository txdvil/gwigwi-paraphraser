<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sumber YouTube: pantau RSS channel, lalu buat draft artikel dari video baru.
 *
 * Alur per video (dipecah jadi 2 langkah cron agar tidak kena batas waktu PHP):
 *   1. Baca isi video → catatan lengkap. Bawaan: caption YouTube (GWP_Captions) → AI utama menyusun catatan.
 *      Pilihan lain (Pengaturan → YouTube → Cara membaca video): Gemini "menonton" video (cara lama),
 *      atau caption dengan Gemini sebagai cadangan bila caption tidak tersedia.
 *   2. Penulis AI (Claude/Gemini sesuai Pengaturan) → artikel, tag, kategori, Yoast.
 *      Draft dibuat + embed video + thumbnail sebagai featured image.
 */
class GWP_YouTube {

	const CAP     = 'manage_options';
	const OPT     = 'gwp_yt_videos';   // id => record.
	const KEEP    = 200;               // jumlah record yang disimpan.
	const ACTIVE  = array( 'pending', 'queued', 'step1', 'step2' );
	const TRIES   = 3;
	const SEG_FROM = 1200; // video > 20 menit diproses per bagian
	const SEG_LEN  = 900;  // 15 menit per bagian
	const SEG_MAX  = 8;    // batas bagian bila durasi tidak diketahui (2 jam)
	const CAP_TRIES = 6;   // berapa kali menunggu caption otomatis (tiap 1 jam)

	public static function init() {
		add_action( 'gwp_yt_check', array( __CLASS__, 'check' ) );
		add_action( 'gwp_yt_step1', array( __CLASS__, 'step1' ) );
		add_action( 'gwp_yt_step2', array( __CLASS__, 'step2' ) );
		add_action( 'gwp_yt_refill', array( __CLASS__, 'refill' ) );
		add_action( 'gwp_yt_manual_check', array( __CLASS__, 'manual_check' ) );
		add_action( 'save_post_post', array( __CLASS__, 'flush_index' ) );
		add_action( 'deleted_post', array( __CLASS__, 'flush_index' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'wp_ajax_gwp_yt_check_now', array( __CLASS__, 'ajax_check' ) );
		add_action( 'wp_ajax_gwp_yt_make', array( __CLASS__, 'ajax_make' ) );
		add_action( 'wp_ajax_gwp_yt_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_gwp_yt_forget', array( __CLASS__, 'ajax_forget' ) );
		add_action( 'wp_ajax_gwp_yt_learn_key', array( __CLASS__, 'ajax_learn_key' ) );
	}

	/* ================= Pengaturan & jadwal ================= */

	public static function enabled() {
		return (bool) GWP_Settings::get( 'yt_enabled' ) && self::channel_id();
	}

	public static function channel_id() {
		$id = (string) GWP_Settings::get( 'yt_channel_id' );
		return preg_match( '/^UC[A-Za-z0-9_-]{22}$/', $id ) ? $id : '';
	}

	public static function schedule() {
		$has = wp_next_scheduled( 'gwp_yt_check' );
		if ( self::enabled() && ! $has ) {
			wp_schedule_event( time() + 60, 'hourly', 'gwp_yt_check' );
		} elseif ( ! self::enabled() && $has ) {
			wp_clear_scheduled_hook( 'gwp_yt_check' );
		}
	}

	/**
	 * Ubah link channel (youtube.com/gwigwicom, /@handle, /channel/UC…, atau ID langsung) menjadi channel ID.
	 *
	 * @return string|WP_Error
	 */
	public static function resolve_channel( $input ) {
		$input = trim( (string) $input );
		if ( preg_match( '/(UC[A-Za-z0-9_-]{22})/', $input, $m ) ) {
			return $m[1];
		}
		if ( '' === $input ) {
			return new WP_Error( 'gwp_yt', 'Link channel kosong.' );
		}
		$url = $input;
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://www.youtube.com/' . ltrim( $url, '/' );
		}
		$res = wp_remote_get( $url, array(
			'timeout' => 20,
			'headers' => array(
				'Accept-Language' => 'id,en;q=0.8',
				'Cookie'          => 'CONSENT=YES+1; SOCS=CAI',
				'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130 Safari/537.36',
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_yt', 'Gagal membuka halaman channel: ' . $res->get_error_message() );
		}
		$html = (string) wp_remote_retrieve_body( $res );
		$pats = array(
			'#feeds/videos\.xml\?channel_id=(UC[A-Za-z0-9_-]{22})#',
			'#"externalId"\s*:\s*"(UC[A-Za-z0-9_-]{22})"#',
			'#itemprop="identifier" content="(UC[A-Za-z0-9_-]{22})"#',
			'#<link rel="canonical" href="https://www\.youtube\.com/channel/(UC[A-Za-z0-9_-]{22})"#',
			'#"browseId"\s*:\s*"(UC[A-Za-z0-9_-]{22})"#',
		);
		foreach ( $pats as $p ) {
			if ( preg_match( $p, $html, $m ) ) {
				return $m[1];
			}
		}
		return new WP_Error( 'gwp_yt', 'Channel ID tidak ditemukan dari link itu. Tempel channel ID (diawali "UC") secara manual: buka YouTube Studio → Setelan → Channel → Setelan lanjutan.' );
	}

	public static function feed_url() {
		return 'https://www.youtube.com/feeds/videos.xml?channel_id=' . self::channel_id();
	}

	/* ================= Data video ================= */

	public static function all() {
		$v = get_option( self::OPT, array() );
		return is_array( $v ) ? $v : array();
	}

	public static function get( $id ) {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	public static function put( $id, $data ) {
		$all        = self::all();
		$all[ $id ] = array_merge( $all[ $id ] ?? array(), $data, array( 'updated' => time() ) );
		uasort( $all, function ( $a, $b ) {
			return ( $b['published'] ?? 0 ) <=> ( $a['published'] ?? 0 );
		} );
		// Batasi jumlah record: buang yang paling lama, kecuali yang masih menunggu/diproses.
		if ( count( $all ) > self::KEEP ) {
			$over = count( $all ) - self::KEEP;
			foreach ( array_reverse( array_keys( $all ) ) as $k ) {
				if ( $over <= 0 ) {
					break;
				}
				if ( $k !== $id && ! in_array( $all[ $k ]['state'] ?? '', self::ACTIVE, true ) ) {
					unset( $all[ $k ] );
					$over--;
				}
			}
		}
		update_option( self::OPT, $all, false );
		return $all[ $id ] ?? null;
	}

	/**
	 * Ambil & parse RSS channel.
	 *
	 * @return array|WP_Error Daftar video [id,title,published,description,link,short].
	 */
	public static function fetch_feed() {
		if ( ! self::channel_id() ) {
			return new WP_Error( 'gwp_yt', 'Channel ID belum diatur.' );
		}
		$res = wp_remote_get( self::feed_url(), array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_yt', 'Gagal mengambil RSS YouTube: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new WP_Error( 'gwp_yt', 'RSS YouTube menjawab HTTP ' . $code . ( 404 === $code ? ' (channel ID salah?)' : '' ) . '.' );
		}
		return self::parse_feed( (string) wp_remote_retrieve_body( $res ) );
	}

	public static function parse_feed( $xml_text ) {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return new WP_Error( 'gwp_yt', 'Ekstensi PHP SimpleXML tidak aktif di server.' );
		}
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( $xml_text, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( ! $xml ) {
			return new WP_Error( 'gwp_yt', 'RSS YouTube tidak bisa dibaca.' );
		}
		$out = array();
		foreach ( $xml->entry as $e ) {
			$yt    = $e->children( 'http://www.youtube.com/xml/schemas/2015' );
			$media = $e->children( 'http://search.yahoo.com/mrss/' );
			$id    = (string) $yt->videoId;
			if ( ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $id ) ) {
				continue;
			}
			$link = '';
			foreach ( $e->link as $l ) {
				$link = (string) $l['href'];
			}
			$desc = '';
			if ( isset( $media->group ) ) {
				$desc = (string) $media->group->children( 'http://search.yahoo.com/mrss/' )->description;
			}
			$out[] = array(
				'id'          => $id,
				'title'       => sanitize_text_field( (string) $e->title ),
				'published'   => (int) strtotime( (string) $e->published ),
				'description' => sanitize_textarea_field( $desc ),
				'short'       => false !== strpos( $link, '/shorts/' ),
			);
		}
		return $out;
	}

	/** Shorts? RSS kadang memakai link /shorts/, kalau tidak, cek apakah /shorts/ID dibuka tanpa redirect. */
	public static function is_short( $id ) {
		$res = wp_remote_head( 'https://www.youtube.com/shorts/' . $id, array(
			'timeout'     => 6,
			'redirection' => 0,
			'headers'     => array( 'Cookie' => 'CONSENT=YES+1; SOCS=CAI' ),
		) );
		return ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
	}

	/** Sudah ada post yang memuat video ini? (dibuat otomatis atau ditulis manual) */
	public static function existing_post( $id ) {
		$idx = self::video_index();
		return (int) ( $idx[ $id ] ?? 0 );
	}

	private static $index = null;

	/**
	 * Peta video ID → post ID dari semua artikel (meta _gwp_yt_id + URL/embed YouTube di konten).
	 * Dibangun sekali (dicache 10 menit) supaya pengecekan ratusan video tetap cepat.
	 */
	public static function video_index( $fresh = false ) {
		if ( null !== self::$index && ! $fresh ) {
			return self::$index;
		}
		$cached = $fresh ? false : get_transient( 'gwp_yt_index' );
		if ( is_array( $cached ) ) {
			self::$index = $cached;
			return $cached;
		}
		global $wpdb;
		$map      = array();
		$statuses = "('publish','future','draft','pending','private')";
		$last     = 0;
		$re       = '#(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^"\'\s<]*?&(?:amp;)?)?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})#i';
		do {
			// Per 300 artikel agar hemat memori.
			$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'post' AND post_status IN {$statuses} AND post_content LIKE %s ORDER BY ID ASC LIMIT 300",
				$last,
				'%youtu%'
			) );
			foreach ( $rows as $r ) {
				$last = (int) $r->ID;
				if ( preg_match_all( $re, $r->post_content, $m ) ) {
					foreach ( $m[1] as $vid ) {
						$map[ $vid ] = $last;
					}
				}
			}
		} while ( count( $rows ) === 300 );
		// Artikel video lama yang videonya ada di kolom "Video/Audio Embed" tema (bukan di isi artikel).
		$ek = self::embed_key();
		$em = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
			"SELECT pm.post_id AS pid, pm.meta_value AS val FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value LIKE %s AND p.post_status IN {$statuses}",
			$ek,
			'%youtu%'
		) );
		foreach ( $em as $e ) {
			if ( preg_match_all( $re, $e->val, $m ) ) {
				foreach ( $m[1] as $vid ) {
					$map[ $vid ] = (int) $e->pid;
				}
			}
		}
		$meta = $wpdb->get_results( // phpcs:ignore
			"SELECT pm.meta_value AS vid, pm.post_id AS pid FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_gwp_yt_id' AND p.post_status IN {$statuses}"
		);
		foreach ( $meta as $m ) {
			$map[ $m->vid ] = (int) $m->pid;
		}
		set_transient( 'gwp_yt_index', $map, 10 * MINUTE_IN_SECONDS );
		self::$index = $map;
		return $map;
	}

	public static function flush_index() {
		self::$index = null;
		delete_transient( 'gwp_yt_index' );
	}

	/* ================= Cron: cek RSS ================= */

	/**
	 * @param bool $manual Dipanggil dari tombol "Cek sekarang".
	 * @return array|WP_Error Ringkasan: feed, new.
	 */
	public static function check( $manual = false ) {
		if ( ! self::channel_id() || ( ! $manual && ! self::enabled() ) ) {
			return new WP_Error( 'gwp_yt', 'Sumber YouTube belum aktif.' );
		}
		$feed = self::fetch_feed();
		if ( is_wp_error( $feed ) ) {
			update_option( 'gwp_yt_last_check', array( 'time' => time(), 'error' => $feed->get_error_message() ), false );
			return $feed;
		}
		$all      = self::all();
		$baseline = ! get_option( 'gwp_yt_baseline' );
		$limit    = time() - max( 1, (int) GWP_Settings::get( 'inbox_days' ) ) * DAY_IN_SECONDS;
		$shorts   = (bool) GWP_Settings::get( 'yt_shorts' );
		$new      = 0;
		$delay    = 0;

		foreach ( $feed as $v ) {
			if ( isset( $all[ $v['id'] ] ) ) {
				// Perbarui judul/deskripsi saja.
				self::put( $v['id'], array( 'title' => $v['title'], 'description' => $v['description'] ) );
				continue;
			}
			$rec = array(
				'id'          => $v['id'],
				'title'       => $v['title'],
				'published'   => $v['published'],
				'description' => $v['description'],
				'short'       => $v['short'],
				'post_id'     => 0,
				'tries'       => 0,
				'error'       => '',
			);
			// Pertama kali diaktifkan: video lama tidak diproses otomatis (bisa dibuat manual).
			if ( $baseline || $v['published'] < $limit ) {
				$rec['state'] = 'old';
				self::put( $v['id'], $rec );
				continue;
			}
			$exists = self::existing_post( $v['id'] );
			if ( $exists ) {
				$rec['state']   = 'exists';
				$rec['post_id'] = $exists;
				self::put( $v['id'], $rec );
				continue;
			}
			if ( ! $v['short'] ) {
				$rec['short'] = self::is_short( $v['id'] );
			}
			if ( $rec['short'] && ! $shorts ) {
				$rec['state'] = 'skipped';
				self::put( $v['id'], $rec );
				continue;
			}
			$rec['state'] = 'queued';
			self::put( $v['id'], $rec );
			wp_schedule_single_event( time() + 5 + $delay, 'gwp_yt_step1', array( $v['id'] ) );
			$delay += 180; // beri jarak antar video agar kuota API aman.
			$new++;
		}
		if ( $baseline ) {
			update_option( 'gwp_yt_baseline', time(), false );
		}
		$fill = self::refill();
		update_option( 'gwp_yt_last_check', array( 'time' => time(), 'error' => is_wp_error( $fill ) ? $fill->get_error_message() : '', 'new' => $new ), false );
		return array( 'feed' => count( $feed ), 'new' => $new, 'baseline' => $baseline, 'added' => is_wp_error( $fill ) ? 0 : $fill, 'fill_error' => is_wp_error( $fill ) ? $fill->get_error_message() : '' );
	}

	/** Antre-kan satu video (dari tombol manual). */
	public static function queue( $id ) {
		$rec = self::get( $id );
		if ( ! $rec ) {
			return new WP_Error( 'gwp_yt', 'Video tidak ada di daftar. Klik "Cek sekarang" dulu.' );
		}
		if ( in_array( $rec['state'] ?? '', array( 'queued', 'step1', 'step2' ), true ) && ( time() - ( $rec['updated'] ?? 0 ) ) < 15 * MINUTE_IN_SECONDS ) {
			return $rec;
		}
		$ign = self::ignored();
		if ( in_array( $id, $ign, true ) ) {
			update_option( 'gwp_yt_ignored', array_values( array_diff( $ign, array( $id ) ) ), false );
		}
		delete_transient( 'gwp_yt_parts_' . $id );
		$rec = self::put( $id, array( 'state' => 'queued', 'tries' => 0, 'error' => '', 'manual' => 1, 'seg' => 0, 'force_seg' => 0, 'progress' => '', 'use_gemini' => 0, 'cap_wait' => 0 ) );
		wp_clear_scheduled_hook( 'gwp_yt_step1', array( $id ) );
		wp_clear_scheduled_hook( 'gwp_yt_step2', array( $id ) );
		wp_schedule_single_event( time(), 'gwp_yt_step1', array( $id ) );
		spawn_cron();
		return $rec;
	}

	private static function fail( $id, $step, $err ) {
		$rec   = self::get( $id );
		$tries = (int) ( $rec['tries'] ?? 0 ) + 1;
		$msg   = is_wp_error( $err ) ? $err->get_error_message() : (string) $err;
		// Caption otomatis YouTube belum jadi (video baru): tunggu dan cek lagi tiap jam, maks. 6 kali.
		$wait  = is_wp_error( $err ) && 'gwp_cap_none' === $err->get_error_code();
		$max   = $wait ? self::CAP_TRIES : self::TRIES;
		if ( $tries < $max ) {
			self::put( $id, array( 'state' => 'queued', 'tries' => $tries, 'error' => $msg . ( $wait ? ' Dicek lagi dalam 1 jam (' . $tries . '/' . $max . ').' : ' (dicoba lagi otomatis)' ) ) );
			wp_schedule_single_event( time() + ( $wait ? HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS * $tries ), $step, array( $id ) );
		} else {
			self::put( $id, array( 'state' => 'failed', 'tries' => $tries, 'error' => $msg ) );
		}
	}

	private static function long_run() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
		ignore_user_abort( true );
	}


	/* ================= Kotak masuk video lama (backlog) ================= */

	public static function backlog_size() {
		return max( 1, min( 30, (int) GWP_Settings::get( 'yt_backlog' ) ) );
	}

	public static function count_state( $states ) {
		$n = 0;
		foreach ( self::all() as $r ) {
			if ( in_array( $r['state'] ?? '', (array) $states, true ) ) {
				$n++;
			}
		}
		return $n;
	}

	public static function ignored() {
		$v = get_option( 'gwp_yt_ignored', array() );
		return is_array( $v ) ? $v : array();
	}

	public static function api_key() {
		$k = trim( (string) GWP_Settings::get( 'yt_api_key' ) );
		return $k ? $k : trim( (string) GWP_Settings::get( 'api_key' ) ); // kosong = coba key Gemini (project Google yang sama).
	}

	/**
	 * Satu halaman daftar upload channel lewat YouTube Data API (50 video, 1 unit kuota).
	 *
	 * @return array|WP_Error [items => [...], next => token|''].
	 */
	public static function api_page( $token = '' ) {
		$key = self::api_key();
		if ( ! $key ) {
			return new WP_Error( 'gwp_yt_nokey', 'Tanpa API key, hanya 15 video terbaru (RSS) yang bisa dicek.' );
		}
		$url = add_query_arg( array(
			'part'       => 'snippet,contentDetails,status',
			'maxResults' => 50,
			'playlistId' => 'UU' . substr( self::channel_id(), 2 ),
			'pageToken'  => $token,
			'key'        => $key,
		), 'https://www.googleapis.com/youtube/v3/playlistItems' );
		$res = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_yt', 'Gagal menghubungi YouTube Data API: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = $data['error']['message'] ?? 'HTTP ' . $code;
			if ( 403 === $code ) {
				$msg .= ' — Aktifkan "YouTube Data API v3" di Google Cloud Console untuk project API key ini, atau isi API key khusus YouTube di tab YouTube.';
			}
			return new WP_Error( 'gwp_yt', 'YouTube Data API: ' . wp_strip_all_tags( $msg ) );
		}
		$items = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $it ) {
			$id = (string) ( $it['contentDetails']['videoId'] ?? '' );
			if ( ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $id ) || 'public' !== ( $it['status']['privacyStatus'] ?? 'public' ) ) {
				continue;
			}
			$items[] = array(
				'id'          => $id,
				'title'       => sanitize_text_field( $it['snippet']['title'] ?? '' ),
				'published'   => (int) strtotime( $it['contentDetails']['videoPublishedAt'] ?? ( $it['snippet']['publishedAt'] ?? '' ) ),
				'description' => sanitize_textarea_field( $it['snippet']['description'] ?? '' ),
				'short'       => false,
			);
		}
		return array( 'items' => $items, 'next' => (string) ( $data['nextPageToken'] ?? '' ) );
	}

	/** Video ini layak masuk kotak masuk? Mengembalikan state baru atau '' bila lolos. */
	private static function screen( $v ) {
		if ( in_array( $v['id'], self::ignored(), true ) ) {
			return 'ignored';
		}
		$pid = self::existing_post( $v['id'] );
		if ( $pid ) {
			return array( 'exists', $pid );
		}
		if ( ! GWP_Settings::get( 'yt_shorts' ) && ( $v['short'] || self::is_short( $v['id'] ) ) ) {
			return 'skipped';
		}
		return '';
	}

	/**
	 * Isi kotak masuk video lama sampai batas (default 10) dengan video yang belum punya artikel.
	 * Urutan: video terbaru dulu, makin lama makin ke belakang.
	 *
	 * @return int|WP_Error Jumlah video yang ditambahkan.
	 */
	public static function refill() {
		if ( ! self::channel_id() ) {
			return 0;
		}
		$need  = self::backlog_size() - self::count_state( 'pending' );
		$added = 0;
		if ( $need <= 0 ) {
			return 0;
		}
		// 1) Video dari RSS yang sudah tercatat tapi belum diproses.
		foreach ( self::all() as $r ) {
			if ( $need <= 0 ) {
				break;
			}
			if ( 'old' !== ( $r['state'] ?? '' ) ) {
				continue;
			}
			$st = self::screen( $r );
			if ( is_array( $st ) ) {
				self::put( $r['id'], array( 'state' => $st[0], 'post_id' => $st[1] ) );
			} elseif ( $st ) {
				self::put( $r['id'], array( 'state' => $st ) );
			} else {
				self::put( $r['id'], array( 'state' => 'pending' ) );
				$need--;
				$added++;
			}
		}
		// 2) Video yang lebih lama lewat YouTube Data API, dilanjutkan dari posisi terakhir.
		$cursor = (string) get_option( 'gwp_yt_cursor', '' );
		$pages  = 0;
		while ( $need > 0 && 'END' !== $cursor && $pages < 6 ) {
			$page = self::api_page( $cursor );
			if ( is_wp_error( $page ) ) {
				return $added ? $added : ( 'gwp_yt_nokey' === $page->get_error_code() ? 0 : $page );
			}
			$pages++;
			$all  = self::all();
			$full = true;
			foreach ( $page['items'] as $v ) {
				if ( isset( $all[ $v['id'] ] ) ) {
					continue;
				}
				if ( $need <= 0 ) {
					$full = false; // sisa halaman ini dicek lain kali.
					break;
				}
				$st = self::screen( $v );
				if ( '' !== $st ) {
					continue; // sudah ada artikel / diabaikan / Shorts dimatikan.
				}
				self::put( $v['id'], array_merge( $v, array( 'state' => 'pending', 'post_id' => 0, 'tries' => 0, 'error' => '', 'backlog' => 1 ) ) );
				$need--;
				$added++;
			}
			if ( $full ) {
				$cursor = '' === $page['next'] ? 'END' : $page['next'];
				update_option( 'gwp_yt_cursor', $cursor, false );
			}
		}
		return $added;
	}

	/** Abaikan video: keluar dari kotak masuk dan tidak ditawarkan lagi. */
	public static function ignore( $id ) {
		$ign = self::ignored();
		if ( ! in_array( $id, $ign, true ) ) {
			$ign[] = $id;
			update_option( 'gwp_yt_ignored', array_slice( $ign, -2000 ), false );
		}
		wp_clear_scheduled_hook( 'gwp_yt_step1', array( $id ) );
		wp_clear_scheduled_hook( 'gwp_yt_step2', array( $id ) );
		if ( self::get( $id ) ) {
			self::put( $id, array( 'state' => 'ignored', 'error' => '', 'tries' => 0 ) );
		}
		self::refill();
	}

	/** Isi ulang kotak masuk di latar belakang (dipanggil setelah draft jadi). */
	public static function refill_later() {
		if ( ! wp_next_scheduled( 'gwp_yt_refill' ) ) {
			wp_schedule_single_event( time() + 30, 'gwp_yt_refill' );
		}
	}

	/* ================= Langkah 1 ================= */

	public static function step1( $id ) {
		$rec = self::get( $id );
		if ( ! $rec || ! in_array( $rec['state'], array( 'queued', 'step1' ), true ) ) {
			return;
		}
		$exists = self::existing_post( $id );
		if ( $exists && empty( $rec['manual'] ) ) {
			self::put( $id, array( 'state' => 'exists', 'post_id' => $exists ) );
			return;
		}
		self::long_run();
		self::put( $id, array( 'state' => 'step1' ) );
		if ( empty( $rec['short'] ) && empty( $rec['short_checked'] ) ) {
			$rec['short'] = self::is_short( $id );
			self::put( $id, array( 'short' => $rec['short'], 'short_checked' => 1 ) );
		}

		// Bawaan: baca caption YouTube, lalu AI utama menyusun catatan.
		$mode = self::read_mode();
		if ( 'gemini' !== $mode && empty( $rec['use_gemini'] ) ) {
			self::put( $id, array( 'reading' => 'caption', 'progress' => '' ) );
			$notes = self::from_captions( $rec );
			if ( ! is_wp_error( $notes ) ) {
				self::finish_step1( $id, $notes );
				return;
			}
			$no_cap = 0 === strpos( (string) $notes->get_error_code(), 'gwp_cap' ); // gagal mengambil caption (bukan gagal AI)
			if ( ! ( 'caption_gemini' === $mode && $no_cap && GWP_Settings::get( 'api_key' ) ) ) {
				self::fail( $id, 'gwp_yt_step1', $notes );
				return;
			}
			$rec['use_gemini'] = 1;
			self::put( $id, array( 'use_gemini' => 1, 'error' => 'Caption tidak bisa dipakai (' . $notes->get_error_message() . '), video dibaca dengan Gemini.' ) );
		}
		self::put( $id, array( 'reading' => 'gemini', 'via' => 'Gemini menonton video' ) );

		// Durasi video (YouTube Data API) → video panjang diproses per bagian 15 menit.
		if ( ! isset( $rec['dur'] ) ) {
			$rec['dur'] = self::duration( $id );
			self::put( $id, array( 'dur' => $rec['dur'] ) );
		}
		$dur   = (int) $rec['dur'];
		$seg_m = ! empty( $rec['force_seg'] ) || $dur > self::SEG_FROM;
		$range = null;
		$seg   = (int) ( $rec['seg'] ?? 0 );
		$total = $dur ? (int) ceil( $dur / self::SEG_LEN ) : self::SEG_MAX;
		if ( $seg_m ) {
			$range = array( $seg * self::SEG_LEN, min( ( $seg + 1 ) * self::SEG_LEN, $dur ? $dur : ( $seg + 1 ) * self::SEG_LEN ), $seg + 1, $dur ? $total : 0 );
			self::put( $id, array( 'progress' => sprintf( 'bagian %d%s', $seg + 1, $dur ? ' dari ' . $total : '' ) ) );
		}

		$notes = self::watch( $rec, $range );
		if ( is_wp_error( $notes ) ) {
			// Seluruh video terlalu lama diproses: ulangi otomatis per bagian 15 menit.
			if ( ! $seg_m && 'gwp_timeout' === $notes->get_error_code() ) {
				self::put( $id, array( 'force_seg' => 1, 'seg' => 0, 'error' => 'Video terlalu panjang untuk sekali proses; dilanjutkan per bagian 15 menit.' ) );
				wp_schedule_single_event( time(), 'gwp_yt_step1', array( $id ) );
				spawn_cron();
				return;
			}
			// Durasi tidak diketahui: bagian setelah akhir video = selesai.
			if ( $seg_m && ! $dur && $seg > 0 && preg_match( '/offset|INVALID_ARGUMENT|terlalu sedikit/i', $notes->get_error_message() ) ) {
				$notes = null;
			} else {
				self::fail( $id, 'gwp_yt_step1', $notes );
				return;
			}
		}
		if ( $seg_m ) {
			$parts = get_transient( 'gwp_yt_parts_' . $id );
			$parts = is_array( $parts ) && $seg > 0 ? $parts : array();
			if ( $notes ) {
				$parts[ $seg ] = array( 'range' => $range, 'notes' => $notes );
				set_transient( 'gwp_yt_parts_' . $id, $parts, 2 * DAY_IN_SECONDS );
			}
			$more = $notes && $seg + 1 < $total;
			if ( $more ) {
				self::put( $id, array( 'seg' => $seg + 1, 'tries' => 0, 'error' => '' ) );
				wp_schedule_single_event( time(), 'gwp_yt_step1', array( $id ) );
				spawn_cron();
				return;
			}
			$notes = self::merge_parts( $parts );
			delete_transient( 'gwp_yt_parts_' . $id );
		}
		self::finish_step1( $id, $notes );
	}

	/** Catatan video siap → lanjut ke langkah 2 (menulis artikel). */
	private static function finish_step1( $id, $notes ) {
		set_transient( 'gwp_yt_notes_' . $id, $notes, 2 * DAY_IN_SECONDS );
		self::put( $id, array( 'seg' => 0, 'progress' => '' ) );
		self::put( $id, array( 'state' => 'step2', 'tries' => 0, 'error' => '' ) );
		wp_schedule_single_event( time(), 'gwp_yt_step2', array( $id ) );
		spawn_cron();
	}

	/** caption (bawaan) | caption_gemini | gemini */
	public static function read_mode() {
		$m = (string) GWP_Settings::get( 'yt_read' );
		return in_array( $m, array( 'caption', 'caption_gemini', 'gemini' ), true ) ? $m : 'caption';
	}

	/* ================= Langkah 1 (bawaan): caption → catatan ================= */

	/**
	 * Ambil caption video, lalu minta AI utama menyusunnya menjadi catatan (format sama dengan hasil Gemini).
	 *
	 * @return array|WP_Error
	 */
	public static function from_captions( $rec ) {
		$lang = 'en' === GWP_Settings::get( 'language' ) ? 'en' : 'id';
		$cap  = GWP_Captions::fetch( $rec['id'], $lang );
		if ( is_wp_error( $cap ) ) {
			return $cap;
		}
		$paras = GWP_Captions::paragraphs( $cap['segments'] );
		$words = str_word_count( implode( ' ', wp_list_pluck( $cap['segments'], 1 ) ) );
		if ( $words < 15 ) {
			return new WP_Error( 'gwp_cap_none', 'Caption video hampir kosong (' . $words . ' kata), mungkin video tanpa narasi.' );
		}
		self::put( $rec['id'], array( 'via' => $cap['label'] . ', ±' . number_format_i18n( $words ) . ' kata' ) );

		$chunks = GWP_Captions::chunks( $paras );
		$total  = count( $chunks );
		$parts  = array();
		foreach ( $chunks as $i => $c ) {
			$range = array( (int) $c[0], (int) ceil( $c[1] ), $i + 1, $total );
			if ( $total > 1 ) {
				self::put( $rec['id'], array( 'progress' => sprintf( 'bagian %d dari %d', $i + 1, $total ) ) );
			}
			$n = self::caption_notes( $rec, $c[2], $cap, $total > 1 ? $range : null );
			if ( is_wp_error( $n ) ) {
				return $n;
			}
			$parts[ $i ] = array( 'range' => $range, 'notes' => $n );
		}
		return 1 === $total ? $parts[0]['notes'] : self::merge_parts( $parts );
	}

	/** Satu panggilan AI: transkrip (bertanda waktu) → catatan terstruktur. */
	private static function caption_notes( $rec, $transcript, $cap, $range = null ) {
		$system = 'Kamu asisten redaksi ' . GWP_Settings::brand() . '. Kamu menerima transkrip (caption) video YouTube milik ' . GWP_Settings::brand() . ' sendiri. Ubah menjadi catatan lengkap untuk penulis artikel. '
			. 'Pertahankan PERSIS semua nama produk, judul, harga, tanggal, spesifikasi, angka, dan pernyataan penting. Catat kesan, pengujian, penilaian, kelebihan, kekurangan, dan kesimpulan pembawa acara apa adanya. '
			. 'Caption otomatis sering salah dengar: perbaiki ejaan nama produk/merek/istilah teknis dan angka HANYA bila jelas dari judul, deskripsi, atau konteks transkrip; bila ragu, tulis sesuai transkrip. '
			. 'Jangan menambah informasi yang tidak ada di transkrip atau deskripsi. Abaikan ajakan subscribe/like, sapaan pembuka, dan sponsor yang tidak berhubungan dengan topik.';
		$prompt = "Judul video: {$rec['title']}\n"
			. ( ! empty( $rec['short'] ) ? "Ini video Shorts (pendek, vertikal).\n" : '' )
			. ( $rec['description'] ? "Deskripsi video:\n{$rec['description']}\n" : '' )
			. 'Sumber transkrip: ' . $cap['label'] . ". Penanda [m:ss] = waktu di video.\n"
			. ( $range ? sprintf( "\nPENTING: ini bagian %d dari %d transkrip (menit %d–%d). Catat isi bagian ini saja; jangan menebak isi bagian lain.\n", $range[2], $range[3], (int) floor( $range[0] / 60 ), (int) ceil( $range[1] / 60 ) ) : '' )
			. "\nTRANSKRIP:\n" . $transcript
			. "\n\nIsi field:\n- topic: inti video dalam satu kalimat.\n- language: bahasa yang dipakai di video.\n- notes: catatan lengkap berurutan sesuai alur video (poin-poin; untuk video panjang boleh sampai ±2.500 kata). Sertakan kutipan pendek yang khas dalam tanda petik.\n- verdict: kesimpulan/penilaian pembawa acara bila ada, kosongkan bila tidak ada.\n- entities: nama produk, merek, judul, tokoh yang disebut (ejaan yang benar).";
		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'topic'    => array( 'type' => 'STRING' ),
				'language' => array( 'type' => 'STRING' ),
				'notes'    => array( 'type' => 'STRING' ),
				'verdict'  => array( 'type' => 'STRING' ),
				'entities' => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
			),
			'required'   => array( 'topic', 'notes', 'verdict', 'entities' ),
		);
		$res = GWP_AI::generate_json( array( array( 'text' => $prompt ) ), $system, $schema, 0.2 );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_yt', 'AI gagal menyusun catatan dari caption: ' . $res->get_error_message() );
		}
		if ( strlen( trim( (string) ( $res['notes'] ?? '' ) ) ) < 40 ) {
			return new WP_Error( 'gwp_yt', 'Catatan dari caption terlalu sedikit.' );
		}
		return $res;
	}

	/**
	 * Minta Gemini menonton video publik dan membuat catatan lengkap.
	 *
	 * @return array|WP_Error
	 */
	/** Durasi video dalam detik lewat YouTube Data API (0 bila tidak diketahui). */
	public static function duration( $vid ) {
		$key = self::api_key();
		if ( ! $key ) {
			return 0;
		}
		$res = wp_remote_get( add_query_arg( array( 'part' => 'contentDetails', 'id' => $vid, 'key' => $key ), 'https://www.googleapis.com/youtube/v3/videos' ), array( 'timeout' => 15 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return 0;
		}
		$d   = json_decode( wp_remote_retrieve_body( $res ), true );
		$iso = (string) ( $d['items'][0]['contentDetails']['duration'] ?? '' );
		if ( ! preg_match( '/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m ) ) {
			return 0;
		}
		return (int) ( $m[1] ?? 0 ) * 86400 + (int) ( $m[2] ?? 0 ) * 3600 + (int) ( $m[3] ?? 0 ) * 60 + (int) ( $m[4] ?? 0 );
	}

	/** Gabungkan catatan per bagian menjadi satu catatan video. */
	private static function merge_parts( $parts ) {
		ksort( $parts );
		$out = array( 'topic' => '', 'language' => '', 'notes' => '', 'verdict' => '', 'entities' => array() );
		$txt = array();
		foreach ( $parts as $p ) {
			$n = $p['notes'];
			if ( ! $out['topic'] && ! empty( $n['topic'] ) ) {
				$out['topic'] = $n['topic'];
			}
			if ( ! $out['language'] && ! empty( $n['language'] ) ) {
				$out['language'] = $n['language'];
			}
			if ( ! empty( $n['verdict'] ) ) {
				$out['verdict'] = $n['verdict']; // kesimpulan biasanya di bagian akhir
			}
			$out['entities'] = array_merge( $out['entities'], (array) ( $n['entities'] ?? array() ) );
			$r     = $p['range'];
			$txt[] = sprintf( 'Bagian %d (%s–%s):', $r[2], gmdate( $r[0] >= 3600 ? 'G:i:s' : 'i:s', $r[0] ), gmdate( $r[1] >= 3600 ? 'G:i:s' : 'i:s', $r[1] ) ) . "\n" . trim( (string) ( $n['notes'] ?? '' ) );
		}
		$out['notes']    = implode( "\n\n", $txt );
		$out['entities'] = array_values( array_unique( $out['entities'] ) );
		return $out;
	}

	/**
	 * @param array|null $range [mulai_detik, selesai_detik, nomor_bagian, total_bagian] untuk video panjang.
	 */
	public static function watch( $rec, $range = null ) {
		if ( ! GWP_Settings::get( 'api_key' ) ) {
			return new WP_Error( 'gwp_yt', 'API key Gemini belum diisi (dipakai untuk "menonton" video). Isi di Pengaturan → Gemini API.' );
		}
		$system = 'Kamu asisten redaksi ' . GWP_Settings::brand() . '. Tonton video YouTube ini dengan saksama (suara dan visual) lalu buat catatan untuk penulis artikel. '
			. 'Pertahankan PERSIS semua nama produk, judul, harga, tanggal, spesifikasi, angka, dan pernyataan penting. Catat kesan, penilaian, kelebihan, kekurangan, dan kesimpulan yang disampaikan pembawa acara apa adanya. '
			. 'Jangan menambah informasi yang tidak ada di video. Teks di layar (judul, spesifikasi, harga) juga dicatat.';
		$prompt = "Judul video: {$rec['title']}\n"
			. ( ! empty( $rec['short'] ) ? "Ini video Shorts (pendek, vertikal).\n" : '' )
			. ( $rec['description'] ? "Deskripsi video:\n{$rec['description']}\n" : '' )
			. ( $range ? sprintf( "\nPENTING: proses HANYA bagian %d%s video ini, yaitu menit %d sampai %d. Catat isi bagian ini saja; jangan menebak isi bagian lain.\n", $range[2], $range[3] ? ' dari ' . $range[3] : '', (int) floor( $range[0] / 60 ), (int) ceil( $range[1] / 60 ) ) : '' )
			. "\nIsi field:\n- topic: inti video dalam satu kalimat.\n- language: bahasa yang dipakai di video.\n- notes: catatan lengkap berurutan sesuai alur video (poin-poin; untuk video panjang boleh sampai ±2.500 kata). Sertakan kutipan pendek yang khas dalam tanda petik.\n- verdict: kesimpulan/penilaian pembawa acara bila ada, kosongkan bila tidak ada.\n- entities: nama produk, merek, judul, tokoh yang disebut.";
		$video = array( 'file_data' => array( 'file_uri' => 'https://www.youtube.com/watch?v=' . $rec['id'] ) );
		if ( $range ) {
			$video['video_metadata'] = array( 'start_offset' => (int) $range[0] . 's', 'end_offset' => (int) $range[1] . 's' );
		}
		// Mode hemat: lebih sedikit frame per detik (suara tetap utuh). 1 = standar Gemini.
		$fps = (float) GWP_Settings::get( 'yt_fps' );
		if ( $fps > 0 && $fps < 1 ) {
			$video['video_metadata']['fps'] = $fps;
		}
		$parts  = array( $video, array( 'text' => $prompt ) );
		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'topic'    => array( 'type' => 'STRING' ),
				'language' => array( 'type' => 'STRING' ),
				'notes'    => array( 'type' => 'STRING' ),
				'verdict'  => array( 'type' => 'STRING' ),
				'entities' => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
			),
			'required'   => array( 'topic', 'notes', 'verdict', 'entities' ),
		);
		// Resolusi rendah: jauh lebih cepat & hemat token, suara dan teks di layar tetap terbaca.
		$res = GWP_Gemini::generate_json( $parts, $system, $schema, 0.2, array( 'media_resolution' => 'MEDIA_RESOLUTION_LOW', 'timeout' => 420, 'timeout_fallback' => false ) );
		if ( is_wp_error( $res ) ) {
			if ( 'gwp_timeout' === $res->get_error_code() ) {
				return new WP_Error( 'gwp_timeout', 'Gemini butuh lebih dari 7 menit untuk memproses ' . ( $range ? 'bagian ini' : 'video ini' ) . ' (' . $res->get_error_message() . ').' );
			}
			$m = $res->get_error_message();
			if ( preg_match( '/private|unlisted|not available|permission|INVALID_ARGUMENT/i', $m ) ) {
				$m .= ' — Pastikan video berstatus Publik (Gemini tidak bisa membuka video privat/unlisted).';
			}
			return new WP_Error( 'gwp_yt', $m );
		}
		if ( strlen( trim( (string) ( $res['notes'] ?? '' ) ) ) < 40 ) {
			return new WP_Error( 'gwp_yt', 'Catatan video dari Gemini terlalu sedikit.' );
		}
		return $res;
	}

	/* ================= Langkah 2: tulis artikel & buat draft ================= */

	public static function step2( $id ) {
		$rec = self::get( $id );
		if ( ! $rec || 'step2' !== $rec['state'] ) {
			return;
		}
		$notes = get_transient( 'gwp_yt_notes_' . $id );
		if ( ! $notes ) {
			self::put( $id, array( 'state' => 'queued' ) );
			wp_schedule_single_event( time(), 'gwp_yt_step1', array( $id ) );
			return;
		}
		self::long_run();
		self::put( $id, array( 'state' => 'step2' ) );

		$art = self::write( $rec, $notes );
		if ( is_wp_error( $art ) ) {
			self::fail( $id, 'gwp_yt_step2', $art );
			return;
		}
		$pid = self::create_post( $rec, $art );
		if ( is_wp_error( $pid ) ) {
			self::fail( $id, 'gwp_yt_step2', $pid );
			return;
		}
		delete_transient( 'gwp_yt_notes_' . $id );
		self::put( $id, array( 'state' => 'done', 'post_id' => $pid, 'error' => '', 'manual' => 0 ) );
		self::refill_later();
	}

	/** Daftar kategori situs untuk dipilih AI. */
	public static function categories() {
		$out = array();
		foreach ( get_categories( array( 'hide_empty' => false ) ) as $c ) {
			if ( 'uncategorized' === $c->slug ) {
				continue; // hanya dipakai bila AI tidak memilih apa pun.
			}
			$path = $c->name;
			if ( $c->parent ) {
				$par  = get_category( $c->parent );
				$path = ( $par && ! is_wp_error( $par ) ? $par->name . ' › ' : '' ) . $c->name;
			}
			$out[ (int) $c->term_id ] = html_entity_decode( $path, ENT_QUOTES, 'UTF-8' ); // WP menyimpan "&" sebagai "&amp;".
		}
		return $out;
	}

	/** Tag yang paling sering dipakai, agar AI memakai ejaan yang sama. */
	public static function popular_tags( $n = 150 ) {
		$t = get_terms( array( 'taxonomy' => 'post_tag', 'orderby' => 'count', 'order' => 'DESC', 'number' => $n, 'hide_empty' => true, 'fields' => 'names' ) );
		return is_wp_error( $t ) ? array() : $t;
	}

	/**
	 * @return array|WP_Error
	 */
	public static function write( $rec, $notes ) {
		$o      = GWP_Settings::get();
		$short  = ! empty( $rec['short'] );
		$len    = $short ? 'pendek' : (string) $o['yt_length'];
		$words  = array( 'pendek' => $short ? '250–400' : '350–450', 'sedang' => '600–800', 'panjang' => '1000–1300' );
		$cats   = self::categories();
		$catdef = (int) get_option( 'default_category' );
		$catlst = array();
		foreach ( $cats as $cid => $name ) {
			$catlst[] = $cid . ': ' . $name;
		}

		$rules = array(
			str_replace( '{m}', GWP_Settings::brand(), 'Artikel ini ditulis dari video YouTube MILIK {m} sendiri. Kesan, pengujian, dan penilaian di video adalah milik tim {m}, jadi boleh ditulis sebagai pengalaman {m} ("kami", "tim {m}"). Jangan menambah pengalaman, pengujian, atau penilaian yang tidak ada di catatan.' ),
			'Ubah catatan menjadi artikel yang enak dibaca, bukan transkrip: susun ulang dengan pembuka yang menarik, isi berurutan logis dengan subjudul H2/H3, dan penutup berisi kesimpulan dari video.',
			'Pertahankan fakta persis: nama, harga, spesifikasi, tanggal, angka. Jangan mengarang fakta di luar catatan. Bila menyebut fakta umum dari luar video, tandai dengan format [CEK: klaim] agar diverifikasi penulis.',
			'Video sudah disematkan otomatis di atas artikel oleh sistem: jangan menulis URL, iframe, atau tag video di content_html. Boleh mengajak pembaca menonton videonya dengan kalimat biasa.',
			'Format content_html hanya memakai tag: <p>, <h2>, <h3>, <ul>, <ol>, <li>, <strong>, <em>, <blockquote>. Jangan menulis <h1> dan jangan mengulang judul di dalam konten.',
			'title: judul artikel yang membuat penasaran, ikuti ATURAN JUDUL berikut. Boleh berbeda dari judul video.',
			GWP_Ajax::headline_rules(),
			'excerpt: 1–2 kalimat ringkasan. meta_description: 140–155 karakter, mengandung focus_keyword. focus_keyword: 2–4 kata yang paling mungkin dicari orang. image_alt: deskripsi singkat thumbnail untuk teks alt, mengandung focus_keyword bila wajar.',
			'tags: 3–8 tag singkat (nama produk, merek, franchise, jenis konten). UTAMAKAN tag yang sudah ada di situs dengan ejaan persis sama bila cocok; buat tag baru hanya bila perlu.',
			'category_ids: pilih 1–2 ID kategori yang PALING sesuai, HANYA dari daftar kategori situs yang diberikan. Jangan mengarang ID.',
		);
		if ( $short ) {
			$rules[] = 'Video ini Shorts (pendek): tulis artikel ringkas dan padat, cukup 1 subjudul atau tanpa subjudul.';
		}
		$rules = array_merge( $rules, GWP_Ajax::geo_rules( true, (bool) GWP_Settings::get( 'key_facts' ) ) );
		$system = GWP_Settings::style_prompt() . "\n\nATURAN:\n- " . implode( "\n- ", $rules );

		$lang   = 'id' === $o['language'] ? 'Bahasa Indonesia' : 'English';
		$brief  = "Bahasa artikel: {$lang}\nGaya: {$o['tone']}\nPanjang target: " . $words[ $len ] . " kata\n";
		$brief .= "Judul video: {$rec['title']}\n";
		$brief .= "\nKATEGORI SITUS (ID: nama):\n" . implode( "\n", $catlst ) . "\n";
		$tags   = self::popular_tags();
		if ( $tags ) {
			$brief .= "\nTAG YANG SUDAH ADA DI SITUS:\n" . implode( ', ', $tags ) . "\n";
		}
		$from   = 'gemini' === ( $rec['reading'] ?? '' ) ? 'dari menonton video' : 'disusun dari caption/narasi video; teks yang hanya tampil di layar tidak tercatat';
		$brief .= "\nCATATAN ISI VIDEO ({$from}):\nTopik: " . ( $notes['topic'] ?? '' ) . "\n\n" . ( $notes['notes'] ?? '' );
		if ( ! empty( $notes['verdict'] ) ) {
			$brief .= "\n\nKesimpulan di video: " . $notes['verdict'];
		}
		if ( ! empty( $notes['entities'] ) ) {
			$brief .= "\n\nNama yang disebut: " . implode( ', ', (array) $notes['entities'] );
		}
		if ( $rec['description'] ) {
			$brief .= "\n\nDeskripsi video:\n" . $rec['description'];
		}

		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'title'            => array( 'type' => 'STRING' ),
				'content_html'     => array( 'type' => 'STRING' ),
				'excerpt'          => array( 'type' => 'STRING' ),
				'meta_description' => array( 'type' => 'STRING' ),
				'focus_keyword'    => array( 'type' => 'STRING' ),
				'tags'             => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
				'category_ids'     => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'INTEGER' ) ),
				'image_alt'        => array( 'type' => 'STRING' ),
			),
			'required'         => array( 'title', 'content_html', 'excerpt', 'meta_description', 'focus_keyword', 'tags', 'category_ids', 'image_alt' ),
			'propertyOrdering' => array( 'title', 'content_html', 'excerpt', 'meta_description', 'focus_keyword', 'tags', 'category_ids', 'image_alt' ),
		);
		$res = GWP_AI::generate_json( array( array( 'text' => $brief ) ), $system, $schema );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$cat_ids = array();
		foreach ( (array) ( $res['category_ids'] ?? array() ) as $c ) {
			$c = (int) $c;
			if ( isset( $cats[ $c ] ) && ! in_array( $c, $cat_ids, true ) ) {
				$cat_ids[] = $c;
			}
		}
		if ( ! $cat_ids && $catdef ) {
			$cat_ids[] = $catdef;
		}
		$tag_list = array();
		foreach ( (array) ( $res['tags'] ?? array() ) as $t ) {
			$t = trim( sanitize_text_field( $t ) );
			if ( '' !== $t && ! in_array( mb_strtolower( $t ), array_map( 'mb_strtolower', $tag_list ), true ) ) {
				$tag_list[] = $t;
			}
		}
		$content = trim( (string) ( $res['content_html'] ?? '' ) );
		if ( '' === $content || '' === trim( (string) ( $res['title'] ?? '' ) ) ) {
			return new WP_Error( 'gwp_yt', 'Jawaban AI tidak berisi judul/konten.' );
		}
		return array(
			'title'            => sanitize_text_field( $res['title'] ),
			'content'          => wp_kses_post( $content ),
			'excerpt'          => sanitize_textarea_field( $res['excerpt'] ?? '' ),
			'meta_description' => sanitize_text_field( $res['meta_description'] ?? '' ),
			'focus_keyword'    => sanitize_text_field( $res['focus_keyword'] ?? '' ),
			'tags'             => array_slice( $tag_list, 0, 10 ),
			'category_ids'     => array_slice( $cat_ids, 0, 3 ),
			'image_alt'        => sanitize_text_field( $res['image_alt'] ?? '' ),
		);
	}

	public static function author() {
		$a = (int) GWP_Settings::get( 'yt_author' );
		if ( $a && user_can( $a, 'edit_posts' ) ) {
			return $a;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 1;
	}

	/**
	 * @return int|WP_Error Post ID.
	 */
	/**
	 * Nama custom field kolom "Video/Audio Embed" milik tema.
	 * Kosong di Pengaturan = deteksi dari artikel yang sudah ada; cadangan mvp_video_embed (tema MVP/Zox News).
	 */
	public static function embed_key( $detect_only = false ) {
		$k = sanitize_key( (string) GWP_Settings::get( 'yt_embed_key' ) );
		if ( $k && ! $detect_only ) {
			return $k;
		}
		$found = get_transient( 'gwp_yt_embed_key' );
		if ( false === $found ) {
			global $wpdb;
			$found = (string) $wpdb->get_var( // phpcs:ignore
				"SELECT meta_key FROM {$wpdb->postmeta}
				 WHERE ( meta_value LIKE '%youtube.com/embed/%' OR meta_value LIKE '%youtu.be/%' OR meta_value LIKE '%youtube.com/watch%' )
				   AND meta_key NOT LIKE '\\_oembed%' AND meta_key NOT LIKE '\\_gwp%' AND meta_key NOT LIKE '\\_yoast%'
				   AND meta_key NOT LIKE '\\_elementor%' AND meta_key NOT LIKE '\\_wp\\_%'
				 GROUP BY meta_key ORDER BY COUNT(*) DESC LIMIT 1"
			);
			set_transient( 'gwp_yt_embed_key', $found, DAY_IN_SECONDS );
		}
		if ( $detect_only ) {
			return $found;
		}
		return $found ? $found : 'mvp_video_embed';
	}

	/** Kode embed standar YouTube (sama seperti tombol Bagikan → Sematkan). */
	public static function embed_code( $vid, $title = '' ) {
		return '<iframe width="560" height="315" src="https://www.youtube.com/embed/' . $vid . '" title="' . esc_attr( $title ? $title : 'YouTube video player' ) . '" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>';
	}

	public static function create_post( $rec, $art ) {
		$as_video = (bool) GWP_Settings::get( 'yt_format_video' );
		$content  = GWP_Metabox::mark_cek( $art['content'] );
		if ( ! $as_video || GWP_Settings::get( 'yt_body_embed' ) ) {
			$content = '<p>https://www.youtube.com/watch?v=' . $rec['id'] . '</p>' . "\n\n" . $content;
		}
		if ( GWP_Settings::get( 'credit_source' ) ) {
			$content .= "\n<p><em>" . ( 'id' === GWP_Settings::get( 'language' ) ? 'Sumber: video YouTube ' . GWP_Settings::brand() : 'Source: ' . GWP_Settings::brand() . ' YouTube video' ) . '</em></p>';
		}
		$pid = wp_insert_post( array(
			'post_type'     => 'post',
			'post_status'   => 'draft',
			'post_title'    => $art['title'],
			'post_content'  => $content,
			'post_excerpt'  => $art['excerpt'],
			'post_author'   => self::author(),
			'post_category' => $art['category_ids'],
			'tags_input'    => $art['tags'],
		), true );
		if ( is_wp_error( $pid ) ) {
			return $pid;
		}
		update_post_meta( $pid, '_gwp_yt_id', $rec['id'] );
		if ( $as_video ) {
			set_post_format( $pid, 'video' );
			update_post_meta( $pid, self::embed_key(), self::embed_code( $rec['id'], $rec['title'] ) );
		}
		self::flush_index();
		update_post_meta( $pid, '_gwp_yt_title', $rec['title'] );
		// SEO: Yoast dan/atau Rank Math (yang aktif), plus salinan sendiri.
		$rank_math = class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' );
		$yoast     = defined( 'WPSEO_VERSION' ) || ! $rank_math;
		if ( $art['focus_keyword'] ) {
			if ( $yoast ) {
				update_post_meta( $pid, '_yoast_wpseo_focuskw', $art['focus_keyword'] );
			}
			if ( $rank_math ) {
				update_post_meta( $pid, 'rank_math_focus_keyword', $art['focus_keyword'] );
			}
			update_post_meta( $pid, '_gwp_focus_keyword', $art['focus_keyword'] );
		}
		if ( $art['meta_description'] ) {
			if ( $yoast ) {
				update_post_meta( $pid, '_yoast_wpseo_metadesc', $art['meta_description'] );
			}
			if ( $rank_math ) {
				update_post_meta( $pid, 'rank_math_description', $art['meta_description'] );
			}
			update_post_meta( $pid, '_gwp_meta_description', $art['meta_description'] );
		}
		$thumb = self::thumbnail( $rec['id'], $pid, $art['image_alt'] ? $art['image_alt'] : $art['title'] );
		if ( ! is_wp_error( $thumb ) ) {
			GWP_Collage::set_featured( $pid, $thumb );
		} else {
			update_post_meta( $pid, '_gwp_yt_thumb_error', $thumb->get_error_message() );
		}
		return (int) $pid;
	}

	/** Unduh thumbnail resolusi tertinggi yang tersedia ke Media Library. */
	public static function thumbnail( $vid, $pid, $alt ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$last = new WP_Error( 'gwp_yt', 'Thumbnail tidak tersedia.' );
		foreach ( array( 'maxresdefault', 'sddefault', 'hqdefault' ) as $q ) {
			$tmp = download_url( 'https://i.ytimg.com/vi/' . $vid . '/' . $q . '.jpg', 30 );
			if ( is_wp_error( $tmp ) ) {
				$last = $tmp;
				continue;
			}
			$size = @getimagesize( $tmp ); // phpcs:ignore
			if ( ! $size || $size[0] <= 120 ) { // YouTube memberi gambar abu-abu 120px bila resolusi itu tidak ada.
				@unlink( $tmp ); // phpcs:ignore
				continue;
			}
			$file = array( 'name' => sanitize_file_name( 'youtube-' . $vid . '.jpg' ), 'tmp_name' => $tmp );
			$att  = media_handle_sideload( $file, $pid, $alt );
			if ( is_wp_error( $att ) ) {
				@unlink( $tmp ); // phpcs:ignore
				$last = $att;
				continue;
			}
			update_post_meta( $att, '_wp_attachment_image_alt', $alt );
			$pt = get_the_title( $pid );
			if ( $pt ) {
				wp_update_post( array( 'ID' => $att, 'post_title' => $pt ) );
			}
			return (int) $att;
		}
		return $last;
	}

	/* ================= Tampilan ================= */

	public static function state_label( $r ) {
		switch ( $r['state'] ?? '' ) {
			case 'queued':
				return array( 'Dalam antrean', '#996800' );
			case 'step1':
				return array( ( 'gemini' === ( $r['reading'] ?? '' ) ? 'Menonton video…' : 'Membaca caption…' ) . ( ! empty( $r['progress'] ) ? ' (' . $r['progress'] . ')' : '' ), '#2271b1' );
			case 'step2':
				return array( 'Menulis artikel…', '#2271b1' );
			case 'done':
				return array( 'Draft siap' . ( ! empty( $r['via'] ) ? ' · ' . $r['via'] : '' ), '#008a20' );
			case 'failed':
				return array( 'Gagal', '#d63638' );
			case 'exists':
				return array( 'Sudah ada artikel', '#646970' );
			case 'skipped':
				return array( 'Shorts dilewati', '#646970' );
			case 'pending':
				return array( 'Menunggu diproses', '#996800' );
			case 'ignored':
				return array( 'Diabaikan', '#646970' );
			default:
				return array( 'Belum diproses', '#646970' );
		}
	}

	/** Data untuk JS/AJAX. */
	public static function rows( $limit = 15, $only = null, $except = null ) {
		$out = array();
		$src = array_filter( self::all(), function ( $r ) use ( $only, $except ) {
			$st = $r['state'] ?? '';
			return ( null === $only || in_array( $st, $only, true ) ) && ( null === $except || ! in_array( $st, $except, true ) );
		} );
		foreach ( array_slice( $src, 0, $limit, true ) as $r ) {
			list( $label, $color ) = self::state_label( $r );
			$pid   = (int) ( $r['post_id'] ?? 0 );
			$out[] = array(
				'id'        => $r['id'],
				'title'     => $r['title'],
				'short'     => ! empty( $r['short'] ),
				'state'     => $r['state'] ?? '',
				'label'     => $label,
				'color'     => $color,
				'error'     => (string) ( $r['error'] ?? '' ),
				'date'      => $r['published'] ? wp_date( 'j M Y H:i', $r['published'] ) : '',
				'edit'      => $pid && get_post( $pid ) ? get_edit_post_link( $pid, 'raw' ) : '',
				'post'      => $pid && get_post( $pid ) ? get_the_title( $pid ) : '',
				'watch'     => 'https://www.youtube.com/watch?v=' . $r['id'],
				'thumb'     => 'https://i.ytimg.com/vi/' . $r['id'] . '/mqdefault.jpg',
				'can_make'  => ! in_array( $r['state'] ?? '', array( 'queued', 'step1', 'step2' ), true ),
			);
		}
		return $out;
	}

	/** Item YouTube terbaru untuk widget Dashboard (draft siap, sedang diproses, gagal). */
	/** Untuk halaman Pengaturan: kotak masuk video lama + riwayat. */
	public static function ui_rows() {
		return array(
			'queue'  => self::rows( 30, array( 'pending' ) ),
			'recent' => self::rows( 20, null, array( 'pending', 'old' ) ),
			'size'   => self::backlog_size(),
		);
	}

	public static function widget_rows() {
		$limit = time() - max( 1, (int) GWP_Settings::get( 'inbox_days' ) ) * DAY_IN_SECONDS;
		return array_values( array_filter( self::rows( 30 ), function ( $r ) use ( $limit ) {
			if ( ! in_array( $r['state'], array( 'queued', 'step1', 'step2', 'done', 'failed' ), true ) ) {
				return false;
			}
			if ( 'done' === $r['state'] ) {
				// Sembunyikan bila draft sudah diterbitkan/dihapus.
				$rec = self::get( $r['id'] );
				$p   = get_post( (int) ( $rec['post_id'] ?? 0 ) );
				if ( ! $p || ! in_array( $p->post_status, array( 'draft', 'pending' ), true ) ) {
					return false;
				}
			}
			$rec = self::get( $r['id'] );
			return ( $rec['published'] ?? 0 ) >= $limit || ! empty( $rec['manual'] ) || 'done' === $r['state'];
		} ) );
	}

	public static function widget_html() {
		if ( ! self::channel_id() ) {
			return;
		}
		$rows    = self::widget_rows();
		$pending = self::rows( 30, array( 'pending' ) );
		echo '<div class="gwp-yt-dw"><div class="gwp-yt-dw-head"><span class="gwp-label" style="background:#ff0033">YouTube</span> Draft dari video ' . esc_html( GWP_Settings::brand() ) . '</div>';
		if ( ! $rows ) {
			echo '<p class="gwp-dw-empty" style="padding:4px 12px 8px">Belum ada draft baru dari video.</p>';
		} else {
			self::widget_list( $rows );
		}
		if ( $pending ) {
			echo '<div class="gwp-yt-dw-head" style="border-top:1px solid #f0f0f1">Video lama belum ada artikel <b>(' . count( $pending ) . ')</b></div>';
			self::widget_list( $pending );
		}
		echo '<p class="gwp-dw-foot"><a href="' . esc_url( GWP_Admin_Menu::settings_url( 'youtube' ) ) . '">Pengaturan YouTube</a></p></div>';
	}

	private static function widget_list( $rows ) {
		echo '<ul class="gwp-dw-list gwp-yt-list">';
		foreach ( $rows as $r ) {
			echo '<li data-yt="' . esc_attr( $r['id'] ) . '"><div class="gwp-dw-main">';
			echo '<span class="gwp-label" style="background:#ff0033">YouTube</span>';
			if ( $r['short'] ) {
				echo '<span class="gwp-label" style="background:#8c1af6">Shorts</span>';
			}
			$title = $r['post'] ? $r['post'] : $r['title'];
			if ( $r['edit'] ) {
				echo '<a class="gwp-dw-subj" href="' . esc_url( $r['edit'] ) . '">' . esc_html( $title ) . '</a>';
			} else {
				echo '<a class="gwp-dw-subj" href="' . esc_url( $r['watch'] ) . '" target="_blank" rel="noopener">' . esc_html( $title ) . '</a>';
			}
			echo '<div class="gwp-dw-meta"><b style="color:' . esc_attr( $r['color'] ) . '">' . esc_html( $r['label'] ) . '</b> · ' . esc_html( $r['date'] );
			if ( $r['error'] ) {
				echo '<br><span style="color:#b32d2e">' . esc_html( wp_trim_words( $r['error'], 25 ) ) . '</span>';
			}
			echo '</div></div><div class="gwp-dw-actions">';
			if ( $r['edit'] ) {
				echo '<a class="button button-primary button-small" href="' . esc_url( $r['edit'] ) . '">Edit draft</a>';
			} elseif ( 'failed' === $r['state'] ) {
				echo '<button type="button" class="button button-small gwp-yt-make" data-id="' . esc_attr( $r['id'] ) . '">Coba lagi</button>';
			} elseif ( 'pending' === $r['state'] ) {
				echo '<button type="button" class="button button-primary button-small gwp-yt-make" data-id="' . esc_attr( $r['id'] ) . '">Buat draft</button>';
				echo '<button type="button" class="button-link gwp-yt-skip" style="color:#b32d2e;font-size:12px;text-decoration:none" data-id="' . esc_attr( $r['id'] ) . '">Abaikan</button>';
			}
			echo '</div></li>';
		}
		echo '</ul>';
	}

	/* ================= AJAX (admin saja) ================= */

	private static function guard() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
	}

	private static function vid_param() {
		$id = isset( $_POST['id'] ) ? (string) wp_unslash( $_POST['id'] ) : ''; // phpcs:ignore
		return preg_match( '/^[A-Za-z0-9_-]{11}$/', $id ) ? $id : '';
	}

	/** Tombol "Cek sekarang": jawab langsung, pengecekan berjalan di latar belakang (aman dari timeout Cloudflare). */
	public static function ajax_check() {
		self::guard();
		$run = (int) get_option( 'gwp_yt_checking' );
		if ( $run && time() - $run < 5 * MINUTE_IN_SECONDS ) {
			wp_send_json_success( array( 'checking' => true, 'message' => 'Pengecekan sedang berjalan…' ) );
		}
		update_option( 'gwp_yt_checking', time(), false );
		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'checking' => true, 'message' => 'Mengecek video di latar belakang…' ) ) );
		if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
			self::manual_check();
		} else {
			// Server tanpa finish_request: serahkan ke WP-Cron.
			wp_schedule_single_event( time(), 'gwp_yt_manual_check' );
			spawn_cron();
		}
		exit;
	}

	public static function manual_check() {
		self::long_run();
		update_option( 'gwp_yt_checking', time(), false );
		try {
			self::flush_index();
			$r = self::check( true );
			if ( is_wp_error( $r ) ) {
				$msg = $r->get_error_message();
			} else {
				if ( $r['new'] ) {
					spawn_cron();
				}
				$msg  = $r['baseline']
					? 'Terhubung. Video yang terbit setelah ini dibuatkan draft otomatis.'
					: ( $r['new'] ? sprintf( '%d video baru masuk antrean.', $r['new'] ) : 'Tidak ada video baru.' );
				$msg .= ' ' . sprintf( 'Kotak masuk video lama: %d/%d.', self::count_state( 'pending' ), self::backlog_size() );
				if ( $r['fill_error'] ) {
					$msg .= ' ' . $r['fill_error'];
				} elseif ( ! self::api_key() ) {
					$msg .= ' Tanpa API key hanya 15 video terbaru yang dicek.';
				}
			}
		} catch ( \Throwable $e ) {
			$msg = 'Error: ' . $e->getMessage();
		}
		update_option( 'gwp_yt_check_msg', array( 'time' => time(), 'msg' => $msg ), false );
		delete_option( 'gwp_yt_checking' );
	}

	public static function ajax_make() {
		self::guard();
		$id = self::vid_param();
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => 'ID video tidak valid.' ) );
		}
		$r = self::queue( $id );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		self::refill();
		wp_send_json_success( array( 'rows' => self::ui_rows() ) );
	}

	public static function ajax_status() {
		self::guard();
		// Bantu WP-Cron berjalan selama admin menunggu (situs sepi pengunjung / di balik cache).
		$busy = false;
		foreach ( self::all() as $r ) {
			if ( in_array( $r['state'] ?? '', array( 'queued', 'step1', 'step2' ), true ) ) {
				$busy = true;
			}
		}
		if ( $busy ) {
			spawn_cron();
		}
		$run = (int) get_option( 'gwp_yt_checking' );
		$chk = $run && time() - $run < 5 * MINUTE_IN_SECONDS;
		if ( $run && ! $chk ) {
			delete_option( 'gwp_yt_checking' ); // macet > 5 menit.
		}
		$m = get_option( 'gwp_yt_check_msg' );
		wp_send_json_success( array(
			'rows'     => self::ui_rows(),
			'busy'     => $busy,
			'checking' => $chk,
			'message'  => $m ? wp_date( 'H:i', $m['time'] ) . ' — ' . $m['msg'] : '',
		) );
	}

	/** Editor menemukan nama field asli kotak "Video/Audio Embed" tema: simpan untuk draft berikutnya. */
	public static function ajax_learn_key() {
		self::guard();
		$key = isset( $_POST['key'] ) ? (string) wp_unslash( $_POST['key'] ) : ''; // phpcs:ignore
		if ( ! preg_match( '/^[A-Za-z0-9_-]{2,64}$/', $key ) ) {
			wp_send_json_error( array( 'message' => 'Nama field tidak didukung.' ) );
		}
		$o = get_option( GWP_Settings::OPTION, array() );
		$old_key = self::embed_key();
		$o['yt_embed_key'] = $key;
		update_option( GWP_Settings::OPTION, $o );
		delete_transient( 'gwp_yt_embed_key' );
		// Perbaiki draft YouTube yang terlanjur menyimpan ke field yang salah.
		$fixed = 0;
		if ( $old_key !== $key ) {
			$ids = get_posts( array( 'post_type' => 'post', 'post_status' => array( 'draft', 'pending', 'future', 'publish', 'private' ), 'meta_key' => '_gwp_yt_id', 'fields' => 'ids', 'posts_per_page' => 200 ) ); // phpcs:ignore
			foreach ( $ids as $pid ) {
				$vid = (string) get_post_meta( $pid, '_gwp_yt_id', true );
				if ( $vid && '' === trim( (string) get_post_meta( $pid, $key, true ) ) ) {
					update_post_meta( $pid, $key, self::embed_code( $vid, (string) get_post_meta( $pid, '_gwp_yt_title', true ) ) );
					delete_post_meta( $pid, $old_key );
					$fixed++;
				}
			}
		}
		self::flush_index();
		wp_send_json_success( array( 'key' => $key, 'fixed' => $fixed ) );
	}

	public static function ajax_forget() {
		self::guard();
		$id  = self::vid_param();
		if ( $id ) {
			self::ignore( $id );
		}
		wp_send_json_success( array( 'rows' => self::ui_rows() ) );
	}
}
