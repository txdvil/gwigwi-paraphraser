<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draft siap: catatan draft yang selesai ditulis di latar belakang (Ide Artikel / Content Planner),
 * notifikasi di semua halaman admin (lewat WordPress Heartbeat + saat halaman dimuat), notifikasi browser,
 * dan angka di menu "Ide Artikel".
 */
class GWP_Ready {

	const OPT = 'gwp_wr_ready';
	const CAP = 'manage_options';

	public static function init() {
		add_filter( 'heartbeat_received', array( __CLASS__, 'heartbeat' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_gwp_ready_seen', array( __CLASS__, 'ajax_seen' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
	}

	private static function all() {
		$a = get_option( self::OPT, array() );
		return is_array( $a ) ? $a : array();
	}

	private static function save( $a ) {
		update_option( self::OPT, array_slice( $a, 0, 60, true ), false );
	}

	/** Catat draft baru (dipanggil setelah draft dibuat). */
	public static function add( $pid, $title, $cek = 0, $todo = 0, $note = '', $source = 'ide' ) {
		$a = self::all();
		unset( $a[ (int) $pid ] );
		$a = array(
			(int) $pid => array(
				'pid'     => (int) $pid,
				'title'   => (string) $title,
				'time'    => time(),
				'cek'     => (int) $cek,
				'todo'    => (int) $todo,
				'note'    => mb_substr( (string) $note, 0, 600 ),
				'seen'    => 0,
				'toasted' => 0,
				'src'     => (string) $source,
			),
		) + $a;
		self::save( $a );
	}

	/** Draft yang sudah terbit / dibuang keluar dari daftar. */
	public static function on_status( $new, $old, $post ) {
		if ( in_array( $new, array( 'publish', 'future', 'trash' ), true ) ) {
			$a = self::all();
			if ( isset( $a[ $post->ID ] ) ) {
				unset( $a[ $post->ID ] );
				self::save( $a );
			}
		}
	}

	/** Daftar untuk tab "Draft siap": hanya draft yang masih ada dan belum terbit. */
	public static function rows() {
		$a       = self::all();
		$out     = array();
		$changed = false;
		foreach ( $a as $pid => $r ) {
			global $wpdb;
			$st = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $pid ) ); // phpcs:ignore -- langsung dari DB, bukan cache
			if ( ! $st || in_array( $st, array( 'publish', 'future', 'trash' ), true ) ) { // terbit/terjadwal/dibuang
				unset( $a[ $pid ] );
				$changed = true;
				continue;
			}
			$dup = self::published_twin( (int) $pid );
			$out[] = array(
				'pid'      => (int) $pid,
				'title'    => html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ),
				'time'     => wp_date( 'j M Y H:i', (int) $r['time'] ),
				'ago'      => human_time_diff( (int) $r['time'], time() ) . ' lalu',
				'cek'      => (int) $r['cek'],
				'todo'     => (int) $r['todo'],
				'note'     => (string) $r['note'],
				'seen'     => ! empty( $r['seen'] ),
				'status'   => $st,
				'edit_url' => get_edit_post_link( $pid, 'raw' ),
				'view_url' => get_preview_post_link( $pid ),
				'thumb'    => (string) get_the_post_thumbnail_url( $pid, 'thumbnail' ),
				'src'      => (string) ( $r['src'] ?? ( get_post_meta( $pid, '_gwp_server_saved', true ) ? 'rilis' : 'ide' ) ),
				'dup'      => $dup,
			);
		}
		if ( $changed ) {
			self::save( $a );
		}
		return $out;
	}

	/**
	 * Artikel lain yang sudah terbit/terjadwal untuk sumber yang sama (mis. rilis RSS yang sama diproses dua kali),
	 * sehingga draft ini kemungkinan duplikat. @return array|null [title, url, status]
	 */
	public static function published_twin( $pid ) {
		global $wpdb;
		$src   = (string) get_post_meta( $pid, '_gwp_src_subject', true );
		$title = (string) get_post_field( 'post_title', $pid, 'raw' );
		$ids   = array();
		// 1) Rilis Kotak Masuk yang sama (judul rilis asli).
		if ( '' !== trim( $src ) ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_gwp_src_subject' WHERE m.meta_value = %s AND p.ID <> %d AND p.post_status IN ('publish','future') LIMIT 1", $src, $pid ) ); // phpcs:ignore
		}
		// 2) Judul persis sama.
		if ( ! $ids && '' !== trim( $title ) ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_title = %s AND ID <> %d AND post_status IN ('publish','future') LIMIT 1", $title, $pid ) ); // phpcs:ignore
		}
		// 3) Judul sangat mirip (nama/angka yang sama) dan terbit tak lama setelah draft dibuat:
		//    rilis yang sama diparafrase ulang lalu diterbitkan sebagai post lain, judulnya sudah diedit.
		if ( ! $ids && '' !== trim( $title ) ) {
			$mine = self::tokens( $title );
			if ( count( $mine ) >= 3 ) {
				$from = gmdate( 'Y-m-d H:i:s', strtotime( get_post_field( 'post_date_gmt', $pid ) . ' UTC' ) - 2 * DAY_IN_SECONDS );
				$cand = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'post' AND ID <> %d AND post_status IN ('publish','future') AND post_date_gmt >= %s ORDER BY post_date_gmt ASC LIMIT 300", $pid, $from ) ); // phpcs:ignore
				$best = 0;
				$bsc  = 0;
				$toks = array();
				$df   = array(); // seberapa umum sebuah kata di judul-judul terbaru (kata umum tidak dihitung sebagai bukti)
				foreach ( $cand as $c ) {
					$toks[ $c->ID ] = self::tokens( $c->post_title );
					foreach ( $toks[ $c->ID ] as $w => $one ) {
						$df[ $w ] = ( $df[ $w ] ?? 0 ) + 1;
					}
				}
				foreach ( $cand as $c ) {
					$th    = $toks[ $c->ID ];
					$inter = array_intersect_key( $mine, $th );
					$rare  = array_filter( array_keys( $inter ), function ( $w ) use ( $df ) {
						return ( $df[ $w ] ?? 0 ) <= 3 && ! preg_match( '/^\d{1,4}$/', $w );
					} );
					if ( count( $inter ) < 2 || count( $rare ) < 2 ) {
						continue;
					}
					$sc = count( $inter ) / max( 1, min( count( $mine ), count( $th ) ) );
					if ( $sc > $bsc ) {
						$bsc  = $sc;
						$best = (int) $c->ID;
					}
				}
				if ( $best && $bsc >= 0.6 ) {
					$ids = array( $best );
				}
			}
		}
		if ( ! $ids ) {
			return null;
		}
		$t = (int) $ids[0];
		return array(
			'title'  => html_entity_decode( get_the_title( $t ), ENT_QUOTES, 'UTF-8' ),
			'url'    => get_permalink( $t ),
			'status' => 'future' === get_post_status( $t ) ? 'terjadwal' : 'terbit',
		);
	}

	/** Kata bermakna dari judul (tanpa kata umum), untuk membandingkan judul. */
	private static function tokens( $s ) {
		static $stop = null;
		if ( null === $stop ) {
			$stop = array_flip( explode( ' ', 'dan yang di ke dari untuk dengan ini itu ada akan juga pada dalam atau jadi bisa lebih baru resmi kini sudah telah hingga serta the of and a an to in for on with new is are at by' ) );
		}
		$s   = remove_accents( mb_strtolower( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) ) );
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', $s ) as $w ) {
			if ( mb_strlen( $w ) >= 2 && ! isset( $stop[ $w ] ) ) {
				$out[ $w ] = 1;
			}
		}
		return $out;
	}

	/** Keluarkan draft dari daftar "Draft siap" tanpa menghapus draft-nya. */
	public static function hide( $pid ) {
		$a = self::all();
		if ( isset( $a[ $pid ] ) ) {
			unset( $a[ $pid ] );
			update_option( self::OPT, $a, false );
		}
	}

	public static function unseen() {
		$n = 0;
		foreach ( self::all() as $r ) {
			if ( empty( $r['seen'] ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** Angka untuk label menu. */
	public static function badge() {
		$n = self::unseen();
		return $n ? ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . $n . '</span></span>' : '';
	}

	public static function mark_seen( $pids = null ) {
		$a = self::all();
		foreach ( $a as $pid => $r ) {
			if ( null === $pids || in_array( (int) $pid, (array) $pids, true ) ) {
				$a[ $pid ]['seen']    = 1;
				$a[ $pid ]['toasted'] = 1;
			}
		}
		self::save( $a );
	}

	public static function ajax_seen() {
		check_ajax_referer( 'gwp_ready', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array(), 403 );
		}
		$pid = isset( $_POST['pid'] ) ? (int) $_POST['pid'] : 0; // phpcs:ignore
		self::mark_seen( $pid ? array( $pid ) : null );
		wp_send_json_success( array( 'unseen' => self::unseen() ) );
	}

	/** Draft baru yang belum pernah diberitahukan; langsung ditandai agar tidak muncul dua kali. */
	private static function pop_new() {
		$a   = self::all();
		$new = array();
		foreach ( $a as $pid => $r ) {
			if ( empty( $r['toasted'] ) && empty( $r['seen'] ) ) {
				$st = get_post_status( $pid );
				if ( $st && ! in_array( $st, array( 'publish', 'trash' ), true ) ) {
					$new[] = array(
						'pid'      => (int) $pid,
						'title'    => html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ),
						'cek'      => (int) $r['cek'],
						'edit_url' => get_edit_post_link( $pid, 'raw' ),
					);
				}
				$a[ $pid ]['toasted'] = 1;
			}
		}
		if ( $new ) {
			self::save( $a );
		}
		return $new;
	}

	public static function heartbeat( $response, $data ) {
		if ( ! empty( $data['gwp_ready'] ) && current_user_can( self::CAP ) ) {
			$new = self::pop_new();
			if ( $new ) {
				$response['gwp_ready'] = array( 'items' => $new, 'unseen' => self::unseen() );
			}
		}
		return $response;
	}

	public static function enqueue() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		wp_enqueue_script( 'heartbeat' );
		$init = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'gwp_ready' ),
			'ideas'   => admin_url( 'admin.php?page=gwp-ideas&tab=ready' ),
			'onIdeas' => isset( $_GET['page'] ) && 'gwp-ideas' === $_GET['page'], // phpcs:ignore
			'items'   => self::pop_new(), // draft yang selesai saat tidak ada halaman admin terbuka
		);
		wp_add_inline_script( 'heartbeat', 'window.GWPReady=' . wp_json_encode( $init ) . ';' . self::js(), 'after' );
		wp_add_inline_style( 'common', self::css() );
	}

	private static function css() {
		return '#gwp-ready-toasts{position:fixed;right:20px;bottom:20px;z-index:100000;display:flex;flex-direction:column;gap:8px;max-width:380px}'
			. '.gwp-ready-toast{background:#fff;border-left:4px solid #00a32a;box-shadow:0 4px 18px rgba(0,0,0,.18);border-radius:4px;padding:12px 34px 12px 14px;position:relative;font-size:13px;line-height:1.45}'
			. '.gwp-ready-toast strong{display:block;margin-bottom:4px}.gwp-ready-toast .gwp-ready-x{position:absolute;right:8px;top:6px;border:0;background:none;font-size:18px;cursor:pointer;color:#888}'
			. '.gwp-ready-toast .button{margin-top:8px;margin-right:6px}';
	}

	private static function js() {
		return <<<'JS'
(function ($) {
	if (!window.GWPReady || !$) { return; }
	var R = window.GWPReady;
	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
	function box() {
		var $b = $('#gwp-ready-toasts');
		if (!$b.length) { $b = $('<div id="gwp-ready-toasts" role="status" aria-live="polite"></div>').appendTo('body'); }
		return $b;
	}
	function badge(n) {
		var $a = $('#adminmenu a[href$="page=gwp-ideas"]');
		$a.find('.awaiting-mod').remove();
		if (n > 0) { $a.append(' <span class="awaiting-mod count-' + n + '"><span class="pending-count">' + n + '</span></span>'); }
	}
	function browserNotify(it) {
		if (!('Notification' in window) || Notification.permission !== 'granted' || !document.hidden) { return; }
		try {
			var n = new Notification('Draft siap', { body: it.title, tag: 'gwp-ready-' + it.pid });
			n.onclick = function () { window.focus(); window.location.href = it.edit_url; };
		} catch (e) {}
	}
	function toast(it) {
		browserNotify(it);
		if (R.onIdeas && !document.hidden) { return; } // halaman Ide Artikel sudah menampilkan sendiri
		var $t = $('<div class="gwp-ready-toast">').html(
			'<strong>✓ Draft siap</strong>' + esc(it.title) +
			(it.cek ? '<br><span style="color:#996800">' + it.cek + ' penanda [CEK] perlu dicek.</span>' : '') +
			'<br><a class="button button-primary button-small" href="' + esc(it.edit_url) + '">Buka draft</a>' +
			'<a class="button button-small" href="' + esc(R.ideas) + '">Semua draft siap</a>' +
			'<button type="button" class="gwp-ready-x" aria-label="Tutup">×</button>');
		$t.on('click', '.gwp-ready-x', function () { $t.remove(); });
		box().append($t);
	}
	window.GWPReadyShow = function (items, unseen) {
		(items || []).forEach(toast);
		if (typeof unseen === 'number') { badge(unseen); }
	};
	$(function () { (R.items || []).forEach(toast); });
	$(document).on('heartbeat-send', function (e, data) { data.gwp_ready = 1; });
	$(document).on('heartbeat-tick', function (e, data) {
		if (data && data.gwp_ready) { window.GWPReadyShow(data.gwp_ready.items, data.gwp_ready.unseen); }
	});
})(window.jQuery);
JS;
	}
}
