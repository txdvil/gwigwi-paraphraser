<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sumber dari URL: ambil halaman press release (website resmi) dan ekstrak
 * judul, isi utama, gambar, dan video YouTube. URL ke file PDF/DOCX diteruskan sebagai file.
 */
class GWP_Url {

	public static function init() {
		add_action( 'wp_ajax_gwp_fetch_url', array( __CLASS__, 'ajax_fetch' ) );
	}

	public static function ajax_fetch() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 240 ); // phpcs:ignore
		}
		$url = isset( $_POST['url'] ) ? trim( (string) wp_unslash( $_POST['url'] ) ) : ''; // phpcs:ignore
		if ( $url && ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$url = esc_url_raw( $url );
		if ( ! $url || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			wp_send_json_error( array( 'message' => 'URL tidak valid.' ) );
		}
		$r = self::fetch_full( $url, ! empty( $_POST['no_ai'] ) ); // phpcs:ignore
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( $r );
	}

	/** Normalisasi URL dari input; '' bila tidak valid. */
	public static function clean_url( $url ) {
		$url = trim( (string) $url );
		if ( $url && ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$url = esc_url_raw( $url );
		return $url && filter_var( $url, FILTER_VALIDATE_URL ) ? $url : '';
	}

	/**
	 * Ambil halaman lengkap: unduh langsung (dengan percobaan ulang), bila diblokir/tipis dibaca lewat AI,
	 * lalu cari video yang hilang. Dipakai AJAX langsung dan job latar belakang (fetch_url).
	 * @return array|WP_Error
	 */
	public static function fetch_full( $url, $no_ai = false ) {
		try {
			$r = self::fetch_full_raw( $url, $no_ai );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'gwp_url', 'Kesalahan server saat membaca halaman: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
		}
		if ( is_array( $r ) ) {
			foreach ( array( 'text', 'title', 'site', 'date' ) as $k ) {
				if ( isset( $r[ $k ] ) && is_string( $r[ $k ] ) ) {
					$r[ $k ] = self::utf8( $r[ $k ] );
				}
			}
		}
		return $r;
	}

	private static function fetch_full_raw( $url, $no_ai ) {
		$r = self::fetch( $url );
		// Diblokir anti-bot atau isi tidak ditemukan/tipis: coba pembaca halaman (browser di server pihak ketiga) sebelum AI.
		if ( is_wp_error( $r ) || ( 'html' === ( $r['type'] ?? '' ) && ! empty( $r['thin'] ) ) ) {
			$rd = self::via_reader( $url );
			if ( is_array( $rd ) && (int) $rd['words'] > ( is_wp_error( $r ) ? 0 : (int) ( $r['words'] ?? 0 ) + 20 ) ) {
				$rd['why'] = is_wp_error( $r ) ? preg_replace( '/\s*Simpan halaman.*$/s', '', $r->get_error_message() ) : 'halaman hanya terbaca ±' . (int) $r['words'] . ' kata.';
				$r         = $rd;
			}
		}
		// Diblokir situs (anti-bot) atau hanya terbaca sedikit: minta AI membuka halamannya
		// (Claude web fetch / Gemini URL context mengambil halaman dari server mereka sendiri).
		$blocked = is_wp_error( $r );
		$thin    = ! $blocked && 'html' === ( $r['type'] ?? '' ) && ! empty( $r['thin'] );
		if ( ( $blocked || $thin ) && GWP_AI::has_key() && ! $no_ai ) {
			$ai = GWP_AI::read_url( $url );
			if ( ! is_wp_error( $ai ) ) {
				$words = self::words( $ai['text'] );
				if ( $blocked || $words > (int) ( $r['words'] ?? 0 ) + 20 ) {
					$base = $blocked ? array(
						'type'   => 'html',
						'url'    => $url,
						'title'  => '',
						'site'   => preg_replace( '/^www\./i', '', (string) wp_parse_url( $url, PHP_URL_HOST ) ),
						'date'   => '',
						'images' => array(),
						'videos' => array(),
					) : $r;
					$base['title']  = $base['title'] ? $base['title'] : $ai['title'];
					$base['date']   = $base['date'] ? $base['date'] : $ai['date'];
					$base['text']   = mb_substr( $ai['text'], 0, 30000 );
					$base['videos'] = array_values( array_unique( array_merge( (array) ( $base['videos'] ?? array() ), $ai['videos'] ) ) );
					$base['images'] = array_slice( array_values( array_unique( array_merge( (array) ( $base['images'] ?? array() ), (array) ( $ai['images'] ?? array() ) ) ) ), 0, 12 );
					$base['words']  = $words;
					$base['thin']   = $words < 100;
					$base['via']    = $ai['provider'];
					$base['why']    = $blocked ? preg_replace( '/\s*Simpan halaman.*$/s', '', $r->get_error_message() ) : 'halaman hanya terbaca ±' . (int) $r['words'] . ' kata.';
					return self::recover_videos( $base );
				}
			} elseif ( $blocked ) {
				$srv = preg_replace( '/\s*Simpan halaman.*$/s', '', $r->get_error_message() );
				return new WP_Error( 'gwp_url', $srv . ' AI juga sudah mencoba membuka halaman, tapi gagal (' . $ai->get_error_message() . '). Simpan halaman sebagai PDF dari browser (Ctrl+P → Simpan sebagai PDF) lalu upload, atau salin teksnya ke Tempel teks.' );
			}
		}
		if ( $blocked ) {
			return $r;
		}
		return 'html' === ( $r['type'] ?? '' ) ? self::recover_videos( $r ) : $r;
	}

	/**
	 * Baca halaman lewat layanan pembaca yang membuka halaman dengan browser sungguhan:
	 * Jina Reader (HTML hasil render → parser biasa, gambar ikut terbaca), lalu Serper Scrape (teks saja).
	 * @return array|WP_Error
	 */
	public static function via_reader( $url ) {
		$errs = array();
		$head = array(
			'X-Return-Format' => 'html',
			'X-Timeout'       => '25',
			'Accept'          => 'text/html',
		);
		$jk = trim( (string) GWP_Settings::get( 'jina_api_key' ) );
		if ( $jk ) {
			$head['Authorization'] = 'Bearer ' . $jk;
		}
		$res = wp_remote_get( 'https://r.jina.ai/' . $url, array( 'timeout' => 45, 'headers' => $head, 'limit_response_size' => 8 * 1048576 ) );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 200 === $code ) {
			$body = (string) wp_remote_retrieve_body( $res );
			if ( false !== stripos( substr( $body, 0, 5000 ), '<html' ) || false !== stripos( substr( $body, 0, 5000 ), '<body' ) ) {
				$p = self::parse_html( $body, $url, 'text/html; charset=utf-8' );
				if ( is_array( $p ) && (int) ( $p['words'] ?? 0 ) >= 60 ) {
					$p['via'] = 'Jina Reader';
					return $p;
				}
				$errs[] = 'Jina: ' . ( is_wp_error( $p ) ? $p->get_error_message() : 'isi tipis' );
			} else {
				$errs[] = 'Jina: jawaban bukan HTML';
			}
		} else {
			$errs[] = 'Jina: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code . ( 429 === $code ? ' (batas gratis, isi API key Jina)' : '' ) );
		}

		$sk = trim( (string) GWP_Settings::get( 'serper_api_key' ) );
		if ( $sk ) {
			$res  = wp_remote_post( 'https://scrape.serper.dev', array(
				'timeout' => 45,
				'headers' => array( 'X-API-KEY' => $sk, 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'url' => $url ) ),
			) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			$data = 200 === $code ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
			$text = is_array( $data ) ? trim( (string) ( $data['text'] ?? '' ) ) : '';
			if ( '' !== $text && self::words( $text ) >= 60 ) {
				$meta = (array) ( $data['metadata'] ?? array() );
				$text = mb_substr( $text, 0, 30000 );
				$imgs = array();
				foreach ( array( 'og:image', 'twitter:image' ) as $k ) {
					if ( ! empty( $meta[ $k ] ) ) {
						$imgs[] = esc_url_raw( $meta[ $k ] );
					}
				}
				return array(
					'type'   => 'html',
					'url'    => $url,
					'title'  => sanitize_text_field( $meta['og:title'] ?? ( $meta['title'] ?? '' ) ),
					'site'   => self::site_name( $url, (string) ( $meta['og:site_name'] ?? '' ) ),
					'date'   => sanitize_text_field( $meta['article:published_time'] ?? '' ),
					'text'   => $text,
					'images' => array_values( array_unique( array_filter( $imgs ) ) ),
					'videos' => array(),
					'words'  => self::words( $text ),
					'thin'   => false,
					'via'    => 'Serper Scrape',
				);
			}
			$errs[] = 'Serper: ' . ( is_wp_error( $res ) ? $res->get_error_message() : ( 200 === $code ? 'isi tipis' : 'HTTP ' . $code ) );
		}
		return new WP_Error( 'gwp_reader', implode( ' | ', $errs ) );
	}

	/**
	 * @return array|WP_Error
	 */
	/** Unduh halaman; gangguan sementara (timeout, HTTP 5xx/429) dicoba ulang sampai 3 kali dengan jeda. */
	private static function get( $url, $max_mb ) {
		$agents = array(
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130 Safari/537.36',
			'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
		);
		$res = null;
		foreach ( $agents as $i => $ua ) {
			if ( $i ) {
				sleep( 2 * $i ); // jeda 2 lalu 4 detik
			}
			$res  = wp_safe_remote_get( $url, array(
				'timeout'             => 25,
				'redirection'         => 5,
				'limit_response_size' => max( 6, $max_mb ) * 1048576,
				'user-agent'          => $ua,
				'headers'             => array(
					'Accept'          => 'text/html,application/xhtml+xml,application/pdf;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'id,en;q=0.8,ja;q=0.6,ko;q=0.5',
				),
			) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( $code && $code < 500 && 429 !== $code ) {
				break; // berhasil, atau ditolak permanen (403/404): tidak perlu diulang
			}
		}
		return $res;
	}

	public static function fetch( $url ) {
		$max_mb = max( 1, (int) GWP_Settings::get( 'max_file_mb' ) );
		$res    = self::get( $url, $max_mb );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_url', 'Gagal membuka URL: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		$type = strtolower( (string) wp_remote_retrieve_header( $res, 'content-type' ) );
		$final = $url;
		if ( isset( $res['http_response'] ) && method_exists( $res['http_response'], 'get_response_object' ) ) {
			$obj = $res['http_response']->get_response_object();
			if ( ! empty( $obj->url ) ) {
				$final = $obj->url;
			}
		}
		if ( 202 === $code || 403 === $code || 503 === $code ) {
			return new WP_Error( 'gwp_url', 'Situs menolak diakses server (HTTP ' . $code . ', mungkin proteksi anti-bot). Simpan halaman sebagai PDF dari browser (Ctrl+P → Simpan sebagai PDF) lalu upload.' );
		}
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'gwp_url', 'Halaman menjawab HTTP ' . $code . ( $code >= 500 ? ' setelah 3 kali percobaan (server situs sedang bermasalah)' : '' ) . '.' );
		}

		// File langsung (PDF / DOCX).
		$path = strtolower( (string) wp_parse_url( $final, PHP_URL_PATH ) );
		$is_pdf  = false !== strpos( $type, 'application/pdf' ) || ( '%PDF' === substr( $body, 0, 4 ) );
		$is_docx = false !== strpos( $type, 'officedocument.wordprocessingml' ) || ( 'PK' === substr( $body, 0, 2 ) && preg_match( '/\.docx$/', $path ) );
		if ( $is_pdf || $is_docx ) {
			if ( strlen( $body ) > $max_mb * 1048576 ) {
				return new WP_Error( 'gwp_url', 'File lebih dari ' . $max_mb . ' MB.' );
			}
			$name = sanitize_file_name( wp_basename( $path ) );
			if ( ! preg_match( '/\.(pdf|docx)$/i', $name ) ) {
				$name = 'press-release.' . ( $is_pdf ? 'pdf' : 'docx' );
			}
			return array(
				'type' => 'file',
				'name' => $name,
				'mime' => $is_pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'b64'  => base64_encode( $body ), // phpcs:ignore
				'url'  => $final,
				'site' => self::site_name( $final, '' ),
			);
		}
		if ( false === strpos( $type, 'html' ) && false === stripos( substr( $body, 0, 2000 ), '<html' ) ) {
			return new WP_Error( 'gwp_url', 'URL ini bukan halaman web atau file PDF/DOCX (' . ( $type ? $type : 'tipe tidak dikenal' ) . ').' );
		}
		return self::parse_html( $body, $final, $type );
	}

	/* ---------------- HTML ---------------- */

	public static function parse_html( $html, $url, $type = '' ) {
		// Ubah ke UTF-8.
		$charset = '';
		if ( preg_match( '/charset=([\w-]+)/i', $type, $m ) || preg_match( '/<meta[^>]+charset=["\']?([\w-]+)/i', substr( $html, 0, 4000 ), $m ) ) {
			$charset = strtoupper( $m[1] );
		}
		if ( $charset && 'UTF-8' !== $charset && function_exists( 'mb_convert_encoding' ) ) {
			$conv = @mb_convert_encoding( $html, 'UTF-8', $charset ); // phpcs:ignore
			if ( $conv ) {
				$html = $conv;
			}
		}
		$html = self::utf8( $html );
		$prev = libxml_use_internal_errors( true );
		$dom  = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp = new DOMXPath( $dom );

		$meta = function ( $names ) use ( $xp ) {
			foreach ( (array) $names as $n ) {
				$q = $xp->query( '//meta[@property="' . $n . '" or @name="' . $n . '" or @itemprop="' . $n . '"]/@content' );
				if ( $q && $q->length && trim( $q->item( 0 )->nodeValue ) ) {
					return trim( $q->item( 0 )->nodeValue );
				}
			}
			return '';
		};
		$title = $meta( array( 'og:title', 'twitter:title' ) );
		if ( ! $title ) {
			$t     = $xp->query( '//title' );
			$title = $t && $t->length ? trim( $t->item( 0 )->textContent ) : '';
		}
		$site  = self::site_name( $url, $meta( array( 'og:site_name', 'application-name' ) ) );
		$date  = $meta( array( 'article:published_time', 'datePublished', 'pubdate', 'publish-date', 'date' ) );
		$ogimg = $meta( array( 'og:image', 'og:image:url', 'twitter:image' ) );
		$desc  = $meta( array( 'og:description', 'description' ) );

		// Situs berbasis JavaScript: isi artikel sering ada di data JSON dalam <script> (dibaca sebelum script dibuang).
		$script_blob = '';
		$json_text   = self::text_from_scripts( $xp, $script_blob );

		// Buang bagian yang bukan isi.
		$junk = '//script|//style|//noscript|//template|//svg|//form|//button|//nav|//footer|//aside|//header[not(ancestor::article)]'
			. '|//*[contains(concat(" ",normalize-space(@class)," ")," menu ") or contains(@class,"navbar") or contains(@class,"breadcrumb") or contains(@class,"share") or contains(@class,"social") or contains(@class,"related") or contains(@class,"comment") or contains(@class,"cookie") or contains(@class,"newsletter") or contains(@class,"sidebar") or contains(@class,"advert") or contains(@id,"sidebar") or contains(@id,"footer") or contains(@id,"comments") or contains(@id,"cookie") or @role="navigation" or @aria-hidden="true"]';
		// Jangan buang pembungkus halaman: <html>/<body> atau elemen yang memuat sebagian besar teks halaman
		// (mis. ANN memberi <html> class "sidebar-mode-1", situs lain "content-sidebar-wrap").
		$bodies   = $xp->query( '//body' );
		$body_len = $bodies && $bodies->length ? mb_strlen( trim( $bodies->item( 0 )->textContent ) ) : 0;
		foreach ( iterator_to_array( $xp->query( $junk ) ) as $n ) {
			if ( ! $n->parentNode || in_array( strtolower( $n->nodeName ), array( 'html', 'body', 'main', 'article' ), true ) ) {
				continue;
			}
			if ( $body_len > 0 && ! in_array( strtolower( $n->nodeName ), array( 'script', 'style', 'noscript', 'template', 'svg', 'nav', 'footer', 'aside', 'form', 'button' ), true )
				&& mb_strlen( trim( $n->textContent ) ) > 0.6 * $body_len && $n->getElementsByTagName( 'p' )->length >= 3 ) {
				continue;
			}
			$n->parentNode->removeChild( $n );
		}

		$main = self::main_node( $xp );
		if ( ! $main ) {
			return new WP_Error( 'gwp_url', 'Isi halaman tidak ditemukan.' );
		}
		$text = self::to_text( $main );
		// Batasi panjang (halaman rilis kadang memuat daftar rilis lain/info perusahaan yang panjang).
		if ( mb_strlen( $text ) > 30000 ) {
			$text = mb_substr( $text, 0, 30000 ) . "\n\n[…teks dipotong]";
		}
		$from_json = false;
		if ( $json_text && self::words( $json_text ) > max( 120, self::words( $text ) * 1.5 ) ) {
			$text      = $json_text;
			$from_json = true;
		}
		if ( mb_strlen( $text ) < 200 && $desc ) {
			$text = trim( $desc . "\n\n" . $text );
		}
		if ( mb_strlen( preg_replace( '/\s+/', '', $text ) ) < 150 ) {
			return new WP_Error( 'gwp_url', 'Isi halaman tidak bisa dibaca dari server (halaman dimuat dengan JavaScript atau dilindungi). Buka halamannya di browser, salin isi artikel, lalu pakai "Tempel teks"; atau simpan sebagai PDF (Ctrl+P) lalu upload.' );
		}

		// Video yang disematkan di dalam isi utama.
		$embeds = array();
		foreach ( $xp->query( './/iframe[@src or @data-src] | .//lite-youtube | .//*[@data-youtube-id or @data-video-id or @data-embed]', $main ) as $el ) {
			foreach ( array( 'src', 'data-src', 'videoid', 'data-youtube-id', 'data-video-id', 'data-embed' ) as $at ) {
				$v = $el->getAttribute( $at );
				if ( $v ) {
					$embeds[] = preg_match( '/^[A-Za-z0-9_-]{11}$/', $v ) ? 'https://www.youtube.com/watch?v=' . $v : $v;
				}
			}
		}

		// Link & gambar di isi utama.
		$urls    = $embeds;
		$anchors = array();
		foreach ( $main->getElementsByTagName( 'a' ) as $a ) {
			$h = self::abs( $a->getAttribute( 'href' ), $url );
			if ( $h ) {
				$urls[]    = $h;
				$anchors[] = array( $h, trim( $a->textContent ) . ' | ' . ( $a->parentNode ? mb_substr( trim( $a->parentNode->textContent ), 0, 200 ) : '' ) );
			}
		}
		$imgs   = array();
		$thumbs = array();
		if ( $ogimg ) {
			$imgs[] = self::abs( $ogimg, $url );
		}
		foreach ( $main->getElementsByTagName( 'img' ) as $im ) {
			$src = self::best_src( $im, $url );
			if ( ! $src ) {
				continue;
			}
			$thumbs[] = $src;
			$w = (int) $im->getAttribute( 'width' );
			if ( ( $w && $w < 200 ) || preg_match( '~(logo|icon|avatar|sprite|badge|emoji|pixel|spacer|\.svg)~i', $src . ' ' . $im->getAttribute( 'class' ) . ' ' . $im->getAttribute( 'alt' ) ) ) {
				continue;
			}
			$imgs[] = $src;
		}
		$imgs   = array_slice( array_values( array_unique( array_filter( $imgs ) ) ), 0, 12 );
		// Konteks tiap gambar (alt, keterangan, teks di sekitarnya) agar AI bisa menaruhnya di bagian yang membahasnya.
		$ctx_map = self::image_contexts( $main, $url );
		$imgs    = self::dedupe_images( $imgs );
		$img_ctx = array();
		foreach ( $imgs as $i => $u ) {
			$img_ctx[] = ( 0 === $i && $ogimg && self::abs( $ogimg, $url ) === $u && ! isset( $ctx_map[ $u ] ) ) ? '' : (string) ( $ctx_map[ $u ] ?? '' );
		}
		if ( $from_json && $script_blob ) {
			$urls[] = $script_blob; // video YouTube yang disebut di data JSON artikel
		}
		$videos = class_exists( 'GWP_Inbox' ) ? GWP_Inbox::find_videos( $text, $urls, $anchors, $thumbs ) : array();

		return array(
			'type'   => 'html',
			'url'    => $url,
			'title'  => sanitize_text_field( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ),
			'site'   => $site,
			'date'   => sanitize_text_field( $date ),
			'text'   => $text,
			'images' => $imgs,
			'img_ctx' => $img_ctx,
			'videos' => array_slice( $videos, 0, 10 ),
			'words'  => self::words( $text ),
			'thin'   => self::words( $text ) < 100,
		);
	}

	/** Perkiraan jumlah kata (huruf Jepang/Mandarin/Korea: 2 karakter ≈ 1 kata). */
	/**
	 * Halaman yang menyebut trailer/PV/teaser tapi videonya tidak terbaca (dimuat JavaScript, mis. Crunchyroll News,
	 * atau dibuang dari RSS): cari videonya di YouTube berdasarkan judul bagian tersebut.
	 * Dipakai Serper (Google Videos) bila API key ada, selain itu YouTube Data API.
	 */
	public static function recover_videos( $r ) {
		if ( ! empty( $r['videos'] ) || empty( $r['text'] ) ) {
			return $r;
		}
		$found = self::video_search( (string) $r['text'], (string) ( $r['title'] ?? '' ) );
		if ( $found['ids'] ) {
			$r['videos']       = $found['ids'];
			$r['video_search'] = $found['notes'];
		}
		return $r;
	}

	/** Baris judul video di teks: pendek dan mengandung kata trailer/PV/teaser/MV/dll. */
	public static function video_lines( $text, $title = '' ) {
		$text  = self::utf8( $text );
		$title = self::utf8( $title );
		$re    = '/\b(trailer|teaser|pv|cm|promotional video|promo video|music video|mv|opening|ending|announcement video|reveal video|gameplay video|cuplikan|予告|ティザー|PV)\b/iu';
		$lines = array();
		foreach ( preg_split( '/\R/u', $text ) as $l ) {
			$l = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $l ) ), " \t#*:-–—|" );
			$w = count( (array) preg_split( '/\s+/u', $l ) );
			if ( '' === $l || $w < 2 || $w > 14 || mb_strlen( $l ) > 140 || ! preg_match( $re, $l ) || preg_match( '/[.!?]$/u', $l ) ) {
				continue;
			}
			$lines[ mb_strtolower( $l ) ] = $l;
		}
		if ( ! $lines && $title && preg_match( $re, $title ) ) {
			$lines[] = $title;
		}
		return array_slice( array_values( $lines ), 0, 3 );
	}

	private static function vtokens( $s ) {
		$s   = remove_accents( mb_strtolower( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) ) );
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', $s ) as $w ) {
			if ( mb_strlen( $w ) >= 2 && ! in_array( $w, array( 'the', 'of', 'and', 'a', 'an', 'official', 'video', 'trailer', 'teaser', 'pv', 'mv', 'new', 'hd', '4k', 'full', 'english', 'sub', 'dub' ), true ) ) {
				$out[ $w ] = 1;
			}
		}
		return $out;
	}

	/** @return array ['ids' => [...], 'notes' => ['judul — channel', ...]] */
	public static function video_search( $text, $title = '' ) {
		$out = array( 'ids' => array(), 'notes' => array() );
		foreach ( self::video_lines( $text, $title ) as $q ) {
			$ck   = 'gwp_vs_' . md5( $q );
			$hits = get_transient( $ck );
			if ( ! is_array( $hits ) ) {
				$hits = self::video_query( $q );
				if ( is_wp_error( $hits ) ) {
					break; // key/kuota bermasalah: jangan coba baris lain
				}
				set_transient( $ck, $hits, DAY_IN_SECONDS );
			}
			$want = self::vtokens( $q );
			if ( count( $want ) < 2 ) {
				continue;
			}
			$best = null;
			$bsc  = 0;
			foreach ( $hits as $h ) {
				$have = self::vtokens( $h['title'] . ' ' . $h['channel'] );
				$sc   = count( array_intersect_key( $want, $have ) ) / count( $want );
				if ( $sc > $bsc ) {
					$best = $h;
					$bsc  = $sc;
				}
			}
			// Hanya bila judul video benar-benar cocok dengan judul bagian (≥75% kata penting).
			if ( $best && $bsc >= 0.75 && ! in_array( $best['id'], $out['ids'], true ) ) {
				$out['ids'][]   = $best['id'];
				$out['notes'][] = $best['title'] . ( $best['channel'] ? ' — ' . $best['channel'] : '' );
			}
		}
		return $out;
	}

	/** @return array|WP_Error daftar [id, title, channel] */
	private static function video_query( $q ) {
		$serper = trim( (string) GWP_Settings::get( 'serper_api_key' ) );
		if ( $serper ) {
			$res = wp_remote_post( 'https://google.serper.dev/videos', array(
				'timeout' => 20,
				'headers' => array( 'X-API-KEY' => $serper, 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'q' => $q, 'num' => 10 ) ),
			) );
			$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
			if ( is_array( $data ) && isset( $data['videos'] ) ) {
				$out = array();
				foreach ( (array) $data['videos'] as $v ) {
					$ids = GWP_Inbox::youtube_ids( (string) ( $v['link'] ?? '' ) );
					if ( $ids ) {
						$out[] = array( 'id' => $ids[0], 'title' => (string) ( $v['title'] ?? '' ), 'channel' => (string) ( $v['channel'] ?? '' ) );
					}
				}
				return $out;
			}
		}
		$key = class_exists( 'GWP_YouTube' ) ? GWP_YouTube::api_key() : '';
		if ( ! $key ) {
			return new WP_Error( 'gwp_vs', 'Tidak ada API key Serper/YouTube.' );
		}
		$res = wp_remote_get( add_query_arg( array(
			'part'       => 'snippet',
			'type'       => 'video',
			'maxResults' => 8,
			'q'          => rawurlencode( $q ),
			'key'        => $key,
		), 'https://www.googleapis.com/youtube/v3/search' ), array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'gwp_vs', 'Pencarian YouTube gagal.' );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$out  = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $it ) {
			if ( ! empty( $it['id']['videoId'] ) ) {
				$out[] = array( 'id' => $it['id']['videoId'], 'title' => html_entity_decode( (string) ( $it['snippet']['title'] ?? '' ), ENT_QUOTES, 'UTF-8' ), 'channel' => (string) ( $it['snippet']['channelTitle'] ?? '' ) );
			}
		}
		return $out;
	}

	/** Perbaiki byte UTF-8 rusak (fungsi preg …/u gagal total pada teks seperti ini). */
	public static function utf8( $s ) {
		$s = (string) $s;
		if ( '' === $s || mb_check_encoding( $s, 'UTF-8' ) ) {
			return $s;
		}
		return function_exists( 'mb_scrub' ) ? mb_scrub( $s, 'UTF-8' ) : (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' );
	}

	public static function words( $t ) {
		$t   = self::utf8( $t );
		$cjk = preg_match_all( '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ac00}-\x{d7af}]/u', $t );
		$lat = count( (array) preg_split( '/\s+/u', trim( preg_replace( '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ac00}-\x{d7af}]/u', ' ', $t ) ), -1, PREG_SPLIT_NO_EMPTY ) );
		return $lat + (int) ceil( $cjk / 2 );
	}

	/**
	 * Ambil isi artikel dari data JSON di <script> (JSON-LD articleBody, __NEXT_DATA__, data CMS seperti
	 * Storyblok/Contentful/WordPress REST). Dipakai bila teks HTML biasa terlalu sedikit.
	 */
	private static function text_from_scripts( $xp, &$blob ) {
		$cands = array();
		$blob  = '';
		foreach ( $xp->query( '//script' ) as $sc ) {
			$js = (string) $sc->textContent;
			if ( strlen( $js ) < 300 ) {
				continue;
			}
			$type = strtolower( (string) $sc->getAttribute( 'type' ) );
			if ( false !== strpos( $type, 'javascript' ) && preg_match( '/^\s*(function|var |let |const |!function|\(function)/', $js ) && ! preg_match( '/__(NEXT|NUXT|INITIAL|APOLLO|PRELOADED)/', $js ) ) {
				continue; // kode biasa, bukan data
			}
			$blob .= "\n" . substr( $js, 0, 2000000 );
			// 1) JSON-LD articleBody.
			if ( false !== strpos( $type, 'ld+json' ) ) {
				$d = json_decode( $js, true );
				if ( is_array( $d ) ) array_walk_recursive( $d, function ( $v, $k ) use ( &$cands ) {
					if ( 'articleBody' === $k && is_string( $v ) ) {
						$cands[] = $v;
					}
				} );
			}
			// 2) Field teks panjang bernama body/content/html/articleBody/markdown.
			if ( preg_match_all( '/"(?:body|content|contentHtml|content_html|html|articleBody|article_body|markdown|rendered|bodyHtml|text_html)"\s*:\s*"((?:\\\\.|[^"\\\\]){300,})"/u', $js, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$v = json_decode( '"' . $raw . '"' );
					if ( is_string( $v ) ) {
						$cands[] = $v;
					}
				}
			}
			// 3) Rich text (Storyblok/Contentful/Portable Text): potongan {"type":"text","text":"…"} berurutan.
			if ( preg_match_all( '/\{[^{}]*?"(?:type|nodeType|_type)"\s*:\s*"(?:text|span)"[^{}]*?"(?:text|value)"\s*:\s*"((?:\\\\.|[^"\\\\])*)"|\{[^{}]*?"(?:text|value)"\s*:\s*"((?:\\\\.|[^"\\\\])*)"[^{}]*?"(?:type|nodeType|_type)"\s*:\s*"(?:text|span)"/u', $js, $m, PREG_SET_ORDER ) ) {
				$parts = array();
				foreach ( $m as $mm ) {
					$v = json_decode( '"' . ( '' !== $mm[1] ? $mm[1] : ( $mm[2] ?? '' ) ) . '"' );
					if ( is_string( $v ) && '' !== trim( $v ) ) {
						$parts[] = $v;
					}
				}
				if ( count( $parts ) >= 3 ) {
					$cands[] = implode( ' ', $parts );
				}
			}
		}
		$best = '';
		foreach ( $cands as $c ) {
			$t = self::html_to_text( $c );
			if ( mb_strlen( $t ) > mb_strlen( $best ) ) {
				$best = $t;
			}
		}
		return mb_strlen( $best ) > 30000 ? mb_substr( $best, 0, 30000 ) : $best;
	}

	private static function html_to_text( $h ) {
		$h = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', ' ', (string) $h );
		$h = preg_replace( '#<(h[1-6])[^>]*>#i', "\n\n## ", $h );
		$h = preg_replace( '#</?(p|div|li|ul|ol|br|h[1-6]|blockquote|tr|figure|figcaption)[^>]*>#i', "\n\n", $h );
		$t = html_entity_decode( wp_strip_all_tags( $h ), ENT_QUOTES, 'UTF-8' );
		$t = preg_replace( "/[ \t\x{00A0}]+/u", ' ', $t );
		$t = preg_replace( "/\s*\n\s*\n\s*/", "\n\n", $t );
		return trim( $t );
	}

	/** Pilih elemen isi utama: <article>/<main>, atau elemen dengan teks paragraf terbanyak. */
	private static function main_node( $xp ) {
		$best  = null;
		$score = 0;
		foreach ( $xp->query( '//article | //main | //*[@role="main"] | //*[@itemprop="articleBody"] | //*[contains(@class,"entry-content") or contains(@class,"post-content") or contains(@class,"article-body") or contains(@class,"article-content") or contains(@class,"press-release") or contains(@class,"news-detail") or contains(@class,"content-body")]' ) as $n ) {
			$s = self::p_score( $n );
			if ( $s > $score ) {
				$best  = $n;
				$score = $s;
			}
		}
		// Cadangan: induk dari paragraf-paragraf terbanyak.
		if ( $score < 400 ) {
			$parents = array();
			foreach ( $xp->query( '//p' ) as $p ) {
				$len = mb_strlen( trim( $p->textContent ) );
				if ( $len < 40 || ! $p->parentNode ) {
					continue;
				}
				$key = spl_object_id( $p->parentNode );
				if ( ! isset( $parents[ $key ] ) ) {
					$parents[ $key ] = array( $p->parentNode, 0 );
				}
				$parents[ $key ][1] += $len;
			}
			foreach ( $parents as $pp ) {
				if ( $pp[1] > $score ) {
					$best  = $pp[0];
					$score = $pp[1];
				}
			}
		}
		if ( ! $best ) {
			$b    = $xp->query( '//body' );
			$best = $b && $b->length ? $b->item( 0 ) : null;
		}
		return $best;
	}

	private static function p_score( $n ) {
		$s = 0;
		foreach ( $n->getElementsByTagName( 'p' ) as $p ) {
			$l = mb_strlen( trim( $p->textContent ) );
			if ( $l >= 30 ) {
				$s += $l;
			}
		}
		return $s;
	}

	/** Isi utama → teks berparagraf (subjudul ditandai ##). */
	private static function to_text( $node ) {
		$out  = array();
		$walk = function ( $n ) use ( &$walk, &$out ) {
			foreach ( $n->childNodes as $c ) {
				if ( XML_ELEMENT_NODE !== $c->nodeType ) {
					continue;
				}
				$tag = strtolower( $c->nodeName );
				if ( in_array( $tag, array( 'h1', 'h2', 'h3', 'h4', 'h5' ), true ) ) {
					$t = self::clean( $c->textContent );
					if ( $t ) {
						$out[] = '## ' . $t;
					}
				} elseif ( in_array( $tag, array( 'p', 'blockquote', 'pre', 'figcaption' ), true ) ) {
					$t = self::clean( $c->textContent );
					if ( $t ) {
						$out[] = 'blockquote' === $tag ? '"' . $t . '"' : $t;
					}
				} elseif ( 'li' === $tag ) {
					$t = self::clean( $c->textContent );
					if ( $t ) {
						$out[] = '- ' . $t;
					}
				} elseif ( 'tr' === $tag ) {
					$cells = array();
					foreach ( $c->childNodes as $td ) {
						if ( XML_ELEMENT_NODE === $td->nodeType ) {
							$cells[] = self::clean( $td->textContent );
						}
					}
					$cells = array_filter( $cells );
					if ( $cells ) {
						$out[] = implode( ' | ', $cells );
					}
				} elseif ( 'br' !== $tag && 'img' !== $tag ) {
					// div/section/span dsb.: teks langsung di dalamnya + telusuri anaknya.
					$direct = '';
					foreach ( $c->childNodes as $cc ) {
						if ( XML_TEXT_NODE === $cc->nodeType || ( XML_ELEMENT_NODE === $cc->nodeType && in_array( strtolower( $cc->nodeName ), array( 'a', 'strong', 'b', 'em', 'i', 'span', 'br', 'small', 'sup' ), true ) ) ) {
							$direct .= ' ' . $cc->textContent;
						}
					}
					$direct = self::clean( $direct );
					if ( mb_strlen( $direct ) >= 40 ) {
						$out[] = $direct;
					}
					$walk( $c );
				}
			}
		};
		$walk( $node );
		// Buang duplikat berurutan.
		$final = array();
		foreach ( $out as $line ) {
			if ( ! $final || end( $final ) !== $line ) {
				$final[] = $line;
			}
		}
		return trim( implode( "\n\n", $final ) );
	}

	private static function clean( $t ) {
		$t = html_entity_decode( (string) $t, ENT_QUOTES, 'UTF-8' );
		$t = preg_replace( '/[\x{00A0}\s]+/u', ' ', $t );
		return trim( $t );
	}

	private static function abs( $u, $base ) {
		$u = trim( (string) $u );
		if ( '' === $u || preg_match( '#^(javascript|mailto|tel|data|\#)#i', $u ) ) {
			return '';
		}
		if ( 0 === strpos( $u, '//' ) ) {
			$u = 'https:' . $u;
		}
		return esc_url_raw( WP_Http::make_absolute_url( $u, $base ) );
	}

	private static function best_src( $im, $base ) {
		$best = '';
		$bw   = 0;
		foreach ( array( 'srcset', 'data-srcset' ) as $at ) {
			// Pisah pada koma yang diikuti spasi: URL CDN (mis. "?imop=Resize,width=640") boleh berisi koma.
			foreach ( preg_split( '/,\s+/', trim( (string) $im->getAttribute( $at ) ) ) as $part ) {
				if ( preg_match( '/^\s*(\S+)\s+(\d+)w/', $part, $m ) && (int) $m[2] > $bw ) {
					$bw   = (int) $m[2];
					$best = $m[1];
				}
			}
		}
		if ( ! $best ) {
			foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'src' ) as $at ) {
				$v = $im->getAttribute( $at );
				if ( $v && 0 !== strpos( $v, 'data:' ) ) {
					$best = $v;
					break;
				}
			}
		}
		return $best ? self::abs( $best, $base ) : '';
	}

	/** Nama situs/perusahaan untuk kolom Sumber. */
	public static function site_name( $url, $og ) {
		$og = trim( html_entity_decode( (string) $og, ENT_QUOTES, 'UTF-8' ) );
		if ( $og ) {
			return sanitize_text_field( $og );
		}
		$host = preg_replace( '/^(www|news|press|newsroom|media|id|en)\./i', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$base = explode( '.', $host );
		return $base ? ucfirst( $base[0] ) : $host;
	}

	/** Kunci gambar tanpa ukuran/kueri, untuk membuang gambar ganda (og:image = gambar pertama di isi). */
	public static function image_key( $u ) {
		$path = (string) wp_parse_url( (string) $u, PHP_URL_PATH );
		$base = strtolower( basename( $path ) );
		$base = preg_replace( '/-(\d{2,4})x(\d{2,4})(?=\.[a-z0-9]+$)/', '', $base );
		$base = preg_replace( '/-(scaled|large|medium|thumb|thumbnail)(?=\.[a-z0-9]+$)/', '', $base );
		return $base ? $base : (string) $u;
	}

	public static function dedupe_images( $imgs ) {
		$seen = array();
		$out  = array();
		foreach ( (array) $imgs as $u ) {
			$k = self::image_key( $u );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = 1;
			$out[]      = $u;
		}
		return $out;
	}

	/**
	 * Konteks setiap <img> di isi utama: alt + keterangan (figcaption) + ±250 karakter teks sebelum dan sesudahnya.
	 * @return array url => konteks
	 */
	public static function image_contexts( $main, $url ) {
		$buf  = '';
		$hits = array();
		$walk = function ( $node ) use ( &$walk, &$buf, &$hits, $url ) {
			foreach ( $node->childNodes as $c ) {
				if ( XML_TEXT_NODE === $c->nodeType ) {
					$t = preg_replace( '/\s+/u', ' ', $c->nodeValue );
					if ( '' !== trim( $t ) ) {
						$buf .= $t;
					}
					continue;
				}
				if ( XML_ELEMENT_NODE !== $c->nodeType ) {
					continue;
				}
				$tag = strtolower( $c->nodeName );
				if ( 'img' === $tag ) {
					$src = self::best_src( $c, $url );
					if ( $src ) {
						$cap = '';
						for ( $a = $c->parentNode, $d = 0; $a && $d < 4; $a = $a->parentNode, $d++ ) {
							if ( XML_ELEMENT_NODE === $a->nodeType && 'figure' === strtolower( $a->nodeName ) ) {
								foreach ( $a->getElementsByTagName( 'figcaption' ) as $fc ) {
									$cap = trim( preg_replace( '/\s+/u', ' ', $fc->textContent ) );
								}
								break;
							}
						}
						$hits[] = array( $src, trim( (string) $c->getAttribute( 'alt' ) ), $cap, mb_strlen( $buf ) );
					}
					continue;
				}
				if ( in_array( $tag, array( 'p', 'div', 'h1', 'h2', 'h3', 'h4', 'li', 'figure', 'section', 'br', 'tr' ), true ) ) {
					$buf .= ' ';
				}
				$walk( $c );
				if ( in_array( $tag, array( 'p', 'h1', 'h2', 'h3', 'h4', 'li' ), true ) ) {
					$buf .= ' / ';
				}
			}
		};
		$walk( $main );
		$out = array();
		foreach ( $hits as $h ) {
			list( $src, $alt, $cap, $at ) = $h;
			if ( isset( $out[ $src ] ) ) {
				continue;
			}
			$before = trim( mb_substr( $buf, max( 0, $at - 180 ), min( 180, $at ) ) );
			$after  = trim( mb_substr( $buf, $at, 150 ) );
			$parts  = array();
			if ( $alt ) {
				$parts[] = 'alt: ' . mb_substr( $alt, 0, 150 );
			}
			if ( $cap && $cap !== $alt ) {
				$parts[] = 'keterangan: ' . mb_substr( $cap, 0, 150 );
			}
			$parts[]      = 'teks sebelum: …' . $before;
			$parts[]      = 'teks sesudah: ' . $after . '…';
			$out[ $src ]  = implode( ' | ', $parts );
		}
		return $out;
	}
}
