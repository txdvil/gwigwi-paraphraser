<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kotak Masuk Press Release: menerima kiriman dari Google Apps Script (Gmail),
 * menyimpannya secara privat, dan menampilkannya di editor (khusus administrator).
 *
 * Menangani 4 jenis email:
 *  1) konten di body (teks + gambar inline / gambar ber-link),
 *  2) body pemberitahuan + konten di lampiran (PDF/DOCX/gambar),
 *  3) gabungan 1 + 2 (body bisa berupa ringkasan),
 *  4) link cloud (Dropbox, Google Drive, Box, OneDrive, WeTransfer, ...) + password.
 * Link YouTube dikumpulkan dari semua sumber.
 */
class GWP_Inbox {

	const CPT       = 'gwp_inbox';
	const CAP       = 'manage_options';
	const MAX_BYTES = 40 * 1048576;  // batas satu request dari Apps Script.
	const MAX_CLOUD = 60 * 1048576;  // batas satu file yang diunduh dari cloud.
	const EXT       = array( 'pdf', 'docx', 'jpg', 'jpeg', 'png', 'webp' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'wp_ajax_gwp_inbox_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_gwp_inbox_dismiss', array( __CLASS__, 'ajax_dismiss' ) );
		add_action( 'wp_ajax_gwp_inbox_reopen', array( __CLASS__, 'ajax_reopen' ) );
		add_action( 'wp_ajax_gwp_inbox_dismiss_bulk', array( __CLASS__, 'ajax_dismiss_bulk' ) );
		add_action( 'wp_ajax_gwp_resolve_links', array( __CLASS__, 'ajax_resolve_links' ) );
		add_action( 'wp_ajax_gwp_inbox_file', array( __CLASS__, 'ajax_file' ) );
		add_action( 'wp_ajax_gwp_inbox_item', array( __CLASS__, 'ajax_item' ) );
		add_action( 'wp_ajax_gwp_inbox_fetch', array( __CLASS__, 'ajax_fetch' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_setup' ) );
		add_action( 'gwp_inbox_cleanup', array( __CLASS__, 'cleanup' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate' ) );
		add_action( 'wp_ajax_gwp_inbox_widget', array( __CLASS__, 'ajax_widget' ) );
		add_action( 'init', function () {
			if ( ! wp_next_scheduled( 'gwp_inbox_cleanup' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gwp_inbox_cleanup' );
			}
		} );
	}

	/**
	 * Pembersihan harian:
	 *  - rilis belum diproses yang emailnya lebih lama dari N hari → kedaluwarsa, lampiran dihapus;
	 *  - catatan rilis (semua status) lebih lama dari 30 hari → dihapus total dari database.
	 */
	public static function cleanup() {
		$limit = gmdate( 'Y-m-d H:i:s', time() - self::days() * DAY_IN_SECONDS );
		$old   = get_posts( array(
			'post_type'   => self::CPT,
			'post_status' => 'private',
			'meta_key'    => '_gwp_state', // phpcs:ignore
			'meta_value'  => 'new', // phpcs:ignore
			'numberposts' => 200,
			'fields'      => 'ids',
			'date_query'  => array( array( 'column' => 'post_date_gmt', 'before' => $limit ) ),
		) );
		foreach ( $old as $id ) {
			self::mark( $id, 'expired' );
		}
		$ancient = get_posts( array(
			'post_type'   => self::CPT,
			'post_status' => 'any',
			'numberposts' => 200,
			'fields'      => 'ids',
			'date_query'  => array( array( 'column' => 'post_date_gmt', 'before' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ),
		) );
		foreach ( $ancient as $id ) {
			self::delete_files( $id );
			wp_delete_post( $id, true );
		}
		self::enforce_cap();
		return array( 'expired' => count( $old ), 'deleted' => count( $ancient ) );
	}

	const RSS_CAP = 100;

	/** Batas total item (email + RSS) di Kotak Masuk. Email tidak pernah dibuang; kelebihannya mengantre. */
	const MAX_LIST = 100;

	/**
	 * Batasi Kotak Masuk ke MAX_LIST item (email + RSS). Email selalu dipertahankan; bila total melebihi
	 * batas, rilis RSS terlama ditandai kedaluwarsa (hilang dari Kotak Masuk). Bila email saja sudah
	 * lebih dari batas, semua RSS disingkirkan dan email sisanya mengantre sampai ada tempat.
	 * Selain itu, total rilis RSS yang belum diproses (termasuk di luar rentang hari) tetap maks. RSS_CAP.
	 *
	 * @return int Jumlah item yang disingkirkan.
	 */
	public static function enforce_cap( $max = self::RSS_CAP ) {
		$base = array(
			'post_type'        => self::CPT,
			'post_status'      => 'private',
			'numberposts'      => 1000,
			'fields'           => 'ids',
			'orderby'          => 'date',
			'order'            => 'DESC',
			'suppress_filters' => true,
		);
		// 1. Semua rilis RSS yang belum diproses: maks. RSS_CAP terbaru.
		$ids = get_posts( $base + array(
			'meta_query' => array( // phpcs:ignore
				array( 'key' => '_gwp_state', 'value' => 'new' ),
				array( 'key' => '_gwp_kind', 'value' => 'rss' ),
			),
		) );
		$drop = array_slice( $ids, $max );

		// 2. Yang tampil di Kotak Masuk: email + RSS maks. MAX_LIST, email diutamakan.
		$visible = self::new_args( 1000 );
		$email_q = $visible;
		$email_q['meta_query'][] = array(
			'relation' => 'OR',
			array( 'key' => '_gwp_kind', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_gwp_kind', 'value' => 'rss', 'compare' => '!=' ),
		);
		$email_q['fields']           = 'ids';
		$email_q['posts_per_page']   = 1;
		$email_q['suppress_filters'] = true;
		$emails = (int) ( new WP_Query( $email_q ) )->found_posts;

		$rss_q                     = $visible;
		$rss_q['meta_query'][]     = array( 'key' => '_gwp_kind', 'value' => 'rss' );
		$rss_q['fields']           = 'ids';
		$rss_q['suppress_filters'] = true;
		$rss                       = array_values( array_diff( get_posts( $rss_q ), $drop ) );
		$slots                     = max( 0, self::MAX_LIST - $emails );
		$drop                      = array_unique( array_merge( $drop, array_slice( $rss, $slots ) ) );

		foreach ( $drop as $id ) {
			self::mark( $id, 'expired' );
			self::delete_files( $id );
		}
		return count( $drop );
	}

	/** Ukuran folder lampiran sementara: ['bytes' => n, 'files' => n]. */
	public static function storage_usage() {
		$base  = self::base_dir();
		$bytes = 0;
		$files = 0;
		foreach ( (array) glob( $base . '/*/*' ) as $f ) {
			if ( is_file( $f ) ) {
				$bytes += filesize( $f );
				$files++;
			}
		}
		return array( 'bytes' => $bytes, 'files' => $files );
	}

	/* ---------------- Widget Dashboard (admin saja) ---------------- */

	public static function dashboard_setup() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$n = self::count_new();
		wp_add_dashboard_widget(
			'gwp_inbox_widget',
			'Kotak Masuk Press Release' . ( $n ? ' <span class="gwp-dw-badge">' . (int) $n . '</span>' : '' ),
			array( __CLASS__, 'dashboard_widget' )
		);
		// Taruh di urutan teratas kolom pertama.
		global $wp_meta_boxes;
		$normal = $wp_meta_boxes['dashboard']['normal']['core'] ?? array();
		if ( isset( $normal['gwp_inbox_widget'] ) ) {
			$mine = array( 'gwp_inbox_widget' => $normal['gwp_inbox_widget'] );
			unset( $normal['gwp_inbox_widget'] );
			$wp_meta_boxes['dashboard']['normal']['core'] = array_merge( $mine, $normal ); // phpcs:ignore
		}
		add_action( 'admin_footer-index.php', array( __CLASS__, 'dashboard_assets' ) );
	}

	private static function tags( $it ) {
		$docs = count( array_filter( $it['files'], function ( $f ) {
			return in_array( $f['ext'], array( 'pdf', 'docx' ), true );
		} ) );
		$imgs   = count( $it['files'] ) - $docs + count( $it['img_urls'] );
		$locked = count( array_filter( $it['links'], function ( $l ) {
			return $l['locked'];
		} ) );
		$t = array();
		if ( 'rss' === ( $it['kind'] ?? '' ) ) {
			$t[] = '🌐';
		} elseif ( $it['has_body'] ) {
			$t[] = '✉';
		}
		if ( $docs ) {
			$t[] = '📄' . $docs;
		}
		if ( $imgs ) {
			$t[] = '🖼' . $imgs;
		}
		if ( $it['videos'] ) {
			$t[] = '▶' . count( $it['videos'] );
		}
		if ( $it['links'] ) {
			$t[] = '🔗' . count( $it['links'] ) . ( $locked ? ' 🔒' . $locked : '' );
		}
		if ( $it['skipped'] ) {
			$t[] = '⚠' . count( $it['skipped'] );
		}
		return implode( '  ', $t );
	}

	public static function dashboard_widget( $limit = 10 ) {
		$limit = is_numeric( $limit ) ? max( 1, min( self::MAX_LIST, (int) $limit ) ) : 10; // dipanggil WP dengan argumen lain
		if ( $limit >= self::MAX_LIST ) {
			self::enforce_cap(); // halaman Kotak Masuk: langsung rapikan bila email + RSS melebihi batas
		}
		echo '<div class="gwp-dw-toolbar">';
		echo '<button type="button" class="button button-small gwp-dw-refresh" title="Muat ulang daftar rilis">↻ Muat ulang</button>';
		echo '<span class="gwp-dw-updated">Diperbarui ' . esc_html( wp_date( 'H:i' ) ) . '</span>';
		echo '</div><div class="gwp-dw-body" data-limit="' . (int) $limit . '">';
		self::widget_body( $limit );
		if ( class_exists( 'GWP_YouTube' ) ) {
			GWP_YouTube::widget_html();
		}
		echo '</div>';
	}

	/** Muat ulang isi widget tanpa reload halaman. */
	public static function ajax_widget() {
		self::guard();
		ob_start();
		self::widget_body( isset( $_POST['limit'] ) ? max( 1, min( self::MAX_LIST, (int) $_POST['limit'] ) ) : 10 ); // phpcs:ignore
		if ( class_exists( 'GWP_YouTube' ) ) {
			GWP_YouTube::widget_html();
		}
		wp_send_json_success( array(
			'html'    => ob_get_clean(),
			'count'   => self::count_new(),
			'updated' => wp_date( 'H:i' ),
		) );
	}

	private static function widget_body( $limit = 10 ) {
		if ( class_exists( 'GWP_Rss' ) ) {
			$gwp_left = count( GWP_Rss::untranslated() );
			$gwp_fail = count( GWP_Rss::untranslated( true ) );
			$gwp_st   = get_option( 'gwp_rss_tr_status', array() );
			// Widget Dashboard WordPress tidak memicu terjemahan otomatis (hanya halaman Kotak Masuk plugin).
			$gwp_dash = ( wp_doing_ajax() && 'dashboard' === ( $_POST['ctx'] ?? '' ) ) // phpcs:ignore
				|| ( ! wp_doing_ajax() && function_exists( 'get_current_screen' ) && get_current_screen() && 'dashboard' === get_current_screen()->id );
			if ( $gwp_left && ( 'manual' === GWP_Rss::tr_mode() || ( 'open' === GWP_Rss::tr_mode() && $gwp_dash ) ) ) {
				echo '<p class="gwp-tr-manual" style="margin:0;padding:6px 12px;background:#f6f7f7;font-size:12px;color:#50575e">🌐 ' . (int) $gwp_left . ' judul berbahasa asing belum diterjemahkan. <button type="button" class="button-link gwp-tr-all">Terjemahkan semua</button> <span class="gwp-tr-msg"></span></p>';
			} elseif ( $gwp_left ) {
				echo '<p class="gwp-tr-pending" data-left="' . (int) $gwp_left . '" style="margin:0;padding:6px 12px;background:#f0f6fc;font-size:12px;color:#2271b1">⏳ Menerjemahkan ' . (int) $gwp_left . ' judul berbahasa asing… <span class="gwp-tr-msg"></span></p>';
			} elseif ( $gwp_fail ) {
				echo '<p class="gwp-tr-failed" style="margin:0;padding:6px 12px;background:#fcf9e8;font-size:12px;color:#8a5a00">⚠ ' . (int) $gwp_fail . ' judul belum bisa diterjemahkan' . ( ! empty( $gwp_st['error'] ) ? ' (' . esc_html( $gwp_st['error'] ) . ')' : '' ) . '. <button type="button" class="button-link gwp-tr-retry">Terjemahkan ulang</button></p>';
			}
		}
		$posts = self::new_items( $limit );
		$total    = self::count_new();
		$settings = GWP_Admin_Menu::settings_url( 'gmail' );
		if ( ! $posts ) {
			echo '<p class="gwp-dw-empty">Tidak ada press release baru dalam ' . (int) self::days() . ' hari terakhir. 🎉</p>';
			self::opened_html();
			echo '<p class="gwp-dw-foot"><a href="' . esc_url( admin_url( 'post-new.php' ) ) . '">Tulis post baru</a> · <a href="' . esc_url( $settings ) . '">Pengaturan Kotak Masuk</a></p>';
			return;
		}
		// Tombol filter per label (tampil bila ada lebih dari satu label).
		$counts = array();
		foreach ( $posts as $p ) {
			foreach ( self::meta_list( $p->ID, '_gwp_labels' ) as $l ) {
				$counts[ $l ] = ( $counts[ $l ] ?? 0 ) + 1;
			}
		}
		if ( count( $counts ) > 1 ) {
			echo '<div class="gwp-chips"><button type="button" class="gwp-chip is-on" data-label="">Semua <b>' . count( $posts ) . '</b></button>';
			foreach ( $counts as $l => $n ) {
				echo '<button type="button" class="gwp-chip" data-label="' . esc_attr( $l ) . '"><i style="background:' . esc_attr( self::label_color( $l ) ) . '"></i>' . esc_html( $l ) . ' <b>' . (int) $n . '</b></button>';
			}
			echo '</div>';
		}
		echo '<div class="gwp-bulk"><label><input type="checkbox" class="gwp-bulk-all"> Pilih semua</label>'
			. '<button type="button" class="button button-small gwp-bulk-dismiss" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> Abaikan terpilih <b class="gwp-bulk-n">0</b></button></div>';
		echo '<ul class="gwp-dw-list">';
		foreach ( $posts as $p ) {
			$it   = self::summary( $p );
			$from = preg_replace( '/\s*<[^>]*>\s*/', '', $it['from'] );
			echo '<li data-id="' . (int) $it['id'] . '" data-labels="' . esc_attr( wp_json_encode( wp_list_pluck( $it['labels'], 'name' ) ) ) . '">';
			echo '<input type="checkbox" class="gwp-bulk-cb" value="' . (int) $it['id'] . '" aria-label="Pilih rilis ini">';
			echo '<div class="gwp-dw-main">';
			foreach ( $it['labels'] as $l ) {
				echo '<span class="gwp-label" style="background:' . esc_attr( $l['color'] ) . '">' . esc_html( $l['name'] ) . '</span>';
			}
			echo '<a class="gwp-dw-subj" href="' . esc_url( admin_url( 'post-new.php?gwp_inbox=' . (int) $it['id'] ) ) . '"' . ( $it['subject_orig'] ? ' title="' . esc_attr( $it['subject_orig'] ) . '"' : '' ) . '>' . esc_html( $it['subject'] ) . '</a>';
			if ( $it['subject_orig'] ) {
				echo '<div class="gwp-dw-orig" style="font-size:11px;color:#8c8f94;line-height:1.4">' . esc_html( $it['subject_orig'] ) . '</div>';
			} elseif ( class_exists( 'GWP_Rss' ) && GWP_Rss::is_cjk( $it['subject'] ) ) {
				echo '<button type="button" class="button-link gwp-tr-one" style="font-size:11px">🌐 Terjemahkan judul</button>';
			}
			echo '<div class="gwp-dw-meta">' . esc_html( trim( $from ? $from : 'Tanpa pengirim' ) ) . ' · <span title="' . esc_attr( $it['date_full'] ) . '">' . esc_html( $it['date'] ) . '</span> <span class="gwp-dw-tags">' . esc_html( self::tags( $it ) ) . '</span></div>';
			if ( $it['published'] ) {
				echo '<div class="gwp-dw-pub">⚠ Mungkin sudah ' . ( 'future' === $it['published']['status'] ? 'terjadwal' : 'tayang' ) . ': <a href="' . esc_url( $it['published']['link'] ) . '" target="_blank">' . esc_html( $it['published']['title'] ) . '</a></div>';
			}
			echo '</div>';
			echo '<div class="gwp-dw-actions gwp-dw-icons"><a class="gwp-icon-btn gwp-icon-process" href="' . esc_url( admin_url( 'post-new.php?gwp_inbox=' . (int) $it['id'] ) ) . '" title="Proses rilis" aria-label="Proses rilis"><span class="dashicons dashicons-edit" aria-hidden="true"></span></a>';
			echo '<button type="button" class="gwp-icon-btn gwp-icon-dismiss gwp-dw-dismiss" title="Abaikan (hapus dari daftar)" aria-label="Abaikan"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></div>';
			echo '</li>';
		}
		echo '</ul>';
		self::opened_html();
		$more = '';
		if ( $total > count( $posts ) ) {
			$more = ( $total - count( $posts ) ) . ( $limit >= self::MAX_LIST ? ' email lainnya mengantre (tampil setelah ada tempat) · ' : ' rilis lainnya di Kotak Masuk · ' );
		}
		echo '<p class="gwp-dw-foot">' . esc_html( $more ) . '<a href="' . esc_url( $settings ) . '">Pengaturan Kotak Masuk</a></p>';
	}

	public static function dashboard_assets() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		?>
		<style>
			.gwp-dw-badge { display:inline-block; background:#d63638; color:#fff; border-radius:9px; font-size:11px; line-height:18px; padding:0 7px; margin-left:4px; vertical-align:1px; }
			#gwp_inbox_widget .inside { padding:0; margin:0; }
			.gwp-dw-list { margin:0; }
			.gwp-dw-list li { display:flex; gap:10px; align-items:center; padding:10px 12px; margin:0; border-bottom:1px solid #f0f0f1; }
			.gwp-dw-list li:nth-child(odd) { background:#f6f7f7; }
			.gwp-dw-main { flex:1; min-width:0; }
			.gwp-dw-subj { font-weight:600; display:-webkit-box; -webkit-box-orient:vertical; -webkit-line-clamp:2; line-clamp:2; overflow:hidden; overflow-wrap:anywhere; line-height:1.4; text-decoration:none; } /* judul panjang: maksimal 2 baris */
			.gwp-dw-meta { color:#646970; font-size:12px; margin-top:2px; }
			.gwp-dw-tags { margin-left:6px; color:#50575e; }
			.gwp-dw-actions { display:flex; flex-direction:column; align-items:flex-end; gap:4px; flex-shrink:0; }
			.gwp-dw-actions.gwp-dw-icons { flex-direction:row; align-items:center; gap:6px; }
			.gwp-icon-btn { display:inline-flex; align-items:center; justify-content:center; width:28px; height:28px; padding:0; border:0; border-radius:4px; color:#fff !important; cursor:pointer; text-decoration:none; }
			.gwp-icon-btn .dashicons { font-size:16px; width:16px; height:16px; line-height:1; }
			.gwp-icon-btn:focus { outline:none; box-shadow:0 0 0 2px #fff, 0 0 0 4px #2271b1; }
			.gwp-icon-process { background:#2271b1; }
			.gwp-icon-process:hover { background:#135e96; }
			.gwp-icon-dismiss { background:#d63638; }
			.gwp-icon-dismiss:hover { background:#b32d2e; }
			.gwp-dw-empty { padding:14px 12px 0; margin:0; }
			.gwp-dw-foot { padding:8px 12px 12px; margin:0; color:#646970; }
			.gwp-dw-list li.is-gone, .gwp-op-list li.is-gone { opacity:.4; }
			.gwp-op { margin:0; border-top:1px solid #f0f0f1; }
			.gwp-op summary { cursor:pointer; padding:8px 12px; color:#646970; font-size:12px; }
			.gwp-op-list { margin:0; }
			.gwp-op-list li { display:flex; gap:10px; align-items:center; padding:6px 12px 6px 24px; margin:0; border-top:1px solid #f6f7f7; font-size:12px; }
			.gwp-op-list li a:not(.button) { font-weight:600; text-decoration:none; }
			.gwp-bulk { display:flex; align-items:center; gap:12px; padding:6px 12px; border-bottom:1px solid #f0f0f1; font-size:12px; }
			.gwp-bulk label { display:flex; align-items:center; gap:6px; margin-left:1px; }
			.gwp-bulk-dismiss { display:inline-flex !important; align-items:center; gap:4px; color:#b32d2e !important; border-color:#d63638 !important; }
			.gwp-bulk-dismiss:not([disabled]):hover { background:#d63638 !important; color:#fff !important; }
			.gwp-bulk-dismiss .dashicons { font-size:15px; width:15px; height:15px; }
			.gwp-bulk-dismiss[disabled] { color:#a7aaad !important; border-color:#dcdcde !important; }
			.gwp-dw-list li .gwp-bulk-cb { margin:0; flex-shrink:0; }
			.gwp-dw-list li.is-checked { background:#fcf0f1 !important; }
			.gwp-label { display:inline-block; color:#fff; font-size:10px; line-height:16px; padding:0 6px; border-radius:3px; margin:0 4px 3px 0; font-weight:600; vertical-align:1px; }
			.gwp-chips { display:flex; flex-wrap:wrap; gap:5px; padding:8px 12px; border-bottom:1px solid #f0f0f1; }
			.gwp-chip { border:1px solid #c3c4c7; background:#fff; border-radius:12px; padding:1px 9px; font-size:12px; cursor:pointer; color:#2c3338; }
			.gwp-chip i { display:inline-block; width:8px; height:8px; border-radius:50%; margin-right:4px; }
			.gwp-chip b { font-weight:600; color:#646970; margin-left:2px; }
			.gwp-chip.is-on { background:#2271b1; border-color:#2271b1; color:#fff; } .gwp-chip.is-on b { color:#fff; }
			.gwp-dw-toolbar { display:flex; align-items:center; gap:8px; padding:8px 12px; border-bottom:1px solid #f0f0f1; }
			.gwp-dw-updated { color:#646970; font-size:12px; }
			.gwp-dw-refresh.is-busy { opacity:.6; pointer-events:none; }
			.gwp-yt-dw { border-top:3px solid #f0f0f1; }
			.gwp-yt-dw-head { padding:8px 12px 4px; font-weight:600; }
			.gwp-dw-refresh.is-busy::before { content:""; display:inline-block; width:9px; height:9px; margin-right:5px; border:2px solid #2271b1; border-right-color:transparent; border-radius:50%; animation:gwp-dw-spin .8s linear infinite; vertical-align:-1px; }
			@keyframes gwp-dw-spin { to { transform:rotate(360deg); } }
			.gwp-dw-new { background:#edfaef !important; transition:background 2s; }
			.gwp-dw-pub { font-size:12px; color:#8a5a00; margin-top:3px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
		</style>
		<script>
		jQuery(function ($) {
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'gwp_nonce' ) ); ?>;

			function setBadge(n) {
				var $b = $('.gwp-dw-badge');
				if (n > 0) {
					if ($b.length) { $b.text(n); } else { $('#gwp_inbox_widget .hndle').append(' <span class="gwp-dw-badge">' + n + '</span>'); }
				} else { $b.remove(); }
			}

			// Judul berbahasa asing belum diterjemahkan: terjemahkan langsung dari sini (tidak menunggu WP-Cron),
			// satu batch (20 judul) per permintaan, lalu muat ulang daftar.
			// 3 batch (20 judul per batch) dikirim bersamaan per putaran, agar tidak menunggu satu per satu.
			var trBusy = false, trRounds = 0, TR_PAR = 3;
			function trMsg(t) { $('#gwp_inbox_widget .gwp-tr-pending .gwp-tr-msg').text(t); }
			function trRun(reset) {
				if (trBusy || trRounds > 40) { return; }
				trBusy = true; trRounds++;
				if (reset) { // ulang judul gagal: reset dulu (satu permintaan), baru lanjut paralel
					$.post(ajaxurl, { action: 'gwp_rss_translate_now', nonce: nonce, reset: 1 })
						.done(function (r) { trBusy = false; trAfter(r && r.success ? [r] : [], r); })
						.fail(function () { trBusy = false; trMsg('— gagal menghubungi server'); });
					return;
				}
				var left = parseInt($('#gwp_inbox_widget .gwp-tr-pending').attr('data-left'), 10) || 20 * TR_PAR;
				var n = Math.max(1, Math.min(TR_PAR, Math.ceil(left / 20)));
				var reqs = [];
				for (var i = 0; i < n; i++) {
					reqs.push($.post(ajaxurl, { action: 'gwp_rss_translate_now', nonce: nonce, slot: i }));
				}
				var res = [], pending = n, firstErr = null;
				$.each(reqs, function (i, xhr) {
					xhr.done(function (r) {
						if (r && r.success) { res.push(r); } else if (!firstErr) { firstErr = r; }
					}).fail(function () {
						if (!firstErr) { firstErr = { data: { message: 'gagal menghubungi server' } }; }
					}).always(function () {
						if (--pending === 0) { trBusy = false; trAfter(res, firstErr); }
					});
				});
			}
			function trAfter(res, err) {
				if (!res.length) {
					trMsg('— ' + ((err && err.data && err.data.message) || 'gagal'));
					return;
				}
				var done = 0, remaining = null;
				$.each(res, function (i, r) {
					done += r.data.done || 0;
					remaining = remaining === null ? r.data.remaining : Math.min(remaining, r.data.remaining);
				});
				if (remaining > 0 && done > 0) {
					$('#gwp_inbox_widget .gwp-tr-pending').attr('data-left', remaining);
					trMsg('(sisa ' + remaining + ')');
					trRun(false);
				} else {
					refresh(false);
				}
			}
			function trWatch() {
				if ($('#gwp_inbox_widget .gwp-tr-pending').length) { trRun(false); }
			}
			$(trWatch);
			// Mode manual: "Terjemahkan semua" (batch berulang sampai habis) atau satu judul.
			$(document).on('click', '#gwp_inbox_widget .gwp-tr-all', function () {
				$(this).closest('p').html('⏳ Menerjemahkan judul… <span class="gwp-tr-msg"></span>').attr('class', 'gwp-tr-pending');
				trRounds = 0; trRun(false);
			});
			$(document).on('click', '#gwp_inbox_widget .gwp-tr-one', function () {
				var $b = $(this).prop('disabled', true).text('⏳ Menerjemahkan…');
				$.post(ajaxurl, { action: 'gwp_rss_translate_now', nonce: nonce, id: $b.closest('li').data('id') })
					.done(function (r) {
						if (r && r.success && r.data.done) { refresh(false); return; }
						$b.prop('disabled', false).text('🌐 Gagal' + (r && r.data && (r.data.error || r.data.message) ? ': ' + (r.data.error || r.data.message) : '') + ' — coba lagi');
					})
					.fail(function () { $b.prop('disabled', false).text('🌐 Gagal — coba lagi'); });
			});
			$(document).on('click', '#gwp_inbox_widget .gwp-tr-retry', function () {
				$(this).closest('p').html('⏳ Menerjemahkan ulang…').attr('class', 'gwp-tr-pending');
				trRounds = 0; trRun(true);
			});
			function refresh(manual) {
				var $btn = $('#gwp_inbox_widget .gwp-dw-refresh');
				if ($btn.hasClass('is-busy')) { return; }
				var before = {};
				$('#gwp_inbox_widget .gwp-dw-list li').each(function () { before[$(this).data('id') || $(this).data('yt')] = true; });
				$btn.addClass('is-busy');
				$.post(ajaxurl, { action: 'gwp_inbox_widget', nonce: nonce, limit: $('#gwp_inbox_widget .gwp-dw-body').data('limit') || 10, ctx: (window.pagenow === 'dashboard' ? 'dashboard' : 'page') })
					.done(function (r) {
						if (!r || !r.success) { if (manual) { alert((r && r.data && r.data.message) || 'Gagal memuat ulang.'); } return; }
						$('#gwp_inbox_widget .gwp-dw-body').html(r.data.html);
						$('#gwp_inbox_widget .gwp-dw-updated').text('Diperbarui ' + r.data.updated);
						setBadge(r.data.count);
						trWatch();
						// Sorot rilis yang baru masuk sejak muat terakhir.
						$('#gwp_inbox_widget .gwp-dw-list li').each(function () {
							var $li = $(this);
							if (!before[$li.data('id') || $li.data('yt')] && Object.keys(before).length) {
								$li.addClass('gwp-dw-new');
								setTimeout(function () { $li.removeClass('gwp-dw-new'); }, 4000);
							}
						});
					})
					.fail(function () { if (manual) { alert('Gagal menghubungi server.'); } })
					.always(function () { $btn.removeClass('is-busy'); });
			}

			$('#gwp_inbox_widget').on('click', '.gwp-dw-refresh', function () { refresh(true); });
			$('#gwp_inbox_widget').on('click', '.gwp-op-back', function () {
				var $li = $(this).closest('li').addClass('is-gone');
				$.post(ajaxurl, { action: 'gwp_inbox_reopen', nonce: nonce, id: $li.data('id') })
					.done(function () { refresh(false); })
					.fail(function () { $li.removeClass('is-gone'); alert('Gagal menghubungi server.'); });
			});
			// Tombol Proses / judul: rilis langsung hilang dari daftar (editor menandainya "dibuka" di server).
			$('#gwp_inbox_widget').on('click', '.gwp-icon-process, .gwp-dw-subj', function () {
				$(this).closest('li').fadeOut(250);
			});
			// Video lama: abaikan (diganti video lain yang belum ada artikelnya).
			$('#gwp_inbox_widget').on('click', '.gwp-yt-skip', function () {
				var $b = $(this);
				if (!window.confirm('Abaikan video ini? Video tidak akan ditawarkan lagi.')) { return; }
				$b.closest('li').addClass('is-gone');
				$.post(ajaxurl, { action: 'gwp_yt_forget', nonce: nonce, id: $b.data('id') })
					.always(function () { refresh(false); });
			});
			// Video YouTube yang gagal: coba lagi.
			$('#gwp_inbox_widget').on('click', '.gwp-yt-make', function () {
				var $b = $(this).prop('disabled', true).text('Mengantre…');
				$.post(ajaxurl, { action: 'gwp_yt_make', nonce: nonce, id: $b.data('id') })
					.always(function () { setTimeout(function () { refresh(false); }, 1500); });
			});
			// Filter per label.
			$('#gwp_inbox_widget').on('click', '.gwp-chip', function () {
				var lab = $(this).data('label');
				$(this).addClass('is-on').siblings().removeClass('is-on');
				$('#gwp_inbox_widget .gwp-dw-list li[data-id]').each(function () {
					var ls = $(this).data('labels') || [];
					$(this).toggle(!lab || ls.indexOf(lab) >= 0);
				});
			});
			// Muat ulang otomatis tiap 5 menit selama tab Dashboard terlihat.
			setInterval(function () { if (!document.hidden) { refresh(false); } }, 5 * 60 * 1000);

			// Pilih beberapa rilis lalu abaikan sekaligus.
			function bulkSync() {
				var $vis = $('#gwp_inbox_widget .gwp-dw-list li[data-id]:visible .gwp-bulk-cb');
				var n = $('#gwp_inbox_widget .gwp-bulk-cb:checked').length;
				$('#gwp_inbox_widget .gwp-bulk-n').text(n);
				$('#gwp_inbox_widget .gwp-bulk-dismiss').prop('disabled', !n);
				$('#gwp_inbox_widget .gwp-bulk-all').prop('checked', $vis.length > 0 && $vis.filter(':checked').length === $vis.length);
				$('#gwp_inbox_widget .gwp-bulk-cb').each(function () { $(this).closest('li').toggleClass('is-checked', this.checked); });
			}
			$('#gwp_inbox_widget').on('change', '.gwp-bulk-cb', bulkSync);
			$('#gwp_inbox_widget').on('change', '.gwp-bulk-all', function () {
				var on = this.checked;
				// Hanya rilis yang sedang tampil (ikut filter label).
				$('#gwp_inbox_widget .gwp-dw-list li[data-id]').each(function () {
					$(this).find('.gwp-bulk-cb').prop('checked', on && $(this).is(':visible'));
				});
				bulkSync();
			});
			$('#gwp_inbox_widget').on('click', '.gwp-chip', function () { setTimeout(bulkSync, 0); });
			$('#gwp_inbox_widget').on('click', '.gwp-bulk-dismiss', function () {
				var ids = $('#gwp_inbox_widget .gwp-bulk-cb:checked').map(function () { return this.value; }).get();
				if (!ids.length || !window.confirm('Abaikan ' + ids.length + ' rilis terpilih? Rilis akan hilang dari Kotak Masuk dan lampirannya dihapus.')) { return; }
				var $btn = $(this).prop('disabled', true);
				$('#gwp_inbox_widget .gwp-bulk-cb:checked').closest('li').addClass('is-gone');
				$.post(ajaxurl, { action: 'gwp_inbox_dismiss_bulk', nonce: nonce, ids: ids })
					.done(function (r) {
						if (!r || !r.success) { alert((r && r.data && r.data.message) || 'Gagal.'); }
						refresh(false);
					})
					.fail(function () { alert('Gagal menghubungi server.'); refresh(false); });
			});

			$('#gwp_inbox_widget').on('click', '.gwp-dw-dismiss', function () {
				var $li = $(this).closest('li');
				if (!window.confirm('Abaikan rilis ini? Rilis akan hilang dari Kotak Masuk dan lampirannya dihapus.')) { return; }
				$li.addClass('is-gone');
				$.post(ajaxurl, { action: 'gwp_inbox_dismiss', nonce: nonce, id: $li.data('id') })
					.done(function (r) {
						if (!r || !r.success) { $li.removeClass('is-gone'); alert((r && r.data && r.data.message) || 'Gagal.'); return; }
						var inOpened = $li.closest('.gwp-op-list').length > 0; // daftar "Dibuka, belum diproses" tidak dihitung di badge
						$li.slideUp(150, function () {
							$li.remove();
							if (inOpened) { return; }
							var $b = $('.gwp-dw-badge'), n = parseInt($b.first().text(), 10) - 1; // judul widget muncul di beberapa tempat
							if (n > 0) { $b.text(n); } else { $b.remove(); }
							if (!$('#gwp_inbox_widget .gwp-dw-list li[data-id]').length) { $('#gwp_inbox_widget .gwp-dw-list:not(.gwp-yt-list)').replaceWith('<p class="gwp-dw-empty">Tidak ada press release baru. 🎉</p>'); }
						});
					})
					.fail(function () { $li.removeClass('is-gone'); alert('Gagal menghubungi server.'); });
			});
		});
		</script>
		<?php
	}

	public static function register_cpt() {
		register_post_type( self::CPT, array(
			'public'              => false,
			'show_ui'             => false,
			'show_in_rest'        => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'query_var'           => false,
			'rewrite'             => false,
			'supports'            => array( 'title', 'editor' ),
			'label'               => GWP_Settings::brand() . ' Inbox',
		) );
	}

	/** Baca meta berupa daftar; aman untuk item lama yang belum punya meta tersebut. */
	private static function meta_list( $id, $key ) {
		$v = get_post_meta( $id, $key, true );
		return is_array( $v ) ? array_values( array_filter( $v, function ( $x ) {
			return is_array( $x ) || is_string( $x ) && '' !== $x;
		} ) ) : array();
	}

	/**
	 * Bersihkan alamat email berformat "Nama <email@x>".
	 * (sanitize_text_field() akan membuang "<email@x>" karena dianggap tag HTML.)
	 */
	public static function clean_address( $raw ) {
		$raw = trim( wp_check_invalid_utf8( (string) $raw ) );
		if ( preg_match( '/^\s*"?([^"<]*?)"?\s*<([^<>\s]+@[^<>\s]+)>/', $raw, $m ) ) {
			$name  = trim( sanitize_text_field( $m[1] ) );
			$email = sanitize_email( $m[2] );
			return $email ? ( $name ? $name . ' <' . $email . '>' : $email ) : $name;
		}
		$email = sanitize_email( $raw );
		return is_email( $email ) ? $email : sanitize_text_field( $raw );
	}

	/** Daftar label Gmail yang dipantau. */
	public static function labels() {
		$l = array_values( array_unique( array_filter( array_map( 'trim', explode( ',', (string) GWP_Settings::get( 'inbox_label' ) ) ) ) ) );
		return $l ? $l : array( 'Press Release' );
	}

	/** Warna tetap per label (badge). */
	public static function label_color( $label ) {
		$h = hexdec( substr( md5( strtolower( $label ) ), 0, 6 ) ) % 360;
		return 'hsl(' . $h . ',62%,42%)';
	}

	/* ---------------- Kunci rahasia ---------------- */

	public static function key() {
		$k = (string) GWP_Settings::get( 'inbox_key' );
		if ( strlen( $k ) < 32 ) {
			$k = self::regenerate_key();
		}
		return $k;
	}

	public static function regenerate_key() {
		$k    = wp_generate_password( 40, false, false );
		$opts = (array) get_option( GWP_Settings::OPTION, array() );
		$opts['inbox_key'] = $k;
		update_option( GWP_Settings::OPTION, $opts );
		return $k;
	}

	public static function endpoint() {
		return rest_url( 'gwigwi/v1/inbox' );
	}

	/** Batas aman ukuran satu lampiran (MB) sesuai post_max_size server (base64 menambah ±37%). */
	public static function max_file_mb() {
		$post = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
		$mem  = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		$lim  = $post > 0 ? $post : 8 * 1048576;
		if ( $mem > 0 ) {
			$lim = min( $lim, (int) ( $mem / 4 ) );
		}
		return max( 1, (int) floor( $lim / 1.4 / 1048576 ) );
	}

	/* ---------------- Penyimpanan file privat ---------------- */

	private static function base_dir() {
		$up   = wp_upload_dir();
		$base = trailingslashit( $up['basedir'] ) . 'gwp-inbox';
		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
		}
		// Blokir akses langsung (Apache/LiteSpeed). Di Nginx, nama folder acak tetap melindungi.
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			file_put_contents( $base . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			file_put_contents( $base . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
		}
		return $base;
	}

	private static function valid_content( $ext, $bin ) {
		if ( 'pdf' === $ext ) {
			return 0 === strpos( $bin, '%PDF' );
		}
		if ( 'docx' === $ext ) {
			return 0 === strpos( $bin, "PK\x03\x04" );
		}
		$info = @getimagesizefromstring( $bin ); // phpcs:ignore
		return $info && in_array( $info['mime'], array( 'image/jpeg', 'image/png', 'image/webp' ), true );
	}

	private static function item_dir( $id ) {
		$folder = (string) get_post_meta( $id, '_gwp_folder', true );
		if ( ! $folder ) {
			$folder = strtolower( wp_generate_password( 24, false, false ) );
			update_post_meta( $id, '_gwp_folder', $folder );
		}
		$dir = self::base_dir() . '/' . $folder;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return array( $dir, $folder );
	}

	/**
	 * Simpan satu file ke item. Mengembalikan true, atau string alasan ditolak.
	 * $origin: 'email' (lampiran) atau URL cloud asal file.
	 */
	private static function store_file( $id, $name, $bin, $origin = 'email' ) {
		$name = sanitize_file_name( $name );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! $name || ! in_array( $ext, self::EXT, true ) ) {
			return 'format tidak didukung';
		}
		if ( ! self::valid_content( $ext, $bin ) ) {
			return 'isi file tidak sesuai format';
		}
		$files = self::meta_list( $id, '_gwp_files' );
		foreach ( $files as $f ) {
			if ( $f['name'] === $name && (int) $f['size'] === strlen( $bin ) ) {
				return true; // sudah ada (pengiriman ulang).
			}
		}
		list( $dir, $folder ) = self::item_dir( $id );
		$file = wp_unique_filename( $dir, $name );
		file_put_contents( $dir . '/' . $file, $bin ); // phpcs:ignore
		$files[] = array(
			'name'   => $name,
			'path'   => $folder . '/' . $file,
			'ext'    => 'jpeg' === $ext ? 'jpg' : $ext,
			'size'   => strlen( $bin ),
			'origin' => $origin,
		);
		update_post_meta( $id, '_gwp_files', array_values( $files ) );
		return true;
	}

	private static function delete_files( $id ) {
		$folder = (string) get_post_meta( $id, '_gwp_folder', true );
		$base   = self::base_dir();
		foreach ( self::meta_list( $id, '_gwp_files' ) as $f ) {
			$path = $base . '/' . $f['path'];
			if ( is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore
			}
		}
		if ( $folder && is_dir( $base . '/' . $folder ) ) {
			foreach ( (array) glob( $base . '/' . $folder . '/*' ) as $left ) {
				@unlink( $left ); // phpcs:ignore
			}
			@rmdir( $base . '/' . $folder ); // phpcs:ignore
		}
	}

	/** Rilis yang sudah dibuka (tombol Proses) tapi belum jadi artikel, 14 hari terakhir. */
	private static function opened_items( $limit = 20 ) {
		return get_posts( array(
			'post_type'        => self::CPT,
			'post_status'      => 'private',
			'numberposts'      => $limit,
			'suppress_filters' => true,
			'meta_key'         => '_gwp_opened', // phpcs:ignore
			'orderby'          => 'meta_value_num',
			'order'            => 'DESC',
			'meta_query'       => array( // phpcs:ignore
				array( 'key' => '_gwp_state', 'value' => 'new' ),
				array( 'key' => '_gwp_opened', 'value' => time() - 14 * DAY_IN_SECONDS, 'compare' => '>', 'type' => 'NUMERIC' ),
			),
		) );
	}

	/** Daftar kecil "Dibuka, belum diproses" di bawah Kotak Masuk: buka lagi, kembalikan, atau abaikan. */
	private static function opened_html() {
		$items = self::opened_items();
		if ( ! $items ) {
			return;
		}
		echo '<details class="gwp-op"><summary>Dibuka, belum diproses (' . count( $items ) . ')</summary><ul class="gwp-op-list">';
		foreach ( $items as $p ) {
			$it  = self::summary( $p );
			$url = admin_url( 'post-new.php?gwp_inbox=' . (int) $it['id'] );
			echo '<li data-id="' . (int) $it['id'] . '"><div class="gwp-dw-main"><a href="' . esc_url( $url ) . '">' . esc_html( $it['subject'] ) . '</a>';
			echo '<div class="gwp-dw-meta">Dibuka ' . esc_html( wp_date( 'j M H:i', (int) get_post_meta( $p->ID, '_gwp_opened', true ) ) ) . ' · ' . esc_html( trim( preg_replace( '/\s*<[^>]*>\s*/', '', $it['from'] ) ) ) . '</div></div>';
			echo '<div class="gwp-dw-actions gwp-dw-icons"><a class="button button-small" href="' . esc_url( $url ) . '">Buka lagi</a> <button type="button" class="button button-small gwp-op-back" title="Tampilkan lagi di Kotak Masuk">↩ Kembalikan</button>';
			echo '<button type="button" class="gwp-icon-btn gwp-icon-dismiss gwp-dw-dismiss" title="Abaikan (hapus)" aria-label="Abaikan"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></div></li>';
		}
		echo '</ul></details>';
	}

	/** "Kembalikan": rilis yang sudah dibuka tampil lagi di Kotak Masuk. */
	public static function ajax_reopen() {
		self::guard();
		$id = self::item_id();
		if ( self::CPT === get_post_type( $id ) ) {
			delete_post_meta( $id, '_gwp_opened' );
		}
		wp_send_json_success();
	}

	/** Tombol Proses / judul diklik: rilis disembunyikan dari Kotak Masuk (tetap bisa diproses di editor). */
	public static function mark_opened( $id ) {
		if ( self::CPT === get_post_type( $id ) && 'new' === get_post_meta( $id, '_gwp_state', true ) && ! get_post_meta( $id, '_gwp_opened', true ) ) {
			update_post_meta( $id, '_gwp_opened', time() );
		}
	}

	public static function mark( $id, $state, $post_id = 0 ) {
		if ( self::CPT !== get_post_type( $id ) ) {
			return;
		}
		update_post_meta( $id, '_gwp_state', $state );
		if ( $post_id ) {
			update_post_meta( $id, '_gwp_post', (int) $post_id );
			// Info pengirim untuk fitur "Kirim Email saat Publish".
			update_post_meta( $post_id, '_gwp_src_from', (string) get_post_meta( $id, '_gwp_from', true ) );
			update_post_meta( $post_id, '_gwp_src_reply', (string) get_post_meta( $id, '_gwp_reply_to', true ) );
			update_post_meta( $post_id, '_gwp_src_rfcid', (string) get_post_meta( $id, '_gwp_rfcid', true ) );
			update_post_meta( $post_id, '_gwp_src_subject', get_the_title( $id ) );
		}
		update_post_meta( $id, '_gwp_closed', time() );
		self::delete_files( $id ); // file press release tidak disimpan lebih lama dari perlu.
		// Password link cloud juga tidak perlu disimpan lagi.
		$links = self::meta_list( $id, '_gwp_links' );
		foreach ( $links as &$l ) {
			$l['password'] = '';
		}
		update_post_meta( $id, '_gwp_links', $links );
		delete_post_meta( $id, '_gwp_html' );
	}

	/* ---------------- Analisis isi email ---------------- */

	/** Ambil ID video YouTube dari teks/HTML apa pun. */
	/**
	 * Cari video YouTube di email selengkap mungkin:
	 * link langsung, link ter-encode (google.com/url?q=…), thumbnail i.ytimg.com/vi/ID,
	 * dan link pelacak/pemendek (Mailchimp, SendGrid, HubSpot, bit.ly, …) yang di-resolve ke tujuan akhirnya.
	 */
	public static function find_videos( $plain, $urls = array(), $anchors = array(), $thumbs = array() ) {
		$plain = html_entity_decode( (string) $plain, ENT_QUOTES, 'UTF-8' );
		if ( preg_match_all( '~https?://[^\s<>"\'\)\]]+~i', $plain, $m ) ) {
			foreach ( $m[0] as $u ) {
				$urls[] = $u;
				// Teks di baris yang sama sebagai label (mis. "Tonton trailer: https://bit.ly/…").
				$pos  = strpos( $plain, $u );
				$from = max( 0, (int) strrpos( substr( $plain, 0, $pos ), "\n" ) );
				$anchors[] = array( $u, substr( $plain, $from, $pos - $from ) );
			}
		}
		$scan = array();
		foreach ( $urls as $u ) {
			$u      = html_entity_decode( (string) $u, ENT_QUOTES, 'UTF-8' );
			$scan[] = $u;
			$scan[] = rawurldecode( $u );
			$scan[] = rawurldecode( rawurldecode( $u ) );
		}
		$ids = self::youtube_ids( implode( "\n", $scan ) . "\n" . $plain );
		foreach ( (array) $thumbs as $src ) {
			if ( preg_match( '~(?:i\d?\.ytimg\.com|img\.youtube\.com)/vi(?:_webp)?/([A-Za-z0-9_-]{11})/~i', (string) $src, $mm ) ) {
				$ids[] = $mm[1];
			}
		}
		// Link pelacak / pemendek: ikuti redirect-nya.
		$cand = array();
		foreach ( $anchors as $a ) {
			$u = html_entity_decode( (string) $a[0], ENT_QUOTES, 'UTF-8' );
			if ( ! preg_match( '~^https?://~i', $u ) || isset( $cand[ $u ] ) || self::youtube_ids( rawurldecode( $u ) ) ) {
				continue;
			}
			$label = (string) $a[1];
			// Jangan pernah "mengklik" link berhenti langganan / pengaturan email.
			if ( preg_match( '~unsub|opt[\s_-]?out|berhenti|preferen|preference|manage\s*(your\s*)?(email|subscription)|view\s*(in|this)\s*(browser|email)|lihat\s*di\s*browser~i', $u . ' ' . $label ) ) {
				continue;
			}
			$host     = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
			$tracker  = preg_match( '~(list-manage\.com|mailchi\.mp|sendgrid\.net|hubspot|hs-sites|hubspotlinks|hsms|mjt\.lu|sendibt|sendinblue|brevo|mailjet|mcusercontent|klaviyo|constantcontact|rs6\.net|cmail\d*\.com|createsend|mandrillapp|mailgun|sparkpost|amazonses|awstrack\.me|exacttarget|salesforce|pardot|marketo|mktoweb|eloqua|campaign-archive|bit\.ly|bitly\.|s\.id|tinyurl|t\.co|lnkd\.in|goo\.gl|ow\.ly|rebrand\.ly|cutt\.ly|shorturl|is\.gd|buff\.ly|linktr\.ee|link\.|click\.|track\.|links\.|email\.|go\.)~i', $host )
				|| preg_match( '~/(ls/click|track/click|c/|click|redirect|r/|wf/click)~i', (string) wp_parse_url( $u, PHP_URL_PATH ) );
			$videoish = preg_match( '~video|youtube|youtu|trailer|teaser|tonton|nonton|watch|siaran|livestream|ytimg|▶~i', $label );
			if ( $tracker || $videoish ) {
				$cand[ $u ] = true;
			}
		}
		if ( $cand ) {
			$ids = array_merge( $ids, self::youtube_ids( implode( "\n", self::resolve_urls( array_slice( array_keys( $cand ), 0, 15 ) ) ) ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Ikuti redirect beberapa URL (maks. 6 lompatan, total ±25 detik), kembalikan semua URL yang dilalui.
	 * Tiap lompatan memakai wp_safe_remote_get: alamat lokal/jaringan internal ditolak.
	 */
	public static function resolve_urls( $urls ) {
		$out   = array();
		$start = microtime( true );
		foreach ( (array) $urls as $u ) {
			$cur = (string) $u;
			for ( $hop = 0; $hop < 6 && $cur; $hop++ ) {
				if ( microtime( true ) - $start > 25 ) {
					break 2;
				}
				$out[] = $cur;
				$out[] = rawurldecode( $cur );
				if ( self::youtube_ids( rawurldecode( $cur ) ) ) {
					break; // sudah sampai di YouTube.
				}
				$res = wp_safe_remote_get( $cur, array(
					'timeout'             => 6,
					'redirection'         => 0,
					'limit_response_size' => 65536,
					'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130 Safari/537.36',
				) );
				if ( is_wp_error( $res ) ) {
					break;
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
				$loc  = wp_remote_retrieve_header( $res, 'location' );
				if ( is_array( $loc ) ) {
					$loc = end( $loc );
				}
				if ( $code >= 300 && $code < 400 && $loc ) {
					$cur = WP_Http::make_absolute_url( $loc, $cur );
					continue;
				}
				// Halaman perantara (meta refresh / JS) yang memuat URL tujuan.
				$body = (string) wp_remote_retrieve_body( $res );
				if ( $body && preg_match_all( '~https?:(?://|\\\\/\\\\/)[^\s"\'<>]*(?:youtube\.com|youtu\.be)[^\s"\'<>]*~i', $body, $bm ) ) {
					foreach ( array_slice( $bm[0], 0, 5 ) as $x ) {
						$out[] = stripslashes( $x );
						$out[] = rawurldecode( stripslashes( $x ) );
					}
				}
				break;
			}
		}
		return $out;
	}

	public static function youtube_ids( $text ) {
		$ids  = array();
		$text = str_ireplace( array( '\\/', '\\u002F' ), '/', (string) $text ); // URL di dalam JSON: youtube.com\/embed\/…
		$re  = '~(?:youtube\.com/(?:watch\?(?:[^\s"\'<>]*&)?v=|shorts/|live/|embed/|v/)|youtu\.be/|youtube-nocookie\.com/embed/)([A-Za-z0-9_-]{11})~i';
		if ( preg_match_all( $re, (string) $text, $m ) ) {
			foreach ( $m[1] as $vid ) {
				$ids[ $vid ] = true;
			}
		}
		return array_keys( $ids );
	}

	private static function cloud_host( $url ) {
		$h = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$map = array(
			'dropbox.com'          => 'Dropbox',
			'dropboxusercontent'   => 'Dropbox',
			'drive.google.com'     => 'Google Drive',
			'docs.google.com'      => 'Google Docs',
			'box.com'              => 'Box',
			'boxcloud.com'         => 'Box',
			'onedrive.live.com'    => 'OneDrive',
			'1drv.ms'              => 'OneDrive',
			'sharepoint.com'       => 'OneDrive/SharePoint',
			'wetransfer.com'       => 'WeTransfer',
			'we.tl'                => 'WeTransfer',
			'mega.nz'              => 'MEGA',
			'icloud.com'           => 'iCloud',
			'mediafire.com'        => 'MediaFire',
			'frame.io'             => 'Frame.io',
			'bynder.com'           => 'Bynder',
			'brandfolder.com'      => 'Brandfolder',
			'widen.net'            => 'Widen',
		);
		foreach ( $map as $needle => $label ) {
			if ( false !== strpos( $h, $needle ) ) {
				return $label;
			}
		}
		return '';
	}

	/** Cari password per baris teks. Mengembalikan [ ['pw'=>..., 'line'=>n], ... ]. */
	private static function find_passwords( $lines ) {
		$out = array();
		$re  = '~(?:password|passcode|pass\s*word|pwd|kata\s*sandi|sandi|kode\s*akses|access\s*code|パスワード)\s*(?:\([^)]*\))?\s*(?:is|adalah|:|=|：|-)\s*["\'“”‘’]?([^\s"\'“”‘’<>()]{3,64})~iu';
		foreach ( $lines as $n => $line ) {
			if ( preg_match_all( $re, $line, $m ) ) {
				foreach ( $m[1] as $pw ) {
					$pw = rtrim( $pw, '.,;' );
					if ( strlen( $pw ) >= 3 ) {
						$out[] = array( 'pw' => $pw, 'line' => $n );
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Pasangkan password ke link:
	 *  - link di baris yang sama dengan password,
	 *  - atau kelompok baris link tepat di atas baris password,
	 *  - password yang berdiri sendiri (tanpa link terdekat) dan satu-satunya → berlaku untuk semua link.
	 */
	private static function pair_passwords( &$links, $lines ) {
		$pws = self::find_passwords( $lines );
		if ( ! $links || ! $pws ) {
			return;
		}
		$link_lines = array();
		foreach ( $links as $i => $l ) {
			$link_lines[ $l['line'] ][] = $i;
		}
		$pw_lines = array();
		foreach ( $pws as $p ) {
			$pw_lines[ $p['line'] ] = true;
		}
		$orphans = array();
		foreach ( $pws as $p ) {
			$targets = array();
			if ( isset( $link_lines[ $p['line'] ] ) ) {
				$targets = $link_lines[ $p['line'] ];
			} else {
				for ( $n = $p['line'] - 1; $n >= 0 && $n >= $p['line'] - 6; $n-- ) {
					if ( isset( $pw_lines[ $n ] ) ) {
						break; // milik password lain.
					}
					if ( isset( $link_lines[ $n ] ) ) {
						$targets = array_merge( $targets, $link_lines[ $n ] );
					} elseif ( $targets || '' !== trim( $lines[ $n ] ) && ! preg_match( '~:\s*$~', $lines[ $n ] ) ) {
						// berhenti di baris non-link setelah kelompok link (judul "Assets:" boleh dilewati).
						if ( $targets ) {
							break;
						}
						if ( '' !== trim( $lines[ $n ] ) ) {
							break;
						}
					}
				}
			}
			if ( ! $targets ) {
				$orphans[] = $p['pw'];
				continue;
			}
			foreach ( $targets as $i ) {
				if ( '' === $links[ $i ]['password'] ) {
					$links[ $i ]['password'] = $p['pw'];
				}
			}
		}
		if ( 1 === count( $pws ) && 1 === count( $orphans ) ) {
			foreach ( $links as &$l ) {
				$l['password'] = $orphans[0];
			}
			unset( $l );
		}
	}

	/** Analisis body: link cloud (+password), video YouTube, URL gambar di HTML. */
	public static function analyze( $plain, $html ) {
		$urls    = array();
		$imgs    = array();
		$anchors = array(); // [url, teks link / alt gambar]
		$thumbs  = array(); // src gambar (untuk thumbnail YouTube)

		if ( $html && class_exists( 'DOMDocument' ) ) {
			$dom = new DOMDocument();
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NONET );
			libxml_clear_errors();
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$href = trim( $a->getAttribute( 'href' ) );
				$urls[] = $href;
				$label  = trim( $a->textContent );
				foreach ( $a->getElementsByTagName( 'img' ) as $im ) {
					$label .= ' ' . $im->getAttribute( 'alt' ) . ' ' . $im->getAttribute( 'src' );
				}
				$anchors[] = array( $href, $label );
			}
			foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
				$src = trim( $img->getAttribute( 'src' ) );
				$thumbs[] = $src;
				$w   = (int) $img->getAttribute( 'width' );
				$h   = (int) $img->getAttribute( 'height' );
				// Lewati piksel pelacak, ikon sosial media, dan gambar kecil yang ukurannya disebut di HTML.
				if ( 0 === strpos( $src, 'http' ) && ! ( ( $w && $w < 200 ) || ( $h && $h < 120 ) )
					&& ! preg_match( '~(track|pixel|open\.|beacon|spacer|/icons?/|social|facebook|twitter|instagram|linkedin|youtube\.com/yt|ytimg\.com|img\.youtube\.com|logo)~i', $src ) ) {
					$imgs[] = esc_url_raw( $src );
				}
			}
		}
		if ( preg_match_all( '~https?://[^\s<>"\'\)\]]+~i', (string) $plain, $m ) ) {
			$urls = array_merge( $urls, $m[0] );
		}

		$videos = self::find_videos( $plain, $urls, $anchors, $thumbs );

		// Link cloud (urut kemunculan), dengan nomor baris untuk dipasangkan dengan password.
		$lines = preg_split( '~\r\n|\r|\n~', (string) $plain );
		$links = array();
		$seen  = array();
		foreach ( $urls as $u ) {
			$u = rtrim( html_entity_decode( $u ), '.,;' );
			if ( ! preg_match( '~^https?://~i', $u ) || isset( $seen[ $u ] ) ) {
				continue;
			}
			$host = self::cloud_host( $u );
			if ( ! $host ) {
				continue;
			}
			$seen[ $u ] = true;
			$line       = PHP_INT_MAX;
			foreach ( $lines as $n => $txt ) {
				if ( false !== strpos( $txt, $u ) ) {
					$line = $n;
					break;
				}
			}
			$links[] = array(
				'url'      => esc_url_raw( $u ),
				'host'     => $host,
				'password' => '',
				'status'   => 'new',
				'note'     => '',
				'pos'      => $line,
				'line'     => $line,
			);
		}
		usort( $links, function ( $a, $b ) {
			return $a['pos'] <=> $b['pos'];
		} );
		self::pair_passwords( $links, $lines );
		foreach ( $links as &$l ) {
			unset( $l['pos'], $l['line'] );
		}
		unset( $l );

		return array(
			'links'  => array_slice( $links, 0, 10 ),
			'videos' => array_slice( $videos, 0, 10 ),
			'images' => array_slice( array_values( array_unique( $imgs ) ), 0, 12 ),
		);
	}

	/* ---------------- REST: terima kiriman dari Apps Script ---------------- */

	public static function register_route() {
		register_rest_route( 'gwigwi/v1', '/inbox', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'receive' ),
			'permission_callback' => array( __CLASS__, 'check_key' ),
		) );
	}

	public static function check_key( WP_REST_Request $req ) {
		$given = (string) $req->get_header( 'x-gwp-key' );
		if ( '' === $given || ! hash_equals( self::key(), $given ) ) {
			return new WP_Error( 'gwp_forbidden', 'Kunci tidak valid.', array( 'status' => 401 ) );
		}
		return true;
	}

	private static function find_by_msgid( $msgid ) {
		$ids = get_posts( array(
			'post_type'   => self::CPT,
			'post_status' => 'any',
			'meta_key'    => '_gwp_msgid', // phpcs:ignore
			'meta_value'  => $msgid, // phpcs:ignore
			'fields'      => 'ids',
			'numberposts' => 1,
		) );
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Satu endpoint, tiga jenis kiriman (supaya lampiran besar tidak terbentur post_max_size):
	 *  - {ping:true}
	 *  - {message_id, subject, from, date, body, body_html}  → buat item
	 *  - {message_id, attachment:{name,data}}                → tambah lampiran
	 *  - {message_id, skipped:[{name,reason}]}               → catat lampiran yang tidak terkirim
	 */
	public static function receive( WP_REST_Request $req ) {
		if ( strlen( (string) $req->get_body() ) > self::MAX_BYTES ) {
			return new WP_Error( 'gwp_too_big', 'Kiriman terlalu besar.', array( 'status' => 413 ) );
		}
		$p = $req->get_json_params();
		if ( ! is_array( $p ) ) {
			return new WP_Error( 'gwp_bad', 'Format tidak valid (kiriman kosong atau melebihi post_max_size server).', array( 'status' => 400 ) );
		}
		if ( ! empty( $p['ping'] ) ) {
			return array( 'ok' => true, 'message' => 'Koneksi ke ' . GWP_Settings::menu_title() . ' berhasil.', 'site' => get_bloginfo( 'name' ), 'max_file_mb' => self::max_file_mb() );
		}

		$msgid = substr( sanitize_text_field( $p['message_id'] ?? '' ), 0, 190 );
		if ( '' === $msgid ) {
			return new WP_Error( 'gwp_bad', 'message_id kosong.', array( 'status' => 400 ) );
		}
		$id = self::find_by_msgid( $msgid );

		// --- Tambah satu lampiran ---
		if ( isset( $p['attachment'] ) ) {
			if ( ! $id ) {
				return new WP_Error( 'gwp_bad', 'Item belum ada.', array( 'status' => 404 ) );
			}
			$bin = base64_decode( (string) ( $p['attachment']['data'] ?? '' ), true ); // phpcs:ignore
			$res = false === $bin ? 'data rusak' : self::store_file( $id, (string) ( $p['attachment']['name'] ?? '' ), $bin, 'email' );
			if ( true !== $res ) {
				self::add_skipped( $id, (string) ( $p['attachment']['name'] ?? '' ), $res );
			}
			return array( 'ok' => true, 'id' => $id, 'stored' => true === $res, 'reason' => true === $res ? '' : $res );
		}

		// --- Catat lampiran yang tidak bisa dikirim (terlalu besar, format lain) ---
		if ( isset( $p['skipped'] ) ) {
			if ( $id ) {
				foreach ( array_slice( (array) $p['skipped'], 0, 30 ) as $s ) {
					self::add_skipped( $id, (string) ( $s['name'] ?? '' ), (string) ( $s['reason'] ?? '' ) );
				}
			}
			return array( 'ok' => true, 'id' => $id );
		}

		// --- Item baru (metadata + body) ---
		if ( $id ) {
			return array( 'ok' => true, 'duplicate' => true, 'id' => $id );
		}
		$subject = sanitize_text_field( $p['subject'] ?? '' );
		$body    = sanitize_textarea_field( mb_substr( (string) ( $p['body'] ?? '' ), 0, 200000 ) );
		$html    = mb_substr( (string) ( $p['body_html'] ?? '' ), 0, 600000 );

		$ts = strtotime( (string) ( $p['date'] ?? '' ) );
		if ( $ts && $ts < time() - self::days() * DAY_IN_SECONDS ) {
			// Lebih lama dari batas hari: tidak disimpan (skrip tetap menandainya terkirim).
			return array( 'ok' => true, 'skipped' => 'old', 'message' => 'Email lebih lama dari ' . self::days() . ' hari, dilewati.' );
		}
		$ts  = $ts ? min( $ts, time() ) : time();
		$gmt = gmdate( 'Y-m-d H:i:s', $ts );

		$id = wp_insert_post( array(
			'post_type'     => self::CPT,
			'post_status'   => 'private',
			'post_title'    => $subject ? $subject : '(tanpa subjek)',
			'post_content'  => $body,
			'post_date_gmt' => $gmt,
			'post_date'     => get_date_from_gmt( $gmt ),
		), true );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'gwp_db', 'Gagal menyimpan.', array( 'status' => 500 ) );
		}
		$an = self::analyze( $body, $html );
		update_post_meta( $id, '_gwp_msgid', $msgid );
		update_post_meta( $id, '_gwp_from', self::clean_address( $p['from'] ?? '' ) );
		update_post_meta( $id, '_gwp_reply_to', self::clean_address( $p['reply_to'] ?? '' ) );
		$labels = array();
		$conf   = array();
		foreach ( self::labels() as $c ) {
			$conf[ strtolower( $c ) ] = $c;
		}
		foreach ( array_slice( (array) ( $p['labels'] ?? array() ), 0, 6 ) as $l ) {
			$l = trim( sanitize_text_field( (string) $l ) );
			if ( '' !== $l ) {
				$labels[] = $conf[ strtolower( $l ) ] ?? $l; // samakan penulisan dengan pengaturan
			}
		}
		update_post_meta( $id, '_gwp_labels', array_values( array_unique( $labels ) ) );
		update_post_meta( $id, '_gwp_rfcid', substr( preg_replace( '/[^\x21-\x7E]/', '', (string) ( $p['rfc_message_id'] ?? '' ) ), 0, 250 ) );
		update_post_meta( $id, '_gwp_date', sanitize_text_field( $p['date'] ?? '' ) );
		update_post_meta( $id, '_gwp_files', array() );
		update_post_meta( $id, '_gwp_links', $an['links'] );
		update_post_meta( $id, '_gwp_videos', $an['videos'] );
		update_post_meta( $id, '_gwp_video_scan', 1 );
		update_post_meta( $id, '_gwp_img_urls', $an['images'] );
		update_post_meta( $id, '_gwp_skipped', array() );
		update_post_meta( $id, '_gwp_state', 'new' );

		// Pengirim baru → otomatis jadi kontak (alamat yang dipakai untuk membalas: Reply-To bila ada).
		if ( class_exists( 'GWP_Mailer' ) ) {
			$reply = (string) get_post_meta( $id, '_gwp_reply_to', true );
			GWP_Mailer::auto_add_sender( $reply ? $reply : (string) get_post_meta( $id, '_gwp_from', true ) );
		}

		return array( 'ok' => true, 'id' => $id, 'links' => count( $an['links'] ), 'videos' => count( $an['videos'] ), 'images' => count( $an['images'] ) );
	}

	private static function add_skipped( $id, $name, $reason ) {
		$sk   = self::meta_list( $id, '_gwp_skipped' );
		$sk[] = array( 'name' => sanitize_file_name( $name ), 'reason' => sanitize_text_field( $reason ) );
		update_post_meta( $id, '_gwp_skipped', array_slice( $sk, -30 ) );
	}

	/* ---------------- Unduh otomatis dari link cloud publik ---------------- */

	/** Ubah link berbagi menjadi link unduhan langsung, atau '' bila tidak bisa otomatis. */
	private static function direct_url( $url ) {
		$p    = wp_parse_url( $url );
		$host = strtolower( $p['host'] ?? '' );
		if ( false !== strpos( $host, 'dropbox.com' ) ) {
			$u = remove_query_arg( array( 'dl', 'raw' ), $url );
			return add_query_arg( 'dl', '1', $u ); // folder → otomatis jadi .zip
		}
		if ( 'drive.google.com' === $host ) {
			if ( preg_match( '~/file/d/([A-Za-z0-9_-]{10,})~', $url, $m ) || preg_match( '~[?&]id=([A-Za-z0-9_-]{10,})~', $url, $m ) ) {
				return 'https://drive.usercontent.google.com/download?export=download&confirm=t&id=' . $m[1];
			}
			return ''; // folder Drive: perlu dibuka manual.
		}
		if ( 'docs.google.com' === $host && preg_match( '~/document/d/([A-Za-z0-9_-]{10,})~', $url, $m ) ) {
			return 'https://docs.google.com/document/d/' . $m[1] . '/export?format=docx';
		}
		return '';
	}

	private static function filename_from( $headers, $url, $bin ) {
		$cd = is_array( $headers ) ? ( $headers['content-disposition'] ?? '' ) : '';
		if ( is_array( $cd ) ) {
			$cd = end( $cd );
		}
		$name = '';
		if ( preg_match( "~filename\*=UTF-8''([^;]+)~i", (string) $cd, $m ) ) {
			$name = rawurldecode( $m[1] );
		} elseif ( preg_match( '~filename="?([^";]+)"?~i', (string) $cd, $m ) ) {
			$name = $m[1];
		} else {
			$name = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		}
		$name = sanitize_file_name( $name );
		// Tentukan ekstensi dari isi file bila nama tidak jelas.
		$sig = substr( $bin, 0, 4 );
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array_merge( self::EXT, array( 'zip' ) ), true ) ) {
			if ( '%PDF' === $sig ) {
				$name .= '.pdf';
			} elseif ( "PK\x03\x04" === $sig ) {
				$name .= ( false !== strpos( $bin, 'word/document.xml' ) ? '.docx' : '.zip' );
			} elseif ( "\xFF\xD8\xFF" === substr( $bin, 0, 3 ) ) {
				$name .= '.jpg';
			} elseif ( "\x89PNG" === $sig ) {
				$name .= '.png';
			}
		}
		return $name ? $name : 'file';
	}

	/** Coba unduh semua link cloud publik pada item. Mengembalikan item terbaru. */
	public static function fetch_links( $id ) {
		$links = self::meta_list( $id, '_gwp_links' );
		foreach ( $links as &$l ) {
			if ( 'new' !== $l['status'] ) {
				continue;
			}
			if ( '' !== $l['password'] ) {
				$l['status'] = 'manual';
				$l['note']   = 'Dilindungi password: buka link, unduh, lalu seret file ke kolom upload.';
				continue;
			}
			$direct = self::direct_url( $l['url'] );
			if ( ! $direct ) {
				$l['status'] = 'manual';
				$l['note']   = $l['host'] . ' tidak bisa diunduh otomatis: buka link, unduh, lalu seret file ke kolom upload.';
				continue;
			}
			$res = wp_safe_remote_get( $direct, array(
				'timeout'             => 60,
				'redirection'         => 5,
				'limit_response_size' => self::MAX_CLOUD,
				'user-agent'          => 'Mozilla/5.0 (GwiGwi Paraphraser)',
			) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			$bin  = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
			if ( 200 !== $code || '' === $bin || preg_match( '~^\s*<(!doctype|html)~i', substr( $bin, 0, 200 ) ) ) {
				$l['status'] = 'manual';
				$l['note']   = 'Tidak bisa diunduh otomatis (perlu login/izin atau halaman konfirmasi). Buka link dan unduh manual.';
				continue;
			}
			$hdrs   = wp_remote_retrieve_headers( $res );
			$hdrs   = is_object( $hdrs ) && method_exists( $hdrs, 'getAll' ) ? $hdrs->getAll() : (array) $hdrs;
			$name   = self::filename_from( array_change_key_case( $hdrs ), $direct, $bin );
			$stored = self::store_cloud_blob( $id, $name, $bin, $l['url'] );
			$l['status'] = $stored ? 'done' : 'manual';
			$l['note']   = $stored ? $stored . ' file diambil otomatis.' : 'File di link ini bukan PDF/DOCX/gambar. Buka link untuk memeriksa.';
		}
		unset( $l );
		update_post_meta( $id, '_gwp_links', $links );
	}

	/** Simpan hasil unduhan cloud; .zip (misalnya folder Dropbox) diekstrak. Mengembalikan jumlah file tersimpan. */
	private static function store_cloud_blob( $id, $name, $bin, $origin ) {
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( 'zip' !== $ext ) {
			return true === self::store_file( $id, $name, $bin, $origin ) ? 1 : 0;
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return 0;
		}
		$tmp = tempnam( get_temp_dir(), 'gwpzip' );
		file_put_contents( $tmp, $bin ); // phpcs:ignore
		$zip = new ZipArchive();
		$n   = 0;
		if ( true === $zip->open( $tmp ) ) {
			$total = 0;
			for ( $i = 0; $i < $zip->numFiles && $n < 25; $i++ ) {
				$st    = $zip->statIndex( $i );
				$entry = $st['name'];
				$e     = strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) );
				if ( '/' === substr( $entry, -1 ) || 0 === strpos( basename( $entry ), '.' ) || false !== strpos( $entry, '__MACOSX' ) || ! in_array( $e, self::EXT, true ) ) {
					continue;
				}
				$total += (int) $st['size'];
				if ( $st['size'] > self::MAX_CLOUD || $total > 3 * self::MAX_CLOUD ) {
					continue; // lindungi dari zip bom.
				}
				$data = $zip->getFromIndex( $i );
				if ( false !== $data && true === self::store_file( $id, basename( $entry ), $data, $origin ) ) {
					$n++;
				}
			}
			$zip->close();
		}
		@unlink( $tmp ); // phpcs:ignore
		return $n;
	}

	/* ---------------- AJAX untuk editor (admin saja) ---------------- */

	private static function guard() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
	}

	private static function item_id() {
		$id = isset( $_REQUEST['id'] ) ? (int) $_REQUEST['id'] : 0; // phpcs:ignore
		if ( ! $id || self::CPT !== get_post_type( $id ) ) {
			wp_send_json_error( array( 'message' => 'Item tidak ditemukan.' ), 404 );
		}
		return $id;
	}

	/** Jumlah hari ke belakang yang ditampilkan (default 7). */
	public static function days() {
		return max( 1, min( 30, (int) GWP_Settings::get( 'inbox_days' ) ) );
	}

	/** Argumen query rilis yang belum diproses dan emailnya masuk dalam N hari terakhir. */
	private static function new_args( $limit ) {
		return array(
			'post_type'      => self::CPT,
			'post_status'    => 'private',
			'meta_query'     => array( // phpcs:ignore
				array( 'key' => '_gwp_state', 'value' => 'new' ),
				// Rilis yang sudah dibuka dengan tombol Proses tidak tampil lagi di Kotak Masuk.
				array( 'key' => '_gwp_opened', 'compare' => 'NOT EXISTS' ),
			),
			'posts_per_page' => $limit,
			'orderby'        => 'date', // post_date = tanggal email di Gmail.
			'order'          => 'DESC',
			'date_query'     => array(
				array(
					'column' => 'post_date_gmt',
					'after'  => gmdate( 'Y-m-d H:i:s', time() - self::days() * DAY_IN_SECONDS ),
				),
			),
		);
	}

	/**
	 * Rilis yang belum diproses, terbaru (menurut tanggal email di Gmail) di paling atas.
	 * Diurutkan ulang di PHP agar tidak terpengaruh plugin pengurut post (mis. Post Types Order).
	 */
	private static function new_items( $limit ) {
		$args                     = self::new_args( max( 200, (int) $limit ) );
		$args['suppress_filters'] = true;
		$posts                    = get_posts( $args );
		$ts                       = array();
		foreach ( $posts as $p ) {
			$ts[ $p->ID ] = self::email_ts( $p );
		}
		usort( $posts, function ( $a, $b ) use ( $ts ) {
			return ( $ts[ $b->ID ] <=> $ts[ $a->ID ] ) ?: ( $b->ID <=> $a->ID );
		} );
		return array_slice( $posts, 0, $limit );
	}

	/** Migrasi: item dari versi lama memakai waktu masuk plugin sebagai tanggal → ganti dengan tanggal email. */
	public static function maybe_migrate() {
		if ( version_compare( (string) get_option( 'gwp_db_version', '0' ), '1.5.1', '>=' ) ) {
			return;
		}
		global $wpdb;
		$ids = get_posts( array( 'post_type' => self::CPT, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true ) );
		foreach ( $ids as $id ) {
			$ts = strtotime( (string) get_post_meta( $id, '_gwp_date', true ) );
			if ( $ts ) {
				$gmt = gmdate( 'Y-m-d H:i:s', min( $ts, time() ) );
				$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ) ), array( 'ID' => $id ) ); // phpcs:ignore
				clean_post_cache( $id );
			}
		}
		update_option( 'gwp_db_version', '1.5.1' );
	}

	public static function count_new() {
		$args           = self::new_args( 1 );
		$args['fields'] = 'ids';
		$q              = new WP_Query( $args );
		return (int) $q->found_posts;
	}

	/** Waktu email diterima di Gmail (timestamp UTC). */
	private static function email_ts( $p ) {
		$ts = strtotime( (string) get_post_meta( $p->ID, '_gwp_date', true ) );
		return $ts ? $ts : strtotime( $p->post_date_gmt . ' UTC' );
	}

	/** Kata penting dari sebuah judul (untuk membandingkan dengan artikel yang sudah tayang). */
	private static function keywords( $title ) {
		static $stop = null;
		if ( null === $stop ) {
			$stop = array_flip( explode( ' ', 'press release siaran pers rilis resmi official announces announce announced umumkan mengumumkan hadir hadirkan meluncur meluncurkan launch launches new baru dan dengan untuk yang di ke dari pada ini itu akan sudah the and for with from your our now available tersedia indonesia jakarta info terbaru update news fw fwd re embargo media invitation undangan' ) );
		}
		$t = strtolower( wp_strip_all_tags( html_entity_decode( (string) $title ) ) );
		$t = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $t );
		$out = array();
		foreach ( preg_split( '/\s+/', trim( $t ) ) as $w ) {
			if ( ( mb_strlen( $w ) >= 3 || preg_match( '/\d/', $w ) ) && ! isset( $stop[ $w ] ) ) {
				$out[ $w ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Cari artikel yang sudah tayang/terjadwal (14 hari terakhir) dengan judul mirip subjek email.
	 * Mengembalikan ['title','link','status'] atau null.
	 */
	private static function published_match( $subject ) {
		static $posts = null;
		if ( null === $posts ) {
			$posts = array();
			$q     = get_posts( array(
				'post_type'        => GWP_Metabox::post_types(),
				'post_status'      => array( 'publish', 'future' ),
				'numberposts'      => 400,
				'date_query'       => array( array( 'after' => '14 days ago' ) ),
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => true,
			) );
			foreach ( $q as $post ) {
				$posts[] = array( 'id' => $post->ID, 'title' => $post->post_title, 'kw' => self::keywords( $post->post_title ), 'status' => $post->post_status );
			}
		}
		$kw = self::keywords( $subject );
		if ( count( $kw ) < 2 ) {
			return null;
		}
		$best = null;
		$best_score = 0;
		foreach ( $posts as $p ) {
			$shared = count( array_intersect( $kw, $p['kw'] ) );
			if ( $shared < 2 ) {
				continue;
			}
			$score = $shared / max( 1, min( count( $kw ), count( $p['kw'] ) ) );
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $p;
			}
		}
		if ( ! $best || $best_score < 0.6 ) {
			return null;
		}
		return array( 'title' => $best['title'], 'link' => get_permalink( $best['id'] ), 'status' => $best['status'] );
	}

	/** Judul tampilan: terjemahan Inggris untuk rilis berbahasa Jepang/Korea/Mandarin (bila ada). */
	public static function display_title( $p ) {
		$en = trim( (string) get_post_meta( $p->ID, '_gwp_title_en', true ) );
		return '' !== $en ? $en : $p->post_title;
	}

	private static function summary( $p, $full = false ) {
		$files = array();
		foreach ( self::meta_list( $p->ID, '_gwp_files' ) as $i => $f ) {
			$files[] = array( 'idx' => $i, 'name' => $f['name'], 'ext' => $f['ext'], 'size' => (int) $f['size'], 'cloud' => 'email' !== ( $f['origin'] ?? 'email' ) );
		}
		$links = array();
		foreach ( self::meta_list( $p->ID, '_gwp_links' ) as $l ) {
			$links[] = array(
				'url'      => $l['url'],
				'host'     => $l['host'],
				'status'   => $l['status'],
				'note'     => $l['note'],
				'locked'   => '' !== $l['password'],
				'password' => $full ? $l['password'] : '',
			);
		}
		$out = array(
			'id'       => $p->ID,
			'subject'  => self::display_title( $p ),
			'subject_orig' => (string) get_post_meta( $p->ID, '_gwp_title_en', true ) ? $p->post_title : '',
			'from'     => (string) get_post_meta( $p->ID, '_gwp_from', true ),
			'reply_to' => (string) get_post_meta( $p->ID, '_gwp_reply_to', true ),
			'labels'   => array_map( function ( $l ) {
				return array( 'name' => $l, 'color' => self::label_color( $l ) );
			}, self::meta_list( $p->ID, '_gwp_labels' ) ),
			'date'     => wp_date( 'd M H:i', self::email_ts( $p ) ),
			'date_full'=> wp_date( 'l, d F Y H:i', self::email_ts( $p ) ) . ( 'rss' === get_post_meta( $p->ID, '_gwp_kind', true ) ? ' (terbit di feed)' : ' (diterima di Gmail)' ),
			'kind'     => 'rss' === get_post_meta( $p->ID, '_gwp_kind', true ) ? 'rss' : 'email',
			'url'      => (string) get_post_meta( $p->ID, '_gwp_url', true ),
			'matched'  => array_values( self::meta_list( $p->ID, '_gwp_matched' ) ),
			'published'=> self::published_match( self::display_title( $p ) ),
			'files'    => $files,
			'links'    => $links,
			'videos'   => array_values( self::meta_list( $p->ID, '_gwp_videos' ) ),
			'img_urls' => array_values( self::meta_list( $p->ID, '_gwp_img_urls' ) ),
			'skipped'  => array_values( self::meta_list( $p->ID, '_gwp_skipped' ) ),
			'has_body' => '' !== trim( $p->post_content ),
		);
		if ( $full ) {
			$out['body'] = $p->post_content;
		}
		return $out;
	}

	/* ---------- Untuk GWP Console (aplikasi HP) ---------- */

	/** Ringkasan rilis yang belum diproses, terbaru di atas. */
	public static function console_items( $limit = 60 ) {
		self::enforce_cap();
		return array_map( array( __CLASS__, 'summary' ), array_slice( self::new_items( $limit ), 0, $limit ) );
	}

	/** Detail lengkap satu rilis (isi email ikut), atau null. */
	public static function console_detail( $id ) {
		$p = get_post( (int) $id );
		return ( $p && self::CPT === $p->post_type ) ? self::summary( $p, true ) : null;
	}

	/** Lokasi file lampiran di server: {path, name, ext} atau null bila sudah dihapus. */
	public static function console_file( $id, $idx ) {
		$files = self::meta_list( (int) $id, '_gwp_files' );
		if ( ! isset( $files[ $idx ] ) ) {
			return null;
		}
		$base = realpath( self::base_dir() );
		$path = realpath( self::base_dir() . '/' . $files[ $idx ]['path'] );
		if ( ! $base || ! $path || 0 !== strpos( $path, $base ) || ! is_file( $path ) ) {
			return null;
		}
		return array( 'path' => $path, 'name' => (string) $files[ $idx ]['name'], 'ext' => (string) $files[ $idx ]['ext'] );
	}

	public static function ajax_list() {
		self::guard();
		if ( class_exists( 'GWP_Rss' ) ) {
			GWP_Rss::maybe_translate_later();
		}
		self::enforce_cap();
		$posts = self::new_items( 150 );
		// Item yang dibuka dari Kotak Masuk/Dashboard selalu ikut dimuat, walau di luar 100 terbaru
		// atau lebih tua dari batas hari (mis. feed RSS yang ramai).
		$inc = isset( $_POST['include'] ) ? (int) $_POST['include'] : 0; // phpcs:ignore
		if ( $inc && self::CPT === get_post_type( $inc ) && 'new' === get_post_meta( $inc, '_gwp_state', true )
			&& ! in_array( $inc, wp_list_pluck( $posts, 'ID' ), true ) ) {
			array_unshift( $posts, get_post( $inc ) );
		}
		wp_send_json_success( array_map( array( __CLASS__, 'summary' ), $posts ) );
	}

	/** Detail lengkap satu item (body, password) untuk diproses. */
	public static function ajax_item() {
		self::guard();
		wp_send_json_success( self::summary( get_post( self::item_id() ), true ) );
	}

	/** Coba unduh link cloud publik, lalu kembalikan detail item terbaru. */
	public static function ajax_fetch() {
		self::guard();
		$id = self::item_id();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		self::fetch_links( $id );
		// Item lama (sebelum deteksi video diperluas): pindai ulang isi email sekali.
		if ( ! get_post_meta( $id, '_gwp_video_scan', true ) ) {
			$post = get_post( $id );
			$have = self::meta_list( $id, '_gwp_videos' );
			$more = $post ? self::find_videos( $post->post_content ) : array();
			update_post_meta( $id, '_gwp_videos', array_slice( array_values( array_unique( array_merge( $have, $more ) ) ), 0, 10 ) );
			update_post_meta( $id, '_gwp_video_scan', 1 );
		}
		// Item RSS menyebut trailer/PV tapi feed membuang embed videonya (mis. Crunchyroll News): cari di YouTube sekali.
		if ( 'rss' === get_post_meta( $id, '_gwp_kind', true ) && ! self::meta_list( $id, '_gwp_videos' ) && ! get_post_meta( $id, '_gwp_vsearch', true ) && class_exists( 'GWP_Url' ) ) {
			$post  = get_post( $id );
			$found = GWP_Url::video_search( wp_strip_all_tags( str_replace( array( '</p>', '</h2>', '</h3>', '<br>', '<br/>', '<br />' ), "\n", (string) $post->post_content ) ), (string) $post->post_title );
			update_post_meta( $id, '_gwp_vsearch', $found['notes'] ? $found['notes'] : array( '-' ) );
			if ( $found['ids'] ) {
				update_post_meta( $id, '_gwp_videos', $found['ids'] );
			}
		}
		$out = self::summary( get_post( $id ), true );
		$vs  = get_post_meta( $id, '_gwp_vsearch', true );
		if ( is_array( $vs ) && $vs !== array( '-' ) ) {
			$out['video_search'] = $vs;
		}
		wp_send_json_success( $out );
	}

	/** Link dari dokumen PDF/DOCX: ikuti dan cari video YouTube. */
	public static function ajax_resolve_links() {
		self::guard();
		$raw   = isset( $_POST['links'] ) ? json_decode( wp_unslash( $_POST['links'] ), true ) : array(); // phpcs:ignore
		$anch  = array();
		foreach ( array_slice( (array) $raw, 0, 20 ) as $l ) {
			$u = esc_url_raw( (string) ( $l['url'] ?? '' ) );
			if ( $u ) {
				$anch[] = array( $u, sanitize_text_field( (string) ( $l['label'] ?? '' ) ) );
			}
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore
		}
		wp_send_json_success( array( 'ids' => $anch ? self::find_videos( '', wp_list_pluck( $anch, 0 ), $anch ) : array() ) );
	}

	public static function ajax_dismiss() {
		self::guard();
		self::mark( self::item_id(), 'dismissed' );
		wp_send_json_success();
	}

	/** Abaikan beberapa rilis sekaligus (centang di Kotak Masuk). */
	public static function ajax_dismiss_bulk() {
		self::guard();
		$ids = isset( $_POST['ids'] ) ? array_slice( array_unique( array_map( 'intval', (array) $_POST['ids'] ) ), 0, 200 ) : array(); // phpcs:ignore
		$done = array();
		foreach ( $ids as $id ) {
			if ( $id && self::CPT === get_post_type( $id ) ) {
				self::mark( $id, 'dismissed' );
				$done[] = $id;
			}
		}
		wp_send_json_success( array( 'ids' => $done, 'count' => self::count_new() ) );
	}

	public static function ajax_file() {
		self::guard();
		$id    = self::item_id();
		$idx   = isset( $_GET['idx'] ) ? (int) $_GET['idx'] : -1; // phpcs:ignore
		$files = self::meta_list( $id, '_gwp_files' );
		if ( ! isset( $files[ $idx ] ) ) {
			wp_send_json_error( array( 'message' => 'File tidak ditemukan.' ), 404 );
		}
		$base = realpath( self::base_dir() );
		$path = realpath( self::base_dir() . '/' . $files[ $idx ]['path'] );
		if ( ! $path || 0 !== strpos( $path, $base ) || ! is_file( $path ) ) {
			wp_send_json_error( array( 'message' => 'File sudah dihapus.' ), 404 );
		}
		$mime = array( 'pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' );
		nocache_headers();
		header( 'Content-Type: ' . ( $mime[ $files[ $idx ]['ext'] ] ?? 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore
		exit;
	}
}
