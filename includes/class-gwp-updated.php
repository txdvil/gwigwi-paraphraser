<?php
/**
 * Label "Diperbarui: 8 Desember 2026" di atas isi artikel panduan/event yang diperbarui setelah terbit.
 *
 * @package GwiGwi_Paraphraser
 */

defined( 'ABSPATH' ) || exit;

class GWP_Updated {

	/** Selisih minimal tanggal modifikasi dari tanggal terbit. */
	const MIN_GAP = DAY_IN_SECONDS;

	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'filter' ), 5 );
	}

	/** Daftar satu per baris (koma juga diterima) → ['a','b','c'] (slug). */
	public static function slugs( $s ) {
		$out = array();
		foreach ( preg_split( '/[,\n]+/', (string) $s ) as $x ) {
			$x = sanitize_title( trim( $x ) );
			if ( '' !== $x ) {
				$out[ $x ] = $x;
			}
		}
		return array_values( $out );
	}

	/** Kata kunci satu per baris (koma juga diterima) → ['Panduan','cara'] (teks, bukan slug). */
	public static function words( $s ) {
		$out = array();
		foreach ( preg_split( '/[,\n]+/', (string) $s ) as $x ) {
			$x = trim( sanitize_text_field( $x ) );
			if ( '' !== $x ) {
				$out[ mb_strtolower( $x ) ] = $x;
			}
		}
		return array_values( $out );
	}

	/** Artikel panduan/event: tag, kategori, atau judul cocok dengan pengaturan. */
	public static function is_guide( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		$tags = self::slugs( GWP_Settings::get( 'updated_tags' ) );
		if ( $tags && has_tag( $tags, $post ) ) {
			return true;
		}
		$cats = self::slugs( GWP_Settings::get( 'updated_cats' ) );
		if ( $cats && has_category( $cats, $post ) ) {
			return true;
		}
		$kw = self::words( GWP_Settings::get( 'updated_keywords' ) );
		if ( $kw ) {
			$re = '/\b(?:' . implode( '|', array_map( function ( $k ) {
				return preg_quote( $k, '/' );
			}, $kw ) ) . ')\b/iu';
			if ( preg_match( $re, html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Diperbarui minimal 24 jam setelah terbit (waktu GMT). */
	public static function is_updated( $post ) {
		$pub = (int) get_post_time( 'U', true, $post );
		$mod = (int) get_post_modified_time( 'U', true, $post );
		return $pub && $mod && ( $mod - $pub ) >= self::MIN_GAP;
	}

	public static function label_html( $post ) {
		$mod  = (int) get_post_modified_time( 'U', true, $post );
		$iso  = get_post_modified_time( 'c', true, $post );
		$text = trim( (string) GWP_Settings::get( 'updated_text' ) );
		$text = '' !== $text ? $text : 'Diperbarui:';
		return '<p class="gwp-tgl-diperbarui" style="font-size:.9em;opacity:.8;margin:0 0 1em">' . esc_html( $text ) . ' <time datetime="' . esc_attr( $iso ) . '">' . esc_html( wp_date( 'j F Y', $mod ) ) . '</time></p>';
	}

	public static function should_show( $post = null ) {
		$post = get_post( $post );
		$ok   = $post
			&& GWP_Settings::get( 'updated_label' )
			&& ! is_feed()
			&& ! self::is_amp()
			&& ! doing_filter( 'get_the_excerpt' ) && ! doing_filter( 'wp_trim_excerpt' )
			&& is_singular( 'post' ) && in_the_loop() && is_main_query()
			&& 'post' === $post->post_type
			&& (int) get_queried_object_id() === (int) $post->ID
			&& self::is_updated( $post )
			&& self::is_guide( $post );
		return (bool) apply_filters( 'gwp_show_updated_label', $ok, $post );
	}

	public static function filter( $content ) {
		if ( ! self::should_show() ) {
			return $content;
		}
		return self::label_html( get_post() ) . $content;
	}

	/** Halaman AMP (plugin AMP resmi, AMP for WP, Yoast/Rank Math AMP). */
	private static function is_amp() {
		if ( function_exists( 'amp_is_request' ) ) {
			return (bool) amp_is_request();
		}
		if ( function_exists( 'is_amp_endpoint' ) ) {
			return (bool) is_amp_endpoint();
		}
		if ( function_exists( 'ampforwp_is_amp_endpoint' ) ) {
			return (bool) ampforwp_is_amp_endpoint();
		}
		return false;
	}
}
