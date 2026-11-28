<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GWP_Ajax {

	public static function init() {
		add_action( 'wp_ajax_gwp_list_models', array( __CLASS__, 'list_models' ) );
		add_action( 'wp_ajax_gwp_check', array( __CLASS__, 'check' ) );
		add_action( 'wp_ajax_gwp_start', array( __CLASS__, 'start' ) );
		add_action( 'wp_ajax_gwp_poll', array( __CLASS__, 'poll' ) );
	}

	private static function guard( $cap = 'manage_options' ) {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( $cap ) ) {
			wp_send_json_error( array( 'message' => 'Akses ditolak.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
	}

	/** URL halaman sumber (dari kolom URL / item RSS), maks. 3, hanya http(s). */
	private static function source_urls() {
		$out = array();
		foreach ( (array) ( $_POST['source_urls'] ?? array() ) as $u ) { // phpcs:ignore
			$u = esc_url_raw( trim( wp_unslash( (string) $u ) ), array( 'http', 'https' ) );
			if ( $u && wp_parse_url( $u, PHP_URL_HOST ) && ! in_array( $u, $out, true ) ) {
				$out[] = $u;
			}
		}
		return array_slice( $out, 0, 3 );
	}

	/** Baris "Sumber:" dengan hyperlink rel="nofollow" ke halaman asli. */
	public static function source_line( $source, $urls, $language ) {
		$links = array();
		foreach ( array_values( $urls ) as $i => $u ) {
			$host  = preg_replace( '/^www\./i', '', (string) wp_parse_url( $u, PHP_URL_HOST ) );
			$label = ( 0 === $i && '' !== trim( (string) $source ) ) ? $source : $host;
			$links[] = '<a href="' . esc_url( $u ) . '" target="_blank" rel="nofollow noopener">' . esc_html( $label ) . '</a>';
		}
		return '<p><em>' . ( 'id' === $language ? 'Sumber' : 'Source' ) . ': ' . implode( ', ', $links ) . '</em></p>';
	}

	private static function text_param( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore
	}

	/** Teks dokumen: jangan pakai sanitize_textarea_field (memangkas tag/karakter), cukup unslash + buang kontrol. */
	private static function raw_doc( $key ) {
		$t = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore
		$t = wp_check_invalid_utf8( (string) $t, true );
		return preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $t );
	}

	public static function hash_text( $text ) {
		return md5( preg_replace( '/\s+/u', ' ', mb_strtolower( trim( $text ) ) ) );
	}

	/* ---------- Pengaturan: daftar model ---------- */
	public static function list_models() {
		self::guard( 'manage_options' );
		$models = ( isset( $_POST['provider'] ) && 'claude' === $_POST['provider'] ) ? GWP_Claude::list_models() : GWP_Gemini::list_models(); // phpcs:ignore
		if ( is_wp_error( $models ) ) {
			wp_send_json_error( array( 'message' => $models->get_error_message() ) );
		}
		wp_send_json_success( $models );
	}

	/* ---------- Cek duplikat ---------- */
	public static function check() {
		self::guard();
		$text = self::raw_doc( 'text' );
		$b64  = isset( $_POST['file_b64'] ) ? preg_replace( '/[^A-Za-z0-9+\/=]/', '', wp_unslash( $_POST['file_b64'] ) ) : ''; // phpcs:ignore
		$hash = $text ? self::hash_text( $text ) : md5( $b64 );
		$post = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;

		$matches = array();
		foreach ( (array) get_option( 'gwp_history', array() ) as $h ) {
			if ( $h['hash'] === $hash && (int) $h['post_id'] !== $post && get_post( $h['post_id'] ) && 'trash' !== get_post_status( $h['post_id'] ) ) {
				$matches[ $h['post_id'] ] = array(
					'title'  => get_the_title( $h['post_id'] ) ? get_the_title( $h['post_id'] ) : '(tanpa judul)',
					'status' => get_post_status( $h['post_id'] ),
					'link'   => get_edit_post_link( $h['post_id'], 'raw' ),
					'date'   => wp_date( 'd M Y', $h['time'] ),
				);
			}
		}
		wp_send_json_success( array( 'hash' => $hash, 'matches' => array_values( $matches ) ) );
	}

	/* ---------- Job latar belakang (menghindari timeout 524 Cloudflare) ---------- */

	public static function start() {
		self::guard();
		$task = isset( $_POST['task'] ) ? sanitize_key( $_POST['task'] ) : ''; // phpcs:ignore
		if ( ! in_array( $task, array( 'notes', 'generate' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Task tidak dikenal.' ) );
		}
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key untuk penyedia AI yang dipilih belum diisi. Buka Pengaturan → ' . GWP_Settings::menu_title() . '.' ) );
		}

		$job = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'gwp_job_' . $job, array( 'status' => 'running', 'user' => get_current_user_id(), 'started' => time() ), HOUR_IN_SECONDS );

		self::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );

		// --- Mulai sini browser sudah menerima jawaban; proses lanjut di server. ---
		try {
			$result = 'notes' === $task ? self::do_notes() : self::do_generate();
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() );
		}

		$state = is_wp_error( $result )
			? array( 'status' => 'error', 'message' => $result->get_error_message() )
			: array( 'status' => 'done', 'data' => $result );
		$state['user'] = get_current_user_id();
		set_transient( 'gwp_job_' . $job, $state, HOUR_IN_SECONDS );
		exit;
	}

	public static function poll() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		$job   = isset( $_POST['job'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( wp_unslash( $_POST['job'] ) ) ) : ''; // phpcs:ignore
		$state = $job ? get_transient( 'gwp_job_' . $job ) : false;
		if ( ! $state || (int) $state['user'] !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => 'Proses tidak ditemukan atau sudah kedaluwarsa. Coba ulangi.' ) );
		}
		if ( 'running' === $state['status'] ) {
			wp_send_json_success( array( 'status' => 'running', 'elapsed' => time() - (int) $state['started'] ) );
		}
		delete_transient( 'gwp_job_' . $job );
		if ( 'error' === $state['status'] ) {
			wp_send_json_success( array( 'status' => 'error', 'message' => $state['message'] ) );
		}
		wp_send_json_success( array( 'status' => 'done', 'data' => $state['data'] ) );
	}

	/** Kirim JSON ke browser, tutup koneksi, tapi biarkan PHP tetap berjalan. */
	/**
	 * Ubah waktu embargo menjadi waktu di zona situs.
	 * Utama: ISO 8601 dari AI (dengan offset). Cadangan: baca teks embargo (WIB/WITA/WIT/GMT, bulan Indonesia).
	 *
	 * @return array|null {ts, aa, mm, jj, hh, mn, label, utc, future, assumed}
	 */
	public static function parse_embargo( $iso, $text, $assumed = false ) {
		$iso  = trim( $iso );
		$text = trim( $text );
		if ( '' === $iso && '' === $text ) {
			return null;
		}
		$dt = null;
		if ( '' !== $iso ) {
			$has_tz = (bool) preg_match( '/(Z|[+-]\d{2}:?\d{2})$/i', $iso );
			try {
				$dt = new DateTimeImmutable( $iso, $has_tz ? null : new DateTimeZone( '+07:00' ) );
			} catch ( \Exception $e ) {
				$dt = null;
			}
			if ( $dt && ! $has_tz ) {
				$assumed = true;
			}
		}
		if ( ! $dt && '' !== $text ) {
			$dt = self::parse_embargo_text( $text, $assumed );
		}
		if ( ! $dt ) {
			return null;
		}
		$ts = $dt->getTimestamp();
		// Tahun keliru / bukan embargo sungguhan.
		if ( $ts < time() - 120 * DAY_IN_SECONDS || $ts > time() + 400 * DAY_IN_SECONDS ) {
			return null;
		}
		$local = $dt->setTimezone( wp_timezone() );
		return array(
			'ts'      => $ts,
			'aa'      => $local->format( 'Y' ),
			'mm'      => $local->format( 'm' ),
			'jj'      => $local->format( 'd' ),
			'hh'      => $local->format( 'H' ),
			'mn'      => $local->format( 'i' ),
			'label'   => wp_date( 'j F Y, H:i', $ts ) . ' ' . self::tz_label( $local ),
			'source'  => $dt->format( 'j M Y H:i' ) . ' UTC' . $dt->format( 'P' ),
			'future'  => $ts > time(),
			'assumed' => (bool) $assumed,
		);
	}

	private static function tz_label( $dt ) {
		$map = array( '+07:00' => 'WIB', '+08:00' => 'WITA', '+09:00' => 'WIT' );
		$off = $dt->format( 'P' );
		return $map[ $off ] ?? 'UTC' . $off;
	}

	private static function parse_embargo_text( $text, &$assumed ) {
		$t = strtolower( $text );
		$t = strtr( $t, array(
			'januari' => 'january', 'februari' => 'february', 'maret' => 'march', 'mei' => 'may', 'juni' => 'june',
			'juli' => 'july', 'agustus' => 'august', 'oktober' => 'october', 'desember' => 'december',
			'agu' => 'aug', 'okt' => 'oct', 'des' => 'dec', 'pukul' => ' ', 'jam' => ' ', 'tanggal' => ' ',
		) );
		$t = preg_replace( '/\b(senin|selasa|rabu|kamis|jumat|jum\'at|sabtu|minggu|monday|tuesday|wednesday|thursday|friday|saturday|sunday),?/', ' ', $t );
		$t = preg_replace( '/(\d{1,2})[.](\d{2})/', '$1:$2', $t ); // 23.00 → 23:00
		$tz = '+07:00';
		$found_tz = false;
		foreach ( array( 'wita' => '+08:00', 'wib' => '+07:00', 'wit' => '+09:00', 'gmt' => '+00:00', 'utc' => '+00:00', 'sgt' => '+08:00', 'jst' => '+09:00' ) as $k => $v ) {
			if ( preg_match( '/\b' . $k . '\s*([+-]\s*\d{1,2})?\b/', $t, $m ) ) {
				$tz = $v;
				if ( ! empty( $m[1] ) && in_array( $k, array( 'gmt', 'utc' ), true ) ) {
					$h  = (int) str_replace( ' ', '', $m[1] );
					$tz = sprintf( '%s%02d:00', $h < 0 ? '-' : '+', abs( $h ) );
				}
				$found_tz = true;
				$t = preg_replace( '/\b' . $k . '\s*([+-]\s*\d{1,2})?\b/', ' ', $t );
				break;
			}
		}
		$t = preg_replace( '/embargo(ed)?|under|until|hingga|sampai|not for release before|hold|for release|untuk disiarkan|dipublikasikan|pada|on|at|:$/', ' ', $t );
		$t = trim( preg_replace( '/\s+/', ' ', $t ), " ,:-" );
		try {
			$dt = new DateTimeImmutable( $t, new DateTimeZone( $tz ) );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( ! $found_tz ) {
			$assumed = true;
		}
		return $dt;
	}

	public static function respond_and_continue( $payload ) {
		ignore_user_abort( true );
		$out = wp_json_encode( $payload );

		if ( function_exists( 'session_write_close' ) ) {
			@session_write_close(); // phpcs:ignore
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Encoding: none' );
			header( 'Content-Length: ' . strlen( $out ) );
			header( 'Connection: close' );
			header( 'X-Accel-Buffering: no' );
		}
		echo $out; // phpcs:ignore
		flush();

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request(); // PHP-FPM (Nginx/Apache).
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request(); // LiteSpeed (banyak hosting Indonesia).
		}
	}

	/* ---------- Chunking: catatan fakta per bagian ---------- */
	public static function do_notes() {
		$chunk = self::raw_doc( 'chunk' );
		$idx   = (int) ( $_POST['index'] ?? 0 ); // phpcs:ignore
		$total = (int) ( $_POST['total'] ?? 1 ); // phpcs:ignore
		if ( '' === trim( $chunk ) ) {
			return new WP_Error( 'gwp_empty', 'Bagian dokumen kosong.' );
		}
		$system = 'Kamu asisten riset. Tugasmu membuat catatan fakta dari potongan dokumen. Tulis dalam bentuk poin-poin ringkas. Pertahankan PERSIS semua nama, judul, tanggal, harga, angka, spesifikasi, dan kutipan penting (tandai kutipan dengan tanda petik dan sebut siapa yang mengatakan). Jangan menambah informasi yang tidak ada di teks. Jika ada EMBARGO atau larangan publikasi sebelum waktu tertentu, tulis di poin pertama: "EMBARGO: <tanggal, jam, zona waktu persis>". Jangan menulis pembuka atau penutup.';
		$parts  = array( array( 'text' => sprintf( "Potongan %d dari %d:\n\n%s", $idx + 1, $total, $chunk ) ) );
		$out    = GWP_AI::generate( $parts, $system, null, 0.2 );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return array( 'notes' => $out );
	}

	/* ---------- Generate artikel ---------- */
	public static function do_generate() {
		$o = GWP_Settings::get();

		$text      = self::raw_doc( 'text' );
		$is_notes  = ! empty( $_POST['is_notes'] ); // phpcs:ignore
		$b64       = isset( $_POST['file_b64'] ) ? preg_replace( '/[^A-Za-z0-9+\/=]/', '', wp_unslash( $_POST['file_b64'] ) ) : ''; // phpcs:ignore
		$mime      = 'application/pdf';
		$language  = in_array( $_POST['language'] ?? '', array( 'id', 'en' ), true ) ? $_POST['language'] : $o['language']; // phpcs:ignore
		$tone      = in_array( $_POST['tone'] ?? '', array( 'santai', 'formal', 'netral' ), true ) ? $_POST['tone'] : $o['tone']; // phpcs:ignore
		$length    = in_array( $_POST['length'] ?? '', array( 'pendek', 'sedang', 'panjang' ), true ) ? $_POST['length'] : $o['length']; // phpcs:ignore
		$source    = self::text_param( 'source' );
		$opinion   = self::text_param( 'opinion' );
		$extra     = self::text_param( 'instructions' );

		if ( '' === trim( $text ) && '' === $b64 ) {
			return new WP_Error( 'gwp_empty', 'Tidak ada isi dokumen yang bisa diproses.' );
		}

		$words = array( 'pendek' => '350–450', 'sedang' => '600–800', 'panjang' => '1000–1300' );
		$lang  = 'id' === $language ? 'Bahasa Indonesia' : 'English';

		$rules = array(
			"Tulis ulang (parafrase) sumber menjadi artikel baru dengan struktur dan kalimatmu sendiri. Jangan menyalin kalimat sumber; kutipan langsung hanya untuk pernyataan narasumber dan maksimal 1–2 kutipan pendek.",
			"Pertahankan fakta persis: nama, judul, tanggal, harga, spesifikasi, angka. Jangan menambah fakta, rumor, atau angka yang tidak ada di sumber.",
			"Susun ulang sudut pandang untuk pembaca " . GWP_Settings::brand() . ": buka dengan hal yang paling menarik bagi pembaca Indonesia, lalu konteks, lalu detail. Kalau ada info harga/rilis untuk Indonesia di sumber, tonjolkan.",
			"Sumber bisa berbahasa Jepang, Korea, Mandarin, Inggris, atau bahasa lain: tulis SELURUH hasil (title, content_html, excerpt, meta_description, focus_keyword) dalam {$lang}. Terjemahkan maknanya secara alami, bukan kata per kata. Untuk judul karya (anime, manga, drama, film, lagu, album, game) dan nama grup/brand pakai nama resmi internasional (Inggris) bila ada; bila tidak ada, pakai romanisasi (romaji untuk Jepang, romanisasi resmi/yang umum dipakai fans untuk Korea, pinyin untuk Mandarin). Tulis judul aslinya dalam kurung sekali saja bila membantu. Nama orang ditulis dalam huruf Latin sesuai ejaan resmi/umum. Tags memakai huruf Latin, bukan huruf Jepang/Korea/Mandarin.",
			"JANGAN mengarang pengalaman pribadi, hands-on, atau opini seolah-olah penulis sudah mencoba produk/menonton/memainkan sesuatu.",
			"Format content_html hanya memakai tag: <p>, <h2>, <h3>, <ul>, <ol>, <li>, <strong>, <em>, <blockquote>, <a>. Jangan menulis <h1> dan jangan mengulang judul di dalam konten.",
			"title: judul menarik dan jelas, maksimal ±65 karakter, tanpa clickbait.",
			"image_query: 2–6 kata BAHASA INGGRIS untuk mencari foto yang relevan (nama produk/judul/franchise resmi + jenis gambar, misalnya 'Nintendo Switch 2 console' atau 'Gundam GQuuuuuuX key visual'). image_alt: deskripsi singkat gambar dalam bahasa artikel untuk teks alt, mengandung focus_keyword bila wajar.",
			"excerpt: 1–2 kalimat ringkasan. meta_description: 140–155 karakter, mengandung focus_keyword. focus_keyword: 2–4 kata yang paling mungkin dicari orang. tags: 3–8 tag singkat (nama produk, franchise, perusahaan, kategori).",
		);
		$ai_opinion = ! $opinion && $o['opinion_ai'] && ! empty( $_POST['ai_opinion'] ); // phpcs:ignore
		if ( $o['opinion_slots'] ) {
			$rules[] = $ai_opinion || $opinion
				? 'Sisipkan maksimal 1 paragraf penanda, hanya bila relevan, persis dengan format <p><strong>[TAMBAHKAN: deskripsi singkat, misalnya foto/kesan hands-on atau pengalaman langsung penulis]</strong></p>.'
				: 'Sisipkan 1–3 paragraf penanda di tempat yang relevan, persis dengan format <p><strong>[TAMBAHKAN: deskripsi singkat apa yang perlu ditulis penulis, misalnya kesan pribadi, perbandingan dengan produk/seri sebelumnya, atau foto hands-on]</strong></p>. Penanda ini akan diisi manusia sebelum terbit.';
		}
		if ( $ai_opinion ) {
			$rules[] = 'Tutup artikel dengan subjudul <h2>' . GWP_Settings::opinion_heading() . '</h2> berisi 2–3 paragraf analisis redaksi: apa artinya bagi pembaca/pembeli di Indonesia, hal yang menarik, potensi kekurangan atau hal yang perlu ditunggu (misalnya harga, ketersediaan, garansi resmi), dan cocok untuk siapa. Boleh tegas dan punya sikap, tapi dasarkan pada fakta di sumber. JANGAN mengaku sudah mencoba, memegang, menonton, atau memainkan sesuatu. Jika menyebut fakta dari luar sumber (misalnya perbandingan dengan produk/seri sebelumnya atau harga pesaing), tandai klaim itu dengan format [CEK: klaim] agar diverifikasi penulis.';
		}
		if ( $opinion ) {
			$rules[] = 'Penulis memberikan CATATAN/OPINI PRIBADI. Masukkan ke artikel sebagai sudut pandang penulis (misalnya di bagian "' . GWP_Settings::opinion_heading() . '" atau dirangkai di paragraf yang relevan). Rapikan bahasanya, tapi jangan mengubah sikap, penilaian, atau klaimnya, dan jangan menambah opini baru.';
		}

		// Sumber gabungan dari Kotak Masuk (isi email + lampiran + file tambahan).
		if ( ! empty( $_POST['multi_source'] ) ) { // phpcs:ignore
			$rules[] = 'Sumber terdiri dari beberapa bagian bertanda "=== ... ===" (isi email, lampiran, file dari link cloud). Isi email bisa saja hanya pemberitahuan atau ringkasan: utamakan detail dari lampiran/dokumen, dan gunakan isi email untuk melengkapi. Bila ada info yang bertentangan, ikuti dokumen resmi (lampiran).';
		}
		$rules[] = 'Abaikan bagian basa-basi email/press release: salam, permintaan publikasi, kontak PR/media, "about the company" yang panjang, disclaimer, dan catatan untuk editor, kecuali relevan bagi pembaca.';
		$source_auto = ! empty( $_POST['source_auto'] ); // phpcs:ignore
		if ( $source_auto ) {
			$rules[] = 'source_company: nama resmi perusahaan/brand yang mengeluarkan press release ini, sesuai penulisan di dokumen (misalnya "Samsung Electronics Indonesia", "Bandai Namco Entertainment Asia"). Jika rilis dikirim agensi PR atas nama brand, tulis nama brand-nya. Jika tidak jelas, isi string kosong.';
		}
		$rules[] = 'embargo: periksa SELURUH sumber (body email, lampiran, catatan) untuk embargo/larangan publikasi sebelum waktu tertentu (mis. "EMBARGO", "Under embargo until", "Not for release before", "Hold until", "Untuk disiarkan/dipublikasikan pada", "Embargoed: …"). Jika ada, isi dengan tanggal, jam, dan zona waktunya persis seperti di sumber (misalnya "20 November 2026, 23:00 WIB"); jika tidak ada, isi string kosong. Tanggal acara/peluncuran biasa BUKAN embargo.';
		$rules[] = 'embargo_iso: bila embargo ada, tulis waktunya dalam format ISO 8601 LENGKAP DENGAN offset zona waktu sumber, mis. "2026-11-20T23:00:00+07:00". Konversi zona: WIB=+07:00, WITA=+08:00, WIT=+09:00, GMT/UTC=+00:00, SGT/MYT/HKT/PHT=+08:00, JST/KST=+09:00, ICT=+07:00, IST=+05:30, CET=+01:00 (CEST musim panas +02:00), BST=+01:00, ET=-05:00 (EDT -04:00), PT=-08:00 (PDT -07:00), AEDT=+11:00. Bila tahun tidak disebut, pakai tahun terdekat ke depan dari tanggal hari ini. Bila hanya tanggal tanpa jam, pakai 00:00. Bila zona tidak disebut, pakai +07:00 dan isi embargo_tz_assumed=true. Tidak ada embargo → string kosong.';

		$video_ids = array();
		foreach ( (array) ( $_POST['video_ids'] ?? array() ) as $v ) { // phpcs:ignore
			if ( preg_match( '/^[A-Za-z0-9_-]{11}$/', (string) $v ) ) {
				$video_ids[] = (string) $v;
			}
		}
		$video_ids = array_slice( array_unique( $video_ids ), 0, 10 );
		if ( $video_ids ) {
			$rules[] = 'Sumber menyertakan video YouTube dengan ID: ' . implode( ', ', $video_ids ) . '. Sisipkan setiap video tepat satu kali sebagai paragraf tersendiri dengan format persis <p>[VIDEO:ID]</p> di tempat paling relevan (misalnya setelah paragraf yang membahas trailer/pengumuman). Jangan menulis URL atau tag iframe sendiri.';
		}

		$cats = GWP_YouTube::categories();
		if ( $cats ) {
			$rules[] = 'category_ids: pilih 1–2 ID kategori yang PALING sesuai dengan bahasan artikel, HANYA dari daftar KATEGORI SITUS yang diberikan (utamakan subkategori yang spesifik bila ada). Jangan mengarang ID.';
		}
		$tag_hint = GWP_YouTube::popular_tags( 120 );
		if ( $tag_hint ) {
			$rules[] = 'Untuk tags, UTAMAKAN tag yang sudah ada di situs (daftar TAG YANG SUDAH ADA) dengan ejaan persis sama bila cocok.';
		}

		$system = GWP_Settings::style_prompt() . "\n\nATURAN:\n- " . implode( "\n- ", $rules );

		$catlst = array();
		foreach ( $cats as $cid => $cname ) {
			$catlst[] = $cid . ': ' . $cname;
		}
		$brief  = "Bahasa artikel: {$lang}\nGaya: {$tone}\nPanjang target: {$words[$length]} kata\n";
		$brief .= 'Tanggal & jam sekarang: ' . wp_date( 'Y-m-d H:i' ) . ' (' . wp_timezone_string() . ', UTC' . wp_date( 'P' ) . ")\n";
		$brief .= $source ? "Sumber asli: {$source}\n" : '';
		$brief .= $extra ? "Instruksi tambahan: {$extra}\n" : '';
		$brief .= $catlst ? "\nKATEGORI SITUS (ID: nama):\n" . implode( "\n", $catlst ) . "\n" : '';
		$brief .= $tag_hint ? "\nTAG YANG SUDAH ADA DI SITUS:\n" . implode( ', ', $tag_hint ) . "\n" : '';
		$brief .= $opinion ? "\nCATATAN/OPINI PRIBADI PENULIS:\n{$opinion}\n" : '';
		$brief .= $is_notes ? "\nBerikut CATATAN FAKTA yang sudah diringkas dari dokumen sumber yang panjang:\n" : "\nDOKUMEN SUMBER:\n";

		$parts = array( array( 'text' => $brief ) );
		if ( $text ) {
			$parts[] = array( 'text' => $text );
		}
		if ( $b64 ) { // PDF hasil scan (bisa bersamaan dengan teks dari sumber lain).
			$parts[] = array( 'text' => $text ? "\n=== DOKUMEN PDF HASIL SCAN ===" : '' );
			$parts[] = array( 'inline_data' => array( 'mime_type' => $mime, 'data' => $b64 ) );
		}
		$parts = array_values( array_filter( $parts, function ( $pt ) {
			return ! isset( $pt['text'] ) || '' !== $pt['text'];
		} ) );

		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'title'            => array( 'type' => 'STRING' ),
				'content_html'     => array( 'type' => 'STRING' ),
				'excerpt'          => array( 'type' => 'STRING' ),
				'meta_description' => array( 'type' => 'STRING' ),
				'focus_keyword'    => array( 'type' => 'STRING' ),
				'tags'             => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
				'image_query'      => array( 'type' => 'STRING' ),
				'image_alt'        => array( 'type' => 'STRING' ),
				'category_ids'     => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'INTEGER' ) ),
				'embargo'          => array( 'type' => 'STRING' ),
				'embargo_iso'      => array( 'type' => 'STRING' ),
				'embargo_tz_assumed' => array( 'type' => 'BOOLEAN' ),
				'source_company'   => array( 'type' => 'STRING' ),
			),
			'required'         => array( 'title', 'content_html', 'excerpt', 'meta_description', 'focus_keyword', 'tags', 'image_query', 'image_alt', 'embargo', 'category_ids' ),
			'propertyOrdering' => array( 'title', 'content_html', 'excerpt', 'meta_description', 'focus_keyword', 'tags', 'image_query', 'image_alt', 'embargo', 'category_ids' ),
		);

		$res = GWP_AI::generate_json( $parts, $system, $schema );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$content = wp_kses_post( (string) ( $res['content_html'] ?? '' ) );
		$source_company = $source_auto ? trim( sanitize_text_field( $res['source_company'] ?? '' ) ) : '';
		if ( $source_company ) {
			$source = 'Press release ' . $source_company;
			// Perbaiki nama perusahaan kontak yang ditambahkan otomatis dari rilis ini.
			$inbox_id = isset( $_POST['inbox_id'] ) ? (int) $_POST['inbox_id'] : 0; // phpcs:ignore
			if ( $inbox_id && class_exists( 'GWP_Mailer' ) && 'gwp_inbox' === get_post_type( $inbox_id ) ) {
				$reply = (string) get_post_meta( $inbox_id, '_gwp_reply_to', true );
				GWP_Mailer::update_auto_company( $reply ? $reply : (string) get_post_meta( $inbox_id, '_gwp_from', true ), $source_company );
			}
		}
		$src_urls = self::source_urls();
		if ( $o['credit_source'] || $src_urls ) {
			$content .= $src_urls
				? "\n" . self::source_line( $source, $src_urls, $language )
				: ( $source
					? "\n<p><em>" . ( 'id' === $language ? 'Sumber' : 'Source' ) . ': ' . esc_html( $source ) . '</em></p>'
					: "\n<p><strong>[TAMBAHKAN: sumber]</strong></p>" );
		}

		$tags = array();
		foreach ( (array) ( $res['tags'] ?? array() ) as $t ) {
			foreach ( explode( ',', sanitize_text_field( $t ) ) as $piece ) {
				$piece = trim( $piece );
				if ( '' !== $piece && ! in_array( $piece, $tags, true ) ) {
					$tags[] = $piece;
				}
			}
		}
		$tags = array_slice( $tags, 0, 10 );

		$category_ids = array();
		foreach ( (array) ( $res['category_ids'] ?? array() ) as $c ) {
			$c = (int) $c;
			if ( isset( $cats[ $c ] ) && ! in_array( $c, $category_ids, true ) ) {
				$category_ids[] = $c;
			}
		}
		$category_ids = array_slice( $category_ids, 0, 3 );
		$category_names = array();
		foreach ( $category_ids as $c ) {
			$category_names[] = $cats[ $c ];
		}

		return array(
			'title'            => sanitize_text_field( $res['title'] ?? '' ),
			'content'          => $content,
			'excerpt'          => sanitize_textarea_field( $res['excerpt'] ?? '' ),
			'meta_description' => sanitize_text_field( $res['meta_description'] ?? '' ),
			'focus_keyword'    => sanitize_text_field( $res['focus_keyword'] ?? '' ),
			'tags'             => array_values( $tags ),
			'image_query'      => sanitize_text_field( $res['image_query'] ?? '' ),
			'image_alt'        => sanitize_text_field( $res['image_alt'] ?? '' ),
			'embargo'          => sanitize_text_field( $res['embargo'] ?? '' ),
			'embargo_info'     => self::parse_embargo( (string) ( $res['embargo_iso'] ?? '' ), (string) ( $res['embargo'] ?? '' ), ! empty( $res['embargo_tz_assumed'] ) ),
			'source'           => $source,
			'source_company'   => $source_company,
			'category_ids'     => $category_ids,
			'category_names'   => $category_names,
			'video_ids'        => $video_ids,
			'opinion_heading'  => GWP_Settings::opinion_heading(),
			'provider_note'    => GWP_AI::$note,
			'ai_opinion'       => $ai_opinion,
			'auto_draft'       => (bool) $o['auto_draft'],
		);
	}
}
