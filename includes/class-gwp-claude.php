<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Klien Claude API (Messages API) dengan antarmuka sama seperti GWP_Gemini.
 * Parts memakai format Gemini: [ ['text'=>..], ['inline_data'=>['mime_type'=>..,'data'=>..]] ].
 */
class GWP_Claude {

	const BASE    = 'https://api.anthropic.com/v1/';
	const VERSION = '2023-06-01';

	/** Alamat API (dengan /v1/). Default API resmi Anthropic; bisa diganti router yang kompatibel. */
	public static function base() {
		$u = trim( (string) GWP_Settings::get( 'claude_base_url' ) );
		if ( '' === $u ) {
			return self::BASE;
		}
		$u = untrailingslashit( $u );
		return ( preg_match( '~/v1$~', $u ) ? $u : $u . '/v1' ) . '/';
	}

	/** True bila memakai API resmi Anthropic. */
	public static function is_official() {
		return self::BASE === self::base();
	}

	public static function generate( $parts, $system, $schema = null, $temperature = null ) {
		$key   = GWP_Settings::get( 'claude_api_key' );
		$model = GWP_AI::helper_model( 'claude' );
		$model = $model ? $model : GWP_Settings::get( 'claude_model' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'API key Claude belum diisi. Buka Pengaturan → ' . GWP_Settings::menu_title() . '.' );
		}

		$content = array();
		foreach ( $parts as $p ) {
			if ( isset( $p['text'] ) ) {
				$content[] = array( 'type' => 'text', 'text' => $p['text'] );
			} elseif ( isset( $p['inline_data'] ) ) {
				$content[] = array(
					'type'   => 'document',
					'source' => array(
						'type'       => 'base64',
						'media_type' => $p['inline_data']['mime_type'],
						'data'       => $p['inline_data']['data'],
					),
				);
			}
		}

		// Catatan: model Claude terbaru menolak temperature/top_p (error 400), jadi tidak dikirim.
		$body = array(
			'model'      => $model,
			'max_tokens' => 16000,
			'system'     => $system,
			'messages'   => array( array( 'role' => 'user', 'content' => $content ) ),
		);
		if ( $schema && ! self::is_official() ) {
			// Router pihak ketiga belum tentu meneruskan output_config (structured output): minta JSON lewat instruksi juga.
			$body['system'] = trim( $system ) . "\n\nJawab HANYA dengan satu objek JSON valid yang sesuai JSON Schema berikut, tanpa teks pembuka/penutup dan tanpa blok kode:\n" . wp_json_encode( self::convert_schema( $schema ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		if ( $schema ) {
			$body['output_config'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'schema' => self::convert_schema( $schema ),
				),
			);
		}

		$data = self::request_with_retry( $key, $model, $body );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$stop = $data['stop_reason'] ?? '';
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'gwp_refusal', 'Claude menolak memproses dokumen ini.' );
		}
		if ( 'max_tokens' === $stop && $schema ) {
			return new WP_Error( 'gwp_trunc', 'Jawaban Claude terpotong (max_tokens). Coba pilih panjang artikel yang lebih pendek.' );
		}

		$text = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= $block['text'];
			}
		}
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'gwp_empty', 'Jawaban Claude kosong (stop_reason: ' . ( $stop ? $stop : 'unknown' ) . ').' );
		}
		return $text;
	}

	public static function generate_json( $parts, $system, $schema, $temperature = null ) {
		$text = self::generate( $parts, $system, $schema, $temperature );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$json = self::parse_json( $text );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'gwp_json', 'Format jawaban Claude tidak valid. Coba ulangi.' );
		}
		return $json;
	}

	/** JSON dari jawaban model; tahan terhadap blok kode atau teks di sekitar JSON. */
	public static function parse_json( $text ) {
		$clean = preg_replace( '/^\s*```(?:json)?\s*|\s*```\s*$/i', '', trim( (string) $text ) );
		$json  = json_decode( $clean, true );
		if ( ! is_array( $json ) ) {
			$a = strpos( $text, '{' );
			$b = strrpos( $text, '}' );
			if ( false !== $a && false !== $b && $b > $a ) {
				$json = json_decode( substr( $text, $a, $b - $a + 1 ), true );
			}
		}
		return is_array( $json ) ? $json : null;
	}

	public static function to_json_schema( $s ) {
		return self::convert_schema( $s );
	}

	/** Schema gaya Gemini (OBJECT/STRING, propertyOrdering) → JSON Schema standar. */
	private static function convert_schema( $s ) {
		$out = array();
		foreach ( $s as $k => $v ) {
			if ( 'propertyOrdering' === $k ) {
				continue;
			}
			if ( 'type' === $k ) {
				$out['type'] = strtolower( $v );
			} elseif ( 'properties' === $k ) {
				$out['properties'] = array();
				foreach ( $v as $name => $sub ) {
					$out['properties'][ $name ] = self::convert_schema( $sub );
				}
			} elseif ( 'items' === $k ) {
				$out['items'] = self::convert_schema( $v );
			} else {
				$out[ $k ] = $v;
			}
		}
		if ( 'object' === ( $out['type'] ?? '' ) ) {
			$out['additionalProperties'] = false;
		}
		return $out;
	}

	private static function request_with_retry( $key, $model, $body, $extra_headers = array() ) {
		$budget = GWP_Usage::guard();
		if ( $budget ) {
			return $budget;
		}
		$fallback = trim( (string) GWP_Settings::get( 'claude_fallback_model' ) );
		$models   = array( $model );
		if ( $fallback && $fallback !== $model ) {
			$models[] = $fallback;
		}
		$retryable = array( 429, 500, 502, 503, 504, 529 );
		$delays    = array( 3, 8 );
		$last      = null;

		foreach ( $models as $m ) {
			$body['model'] = $m;
			for ( $try = 0; $try <= count( $delays ); $try++ ) {
				$res = wp_remote_post( self::base() . 'messages', array(
					'timeout' => 240,
					'headers' => array_merge( array(
						'content-type'      => 'application/json',
						'x-api-key'         => $key,
						'anthropic-version' => self::VERSION,
					), $extra_headers ),
					'body'    => wp_json_encode( $body ),
				) );

				if ( is_wp_error( $res ) ) {
					$last = new WP_Error( 'gwp_http', 'Gagal menghubungi Claude: ' . $res->get_error_message() );
					break;
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
				$data = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( 200 === $code ) {
					GWP_Usage::record( 'claude', $m, $data );
					return $data;
				}

				$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
				if ( 401 === $code ) {
					$msg .= ' (API key Claude salah atau sudah dicabut.)';
				} elseif ( 404 === $code ) {
					$msg .= ' (Model "' . $m . '" tidak ditemukan. Cek nama model di Pengaturan.)';
				} elseif ( 400 === $code && false !== stripos( $msg, 'credit' ) ) {
					$msg .= ' (Saldo kredit API habis. Isi ulang di Claude Console → Billing.)';
				} elseif ( in_array( $code, $retryable, true ) ) {
					$msg .= ' (Model "' . $m . '" sedang sibuk' . ( count( $models ) > 1 ? ', sudah dicoba juga model cadangan' : '' ) . '.)';
				}
				$last = new WP_Error( 'gwp_api', 'Claude error: ' . $msg );

				if ( ! in_array( $code, $retryable, true ) ) {
					if ( 404 === $code ) {
						break;
					}
					return $last;
				}
				if ( $try < count( $delays ) ) {
					sleep( $delays[ $try ] );
				}
			}
		}
		return $last;
	}

	/**
	 * Riset dengan alat pencarian web Claude (web_search). Jawaban berupa catatan teks + daftar sumber.
	 *
	 * @return array|WP_Error { text, sources: [ {url,title} ], searches }
	 */
	public static function research( $prompt, $system, $max_uses = 6 ) {
		$key   = GWP_Settings::get( 'claude_api_key' );
		$model = GWP_Settings::get( 'claude_model' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'API key Claude belum diisi.' );
		}
		$messages = array( array( 'role' => 'user', 'content' => $prompt ) );
		$text     = '';
		$cited    = array();
		$found    = array();
		$searches = 0;
		$err      = '';
		$tail     = '';
		for ( $turn = 0; $turn < 4; $turn++ ) {
			$body = array(
				'model'      => $model,
				'max_tokens' => 12000,
				'system'     => $system,
				'messages'   => $messages,
				'tools'      => array(
					array(
						'type'     => 'web_search_20250305',
						'name'     => 'web_search',
						'max_uses' => (int) $max_uses,
					),
				),
			);
			$data = self::request_with_retry( $key, $model, $body );
			if ( is_wp_error( $data ) ) {
				$m = $data->get_error_message();
				if ( false !== stripos( $m, 'web search' ) || false !== stripos( $m, 'web_search' ) ) {
					$m .= ' (Aktifkan Web search di Claude Console → Settings → Privacy/Features organisasi Anda.)';
				}
				return new WP_Error( $data->get_error_code(), $m );
			}
			foreach ( (array) ( $data['content'] ?? array() ) as $b ) {
				$type = $b['type'] ?? '';
				if ( 'text' === $type ) {
					$text .= $b['text'];
					$tail .= $b['text'];
					foreach ( (array) ( $b['citations'] ?? array() ) as $c ) {
						if ( ! empty( $c['url'] ) ) {
							$cited[ $c['url'] ] = (string) ( $c['title'] ?? '' );
						}
					}
				} elseif ( 'server_tool_use' === $type ) {
					$searches++;
				} elseif ( 'web_search_tool_result' === $type ) {
					$tail = ''; // teks sebelum pencarian terakhir biasanya hanya pengantar ("Saya cari dulu…").
					$c    = $b['content'] ?? array();
					if ( isset( $c['type'] ) && 'web_search_tool_result_error' === $c['type'] ) {
						$err = (string) ( $c['error_code'] ?? 'error' );
						continue;
					}
					foreach ( (array) $c as $r ) {
						if ( ! empty( $r['url'] ) ) {
							$found[ $r['url'] ] = (string) ( $r['title'] ?? '' );
						}
					}
				}
			}
			if ( 'pause_turn' !== ( $data['stop_reason'] ?? '' ) ) {
				break;
			}
			// Giliran panjang dijeda API: kirim ulang apa adanya agar Claude melanjutkan.
			$messages[] = array( 'role' => 'assistant', 'content' => $data['content'] );
		}
		if ( mb_strlen( trim( $tail ) ) > 80 ) {
			$text = $tail;
		}
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'gwp_empty', 'Riset web Claude tidak menghasilkan catatan' . ( $err ? ' (' . $err . ')' : '' ) . '.' );
		}
		$sources = array();
		foreach ( $cited + $found as $u => $t ) {
			$sources[] = array( 'url' => $u, 'title' => $t );
		}
		return array( 'text' => trim( $text ), 'sources' => array_slice( $sources, 0, 12 ), 'searches' => $searches, 'cited' => count( $cited ) );
	}

	/**
	 * Minta Claude membuka halaman (alat web_fetch, diambil dari server Anthropic) dan menyalin isi artikelnya.
	 * Dipakai bila server WordPress diblokir situs (anti-bot) atau halaman dimuat dengan JavaScript.
	 *
	 * @return string|WP_Error Teks jawaban.
	 */
	public static function read_url( $url, $prompt, $system ) {
		$key   = GWP_Settings::get( 'claude_api_key' );
		$model = GWP_Settings::get( 'claude_model' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'API key Claude belum diisi.' );
		}
		$messages = array( array( 'role' => 'user', 'content' => $prompt ) );
		$text     = '';
		$err      = '';
		for ( $turn = 0; $turn < 3; $turn++ ) {
			$data = self::request_with_retry( $key, $model, array(
				'model'      => $model,
				'max_tokens' => 12000,
				'system'     => $system,
				'messages'   => $messages,
				'tools'      => array(
					array(
						'type'               => 'web_fetch_20250910',
						'name'               => 'web_fetch',
						'max_uses'           => 2,
						'max_content_tokens' => 60000,
					),
				),
			), array( 'anthropic-beta' => 'web-fetch-2025-09-10' ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$tail = '';
			foreach ( (array) ( $data['content'] ?? array() ) as $b ) {
				$type = $b['type'] ?? '';
				if ( 'text' === $type ) {
					$tail .= $b['text'];
				} elseif ( 'web_fetch_tool_result' === $type ) {
					$tail = ''; // teks sebelum halaman terbaca hanya pengantar
					$c    = $b['content'] ?? array();
					if ( isset( $c['type'] ) && 'web_fetch_tool_error' === $c['type'] ) {
						$err = (string) ( $c['error_code'] ?? 'error' );
					}
				}
			}
			$text .= $tail;
			if ( 'pause_turn' !== ( $data['stop_reason'] ?? '' ) ) {
				break;
			}
			$messages[] = array( 'role' => 'assistant', 'content' => $data['content'] );
		}
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'gwp_empty', 'Claude tidak bisa membuka halaman' . ( $err ? ' (' . $err . ')' : '' ) . '.' );
		}
		return trim( $text );
	}

	public static function list_models() {
		$key = GWP_Settings::get( 'claude_api_key' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'Simpan API key Claude dulu.' );
		}
		$res = wp_remote_get( self::base() . 'models?limit=100', array(
			'timeout' => 30,
			'headers' => array(
				'x-api-key'         => $key,
				'anthropic-version' => self::VERSION,
			),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'gwp_api', $data['error']['message'] ?? 'Gagal mengambil daftar model.' );
		}
		$out = array();
		foreach ( (array) ( $data['data'] ?? array() ) as $m ) {
			$out[] = array( 'id' => $m['id'], 'label' => $m['display_name'] ?? $m['id'] );
		}
		return $out;
	}
}

/** Cadangan non-Claude lewat router (format OpenAI Chat Completions), mis. Classai. */
class GWP_Router {
	/** Aktif bila Base URL router dan model cadangan diisi. */
	public static function available() {
		return ! GWP_Claude::is_official() && '' !== trim( (string) GWP_Settings::get( 'router_model' ) ) && GWP_Settings::get( 'claude_api_key' );
	}

	public static function generate( $parts, $system, $schema = null, $temperature = null ) {
		$model = trim( (string) GWP_Settings::get( 'router_model' ) );
		$text  = array();
		foreach ( $parts as $p ) {
			if ( isset( $p['text'] ) ) {
				$text[] = $p['text'];
			} elseif ( isset( $p['inline_data'] ) ) {
				return new WP_Error( 'gwp_router_file', 'Model cadangan router tidak bisa membaca file.' );
			}
		}
		if ( $schema ) {
			$system = trim( $system ) . "\n\nJawab HANYA dengan satu objek JSON valid yang sesuai JSON Schema berikut, tanpa teks pembuka/penutup dan tanpa blok kode:\n" . wp_json_encode( GWP_Claude::to_json_schema( $schema ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$body = array(
			'model'      => $model,
			'max_tokens' => 16000,
			'messages'   => array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => implode( "\n\n", $text ) ),
			),
		);
		if ( null !== $temperature ) {
			$body['temperature'] = (float) $temperature;
		}
		$budget = GWP_Usage::guard();
		if ( $budget ) {
			return $budget;
		}
		$res = wp_remote_post( GWP_Claude::base() . 'chat/completions', array(
			'timeout' => 240,
			'headers' => array(
				'content-type'  => 'application/json',
				'authorization' => 'Bearer ' . GWP_Settings::get( 'claude_api_key' ),
			),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_http', 'Gagal menghubungi router: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			return new WP_Error( 'gwp_api', 'Router (' . $model . ') error: ' . ( $data['error']['message'] ?? ( 'HTTP ' . $code ) ) );
		}
		GWP_Usage::record( 'router', $model, $data );
		$out = (string) ( $data['choices'][0]['message']['content'] ?? '' );
		$out = trim( preg_replace( '~<think>.*?</think>~s', '', $out ) ); // model "berpikir" (mis. DeepSeek)
		if ( '' === $out ) {
			return new WP_Error( 'gwp_empty', 'Jawaban router (' . $model . ') kosong.' );
		}
		return $out;
	}

	public static function generate_json( $parts, $system, $schema, $temperature = null ) {
		$text = self::generate( $parts, $system, $schema, $temperature );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$json = GWP_Claude::parse_json( $text );
		return is_array( $json ) ? $json : new WP_Error( 'gwp_json', 'Format jawaban router (' . trim( (string) GWP_Settings::get( 'router_model' ) ) . ') tidak valid.' );
	}
}

/** Pemilih penyedia AI sesuai pengaturan. */
class GWP_AI {
	public static function client() {
		return 'claude' === GWP_Settings::get( 'provider' ) ? 'GWP_Claude' : 'GWP_Gemini';
	}
	/** Catatan bila penyedia cadangan dipakai (ditampilkan di editor). */
	public static $note = '';

	/** True selama langkah pembantu berjalan (model hemat dipakai bila diaktifkan). */
	public static $helper = false;

	/** Model hemat untuk penyedia ini, atau '' bila tidak sedang langkah pembantu / dimatikan. */
	public static function helper_model( $provider ) {
		if ( ! self::$helper || ! GWP_Settings::get( 'helper_on' ) ) {
			return '';
		}
		return trim( (string) GWP_Settings::get( 'claude' === $provider ? 'claude_helper_model' : 'gemini_helper_model' ) );
	}

	/**
	 * Jalankan langkah pembantu (catatan dokumen, perbaikan SEO) dengan model hemat.
	 * Bila gagal, diulang sekali dengan model utama agar hasil tidak hilang.
	 */
	public static function helper( $fn, $parts, $system, $schema = null, $temperature = null ) {
		self::$helper = true;
		$res          = call_user_func( array( __CLASS__, $fn ), $parts, $system, $schema, $temperature );
		self::$helper = false;
		if ( is_wp_error( $res ) && 'gwp_budget' !== $res->get_error_code() && GWP_Settings::get( 'helper_on' ) && ( self::helper_model_set() ) ) {
			$res = call_user_func( array( __CLASS__, $fn ), $parts, $system, $schema, $temperature );
		}
		return $res;
	}

	private static function helper_model_set() {
		return '' !== trim( (string) GWP_Settings::get( 'claude_helper_model' ) ) || '' !== trim( (string) GWP_Settings::get( 'gemini_helper_model' ) );
	}

	public static function generate( $parts, $system, $schema = null, $temperature = null ) {
		return self::call( 'generate', $parts, $system, $schema, $temperature );
	}
	public static function generate_json( $parts, $system, $schema, $temperature = null ) {
		return self::call( 'generate_json', $parts, $system, $schema, $temperature );
	}

	/**
	 * Panggil penyedia utama; bila gagal (kuota habis, sibuk, timeout) dan API key penyedia lain
	 * tersedia, otomatis coba penyedia lain (bisa dimatikan di Pengaturan).
	 */
	private static function call( $fn, $parts, $system, $schema, $temperature ) {
		$budget = GWP_Usage::guard();
		if ( $budget ) {
			return $budget; // jangan coba penyedia cadangan: batasnya berlaku untuk semua.
		}
		$main = self::client();
		$res  = call_user_func( array( $main, $fn ), $parts, $system, $schema, $temperature );
		if ( ! is_wp_error( $res ) || ! GWP_Settings::get( 'provider_fallback' ) || 'gwp_budget' === $res->get_error_code() ) {
			return $res;
		}
		// Cadangan 1: model non-Claude lewat router yang sama (mis. Classai), sebelum Gemini.
		if ( 'GWP_Claude' === $main && GWP_Router::available() ) {
			$rr = GWP_Router::$fn( $parts, $system, $schema, $temperature );
			if ( ! is_wp_error( $rr ) ) {
				self::$note = 'Claude gagal (' . mb_strimwidth( wp_strip_all_tags( $res->get_error_message() ), 0, 110, '…' ) . '), jadi ditulis dengan ' . GWP_Settings::get( 'router_model' ) . ' (router).';
				return $rr;
			}
			$res = new WP_Error( $res->get_error_code(), $res->get_error_message() . ' | ' . $rr->get_error_message() );
		}
		$other     = 'GWP_Claude' === $main ? 'GWP_Gemini' : 'GWP_Claude';
		$other_key = GWP_Settings::get( 'GWP_Claude' === $other ? 'claude_api_key' : 'api_key' );
		if ( ! $other_key ) {
			return $res;
		}
		$name  = array( 'GWP_Claude' => 'Claude', 'GWP_Gemini' => 'Gemini' );
		$res2  = call_user_func( array( $other, $fn ), $parts, $system, $schema, $temperature );
		if ( is_wp_error( $res2 ) ) {
			return new WP_Error( $res->get_error_code(), $name[ $main ] . ': ' . $res->get_error_message() . ' | ' . $name[ $other ] . ' (cadangan): ' . $res2->get_error_message() );
		}
		self::$note = $name[ $main ] . ' gagal (' . mb_strimwidth( wp_strip_all_tags( $res->get_error_message() ), 0, 110, '…' ) . '), jadi ditulis dengan ' . $name[ $other ] . '.';
		return $res2;
	}
	/**
	 * Riset dengan pencarian web (Claude web_search / Gemini Google Search), penyedia lain sebagai cadangan.
	 *
	 * @return array|WP_Error
	 */
	public static function research( $prompt, $system, $max_uses = 6 ) {
		$budget = GWP_Usage::guard();
		if ( $budget ) {
			return $budget;
		}
		$main  = self::client();
		$order = array();
		// Router pihak ketiga (Base URL diisi) belum tentu menjalankan web search Claude: langsung pakai Serper/Brave + AI.
		if ( 'GWP_Gemini' === $main || GWP_Claude::is_official() ) {
			$order[] = $main;
		}
		if ( class_exists( 'GWP_Search' ) && GWP_Search::available() ) {
			$order[] = 'GWP_Search';
		}
		if ( GWP_Settings::get( 'provider_fallback' ) || ! $order ) {
			$other = 'GWP_Claude' === $main ? 'GWP_Gemini' : 'GWP_Claude';
			if ( 'GWP_Claude' === $other && ! GWP_Claude::is_official() ) {
				$other = '';
			}
			if ( $other && GWP_Settings::get( 'GWP_Claude' === $other ? 'claude_api_key' : 'api_key' ) ) {
				$order[] = $other;
			}
		}
		if ( ! $order ) {
			$order[] = $main;
		}
		$name = array( 'GWP_Claude' => 'Claude', 'GWP_Gemini' => 'Gemini', 'GWP_Search' => class_exists( 'GWP_Search' ) ? GWP_Search::label() . ' + AI' : 'Pencarian' );
		$errs = array();
		foreach ( $order as $i => $cls ) {
			if ( 'GWP_Search' !== $cls && ! GWP_Settings::get( 'GWP_Claude' === $cls ? 'claude_api_key' : 'api_key' ) ) {
				$errs[] = $name[ $cls ] . ': API key belum diisi.';
				continue;
			}
			$res = $cls::research( $prompt, $system, $max_uses );
			if ( ! is_wp_error( $res ) ) {
				$res['provider'] = $name[ $cls ];
				if ( $i ) {
					self::$note = 'Riset web ' . $name[ $order[0] ] . ' gagal, jadi memakai ' . $name[ $cls ] . '.';
				}
				return $res;
			}
			$errs[] = $name[ $cls ] . ': ' . $res->get_error_message();
		}
		return new WP_Error( 'gwp_research', 'Pencarian web gagal. ' . implode( ' | ', $errs ) );
	}

	/**
	 * Baca isi artikel dari URL lewat AI (Claude web fetch / Gemini URL context), penyedia lain sebagai cadangan.
	 *
	 * @return array|WP_Error { title, date, text, videos[], provider }
	 */
	public static function read_url( $url ) {
		$prompt = "Buka halaman ini: {$url}\n\n"
			. "Salin ISI ARTIKEL UTAMA-nya apa adanya dalam bahasa aslinya: semua paragraf, daftar (mis. pemeran, staf, jadwal, harga), dan kutipan resmi. Jangan meringkas, jangan menerjemahkan, jangan menambah komentar. "
			. "Abaikan menu, iklan, komentar pembaca, dan artikel terkait.\n"
			. "Format jawaban:\nJUDUL: <judul artikel>\nTANGGAL: <tanggal terbit bila ada>\nVIDEO: <URL video YouTube yang disematkan, pisahkan koma; kosong bila tidak ada>\nGAMBAR: <URL lengkap gambar utama (og:image) lalu gambar di dalam isi artikel, maksimal 6, persis seperti di halaman termasuk parameter ?…; pisahkan dengan spasi; kosong bila tidak ada>\nISI:\n<isi artikel>\n\n"
			. 'Bila halaman tidak bisa dibuka atau bukan artikel, jawab hanya: GAGAL';
		$system = 'Anda alat ekstraksi teks yang teliti. Salin teks sumber dengan setia, tanpa menambah informasi.';
		$budget = GWP_Usage::guard();
		if ( $budget ) {
			return $budget;
		}
		$main   = self::client();
		$order  = array( $main );
		if ( GWP_Settings::get( 'provider_fallback' ) ) {
			$order[] = 'GWP_Claude' === $main ? 'GWP_Gemini' : 'GWP_Claude';
		}
		$name = array( 'GWP_Claude' => 'Claude', 'GWP_Gemini' => 'Gemini' );
		$errs = array();
		foreach ( array_unique( $order ) as $cls ) {
			if ( ! GWP_Settings::get( 'GWP_Claude' === $cls ? 'claude_api_key' : 'api_key' ) ) {
				continue;
			}
			$t = $cls::read_url( $url, $prompt, $system );
			if ( is_wp_error( $t ) ) {
				$errs[] = $name[ $cls ] . ': ' . $t->get_error_message();
				continue;
			}
			if ( 'GAGAL' === strtoupper( trim( $t ) ) || false !== stripos( substr( trim( $t ), 0, 12 ), 'GAGAL' ) ) {
				$errs[] = $name[ $cls ] . ': halaman tidak bisa dibuka.';
				continue;
			}
			$out = array( 'title' => '', 'date' => '', 'text' => $t, 'videos' => array(), 'images' => array(), 'provider' => $name[ $cls ] );
			if ( preg_match( '/^\s*GAMBAR:\s*(.*)$/mi', $t, $m ) && preg_match_all( '#https?://[^\s<>"\']+#i', $m[1], $g ) ) {
				foreach ( $g[0] as $gu ) {
					$gu = esc_url_raw( html_entity_decode( $gu ) );
					if ( $gu && ! preg_match( '~(logo|icon|avatar|sprite|emoji|\.svg)~i', $gu ) ) {
						$out['images'][] = $gu;
					}
				}
				$out['images'] = array_slice( array_values( array_unique( $out['images'] ) ), 0, 6 );
			}
			if ( preg_match( '/^\s*JUDUL:\s*(.+)$/mi', $t, $m ) ) {
				$out['title'] = trim( $m[1] );
			}
			if ( preg_match( '/^\s*TANGGAL:\s*(.*)$/mi', $t, $m ) ) {
				$out['date'] = trim( $m[1] );
			}
			if ( preg_match( '/^\s*VIDEO:\s*(.*)$/mi', $t, $m ) && preg_match_all( '#(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([\w-]{11})#', $m[1], $v ) ) {
				$out['videos'] = array_values( array_unique( $v[1] ) );
			}
			$pos = stripos( $t, 'ISI:' );
			if ( false !== $pos ) {
				$out['text'] = trim( substr( $t, $pos + 4 ) );
			}
			return $out;
		}
		return new WP_Error( 'gwp_read', $errs ? implode( ' | ', $errs ) : 'Tidak ada API key AI.' );
	}

	public static function has_key() {
		$main = (bool) GWP_Settings::get( 'claude' === GWP_Settings::get( 'provider' ) ? 'claude_api_key' : 'api_key' );
		return $main || ( GWP_Settings::get( 'provider_fallback' ) && ( GWP_Settings::get( 'claude_api_key' ) || GWP_Settings::get( 'api_key' ) ) );
	}
}
