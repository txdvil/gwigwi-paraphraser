<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Riset web tanpa alat pencarian bawaan AI: cari lewat Serper (hasil Google) atau Brave Search API,
 * ambil isi beberapa halaman teratas, lalu dirangkum oleh penyedia AI utama (mis. Claude lewat router).
 * Dipakai bila router tidak mendukung web search Claude, atau sebagai cadangan sebelum Gemini.
 */
class GWP_Search {

	public static function engine() {
		if ( '' !== trim( (string) GWP_Settings::get( 'serper_api_key' ) ) ) {
			return 'serper';
		}
		if ( '' !== trim( (string) GWP_Settings::get( 'brave_api_key' ) ) ) {
			return 'brave';
		}
		return '';
	}

	public static function available() {
		return '' !== self::engine();
	}

	public static function label() {
		return 'serper' === self::engine() ? 'Google (Serper)' : 'Brave Search';
	}

	/**
	 * @return array|WP_Error { text, sources[], searches }
	 */
	public static function research( $prompt, $system, $max_uses = 6 ) {
		if ( ! self::available() ) {
			return new WP_Error( 'gwp_search_key', 'API key Serper/Brave belum diisi (Pengaturan → tab Gambar).' );
		}
		$queries = self::queries( $prompt, min( 3, max( 1, (int) ceil( $max_uses / 2 ) ) ) );
		if ( is_wp_error( $queries ) ) {
			return $queries;
		}
		$results = array();
		$extra   = array();
		$errs    = array();
		$n       = 0;
		foreach ( $queries as $q ) {
			$r = self::search( $q );
			$n++;
			if ( is_wp_error( $r ) ) {
				$errs[] = $r->get_error_message();
				continue;
			}
			foreach ( $r['results'] as $it ) {
				$u = $it['url'];
				if ( $u && ! isset( $results[ $u ] ) ) {
					$results[ $u ] = $it;
				}
			}
			$extra = array_merge( $extra, $r['extra'] );
		}
		if ( ! $results ) {
			return new WP_Error( 'gwp_search', self::label() . ': tidak ada hasil' . ( $errs ? ' (' . implode( ' | ', array_unique( $errs ) ) . ')' : '' ) . '.' );
		}
		$results = array_slice( array_values( $results ), 0, 12 );

		// Isi halaman dari 3 hasil teratas agar fakta tidak hanya dari cuplikan.
		$fetched = 0;
		foreach ( $results as $i => $it ) {
			if ( $fetched >= 3 ) {
				break;
			}
			$body = self::page_text( $it['url'] );
			if ( '' !== $body ) {
				$results[ $i ]['body'] = $body;
				$fetched++;
			}
		}

		$block = '';
		foreach ( $results as $i => $it ) {
			$block .= '[' . ( $i + 1 ) . '] ' . $it['title'] . ( $it['date'] ? ' (' . $it['date'] . ')' : '' ) . "\nURL: " . $it['url'] . "\nCuplikan: " . $it['snippet'] . "\n";
			if ( ! empty( $it['body'] ) ) {
				$block .= 'Isi halaman (dipotong): ' . $it['body'] . "\n";
			}
			$block .= "\n";
		}
		if ( $extra ) {
			$block .= "Pertanyaan yang juga sering dicari orang:\n- " . implode( "\n- ", array_slice( array_unique( $extra ), 0, 12 ) ) . "\n";
		}

		$user = $prompt . "\n\n---\nHASIL PENCARIAN WEB (" . self::label() . ', ' . wp_date( 'j F Y' ) . ")\nKata kunci: " . implode( '; ', $queries ) . "\n\n" . $block;
		$sys  = trim( $system ) . "\n\nAnda tidak bisa membuka web sendiri; gunakan HANYA hasil pencarian yang diberikan sebagai sumber fakta terbaru. Sebut nomor sumber [n] di akhir poin yang memakainya. Bila hasil pencarian tidak memuat suatu hal, katakan tidak ditemukan; jangan mengarang.";
		$text = GWP_AI::generate( array( array( 'text' => $user ) ), $sys );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$sources = array();
		foreach ( $results as $it ) {
			$sources[] = array( 'url' => $it['url'], 'title' => $it['title'] );
		}
		return array( 'text' => trim( (string) $text ), 'sources' => $sources, 'searches' => $n, 'cited' => 0 );
	}

	/** Kata kunci pencarian dari instruksi riset (model hemat). */
	private static function queries( $prompt, $max ) {
		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'queries' => array( 'type' => 'ARRAY', 'items' => array( 'type' => 'STRING' ) ),
			),
			'required'   => array( 'queries' ),
		);
		$sys = 'Buat kata kunci pencarian Google yang paling efektif untuk mengerjakan tugas riset berikut. Maksimal ' . (int) $max . ' kata kunci, masing-masing 2–8 kata, dalam bahasa yang paling mungkin memberi hasil terbaik (boleh Indonesia, Inggris, Jepang, atau Korea sesuai topik). Tanggal sekarang: ' . wp_date( 'j F Y' ) . '.';
		$res = GWP_AI::helper( 'generate_json', array( array( 'text' => mb_substr( $prompt, 0, 4000 ) ) ), $sys, $schema, 0.2 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( (array) ( $res['queries'] ?? array() ) as $q ) {
			$q = trim( sanitize_text_field( (string) $q ) );
			if ( '' !== $q ) {
				$out[] = $q;
			}
		}
		$out = array_slice( array_values( array_unique( $out ) ), 0, $max );
		return $out ? $out : new WP_Error( 'gwp_search_q', 'Gagal menyusun kata kunci pencarian.' );
	}

	/** @return array|WP_Error { results: [{title,url,snippet,date}], extra: [pertanyaan terkait] } */
	public static function search( $q ) {
		return 'serper' === self::engine() ? self::serper( $q ) : self::brave( $q );
	}

	private static function serper( $q ) {
		$res = wp_remote_post( 'https://google.serper.dev/search', array(
			'timeout' => 20,
			'headers' => array(
				'X-API-KEY'    => trim( (string) GWP_Settings::get( 'serper_api_key' ) ),
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode( array( 'q' => $q, 'num' => 10, 'gl' => 'id', 'hl' => 'id' ) ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_search', 'Serper tidak bisa dihubungi: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = is_array( $data ) ? ( $data['message'] ?? '' ) : '';
			return new WP_Error( 'gwp_search', 'Serper error: ' . ( ( 401 === $code || 403 === $code ) ? 'API key ditolak atau kredit habis' : 'HTTP ' . $code ) . ( $msg ? ' (' . $msg . ')' : '' ) );
		}
		$out = array();
		if ( ! empty( $data['answerBox'] ) ) {
			$ab = $data['answerBox'];
			$sn = trim( (string) ( $ab['answer'] ?? ( $ab['snippet'] ?? '' ) ) );
			if ( $sn && ! empty( $ab['link'] ) ) {
				$out[] = self::item( $ab['title'] ?? $q, $ab['link'], $sn, '' );
			}
		}
		foreach ( array( 'topStories', 'news' ) as $k ) {
			foreach ( (array) ( $data[ $k ] ?? array() ) as $r ) {
				$out[] = self::item( $r['title'] ?? '', $r['link'] ?? '', $r['snippet'] ?? '', $r['date'] ?? '' );
			}
		}
		foreach ( (array) ( $data['organic'] ?? array() ) as $r ) {
			$out[] = self::item( $r['title'] ?? '', $r['link'] ?? '', $r['snippet'] ?? '', $r['date'] ?? '' );
		}
		$extra = array();
		foreach ( (array) ( $data['peopleAlsoAsk'] ?? array() ) as $r ) {
			if ( ! empty( $r['question'] ) ) {
				$extra[] = sanitize_text_field( $r['question'] );
			}
		}
		foreach ( (array) ( $data['relatedSearches'] ?? array() ) as $r ) {
			if ( ! empty( $r['query'] ) ) {
				$extra[] = sanitize_text_field( $r['query'] );
			}
		}
		return array( 'results' => array_values( array_filter( $out ) ), 'extra' => $extra );
	}

	private static function brave( $q ) {
		$res = wp_remote_get( add_query_arg( array( 'q' => rawurlencode( $q ), 'count' => 10, 'extra_snippets' => 'true' ), 'https://api.search.brave.com/res/v1/web/search' ), array(
			'timeout' => 20,
			'headers' => array(
				'Accept'               => 'application/json',
				'X-Subscription-Token' => trim( (string) GWP_Settings::get( 'brave_api_key' ) ),
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_search', 'Brave Search tidak bisa dihubungi: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = $data['error']['detail'] ?? '';
			return new WP_Error( 'gwp_search', 'Brave Search error: HTTP ' . $code . ( $msg ? ' (' . $msg . ')' : '' ) );
		}
		$out = array();
		foreach ( (array) ( $data['news']['results'] ?? array() ) as $r ) {
			$out[] = self::item( $r['title'] ?? '', $r['url'] ?? '', $r['description'] ?? '', $r['age'] ?? '' );
		}
		foreach ( (array) ( $data['web']['results'] ?? array() ) as $r ) {
			$sn = (string) ( $r['description'] ?? '' );
			if ( ! empty( $r['extra_snippets'] ) ) {
				$sn .= ' … ' . implode( ' … ', array_slice( (array) $r['extra_snippets'], 0, 3 ) );
			}
			$out[] = self::item( $r['title'] ?? '', $r['url'] ?? '', $sn, $r['age'] ?? '' );
		}
		$extra = array();
		foreach ( (array) ( $data['faq']['results'] ?? array() ) as $r ) {
			if ( ! empty( $r['question'] ) ) {
				$extra[] = sanitize_text_field( $r['question'] );
			}
		}
		return array( 'results' => array_values( array_filter( $out ) ), 'extra' => $extra );
	}

	private static function item( $title, $url, $snippet, $date ) {
		$url = esc_url_raw( (string) $url );
		if ( ! $url ) {
			return null;
		}
		return array(
			'title'   => sanitize_text_field( wp_strip_all_tags( (string) $title ) ),
			'url'     => $url,
			'snippet' => sanitize_text_field( wp_strip_all_tags( (string) $snippet ) ),
			'date'    => sanitize_text_field( (string) $date ),
		);
	}

	/** Teks utama sebuah halaman (maks. ±2.500 karakter); kosong bila gagal. */
	private static function page_text( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! $host || preg_match( '~(^|\.)(youtube\.com|youtu\.be|x\.com|twitter\.com|instagram\.com|facebook\.com|tiktok\.com)$~', $host ) ) {
			return '';
		}
		$res = wp_remote_get( $url, array(
			'timeout'             => 8,
			'redirection'         => 3,
			'limit_response_size' => 600000,
			'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
		) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return '';
		}
		$html = (string) wp_remote_retrieve_body( $res );
		if ( false === stripos( (string) wp_remote_retrieve_header( $res, 'content-type' ), 'html' ) ) {
			return '';
		}
		$html = preg_replace( '~<(script|style|noscript|svg|nav|header|footer|aside|form)\b[^>]*>.*?</\1>~is', ' ', $html );
		$text = '';
		if ( preg_match_all( '~<(p|h1|h2|h3|li)\b[^>]*>(.*?)</\1>~is', $html, $m ) ) {
			foreach ( $m[2] as $chunk ) {
				$t = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $chunk ), ENT_QUOTES, 'UTF-8' ) ) );
				if ( mb_strlen( $t ) >= 30 ) {
					$text .= $t . "\n";
				}
				if ( mb_strlen( $text ) > 2500 ) {
					break;
				}
			}
		}
		return mb_substr( trim( $text ), 0, 2500 );
	}
}
