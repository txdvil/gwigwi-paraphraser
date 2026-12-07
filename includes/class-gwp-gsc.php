<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Peluang SEO dari Google Search Console (service account, akses baca saja).
 *   - Hampir halaman 1 (posisi 8–20)        → Perbarui artikel (saran AI)
 *   - CTR rendah di posisi atas (1–7)        → Saran judul SEO & meta description
 *   - Kata kunci tanpa artikel khusus        → Jadikan ide (masuk ke Ide Artikel)
 *   - Traffic turun (28 hari vs sebelumnya)  → Perbarui artikel (dengan cek fakta di web)
 *   - Kanibalisasi (1 kata kunci, ≥2 artikel)
 */
class GWP_Gsc {

	const CAP      = 'manage_options';
	const OPT_KEY  = 'gwp_gsc_key';
	const OPT_SITE = 'gwp_gsc_site';
	const OPT_DATA = 'gwp_gsc_data';
	const OPT_HIDE = 'gwp_gsc_hidden'; // peluang yang ditandai selesai / dihapus.
	const HIDE_DAYS = array( 'done' => 30, 'dismiss' => 90 );
	const SCOPE    = 'https://www.googleapis.com/auth/webmasters.readonly';
	const API      = 'https://www.googleapis.com/webmasters/v3/';
	const MIN_IMPR = 30; // impresi minimum per 28 hari agar dianggap peluang.

	public static function init() {
		$a = array( 'save_key', 'forget_key', 'sites', 'set_site', 'refresh', 'poll', 'idea', 'suggest', 'apply', 'hide', 'unhide', 'ideas' );
		foreach ( $a as $x ) {
			add_action( 'wp_ajax_gwp_gsc_' . $x, array( __CLASS__, 'ajax_' . $x ) );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/* ---------- Kredensial & token ---------- */

	public static function key() {
		$k = get_option( self::OPT_KEY );
		return ( is_array( $k ) && ! empty( $k['client_email'] ) && ! empty( $k['private_key'] ) ) ? $k : null;
	}

	public static function site() {
		return (string) get_option( self::OPT_SITE, '' );
	}

	/** Token akses OAuth dari service account (JWT RS256), disimpan ±50 menit. */
	public static function token( $fresh = false ) {
		$k = self::key();
		if ( ! $k ) {
			return new WP_Error( 'gwp_gsc', 'Kunci service account belum diupload.' );
		}
		$cached = get_transient( 'gwp_gsc_token' );
		if ( $cached && ! $fresh ) {
			return $cached;
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'gwp_gsc', 'Ekstensi PHP OpenSSL tidak aktif di server.' );
		}
		$b64  = function ( $s ) {
			return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore
		};
		$now  = time();
		$aud  = ! empty( $k['token_uri'] ) ? $k['token_uri'] : 'https://oauth2.googleapis.com/token';
		$head = $b64( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$body = $b64( wp_json_encode( array(
			'iss'   => $k['client_email'],
			'scope' => self::SCOPE,
			'aud'   => $aud,
			'iat'   => $now - 30,
			'exp'   => $now + 3300,
		) ) );
		$pkey = openssl_pkey_get_private( $k['private_key'] );
		if ( ! $pkey ) {
			return new WP_Error( 'gwp_gsc', 'Private key di file JSON tidak bisa dibaca.' );
		}
		$sig = '';
		if ( ! openssl_sign( $head . '.' . $body, $sig, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'gwp_gsc', 'Gagal menandatangani token (OpenSSL).' );
		}
		$res = wp_remote_post( $aud, array(
			'timeout' => 30,
			'body'    => array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $head . '.' . $body . '.' . $b64( $sig ),
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_gsc', 'Gagal menghubungi Google: ' . $res->get_error_message() );
		}
		$d = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $d['access_token'] ) ) {
			$msg = $d['error_description'] ?? ( $d['error'] ?? 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
			if ( false !== stripos( (string) $msg, 'jwt' ) || 'invalid_grant' === ( $d['error'] ?? '' ) ) {
				$msg .= ' (Kunci mungkin sudah dihapus di Google Cloud, atau jam server tidak tepat.)';
			}
			return new WP_Error( 'gwp_gsc', 'Login service account gagal: ' . $msg );
		}
		set_transient( 'gwp_gsc_token', $d['access_token'], max( 300, (int) ( $d['expires_in'] ?? 3600 ) - 600 ) );
		return $d['access_token'];
	}

	/** Panggil Search Console API. */
	public static function api( $method, $path, $body = null ) {
		$tok = self::token();
		if ( is_wp_error( $tok ) ) {
			return $tok;
		}
		for ( $try = 0; $try < 2; $try++ ) {
			$args = array(
				'method'  => $method,
				'timeout' => 90,
				'headers' => array( 'Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json' ),
			);
			if ( null !== $body ) {
				$args['body'] = wp_json_encode( $body );
			}
			$res = wp_remote_request( self::API . $path, $args );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'gwp_gsc', 'Gagal menghubungi Search Console: ' . $res->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$d    = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 401 === $code && ! $try ) {
				$tok = self::token( true ); // token kedaluwarsa: minta baru sekali.
				if ( is_wp_error( $tok ) ) {
					return $tok;
				}
				continue;
			}
			if ( 200 !== $code ) {
				$msg = $d['error']['message'] ?? ( 'HTTP ' . $code );
				if ( 403 === $code ) {
					$msg .= ' (Pastikan email service account sudah ditambahkan sebagai pengguna di properti Search Console ini, dan Search Console API sudah diaktifkan di Google Cloud.)';
				}
				return new WP_Error( 'gwp_gsc', 'Search Console: ' . $msg );
			}
			return is_array( $d ) ? $d : array();
		}
		return new WP_Error( 'gwp_gsc', 'Search Console: token ditolak.' );
	}

	/** Properti yang bisa diakses service account. */
	public static function sites() {
		$d = self::api( 'GET', 'sites' );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$out = array();
		foreach ( (array) ( $d['siteEntry'] ?? array() ) as $s ) {
			if ( 'siteUnverifiedUser' !== ( $s['permissionLevel'] ?? '' ) ) {
				$out[] = array( 'url' => $s['siteUrl'], 'perm' => $s['permissionLevel'] ?? '' );
			}
		}
		return $out;
	}

	/** Pilih properti yang cocok dengan situs ini (Domain diutamakan). */
	public static function guess_site( $sites ) {
		$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$best = '';
		foreach ( $sites as $s ) {
			$u = $s['url'];
			if ( 'sc-domain:' . $host === $u ) {
				return $u;
			}
			$h = preg_replace( '/^www\./i', '', (string) wp_parse_url( $u, PHP_URL_HOST ) );
			if ( $h === $host && ( ! $best || 0 === strpos( $u, 'https' ) ) ) {
				$best = $u;
			}
		}
		return $best ? $best : ( $sites[0]['url'] ?? '' );
	}

	/* ---------- Pengambilan & analisis data ---------- */

	public static function query( $site, $start, $end, $dims, $limit = 25000, $pages = 1, $extra = array() ) {
		$rows = array();
		for ( $p = 0; $p < $pages; $p++ ) {
			$d = self::api( 'POST', 'sites/' . rawurlencode( $site ) . '/searchAnalytics/query', array_merge( array(
				'startDate'  => $start,
				'endDate'    => $end,
				'dimensions' => $dims,
				'rowLimit'   => $limit,
				'startRow'   => $p * $limit,
				'type'       => 'web',
			), $extra ) );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			$batch = (array) ( $d['rows'] ?? array() );
			$rows  = array_merge( $rows, $batch );
			if ( count( $batch ) < $limit ) {
				break;
			}
		}
		return $rows;
	}

	/** CTR wajar per posisi (perkiraan umum hasil organik). */
	public static function expected_ctr( $pos ) {
		$c = array( 1 => 0.28, 2 => 0.16, 3 => 0.11, 4 => 0.08, 5 => 0.06, 6 => 0.05, 7 => 0.04, 8 => 0.03, 9 => 0.025, 10 => 0.02 );
		$p = max( 1, (int) round( $pos ) );
		return $c[ $p ] ?? 0.01;
	}

	private static $pid_cache = array();

	/** URL dari Search Console → ID artikel (0 bila bukan post). */
	public static function post_id( $url ) {
		// Buang #fragmen dan parameter pelacak (utm_*, fbclid…), tapi pertahankan ?p=123 untuk permalink default.
		$u = preg_replace( '/#.*$/', '', (string) $url );
		if ( false !== strpos( $u, '?' ) ) {
			$u = remove_query_arg( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid', 'amp' ), $u );
			$u = rtrim( $u, '?' );
		}
		if ( isset( self::$pid_cache[ $u ] ) ) {
			return self::$pid_cache[ $u ];
		}
		$id = (int) url_to_postid( $u );
		if ( ! $id ) {
			$id = (int) url_to_postid( preg_replace( '#/amp/?$#', '/', $u ) );
		}
		if ( $id && 'post' !== get_post_type( $id ) ) {
			$id = 0;
		}
		self::$pid_cache[ $u ] = $id;
		return $id;
	}

	/** Kata penting dari teks (untuk mengukur kecocokan kata kunci dengan judul). */
	public static function words( $s ) {
		$stop = array( 'yang', 'dan', 'di', 'ke', 'dari', 'untuk', 'dengan', 'ini', 'itu', 'apa', 'cara', 'the', 'of', 'a', 'to', 'in', 'is', 'how', 'what', 'vs', 'atau', 'adalah', 'apakah', 'kapan', 'berapa', 'gimana' );
		$out  = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( (string) $s ) ) as $w ) {
			if ( ( mb_strlen( $w ) >= 2 || ctype_digit( $w ) ) && ! in_array( $w, $stop, true ) ) {
				$out[ $w ] = 1;
			}
		}
		return array_map( 'strval', array_keys( $out ) ); // kunci angka ("3") menjadi int di PHP.
	}

	public static function coverage( $query, $title ) {
		$q = self::words( $query );
		if ( ! $q ) {
			return 1;
		}
		$t     = mb_strtolower( (string) $title );
		$tw    = self::words( $title );
		$hit   = 0;
		$numok = true;
		foreach ( $q as $w ) {
			if ( ctype_digit( $w ) ) {
				// Angka harus sama persis (season 3 ≠ season 2, 2026 ≠ 2024).
				if ( in_array( $w, $tw, true ) ) {
					$hit++;
				} else {
					$numok = false;
				}
			} elseif ( false !== mb_strpos( $t, $w ) ) {
				$hit++;
			}
		}
		$score = $hit / count( $q );
		return $numok ? $score : min( $score, 0.49 );
	}

	public static function guess_format( $q ) {
		$q = mb_strtolower( $q );
		if ( preg_match( '/\bvs\.?\b|\bversus\b|\batau\b.*\b(mana|lebih)\b|\bperbandingan\b|\bbeda\b|\bperbedaan\b/u', $q ) ) {
			return 'perbandingan';
		}
		if ( preg_match( '/^(apa itu|apa arti|arti|pengertian|siapa)\b|\badalah\b|\bwhat is\b|\bartinya\b/u', $q ) ) {
			return 'explainer';
		}
		if ( preg_match( '/\b(terbaik|rekomendasi|daftar|top|best|terbaru|murah|populer|wajib)\b|^\d+\s/u', $q ) ) {
			return 'listicle';
		}
		if ( preg_match( '/\b(cara|tips|trik|how to|tutorial|langkah|agar|supaya|biar)\b/u', $q ) ) {
			return 'tips';
		}
		return 'panduan';
	}

	/** Ambil data 28 hari terakhir + 28 hari sebelumnya, lalu hitung peluang. */
	public static function refresh() {
		$site = self::site();
		if ( ! $site ) {
			return new WP_Error( 'gwp_gsc', 'Pilih properti Search Console dulu.' );
		}
		// Data Search Console baru lengkap ±3 hari kemudian; tanggal memakai waktu Pasifik.
		$tz    = new DateTimeZone( 'America/Los_Angeles' );
		$end   = new DateTimeImmutable( '-3 days', $tz );
		$a_end = $end->format( 'Y-m-d' );
		$a_st  = $end->modify( '-27 days' )->format( 'Y-m-d' );
		$b_end = $end->modify( '-28 days' )->format( 'Y-m-d' );
		$b_st  = $end->modify( '-55 days' )->format( 'Y-m-d' );

		$qp = self::query( $site, $a_st, $a_end, array( 'query', 'page' ), 25000, 2 );
		if ( is_wp_error( $qp ) ) {
			return $qp;
		}
		$pa = self::query( $site, $a_st, $a_end, array( 'page' ), 5000 );
		if ( is_wp_error( $pa ) ) {
			return $pa;
		}
		$pb = self::query( $site, $b_st, $b_end, array( 'page' ), 5000 );
		if ( is_wp_error( $pb ) ) {
			return $pb;
		}

		// Data 7 hari terakhir (termasuk data segar) vs 7 hari sebelumnya → kata kunci yang sedang naik.
		$now   = new DateTimeImmutable( '-1 day', $tz );
		$r_end = $now->format( 'Y-m-d' );
		$r_st  = $now->modify( '-6 days' )->format( 'Y-m-d' );
		$p_end = $now->modify( '-7 days' )->format( 'Y-m-d' );
		$p_st  = $now->modify( '-13 days' )->format( 'Y-m-d' );
		$rn    = self::query( $site, $r_st, $r_end, array( 'query', 'page' ), 25000, 1, array( 'dataState' => 'all' ) );
		$rp    = is_wp_error( $rn ) ? $rn : self::query( $site, $p_st, $p_end, array( 'query' ), 25000, 1, array( 'dataState' => 'all' ) );

		$brand = mb_strtolower( GWP_Settings::brand() );
		$min   = self::MIN_IMPR;

		// --- Kelompokkan per kata kunci dan per artikel ---
		$by_q    = array();
		$by_post = array();
		foreach ( $qp as $r ) {
			$q    = (string) ( $r['keys'][0] ?? '' );
			$url  = (string) ( $r['keys'][1] ?? '' );
			$imp  = (int) ( $r['impressions'] ?? 0 );
			$clk  = (int) ( $r['clicks'] ?? 0 );
			$pos  = (float) ( $r['position'] ?? 0 );
			$ctr  = (float) ( $r['ctr'] ?? 0 );
			if ( '' === $q || ( $brand && false !== mb_strpos( mb_strtolower( $q ), $brand ) ) ) {
				continue; // kata kunci merek sendiri bukan peluang konten.
			}
			$pid = self::post_id( $url );
			$row = array( 'q' => $q, 'url' => $url, 'pid' => $pid, 'imp' => $imp, 'clk' => $clk, 'pos' => round( $pos, 1 ), 'ctr' => $ctr );
			$by_q[ $q ][] = $row;
			if ( $pid ) {
				$by_post[ $pid ][] = $row;
			}
		}

		$post_info = function ( $pid ) {
			return array(
				'pid'   => $pid,
				'title' => html_entity_decode( get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' ),
				'url'   => get_permalink( $pid ),
				'edit'  => get_edit_post_link( $pid, 'raw' ),
				'date'  => get_the_modified_date( 'j M Y', $pid ),
			);
		};
		$top_q = function ( $rows, $n = 6 ) {
			usort( $rows, function ( $a, $b ) {
				return $b['imp'] <=> $a['imp'];
			} );
			return array_map( function ( $r ) {
				return array( 'q' => $r['q'], 'imp' => $r['imp'], 'clk' => $r['clk'], 'pos' => $r['pos'], 'ctr' => round( $r['ctr'] * 100, 1 ) );
			}, array_slice( $rows, 0, $n ) );
		};

		// 1) Hampir halaman 1.
		$striking = array();
		foreach ( $by_post as $pid => $rows ) {
			$hit = array_filter( $rows, function ( $r ) use ( $min ) {
				return $r['pos'] >= 8 && $r['pos'] <= 20 && $r['imp'] >= $min;
			} );
			if ( ! $hit ) {
				continue;
			}
			$gain = 0;
			$imp  = 0;
			foreach ( $hit as $r ) {
				$gain += $r['imp'] * max( 0, self::expected_ctr( 4 ) - $r['ctr'] );
				$imp  += $r['imp'];
			}
			$striking[] = $post_info( $pid ) + array( 'imp' => $imp, 'gain' => (int) round( $gain ), 'queries' => $top_q( $hit ) );
		}

		// 2) CTR rendah di posisi atas.
		$lowctr = array();
		foreach ( $by_post as $pid => $rows ) {
			$hit = array_filter( $rows, function ( $r ) {
				return $r['pos'] <= 7 && $r['imp'] >= 100 && $r['ctr'] < self::expected_ctr( $r['pos'] ) * 0.5;
			} );
			if ( ! $hit ) {
				continue;
			}
			$gain = 0;
			$imp  = 0;
			foreach ( $hit as $r ) {
				$gain += $r['imp'] * ( self::expected_ctr( $r['pos'] ) - $r['ctr'] );
				$imp  += $r['imp'];
			}
			$lowctr[] = $post_info( $pid ) + array( 'imp' => $imp, 'gain' => (int) round( $gain ), 'queries' => $top_q( $hit ), 'seo_title' => self::seo_title( $pid ), 'meta' => self::meta_desc( $pid ) );
		}

		// 3) Kata kunci tanpa artikel khusus → ide baru. 5) Kanibalisasi.
		$ideas_kw = array();
		foreach ( GWP_Writer::done() as $k => $pid ) {
			$ideas_kw[ $k ] = 'done';
		}
		foreach ( GWP_Writer::all() as $iid => $it ) {
			if ( ! empty( $it['kw'] ) ) {
				$ideas_kw[ mb_strtolower( $it['kw'] ) ] = $iid;
			}
		}
		$gap      = array();
		$cannibal = array();
		foreach ( $by_q as $q => $rows ) {
			$imp = array_sum( wp_list_pluck( $rows, 'imp' ) );
			if ( $imp < $min ) {
				continue;
			}
			usort( $rows, function ( $a, $b ) {
				return $b['imp'] <=> $a['imp'];
			} );
			$best  = $rows[0];
			$wpos  = 0;
			foreach ( $rows as $r ) {
				$wpos += $r['pos'] * $r['imp'];
			}
			$wpos  = round( $wpos / max( 1, $imp ), 1 );
			$title = $best['pid'] ? get_post_field( 'post_title', $best['pid'] ) : '';
			$cov   = $best['pid'] ? self::coverage( $q, $title ) : 0;
			if ( $wpos > 10 && $cov < 0.5 ) {
				$gap[] = array(
					'q'        => $q,
					'imp'      => $imp,
					'clk'      => array_sum( wp_list_pluck( $rows, 'clk' ) ),
					'pos'      => $wpos,
					'format'   => self::guess_format( $q ),
					'page'     => $best['pid'] ? html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) : $best['url'],
					'page_url' => $best['url'],
					'idea'     => $ideas_kw[ mb_strtolower( $q ) ] ?? '',
				);
			}
			$big = array_filter( $rows, function ( $r ) use ( $imp ) {
				return $r['pid'] && $r['imp'] >= 0.2 * $imp && $r['pos'] <= 30;
			} );
			if ( count( $big ) >= 2 ) {
				$cannibal[] = array(
					'q'     => $q,
					'imp'   => $imp,
					'pages' => array_values( array_map( function ( $r ) use ( $post_info ) {
						return $post_info( $r['pid'] ) + array( 'imp' => $r['imp'], 'pos' => $r['pos'], 'clk' => $r['clk'] );
					}, array_slice( array_values( $big ), 0, 4 ) ) ),
				);
			}
		}

		// 4) Traffic turun.
		$clk_a = array();
		foreach ( $pa as $r ) {
			$pid = self::post_id( $r['keys'][0] ?? '' );
			if ( $pid ) {
				$clk_a[ $pid ] = ( $clk_a[ $pid ] ?? 0 ) + (int) $r['clicks'];
			}
		}
		$clk_b = array();
		foreach ( $pb as $r ) {
			$pid = self::post_id( $r['keys'][0] ?? '' );
			if ( $pid ) {
				$clk_b[ $pid ] = ( $clk_b[ $pid ] ?? 0 ) + (int) $r['clicks'];
			}
		}
		$decline = array();
		foreach ( $clk_b as $pid => $before ) {
			$after = (int) ( $clk_a[ $pid ] ?? 0 );
			if ( $before >= 20 && $after <= 0.7 * $before ) {
				$decline[] = $post_info( $pid ) + array(
					'before'  => $before,
					'after'   => $after,
					'drop'    => $before - $after,
					'pct'     => (int) round( 100 * ( $after - $before ) / $before ),
					'queries' => $top_q( $by_post[ $pid ] ?? array(), 5 ),
				);
			}
		}

		// 6) Sedang naik.
		$rising = array();
		if ( ! is_wp_error( $rn ) && ! is_wp_error( $rp ) ) {
			$prev = array();
			foreach ( $rp as $r ) {
				$prev[ (string) $r['keys'][0] ] = (int) $r['impressions'];
			}
			$cur = array();
			foreach ( $rn as $r ) {
				$q = (string) ( $r['keys'][0] ?? '' );
				if ( '' === $q || ( $brand && false !== mb_strpos( mb_strtolower( $q ), $brand ) ) ) {
					continue;
				}
				if ( ! isset( $cur[ $q ] ) ) {
					$cur[ $q ] = array( 'imp' => 0, 'clk' => 0, 'pw' => 0, 'best' => null );
				}
				$imp               = (int) $r['impressions'];
				$cur[ $q ]['imp'] += $imp;
				$cur[ $q ]['clk'] += (int) $r['clicks'];
				$cur[ $q ]['pw']  += (float) $r['position'] * $imp;
				if ( ! $cur[ $q ]['best'] || $imp > $cur[ $q ]['best']['imp'] ) {
					$cur[ $q ]['best'] = array( 'url' => (string) $r['keys'][1], 'imp' => $imp );
				}
			}
			foreach ( $cur as $q => $c ) {
				$before = (int) ( $prev[ $q ] ?? 0 );
				if ( $c['imp'] < 15 || ( $before ? $c['imp'] < 2 * $before : $c['imp'] < 20 ) ) {
					continue;
				}
				$pid      = self::post_id( $c['best']['url'] );
				$title    = $pid ? html_entity_decode( get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' ) : $c['best']['url'];
				$rising[] = array(
					'q'        => $q,
					'now'      => $c['imp'],
					'prev'     => $before,
					'growth'   => $before ? (int) round( 100 * ( $c['imp'] - $before ) / $before ) : null,
					'clk'      => $c['clk'],
					'pos'      => round( $c['pw'] / max( 1, $c['imp'] ), 1 ),
					'page'     => $title,
					'page_url' => $c['best']['url'],
					'pid'      => $pid,
					'edit'     => $pid ? get_edit_post_link( $pid, 'raw' ) : '',
					'covered'  => $pid && self::coverage( $q, $title ) >= 0.5,
					'format'   => self::guess_format( $q ),
					'idea'     => $ideas_kw[ mb_strtolower( $q ) ] ?? '',
					'jump'     => $c['imp'] - $before,
				);
			}
		}

		$sort = function ( &$arr, $k ) {
			usort( $arr, function ( $a, $b ) use ( $k ) {
				return $b[ $k ] <=> $a[ $k ];
			} );
		};
		$sort( $striking, 'gain' );
		$sort( $lowctr, 'gain' );
		$sort( $gap, 'imp' );
		$sort( $decline, 'drop' );
		$sort( $cannibal, 'imp' );
		$sort( $rising, 'jump' );

		$tot = array( 'clk' => 0, 'imp' => 0 );
		foreach ( $pa as $r ) {
			$tot['clk'] += (int) $r['clicks'];
			$tot['imp'] += (int) $r['impressions'];
		}
		$data = array(
			'fetched' => time(),
			'site'    => $site,
			'range'   => array( 'a' => array( $a_st, $a_end ), 'b' => array( $b_st, $b_end ), 'r' => array( $r_st, $r_end ), 'p' => array( $p_st, $p_end ) ),
			'totals'  => $tot + array( 'queries' => count( $by_q ), 'rows' => count( $qp ) ),
			'opps'    => array(
				'striking' => array_slice( $striking, 0, 60 ),
				'lowctr'   => array_slice( $lowctr, 0, 60 ),
				'gap'      => array_slice( $gap, 0, 100 ),
				'decline'  => array_slice( $decline, 0, 60 ),
				'cannibal' => array_slice( $cannibal, 0, 40 ),
				'rising'   => array_slice( $rising, 0, 60 ),
			),
		);
		self::annotate_anime( $data );
		update_option( self::OPT_DATA, $data, false );
		return array(
			'counts' => array_map( 'count', $data['opps'] ),
			'totals' => $data['totals'],
		);
	}

	public static function connected() {
		return (bool) ( self::key() && self::site() );
	}

	/**
	 * Kata kunci di Search Console yang mengandung kata-kata topik (90 hari terakhir), per kata kunci.
	 *
	 * @return array|WP_Error [ {q, imp, clk, pos, page, page_url, pid} ] urut impresi
	 */
	public static function related( $seed, $limit = 60 ) {
		if ( ! self::connected() ) {
			return array();
		}
		$words = self::words( $seed );
		usort( $words, function ( $a, $b ) {
			return mb_strlen( $b ) <=> mb_strlen( $a );
		} );
		$words = array_slice( $words, 0, 3 );
		if ( ! $words ) {
			return array();
		}
		$ck  = 'gwp_gsc_rel2_' . md5( self::site() . '|' . implode( ' ', $words ) );
		$hit = get_transient( $ck );
		if ( is_array( $hit ) ) {
			return array_slice( $hit, 0, $limit );
		}
		$tz    = new DateTimeZone( 'America/Los_Angeles' );
		$end   = new DateTimeImmutable( '-3 days', $tz );
		$range = array( $end->modify( '-89 days' )->format( 'Y-m-d' ), $end->format( 'Y-m-d' ) );
		// 1) Semua kata topik harus ada.
		$filters = array();
		foreach ( $words as $w ) {
			$filters[] = array( 'dimension' => 'query', 'operator' => 'contains', 'expression' => $w );
		}
		$rows = self::query( self::site(), $range[0], $range[1], array( 'query', 'page' ), 2000, 1, array(
			'dimensionFilterGroups' => array( array( 'groupType' => 'and', 'filters' => $filters ) ),
		) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		// 2) Hasil sedikit: ambil juga yang memuat sebagian kata (minimal separuh kata topik).
		if ( count( $words ) > 1 && count( array_unique( array_map( function ( $r ) {
			return $r['keys'][0];
		}, $rows ) ) ) < 15 ) {
			$more = self::query( self::site(), $range[0], $range[1], array( 'query', 'page' ), 5000, 1, array(
				'dimensionFilterGroups' => array( array( 'filters' => array( array( 'dimension' => 'query', 'operator' => 'includingRegex', 'expression' => '(?i)(' . implode( '|', array_map( 'preg_quote', $words ) ) . ')' ) ) ) ),
			) );
			if ( ! is_wp_error( $more ) ) {
				$seen = array();
				foreach ( $rows as $r ) {
					$seen[ $r['keys'][0] . '|' . $r['keys'][1] ] = 1;
				}
				foreach ( $more as $r ) {
					if ( ! isset( $seen[ $r['keys'][0] . '|' . $r['keys'][1] ] ) && self::coverage( implode( ' ', $words ), $r['keys'][0] ) >= 0.5 ) {
						$rows[] = $r;
					}
				}
			}
		}
		$by = array();
		foreach ( $rows as $r ) {
			$q   = (string) $r['keys'][0];
			$imp = (int) $r['impressions'];
			if ( ! isset( $by[ $q ] ) ) {
				$by[ $q ] = array( 'q' => $q, 'imp' => 0, 'clk' => 0, 'pw' => 0, 'best' => '', 'bimp' => -1 );
			}
			$by[ $q ]['imp'] += $imp;
			$by[ $q ]['clk'] += (int) $r['clicks'];
			$by[ $q ]['pw']  += (float) $r['position'] * $imp;
			if ( $imp > $by[ $q ]['bimp'] ) {
				$by[ $q ]['bimp'] = $imp;
				$by[ $q ]['best'] = (string) $r['keys'][1];
			}
		}
		$out = array();
		foreach ( $by as $q => $b ) {
			$pid   = self::post_id( $b['best'] );
			$out[] = array(
				'q'        => $q,
				'imp'      => $b['imp'],
				'clk'      => $b['clk'],
				'pos'      => round( $b['pw'] / max( 1, $b['imp'] ), 1 ),
				'page'     => $pid ? html_entity_decode( get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' ) : $b['best'],
				'page_url' => $b['best'],
				'pid'      => $pid,
			);
		}
		$topic = implode( ' ', $words );
		foreach ( $out as &$o ) {
			$o['match'] = round( self::coverage( $topic, $o['q'] ), 2 );
		}
		unset( $o );
		usort( $out, function ( $a, $b ) {
			return array( $b['match'], $b['imp'] ) <=> array( $a['match'], $a['imp'] );
		} );
		$out = array_slice( $out, 0, 200 );
		set_transient( $ck, $out, 6 * HOUR_IN_SECONDS );
		return array_slice( $out, 0, $limit );
	}

	/** Data peluang tersimpan; diambil ulang bila belum ada / lebih dari 3 hari. */
	public static function fresh_data() {
		$d = get_option( self::OPT_DATA );
		if ( ! is_array( $d ) || ( time() - (int) ( $d['fetched'] ?? 0 ) ) > 3 * DAY_IN_SECONDS || ! isset( $d['opps']['rising'] ) ) {
			$r = self::refresh();
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$d = get_option( self::OPT_DATA );
		}
		return $d;
	}

	/* ---------- SEO title / meta ---------- */

	private static function rank_math() {
		return class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' );
	}

	public static function seo_title( $pid ) {
		$t = (string) get_post_meta( $pid, self::rank_math() ? 'rank_math_title' : '_yoast_wpseo_title', true );
		return $t;
	}

	public static function meta_desc( $pid ) {
		$d = (string) get_post_meta( $pid, self::rank_math() ? 'rank_math_description' : '_yoast_wpseo_metadesc', true );
		return $d ? $d : (string) get_post_meta( $pid, '_gwp_meta_description', true );
	}

	/* ---------- Halaman ---------- */

	public static function assets( $hook ) {
		if ( empty( GWP_Admin_Menu::$hooks['seo'] ) || $hook !== GWP_Admin_Menu::$hooks['seo'] ) {
			return;
		}
		wp_enqueue_style( 'gwp-writer', GWP_URL . 'assets/css/writer.css', array(), GWP_VERSION );
		wp_enqueue_script( 'gwp-seo', GWP_URL . 'assets/js/seo.js', array( 'jquery' ), GWP_VERSION, true );
		$data = get_option( self::OPT_DATA );
		// Saran AI yang pernah dibuat tetap tampil setelah halaman dimuat ulang.
		if ( is_array( $data ) ) {
			foreach ( array( 'striking', 'lowctr', 'decline' ) as $t ) {
				foreach ( $data['opps'][ $t ] as &$o ) {
					$sg = get_post_meta( $o['pid'], '_gwp_gsc_suggest', true );
					if ( $sg ) {
						$o['sugg'] = $sg;
					}
					$o['ideas'] = self::ideas_info( $o['pid'] );
				}
				unset( $o );
			}
		}
		if ( is_array( $data ) ) {
			self::annotate_anime( $data );
		}
		wp_localize_script( 'gwp-seo', 'GWPS', array(
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'gwp_gsc' ),
			'data'     => is_array( $data ) ? $data : null,
			'fetched'  => is_array( $data ) ? wp_date( 'j M Y H:i', $data['fetched'] ) : '',
			'ideasUrl' => admin_url( 'admin.php?page=gwp-ideas' ),
			'formats'  => GWP_Writer::formats(),
			'rankMath' => self::rank_math(),
			'focus'    => self::focus_row( is_array( $data ) ? $data : null ),
			'hidden'   => (object) self::hidden(),
		) );
	}

	/**
	 * Artikel yang dibuka dari Content Planner ("Saran di Peluang SEO", ?pid=…): tampil di tab sendiri
	 * walau tidak masuk daftar peluang, lengkap dengan kata kuncinya bila ada di data Search Console.
	 */
	private static function focus_row( $data ) {
		$pid = isset( $_GET['pid'] ) ? (int) $_GET['pid'] : 0; // phpcs:ignore
		if ( ! $pid || 'post' !== get_post_type( $pid ) ) {
			return null;
		}
		$row = array(
			'pid'     => $pid,
			'title'   => html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ),
			'url'     => get_permalink( $pid ),
			'page'    => get_permalink( $pid ),
			'edit'    => get_edit_post_link( $pid, 'raw' ),
			'date'    => get_the_modified_date( 'j M Y', $pid ),
			'queries' => array(),
			'reason'  => '',
			'kw'      => '',
			'from'    => '',
		);
		// Kata kunci & angka dari daftar peluang yang memuat artikel ini.
		foreach ( array( 'decline', 'striking', 'lowctr' ) as $t ) {
			foreach ( (array) ( $data['opps'][ $t ] ?? array() ) as $o ) {
				if ( (int) ( $o['pid'] ?? 0 ) === $pid ) {
					$row         = array_merge( $o, array_intersect_key( $row, array_flip( array( 'reason', 'kw', 'from' ) ) ) );
					$row['from'] = $t;
					break 2;
				}
			}
		}
		$plan = isset( $_GET['plan'] ) ? sanitize_key( wp_unslash( $_GET['plan'] ) ) : ''; // phpcs:ignore
		$p    = class_exists( 'GWP_Planner' ) ? GWP_Planner::get() : array();
		foreach ( (array) ( $p['items'] ?? array() ) as $k => $it ) {
			if ( ( $plan && $k === $plan ) || ( ! $plan && (int) ( $it['update_pid'] ?? 0 ) === $pid ) ) {
				$row['reason'] = (string) ( $it['reason'] ?? '' );
				$row['kw']     = (string) ( $it['kw'] ?? '' );
				break;
			}
		}
		$sg = get_post_meta( $pid, '_gwp_gsc_suggest', true );
		if ( $sg ) {
			$row['sugg'] = $sg;
		}
		$row['ideas'] = self::ideas_info( $pid );
		return $row;
	}

	/** Ide Artikel yang pernah dibuat dari kartu ini (masih ada di daftar). */
	private static function ideas_info( $pid ) {
		$m = get_post_meta( $pid, '_gwp_gsc_ideas', true );
		if ( ! is_array( $m ) || empty( $m['batch'] ) ) {
			return null;
		}
		$left = count( array_filter( GWP_Writer::all(), function ( $r ) use ( $m ) {
			return ( $r['batch'] ?? '' ) === $m['batch'];
		} ) );
		return array( 'count' => $left, 'url' => admin_url( 'admin.php?page=gwp-ideas&batch=' . rawurlencode( $m['batch'] ) ) );
	}

	/* ---------- Selesai / hapus peluang ---------- */

	/** Peluang yang disembunyikan dan belum kedaluwarsa (selesai: 30 hari, dihapus: 90 hari). */
	public static function hidden() {
		$h   = get_option( self::OPT_HIDE, array() );
		$h   = is_array( $h ) ? $h : array();
		$out = array();
		foreach ( $h as $k => $v ) {
			$days = self::HIDE_DAYS[ $v['act'] ?? 'dismiss' ] ?? 90;
			if ( time() - (int) ( $v['time'] ?? 0 ) < $days * DAY_IN_SECONDS ) {
				$out[ $k ] = $v;
			}
		}
		if ( count( $out ) !== count( $h ) ) {
			update_option( self::OPT_HIDE, $out, false );
		}
		return $out;
	}

	public static function ajax_hide() {
		self::guard();
		$key = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ); // phpcs:ignore
		$act = 'done' === ( $_POST['act'] ?? '' ) ? 'done' : 'dismiss'; // phpcs:ignore
		$pid = (int) ( $_POST['pid'] ?? 0 ); // phpcs:ignore
		if ( '' === $key || strlen( $key ) > 300 ) {
			wp_send_json_error( array( 'message' => 'Data tidak valid.' ) );
		}
		$h         = self::hidden();
		$h[ $key ] = array(
			'act'   => $act,
			'time'  => time(),
			'title' => mb_substr( sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ), 0, 200 ), // phpcs:ignore
			'tab'   => sanitize_key( $_POST['tab'] ?? '' ), // phpcs:ignore
		);
		update_option( self::OPT_HIDE, $h, false );
		// Artikel yang ditandai selesai ikut tercatat di Laporan SEO (sebelum vs sesudah).
		if ( 'done' === $act && $pid && 'post' === get_post_type( $pid ) ) {
			update_post_meta( $pid, '_gwp_gsc_done', array( 'value' => 'Ditandai selesai di Peluang SEO', 'time' => time() ) );
		}
		wp_send_json_success( array( 'hidden' => (object) $h ) );
	}

	public static function ajax_unhide() {
		self::guard();
		$key = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ); // phpcs:ignore
		$h   = self::hidden();
		$pid = (int) ( $_POST['pid'] ?? 0 ); // phpcs:ignore
		if ( isset( $h[ $key ] ) && 'done' === $h[ $key ]['act'] && $pid ) {
			delete_post_meta( $pid, '_gwp_gsc_done' );
		}
		unset( $h[ $key ] );
		update_option( self::OPT_HIDE, $h, false );
		wp_send_json_success( array( 'hidden' => (object) $h ) );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		$k = self::key();
		?>
		<div class="wrap gwp-wr gwp-seo">
			<h1>Peluang SEO <span class="gwp-seo-sub">dari Google Search Console</span></h1>
			<p class="description">Kata kunci yang <strong>sudah</strong> membuat artikel <?php echo esc_html( GWP_Settings::brand() ); ?> muncul di Google, lalu dikelompokkan menjadi peluang traffic: artikel yang hampir masuk halaman 1, CTR rendah, kata kunci tanpa artikel khusus, traffic turun, dan kanibalisasi.</p>

			<?php if ( ! $k ) : ?>
				<div class="postbox gwp-seo-setup"><div class="inside">
					<h2>Hubungkan Search Console (sekali saja, ±10 menit)</h2>
					<ol>
						<li>Buka <a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">Google Cloud Console</a>, buat project baru (mis. "GwiGwi SEO").</li>
						<li>Buka <a href="https://console.cloud.google.com/apis/library/searchconsole.googleapis.com" target="_blank" rel="noopener">Google Search Console API</a> → klik <strong>Enable</strong>.</li>
						<li>Buka <a href="https://console.cloud.google.com/iam-admin/serviceaccounts" target="_blank" rel="noopener">IAM &amp; Admin → Service Accounts</a> → <strong>Create service account</strong> (nama bebas, mis. "gwigwi-seo"). Lewati bagian peran/role, klik <strong>Done</strong>.</li>
						<li>Klik service account tadi → tab <strong>Keys</strong> → <strong>Add key → Create new key → JSON</strong>. File JSON terunduh ke komputer Anda.</li>
						<li>Buka file JSON itu dengan Notepad, salin <strong>seluruh isinya</strong>, tempel di kotak bawah ini, lalu klik <strong>Simpan &amp; tes</strong>.</li>
						<li>Plugin akan menampilkan <strong>email service account</strong> (…@….iam.gserviceaccount.com). Tambahkan email itu di <a href="https://search.google.com/search-console/users" target="_blank" rel="noopener">Search Console → Settings → Users and permissions → Add user</a> dengan izin <strong>Restricted</strong> (cukup baca).</li>
					</ol>
					<textarea id="gwp_gsc_json" rows="6" class="large-text code" placeholder='{"type": "service_account", "project_id": "…", "private_key": "-----BEGIN PRIVATE KEY-----…", "client_email": "…@….iam.gserviceaccount.com", …}'></textarea>
					<p><button type="button" class="button button-primary" id="gwp_gsc_save">Simpan &amp; tes</button> <span id="gwp_gsc_setup_status" class="gwp-wr-status"></span></p>
					<p class="description">Kunci disimpan di database WordPress dan hanya dipakai untuk membaca data Search Console. Isinya tidak pernah ditampilkan lagi.</p>
				</div></div>
			<?php else : ?>
				<div class="postbox gwp-seo-conn"><div class="inside">
					<p>
						<strong>Service account:</strong> <code id="gwp_gsc_email"><?php echo esc_html( $k['client_email'] ); ?></code>
						<button type="button" class="button-link" id="gwp_gsc_copy">Salin</button> ·
						<button type="button" class="button-link gwp-seo-danger" id="gwp_gsc_forget">Hapus kunci</button>
					</p>
					<p>
						<label><strong>Properti:</strong> <select id="gwp_gsc_site"><option value="<?php echo esc_attr( self::site() ); ?>"><?php echo esc_html( self::site() ? self::site() : 'Memuat…' ); ?></option></select></label>
						<button type="button" class="button" id="gwp_gsc_refresh">Ambil data terbaru</button>
						<span id="gwp_gsc_status" class="gwp-wr-status"></span>
					</p>
					<p class="description" id="gwp_gsc_range"></p>
				</div></div>

				<div class="gwp-seo-tabs" id="gwp_seo_tabs"></div>
				<div id="gwp_seo_list" class="gwp-wr-list"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------- AJAX ---------- */

	private static function guard() {
		check_ajax_referer( 'gwp_gsc', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
	}

	public static function ajax_save_key() {
		self::guard();
		$raw = isset( $_POST['json'] ) ? trim( wp_unslash( $_POST['json'] ) ) : ''; // phpcs:ignore
		$j   = json_decode( $raw, true );
		if ( ! is_array( $j ) || empty( $j['client_email'] ) || empty( $j['private_key'] ) ) {
			wp_send_json_error( array( 'message' => 'Isi bukan file JSON service account yang valid (harus ada client_email dan private_key).' ) );
		}
		if ( ( $j['type'] ?? '' ) !== 'service_account' ) {
			wp_send_json_error( array( 'message' => 'File ini bukan kunci service account (type harus "service_account"). Pastikan Anda membuat key JSON dari Service Accounts, bukan OAuth client.' ) );
		}
		if ( function_exists( 'openssl_pkey_get_private' ) && ! openssl_pkey_get_private( $j['private_key'] ) ) {
			wp_send_json_error( array( 'message' => 'private_key di file JSON tidak valid. Salin ulang seluruh isi file.' ) );
		}
		update_option( self::OPT_KEY, array(
			'client_email' => sanitize_email( $j['client_email'] ),
			'private_key'  => (string) $j['private_key'],
			'project_id'   => sanitize_text_field( $j['project_id'] ?? '' ),
			'token_uri'    => esc_url_raw( $j['token_uri'] ?? 'https://oauth2.googleapis.com/token' ),
		), false );
		delete_transient( 'gwp_gsc_token' );
		$tok = self::token( true );
		if ( is_wp_error( $tok ) ) {
			wp_send_json_error( array( 'message' => $tok->get_error_message(), 'saved' => true ) );
		}
		wp_send_json_success( array( 'email' => sanitize_email( $j['client_email'] ) ) );
	}

	public static function ajax_forget_key() {
		self::guard();
		delete_option( self::OPT_KEY );
		delete_option( self::OPT_SITE );
		delete_option( self::OPT_DATA );
		delete_transient( 'gwp_gsc_token' );
		wp_send_json_success();
	}

	public static function ajax_sites() {
		self::guard();
		$s = self::sites();
		if ( is_wp_error( $s ) ) {
			wp_send_json_error( array( 'message' => $s->get_error_message() ) );
		}
		if ( ! $s ) {
			$k = self::key();
			wp_send_json_error( array( 'message' => 'Service account belum punya akses ke properti mana pun. Tambahkan ' . ( $k ? $k['client_email'] : 'email service account' ) . ' di Search Console → Settings → Users and permissions → Add user (izin Restricted), tunggu ±1 menit, lalu muat ulang halaman ini.', 'empty' => true ) );
		}
		$cur = self::site();
		$ok  = in_array( $cur, wp_list_pluck( $s, 'url' ), true );
		if ( ! $ok ) {
			$cur = self::guess_site( $s );
			update_option( self::OPT_SITE, $cur, false );
		}
		wp_send_json_success( array( 'sites' => $s, 'current' => $cur ) );
	}

	public static function ajax_set_site() {
		self::guard();
		$site = sanitize_text_field( wp_unslash( $_POST['site'] ?? '' ) ); // phpcs:ignore
		update_option( self::OPT_SITE, $site, false );
		delete_option( self::OPT_DATA );
		wp_send_json_success();
	}

	public static function ajax_poll() {
		self::guard();
		$job = sanitize_key( $_POST['job'] ?? '' ); // phpcs:ignore
		$st  = $job ? get_transient( 'gwp_gscjob_' . $job ) : false;
		wp_send_json_success( $st ? $st : array( 'status' => 'lost' ) );
	}

	/** Jalankan pekerjaan berat di latar belakang (hindari timeout Cloudflare). */
	private static function background( $fn ) {
		$job = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'gwp_gscjob_' . $job, array( 'status' => 'running' ), HOUR_IN_SECONDS );
		GWP_Ajax::respond_and_continue( array( 'success' => true, 'data' => array( 'job' => $job ) ) );
		GWP_AI::$note = '';
		try {
			$res = call_user_func( $fn );
		} catch ( Throwable $e ) {
			$res = new WP_Error( 'gwp_fatal', 'Kesalahan server: ' . $e->getMessage() );
		}
		set_transient( 'gwp_gscjob_' . $job, is_wp_error( $res ) ? array( 'status' => 'error', 'message' => $res->get_error_message() ) : array( 'status' => 'done', 'data' => $res ), HOUR_IN_SECONDS );
		exit;
	}

	public static function ajax_refresh() {
		self::guard();
		if ( ! self::key() || ! self::site() ) {
			wp_send_json_error( array( 'message' => 'Hubungkan Search Console dan pilih properti dulu.' ) );
		}
		self::background( function () {
			$r = GWP_Gsc::refresh();
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$r['data']    = get_option( GWP_Gsc::OPT_DATA );
			$r['fetched'] = wp_date( 'j M Y H:i' );
			return $r;
		} );
	}

	/** Tandai kata kunci/artikel yang menyebut anime di CPT Anime (Autonime). */
	private static function annotate_anime( &$data ) {
		if ( ! class_exists( 'GWP_Anime' ) || ! GWP_Anime::available() || empty( $data['opps'] ) ) {
			return;
		}
		foreach ( $data['opps'] as &$rows ) {
			foreach ( $rows as &$o ) {
				$txt = isset( $o['q'] ) ? $o['q'] : ( ( $o['title'] ?? '' ) . ' ' . implode( ' ', wp_list_pluck( (array) ( $o['queries'] ?? array() ), 'q' ) ) );
				$hit = GWP_Anime::find_in( $txt, 3 );
				if ( $hit ) {
					$o['anime'] = $hit;
				} else {
					unset( $o['anime'] );
				}
			}
			unset( $o );
		}
		unset( $rows );
	}

	/** Kata kunci → ide di halaman Ide Artikel (tanpa biaya AI; judul dirapikan saat outline). */
	public static function ajax_idea() {
		self::guard();
		$q   = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) ); // phpcs:ignore
		$fmt = sanitize_key( $_POST['format'] ?? '' ); // phpcs:ignore
		if ( '' === $q ) {
			wp_send_json_error( array( 'message' => 'Kata kunci kosong.' ) );
		}
		$fmts = GWP_Writer::formats();
		if ( ! isset( $fmts[ $fmt ] ) ) {
			$fmt = self::guess_format( $q );
		}
		$imp   = (int) ( $_POST['imp'] ?? 0 ); // phpcs:ignore
		$pos   = (float) ( $_POST['pos'] ?? 0 ); // phpcs:ignore
		$page  = sanitize_text_field( wp_unslash( $_POST['page'] ?? '' ) ); // phpcs:ignore
		$rise  = ! empty( $_POST['rising'] ); // phpcs:ignore
		$id    = 'i' . strtolower( wp_generate_password( 10, false, false ) );
		$title = mb_strtoupper( mb_substr( $q, 0, 1 ) ) . mb_substr( $q, 1 );
		GWP_Writer::put( $id, array(
			'title'   => $title,
			'kw'      => $q,
			'format'  => $fmt,
			'angle'   => $rise
				? 'Sedang naik di Search Console: ' . number_format_i18n( $imp ) . ' impresi dalam 7 hari terakhir (posisi rata-rata ' . $pos . '). Topik yang sedang dicari — tulis cepat selagi ramai, tetap akurat.'
				: 'Dari Search Console: ' . number_format_i18n( $imp ) . ' impresi/28 hari di posisi rata-rata ' . $pos . ( $page ? ', tapi yang muncul sekarang artikel yang kurang pas ("' . $page . '"). Tulis artikel yang benar-benar menjawab kata kunci ini.' : '.' ),
			'gsc'     => array( 'imp' => $imp, 'pos' => $pos, 'queries' => array( array( 'q' => $q, 'imp' => $imp, 'pos' => $pos ) ), 'rising' => $rise ),
			'seed'    => $q,
			'status'  => 'idea',
			'similar' => GWP_Writer::similar( $q ),
			'created' => time(),
			'source'  => $rise ? 'rising' : 'gsc',
			'anime'   => class_exists( 'GWP_Anime' ) && GWP_Anime::available() ? GWP_Anime::find_in( $q, 5 ) : array(),
		) );
		// Tandai di data agar tombol berubah.
		$data = get_option( self::OPT_DATA );
		if ( is_array( $data ) ) {
			foreach ( array( 'gap', 'rising' ) as $t ) {
				foreach ( (array) ( $data['opps'][ $t ] ?? array() ) as $i => $g ) {
					if ( $g['q'] === $q ) {
						$data['opps'][ $t ][ $i ]['idea'] = $id;
					}
				}
			}
			update_option( self::OPT_DATA, $data, false );
		}
		wp_send_json_success( array( 'id' => $id ) );
	}

	/** Saran AI untuk artikel lama: judul SEO, meta, bagian yang kurang, FAQ, fakta usang. */
	public static function ajax_suggest() {
		self::guard();
		$pid  = (int) ( $_POST['pid'] ?? 0 ); // phpcs:ignore
		$mode = in_array( $_POST['mode'] ?? '', array( 'striking', 'lowctr', 'decline' ), true ) ? sanitize_key( $_POST['mode'] ) : 'striking'; // phpcs:ignore
		$web  = ! empty( $_POST['web'] ) && '0' !== $_POST['web']; // phpcs:ignore
		if ( ! $pid || 'post' !== get_post_type( $pid ) ) {
			wp_send_json_error( array( 'message' => 'Artikel tidak ditemukan.' ) );
		}
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi.' ) );
		}
		$queries = array();
		foreach ( (array) ( $_POST['queries'] ?? array() ) as $q ) { // phpcs:ignore
			$q = is_array( $q ) ? $q : array();
			if ( GWP_Writer::unsafe_query( $q['q'] ?? '' ) ) {
				continue;
			}
			$queries[] = sanitize_text_field( wp_unslash( $q['q'] ?? '' ) ) . ' — posisi ' . (float) ( $q['pos'] ?? 0 ) . ', ' . (int) ( $q['imp'] ?? 0 ) . ' impresi, CTR ' . (float) ( $q['ctr'] ?? 0 ) . '%';
		}
		self::background( function () use ( $pid, $mode, $web, $queries ) {
			return GWP_Gsc::suggest( $pid, $mode, $web, $queries );
		} );
	}

	/**
	 * Tombol "💡 Ide artikel" di kartu Peluang SEO: AI mengusulkan artikel BARU yang melengkapi artikel ini
	 * dari kata kuncinya, lalu disimpan ke Ide Artikel (ditandai batch agar halaman Ide Artikel bisa memfilternya).
	 */
	public static function ajax_ideas() {
		self::guard();
		$pid = (int) ( $_POST['pid'] ?? 0 ); // phpcs:ignore
		if ( ! $pid || 'post' !== get_post_type( $pid ) ) {
			wp_send_json_error( array( 'message' => 'Artikel tidak ditemukan.' ) );
		}
		if ( ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi.' ) );
		}
		$rows = array();
		foreach ( (array) ( $_POST['queries'] ?? array() ) as $q ) { // phpcs:ignore
			$q  = is_array( $q ) ? $q : array();
			$qq = sanitize_text_field( wp_unslash( $q['q'] ?? '' ) );
			if ( '' !== $qq && ! GWP_Writer::unsafe_query( $qq ) ) {
				$rows[] = array( 'q' => $qq, 'imp' => (int) ( $q['imp'] ?? 0 ), 'pos' => (float) ( $q['pos'] ?? 0 ) );
			}
		}
		$why = sanitize_text_field( wp_unslash( $_POST['why'] ?? '' ) ); // phpcs:ignore
		$web = ! empty( $_POST['web'] ) && '0' !== $_POST['web']; // phpcs:ignore
		self::background( function () use ( $pid, $rows, $why, $web ) {
			return GWP_Gsc::ideas_for( $pid, $rows, $why, $web );
		} );
	}

	public static function ideas_for( $pid, $rows, $why, $web ) {
		usort( $rows, function ( $a, $b ) {
			return $b['imp'] <=> $a['imp'];
		} );
		$title = html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' );
		// Topik awal: kata kunci dengan impresi terbanyak, atau judul artikel.
		$seed = $rows ? $rows[0]['q'] : $title;
		$ctx  = 'Judul: ' . $title . "\nURL: " . get_permalink( $pid ) . "\nTerakhir diubah: " . get_the_modified_date( 'j F Y', $pid );
		$ctx .= $why ? "\nKondisi: " . $why : '';
		$h2   = array();
		if ( preg_match_all( '#<h[23][^>]*>(.*?)</h[23]>#is', (string) get_post_field( 'post_content', $pid ), $m ) ) {
			$h2 = array_slice( array_map( 'wp_strip_all_tags', $m[1] ), 0, 20 );
		}
		$ctx .= $h2 ? "\nSubjudul yang sudah dibahas: " . implode( ' | ', $h2 ) : '';
		if ( $rows ) {
			$ctx .= "\nKata kunci yang membawa pembaca ke artikel ini (kata kunci | impresi | posisi):\n- " . implode( "\n- ", array_map( function ( $r ) {
				return $r['q'] . ' | ' . $r['imp'] . ' | ' . $r['pos'];
			}, array_slice( $rows, 0, 25 ) ) );
		}
		$batch = 'seo' . $pid . '-' . strtolower( wp_generate_password( 6, false, false ) );
		$res   = GWP_Writer::do_ideas( array(
			'seed'     => $seed,
			'format'   => 'campur',
			'count'    => 5,
			'web'      => $web,
			'gsc'      => self::connected(),
			'trends'   => false,
			'anime'    => class_exists( 'GWP_Anime' ) && GWP_Anime::available() && GWP_Anime::find_in( $title . ' ' . $seed, 1 ),
			'geos'     => array( 'ID' ),
			'context'  => $ctx,
			'rows'     => $rows,
			'batch'    => $batch,
			'from_pid' => $pid,
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		update_post_meta( $pid, '_gwp_gsc_ideas', array( 'batch' => $batch, 'count' => (int) $res['count'], 'time' => time() ) );
		return array(
			'batch' => $batch,
			'count' => (int) $res['count'],
			'url'   => admin_url( 'admin.php?page=gwp-ideas&batch=' . rawurlencode( $batch ) ),
			'warn'  => $res['warn'] ?? '',
		);
	}

	public static function suggest( $pid, $mode, $web, $queries ) {
		$title = html_entity_decode( get_post_field( 'post_title', $pid ), ENT_QUOTES, 'UTF-8' );
		$html  = (string) get_post_field( 'post_content', $pid );
		$text  = trim( preg_replace( '/\n{3,}/', "\n\n", wp_strip_all_tags( preg_replace( '#<(h[1-6])[^>]*>(.*?)</\1>#is', "\n## $2\n", $html ) ) ) );
		$text  = mb_substr( $text, 0, 15000 );
		$lang  = 'id' === GWP_Settings::get( 'language' ) ? 'Bahasa Indonesia' : 'English';
		$brand = GWP_Settings::brand();
		$date  = get_the_date( 'j F Y', $pid );
		$mod   = get_the_modified_date( 'j F Y', $pid );

		$notes   = '';
		$sources = array();
		if ( $web ) {
			$p  = "Judul artikel: {$title}\nTerbit: {$date}, terakhir diubah: {$mod}\nTanggal sekarang: " . wp_date( 'j F Y' ) . "\n";
			$p .= 'Kata kunci pencarian: ' . implode( '; ', array_slice( $queries, 0, 8 ) ) . "\n\nRingkasan isi artikel:\n" . mb_substr( $text, 0, 3000 ) . "\n\n";
			$p .= 'Cari di web: (1) fakta di artikel yang kemungkinan sudah usang (harga, tanggal, versi, jumlah, status), beserta info terbarunya; (2) informasi penting tentang kata kunci di atas yang belum dibahas artikel. Tulis sebagai poin-poin ringkas dengan nama sumber, maks. 600 kata.';
			$r  = GWP_AI::research( $p, 'Anda peneliti fakta untuk media online ' . $brand . ' (topik: ' . GWP_Settings::niche() . '). Teliti, jangan mengarang.', 5 );
			if ( ! is_wp_error( $r ) ) {
				$notes   = mb_substr( $r['text'], 0, 8000 );
				$sources = array_slice( (array) $r['sources'], 0, 8 );
			}
		}

		$focus = array(
			'striking' => 'Artikel ini berada di posisi 8–20 untuk kata kunci di bawah. Tujuan: naik ke halaman 1 dengan melengkapi isi yang dicari orang (bagian baru, FAQ, istilah/entitas penting) dan memperjelas relevansi judul/subjudul.',
			'lowctr'   => 'Artikel ini sudah di posisi atas, tapi CTR-nya rendah. Tujuan utama: judul SEO dan meta description yang lebih menarik diklik, jujur (tanpa clickbait), dan memuat kata kunci utama.',
			'decline'  => 'Klik ke artikel ini turun dibanding 28 hari sebelumnya. Tujuan: menyegarkan artikel (perbarui fakta usang, tambah info terbaru, perbaiki bagian yang kurang) agar kembali relevan.',
		);
		$system = "Anda editor SEO senior media online {$brand} (topik: " . GWP_Settings::niche() . "). Beri saran perbaikan artikel lama dalam {$lang}.\nATURAN:\n- "
			. implode( "\n- ", array(
				$focus[ $mode ],
				'title_options: 3 judul SEO (maks. ±60 karakter), memuat kata kunci utama di awal bila wajar, menarik tapi jujur. Jangan mengubah topik artikel.',
				'meta_description: 140–155 karakter, memuat kata kunci utama, ajakan klik yang jujur.',
				'missing_sections: 0–4 bagian baru yang paling berdampak. heading = subjudul H2/H3; why = alasan singkat (kata kunci mana yang dijawab); html = isi bagian siap tempel (<h2>/<h3>, <p>, <ul>, <li>, <strong>), 80–200 kata. Gunakan hanya fakta dari artikel atau CATATAN RISET WEB; fakta lain tandai [CEK: klaim].',
				'faq: 0–5 pasangan tanya-jawab singkat yang sesuai kata kunci pencarian.',
				'outdated: fakta di artikel yang mungkin sudah usang (kosong bila tidak ada), masing-masing dengan saran pembaruan; sebut sumber bila dari catatan riset.',
				'summary: 1–2 kalimat inti saran.',
			) );
		$brief  = "Judul artikel: {$title}\nTerbit: {$date} · Diubah: {$mod}\nJudul SEO sekarang: " . self::seo_title( $pid ) . "\nMeta description sekarang: " . self::meta_desc( $pid ) . "\n";
		$brief .= "\nKATA KUNCI DARI SEARCH CONSOLE (28 hari):\n- " . implode( "\n- ", $queries ) . "\n";
		$brief .= $notes ? "\nCATATAN RISET WEB:\n{$notes}\n" : '';
		if ( class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) {
			$an = GWP_Anime::find_in( $title . ' ' . implode( ' ', $queries ) . ' ' . mb_substr( $text, 0, 4000 ), 6 );
			if ( $an ) {
				$brief .= "\nHALAMAN ANIME DI SITUS yang terkait (boleh disarankan untuk ditautkan atau dipasang kartunya dengan shortcode [anime_card id=\"ID\"] di bagian baru):\n" . implode( "\n", array_map( function ( $x ) {
					return '- ' . $x['title'] . ' | ID ' . $x['id'] . ' | ' . $x['url'];
				}, $an ) ) . "\n";
			}
		}
		$brief .= "\nISI ARTIKEL SEKARANG:\n{$text}";
		$schema = array(
			'type'             => 'OBJECT',
			'properties'       => array(
				'summary'          => array( 'type' => 'STRING' ),
				'title_options'    => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
				'meta_description' => array( 'type' => 'STRING' ),
				'missing_sections' => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'heading' => array( 'type' => 'STRING' ),
							'why'     => array( 'type' => 'STRING' ),
							'html'    => array( 'type' => 'STRING' ),
						),
						'required'   => array( 'heading', 'why', 'html' ),
					),
				),
				'faq'              => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'q' => array( 'type' => 'STRING' ),
							'a' => array( 'type' => 'STRING' ),
						),
						'required'   => array( 'q', 'a' ),
					),
				),
				'outdated'         => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'claim' => array( 'type' => 'STRING' ),
							'fix'   => array( 'type' => 'STRING' ),
						),
						'required'   => array( 'claim', 'fix' ),
					),
				),
			),
			'required'         => array( 'summary', 'title_options', 'meta_description', 'missing_sections', 'faq', 'outdated' ),
			'propertyOrdering' => array( 'summary', 'title_options', 'meta_description', 'missing_sections', 'faq', 'outdated' ),
		);
		$res = GWP_AI::generate_json( array( array( 'text' => $brief ) ), $system, $schema );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array(
			'summary'  => sanitize_text_field( $res['summary'] ?? '' ),
			'titles'   => array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $res['title_options'] ?? array() ) ) ) ),
			'meta'     => sanitize_text_field( $res['meta_description'] ?? '' ),
			'sections' => array(),
			'faq'      => array(),
			'outdated' => array(),
			'sources'  => array(),
			'note'     => GWP_AI::$note,
			'time'     => wp_date( 'j M Y H:i' ),
			'ts'       => time(), // untuk Laporan SEO: perubahan isi setelah saran ini.
		);
		foreach ( (array) ( $res['missing_sections'] ?? array() ) as $s ) {
			$out['sections'][] = array(
				'heading' => sanitize_text_field( $s['heading'] ?? '' ),
				'why'     => sanitize_text_field( $s['why'] ?? '' ),
				'html'    => GWP_Metabox::mark_cek( wp_kses_post( $s['html'] ?? '' ) ),
			);
		}
		foreach ( (array) ( $res['faq'] ?? array() ) as $f ) {
			$out['faq'][] = array( 'q' => sanitize_text_field( $f['q'] ?? '' ), 'a' => sanitize_text_field( $f['a'] ?? '' ) );
		}
		foreach ( (array) ( $res['outdated'] ?? array() ) as $f ) {
			$out['outdated'][] = array( 'claim' => sanitize_text_field( $f['claim'] ?? '' ), 'fix' => sanitize_text_field( $f['fix'] ?? '' ) );
		}
		foreach ( $sources as $s ) {
			if ( ! empty( $s['url'] ) ) {
				$out['sources'][] = array( 'url' => esc_url_raw( $s['url'] ), 'title' => sanitize_text_field( $s['title'] ?? '' ) );
			}
		}
		update_post_meta( $pid, '_gwp_gsc_suggest', $out );
		return $out + array( 'pid' => $pid );
	}

	/** Terapkan judul SEO / meta description saran AI (setelah dikonfirmasi admin). */
	public static function ajax_apply() {
		self::guard();
		$pid   = (int) ( $_POST['pid'] ?? 0 ); // phpcs:ignore
		$field = sanitize_key( $_POST['field'] ?? '' ); // phpcs:ignore
		$val   = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) ); // phpcs:ignore
		if ( ! $pid || 'post' !== get_post_type( $pid ) || '' === $val || ! in_array( $field, array( 'seo_title', 'meta' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Data tidak valid.' ) );
		}
		$rm    = self::rank_math();
		$yoast = defined( 'WPSEO_VERSION' ) || ! $rm;
		if ( 'seo_title' === $field ) {
			if ( $yoast ) {
				update_post_meta( $pid, '_yoast_wpseo_title', $val );
			}
			if ( $rm ) {
				update_post_meta( $pid, 'rank_math_title', $val );
			}
		} else {
			if ( $yoast ) {
				update_post_meta( $pid, '_yoast_wpseo_metadesc', $val );
			}
			if ( $rm ) {
				update_post_meta( $pid, 'rank_math_description', $val );
			}
			update_post_meta( $pid, '_gwp_meta_description', $val );
		}
		update_post_meta( $pid, '_gwp_gsc_applied_' . $field, array( 'value' => $val, 'time' => time() ) );
		wp_send_json_success();
	}
}
