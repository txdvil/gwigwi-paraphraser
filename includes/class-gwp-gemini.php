<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Klien kecil untuk Gemini API (generateContent) lewat REST.
 */
class GWP_Gemini {

	const BASE = 'https://generativelanguage.googleapis.com/v1beta/';

	/**
	 * @param array $parts        Bagian konten user: [ ['text'=>..] , ['inline_data'=>['mime_type'=>..,'data'=>..]] ].
	 * @param string $system      System instruction.
	 * @param array|null $schema  Response schema (JSON mode) atau null untuk teks bebas.
	 * @return string|WP_Error    Teks jawaban model.
	 */
	/**
	 * @param array $opts Opsional: timeout (detik), media_resolution (mis. MEDIA_RESOLUTION_LOW untuk video).
	 */
	public static function generate( $parts, $system, $schema = null, $temperature = null, $opts = array() ) {
		$key   = GWP_Settings::get( 'api_key' );
		$model = GWP_AI::helper_model( 'gemini' );
		$model = $model ? $model : GWP_Settings::get( 'model' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'API key Gemini belum diisi. Buka Pengaturan → ' . GWP_Settings::menu_title() . '.' );
		}

		$gen = array(
			'temperature' => null === $temperature ? (float) GWP_Settings::get( 'temperature' ) : (float) $temperature,
		);
		if ( $schema ) {
			$gen['responseMimeType'] = 'application/json';
			$gen['responseSchema']   = $schema;
		}
		if ( ! empty( $opts['media_resolution'] ) ) {
			$gen['mediaResolution'] = $opts['media_resolution'];
		}

		$body = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
			'contents'          => array( array( 'role' => 'user', 'parts' => $parts ) ),
			'generationConfig'  => $gen,
		);

		$data = self::request_with_retry( $key, $model, $body, (int) ( $opts['timeout'] ?? 240 ), ! isset( $opts['timeout_fallback'] ) || $opts['timeout_fallback'], ! empty( $opts['media_resolution'] ) ? '' : 'low' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$cand = $data['candidates'][0] ?? null;
		if ( ! $cand ) {
			$why = $data['promptFeedback']['blockReason'] ?? 'tidak ada jawaban';
			return new WP_Error( 'gwp_empty', 'Gemini tidak memberi jawaban (' . $why . ').' );
		}

		$text = '';
		foreach ( (array) ( $cand['content']['parts'] ?? array() ) as $p ) {
			if ( ! empty( $p['thought'] ) ) {
				continue;
			}
			$text .= $p['text'] ?? '';
		}
		if ( '' === trim( $text ) ) {
			$reason = $cand['finishReason'] ?? 'unknown';
			return new WP_Error( 'gwp_empty', 'Jawaban Gemini kosong (finishReason: ' . $reason . ').' );
		}
		if ( 'MAX_TOKENS' === ( $cand['finishReason'] ?? '' ) && $schema ) {
			return new WP_Error( 'gwp_trunc', 'Jawaban Gemini terpotong (MAX_TOKENS). Coba pilih panjang artikel yang lebih pendek.' );
		}
		return $text;
	}

	/**
	 * Kirim request; bila model sibuk (503/500/504) atau rate limit (429), coba ulang
	 * dengan jeda bertahap, lalu pindah ke model cadangan.
	 *
	 * @return array|WP_Error Body JSON yang sudah di-decode.
	 */
	/**
	 * @param bool   $timeout_fallback Saat timeout, coba model cadangan (teks: ya; video: tidak).
	 * @param string $thinking         Tingkat "berpikir" untuk model Gemini 3/4 (low = jauh lebih cepat untuk menulis).
	 */
	private static function request_with_retry( $key, $model, $body, $timeout = 240, $timeout_fallback = true, $thinking = 'low' ) {
		$budget = GWP_Usage::guard();
		if ( $budget ) {
			return $budget;
		}
		$fallback = trim( (string) GWP_Settings::get( 'fallback_model' ) );
		$models   = array( $model );
		if ( $fallback && $fallback !== $model ) {
			$models[] = $fallback;
		}
		$retryable = array( 429, 500, 503, 504 );
		$delays    = array( 2, 5 ); // detik: 3 percobaan per model.
		$last      = null;

		$no_think = array();
		foreach ( $models as $mi => $m ) {
			for ( $try = 0; $try <= count( $delays ); $try++ ) {
				$b = $body;
				if ( $thinking && empty( $no_think[ $m ] ) && preg_match( '/^gemini-(3|4)/', $m ) ) {
					$b['generationConfig']['thinkingConfig'] = array( 'thinkingLevel' => $thinking );
				}
				$res = wp_remote_post(
					self::BASE . 'models/' . rawurlencode( $m ) . ':generateContent',
					array(
						'timeout' => max( 30, $mi ? min( 150, (int) $timeout ) : (int) $timeout ),
						'headers' => array(
							'Content-Type'   => 'application/json',
							'x-goog-api-key' => $key,
						),
						'body'    => wp_json_encode( $b ),
					)
				);

				if ( is_wp_error( $res ) ) {
					$em   = $res->get_error_message();
					$is_to = false !== stripos( $em, 'timed out' ) || false !== strpos( $em, 'error 28' );
					$last  = new WP_Error( $is_to ? 'gwp_timeout' : 'gwp_http', $is_to ? 'Gemini tidak menjawab dalam ' . (int) round( $timeout / 60 ) . ' menit (server Gemini sedang lambat/sibuk' . ( count( $models ) > 1 ? ', model cadangan juga sudah dicoba' : '' ) . '). Coba lagi beberapa saat, atau ganti Penyedia AI ke Claude.' : 'Gagal menghubungi Gemini: ' . $em );
					if ( $is_to && ! $timeout_fallback ) {
						return $last; // video: model cadangan hanya akan menunggu lama lagi.
					}
					break; // timeout/jaringan: langsung coba model cadangan (bila ada).
				}

				$code = (int) wp_remote_retrieve_response_code( $res );
				$data = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( 200 === $code ) {
					GWP_Usage::record( 'gemini', $m, $data );
					return $data;
				}
				// Model/endpoint tidak mendukung fps video: ulangi tanpa itu.
				if ( 400 === $code && false !== stripos( (string) ( $data['error']['message'] ?? '' ), 'fps' ) && self::strip_fps( $b ) ) {
					$body = $b;
					$try--;
					continue;
				}

				$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
				// Model tidak mendukung pengaturan thinking: ulangi tanpa itu.
				if ( 400 === $code && isset( $b['generationConfig']['thinkingConfig'] ) && false !== stripos( $msg, 'think' ) ) {
					$no_think[ $m ] = true;
					$try--;
					continue;
				}
				if ( 404 === $code ) {
					$msg .= ' (Model "' . $m . '" tidak ditemukan. Cek nama model di Pengaturan.)';
				} elseif ( 429 === $code ) {
					$daily   = (bool) preg_match( '/per ?day|PerDay|daily/i', $msg );
					$billing = ! $daily && false !== stripos( $msg, 'check your plan and billing' ) && ! preg_match( '/per ?minute|PerMinute/i', $msg );
					if ( $billing ) {
						$daily = true; // percuma diulang dalam hitungan detik
						$msg   = 'Kuota Gemini habis atau fitur ini tidak tersedia di Free Tier (mis. pencarian Google untuk riset web hanya bisa dengan billing aktif). Aktifkan billing di Google AI Studio, atau isi API key Claude sebagai cadangan.';
					}
					$msg   = $billing ? $msg : ( $daily
						? 'Kuota harian gratis Gemini untuk model "' . $m . '" habis (Free Tier). Kuota pulih otomatis tengah malam waktu Pasifik (' . wp_date( 'H:i T', ( new DateTimeImmutable( 'tomorrow', new DateTimeZone( 'America/Los_Angeles' ) ) )->getTimestamp() ) . '), atau aktifkan billing di Google AI Studio.'
						: $msg . ' (Rate limit per menit. Coba lagi beberapa saat.)' );
				} elseif ( in_array( $code, $retryable, true ) ) {
					$msg .= ' (Model "' . $m . '" sedang sibuk' . ( count( $models ) > 1 ? ', sudah dicoba juga model cadangan' : '' ) . '.)';
				}
				$last = new WP_Error( ( 429 === $code && ! empty( $daily ) ) ? 'gwp_quota' : 'gwp_api', 'Gemini error: ' . $msg );
				if ( 429 === $code && ! empty( $daily ) ) {
					break; // kuota harian: percuma diulang, langsung model cadangan (kuotanya terpisah).
				}

				if ( ! in_array( $code, $retryable, true ) ) {
					if ( 404 === $code ) {
						break; // model salah nama: langsung coba cadangan.
					}
					return $last; // 400/403 dll: pasti gagal lagi.
				}
				if ( $try < count( $delays ) ) {
					sleep( $delays[ $try ] );
				}
			}
		}
		return $last;
	}

	/** Hapus videoMetadata.fps dari body; true bila ada yang dihapus. */
	private static function strip_fps( &$b ) {
		$hit = false;
		foreach ( $b['contents'] as &$c ) {
			foreach ( $c['parts'] as &$pt ) {
				if ( isset( $pt['video_metadata']['fps'] ) ) {
					unset( $pt['video_metadata']['fps'] );
					if ( ! $pt['video_metadata'] ) {
						unset( $pt['video_metadata'] );
					}
					$hit = true;
				}
			}
		}
		return $hit;
	}

	public static function generate_json( $parts, $system, $schema, $temperature = null, $opts = array() ) {
		$text = self::generate( $parts, $system, $schema, $temperature, $opts );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		// Bersihkan pagar ```json bila ada.
		$clean = preg_replace( '/^\s*```(?:json)?\s*|\s*```\s*$/i', '', trim( $text ) );
		$json  = json_decode( $clean, true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'gwp_json', 'Format jawaban Gemini tidak valid. Coba ulangi.' );
		}
		return $json;
	}

	/**
	 * Riset dengan Grounding Google Search. Jawaban berupa catatan teks + daftar sumber.
	 *
	 * @return array|WP_Error { text, sources: [ {url,title} ], searches }
	 */
	public static function research( $prompt, $system, $max_uses = 6 ) {
		$key   = GWP_Settings::get( 'api_key' );
		$model = GWP_Settings::get( 'model' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'API key Gemini belum diisi.' );
		}
		$body = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
			'contents'          => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $prompt ) ) ) ),
			'tools'             => array( array( 'google_search' => new stdClass() ) ),
			'generationConfig'  => array( 'temperature' => 0.4 ),
		);
		$data = self::request_with_retry( $key, $model, $body, 240, true, 'low' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$cand = $data['candidates'][0] ?? array();
		$text = '';
		foreach ( (array) ( $cand['content']['parts'] ?? array() ) as $p ) {
			if ( empty( $p['thought'] ) ) {
				$text .= $p['text'] ?? '';
			}
		}
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'gwp_empty', 'Riset web Gemini tidak menghasilkan catatan (' . ( $cand['finishReason'] ?? 'unknown' ) . ').' );
		}
		$meta    = $cand['groundingMetadata'] ?? array();
		$sources = array();
		$seen    = array();
		$t0      = time();
		foreach ( (array) ( $meta['groundingChunks'] ?? array() ) as $ch ) {
			$u = (string) ( $ch['web']['uri'] ?? '' );
			$t = (string) ( $ch['web']['title'] ?? '' );
			if ( ! $u ) {
				continue;
			}
			// Tautan Gemini berupa redirect sementara: ambil alamat aslinya (maks. ±20 detik total).
			if ( false !== strpos( $u, 'grounding-api-redirect' ) && time() - $t0 < 20 ) {
				$r   = wp_safe_remote_head( $u, array( 'redirection' => 0, 'timeout' => 6 ) );
				$loc = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'location' );
				if ( $loc && preg_match( '#^https?://#i', $loc ) ) {
					$u = $loc;
				}
			}
			if ( isset( $seen[ $u ] ) ) {
				continue;
			}
			$seen[ $u ] = 1;
			$sources[]  = array( 'url' => $u, 'title' => $t );
		}
		return array(
			'text'     => trim( $text ),
			'sources'  => array_slice( $sources, 0, 12 ),
			'searches' => count( (array) ( $meta['webSearchQueries'] ?? array() ) ),
			'cited'    => count( $sources ),
		);
	}

	/**
	 * Minta Gemini membuka halaman (alat URL context, diambil dari server Google) dan menyalin isinya.
	 *
	 * @return string|WP_Error
	 */
	public static function read_url( $url, $prompt, $system ) {
		$key   = GWP_Settings::get( 'api_key' );
		$model = GWP_Settings::get( 'model' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'API key Gemini belum diisi.' );
		}
		$body = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
			'contents'          => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $prompt ) ) ) ),
			'tools'             => array( array( 'url_context' => new stdClass() ) ),
			'generationConfig'  => array( 'temperature' => 0.1, 'maxOutputTokens' => 12000 ),
		);
		$data = self::request_with_retry( $key, $model, $body, 120, true, 'low' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$cand = $data['candidates'][0] ?? array();
		foreach ( (array) ( $cand['urlContextMetadata']['urlMetadata'] ?? array() ) as $um ) {
			$st = (string) ( $um['urlRetrievalStatus'] ?? '' );
			if ( $st && false === strpos( $st, 'SUCCESS' ) ) {
				return new WP_Error( 'gwp_read', 'Gemini tidak bisa membuka halaman (' . $st . ').' );
			}
		}
		$text = '';
		foreach ( (array) ( $cand['content']['parts'] ?? array() ) as $p ) {
			if ( empty( $p['thought'] ) ) {
				$text .= $p['text'] ?? '';
			}
		}
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'gwp_empty', 'Gemini tidak mengembalikan isi halaman (' . ( $cand['finishReason'] ?? 'unknown' ) . ').' );
		}
		return trim( $text );
	}

	public static function list_models() {
		$key = GWP_Settings::get( 'api_key' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'Simpan API key dulu.' );
		}
		$res = wp_remote_get( self::BASE . 'models?pageSize=200', array(
			'timeout' => 30,
			'headers' => array( 'x-goog-api-key' => $key ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'gwp_api', $data['error']['message'] ?? 'Gagal mengambil daftar model.' );
		}
		$out = array();
		foreach ( (array) ( $data['models'] ?? array() ) as $m ) {
			$methods = (array) ( $m['supportedGenerationMethods'] ?? array() );
			$name    = str_replace( 'models/', '', $m['name'] ?? '' );
			if ( in_array( 'generateContent', $methods, true ) && 0 === strpos( $name, 'gemini' ) && ! preg_match( '/tts|image|live|audio|embedding/i', $name ) ) {
				$out[] = array( 'id' => $name, 'label' => $m['displayName'] ?? $name );
			}
		}
		return $out;
	}
}
