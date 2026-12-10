<?php
/**
 * Log pemakaian token AI per fitur + perkiraan biaya (Rupiah). Disimpan per hari, 62 hari terakhir.
 *
 * @package GwiGwi_Paraphraser
 */

defined( 'ABSPATH' ) || exit;

class GWP_Usage {

	const OPT = 'gwp_usage';

	/** Fitur yang sedang berjalan (bisa diset eksplisit; selain itu ditebak dari aksi/cron). */
	public static $ctx = '';

	/** Langkah di dalam fitur (mis. parafrase: catatan / tulis / seo_fix). Kosong = ditebak dari aksi. */
	public static $step = '';

	public static function step_labels() {
		return array(
			'tulis'       => 'Tulis artikel (panggilan utama)',
			'tulis_pdf'   => 'Tulis artikel dari PDF hasil scan (halaman dikirim sebagai gambar)',
			'tulis_ulang' => 'Parafrase ulang (artikel yang sama)',
			'catatan'     => 'Catatan dokumen panjang (per bagian)',
			'seo_fix'     => 'Perbaikan SEO (focus keyword)',
		);
	}

	/** Nama langkah: yang diset kode, atau aksi AJAX / hook cron terluar (untuk mengungkap isi "Lainnya"). */
	public static function step() {
		if ( self::$step ) {
			return self::$step;
		}
		$a = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore
		if ( $a ) {
			$t = isset( $_REQUEST['task'] ) ? sanitize_key( wp_unslash( $_REQUEST['task'] ) ) : ''; // phpcs:ignore
			return $a . ( $t ? ':' . $t : '' );
		}
		$hooks = $GLOBALS['wp_current_filter'] ?? array();
		foreach ( $hooks as $h ) {
			if ( 0 === strpos( $h, 'gwp_' ) ) {
				return 'cron:' . $h;
			}
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		return ( defined( 'WP_CLI' ) && WP_CLI ) ? 'wp-cli' : ( $hooks ? (string) reset( $hooks ) : 'tidak diketahui' );
	}

	public static function init() {
		add_action( 'wp_ajax_gwp_usage_reset', array( __CLASS__, 'ajax_reset' ) );
		add_action( 'wp_ajax_gwp_usage_override', array( __CLASS__, 'ajax_override' ) );
		add_action( 'in_admin_header', array( __CLASS__, 'bar' ) );
	}

	/* ---------- Batas biaya harian ---------- */

	/** Perkiraan biaya hari ini (USD), semua fitur. */
	public static function today_usd() {
		$log = get_option( self::OPT, array() );
		$sum = 0;
		foreach ( (array) ( $log[ wp_date( 'Y-m-d' ) ] ?? array() ) as $r ) {
			$sum += (float) ( $r['usd'] ?? 0 );
		}
		return $sum;
	}

	/** Batas harian dalam Rupiah (0 = tanpa batas). */
	public static function limit_idr() {
		return max( 0, (int) GWP_Settings::get( 'daily_limit_idr' ) );
	}

	public static function today_idr() {
		return (int) round( self::today_usd() * (float) GWP_Settings::get( 'usd_idr' ) );
	}

	public static function overridden() {
		return get_option( 'gwp_usage_override' ) === wp_date( 'Y-m-d' );
	}

	/** Tugas otomatis (cron, terjemahan judul, draft YouTube) berhenti duluan saat batas tercapai. */
	private static function is_auto() {
		return wp_doing_cron() || in_array( self::feature(), array( 'terjemahan', 'youtube' ), true );
	}

	/**
	 * Dipanggil sebelum setiap panggilan AI. WP_Error bila batas harian tercapai.
	 * Tugas manual boleh lanjut setelah admin klik "Lanjutkan hari ini"; tugas otomatis tetap berhenti sampai besok.
	 */
	public static function guard() {
		$lim = self::limit_idr();
		if ( ! $lim ) {
			return null;
		}
		$now = self::today_idr();
		if ( $now < $lim ) {
			return null;
		}
		$auto = self::is_auto();
		if ( ! $auto && self::overridden() ) {
			return null;
		}
		$txt = 'Batas biaya AI harian tercapai (' . self::rp( $now ) . ' dari ' . self::rp( $lim ) . ').';
		return new WP_Error( 'gwp_budget', $auto
			? $txt . ' Tugas otomatis dilanjutkan besok.'
			: $txt . ' Klik "Lanjutkan hari ini" di bilah pemakaian AI di bagian atas halaman plugin untuk tetap memakai AI hari ini, atau naikkan batas di Pengaturan.' );
	}

	private static function rp( $idr ) {
		return 'Rp ' . number_format_i18n( (int) $idr );
	}

	/** Halaman plugin (menu Paraphraser), tempat bilah pemakaian ditampilkan. */
	private static function on_plugin_page() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $s || ! class_exists( 'GWP_Admin_Menu' ) ) {
			return false;
		}
		if ( 'post' === $s->base && 'post' === $s->post_type ) {
			return true; // editor "Tulis dari Rilis": tempat parafrase berjalan.
		}
		return in_array( $s->id, array_values( array_filter( (array) GWP_Admin_Menu::$hooks ) ), true );
	}

	/** Jumlah artikel (post) yang terbit hari ini dan yang masih terjadwal hari ini (zona waktu situs). */
	public static function posts_today() {
		$day  = wp_date( 'Y-m-d' );
		$args = array(
			'post_type'        => 'post',
			'numberposts'      => -1,
			'fields'           => 'ids',
			'suppress_filters' => true,
			'date_query'       => array( array( 'after' => $day . ' 00:00:00', 'before' => $day . ' 23:59:59', 'inclusive' => true ) ),
		);
		return array(
			'publish' => count( get_posts( $args + array( 'post_status' => 'publish' ) ) ),
			'future'  => count( get_posts( $args + array( 'post_status' => 'future' ) ) ),
		);
	}

	/**
	 * Rencana Content Planner bertanggal hari ini: total, selesai (terbit/terjadwal/artikel lama sudah diperbarui), draft.
	 * @return array|null null bila tidak ada rencana untuk hari ini.
	 */
	public static function planner_today() {
		if ( ! class_exists( 'GWP_Planner' ) ) {
			return null;
		}
		$p = GWP_Planner::view();
		if ( empty( $p['items'] ) ) {
			return null;
		}
		$day = wp_date( 'Y-m-d' );
		$out = array( 'total' => 0, 'done' => 0, 'draft' => 0 );
		foreach ( $p['items'] as $it ) {
			if ( ( $it['date'] ?? '' ) !== $day ) {
				continue;
			}
			$out['total']++;
			$st = $it['status'] ?? 'plan';
			if ( 'update' === ( $it['type'] ?? '' ) && ! empty( $it['update_pid'] ) ) {
				if ( (int) get_post_modified_time( 'U', true, (int) $it['update_pid'] ) > (int) ( $p['created'] ?? 0 ) ) {
					$out['done']++; // artikel lama sudah diperbarui setelah rencana dibuat
				}
			} elseif ( in_array( $st, array( 'published', 'scheduled' ), true ) ) {
				$out['done']++;
			} elseif ( 'drafted' === $st ) {
				$out['draft']++;
			}
		}
		return $out['total'] ? $out : null;
	}

	/**
	 * Hari terdekat setelah hari ini yang punya rencana: ['state'=>'next','n','label'], ['state'=>'past'] bila semua
	 * rencana sudah lewat, atau null bila belum ada rencana sama sekali.
	 */
	public static function planner_next() {
		$p = GWP_Planner::get();
		if ( empty( $p['items'] ) ) {
			return null;
		}
		$today = wp_date( 'Y-m-d' );
		$by    = array();
		foreach ( $p['items'] as $it ) {
			$d = (string) ( $it['date'] ?? '' );
			if ( $d > $today ) {
				$by[ $d ] = ( $by[ $d ] ?? 0 ) + 1;
			}
		}
		if ( ! $by ) {
			return array( 'state' => 'past' );
		}
		ksort( $by );
		$d   = (string) key( $by );
		$tom = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
		$ts  = strtotime( $d . ' 12:00:00' );
		$hari = array( 'Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu' );
		return array(
			'state' => 'next',
			'n'     => (int) current( $by ),
			'label' => $d === $tom ? 'besok' : 'mulai ' . $hari[ (int) gmdate( 'w', $ts ) ] . ', ' . (int) gmdate( 'j', $ts ) . ' ' . array( 1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des' )[ (int) gmdate( 'n', $ts ) ],
		);
	}

	/** Bilah pemakaian AI hari ini di atas semua halaman plugin. */
	public static function bar() {
		if ( ! current_user_can( 'manage_options' ) || ! self::on_plugin_page() ) {
			return;
		}
		$lim  = self::limit_idr();
		$now  = self::today_idr();
		$set  = GWP_Admin_Menu::settings_url( 'ai' ) . '#gwp-usage';
		$pct  = $lim ? min( 100, (int) floor( 100 * $now / $lim ) ) : 0;
		$over = $lim && $now >= $lim;
		$col  = $over ? '#d63638' : ( $pct >= 80 ? '#dba617' : '#00a32a' );
		$bg   = $over ? '#fcf0f1' : ( $pct >= 80 ? '#fcf9e8' : '#fff' );
		echo '<div id="gwp-usage-bar" style="margin:10px 20px 0 2px;padding:8px 12px;background:' . esc_attr( $bg ) . ';border:1px solid #dcdcde;border-left:4px solid ' . esc_attr( $lim ? $col : '#c3c4c7' ) . ';border-radius:4px;display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px;font-size:13px">';
		echo '<strong>🤖 Pemakaian AI hari ini</strong>';
		if ( $lim ) {
			echo '<span style="flex:1 1 220px;max-width:420px;height:10px;background:#f0f0f1;border-radius:5px;overflow:hidden" role="progressbar" aria-valuenow="' . (int) $pct . '" aria-valuemin="0" aria-valuemax="100"><span style="display:block;height:100%;width:' . (int) max( $pct, $now ? 2 : 0 ) . '%;background:' . esc_attr( $col ) . ';border-radius:5px"></span></span>';
			echo '<span><b>' . esc_html( self::rp( $now ) ) . '</b> dari ' . esc_html( self::rp( $lim ) ) . ' (' . (int) ( $lim ? floor( 100 * $now / $lim ) : 0 ) . '%)</span>';
			if ( $over ) {
				if ( self::overridden() ) {
					echo '<span style="color:#996800">Batas terlewati: AI manual tetap diizinkan hari ini, tugas otomatis berhenti sampai besok.</span>';
				} else {
					echo '<span style="color:#b32d2e">Batas tercapai: AI berhenti sampai besok.</span> <button type="button" class="button button-small" id="gwp-usage-override">Lanjutkan hari ini</button>';
				}
			} elseif ( $pct >= 80 ) {
				echo '<span style="color:#996800">Hampir mencapai batas harian.</span>';
			}
		} else {
			echo '<span><b>' . esc_html( self::rp( $now ) ) . '</b> · tanpa batas harian</span>';
		}
		// Artikel terbit hari ini (+ yang masih terjadwal hari ini) dan biaya AI rata-rata per artikel.
		$pt   = self::posts_today();
		$list = admin_url( 'edit.php?post_type=post&m=' . wp_date( 'Ymd' ) );
		echo '<span style="border-left:1px solid #dcdcde;padding-left:14px">📰 <a href="' . esc_url( $list ) . '"><b>' . (int) $pt['publish'] . '</b> artikel terbit hari ini</a>';
		if ( $pt['future'] ) {
			echo ' · <a href="' . esc_url( admin_url( 'edit.php?post_status=future&post_type=post' ) ) . '">' . (int) $pt['future'] . ' terjadwal</a>';
		}
		$n = $pt['publish'] + $pt['future'];
		if ( $n && $now ) {
			echo ' <span style="color:#646970">· ±' . esc_html( self::rp( round( $now / $n ) ) ) . '/artikel</span>';
		}
		echo '</span>';
		// Content Planner: rencana hari ini yang sudah dikerjakan, atau status bila hari ini kosong.
		if ( class_exists( 'GWP_Planner' ) ) {
			$pl    = self::planner_today();
			$plurl = admin_url( 'admin.php?page=gwp-planner' );
			echo '<span style="border-left:1px solid #dcdcde;padding-left:14px">🗓️ ';
			if ( $pl ) {
				echo '<a href="' . esc_url( $plurl ) . '">Planner hari ini: <b>' . (int) $pl['done'] . '/' . (int) $pl['total'] . '</b> selesai</a>';
				if ( $pl['draft'] ) {
					echo ' <span style="color:#646970">· ' . (int) $pl['draft'] . ' draft</span>';
				}
				if ( $pl['done'] >= $pl['total'] ) {
					echo ' ✓';
				}
			} else {
				$next = self::planner_next();
				if ( ! $next ) {
					echo '<a href="' . esc_url( $plurl ) . '">Planner belum dibuat</a>';
				} elseif ( 'past' === $next['state'] ) {
					echo '<a href="' . esc_url( $plurl ) . '">Rencana sudah lewat · buat rencana baru</a>';
				} else {
					echo '<a href="' . esc_url( $plurl ) . '">Planner: tidak ada rencana hari ini</a> <span style="color:#646970">· ' . (int) $next['n'] . ' rencana ' . esc_html( $next['label'] ) . '</span>';
				}
			}
			echo '</span>';
		}
		echo '<a href="' . esc_url( $set ) . '" style="margin-left:auto">' . ( $lim ? 'Rincian &amp; batas' : 'Atur batas harian' ) . '</a>';
		echo '</div>';
		if ( $over && ! self::overridden() ) {
			$nonce = wp_create_nonce( 'gwp_nonce' );
			echo '<script>document.addEventListener("click",function(e){if(!e.target||e.target.id!=="gwp-usage-override")return;e.target.disabled=true;var f=new FormData();f.append("action","gwp_usage_override");f.append("nonce",' . wp_json_encode( $nonce ) . ');fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin"}).then(function(){location.reload();});});</script>';
		}
	}

	public static function ajax_override() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		update_option( 'gwp_usage_override', wp_date( 'Y-m-d' ), false );
		wp_send_json_success();
	}

	public static function labels() {
		return array(
			'parafrase'       => 'Parafrase (editor)',
			'baca_halaman'    => 'Baca halaman sumber (AI)',
			'kotak_masuk'     => 'Kotak Masuk (cek rilis)',
			'terjemahan'      => 'Terjemahan judul RSS',
			'youtube'         => 'Draft dari YouTube',
			'ide_artikel'     => 'Ide Artikel',
			'content_planner' => 'Content Planner',
			'peluang_seo'     => 'Peluang SEO',
			'laporan_seo'     => 'Laporan SEO',
			'gambar'          => 'Pencarian gambar',
			'lainnya'         => 'Lainnya',
		);
	}

	public static function feature() {
		if ( self::$ctx ) {
			return self::$ctx;
		}
		foreach ( array( 'gwp_yt_step1', 'gwp_yt_step2', 'gwp_yt_check', 'gwp_yt_refill', 'gwp_yt_manual_check' ) as $h ) {
			if ( doing_action( $h ) ) {
				return 'youtube';
			}
		}
		if ( doing_action( 'gwp_rss_translate' ) ) {
			return 'terjemahan';
		}
		$a = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore
		if ( 'gwp_start' === $a ) {
			$t = isset( $_REQUEST['task'] ) ? sanitize_key( wp_unslash( $_REQUEST['task'] ) ) : ''; // phpcs:ignore
			return 'fetch_url' === $t ? 'baca_halaman' : 'parafrase';
		}
		$map = array(
			'gwp_fetch_url'          => 'baca_halaman',
			'gwp_resolve_links'      => 'baca_halaman',
			'gwp_rss_translate_now'  => 'terjemahan',
			'gwp_inbox_'             => 'kotak_masuk',
			'gwp_wr_'                => 'ide_artikel',
			'gwp_plan_'              => 'content_planner',
			'gwp_gsc_'               => 'peluang_seo',
			'gwp_rep_'               => 'laporan_seo',
			'gwp_yt_'                => 'youtube',
			'gwp_image_'             => 'gambar',
		);
		foreach ( $map as $pre => $f ) {
			if ( 0 === strpos( $a, $pre ) ) {
				return $f;
			}
		}
		return 'lainnya';
	}

	/** Harga per 1 juta token (USD) dan per 1.000 pencarian web, dari pengaturan. */
	public static function prices( $provider ) {
		if ( 'router' === $provider ) {
			return array(
				'in'     => (float) GWP_Settings::get( 'price_router_in' ),
				'out'    => (float) GWP_Settings::get( 'price_router_out' ),
				'search' => 0,
			);
		}
		if ( 'claude' === $provider ) {
			return array(
				'in'     => (float) GWP_Settings::get( 'price_claude_in' ),
				'out'    => (float) GWP_Settings::get( 'price_claude_out' ),
				'search' => (float) GWP_Settings::get( 'price_claude_search' ),
			);
		}
		return array(
			'in'     => (float) GWP_Settings::get( 'price_gemini_in' ),
			'out'    => (float) GWP_Settings::get( 'price_gemini_out' ),
			'search' => (float) GWP_Settings::get( 'price_gemini_search' ),
		);
	}

	/**
	 * Catat satu jawaban AI yang berhasil.
	 * @param string $provider gemini|claude
	 * @param array  $data     Body jawaban API.
	 */
	public static function record( $provider, $model, $data ) {
		if ( ! is_array( $data ) ) {
			return;
		}
		$in = $out = $search = 0;
		if ( 'router' === $provider ) {
			$u   = (array) ( $data['usage'] ?? array() );
			$in  = (int) ( $u['prompt_tokens'] ?? 0 );
			$out = (int) ( $u['completion_tokens'] ?? 0 );
		} elseif ( 'claude' === $provider ) {
			$u      = (array) ( $data['usage'] ?? array() );
			$in     = (int) ( $u['input_tokens'] ?? 0 ) + (int) ( $u['cache_creation_input_tokens'] ?? 0 ) + (int) ( $u['cache_read_input_tokens'] ?? 0 );
			$out    = (int) ( $u['output_tokens'] ?? 0 );
			$search = (int) ( $u['server_tool_use']['web_search_requests'] ?? 0 );
		} else {
			$u   = (array) ( $data['usageMetadata'] ?? array() );
			$in  = (int) ( $u['promptTokenCount'] ?? 0 ) + (int) ( $u['toolUsePromptTokenCount'] ?? 0 );
			$out = (int) ( $u['candidatesTokenCount'] ?? 0 ) + (int) ( $u['thoughtsTokenCount'] ?? 0 ); // token "berpikir" ditagih sebagai output
			$gm  = $data['candidates'][0]['groundingMetadata'] ?? array();
			if ( ! empty( $gm['webSearchQueries'] ) || ! empty( $gm['groundingChunks'] ) ) {
				$search = 1; // ditagih per permintaan yang memakai pencarian Google
			}
		}
		$p   = self::prices( $provider );
		$hm  = trim( (string) GWP_Settings::get( 'claude' === $provider ? 'claude_helper_model' : 'gemini_helper_model' ) );
		if ( $hm && $hm === $model && $hm !== GWP_Settings::get( 'claude' === $provider ? 'claude_model' : 'model' ) ) {
			$pre = 'claude' === $provider ? 'price_claude_helper_' : 'price_gemini_helper_';
			$p['in']  = (float) GWP_Settings::get( $pre . 'in' );
			$p['out'] = (float) GWP_Settings::get( $pre . 'out' );
		}
		$usd = $in / 1e6 * $p['in'] + $out / 1e6 * $p['out'] + $search / 1000 * $p['search'];

		$f   = self::feature();
		$day = wp_date( 'Y-m-d' );
		$log = get_option( self::OPT, array() );
		$log = is_array( $log ) ? $log : array();
		$row = $log[ $day ][ $f ] ?? array( 'n' => 0, 'in' => 0, 'out' => 0, 's' => 0, 'usd' => 0 );
		$row['n']++;
		$row['in']  += $in;
		$row['out'] += $out;
		$row['s']   += $search;
		$row['usd'] += $usd;
		// Rincian per langkah (dan model yang dipakai).
		$st = substr( self::step(), 0, 80 );
		$sr = $row['steps'][ $st ] ?? array( 'n' => 0, 'in' => 0, 'out' => 0, 's' => 0, 'usd' => 0, 'm' => '' );
		$sr['n']++;
		$sr['in']  += $in;
		$sr['out'] += $out;
		$sr['s']   += $search;
		$sr['usd'] += $usd;
		$sr['m']    = (string) $model;
		$row['steps'][ $st ] = $sr;
		$log[ $day ][ $f ] = $row;
		if ( count( $log ) > 62 ) {
			ksort( $log );
			$log = array_slice( $log, -62, null, true );
		}
		update_option( self::OPT, $log, false );
	}

	/** Ringkasan per fitur untuk $days hari terakhir (termasuk hari ini). */
	public static function summary( $days ) {
		$log  = get_option( self::OPT, array() );
		$from = wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$out  = array();
		foreach ( (array) $log as $day => $feats ) {
			if ( $day < $from ) {
				continue;
			}
			foreach ( (array) $feats as $f => $r ) {
				foreach ( array( 'n', 'in', 'out', 's', 'usd' ) as $k ) {
					$out[ $f ][ $k ] = ( $out[ $f ][ $k ] ?? 0 ) + ( $r[ $k ] ?? 0 );
				}
				foreach ( (array) ( $r['steps'] ?? array() ) as $st => $sr ) {
					foreach ( array( 'n', 'in', 'out', 's', 'usd' ) as $k ) {
						$out[ $f ]['steps'][ $st ][ $k ] = ( $out[ $f ]['steps'][ $st ][ $k ] ?? 0 ) + ( $sr[ $k ] ?? 0 );
					}
					$out[ $f ]['steps'][ $st ]['m'] = $sr['m'] ?? '';
				}
			}
		}
		uasort( $out, function ( $a, $b ) {
			return $b['usd'] <=> $a['usd'];
		} );
		foreach ( $out as &$r ) {
			if ( ! empty( $r['steps'] ) ) {
				uasort( $r['steps'], function ( $a, $b ) {
					return $b['usd'] <=> $a['usd'];
				} );
			}
		}
		unset( $r );
		return $out;
	}

	public static function idr( $usd ) {
		return 'Rp ' . number_format_i18n( round( $usd * (float) GWP_Settings::get( 'usd_idr' ) ) );
	}

	private static function tok( $n ) {
		return $n >= 1e6 ? number_format_i18n( $n / 1e6, 2 ) . ' jt' : ( $n >= 1000 ? number_format_i18n( $n / 1000, 1 ) . ' rb' : number_format_i18n( $n ) );
	}

	/** Tabel pemakaian di halaman pengaturan. */
	public static function render() {
		$labels  = self::labels();
		$slabels = self::step_labels();
		echo '<p class="description">Rincian per langkah (↳) tercatat sejak versi 1.53.0. Pemakaian sebelum itu hanya punya total per fitur.</p>';
		foreach ( array( 1 => 'Hari ini', 7 => '7 hari terakhir', 30 => '30 hari terakhir' ) as $days => $title ) {
			$sum = self::summary( $days );
			echo '<h4 style="margin:14px 0 6px">' . esc_html( $title ) . '</h4>';
			if ( ! $sum ) {
				echo '<p class="description">Belum ada pemakaian tercatat.</p>';
				continue;
			}
			$tot = array( 'n' => 0, 'in' => 0, 'out' => 0, 's' => 0, 'usd' => 0 );
			echo '<table class="widefat striped" style="max-width:820px"><thead><tr><th>Fitur</th><th style="text-align:right">Panggilan</th><th style="text-align:right">Token input</th><th style="text-align:right">Token output</th><th style="text-align:right">Pencarian web</th><th style="text-align:right">Perkiraan biaya</th></tr></thead><tbody>';
			foreach ( $sum as $f => $r ) {
				foreach ( $tot as $k => $v ) {
					$tot[ $k ] += $r[ $k ];
				}
				echo '<tr><td><strong>' . esc_html( $labels[ $f ] ?? $f ) . '</strong></td><td style="text-align:right">' . esc_html( number_format_i18n( $r['n'] ) ) . '</td><td style="text-align:right">' . esc_html( self::tok( $r['in'] ) ) . '</td><td style="text-align:right">' . esc_html( self::tok( $r['out'] ) ) . '</td><td style="text-align:right">' . esc_html( number_format_i18n( $r['s'] ) ) . '</td><td style="text-align:right">' . esc_html( self::idr( $r['usd'] ) ) . '</td></tr>';
				$steps = (array) ( $r['steps'] ?? array() );
				if ( count( $steps ) > 1 || ( 1 === count( $steps ) && 'lainnya' === $f ) ) {
					foreach ( $steps as $st => $sr ) {
						$avg = $sr['n'] ? ' · rata-rata ' . self::tok( $sr['in'] / $sr['n'] ) . ' in / ' . self::tok( $sr['out'] / $sr['n'] ) . ' out' : '';
						echo '<tr class="gwp-usage-step" style="color:#50575e"><td style="padding-left:24px">↳ ' . esc_html( $slabels[ $st ] ?? $st ) . '<br><small style="color:#8c8f94">' . esc_html( trim( ( $sr['m'] ?? '' ) . $avg, ' ·' ) ) . '</small></td><td style="text-align:right">' . esc_html( number_format_i18n( $sr['n'] ) ) . '</td><td style="text-align:right">' . esc_html( self::tok( $sr['in'] ) ) . '</td><td style="text-align:right">' . esc_html( self::tok( $sr['out'] ) ) . '</td><td style="text-align:right">' . esc_html( number_format_i18n( $sr['s'] ) ) . '</td><td style="text-align:right">' . esc_html( self::idr( $sr['usd'] ) ) . ( $r['usd'] > 0 ? ' <small>(' . esc_html( round( 100 * $sr['usd'] / $r['usd'] ) ) . '%)</small>' : '' ) . '</td></tr>';
					}
				}
			}
			echo '</tbody><tfoot><tr><th>Total</th><th style="text-align:right">' . esc_html( number_format_i18n( $tot['n'] ) ) . '</th><th style="text-align:right">' . esc_html( self::tok( $tot['in'] ) ) . '</th><th style="text-align:right">' . esc_html( self::tok( $tot['out'] ) ) . '</th><th style="text-align:right">' . esc_html( number_format_i18n( $tot['s'] ) ) . '</th><th style="text-align:right">' . esc_html( self::idr( $tot['usd'] ) ) . '</th></tr></tfoot></table>';
		}
	}

	public static function ajax_reset() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		delete_option( self::OPT );
		wp_send_json_success();
	}
}
