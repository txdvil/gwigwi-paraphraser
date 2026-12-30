<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GWP_Ajax {

	/** Di bawah jumlah kata ini sumber dianggap tipis (±250 kata; teks Jepang/Korea: 2 karakter ≈ 1 kata). */
	const THIN_SOURCE_WORDS = 250;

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

	/** Subjudul bagian opini AI: judul tetap, atau (mode otomatis) teks <h2> terakhir di artikel. */
	private static function closing_heading( $content, $ai_opinion ) {
		if ( ! GWP_Settings::opinion_auto() ) {
			return GWP_Settings::opinion_heading();
		}
		if ( $ai_opinion && preg_match_all( '#<h2[^>]*>(.*?)</h2>#is', (string) $content, $m ) ) {
			return trim( wp_strip_all_tags( end( $m[1] ) ) );
		}
		return '';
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
		if ( ! in_array( $task, array( 'notes', 'generate', 'fetch_url' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Task tidak dikenal.' ) );
		}
		$fetch_url = '';
		if ( 'fetch_url' === $task ) {
			$fetch_url = GWP_Url::clean_url( wp_unslash( $_POST['url'] ?? '' ) ); // phpcs:ignore
			if ( ! $fetch_url ) {
				wp_send_json_error( array( 'message' => 'URL tidak valid.' ) );
			}
		} elseif ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key untuk penyedia AI yang dipilih belum diisi. Buka Pengaturan → ' . GWP_Settings::menu_title() . '.' ) );
		}

		$job = strtolower( wp_generate_password( 20, false, false ) );
		self::job_set( $job, array( 'status' => 'running', 'user' => get_current_user_id(), 'started' => time() ) );

		self::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );

		// --- Mulai sini browser sudah menerima jawaban; proses lanjut di server. ---
		@set_time_limit( 900 ); // phpcs:ignore — parafrase + baca halaman + gambar bisa beberapa menit
		$finished = false;
		$uid      = get_current_user_id();
		// Proses terhenti di tengah jalan (fatal error / batas waktu PHP): catat sebagai error, jangan "running" selamanya.
		register_shutdown_function( function () use ( &$finished, $job, $uid ) {
			if ( $finished ) {
				return;
			}
			$e   = error_get_last();
			$msg = 'Proses di server terhenti sebelum selesai' . ( $e && in_array( $e['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ? ' (' . mb_strimwidth( $e['message'], 0, 200, '…' ) . ')' : ' (kemungkinan batas waktu PHP/server)' ) . '. Coba ulangi.';
			self::job_set( $job, array( 'status' => 'error', 'message' => $msg, 'user' => $uid ) );
		} );
		try {
			if ( 'fetch_url' === $task ) {
				$result = GWP_Url::fetch_full( $fetch_url, ! empty( $_POST['no_ai'] ) ); // phpcs:ignore
			} else {
				$result = 'notes' === $task ? self::do_notes() : self::do_generate();
			}
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() );
		}

		// Simpan hasil parafrase langsung sebagai draft di server, agar tetap jadi walau browser terputus.
		if ( 'generate' === $task && is_array( $result ) ) {
			$saved = self::server_save( (int) ( $_POST['post_id'] ?? 0 ), $result ); // phpcs:ignore
			if ( $saved ) {
				$result['server_saved'] = $saved;
			}
		}
		$state = is_wp_error( $result )
			? array( 'status' => 'error', 'message' => $result->get_error_message() )
			: array( 'status' => 'done', 'data' => $result );
		$state['user'] = get_current_user_id();
		self::job_set( $job, $state );
		$finished = true;
		exit;
	}

	public static function poll() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		$job   = isset( $_POST['job'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( wp_unslash( $_POST['job'] ) ) ) : ''; // phpcs:ignore
		$state = $job ? self::job_get( $job ) : false;
		if ( ! $state || (int) $state['user'] !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => 'Proses tidak ditemukan atau sudah kedaluwarsa. Coba ulangi.' ) );
		}
		if ( 'running' === $state['status'] ) {
			$elapsed = time() - (int) $state['started'];
			if ( $elapsed > 16 * MINUTE_IN_SECONDS ) { // proses dibunuh server tanpa sempat mencatat error
				wp_send_json_success( array( 'status' => 'error', 'message' => 'Proses di server berhenti tanpa hasil (lebih dari 15 menit). Kemungkinan dihentikan batas waktu PHP/server. Coba ulangi.' ) );
			}
			wp_send_json_success( array( 'status' => 'running', 'elapsed' => $elapsed, 'step' => (string) ( $state['step'] ?? '' ) ) );
		}
		if ( 'done' === $state['status'] && ! empty( $state['data']['server_saved'] ) && class_exists( 'GWP_Ready' ) ) {
			GWP_Ready::mark_seen( array( (int) $state['data']['server_saved'] ) ); // browser menerima hasil: tak perlu notifikasi
		}
		// Hasil TIDAK dihapus saat diambil: bila jawaban ini gagal sampai ke browser (jaringan putus, laptop tidur),
		// polling berikutnya tetap mendapat hasil yang sama. Transient habis sendiri setelah 1 jam.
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

	/* ---------- Status proses latar: disimpan di database, bukan transient ----------
	 * Transient ikut hilang bila cache objek (Redis/Memcached/LiteSpeed) di-flush atau penuh,
	 * misalnya saat plugin cache membersihkan cache ketika draft disimpan. Akibatnya polling
	 * mendapat "Proses tidak ditemukan". Option di database tetap ada walau cache dibersihkan.
	 */
	const JOB_TTL = HOUR_IN_SECONDS;

	public static function job_set( $job, $state ) {
		$job = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $job ) );
		if ( '' === $job ) {
			return;
		}
		$state['exp'] = time() + self::JOB_TTL;
		$name         = 'gwp_job_' . $job;
		if ( false === add_option( $name, $state, '', 'no' ) ) {
			update_option( $name, $state, 'no' );
		}
		wp_cache_delete( $name, 'options' );
		if ( 1 === wp_rand( 1, 25 ) ) {
			self::job_cleanup();
		}
	}

	public static function job_get( $job ) {
		global $wpdb;
		$job = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $job ) );
		if ( '' === $job ) {
			return false;
		}
		$name = 'gwp_job_' . $job;
		// Baca langsung dari tabel: cache objek bisa basi atau sudah di-flush.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore
		if ( null === $raw ) {
			$old = get_transient( $name ); // proses lama yang dimulai sebelum update plugin
			return is_array( $old ) ? $old : false;
		}
		$state = maybe_unserialize( $raw );
		if ( ! is_array( $state ) || ( ! empty( $state['exp'] ) && (int) $state['exp'] < time() ) ) {
			return false;
		}
		return $state;
	}

	/** Hapus status proses yang sudah lewat 1 jam. */
	public static function job_cleanup() {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'gwp\\_job\\_%' LIMIT 500" ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			$st = maybe_unserialize( $r->option_value );
			if ( ! is_array( $st ) || empty( $st['exp'] ) || (int) $st['exp'] < time() ) {
				delete_option( $r->option_name );
			}
		}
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
		GWP_Usage::$step = 'catatan';
		$out    = GWP_AI::helper( 'generate', $parts, $system, null, 0.2 );
		GWP_Usage::$step = '';
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return array( 'notes' => $out );
	}

	/* ---------- SEO on-page (aturan Rank Math / Yoast) ---------- */

	/**
	 * Aturan judul yang memancing klik tanpa menipu. Disusun dari pola judul media hiburan/pop culture Indonesia
	 * (Kompas Hype, CNN Indonesia Hiburan, IDN Times Hype, KapanLagi, Tribunnews Seleb, Gamebrott, Desember 2026).
	 */
	public static function headline_rules() {
		return 'ATURAN JUDUL (mengalahkan larangan "clickbait" di gaya bahasa; yang dilarang hanya judul MENIPU):'
			. "\n  • Judul harus membuat orang penasaran dan ingin membuka artikel, bukan sekadar label pengumuman. Hindari pola datar \"<Nama> Hadir/Rilis/Tayang/Ungkap <hal>\" atau \"<Topik>: <A> dan <B>\" tanpa kait."
			. "\n  • Pakai struktur dua bagian dipisah koma bila cocok: [fakta utama paling menarik], [kait] — kait berupa detail mengejutkan/spesifik (angka, nama besar, harga, \"ternyata\", \"justru\", \"pertama kali\"), alasan yang ditahan (\"Ini Alasannya\", \"Ini Bedanya\", \"Ada Apa?\", \"Kenapa?\"), dampak ke pembaca (\"Bisa Dibeli dari Indonesia?\", \"Cek Jadwalnya\", \"Apakah Device-mu Kuat?\"), atau reaksi (\"Fans Heboh\", \"Netizen Terbelah\", \"Bikin Nostalgia\")."
			. "\n  • Pilih SATU detail paling unik dari sumber sebagai umpan (nama tamu kejutan, harga fantastis, jumlah, rekor, kolaborasi tak terduga, konflik, kutipan tajam). Kutipan narasumber yang menarik boleh jadi judul: \"Nama: kutipan singkat\"."
			. "\n  • Boleh bentuk pertanyaan atau angka listicle (\"5 Fakta …\", \"7 Hal yang …\") bila isi mendukung. Konteks waktu/acara di depan boleh: \"Jelang …, …\", \"Usai …, …\"."
			. "\n  • Kata kerja aktif dan emosional secukupnya: terungkap, bocorkan, akhirnya, resmi, kembali, diburu, ramai disorot, bikin penasaran. Maksimal satu tanda seru, tanpa HURUF KAPITAL semua, tanpa emoji."
			. "\n  • JUJUR: setiap klaim dan kait di judul harus dijawab di artikel (terutama di 2–3 paragraf awal). Jangan menyiratkan hal yang tidak terjadi, jangan membesar-besarkan (\"heboh\" hanya bila memang ada reaksi), jangan menyembunyikan fakta pokok yang membuat judul jadi menyesatkan."
			. "\n  • Panjang 55–90 karakter. Nama/franchise utama tetap muncul di judul agar mudah dicari.";
	}

	/**
	 * Aturan "answer-first" / answer capsule (SEO + GEO): paragraf dan bagian yang tetap utuh
	 * bila dikutip terpisah oleh Google AI Overviews, ChatGPT Search, Claude, atau Perplexity.
	 *
	 * @param bool $lead      Tambah aturan paragraf pembuka (berita/rilis).
	 * @param bool $key_facts Tambah kotak "Info Penting" bila fakta keras cukup banyak.
	 */
	public static function geo_rules( $lead = true, $key_facts = false ) {
		$r = array();
		if ( $lead ) {
			$r[] = 'PARAGRAF PEMBUKA (answer-first): 2–3 kalimat yang langsung menjawab inti berita — apa, siapa, kapan, di mana, dan satu fakta terpenting (harga/tanggal/platform) bila ada. Paragraf ini harus tetap jelas bila dibaca terpisah dari judul: sebut nama produk/judul/tokoh secara lengkap, jangan memakai "ini", "tersebut", atau "game ini" tanpa menyebut namanya lebih dulu. Tetap enak dibaca manusia dan menarik, bukan kalimat kaku untuk bot.';
		}
		$r[] = 'BAGIAN MANDIRI: kalimat pertama di bawah setiap <h2> menjawab isi subjudul itu secara langsung dan menyebut subjeknya dengan nama, supaya bagian itu tetap bermakna bila dikutip sendirian oleh mesin pencari atau AI. Subjudul deskriptif (mis. "Harga dan Tanggal Rilis Pokémon Legends Z-A di Indonesia"), bukan label kosong seperti "Detail" atau "Lainnya".';
		if ( $key_facts ) {
			$r[] = 'INFO PENTING: bila sumber memuat minimal 3 fakta keras (tanggal rilis/acara, harga, platform, lokasi/venue, durasi, spesifikasi, cara beli), tulis satu bagian <h2>Info Penting</h2> berisi <ul> 3–6 butir singkat "Label: nilai" (mis. "<li><strong>Tanggal rilis:</strong> 12 Maret 2027</li>"), ditaruh setelah 2–3 paragraf pembuka. Hanya fakta yang ada di sumber, tanpa [CEK]. Bila fakta keras kurang dari 3, JANGAN menulis bagian ini.';
		}
		return $r;
	}

	/** Aturan focus keyword yang dinilai Rank Math & Yoast: kata yang PERSIS sama di judul, meta, URL, awal konten, subjudul. */
	public static function seo_rules() {
		return array(
			'focus_keyword (TENTUKAN PALING DULU): 2–4 kata dalam bahasa artikel yang paling mungkin diketik orang di Google untuk topik ini (biasanya nama produk/judul/franchise + kata kuncinya, misalnya "buku seni Pokémon" atau "jadwal tayang Frieren season 2"). Setelah dipilih, tulis frasa itu PERSIS SAMA (ejaan, urutan kata, dan karakter khusus seperti é) di semua tempat berikut — plugin SEO mencocokkan frasa persis, sinonim atau terjemahan tidak dihitung.',
			'title: ikuti ATURAN JUDUL; mengandung focus_keyword persis, sebisa mungkin dalam ±60 karakter pertama (tidak wajib di awal kalimat).',
			'title_alts: 3 judul alternatif dengan pola kait BERBEDA dari title dan satu sama lain (mis. satu berbentuk pertanyaan, satu memakai angka/detail spesifik, satu memakai kutipan atau dampak ke pembaca), semuanya mengikuti ATURAN JUDUL dan mengandung focus_keyword.',
			'meta_description: 140–155 karakter, mengandung focus_keyword persis di kalimat pertama.',
			'content_html: focus_keyword persis muncul di KALIMAT PERTAMA paragraf pertama, di minimal satu subjudul <h2>/<h3>, dan total ±3–6 kali tersebar alami (kepadatan ±1%). Jangan dijejalkan.',
			'image_alt: mengandung focus_keyword persis.',
			'slug: URL pendek 3–6 kata, huruf kecil dipisah tanda hubung, tanpa aksen, mengandung focus_keyword (mis. "buku-seni-pokemon-30-tahun"). Tanpa kata sambung yang tidak perlu.',
		);
	}

	/**
	 * Tulis hasil parafrase ke post yang sedang dibuka di editor sebagai draft.
	 * Hanya untuk post baru (auto-draft) atau draft yang isinya masih kosong, agar tidak menimpa tulisan yang sudah ada.
	 *
	 * @return int ID post bila disimpan, 0 bila tidak.
	 */
	/** Console memasang gambar sendiri setelah draft disimpan: penanda [GAMBAR:n] dibiarkan dulu. */
	public static $keep_img_marks = false;

	public static function server_save( $post_id, $d ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			return 0;
		}
		$empty = '' === trim( wp_strip_all_tags( (string) $post->post_content ) );
		if ( ! ( 'auto-draft' === $post->post_status || ( 'draft' === $post->post_status && $empty ) ) ) {
			return 0;
		}
		$content = self::embed_videos( (string) $d['content'], (array) ( $d['video_ids'] ?? array() ), (string) ( $d['opinion_heading'] ?? '' ) );
		if ( ! self::$keep_img_marks ) {
			$content = GWP_Images::strip_marks( $content ); // draft cadangan: gambar dipasang editor/Console
		}
		$arr     = array(
			'ID'           => $post_id,
			'post_title'   => (string) $d['title'],
			'post_content' => $content,
			'post_excerpt' => (string) ( $d['excerpt'] ?? '' ),
			'post_status'  => 'draft',
		);
		if ( ! empty( $d['slug'] ) ) {
			$arr['post_name'] = sanitize_title( $d['slug'] );
		}
		$r = wp_update_post( wp_slash( $arr ), true );
		if ( is_wp_error( $r ) ) {
			return 0;
		}
		if ( ! empty( $d['tags'] ) ) {
			wp_set_post_tags( $post_id, (array) $d['tags'], false );
		}
		if ( ! empty( $d['category_ids'] ) ) {
			wp_set_post_categories( $post_id, array_map( 'intval', (array) $d['category_ids'] ), false );
		}
		if ( class_exists( 'GWP_Writer' ) ) {
			GWP_Writer::seo_meta( $post_id, (string) ( $d['focus_keyword'] ?? '' ), (string) ( $d['meta_description'] ?? '' ) );
		}
		if ( ! empty( $d['title_alts'] ) ) {
			update_post_meta( $post_id, '_gwp_title_alts', array_values( (array) $d['title_alts'] ) );
		}
		if ( ! empty( $d['source'] ) ) {
			update_post_meta( $post_id, '_gwp_source', sanitize_text_field( (string) $d['source'] ) );
		}
		update_post_meta( $post_id, '_gwp_server_saved', time() );
		// Tautkan draft ke rilis Kotak Masuk-nya, agar duplikat (rilis yang sama terbit sebagai post lain) bisa dikenali.
		$inbox_id = isset( $_POST['inbox_id'] ) ? (int) $_POST['inbox_id'] : 0; // phpcs:ignore
		if ( $inbox_id && class_exists( 'GWP_Inbox' ) && GWP_Inbox::CPT === get_post_type( $inbox_id ) && ! get_post_meta( $post_id, '_gwp_src_subject', true ) ) {
			update_post_meta( $post_id, '_gwp_src_subject', get_the_title( $inbox_id ) );
		}
		if ( class_exists( 'GWP_Ready' ) ) {
			$note = 'Disimpan otomatis di server. Periksa gambar unggulan' . ( ! empty( $d['embargo_info']['future'] ) ? ', dan EMBARGO: ' . $d['embargo_info']['label'] . ' — jangan terbit sebelum waktunya' : '' ) . '.';
			GWP_Ready::add( $post_id, (string) $d['title'], substr_count( $content, '[CEK' ), substr_count( $content, '[TAMBAHKAN' ), $note, 'rilis' );
		}
		return $post_id;
	}

	/** Versi server dari embedVideos() di editor: [VIDEO:id] dan video sumber jadi URL YouTube (embed otomatis WordPress). */
	public static function embed_videos( $html, $ids, $heading = '' ) {
		$used = array();
		$line = function ( $id ) {
			return '<p>https://www.youtube.com/watch?v=' . $id . '</p>';
		};
		$html = preg_replace_callback( '~<p>\s*\[VIDEO:([A-Za-z0-9_-]{11})\]\s*</p>~', function ( $m ) use ( &$used, $line ) {
			if ( isset( $used[ $m[1] ] ) ) {
				return '';
			}
			$used[ $m[1] ] = true;
			return $line( $m[1] );
		}, $html );
		$html = preg_replace_callback( '~\[VIDEO:([A-Za-z0-9_-]{11})\]~', function ( $m ) use ( &$used, $line ) {
			if ( isset( $used[ $m[1] ] ) ) {
				return '';
			}
			$used[ $m[1] ] = true;
			return '</p>' . $line( $m[1] ) . '<p>';
		}, $html );
		$html = preg_replace( '~<p>\s*</p>~', '', $html );
		$rest = array();
		foreach ( $ids as $id ) {
			if ( preg_match( '~^[A-Za-z0-9_-]{11}$~', (string) $id ) && ! isset( $used[ $id ] ) ) {
				$rest[] = $line( $id );
			}
		}
		if ( ! $rest ) {
			return $html;
		}
		$rest = implode( "\n", $rest );
		$at   = $heading ? strpos( $html, '<h2>' . $heading ) : false;
		if ( false === $at ) {
			$at = strrpos( $html, '<p><em>Sumber' );
		}
		return false === $at ? $html . "\n" . $rest : substr( $html, 0, $at ) . $rest . "\n" . substr( $html, $at );
	}

	/** Judul alternatif yang valid (beda dari judul utama, tidak dobel). */
	public static function title_alts( $res ) {
		$main = mb_strtolower( trim( (string) ( $res['title'] ?? '' ) ) );
		$out  = array();
		foreach ( (array) ( $res['title_alts'] ?? array() ) as $t ) {
			$t = trim( sanitize_text_field( (string) $t ) );
			$k = mb_strtolower( $t );
			if ( '' !== $t && $k !== $main && ! isset( $out[ $k ] ) && mb_strlen( $t ) <= 120 ) {
				$out[ $k ] = $t;
			}
		}
		return array_slice( array_values( $out ), 0, 4 );
	}

	/** Normalisasi untuk mencocokkan frasa seperti plugin SEO: huruf kecil, tanpa aksen, spasi tunggal. */
	public static function seo_norm( $s ) {
		$s = html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' );
		$s = remove_accents( mb_strtolower( $s ) );
		return trim( preg_replace( '/\s+/u', ' ', $s ) );
	}

	public static function seo_has( $hay, $kw ) {
		$kw = self::seo_norm( $kw );
		return '' !== $kw && false !== mb_strpos( self::seo_norm( $hay ), $kw );
	}

	/** Teks awal konten (±10% pertama, minimal paragraf pertama) — bagian yang diperiksa Rank Math. */
	private static function seo_intro( $html ) {
		$plain = self::seo_norm( $html );
		$words = preg_split( '/\s+/u', $plain );
		$first = preg_match( '#<p[^>]*>(.*?)</p>#is', (string) $html, $m ) ? self::seo_norm( $m[1] ) : '';
		$cut   = implode( ' ', array_slice( $words, 0, max( 40, (int) ceil( count( $words ) * 0.1 ) ) ) );
		return mb_strlen( $first ) > mb_strlen( $cut ) ? $first : $cut;
	}

	/**
	 * Pastikan focus keyword persis ada di judul, meta description, dan awal konten.
	 * Bila AI melewatkannya, minta perbaikan kecil (1 panggilan AI, hanya judul/meta/paragraf pertama).
	 */
	public static function seo_fix( $res, $language ) {
		$kw = trim( (string) ( $res['focus_keyword'] ?? '' ) );
		if ( '' === $kw ) {
			return $res;
		}
		$html  = (string) ( $res['content_html'] ?? '' );
		$miss  = array();
		if ( ! self::seo_has( $res['title'] ?? '', $kw ) ) {
			$miss[] = 'title';
		}
		if ( ! self::seo_has( $res['meta_description'] ?? '', $kw ) ) {
			$miss[] = 'meta_description';
		}
		$has_p = preg_match( '#<p[^>]*>.*?</p>#is', $html, $pm );
		if ( $has_p && ! self::seo_has( self::seo_intro( $html ), $kw ) ) {
			$miss[] = 'first_paragraph';
		}
		if ( ! $miss ) {
			return $res;
		}
		$system = 'Kamu editor SEO. Perbaiki teks agar mengandung FRASA KUNCI persis (ejaan, urutan kata, dan karakter sama persis, tanpa sinonim). Pertahankan makna, fakta, gaya, dan bahasa (' . ( 'id' === $language ? 'Bahasa Indonesia' : 'English' ) . '). title: sisipkan frasa kunci dengan perubahan sekecil mungkin dan PERTAHANKAN kait/pola judul aslinya (jangan diubah jadi judul datar), panjang 55–90 karakter; meta_description 140–155 karakter dengan frasa kunci di kalimat pertama; first_paragraph tetap HTML satu paragraf <p>…</p> (link <a> di dalamnya dipertahankan) dengan frasa kunci di kalimat pertama.';
		$input  = "FRASA KUNCI: {$kw}\n\ntitle: " . ( $res['title'] ?? '' ) . "\n\nmeta_description: " . ( $res['meta_description'] ?? '' ) . "\n\nfirst_paragraph: " . ( $has_p ? $pm[0] : '' );
		$schema = array(
			'type'             => 'OBJECT',
			'properties'       => array(
				'title'            => array( 'type' => 'STRING' ),
				'meta_description' => array( 'type' => 'STRING' ),
				'first_paragraph'  => array( 'type' => 'STRING' ),
			),
			'required'         => array( 'title', 'meta_description', 'first_paragraph' ),
			'propertyOrdering' => array( 'title', 'meta_description', 'first_paragraph' ),
		);
		GWP_Usage::$step = 'seo_fix';
		$fix = GWP_AI::helper( 'generate_json', array( array( 'text' => $input ) ), $system, $schema );
		GWP_Usage::$step = '';
		if ( is_wp_error( $fix ) || ! is_array( $fix ) ) {
			return $res;
		}
		if ( in_array( 'title', $miss, true ) && self::seo_has( $fix['title'] ?? '', $kw ) ) {
			$res['title'] = $fix['title'];
		}
		if ( in_array( 'meta_description', $miss, true ) && self::seo_has( $fix['meta_description'] ?? '', $kw ) ) {
			$res['meta_description'] = $fix['meta_description'];
		}
		$fp = trim( (string) ( $fix['first_paragraph'] ?? '' ) );
		if ( in_array( 'first_paragraph', $miss, true ) && $has_p && self::seo_has( $fp, $kw ) ) {
			if ( ! preg_match( '#^<p[\s>]#i', $fp ) ) {
				$fp = '<p>' . $fp . '</p>';
			}
			$pos = strpos( $html, $pm[0] );
			if ( false !== $pos ) {
				$res['content_html'] = substr_replace( $html, $fp, $pos, strlen( $pm[0] ) );
			}
		}
		return $res;
	}

	/** Slug pendek yang pasti memuat focus keyword (Rank Math: "Focus Keyword in the URL"). */
	public static function seo_slug( $slug, $kw, $title ) {
		$kw_slug = sanitize_title( remove_accents( $kw ) );
		$slug    = sanitize_title( remove_accents( '' !== trim( $slug ) ? $slug : $title ) );
		if ( '' === $kw_slug ) {
			return $slug;
		}
		if ( false === strpos( $slug, $kw_slug ) ) {
			$from_title = sanitize_title( remove_accents( $title ) );
			$slug       = false !== strpos( $from_title, $kw_slug ) ? $from_title : $kw_slug . ( $slug ? '-' . $slug : '' );
		}
		// Maks. ±75 karakter, dipotong di batas kata tanpa memotong keyword.
		if ( strlen( $slug ) > 75 ) {
			$parts = explode( '-', $slug );
			$out   = '';
			foreach ( $parts as $p ) {
				if ( strlen( $out . '-' . $p ) > 75 && false !== strpos( $out, $kw_slug ) ) {
					break;
				}
				$out = '' === $out ? $p : $out . '-' . $p;
			}
			$slug = $out;
		}
		return $slug;
	}

	/** Peringatan singkat bila hasil masih gagal di pemeriksaan dasar Rank Math. */
	public static function seo_check( $res, $content, $length ) {
		$kw   = (string) ( $res['focus_keyword'] ?? '' );
		$warn = array();
		if ( '' === trim( $kw ) ) {
			return $warn;
		}
		$miss = array();
		if ( ! self::seo_has( $res['title'] ?? '', $kw ) ) {
			$miss[] = 'judul';
		}
		if ( ! self::seo_has( $res['meta_description'] ?? '', $kw ) ) {
			$miss[] = 'meta description';
		}
		if ( ! self::seo_has( self::seo_intro( $content ), $kw ) ) {
			$miss[] = 'awal konten';
		}
		if ( ! preg_match_all( '#<h[23][^>]*>(.*?)</h[23]>#is', $content, $hm ) || ! self::seo_has( implode( ' ', $hm[1] ), $kw ) ) {
			$miss[] = 'subjudul';
		}
		if ( $miss ) {
			$warn[] = 'Focus keyword "' . $kw . '" belum ada di ' . implode( ', ', $miss ) . '.';
		}
		$n = count( (array) preg_split( '/\s+/u', trim( wp_strip_all_tags( $content ) ) ) );
		if ( $n < 600 ) {
			$warn[] = 'Panjang ±' . $n . ' kata; Rank Math menyarankan minimal 600' . ( 'pendek' === $length ? ' (pilih panjang "Sedang")' : '' ) . '.';
		}
		return $warn;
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

		// "Sedang" minimal 600 kata: batas bawah analisis panjang konten Rank Math.
		$words = array( 'pendek' => '350–450', 'sedang' => '700–900 (minimal 600)', 'panjang' => '1000–1300' );
		$lang  = 'id' === $language ? 'Bahasa Indonesia' : 'English';

		// Sumber tipis (mis. hanya ringkasan feed RSS / halaman terbaca sebagian): jangan paksa panjang target,
		// karena AI akan mengisi sisanya dengan kalimat "sumber tidak menjelaskan …" atau karangan.
		$src_words = '' === $b64 ? GWP_Url::words( $text ) : 0;
		$thin_src  = ! $is_notes && '' === $b64 && $src_words < self::THIN_SOURCE_WORDS;
		if ( $thin_src ) {
			$cap            = max( 150, min( 450, (int) round( $src_words * 1.6 / 50 ) * 50 ) );
			$words[ $length ] = 'maksimal ±' . $cap . ' (sumber pendek: panjang artikel mengikuti isi sumber, JANGAN dipanjangkan)';
		}

		$rules = array(
			"Tulis ulang (parafrase) sumber menjadi artikel baru dengan struktur dan kalimatmu sendiri. Jangan menyalin kalimat sumber; kutipan langsung hanya untuk pernyataan narasumber dan maksimal 1–2 kutipan pendek.",
			"Pertahankan fakta persis: nama, judul, tanggal, harga, spesifikasi, angka. Jangan menambah fakta, rumor, atau angka yang tidak ada di sumber.",
			"Susun ulang sudut pandang untuk pembaca " . GWP_Settings::brand() . ": buka dengan hal yang paling menarik bagi pembaca Indonesia, lalu konteks, lalu detail. Kalau ada info harga/rilis untuk Indonesia di sumber, tonjolkan.",
			"Sumber bisa berbahasa Jepang, Korea, Mandarin, Inggris, atau bahasa lain: tulis SELURUH hasil (title, content_html, excerpt, meta_description, focus_keyword) dalam {$lang}. Terjemahkan maknanya secara alami, bukan kata per kata. Untuk judul karya (anime, manga, drama, film, lagu, album, game) dan nama grup/brand pakai nama resmi internasional (Inggris) bila ada; bila tidak ada, pakai romanisasi (romaji untuk Jepang, romanisasi resmi/yang umum dipakai fans untuk Korea, pinyin untuk Mandarin). Tulis judul aslinya dalam kurung sekali saja bila membantu. Nama orang ditulis dalam huruf Latin sesuai ejaan resmi/umum. Tags memakai huruf Latin, bukan huruf Jepang/Korea/Mandarin.",
			"JANGAN mengarang pengalaman pribadi, hands-on, atau opini seolah-olah penulis sudah mencoba produk/menonton/memainkan sesuatu.",
			"JANGAN menulis kalimat tentang sumber atau kekurangan informasinya, misalnya \"sumber tidak menjelaskan…\", \"materi pengumuman tidak menyebut…\", \"informasi yang tersedia belum mencakup…\", \"belum ada keterangan soal…\", atau menyarankan pembaca mengecek rilis aslinya. Dokumen yang kamu terima bisa saja hanya potongan dari rilis lengkap, jadi kamu tidak tahu apa yang tidak dijelaskan rilis. Bila suatu detail (cara kerja, harga, platform, jadwal, ketentuan) tidak ada di dokumen, lewati saja tanpa menyinggungnya. Pengecualian satu-satunya: di bagian analisis penutup boleh menyebut satu hal yang memang masih ditunggu pembaca Indonesia (mis. harga atau rilis resmi di Indonesia) dalam satu kalimat.",
			"Panjang artikel mengikuti banyaknya fakta di sumber. Bila fakta sudah habis sebelum panjang target, akhiri artikel; jangan menambah paragraf pengisi, pengulangan, atau penjelasan umum yang tidak ada di sumber.",
			"Format content_html hanya memakai tag: <p>, <h2>, <h3>, <ul>, <ol>, <li>, <strong>, <em>, <blockquote>, <a>. Jangan menulis <h1> dan jangan mengulang judul di dalam konten.",
			"title: judul menarik dan jelas, maksimal ±65 karakter, tanpa clickbait.",
			"image_query: 2–6 kata BAHASA INGGRIS untuk mencari foto yang relevan (nama produk/judul/franchise resmi + jenis gambar, misalnya 'Nintendo Switch 2 console' atau 'Gundam GQuuuuuuX key visual'). image_alt: deskripsi singkat gambar dalam bahasa artikel untuk teks alt, mengandung focus_keyword bila wajar.",
			"excerpt: 1–2 kalimat ringkasan. tags: 3–8 tag singkat (nama produk, franchise, perusahaan, kategori).",
		);
		$rules = array_merge( $rules, array( self::headline_rules() ), self::seo_rules(), self::geo_rules( true, (bool) $o['key_facts'] ) );
		$ai_opinion = ! $opinion && $o['opinion_ai'] && ! empty( $_POST['ai_opinion'] ); // phpcs:ignore
		if ( $o['opinion_slots'] ) {
			$rules[] = $ai_opinion || $opinion
				? 'Sisipkan maksimal 1 paragraf penanda, hanya bila relevan, persis dengan format <p><strong>[TAMBAHKAN: deskripsi singkat, misalnya foto/kesan hands-on atau pengalaman langsung penulis]</strong></p>.'
				: 'Sisipkan 1–3 paragraf penanda di tempat yang relevan, persis dengan format <p><strong>[TAMBAHKAN: deskripsi singkat apa yang perlu ditulis penulis, misalnya kesan pribadi, perbandingan dengan produk/seri sebelumnya, atau foto hands-on]</strong></p>. Penanda ini akan diisi manusia sebelum terbit.';
		}
		$op_auto = GWP_Settings::opinion_auto();
		if ( $ai_opinion ) {
			$rules[] = ( $op_auto
				? 'Tutup artikel dengan satu bagian analisis di bawah subjudul <h2> penutup. Subjudul ini WAJIB dirangkum dari inti isi paragraf di bawahnya (sikap atau kesimpulan utamanya), ditulis seperti subjudul artikel biasa, misalnya "Harga Resmi Jadi Penentu di Indonesia" atau "Menarik untuk Fans Lama, Kurang untuk Pendatang Baru". JANGAN memakai label generik seperti "Pendapat", "Opini", "Analisis", "Kesimpulan", "Penutup", "Kata Redaksi", atau nama media. Bagian ini harus menyambung alami dari isi sebelumnya dan jangan dibuka dengan frasa seperti "Menurut kami" atau "Menurut redaksi". Isinya 2–3 paragraf: apa'
				: 'Tutup artikel dengan subjudul <h2>' . GWP_Settings::opinion_heading() . '</h2> berisi 2–3 paragraf analisis redaksi: apa' ) . ' artinya bagi pembaca/pembeli di Indonesia, hal yang menarik, potensi kekurangan atau hal yang perlu ditunggu (misalnya harga, ketersediaan, garansi resmi), dan cocok untuk siapa. Boleh tegas dan punya sikap, tapi dasarkan pada fakta di sumber. JANGAN mengaku sudah mencoba, memegang, menonton, atau memainkan sesuatu. Jika menyebut fakta dari luar sumber (misalnya perbandingan dengan produk/seri sebelumnya atau harga pesaing), tandai klaim itu dengan format [CEK: klaim] agar diverifikasi penulis.';
		}
		if ( $opinion ) {
			$rules[] = 'Penulis memberikan CATATAN/OPINI PRIBADI. Masukkan ke artikel sebagai sudut pandang penulis (' . ( $op_auto ? 'misalnya di bagian penutup dengan subjudul <h2> yang merangkum isi opininya, bukan label generik seperti "Pendapat"' : 'misalnya di bagian "' . GWP_Settings::opinion_heading() . '"' ) . ', atau dirangkai di paragraf yang relevan). Rapikan bahasanya, tapi jangan mengubah sikap, penilaian, atau klaimnya, dan jangan menambah opini baru.';
		}

		// Sumber gabungan dari Kotak Masuk (isi email + lampiran + file tambahan).
		if ( ! empty( $_POST['multi_source'] ) ) { // phpcs:ignore
			$rules[] = 'Sumber terdiri dari beberapa bagian bertanda "=== ... ===" (isi email, lampiran, file dari link cloud). Isi email bisa saja hanya pemberitahuan atau ringkasan: utamakan detail dari lampiran/dokumen, dan gunakan isi email untuk melengkapi. Bila ada info yang bertentangan, ikuti dokumen resmi (lampiran).';
		}
		$rules[] = 'Abaikan bagian basa-basi email/press release: salam, permintaan publikasi, kontak PR/media, "about the company" yang panjang, disclaimer, dan catatan untuk editor, kecuali relevan bagi pembaca.';
		$source_auto = ! empty( $_POST['source_auto'] ); // phpcs:ignore
		$source_kind = in_array( $_POST['source_kind'] ?? '', array( 'email', 'web', 'file' ), true ) ? $_POST['source_kind'] : 'file'; // phpcs:ignore
		if ( $source_auto && 'web' === $source_kind ) {
			$rules[] = 'source_is_press_release: true HANYA bila sumber adalah siaran pers / pengumuman resmi yang diterbitkan perusahaan itu sendiri (newsroom resmi perusahaan, layanan distribusi rilis seperti PR TIMES, @Press, Newswire, PR Newswire, Business Wire, atau bagian "Press Release" sebuah situs). false bila sumber adalah artikel berita/ulasan/fitur yang ditulis redaksi media (misalnya Anime News Network bagian berita, Crunchyroll News, Soompi).';
			$rules[] = 'source_company: bila source_is_press_release true, tulis nama resmi perusahaan/brand yang mengeluarkan rilis (misalnya "KADOKAWA", "Bandai Namco Entertainment Asia"), bukan nama situs distribusinya. Bila false, tulis nama media/situs yang menerbitkan artikel itu (misalnya "Anime News Network", "Crunchyroll News"). Jika tidak jelas, isi string kosong.';
		} elseif ( $source_auto ) {
			$rules[] = 'source_company: nama resmi perusahaan/brand yang mengeluarkan press release ini, sesuai penulisan di dokumen (misalnya "Samsung Electronics Indonesia", "Bandai Namco Entertainment Asia"). Jika rilis dikirim agensi PR atas nama brand, tulis nama brand-nya. Jika tidak jelas, isi string kosong.';
		}

		// Link internal: artikel situs yang mirip dengan topik sumber.
		$post_id  = (int) ( $_POST['post_id'] ?? 0 ); // phpcs:ignore
		$link_src = self::text_param( 'topic_hint' ) . "\n" . $source . "\n" . mb_substr( $text, 0, 4000 );
		$link_cat = $post_id ? wp_get_post_categories( $post_id ) : array();
		$links    = GWP_Writer::related_posts( $link_src, $post_id, 10, array(), $link_cat );
		if ( $links ) {
			$rules[] = 'LINK INTERNAL: daftar ARTIKEL TERKAIT DI SITUS berisi artikel ' . GWP_Settings::brand() . ' yang mungkin berhubungan. Bila ada yang benar-benar relevan dengan topik (produk, franchise, judul, tokoh, atau event yang sama), sebut dan tautkan 1–3 artikel di dalam kalimat yang alami, misalnya "…seperti yang sebelumnya kami bahas di <a href=\"URL\">teks jangkar</a>". Teks jangkar deskriptif (bukan "klik di sini"), bukan focus_keyword persis, dan WAJIB memuat nama (tokoh, grup, judul, produk) yang juga tertulis di judul artikel tujuan. Jangan menautkan sebuah nama ke artikel tentang orang/grup/hal lain; link yang anchor-nya tidak nyambung dengan judul tujuan akan dihapus sistem. Pakai URL PERSIS dari daftar; jangan mengarang URL. Bila tidak ada yang relevan, jangan menautkan apa pun.';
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

		// Gambar dari artikel sumber (RSS): AI menandai posisi tiap gambar sesuai pembahasannya.
		$img_ctx = array();
		foreach ( array_slice( (array) ( $_POST['images_ctx'] ?? array() ), 0, 15 ) as $c ) { // phpcs:ignore
			$img_ctx[] = mb_substr( sanitize_textarea_field( wp_unslash( (string) $c ) ), 0, 600 );
		}
		if ( $img_ctx ) {
			$lst = array();
			foreach ( $img_ctx as $i => $c ) {
				$lst[] = 'GAMBAR ' . ( $i + 1 ) . ': ' . ( '' !== trim( $c ) ? $c : '(tanpa keterangan; letaknya ke-' . ( $i + 1 ) . ' dari ' . count( $img_ctx ) . ' di artikel sumber)' );
			}
			$rules[] = 'GAMBAR SUMBER: artikel sumber memuat ' . count( $img_ctx ) . ' gambar berikut (urut sesuai letaknya di sumber, beserta alt, keterangan, dan teks di sekitarnya di sumber):' . "\n  " . implode( "\n  ", $lst ) . "\n  " . 'Sisipkan SETIAP gambar tepat satu kali sebagai paragraf tersendiri dengan format persis <p>[GAMBAR:n]</p> (n = nomor gambar) tepat setelah paragraf artikelmu yang membahas hal yang ditunjukkan gambar itu (tokoh, adegan, produk, poster, jadwal, dll.). Bila konteksnya kurang jelas, ikuti urutan letaknya di sumber. Jangan menaruh penanda sebelum paragraf pertama, jangan langsung di bawah subjudul, dan sebisa mungkin jangan dua gambar berturut-turut tanpa paragraf di antaranya. Jangan menulis tag <img> atau URL gambar sendiri.';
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
		$brief .= $links ? "\nARTIKEL TERKAIT DI SITUS (untuk link internal):\n" . implode( "\n", array_map( function ( $l ) {
			return '- ' . $l['title'] . ' | ' . $l['url'];
		}, $links ) ) . "\n" : '';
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
				'title_alts'       => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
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
				'source_is_press_release' => array( 'type' => 'BOOLEAN' ),
				'slug'             => array( 'type' => 'STRING' ),
			),
			'required'         => array( 'focus_keyword', 'title', 'title_alts', 'slug', 'content_html', 'excerpt', 'meta_description', 'tags', 'image_query', 'image_alt', 'embargo', 'category_ids' ),
			'propertyOrdering' => array( 'focus_keyword', 'title', 'title_alts', 'slug', 'content_html', 'excerpt', 'meta_description', 'tags', 'image_query', 'image_alt', 'embargo', 'category_ids' ),
		);

		// Log pemakaian: parafrase ulang untuk post yang sama, atau dokumen PDF/DOCX yang dikirim utuh.
		$gen_n           = $post_id ? (int) get_post_meta( $post_id, '_gwp_gen_count', true ) : 0;
		GWP_Usage::$step = $gen_n ? 'tulis_ulang' : ( '' !== $b64 ? 'tulis_pdf' : 'tulis' );
		$res             = GWP_AI::generate_json( $parts, $system, $schema );
		GWP_Usage::$step = '';
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $post_id ) {
			update_post_meta( $post_id, '_gwp_gen_count', $gen_n + 1 );
		}

		$res     = self::seo_fix( $res, $language );
		$content = wp_kses_post( (string) ( $res['content_html'] ?? '' ) );
		$content = GWP_Writer::clean_internal_links( $content, $links );
		$n_links = GWP_Writer::count_internal_links( $content );
		if ( ! $n_links && $links ) {
			// AI tidak menautkan apa pun: sisipkan satu "Baca juga" ke artikel yang paling relevan dengan hasil akhir.
			$after = GWP_Writer::related_posts( ( $res['title'] ?? '' ) . "\n" . ( $res['focus_keyword'] ?? '' ) . "\n" . mb_substr( wp_strip_all_tags( $content ), 0, 3000 ), $post_id, 1, (array) ( $res['tags'] ?? array() ), array_map( 'intval', (array) ( $res['category_ids'] ?? array() ) ) );
			if ( $after ) {
				$content = GWP_Writer::insert_read_also( $content, $after[0], $language );
				$n_links = 1;
			}
		}
		$source_company = $source_auto ? trim( sanitize_text_field( $res['source_company'] ?? '' ) ) : '';
		if ( $source_company ) {
			$is_pr  = 'web' !== $source_kind || ! empty( $res['source_is_press_release'] );
			$source = $is_pr ? 'Press release ' . $source_company : $source_company;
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
			'title_alts'       => self::title_alts( $res ),
			'content'          => $content,
			'excerpt'          => sanitize_textarea_field( $res['excerpt'] ?? '' ),
			'meta_description' => sanitize_text_field( $res['meta_description'] ?? '' ),
			'focus_keyword'    => sanitize_text_field( $res['focus_keyword'] ?? '' ),
			'slug'             => self::seo_slug( (string) ( $res['slug'] ?? '' ), (string) ( $res['focus_keyword'] ?? '' ), (string) ( $res['title'] ?? '' ) ),
			'internal_links'   => $n_links,
			'seo_warn'         => self::seo_check( $res, $content, $length ),
			'source_warn'      => $thin_src ? 'Sumber hanya ±' . $src_words . ' kata, jadi artikelnya sengaja dibuat pendek. Kemungkinan halaman asli tidak terbaca lengkap (mis. hanya ringkasan feed RSS). Buka halaman sumbernya, salin isinya lewat Tempel teks, lalu parafrase ulang.' : '',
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
			'opinion_heading'  => self::closing_heading( $content, $ai_opinion ),
			'provider_note'    => GWP_AI::$note,
			'ai_opinion'       => $ai_opinion,
			'auto_draft'       => (bool) $o['auto_draft'],
		);
	}
}
