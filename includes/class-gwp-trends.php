<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Trends "Trending now" lewat RSS publik (tanpa API key).
 * Isinya ±10 pencarian yang sedang melonjak per negara, dengan perkiraan trafik ("500+" = minimal 500)
 * dan berita yang memicunya. Dipakai sebagai bahan ide artikel; AI memilih yang relevan dengan niche situs.
 */
class GWP_Trends {

	const URL = 'https://trends.google.com/trending/rss?geo=';

	public static function geos() {
		return array( 'ID' => 'Indonesia', 'JP' => 'Jepang', 'KR' => 'Korea Selatan', 'US' => 'Amerika Serikat' );
	}

	/** Pilihan untuk dropdown: satu negara, atau Indonesia + satu negara lain. */
	public static function geo_options() {
		$g   = self::geos();
		$out = array();
		foreach ( $g as $k => $v ) {
			$out[ $k ] = $v;
		}
		foreach ( $g as $k => $v ) {
			if ( 'ID' !== $k ) {
				$out[ 'ID,' . $k ] = 'Indonesia + ' . $v;
			}
		}
		return $out;
	}

	/**
	 * @return array|WP_Error [ {title, traffic, traffic_min, started, news:[{title,url,source}], geo} ]
	 */
	public static function fetch( $geo = 'ID' ) {
		$geo = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $geo ) );
		$key = 'gwp_trends_' . $geo;
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$res = wp_remote_get( self::URL . rawurlencode( $geo ), array(
			'timeout' => 20,
			'headers' => array( 'Accept' => 'application/rss+xml, application/xml;q=0.9, */*;q=0.5' ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_trends', 'Gagal mengambil Google Trends: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		if ( 200 !== $code || false === strpos( $body, '<rss' ) ) {
			return new WP_Error( 'gwp_trends', 'Google Trends tidak bisa dibaca (HTTP ' . $code . ').' );
		}
		$out = self::parse( $body, $geo );
		if ( ! $out ) {
			return new WP_Error( 'gwp_trends', 'Feed Google Trends kosong.' );
		}
		set_transient( $key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	public static function parse( $xml, $geo = '' ) {
		$prev = libxml_use_internal_errors( true );
		$doc  = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( ! $doc || empty( $doc->channel->item ) ) {
			return array();
		}
		$ns  = $doc->getNamespaces( true );
		$ht  = $ns['ht'] ?? 'https://trends.google.com/trending/rss';
		$out = array();
		foreach ( $doc->channel->item as $it ) {
			$h       = $it->children( $ht );
			$traffic = trim( (string) $h->approx_traffic );
			$news    = array();
			foreach ( $h->news_item as $n ) {
				$nh = $n->children( $ht );
				$t  = trim( html_entity_decode( (string) $nh->news_item_title, ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $t ) {
					$news[] = array(
						'title'  => $t,
						'url'    => esc_url_raw( (string) $nh->news_item_url ),
						'source' => trim( (string) $nh->news_item_source ),
					);
				}
				if ( count( $news ) >= 3 ) {
					break;
				}
			}
			$title = trim( html_entity_decode( (string) $it->title, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $title ) {
				continue;
			}
			$out[] = array(
				'title'       => $title,
				'traffic'     => $traffic,
				'traffic_min' => (int) preg_replace( '/\D/', '', $traffic ),
				'started'     => trim( (string) $it->pubDate ),
				'news'        => $news,
				'geo'         => $geo,
			);
		}
		return $out;
	}

	/** Ringkasan teks untuk prompt AI. */
	public static function brief( $items ) {
		$lines = array();
		foreach ( $items as $i => $t ) {
			$n = array();
			foreach ( $t['news'] as $x ) {
				$n[] = $x['title'] . ( $x['source'] ? ' (' . $x['source'] . ')' : '' );
			}
			$lines[] = ( $i + 1 ) . '. [' . $t['geo'] . '] ' . $t['title'] . ' — ' . ( $t['traffic'] ? $t['traffic'] . ' pencarian' : 'trafik ?' ) . ( $n ? ' | berita: ' . implode( ' / ', $n ) : '' );
		}
		return implode( "\n", $lines );
	}
}
