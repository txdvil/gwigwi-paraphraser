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
	private static function boxes( $layout, $n ) {
		$g = self::GAP;
		$W = self::W;
		$H = self::H;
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
	public static function make( $atts, $post_id, $title, $alt, $caption, $layout = 'auto' ) {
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
		$boxes  = self::boxes( $layout, count( $imgs ) );
		$canvas = imagecreatetruecolor( self::W, self::H );
		imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 15, 15, 20 ) ); // warna celah/garis pemisah
		foreach ( $boxes as $i => $box ) {
			if ( isset( $imgs[ $i ] ) ) {
				self::place( $canvas, $imgs[ $i ], $box );
			}
		}
		foreach ( $imgs as $im ) {
			imagedestroy( $im );
		}

		$up = wp_upload_dir();
		if ( ! empty( $up['error'] ) ) {
			imagedestroy( $canvas );
			return new WP_Error( 'gwp_collage', $up['error'] );
		}
		$name = wp_unique_filename( $up['path'], sanitize_title( $title ? $title : 'kolase-anime' ) . '-kolase.jpg' );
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
		update_post_meta( $id, '_gwp_collage', 1 );
		return (int) $id;
	}
}
