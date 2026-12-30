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
		add_action( 'wp_ajax_gwp_fix_media_names', array( __CLASS__, 'ajax_fix_names' ) );
	}

	/** Judul yang dianggap "belum diberi nama". */
	public static function is_generic_title( $t ) {
		$t = strtolower( trim( str_replace( '_', ' ', (string) $t ) ) );
		return '' === $t || in_array( $t, array( 'auto draft', 'auto-draft', 'autodraft', 'gwigwi-image', 'gwigwi image', 'gwigwi', 'gambar', 'image', 'youtube video player', 'untitled' ), true ) || (bool) preg_match( '/^(gwigwi[- ]image|auto[- ]?draft|gambar|youtube-[a-z0-9_-]{11})([- ](\d+|featured|kolase|kolase-portrait|portrait|scaled|\d+x\d+))*$/', $t );
	}

	/** Nama file (tanpa ekstensi & akhiran ukuran) yang generik, mis. Auto_Draft_1.jpg, auto-draft-featured.jpg, gwigwi-image-2.jpg. */
	public static function is_generic_file( $path ) {
		$stem = pathinfo( (string) $path, PATHINFO_FILENAME );
		return '' !== $stem && self::is_generic_title( str_replace( '-', ' ', $stem ) );
	}

	/** Judul artikel yang memakai gambar ini (induk, atau artikel yang menjadikannya featured image); '' bila belum berjudul. */
	public static function owner_title( $att_id, &$owner = 0 ) {
		global $wpdb;
		$cands = array( (int) wp_get_post_parent_id( $att_id ) );
		$cands = array_merge( $cands, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 5", (string) $att_id ) ) ) ); // phpcs:ignore
		$wide = (int) get_post_meta( $att_id, '_gwp_wide_of', true ); // kanvas featured: pakai pemilik gambar aslinya juga
		if ( $wide ) {
			$cands[] = (int) wp_get_post_parent_id( $wide );
		}
		foreach ( array_filter( $cands ) as $pid ) {
			$p = get_post( $pid );
			if ( $p && 'attachment' !== $p->post_type && 'revision' !== $p->post_type && ! self::is_generic_title( $p->post_title ) ) {
				$owner = $pid;
				return html_entity_decode( $p->post_title, ENT_QUOTES, 'UTF-8' );
			}
		}
		return '';
	}

	/** Label gambar (alt/judul) yang aman: label generik diganti judul artikel induk, atau dikosongkan. */
	public static function clean_label( $s, $post_id ) {
		if ( ! self::is_generic_title( $s ) ) {
			return $s;
		}
		$p = $post_id ? get_post( $post_id ) : null;
		return $p && ! self::is_generic_title( $p->post_title ) ? html_entity_decode( $p->post_title, ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Perbaiki satu gambar: judul, alt, dan nama file generik ("Auto Draft", "gwigwi-image", "gambar") → judul artikelnya.
	 * File diganti nama beserta semua ukurannya; URL di isi artikel terkait ikut diperbarui.
	 * @return bool ada yang diubah.
	 */
	public static function fix_attachment( $att_id ) {
		$att = get_post( $att_id );
		if ( ! $att || 'attachment' !== $att->post_type || 0 !== strpos( (string) $att->post_mime_type, 'image/' ) ) {
			return false;
		}
		$owner = 0;
		$t     = self::owner_title( $att_id, $owner );
		if ( '' === $t ) {
			return false; // artikel belum berjudul: diperbaiki nanti saat artikel disimpan
		}
		$changed = false;
		if ( self::is_generic_title( $att->post_title ) ) {
			$GLOBALS['gwp_fixing_media'] = true;
			wp_update_post( array( 'ID' => $att_id, 'post_title' => $t ) );
			$GLOBALS['gwp_fixing_media'] = false;
			$changed = true;
		}
		$alt = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
		if ( self::is_generic_title( $alt ) ) {
			update_post_meta( $att_id, '_wp_attachment_image_alt', $t );
			$changed = true;
		}
		$file = get_attached_file( $att_id );
		if ( $file && self::is_generic_file( $file ) && file_exists( $file ) && wp_is_writable( dirname( $file ) ) ) {
			$changed = self::rename_file( $att_id, $file, $t, $owner ) || $changed;
		}
		$changed = self::fix_content_alt( $att_id, $t, $owner ) || $changed;
		if ( $changed ) {
			clean_post_cache( $att_id );
		}
		return $changed;
	}

	/** alt="Auto Draft" pada tag <img> gambar ini di isi artikel → judul artikel. */
	private static function fix_content_alt( $att_id, $title, $owner ) {
		global $wpdb;
		$file  = wp_basename( (string) get_attached_file( $att_id ) );
		$stem  = pathinfo( $file, PATHINFO_FILENAME );
		$posts = array_unique( array_filter( array( (int) $owner, (int) wp_get_post_parent_id( $att_id ) ) ) );
		$any   = false;
		foreach ( $posts as $pid ) {
			$c = (string) get_post_field( 'post_content', $pid );
			if ( false === strpos( $c, $stem ) && false === strpos( $c, 'wp-image-' . $att_id ) ) {
				continue;
			}
			$n = preg_replace_callback( '/<img\b[^>]*>/i', function ( $m ) use ( $stem, $att_id, $title ) {
				$tag = $m[0];
				if ( false === strpos( $tag, $stem ) && ! preg_match( '/\bwp-image-' . $att_id . '\b/', $tag ) ) {
					return $tag;
				}
				if ( preg_match( '/\salt=(["\'])(.*?)\1/i', $tag, $a ) && ! self::is_generic_title( html_entity_decode( $a[2] ) ) ) {
					return $tag;
				}
				$tag = preg_replace( '/\salt=(["\']).*?\1/i', '', $tag );
				return preg_replace( '/^<img\b/i', '<img alt="' . esc_attr( $title ) . '"', $tag );
			}, $c );
			if ( $n !== $c ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => $n ), array( 'ID' => $pid ) ); // phpcs:ignore
				clean_post_cache( $pid );
				$any = true;
			}
		}
		return $any;
	}

	private static function rename_file( $att_id, $file, $title, $owner ) {
		$dir  = dirname( $file );
		$ext  = pathinfo( $file, PATHINFO_EXTENSION );
		$old  = pathinfo( $file, PATHINFO_FILENAME );
		$stem = substr( sanitize_title( remove_accents( $title ) ), 0, 70 );
		$stem = trim( $stem, '-' );
		if ( '' === $stem ) {
			return false;
		}
		if ( preg_match( '/-(featured|kolase-portrait|kolase)$/', $old, $m ) ) { // pertahankan penanda kanvas/kolase
			$stem .= '-' . $m[1];
		}
		$new  = pathinfo( wp_unique_filename( $dir, $stem . '.' . $ext ), PATHINFO_FILENAME );
		$meta = wp_get_attachment_metadata( $att_id );
		$map  = array( wp_basename( $file ) => $new . '.' . $ext ); // nama lama → nama baru
		$list = array();
		if ( is_array( $meta ) ) {
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $k => $sz ) {
				if ( ! empty( $sz['file'] ) && 0 === strpos( $sz['file'], $old ) ) {
					$map[ $sz['file'] ] = $new . substr( $sz['file'], strlen( $old ) );
					$list[]             = $k;
				}
			}
			if ( ! empty( $meta['original_image'] ) && 0 === strpos( $meta['original_image'], preg_replace( '/-scaled$/', '', $old ) ) ) {
				$o2                           = preg_replace( '/-scaled$/', '', $old );
				$n2                           = preg_replace( '/-scaled$/', '', $new );
				$map[ $meta['original_image'] ] = $n2 . substr( $meta['original_image'], strlen( $o2 ) );
			}
		}
		foreach ( $map as $a => $b ) { // nama tujuan harus kosong
			if ( $a !== $b && file_exists( "$dir/$b" ) ) {
				return false;
			}
		}
		$done = array();
		foreach ( $map as $a => $b ) {
			if ( ! file_exists( "$dir/$a" ) ) {
				continue;
			}
			if ( ! @rename( "$dir/$a", "$dir/$b" ) ) { // phpcs:ignore
				foreach ( $done as $x => $y ) { // gagal: kembalikan semuanya
					@rename( "$dir/$y", "$dir/$x" ); // phpcs:ignore
				}
				return false;
			}
			$done[ $a ] = $b;
		}
		update_attached_file( $att_id, "$dir/" . $map[ wp_basename( $file ) ] );
		if ( is_array( $meta ) ) {
			$meta['file'] = _wp_relative_upload_path( "$dir/" . $map[ wp_basename( $file ) ] );
			foreach ( $list as $k ) {
				$meta['sizes'][ $k ]['file'] = $map[ $meta['sizes'][ $k ]['file'] ];
			}
			if ( ! empty( $meta['original_image'] ) && isset( $map[ $meta['original_image'] ] ) ) {
				$meta['original_image'] = $map[ $meta['original_image'] ];
			}
			wp_update_attachment_metadata( $att_id, $meta );
		}
		// URL lama di isi artikel yang memakai gambar ini.
		$base = trailingslashit( dirname( wp_get_attachment_url( $att_id ) ) );
		$from = array();
		$to   = array();
		foreach ( $done as $a => $b ) {
			$from[] = $base . $a;
			$to[]   = $base . $b;
		}
		global $wpdb;
		$posts = array_unique( array_filter( array_merge( array( (int) $owner, (int) wp_get_post_parent_id( $att_id ) ), array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment') AND post_content LIKE %s LIMIT 20", '%' . $wpdb->esc_like( wp_basename( $file ) ) . '%' ) ) ) ) ) ); // phpcs:ignore
		foreach ( $posts as $pid ) {
			$c = get_post_field( 'post_content', $pid );
			$n = str_replace( $from, $to, $c );
			if ( $n !== $c ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => $n ), array( 'ID' => $pid ) ); // phpcs:ignore
				clean_post_cache( $pid );
			}
		}
		return true;
	}

	public static function retitle_attachments( $post_id, $post ) {
		if ( ! empty( $GLOBALS['gwp_fixing_media'] ) || wp_is_post_revision( $post_id ) || 'attachment' === $post->post_type || self::is_generic_title( $post->post_title ) ) {
			return;
		}
		$ids = array_values( (array) get_children( array( 'post_parent' => $post_id, 'post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids' ) ) );
		$th  = (int) get_post_thumbnail_id( $post_id );
		if ( $th ) {
			$ids[] = $th;
		}
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $a ) {
			self::fix_attachment( $a );
		}
	}

	/** Perbaiki nama/alt gambar lama secara bertahap (tombol di Pengaturan → Gambar). */
	public static function ajax_fix_names() {
		self::guard();
		@set_time_limit( 120 ); // phpcs:ignore
		global $wpdb;
		$before = (int) ( $_POST['before'] ?? 0 ); // phpcs:ignore
		$where  = "a.post_type = 'attachment' AND a.post_mime_type LIKE 'image/%' AND (
			LOWER(a.post_title) IN ('auto draft','auto-draft','auto_draft','gwigwi-image','gambar','image','untitled')
			OR LOWER(a.post_title) LIKE 'auto%draft%' OR LOWER(a.post_title) LIKE 'gwigwi-image%'
			OR LOWER(f.meta_value) LIKE '%auto\\_draft%' OR LOWER(f.meta_value) LIKE '%auto-draft%' OR LOWER(f.meta_value) LIKE '%gwigwi-image%' OR LOWER(f.meta_value) LIKE '%/gambar%'
			OR LOWER(t.meta_value) IN ('auto draft','auto-draft','auto_draft','gwigwi-image','gambar') )";
		$join   = "FROM {$wpdb->posts} a LEFT JOIN {$wpdb->postmeta} f ON f.post_id = a.ID AND f.meta_key = '_wp_attached_file' LEFT JOIN {$wpdb->postmeta} t ON t.post_id = a.ID AND t.meta_key = '_wp_attachment_image_alt'";
		$total  = $before ? 0 : (int) $wpdb->get_var( "SELECT COUNT(DISTINCT a.ID) $join WHERE $where" ); // phpcs:ignore
		$ids    = $wpdb->get_col( "SELECT DISTINCT a.ID $join WHERE $where" . ( $before ? $wpdb->prepare( ' AND a.ID < %d', $before ) : '' ) . ' ORDER BY a.ID DESC LIMIT 25' ); // phpcs:ignore
		$fixed  = 0;
		$skip   = 0;
		$last   = $before;
		foreach ( $ids as $id ) {
			$last = (int) $id;
			if ( self::fix_attachment( (int) $id ) ) {
				$fixed++;
			} else {
				$skip++;
			}
		}
		wp_send_json_success( array( 'total' => $total, 'scanned' => count( $ids ), 'fixed' => $fixed, 'skipped' => $skip, 'before' => $last, 'done' => count( $ids ) < 25 ) );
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
		$alt   = self::clean_label( $alt, $post_id );
		$title = self::clean_label( $title, $post_id );
		if ( ! $name || self::is_generic_title( str_replace( '-', ' ', $name ) ) ) {
			$name = sanitize_title( $title ? $title : $alt );
		}
		$id = media_handle_sideload( array( 'name' => ( $name ? $name : 'gambar' ) . '.' . $ext[ $type ], 'tmp_name' => $path ), $post_id, $alt ? $alt : ( $title ? $title : null ), array( 'post_excerpt' => $caption ) );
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
		// Jangan pernah memberi nama/alt "Auto Draft" (artikel baru belum berjudul): pakai judul artikel, atau biarkan kosong
		// lalu diperbaiki otomatis saat artikel disimpan dengan judul (retitle_attachments).
		$alt   = self::clean_label( $alt, $post_id );
		$title = self::clean_label( $title, $post_id );
		if ( ! $name || self::is_generic_title( str_replace( '-', ' ', $name ) ) ) {
			$name = sanitize_title( $title ? $title : $alt );
		}
		$name = $name ? $name : 'gwigwi-image';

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
		$id = media_handle_sideload( $file, $post_id, $alt ? $alt : ( $title ? $title : null ), array( 'post_excerpt' => $caption ) );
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
			if ( 'image/avif' === $type || 0 === stripos( $ct, 'image/avif' ) ) {
				return new WP_Error( 'gwp_img', 'format AVIF belum didukung server ini (PHP GD/Imagick tanpa dukungan AVIF)' );
			}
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

	/* ---------- Penanda [GAMBAR:n] dari parafrase RSS ---------- */

	public static function strip_marks( $html ) {
		$html = preg_replace( '~<p>\s*(?:<strong>)?\s*\[GAMBAR:\s*\d+\s*\]\s*(?:</strong>)?\s*</p>\s*~i', '', (string) $html );
		return preg_replace( '~\[GAMBAR:\s*\d+\s*\]~i', '', $html );
	}

	/**
	 * Ganti penanda [GAMBAR:n] dengan HTML gambar. Gambar yang penandanya tidak ditulis AI disebar
	 * di antara paragraf sesuai urutannya di sumber (tidak di bawah subjudul, tidak sebelum paragraf pertama).
	 *
	 * @param string $html
	 * @param array  $figs n (mulai 1) => HTML gambar
	 */
	public static function place_marks( $html, $figs ) {
		$html  = (string) $html;
		$total = max( array_merge( array( 0 ), array_keys( $figs ) ) );
		$used  = array();
		ksort( $figs );
		$html  = preg_replace_callback( '~<p>\s*(?:<strong>)?\s*\[GAMBAR:\s*(\d+)\s*\]\s*(?:</strong>)?\s*</p>~i', function ( $m ) use ( $figs, &$used ) {
			$n = (int) $m[1];
			if ( empty( $figs[ $n ] ) || isset( $used[ $n ] ) ) {
				return '';
			}
			$used[ $n ] = 1;
			return $figs[ $n ];
		}, $html );
		$html = preg_replace( '~\[GAMBAR:\s*\d+\s*\]~i', '', $html );
		$left = array();
		foreach ( $figs as $n => $f ) {
			if ( ! isset( $used[ $n ] ) && $f ) {
				$left[ $n ] = $f;
			}
		}
		if ( ! $left ) {
			return $html;
		}
		// Titik sisip: setelah </p> yang bukan paragraf pertama dan tidak diikuti/didahului gambar lain.
		preg_match_all( '~</p>~i', $html, $mm, PREG_OFFSET_CAPTURE );
		$slots = array();
		foreach ( $mm[0] as $k => $m ) {
			if ( 0 === $k ) {
				continue;
			}
			$start = strripos( substr( $html, 0, $m[1] ), '<p' );
			$para  = false === $start ? '' : substr( $html, $start, $m[1] - $start );
			$next  = ltrim( substr( $html, $m[1] + 4, 200 ) );
			if ( false !== stripos( $para, '<img' ) || preg_match( '~^(?:<p>\s*<img|\[caption|<figure)~i', $next ) ) {
				continue; // paragraf gambar, atau tepat sebelum gambar lain
			}
			$slots[] = $m[1] + 4;
		}
		if ( ! $slots ) {
			return $html . "\n" . implode( "\n", $left );
		}
		if ( count( $slots ) > 1 && trim( substr( $html, end( $slots ) ) ) === '' ) {
			array_pop( $slots ); // jangan menaruh gambar di paling bawah artikel
		}
		// Posisi gambar yang sudah ditempatkan AI: gambar sisa diletakkan di antara tetangganya agar urutan sumber terjaga.
		$placed = array();
		foreach ( $used as $n => $one ) {
			$at = strpos( $html, $figs[ $n ] );
			if ( false !== $at ) {
				$placed[ $n ] = $at;
			}
		}
		$ins   = array();
		$cnt   = count( $slots );
		$taken = array();
		$prev  = -1;
		foreach ( $left as $n => $f ) {
			$lo = $prev;
			$hi = PHP_INT_MAX;
			foreach ( $placed as $pn => $at ) {
				if ( $pn < $n ) {
					$lo = max( $lo, $at );
				} elseif ( $pn > $n ) {
					$hi = min( $hi, $at );
				}
			}
			$want = ( $n - 0.5 ) / max( 1, $total ) * $cnt;
			$best = -1;
			$bd   = PHP_INT_MAX;
			foreach ( $slots as $k => $off ) {
				if ( $off <= $lo || $off >= $hi || isset( $taken[ $off ] ) ) {
					continue;
				}
				$d = abs( $k - $want );
				if ( $d < $bd ) {
					$bd   = $d;
					$best = $off;
				}
			}
			if ( $best < 0 && PHP_INT_MAX !== $hi ) { // tidak ada ruang: tepat sebelum gambar tetangga berikutnya
				$best = $hi;
			}
			if ( $best < 0 ) { // slot terdekat setelah batas bawah
				foreach ( $slots as $off ) {
					if ( $off > $lo ) {
						$best = $off;
						break;
					}
				}
				if ( $best < 0 ) {
					$best = end( $slots );
				}
			}
			$taken[ $best ]  = 1;
			$prev            = $best;
			$ins[ $best ][]  = $f;
		}
		krsort( $ins );
		foreach ( $ins as $pos => $list ) {
			$html = substr( $html, 0, $pos ) . "\n" . implode( "\n", $list ) . substr( $html, $pos );
		}
		return $html;
	}

	/** HTML gambar seperti yang disisipkan editor (dengan keterangan sumber bila ada). */
	public static function figure_html( $att_id, $caption = '' ) {
		$src = wp_get_attachment_image_src( $att_id, 'large' );
		if ( ! $src ) {
			return '';
		}
		$alt = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
		$img = '<img class="size-large wp-image-' . (int) $att_id . ' aligncenter" src="' . esc_url( $src[0] ) . '" alt="' . esc_attr( $alt ) . '" width="' . (int) $src[1] . '" height="' . (int) $src[2] . '" />';
		return $caption
			? '[caption id="attachment_' . (int) $att_id . '" align="aligncenter" width="' . (int) $src[1] . '"]' . $img . ' ' . esc_html( $caption ) . '[/caption]'
			: '<p>' . $img . '</p>';
	}
}
