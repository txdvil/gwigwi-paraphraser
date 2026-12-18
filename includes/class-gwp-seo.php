<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sinyal SEO & AI search di halaman artikel:
 * - Schema VideoObject untuk video YouTube di artikel (judul, deskripsi, thumbnail, tanggal upload, durasi).
 * - Transkrip video channel sendiri (bisa dibuka/tutup) + properti "transcript" di schema.
 * - Kotak penulis (nama, foto, bio) di akhir artikel.
 *
 * Data video diambil lewat YouTube Data API di latar belakang (WP-Cron), disimpan di post meta,
 * jadi halaman publik tidak pernah menunggu API.
 */
class GWP_Seo {

	const META     = '_gwp_vmeta';
	const MAX_VID  = 3;
	const MAX_TRAN = 15000; // karakter transkrip yang ditampilkan.

	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'video_schema' ), 30 );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 30 );
		add_action( 'gwp_seo_fetch_video', array( __CLASS__, 'fetch' ) );
		add_action( 'save_post_post', array( __CLASS__, 'on_save' ), 20, 2 );
	}

	/* ================= Deteksi video ================= */

	/** ID video YouTube di konten + field video tema (mis. mvp_video_embed). */
	public static function video_ids( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return array();
		}
		$hay = (string) $post->post_content;
		if ( class_exists( 'GWP_YouTube' ) ) {
			$k = GWP_YouTube::embed_key();
			if ( $k ) {
				$hay .= "\n" . (string) get_post_meta( $post->ID, $k, true );
			}
		}
		preg_match_all( '~(?:youtube(?:-nocookie)?\.com/(?:embed/|watch\?(?:[^"\'\s<]*&)?v=|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $hay, $m );
		return array_slice( array_values( array_unique( $m[1] ) ), 0, self::MAX_VID );
	}

	/** Rank Math / Yoast Video sudah membuat VideoObject: jangan dobel. */
	private static function seo_plugin_has_video( $pid ) {
		if ( defined( 'WPSEO_VIDEO_VERSION' ) || class_exists( 'WPSEO_Video_Sitemap' ) ) {
			return true;
		}
		foreach ( (array) get_post_meta( $pid ) as $k => $v ) {
			if ( 0 === strpos( $k, 'rank_math_schema_VideoObject' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function stored( $pid ) {
		$v = get_post_meta( $pid, self::META, true );
		return is_array( $v ) ? $v : array();
	}

	/* ================= Ambil data video (latar belakang) ================= */

	public static function on_save( $pid, $post ) {
		if ( wp_is_post_revision( $pid ) || 'publish' !== $post->post_status || ! GWP_Settings::get( 'video_schema' ) ) {
			return;
		}
		$ids  = self::video_ids( $post );
		$have = self::stored( $pid );
		if ( $ids && array_diff( $ids, array_keys( $have ) ) && ! wp_next_scheduled( 'gwp_seo_fetch_video', array( (int) $pid ) ) ) {
			wp_schedule_single_event( time() + 30, 'gwp_seo_fetch_video', array( (int) $pid ) );
		}
	}

	/** Dipanggil WP-Cron: isi metadata (dan transkrip video channel sendiri) untuk video di post. */
	public static function fetch( $pid ) {
		$ids = self::video_ids( $pid );
		if ( ! $ids || ! class_exists( 'GWP_YouTube' ) ) {
			return;
		}
		$have = self::stored( $pid );
		$need = array_values( array_diff( $ids, array_keys( $have ) ) );
		if ( ! $need ) {
			return;
		}
		$key = GWP_YouTube::api_key();
		if ( ! $key ) {
			return;
		}
		$res = wp_remote_get( add_query_arg( array(
			'part' => 'snippet,contentDetails',
			'id'   => implode( ',', $need ),
			'key'  => $key,
		), 'https://www.googleapis.com/youtube/v3/videos' ), array( 'timeout' => 15 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return; // Dicoba lagi saat post disimpan / dibuka berikutnya.
		}
		$d   = json_decode( wp_remote_retrieve_body( $res ), true );
		$own = GWP_YouTube::channel_id();
		foreach ( (array) ( $d['items'] ?? array() ) as $it ) {
			$sn  = (array) ( $it['snippet'] ?? array() );
			$th  = (array) ( $sn['thumbnails'] ?? array() );
			$img = array();
			foreach ( array( 'maxres', 'standard', 'high', 'medium', 'default' ) as $q ) {
				if ( ! empty( $th[ $q ]['url'] ) ) {
					$img[] = esc_url_raw( $th[ $q ]['url'] );
				}
			}
			$v = array(
				'name'     => sanitize_text_field( $sn['title'] ?? '' ),
				'desc'     => sanitize_textarea_field( mb_substr( (string) ( $sn['description'] ?? '' ), 0, 1000 ) ),
				'date'     => sanitize_text_field( $sn['publishedAt'] ?? '' ),
				'thumbs'   => array_slice( $img, 0, 3 ),
				'duration' => sanitize_text_field( $it['contentDetails']['duration'] ?? '' ),
				'own'      => $own && ( $sn['channelId'] ?? '' ) === $own,
				'tr'       => '',
			);
			if ( $v['own'] && class_exists( 'GWP_Captions' ) ) {
				$cap = GWP_Captions::fetch( $it['id'], 'id' );
				if ( ! is_wp_error( $cap ) && ! empty( $cap['segments'] ) ) {
					$paras = GWP_Captions::paragraphs( $cap['segments'], 45 );
					$v['tr'] = mb_substr( implode( "\n", wp_list_pluck( $paras, 2 ) ), 0, self::MAX_TRAN );
				}
			}
			$have[ $it['id'] ] = $v;
		}
		// Video yang tidak ditemukan API (dihapus/privat): tandai supaya tidak dicoba terus.
		foreach ( $need as $id ) {
			if ( ! isset( $have[ $id ] ) ) {
				$have[ $id ] = array( 'missing' => 1 );
			}
		}
		update_post_meta( $pid, self::META, $have );
	}

	/** Data video siap pakai untuk post; jadwalkan pengambilan bila belum ada. */
	public static function videos( $pid ) {
		$ids  = self::video_ids( $pid );
		$have = self::stored( $pid );
		$out  = array();
		$miss = false;
		foreach ( $ids as $id ) {
			if ( ! isset( $have[ $id ] ) ) {
				$miss = true;
				continue;
			}
			if ( empty( $have[ $id ]['missing'] ) && ! empty( $have[ $id ]['date'] ) ) {
				$out[ $id ] = $have[ $id ];
			}
		}
		if ( $miss && ! wp_next_scheduled( 'gwp_seo_fetch_video', array( (int) $pid ) ) ) {
			wp_schedule_single_event( time() + 10, 'gwp_seo_fetch_video', array( (int) $pid ) );
		}
		return $out;
	}

	/* ================= Output ================= */

	public static function video_schema() {
		if ( ! is_singular( 'post' ) || ! GWP_Settings::get( 'video_schema' ) ) {
			return;
		}
		$pid = get_queried_object_id();
		if ( self::seo_plugin_has_video( $pid ) ) {
			return;
		}
		$graph = array();
		foreach ( self::videos( $pid ) as $id => $v ) {
			if ( empty( $v['thumbs'] ) ) {
				continue;
			}
			$o = array(
				'@type'        => 'VideoObject',
				'@id'          => get_permalink( $pid ) . '#video-' . $id,
				'name'         => $v['name'] ? $v['name'] : get_the_title( $pid ),
				'description'  => $v['desc'] ? $v['desc'] : wp_strip_all_tags( get_the_excerpt( $pid ) ),
				'thumbnailUrl' => $v['thumbs'],
				'uploadDate'   => $v['date'],
				'embedUrl'     => 'https://www.youtube.com/embed/' . $id,
				'contentUrl'   => 'https://www.youtube.com/watch?v=' . $id,
				'isPartOf'     => array( '@id' => get_permalink( $pid ) ),
			);
			if ( $v['duration'] ) {
				$o['duration'] = $v['duration'];
			}
			if ( ! empty( $v['tr'] ) ) {
				$o['transcript'] = wp_strip_all_tags( $v['tr'] );
			}
			$graph[] = $o;
		}
		if ( ! $graph ) {
			return;
		}
		$data = array( '@context' => 'https://schema.org', '@graph' => $graph );
		echo "\n<script type=\"application/ld+json\" class=\"gwp-video-schema\">" . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	}

	public static function content( $html ) {
		if ( ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $html;
		}
		$pid = get_the_ID();

		// Transkrip video channel sendiri: teks yang bisa dibaca mesin pencari & AI, terlihat oleh pembaca.
		if ( GWP_Settings::get( 'video_schema' ) && ! self::seo_plugin_has_video( $pid ) ) {
			foreach ( self::videos( $pid ) as $v ) {
				if ( empty( $v['tr'] ) ) {
					continue;
				}
				$paras = array_filter( array_map( 'trim', explode( "\n", $v['tr'] ) ) );
				$html .= "\n" . '<details class="gwp-transcript" style="margin:1.5em 0"><summary style="cursor:pointer;font-weight:600">Transkrip video: ' . esc_html( $v['name'] ) . '</summary><div style="margin-top:.75em">'
					. implode( '', array_map( function ( $p ) {
						return '<p>' . esc_html( $p ) . '</p>';
					}, $paras ) )
					. '</div></details>';
			}
		}

		if ( GWP_Settings::get( 'author_box' ) ) {
			$html .= self::author_box( (int) get_post_field( 'post_author', $pid ) );
		}
		return $html;
	}

	public static function author_box( $uid ) {
		$bio = trim( (string) get_the_author_meta( 'description', $uid ) );
		if ( ! $uid || '' === $bio ) {
			return '';
		}
		$name = get_the_author_meta( 'display_name', $uid );
		$url  = get_author_posts_url( $uid );
		$web  = get_the_author_meta( 'user_url', $uid );
		return "\n" . '<aside class="gwp-author-box" style="display:flex;gap:16px;align-items:flex-start;margin:2em 0;padding:16px;border:1px solid rgba(0,0,0,.1);border-radius:8px">'
			. get_avatar( $uid, 72, '', $name, array( 'class' => 'gwp-author-avatar', 'extra_attr' => 'style="border-radius:50%;flex:none"' ) )
			. '<div><p style="margin:0 0 4px"><strong>Ditulis oleh <a href="' . esc_url( $url ) . '" rel="author">' . esc_html( $name ) . '</a></strong></p>'
			. '<p style="margin:0;font-size:.95em">' . esc_html( $bio ) . '</p>'
			. ( $web ? '<p style="margin:4px 0 0;font-size:.9em"><a href="' . esc_url( $web ) . '" rel="me noopener" target="_blank">' . esc_html( wp_parse_url( $web, PHP_URL_HOST ) ) . '</a></p>' : '' )
			. '</div></aside>';
	}
}
