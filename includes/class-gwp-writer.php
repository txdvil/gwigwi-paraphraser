<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ide Artikel: artikel original (listicle, tips & trik, panduan evergreen, perbandingan, explainer).
 *   1. Cari ide judul dari kata kunci (opsional: cek tren di web).
 *   2. Outline: riset fakta dengan pencarian web → kerangka yang bisa diedit.
 *   3. Draft: AI menulis dari outline + catatan riset → post draft (kategori, tag, SEO, link internal, referensi nofollow).
 * Semua langkah dijalankan manual (klik), khusus administrator.
 */
class GWP_Writer {

	const CAP   = 'manage_options';
	const OPT   = 'gwp_ideas';
	const KEEP  = 150;
	const STALE = 900; // detik: proses dianggap macet setelah 15 menit.

	/** Aturan AI: manfaatkan anime yang ada di CPT Anime (boleh juga di luar database). */
	public static function anime_rule() {
		return 'DATABASE ANIME: situs punya halaman untuk anime di daftar DATABASE ANIME. UTAMAKAN ide yang memanfaatkan anime di database itu — mis. listicle_anime per genre/musim/studio/tema ("10 Anime Isekai Terbaik …"), panduan atau urutan nonton, explainer tentang anime tertentu, perbandingan dua anime, rekomendasi "mirip X" — sebab artikel itu bisa memasang kartu anime dan menautkan halaman anime di situs. Tulis judul anime persis seperti di database. Ide tentang anime atau topik di luar database tetap boleh bila datanya (Search Console/Trends) mendukung atau untuk melengkapi daftar.';
	}

	public static function formats() {
		$f = array(
			'listicle'     => 'Listicle',
			'tips'         => 'Tips & trik',
			'panduan'      => 'Panduan evergreen',
			'perbandingan' => 'Perbandingan',
			'explainer'    => 'Explainer (Apa itu…)',
		);
		if ( class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) {
			$f['listicle_anime'] = 'Listicle anime (kartu Autonime)';
		}
		return $f;
	}

	public static function init() {
		foreach ( array( 'ideas', 'outline', 'draft' ) as $op ) {
			add_action( 'wp_ajax_gwp_wr_' . $op, array( __CLASS__, 'ajax_start' ) );
		}
		add_action( 'wp_ajax_gwp_wr_poll', array( __CLASS__, 'ajax_poll' ) );
		add_action( 'wp_ajax_gwp_wr_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_gwp_wr_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_gwp_wr_delete', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_gwp_wr_auto', array( __CLASS__, 'ajax_auto' ) );
		add_action( 'wp_ajax_gwp_wr_unqueue', array( __CLASS__, 'ajax_unqueue' ) );
		add_action( 'wp_ajax_gwp_wr_trash_draft', array( __CLASS__, 'ajax_trash_draft' ) );
		add_action( 'wp_ajax_gwp_wr_ready_hide', array( __CLASS__, 'ajax_ready_hide' ) );
		add_action( 'gwp_wr_worker', array( __CLASS__, 'worker' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/* ---------- Penyimpanan ---------- */

	/** Baca daftar ide langsung dari database (proses latar belakang berjalan lama; cache bisa basi). */
	public static function all() {
		wp_cache_delete( self::OPT, 'options' );
		$a = get_option( self::OPT, array() );
		return is_array( $a ) ? $a : array();
	}

	public static function get( $id ) {
		$a = self::all();
		return $a[ $id ] ?? null;
	}

	/**
	 * Ubah daftar ide secara aman walau beberapa proses berjalan bersamaan: kunci → baca terbaru → ubah → simpan.
	 * Dulu tiap proses menyimpan salinan lamanya, sehingga hasil proses lain (outline/draft) tertimpa.
	 */
	public static function mutate( $fn ) {
		$lock = 'gwp_ideas_lock';
		for ( $i = 0; $i < 100; $i++ ) {
			if ( add_option( $lock, time(), '', 'no' ) ) {
				break;
			}
			wp_cache_delete( $lock, 'options' );
			$t = (int) get_option( $lock );
			if ( $t && time() - $t > 30 ) { // kunci yatim (proses mati)
				delete_option( $lock );
				continue;
			}
			usleep( 100000 );
		}
		try {
			$a   = self::all();
			$ret = $fn( $a );
			uasort( $a, function ( $x, $y ) {
				return ( $y['created'] ?? 0 ) <=> ( $x['created'] ?? 0 );
			} );
			if ( count( $a ) > self::KEEP ) {
				$a = array_slice( $a, 0, self::KEEP, true );
			}
			update_option( self::OPT, $a, false );
		} finally {
			delete_option( $lock );
		}
		return $ret;
	}

	public static function put( $id, $data ) {
		return self::mutate( function ( &$a ) use ( $id, $data ) {
			$a[ $id ] = array_merge( $a[ $id ] ?? array(), $data );
			return $a[ $id ];
		} );
	}

	public static function remove( $id ) {
		self::mutate( function ( &$a ) use ( $id ) {
			unset( $a[ $id ] );
		} );
	}

	/** Kata kunci ide yang sudah menjadi draft (agar Search Console/AI tidak mengusulkannya lagi). */
	public static function done() {
		$d = get_option( 'gwp_ideas_done', array() );
		return is_array( $d ) ? $d : array();
	}

	public static function mark_done( $r, $pid ) {
		$d = self::done();
		foreach ( array_filter( array( $r['kw'] ?? '', $r['title'] ?? '' ) ) as $k ) {
			$d[ mb_strtolower( trim( $k ) ) ] = (int) $pid;
		}
		update_option( 'gwp_ideas_done', array_slice( $d, -500, null, true ), false );
	}


	/* ---------- Halaman ---------- */

	public static function assets( $hook ) {
		if ( empty( GWP_Admin_Menu::$hooks['ideas'] ) || $hook !== GWP_Admin_Menu::$hooks['ideas'] ) {
			return;
		}
		wp_enqueue_style( 'gwp-writer', GWP_URL . 'assets/css/writer.css', array(), GWP_VERSION );
		wp_enqueue_script( 'gwp-writer', GWP_URL . 'assets/js/writer.js', array( 'jquery' ), GWP_VERSION, true );
		wp_localize_script( 'gwp-writer', 'GWPW', array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'gwp_writer' ),
			'formats' => self::formats(),
			'hasKey'  => GWP_AI::has_key(),
			'geos'    => GWP_Trends::geos(),
			'promo'   => GWP_Promo::available() ? GWP_Promo::name() : '',
		) );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		$o = GWP_Settings::get();
		?>
		<div class="wrap gwp-wr">
			<h1>Ide Artikel</h1>
			<p class="description">Niche situs: <strong><?php echo esc_html( GWP_Settings::niche() ); ?></strong> (<a href="<?php echo esc_url( GWP_Admin_Menu::settings_url( 'tulisan' ) ); ?>">ubah</a>).<br>Buat artikel original (bukan dari rilis): cari ide judul → riset fakta di web &amp; outline → draft lengkap. Hasil selalu berupa <strong>draft</strong> untuk Anda edit, tambahkan pengalaman/opini pribadi, dan beri gambar sebelum terbit.</p>
			<?php if ( ! GWP_AI::has_key() ) : ?>
				<div class="notice notice-error"><p>API key AI belum diisi. <a href="<?php echo esc_url( GWP_Admin_Menu::settings_url( 'ai' ) ); ?>">Buka Pengaturan</a>.</p></div>
			<?php endif; ?>

			<div class="gwp-wr-form postbox">
				<div class="inside">
					<div class="gwp-wr-row">
						<label class="gwp-wr-seed">Topik / kata kunci
							<input type="text" id="gwp_wr_seed" class="regular-text" placeholder="<?php echo esc_attr( 'mis. kata kunci seputar ' . mb_strimwidth( GWP_Settings::niche(), 0, 60, '…' ) . ' — atau kosongkan' ); ?>">
						</label>
						<label>Format
							<select id="gwp_wr_format">
								<option value="campur">Campur semua format</option>
								<?php foreach ( self::formats() as $k => $v ) : ?>
									<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $v ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>Jumlah ide
							<select id="gwp_wr_count"><option>5</option><option selected>10</option><option>15</option></select>
						</label>
					</div>
					<div class="gwp-wr-sources-opt">
						<strong>Sumber data ide:</strong>
						<label><input type="checkbox" id="gwp_wr_gsc" <?php checked( GWP_Gsc::connected() ); ?> <?php disabled( ! GWP_Gsc::connected() ); ?>> 📈 Google Search Console — kata kunci yang sudah dicari &amp; sedang naik
							<?php if ( ! GWP_Gsc::connected() ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=gwp-seo' ) ); ?>">(hubungkan dulu)</a><?php endif; ?></label>
						<label><input type="checkbox" id="gwp_wr_trends"> 🔥 Google Trends — topik viral hari ini di
							<select id="gwp_wr_geo"><?php foreach ( GWP_Trends::geo_options() as $gk => $gv ) : ?><option value="<?php echo esc_attr( $gk ); ?>" <?php selected( implode( ',', GWP_Settings::trends_geos() ), $gk ); ?>><?php echo esc_html( $gv ); ?></option><?php endforeach; ?></select></label>
						<label><input type="checkbox" id="gwp_wr_web" checked> 🌐 Riset web — tren &amp; pertanyaan populer tentang topik (ada biaya pencarian kecil)</label>
						<?php if ( class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) : ?>
							<label><input type="checkbox" id="gwp_wr_anime" checked> 🎬 Database anime (CPT Anime, <?php echo (int) wp_count_posts( GWP_Anime::post_type() )->publish; ?> judul) — utamakan anime yang sudah ada di situs</label>
						<?php endif; ?>
						<?php if ( GWP_Promo::available() ) : ?>
							<label class="gwp-wr-promo-opt"><input type="checkbox" id="gwp_wr_promo" <?php checked( GWP_Promo::default_on() ); ?>> 💼 Soft selling <strong><?php echo esc_html( GWP_Promo::name() ); ?></strong> — ide dari kebutuhan calon pelanggan; artikel edukatif yang menyebut layanan secara halus + ajakan lembut di akhir (<a href="<?php echo esc_url( GWP_Admin_Menu::settings_url( 'tulisan' ) . '#gwp-promo' ); ?>">profil layanan</a>)</label>
						<?php else : ?>
							<span class="description">💼 Soft selling layanan (mis. Kailo Warehouse): isi profil layanan di <a href="<?php echo esc_url( GWP_Admin_Menu::settings_url( 'tulisan' ) . '#gwp-promo' ); ?>">Pengaturan → Tulisan &amp; Perilaku</a>.</span>
						<?php endif; ?>
					</div>
					<p class="description">Topik boleh dikosongkan bila Search Console atau Google Trends dicentang: ide diambil dari kata kunci yang belum punya artikel, yang sedang naik, dan topik viral yang relevan.</p>
					<p>
						<button type="button" class="button button-primary" id="gwp_wr_go" <?php disabled( ! GWP_AI::has_key() ); ?>>Cari ide</button>
						<span id="gwp_wr_status" class="gwp-wr-status"></span>
					</p>
					<p class="description">Bahasa artikel: <?php echo esc_html( 'id' === $o['language'] ? 'Bahasa Indonesia' : 'English' ); ?> · Penyedia AI: <?php echo esc_html( 'claude' === $o['provider'] ? 'Claude' : 'Gemini' ); ?> (pencarian web: <?php echo esc_html( 'claude' === $o['provider'] ? 'Claude web search' : 'Google Search' ); ?>). Outline &amp; draft masing-masing 1–2 panggilan AI; outline memakai pencarian web.</p>
				</div>
			</div>

			<div class="gwp-wr-filter">
				<button type="button" class="button-link is-active" data-f="all">Semua</button> ·
				<button type="button" class="button-link" data-f="idea">Ide</button> ·
				<button type="button" class="button-link" data-f="outlined">Outline siap</button> ·
				<button type="button" class="button-link" data-f="ready">Draft siap <span class="gwp-wr-ready-n"></span></button>
				<span class="gwp-wr-bg-note">⏳ Outline &amp; draft diproses di server: halaman ini boleh ditutup, Anda diberi tahu di halaman admin mana pun saat draft siap.
					<button type="button" class="button-link" id="gwp_wr_notify" style="display:none">Aktifkan notifikasi browser</button></span>
			</div>
			<div class="gwp-wr-metric">
				<strong>Saring data Search Console:</strong>
				<label>Impresi min. <input type="number" id="gwp_wr_imp_min" min="0" step="1" placeholder="0"></label>
				<label>Posisi <input type="number" id="gwp_wr_pos_min" min="1" step="0.1" placeholder="1"> – <input type="number" id="gwp_wr_pos_max" min="1" step="0.1" placeholder="100"></label>
				<label><input type="checkbox" id="gwp_wr_gsc_only"> Hanya yang punya data</label>
				<label>Urutkan <select id="gwp_wr_sort">
					<option value="new">Terbaru</option>
					<option value="imp">Impresi terbanyak</option>
					<option value="pos">Posisi terbaik</option>
					<option value="near">Paling dekat halaman 1 (posisi 8–20)</option>
				</select></label>
				<span class="gwp-wr-presets">Cepat:
					<button type="button" class="button-link" data-p="near">Hampir halaman 1</button> ·
					<button type="button" class="button-link" data-p="big">Impresi ≥ 100</button> ·
					<button type="button" class="button-link" data-p="reset">Reset</button>
				</span>
				<span id="gwp_wr_match" class="gwp-hint"></span>
			</div>
			<div id="gwp_wr_list" class="gwp-wr-list"><p class="description">Memuat…</p></div>
		</div>
		<?php
	}

	/* ---------- AJAX ---------- */

	private static function guard() {
		check_ajax_referer( 'gwp_writer', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
	}

	private static function param( $k ) {
		return isset( $_POST[ $k ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore
	}

	public static function ajax_list() {
		self::guard();
		wp_send_json_success( array(
			'items'  => self::rows(),
			'ready'  => class_exists( 'GWP_Ready' ) ? GWP_Ready::rows() : array(),
			'unseen' => class_exists( 'GWP_Ready' ) ? GWP_Ready::unseen() : 0,
		) );
	}

	/** Data untuk tampilan (tanpa catatan riset yang panjang). */
	public static function rows() {
		$out = array();
		$all = self::all();
		$old = array_filter( $all, function ( $r ) {
			return 'drafted' === ( $r['status'] ?? '' );
		} );
		if ( $old ) { // versi lama menyimpan ide yang sudah jadi draft: pindahkan ke daftar "selesai".
			foreach ( $old as $id => $r ) {
				self::mark_done( $r, (int) ( $r['post_id'] ?? 0 ) );
				unset( $all[ $id ] );
			}
			self::mutate( function ( &$a ) use ( $old ) {
				foreach ( array_keys( $old ) as $oid ) {
					unset( $a[ $oid ] );
				}
			} );
		}
		// Ide yang sudah jadi draft tapi masih tersisa (tertimpa proses lain di versi lama): hapus.
		$done_map = self::done();
		$ghost    = array();
		foreach ( $all as $gid => $gr ) {
			$k   = mb_strtolower( trim( (string) ( $gr['title'] ?? '' ) ) );
			$pid = (int) ( $done_map[ $k ] ?? 0 );
			if ( $pid && get_post( $pid ) && empty( $gr['post_id'] ) && 'trash' !== get_post_status( $pid ) ) {
				$ghost[] = $gid;
			}
		}
		if ( $ghost ) {
			self::mutate( function ( &$a ) use ( $ghost ) {
				foreach ( $ghost as $gid ) {
					unset( $a[ $gid ] );
				}
			} );
			$all = array_diff_key( $all, array_flip( $ghost ) );
		}
		$qpos = array_flip( array_keys( self::queue( $all ) ) );
		foreach ( $qpos as $k => $v ) {
			$qpos[ $k ] = $v + 1;
		}
		if ( $qpos ) {
			self::kick( true );
		}
		foreach ( $all as $id => $r ) {
			$busy = ! empty( $r['busy'] ) && ( time() - (int) ( $r['busy_since'] ?? 0 ) ) < self::STALE;
			$row  = array(
				'id'       => $id,
				'title'    => $r['title'] ?? '',
				'kw'       => $r['kw'] ?? '',
				'format'   => $r['format'] ?? 'panduan',
				'angle'    => $r['angle'] ?? '',
				'seed'     => $r['seed'] ?? '',
				'status'   => $r['status'] ?? 'idea',
				'outline'  => $r['outline'] ?? '',
				'sources'  => array_values( (array) ( $r['sources'] ?? array() ) ),
				'similar'  => array_values( (array) ( $r['similar'] ?? array() ) ),
				'anime'    => array_values( (array) ( $r['anime'] ?? array() ) ),
				'source'   => $r['source'] ?? '',
				'gsc'      => ! empty( $r['gsc'] ) && is_array( $r['gsc'] ) ? $r['gsc'] : null,
				'trend'    => $r['trend'] ?? null,
				'length'   => $r['length'] ?? 'sedang',
				'faq'      => ! empty( $r['faq'] ),
				'promo'    => ! empty( $r['promo'] ),
				'promo_hook' => (string) ( $r['promo_hook'] ?? '' ),
				'batch'    => (string) ( $r['batch'] ?? '' ),
				'from'     => ! empty( $r['from_pid'] ) ? array( 'title' => html_entity_decode( get_the_title( (int) $r['from_pid'] ), ENT_QUOTES, 'UTF-8' ), 'url' => get_permalink( (int) $r['from_pid'] ) ) : null,
				'busy'     => $busy ? (string) $r['busy'] : ( ! empty( $r['queued'] ) ? 'queued' : '' ),
				'qpos'     => ! empty( $r['queued'] ) ? (int) ( $qpos[ $id ] ?? 0 ) : 0,
				'error'    => $r['error'] ?? '',
				'note'     => $r['note'] ?? '',
				'created'  => wp_date( 'j M Y H:i', (int) ( $r['created'] ?? time() ) ),
				'post_id'  => (int) ( $r['post_id'] ?? 0 ),
				'edit_url' => '',
				'post_st'  => '',
			);
			if ( $row['post_id'] && get_post( $row['post_id'] ) ) {
				$row['edit_url'] = get_edit_post_link( $row['post_id'], 'raw' );
				$row['post_st']  = get_post_status( $row['post_id'] );
			} elseif ( $row['post_id'] ) {
				$row['post_id'] = 0;
				$row['status']  = $row['outline'] ? 'outlined' : 'idea';
			}
			$out[] = $row;
		}
		return $out;
	}

	public static function ajax_save() {
		self::guard();
		$id = sanitize_key( self::param( 'id' ) );
		$r  = self::get( $id );
		if ( ! $r ) {
			wp_send_json_error( array( 'message' => 'Ide tidak ditemukan.' ) );
		}
		$data = array();
		if ( isset( $_POST['title'] ) ) { // phpcs:ignore
			$t = sanitize_text_field( self::param( 'title' ) );
			if ( '' !== $t ) {
				$data['title'] = $t;
			}
		}
		if ( isset( $_POST['outline'] ) ) { // phpcs:ignore
			$data['outline'] = mb_substr( self::param( 'outline' ), 0, 8000 );
		}
		if ( isset( $_POST['length'] ) && in_array( $_POST['length'], array( 'pendek', 'sedang', 'panjang' ), true ) ) { // phpcs:ignore
			$data['length'] = sanitize_key( $_POST['length'] ); // phpcs:ignore
		}
		if ( isset( $_POST['promo'] ) ) { // phpcs:ignore
			$data['promo'] = '1' === (string) $_POST['promo'] && GWP_Promo::available() ? 1 : 0; // phpcs:ignore
		}
		self::put( $id, $data );
		wp_send_json_success();
	}

	public static function ajax_delete() {
		self::guard();
		self::remove( sanitize_key( self::param( 'id' ) ) );
		wp_send_json_success();
	}

	public static function ajax_poll() {
		self::guard();
		$job = sanitize_key( self::param( 'job' ) );
		$st  = $job ? get_transient( 'gwp_wrjob_' . $job ) : false;
		if ( ! $st ) {
			wp_send_json_success( array( 'status' => 'lost' ) );
		}
		wp_send_json_success( $st );
	}

	/** Mulai proses di latar belakang (hindari timeout Cloudflare), browser memantau lewat gwp_wr_poll. */
	public static function ajax_start() {
		self::guard();
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi.' ) );
		}
		$op = str_replace( 'gwp_wr_', '', sanitize_key( $_POST['action'] ?? '' ) ); // phpcs:ignore
		$id = sanitize_key( self::param( 'id' ) );

		if ( 'ideas' === $op ) {
			$seed   = sanitize_text_field( self::param( 'seed' ) );
			$flag   = function ( $k ) {
				return ! empty( $_POST[ $k ] ) && '0' !== $_POST[ $k ]; // phpcs:ignore
			};
			$gsc    = $flag( 'gsc' ) && GWP_Gsc::connected();
			$trends = $flag( 'trends' );
			$geos   = array_values( array_intersect( array_map( 'strtoupper', explode( ',', self::param( 'geo' ) ) ), array_keys( GWP_Trends::geos() ) ) );
			$anime = $flag( 'anime' ) && class_exists( 'GWP_Anime' ) && GWP_Anime::available();
			$promo = $flag( 'promo' ) && GWP_Promo::available();
			if ( '' === $seed && ! $gsc && ! $trends && ! $anime && ! $promo ) {
				wp_send_json_error( array( 'message' => 'Isi topik, atau centang Search Console / Google Trends / database anime / soft selling untuk ide tanpa topik.' ) );
			}
			$args = array(
				'seed'   => $seed,
				'format' => array_key_exists( self::param( 'format' ), self::formats() ) ? self::param( 'format' ) : 'campur',
				'count'  => max( 3, min( 15, (int) self::param( 'count' ) ? (int) self::param( 'count' ) : 10 ) ),
				'web'    => $flag( 'web' ),
				'gsc'    => $gsc,
				'trends' => $trends,
				'anime'  => $anime,
				'promo'  => $promo,
				'geos'   => $geos ? $geos : array( 'ID' ),
			);
		} else {
			$r = self::get( $id );
			if ( ! $r ) {
				wp_send_json_error( array( 'message' => 'Ide tidak ditemukan.' ) );
			}
			if ( ! empty( $r['busy'] ) && ( time() - (int) ( $r['busy_since'] ?? 0 ) ) < self::STALE ) {
				wp_send_json_error( array( 'message' => 'Ide ini masih diproses.' ) );
			}
			$args = array( 'id' => $id, 'extra' => self::param( 'extra' ) );
			if ( 'draft' === $op ) {
				$save = array();
				if ( isset( $_POST['outline'] ) ) { // phpcs:ignore
					$save['outline'] = mb_substr( self::param( 'outline' ), 0, 8000 );
				}
				if ( isset( $_POST['faq'] ) ) { // phpcs:ignore
					$save['faq'] = '1' === (string) $_POST['faq'] ? 1 : 0; // phpcs:ignore
				}
				if ( in_array( $_POST['length'] ?? '', array( 'pendek', 'sedang', 'panjang' ), true ) ) { // phpcs:ignore
					$save['length'] = sanitize_key( $_POST['length'] ); // phpcs:ignore
				}
				if ( $save ) {
					self::put( $id, $save );
				}
			}
			self::put( $id, array( 'busy' => $op, 'busy_since' => time(), 'error' => '' ) );
		}

		$job = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'gwp_wrjob_' . $job, array( 'status' => 'running', 'op' => $op ), HOUR_IN_SECONDS );
		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );

		// --- Browser sudah menerima jawaban; proses lanjut di server. ---
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore — riset web + AI bisa beberapa menit
		}
		// Bila proses terhenti di tengah jalan (fatal error / batas waktu PHP), jangan biarkan kartu "memproses" selamanya.
		$finished = false;
		register_shutdown_function( function () use ( &$finished, $job, $op, $id ) {
			if ( $finished ) {
				return;
			}
			$e   = error_get_last();
			$msg = 'Proses terhenti di server sebelum selesai' . ( $e && in_array( $e['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ? ' (' . mb_strimwidth( $e['message'], 0, 200, '…' ) . ')' : ' (batas waktu PHP/server)' ) . '. Coba lagi.';
			if ( 'ideas' !== $op && $id && GWP_Writer::get( $id ) ) {
				GWP_Writer::put( $id, array( 'busy' => '', 'busy_since' => 0, 'error' => $msg ) );
			}
			set_transient( 'gwp_wrjob_' . $job, array( 'status' => 'error', 'message' => $msg ), HOUR_IN_SECONDS );
		} );
		GWP_AI::$note = '';
		try {
			$res = call_user_func( array( __CLASS__, 'do_' . $op ), $args );
		} catch ( Throwable $e ) {
			$res = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() );
		}
		if ( 'ideas' !== $op && self::get( $id ) ) { // ide yang sudah jadi draft sudah dihapus
			$upd = array( 'busy' => '', 'busy_since' => 0 );
			if ( is_wp_error( $res ) ) {
				$upd['error'] = $res->get_error_message();
			}
			self::put( $id, $upd );
		}
		$state = is_wp_error( $res )
			? array( 'status' => 'error', 'message' => $res->get_error_message() )
			: array( 'status' => 'done', 'data' => $res );
		set_transient( 'gwp_wrjob_' . $job, $state, HOUR_IN_SECONDS );
		$finished = true;
		exit;
	}

	/* ---------- Antrian otomatis: riset → outline → draft di latar belakang ---------- */

	/** Ide dalam antrian, urut waktu masuk. @return array id => ide */
	public static function queue( $all = null ) {
		$all = null === $all ? self::all() : $all;
		$q   = array_filter( $all, function ( $r ) {
			return ! empty( $r['queued'] );
		} );
		uasort( $q, function ( $x, $y ) {
			return (int) $x['queued'] <=> (int) $y['queued'];
		} );
		return $q;
	}

	private static function worker_alive() {
		wp_cache_delete( 'gwp_wr_worker', 'options' );
		$t = (int) get_option( 'gwp_wr_worker' );
		return $t && ( time() - $t ) < self::STALE;
	}

	/** Pastikan ada pekerja untuk antrian: lewat WP-Cron (tidak bergantung halaman tetap terbuka). */
	public static function kick( $only_if_dead = false ) {
		if ( self::worker_alive() || ! self::queue() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'gwp_wr_worker' ) ) {
			wp_schedule_single_event( time(), 'gwp_wr_worker' );
		}
		spawn_cron();
	}

	/** Masukkan ide ke antrian otomatis (riset + outline bila belum, lalu tulis draft). */
	public static function ajax_auto() {
		self::guard();
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi.' ) );
		}
		$ids   = array_filter( array_map( 'sanitize_key', (array) ( $_POST['ids'] ?? array() ) ) ); // phpcs:ignore
		$extra = (array) ( $_POST['extra'] ?? array() ); // phpcs:ignore
		$len   = in_array( $_POST['length'] ?? '', array( 'pendek', 'sedang', 'panjang' ), true ) ? sanitize_key( $_POST['length'] ) : ''; // phpcs:ignore
		$n     = self::mutate( function ( &$a ) use ( $ids, $extra, $len ) {
			$n = 0;
			$t = time();
			foreach ( $ids as $i => $id ) {
				if ( empty( $a[ $id ] ) || ! empty( $a[ $id ]['queued'] ) || ( ! empty( $a[ $id ]['busy'] ) && $t - (int) ( $a[ $id ]['busy_since'] ?? 0 ) < self::STALE ) ) {
					continue;
				}
				$a[ $id ]['queued']     = $t + $i; // urutan sesuai klik
				$a[ $id ]['error']      = '';
				$a[ $id ]['auto_extra'] = mb_substr( sanitize_textarea_field( wp_unslash( (string) ( $extra[ $id ] ?? '' ) ) ), 0, 1000 );
				if ( $len ) {
					$a[ $id ]['length'] = $len;
				}
				$n++;
			}
			return $n;
		} );
		if ( self::worker_alive() ) {
			wp_send_json_success( array( 'queued' => $n ) );
		}
		// Belum ada pekerja: jawab browser, lalu proses antrian di permintaan ini juga.
		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'queued' => $n ) ) );
		self::worker();
		exit;
	}

	/** Buang draft duplikat dari tab "Draft siap" (hanya draft, bukan artikel terbit). */
	public static function ajax_trash_draft() {
		self::guard();
		$pid = (int) self::param( 'pid' );
		if ( ! $pid || ! in_array( get_post_status( $pid ), array( 'draft', 'pending', 'auto-draft' ), true ) || ! current_user_can( 'delete_post', $pid ) ) {
			wp_send_json_error( array( 'message' => 'Hanya draft yang bisa dibuang dari sini.' ) );
		}
		wp_trash_post( $pid );
		wp_send_json_success();
	}

	/** Keluarkan draft dari tab "Draft siap" (draft-nya tetap ada di Posts). */
	public static function ajax_ready_hide() {
		self::guard();
		GWP_Ready::hide( (int) self::param( 'pid' ) );
		wp_send_json_success();
	}

	public static function ajax_unqueue() {
		self::guard();
		$id = sanitize_key( self::param( 'id' ) );
		self::mutate( function ( &$a ) use ( $id ) {
			if ( isset( $a[ $id ] ) ) {
				unset( $a[ $id ]['queued'] );
			}
		} );
		wp_send_json_success();
	}

	/** Proses antrian satu per satu sampai habis (satu pekerja saja pada satu waktu). */
	public static function worker() {
		if ( ! add_option( 'gwp_wr_worker', time(), '', 'no' ) ) {
			if ( self::worker_alive() ) {
				return; // pekerja lain sedang jalan
			}
			update_option( 'gwp_wr_worker', time(), false ); // pekerja lama mati: ambil alih
		}
		ignore_user_abort( true );
		$done = false;
		register_shutdown_function( function () use ( &$done ) {
			if ( ! $done ) {
				delete_option( 'gwp_wr_worker' );
				// Proses terhenti (batas waktu PHP): lanjutkan sisa antrian lewat WP-Cron.
				if ( GWP_Writer::queue() ) {
					wp_schedule_single_event( time() + 30, 'gwp_wr_worker' );
				}
			}
		} );
		for ( $round = 0; $round < 50; $round++ ) {
			$q = self::queue();
			if ( ! $q ) {
				break;
			}
			$id = key( $q );
			$r  = current( $q );
			update_option( 'gwp_wr_worker', time(), false );
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 900 ); // phpcs:ignore
			}
			$extra = (string) ( $r['auto_extra'] ?? '' );
			$res   = true;
			try {
				if ( empty( $r['outline'] ) || empty( $r['notes'] ) ) {
					self::put( $id, array( 'busy' => 'outline', 'busy_since' => time(), 'error' => '' ) );
					GWP_AI::$note = '';
					$res = self::do_outline( array( 'id' => $id, 'extra' => $extra ) );
				}
				if ( ! is_wp_error( $res ) && self::get( $id ) ) {
					update_option( 'gwp_wr_worker', time(), false );
					self::put( $id, array( 'busy' => 'draft', 'busy_since' => time() ) );
					GWP_AI::$note = '';
					$res = self::do_draft( array( 'id' => $id, 'extra' => $extra ) );
				}
			} catch ( Throwable $e ) {
				$res = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() );
			}
			if ( self::get( $id ) ) { // berhasil jadi draft = ide sudah dihapus dari daftar
				$upd = array( 'busy' => '', 'busy_since' => 0, 'queued' => 0 );
				if ( is_wp_error( $res ) ) {
					$upd['error'] = $res->get_error_message();
				}
				self::put( $id, $upd );
			}
		}
		$done = true;
		delete_option( 'gwp_wr_worker' );
	}

	/* ---------- Langkah 1: ide judul ---------- */

	/**
	 * Kata kunci yang tidak boleh dijadikan bahan ide: konten seksual eksplisit, dan apa pun yang
	 * menggabungkan unsur seksual dengan anak/remaja/sekolah.
	 */
	public static function unsafe_query( $q ) {
		$q = ' ' . mb_strtolower( (string) $q ) . ' ';
		if ( preg_match( '/hentai|porn|bokep|\bjav\b|\bsex|\bseks|\bngentot|telanjang|\bbugil|\bnude|\bnsfw|\br-?18\b|18\+|\blewd|\berotic|\berotis|\boppai\b|\bloli|\bshota|\blolicon|\bshotacon|\bdoujin/u', $q ) ) {
			return true;
		}
		$sexual = preg_match( '/ecchi|fanservice|\bmesum|\bhot\b|\bseksi|\bsexy|romantis dewasa|\bdewasa\b|\bpanas\b|\bbikini|\bbra\b|\bcelana dalam/u', $q );
		$minor  = preg_match( '/\banak|\bbocah|\bsekolah|\bsmp\b|\bsma\b|\bsd\b|\bschool|\bstudent|\bsiswa|\bmurid|\bremaja|\bteen|\bunder ?age|\bdi bawah umur|\bkid/u', $q );
		return $sexual && $minor;
	}

	public static function do_ideas( $a ) {
		$fmts  = self::formats();
		$lang  = self::lang();
		$brand = GWP_Settings::brand();
		$seed  = $a['seed'];
		$warn  = array();

		// --- Data Search Console ---
		$gsc_rows = array(); // kata kunci yang dipakai untuk bukti per ide
		$gsc_txt  = '';
		$rise_txt = '';
		if ( $a['gsc'] && GWP_Gsc::connected() ) {
			if ( '' !== $seed ) {
				$rel = GWP_Gsc::related( $seed, 60 );
				if ( is_wp_error( $rel ) ) {
					$warn[] = 'Search Console: ' . $rel->get_error_message();
				} elseif ( $rel ) {
					$gsc_rows = $rel;
					$lines    = array();
					$rel      = array_values( array_filter( $rel, function ( $r ) {
						return ! self::unsafe_query( $r['q'] );
					} ) );
					$gsc_rows = $rel;
					foreach ( array_slice( $rel, 0, 50 ) as $r ) {
						$lines[] = '- ' . $r['q'] . ' | ' . $r['imp'] . ' impresi | posisi ' . $r['pos'] . ' | muncul: ' . mb_strimwidth( $r['page'], 0, 70, '…' );
					}
					$gsc_txt = implode( "\n", $lines );
				} else {
					$warn[] = 'Belum ada kata kunci di Search Console yang mirip "' . $seed . '" (90 hari) — ide dibuat dari sumber lain. Coba topik yang lebih umum atau kata yang biasa diketik orang.';
				}
			}
			$data = GWP_Gsc::fresh_data();
			if ( is_wp_error( $data ) ) {
				$warn[] = 'Search Console: ' . $data->get_error_message();
			} else {
				$opps  = $data['opps'];
				$match = function ( $q ) use ( $seed ) {
					return '' === $seed || GWP_Gsc::coverage( $seed, $q ) >= 0.5;
				};
				$lines = array();
				foreach ( (array) ( $opps['rising'] ?? array() ) as $r ) {
					if ( $match( $r['q'] ) && count( $lines ) < 25 && ! self::unsafe_query( $r['q'] ) ) {
						$lines[]    = '- ' . $r['q'] . ' | ' . $r['now'] . ' impresi 7 hari (' . ( null === $r['growth'] ? 'baru muncul' : '+' . $r['growth'] . '%' ) . ') | posisi ' . $r['pos'] . ' | ' . ( $r['covered'] ? 'sudah ada artikel: ' . mb_strimwidth( $r['page'], 0, 60, '…' ) : 'belum ada artikel yang pas' );
						$gsc_rows[] = array( 'q' => $r['q'], 'imp' => $r['now'], 'pos' => $r['pos'], 'rising' => true );
					}
				}
				$rise_txt = implode( "\n", $lines );
				if ( '' === $seed ) {
					$lines = array();
					foreach ( (array) ( $opps['gap'] ?? array() ) as $r ) {
						if ( count( $lines ) < 40 && ! self::unsafe_query( $r['q'] ) ) {
							$lines[]    = '- ' . $r['q'] . ' | ' . $r['imp'] . ' impresi/28 hari | posisi ' . $r['pos'] . ' | muncul: ' . mb_strimwidth( $r['page'], 0, 70, '…' );
							$gsc_rows[] = array( 'q' => $r['q'], 'imp' => $r['imp'], 'pos' => $r['pos'] );
						}
					}
					$gsc_txt = implode( "\n", $lines );
				}
			}
		}

		// --- Google Trends (Trending now) ---
		$trends    = array();
		$trend_txt = '';
		if ( $a['trends'] ) {
			foreach ( $a['geos'] as $g ) {
				$t = GWP_Trends::fetch( $g );
				if ( is_wp_error( $t ) ) {
					$warn[] = $t->get_error_message();
				} else {
					$trends = array_merge( $trends, $t );
				}
			}
			$trend_txt = $trends ? GWP_Trends::brief( $trends ) : '';
		}

		// --- Riset web ---
		$promo = ! empty( $a['promo'] ) && GWP_Promo::available();
		$notes = '';
		if ( $a['web'] && ( '' !== $seed || $promo ) ) {
			$prompt  = ( '' !== $seed ? "Topik: {$seed}\n" : '' ) . ( $promo ? 'Calon pembaca: ' . GWP_Settings::get( 'promo_audience' ) . "\n" : '' ) . 'Tanggal sekarang: ' . wp_date( 'j F Y' ) . "\n\n";
			$prompt .= 'Cari di web apa yang sedang banyak dicari dan dibahas orang tentang topik ini (terutama pembaca Indonesia bila relevan): pertanyaan yang sering diajukan, judul/sudut pandang populer, judul/produk/tempat yang sedang tren tahun ini, dan celah topik yang jarang dibahas. ';
			$prompt .= 'Tulis temuan sebagai poin-poin ringkas (maks. 400 kata). Jangan menulis artikel.';
			$r = GWP_AI::research( $prompt, 'Anda peneliti konten untuk media online ' . $brand . ' (topik: ' . GWP_Settings::niche() . ').', 4 );
			if ( ! is_wp_error( $r ) ) {
				$notes = mb_substr( $r['text'], 0, 6000 );
			} else {
				$warn[] = 'Riset web gagal: ' . mb_strimwidth( $r->get_error_message(), 0, 300, '…' );
			}
		}

		// Ide dari kartu Peluang SEO: artikel lama + kata kuncinya sebagai bahan utama.
		$ctx = (string) ( $a['context'] ?? '' );
		foreach ( (array) ( $a['rows'] ?? array() ) as $r ) {
			if ( ! self::unsafe_query( $r['q'] ?? '' ) ) {
				$gsc_rows[] = $r;
			}
		}

		$anime_txt = ! empty( $a['anime'] ) ? GWP_Anime::catalog_text( $seed, 150 ) : '';
		if ( '' === $seed && '' === $gsc_txt && '' === $rise_txt && '' === $trend_txt && '' === $anime_txt && ! $promo ) {
			return new WP_Error( 'gwp_wr', 'Tidak ada bahan ide: isi topik, atau pastikan Search Console / Google Trends bisa diambil. ' . implode( ' ', $warn ) );
		}

		$existing = self::existing_titles( '' !== $seed ? $seed : '', 40 );
		$done_kw  = array_slice( array_keys( self::done() ), -60 );
		$fmt_line = 'campur' === $a['format']
			? 'Campur format secara seimbang: ' . implode( ', ', array_keys( $fmts ) ) . '.'
			: 'Semua ide memakai format: ' . $a['format'] . ' (' . $fmts[ $a['format'] ] . ').';

		$rules = array(
			"Tulis judul dan focus_keyword dalam {$lang}.",
			"Format yang dikenal: listicle (judul berangka, mis. '10 …'), tips (tips & trik/cara), panduan (panduan lengkap), perbandingan (A vs B), explainer (Apa itu …)" . ( isset( $fmts['listicle_anime'] ) ? ", listicle_anime (daftar berangka yang SETIAP itemnya judul anime, mis. '10 Anime Isekai Terbaik')" : '' ) . '.',
			'Judul jelas, spesifik, maks. ±65 karakter, tanpa clickbait. Untuk listicle sebut jumlahnya.',
			'focus_keyword: 2–4 kata yang benar-benar diketik orang di Google. Bila ide menargetkan kata kunci dari Search Console, pakai kata kunci itu (boleh dirapikan) sebagai focus_keyword dan isi target_query dengan kata kunci aslinya persis.',
			'angle: 1 kalimat sudut pandang/isi yang membuat artikel ini berbeda.',
			'Hindari ide yang sama dengan judul artikel yang sudah ada di situs.',
			'source: gsc = dari kata kunci Search Console (28/90 hari); rising = dari kata kunci yang SEDANG NAIK; trend = dari Google Trends; web = dari riset web; anime = dari DATABASE ANIME situs; promo = dari kebutuhan calon pelanggan di PROFIL LAYANAN; ai = ide sendiri. promo_hook: isi string kosong bila tidak ada PROFIL LAYANAN.',
			'Jangan pernah mengusulkan ide yang bersifat seksual eksplisit, dan jangan pernah mengusulkan ide yang menyeksualisasi anak, remaja, murid sekolah, atau karakter di bawah umur. Abaikan kata kunci seperti itu sepenuhnya.',
		);
		if ( '' !== $ctx ) {
			$rules[] = 'IDE DARI PELUANG SEO: usulkan artikel BARU yang melengkapi artikel lama di bagian "ARTIKEL LAMA" (bukan menulis ulang atau menyaingi artikel itu). Ambil kata kunci yang tidak terjawab tuntas oleh artikel lama (posisi jauh, maksud pencarian berbeda, sub-topik, versi tahun terbaru, pertanyaan turunan) dan jadikan artikel khusus. Artikel baru nantinya saling menautkan dengan artikel lama.';
		}
		if ( $gsc_txt || $rise_txt ) {
			$rules[] = 'PRIORITAS UTAMA: kata kunci Search Console yang impresinya besar tapi posisinya > 10 atau "belum ada artikel yang pas" — situs sudah dipercaya Google untuk topik itu, jadi artikel khusus berpeluang besar ranking. Kata kunci yang sudah ditangani artikel yang pas (posisi ≤ 10) jangan dijadikan ide baru. Gabungkan kata kunci yang maksudnya sama menjadi satu ide.';
		}
		if ( $rise_txt ) {
			$rules[] = 'Kata kunci SEDANG NAIK boleh dijadikan ide yang lebih timely (mis. explainer "apa itu …", panduan cepat), selama masih berguna beberapa minggu ke depan.';
		}
		if ( $trend_txt ) {
			$rules[] = 'GOOGLE TRENDS: pilih HANYA topik yang benar-benar relevan dengan niche ' . $brand . ' (' . GWP_Settings::niche() . '). Abaikan topik di luar niche itu, terutama politik, kriminal, bencana, dan olahraga/gosip yang tidak berkaitan. Bila tidak ada yang relevan, jangan memaksakan. Ide dari tren boleh timely (explainer/panduan cepat) — tapi tetap sudut pandang yang berguna, bukan menyalin berita.';
		}
		if ( $anime_txt ) {
			$rules[] = self::anime_rule();
		}
		if ( $promo ) {
			$rules[] = GWP_Promo::idea_rule();
		}
		if ( ! $rise_txt && ! $trend_txt ) {
			$rules[] = 'Utamakan topik EVERGREEN (tetap relevan berbulan-bulan); jangan mengusulkan berita sesaat (rumor, rilis minggu ini).';
		}
		$system = 'Anda editor SEO untuk media online ' . $brand . ' (topik: ' . GWP_Settings::niche() . ') dengan pembaca Indonesia. Semua ide harus sesuai niche ini. '
			. "Tugas: mengusulkan ide artikel yang berpeluang ranking dan banyak dicari di Google.\nATURAN:\n- " . implode( "\n- ", $rules );

		$brief  = ( '' !== $seed ? "Topik/kata kunci awal: {$seed}\n" : ( $promo ? "Topik bebas: pilih dari kebutuhan calon pelanggan di PROFIL LAYANAN dan data di bawah.\n" : "Topik bebas: pilih dari data di bawah.\n" ) ) . "Jumlah ide: {$a['count']}\n{$fmt_line}\nTanggal sekarang: " . wp_date( 'j F Y' ) . "\n";
		$brief .= '' !== $ctx ? "\nARTIKEL LAMA (dari Peluang SEO):\n{$ctx}\n" : '';
		$brief .= $gsc_txt ? "\nKATA KUNCI DARI SEARCH CONSOLE " . ( '' !== $seed ? '(mengandung topik, 90 hari)' : '(punya impresi tapi belum ada artikel yang pas, 28 hari)' ) . " — kata kunci | impresi | posisi rata-rata | halaman situs yang muncul:\n{$gsc_txt}\n" : '';
		$brief .= $rise_txt ? "\nKATA KUNCI YANG SEDANG NAIK DI SEARCH CONSOLE (7 hari terakhir vs 7 hari sebelumnya):\n{$rise_txt}\n" : '';
		$brief .= $trend_txt ? "\nGOOGLE TRENDS — SEDANG MELONJAK HARI INI:\n{$trend_txt}\n" : '';
		$brief .= $existing ? "\nJUDUL ARTIKEL YANG SUDAH ADA DI SITUS (jangan diulang):\n- " . implode( "\n- ", wp_list_pluck( $existing, 'title' ) ) . "\n" : '';
		$brief .= $done_kw ? "\nKATA KUNCI/JUDUL YANG SUDAH DIBUATKAN DRAFT (jangan diulang):\n- " . implode( "\n- ", $done_kw ) . "\n" : '';
		$brief .= $notes ? "\nHASIL RISET WEB (tren & pertanyaan populer):\n{$notes}\n" : '';
		$brief .= $promo ? GWP_Promo::brief() : '';
		$brief .= $anime_txt ? "\nDATABASE ANIME DI SITUS (judul | info | genre/musim/studio, yang paling relevan dulu):\n{$anime_txt}\n" : '';

		$sources = array( 'gsc', 'rising', 'trend', 'web', 'anime', 'promo', 'ai' );
		$schema  = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'ideas' => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'title'         => array( 'type' => 'STRING' ),
							'focus_keyword' => array( 'type' => 'STRING' ),
							'format'        => array( 'type' => 'STRING', 'enum' => array_keys( $fmts ) ),
							'angle'         => array( 'type' => 'STRING' ),
							'source'        => array( 'type' => 'STRING', 'enum' => $sources ),
							'target_query'  => array( 'type' => 'STRING' ),
							'promo_hook'    => array( 'type' => 'STRING' ),
						),
						'required'         => array( 'title', 'focus_keyword', 'format', 'angle', 'source', 'target_query', 'promo_hook' ),
						'propertyOrdering' => array( 'title', 'focus_keyword', 'format', 'angle', 'source', 'target_query', 'promo_hook' ),
					),
				),
			),
			'required'   => array( 'ideas' ),
		);
		$res = GWP_AI::generate_json( array( array( 'text' => $brief ) ), $system, $schema );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$n   = 0;
		$ids = array();
		$now = time();
		foreach ( array_slice( (array) ( $res['ideas'] ?? array() ), 0, $a['count'] ) as $i => $idea ) {
			$title = sanitize_text_field( $idea['title'] ?? '' );
			if ( '' === $title ) {
				continue;
			}
			$kw     = sanitize_text_field( $idea['focus_keyword'] ?? '' );
			$fmt    = array_key_exists( $idea['format'] ?? '', $fmts ) ? $idea['format'] : ( 'campur' === $a['format'] ? 'panduan' : $a['format'] );
			$src    = in_array( $idea['source'] ?? '', $sources, true ) ? $idea['source'] : 'ai';
			$target = sanitize_text_field( $idea['target_query'] ?? '' );
			$ev     = self::evidence( $gsc_rows, $kw, $target );
			$trend  = 'trend' === $src ? self::trend_match( $trends, $title . ' ' . $kw . ' ' . $target ) : null;
			$id     = 'i' . strtolower( wp_generate_password( 10, false, false ) );
			self::put( $id, array(
				'title'   => $title,
				'kw'      => $kw,
				'format'  => $fmt,
				'angle'   => sanitize_text_field( $idea['angle'] ?? '' ),
				'seed'    => '' !== $seed ? $seed : ( 'trend' === $src ? 'Google Trends' : ( $promo && 'promo' === $src ? GWP_Promo::name() : 'Search Console' ) ),
				'promo'   => $promo ? 1 : 0,
				'promo_hook' => $promo ? sanitize_text_field( $idea['promo_hook'] ?? '' ) : '',
				'status'  => 'idea',
				'source'  => $src,
				'gsc'     => $ev,
				'trend'   => $trend,
				'similar' => self::similar( $kw ? $kw : $title ),
				'anime'   => ! empty( $a['anime'] ) ? GWP_Anime::find_in( $title . ' ' . $kw . ' ' . $target . ' ' . ( $idea['angle'] ?? '' ), 8 ) : array(),
				'batch'   => (string) ( $a['batch'] ?? '' ),
				'from_pid' => (int) ( $a['from_pid'] ?? 0 ),
				'created' => $now - $i, // urutan tetap sesuai usulan AI
			) );
			$n++;
			$ids[] = $id;
		}
		if ( ! $n ) {
			return new WP_Error( 'gwp_wr', 'AI tidak mengusulkan ide. Coba kata kunci lain.' . ( $warn ? ' ' . implode( ' ', $warn ) : '' ) );
		}
		return array(
			'count'  => $n,
			'ids'    => $ids,
			'web'    => '' !== $notes,
			'gsc'    => count( $gsc_rows ),
			'trends' => count( $trends ),
			'warn'   => implode( ' ', $warn ),
			'note'   => GWP_AI::$note,
		);
	}

	/** Bukti Search Console untuk satu ide: kata kunci yang cocok, total impresi, posisi rata-rata. */
	public static function evidence( $rows, $kw, $target ) {
		if ( ! $rows ) {
			return null;
		}
		$hit = array();
		foreach ( $rows as $r ) {
			$q = mb_strtolower( $r['q'] );
			if ( ( '' !== $target && mb_strtolower( $target ) === $q )
				|| ( '' !== $kw && GWP_Gsc::coverage( $kw, $q ) >= 0.75 && GWP_Gsc::coverage( $q, $kw ) >= 0.5 ) ) {
				$hit[ $q ] = $r;
			}
		}
		if ( ! $hit ) {
			return null;
		}
		usort( $hit, function ( $a, $b ) {
			return $b['imp'] <=> $a['imp'];
		} );
		$imp = 0;
		$pw  = 0;
		$top = array();
		foreach ( $hit as $r ) {
			$imp += (int) $r['imp'];
			$pw  += (float) $r['pos'] * (int) $r['imp'];
			if ( count( $top ) < 8 ) {
				$top[] = array( 'q' => $r['q'], 'imp' => (int) $r['imp'], 'pos' => (float) $r['pos'] );
			}
		}
		return array(
			'imp'     => $imp,
			'pos'     => round( $pw / max( 1, $imp ), 1 ),
			'queries' => $top,
			'rising'  => (bool) array_filter( $hit, function ( $r ) {
				return ! empty( $r['rising'] );
			} ),
		);
	}

	/** Item Google Trends yang paling cocok dengan ide. */
	public static function trend_match( $trends, $text ) {
		$best  = null;
		$score = 0;
		foreach ( $trends as $t ) {
			$s = GWP_Gsc::coverage( $t['title'], $text );
			if ( $s > $score ) {
				$score = $s;
				$best  = $t;
			}
		}
		return ( $best && $score >= 0.5 ) ? array( 'title' => $best['title'], 'traffic' => $best['traffic'], 'geo' => $best['geo'], 'news' => array_slice( $best['news'], 0, 2 ) ) : null;
	}

	/* ---------- Langkah 2: riset web + outline ---------- */

	public static function do_outline( $a ) {
		$r     = self::get( $a['id'] );
		$fmts  = self::formats();
		$fmt   = $r['format'] ?? 'panduan';
		$lang  = self::lang();
		$brand = GWP_Settings::brand();

		$prompt  = "Judul artikel: {$r['title']}\nFormat: {$fmts[ $fmt ]}\nFocus keyword: {$r['kw']}\n" . ( ! empty( $r['angle'] ) ? "Sudut pandang: {$r['angle']}\n" : '' );
		$prompt .= 'Tanggal sekarang: ' . wp_date( 'j F Y' ) . "\n" . ( $a['extra'] ? "Catatan penulis: {$a['extra']}\n" : '' ) . "\n";
		$promo   = ! empty( $r['promo'] ) && GWP_Promo::available();
		$prompt .= $promo ? 'Pembaca sasaran: ' . GWP_Settings::get( 'promo_audience' ) . "\n\n" : '';
		$prompt .= 'Lakukan riset di web untuk artikel ini. Kumpulkan FAKTA yang akurat dan terbaru: nama resmi, judul resmi, angka, tanggal, harga, spesifikasi, lokasi, langkah-langkah, aturan, studio/pembuat, platform. '
			. 'Utamakan sumber resmi dan media terpercaya; bila sumber saling bertentangan, sebutkan. Untuk listicle, kumpulkan kandidat item yang paling layak beserta fakta pendukung tiap item; untuk daftar anime catat juga judul romaji resmi (seperti di AniList) dan judul Inggris resmi tiap anime. '
			. 'Tulis hasilnya sebagai CATATAN RISET berupa poin-poin (bukan artikel), sebutkan nama sumber di akhir tiap poin, maks. 1200 kata.';
		$res = GWP_AI::research( $prompt, 'Anda peneliti fakta untuk media online ' . $brand . '. Teliti, jangan mengarang; tandai hal yang tidak pasti.', 6 );
		$no_web = is_wp_error( $res );
		if ( $no_web ) {
			// Pencarian web tidak tersedia (kuota/billing/fitur mati): outline tetap dibuat dari pengetahuan AI, fakta ditandai [CEK].
			GWP_AI::$note = trim( GWP_AI::$note . ' ⚠ Riset web gagal, outline dibuat tanpa pencarian web: detail yang tidak pasti dilewati atau ditandai [CEK]. Penyebab: ' . mb_strimwidth( $res->get_error_message(), 0, 260, '…' ) );
			$res = array( 'text' => '(Tidak ada riset web. Susun dari pengetahuan umum yang mapan; lewati detail spesifik yang tidak pasti, dan beri [CEK: …] hanya pada beberapa klaim penting yang harus ada.)', 'sources' => array() );
		}
		$notes   = mb_substr( $res['text'], 0, 14000 );
		$sources = array();
		foreach ( (array) $res['sources'] as $s ) {
			$u = esc_url_raw( $s['url'] ?? '' );
			if ( $u ) {
				$sources[] = array( 'url' => $u, 'title' => sanitize_text_field( $s['title'] ?? '' ) );
			}
		}

		$system = "Anda editor SEO media online {$brand}. Susun OUTLINE artikel dalam {$lang} dari catatan riset.\nATURAN:\n- "
			. implode( "\n- ", array(
				self::format_guide( $fmt, false ),
				$no_web ? 'TIDAK ADA riset web: pakai hanya pengetahuan umum yang mapan. Detail spesifik yang tidak kamu yakini (angka, tanggal, harga, jadwal) LEWATI saja; beri [CEK: …] hanya pada maks. 5 klaim penting yang memang harus ada.' : 'Gunakan hanya fakta yang ada di catatan riset. Item/poin yang tidak didukung catatan jangan dimasukkan.',
				'title: boleh memperbaiki judul agar lebih menarik dan sesuai isi (ikuti ATURAN JUDUL). Untuk listicle, jumlah item di judul harus sama dengan jumlah section item.',
				GWP_Ajax::headline_rules(),
				'sections: tiap section punya heading (H2) dan 2–5 points singkat berisi fakta/isi yang akan ditulis (bukan kalimat panjang).',
				'faq: 0–5 pertanyaan yang benar-benar dicari pembaca tentang topik ini (kandidat; penulis memilih memakai bagian FAQ atau tidak saat menulis draft). Kosongkan bila tidak ada pertanyaan yang wajar.',
			) ) . ( $promo ? "\n- " . GWP_Promo::outline_rule( (string) ( $r['promo_hook'] ?? '' ) ) : '' ) . ( 'listicle_anime' === $fmt ? "\n- LISTICLE ANIME: satu section per anime; heading \"N. Judul Anime\"; poin pertama persis \"Romaji: <judul romaji resmi AniList> | Inggris: <judul Inggris resmi>\". Jangan menulis penanda [[ANIME]] di outline." : '' );
		$brief  = "Judul awal: {$r['title']}\nFocus keyword: {$r['kw']}\nFormat: {$fmts[ $fmt ]}\n" . ( ! empty( $r['angle'] ) ? "Sudut pandang: {$r['angle']}\n" : '' );
		$brief .= $a['extra'] ? "Catatan penulis: {$a['extra']}\n" : '';
		$brief .= self::gsc_brief( $r );
		$brief .= $promo ? GWP_Promo::brief() : '';
		$brief .= "\nCATATAN RISET:\n{$notes}";
		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'title'         => array( 'type' => 'STRING' ),
				'focus_keyword' => array( 'type' => 'STRING' ),
				'intro'         => array( 'type' => 'STRING' ),
				'sections'      => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'heading' => array( 'type' => 'STRING' ),
							'points'  => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
						),
						'required'   => array( 'heading', 'points' ),
					),
				),
				'faq'           => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
			),
			'required'         => array( 'title', 'focus_keyword', 'intro', 'sections', 'faq' ),
			'propertyOrdering' => array( 'title', 'focus_keyword', 'intro', 'sections', 'faq' ),
		);
		$o = GWP_AI::generate_json( array( array( 'text' => $brief ) ), $system, $schema );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$text = '# ' . sanitize_text_field( $o['title'] ?? $r['title'] ) . "\n";
		if ( ! empty( $o['intro'] ) ) {
			$text .= 'Pembuka: ' . sanitize_text_field( $o['intro'] ) . "\n";
		}
		foreach ( (array) ( $o['sections'] ?? array() ) as $sec ) {
			$text .= "\n## " . sanitize_text_field( $sec['heading'] ?? '' ) . "\n";
			foreach ( (array) ( $sec['points'] ?? array() ) as $pt ) {
				$text .= '- ' . sanitize_text_field( $pt ) . "\n";
			}
		}
		$faq = array_filter( array_map( 'sanitize_text_field', (array) ( $o['faq'] ?? array() ) ) );
		if ( $faq ) {
			$text .= "\n## FAQ (opsional)\n- " . implode( "\n- ", $faq ) . "\n";
		}
		$title = sanitize_text_field( $o['title'] ?? '' );
		$kw    = sanitize_text_field( $o['focus_keyword'] ?? '' );
		self::put( $a['id'], array(
			'title'    => $title ? $title : $r['title'],
			'kw'       => $kw ? $kw : $r['kw'],
			'outline'  => trim( $text ),
			'notes'    => $notes,
			'sources'  => array_slice( $sources, 0, 12 ),
			'provider' => $res['provider'] ?? '',
			'status'   => 'outlined',
			'note'     => GWP_AI::$note,
		) );
		return array( 'id' => $a['id'], 'sources' => count( $sources ), 'note' => GWP_AI::$note );
	}

	/* ---------- Langkah 3: tulis draft ---------- */

	public static function do_draft( $a ) {
		$r = self::get( $a['id'] );
		if ( empty( $r['outline'] ) || empty( $r['notes'] ) ) {
			return new WP_Error( 'gwp_wr', 'Buat outline dulu (riset web belum ada).' );
		}
		$o      = GWP_Settings::get();
		$fmts   = self::formats();
		$fmt    = $r['format'] ?? 'panduan';
		$lang   = self::lang();
		$brand  = GWP_Settings::brand();
		$len    = $r['length'] ?? 'sedang';
		$words  = array( 'pendek' => '600–800', 'sedang' => '1000–1400', 'panjang' => '1600–2200' );
		$cats   = GWP_YouTube::categories();
		$catdef = (int) get_option( 'default_category' );
		$links  = self::internal_links( (string) $r['kw'], (string) ( $r['seed'] ?? '' ), (string) $r['title'], wp_list_pluck( (array) ( $r['anime'] ?? array() ), 'title' ) );
		$from   = (int) ( $r['from_pid'] ?? 0 );
		if ( $from && 'publish' === get_post_status( $from ) ) { // ide dari Peluang SEO: artikel lama wajib ditautkan.
			$fl    = array( 'title' => html_entity_decode( get_the_title( $from ), ENT_QUOTES, 'UTF-8' ), 'url' => get_permalink( $from ) );
			$links = array_merge( array( $fl ), array_values( array_filter( $links, function ( $l ) use ( $fl ) {
				return $l['url'] !== $fl['url'];
			} ) ) );
		}

		$faq   = ! empty( $r['faq'] );
		$rules = array(
			$from && 'publish' === get_post_status( $from ) ? 'Artikel ini melengkapi artikel lama "' . get_the_title( $from ) . '" (artikel pertama di daftar ARTIKEL TERKAIT): tautkan artikel itu sekali secara natural di bagian yang relevan, dengan teks jangkar yang memuat kata dari judulnya.' : '',
			self::format_guide( $fmt, $faq ),
			$faq
				? 'FAQ: tulis bagian FAQ di akhir sebelum penutup (H2 "FAQ", tiap pertanyaan H3, jawaban 2–3 kalimat). Pakai 3–5 pertanyaan dari outline yang benar-benar wajar ditanyakan pembaca; jangan mengulang isi artikel kata per kata.'
				: 'JANGAN menulis bagian FAQ atau tanya-jawab, abaikan bagian "FAQ (opsional)" di outline. Pertanyaan penting cukup dijawab di dalam isi artikel.',
			'Ikuti OUTLINE (urutan dan heading boleh dihaluskan bahasanya). Abaikan baris outline yang tidak didukung catatan riset.',
			'AKURASI: gunakan hanya fakta dari CATATAN RISET dan DATA DATABASE ANIME (bila ada; data itu sudah terverifikasi, pakai tanpa [CEK]). Jangan mengarang angka, tanggal, harga, nama, atau kutipan. Detail yang tidak ada di sumber itu LEWATI saja — jangan menulis bahwa datanya tidak ada. Penanda [CEK: klaim] hanya untuk klaim penting yang wajib ada tapi belum didukung sumber, maks. 3 per artikel.',
			'SUARA PEMBACA: artikel ditulis untuk pembaca, bukan laporan riset. DILARANG menyebut proses riset, verifikasi, atau kelengkapan data di teks maupun judul — mis. "perlu diverifikasi", "perlu dicek", "belum tersedia dalam hasil riset", "berdasarkan hasil riset", "data belum lengkap", "bukan jaminan". Tulis dengan yakin tentang hal yang didukung sumber, dan diam tentang yang tidak.',
			'Artikel harus siap terbit: JANGAN menulis penanda, catatan, atau tempat kosong untuk diisi penulis (mis. "[TAMBAHKAN: …]", "[isi di sini]"). Jangan mengaku punya pengalaman pribadi yang tidak ada.',
			'Tulis untuk manusia: pembuka 2–3 kalimat yang langsung menjawab maksud pencarian, paragraf pendek (2–4 kalimat), bahasa natural, tanpa basa-basi dan tanpa kalimat klise AI.',
			'focus_keyword muncul alami di paragraf pertama dan di salah satu subjudul. Jangan diulang berlebihan.',
			'LINK INTERNAL: bila relevan, tautkan 2–4 artikel dari daftar ARTIKEL TERKAIT DI SITUS memakai <a href="URL persis dari daftar">teks jangkar alami</a>. Teks jangkar WAJIB memuat nama (tokoh, grup, judul, produk) yang juga tertulis di judul artikel tujuan, dan kalimatnya harus membahas hal yang sama dengan artikel itu; jangan menautkan sebuah nama ke artikel tentang orang/hal lain. Link yang tidak memenuhi ini dihapus sistem. Jangan membuat URL lain dan jangan menulis link ke situs luar (referensi ditambahkan otomatis oleh sistem).',
			'Format content_html hanya memakai tag: <p>, <h2>, <h3>, <ul>, <ol>, <li>, <strong>, <em>, <blockquote>, <a>' . ( 'perbandingan' === $fmt ? ', <table>, <thead>, <tbody>, <tr>, <th>, <td>' : '' ) . '. Jangan menulis <h1> dan jangan mengulang judul di konten.',
			GWP_Ajax::headline_rules(),
			'title: ikuti ATURAN JUDUL, mengandung focus_keyword bila wajar. excerpt: 1–2 kalimat. meta_description: 140–155 karakter, mengandung focus_keyword.',
			'tags: 3–8 tag singkat. UTAMAKAN tag yang sudah ada di situs dengan ejaan persis sama.',
			'category_ids: pilih 1–2 ID kategori yang PALING sesuai, HANYA dari daftar kategori situs. Jangan mengarang ID.',
		);
		$rules = array_merge( $rules, GWP_Ajax::geo_rules( false, false ) );
		$promo = ! empty( $r['promo'] ) && GWP_Promo::available();
		if ( $promo ) {
			$rules = array_merge( $rules, GWP_Promo::draft_rules() );
		}
		// Artikel non-listicle tentang anime yang ada di database: pasang kartu Autonime untuk anime itu.
		if ( 'listicle_anime' !== $fmt && ! empty( $r['anime'] ) && class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) {
			$rules[] = 'KARTU ANIME: anime berikut punya halaman di situs: ' . implode( '; ', wp_list_pluck( $r['anime'], 'title' ) ) . '. Untuk anime yang benar-benar dibahas, sisipkan SATU KALI paragraf penanda <p>[[ANIME: judul persis seperti di daftar | ]]</p> tepat setelah paragraf pertama yang membahasnya (maks. 5 penanda). Sistem menggantinya dengan kartu anime dan gambar — jangan menulis gambar sendiri.';
		}
		if ( 'none' !== GWP_Settings::get( 'image_search' ) ) {
			$rules[] = 'GAMBAR (sistem mencari & memasang gambar; JANGAN menulis tag <img>): featured_query = kata kunci pencarian gambar utama artikel. images = daftar {heading, query}: '
				. ( in_array( $fmt, array( 'listicle', 'listicle_anime' ), true ) ? 'SATU untuk SETIAP item listicle, heading = teks subjudul item persis seperti di content_html.' : '2–3 gambar untuk subjudul yang paling visual, heading = teks subjudul persis seperti di content_html.' )
				. ' query = kata kunci spesifik untuk mesin pencari gambar (nama resmi produk/judul/tempat/tokoh, boleh bahasa Inggris atau bahasa aslinya; tambahkan kata seperti "official", "key visual", "poster", atau "photo" bila membantu), bukan kalimat panjang.';
		}
		$system = GWP_Settings::style_prompt() . "\n\nATURAN:\n- " . implode( "\n- ", array_filter( $rules ) );

		$catlst = array();
		foreach ( $cats as $cid => $name ) {
			$catlst[] = $cid . ': ' . $name;
		}
		$brief  = "Bahasa artikel: {$lang}\nGaya: {$o['tone']}\nPanjang target: {$words[ $len ]} kata\nFormat: {$fmts[ $fmt ]}\n";
		$brief .= "Judul: {$r['title']}\nFocus keyword: {$r['kw']}\nTanggal sekarang: " . wp_date( 'j F Y' ) . "\n";
		$brief .= $a['extra'] ? "Instruksi tambahan: {$a['extra']}\n" : '';
		$brief .= self::gsc_brief( $r );
		$brief .= $promo ? GWP_Promo::brief() . ( ! empty( $r['promo_hook'] ) ? 'Arah soft selling: ' . $r['promo_hook'] . "\n" : '' ) : '';
		// Soft selling dimatikan setelah outline dibuat: buang poin [SOFT SELLING] agar layanan tidak ikut ditulis.
		$outline = $promo ? (string) $r['outline'] : preg_replace( '/^\s*-\s*\[\s*SOFT SELLING\s*\].*$\R?/mi', '', (string) $r['outline'] );
		$brief .= "\nOUTLINE:\n{$outline}\n";
		$brief .= "\nCATATAN RISET (sumber fakta):\n{$r['notes']}\n";
		$db_anime = self::anime_facts( (string) $r['title'] . "\n" . (string) $r['outline'] );
		if ( $db_anime ) {
			$brief .= "\nDATA DATABASE ANIME (fakta terverifikasi dari halaman anime di situs; pakai tanpa [CEK]):\n" . $db_anime . "\n";
		}
		$brief .= $links ? "\nARTIKEL TERKAIT DI SITUS (untuk link internal):\n" . implode( "\n", array_map( function ( $l ) {
			return '- ' . $l['title'] . ' | ' . $l['url'];
		}, $links ) ) . "\n" : '';
		$brief .= "\nKATEGORI SITUS (ID: nama):\n" . implode( "\n", $catlst ) . "\n";
		$tags   = GWP_YouTube::popular_tags( 120 );
		$brief .= $tags ? "\nTAG YANG SUDAH ADA DI SITUS:\n" . implode( ', ', $tags ) . "\n" : '';

		$schema = array(
			'type'             => 'OBJECT',
			'properties'       => array(
				'title'            => array( 'type' => 'STRING' ),
				'content_html'     => array( 'type' => 'STRING' ),
				'excerpt'          => array( 'type' => 'STRING' ),
				'meta_description' => array( 'type' => 'STRING' ),
				'focus_keyword'    => array( 'type' => 'STRING' ),
				'tags'             => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
				'category_ids'     => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'INTEGER' ) ),
				'featured_query'   => array( 'type' => 'STRING' ),
				'images'           => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'             => 'OBJECT',
						'properties'       => array(
							'heading' => array( 'type' => 'STRING' ),
							'query'   => array( 'type' => 'STRING' ),
						),
						'required'         => array( 'heading', 'query' ),
						'propertyOrdering' => array( 'heading', 'query' ),
					),
				),
			),
			'required'         => array( 'title', 'content_html', 'excerpt', 'meta_description', 'focus_keyword', 'tags', 'category_ids', 'featured_query', 'images' ),
			'propertyOrdering' => array( 'title', 'content_html', 'excerpt', 'meta_description', 'focus_keyword', 'tags', 'category_ids', 'featured_query', 'images' ),
		);
		$res = GWP_AI::generate_json( array( array( 'text' => $brief ) ), $system, $schema );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$title   = sanitize_text_field( $res['title'] ?? '' );
		$content = trim( (string) ( $res['content_html'] ?? '' ) );
		if ( '' === $title || '' === $content ) {
			return new WP_Error( 'gwp_wr', 'Jawaban AI tidak berisi judul/konten. Coba lagi.' );
		}
		// Soft selling: link layanan (situs/WhatsApp) ikut daftar link yang boleh dipakai; label outline dibuang bila terbawa.
		$content = self::clean_links( wp_kses_post( $content ), $promo ? array_merge( $links, GWP_Promo::links() ) : $links );
		if ( $promo ) {
			$content = preg_replace( '/\[\s*SOFT SELLING\s*\]\s*:?\s*/i', '', $content );
		}
		if ( ! $faq ) {
			$content = self::strip_faq( $content );
		}
		// Draft Ide Artikel tanpa penanda [TAMBAHKAN: …] (bila AI tetap menulisnya, dibuang).
		$content = preg_replace( '~<p>\s*(?:<(?:strong|em|b)>\s*)*\[TAMBAHKAN:[^\]]*\]\s*(?:</(?:strong|em|b)>\s*)*</p>\s*~iu', '', $content );
		$content = preg_replace( '~\s*\[TAMBAHKAN:[^\]]*\]~iu', '', $content );
		$content = GWP_Metabox::mark_cek( $content );
		$content .= self::references( (array) ( $r['sources'] ?? array() ), $o['language'] );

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

		$pid = wp_insert_post( array(
			'post_type'     => 'post',
			'post_status'   => 'draft',
			'post_title'    => $title,
			'post_content'  => $content,
			'post_excerpt'  => sanitize_textarea_field( $res['excerpt'] ?? '' ),
			'post_author'   => get_current_user_id() ? get_current_user_id() : GWP_YouTube::author(),
			'post_category' => array_slice( $cat_ids, 0, 3 ),
			'tags_input'    => array_slice( $tag_list, 0, 10 ),
		), true );
		if ( is_wp_error( $pid ) ) {
			return $pid;
		}
		update_post_meta( $pid, '_gwp_idea_id', $a['id'] );
		update_post_meta( $pid, '_gwp_idea_format', $fmt );
		// Asal ide untuk Laporan SEO: sumber (gsc/trend/web/…), kata kunci, dan tanggal rencana bila dari Content Planner.
		update_post_meta( $pid, '_gwp_idea_source', sanitize_key( $r['source'] ?? '' ) );
		update_post_meta( $pid, '_gwp_idea_kw', sanitize_text_field( $r['kw'] ?? '' ) );
		if ( $promo ) {
			update_post_meta( $pid, '_gwp_promo', GWP_Promo::name() );
		}
		if ( ! empty( $r['plan_date'] ) ) {
			update_post_meta( $pid, '_gwp_plan_date', sanitize_text_field( $r['plan_date'] ) );
		}
		// Listicle anime: penanda [[ANIME: …]] → kartu Autonime + gambar (cover CPT / Google Images).
		$anime_notes = array();
		if ( false !== stripos( $content, '[[ANIME:' ) && class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) {
			@set_time_limit( 600 ); // phpcs:ignore — impor AniList + unduh gambar per item
			$built   = GWP_Anime::build( $content, (int) $pid, $title );
			$content = $built['content'];
			wp_update_post( array( 'ID' => $pid, 'post_content' => $content ) );
			$anime_notes = $built['notes'];
			// Featured image: kolase cover anime (tanpa AI), bila diaktifkan dan ada ≥3 gambar.
			$layout = GWP_Settings::get( 'anime_collage' );
			if ( 'off' !== $layout && count( $built['atts'] ) >= 3 && GWP_Collage::supported() ) {
				$cap   = implode( ', ', array_slice( $built['names'], 0, 6 ) );
				$color = GWP_Settings::get( 'collage_color' );
				$col   = GWP_Collage::make( $built['atts'], (int) $pid, $title, $title, $cap, $layout, array( 'banner' => GWP_Settings::get( 'collage_banner' ) ? $title : '', 'color' => $color ) );
				if ( ! is_wp_error( $col ) ) {
					set_post_thumbnail( $pid, $col );
					$anime_notes[] = 'Featured image: kolase ' . min( 6, count( $built['atts'] ) ) . ' anime' . ( GWP_Settings::get( 'collage_banner' ) ? ' dengan banner judul' : '' ) . '.';
					// Versi portrait 1080×1350 tanpa teks untuk GwiGwi Social Card (judul ditulis oleh template Social Card).
					$por = GWP_Collage::make( $built['atts'], (int) $pid, $title, $title, $cap, 'auto', array( 'w' => 1080, 'h' => 1350, 'suffix' => 'kolase-portrait' ) );
					if ( ! is_wp_error( $por ) ) {
						update_post_meta( $pid, '_gwsc_photo_id', $por );
						$anime_notes[] = 'Versi portrait untuk Social Card juga dibuat.';
					}
				} else {
					$anime_notes[] = 'Kolase gagal: ' . $col->get_error_message();
				}
			}
			if ( $built['thumb'] && ! has_post_thumbnail( $pid ) ) {
				GWP_Collage::set_featured( $pid, $built['thumb'] );
			}
			update_post_meta( $pid, '_gwp_anime_notes', $anime_notes );
		}
		// Gambar: featured image + 2–3 gambar di isi (listicle: satu per item).
		$img_note = '';
		if ( 'none' !== GWP_Settings::get( 'image_search' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore
			$img      = self::add_images( (int) $pid, $content, $title, (string) ( $res['focus_keyword'] ?? $r['kw'] ), (string) ( $res['featured_query'] ?? '' ), (array) ( $res['images'] ?? array() ), $fmt );
			$content  = $img['content'];
			$img_note = $img['note'];
		}
		self::seo_meta( $pid, sanitize_text_field( $res['focus_keyword'] ?? $r['kw'] ), sanitize_text_field( $res['meta_description'] ?? '' ) );

		$cek  = substr_count( $content, '[CEK:' );
		$todo = substr_count( $content, '[TAMBAHKAN:' );
		// Ide sudah menjadi draft: hapus dari daftar, catat kata kuncinya agar tidak diusulkan lagi.
		self::mark_done( $r, (int) $pid );
		self::remove( $a['id'] );
		if ( class_exists( 'GWP_Ready' ) ) {
			GWP_Ready::add( (int) $pid, $title, $cek, $todo, GWP_AI::$note );
		}
		return array(
			'title'    => $title,
			'note'     => trim( GWP_AI::$note . ( $img_note ? ' ' . $img_note : '' ) . ( $anime_notes ? ' Anime: ' . implode( ' ', $anime_notes ) : '' ) ),
			'id'       => $a['id'],
			'post_id'  => (int) $pid,
			'edit_url' => get_edit_post_link( $pid, 'raw' ),
			'cek'      => $cek,
			'todo'     => $todo,
		);
	}

	/** Fakta anime dari CPT Anime (Autonime) untuk anime yang disebut di judul/outline. */
	private static function anime_facts( $text ) {
		if ( ! class_exists( 'GWP_Anime' ) || ! GWP_Anime::available() ) {
			return '';
		}
		$lines = array();
		foreach ( GWP_Anime::catalog( 400 ) as $a ) {
			if ( count( $lines ) >= 15 ) {
				break;
			}
			if ( ! GWP_Anime::matches( $a, $text ) ) {
				continue;
			}
			$bits = array();
			if ( $a['english'] ) {
				$bits[] = 'Inggris: ' . $a['english'];
			}
			foreach ( array( 'start' => 'mulai tayang ', 'eps' => 'episode ', 'rating' => 'skor ' ) as $k => $lbl ) {
				if ( '' !== (string) $a[ $k ] ) {
					$bits[] = $lbl . $a[ $k ];
				}
			}
			foreach ( $a['terms'] as $tx => $names ) {
				$bits[] = $tx . ': ' . implode( ', ', $names );
			}
			$syn = wp_strip_all_tags( (string) get_post_field( 'post_content', $a['id'] ) );
			$syn = trim( preg_replace( '/\s+/u', ' ', strip_shortcodes( $syn ) ) );
			if ( mb_strlen( $syn ) > 40 ) {
				$bits[] = 'sinopsis: ' . mb_strimwidth( $syn, 0, 450, '…' );
			}
			$lines[] = '- ' . $a['title'] . ( $bits ? ' | ' . implode( ' | ', $bits ) : '' );
		}
		return implode( "\n", $lines );
	}

	/* ---------- Gambar draft ---------- */

	/** Cari & unggah satu gambar (coba beberapa hasil teratas). */
	/**
	 * Cari & unduh gambar. Gambar isi: lebar minimal 600 px. Featured: utamakan ≥1200 px (Google Discover),
	 * tanpa cadangan thumbnail; bila tidak ada yang mencapai 1200 px, gambar terbesar dipakai lalu dibuatkan
	 * kanvas 1200×675 berlatar blur (GWP_Collage::ensure_wide).
	 */
	private static function fetch_image( $query, $pid, $post_title, $alt, &$used, $featured = false ) {
		$found = GWP_Images::search( $query );
		if ( is_wp_error( $found ) || ! $found ) {
			return is_wp_error( $found ) ? $found : null;
		}
		$min = $featured ? 400 : 600;
		if ( $featured ) { // yang lebarnya diketahui ≥1200 dicoba lebih dulu (urutan asli dipertahankan)
			$big   = array_filter( $found, function ( $c ) {
				return (int) ( $c['width'] ?? 0 ) >= GWP_Collage::MIN_FEATURED;
			} );
			$found = array_merge( $big, array_diff_key( $found, $big ) );
		}
		$tries = 0;
		$best  = 0;
		$bestw = 0;
		foreach ( $found as $c ) {
			if ( isset( $used[ $c['full'] ] ) || ( ! empty( $c['width'] ) && $c['width'] < $min ) ) {
				continue;
			}
			if ( ++$tries > ( $featured ? 5 : 4 ) ) {
				break;
			}
			$used[ $c['full'] ] = 1;
			$urls = $featured ? array( $c['full'] ) : array( $c['full'], $c['thumb'] );
			$att  = GWP_Images::sideload( $urls, $pid, sanitize_title( $alt ? $alt : $post_title ), $alt, $c['credit'], $post_title, $c['page'] ?? '' );
			if ( is_wp_error( $att ) ) {
				continue;
			}
			$meta = wp_get_attachment_metadata( $att );
			$w    = (int) ( $meta['width'] ?? 0 );
			if ( $w && $w < $min ) { // ternyata kecil (mis. thumbnail): buang
				wp_delete_attachment( $att, true );
				continue;
			}
			if ( ! $featured || ! $w || $w >= GWP_Collage::MIN_FEATURED ) {
				if ( $best ) {
					wp_delete_attachment( $best, true );
				}
				return $att;
			}
			if ( $w > $bestw ) { // simpan yang terbesar sambil mencari yang ≥1200
				if ( $best ) {
					wp_delete_attachment( $best, true );
				}
				$best  = $att;
				$bestw = $w;
			} else {
				wp_delete_attachment( $att, true );
			}
		}
		return $best ? $best : null;
	}

	private static function figure_html( $att, $alt ) {
		$src = wp_get_attachment_image_src( $att, 'large' );
		if ( ! $src ) {
			return '';
		}
		$cap = (string) wp_get_attachment_caption( $att );
		$img = '<img class="aligncenter size-large wp-image-' . (int) $att . '" src="' . esc_url( $src[0] ) . '" alt="' . esc_attr( $alt ) . '" width="' . (int) $src[1] . '" height="' . (int) $src[2] . '" />';
		return '' === $cap ? '<p>' . $img . '</p>' : '[caption id="attachment_' . (int) $att . '" align="aligncenter" width="' . (int) $src[1] . '"]' . $img . ' ' . esc_html( $cap ) . '[/caption]';
	}

	private static function hnorm( $s ) {
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', remove_accents( mb_strtolower( html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' ) ) ) ) );
	}

	/**
	 * Featured image + gambar di isi draft Ide Artikel.
	 * Listicle: gambar tepat di bawah subjudul tiap item. Format lain: setelah paragraf pertama di bawah subjudul.
	 */
	public static function add_images( $pid, $content, $title, $kw, $featured_q, $images, $fmt ) {
		$used     = array();
		$inserted = 0;
		$errs     = array();
		$listicle = in_array( $fmt, array( 'listicle', 'listicle_anime' ), true );
		$max      = $listicle ? 15 : 3;

		// Gambar isi. Listicle anime: item sudah diberi gambar oleh kartu anime.
		if ( 'listicle_anime' !== $fmt ) {
			preg_match_all( '#<h([23])[^>]*>(.*?)</h\1>#is', $content, $hs, PREG_OFFSET_CAPTURE );
			$heads = array();
			foreach ( $hs[0] as $i => $h ) {
				$heads[] = array( 'norm' => self::hnorm( $hs[2][ $i ][0] ), 'end' => $h[1] + strlen( $h[0] ), 'tag' => $h[0] );
			}
			$plan = array();
			foreach ( array_slice( $images, 0, $max ) as $im ) {
				$hn = self::hnorm( $im['heading'] ?? '' );
				$q  = trim( sanitize_text_field( $im['query'] ?? '' ) );
				if ( '' === $hn || '' === $q ) {
					continue;
				}
				foreach ( $heads as $k => $h ) {
					if ( ! isset( $plan[ $k ] ) && ( $h['norm'] === $hn || ( mb_strlen( $hn ) > 6 && ( false !== mb_strpos( $h['norm'], $hn ) || false !== mb_strpos( $hn, $h['norm'] ) ) ) ) ) {
						$plan[ $k ] = $q;
						break;
					}
				}
			}
			// Sisipkan dari belakang agar offset tetap benar.
			krsort( $plan );
			foreach ( $plan as $k => $q ) {
				$alt = wp_strip_all_tags( $hs[2][ $k ][0] );
				$alt = trim( preg_replace( '/^\s*\d+[.)]\s*/', '', $alt ) );
				$att = self::fetch_image( $q, $pid, $title, $alt, $used );
				if ( is_wp_error( $att ) ) {
					$errs[] = $att->get_error_message();
					break; // mis. API key/kredit habis: tidak perlu mencoba item lain
				}
				if ( ! $att ) {
					continue;
				}
				$fig = "\n" . self::figure_html( $att, $alt ) . "\n";
				$pos = $heads[ $k ]['end'];
				if ( ! $listicle ) { // setelah paragraf pertama di bawah subjudul
					$p = stripos( $content, '</p>', $pos );
					$n = isset( $heads[ $k + 1 ] ) ? strpos( $content, $heads[ $k + 1 ]['tag'], $pos ) : false;
					if ( false !== $p && ( false === $n || $p < $n ) ) {
						$pos = $p + 4;
					}
				}
				$content = substr( $content, 0, $pos ) . $fig . substr( $content, $pos );
				$inserted++;
			}
			if ( $inserted ) {
				wp_update_post( array( 'ID' => $pid, 'post_content' => $content ) );
			}
		}

		// Featured image.
		$feat = false;
		if ( ! has_post_thumbnail( $pid ) && ! $errs ) {
			$att = self::fetch_image( '' !== trim( $featured_q ) ? $featured_q : ( $kw ? $kw : $title ), $pid, $title, $kw ? $kw : $title, $used, true );
			if ( is_wp_error( $att ) ) {
				$errs[] = $att->get_error_message();
			} elseif ( $att ) {
				GWP_Collage::set_featured( $pid, $att );
				$feat = true;
			}
		}
		if ( ! $feat && ! has_post_thumbnail( $pid ) && preg_match( '/wp-image-(\d+)/', $content, $m ) ) {
			GWP_Collage::set_featured( $pid, (int) $m[1] ); // cadangan: gambar pertama di artikel
			$feat = true;
		}
		$note = 'listicle_anime' === $fmt
			? ( has_post_thumbnail( $pid ) ? '' : 'Featured image belum ada.' ) // gambar per anime dilaporkan di catatan anime
			: 'Gambar: ' . $inserted . ' di artikel' . ( $feat || has_post_thumbnail( $pid ) ? ' + featured image' : ', featured image belum ada' ) . '.';
		if ( $errs ) {
			$note .= ' ⚠ Pencarian gambar: ' . mb_strimwidth( $errs[0], 0, 160, '…' );
		}
		return array( 'content' => $content, 'note' => $note );
	}

	/* ---------- Pembantu ---------- */

	/** Kata kunci Search Console yang terkait ide → dimasukkan ke prompt agar artikel menjawab semuanya. */
	public static function gsc_brief( $r ) {
		$q = (array) ( $r['gsc']['queries'] ?? array() );
		if ( ! $q ) {
			return '';
		}
		$lines = array();
		foreach ( $q as $x ) {
			$lines[] = '- ' . $x['q'] . ' (' . $x['imp'] . ' impresi, posisi ' . $x['pos'] . ')';
		}
		return "\nKATA KUNCI YANG SUDAH DICARI ORANG (Search Console) — pastikan artikel menjawab semuanya secara alami, terutama di subjudul:\n" . implode( "\n", $lines ) . "\n";
	}

	private static function lang() {
		return 'id' === GWP_Settings::get( 'language' ) ? 'Bahasa Indonesia' : 'English';
	}

	/** Hapus bagian FAQ (H2 FAQ/Pertanyaan yang Sering Diajukan sampai H2 berikutnya) bila FAQ tidak dipilih. */
	public static function strip_faq( $html ) {
		return preg_replace( '#<h2[^>]*>\s*(?:FAQ|F\.A\.Q|Pertanyaan (?:yang )?Sering (?:Diajukan|Ditanyakan)|Tanya[\s-]*Jawab|Frequently Asked Questions)\b[^<]*</h2>.*?(?=<h2|$)#is', '', $html );
	}

	public static function format_guide( $fmt, $faq = true ) {
		$g = array(
			'listicle_anime' => 'Format LISTICLE ANIME: pembuka singkat (2–3 kalimat), lalu SETIAP anime ditulis persis dengan urutan ini: (1) subjudul <h3>bernomor "1. Judul Anime"</h3>; (2) satu paragraf tersendiri yang hanya berisi penanda <p>[[ANIME: judul romaji resmi seperti di AniList | judul Inggris resmi]]</p> (contoh: <p>[[ANIME: Mato Seihei no Slave 2nd Season | Chained Soldier Season 2]]</p>; kosongkan bagian setelah | bila tidak ada judul Inggris) — sistem menggantinya dengan kartu anime dan gambar, jadi JANGAN menulis gambar atau tag <img>; (3) 1–3 paragraf deskripsi: premis singkat dan kenapa layak masuk daftar (kaitannya dengan tema artikel), ditambah studio, tahun/musim tayang, jumlah episode, genre, atau platform streaming legal HANYA bila ada di DATA DATABASE ANIME atau catatan riset — yang tidak ada dilewati tanpa komentar. Setiap item harus satu judul anime (atau satu season tertentu) yang benar-benar ada. Jangan memakai <h2> untuk item. Akhiri dengan penutup singkat atau ajakan berkomentar.',
			'listicle'     => 'Format LISTICLE: pembuka singkat (2–3 kalimat), lalu setiap item menjadi subjudul H2 bernomor ("1. Nama Item"), 1–3 paragraf per item berisi apa itu, kenapa layak masuk daftar, dan info penting (mis. studio/genre/jumlah episode/harga/lokasi/platform). Akhiri dengan penutup singkat atau ajakan berkomentar.',
			'tips'         => 'Format TIPS & TRIK: pembuka yang menyebut masalah/kebutuhan pembaca, lalu setiap tips menjadi H2 bernomor dengan langkah konkret (boleh <ol>), tambahkan bagian "Kesalahan yang sering terjadi" bila relevan, dan penutup ringkas.',
			'panduan'      => 'Format PANDUAN EVERGREEN: pembuka yang menjelaskan apa yang akan dipelajari, H2 per topik utama (H3 bila perlu) berurutan logis dari dasar ke lanjut, bagian FAQ (H2 "FAQ" lalu tiap pertanyaan H3 dengan jawaban singkat) di akhir, lalu kesimpulan.',
			'perbandingan' => 'Format PERBANDINGAN: pembuka, tabel ringkas perbandingan (<table>) di awal, H2 per aspek yang dibandingkan, bagian "Mana yang cocok untuk siapa", lalu kesimpulan. Bersikap adil; jangan memihak tanpa dasar fakta.',
			'explainer'    => 'Format EXPLAINER: paragraf pertama langsung menjawab "apa itu …" dalam 2–3 kalimat (cocok untuk featured snippet), lalu H2 tentang asal-usul/sejarah, ciri atau cara kerja, contoh populer, bagian FAQ (H2 "FAQ" lalu pertanyaan H3), dan kesimpulan.',
		);
		$out = $g[ $fmt ] ?? $g['panduan'];
		if ( ! $faq ) {
			$out = str_replace( array( ', bagian FAQ (H2 "FAQ" lalu tiap pertanyaan H3 dengan jawaban singkat) di akhir,', ', bagian FAQ (H2 "FAQ" lalu pertanyaan H3),' ), ',', $out );
		}
		return $out;
	}

	/** Judul artikel yang sudah ada (terbit/draft/terjadwal) yang mirip kata kunci. */
	public static function existing_titles( $q, $n = 10 ) {
		$out = array();
		$ids = get_posts( array(
			'post_type'        => 'post',
			'post_status'      => array( 'publish', 'draft', 'future', 'pending' ),
			's'                => $q,
			'posts_per_page'   => $n,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		foreach ( $ids as $pid ) {
			$out[] = array(
				'id'     => (int) $pid,
				'title'  => html_entity_decode( get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' ),
				'status' => get_post_status( $pid ),
			);
		}
		return $out;
	}

	/**
	 * Artikel di situs yang mirip (peringatan duplikat): judul yang memuat sebagian besar kata penting
	 * dari focus keyword / judul ide.
	 */
	public static function similar( $q, $title = '' ) {
		$stop  = array( 'cara', 'tips', 'trik', 'apa', 'itu', 'yang', 'dan', 'untuk', 'dari', 'dengan', 'terbaik', 'paling', 'panduan', 'lengkap', 'the', 'best', 'how', 'what', 'for', 'and', 'vs', 'di', 'ke', 'ini', 'arti' );
		$words = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $q ) ) as $w ) {
			if ( mb_strlen( $w ) >= 2 && ! in_array( $w, $stop, true ) && ! in_array( $w, $words, true ) ) {
				$words[] = $w;
			}
		}
		if ( ! $words ) {
			return array();
		}
		$cand = array();
		foreach ( array_slice( $words, 0, 4 ) as $w ) {
			foreach ( self::existing_titles( $w, 15 ) as $p ) {
				$cand[ $p['id'] ] = $p;
			}
		}
		$scored = array();
		foreach ( $cand as $p ) {
			$t   = mb_strtolower( $p['title'] );
			$hit = 0;
			foreach ( $words as $w ) {
				if ( false !== mb_strpos( $t, $w ) ) {
					$hit++;
				}
			}
			$score = $hit / count( $words );
			if ( $score >= ( count( $words ) <= 2 ? 1 : 0.6 ) ) {
				$p['score'] = $score;
				$scored[]   = $p;
			}
		}
		usort( $scored, function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );
		$out = array();
		foreach ( array_slice( $scored, 0, 3 ) as $p ) {
			$out[] = array(
				'title' => $p['title'],
				'url'   => 'publish' === $p['status'] ? get_permalink( $p['id'] ) : get_edit_post_link( $p['id'], 'raw' ),
				'st'    => $p['status'],
			);
		}
		return $out;
	}

	/** Kata umum yang bukan nama: tidak dipakai mencari kandidat link dan tidak dihitung sebagai kecocokan anchor ↔ judul. */
	private static function generic_words() {
		static $g = null;
		if ( null === $g ) {
			$g = array_flip( explode( ' ', 'the and for with from that this will are was were has have been its their into about after before more new news press release official today announced announces also which what when where who how than then them they you your our out not but all can may year years day days time first one two three four five ten top best vs '
				. 'dan yang untuk dengan dari ini itu akan juga pada dalam atau oleh sebagai tidak bisa ada lebih baru tahun hari kami kita mereka para serta karena secara hingga sudah telah masih saat setelah sebelum bagi agar sumber rilis berita artikel resmi web di ke se nya pun lagi kini segera resmi '
				. 'panduan jadwal daftar cara tips trik lengkap terbaru terkini terbaik update info informasi rumor kabar fakta alasan review ulasan harga tanggal waktu bulan minggu pekan wajib tonton nonton watch simak lihat baca '
				. 'foto photo photos pic pics gambar video videos teaser trailer mv clip klip konten content live streaming siaran tayang episode season musim part bagian '
				. 'konser concert tour tur fanmeeting album single lagu song songs musik music comeback debut chart rekor record award awards penghargaan '
				. 'kpop pop korea korean korsel jepang japan japanese indonesia indonesian global dunia world idol grup group member members anggota fans fan penggemar agensi agency label '
				. 'anime manga game games film movie movies drama series serial aktor aktris actor actress penyanyi singer rapper '
				. 'januari februari maret april mei juni juli agustus september oktober november desember january february march may june july august october december '
				. 'senin selasa rabu kamis jumat sabtu minggu monday tuesday wednesday thursday friday saturday sunday' ) );
		}
		return $g;
	}

	/** Normalisasi untuk pencocokan nama: huruf kecil, tanpa aksen, tanda baca jadi spasi, diapit spasi. */
	private static function lnorm( $s ) {
		$s = remove_accents( mb_strtolower( html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' ) ) );
		return ' ' . trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) ) . ' ';
	}

	/** Kata bermakna (bukan kata umum/angka) dari sebuah teks yang sudah dinormalisasi. */
	private static function sig_words( $norm ) {
		$g   = self::generic_words();
		$out = array();
		foreach ( explode( ' ', trim( $norm ) ) as $w ) {
			if ( mb_strlen( $w ) >= 2 && ! isset( $g[ $w ] ) && ! preg_match( '/^\d+$/', $w ) ) {
				$out[ $w ] = 1;
			}
		}
		return $out;
	}

	/** Tag situs (id, nama ternormalisasi), di-cache 12 jam. */
	private static function site_tags() {
		$c = get_transient( 'gwp_link_tags' );
		if ( is_array( $c ) ) {
			return $c;
		}
		$terms = get_terms( array( 'taxonomy' => 'post_tag', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC', 'number' => 3000 ) );
		$c     = array();
		$g     = self::generic_words();
		foreach ( is_array( $terms ) ? $terms : array() as $t ) {
			$n = trim( self::lnorm( $t->name ) );
			if ( mb_strlen( $n ) < 2 || isset( $g[ $n ] ) || preg_match( '/^\d+$/', $n ) || ! self::sig_words( " $n " ) ) {
				continue;
			}
			$c[ $t->term_id ] = $n;
		}
		set_transient( 'gwp_link_tags', $c, 12 * HOUR_IN_SECONDS );
		return $c;
	}

	/**
	 * Nama penting (orang, grup, judul, produk, perusahaan) dari teks, dengan bobot.
	 * Sumber: (1) frasa berhuruf kapital yang bukan sekadar awal kalimat, (2) tag situs yang namanya muncul di teks
	 * (menangkap nama huruf kecil seperti "aespa"), (3) $names tambahan (mis. tag hasil AI). Kata umum dibuang.
	 * @return array nama ternormalisasi => ['w' => bobot, 'tag' => term_id|0]
	 */
	public static function entities( $text, $names = array() ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$norm = self::lnorm( $text );
		$g    = self::generic_words();
		$ent  = array();
		$add  = function ( $n, $w, $tag = 0 ) use ( &$ent, $norm ) {
			$n = trim( $n );
			if ( '' === $n ) {
				return;
			}
			$cnt = max( 1, substr_count( $norm, " $n " ) );
			$w  *= 1 + 0.25 * min( 4, $cnt - 1 ); // nama yang sering disebut = subjek utama
			if ( ! isset( $ent[ $n ] ) || $ent[ $n ]['w'] < $w ) {
				$ent[ $n ] = array( 'w' => $w, 'tag' => $tag ? $tag : ( $ent[ $n ]['tag'] ?? 0 ) );
			} elseif ( $tag ) {
				$ent[ $n ]['tag'] = $tag;
			}
		};
		if ( preg_match_all( '/(?<![\p{L}\p{N}])(\p{Lu}[\p{L}\p{N}\'’\-&]*(?:\s+\p{Lu}[\p{L}\p{N}\'’\-&]*){0,3})/u', $text, $m ) ) {
			foreach ( $m[1] as $ph ) {
				$words = explode( ' ', trim( self::lnorm( $ph ) ) );
				// Buang kata umum di awal/akhir frasa ("Jadwal Konser BLACKPINK" → "blackpink").
				while ( $words && ( isset( $g[ $words[0] ] ) || preg_match( '/^\d+$/', $words[0] ) ) ) {
					array_shift( $words );
				}
				while ( $words && ( isset( $g[ end( $words ) ] ) || preg_match( '/^\d+$/', end( $words ) ) ) ) {
					array_pop( $words );
				}
				if ( ! $words ) {
					continue;
				}
				$n = implode( ' ', $words );
				if ( count( $words ) > 1 ) {
					$add( $n, 3 );
					continue;
				}
				if ( mb_strlen( $n ) < 2 ) {
					continue;
				}
				$raw  = trim( $ph );
				$caps = preg_match( '/\p{Lu}.*\p{Lu}|\p{N}/u', $raw ); // BLACKPINK, JISOO, Hearts2Hearts, NewJeans
				// Kata Kapital biasa yang juga muncul dalam huruf kecil di teks = awal kalimat, bukan nama.
				if ( ! $caps && preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $n, '/' ) . '(?![\p{L}\p{N}])/u', remove_accents( $text ) ) ) {
					continue;
				}
				$add( $n, $caps ? 2.5 : 2 );
			}
		}
		foreach ( self::site_tags() as $id => $n ) {
			if ( false !== strpos( $norm, " $n " ) ) {
				$add( $n, 3, $id );
			}
		}
		foreach ( (array) $names as $nm ) {
			$n = trim( self::lnorm( $nm ) );
			if ( $n && ! isset( $g[ $n ] ) && self::sig_words( " $n " ) ) {
				$add( $n, 3 );
			}
		}
		uasort( $ent, function ( $a, $b ) {
			return $b['w'] <=> $a['w'];
		} );
		return array_slice( $ent, 0, 12, true );
	}

	/**
	 * Artikel terbit yang relevan untuk link internal.
	 * Kandidat diambil per NAMA penting (bukan per kata umum), plus artikel yang memakai tag nama yang sama.
	 * Skor: nama di judul + tag sama + kategori sama. Artikel hanya masuk bila judulnya memuat salah satu nama itu.
	 *
	 * @param string $text    Teks sumber/topik.
	 * @param int    $exclude Post ID yang dikecualikan (artikel itu sendiri).
	 * @param int    $max     Jumlah maksimal.
	 * @param array  $names   Nama tambahan (mis. tag hasil AI).
	 * @param array  $cats    ID kategori artikel ini, bila sudah diketahui.
	 */
	public static function related_posts( $text, $exclude = 0, $max = 10, $names = array(), $cats = array() ) {
		$ent = self::entities( $text, $names );
		if ( ! $ent ) {
			return array();
		}
		$base = array(
			'post_type'        => 'post',
			'post_status'      => 'publish',
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
			'post__not_in'     => $exclude ? array( (int) $exclude ) : array(),
		);
		$cand = array();
		foreach ( array_slice( array_keys( $ent ), 0, 8 ) as $n ) {
			foreach ( get_posts( $base + array( 's' => $n, 'posts_per_page' => 10 ) ) as $pid ) {
				$cand[ $pid ] = 1;
			}
		}
		$tag_ids = array_values( array_filter( wp_list_pluck( $ent, 'tag' ) ) );
		if ( $tag_ids ) {
			foreach ( get_posts( $base + array( 'tag__in' => $tag_ids, 'posts_per_page' => 30 ) ) as $pid ) {
				$cand[ $pid ] = 1;
			}
		}
		if ( ! $cand ) {
			return array();
		}
		$def  = (int) get_option( 'default_category' );
		$cats = array_diff( array_map( 'intval', (array) $cats ), array( 0, $def ) );
		$rows = array();
		$cc   = array();
		foreach ( array_keys( $cand ) as $pid ) {
			$title = html_entity_decode( get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' );
			$lt    = self::lnorm( $title );
			$s     = 0;
			$hit   = false;
			foreach ( $ent as $n => $e ) {
				if ( false !== strpos( $lt, " $n " ) ) {
					$s  += $e['w'];
					$hit = true;
				}
			}
			if ( ! $hit ) { // judul tidak memuat satu pun nama penting → bukan artikel terkait
				continue;
			}
			$ptags = $tag_ids ? wp_get_post_tags( $pid, array( 'fields' => 'ids' ) ) : array();
			$s    += 1.5 * min( 3, count( array_intersect( $tag_ids, (array) $ptags ) ) );
			$pc    = array_diff( wp_get_post_categories( $pid ), array( $def ) );
			foreach ( $pc as $c ) {
				$cc[ $c ] = ( $cc[ $c ] ?? 0 ) + 1;
			}
			$rows[ $pid ] = array( 'title' => $title, 'url' => get_permalink( $pid ), 'score' => $s, 'cats' => $pc, 'date' => get_post_field( 'post_date', $pid ) );
		}
		if ( ! $cats && $cc ) { // kategori artikel belum diketahui: pakai kategori yang dominan di antara kandidat
			arsort( $cc );
			$cats = array_keys( array_slice( $cc, 0, 2, true ) );
		}
		foreach ( $rows as &$r ) {
			$r['score'] += 1 * min( 2, count( array_intersect( $cats, $r['cats'] ) ) );
		}
		unset( $r );
		$rows = array_values( $rows );
		usort( $rows, function ( $a, $b ) {
			return $b['score'] <=> $a['score'] ?: strcmp( $b['date'], $a['date'] );
		} );
		return array_map( function ( $l ) {
			return array( 'title' => $l['title'], 'url' => $l['url'] );
		}, array_slice( $rows, 0, $max ) );
	}

	/**
	 * Teks jangkar cocok dengan artikel tujuan bila keduanya berbagi minimal satu nama/kata bermakna
	 * (mis. anchor "BLACKPINK" → judul harus memuat "BLACKPINK"). Kata umum seperti "foto", "jadwal", "K-pop" tidak dihitung.
	 */
	public static function anchor_ok( $anchor, $title ) {
		$a = self::sig_words( self::lnorm( $anchor ) );
		if ( ! $a ) {
			return false;
		}
		$tn = self::lnorm( $title );
		$t  = self::sig_words( $tn );
		if ( array_intersect_key( $a, $t ) ) {
			return true;
		}
		// Nama yang ditulis beda spasi/tanda baca: "Hearts2Hearts" vs "Hearts 2 Hearts", "G-Dragon" vs "GDragon".
		$ts = str_replace( ' ', '', $tn );
		$as = str_replace( ' ', '', self::lnorm( $anchor ) );
		return mb_strlen( $as ) >= 4 && false !== mb_strpos( $ts, $as );
	}

	/**
	 * Link ke domain situs sendiri yang tidak ada di daftar, atau yang teks jangkarnya tidak nyambung dengan judul
	 * artikel tujuan, dibuang (teksnya tetap). Link luar tidak disentuh.
	 */
	public static function clean_internal_links( $html, $links, $own_only = true ) {
		$home = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$ok   = array();
		foreach ( $links as $l ) {
			$ok[ untrailingslashit( $l['url'] ) ] = $l['title'];
		}
		return preg_replace_callback( '#<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', function ( $m ) use ( $ok, $home, $own_only ) {
			$url  = html_entity_decode( $m[2] );
			$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$own  = '' === $host || 0 === strcasecmp( $host, $home );
			if ( ! $own && $own_only ) {
				return $m[0];
			}
			$key = untrailingslashit( $url );
			if ( isset( $ok[ $key ] ) && self::anchor_ok( $m[3], $ok[ $key ] ) ) {
				return '<a href="' . esc_url( $url ) . '">' . $m[3] . '</a>';
			}
			return $m[3];
		}, (string) $html );
	}

	public static function count_internal_links( $html ) {
		$home = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$n    = 0;
		if ( preg_match_all( '#<a\s[^>]*href=(["\'])(.*?)\1#is', (string) $html, $m ) ) {
			foreach ( $m[2] as $u ) {
				$h = preg_replace( '/^www\./i', '', (string) wp_parse_url( html_entity_decode( $u ), PHP_URL_HOST ) );
				if ( 0 === strcasecmp( $h, $home ) ) {
					$n++;
				}
			}
		}
		return $n;
	}

	/** Sisipkan paragraf "Baca juga" setelah paragraf kedua. */
	public static function insert_read_also( $html, $link, $language ) {
		$p   = '<p><strong>' . ( 'id' === $language ? 'Baca juga' : 'Read also' ) . ':</strong> <a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['title'] ) . '</a></p>';
		$cnt = 0;
		$out = preg_replace_callback( '#</p>#i', function ( $m ) use ( &$cnt, $p ) {
			$cnt++;
			return 2 === $cnt ? "</p>\n" . $p : $m[0];
		}, (string) $html );
		return $cnt >= 2 ? $out : $out . "\n" . $p;
	}

	/** Kandidat link internal untuk Ide Artikel: artikel terbit yang relevan dengan judul/keyword. */
	public static function internal_links( $kw, $seed = '', $title = '', $names = array(), $cats = array() ) {
		return self::related_posts( trim( $title . "\n" . $kw . "\n" . $seed ), 0, 12, $names, $cats );
	}

	/** Buang semua link yang tidak dari daftar atau anchor-nya tidak nyambung dengan judul tujuan (Ide Artikel tidak boleh link luar). */
	public static function clean_links( $html, $links ) {
		return self::clean_internal_links( $html, $links, false );
	}

	/** Daftar referensi hasil riset web, tautan rel="nofollow". */
	public static function references( $sources, $language ) {
		$items = array();
		foreach ( array_slice( $sources, 0, 8 ) as $s ) {
			$u = esc_url( $s['url'] ?? '' );
			if ( ! $u ) {
				continue;
			}
			$host  = preg_replace( '/^www\./i', '', (string) wp_parse_url( $s['url'], PHP_URL_HOST ) );
			$label = trim( (string) ( $s['title'] ?? '' ) );
			if ( '' === $label || $label === $host ) {
				$label = $host;
			} elseif ( false === stripos( $label, $host ) ) {
				$label .= ' (' . $host . ')';
			}
			$items[] = '<li><a href="' . $u . '" target="_blank" rel="nofollow noopener">' . esc_html( $label ) . '</a></li>';
		}
		if ( ! $items ) {
			return '';
		}
		return "\n<p><em>" . ( 'id' === $language ? 'Referensi' : 'References' ) . ":</em></p>\n<ul class=\"gwp-refs\">\n" . implode( "\n", $items ) . "\n</ul>";
	}

	/** Isi focus keyword & meta description untuk Yoast dan/atau Rank Math. */
	public static function seo_meta( $pid, $kw, $desc ) {
		$rank_math = class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' );
		$yoast     = defined( 'WPSEO_VERSION' ) || ! $rank_math;
		if ( $kw ) {
			if ( $yoast ) {
				update_post_meta( $pid, '_yoast_wpseo_focuskw', $kw );
			}
			if ( $rank_math ) {
				update_post_meta( $pid, 'rank_math_focus_keyword', $kw );
			}
			update_post_meta( $pid, '_gwp_focus_keyword', $kw );
		}
		if ( $desc ) {
			if ( $yoast ) {
				update_post_meta( $pid, '_yoast_wpseo_metadesc', $desc );
			}
			if ( $rank_math ) {
				update_post_meta( $pid, 'rank_math_description', $desc );
			}
			update_post_meta( $pid, '_gwp_meta_description', $desc );
		}
	}
}

// Cache tag untuk pencocokan link internal ikut diperbarui saat tag berubah.
foreach ( array( 'created_post_tag', 'edited_post_tag', 'delete_post_tag' ) as $gwp_h ) {
	add_action( $gwp_h, function () {
		delete_transient( 'gwp_link_tags' );
	} );
}
