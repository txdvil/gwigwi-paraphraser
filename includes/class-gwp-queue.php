<?php
/**
 * Antrian terbit: jadwalkan artikel pada waktu acak beberapa menit–beberapa jam ke depan,
 * dengan jarak minimal antarartikel terjadwal, menghormati embargo dan jam tenang.
 *
 * @package GwiGwi_Paraphraser
 */

defined( 'ABSPATH' ) || exit;

class GWP_Queue {

	public static function init() {
		add_action( 'wp_ajax_gwp_queue_slot', array( __CLASS__, 'ajax_slot' ) );
		foreach ( GWP_Metabox::post_types() as $pt ) {
			add_filter( "bulk_actions-edit-{$pt}", array( __CLASS__, 'bulk_action' ) );
			add_filter( "handle_bulk_actions-edit-{$pt}", array( __CLASS__, 'bulk_handle' ), 10, 3 );
		}
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
	}

	/** Pengaturan antrian (menit). */
	public static function cfg() {
		$min = max( 1, (int) GWP_Settings::get( 'queue_min' ) );
		$max = max( $min + 5, (int) GWP_Settings::get( 'queue_max' ) );
		return array(
			'min'   => $min,
			'max'   => $max,
			'gap'   => max( 0, (int) GWP_Settings::get( 'queue_gap' ) ),
			'quiet' => self::parse_quiet( (string) GWP_Settings::get( 'queue_quiet' ) ),
		);
	}

	/** "00-06" → [0, 6] (jam situs, akhir tidak termasuk); kosong/tidak valid → null. */
	public static function parse_quiet( $s ) {
		if ( ! preg_match( '/^\s*(\d{1,2})(?::00)?\s*-\s*(\d{1,2})(?::00)?\s*$/', $s, $m ) ) {
			return null;
		}
		$a = (int) $m[1] % 24;
		$b = (int) $m[2] % 24;
		return $a === $b ? null : array( $a, $b );
	}

	private static function in_quiet( $ts, $q ) {
		if ( ! $q ) {
			return false;
		}
		$h = (int) wp_date( 'G', $ts );
		return $q[0] < $q[1] ? ( $h >= $q[0] && $h < $q[1] ) : ( $h >= $q[0] || $h < $q[1] );
	}

	/** Geser ke akhir jam tenang (zona situs). */
	private static function after_quiet( $ts, $q ) {
		for ( $i = 0; $i < 48 && self::in_quiet( $ts, $q ); $i++ ) {
			$d  = new DateTime( '@' . $ts );
			$d->setTimezone( wp_timezone() );
			$d->setTime( (int) $d->format( 'G' ) + 1, 0 );
			$ts = $d->getTimestamp();
		}
		return $ts;
	}

	/** Waktu terbit artikel lain yang sudah terjadwal (timestamp UTC). */
	private static function taken( $exclude ) {
		global $wpdb;
		$types = GWP_Metabox::post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT post_date_gmt FROM {$wpdb->posts} WHERE post_status = 'future' AND ID <> %d AND post_type IN ($in)", array_merge( array( (int) $exclude ), $types ) ) ); // phpcs:ignore
		$out   = array();
		foreach ( $rows as $r ) {
			$out[] = strtotime( $r . ' UTC' );
		}
		sort( $out );
		return $out;
	}

	private static function free( $ts, $taken, $gap ) {
		foreach ( $taken as $t ) {
			if ( abs( $t - $ts ) < $gap * 60 ) {
				return false;
			}
		}
		return true;
	}

	/** Akhir hari (23:59, zona waktu situs) dari sebuah waktu. */
	private static function day_end( $ts ) {
		$d = new DateTime( '@' . $ts );
		$d->setTimezone( wp_timezone() );
		$d->setTime( 23, 59, 0 );
		return $d->getTimestamp();
	}

	/**
	 * Slot acak untuk sebuah artikel, selalu DI HARI YANG SAMA (zona waktu situs): antara sekarang + min
	 * dan sekarang + maks, dipotong di pukul 23:59 hari ini. Artikel ber-embargo: di hari embargo berakhir.
	 * @return int|WP_Error timestamp UTC (dibulatkan ke menit), atau error bila hari ini sudah tidak ada waktu tersisa.
	 */
	public static function next_slot( $post_id = 0, $extra_taken = array() ) {
		$c   = self::cfg();
		$now = time();
		$lo  = $now + $c['min'] * 60;
		$hi  = $now + $c['max'] * 60;
		$end = self::day_end( $now );
		$emb = $post_id ? (int) get_post_meta( $post_id, '_gwp_embargo_ts', true ) : 0;
		if ( $emb > $lo ) { // embargo: antrian dimulai setelah embargo berakhir, di hari itu
			$hi  = $emb + ( $hi - $lo );
			$lo  = $emb + 60;
			$end = self::day_end( $emb );
		}
		$hi = min( $hi, $end );
		if ( $lo > $hi ) {
			return new WP_Error( 'gwp_queue', 'Hari ini sudah tidak ada waktu tersisa untuk antrian (rentang antrian baru mulai ' . wp_date( 'j M H:i', $lo ) . ', lewat batas 23:59 hari ini). Jadwalkan manual untuk besok.' );
		}
		$taken = array_merge( self::taken( $post_id ), (array) $extra_taken );
		sort( $taken );
		// 1) Waktu acak di rentang hari ini yang tidak di jam tenang dan cukup jauh dari antrian lain.
		for ( $i = 0; $i < 80; $i++ ) {
			$ts  = wp_rand( $lo, $hi );
			$ts -= $ts % 60;
			if ( $ts >= $lo && ! self::in_quiet( $ts, $c['quiet'] ) && self::free( $ts, $taken, $c['gap'] ) ) {
				return $ts;
			}
		}
		// 2) Hari ini sudah padat: pilih menit yang paling jauh dari artikel terjadwal lain (tetap hari ini).
		$best = 0;
		$bd   = -1;
		for ( $ts = $lo - $lo % 60 + 60; $ts <= $hi; $ts += 60 ) {
			if ( self::in_quiet( $ts, $c['quiet'] ) ) {
				continue;
			}
			$d = PHP_INT_MAX;
			foreach ( $taken as $t ) {
				$d = min( $d, abs( $t - $ts ) );
			}
			if ( $d > $bd ) {
				$bd   = $d;
				$best = $ts;
			}
		}
		if ( ! $best ) {
			return new WP_Error( 'gwp_queue', 'Sisa waktu hari ini masuk jam tenang. Jadwalkan manual untuk besok.' );
		}
		return $best;
	}

	public static function label( $ts ) {
		$days = array( 'Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu' );
		$diff = $ts - time();
		$rel  = $diff < 3600 ? round( $diff / 60 ) . ' menit lagi' : floor( $diff / 3600 ) . ' jam ' . round( ( $diff % 3600 ) / 60 ) . ' menit lagi';
		$day  = wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d' ) ? 'hari ini' : ( wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) ? 'besok' : $days[ (int) wp_date( 'w', $ts ) ] . ' ' . wp_date( 'j M', $ts ) );
		return $day . ' ' . wp_date( 'H:i', $ts ) . ' (' . $rel . ')';
	}

	public static function ajax_slot() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		$pid = (int) ( $_POST['post_id'] ?? 0 ); // phpcs:ignore
		if ( ! $pid || ! current_user_can( 'publish_posts' ) || ! current_user_can( 'edit_post', $pid ) ) {
			wp_send_json_error( array( 'message' => 'Tidak diizinkan.' ), 403 );
		}
		$ts = self::next_slot( $pid );
		if ( is_wp_error( $ts ) ) {
			wp_send_json_error( array( 'message' => $ts->get_error_message() ) );
		}
		wp_send_json_success( array( 'ts' => $ts, 'label' => self::label( $ts ) ) );
	}

	/* ---------- Bulk action di daftar Posts ---------- */

	public static function bulk_action( $actions ) {
		if ( current_user_can( 'publish_posts' ) ) {
			$actions['gwp_queue'] = 'Masukkan Antrian';
		}
		return $actions;
	}

	public static function bulk_handle( $redirect, $action, $ids ) {
		if ( 'gwp_queue' !== $action ) {
			return $redirect;
		}
		$done  = 0;
		$skip  = 0;
		$full  = 0;
		$taken = array();
		foreach ( array_map( 'intval', (array) $ids ) as $pid ) {
			$p = get_post( $pid );
			if ( ! $p || ! current_user_can( 'edit_post', $pid ) || ! current_user_can( 'publish_posts' ) || ! in_array( $p->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
				$skip++;
				continue;
			}
			$ts = self::next_slot( $pid, $taken );
			if ( is_wp_error( $ts ) ) {
				$full++;
				continue;
			}
			$r  = wp_update_post( array(
				'ID'            => $pid,
				'post_status'   => 'future',
				'post_date'     => wp_date( 'Y-m-d H:i:s', $ts ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $ts ),
				'edit_date'     => true,
			), true );
			if ( is_wp_error( $r ) ) {
				$skip++;
				continue;
			}
			$taken[] = $ts;
			$done++;
		}
		return add_query_arg( array( 'gwp_queued' => $done, 'gwp_qskip' => $skip, 'gwp_qfull' => $full ), remove_query_arg( array( 'gwp_queued', 'gwp_qskip', 'gwp_qfull' ), $redirect ) );
	}

	public static function bulk_notice() {
		if ( ! isset( $_GET['gwp_queued'] ) ) { // phpcs:ignore
			return;
		}
		$n = (int) $_GET['gwp_queued']; // phpcs:ignore
		$s = (int) ( $_GET['gwp_qskip'] ?? 0 ); // phpcs:ignore
		$msg = $n . ' artikel masuk antrian (waktu acak hari ini).';
		if ( $s ) {
			$msg .= ' ' . $s . ' dilewati (bukan draft/pending atau tidak diizinkan).';
		}
		$f = (int) ( $_GET['gwp_qfull'] ?? 0 ); // phpcs:ignore
		if ( $f ) {
			$msg .= ' ' . $f . ' tidak dijadwalkan karena waktu hari ini sudah habis.';
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . ' <a href="' . esc_url( admin_url( 'edit.php?post_status=future' ) ) . '">Lihat jadwal</a></p></div>';
	}
}
