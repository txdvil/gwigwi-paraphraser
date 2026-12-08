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
			}
		}
		uasort( $out, function ( $a, $b ) {
			return $b['usd'] <=> $a['usd'];
		} );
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
		$labels = self::labels();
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
				echo '<tr><td>' . esc_html( $labels[ $f ] ?? $f ) . '</td><td style="text-align:right">' . esc_html( number_format_i18n( $r['n'] ) ) . '</td><td style="text-align:right">' . esc_html( self::tok( $r['in'] ) ) . '</td><td style="text-align:right">' . esc_html( self::tok( $r['out'] ) ) . '</td><td style="text-align:right">' . esc_html( number_format_i18n( $r['s'] ) ) . '</td><td style="text-align:right">' . esc_html( self::idr( $r['usd'] ) ) . '</td></tr>';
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
