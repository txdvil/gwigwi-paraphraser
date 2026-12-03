<?php
/**
 * Kolase featured image untuk listicle anime: cover anime di artikel disusun menjadi satu gambar 1200×675 (GD, tanpa AI).
 *
 * Tata letak:
 *   grid3 — 3 cover berdampingan
 *   grid6 — 2 baris × 3 kolom
 *   hero  — anime nomor 1 besar di kiri + 4 kecil (2×2) di kanan
 *   auto  — hero bila ≥5 gambar, grid3 bila 3–4
 *
 * @package GwiGwi_Paraphraser
 */

defined( 'ABSPATH' ) || exit;

class GWP_Collage {

	const W   = 1200;
	const H   = 675;
	const GAP = 6;

	public static function layouts() {
		return array(
			'auto'  => 'Otomatis (1 besar + 4 kecil bila ≥5 anime, 3 kolom bila 3–4)',
			'hero'  => '1 besar + 4 kecil',
			'grid6' => 'Grid 2×3 (6 anime)',
			'grid3' => 'Grid 3 kolom',
			'off'   => 'Mati (featured image = gambar anime pertama)',
		);
	}

	public static function supported() {
		return function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagecopyresampled' ) && function_exists( 'imagejpeg' );
	}

	/** Kotak-kotak [x, y, w, h] untuk tata letak & jumlah gambar. */
	private static function boxes( $layout, $n, $W = self::W, $H = self::H ) {
		$g = self::GAP;
		if ( $H > $W ) {
			return self::boxes_portrait( $n, $W, $H );
		}
		if ( 'auto' === $layout ) {
			$layout = $n >= 5 ? 'hero' : 'grid3';
		}
		if ( 'grid6' === $layout && $n < 6 ) {
			$layout = $n >= 5 ? 'hero' : 'grid3';
		}
		if ( 'hero' === $layout && $n < 5 ) {
			$layout = 'grid3';
		}
		$b = array();
		if ( 'grid3' === $layout ) {
			$w = ( $W - 2 * $g ) / 3;
			for ( $i = 0; $i < 3; $i++ ) {
				$b[] = array( (int) round( $i * ( $w + $g ) ), 0, (int) round( $w ), $H );
			}
		} elseif ( 'grid6' === $layout ) {
			$w = ( $W - 2 * $g ) / 3;
			$h = ( $H - $g ) / 2;
			for ( $r = 0; $r < 2; $r++ ) {
				for ( $c = 0; $c < 3; $c++ ) {
					$b[] = array( (int) round( $c * ( $w + $g ) ), (int) round( $r * ( $h + $g ) ), (int) round( $w ), (int) round( $h ) );
				}
			}
		} else { // hero
			$hw = (int) round( $W * 0.44 );
			$b[] = array( 0, 0, $hw, $H );
			$sw = ( $W - $hw - 2 * $g ) / 2;
			$sh = ( $H - $g ) / 2;
			for ( $r = 0; $r < 2; $r++ ) {
				for ( $c = 0; $c < 2; $c++ ) {
					$b[] = array( (int) round( $hw + $g + $c * ( $sw + $g ) ), (int) round( $r * ( $sh + $g ) ), (int) round( $sw ), (int) round( $sh ) );
				}
			}
		}
		return $b;
	}

	/** Portrait (4:5, untuk Social Card): 3 → 1 besar di atas + 2 di bawah; 4–5 → 2×2; ≥6 → 2×3. */
	private static function boxes_portrait( $n, $W, $H ) {
		$g = self::GAP;
		$b = array();
		if ( $n >= 6 || $n === 4 || $n === 5 ) {
			$rows = $n >= 6 ? 3 : 2;
			$w    = ( $W - $g ) / 2;
			$h    = ( $H - ( $rows - 1 ) * $g ) / $rows;
			for ( $r = 0; $r < $rows; $r++ ) {
				for ( $c = 0; $c < 2; $c++ ) {
					$b[] = array( (int) round( $c * ( $w + $g ) ), (int) round( $r * ( $h + $g ) ), (int) round( $w ), (int) round( $h ) );
				}
			}
			return $b;
		}
		$th  = (int) round( $H * 0.56 );
		$b[] = array( 0, 0, $W, $th );
		$w   = ( $W - $g ) / 2;
		for ( $c = 0; $c < 2; $c++ ) {
			$b[] = array( (int) round( $c * ( $w + $g ) ), $th + $g, (int) round( $w ), $H - $th - $g );
		}
		return $b;
	}

	/** Font banner: font template GwiGwi Social Card bila terpasang, selain itu Open Sauce Sans bawaan plugin. */
	public static function font() {
		if ( class_exists( 'GWSC_Plugin' ) && method_exists( 'GWSC_Plugin', 'font_path' ) ) {
			$f = GWSC_Plugin::font_path();
			if ( $f && is_readable( $f ) ) {
				return $f;
			}
		}
		return GWP_DIR . 'assets/fonts/OpenSauceSans-ExtraBold.ttf';
	}

	private static function hex( $c, $def = array( 229, 0, 18 ) ) {
		$c = ltrim( (string) $c, '#' );
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $c ) ) {
			return $def;
		}
		return array( hexdec( substr( $c, 0, 2 ) ), hexdec( substr( $c, 2, 2 ) ), hexdec( substr( $c, 4, 2 ) ) );
	}

	/** Bungkus teks ke beberapa baris selebar $max piksel; kecilkan huruf sampai muat $lines baris. */
	private static function fit( $font, $text, $max, $lines, $size, $min ) {
		for ( ; $size >= $min; $size -= 2 ) {
			$words = preg_split( '/\s+/u', trim( $text ) );
			$out   = array();
			$cur   = '';
			foreach ( $words as $w ) {
				$try = '' === $cur ? $w : $cur . ' ' . $w;
				$bb  = imagettfbbox( $size, 0, $font, $try );
				if ( ( $bb[2] - $bb[0] ) <= $max || '' === $cur ) {
					$cur = $try;
				} else {
					$out[] = $cur;
					$cur   = $w;
				}
			}
			if ( '' !== $cur ) {
				$out[] = $cur;
			}
			if ( count( $out ) <= $lines ) {
				return array( $out, $size );
			}
		}
		// Tetap terlalu panjang: potong dan beri elipsis.
		$out                   = array_slice( $out, 0, $lines );
		$out[ $lines - 1 ]    .= '…';
		return array( $out, $min );
	}

	/** Banner judul: gradasi gelap di bawah + kotak warna merek berisi judul (gaya template GwiGwi). */
	private static function banner( $im, $title, $color ) {
		$font = self::font();
		if ( '' === trim( $title ) || ! function_exists( 'imagettftext' ) || ! is_readable( $font ) ) {
			return;
		}
		$W = imagesx( $im );
		$H = imagesy( $im );
		imagealphablending( $im, true );
		// Gradasi gelap 45% bagian bawah agar teks selalu terbaca.
		$gh = (int) round( $H * 0.45 );
		for ( $i = 0; $i < $gh; $i++ ) {
			$a = (int) round( 127 - 100 * ( $i / $gh ) ); // 127 = transparan … 27 = cukup gelap
			imagefilledrectangle( $im, 0, $H - $gh + $i, $W, $H - $gh + $i, imagecolorallocatealpha( $im, 0, 0, 0, max( 0, min( 127, $a ) ) ) );
		}
		$pad  = 34;
		$bpad = 18;
		list( $lines, $size ) = self::fit( $font, $title, $W - 2 * $pad - 2 * $bpad, 3, 46, 26 );
		$lh   = (int) round( $size * 1.32 );
		$cap  = imagettfbbox( $size, 0, $font, 'H' );
		$caph = abs( $cap[7] - $cap[1] );
		$tw   = 0;
		foreach ( $lines as $l ) {
			$bb = imagettfbbox( $size, 0, $font, $l );
			$tw = max( $tw, $bb[2] - $bb[0] );
		}
		$bh = ( count( $lines ) - 1 ) * $lh + $caph + 2 * $bpad + (int) round( $size * 0.25 );
		$x1 = $pad;
		$y2 = $H - $pad;
		$y1 = $y2 - $bh;
		list( $r, $g, $b ) = self::hex( $color );
		imagefilledrectangle( $im, $x1, $y1, $x1 + $tw + 2 * $bpad, $y2, imagecolorallocate( $im, $r, $g, $b ) );
		$white = imagecolorallocate( $im, 255, 255, 255 );
		foreach ( $lines as $i => $l ) {
			imagettftext( $im, $size, 0, $x1 + $bpad, $y1 + $bpad + $caph + $i * $lh, $white, $font, $l );
		}
	}

	private static function load( $att_id ) {
		$file = get_attached_file( $att_id );
		if ( ! $file || ! file_exists( $file ) || filesize( $file ) > 20 * MB_IN_BYTES ) {
			return null;
		}
		$bin = file_get_contents( $file ); // phpcs:ignore
		$im  = $bin ? @imagecreatefromstring( $bin ) : false; // phpcs:ignore
		return $im ? $im : null;
	}

	/** Tempel gambar ke kotak dengan potongan "cover" (tidak gepeng). Wajah biasanya di bagian atas cover: potong dari atas-tengah. */
	private static function place( $dst, $src, $box ) {
		list( $x, $y, $w, $h ) = $box;
		$sw = imagesx( $src );
		$sh = imagesy( $src );
		if ( $sw < 2 || $sh < 2 ) {
			return;
		}
		$scale = max( $w / $sw, $h / $sh );
		$cw    = (int) round( $w / $scale );
		$ch    = (int) round( $h / $scale );
		$cx    = (int) round( ( $sw - $cw ) / 2 );
		$cy    = (int) round( ( $sh - $ch ) * 0.2 );
		imagecopyresampled( $dst, $src, $x, $y, $cx, $cy, $w, $h, $cw, $ch );
	}

	/**
	 * Buat kolase dari attachment, simpan ke Media Library.
	 *
	 * @param int[]  $atts      ID attachment berurutan (nomor 1 dulu).
	 * @param string $caption   Caption (judul-judul anime).
	 * @return int|WP_Error ID attachment kolase.
	 */
	public static function make( $atts, $post_id, $title, $alt, $caption, $layout = 'auto', $opt = array() ) {
		$W      = (int) ( $opt['w'] ?? self::W );
		$H      = (int) ( $opt['h'] ?? self::H );
		$banner = (string) ( $opt['banner'] ?? '' );
		$suffix = (string) ( $opt['suffix'] ?? 'kolase' );
		if ( ! self::supported() ) {
			return new WP_Error( 'gwp_collage', 'Server tidak mendukung GD.' );
		}
		$imgs = array();
		foreach ( array_unique( array_map( 'intval', $atts ) ) as $a ) {
			$im = self::load( $a );
			if ( $im ) {
				$imgs[] = $im;
			}
			if ( count( $imgs ) >= 6 ) {
				break;
			}
		}
		if ( count( $imgs ) < 3 ) {
			foreach ( $imgs as $im ) {
				imagedestroy( $im );
			}
			return new WP_Error( 'gwp_collage', 'Gambar anime kurang dari 3.' );
		}
		$boxes  = self::boxes( $layout, count( $imgs ), $W, $H );
		$canvas = imagecreatetruecolor( $W, $H );
		imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 15, 15, 20 ) ); // warna celah/garis pemisah
		foreach ( $boxes as $i => $box ) {
			if ( isset( $imgs[ $i ] ) ) {
				self::place( $canvas, $imgs[ $i ], $box );
			}
		}
		foreach ( $imgs as $im ) {
			imagedestroy( $im );
		}
		if ( '' !== $banner ) {
			self::banner( $canvas, $banner, $opt['color'] ?? '#e50012' );
		}

		$id = self::save( $canvas, $post_id, $title ? $title : 'kolase-anime', $alt, $caption, $suffix );
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, '_gwp_collage', 1 );
		}
		return $id;
	}

	/** Simpan kanvas GD sebagai JPEG di Media Library. */
	private static function save( $canvas, $post_id, $title, $alt, $caption, $suffix ) {
		$title = GWP_Images::clean_label( $title, $post_id );
		$alt   = GWP_Images::clean_label( $alt, $post_id );
		$title = '' !== $title ? $title : ( '' !== $alt ? $alt : 'gambar' );
		$up = wp_upload_dir();
		if ( ! empty( $up['error'] ) ) {
			imagedestroy( $canvas );
			return new WP_Error( 'gwp_collage', $up['error'] );
		}
		$name = wp_unique_filename( $up['path'], sanitize_title( $title ) . '-' . $suffix . '.jpg' );
		$file = trailingslashit( $up['path'] ) . $name;
		$ok   = imagejpeg( $canvas, $file, 88 );
		imagedestroy( $canvas );
		if ( ! $ok ) {
			return new WP_Error( 'gwp_collage', 'Gagal menyimpan kolase.' );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = wp_insert_attachment( array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => $title,
			'post_excerpt'   => $caption,
			'post_status'    => 'inherit',
		), $file, $post_id, true );
		if ( is_wp_error( $id ) ) {
			@unlink( $file ); // phpcs:ignore
			return $id;
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $id, '_gwp_uploaded', 1 );
		return (int) $id;
	}

	/** Lebar minimal featured image (Google Discover / kartu besar media sosial). */
	const MIN_FEATURED = 1200;

	/**
	 * Pastikan featured image minimal 1200 px. Gambar yang lebih kecil diletakkan di tengah kanvas 1200×675
	 * dengan latar versi gambar yang sama yang diperbesar dan di-blur, bukan diperbesar sampai pecah.
	 * Gambar asli tetap utuh (dipakai di isi artikel). Mengembalikan ID gambar yang layak jadi featured.
	 */
	public static function ensure_wide( $att_id, $post_id = 0 ) {
		$att_id = (int) $att_id;
		if ( ! $att_id || ! self::supported() ) {
			return $att_id;
		}
		$meta = wp_get_attachment_metadata( $att_id );
		$w    = (int) ( $meta['width'] ?? 0 );
		if ( ! $w ) {
			$sz = @getimagesize( (string) get_attached_file( $att_id ) ); // phpcs:ignore
			$w  = $sz ? (int) $sz[0] : 0;
		}
		if ( ! $w || $w >= self::MIN_FEATURED ) {
			return $att_id;
		}
		$done = (int) get_post_meta( $att_id, '_gwp_wide_id', true ); // sudah pernah dibuat
		if ( $done && get_attached_file( $done ) && file_exists( get_attached_file( $done ) ) ) {
			return $done;
		}
		$src = self::load( $att_id );
		if ( ! $src ) {
			return $att_id;
		}
		$W  = self::W;
		$H  = self::H;
		$sw = imagesx( $src );
		$sh = imagesy( $src );

		// Latar: potong "cover", perkecil 1/10, blur berulang, perbesar lagi → blur halus dan murah; sedikit digelapkan.
		$sm = imagecreatetruecolor( (int) ( $W / 10 ), (int) ( $H / 10 ) );
		self::place( $sm, $src, array( 0, 0, imagesx( $sm ), imagesy( $sm ) ) );
		for ( $i = 0; $i < 6; $i++ ) {
			imagefilter( $sm, IMG_FILTER_GAUSSIAN_BLUR );
		}
		imagefilter( $sm, IMG_FILTER_BRIGHTNESS, -35 );
		$canvas = imagecreatetruecolor( $W, $H );
		imagecopyresampled( $canvas, $sm, 0, 0, 0, 0, $W, $H, imagesx( $sm ), imagesy( $sm ) );
		imagedestroy( $sm );

		// Gambar asli utuh di tengah: muat setinggi kanvas, diperbesar maksimal 1,6× agar tidak pecah.
		$scale = min( ( $W - 40 ) / $sw, ( $H - 40 ) / $sh, 1.6 );
		$dw    = (int) round( $sw * $scale );
		$dh    = (int) round( $sh * $scale );
		$dx    = (int) ( ( $W - $dw ) / 2 );
		$dy    = (int) ( ( $H - $dh ) / 2 );
		// Bayangan tipis agar gambar "terangkat" dari latar.
		imagealphablending( $canvas, true );
		for ( $k = 1; $k <= 8; $k++ ) {
			imagefilledrectangle( $canvas, $dx - $k + 4, $dy - $k + 8, $dx + $dw + $k + 4, $dy + $dh + $k + 8, imagecolorallocatealpha( $canvas, 0, 0, 0, 120 ) );
		}
		imagecopyresampled( $canvas, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh );
		imagedestroy( $src );

		$title = get_the_title( $att_id );
		$alt   = (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true );
		$id    = self::save( $canvas, $post_id ? $post_id : (int) wp_get_post_parent_id( $att_id ), $title ? $title : 'featured', $alt, (string) wp_get_attachment_caption( $att_id ), 'featured' );
		if ( is_wp_error( $id ) ) {
			return $att_id;
		}
		update_post_meta( $id, '_gwp_wide_of', $att_id );
		update_post_meta( $att_id, '_gwp_wide_id', $id );
		$srcurl = get_post_meta( $att_id, '_gwp_image_source', true );
		if ( $srcurl ) {
			update_post_meta( $id, '_gwp_image_source', $srcurl );
		}
		return (int) $id;
	}

	/** set_post_thumbnail, dengan jaminan lebar ≥1200 px. */
	public static function set_featured( $post_id, $att_id ) {
		$id = self::ensure_wide( $att_id, $post_id );
		set_post_thumbnail( $post_id, $id );
		return $id;
	}

	/* ---------- Hook: setiap featured image yang dipasang dengan cara apa pun ---------- */

	private static $busy = false;

	public static function init() {
		add_action( 'added_post_meta', array( __CLASS__, 'on_thumb' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_thumb' ), 10, 4 );
		add_action( 'wp_ajax_gwp_fix_featured', array( __CLASS__, 'ajax_fix' ) );
	}

	/** Jenis konten yang featured image-nya dijaga ≥1200 px (CPT anime tidak: cover-nya memang portrait). */
	public static function post_types() {
		return (array) apply_filters( 'gwp_wide_post_types', array( 'post' ) );
	}

	/** Ganti featured image yang lebih kecil dari 1200 px dengan kanvasnya. Mengembalikan ID baru bila diganti. */
	public static function fix_post( $post_id, $att_id ) {
		$att_id = (int) $att_id;
		if ( ! $att_id || 'attachment' !== get_post_type( $att_id ) || ! in_array( get_post_type( $post_id ), self::post_types(), true ) ) {
			return 0;
		}
		$new = self::ensure_wide( $att_id, $post_id );
		if ( ! $new || $new === $att_id ) {
			return 0;
		}
		self::$busy = true;
		update_post_meta( $post_id, '_thumbnail_id', $new );
		self::$busy = false;
		return $new;
	}

	public static function on_thumb( $meta_id, $post_id, $key, $value ) {
		if ( '_thumbnail_id' !== $key || self::$busy || ! GWP_Settings::get( 'featured_wide' ) || wp_is_post_revision( $post_id ) || ! self::supported() ) {
			return;
		}
		self::fix_post( $post_id, (int) $value );
	}

	/** Perbaiki featured image lama secara bertahap (dipanggil berulang dari halaman pengaturan). */
	public static function ajax_fix() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		if ( ! self::supported() ) {
			wp_send_json_error( array( 'message' => 'Server tidak mendukung GD, kanvas tidak bisa dibuat.' ) );
		}
		@set_time_limit( 120 ); // phpcs:ignore
		$before = (int) ( $_POST['before'] ?? 0 ); // phpcs:ignore
		$args   = array(
			'post_type'        => self::post_types(),
			'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
			'meta_key'         => '_thumbnail_id', // phpcs:ignore
			'orderby'          => 'ID',
			'order'            => 'DESC',
			'fields'           => 'ids',
			'suppress_filters' => true,
		);
		$total = 0;
		if ( ! $before ) {
			$total = count( get_posts( $args + array( 'posts_per_page' => -1 ) ) );
		}
		$where = function ( $w ) use ( $before ) {
			global $wpdb;
			return $before ? $w . $wpdb->prepare( " AND {$wpdb->posts}.ID < %d", $before ) : $w;
		};
		add_filter( 'posts_where', $where );
		$ids = get_posts( array_merge( $args, array( 'posts_per_page' => 12, 'suppress_filters' => false ) ) );
		remove_filter( 'posts_where', $where );
		$fixed = array();
		$last  = $before;
		$t0    = microtime( true );
		foreach ( $ids as $pid ) {
			$last = $pid;
			if ( self::fix_post( $pid, (int) get_post_thumbnail_id( $pid ) ) ) {
				$fixed[] = array( 'title' => html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ), 'url' => get_edit_post_link( $pid, 'raw' ) );
			}
			if ( microtime( true ) - $t0 > 40 ) {
				break;
			}
		}
		wp_send_json_success( array(
			'total'   => $total,
			'scanned' => count( $ids ) ? array_search( $last, $ids, true ) + 1 : 0,
			'fixed'   => $fixed,
			'before'  => $last,
			'done'    => ! $ids || ( count( $ids ) < 12 && $last === end( $ids ) ),
		) );
	}
}
