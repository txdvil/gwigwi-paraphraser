<?php
/**
 * Content Planner: AI menyusun rencana artikel 1 minggu (per hari) dari Google Trends, data SEO situs (Search Console)
 * dan keragaman topik/format/kategori. Tiap rencana bisa dikirim ke Ide Artikel untuk riset → outline → draft.
 *
 * @package GwiGwi_Paraphraser
 */

defined( 'ABSPATH' ) || exit;

class GWP_Planner {

	const OPT = 'gwp_plan';
	const CAP = 'manage_options';

	public static function init() {
		foreach ( array( 'start', 'poll', 'send', 'send_all', 'remove', 'clear' ) as $op ) {
			add_action( 'wp_ajax_gwp_plan_' . $op, array( __CLASS__, 'ajax_' . $op ) );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_gwp_plan_auto', array( __CLASS__, 'ajax_auto' ) );
		add_action( 'gwp_plan_auto_tick', array( __CLASS__, 'auto_tick' ) );
		if ( self::auto_cfg()['on'] && ! wp_next_scheduled( 'gwp_plan_auto_tick' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'gwp_plan_auto_tick' );
		}
	}

	/* ---------- Otomatis: rencana hari ini → Ide Artikel → riset → outline → draft ---------- */

	public static function auto_cfg() {
		$c = get_option( 'gwp_plan_auto', array() );
		return array(
			'on'   => ! empty( $c['on'] ),
			'hour' => isset( $c['hour'] ) ? max( 0, min( 23, (int) $c['hour'] ) ) : 6,
			'last' => (string) ( $c['last'] ?? '' ),
			'log'  => (string) ( $c['log'] ?? '' ),
		);
	}

	public static function ajax_auto() {
		self::guard();
		$c         = self::auto_cfg();
		$c['on']   = ! empty( $_POST['on'] ); // phpcs:ignore
		$c['hour'] = max( 0, min( 23, (int) ( $_POST['hour'] ?? 6 ) ) ); // phpcs:ignore
		update_option( 'gwp_plan_auto', $c, false );
		wp_clear_scheduled_hook( 'gwp_plan_auto_tick' );
		if ( $c['on'] ) {
			wp_schedule_event( time() + 30, 'hourly', 'gwp_plan_auto_tick' );
			if ( (int) wp_date( 'G' ) >= $c['hour'] ) {
				self::auto_tick(); // jam mulai sudah lewat: kerjakan rencana hari ini sekarang
			}
		}
		wp_send_json_success( array( 'msg' => self::auto_status() ) );
	}

	public static function auto_status() {
		$c = self::auto_cfg();
		if ( ! $c['on'] ) {
			return 'Nonaktif.';
		}
		return 'Aktif — tiap hari mulai pukul ' . sprintf( '%02d:00', $c['hour'] ) . ' (' . wp_timezone_string() . ').' . ( $c['log'] ? ' Terakhir: ' . $c['log'] : '' );
	}

	/** Dipanggil tiap jam: rencana untuk hari ini dikirim ke Ide Artikel dan diantrekan sampai jadi draft. */
	public static function auto_tick() {
		$c = self::auto_cfg();
		if ( ! $c['on'] || (int) wp_date( 'G' ) < $c['hour'] || ! GWP_AI::has_key() ) {
			return;
		}
		$today = wp_date( 'Y-m-d' );
		$p     = self::get();
		$ids   = array();
		foreach ( (array) ( $p['items'] ?? array() ) as $k => $it ) {
			if ( ( $it['date'] ?? '' ) !== $today || 'update' === ( $it['type'] ?? '' ) || ! empty( $it['auto'] ) ) {
				continue;
			}
			if ( 'plan' === $it['status'] ) {
				$id = self::send( $k );
				if ( is_wp_error( $id ) ) {
					continue;
				}
			} else {
				$id = (string) ( $it['idea_id'] ?? '' ); // sudah dikirim manual: ikut diantrekan
			}
			if ( $id ) {
				$ids[] = $id;
			}
			$p                         = self::get(); // send() menyimpan rencana; baca ulang
			$p['items'][ $k ]['auto'] = $today;
			self::save( $p );
		}
		if ( ! $ids ) {
			return;
		}
		$n = GWP_Writer::mutate( function ( &$a ) use ( $ids ) {
			$n = 0;
			$t = time();
			foreach ( $ids as $i => $id ) {
				$r = $a[ $id ] ?? null;
				if ( ! $r || ! empty( $r['queued'] ) || ! empty( $r['busy'] ) || ! empty( $r['post_id'] ) ) {
					continue;
				}
				$a[ $id ]['queued'] = $t + $i;
				$a[ $id ]['error']  = '';
				$n++;
			}
			return $n;
		} );
		$c['last'] = $today;
		$c['log']  = wp_date( 'j M H:i' ) . ', ' . $n . ' rencana diantrekan';
		update_option( 'gwp_plan_auto', $c, false );
		GWP_Writer::kick();
	}

	public static function get() {
		$p = get_option( self::OPT );
		return is_array( $p ) ? $p : array();
	}

	private static function save( $p ) {
		update_option( self::OPT, $p, false );
	}

	const ARCHIVE = 'gwp_plan_archive';

	/** Simpan rencana lama (sebelum diganti/dihapus) agar Laporan SEO tetap bisa menghitung hasilnya. */
	public static function archive( $p ) {
		if ( empty( $p['items'] ) || ! is_array( $p['items'] ) ) {
			return;
		}
		$ar = self::archived();
		foreach ( $p['items'] as $k => $it ) {
			$ar[ $k ] = array(
				'id'         => $k,
				'date'       => $it['date'] ?? '',
				'title'      => $it['title'] ?? '',
				'kw'         => $it['kw'] ?? '',
				'format'     => $it['format'] ?? '',
				'type'       => $it['type'] ?? '',
				'source'     => $it['source'] ?? '',
				'status'     => $it['status'] ?? 'plan',
				'idea_id'    => $it['idea_id'] ?? '',
				'update_pid' => (int) ( $it['update_pid'] ?? 0 ),
				'created'    => (int) ( $p['created'] ?? 0 ),
			);
		}
		uasort( $ar, function ( $a, $b ) {
			return strcmp( $b['date'], $a['date'] );
		} );
		update_option( self::ARCHIVE, array_slice( $ar, 0, 500, true ), false );
	}

	public static function archived() {
		$a = get_option( self::ARCHIVE, array() );
		return is_array( $a ) ? $a : array();
	}

	public static function types() {
		return array(
			'evergreen' => 'Evergreen / SEO',
			'timely'    => 'Tren / timely',
			'update'    => 'Perbarui artikel lama',
		);
	}

	private static function days_id() {
		return array( 'Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu' );
	}

	public static function assets( $hook ) {
		if ( empty( GWP_Admin_Menu::$hooks['planner'] ) || $hook !== GWP_Admin_Menu::$hooks['planner'] ) {
			return;
		}
		wp_enqueue_style( 'gwp-writer', GWP_URL . 'assets/css/writer.css', array(), GWP_VERSION );
		wp_enqueue_script( 'gwp-planner', GWP_URL . 'assets/js/planner.js', array( 'jquery' ), GWP_VERSION, true );
		wp_localize_script( 'gwp-planner', 'GWPP', array(
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'gwp_planner' ),
			'formats'  => GWP_Writer::formats(),
			'types'    => self::types(),
			'cats'     => GWP_YouTube::categories(),
			'ideasUrl' => admin_url( 'admin.php?page=gwp-ideas' ),
			'seoUrl'   => admin_url( 'admin.php?page=gwp-seo' ),
			'plan'     => self::view(),
		) );
	}

	/** Data rencana untuk tampilan (dengan tautan). */
	public static function view() {
		$p = self::get();
		if ( empty( $p['items'] ) ) {
			return $p ? $p : null;
		}
		$ideas = GWP_Writer::all();
		// Artikel yang dibuat dari ide rencana (meta _gwp_idea_id) → status draft / terjadwal / terbit.
		$iids  = array_values( array_filter( wp_list_pluck( $p['items'], 'idea_id' ) ) );
		$posts = array();
		if ( $iids ) {
			$found = get_posts( array(
				'post_type'        => 'post',
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts'      => 200,
				'suppress_filters' => true,
				'meta_query'       => array( array( 'key' => '_gwp_idea_id', 'value' => $iids, 'compare' => 'IN' ) ), // phpcs:ignore
			) );
			foreach ( $found as $fp ) {
				$posts[ (string) get_post_meta( $fp->ID, '_gwp_idea_id', true ) ] = $fp;
			}
		}
		foreach ( $p['items'] as $k => &$it ) {
			if ( ! empty( $it['idea_id'] ) && ! isset( $ideas[ $it['idea_id'] ] ) && 'sent' === $it['status'] ) {
				$it['status'] = 'drafted'; // ide sudah jadi draft (dihapus dari Ide Artikel)
				$fp           = $posts[ $it['idea_id'] ] ?? null;
				if ( $fp ) {
					$map = array( 'publish' => 'published', 'private' => 'published', 'future' => 'scheduled', 'trash' => 'trashed' );
					$it['status']    = $map[ $fp->post_status ] ?? 'drafted';
					$it['post_id']   = (int) $fp->ID;
					$it['edit_url']  = 'trash' === $fp->post_status ? '' : get_edit_post_link( $fp->ID, 'raw' );
					$it['post_url']  = 'publish' === $fp->post_status ? get_permalink( $fp->ID ) : '';
					$it['post_date'] = 'publish' === $fp->post_status || 'future' === $fp->post_status ? wp_date( 'j M H:i', get_post_timestamp( $fp ) ) : '';
				}
			}
			if ( ! empty( $it['update_pid'] ) ) {
				$it['edit_url'] = get_edit_post_link( (int) $it['update_pid'], 'raw' );
				$it['post_url'] = get_permalink( (int) $it['update_pid'] );
			}
		}
		unset( $it );
		return $p;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		$tomorrow = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
		?>
		<div class="wrap gwp-wr gwp-plan">
			<h1>Content Planner</h1>
			<p class="description">AI menyusun rencana artikel untuk 7 hari dari <strong>Google Trends</strong>, <strong>data SEO situs</strong> (Search Console: kata kunci yang belum punya artikel, sedang naik, dan artikel yang perlu diperbarui), dengan <strong>variasi</strong> format, kategori, dan jenis konten. Niche: <strong><?php echo esc_html( GWP_Settings::niche() ); ?></strong>.<br>Rencana tidak langsung menulis artikel: kirim ke <a href="<?php echo esc_url( admin_url( 'admin.php?page=gwp-ideas' ) ); ?>">Ide Artikel</a> untuk riset, outline, lalu draft.</p>
			<?php if ( ! GWP_AI::has_key() ) : ?>
				<div class="notice notice-error"><p>API key AI belum diisi. <a href="<?php echo esc_url( GWP_Admin_Menu::settings_url( 'ai' ) ); ?>">Buka Pengaturan</a>.</p></div>
			<?php endif; ?>
			<div class="gwp-wr-form postbox">
				<div class="inside">
					<div class="gwp-wr-row">
						<label>Mulai tanggal <input type="date" id="gwp_pl_start" value="<?php echo esc_attr( $tomorrow ); ?>"></label>
						<label>Artikel per hari
							<select id="gwp_pl_per"><option>1</option><option selected>2</option><option>3</option><option>4</option><option>5</option></select>
						</label>
						<label class="gwp-wr-seed">Fokus minggu ini (opsional)
							<input type="text" id="gwp_pl_focus" class="regular-text" placeholder="mis. anime musim dingin 2027, liburan akhir tahun — atau kosongkan">
						</label>
					</div>
					<div class="gwp-wr-sources-opt">
						<strong>Bahan pertimbangan:</strong>
						<label><input type="checkbox" id="gwp_pl_gsc" <?php checked( GWP_Gsc::connected() ); ?> <?php disabled( ! GWP_Gsc::connected() ); ?>> 📈 SEO situs (Search Console)
							<?php if ( ! GWP_Gsc::connected() ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=gwp-seo' ) ); ?>">(hubungkan dulu)</a><?php endif; ?></label>
						<label><input type="checkbox" id="gwp_pl_trends" checked> 🔥 Google Trends di
							<select id="gwp_pl_geo"><?php foreach ( GWP_Trends::geo_options() as $gk => $gv ) : ?><option value="<?php echo esc_attr( $gk ); ?>" <?php selected( implode( ',', GWP_Settings::trends_geos() ), $gk ); ?>><?php echo esc_html( $gv ); ?></option><?php endforeach; ?></select></label>
						<label><input type="checkbox" id="gwp_pl_web"> 🌐 Riset web: rilis, event, dan musim minggu depan di niche ini (ada biaya pencarian kecil)</label>
						<?php if ( class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) : ?>
							<label><input type="checkbox" id="gwp_pl_anime" checked> 🎬 Database anime (CPT Anime): utamakan anime yang sudah ada di situs</label>
						<?php endif; ?>
					</div>
					<p>
						<button type="button" class="button button-primary" id="gwp_pl_go" <?php disabled( ! GWP_AI::has_key() ); ?>>Buat rencana 7 hari</button>
						<span id="gwp_pl_status" class="gwp-wr-status"></span>
					</p>
				</div>
			</div>
			<?php $gwp_ac = self::auto_cfg(); ?>
			<div class="postbox" style="padding:10px 14px;margin:12px 0">
				<label><input type="checkbox" id="gwp_pl_auto" <?php checked( $gwp_ac['on'] ); ?>> <strong>Kerjakan otomatis setiap hari</strong>: rencana untuk hari itu dikirim ke Ide Artikel, diriset, dibuatkan outline, lalu ditulis sampai jadi draft di latar belakang</label>
				&nbsp; mulai pukul <select id="gwp_pl_auto_hour"><?php for ( $h = 0; $h < 24; $h++ ) : ?><option value="<?php echo (int) $h; ?>" <?php selected( $gwp_ac['hour'], $h ); ?>><?php echo esc_html( sprintf( '%02d:00', $h ) ); ?></option><?php endfor; ?></select>
				<p class="description" style="margin:6px 0 0">Mis. 2 rencana hari ini → keduanya diproses bergiliran sampai jadi draft (muncul di Ide Artikel → Draft siap). Rencana jenis "perbarui artikel" dilewati. Draft tidak pernah terbit otomatis. Butuh WP-Cron berjalan. <span id="gwp_pl_auto_st"><?php echo esc_html( self::auto_status() ); ?></span></p>
			</div>
			<script>
			jQuery(function ($) {
				function saveAuto() {
					$('#gwp_pl_auto_st').text('Menyimpan…');
					$.post(ajaxurl, { action: 'gwp_plan_auto', nonce: <?php echo wp_json_encode( wp_create_nonce( 'gwp_planner' ) ); ?>, on: $('#gwp_pl_auto').is(':checked') ? 1 : 0, hour: $('#gwp_pl_auto_hour').val() })
						.done(function (r) { $('#gwp_pl_auto_st').text(r && r.success ? r.data.msg : 'Gagal menyimpan.'); })
						.fail(function () { $('#gwp_pl_auto_st').text('Gagal menghubungi server.'); });
				}
				$('#gwp_pl_auto, #gwp_pl_auto_hour').on('change', saveAuto);
			});
			</script>
			<div id="gwp_pl_out"></div>
		</div>
		<?php
	}

	/* ---------- AJAX ---------- */

	private static function guard() {
		check_ajax_referer( 'gwp_planner', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		@set_time_limit( 600 ); // phpcs:ignore
	}

	public static function ajax_poll() {
		self::guard();
		$job = sanitize_key( $_POST['job'] ?? '' ); // phpcs:ignore
		$st  = $job ? get_transient( 'gwp_pljob_' . $job ) : false;
		wp_send_json_success( $st ? $st : array( 'status' => 'lost' ) );
	}

	public static function ajax_start() {
		self::guard();
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi.' ) );
		}
		$start = sanitize_text_field( wp_unslash( $_POST['start'] ?? '' ) ); // phpcs:ignore
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ) {
			$start = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
		}
		$geos = array_values( array_intersect( array_map( 'strtoupper', explode( ',', sanitize_text_field( wp_unslash( $_POST['geo'] ?? '' ) ) ) ), array_keys( GWP_Trends::geos() ) ) ); // phpcs:ignore
		$args = array(
			'start'  => $start,
			'per'    => max( 1, min( 5, (int) ( $_POST['per'] ?? 2 ) ) ), // phpcs:ignore
			'focus'  => sanitize_text_field( wp_unslash( $_POST['focus'] ?? '' ) ), // phpcs:ignore
			'gsc'    => ! empty( $_POST['gsc'] ) && GWP_Gsc::connected(), // phpcs:ignore
			'trends' => ! empty( $_POST['trends'] ), // phpcs:ignore
			'web'    => ! empty( $_POST['web'] ), // phpcs:ignore
			'anime'  => ! empty( $_POST['anime'] ) && class_exists( 'GWP_Anime' ) && GWP_Anime::available(), // phpcs:ignore
			'geos'   => $geos ? $geos : GWP_Settings::trends_geos(),
		);
		$job = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'gwp_pljob_' . $job, array( 'status' => 'running' ), HOUR_IN_SECONDS );
		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );

		GWP_AI::$note = '';
		try {
			$res = self::generate( $args );
		} catch ( Throwable $e ) {
			$res = new WP_Error( 'gwp_plan', 'Kesalahan server: ' . $e->getMessage() );
		}
		set_transient( 'gwp_pljob_' . $job, is_wp_error( $res ) ? array( 'status' => 'error', 'message' => $res->get_error_message() ) : array( 'status' => 'done', 'data' => self::view() ), HOUR_IN_SECONDS );
		exit;
	}

	/** Kirim satu rencana ke Ide Artikel. */
	public static function ajax_send() {
		self::guard();
		$k = sanitize_key( $_POST['id'] ?? '' ); // phpcs:ignore
		$r = self::send( $k );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( self::view() );
	}

	public static function ajax_send_all() {
		self::guard();
		$p = self::get();
		$n = 0;
		foreach ( (array) ( $p['items'] ?? array() ) as $k => $it ) {
			if ( 'plan' === $it['status'] && 'update' !== $it['type'] && ! is_wp_error( self::send( $k ) ) ) {
				$n++;
			}
		}
		wp_send_json_success( array( 'count' => $n, 'plan' => self::view() ) );
	}

	public static function ajax_remove() {
		self::guard();
		$k = sanitize_key( $_POST['id'] ?? '' ); // phpcs:ignore
		$p = self::get();
		unset( $p['items'][ $k ] );
		self::save( $p );
		wp_send_json_success( self::view() );
	}

	public static function ajax_clear() {
		self::guard();
		self::archive( self::get() );
		delete_option( self::OPT );
		wp_send_json_success( null );
	}

	public static function send( $k ) {
		$p  = self::get();
		$it = $p['items'][ $k ] ?? null;
		if ( ! $it ) {
			return new WP_Error( 'gwp_plan', 'Rencana tidak ditemukan.' );
		}
		if ( 'plan' !== $it['status'] ) {
			return new WP_Error( 'gwp_plan', 'Sudah dikirim ke Ide Artikel.' );
		}
		$id = 'i' . strtolower( wp_generate_password( 10, false, false ) );
		GWP_Writer::put( $id, array(
			'title'     => $it['title'],
			'kw'        => $it['kw'],
			'format'    => $it['format'],
			'angle'     => $it['reason'],
			'seed'      => 'Content Planner · ' . $it['day_label'],
			'status'    => 'idea',
			'source'    => $it['source'],
			'gsc'       => $it['gsc'] ?? null,
			'trend'     => $it['trend'] ?? null,
			'anime'     => $it['anime'] ?? array(),
			'similar'   => GWP_Writer::similar( $it['kw'] ? $it['kw'] : $it['title'] ),
			'created'   => time(),
			'plan_date' => $it['date'],
		) );
		$p['items'][ $k ]['status']  = 'sent';
		$p['items'][ $k ]['idea_id'] = $id;
		self::save( $p );
		return $id;
	}

	/* ---------- Pembuatan rencana ---------- */

	public static function generate( $a ) {
		$fmts  = GWP_Writer::formats();
		$brand = GWP_Settings::brand();
		$lang  = 'id' === GWP_Settings::get( 'language' ) ? 'Bahasa Indonesia' : 'English';
		$warn  = array();
		$cats  = GWP_YouTube::categories();

		// Kalender 7 hari.
		$tz    = wp_timezone();
		$d0    = new DateTimeImmutable( $a['start'] . ' 00:00:00', $tz );
		$names = self::days_id();
		$days  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$d      = $d0->modify( "+{$i} day" );
			$days[] = array( 'date' => $d->format( 'Y-m-d' ), 'label' => $names[ (int) $d->format( 'w' ) ] . ', ' . wp_date( 'j M', $d->getTimestamp() ) );
		}

		// Keragaman: kategori yang sering & jarang diisi 30 hari terakhir, dan judul terbaru.
		$recent    = get_posts( array( 'post_type' => 'post', 'post_status' => array( 'publish', 'future', 'draft' ), 'posts_per_page' => 60, 'date_query' => array( array( 'after' => '30 days ago' ) ), 'no_found_rows' => true ) );
		$cat_count = array();
		$titles    = array();
		foreach ( $recent as $rp ) {
			$titles[] = $rp->post_title;
			foreach ( wp_get_post_categories( $rp->ID ) as $c ) {
				$cat_count[ $c ] = ( $cat_count[ $c ] ?? 0 ) + 1;
			}
		}
		$cat_lines = array();
		foreach ( $cats as $cid => $name ) {
			$cat_lines[] = $cid . ': ' . $name . ' (' . (int) ( $cat_count[ $cid ] ?? 0 ) . ' artikel/30 hari)';
		}
		$pending = array_map( function ( $r ) {
			return $r['title'];
		}, array_values( GWP_Writer::all() ) );

		// Search Console.
		$gsc_rows = array();
		$seo_txt  = '';
		$upd_ok   = array();
		if ( $a['gsc'] ) {
			$data = GWP_Gsc::fresh_data();
			if ( is_wp_error( $data ) ) {
				$warn[] = 'Search Console: ' . $data->get_error_message();
			} else {
				$o     = $data['opps'];
				$parts = array();
				$l     = array();
				foreach ( array_slice( (array) ( $o['gap'] ?? array() ), 0, 30 ) as $r ) {
					$l[]        = '- ' . $r['q'] . ' | ' . $r['imp'] . ' impresi/28 hari | posisi ' . $r['pos'];
					$gsc_rows[] = array( 'q' => $r['q'], 'imp' => $r['imp'], 'pos' => $r['pos'] );
				}
				if ( $l ) {
					$parts[] = "KATA KUNCI TANPA ARTIKEL KHUSUS (peluang artikel baru):\n" . implode( "\n", $l );
				}
				$l = array();
				foreach ( array_slice( (array) ( $o['rising'] ?? array() ), 0, 20 ) as $r ) {
					$l[]        = '- ' . $r['q'] . ' | ' . $r['now'] . ' impresi 7 hari (' . ( null === $r['growth'] ? 'baru' : '+' . $r['growth'] . '%' ) . ') | posisi ' . $r['pos'] . ' | ' . ( $r['covered'] ? 'sudah ada artikel' : 'belum ada artikel' );
					$gsc_rows[] = array( 'q' => $r['q'], 'imp' => $r['now'], 'pos' => $r['pos'], 'rising' => true );
				}
				if ( $l ) {
					$parts[] = "KATA KUNCI YANG SEDANG NAIK:\n" . implode( "\n", $l );
				}
				$l = array();
				foreach ( array_slice( (array) ( $o['striking'] ?? array() ), 0, 10 ) as $r ) {
					$upd_ok[ (int) $r['pid'] ] = 1;
					$l[] = '- [post_id ' . (int) $r['pid'] . '] ' . $r['title'] . ' | hampir halaman 1, ' . $r['imp'] . ' impresi | kata kunci: ' . implode( ', ', wp_list_pluck( array_slice( (array) $r['queries'], 0, 3 ), 'q' ) );
				}
				foreach ( array_slice( (array) ( $o['decline'] ?? array() ), 0, 6 ) as $r ) {
					$upd_ok[ (int) $r['pid'] ] = 1;
					$l[] = '- [post_id ' . (int) $r['pid'] . '] ' . $r['title'] . ' | klik turun ' . $r['pct'] . '%';
				}
				if ( $l ) {
					$parts[] = "ARTIKEL LAMA YANG LAYAK DIPERBARUI (type update, isi update_post_id):\n" . implode( "\n", $l );
				}
				$seo_txt = implode( "\n\n", $parts );
			}
		}

		// Google Trends.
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

		// Riset web: rilis/event/musim minggu itu.
		$notes = '';
		if ( $a['web'] ) {
			$q = 'Periode: ' . $days[0]['label'] . ' sampai ' . $days[6]['label'] . ' ' . $d0->format( 'Y' ) . '. Niche: ' . GWP_Settings::niche() . ( $a['focus'] ? '. Fokus: ' . $a['focus'] : '' ) . ".\n";
			$q .= 'Cari di web: rilis, peluncuran, jadwal tayang, event, festival, promo, hari besar, dan topik musiman yang terjadi atau dicari orang pada periode itu di niche ini (terutama yang relevan untuk pembaca Indonesia). Tulis poin-poin ringkas dengan tanggalnya (maks. 400 kata). Jangan menulis artikel.';
			$r  = GWP_AI::research( $q, 'Anda peneliti konten untuk media online ' . $brand . '.', 4 );
			if ( is_wp_error( $r ) ) {
				$warn[] = 'Riset web gagal: ' . mb_strimwidth( $r->get_error_message(), 0, 200, '…' );
			} else {
				$notes = mb_substr( $r['text'], 0, 6000 );
			}
		}

		$anime_txt = ! empty( $a['anime'] ) ? GWP_Anime::catalog_text( $a['focus'], 150 ) : '';

		$total = 7 * $a['per'];
		$rules = array(
			"Buat TEPAT {$total} rencana artikel: {$a['per']} per hari untuk 7 hari (day_index 0–6).",
			"Tulis judul, focus_keyword, dan alasan dalam {$lang}. Judul spesifik, maks. ±65 karakter; untuk listicle sebut jumlahnya.",
			'SEMUA rencana harus sesuai niche situs. Abaikan topik Trends di luar niche (politik, kriminal, olahraga, gosip yang tidak berkaitan).',
			'VARIASI: dalam satu hari jangan ada dua artikel berformat sama; sebar kategori sepanjang minggu (beri porsi untuk kategori yang jarang diisi 30 hari terakhir, tapi utamakan kategori yang relevan dengan data); campur jenis konten.',
			'KOMPOSISI MINGGUAN: sekitar 50–60% evergreen (type evergreen, berbasis kata kunci Search Console tanpa artikel atau topik yang selalu dicari), 25–35% timely (type timely, dari Google Trends, kata kunci yang sedang naik, atau rilis/event minggu itu), dan 10–20% type update (memperbarui artikel lama dari daftar ARTIKEL LAMA; hanya bila daftar itu ada).',
			'PENJADWALAN: konten timely ditempatkan di hari yang paling pas (sebelum/tepat saat event atau rilis). Evergreen yang berat (panduan, listicle panjang) cocok di awal pekan; konten ringan di akhir pekan.',
			'format: pilih dari ' . implode( ', ', array_keys( $fmts ) ) . '. Untuk type update, format = format artikel lama yang paling dekat.',
			'category_id: HANYA dari daftar KATEGORI SITUS.',
			'source: gsc (kata kunci tanpa artikel), rising (kata kunci sedang naik), trend (Google Trends), web (riset web), anime (DATABASE ANIME situs), update (artikel lama), ai (ide sendiri). target_query: kata kunci Search Console/Trends yang dibidik persis (kosong bila tidak ada).',
			'update_post_id: untuk type update isi post_id dari daftar ARTIKEL LAMA dan judul = rencana perubahan singkat (mis. "Perbarui: tambah bagian …"); selain itu 0.',
			'reason: 1 kalimat kenapa artikel ini dipilih dan dijadwalkan di hari itu (sebut datanya, mis. "390 impresi posisi 14" atau "trending di Jepang").',
			'Jangan mengulang judul yang sudah ada di situs atau yang sudah ada di daftar Ide Artikel.',
			'summary: 2–3 kalimat strategi minggu ini.',
		);
		if ( $anime_txt ) {
			$rules[] = GWP_Writer::anime_rule() . ' Dalam satu minggu, sertakan beberapa rencana berbasis DATABASE ANIME (source anime) dengan format yang bervariasi.';
		}
		$system = 'Anda editor kepala & ahli SEO untuk media online ' . $brand . ' (niche: ' . GWP_Settings::niche() . ') dengan pembaca Indonesia. Tugas: menyusun content plan mingguan yang seimbang antara traffic SEO jangka panjang, momentum tren, dan variasi.' . "\nATURAN:\n- " . implode( "\n- ", $rules );

		$day_lines = array();
		foreach ( $days as $i => $d ) {
			$day_lines[] = $i . ': ' . $d['label'];
		}
		$brief  = "Tanggal sekarang: " . wp_date( 'j F Y' ) . "\nHARI (day_index: hari):\n" . implode( "\n", $day_lines ) . "\n";
		$brief .= $a['focus'] ? "\nFOKUS MINGGU INI dari editor: {$a['focus']}\n" : '';
		$brief .= "\nKATEGORI SITUS (ID: nama (jumlah artikel 30 hari terakhir)):\n" . implode( "\n", $cat_lines ) . "\n";
		$brief .= $seo_txt ? "\nDATA SEARCH CONSOLE:\n{$seo_txt}\n" : "\n(Data Search Console tidak tersedia: buat evergreen dari topik yang umum dicari di niche ini.)\n";
		$brief .= $trend_txt ? "\nGOOGLE TRENDS — SEDANG MELONJAK:\n{$trend_txt}\n" : '';
		$brief .= $notes ? "\nRISET WEB (rilis, event, musim periode ini):\n{$notes}\n" : '';
		$brief .= $anime_txt ? "\nDATABASE ANIME DI SITUS (judul | info | genre/musim/studio):\n{$anime_txt}\n" : '';
		$brief .= $titles ? "\nJUDUL TERBARU DI SITUS (30 hari; jangan diulang, dan lihat variasinya):\n- " . implode( "\n- ", array_slice( $titles, 0, 50 ) ) . "\n" : '';
		$brief .= $pending ? "\nSUDAH ADA DI IDE ARTIKEL (jangan diulang):\n- " . implode( "\n- ", array_slice( $pending, 0, 40 ) ) . "\n" : '';

		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'summary' => array( 'type' => 'STRING' ),
				'items'   => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'             => 'OBJECT',
						'properties'       => array(
							'day_index'      => array( 'type' => 'INTEGER' ),
							'title'          => array( 'type' => 'STRING' ),
							'focus_keyword'  => array( 'type' => 'STRING' ),
							'format'         => array( 'type' => 'STRING', 'enum' => array_keys( $fmts ) ),
							'type'           => array( 'type' => 'STRING', 'enum' => array_keys( self::types() ) ),
							'category_id'    => array( 'type' => 'INTEGER' ),
							'source'         => array( 'type' => 'STRING', 'enum' => array( 'gsc', 'rising', 'trend', 'web', 'anime', 'update', 'ai' ) ),
							'target_query'   => array( 'type' => 'STRING' ),
							'update_post_id' => array( 'type' => 'INTEGER' ),
							'reason'         => array( 'type' => 'STRING' ),
						),
						'required'         => array( 'day_index', 'title', 'focus_keyword', 'format', 'type', 'category_id', 'source', 'target_query', 'update_post_id', 'reason' ),
						'propertyOrdering' => array( 'day_index', 'title', 'focus_keyword', 'format', 'type', 'category_id', 'source', 'target_query', 'update_post_id', 'reason' ),
					),
				),
			),
			'required'   => array( 'summary', 'items' ),
		);
		$res = GWP_AI::generate_json( array( array( 'text' => $brief ) ), $system, $schema );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$items = array();
		$seq   = 0;
		foreach ( (array) ( $res['items'] ?? array() ) as $x ) {
			$di    = max( 0, min( 6, (int) ( $x['day_index'] ?? 0 ) ) );
			$title = sanitize_text_field( $x['title'] ?? '' );
			if ( '' === $title ) {
				continue;
			}
			$type = array_key_exists( $x['type'] ?? '', self::types() ) ? $x['type'] : 'evergreen';
			$upd  = (int) ( $x['update_post_id'] ?? 0 );
			if ( 'update' === $type && ( ! $upd || ( $upd_ok && ! isset( $upd_ok[ $upd ] ) ) || 'post' !== get_post_type( $upd ) ) ) {
				$type = 'evergreen'; // post_id karangan → jadikan artikel baru
				$upd  = 0;
				$x['source'] = 'ai';
			}
			$kw     = sanitize_text_field( $x['focus_keyword'] ?? '' );
			$target = sanitize_text_field( $x['target_query'] ?? '' );
			$src    = in_array( $x['source'] ?? '', array( 'gsc', 'rising', 'trend', 'web', 'anime', 'update', 'ai' ), true ) ? $x['source'] : 'ai';
			$cid    = (int) ( $x['category_id'] ?? 0 );
			$k      = 'p' . strtolower( wp_generate_password( 8, false, false ) );
			$items[ $k ] = array(
				'id'         => $k,
				'day'        => $di,
				'date'       => $days[ $di ]['date'],
				'day_label'  => $days[ $di ]['label'],
				'seq'        => $seq++,
				'title'      => $title,
				'kw'         => $kw,
				'format'     => array_key_exists( $x['format'] ?? '', $fmts ) ? $x['format'] : 'panduan',
				'type'       => $type,
				'cat'        => isset( $cats[ $cid ] ) ? $cid : 0,
				'source'     => 'update' === $type ? 'update' : $src,
				'target'     => $target,
				'reason'     => sanitize_text_field( $x['reason'] ?? '' ),
				'update_pid' => $upd,
				'gsc'        => GWP_Writer::evidence( $gsc_rows, $kw, $target ),
				'trend'      => 'trend' === $src ? GWP_Writer::trend_match( $trends, $title . ' ' . $kw . ' ' . $target ) : null,
				'anime'      => ! empty( $a['anime'] ) ? GWP_Anime::find_in( $title . ' ' . $kw . ' ' . $target . ' ' . ( $x['reason'] ?? '' ), 8 ) : array(),
				'status'     => 'plan',
			);
		}
		if ( ! $items ) {
			return new WP_Error( 'gwp_plan', 'AI tidak menghasilkan rencana. Coba lagi.' . ( $warn ? ' ' . implode( ' ', $warn ) : '' ) );
		}
		self::archive( self::get() );
		self::save( array(
			'created' => time(),
			'start'   => $a['start'],
			'per'     => $a['per'],
			'days'    => $days,
			'summary' => sanitize_textarea_field( $res['summary'] ?? '' ),
			'warn'    => implode( ' ', $warn ),
			'note'    => GWP_AI::$note,
			'used'    => array( 'gsc' => count( $gsc_rows ), 'trends' => count( $trends ), 'web' => '' !== $notes, 'anime' => $anime_txt ? count( GWP_Anime::catalog( 150 ) ) : 0 ),
			'items'   => $items,
		) );
		return true;
	}
}
