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

	public static function generate( $parts, $system, $schema = null, $temperature = null ) {
		$key   = GWP_Settings::get( 'claude_api_key' );
		$model = GWP_Settings::get( 'claude_model' );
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
		$clean = preg_replace( '/^\s*```(?:json)?\s*|\s*```\s*$/i', '', trim( $text ) );
		$json  = json_decode( $clean, true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'gwp_json', 'Format jawaban Claude tidak valid. Coba ulangi.' );
		}
		return $json;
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

	private static function request_with_retry( $key, $model, $body ) {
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
				$res = wp_remote_post( self::BASE . 'messages', array(
					'timeout' => 240,
					'headers' => array(
						'content-type'      => 'application/json',
						'x-api-key'         => $key,
						'anthropic-version' => self::VERSION,
					),
					'body'    => wp_json_encode( $body ),
				) );

				if ( is_wp_error( $res ) ) {
					$last = new WP_Error( 'gwp_http', 'Gagal menghubungi Claude: ' . $res->get_error_message() );
					break;
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
				$data = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( 200 === $code ) {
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

	public static function list_models() {
		$key = GWP_Settings::get( 'claude_api_key' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_no_key', 'Simpan API key Claude dulu.' );
		}
		$res = wp_remote_get( self::BASE . 'models?limit=100', array(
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

/** Pemilih penyedia AI sesuai pengaturan. */
class GWP_AI {
	public static function client() {
		return 'claude' === GWP_Settings::get( 'provider' ) ? 'GWP_Claude' : 'GWP_Gemini';
	}
	/** Catatan bila penyedia cadangan dipakai (ditampilkan di editor). */
	public static $note = '';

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
		$main = self::client();
		$res  = call_user_func( array( $main, $fn ), $parts, $system, $schema, $temperature );
		if ( ! is_wp_error( $res ) || ! GWP_Settings::get( 'provider_fallback' ) ) {
			return $res;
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
		$main  = self::client();
		$order = array( $main );
		if ( GWP_Settings::get( 'provider_fallback' ) ) {
			$other = 'GWP_Claude' === $main ? 'GWP_Gemini' : 'GWP_Claude';
			if ( GWP_Settings::get( 'GWP_Claude' === $other ? 'claude_api_key' : 'api_key' ) ) {
				$order[] = $other;
			}
		}
		$name = array( 'GWP_Claude' => 'Claude', 'GWP_Gemini' => 'Gemini' );
		$errs = array();
		foreach ( $order as $i => $cls ) {
			if ( ! GWP_Settings::get( 'GWP_Claude' === $cls ? 'claude_api_key' : 'api_key' ) ) {
				$errs[] = $name[ $cls ] . ': API key belum diisi.';
				continue;
			}
			$res = $cls::research( $prompt, $system, $max_uses );
			if ( ! is_wp_error( $res ) ) {
				$res['provider'] = $name[ $cls ];
				if ( $i ) {
					self::$note = 'Riset web ' . $name[ $main ] . ' gagal, jadi memakai ' . $name[ $cls ] . '.';
				}
				return $res;
			}
			$errs[] = $name[ $cls ] . ': ' . $res->get_error_message();
		}
		return new WP_Error( 'gwp_research', 'Pencarian web gagal. ' . implode( ' | ', $errs ) );
	}

	public static function has_key() {
		$main = (bool) GWP_Settings::get( 'claude' === GWP_Settings::get( 'provider' ) ? 'claude_api_key' : 'api_key' );
		return $main || ( GWP_Settings::get( 'provider_fallback' ) && ( GWP_Settings::get( 'claude_api_key' ) || GWP_Settings::get( 'api_key' ) ) );
	}
}
