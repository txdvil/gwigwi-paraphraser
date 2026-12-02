<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pencarian gambar (Openverse / Brave) dan upload ke Media Library.
 */
class GWP_Images {

	public static function init() {
		add_action( 'wp_ajax_gwp_image_search', array( __CLASS__, 'ajax_search' ) );
		add_action( 'wp_ajax_gwp_image_upload', array( __CLASS__, 'ajax_upload' ) );
		// Judul gambar: ikuti judul artikel (bukan "Auto Draft").
		add_action( 'save_post', array( __CLASS__, 'retitle_attachments' ), 20, 2 );
		add_action( 'admin_init', array( __CLASS__, 'fix_old_titles' ) );
	}

	/** Judul yang dianggap "belum diberi nama". */
	public static function is_generic_title( $t ) {
		$t = strtolower( trim( (string) $t ) );
		return '' === $t || in_array( $t, array( 'auto draft', 'auto-draft', 'gwigwi-image', 'gwigwi', 'youtube video player' ), true ) || (bool) preg_match( '/^(gwigwi-image|auto-draft|youtube-[a-z0-9_-]{11})(-\d+)?$/', $t );
	}

	public static function retitle_attachments( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || 'post' !== $post->post_type || self::is_generic_title( $post->post_title ) ) {
			return;
		}
		$kids = get_children( array( 'post_parent' => $post_id, 'post_type' => 'attachment', 'post_mime_type' => 'image' ) );
		foreach ( $kids as $a ) {
			if ( self::is_generic_title( $a->post_title ) ) {
				remove_action( 'save_post', array( __CLASS__, 'retitle_attachments' ), 20 );
				wp_update_post( array( 'ID' => $a->ID, 'post_title' => $post->post_title ) );
				add_action( 'save_post', array( __CLASS__, 'retitle_attachments' ), 20, 2 );
				if ( '' === (string) get_post_meta( $a->ID, '_wp_attachment_image_alt', true ) ) {
					update_post_meta( $a->ID, '_wp_attachment_image_alt', $post->post_title );
				}
			}
		}
	}

	/** Sekali jalan: gambar lama berjudul "Auto Draft" → judul artikelnya. */
	public static function fix_old_titles() {
		if ( get_option( 'gwp_media_titles_fixed' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		update_option( 'gwp_media_titles_fixed', time(), false );
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore
			"SELECT a.ID, p.post_title AS parent_title FROM {$wpdb->posts} a JOIN {$wpdb->posts} p ON p.ID = a.post_parent
			 WHERE a.post_type = 'attachment' AND a.post_title IN ('Auto Draft', 'auto-draft', 'gwigwi-image') AND p.post_title NOT IN ('', 'Auto Draft') LIMIT 2000"
		);
		foreach ( $rows as $r ) {
			$wpdb->update( $wpdb->posts, array( 'post_title' => $r->parent_title ), array( 'ID' => $r->ID ) ); // phpcs:ignore
			clean_post_cache( (int) $r->ID );
		}
	}


	private static function guard() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
	}

	/* ---------------- Pencarian ---------------- */

	public static function ajax_search() {
		self::guard();
		$q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore
		if ( '' === $q ) {
			wp_send_json_success( array() );
		}
		$res = self::search( $q );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/** Cari gambar dengan penyedia yang dipilih di Pengaturan. */
	public static function search( $q ) {
		$provider = GWP_Settings::get( 'image_search' );
		if ( 'google' === $provider ) {
			return self::search_google( $q );
		}
		if ( 'brave' === $provider ) {
			return self::search_brave( $q );
		}
		return 'openverse' === $provider ? self::search_openverse( $q ) : array();
	}

	/**
	 * Unduh gambar dari URL (beberapa cadangan) lalu simpan ke Media Library, terlampir ke $post_id.
	 *
	 * @return int|WP_Error ID attachment.
	 */
	public static function sideload( $urls, $post_id, $name, $alt, $caption, $title = '', $ref = '' ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$path = null;
		$src  = '';
		foreach ( array_unique( array_filter( (array) $urls ) ) as $u ) {
			if ( ! wp_http_validate_url( $u ) ) {
				continue;
			}
			$p = self::download( $u, $ref );
			if ( ! is_wp_error( $p ) ) {
				$path = $p;
				$src  = $u;
				break;
			}
			$path = $p;
		}
		if ( ! $path || is_wp_error( $path ) ) {
			return $path ? $path : new WP_Error( 'gwp_img', 'Sumber gambar tidak valid.' );
		}
		$type = wp_get_image_mime( $path );
		$ext  = self::mimes();
		if ( ! $type || ! isset( $ext[ $type ] ) || filesize( $path ) > 15 * MB_IN_BYTES ) {
			@unlink( $path ); // phpcs:ignore
			return new WP_Error( 'gwp_img', 'File bukan gambar yang didukung.' );
		}
		$id = media_handle_sideload( array( 'name' => ( $name ? $name : 'gambar' ) . '.' . $ext[ $type ], 'tmp_name' => $path ), $post_id, $alt ? $alt : null, array( 'post_excerpt' => $caption ) );
		if ( is_wp_error( $id ) ) {
			@unlink( $path ); // phpcs:ignore
			return $id;
		}
		if ( $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		if ( $title ) {
			wp_update_post( array( 'ID' => $id, 'post_title' => $title ) );
		}
		update_post_meta( $id, '_gwp_uploaded', 1 );
		update_post_meta( $id, '_gwp_image_source', esc_url_raw( $src ) );
		return $id;
	}

	public static function search_openverse( $q ) {
		$url = add_query_arg( array(
			'q'            => rawurlencode( $q ),
			'license_type' => 'commercial',
			'page_size'    => 12,
			'mature'       => 'false',
		), 'https://api.openverse.org/v1/images/' );

		$res = wp_remote_get( $url, array( 'timeout' => 20, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_img', 'Openverse tidak bisa dihubungi: ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 429 === $code ) {
			return new WP_Error( 'gwp_img', 'Batas pencarian Openverse tercapai. Coba lagi nanti.' );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$out  = array();
		foreach ( (array) ( $data['results'] ?? array() ) as $r ) {
			if ( empty( $r['url'] ) ) {
				continue;
			}
			$license = strtoupper( 'CC ' . ( $r['license'] ?? '' ) . ' ' . ( $r['license_version'] ?? '' ) );
			if ( 'cc0' === ( $r['license'] ?? '' ) || 'pdm' === ( $r['license'] ?? '' ) ) {
				$license = 'Domain publik';
			}
			$creator = trim( (string) ( $r['creator'] ?? '' ) );
			$out[]   = array(
				'provider' => 'openverse',
				'full'     => esc_url_raw( $r['url'] ),
				'thumb'    => esc_url_raw( $r['thumbnail'] ?? $r['url'] ),
				'page'     => esc_url_raw( $r['foreign_landing_url'] ?? '' ),
				'title'    => sanitize_text_field( $r['title'] ?? '' ),
				'width'    => (int) ( $r['width'] ?? 0 ),
				'height'   => (int) ( $r['height'] ?? 0 ),
				'credit'   => trim( 'Foto: ' . ( $creator ? $creator . ' / ' : '' ) . trim( $license ) . ' via ' . ucfirst( (string) ( $r['provider'] ?? $r['source'] ?? 'Openverse' ) ) ),
				'safe'     => true,
			);
		}
		return $out;
	}

	/** Google Images lewat Serper.dev (Google tidak lagi membuka API pencarian gambar resmi untuk pengguna baru). */
	public static function search_google( $q ) {
		$key = trim( (string) GWP_Settings::get( 'serper_api_key' ) );
		if ( ! $key ) {
			return new WP_Error( 'gwp_img', 'API key Serper (Google Images) belum diisi di Pengaturan → tab Gambar.' );
		}
		$res = wp_remote_post( 'https://google.serper.dev/images', array(
			'timeout' => 20,
			'headers' => array(
				'X-API-KEY'    => $key,
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode( array(
				'q'   => $q,
				'num' => 20,
				'gl'  => 'id',
			) ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_img', 'Google Images (Serper) tidak bisa dihubungi: ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = is_array( $data ) ? ( $data['message'] ?? ( $data['error'] ?? '' ) ) : '';
			if ( 401 === $code || 403 === $code ) {
				$msg = 'API key Serper ditolak atau kredit habis' . ( $msg ? ' (' . $msg . ')' : '' );
			}
			return new WP_Error( 'gwp_img', 'Google Images error: ' . ( $msg ? $msg : 'HTTP ' . $code ) );
		}
		$out = array();
		$rank = array();
		foreach ( (array) ( $data['images'] ?? array() ) as $r ) {
			$full  = $r['imageUrl'] ?? '';
			$thumb = $r['thumbnailUrl'] ?? '';
			if ( ! $full && ! $thumb ) {
				continue;
			}
			$score = self::file_score( $full, (int) ( $r['imageWidth'] ?? 0 ) );
			if ( $score < 0 ) {
				continue; // bukan file gambar yang bisa diunduh (SVG, ikon, media sosial yang butuh login)
			}
			$page   = (string) ( $r['link'] ?? '' );
			$domain = (string) ( $r['domain'] ?? '' );
			if ( '' === $domain && $page ) {
				$domain = (string) wp_parse_url( $page, PHP_URL_HOST );
			}
			$domain = preg_replace( '/^www\./i', '', sanitize_text_field( $domain ) );
			$name   = sanitize_text_field( $r['source'] ?? '' );
			$out[]  = array(
				'provider' => 'google',
				'full'     => esc_url_raw( $full ? $full : $thumb ),
				'thumb'    => esc_url_raw( $thumb ? $thumb : $full ),
				'page'     => esc_url_raw( $page ),
				'title'    => sanitize_text_field( $r['title'] ?? '' ),
				'width'    => (int) ( $r['imageWidth'] ?? 0 ),
				'height'   => (int) ( $r['imageHeight'] ?? 0 ),
				'credit'   => 'Sumber: ' . ( $domain ? $domain : ( $name ? $name : 'Google Images' ) ),
				'safe'     => true,
			);
			$rank[] = $score;
		}
		// File gambar langsung (.jpg/.png/.webp) di atas; urutan Google dipertahankan di dalam kelompok.
		$keys = array_keys( $out );
		usort( $keys, function ( $a, $b ) use ( $rank ) {
			return ( $rank[ $b ] <=> $rank[ $a ] ) ?: ( $a <=> $b );
		} );
		return array_map( function ( $k ) use ( $out ) {
			return $out[ $k ];
		}, $keys );
	}

	/**
	 * Seberapa besar kemungkinan URL ini file gambar yang bisa diunduh.
	 * -1 = buang, 2 = berakhiran .jpg/.png/.webp/.gif, 1 = tidak jelas (mis. CDN tanpa ekstensi).
	 */
	public static function file_score( $url, $width = 0 ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( preg_match( '~(^|\.)(lookaside\.(fbsbx|instagram)\.com|instagram\.com|tiktok\.com|tiktokcdn\.com|facebook\.com|x\.com|threads\.net|pinimg\.com/originals/.*\.gif)$~', $host ) ) {
			return -1;
		}
		if ( preg_match( '~\.(svg|ico|bmp|tiff?|heic|pdf)$~', $path ) || ( $width && $width < 300 ) ) {
			return -1;
		}
		if ( preg_match( '~\.(jpe?g|png|webp)$~', $path ) ) {
			return 2;
		}
		if ( preg_match( '~\.gif$~', $path ) ) {
			return 1;
		}
		return preg_match( '~\.(php|html?|aspx?)$~', $path ) ? 0 : 1;
	}

	public static function search_brave( $q ) {
		$key = GWP_Settings::get( 'brave_api_key' );
		if ( ! $key ) {
			return new WP_Error( 'gwp_img', 'Brave API key belum diisi di Pengaturan.' );
		}
		$url = add_query_arg( array(
			'q'          => rawurlencode( $q ),
			'count'      => 12,
			'safesearch' => 'strict',
		), 'https://api.search.brave.com/res/v1/images/search' );

		$res = wp_remote_get( $url, array(
			'timeout' => 20,
			'headers' => array(
				'Accept'               => 'application/json',
				'X-Subscription-Token' => $key,
			),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_img', 'Brave tidak bisa dihubungi: ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$msg = $data['error']['detail'] ?? ( $data['message'] ?? 'HTTP ' . $code );
			return new WP_Error( 'gwp_img', 'Brave error: ' . $msg );
		}
		$out = array();
		foreach ( (array) ( $data['results'] ?? array() ) as $r ) {
			$full  = $r['properties']['url'] ?? '';
			$thumb = $r['thumbnail']['src'] ?? '';
			if ( ! $full && ! $thumb ) {
				continue;
			}
			$domain = sanitize_text_field( $r['source'] ?? ( $r['meta_url']['hostname'] ?? '' ) );
			$out[]  = array(
				'provider' => 'brave',
				'full'     => esc_url_raw( $full ? $full : $thumb ),
				'thumb'    => esc_url_raw( $thumb ? $thumb : $full ),
				'page'     => esc_url_raw( $r['url'] ?? '' ),
				'title'    => sanitize_text_field( $r['title'] ?? '' ),
				'width'    => (int) ( $r['properties']['width'] ?? 0 ),
				'height'   => (int) ( $r['properties']['height'] ?? 0 ),
				'credit'   => 'Sumber: ' . ( $domain ? $domain : 'web' ),
				'safe'     => false,
			);
		}
		return $out;
	}

	/* ---------------- Upload ---------------- */

	public static function ajax_upload() {
		self::guard();
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0; // phpcs:ignore
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => 'Post tidak valid.' ) );
		}
		$alt      = isset( $_POST['alt'] ) ? sanitize_text_field( wp_unslash( $_POST['alt'] ) ) : ''; // phpcs:ignore
		$caption  = isset( $_POST['caption'] ) ? sanitize_text_field( wp_unslash( $_POST['caption'] ) ) : ''; // phpcs:ignore
		$name     = isset( $_POST['name'] ) ? sanitize_title( wp_unslash( $_POST['name'] ) ) : ''; // phpcs:ignore
		$featured = ! empty( $_POST['featured'] ); // phpcs:ignore
		$title    = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : ''; // phpcs:ignore
		$name     = $name ? $name : 'gwigwi-image';

		// Gambar yang sudah ada di Media Library: cukup jadikan featured.
		$attach_id = isset( $_POST['attach_id'] ) ? (int) $_POST['attach_id'] : 0; // phpcs:ignore
		if ( $attach_id ) {
			if ( 'attachment' !== get_post_type( $attach_id ) || ! current_user_can( 'edit_post', $attach_id ) ) {
				wp_send_json_error( array( 'message' => 'Gambar tidak valid.' ) );
			}
			$feat_id = $featured ? GWP_Collage::set_featured( $post_id, $attach_id ) : 0;
			$large   = wp_get_attachment_image_src( $attach_id, 'large' );
			wp_send_json_success( array(
				'featured_id' => $feat_id,
				'widened'     => $feat_id && $feat_id !== $attach_id,
				'id'      => $attach_id,
				'url'     => $large ? $large[0] : wp_get_attachment_url( $attach_id ),
				'width'   => $large ? (int) $large[1] : 0,
				'height'  => $large ? (int) $large[2] : 0,
				'alt'     => (string) get_post_meta( $attach_id, '_wp_attachment_image_alt', true ),
				'caption' => wp_get_attachment_caption( $attach_id ),
			) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = self::fetch_to_temp();
		if ( is_wp_error( $tmp ) ) {
			wp_send_json_error( array( 'message' => $tmp->get_error_message() ) );
		}

		$type = wp_get_image_mime( $tmp['path'] );
		$ext  = self::mimes();
		if ( ! $type || ! isset( $ext[ $type ] ) ) {
			@unlink( $tmp['path'] ); // phpcs:ignore
			wp_send_json_error( array( 'message' => 'File yang diunduh bukan gambar JPG/PNG/WEBP/GIF. Coba gambar lain.' ) );
		}

		$file = array(
			'name'     => $name . '.' . $ext[ $type ],
			'tmp_name' => $tmp['path'],
		);
		$id = media_handle_sideload( $file, $post_id, $alt ? $alt : null, array( 'post_excerpt' => $caption ) );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp['path'] ); // phpcs:ignore
			wp_send_json_error( array( 'message' => 'Gagal menyimpan gambar: ' . $id->get_error_message() ) );
		}
		if ( $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		// Judul media = judul artikel (fallback: alt).
		$att_title = $title ? $title : $alt;
		if ( $att_title ) {
			wp_update_post( array( 'ID' => $id, 'post_title' => $att_title ) );
		}
		update_post_meta( $id, '_gwp_uploaded', 1 );
		if ( ! empty( $tmp['source'] ) ) {
			update_post_meta( $id, '_gwp_image_source', esc_url_raw( $tmp['source'] ) );
		}
		$feat_id = $featured ? GWP_Collage::set_featured( $post_id, $id ) : 0;

		$large = wp_get_attachment_image_src( $id, 'large' );
		wp_send_json_success( array(
			'featured_id' => $feat_id,
			'widened'     => $feat_id && $feat_id !== $id,
			'id'      => $id,
			'url'     => $large ? $large[0] : wp_get_attachment_url( $id ),
			'width'   => $large ? (int) $large[1] : 0,
			'height'  => $large ? (int) $large[2] : 0,
			'alt'     => $alt,
			'caption' => $caption,
		) );
	}

	/**
	 * Unduh gambar seperti browser: User-Agent biasa + Referer halaman sumber.
	 * Banyak CDN media (mis. Koreaboo) menolak unduhan tanpa Referer dari situsnya sendiri.
	 */
	private static function download( $url, $ref = '' ) {
		if ( ! $ref ) {
			$p   = wp_parse_url( $url );
			$ref = ! empty( $p['host'] ) ? ( $p['scheme'] ?? 'https' ) . '://' . $p['host'] . '/' : '';
		}
		$tmp = wp_tempnam( 'gwp-img' );
		$res = wp_safe_remote_get( $url, array(
			'timeout'             => 30,
			'stream'              => true,
			'filename'            => $tmp,
			'limit_response_size' => 16 * MB_IN_BYTES,
			'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130 Safari/537.36',
			'headers'             => array_filter( array(
				'Accept'  => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
				'Referer' => $ref,
			) ),
		) );
		if ( is_wp_error( $res ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'gwp_img', 'HTTP ' . $code );
		}
		// Banyak situs mengirim halaman HTML (anti-hotlink/login) alih-alih gambar: tolak agar sumber cadangan dicoba.
		$type = wp_get_image_mime( $tmp );
		if ( ! $type || ! isset( self::mimes()[ $type ] ) ) {
			$ct = (string) wp_remote_retrieve_header( $res, 'content-type' );
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'gwp_img', 'bukan file gambar' . ( $ct ? ' (' . strtok( $ct, ';' ) . ')' : '' ) );
		}
		return $tmp;
	}

	/** Format gambar yang diterima (AVIF hanya bila server bisa memprosesnya). */
	public static function mimes() {
		static $m = null;
		if ( null === $m ) {
			$m = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif' );
			if ( function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ) ) {
				$m['image/avif'] = 'avif';
			}
		}
		return $m;
	}

	/** Ambil gambar dari data URL (dari file press release) atau URL publik. */
	private static function fetch_to_temp() {
		// 1) data:image/...;base64,...
		$data = isset( $_POST['data'] ) ? (string) wp_unslash( $_POST['data'] ) : ''; // phpcs:ignore
		if ( $data ) {
			if ( ! preg_match( '#^data:image/(jpeg|png|webp|gif);base64,([A-Za-z0-9+/=]+)$#', $data, $m ) ) {
				return new WP_Error( 'gwp_img', 'Data gambar tidak valid.' );
			}
			$bin = base64_decode( $m[2], true ); // phpcs:ignore
			if ( false === $bin || strlen( $bin ) > 15 * MB_IN_BYTES ) {
				return new WP_Error( 'gwp_img', 'Data gambar rusak atau terlalu besar.' );
			}
			$path = wp_tempnam( 'gwp-img' );
			file_put_contents( $path, $bin ); // phpcs:ignore
			return array( 'path' => $path, 'source' => '' );
		}

		// 2) URL publik (dengan cadangan, misalnya thumbnail Brave bila situs asli memblokir).
		$urls = array();
		// Featured image tidak memakai cadangan thumbnail (terlalu kecil untuk Discover).
		foreach ( ( empty( $_POST['featured'] ) ? array( 'url', 'fallback' ) : array( 'url' ) ) as $k ) { // phpcs:ignore
			if ( ! empty( $_POST[ $k ] ) ) { // phpcs:ignore
				$u = esc_url_raw( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore
				if ( $u && wp_http_validate_url( $u ) ) {
					$urls[] = $u;
				}
			}
		}
		if ( ! $urls ) {
			return new WP_Error( 'gwp_img', 'Sumber gambar tidak valid.' );
		}
		$ref = isset( $_POST['ref'] ) ? esc_url_raw( wp_unslash( $_POST['ref'] ) ) : ''; // phpcs:ignore
		$last = null;
		foreach ( $urls as $u ) {
			$path = self::download( $u, $ref );
			if ( ! is_wp_error( $path ) ) {
				if ( filesize( $path ) > 15 * MB_IN_BYTES ) {
					@unlink( $path ); // phpcs:ignore
					$last = new WP_Error( 'gwp_img', 'Gambar lebih dari 15 MB.' );
					continue;
				}
				return array( 'path' => $path, 'source' => $u );
			}
			$last = $path;
		}
		return new WP_Error( 'gwp_img', 'Gambar tidak bisa diambil (situs memblokir atau tautannya bukan file gambar: ' . $last->get_error_message() . '). Coba gambar lain.' );
	}
}
