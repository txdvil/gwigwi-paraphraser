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
		if ( 'claude' === $provider ) {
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
