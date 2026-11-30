<?php
/**
 * Integrasi dengan plugin Autonime (CPT anime + shortcode [anime_card]) untuk format "Listicle anime" di Ide Artikel.
 *
 * Tiap item listicle di konten AI ditandai [[ANIME: judul romaji | judul Inggris]]. Penanda itu diganti dengan:
 *   [anime_card id="…"]  → kartu anime dari CPT Autonime (anime yang belum ada diimpor dulu dari AniList sebagai draft)
 *   gambar ber-caption   → cover dari CPT anime, atau Google Images bila tidak ada
 *
 * @package GwiGwi_Paraphraser
 */

defined( 'ABSPATH' ) || exit;

class GWP_Anime {

	/** Plugin Autonime aktif? */
	public static function available() {
		return class_exists( '\PXA\Application\ContentTypes' ) && class_exists( '\PXA\Application\Anilist' ) && shortcode_exists( 'anime_card' );
	}

	public static function post_type() {
		return self::available() ? \PXA\Application\ContentTypes::post_type() : 'anime';
	}

	private static function norm( $s ) {
		$s = remove_accents( mb_strtolower( html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' ) ) );
		$s = str_replace( array( '2nd season', '3rd season', 'second season', 'third season' ), array( 'season 2', 'season 3', 'season 2', 'season 3' ), $s );
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
	}

	/** Cari anime di CPT berdasarkan judul (cocok persis setelah dinormalisasi). */
	public static function find_local( $titles ) {
		$pt = self::post_type();
		foreach ( array_filter( (array) $titles ) as $t ) {
			$n   = self::norm( $t );
			$ids = get_posts( array(
				'post_type'        => $pt,
				'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				's'                => $t,
				'posts_per_page'   => 10,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			) );
			foreach ( $ids as $id ) {
				if ( self::norm( get_the_title( $id ) ) === $n ) {
					return (int) $id;
				}
			}
		}
		return 0;
	}

	/** ID AniList teratas untuk sebuah judul. */
	private static function anilist_search( $title ) {
		$q = 'query ($s: String) { Page(perPage: 5) { media(search: $s, type: ANIME, sort: SEARCH_MATCH) { id title { romaji english } } } }';
		$d = \PXA\Application\Anilist::request( $q, array( 's' => $title ) );
		if ( ! $d || empty( $d->Page->media ) ) {
			return null;
		}
		return $d->Page->media[0];
	}

	private static function by_anilist_id( $aid ) {
		$ids = get_posts( array(
			'post_type'        => self::post_type(),
			'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'meta_key'         => 'animeID', // phpcs:ignore
			'meta_value'       => (string) $aid, // phpcs:ignore
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Anime di CPT untuk sebuah item; bila belum ada, impor dari AniList sebagai draft lewat Autonime.
	 *
	 * @return array{id:int,imported:bool,title:string}|WP_Error
	 */
	public static function resolve( $romaji, $english = '' ) {
		if ( ! self::available() ) {
			return new WP_Error( 'gwp_anime', 'Plugin Autonime tidak aktif.' );
		}
		$id = self::find_local( array( $romaji, $english ) );
		if ( $id ) {
			return array( 'id' => $id, 'imported' => false, 'title' => get_the_title( $id ) );
		}
		$m = self::anilist_search( $romaji ? $romaji : $english );
		if ( ! $m && $english && $romaji ) {
			$m = self::anilist_search( $english );
		}
		if ( ! $m ) {
			return new WP_Error( 'gwp_anime', 'tidak ditemukan di AniList' . ( \PXA\Application\Anilist::$last_error ? ' (' . \PXA\Application\Anilist::$last_error . ')' : '' ) );
		}
		$aid = (int) $m->id;
		$id  = self::by_anilist_id( $aid );
		if ( ! $id ) {
			$id = self::find_local( array( $m->title->romaji ?? '', $m->title->english ?? '' ) );
		}
		if ( $id ) {
			return array( 'id' => $id, 'imported' => false, 'title' => get_the_title( $id ) );
		}
		$data = \PXA\Application\Anilist::get_import_data( $aid );
		if ( ! $data ) {
			return new WP_Error( 'gwp_anime', 'gagal mengambil data AniList: ' . \PXA\Application\Anilist::$last_error );
		}
		try {
			$importer = new \PXA\Application\ViewPage();
			$res      = $importer->do_import( wp_slash( $data ), array(
				'author' => get_current_user_id(),
				'status' => 'draft',
				'auto'   => true,
			) );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'gwp_anime', 'impor Autonime gagal: ' . $e->getMessage() );
		}
		$id = ! empty( $res['id'] ) ? (int) $res['id'] : self::by_anilist_id( $aid );
		if ( ! $id ) {
			return new WP_Error( 'gwp_anime', 'impor Autonime gagal' . ( ! empty( $res['message'] ) ? ': ' . $res['message'] : '' ) );
		}
		return array( 'id' => $id, 'imported' => true, 'title' => get_the_title( $id ) );
	}

	/** HTML gambar ber-caption (format editor klasik) dari sebuah attachment. */
	private static function figure( $att_id, $alt, $caption ) {
		$src = wp_get_attachment_image_src( $att_id, 'large' );
		if ( $src && (int) $src[1] <= 1 ) { // metadata ukuran belum dibuat (mis. cover hasil impor)
			$file = get_attached_file( $att_id );
			if ( $file && file_exists( $file ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
				wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, $file ) );
				$src = wp_get_attachment_image_src( $att_id, 'large' );
			}
		}
		if ( ! $src || (int) $src[1] <= 1 ) { // file kosong/rusak
			return '';
		}
		$img = '<img class="aligncenter size-large wp-image-' . (int) $att_id . '" src="' . esc_url( $src[0] ) . '" alt="' . esc_attr( $alt ) . '" width="' . (int) $src[1] . '" height="' . (int) $src[2] . '" />';
		if ( '' === trim( (string) $caption ) ) {
			return '<p>' . $img . '</p>';
		}
		return '[caption id="attachment_' . (int) $att_id . '" align="aligncenter" width="' . (int) $src[1] . '"]' . $img . ' ' . esc_html( $caption ) . '[/caption]';
	}

	/** Gambar untuk satu anime: cover CPT → Google Images. */
	private static function image( $anime_id, $name, $post_id, $post_title ) {
		$alt = $name;
		if ( $anime_id ) {
			$thumb = get_post_thumbnail_id( $anime_id );
			$fig = $thumb ? self::figure( $thumb, $alt, $name ) : '';
			if ( $fig ) {
				return $fig;
			}
		}
		if ( 'none' === GWP_Settings::get( 'image_search' ) ) {
			return '';
		}
		$found = GWP_Images::search( $name . ' anime key visual' );
		if ( is_wp_error( $found ) || ! $found ) {
			return '';
		}
		foreach ( array_slice( $found, 0, 4 ) as $c ) {
			if ( ! empty( $c['width'] ) && $c['width'] < 400 ) {
				continue;
			}
			$att = GWP_Images::sideload( array( $c['full'], $c['thumb'] ), $post_id, sanitize_title( $name ), $alt, $c['credit'], $post_title, $c['page'] ?? '' );
			if ( ! is_wp_error( $att ) ) {
				return self::figure( $att, $alt, $c['credit'] );
			}
		}
		return '';
	}

	/**
	 * Ganti semua penanda [[ANIME: …]] dengan kartu + gambar.
	 *
	 * @return array{content:string,notes:string[],thumb:int}
	 */
	public static function build( $content, $post_id, $post_title ) {
		$notes = array();
		$first = 0;
		$out   = preg_replace_callback( '#(?:<p>\s*)?\[\[ANIME:\s*([^\]|]+?)\s*(?:\|\s*([^\]]*?)\s*)?\]\](?:\s*</p>)?#iu', function ( $m ) use ( &$notes, &$first, $post_id, $post_title ) {
			$romaji  = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
			$english = trim( html_entity_decode( $m[2] ?? '', ENT_QUOTES, 'UTF-8' ) );
			$r       = self::resolve( $romaji, $english );
			$html    = '';
			$aid     = 0;
			$name    = $romaji;
			if ( is_wp_error( $r ) ) {
				$notes[] = $romaji . ': kartu dilewati, ' . $r->get_error_message() . '.';
			} else {
				$aid  = $r['id'];
				$name = $r['title'] ? $r['title'] : $romaji;
				$html = '[anime_card id="' . $aid . '"]';
				if ( $r['imported'] ) {
					$notes[] = $name . ': diimpor dari AniList sebagai draft anime. Terbitkan dulu supaya kartunya tampil.';
				} elseif ( 'publish' !== get_post_status( $aid ) ) {
					$notes[] = $name . ': anime masih ' . get_post_status( $aid ) . '. Terbitkan dulu supaya kartunya tampil.';
				}
			}
			$img = self::image( $aid, $name, $post_id, $post_title );
			if ( $img && ! $first && preg_match( '/attachment_(\d+)|wp-image-(\d+)/', $img, $im ) ) {
				$first = (int) ( $im[1] ? $im[1] : $im[2] );
			}
			return "\n" . $html . "\n\n" . $img . "\n\n";
		}, (string) $content );
		return array( 'content' => $out, 'notes' => $notes, 'thumb' => $first );
	}
}
