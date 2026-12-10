<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sumber RSS: pantau feed (PR TIMES, Anime News Network, situs resmi, dll.),
 * saring dengan kata kunci / kategori, lalu masukkan item yang cocok ke Kotak Masuk.
 * Saat diproses di editor, halaman aslinya diambil utuh lewat GWP_Url.
 */
class GWP_Rss {

	const STATUS = 'gwp_rss_status';
	const MAX_NEW_PER_FEED = 20;

	public static function init() {
		add_action( 'gwp_rss_check', array( __CLASS__, 'check_all' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'wp_ajax_gwp_rss_check', array( __CLASS__, 'ajax_check' ) );
		add_action( 'gwp_rss_translate', array( __CLASS__, 'translate_titles' ) );
		add_action( 'wp_ajax_gwp_rss_translate_now', array( __CLASS__, 'ajax_translate_now' ) );
		// Saringan feed diubah → bersihkan Kotak Masuk dari item yang tidak cocok lagi.
		add_action( 'update_option_' . GWP_Settings::OPTION, function ( $old, $new ) {
			$a = wp_json_encode( $old['rss_feeds'] ?? array() );
			$b = wp_json_encode( $new['rss_feeds'] ?? array() );
			if ( $a !== $b ) {
				GWP_Rss::refilter();
			}
		}, 10, 2 );
	}

	/** Daftar feed dari pengaturan. */
	public static function feeds( $enabled_only = false ) {
		$f = GWP_Settings::get( 'rss_feeds' );
		$f = is_array( $f ) ? $f : array();
		return $enabled_only ? array_values( array_filter( $f, function ( $x ) {
			return ! empty( $x['enabled'] ) && ! empty( $x['url'] );
		} ) ) : $f;
	}

	public static function schedule() {
		$has = wp_next_scheduled( 'gwp_rss_check' );
		$on  = (bool) self::feeds( true );
		if ( $on && ! $has ) {
			wp_schedule_event( time() + 120, 'hourly', 'gwp_rss_check' );
		} elseif ( ! $on && $has ) {
			wp_clear_scheduled_hook( 'gwp_rss_check' );
		}
	}

	/** Dipanggil dari GWP_Settings::sanitize(). */
	public static function sanitize_feeds( $rows ) {
		$out = array();
		foreach ( array_slice( (array) $rows, 0, 60 ) as $r ) {
			$url = esc_url_raw( trim( (string) ( $r['url'] ?? '' ) ) );
			if ( ! $url ) {
				continue;
			}
			$name  = sanitize_text_field( $r['name'] ?? '' );
			$out[] = array(
				'id'      => preg_match( '/^[a-z0-9]{6,12}$/', (string) ( $r['id'] ?? '' ) ) ? $r['id'] : substr( md5( $url . wp_rand() ), 0, 8 ),
				'name'    => $name ? $name : (string) wp_parse_url( $url, PHP_URL_HOST ),
				'url'     => $url,
				'label'   => sanitize_text_field( $r['label'] ?? '' ),
				'include' => self::clean_terms( $r['include'] ?? '' ),
				'exclude' => self::clean_terms( $r['exclude'] ?? '' ),
				'cats'    => self::clean_terms( $r['cats'] ?? '' ),
				'enabled' => empty( $r['enabled'] ) ? 0 : 1,
			);
		}
		return $out;
	}

	/** Paket feed siap pakai untuk impor massal (Pengaturan → RSS → Impor / ekspor massal). */
	/** Tanggal feed berbahasa Indonesia ("05 Des 2026 00:47:38 +0000", mis. Mongabay) yang tidak terbaca SimplePie. */
	private static function id_date( $it ) {
		$raw = $it->get_item_tags( '', 'pubDate' );
		$raw = $raw ? (string) ( $raw[0]['data'] ?? '' ) : '';
		if ( '' === $raw ) {
			return 0;
		}
		$map = array( 'Mei' => 'May', 'Agu' => 'Aug', 'Agt' => 'Aug', 'Okt' => 'Oct', 'Des' => 'Dec', 'Sen' => 'Mon', 'Sel' => 'Tue', 'Rab' => 'Wed', 'Kam' => 'Thu', 'Jum' => 'Fri', 'Sab' => 'Sat', 'Min' => 'Sun' );
		$ts  = strtotime( preg_replace_callback( '/\b(' . implode( '|', array_keys( $map ) ) . ')\b/', function ( $m ) use ( $map ) {
			return $map[ $m[1] ];
		}, $raw ) );
		return $ts ? (int) $ts : 0;
	}

	public static function packs() {
		$kr_inc = '아이돌, 걸그룹, 보이그룹, 케이팝, K팝, K-POP, 컴백, 데뷔, 앨범, 음원, 콘서트, 월드투어, 팬미팅, 드라마, OST, 넷플릭스, 한류';
		$kr_exc = '채용, 모집, 입찰';
		$jp_exc = '求人, 採用';
		// Ketat untuk feed umum (PR Newswire, Yonhap): hanya yang jelas K-pop/Korea, tanpa kata umum seperti "album".
		$en_inc = 'K-pop, KPOP, Korean idol, girl group, boy group, fan meeting, fanmeeting, Weverse, HYBE, SM Entertainment, JYP, YG Entertainment, Starship, Kakao Entertainment, CJ ENM, BTS, BLACKPINK, Stray Kids, SEVENTEEN, TWICE, NewJeans, aespa, IVE, ENHYPEN, TXT, ATEEZ, LE SSERAFIM, K-drama, Hallyu, KCON, MAMA Awards';
		// Nama wilayah Tanah Papua: saringan untuk feed yang tidak khusus Papua.
		$papua = 'Papua, Jayapura, Sentani, Keerom, Sarmi, Mamberamo, Biak, Supiori, Yapen, Serui, Waropen, Merauke, Mappi, Asmat, Boven Digoel, Wamena, Jayawijaya, Lanny Jaya, Tolikara, Yahukimo, Pegunungan Bintang, Nduga, Yalimo, Timika, Mimika, Nabire, Paniai, Dogiyai, Deiyai, Intan Jaya, Puncak Jaya, Freeport, Sorong, Raja Ampat, Manokwari, Fakfak, Kaimana, Teluk Bintuni, Teluk Wondama, Tambrauw, Maybrat, Pegunungan Arfak, Otsus, MRP, OPM, KKB, Cenderawasih, Persipura';
		$jp_kpop = 'K-POP, KPOP, 韓流, アイドル, ボーイズグループ, ガールズグループ, ファンミーティング, ライブ, ツアー, デビュー, アルバム, 韓国ドラマ, 韓ドラ, HYBE, SM, JYP, Weverse';
		return array(
			'kpop'   => array(
				'title' => 'K-pop & budaya pop Korea',
				'feeds' => array(
					array( 'name' => 'Newswire Korea – Selebriti', 'label' => 'Newswire', 'url' => 'https://api.newswire.co.kr/rss/industry/1207', 'include' => $kr_inc, 'exclude' => $kr_exc ),
					array( 'name' => 'Newswire Korea – Musik', 'label' => 'Newswire', 'url' => 'https://api.newswire.co.kr/rss/industry/1205', 'include' => $kr_inc, 'exclude' => $kr_exc ),
					array( 'name' => 'Newswire Korea – Siaran/TV', 'label' => 'Newswire', 'url' => 'https://api.newswire.co.kr/rss/industry/1213', 'include' => $kr_inc, 'exclude' => $kr_exc ),
					array( 'name' => 'Newswire Korea – Film', 'label' => 'Newswire', 'url' => 'https://api.newswire.co.kr/rss/industry/1206', 'include' => $kr_inc . ', 영화, 개봉', 'exclude' => $kr_exc ),
					array( 'name' => 'Newswire Korea – English', 'label' => 'Newswire EN', 'url' => 'https://api.newswire.co.kr/rss/english', 'include' => 'K-pop, K-drama, idol, concert, album, Hallyu, webtoon', 'exclude' => '' ),
					array( 'name' => 'Kementerian Kebudayaan Korea (MCST)', 'label' => 'MCST', 'url' => 'http://www.mcst.go.kr/common/rss/press.jsp', 'include' => $kr_inc . ', 대중문화, 콘텐츠', 'exclude' => $kr_exc ),
					array( 'name' => 'PR TIMES – K-POP', 'label' => 'PR TIMES', 'url' => 'https://prtimes.jp/topics/keywords/K-POP', 'include' => '', 'exclude' => $jp_exc ),
					array( 'name' => 'Soompi (berita, sumber ide)', 'label' => 'Soompi · ide', 'url' => 'https://www.soompi.com/feed', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Koreaboo (berita, sumber ide)', 'label' => 'Koreaboo · ide', 'url' => 'https://www.koreaboo.com/feed/', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Korea.net – Culture', 'label' => 'Korea.net', 'url' => 'https://www.korea.net/koreanet/rss/news/7', 'include' => 'K-pop, Hallyu, drama, concert, idol, film, webtoon, BTS', 'exclude' => '' ),
					// Rilis resmi tambahan (v1.31.1).
					array( 'name' => 'PR Newswire APAC – Music (halaman daftar)', 'label' => 'PR Newswire', 'url' => 'https://www.prnewswire.com/apac/news-releases/entertainment-media-latest-news/music-list/', 'include' => $en_inc, 'exclude' => '' ),
					array( 'name' => 'PR TIMES – 韓流 (Hallyu)', 'label' => 'PR TIMES', 'url' => 'https://prtimes.jp/topics/keywords/%E9%9F%93%E6%B5%81', 'include' => '', 'exclude' => $jp_exc ),
					array( 'name' => 'PR TIMES – 韓国 (Korea)', 'label' => 'PR TIMES', 'url' => 'https://prtimes.jp/topics/keywords/%E9%9F%93%E5%9B%BD', 'include' => $jp_kpop, 'exclude' => $jp_exc . ', 化粧品, コスメ, 美容液' ),
					array( 'name' => 'Korea.net – Food/Travel', 'label' => 'Korea.net', 'url' => 'https://www.korea.net/koreanet/rss/news/8', 'include' => 'Hallyu, K-food, drama, film, festival, K-pop, idol, filming location', 'exclude' => '' ),
					// Media berita: sumber ide & fakta (sebut sumber, jangan parafrase utuh).
					array( 'name' => 'Yonhap English (berita, sumber ide)', 'label' => 'Yonhap · ide', 'url' => 'https://en.yna.co.kr/RSS/news.xml', 'include' => $en_inc, 'exclude' => '' ),
					array( 'name' => 'K-VIBE (berita, sumber ide)', 'label' => 'K-VIBE · ide', 'url' => 'https://m.korean-vibe.com/news/rss.php', 'include' => $en_inc, 'exclude' => '' ),
					array( 'name' => 'Korea Times – K-pop (halaman daftar, sumber ide)', 'label' => 'Korea Times · ide', 'url' => 'https://www.koreatimes.co.kr/entertainment/k-pop', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Seoulbeats (ulasan, sumber ide)', 'label' => 'Seoulbeats · ide', 'url' => 'https://seoulbeats.com/feed', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'K Crush America (sumber ide)', 'label' => 'K Crush · ide', 'url' => 'https://kcrush.com/feed', 'include' => $en_inc, 'exclude' => '' ),
				),
			),
			'anime'  => array(
				'title' => 'Anime, manga & pop culture Jepang',
				'feeds' => array(
					array( 'name' => 'PR TIMES Entertainment', 'label' => 'PR TIMES', 'url' => 'https://prtimes.jp/entertainment/', 'include' => 'アニメ, 漫画, マンガ, コミック, 劇場版, 声優, 原作, ライトノベル', 'exclude' => $jp_exc ),
					array( 'name' => 'ANN Press Release', 'label' => 'ANN PR', 'url' => 'https://www.animenewsnetwork.com/press-release/rss.xml?ann-edition=us', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Anime News Network', 'label' => 'ANN', 'url' => 'https://www.animenewsnetwork.com/all/rss.xml?ann-edition=us', 'include' => 'anime, manga, film', 'exclude' => '' ),
				),
			),
			'papua'  => array(
				'title' => 'Berita Papua & sekitarnya + berita umum nasional',
				'feeds' => array(
					// Berita Papua (diperiksa Des 2026: feed aktif).
					array( 'name' => 'ANTARA Papua – Terkini', 'label' => 'ANTARA Papua', 'url' => 'https://papua.antaranews.com/rss/terkini.xml', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'ANTARA Papua Tengah – Terkini', 'label' => 'ANTARA Papua Tengah', 'url' => 'https://papuatengah.antaranews.com/rss/terkini.xml', 'include' => $papua, 'exclude' => '' ),
					array( 'name' => 'ANTARA Maluku – Terkini (Papua & Maluku)', 'label' => 'ANTARA Maluku', 'url' => 'https://ambon.antaranews.com/rss/terkini.xml', 'include' => $papua . ', Maluku, Ambon, Tual, Saumlaki, Seram, Buru, Ternate, Tidore, Halmahera, Sofifi', 'exclude' => '' ),
					array( 'name' => 'Mongabay Indonesia – lingkungan & adat Papua', 'label' => 'Mongabay', 'url' => 'https://www.mongabay.co.id/feed/', 'include' => $papua, 'exclude' => '' ),
					array( 'name' => 'Asia Pacific Report – West Papua (Inggris, sumber ide)', 'label' => 'APR · ide', 'url' => 'https://asiapacificreport.nz/category/pacific-report/west-papua/feed/', 'include' => '', 'exclude' => '' ),
					// Media lokal Papua (WordPress /feed; belum bisa diverifikasi dari luar, lihat status feed setelah dicek).
					array( 'name' => 'Jubi', 'label' => 'Jubi', 'url' => 'https://jubi.id/feed/', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Suara Papua', 'label' => 'Suara Papua', 'url' => 'https://suarapapua.com/feed/', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Seputar Papua', 'label' => 'Seputar Papua', 'url' => 'https://seputarpapua.com/feed/', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'Cenderawasih Pos', 'label' => 'Cepos', 'url' => 'https://cenderawasihpos.jawapos.com/feed', 'include' => '', 'exclude' => '' ),
					// Berita umum nasional (tanpa saringan, untuk porsi berita umum seperti portal nasional).
					array( 'name' => 'ANTARA – Berita Terkini (nasional)', 'label' => 'ANTARA', 'url' => 'https://www.antaranews.com/rss/terkini.xml', 'include' => '', 'exclude' => '' ),
					array( 'name' => 'detikNews – Berita (nasional)', 'label' => 'detik', 'url' => 'https://news.detik.com/berita/rss', 'include' => '', 'exclude' => '' ),
				),
			),
			'travel' => array(
				'title' => 'Travel & kuliner Jepang',
				'feeds' => array(
					array( 'name' => 'PR TIMES Gourmet', 'label' => 'PR TIMES', 'url' => 'https://prtimes.jp/gourmet/', 'include' => '期間限定, 季節限定, 新発売, 新メニュー, コラボ, オープン', 'exclude' => $jp_exc ),
					array( 'name' => 'PR TIMES Lifestyle', 'label' => 'PR TIMES', 'url' => 'https://prtimes.jp/lifestyle/', 'include' => 'ホテル, 旅館, 観光, 旅行, 開業, 桜, 紅葉, イルミネーション, 花火, 祭り, インバウンド', 'exclude' => $jp_exc ),
				),
			),
		);
	}

	private static function clean_terms( $s ) {
		$parts = preg_split( '/[,\n、，]+/u', (string) $s );
		$parts = array_filter( array_map( function ( $t ) {
			return trim( sanitize_text_field( $t ) );
		}, $parts ), 'strlen' );
		return implode( ', ', array_unique( $parts ) );
	}

	private static function terms( $s ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[,\n、，]+/u', (string) $s ) ), 'strlen' ) );
	}

	private static function has_any( $hay, $terms ) {
		$hit = array();
		foreach ( $terms as $t ) {
			if ( '' !== $t && false !== mb_stripos( $hay, $t ) ) {
				$hit[] = $t;
			}
		}
		return $hit;
	}

	/* ---------------- Pengecekan ---------------- */

	public static function check_all() {
		foreach ( self::feeds( true ) as $f ) {
			self::check_feed( $f );
		}
	}

	/**
	 * @return array Status: time, items, matched, added, error.
	 */
	public static function check_feed( $feed ) {
		require_once ABSPATH . WPINC . '/feed.php';
		$life = function () {
			return 10 * MINUTE_IN_SECONDS;
		};
		add_filter( 'wp_feed_cache_transient_lifetime', $life );
		$st  = array( 'time' => time(), 'items' => 0, 'matched' => 0, 'added' => 0, 'error' => '', 'title' => '', 'used' => '' );
		$sp  = null;
		$err = null;
		// SimplePie: RSS 1.0/2.0/Atom, juga auto-discovery dari URL halaman biasa.
		// Bila halaman tidak mencantumkan feed, coba alamat feed yang dikenal / umum.
		foreach ( self::candidates( $feed['url'] ) as $try ) {
			$res = fetch_feed( $try );
			if ( ! is_wp_error( $res ) && $res->get_item_quantity() >= 0 && ( $res->get_title() || $res->get_item_quantity() ) ) {
				$sp         = $res;
				$st['used'] = $try !== $feed['url'] ? $try : '';
				break;
			}
			if ( null === $err ) {
				$err = is_wp_error( $res ) ? $res : new WP_Error( 'gwp_rss', 'Feed kosong.' );
			}
		}
		remove_filter( 'wp_feed_cache_transient_lifetime', $life );

		$norm = null;
		if ( ! $sp ) {
			// Tanpa RSS: coba baca daftar rilis langsung dari halaman (mis. kategori PR TIMES).
			$list = self::scrape_list( $feed['url'] );
			if ( ! is_wp_error( $list ) && count( $list['items'] ) >= 3 ) {
				$norm        = $list['items'];
				$st['title'] = $list['title'];
				$st['used']  = 'halaman daftar, tanpa RSS';
			}
		}
		if ( ! $sp && null === $norm ) {
			$msg = $err ? $err->get_error_message() : '';
			if ( preg_match( '/\b403\b/', $msg ) ) {
				$msg = 'Situs menolak akses dari server (HTTP 403, kemungkinan proteksi anti-bot Cloudflare).';
			} elseif ( preg_match( '/could not be resolved|cURL error (6|7|28)|timed out/i', $msg ) ) {
				$msg = 'Situs tidak bisa dihubungi dari server (' . $msg . ').';
			} else {
				$msg = 'Tidak ditemukan feed RSS maupun daftar artikel di alamat ini (sudah dicoba juga /feed, /rss, /rss.xml, /atom.xml). Cari ikon RSS atau link "feed" di situsnya lalu tempel alamat itu.';
			}
			$st['error'] = 'Feed tidak bisa dibaca: ' . $msg;
			self::save_status( $feed['id'], $st );
			return $st;
		}
		if ( $sp ) {
			$st['title'] = sanitize_text_field( (string) $sp->get_title() );
			$norm        = array();
			foreach ( $sp->get_items( 0, 80 ) as $it ) {
				$cats = array();
				foreach ( (array) $it->get_categories() as $c ) {
					$l = $c ? ( $c->get_label() ? $c->get_label() : $c->get_term() ) : '';
					if ( $l ) {
						$cats[] = trim( html_entity_decode( $l, ENT_QUOTES, 'UTF-8' ) );
					}
				}
				$imgs = array();
				foreach ( (array) $it->get_enclosures() as $en ) {
					if ( $en && $en->get_link() && ( false !== strpos( (string) $en->get_type(), 'image' ) || preg_match( '/\.(jpe?g|png|webp)(\?|$)/i', (string) $en->get_link() ) ) ) {
						$imgs[] = esc_url_raw( $en->get_link() );
					}
					if ( $en && $en->get_thumbnail() ) {
						$imgs[] = esc_url_raw( $en->get_thumbnail() );
					}
				}
				$norm[] = array(
					'id'    => (string) $it->get_id(),
					'link'  => (string) $it->get_permalink(),
					'title' => (string) $it->get_title(),
					'ts'    => (int) $it->get_date( 'U' ) ? (int) $it->get_date( 'U' ) : self::id_date( $it ),
					'html'  => (string) ( $it->get_content() ? $it->get_content() : $it->get_description() ),
					'cats'  => $cats,
					'imgs'  => $imgs,
				);
			}
		}
		$items       = $norm;
		$st['items'] = count( $items );
		$include     = self::terms( $feed['include'] );
		$exclude     = self::terms( $feed['exclude'] );
		$cats_want   = self::terms( $feed['cats'] );
		$limit       = time() - GWP_Inbox::days() * DAY_IN_SECONDS;
		$label       = $feed['label'] ? $feed['label'] : $feed['name'];

		foreach ( $items as $it ) {
			$link  = esc_url_raw( $it['link'] );
			$title = trim( html_entity_decode( wp_strip_all_tags( $it['title'] ), ENT_QUOTES, 'UTF-8' ) );
			if ( ! $link || '' === $title ) {
				continue;
			}
			$ts = (int) $it['ts'];
			if ( $ts && $ts < $limit ) {
				continue;
			}
			$html = $it['html'];
			$desc = self::plain( $html );
			$cats = $it['cats'];
			$hay = $title . "\n" . $desc . "\n" . implode( ' ', $cats );

			// Saringan: kategori, kata kunci wajib (salah satu), kata kunci pengecualian.
			if ( $cats_want && ! self::has_any( implode( ' | ', $cats ), $cats_want ) ) {
				continue;
			}
			$hit = $include ? self::has_any( $hay, $include ) : array();
			if ( $include && ! $hit ) {
				continue;
			}
			if ( $exclude && self::has_any( $hay, $exclude ) ) {
				continue;
			}
			$st['matched']++;

			$msgid = 'rss:' . md5( '' !== $it['id'] ? $it['id'] : $link );
			if ( self::exists( $msgid, $link ) ) {
				continue;
			}
			if ( $st['added'] >= self::MAX_NEW_PER_FEED ) {
				continue;
			}
			// Gambar: enclosure/media + <img> di deskripsi.
			$imgs = $it['imgs'];
			if ( preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m ) ) {
				foreach ( $m[1] as $u ) {
					$imgs[] = esc_url_raw( WP_Http::make_absolute_url( html_entity_decode( $u ), $link ) );
				}
			}
			$imgs = array_slice( array_values( array_unique( array_filter( $imgs ) ) ), 0, 8 );

			$ts  = $ts ? min( $ts, time() ) : time();
			$gmt = gmdate( 'Y-m-d H:i:s', $ts );
			$id  = wp_insert_post( array(
				'post_type'     => GWP_Inbox::CPT,
				'post_status'   => 'private',
				'post_title'    => mb_substr( $title, 0, 250 ),
				'post_content'  => mb_substr( $desc, 0, 20000 ),
				'post_date_gmt' => $gmt,
				'post_date'     => get_date_from_gmt( $gmt ),
			), true );
			if ( is_wp_error( $id ) ) {
				continue;
			}
			update_post_meta( $id, '_gwp_msgid', $msgid );
			update_post_meta( $id, '_gwp_kind', 'rss' );
			update_post_meta( $id, '_gwp_url', $link );
			update_post_meta( $id, '_gwp_feed', $feed['id'] );
			update_post_meta( $id, '_gwp_from', $feed['name'] );
			update_post_meta( $id, '_gwp_reply_to', '' );
			update_post_meta( $id, '_gwp_labels', array( $label ) );
			update_post_meta( $id, '_gwp_matched', $hit );
			update_post_meta( $id, '_gwp_cats', array_slice( $cats, 0, 20 ) );
			update_post_meta( $id, '_gwp_date', gmdate( 'r', $ts ) );
			update_post_meta( $id, '_gwp_files', array() );
			update_post_meta( $id, '_gwp_links', array() );
			update_post_meta( $id, '_gwp_videos', GWP_Inbox::youtube_ids( $html ) );
			update_post_meta( $id, '_gwp_video_scan', 1 );
			update_post_meta( $id, '_gwp_img_urls', $imgs );
			update_post_meta( $id, '_gwp_skipped', array() );
			update_post_meta( $id, '_gwp_state', 'new' );
			$st['added']++;
		}
		self::save_status( $feed['id'], $st );
		if ( 'auto' === self::tr_mode() ) {
			self::translate_titles(); // mode lain: diterjemahkan saat Kotak Masuk dibuka / saat diklik.
		}
		if ( $st['added'] && class_exists( 'GWP_Inbox' ) ) {
			GWP_Inbox::enforce_cap(); // Kotak Masuk: hanya 100 rilis RSS terbaru.
		}
		return $st;
	}

	/**
	 * Mode "halaman daftar": ambil daftar artikel/rilis dari halaman HTML tanpa RSS.
	 * PR TIMES dikenali khusus (pola /main/html/rd/p/…); situs lain memakai pola link artikel yang paling dominan.
	 *
	 * @return array|WP_Error [title, items[]]
	 */
	public static function scrape_list( $url ) {
		$res = wp_safe_remote_get( $url, array(
			'timeout'             => 25,
			'redirection'         => 5,
			'limit_response_size' => 4 * 1048576,
			'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130 Safari/537.36',
			'headers'             => array( 'Accept-Language' => 'ja,en;q=0.8,id;q=0.6' ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$html = (string) wp_remote_retrieve_body( $res );
		if ( 200 !== $code || false === stripos( substr( $html, 0, 3000 ), '<html' ) ) {
			return new WP_Error( 'gwp_rss', 'Halaman tidak bisa dibaca (HTTP ' . $code . ').' );
		}
		$prev = libxml_use_internal_errors( true );
		$dom  = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp    = new DOMXPath( $dom );
		$t     = $xp->query( '//title' );
		$title = $t && $t->length ? trim( $t->item( 0 )->textContent ) : '';
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$is_prt = (bool) preg_match( '/(^|\.)prtimes\.jp$/', $host );

		$cands = array();
		foreach ( $xp->query( '//a[@href]' ) as $a ) {
			if ( $xp->query( 'ancestor::nav|ancestor::footer|ancestor::header|ancestor::aside', $a )->length ) {
				continue;
			}
			$href = trim( $a->getAttribute( 'href' ) );
			if ( '' === $href || preg_match( '#^(javascript|mailto|tel|\#)#i', $href ) ) {
				continue;
			}
			$abs = WP_Http::make_absolute_url( $href, $url );
			$abs = preg_replace( '/#.*$/', '', $abs );
			if ( strtolower( (string) wp_parse_url( $abs, PHP_URL_HOST ) ) !== $host ) {
				continue;
			}
			$path = (string) wp_parse_url( $abs, PHP_URL_PATH );
			if ( $is_prt && ! preg_match( '#^/main/html/rd/p/\d+\.\d+\.html$#', $path ) ) {
				continue;
			}
			// Judul: heading di dalam link, atau teks link.
			$h   = $xp->query( './/h1|.//h2|.//h3|.//h4|.//*[contains(@class,"title")]', $a );
			$txt = $h && $h->length ? $h->item( 0 )->textContent : $a->textContent;
			$txt = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( $txt, ENT_QUOTES, 'UTF-8' ) ) );
			$min = preg_match( '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}]/u', $txt ) ? 8 : 20;
			if ( mb_strlen( $txt ) < $min || mb_strlen( $txt ) > 300 ) {
				continue;
			}
			// Tanggal & gambar dari kartu (induk terdekat).
			$ts   = 0;
			$img  = '';
			$card = $a;
			for ( $i = 0; $i < 4 && $card; $i++ ) {
				$tm = $xp->query( './/time', $card );
				if ( ! $ts && $tm && $tm->length ) {
					$dt = $tm->item( 0 )->getAttribute( 'datetime' );
					$ts = $dt ? (int) strtotime( $dt ) : self::jp_date( $tm->item( 0 )->textContent );
				}
				$im = $xp->query( './/img', $card );
				if ( ! $img && $im && $im->length ) {
					$src = $im->item( 0 )->getAttribute( 'src' );
					if ( $src && 0 !== strpos( $src, 'data:' ) ) {
						$img = WP_Http::make_absolute_url( $src, $url );
					}
				}
				if ( $ts && $img ) {
					break;
				}
				$card = $card->parentNode instanceof DOMElement ? $card->parentNode : null;
			}
			if ( ! $ts && $card ) {
				$ts = self::jp_date( $card->textContent );
			}
			$key = $abs;
			if ( ! isset( $cands[ $key ] ) || mb_strlen( $txt ) > mb_strlen( $cands[ $key ]['title'] ) ) {
				$cands[ $key ] = array(
					'id'    => $abs,
					'link'  => $abs,
					'title' => $txt,
					'ts'    => $ts,
					'html'  => '',
					'cats'  => array(),
					'imgs'  => $img ? array( esc_url_raw( $img ) ) : array(),
					'pref'  => implode( '/', array_slice( explode( '/', trim( $path, '/' ) ), 0, 2 ) ),
				);
			}
		}
		if ( ! $is_prt && $cands ) {
			// Situs umum: pakai pola link artikel yang paling banyak muncul.
			$count = array();
			foreach ( $cands as $c ) {
				$count[ $c['pref'] ] = ( $count[ $c['pref'] ] ?? 0 ) + 1;
			}
			arsort( $count );
			$top   = (string) key( $count );
			$cands = array_filter( $cands, function ( $c ) use ( $top ) {
				return $c['pref'] === $top;
			} );
		}
		return array( 'title' => sanitize_text_field( $title ), 'items' => array_slice( array_values( $cands ), 0, 80 ) );
	}

	/** "2026年10月27日 12時10分" / "2026/10/27 12:10" → timestamp (zona situs). */
	private static function jp_date( $text ) {
		if ( preg_match( '/(20\d{2})[年\/.-](\d{1,2})[月\/.-](\d{1,2})日?\s*(?:(\d{1,2})[時:](\d{1,2}))?/u', (string) $text, $m ) ) {
			$str = sprintf( '%04d-%02d-%02d %02d:%02d:00', $m[1], $m[2], $m[3], $m[4] ?? 0, $m[5] ?? 0 );
			try {
				// Format tanggal Jepang (年月日) = waktu Jepang (JST).
				$tz = false !== strpos( (string) $text, '年' ) ? new DateTimeZone( 'Asia/Tokyo' ) : wp_timezone();
				return ( new DateTimeImmutable( $str, $tz ) )->getTimestamp();
			} catch ( \Exception $e ) {
				return 0;
			}
		}
		return 0;
	}

	/** Ada judul yang belum diterjemahkan? Jadwalkan terjemahan di latar belakang (dipanggil saat Kotak Masuk ditampilkan). */
	/** Mode terjemahan judul: auto / open / manual. */
	public static function tr_mode() {
		$m = (string) GWP_Settings::get( 'rss_tr_mode' );
		return in_array( $m, array( 'auto', 'open', 'manual' ), true ) ? $m : 'open';
	}

	public static function maybe_translate_later() {
		if ( 'auto' !== self::tr_mode() ) {
			return false; // tidak menjadwalkan terjemahan di latar belakang.
		}
		if ( wp_next_scheduled( 'gwp_rss_translate' ) || get_transient( 'gwp_rss_tr_lock' ) ) {
			return false;
		}
		$pending = get_posts( array(
			'post_type'   => GWP_Inbox::CPT,
			'post_status' => 'private',
			'fields'      => 'ids',
			'numberposts' => 100,
			'meta_query'  => array( // phpcs:ignore
				array( 'key' => '_gwp_kind', 'value' => 'rss' ),
				array( 'key' => '_gwp_state', 'value' => 'new' ),
				array( 'key' => '_gwp_title_en', 'compare' => 'NOT EXISTS' ),
				array( 'relation' => 'OR', array( 'key' => '_gwp_tr_tries', 'compare' => 'NOT EXISTS' ), array( 'key' => '_gwp_tr_tries', 'value' => 3, 'compare' => '<', 'type' => 'NUMERIC' ) ),
			),
		) );
		foreach ( $pending as $id ) {
			if ( self::is_cjk( get_post_field( 'post_title', $id, 'raw' ) ) ) {
				set_transient( 'gwp_rss_tr_lock', 1, 2 * MINUTE_IN_SECONDS );
				wp_schedule_single_event( time(), 'gwp_rss_translate' );
				spawn_cron();
				return true;
			}
		}
		return false;
	}

	/**
	 * Setelah pengaturan feed disimpan: buang item Kotak Masuk (belum diproses) yang tidak lagi cocok
	 * dengan saringan feed-nya, atau yang feed-nya sudah dihapus.
	 */
	public static function refilter() {
		$feeds = array();
		foreach ( self::feeds() as $f ) {
			$feeds[ $f['id'] ] = $f;
		}
		$ids = get_posts( array(
			'post_type'   => GWP_Inbox::CPT,
			'post_status' => 'private',
			'fields'      => 'ids',
			'numberposts' => 1000,
			'meta_query'  => array( // phpcs:ignore
				array( 'key' => '_gwp_kind', 'value' => 'rss' ),
				array( 'key' => '_gwp_state', 'value' => 'new' ),
			),
		) );
		$removed = 0;
		foreach ( $ids as $id ) {
			$fid = (string) get_post_meta( $id, '_gwp_feed', true );
			$f   = $feeds[ $fid ] ?? null;
			$ok  = false;
			if ( $f && ! empty( $f['enabled'] ) ) {
				$cats = implode( ' | ', self::meta_arr( $id, '_gwp_cats' ) );
				$hay  = get_post_field( 'post_title', $id, 'raw' ) . "\n" . get_post_field( 'post_content', $id, 'raw' ) . "\n" . $cats . "\n" . get_post_meta( $id, '_gwp_title_en', true );
				$inc  = self::terms( $f['include'] );
				$exc  = self::terms( $f['exclude'] );
				$cw   = self::terms( $f['cats'] );
				$hit  = $inc ? self::has_any( $hay, $inc ) : array();
				$ok   = ( ! $cw || self::has_any( $cats, $cw ) ) && ( ! $inc || $hit ) && ! ( $exc && self::has_any( $hay, $exc ) );
				if ( $ok ) {
					update_post_meta( $id, '_gwp_matched', $hit );
				}
			}
			if ( ! $ok ) {
				wp_delete_post( $id, true );
				$removed++;
			}
		}
		if ( $removed ) {
			update_option( 'gwp_rss_refilter', array( 'time' => time(), 'removed' => $removed ), false );
		}
		return $removed;
	}

	private static function meta_arr( $id, $key ) {
		$v = get_post_meta( $id, $key, true );
		return is_array( $v ) ? $v : array();
	}

	/** Teks didominasi huruf Jepang/Korea/Mandarin? */
	public static function is_cjk( $t ) {
		$cjk = preg_match_all( '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ac00}-\x{d7af}]/u', (string) $t );
		return $cjk >= 4;
	}

	/**
	 * Terjemahkan judul item RSS berbahasa Jepang/Korea/Mandarin ke bahasa Inggris (sekali per item, per batch).
	 * Disimpan di _gwp_title_en; judul asli tetap dipakai untuk deteksi duplikat.
	 */
	/**
	 * Item RSS baru berjudul Jepang/Korea/Mandarin yang belum diterjemahkan.
	 * @param bool $failed true = hanya yang sudah 3× gagal (untuk tombol "Ulangi").
	 * @return array id => judul
	 */
	public static function untranslated( $failed = false, $max = 400 ) {
		$ids = get_posts( array(
			'post_type'   => GWP_Inbox::CPT,
			'post_status' => 'private',
			'fields'      => 'ids',
			'numberposts' => $max,
			'meta_query'  => array( // phpcs:ignore
				array( 'key' => '_gwp_kind', 'value' => 'rss' ),
				array( 'key' => '_gwp_state', 'value' => 'new' ),
				array( 'key' => '_gwp_title_en', 'compare' => 'NOT EXISTS' ),
			),
		) );
		$out = array();
		foreach ( $ids as $id ) {
			$t = (string) get_post_field( 'post_title', $id, 'raw' );
			if ( ( (int) get_post_meta( $id, '_gwp_tr_tries', true ) >= 3 ) !== $failed ) {
				continue;
			}
			if ( self::is_cjk( $t ) ) {
				$out[ $id ] = html_entity_decode( $t, ENT_QUOTES, 'UTF-8' );
			}
		}
		return $out;
	}

	/**
	 * Terjemahkan langsung dari Kotak Masuk (tidak bergantung WP-Cron): satu batch per permintaan,
	 * browser mengulang sampai habis. reset=1 mengulang judul yang sebelumnya gagal 3×.
	 */
	public static function ajax_translate_now() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'Tidak diizinkan.' ), 403 );
		}
		if ( ! class_exists( 'GWP_AI' ) || ! GWP_AI::has_key() ) {
			wp_send_json_error( array( 'message' => 'API key AI belum diisi, judul tidak bisa diterjemahkan.' ) );
		}
		if ( ! empty( $_POST['reset'] ) ) { // phpcs:ignore
			foreach ( array_keys( self::untranslated( true ) ) as $id ) {
				delete_post_meta( $id, '_gwp_tr_tries' );
			}
		}
		$one  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore — "Terjemahkan" satu judul
		if ( $one ) {
			delete_post_meta( $one, '_gwp_tr_tries' );
		}
		$slot = isset( $_POST['slot'] ) ? max( 0, min( 4, (int) $_POST['slot'] ) ) : 0; // phpcs:ignore — batch ke-n (permintaan paralel dari Kotak Masuk)
		$done = $one ? self::translate_titles( 1, array( $one ) ) : self::translate_titles( 1, array(), $slot );
		$st   = get_option( 'gwp_rss_tr_status', array() );
		wp_send_json_success( array(
			'done'      => $done,
			'remaining' => count( self::untranslated() ),
			'failed'    => count( self::untranslated( true ) ),
			'error'     => (string) ( $st['error'] ?? '' ),
		) );
	}

	public static function translate_titles( $max_batches = 0, $only_ids = array(), $slot = 0 ) {
		if ( ! class_exists( 'GWP_AI' ) || ! GWP_AI::has_key() ) {
			return 0;
		}
		$todo = self::untranslated();
		if ( $only_ids ) {
			$todo = array_intersect_key( $todo + self::untranslated( true ), array_flip( array_map( 'intval', (array) $only_ids ) ) ); // tombol per judul
		}
		if ( $max_batches ) {
			$todo = array_slice( $todo, 20 * $max_batches * (int) $slot, 20 * $max_batches, true );
		}
		if ( ! $todo ) {
			delete_transient( 'gwp_rss_tr_lock' );
			return 0;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore
		}
		$done = 0;
		$err  = '';
		foreach ( array_chunk( $todo, 20, true ) as $batch ) {
			$lines = array();
			$i     = 1;
			foreach ( $batch as $t ) {
				$lines[] = $i++ . '. ' . $t;
			}
			$system = 'You translate Japanese/Korean/Chinese press release headlines into concise, natural English for an editor\'s inbox. '
				. 'Use the official English title of works (anime, manga, dramas, films, songs, albums, games), groups, brands, places and companies when one exists; otherwise romanize (Hepburn for Japanese, Revised Romanization or the common fan spelling for Korean, pinyin for Chinese). '
				. 'Keep numbers, dates and brand names. Do not add information. Return one item per input line with the same number n.';
			$schema = array(
				'type'       => 'OBJECT',
				'properties' => array(
					'titles' => array(
						'type'  => 'ARRAY',
						'items' => array(
							'type'       => 'OBJECT',
							'properties' => array(
								'n'  => array( 'type' => 'INTEGER' ),
								'en' => array( 'type' => 'STRING' ),
							),
							'required'   => array( 'n', 'en' ),
						),
					),
				),
				'required'   => array( 'titles' ),
			);
			// Terjemahan judul = tugas ringan: pakai model hemat (bila aktif), otomatis diulang dengan model utama bila gagal.
			$res = GWP_AI::helper( 'generate_json', array( array( 'text' => implode( "\n", $lines ) ) ), $system, $schema, 0.2 );
			$map = array();
			if ( is_wp_error( $res ) ) {
				$err = $res->get_error_message();
			} else {
				foreach ( (array) ( $res['titles'] ?? array() ) as $k => $row ) {
					if ( is_array( $row ) ) {
						$map[ (int) ( $row['n'] ?? 0 ) ] = (string) ( $row['en'] ?? '' );
					} elseif ( is_string( $row ) ) {
						$map[ $k + 1 ] = $row; // cadangan bila model menjawab daftar teks biasa
					}
				}
				if ( ! $map ) {
					$err = 'Jawaban AI tidak berisi terjemahan.';
				} elseif ( count( $map ) === count( $batch ) && ! isset( $map[ count( $batch ) ] ) ) {
					// Model (terutama model hemat) kadang memberi nomor 0..N-1 atau lainnya: pakai urutan jawaban.
					$map = array_combine( range( 1, count( $batch ) ), array_values( $map ) );
				}
			}
			$n = 1;
			foreach ( $batch as $id => $t ) {
				$en = trim( sanitize_text_field( $map[ $n ] ?? '' ) );
				$n++;
				if ( '' !== $en && ! self::is_cjk( $en ) ) {
					update_post_meta( $id, '_gwp_title_en', mb_substr( $en, 0, 250 ) );
					$done++;
				} else {
					update_post_meta( $id, '_gwp_tr_tries', (int) get_post_meta( $id, '_gwp_tr_tries', true ) + 1 );
				}
			}
		}
		update_option( 'gwp_rss_tr_status', array( 'time' => time(), 'done' => $done, 'todo' => count( $todo ), 'error' => $err ), false );
		delete_transient( 'gwp_rss_tr_lock' );
		return $done;
	}

	/** Alamat yang dicoba berurutan: URL asli, feed resmi yang dikenal, lalu pola umum. */
	public static function candidates( $url ) {
		$list = array( $url );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		// Feed resmi di domain lain (halaman berita dibuat dengan JavaScript tanpa link RSS).
		if ( preg_match( '/(^|\.)crunchyroll\.com$/', $host ) && 0 === strpos( $path, '/news' ) ) {
			$lang = preg_match( '#^/(id|es|es-es|pt-br|fr|de|it|ru|ar)/#', $path, $m ) ? $m[1] : 'en-US';
			$map  = array( 'id' => 'id-ID', 'es' => 'es-419', 'es-es' => 'es-ES', 'pt-br' => 'pt-BR', 'fr' => 'fr-FR', 'de' => 'de-DE', 'it' => 'it-IT', 'ru' => 'ru-RU', 'ar' => 'ar-SA' );
			$loc  = $map[ $lang ] ?? 'en-US';
			$list[] = 'https://cr-news-api-service.prd.crunchyrollsvc.com/v1/' . $loc . '/rss';
			if ( 'en-US' !== $loc ) {
				$list[] = 'https://cr-news-api-service.prd.crunchyrollsvc.com/v1/en-US/rss';
			}
		}
		if ( ! preg_match( '#(rss|feed|atom|\.xml|\.rdf)#i', $url ) ) {
			$base = untrailingslashit( preg_replace( '/[?#].*$/', '', $url ) );
			foreach ( array( '/feed', '/rss', '/rss.xml', '/feed.xml', '/atom.xml', '/index.rdf' ) as $suf ) {
				$list[] = $base . $suf;
			}
		}
		return array_values( array_unique( $list ) );
	}

	/** Item yang sama sudah pernah masuk (termasuk yang sudah diproses/diabaikan)? */
	private static function exists( $msgid, $link ) {
		$q = get_posts( array(
			'post_type'   => GWP_Inbox::CPT,
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => 1,
			'meta_query'  => array( // phpcs:ignore
				'relation' => 'OR',
				array( 'key' => '_gwp_msgid', 'value' => $msgid ),
				array( 'key' => '_gwp_url', 'value' => $link ),
			),
		) );
		return (bool) $q;
	}

	private static function plain( $html ) {
		$t = preg_replace( '#<(br|/p|/div|/li|/h\d)[^>]*>#i', "\n", (string) $html );
		$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' );
		$t = preg_replace( "/[ \t\x{00A0}]+/u", ' ', $t );
		$t = preg_replace( "/\n\s*\n+/", "\n\n", $t );
		return trim( $t );
	}

	private static function save_status( $id, $st ) {
		$all        = get_option( self::STATUS, array() );
		$all        = is_array( $all ) ? $all : array();
		$all[ $id ] = $st;
		update_option( self::STATUS, $all, false );
	}

	public static function status( $id ) {
		$all = get_option( self::STATUS, array() );
		return is_array( $all ) && isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function status_text( $st ) {
		if ( ! $st ) {
			return 'Belum dicek.';
		}
		$when = wp_date( 'j M H:i', $st['time'] );
		if ( $st['error'] ) {
			return $when . ' — ' . $st['error'];
		}
		$used = ! empty( $st['used'] ) ? ( 0 === strpos( $st['used'], 'http' ) ? ' (feed: ' . $st['used'] . ')' : ' (' . $st['used'] . ')' ) : '';
		return sprintf( '%s — %d item di feed, %d cocok, %d baru masuk Kotak Masuk.%s', $when, $st['items'], $st['matched'], $st['added'], $used );
	}

	/** Cek satu feed (tombol di Pengaturan). Feed dari form yang belum disimpan juga bisa dites. */
	public static function ajax_check() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore
		}
		$raw  = isset( $_POST['feed'] ) ? json_decode( wp_unslash( $_POST['feed'] ), true ) : array(); // phpcs:ignore
		$rows = self::sanitize_feeds( array( (array) $raw ) );
		if ( ! $rows ) {
			wp_send_json_error( array( 'message' => 'URL feed kosong atau tidak valid.' ) );
		}
		$feed = $rows[0];
		// Pakai ID tersimpan bila ada, agar status tercatat di baris yang benar.
		foreach ( self::feeds() as $f ) {
			if ( $f['url'] === $feed['url'] ) {
				$feed['id'] = $f['id'];
			}
		}
		$st = self::check_feed( $feed );
		wp_send_json_success( array( 'text' => self::status_text( $st ), 'error' => (bool) $st['error'], 'added' => $st['added'], 'title' => $st['title'] ) );
	}
}
