<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Laporan SEO: hasil kerja plugin per minggu / per bulan.
 *   - Ringkasan situs (Search Console) vs periode sebelumnya
 *   - Peluang SEO: judul/meta/isi yang diubah → klik, CTR, posisi sebelum vs sesudah
 *   - Content Planner: rencana di periode itu → terbit / terjadwal / draft / belum
 *   - Ide Artikel: artikel original per format & sumber ide
 *   - Terbaik & perlu perhatian, ringkasan AI (opsional)
 * Email ringkasan bulanan otomatis (WP-Cron harian, kirim sekali per bulan).
 */
class GWP_Report {

	const CAP      = 'manage_options';
	const OPT      = 'gwp_reports';
	const OPT_SET  = 'gwp_report_settings';
	const OPT_SENT = 'gwp_report_sent';
	const CRON     = 'gwp_report_cron';
	const KEEP     = 16;
	const WINDOW   = 28;  // hari sebelum/sesudah perubahan.
	const LOOKBACK = 90;  // perubahan SEO yang ditampilkan: 90 hari sebelum akhir periode.
	const MAX_CHG  = 40;  // maksimal artikel yang diukur sebelum/sesudah per laporan.

	public static function init() {
		foreach ( array( 'build', 'poll', 'ai', 'save_settings', 'send_test' ) as $a ) {
			add_action( 'wp_ajax_gwp_rep_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'post_updated', array( __CLASS__, 'track_update' ), 10, 3 );
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'init', function () {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				$t = strtotime( 'tomorrow 08:15', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ); // phpcs:ignore
				wp_schedule_event( $t, 'daily', self::CRON );
			}
		} );
	}

	/* ---------- Pengaturan ---------- */

	public static function settings() {
		$s = get_option( self::OPT_SET, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), array(
			'email_on' => 1,
			'to'       => get_option( 'admin_email' ),
			'ai'       => 1,
		) );
	}

	public static function recipients() {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) self::settings()['to'] ) as $e ) {
			$e = sanitize_email( $e );
			if ( $e && is_email( $e ) ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	/* ---------- Pelacakan perubahan ---------- */

	/**
	 * Isi artikel terbit diubah setelah saran AI Peluang SEO (≤30 hari) atau artikel ini termasuk
	 * rencana "Perbarui artikel lama" di Content Planner → catat tanggal perubahan untuk laporan.
	 */
	public static function track_update( $id, $after, $before ) {
		if ( 'post' !== $after->post_type || 'publish' !== $before->post_status || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( $after->post_content === $before->post_content ) {
			return;
		}
		$sg = get_post_meta( $id, '_gwp_gsc_suggest', true );
		$ts = is_array( $sg ) ? (int) ( $sg['ts'] ?? 0 ) : 0;
		if ( $ts && time() - $ts < 30 * DAY_IN_SECONDS ) {
			$ap = get_post_meta( $id, '_gwp_gsc_applied_content', true );
			if ( ! is_array( $ap ) || (int) ( $ap['time'] ?? 0 ) < $ts ) {
				update_post_meta( $id, '_gwp_gsc_applied_content', array( 'value' => 'Isi diperbarui setelah saran AI', 'time' => time() ) );
			}
		}
		if ( class_exists( 'GWP_Planner' ) ) {
			$p = GWP_Planner::get();
			foreach ( (array) ( $p['items'] ?? array() ) as $it ) {
				if ( 'update' === ( $it['type'] ?? '' ) && (int) ( $it['update_pid'] ?? 0 ) === (int) $id ) {
					$pu = get_post_meta( $id, '_gwp_plan_update', true );
					if ( ! is_array( $pu ) || (int) ( $pu['time'] ?? 0 ) < (int) ( $p['created'] ?? 0 ) ) {
						update_post_meta( $id, '_gwp_plan_update', array( 'value' => 'Diperbarui dari Content Planner', 'time' => time() ) );
					}
					break;
				}
			}
		}
	}

	/* ---------- Periode ---------- */

	private static function tz() {
		return new DateTimeZone( 'America/Los_Angeles' ); // tanggal Search Console memakai waktu Pasifik.
	}

	private static function bulan( $n ) {
		$b = array( 1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember' );
		return $b[ (int) $n ];
	}

	private static function bln( $n ) {
		return mb_substr( self::bulan( $n ), 0, 3 );
	}

	/** Tanggal pendek Indonesia: 23 Nov 2026. */
	public static function dshort( $ymd, $year = true ) {
		$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		return $d ? ( (int) $d->format( 'j' ) . ' ' . self::bln( $d->format( 'n' ) ) . ( $year ? ' ' . $d->format( 'Y' ) : '' ) ) : $ymd;
	}

	/** Hari terakhir dengan data lengkap (±3 hari lalu, waktu Pasifik). */
	private static function avail() {
		return new DateTimeImmutable( '-3 days', self::tz() );
	}

	private static function period_for( $type, DateTimeImmutable $end ) {
		if ( 'w' === $type ) {
			$st = $end->modify( '-6 days' );
			$pe = $st->modify( '-1 day' );
			$ps = $pe->modify( '-6 days' );
			$lb = ( $st->format( 'n' ) === $end->format( 'n' ) ? (int) $st->format( 'j' ) : self::dshort( $st->format( 'Y-m-d' ), false ) ) . '–' . self::dshort( $end->format( 'Y-m-d' ) );
			$key = 'w-' . $st->format( 'Y-m-d' );
		} else {
			$st  = $end->modify( 'first day of this month' );
			$pe  = $st->modify( '-1 day' );
			$ps  = $pe->modify( 'first day of this month' );
			$lb  = self::bulan( $st->format( 'n' ) ) . ' ' . $st->format( 'Y' );
			$key = 'm-' . $st->format( 'Y-m' );
		}
		return array(
			'key'        => $key,
			'type'       => $type,
			'label'      => $lb,
			'start'      => $st->format( 'Y-m-d' ),
			'end'        => $end->format( 'Y-m-d' ),
			'prev_start' => $ps->format( 'Y-m-d' ),
			'prev_end'   => $pe->format( 'Y-m-d' ),
		);
	}

	/** Daftar periode lengkap terbaru: minggu Senin–Minggu atau bulan kalender. */
	public static function periods( $type, $n = 8 ) {
		$a   = self::avail();
		$out = array();
		if ( 'w' === $type ) {
			$end = '0' === $a->format( 'w' ) ? $a : $a->modify( 'last sunday' );
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = self::period_for( 'w', $end->modify( '-' . ( 7 * $i ) . ' days' ) );
			}
		} else {
			$end = $a->format( 't' ) === $a->format( 'j' ) ? $a : $a->modify( 'last day of previous month' );
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = self::period_for( 'm', $end );
				$end   = $end->modify( 'last day of previous month' );
			}
		}
		return $out;
	}

	public static function period( $key ) {
		if ( preg_match( '/^w-(\d{4}-\d{2}-\d{2})$/', $key, $m ) ) {
			$st = DateTimeImmutable::createFromFormat( '!Y-m-d', $m[1], self::tz() );
			return $st ? self::period_for( 'w', $st->modify( '+6 days' ) ) : null;
		}
		if ( preg_match( '/^m-(\d{4}-\d{2})$/', $key, $m ) ) {
			$st = DateTimeImmutable::createFromFormat( '!Y-m-d', $m[1] . '-01', self::tz() );
			return $st ? self::period_for( 'm', $st->modify( 'last day of this month' ) ) : null;
		}
		return null;
	}

	/* ---------- Penyimpanan ---------- */

	public static function all() {
		$a = get_option( self::OPT, array() );
		return is_array( $a ) ? $a : array();
	}

	public static function get( $key ) {
		$a = self::all();
		return $a[ $key ] ?? null;
	}

	private static function put( $key, $r ) {
		$a         = self::all();
		$a[ $key ] = $r;
		uasort( $a, function ( $x, $y ) {
			return ( $y['built'] ?? 0 ) <=> ( $x['built'] ?? 0 );
		} );
		update_option( self::OPT, array_slice( $a, 0, self::KEEP, true ), false );
	}

	/* ---------- Bantuan URL & angka ---------- */

	/** Kunci URL untuk mencocokkan halaman Search Console dengan artikel (path tanpa /amp, huruf kecil). */
	private static function pkey( $url ) {
		$q = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( $q && preg_match( '/(?:^|&)p=(\d+)/', $q, $m ) ) {
			return 'p:' . $m[1];
		}
		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$path = preg_replace( '#/amp/?$#i', '/', $path );
		return mb_strtolower( trailingslashit( '/' . ltrim( $path, '/' ) ) );
	}

	private static function blank() {
		return array( 'clk' => 0, 'imp' => 0, 'pw' => 0.0 );
	}

	private static function add( &$m, $r ) {
		$imp      = (int) ( $r['impressions'] ?? 0 );
		$m['clk'] += (int) ( $r['clicks'] ?? 0 );
		$m['imp'] += $imp;
		$m['pw']  += (float) ( $r['position'] ?? 0 ) * $imp;
	}

	/** Metrik akhir: klik, impresi, CTR (%), posisi rata-rata. */
	private static function fin( $m, $days = 0 ) {
		$o = array(
			'clk' => (int) $m['clk'],
			'imp' => (int) $m['imp'],
			'ctr' => $m['imp'] ? round( 100 * $m['clk'] / $m['imp'], 2 ) : 0,
			'pos' => $m['imp'] ? round( $m['pw'] / $m['imp'], 1 ) : 0,
		);
		if ( $days ) {
			$o['days'] = $days;
			$o['cpd']  = round( $m['clk'] / $days, 2 );
			$o['ipd']  = round( $m['imp'] / $days, 1 );
		}
		return $o;
	}

	private static function pct( $now, $before ) {
		if ( ! $before ) {
			return $now ? null : 0;
		}
		return round( 100 * ( $now - $before ) / $before, 1 );
	}

	private static function days_between( $a, $b ) {
		return (int) round( ( strtotime( $b . ' 12:00' ) - strtotime( $a . ' 12:00' ) ) / DAY_IN_SECONDS ) + 1;
	}

	/* ---------- Membangun laporan ---------- */

	public static function build( $key ) {
		$per = self::period( $key );
		if ( ! $per ) {
			return new WP_Error( 'gwp_rep', 'Periode tidak dikenal.' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore
		}
		$site = GWP_Gsc::connected() ? GWP_Gsc::site() : '';
		$r    = array(
			'key'    => $key,
			'period' => $per,
			'built'  => time(),
			'gsc'    => (bool) $site,
			'warn'   => array(),
		);

		// --- Artikel buatan Ide Artikel / Content Planner ---
		$ideas_posts = get_posts( array(
			'post_type'        => 'post',
			'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
			'numberposts'      => -1,
			'meta_key'         => '_gwp_idea_id', // phpcs:ignore
			'suppress_filters' => true,
		) );
		$plan_items = GWP_Planner::archived();
		$cur        = GWP_Planner::get();
		foreach ( (array) ( $cur['items'] ?? array() ) as $k => $it ) {
			$plan_items[ $k ] = array_merge( $it, array( 'created' => (int) ( $cur['created'] ?? 0 ) ) );
		}
		$plan_ideas = array();
		foreach ( $plan_items as $it ) {
			if ( ! empty( $it['idea_id'] ) ) {
				$plan_ideas[ $it['idea_id'] ] = $it;
			}
		}
		$fmts    = GWP_Writer::formats();
		$by_idea = array();
		$plug    = array(); // pid => info (hanya yang terbit).
		foreach ( $ideas_posts as $p ) {
			$iid             = (string) get_post_meta( $p->ID, '_gwp_idea_id', true );
			$by_idea[ $iid ] = $p;
			if ( 'publish' !== $p->post_status ) {
				continue;
			}
			$fmt  = (string) get_post_meta( $p->ID, '_gwp_idea_format', true );
			$plug[ $p->ID ] = array(
				'pid'     => $p->ID,
				'title'   => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
				'url'     => get_permalink( $p ),
				'date'    => get_post_time( 'Y-m-d', false, $p ),
				'format'  => $fmt,
				'fmt_lbl' => $fmts[ $fmt ] ?? ( $fmt ? $fmt : 'Lainnya' ),
				'source'  => (string) get_post_meta( $p->ID, '_gwp_idea_source', true ),
				'kw'      => (string) get_post_meta( $p->ID, '_gwp_idea_kw', true ),
				'planner' => '' !== (string) get_post_meta( $p->ID, '_gwp_plan_date', true ) || isset( $plan_ideas[ $iid ] ),
			);
		}

		// --- Perubahan Peluang SEO (judul, meta, isi) & update dari Content Planner ---
		$labels  = array(
			'_gwp_gsc_applied_seo_title' => 'Judul SEO',
			'_gwp_gsc_applied_meta'      => 'Meta description',
			'_gwp_gsc_applied_content'   => 'Isi artikel (saran AI)',
			'_gwp_plan_update'           => 'Update dari Content Planner',
			'_gwp_gsc_done'              => 'Ditandai selesai di Peluang SEO',
		);
		$end_ts  = strtotime( $per['end'] . ' 23:59:59 America/Los_Angeles' );
		$from_ts = $end_ts - self::LOOKBACK * DAY_IN_SECONDS;
		global $wpdb;
		$rows    = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('" . implode( "','", array_map( 'esc_sql', array_keys( $labels ) ) ) . "')" ); // phpcs:ignore
		$changes = array();
		foreach ( (array) $rows as $row ) {
			$v = maybe_unserialize( $row->meta_value );
			$t = is_array( $v ) ? (int) ( $v['time'] ?? 0 ) : 0;
			if ( ! $t || $t < $from_ts || $t > $end_ts || 'publish' !== get_post_status( (int) $row->post_id ) ) {
				continue;
			}
			$pid = (int) $row->post_id;
			if ( ! isset( $changes[ $pid ] ) ) {
				$changes[ $pid ] = array( 'pid' => $pid, 'events' => array(), 'first' => $t, 'last' => $t );
			}
			$changes[ $pid ]['events'][] = array(
				'what'  => $labels[ $row->meta_key ],
				'value' => is_array( $v ) ? mb_strimwidth( (string) ( $v['value'] ?? '' ), 0, 180, '…' ) : '',
				'date'  => wp_date( 'Y-m-d', $t, self::tz() ),
			);
			$changes[ $pid ]['first'] = min( $changes[ $pid ]['first'], $t );
			$changes[ $pid ]['last']  = max( $changes[ $pid ]['last'], $t );
		}
		uasort( $changes, function ( $a, $b ) {
			return $b['last'] <=> $a['last'];
		} );
		if ( count( $changes ) > self::MAX_CHG ) {
			$r['warn'][] = 'Hanya ' . self::MAX_CHG . ' perubahan SEO terbaru yang diukur.';
			$changes     = array_slice( $changes, 0, self::MAX_CHG, true );
		}

		// --- Data Search Console ---
		$site_m = array( 'cur' => self::fin( self::blank() ), 'prev' => self::fin( self::blank() ) );
		$daily  = array();
		$pcur   = array(); // pkey => metrik
		$pprev  = array();
		$plife  = array();
		$urls   = array(); // pkey => URL asli di Search Console
		$topq   = array(); // pkey => [q, clk, imp]
		if ( $site ) {
			$d = GWP_Gsc::query( $site, $per['prev_start'], $per['end'], array( 'date' ), 1000 );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			$a = self::blank();
			$b = self::blank();
			foreach ( $d as $row ) {
				$day = (string) $row['keys'][0];
				if ( $day >= $per['start'] ) {
					self::add( $a, $row );
					$daily[ $day ] = (int) $row['clicks'];
				} else {
					self::add( $b, $row );
				}
			}
			ksort( $daily );
			$site_m = array( 'cur' => self::fin( $a ), 'prev' => self::fin( $b ) );

			$collect = function ( $start, $end, &$into ) use ( $site, &$urls ) {
				$rows = GWP_Gsc::query( $site, $start, $end, array( 'page' ), 25000 );
				if ( is_wp_error( $rows ) ) {
					return $rows;
				}
				foreach ( $rows as $row ) {
					$k = self::pkey( $row['keys'][0] );
					if ( ! isset( $into[ $k ] ) ) {
						$into[ $k ] = self::blank();
					}
					self::add( $into[ $k ], $row );
					if ( ! isset( $urls[ $k ] ) ) {
						$urls[ $k ] = (string) $row['keys'][0];
					}
				}
				return true;
			};
			$ok = $collect( $per['start'], $per['end'], $pcur );
			if ( ! is_wp_error( $ok ) ) {
				$ok = $collect( $per['prev_start'], $per['prev_end'], $pprev );
			}
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			// Total sejak terbit (maks. 16 bulan, batas Search Console).
			if ( $plug ) {
				$min = min( wp_list_pluck( $plug, 'date' ) );
				$lim = ( new DateTimeImmutable( $per['end'], self::tz() ) )->modify( '-480 days' )->format( 'Y-m-d' );
				if ( $min < $per['end'] ) {
					$ok = $collect( max( $min, $lim ), $per['end'], $plife );
					if ( is_wp_error( $ok ) ) {
						$r['warn'][] = 'Total klik sejak terbit tidak bisa diambil: ' . $ok->get_error_message();
					}
				}
				// Kata kunci teratas per artikel di periode ini.
				$qp = GWP_Gsc::query( $site, $per['start'], $per['end'], array( 'query', 'page' ), 25000 );
				if ( ! is_wp_error( $qp ) ) {
					$want = array();
					foreach ( $plug as $pp ) {
						$want[ self::pkey( $pp['url'] ) ] = 1;
					}
					foreach ( $qp as $row ) {
						$k = self::pkey( $row['keys'][1] );
						if ( isset( $want[ $k ] ) && ( ! isset( $topq[ $k ] ) || (int) $row['clicks'] > $topq[ $k ]['clk'] || ( (int) $row['clicks'] === $topq[ $k ]['clk'] && (int) $row['impressions'] > $topq[ $k ]['imp'] ) ) ) {
							$topq[ $k ] = array( 'q' => (string) $row['keys'][0], 'clk' => (int) $row['clicks'], 'imp' => (int) $row['impressions'] );
						}
					}
				}
			}
		} else {
			$r['warn'][] = 'Search Console belum terhubung, jadi data klik/impresi tidak tersedia.';
		}
		$r['site']  = $site_m + array(
			'delta' => array(
				'clk' => self::pct( $site_m['cur']['clk'], $site_m['prev']['clk'] ),
				'imp' => self::pct( $site_m['cur']['imp'], $site_m['prev']['imp'] ),
			),
		);
		$r['daily'] = $daily;

		$r['published'] = count( get_posts( array(
			'post_type'        => 'post',
			'post_status'      => 'publish',
			'numberposts'      => -1,
			'fields'           => 'ids',
			'suppress_filters' => true,
			'date_query'       => array( array( 'after' => $per['start'] . ' 00:00:00', 'before' => $per['end'] . ' 23:59:59', 'inclusive' => true ) ),
		) ) );

		// --- Metrik artikel buatan plugin ---
		$m = function ( $pool, $k ) {
			return self::fin( $pool[ $k ] ?? self::blank() );
		};
		$plug_clk = 0;
		foreach ( $plug as $pid => &$pp ) {
			$k           = self::pkey( $pp['url'] );
			$pp['cur']   = $m( $pcur, $k );
			$pp['prev']  = $m( $pprev, $k );
			$pp['life']  = $m( $plife, $k );
			$pp['topq']  = $topq[ $k ]['q'] ?? '';
			$pp['new']   = $pp['date'] >= $per['start'] && $pp['date'] <= $per['end'];
			$pp['age']   = self::days_between( $pp['date'], $per['end'] );
			$plug_clk   += $pp['cur']['clk'];
			if ( $pp['date'] > $per['end'] ) {
				unset( $plug[ $pid ] ); // terbit setelah periode ini.
			}
		}
		unset( $pp );
		$r['plugin_clicks'] = $plug_clk;

		// --- Sebelum vs sesudah untuk tiap perubahan SEO ---
		$avail = self::avail()->format( 'Y-m-d' );
		$out   = array();
		foreach ( $changes as $pid => $c ) {
			$d0     = wp_date( 'Y-m-d', $c['first'], self::tz() );
			$d1     = wp_date( 'Y-m-d', $c['last'], self::tz() );
			$bst    = gmdate( 'Y-m-d', strtotime( $d0 . ' -' . self::WINDOW . ' days' ) );
			$bst    = max( $bst, (string) get_post_time( 'Y-m-d', false, $pid ) ); // artikel baru: hitung sejak terbit.
			$bend   = gmdate( 'Y-m-d', strtotime( $d0 . ' -1 day' ) );
			$ast    = gmdate( 'Y-m-d', strtotime( $d1 . ' +1 day' ) );
			$aend   = min( gmdate( 'Y-m-d', strtotime( $d1 . ' +' . self::WINDOW . ' days' ) ), $avail );
			$adays  = $ast <= $aend ? self::days_between( $ast, $aend ) : 0;
			$url    = get_permalink( $pid );
			$item   = array(
				'pid'    => $pid,
				'title'  => html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ),
				'url'    => $url,
				'edit'   => get_edit_post_link( $pid, 'raw' ),
				'events' => $c['events'],
				'date'   => $d1,
				'in'     => $d1 >= $per['start'] && $d1 <= $per['end'],
				'before' => null,
				'after'  => null,
				'verdict' => 'wait',
			);
			if ( $site ) {
				$gu   = $urls[ self::pkey( $url ) ] ?? $url;
				$rows = GWP_Gsc::query( $site, $bst, $adays ? $aend : $bend, array( 'date' ), 200, 1, array(
					'dimensionFilterGroups' => array( array( 'filters' => array( array( 'dimension' => 'page', 'operator' => 'equals', 'expression' => $gu ) ) ) ),
				) );
				if ( is_wp_error( $rows ) ) {
					$r['warn'][] = 'Data "' . $item['title'] . '": ' . $rows->get_error_message();
				} else {
					$b = self::blank();
					$a = self::blank();
					foreach ( $rows as $row ) {
						$day = (string) $row['keys'][0];
						if ( $day <= $bend ) {
							self::add( $b, $row );
						} elseif ( $day >= $ast ) {
							self::add( $a, $row );
						}
					}
					$bdays          = $bst <= $bend ? self::days_between( $bst, $bend ) : 0;
					$item['before'] = $bdays ? self::fin( $b, $bdays ) : null;
					$item['after']  = $adays ? self::fin( $a, $adays ) : null;
					$item['verdict'] = self::verdict( $item['before'], $item['after'] );
				}
			}
			$out[] = $item;
		}
		$r['changes'] = $out;

		// --- Content Planner: rencana bertanggal di periode ini ---
		$plan = array( 'total' => 0, 'published' => 0, 'scheduled' => 0, 'drafted' => 0, 'sent' => 0, 'plan' => 0, 'trashed' => 0, 'updated' => 0, 'update_todo' => 0, 'items' => array() );
		$ideas = GWP_Writer::all();
		foreach ( $plan_items as $it ) {
			$date = (string) ( $it['date'] ?? '' );
			if ( $date < $per['start'] || $date > $per['end'] ) {
				continue;
			}
			$plan['total']++;
			$row = array( 'title' => $it['title'] ?? '', 'date' => $date, 'type' => $it['type'] ?? '', 'status' => 'plan', 'url' => '', 'clk' => null );
			if ( 'update' === ( $it['type'] ?? '' ) ) {
				$up  = (int) ( $it['update_pid'] ?? 0 );
				$mod = $up ? get_post_modified_time( 'U', true, $up ) : 0;
				$row['status'] = ( $up && $mod > (int) ( $it['created'] ?? 0 ) ) ? 'updated' : 'update_todo';
				$row['url']    = $up ? get_permalink( $up ) : '';
			} elseif ( ! empty( $it['idea_id'] ) ) {
				$p = $by_idea[ $it['idea_id'] ] ?? null;
				if ( $p ) {
					$map           = array( 'publish' => 'published', 'private' => 'published', 'future' => 'scheduled', 'trash' => 'trashed' );
					$row['status'] = $map[ $p->post_status ] ?? 'drafted';
					if ( 'publish' === $p->post_status ) {
						$row['url'] = get_permalink( $p );
						$row['clk'] = isset( $plug[ $p->ID ] ) ? $plug[ $p->ID ]['cur']['clk'] : null;
					}
				} else {
					$row['status'] = isset( $ideas[ $it['idea_id'] ] ) ? 'sent' : 'trashed';
				}
			}
			$plan[ $row['status'] ]++;
			$plan['items'][] = $row;
		}
		usort( $plan['items'], function ( $a, $b ) {
			return strcmp( $a['date'], $b['date'] );
		} );
		$pl_posts = array_filter( $plug, function ( $x ) {
			return $x['planner'];
		} );
		$plan['live']     = count( $pl_posts );
		$plan['live_clk'] = array_sum( array_map( function ( $x ) {
			return $x['cur']['clk'];
		}, $pl_posts ) );
		$r['planner'] = $plan;

		// --- Ide Artikel: per format & per sumber ide ---
		$src_lbl = array( 'gsc' => 'Search Console', 'rising' => 'Search Console (naik)', 'trend' => 'Google Trends', 'web' => 'Riset web', 'anime' => 'Database anime', 'ai' => 'Ide AI', 'update' => 'Update' );
		$group   = function ( $key, $lbl_fn ) use ( $plug ) {
			$g = array();
			foreach ( $plug as $p ) {
				$k = $key( $p );
				if ( ! isset( $g[ $k ] ) ) {
					$g[ $k ] = array( 'label' => $lbl_fn( $p ), 'posts' => 0, 'new' => 0, 'clk' => 0, 'imp' => 0 );
				}
				$g[ $k ]['posts']++;
				$g[ $k ]['new'] += $p['new'] ? 1 : 0;
				$g[ $k ]['clk'] += $p['cur']['clk'];
				$g[ $k ]['imp'] += $p['cur']['imp'];
			}
			foreach ( $g as &$x ) {
				$x['avg'] = $x['posts'] ? round( $x['clk'] / $x['posts'], 1 ) : 0;
			}
			unset( $x );
			uasort( $g, function ( $a, $b ) {
				return array( $b['avg'], $b['clk'] ) <=> array( $a['avg'], $a['clk'] );
			} );
			return $g;
		};
		$r['ideas'] = array(
			'posts'     => count( $plug ),
			'new'       => count( array_filter( $plug, function ( $x ) {
				return $x['new'];
			} ) ),
			'clk'       => $plug_clk,
			'by_format' => $group( function ( $p ) {
				return $p['format'] ? $p['format'] : 'lain';
			}, function ( $p ) {
				return $p['fmt_lbl'];
			} ),
			'by_source' => $group( function ( $p ) {
				return $p['source'] ? $p['source'] : 'lain';
			}, function ( $p ) use ( $src_lbl ) {
				return $src_lbl[ $p['source'] ] ?? 'Tidak tercatat (artikel lama)';
			} ),
			'pipeline'  => array(
				'idea'    => count( array_filter( $ideas, function ( $x ) {
					return 'idea' === ( $x['status'] ?? '' );
				} ) ),
				'outline' => count( array_filter( $ideas, function ( $x ) {
					return 'outline' === ( $x['status'] ?? '' );
				} ) ),
			),
			'new_list'  => array(),
		);
		foreach ( $plug as $p ) {
			if ( $p['new'] ) {
				$r['ideas']['new_list'][] = self::slim( $p );
			}
		}

		// --- Terbaik & perlu perhatian ---
		$list = array_values( $plug );
		usort( $list, function ( $a, $b ) {
			return array( $b['cur']['clk'], $b['cur']['imp'] ) <=> array( $a['cur']['clk'], $a['cur']['imp'] );
		} );
		$r['top'] = array_map( array( __CLASS__, 'slim' ), array_slice( array_filter( $list, function ( $x ) {
			return $x['cur']['imp'] > 0;
		} ), 0, 5 ) );
		$att = array();
		foreach ( $out as $c ) {
			if ( 'down' === $c['verdict'] ) {
				$att[] = array( 'title' => $c['title'], 'url' => $c['url'], 'edit' => $c['edit'], 'why' => 'Klik turun setelah ' . mb_strtolower( implode( ', ', array_unique( wp_list_pluck( $c['events'], 'what' ) ) ) ) . ' diubah (' . self::dshort( $c['date'] ) . ').' );
			}
		}
		if ( $site ) {
			foreach ( $plug as $p ) {
				if ( $p['age'] >= 21 && $p['cur']['imp'] < 10 ) {
					$att[] = array( 'title' => $p['title'], 'url' => $p['url'], 'edit' => get_edit_post_link( $p['pid'], 'raw' ), 'why' => 'Terbit ' . self::dshort( $p['date'] ) . ' tapi hampir tidak muncul di Google (' . $p['cur']['imp'] . ' impresi). Cek indeks di Search Console, perkuat link internal, atau sesuaikan judul dengan kata kunci.' );
				} elseif ( $p['prev']['clk'] >= 10 && $p['cur']['clk'] < 0.5 * $p['prev']['clk'] ) {
					$att[] = array( 'title' => $p['title'], 'url' => $p['url'], 'edit' => get_edit_post_link( $p['pid'], 'raw' ), 'why' => 'Klik turun dari ' . $p['prev']['clk'] . ' ke ' . $p['cur']['clk'] . ' dibanding periode sebelumnya.' );
				}
			}
		}
		$r['attention'] = array_slice( $att, 0, 10 );
		$r['ai']        = null;
		return $r;
	}

	/** Naik / turun / stabil dari rata-rata klik per hari (dan CTR bila klik sedikit). */
	private static function verdict( $b, $a ) {
		if ( ! $b || ! $a || $a['days'] < 7 || $b['days'] < 7 ) {
			return 'wait';
		}
		if ( $b['imp'] < 20 && $a['imp'] < 20 ) {
			return 'few';
		}
		$dc = $a['cpd'] - $b['cpd'];
		$rc = $b['cpd'] > 0 ? $dc / $b['cpd'] : ( $a['cpd'] > 0 ? 1 : 0 );
		if ( abs( $dc ) * $a['days'] < 3 ) { // selisih kurang dari ±3 klik: lihat CTR.
			$dctr = $a['ctr'] - $b['ctr'];
			return $dctr >= 0.5 ? 'up' : ( $dctr <= -0.5 ? 'down' : 'flat' );
		}
		return $rc >= 0.15 ? 'up' : ( $rc <= -0.15 ? 'down' : 'flat' );
	}

	private static function slim( $p ) {
		return array(
			'pid'    => $p['pid'],
			'title'  => $p['title'],
			'url'    => $p['url'],
			'date'   => $p['date'],
			'format' => $p['fmt_lbl'],
			'planner' => $p['planner'],
			'clk'    => $p['cur']['clk'],
			'imp'    => $p['cur']['imp'],
			'pos'    => $p['cur']['pos'],
			'ctr'    => $p['cur']['ctr'],
			'life'   => $p['life']['clk'],
			'topq'   => $p['topq'],
		);
	}

	/* ---------- Ringkasan AI ---------- */

	public static function ai_summary( &$r ) {
		if ( ! GWP_AI::has_key() ) {
			return new WP_Error( 'gwp_rep', 'API key AI belum diisi.' );
		}
		$facts = array(
			'periode'          => $r['period']['label'],
			'situs'            => array( 'sekarang' => $r['site']['cur'], 'sebelumnya' => $r['site']['prev'] ),
			'artikel_terbit'   => $r['published'],
			'klik_artikel_plugin' => $r['plugin_clicks'],
			'perubahan_seo'    => array_map( function ( $c ) {
				return array( 'judul' => $c['title'], 'yang_diubah' => wp_list_pluck( $c['events'], 'what' ), 'hasil' => $c['verdict'], 'sebelum' => $c['before'], 'sesudah' => $c['after'] );
			}, array_slice( $r['changes'], 0, 15 ) ),
			'content_planner'  => array_diff_key( $r['planner'], array( 'items' => 1 ) ),
			'ide_artikel'      => array(
				'per_format' => array_values( $r['ideas']['by_format'] ),
				'per_sumber' => array_values( $r['ideas']['by_source'] ),
				'baru'       => $r['ideas']['new'],
			),
			'terbaik'          => array_map( function ( $x ) {
				return array( 'judul' => $x['title'], 'klik' => $x['clk'], 'kata_kunci' => $x['topq'] );
			}, $r['top'] ),
			'perlu_perhatian'  => wp_list_pluck( $r['attention'], 'why' ),
		);
		$system = 'Anda analis SEO untuk media online ' . GWP_Settings::brand() . ' (topik: ' . GWP_Settings::niche() . '). Tulis dalam Bahasa Indonesia yang lugas untuk pemilik situs. Hanya pakai angka dari DATA; jangan mengarang. Arti "hasil": up = naik, down = turun, flat = stabil, wait = belum cukup data, few = data terlalu sedikit.';
		$prompt = "DATA LAPORAN (JSON):\n" . wp_json_encode( $facts, JSON_UNESCAPED_UNICODE ) . "\n\nTulis: (1) satu paragraf 3–4 kalimat kesimpulan periode ini; (2) baris kosong; (3) tepat 3 langkah berikutnya yang paling berdampak, tiap langkah satu baris diawali \"- \". Tanpa judul, tanpa markdown lain.";
		$txt = GWP_AI::generate( array( array( 'text' => $prompt ) ), $system, null, 0.4 );
		if ( is_wp_error( $txt ) ) {
			return $txt;
		}
		$r['ai'] = array( 'text' => sanitize_textarea_field( trim( (string) $txt ) ), 'time' => time() );
		return true;
	}

	/* ---------- Email bulanan ---------- */

	/** WP-Cron harian: kirim laporan bulan lalu sekali, setelah datanya lengkap. */
	public static function cron() {
		$s = self::settings();
		if ( empty( $s['email_on'] ) || ! self::recipients() ) {
			return;
		}
		$per = self::periods( 'm', 1 )[0];
		if ( get_option( self::OPT_SENT ) === $per['key'] ) {
			return;
		}
		$res = self::send_monthly( $per['key'] );
		if ( ! is_wp_error( $res ) ) {
			update_option( self::OPT_SENT, $per['key'], false );
		}
	}

	public static function send_monthly( $key, $to = null ) {
		$r = self::get( $key );
		if ( ! $r || ( time() - (int) $r['built'] ) > DAY_IN_SECONDS ) {
			$new = self::build( $key );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			if ( $r && ! empty( $r['ai'] ) ) {
				$new['ai'] = $r['ai'];
			}
			$r = $new;
		}
		if ( empty( $r['ai'] ) && ! empty( self::settings()['ai'] ) && GWP_AI::has_key() ) {
			self::ai_summary( $r ); // gagal tidak menghentikan email.
		}
		self::put( $key, $r );
		$to   = $to ? $to : self::recipients();
		$subj = 'Laporan SEO ' . GWP_Settings::brand() . ' – ' . $r['period']['label'];
		$ok   = wp_mail( $to, $subj, self::email_html( $r ), array( 'Content-Type: text/html; charset=UTF-8' ) );
		return $ok ? true : new WP_Error( 'gwp_rep', 'wp_mail gagal mengirim. Periksa pengaturan email server (SMTP).' );
	}

	/* ---------- Tampilan ---------- */

	private static function n( $v, $dec = 0 ) {
		return number_format_i18n( (float) $v, $dec );
	}

	/** Perubahan % dengan warna (hijau naik, merah turun). */
	private static function delta( $pct, $invert = false, $email = false ) {
		if ( null === $pct ) {
			return '<span style="color:#00a32a">baru</span>';
		}
		if ( 0.0 === (float) $pct ) {
			return '<span style="color:#646970">±0%</span>';
		}
		$good = $invert ? $pct < 0 : $pct > 0;
		$c    = $good ? '#00a32a' : '#b32d2e';
		return '<span style="color:' . $c . ';font-weight:600">' . ( $pct > 0 ? '▲ +' : '▼ ' ) . self::n( $pct, 1 ) . '%</span>';
	}

	private static function verdict_html( $v ) {
		$m = array(
			'up'   => array( '▲ Naik', '#00a32a' ),
			'down' => array( '▼ Turun', '#b32d2e' ),
			'flat' => array( '■ Stabil', '#646970' ),
			'wait' => array( '⏳ Belum cukup data', '#996800' ),
			'few'  => array( '· Data terlalu sedikit', '#646970' ),
		);
		$x = $m[ $v ] ?? $m['wait'];
		return '<span style="color:' . $x[1] . ';font-weight:600;white-space:nowrap">' . esc_html( $x[0] ) . '</span>';
	}

	/** Teks ringkasan AI → paragraf + daftar langkah (baris diawali "- "). */
	public static function ai_html( $text, $email = false ) {
		$h    = '';
		$list = array();
		$flush = function () use ( &$list, &$h, $email ) {
			if ( $list ) {
				$h   .= '<ul' . ( $email ? ' style="margin:6px 0;padding-left:20px"' : '' ) . '><li>' . implode( '</li><li>', $list ) . '</li></ul>';
				$list = array();
			}
		};
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^[-•*]\s+(.+)$/u', $line, $m ) ) {
				$list[] = esc_html( $m[1] );
			} else {
				$flush();
				$h .= '<p' . ( $email ? ' style="margin:0 0 6px"' : '' ) . '>' . esc_html( $line ) . '</p>';
			}
		}
		$flush();
		return $h;
	}

	/** Grafik batang klik harian (SVG, satu seri, tooltip per batang). */
	private static function spark( $daily ) {
		if ( count( $daily ) < 2 ) {
			return '';
		}
		$max = max( 1, max( $daily ) );
		$n   = count( $daily );
		$w   = 640;
		$h   = 90;
		$gap = 2;
		$bw  = max( 2, ( $w - $gap * ( $n - 1 ) ) / $n );
		$svg = '<svg class="gwp-rep-spark" viewBox="0 -16 ' . $w . ' ' . ( $h + 34 ) . '" role="img" aria-label="Klik per hari"><line x1="0" y1="' . $h . '" x2="' . $w . '" y2="' . $h . '" stroke="#dcdcde" stroke-width="1"/>';
		$i   = 0;
		foreach ( $daily as $d => $c ) {
			$x   = $i * ( $bw + $gap );
			$bh  = max( 1, round( $h * $c / $max, 1 ) );
			$y   = $h - $bh;
			$rad = min( 4, $bw / 2, $bh );
			// Ujung atas membulat 4px, bawah rata di garis dasar.
			$path = sprintf( 'M%.1f %.1f V%.1f Q%.1f %.1f %.1f %.1f H%.1f Q%.1f %.1f %.1f %.1f V%.1f Z', $x, $h, $y + $rad, $x, $y, $x + $rad, $y, $x + $bw - $rad, $x + $bw, $y, $x + $bw, $y + $rad, $h );
			$svg .= '<g class="gwp-rep-bar"><rect x="' . round( $x, 1 ) . '" y="0" width="' . round( $bw + $gap, 1 ) . '" height="' . $h . '" fill="transparent"/><path d="' . $path . '" fill="#2271b1"/><title>' . esc_html( self::dshort( $d ) . ': ' . self::n( $c ) . ' klik' ) . '</title></g>';
			$i++;
		}
		$days = array_keys( $daily );
		$svg .= '<text x="0" y="' . ( $h + 14 ) . '" font-size="11" fill="#646970">' . esc_html( self::dshort( $days[0], false ) ) . '</text>';
		$svg .= '<text x="' . $w . '" y="' . ( $h + 14 ) . '" font-size="11" fill="#646970" text-anchor="end">' . esc_html( self::dshort( end( $days ), false ) ) . '</text>';
		$svg .= '<text x="' . $w . '" y="-4" font-size="11" fill="#646970" text-anchor="end">maks ' . esc_html( self::n( $max ) ) . '/hari</text></svg>';
		return $svg;
	}

	private static function link( $title, $url ) {
		return $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $title ) . '</a>' : esc_html( $title );
	}

	private static function mpair( $b, $a, $k, $dec = 0, $suffix = '' ) {
		if ( ! $b ) {
			return '–';
		}
		$bv = $b[ $k ];
		if ( ! $a ) {
			return self::n( $bv, $dec ) . $suffix . ' → …';
		}
		return self::n( $bv, $dec ) . $suffix . ' → <strong>' . self::n( $a[ $k ], $dec ) . $suffix . '</strong>';
	}

	public static function plan_labels() {
		return array(
			'published'   => '✓ Terbit',
			'scheduled'   => '🕒 Terjadwal',
			'drafted'     => '✎ Masih draft',
			'sent'        => '💡 Di Ide Artikel',
			'plan'        => '○ Belum dikirim',
			'trashed'     => '✕ Dihapus / batal',
			'updated'     => '♻️ Sudah diperbarui',
			'update_todo' => '♻️ Belum diperbarui',
		);
	}

	/** Isi laporan lengkap untuk dashboard. */
	public static function html( $r ) {
		$p   = $r['period'];
		$s   = $r['site'];
		$cmp = 'vs ' . self::dshort( $p['prev_start'], false ) . '–' . self::dshort( $p['prev_end'] );
		ob_start();
		?>
		<div class="gwp-rep">
			<p class="description">Periode <strong><?php echo esc_html( self::dshort( $p['start'] ) . ' – ' . self::dshort( $p['end'] ) ); ?></strong> (tanggal Search Console, waktu Pasifik) · dibuat <?php echo esc_html( wp_date( 'j M Y H:i', $r['built'] ) ); ?></p>
			<?php foreach ( $r['warn'] as $w ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $w ); ?></p></div>
			<?php endforeach; ?>

			<div class="gwp-rep-tiles">
				<div class="gwp-rep-tile"><span>Klik</span><b><?php echo esc_html( self::n( $s['cur']['clk'] ) ); ?></b><?php echo self::delta( $s['delta']['clk'] ); // phpcs:ignore ?></div>
				<div class="gwp-rep-tile"><span>Impresi</span><b><?php echo esc_html( self::n( $s['cur']['imp'] ) ); ?></b><?php echo self::delta( $s['delta']['imp'] ); // phpcs:ignore ?></div>
				<div class="gwp-rep-tile"><span>CTR</span><b><?php echo esc_html( self::n( $s['cur']['ctr'], 2 ) ); ?>%</b><small><?php echo esc_html( self::n( $s['prev']['ctr'], 2 ) ); ?>% sebelumnya</small></div>
				<div class="gwp-rep-tile"><span>Posisi rata-rata</span><b><?php echo esc_html( self::n( $s['cur']['pos'], 1 ) ); ?></b><small><?php echo esc_html( self::n( $s['prev']['pos'], 1 ) ); ?> sebelumnya</small></div>
				<div class="gwp-rep-tile"><span>Artikel terbit</span><b><?php echo esc_html( self::n( $r['published'] ) ); ?></b><small><?php echo esc_html( self::n( $r['ideas']['new'] ) ); ?> dari Ide/Planner</small></div>
				<div class="gwp-rep-tile"><span>Klik artikel plugin</span><b><?php echo esc_html( self::n( $r['plugin_clicks'] ) ); ?></b><small><?php echo $s['cur']['clk'] ? esc_html( self::n( 100 * $r['plugin_clicks'] / $s['cur']['clk'], 1 ) . '% dari total' ) : '–'; ?></small></div>
			</div>
			<p class="description"><?php echo esc_html( $cmp ); ?></p>
			<?php if ( $r['daily'] ) : ?>
				<div class="postbox gwp-rep-box"><div class="inside"><h3>Klik per hari</h3><?php echo self::spark( $r['daily'] ); // phpcs:ignore ?></div></div>
			<?php endif; ?>

			<?php if ( ! empty( $r['ai']['text'] ) ) : ?>
				<div class="postbox gwp-rep-box gwp-rep-ai"><div class="inside"><h3>🤖 Ringkasan AI</h3><?php echo self::ai_html( $r['ai']['text'] ); // phpcs:ignore ?></div></div>
			<?php endif; ?>

			<div class="postbox gwp-rep-box"><div class="inside">
				<h2>📈 Hasil Peluang SEO</h2>
				<p class="description">Artikel yang judul SEO, meta description, atau isinya diubah lewat Peluang SEO / Content Planner dalam <?php echo (int) self::LOOKBACK; ?> hari terakhir. Rata-rata per hari <?php echo (int) self::WINDOW; ?> hari sebelum perubahan dibanding sesudahnya (maks. <?php echo (int) self::WINDOW; ?> hari). Efek perubahan judul biasanya terlihat setelah 2–4 minggu.</p>
				<?php if ( ! $r['changes'] ) : ?>
					<p>Belum ada perubahan tercatat. Terapkan saran judul/meta di <a href="<?php echo esc_url( admin_url( 'admin.php?page=gwp-seo' ) ); ?>">Peluang SEO</a>; perubahan isi tercatat bila artikel disimpan setelah membuat saran AI.</p>
				<?php else : ?>
					<?php
					$cnt = array_count_values( wp_list_pluck( $r['changes'], 'verdict' ) );
					?>
					<p><strong><?php echo count( $r['changes'] ); ?></strong> artikel diubah · <?php echo self::verdict_html( 'up' ) . ' ' . (int) ( $cnt['up'] ?? 0 ) . ' · ' . self::verdict_html( 'flat' ) . ' ' . (int) ( $cnt['flat'] ?? 0 ) . ' · ' . self::verdict_html( 'down' ) . ' ' . (int) ( $cnt['down'] ?? 0 ) . ' · ' . self::verdict_html( 'wait' ) . ' ' . (int) ( ( $cnt['wait'] ?? 0 ) + ( $cnt['few'] ?? 0 ) ); // phpcs:ignore ?></p>
					<table class="widefat striped gwp-rep-table">
						<thead><tr><th>Artikel &amp; perubahan</th><th>Klik/hari</th><th>Impresi/hari</th><th>CTR</th><th>Posisi</th><th>Hasil</th></tr></thead>
						<tbody>
						<?php foreach ( $r['changes'] as $c ) : ?>
							<tr>
								<td>
									<?php echo self::link( $c['title'], $c['url'] ); // phpcs:ignore ?>
									<?php if ( $c['in'] ) : ?><span class="gwp-wr-badge">periode ini</span><?php endif; ?>
									<?php foreach ( $c['events'] as $e ) : ?>
										<div class="gwp-rep-ev"><?php echo esc_html( self::dshort( $e['date'] ) . ' · ' . $e['what'] . ( $e['value'] && false === strpos( $e['what'], 'Isi' ) && false === strpos( $e['what'], 'Update' ) && false === strpos( $e['what'], 'selesai' ) ? ': "' . $e['value'] . '"' : '' ) ); ?></div>
									<?php endforeach; ?>
									<?php if ( $c['after'] ) : ?><div class="gwp-rep-ev"><?php echo esc_html( 'Sesudah: ' . $c['after']['days'] . ' hari data' ); ?></div><?php endif; ?>
								</td>
								<td><?php echo self::mpair( $c['before'], $c['after'], 'cpd', 1 ); // phpcs:ignore ?></td>
								<td><?php echo self::mpair( $c['before'], $c['after'], 'ipd', 0 ); // phpcs:ignore ?></td>
								<td><?php echo self::mpair( $c['before'], $c['after'], 'ctr', 2, '%' ); // phpcs:ignore ?></td>
								<td><?php echo self::mpair( $c['before'], $c['after'], 'pos', 1 ); // phpcs:ignore ?></td>
								<td><?php echo self::verdict_html( $c['verdict'] ); // phpcs:ignore ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div></div>

			<div class="postbox gwp-rep-box"><div class="inside">
				<h2>🗓️ Hasil Content Planner</h2>
				<?php $pl = $r['planner']; ?>
				<?php if ( ! $pl['total'] ) : ?>
					<p>Tidak ada rencana bertanggal di periode ini. Rencana yang dibuat sebelum versi 1.46.0 dan sudah diganti tidak bisa dihitung.</p>
				<?php else : ?>
					<p><strong><?php echo (int) $pl['total']; ?></strong> rencana:
					<?php
					$bits = array();
					foreach ( self::plan_labels() as $k => $l ) {
						if ( ! empty( $pl[ $k ] ) ) {
							$bits[] = esc_html( $l ) . ' <strong>' . (int) $pl[ $k ] . '</strong>';
						}
					}
					echo implode( ' · ', $bits ); // phpcs:ignore
					$done = $pl['published'] + $pl['scheduled'] + $pl['updated'];
					?>
					</p>
					<div class="gwp-rep-meter" title="<?php echo esc_attr( $done . ' dari ' . $pl['total'] ); ?>"><span style="width:<?php echo esc_attr( round( 100 * $done / max( 1, $pl['total'] ) ) ); ?>%"></span></div>
					<p class="description"><?php echo esc_html( round( 100 * $done / max( 1, $pl['total'] ) ) . '% rencana sudah terbit/terjadwal/diperbarui.' ); ?></p>
					<table class="widefat striped gwp-rep-table">
						<thead><tr><th>Tanggal</th><th>Rencana</th><th>Status</th><th>Klik periode ini</th></tr></thead>
						<tbody>
						<?php foreach ( $pl['items'] as $it ) : ?>
							<tr><td><?php echo esc_html( self::dshort( $it['date'], false ) ); ?></td><td><?php echo self::link( $it['title'], $it['url'] ); // phpcs:ignore ?></td><td><?php echo esc_html( self::plan_labels()[ $it['status'] ] ?? $it['status'] ); ?></td><td><?php echo null === $it['clk'] ? '–' : esc_html( self::n( $it['clk'] ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
				<p class="description">Semua artikel dari Content Planner yang sudah terbit: <strong><?php echo (int) $pl['live']; ?></strong> artikel, <strong><?php echo esc_html( self::n( $pl['live_clk'] ) ); ?></strong> klik di periode ini.</p>
			</div></div>

			<div class="postbox gwp-rep-box"><div class="inside">
				<h2>💡 Hasil Ide Artikel</h2>
				<?php $id = $r['ideas']; ?>
				<p><strong><?php echo (int) $id['new']; ?></strong> artikel original terbit di periode ini · total <strong><?php echo (int) $id['posts']; ?></strong> artikel dari Ide Artikel/Planner menghasilkan <strong><?php echo esc_html( self::n( $id['clk'] ) ); ?></strong> klik · antrean: <?php echo (int) $id['pipeline']['idea']; ?> ide, <?php echo (int) $id['pipeline']['outline']; ?> outline.</p>
				<?php if ( $id['posts'] ) : ?>
					<div class="gwp-rep-cols">
						<?php foreach ( array( 'by_format' => 'Per format', 'by_source' => 'Per sumber ide' ) as $gk => $gl ) : ?>
							<table class="widefat striped gwp-rep-table">
								<thead><tr><th><?php echo esc_html( $gl ); ?></th><th>Artikel</th><th>Baru</th><th>Klik</th><th>Rata-rata/artikel</th></tr></thead>
								<tbody>
								<?php foreach ( $id[ $gk ] as $g ) : ?>
									<tr><td><?php echo esc_html( $g['label'] ); ?></td><td><?php echo (int) $g['posts']; ?></td><td><?php echo (int) $g['new']; ?></td><td><?php echo esc_html( self::n( $g['clk'] ) ); ?></td><td><strong><?php echo esc_html( self::n( $g['avg'], 1 ) ); ?></strong></td></tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( $id['new_list'] ) : ?>
					<h3>Terbit di periode ini</h3>
					<?php echo self::post_table( $id['new_list'] ); // phpcs:ignore ?>
				<?php endif; ?>
			</div></div>

			<div class="gwp-rep-cols">
				<div class="postbox gwp-rep-box"><div class="inside">
					<h2>🏆 Terbaik</h2>
					<?php echo $r['top'] ? self::post_table( $r['top'], true ) : '<p>Belum ada data.</p>'; // phpcs:ignore ?>
				</div></div>
				<div class="postbox gwp-rep-box"><div class="inside">
					<h2>⚠️ Perlu perhatian</h2>
					<?php if ( ! $r['attention'] ) : ?>
						<p>Tidak ada. 👍</p>
					<?php else : ?>
						<ul class="gwp-rep-att">
						<?php foreach ( $r['attention'] as $a ) : ?>
							<li><?php echo self::link( $a['title'], $a['url'] ); // phpcs:ignore ?><?php if ( $a['edit'] ) : ?> · <a href="<?php echo esc_url( $a['edit'] ); ?>" target="_blank">edit</a><?php endif; ?><br><span class="description"><?php echo esc_html( $a['why'] ); ?></span></li>
						<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div></div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function post_table( $rows, $compact = false ) {
		$h = '<table class="widefat striped gwp-rep-table"><thead><tr><th>Artikel</th>' . ( $compact ? '' : '<th>Format</th>' ) . '<th>Klik</th><th>Impresi</th><th>Posisi</th>' . ( $compact ? '' : '<th>Sejak terbit</th>' ) . '</tr></thead><tbody>';
		foreach ( $rows as $x ) {
			$h .= '<tr><td>' . self::link( $x['title'], $x['url'] ) . ( $x['planner'] ? ' <span class="gwp-wr-badge">Planner</span>' : '' );
			$h .= '<div class="gwp-rep-ev">' . esc_html( 'Terbit ' . self::dshort( $x['date'] ) ) . ( $x['topq'] ? ' · 🔑 ' . esc_html( $x['topq'] ) : '' ) . '</div></td>';
			$h .= $compact ? '' : '<td>' . esc_html( $x['format'] ) . '</td>';
			$h .= '<td><strong>' . esc_html( self::n( $x['clk'] ) ) . '</strong></td><td>' . esc_html( self::n( $x['imp'] ) ) . '</td><td>' . ( $x['imp'] ? esc_html( self::n( $x['pos'], 1 ) ) : '–' ) . '</td>';
			$h .= $compact ? '' : '<td>' . esc_html( self::n( $x['life'] ) ) . ' klik</td>';
			$h .= '</tr>';
		}
		return $h . '</tbody></table>';
	}

	/** Email ringkas (inline style) dengan link ke dashboard. */
	public static function email_html( $r ) {
		$s    = $r['site'];
		$url  = admin_url( 'admin.php?page=gwp-report&period=' . rawurlencode( $r['key'] ) );
		$td   = 'padding:8px 10px;border-bottom:1px solid #e5e5e5;font-size:14px;';
		$th   = 'padding:8px 10px;border-bottom:2px solid #dcdcde;font-size:12px;color:#646970;text-align:left;';
		$h    = '<div style="font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;max-width:640px;margin:0 auto;color:#1d2327">';
		$h   .= '<h1 style="font-size:20px;margin:0 0 4px">Laporan SEO ' . esc_html( GWP_Settings::brand() ) . '</h1>';
		$h   .= '<p style="margin:0 0 16px;color:#646970">' . esc_html( $r['period']['label'] ) . ' · dibanding bulan sebelumnya</p>';
		$tile = function ( $label, $val, $sub ) {
			return '<td style="padding:10px;border:1px solid #e5e5e5;border-radius:6px;width:33%;vertical-align:top"><div style="font-size:12px;color:#646970">' . $label . '</div><div style="font-size:22px;font-weight:700">' . $val . '</div><div style="font-size:12px">' . $sub . '</div></td>';
		};
		$h .= '<table cellspacing="6" style="width:100%;border-collapse:separate"><tr>';
		$h .= $tile( 'Klik', esc_html( self::n( $s['cur']['clk'] ) ), self::delta( $s['delta']['clk'], false, true ) );
		$h .= $tile( 'Impresi', esc_html( self::n( $s['cur']['imp'] ) ), self::delta( $s['delta']['imp'], false, true ) );
		$h .= $tile( 'CTR · Posisi', esc_html( self::n( $s['cur']['ctr'], 2 ) . '% · ' . self::n( $s['cur']['pos'], 1 ) ), '<span style="color:#646970">' . esc_html( self::n( $s['prev']['ctr'], 2 ) . '% · ' . self::n( $s['prev']['pos'], 1 ) ) . ' sebelumnya</span>' );
		$h .= '</tr></table>';
		$h .= '<p style="font-size:14px">' . esc_html( self::n( $r['published'] ) ) . ' artikel terbit · artikel dari Ide Artikel/Planner menghasilkan <strong>' . esc_html( self::n( $r['plugin_clicks'] ) ) . '</strong> klik.</p>';
		if ( ! empty( $r['ai']['text'] ) ) {
			$h .= '<div style="background:#f6f7f7;border-left:4px solid #2271b1;padding:10px 14px;margin:14px 0;font-size:14px">' . self::ai_html( $r['ai']['text'], true ) . '</div>';
		}
		// Peluang SEO.
		$cnt = array_count_values( wp_list_pluck( $r['changes'], 'verdict' ) );
		$h  .= '<h2 style="font-size:16px;margin:20px 0 6px">📈 Peluang SEO</h2>';
		if ( $r['changes'] ) {
			$h .= '<p style="font-size:14px;margin:0 0 6px">' . count( $r['changes'] ) . ' artikel diubah: ' . (int) ( $cnt['up'] ?? 0 ) . ' naik, ' . (int) ( $cnt['flat'] ?? 0 ) . ' stabil, ' . (int) ( $cnt['down'] ?? 0 ) . ' turun, ' . (int) ( ( $cnt['wait'] ?? 0 ) + ( $cnt['few'] ?? 0 ) ) . ' belum cukup data.</p>';
			$h .= '<table style="width:100%;border-collapse:collapse"><tr><th style="' . $th . '">Artikel</th><th style="' . $th . '">Klik/hari</th><th style="' . $th . '">CTR</th><th style="' . $th . '">Hasil</th></tr>';
			foreach ( array_slice( $r['changes'], 0, 5 ) as $c ) {
				$h .= '<tr><td style="' . $td . '">' . self::link( $c['title'], $c['url'] ) . '</td><td style="' . $td . '">' . self::mpair( $c['before'], $c['after'], 'cpd', 1 ) . '</td><td style="' . $td . '">' . self::mpair( $c['before'], $c['after'], 'ctr', 2, '%' ) . '</td><td style="' . $td . '">' . self::verdict_html( $c['verdict'] ) . '</td></tr>';
			}
			$h .= '</table>';
		} else {
			$h .= '<p style="font-size:14px">Belum ada perubahan tercatat.</p>';
		}
		// Planner.
		$pl  = $r['planner'];
		$h  .= '<h2 style="font-size:16px;margin:20px 0 6px">🗓️ Content Planner</h2><p style="font-size:14px;margin:0">';
		if ( $pl['total'] ) {
			$bits = array();
			foreach ( self::plan_labels() as $k => $l ) {
				if ( ! empty( $pl[ $k ] ) ) {
					$bits[] = esc_html( $l ) . ' ' . (int) $pl[ $k ];
				}
			}
			$h .= (int) $pl['total'] . ' rencana: ' . implode( ' · ', $bits ) . '.<br>';
		}
		$h .= esc_html( $pl['live'] . ' artikel Planner yang terbit menghasilkan ' . self::n( $pl['live_clk'] ) . ' klik.' ) . '</p>';
		// Ide Artikel.
		$id  = $r['ideas'];
		$h  .= '<h2 style="font-size:16px;margin:20px 0 6px">💡 Ide Artikel</h2><p style="font-size:14px;margin:0">' . (int) $id['new'] . ' artikel original terbit bulan ini.';
		$best = reset( $id['by_format'] );
		if ( $best && $best['clk'] ) {
			$h .= ' Format paling menghasilkan: <strong>' . esc_html( $best['label'] ) . '</strong> (' . esc_html( self::n( $best['avg'], 1 ) ) . ' klik/artikel).';
		}
		$h .= '</p>';
		if ( $r['top'] ) {
			$h .= '<h2 style="font-size:16px;margin:20px 0 6px">🏆 Terbaik</h2><ol style="font-size:14px;padding-left:20px;margin:0">';
			foreach ( $r['top'] as $x ) {
				$h .= '<li style="margin-bottom:4px">' . self::link( $x['title'], $x['url'] ) . ' – ' . esc_html( self::n( $x['clk'] ) ) . ' klik</li>';
			}
			$h .= '</ol>';
		}
		if ( $r['attention'] ) {
			$h .= '<p style="font-size:14px;margin-top:16px">⚠️ <strong>' . count( $r['attention'] ) . '</strong> artikel perlu perhatian – lihat detail di dashboard.</p>';
		}
		$h .= '<p style="margin:24px 0"><a href="' . esc_url( $url ) . '" style="background:#2271b1;color:#fff;padding:10px 18px;border-radius:4px;text-decoration:none;font-weight:600">Lihat laporan lengkap di WordPress</a></p>';
		$h .= '<p style="font-size:12px;color:#8c8f94">Dikirim otomatis oleh ' . esc_html( GWP_Settings::menu_title() ) . '. Ubah penerima atau matikan di menu Laporan SEO.</p></div>';
		return $h;
	}

	/* ---------- Halaman ---------- */

	public static function assets( $hook ) {
		if ( empty( GWP_Admin_Menu::$hooks['report'] ) || $hook !== GWP_Admin_Menu::$hooks['report'] ) {
			return;
		}
		wp_enqueue_style( 'gwp-writer', GWP_URL . 'assets/css/writer.css', array(), GWP_VERSION );
		wp_enqueue_script( 'gwp-report', GWP_URL . 'assets/js/report.js', array( 'jquery' ), GWP_VERSION, true );
		wp_localize_script( 'gwp-report', 'GWPR', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'gwp_report' ),
		) );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		$type  = isset( $_GET['type'] ) && 'm' === $_GET['type'] ? 'm' : 'w'; // phpcs:ignore
		$key   = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : ''; // phpcs:ignore
		if ( $key && self::period( $key ) ) {
			$type = substr( $key, 0, 1 );
		}
		$list = self::periods( $type, 'w' === $type ? 8 : 6 );
		if ( ! $key || ! self::period( $key ) ) {
			$key = $list[0]['key'];
		}
		$r    = self::get( $key );
		$set  = self::settings();
		$base = admin_url( 'admin.php?page=gwp-report' );
		?>
		<div class="wrap gwp-wr gwp-rep-wrap">
			<h1>Laporan SEO <span class="gwp-seo-sub">hasil Peluang SEO, Content Planner &amp; Ide Artikel</span></h1>
			<?php if ( ! GWP_Gsc::connected() ) : ?>
				<div class="notice notice-warning"><p>Search Console belum terhubung, jadi angka klik/impresi kosong. <a href="<?php echo esc_url( admin_url( 'admin.php?page=gwp-seo' ) ); ?>">Hubungkan di Peluang SEO</a>.</p></div>
			<?php endif; ?>
			<h2 class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'w' === $type ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'type', 'w', $base ) ); ?>">Mingguan</a>
				<a class="nav-tab <?php echo 'm' === $type ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'type', 'm', $base ) ); ?>">Bulanan</a>
			</h2>
			<div class="gwp-rep-bar-top">
				<label><strong>Periode:</strong>
					<select id="gwp_rep_period" data-base="<?php echo esc_url( $base ); ?>">
						<?php foreach ( $list as $p ) : ?>
							<option value="<?php echo esc_attr( $p['key'] ); ?>" <?php selected( $p['key'], $key ); ?>><?php echo esc_html( $p['label'] . ( self::get( $p['key'] ) ? '' : ' (belum dibuat)' ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button type="button" class="button <?php echo $r ? '' : 'button-primary'; ?>" id="gwp_rep_build" data-key="<?php echo esc_attr( $key ); ?>" data-auto="<?php echo $r ? '0' : '1'; ?>"><?php echo $r ? 'Perbarui data' : 'Buat laporan'; ?></button>
				<?php if ( $r && GWP_AI::has_key() ) : ?>
					<button type="button" class="button" id="gwp_rep_ai" data-key="<?php echo esc_attr( $key ); ?>"><?php echo empty( $r['ai'] ) ? '🤖 Buat ringkasan AI' : '🤖 Ulangi ringkasan AI'; ?></button>
				<?php endif; ?>
				<span id="gwp_rep_status" class="gwp-wr-status"></span>
			</div>

			<div id="gwp_rep_out">
				<?php
				if ( $r ) {
					echo self::html( $r ); // phpcs:ignore
				} else {
					echo '<p class="description">Laporan periode ini belum dibuat. Membuat laporan mengambil data Search Console (±30–90 detik).</p>';
				}
				?>
			</div>

			<div class="postbox gwp-rep-box gwp-rep-settings"><div class="inside">
				<h2>✉️ Email laporan bulanan</h2>
				<p class="description">Dikirim otomatis sekali tiap awal bulan (±tanggal 3–4, setelah data Search Console bulan lalu lengkap) berisi ringkasan dan link ke laporan lengkap di sini. Laporan mingguan cukup dilihat di dashboard.</p>
				<p><label><input type="checkbox" id="gwp_rep_on" <?php checked( ! empty( $set['email_on'] ) ); ?>> Kirim email laporan bulanan</label></p>
				<p><label>Penerima (pisahkan dengan koma)<br><input type="text" id="gwp_rep_to" class="large-text" value="<?php echo esc_attr( $set['to'] ); ?>"></label></p>
				<p><label><input type="checkbox" id="gwp_rep_aion" <?php checked( ! empty( $set['ai'] ) ); ?>> Sertakan ringkasan AI di email (biaya AI kecil, sekali per bulan)</label></p>
				<p>
					<button type="button" class="button button-primary" id="gwp_rep_save">Simpan</button>
					<button type="button" class="button" id="gwp_rep_test">Kirim laporan bulan lalu sekarang</button>
					<span id="gwp_rep_set_status" class="gwp-wr-status"></span>
				</p>
				<?php $sent = get_option( self::OPT_SENT ); ?>
				<p class="description"><?php echo $sent && self::period( $sent ) ? esc_html( 'Email otomatis terakhir: ' . self::period( $sent )['label'] . '.' ) : 'Belum ada email otomatis terkirim.'; ?> Email memakai wp_mail; bila tidak sampai, pasang plugin SMTP.</p>
			</div></div>
		</div>
		<?php
	}

	/* ---------- AJAX ---------- */

	private static function guard() {
		check_ajax_referer( 'gwp_report', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
	}

	private static function background( $fn ) {
		$job = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'gwp_repjob_' . $job, array( 'status' => 'running' ), HOUR_IN_SECONDS );
		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore
		}
		try {
			$res = call_user_func( $fn );
		} catch ( Throwable $e ) {
			$res = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
		}
		set_transient( 'gwp_repjob_' . $job, is_wp_error( $res ) ? array( 'status' => 'error', 'message' => $res->get_error_message() ) : array( 'status' => 'done', 'data' => $res ), HOUR_IN_SECONDS );
		exit;
	}

	private static function key_param() {
		$key = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ); // phpcs:ignore
		if ( ! self::period( $key ) ) {
			wp_send_json_error( array( 'message' => 'Periode tidak valid.' ) );
		}
		return $key;
	}

	public static function ajax_build() {
		self::guard();
		$key = self::key_param();
		self::background( function () use ( $key ) {
			$old = GWP_Report::get( $key );
			$r   = GWP_Report::build( $key );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			if ( $old && ! empty( $old['ai'] ) ) {
				$r['ai'] = $old['ai']; // ringkasan AI lama dipertahankan sampai diulang.
			}
			GWP_Report::put_public( $key, $r );
			return true;
		} );
	}

	public static function put_public( $key, $r ) {
		self::put( $key, $r );
	}

	public static function ajax_ai() {
		self::guard();
		$key = self::key_param();
		self::background( function () use ( $key ) {
			$r = GWP_Report::get( $key );
			if ( ! $r ) {
				return new WP_Error( 'gwp_rep', 'Buat laporan dulu.' );
			}
			$ok = GWP_Report::ai_summary( $r );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			GWP_Report::put_public( $key, $r );
			return true;
		} );
	}

	public static function ajax_poll() {
		self::guard();
		$job = sanitize_key( $_POST['job'] ?? '' ); // phpcs:ignore
		$st  = $job ? get_transient( 'gwp_repjob_' . $job ) : false;
		wp_send_json_success( $st ? $st : array( 'status' => 'lost' ) );
	}

	public static function ajax_save_settings() {
		self::guard();
		$to = array();
		foreach ( preg_split( '/[\s,;]+/', sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ) ) as $e ) { // phpcs:ignore
			if ( is_email( $e ) ) {
				$to[] = sanitize_email( $e );
			}
		}
		update_option( self::OPT_SET, array(
			'email_on' => empty( $_POST['on'] ) || '0' === $_POST['on'] ? 0 : 1, // phpcs:ignore
			'to'       => implode( ', ', $to ),
			'ai'       => empty( $_POST['ai'] ) || '0' === $_POST['ai'] ? 0 : 1, // phpcs:ignore
		), false );
		wp_send_json_success( array( 'to' => implode( ', ', $to ), 'message' => $to ? 'Tersimpan.' : 'Tersimpan, tapi belum ada alamat email yang valid.' ) );
	}

	public static function ajax_send_test() {
		self::guard();
		$to = self::recipients();
		if ( ! $to ) {
			wp_send_json_error( array( 'message' => 'Isi alamat penerima lalu Simpan dulu.' ) );
		}
		self::background( function () use ( $to ) {
			$per = GWP_Report::periods( 'm', 1 )[0];
			$res = GWP_Report::send_monthly( $per['key'], $to );
			return is_wp_error( $res ) ? $res : array( 'message' => 'Email laporan ' . $per['label'] . ' dikirim ke ' . implode( ', ', $to ) . '.' );
		} );
	}
}
