<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ambil caption (subtitle) video YouTube sebagai transkrip bertanda waktu.
 *
 * Urutan:
 *   1. Langsung dari YouTube: halaman watch → InnerTube /player (klien ANDROID) → daftar caption → timedtext.
 *   2. Cadangan Supadata (bila API key diisi): dipakai bila IP server diblokir YouTube atau langkah 1 gagal.
 *      Mode "native": hanya caption yang sudah ada di YouTube, tidak membuat transkrip baru dengan AI.
 *
 * Kode error:
 *   gwp_cap_none    → video belum/tidak punya caption (caption otomatis bisa muncul beberapa jam setelah unggah).
 *   gwp_cap_blocked → YouTube menolak server (minta login / "bukan bot").
 *   gwp_cap         → gagal lain (jaringan, format berubah).
 */
class GWP_Captions {

	const ANDROID_VERSION = '20.10.38';
	const WEB_KEY         = 'AIzaSyAO_FJ2SlqU8Q4STEHLGCilw_Y9_11qcW8'; // key publik InnerTube web, dipakai bila tidak terbaca dari halaman.
	const UA_WEB          = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/**
	 * @param string $vid  ID video (11 karakter).
	 * @param string $lang Bahasa yang diutamakan (mis. "id").
	 * @return array|WP_Error { segments: [[detik, teks]…], lang, auto (bool), source, label }
	 */
	public static function fetch( $vid, $lang = 'id' ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{11}$/', (string) $vid ) ) {
			return new WP_Error( 'gwp_cap', 'ID video tidak valid.' );
		}
		$yt = self::from_youtube( $vid, $lang );
		if ( ! is_wp_error( $yt ) ) {
			return $yt;
		}
		$key = trim( (string) GWP_Settings::get( 'supadata_api_key' ) );
		if ( ! $key ) {
			if ( 'gwp_cap_blocked' === $yt->get_error_code() ) {
				return new WP_Error( 'gwp_cap_blocked', $yt->get_error_message() . ' Isi API key Supadata (tab YouTube) sebagai cadangan.' );
			}
			return $yt;
		}
		$sd = self::from_supadata( $vid, $lang, $key );
		if ( ! is_wp_error( $sd ) ) {
			return $sd;
		}
		// Supadata bisa membuka video tapi tidak ada caption → memang belum ada caption.
		return new WP_Error( $sd->get_error_code(), 'YouTube: ' . $yt->get_error_message() . ' | Supadata: ' . $sd->get_error_message() );
	}

	/* ================= YouTube langsung ================= */

	public static function from_youtube( $vid, $lang ) {
		$cookie = 'CONSENT=YES+cb; SOCS=CAI';
		$page   = wp_remote_get( 'https://www.youtube.com/watch?v=' . $vid . '&hl=' . rawurlencode( $lang ) . '&bpctr=9999999999&has_verified=1', array(
			'timeout' => 20,
			'headers' => array(
				'User-Agent'      => self::UA_WEB,
				'Accept-Language' => $lang . ',en;q=0.8',
				'Cookie'          => $cookie,
			),
		) );
		$html    = is_wp_error( $page ) ? '' : (string) wp_remote_retrieve_body( $page );
		$api_key = preg_match( '/"INNERTUBE_API_KEY"\s*:\s*"([A-Za-z0-9_-]+)"/', $html, $m ) ? $m[1] : self::WEB_KEY;
		$visitor = preg_match( '/"VISITOR_DATA"\s*:\s*"([^"]+)"/', $html, $m ) ? $m[1] : '';
		if ( false !== stripos( $html, 'class="g-recaptcha"' ) ) {
			return new WP_Error( 'gwp_cap_blocked', 'YouTube meminta captcha dari server ini (IP diblokir sementara).' );
		}

		$tracks  = array();
		$blocked = '';
		$headers = array(
			'Content-Type' => 'application/json',
			'User-Agent'   => 'com.google.android.youtube/' . self::ANDROID_VERSION . ' (Linux; U; Android 11) gzip',
			'Cookie'       => $cookie,
		);
		if ( $visitor ) {
			$headers['X-Goog-Visitor-Id'] = $visitor;
		}
		$res = wp_remote_post( 'https://www.youtube.com/youtubei/v1/player?prettyPrint=false&key=' . rawurlencode( $api_key ), array(
			'timeout' => 20,
			'headers' => $headers,
			'body'    => wp_json_encode( array(
				'context' => array(
					'client' => array(
						'clientName'        => 'ANDROID',
						'clientVersion'     => self::ANDROID_VERSION,
						'androidSdkVersion' => 30,
						'hl'                => $lang,
						'gl'                => 'ID',
					),
				),
				'videoId' => $vid,
			) ),
		) );
		if ( is_wp_error( $res ) ) {
			$err = 'Gagal menghubungi YouTube: ' . $res->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$err  = '';
			if ( 429 === $code ) {
				$blocked = 'YouTube membatasi permintaan dari server ini (HTTP 429).';
			} elseif ( ! is_array( $data ) ) {
				$err = 'Jawaban YouTube tidak terbaca (HTTP ' . $code . ').';
			} else {
				$st = (string) ( $data['playabilityStatus']['status'] ?? '' );
				$rs = (string) ( $data['playabilityStatus']['reason'] ?? '' );
				if ( 'LOGIN_REQUIRED' === $st && preg_match( '/bot|sign in to confirm|login/i', $rs ) ) {
					$blocked = 'YouTube meminta login dari server ini ("' . $rs . '").';
				} elseif ( $st && 'OK' !== $st ) {
					$err = 'Video tidak bisa dibuka (' . $st . ( $rs ? ': ' . $rs : '' ) . '). Pastikan video berstatus Publik.';
				}
				$tracks = self::tracks_from( $data );
			}
		}
		// Cadangan: daftar caption dari halaman watch (ytInitialPlayerResponse).
		if ( ! $tracks && $html && preg_match( '/"captionTracks"\s*:\s*(\[.*?\])\s*,\s*"audioTracks"/s', $html, $m ) ) {
			$list   = json_decode( $m[1], true );
			$tracks = self::tracks_from( array( 'captions' => array( 'playerCaptionsTracklistRenderer' => array( 'captionTracks' => is_array( $list ) ? $list : array() ) ) ) );
		}
		if ( ! $tracks ) {
			if ( $blocked ) {
				return new WP_Error( 'gwp_cap_blocked', $blocked );
			}
			if ( $err ) {
				return new WP_Error( 'gwp_cap', $err );
			}
			return new WP_Error( 'gwp_cap_none', 'Video ini belum punya caption (caption otomatis YouTube biasanya muncul beberapa saat setelah video diunggah).' );
		}

		$track = self::pick( $tracks, $lang );
		$url   = preg_replace( '/([?&])fmt=[^&]*&?/', '$1', $track['url'] );
		$url   = rtrim( $url, '&?' );
		$got   = wp_remote_get( $url, array(
			'timeout' => 25,
			'headers' => array( 'User-Agent' => self::UA_WEB, 'Cookie' => $cookie, 'Accept-Language' => $lang ),
		) );
		if ( is_wp_error( $got ) ) {
			return new WP_Error( 'gwp_cap', 'Gagal mengunduh caption: ' . $got->get_error_message() );
		}
		if ( 429 === (int) wp_remote_retrieve_response_code( $got ) ) {
			return new WP_Error( 'gwp_cap_blocked', 'YouTube membatasi unduhan caption dari server ini (HTTP 429).' );
		}
		$segs = self::parse_xml( (string) wp_remote_retrieve_body( $got ) );
		if ( ! $segs ) {
			return new WP_Error( 'gwp_cap', 'Caption ditemukan tetapi isinya kosong (YouTube mungkin meminta token tambahan dari server ini).' );
		}
		return array(
			'segments' => $segs,
			'lang'     => $track['lang'],
			'auto'     => $track['auto'],
			'source'   => 'youtube',
			'label'    => self::label( 'YouTube', $track['lang'], $track['auto'] ),
		);
	}

	/** Daftar caption dari jawaban /player. */
	private static function tracks_from( $data ) {
		$out = array();
		foreach ( (array) ( $data['captions']['playerCaptionsTracklistRenderer']['captionTracks'] ?? array() ) as $t ) {
			if ( empty( $t['baseUrl'] ) ) {
				continue;
			}
			$url = (string) $t['baseUrl'];
			if ( 0 === strpos( $url, '/' ) ) {
				$url = 'https://www.youtube.com' . $url;
			}
			$out[] = array(
				'url'  => $url,
				'lang' => strtolower( (string) ( $t['languageCode'] ?? '' ) ),
				'auto' => 'asr' === ( $t['kind'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Pilih caption terbaik: bahasa situs dulu, caption buatan manusia sebelum otomatis.
	 * (Caption otomatis berbahasa sama lebih diutamakan daripada terjemahan manual ke bahasa lain.)
	 */
	public static function pick( $tracks, $lang ) {
		$lang = strtolower( substr( (string) $lang, 0, 2 ) );
		usort( $tracks, function ( $a, $b ) use ( $lang ) {
			$ra = ( 0 === strpos( $a['lang'], $lang ) ? 0 : 2 ) + ( $a['auto'] ? 1 : 0 );
			$rb = ( 0 === strpos( $b['lang'], $lang ) ? 0 : 2 ) + ( $b['auto'] ? 1 : 0 );
			return $ra - $rb;
		} );
		return $tracks[0];
	}

	/**
	 * Baca XML timedtext. Mendukung format lama (<text start dur>) dan srv3 (<p t d><s>…</s></p>).
	 *
	 * @return array [[detik_mulai, teks], …]
	 */
	public static function parse_xml( $xml ) {
		$out = array();
		if ( preg_match_all( '#<text\b([^>]*)>(.*?)</text>#s', $xml, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $m ) {
				$start = preg_match( '/\bstart="([\d.]+)"/', $m[1], $s ) ? (float) $s[1] : 0.0;
				self::push( $out, $start, $m[2] );
			}
		} elseif ( preg_match_all( '#<p\b([^>]*)>(.*?)</p>#s', $xml, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $m ) {
				$start = preg_match( '/\bt="(\d+)"/', $m[1], $s ) ? (int) $s[1] / 1000 : 0.0;
				self::push( $out, $start, $m[2] );
			}
		}
		return $out;
	}

	private static function push( &$out, $start, $raw ) {
		$t = wp_strip_all_tags( (string) $raw );
		$t = html_entity_decode( html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // teks caption sering di-encode dua kali (&amp;#39;)
		$t = trim( preg_replace( '/\s+/u', ' ', $t ) );
		if ( '' === $t || preg_match( '/^\[(musik|music|tepuk tangan|applause)\]$/iu', $t ) ) {
			return;
		}
		$out[] = array( (float) $start, $t );
	}

	/* ================= Supadata (cadangan) ================= */

	public static function from_supadata( $vid, $lang, $key ) {
		$args = array( 'timeout' => 45, 'headers' => array( 'x-api-key' => $key ) );
		$res  = wp_remote_get( add_query_arg( array(
			'url'  => rawurlencode( 'https://www.youtube.com/watch?v=' . $vid ),
			'lang' => $lang,
			'mode' => 'native',
			'text' => 'false',
		), 'https://api.supadata.ai/v1/transcript' ), $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_cap', 'Gagal menghubungi Supadata: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		// Video panjang: Supadata membuat job; tunggu sebentar.
		if ( 202 === $code && ! empty( $data['jobId'] ) ) {
			$job = (string) $data['jobId'];
			for ( $i = 0; $i < 12; $i++ ) {
				sleep( 5 );
				$jr = wp_remote_get( 'https://api.supadata.ai/v1/transcript/' . rawurlencode( $job ), $args );
				if ( is_wp_error( $jr ) ) {
					continue;
				}
				$jd = json_decode( (string) wp_remote_retrieve_body( $jr ), true );
				$st = (string) ( $jd['status'] ?? '' );
				if ( isset( $jd['content'] ) || 'completed' === $st ) {
					$code = 200;
					$data = isset( $jd['result'] ) && is_array( $jd['result'] ) ? $jd['result'] : $jd;
					break;
				}
				if ( 'failed' === $st ) {
					return new WP_Error( 'gwp_cap', 'Supadata gagal memproses video: ' . (string) ( $jd['error']['message'] ?? $jd['error'] ?? '' ) );
				}
			}
		}
		if ( 206 === $code || 404 === $code ) {
			return new WP_Error( 'gwp_cap_none', 'Video belum punya caption.' );
		}
		if ( 200 !== $code ) {
			$msg = is_array( $data ) ? (string) ( $data['message'] ?? $data['error'] ?? '' ) : '';
			$hint = array( 401 => 'API key salah', 402 => 'kuota/saldo habis', 429 => 'terlalu banyak permintaan' );
			return new WP_Error( 'gwp_cap', 'HTTP ' . $code . ( isset( $hint[ $code ] ) ? ' (' . $hint[ $code ] . ')' : '' ) . ( $msg ? ': ' . $msg : '' ) );
		}
		$segs = array();
		$content = $data['content'] ?? array();
		if ( is_string( $content ) ) {
			self::push( $segs, 0, $content );
		} else {
			foreach ( (array) $content as $c ) {
				self::push( $segs, ( (float) ( $c['offset'] ?? 0 ) ) / 1000, (string) ( $c['text'] ?? '' ) );
			}
		}
		if ( ! $segs ) {
			return new WP_Error( 'gwp_cap_none', 'Transkrip kosong.' );
		}
		$l = strtolower( (string) ( $data['lang'] ?? $lang ) );
		return array(
			'segments' => $segs,
			'lang'     => $l,
			'auto'     => null, // Supadata tidak menyebut otomatis/manual.
			'source'   => 'supadata',
			'label'    => self::label( 'Supadata', $l, null ),
		);
	}

	/* ================= Bantuan ================= */

	public static function label( $src, $lang, $auto ) {
		return 'caption ' . $src . ' (' . ( $lang ? $lang : '?' ) . ( null === $auto ? '' : ( $auto ? ', otomatis' : ', manual' ) ) . ')';
	}

	/** Detik → "m:ss" / "j:mm:ss". */
	public static function stamp( $sec ) {
		$sec = (int) $sec;
		return $sec >= 3600 ? sprintf( '%d:%02d:%02d', floor( $sec / 3600 ), floor( $sec / 60 ) % 60, $sec % 60 ) : sprintf( '%d:%02d', floor( $sec / 60 ), $sec % 60 );
	}

	/**
	 * Gabungkan potongan caption menjadi paragraf ±30 detik dengan penanda waktu.
	 *
	 * @return array [ [detik_mulai, detik_akhir, "[m:ss] teks…"], … ]
	 */
	public static function paragraphs( $segments, $every = 30 ) {
		$out   = array();
		$buf   = array();
		$start = null;
		$last  = 0;
		foreach ( $segments as $s ) {
			if ( null === $start ) {
				$start = $s[0];
			}
			// Caption otomatis sering mengulang baris sebelumnya (gaya "rolling"): lewati duplikat.
			if ( $buf && end( $buf ) === $s[1] ) {
				continue;
			}
			$buf[] = $s[1];
			$last  = $s[0];
			if ( $s[0] - $start >= $every ) {
				$out[] = array( $start, $last, '[' . self::stamp( $start ) . '] ' . implode( ' ', $buf ) );
				$buf   = array();
				$start = null;
			}
		}
		if ( $buf ) {
			$out[] = array( (float) $start, $last, '[' . self::stamp( $start ) . '] ' . implode( ' ', $buf ) );
		}
		return $out;
	}

	/**
	 * Bagi paragraf menjadi beberapa potong maks. $max karakter (untuk video sangat panjang).
	 *
	 * @return array [ [detik_mulai, detik_akhir, teks], … ]
	 */
	public static function chunks( $paras, $max = 90000 ) {
		$out = array();
		$cur = null;
		foreach ( $paras as $p ) {
			if ( $cur && strlen( $cur[2] ) + strlen( $p[2] ) > $max ) {
				$out[] = $cur;
				$cur   = null;
			}
			$cur = $cur ? array( $cur[0], $p[1], $cur[2] . "\n" . $p[2] ) : $p;
		}
		if ( $cur ) {
			$out[] = $cur;
		}
		return $out;
	}
}
