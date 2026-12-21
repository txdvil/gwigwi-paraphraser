<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GWP_Settings {

	const OPTION = 'gwp_settings';

	public static function defaults() {
		return array(
			'provider'        => 'gemini',
			'api_key'         => '',
			'claude_api_key'  => '',
			'claude_base_url' => '',
			'router_model'    => '',
			'sync_role'       => '', // '' / source / follow — sinkron pengaturan API antar situs.
			'sync_key'        => '',
			'sync_source_url' => '',
			'sync_own_claude_key' => 1, // situs pengikut memakai API key Claude/Classai Router sendiri (usage terpisah per situs)
			'sync_own_serper_key' => 1, // situs pengikut memakai API key Serper sendiri (kuota gratis per akun)
			'price_router_in'  => 0.11,
			'price_router_out' => 0.39,
			'claude_model'    => 'claude-sonnet-5-5',
			'claude_fallback_model' => 'claude-haiku-5-5',
			'model'           => 'gemini-3.8-flash',
			'fallback_model'  => 'gemini-3.5-flash-lite',
			// Model hemat untuk langkah pembantu (catatan dokumen panjang, perbaikan SEO). Penulisan artikel tetap model utama.
			'daily_limit_idr'       => 0, // batas biaya AI harian (Rupiah), 0 = tanpa batas.
			'helper_on'             => 1,
			'claude_helper_model'   => 'claude-haiku-5-5',
			'gemini_helper_model'   => 'gemini-3.5-flash-lite',
			'price_claude_helper_in'  => 0.10,
			'price_claude_helper_out' => 0.50,
			'price_gemini_helper_in'  => 0.25,
			'price_gemini_helper_out' => 1.50,
			'language'        => 'id',
			'tone'            => 'santai',
			'length'          => 'sedang',
			'provider_fallback' => 1,
			'brand_name'      => '',
			'opinion_heading' => '',
			'opinion_heading_mode' => 'auto', // auto = subjudul dibuat AI dari isi paragrafnya; fixed = judul tetap.
			'site_niche'      => '',
			// Soft selling di Ide Artikel (lihat GWP_Promo).
			'promo_name'      => '',
			'promo_url'       => '',
			'promo_wa'        => '',
			'promo_audience'  => '',
			'promo_desc'      => '',
			'promo_default'   => 0,
			'trends_geo'      => 'ID',
			'style_prompt'    => "Kamu adalah penulis untuk {media}, media online Indonesia tentang {niche}.\n- Gaya bahasa santai tapi informatif, seperti ngobrol dengan pembaca yang paham topik ini.\n- Pakai istilah yang umum dipakai komunitasnya tanpa berlebihan.\n- Paragraf pendek (2-4 kalimat), gunakan subjudul H2/H3 bila artikel cukup panjang.\n- Judul dibuat memancing rasa penasaran, tapi isi harus menepatinya; jangan melebih-lebihkan fakta.",
			'temperature'     => 0.7,
			'opinion_ai'      => 1,
			'image_auto'      => 1,
			'image_search'    => 'openverse',
			'anime_collage'   => 'auto',
			'collage_banner'  => 1,
			'featured_wide'   => 1,
			'inbox_auto_paraphrase' => 1,
			'updated_label'    => 0,
			'updated_text'     => 'Diperbarui:',
			'updated_tags'     => "panduan\nevent\nfestival\nkonser",
			'updated_cats'     => '',
			'updated_keywords' => "panduan\njadwal\ncara\nlineup\ntiket",
			'queue_min'       => 10,
			'queue_max'       => 240,
			'queue_gap'       => 30,
			'queue_quiet'     => '',
			'collage_color'   => '#e50012',
			'brave_api_key'   => '',
			'jina_api_key'    => '',
			'supadata_api_key' => '',
			'serper_api_key'  => '',
			'inbox_key'       => '',
			'inbox_label'     => 'Press Release',
			'inbox_days'      => 7,
			'credit_source'   => 1,
			'opinion_slots'   => 1,
			'key_facts'       => 1,
			'author_box'      => 0,
			'video_schema'    => 1,
			'auto_draft'      => 0,
			'chunk_threshold' => 60000,
			'max_file_mb'     => 15,
			'yt_enabled'      => 0,
			'yt_channel'      => '',
			'yt_channel_id'   => '',
			'yt_shorts'       => 1,
			'yt_fps'          => 0.5,
			'yt_read'         => 'caption',
			'usd_idr'         => 16500,
			'price_gemini_in'     => 0.30,
			'price_gemini_out'    => 2.50,
			'price_gemini_search' => 35,
			'price_claude_in'     => 3,
			'price_claude_out'    => 15,
			'price_claude_search' => 10,
			'yt_length'       => 'sedang',
			'yt_author'       => 0,
			'yt_api_key'      => '',
			'yt_backlog'      => 10,
			'yt_format_video' => 1,
			'yt_embed_key'    => '',
			'yt_body_embed'   => 0,
			'rss_feeds'       => array(),
			'rss_tr_mode'     => 'open', // terjemahan judul: auto (latar belakang) / open (saat Kotak Masuk dibuka) / manual (klik).
		);
	}

	public static function get( $key = null ) {
		$opts = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		if ( null === $key ) {
			return $opts;
		}
		return isset( $opts[ $key ] ) ? $opts[ $key ] : null;
	}

	/** Nama media (kosong = judul situs). Situs lama yang belum punya isian dianggap "GwiGwi". */
	public static function brand() {
		$raw = (array) get_option( self::OPTION, array() );
		if ( isset( $raw['brand_name'] ) ) {
			$b = trim( (string) $raw['brand_name'] );
		} else {
			$b = $raw ? 'GwiGwi' : '';
		}
		if ( '' === $b ) {
			$b = trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) );
		}
		return '' !== $b ? $b : 'Redaksi';
	}

	const GWIGWI_NICHE = 'pop culture Jepang, anime, manga, game, film, teknologi & gadget, dan travel Jepang';

	/**
	 * Topik/niche situs untuk semua instruksi AI (ide artikel, Google Trends, riset).
	 * Kosong = slogan situs (Settings → General → Tagline). Situs GwiGwi lama memakai niche bawaan GwiGwi.
	 */
	public static function niche() {
		$n = trim( (string) self::get( 'site_niche' ) );
		if ( '' !== $n ) {
			return $n;
		}
		if ( 'gwigwi' === strtolower( self::brand() ) ) {
			return self::GWIGWI_NICHE;
		}
		$t = trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' ) ) );
		return '' !== $t ? $t : 'topik yang biasa dibahas situs ini';
	}

	/** Negara default Google Trends, mis. array( 'ID', 'JP' ). */
	public static function trends_geos() {
		$g = array_filter( array_map( 'trim', explode( ',', strtoupper( (string) self::get( 'trends_geo' ) ) ) ) );
		return $g ? array_values( $g ) : array( 'ID' );
	}

	/** True bila subjudul bagian opini dibuat AI dari isinya (bukan judul tetap). */
	public static function opinion_auto() {
		return 'fixed' !== self::get( 'opinion_heading_mode' );
	}

	/** Label bagian opini untuk UI: judul tetap, atau keterangan bila dibuat AI. */
	public static function opinion_label() {
		return self::opinion_auto() ? 'analisis penutup' : self::opinion_heading();
	}

	/** Judul bagian opini di akhir artikel (mode judul tetap). */
	public static function opinion_heading() {
		$h = trim( (string) self::get( 'opinion_heading' ) );
		return '' !== $h ? str_replace( '{media}', self::brand(), $h ) : 'Pendapat ' . self::brand();
	}

	/** Judul menu/kotak plugin. */
	public static function menu_title() {
		return self::brand() . ' Paraphraser';
	}

	/** Prompt gaya dengan {media} diganti nama media. */
	public static function style_prompt() {
		$p = (string) self::get( 'style_prompt' );
		// Baris bawaan lama melarang clickbait sepenuhnya sehingga judul jadi datar; ganti dengan versi baru (aturan judul ada di GWP_Ajax::headline_rules).
		$p = str_replace( '- Jangan clickbait dan jangan melebih-lebihkan.', '- Judul dibuat memancing rasa penasaran, tapi isi harus menepatinya; jangan melebih-lebihkan fakta.', $p );
		return str_replace( array( '{media}', '{niche}' ), array( self::brand(), self::niche() ), $p );
	}

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function assets( $hook ) {
		if ( ! GWP_Admin_Menu::is_settings_hook( $hook ) ) {
			return;
		}
		wp_enqueue_script( 'gwp-settings', GWP_URL . 'assets/js/settings.js', array( 'jquery' ), GWP_VERSION, true );
		wp_localize_script( 'gwp-settings', 'GWP_SETTINGS', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'gwp_nonce' ),
			'rssPacks' => GWP_Rss::packs(),
		) );
	}

	public static function register() {
		register_setting( 'gwp_settings_group', self::OPTION, array( __CLASS__, 'sanitize' ) );
	}

	public static function sanitize( $in ) {
		$old = self::get();
		$d   = self::defaults();
		$out = array();

		// API key: kosong = pertahankan key lama (field password tidak menampilkan isi).
		$key            = isset( $in['api_key'] ) ? trim( sanitize_text_field( $in['api_key'] ) ) : '';
		$out['api_key'] = '' === $key ? $old['api_key'] : $key;
		if ( ! empty( $in['api_key_clear'] ) ) {
			$out['api_key'] = '';
		}

		$out['provider'] = in_array( $in['provider'] ?? '', array( 'gemini', 'claude' ), true ) ? $in['provider'] : $d['provider'];
		$ck                     = isset( $in['claude_api_key'] ) ? trim( sanitize_text_field( $in['claude_api_key'] ) ) : '';
		$out['claude_api_key']  = '' === $ck ? $old['claude_api_key'] : $ck;
		if ( ! empty( $in['claude_api_key_clear'] ) ) {
			$out['claude_api_key'] = '';
		}
		if ( isset( $in['claude_base_url'] ) ) {
			$bu                     = trim( esc_url_raw( $in['claude_base_url'], array( 'https' ) ) );
			$out['claude_base_url'] = ( '' === $bu || false !== stripos( $bu, 'api.anthropic.com' ) ) ? '' : untrailingslashit( $bu );
		} else {
			$out['claude_base_url'] = $old['claude_base_url'] ?? '';
		}
		// Sinkron pengaturan API antar situs.
		if ( isset( $in['sync_form'] ) ) {
			$role                   = in_array( $in['sync_role'] ?? '', array( 'source', 'follow' ), true ) ? $in['sync_role'] : '';
			$out['sync_role']       = $role;
			$out['sync_source_url'] = isset( $in['sync_source_url'] ) ? esc_url_raw( trim( (string) $in['sync_source_url'] ) ) : (string) ( $old['sync_source_url'] ?? '' );
			$sk                     = isset( $in['sync_key'] ) ? trim( sanitize_text_field( $in['sync_key'] ) ) : '';
			if ( 'source' === $role ) {
				$keep            = ( 'source' === ( $old['sync_role'] ?? '' ) ) ? (string) ( $old['sync_key'] ?? '' ) : '';
				$out['sync_key'] = ( '' === $keep || ! empty( $in['sync_key_new'] ) ) ? wp_generate_password( 40, false ) : $keep;
			} elseif ( 'follow' === $role ) {
				$out['sync_key'] = '' !== $sk ? $sk : ( 'follow' === ( $old['sync_role'] ?? '' ) ? (string) ( $old['sync_key'] ?? '' ) : '' );
				$out['sync_own_claude_key'] = empty( $in['sync_own_claude_key'] ) ? 0 : 1;
				$out['sync_own_serper_key'] = empty( $in['sync_own_serper_key'] ) ? 0 : 1;
			} else {
				$out['sync_key'] = '';
			}
		} else {
			foreach ( array( 'sync_role', 'sync_key', 'sync_source_url' ) as $sk2 ) {
				$out[ $sk2 ] = $old[ $sk2 ] ?? '';
			}
			$out['sync_own_claude_key'] = (int) ( $old['sync_own_claude_key'] ?? 1 );
			$out['sync_own_serper_key'] = (int) ( $old['sync_own_serper_key'] ?? 1 );
		}
		$out['router_model'] = isset( $in['router_model'] ) ? preg_replace( '/[^a-zA-Z0-9._\-\/:]/', '', $in['router_model'] ) : (string) ( $old['router_model'] ?? '' );
		$cm                            = isset( $in['claude_model'] ) ? preg_replace( '/[^a-zA-Z0-9._\-]/', '', $in['claude_model'] ) : '';
		$out['claude_model']           = $cm ? $cm : $d['claude_model'];
		$out['claude_fallback_model']  = isset( $in['claude_fallback_model'] ) ? preg_replace( '/[^a-zA-Z0-9._\-]/', '', $in['claude_fallback_model'] ) : '';

		$model        = isset( $in['model'] ) ? preg_replace( '/[^a-zA-Z0-9._\-]/', '', $in['model'] ) : '';
		$out['model'] = $model ? $model : $d['model'];

		$fb                    = isset( $in['fallback_model'] ) ? preg_replace( '/[^a-zA-Z0-9._\-]/', '', $in['fallback_model'] ) : '';
		$out['fallback_model'] = $fb; // boleh kosong = tanpa cadangan.

		if ( isset( $in['claude_helper_model'] ) || isset( $in['gemini_helper_model'] ) ) { // form tab AI dikirim
			$out['helper_on'] = empty( $in['helper_on'] ) ? 0 : 1;
		} else {
			$out['helper_on'] = (int) ( $old['helper_on'] ?? $d['helper_on'] );
		}
		$out['daily_limit_idr'] = isset( $in['daily_limit_idr'] ) ? max( 0, (int) preg_replace( '/[^0-9]/', '', (string) $in['daily_limit_idr'] ) ) : (int) ( $old['daily_limit_idr'] ?? 0 );
		foreach ( array( 'claude_helper_model', 'gemini_helper_model' ) as $hk ) {
			$out[ $hk ] = isset( $in[ $hk ] ) ? preg_replace( '/[^a-zA-Z0-9._\-]/', '', $in[ $hk ] ) : (string) ( $old[ $hk ] ?? $d[ $hk ] );
		}

		$out['language']        = in_array( $in['language'] ?? '', array( 'id', 'en' ), true ) ? $in['language'] : $d['language'];
		$out['tone']            = in_array( $in['tone'] ?? '', array( 'santai', 'formal', 'netral' ), true ) ? $in['tone'] : $d['tone'];
		$out['length']          = in_array( $in['length'] ?? '', array( 'pendek', 'sedang', 'panjang' ), true ) ? $in['length'] : $d['length'];
		$raw_old                = (array) get_option( self::OPTION, array() );
		$legacy                 = $raw_old && ! array_key_exists( 'brand_name', $raw_old ); // situs lama: anggap "GwiGwi"
		$out['provider_fallback'] = isset( $in['provider_key_form'] ) ? ( empty( $in['provider_fallback'] ) ? 0 : 1 ) : (int) ( $old['provider_fallback'] ?? 1 );
		$out['brand_name']      = isset( $in['brand_name'] ) ? sanitize_text_field( $in['brand_name'] ) : ( $legacy ? 'GwiGwi' : (string) ( $old['brand_name'] ?? '' ) );
		$out['opinion_heading'] = isset( $in['opinion_heading'] ) ? sanitize_text_field( $in['opinion_heading'] ) : (string) ( $old['opinion_heading'] ?? '' );
		$hm                     = isset( $in['opinion_heading_mode'] ) ? sanitize_key( $in['opinion_heading_mode'] ) : (string) ( $old['opinion_heading_mode'] ?? 'auto' );
		$out['opinion_heading_mode'] = 'fixed' === $hm ? 'fixed' : 'auto';
		$out['site_niche']      = isset( $in['site_niche'] ) ? sanitize_text_field( $in['site_niche'] ) : (string) ( $old['site_niche'] ?? '' );
		$promo_form             = isset( $in['promo_name'] );
		$out['promo_name']      = $promo_form ? mb_substr( sanitize_text_field( $in['promo_name'] ), 0, 80 ) : (string) ( $old['promo_name'] ?? '' );
		$out['promo_url']       = $promo_form ? esc_url_raw( trim( (string) ( $in['promo_url'] ?? '' ) ) ) : (string) ( $old['promo_url'] ?? '' );
		$out['promo_wa']        = $promo_form ? GWP_Promo::wa_number( $in['promo_wa'] ?? '' ) : (string) ( $old['promo_wa'] ?? '' );
		$out['promo_audience']  = $promo_form ? mb_substr( sanitize_textarea_field( $in['promo_audience'] ?? '' ), 0, 600 ) : (string) ( $old['promo_audience'] ?? '' );
		$out['promo_desc']      = $promo_form ? mb_substr( sanitize_textarea_field( $in['promo_desc'] ?? '' ), 0, 3000 ) : (string) ( $old['promo_desc'] ?? '' );
		$out['promo_default']   = $promo_form ? ( empty( $in['promo_default'] ) ? 0 : 1 ) : (int) ( $old['promo_default'] ?? 0 );
		$tg                     = isset( $in['trends_geo'] ) ? strtoupper( sanitize_text_field( $in['trends_geo'] ) ) : (string) ( $old['trends_geo'] ?? 'ID' );
		$out['trends_geo']      = preg_match( '/^[A-Z]{2}(,[A-Z]{2})*$/', $tg ) ? $tg : 'ID';
		$out['style_prompt']    = isset( $in['style_prompt'] ) ? sanitize_textarea_field( $in['style_prompt'] ) : $d['style_prompt'];
		$out['temperature']     = min( 2, max( 0, (float) ( $in['temperature'] ?? $d['temperature'] ) ) );
		$out['opinion_ai']      = empty( $in['opinion_ai'] ) ? 0 : 1;
		$out['image_auto']      = empty( $in['image_auto'] ) ? 0 : 1;
		$out['featured_wide']   = empty( $in['featured_wide'] ) ? 0 : 1;
		$out['inbox_auto_paraphrase'] = empty( $in['inbox_auto_paraphrase'] ) ? 0 : 1;
		$out['updated_label']    = empty( $in['updated_label'] ) ? 0 : 1;
		$out['updated_text']     = isset( $in['updated_text'] ) ? mb_substr( sanitize_text_field( $in['updated_text'] ), 0, 60 ) : (string) ( $old['updated_text'] ?? $d['updated_text'] );
		$out['updated_tags']     = isset( $in['updated_tags'] ) ? implode( "\n", GWP_Updated::slugs( $in['updated_tags'] ) ) : (string) ( $old['updated_tags'] ?? $d['updated_tags'] );
		$out['updated_cats']     = isset( $in['updated_cats'] ) ? implode( "\n", GWP_Updated::slugs( $in['updated_cats'] ) ) : (string) ( $old['updated_cats'] ?? $d['updated_cats'] );
		$out['updated_keywords'] = isset( $in['updated_keywords'] ) ? implode( "\n", GWP_Updated::words( $in['updated_keywords'] ) ) : (string) ( $old['updated_keywords'] ?? $d['updated_keywords'] );
		$out['queue_min']       = max( 1, min( 10080, (int) ( $in['queue_min'] ?? $d['queue_min'] ) ) );
		$out['queue_max']       = max( $out['queue_min'] + 5, min( 20160, (int) ( $in['queue_max'] ?? $d['queue_max'] ) ) );
		$out['queue_gap']       = max( 0, min( 1440, (int) ( $in['queue_gap'] ?? $d['queue_gap'] ) ) );
		$qq                     = isset( $in['queue_quiet'] ) ? trim( sanitize_text_field( $in['queue_quiet'] ) ) : '';
		$out['queue_quiet']     = GWP_Queue::parse_quiet( $qq ) ? $qq : '';
		$out['image_search']    = in_array( $in['image_search'] ?? '', array( 'none', 'openverse', 'brave', 'google' ), true ) ? $in['image_search'] : $d['image_search'];
		$out['anime_collage']   = array_key_exists( $in['anime_collage'] ?? '', GWP_Collage::layouts() ) ? $in['anime_collage'] : ( $old['anime_collage'] ?? $d['anime_collage'] );
		$out['collage_banner']  = isset( $in['anime_collage'] ) ? ( empty( $in['collage_banner'] ) ? 0 : 1 ) : (int) ( $old['collage_banner'] ?? 1 );
		$cc                     = isset( $in['collage_color'] ) ? sanitize_hex_color( $in['collage_color'] ) : '';
		$out['collage_color']   = $cc ? $cc : (string) ( $old['collage_color'] ?? '#e50012' );
		$sk                     = isset( $in['serper_api_key'] ) ? trim( sanitize_text_field( $in['serper_api_key'] ) ) : '';
		$out['serper_api_key']  = '' === $sk ? ( $old['serper_api_key'] ?? '' ) : $sk;
		if ( ! empty( $in['serper_api_key_clear'] ) ) {
			$out['serper_api_key'] = '';
		}
		$bk                     = isset( $in['brave_api_key'] ) ? trim( sanitize_text_field( $in['brave_api_key'] ) ) : '';
		$out['brave_api_key']   = '' === $bk ? $old['brave_api_key'] : $bk;
		if ( ! empty( $in['brave_api_key_clear'] ) ) {
			$out['brave_api_key'] = '';
		}
		$jk                  = isset( $in['jina_api_key'] ) ? trim( sanitize_text_field( $in['jina_api_key'] ) ) : '';
		$out['jina_api_key'] = '' === $jk ? (string) ( $old['jina_api_key'] ?? '' ) : $jk;
		if ( ! empty( $in['jina_api_key_clear'] ) ) {
			$out['jina_api_key'] = '';
		}
		if ( ! empty( $in['inbox_key_new'] ) ) {
			$out['inbox_key'] = wp_generate_password( 40, false, false );
		} elseif ( ! empty( $in['inbox_key'] ) && strlen( (string) $in['inbox_key'] ) >= 32 ) {
			$out['inbox_key'] = preg_replace( '/[^A-Za-z0-9]/', '', (string) $in['inbox_key'] ); // dari GWP_Inbox::regenerate_key().
		} else {
			$out['inbox_key'] = (string) ( $old['inbox_key'] ?? '' );
		}
		$lbl                = isset( $in['inbox_label'] ) ? implode( ', ', array_unique( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( $in['inbox_label'] ) ) ) ) ) ) : '';
		$out['inbox_label'] = $lbl ? $lbl : $d['inbox_label'];
		$out['inbox_days']  = isset( $in['inbox_days'] ) ? max( 1, min( 30, (int) $in['inbox_days'] ) ) : (int) ( $old['inbox_days'] ?? $d['inbox_days'] );
		$out['credit_source']   = empty( $in['credit_source'] ) ? 0 : 1;
		$out['opinion_slots']   = empty( $in['opinion_slots'] ) ? 0 : 1;
		$out['key_facts']       = empty( $in['key_facts'] ) ? 0 : 1;
		$out['author_box']      = empty( $in['author_box'] ) ? 0 : 1;
		$out['video_schema']    = empty( $in['video_schema'] ) ? 0 : 1;
		$out['auto_draft']      = empty( $in['auto_draft'] ) ? 0 : 1;
		$out['chunk_threshold'] = max( 10000, (int) ( $in['chunk_threshold'] ?? $d['chunk_threshold'] ) );
		$out['max_file_mb']     = min( 50, max( 1, (int) ( $in['max_file_mb'] ?? $d['max_file_mb'] ) ) );

		// Sumber YouTube.
		$out['yt_enabled'] = empty( $in['yt_enabled'] ) ? 0 : 1;
		$out['yt_shorts']  = empty( $in['yt_shorts'] ) ? 0 : 1;
		$fps               = isset( $in['yt_fps'] ) ? (float) $in['yt_fps'] : (float) ( $old['yt_fps'] ?? $d['yt_fps'] );
		$out['yt_fps']     = in_array( $fps, array( 1.0, 0.5, 0.25 ), true ) ? $fps : 0.5;
		$out['yt_read']    = in_array( $in['yt_read'] ?? '', array( 'caption', 'caption_gemini', 'gemini' ), true ) ? $in['yt_read'] : (string) ( $old['yt_read'] ?? $d['yt_read'] );
		$sk                = isset( $in['supadata_api_key'] ) ? trim( sanitize_text_field( $in['supadata_api_key'] ) ) : '';
		$out['supadata_api_key'] = '' === $sk ? (string) ( $old['supadata_api_key'] ?? '' ) : $sk;
		if ( ! empty( $in['supadata_api_key_clear'] ) ) {
			$out['supadata_api_key'] = '';
		}
		foreach ( array( 'usd_idr', 'price_gemini_in', 'price_gemini_out', 'price_gemini_search', 'price_claude_in', 'price_claude_out', 'price_claude_search', 'price_claude_helper_in', 'price_claude_helper_out', 'price_gemini_helper_in', 'price_gemini_helper_out', 'price_router_in', 'price_router_out' ) as $pk ) {
			$pv          = isset( $in[ $pk ] ) ? (float) str_replace( ',', '.', (string) $in[ $pk ] ) : (float) ( $old[ $pk ] ?? $d[ $pk ] );
			$out[ $pk ] = $pv >= 0 ? $pv : $d[ $pk ];
		}
		$out['yt_length']  = in_array( $in['yt_length'] ?? '', array( 'pendek', 'sedang', 'panjang' ), true ) ? $in['yt_length'] : $d['yt_length'];
		$out['yt_author']  = isset( $in['yt_author'] ) ? absint( $in['yt_author'] ) : (int) $old['yt_author'];
		$out['yt_format_video'] = empty( $in['yt_format_video'] ) ? 0 : 1;
		$out['yt_body_embed']   = empty( $in['yt_body_embed'] ) ? 0 : 1;
		$out['yt_embed_key']    = isset( $in['yt_embed_key'] ) ? sanitize_key( $in['yt_embed_key'] ) : (string) $old['yt_embed_key'];
		$out['yt_backlog'] = isset( $in['yt_backlog'] ) ? max( 1, min( 30, (int) $in['yt_backlog'] ) ) : (int) $old['yt_backlog'];
		$yk                = isset( $in['yt_api_key'] ) ? trim( sanitize_text_field( $in['yt_api_key'] ) ) : '';
		$out['yt_api_key'] = '' === $yk ? (string) $old['yt_api_key'] : $yk;
		if ( ! empty( $in['yt_api_key_clear'] ) ) {
			$out['yt_api_key'] = '';
		}
		$chan              = isset( $in['yt_channel'] ) ? trim( sanitize_text_field( $in['yt_channel'] ) ) : (string) $old['yt_channel'];
		$out['yt_channel'] = $chan;
		$out['yt_channel_id'] = (string) $old['yt_channel_id'];
		if ( '' === $chan ) {
			$out['yt_channel_id'] = '';
		} elseif ( $chan !== $old['yt_channel'] || ! $old['yt_channel_id'] ) {
			$cid = GWP_YouTube::resolve_channel( $chan );
			if ( is_wp_error( $cid ) ) {
				$out['yt_channel_id'] = '';
				add_settings_error( self::OPTION, 'gwp_yt', 'YouTube: ' . $cid->get_error_message() );
			} else {
				if ( $cid !== $old['yt_channel_id'] ) {
					delete_option( 'gwp_yt_baseline' ); // channel baru: video lama jangan diproses otomatis.
				}
				$out['yt_channel_id'] = $cid;
			}
		}
		if ( ! $out['yt_enabled'] || ! $out['yt_channel_id'] ) {
			wp_clear_scheduled_hook( 'gwp_yt_check' );
		}

		// Sumber RSS (baris tabel; kosong = semua feed dihapus).
		$trm                = isset( $in['rss_tr_mode'] ) ? sanitize_key( $in['rss_tr_mode'] ) : (string) ( $old['rss_tr_mode'] ?? 'open' );
		$out['rss_tr_mode'] = in_array( $trm, array( 'auto', 'open', 'manual' ), true ) ? $trm : 'open';
		$out['rss_feeds'] = isset( $in['rss_present'] ) ? GWP_Rss::sanitize_feeds( $in['rss'] ?? array() ) : ( is_array( $old['rss_feeds'] ?? null ) ? $old['rss_feeds'] : array() );
		return $out;
	}

	public static function render( $tab = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( class_exists( 'GWP_Sync' ) ) {
			GWP_Sync::maybe_pull(); // situs pengikut: ambil pengaturan API terbaru dari situs sumber
		}
		$o = self::get();
		$n = self::OPTION;
		// Tab awal: dari submenu (YouTube/RSS) atau parameter ?tab=.
		if ( ! $tab && isset( $_GET['tab'] ) ) { // phpcs:ignore
			$tab = sanitize_key( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore
		}
		$titles = array( 'youtube' => 'YouTube', 'rss' => 'Sumber RSS' );
		?>
		<div class="wrap" data-gwp-tab="<?php echo esc_attr( $tab ); ?>">
			<h1><?php echo esc_html( isset( $titles[ $tab ] ) && ! isset( $_GET['tab'] ) ? $titles[ $tab ] : self::menu_title() ); ?></h1>
			<?php settings_errors(); // halaman menu utama tidak menampilkannya otomatis ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'gwp_settings_group' ); ?>
				<?php
				$gwp_tabs = array(
					'ai'      => 'AI &amp; API Key',
					'tulisan' => 'Tulisan &amp; Perilaku',
					'gambar'  => 'Gambar',
					'gmail'   => 'Kotak Masuk Gmail' . ( GWP_Inbox::count_new() ? ' <span class="gwp-tab-count">' . (int) GWP_Inbox::count_new() . '</span>' : '' ),
					'youtube' => 'YouTube' . ( $o['yt_enabled'] && $o['yt_channel_id'] ? ' <span class="gwp-tab-dot" title="Aktif"></span>' : '' ),
					'rss'     => 'RSS' . ( GWP_Rss::feeds( true ) ? ' <span class="gwp-tab-dot" title="Aktif"></span>' : '' ),
					'riwayat' => 'Riwayat',
					'pembaruan' => 'Pembaruan',
				);
				?>
				<nav class="nav-tab-wrapper gwp-tabs">
					<?php foreach ( $gwp_tabs as $gwp_k => $gwp_l ) : ?>
						<a href="#tab-<?php echo esc_attr( $gwp_k ); ?>" class="nav-tab" data-tab="<?php echo esc_attr( $gwp_k ); ?>"><?php echo wp_kses_post( $gwp_l ); ?></a>
					<?php endforeach; ?>
				</nav>
				<div class="gwp-tab" data-tab="ai">
				<?php GWP_Sync::render( $o, $n ); ?>
				<h2>Penyedia AI</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Pakai</th>
						<td>
							<label style="margin-right:16px"><input type="radio" name="<?php echo esc_attr( $n ); ?>[provider]" value="gemini" <?php checked( $o['provider'], 'gemini' ); ?>> Google Gemini</label>
							<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[provider]" value="claude" <?php checked( $o['provider'], 'claude' ); ?>> Anthropic Claude</label>
							<p class="description">Dipakai untuk menulis artikel dan menerjemahkan judul RSS. "Menonton" video YouTube selalu memakai Gemini.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Cadangan</th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( $n ); ?>[provider_key_form]" value="1">
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[provider_fallback]" value="1" <?php checked( $o['provider_fallback'] ); ?>> Bila penyedia utama gagal (kuota habis, sibuk, timeout), otomatis pakai penyedia lain yang API key-nya terisi</label>
						</td>
					</tr>
				</table>

				<h2>Claude API</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gwp_claude_key">API key</label></th>
						<td>
							<input type="password" id="gwp_claude_key" name="<?php echo esc_attr( $n ); ?>[claude_api_key]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $o['claude_api_key'] ? esc_attr( 'Tersimpan (…' . substr( $o['claude_api_key'], -4 ) . '). Kosongkan untuk tetap memakai key ini' ) : 'sk-ant-...'; ?>">
							<?php if ( $o['claude_api_key'] ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[claude_api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Buat key di <a href="https://platform.claude.com/settings/keys" target="_blank" rel="noopener">Claude Console</a>. Tagihan API terpisah dari langganan Claude (Pro/Max): isi saldo kredit di Console → Billing.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_claude_base">Base URL</label></th>
						<td>
							<input type="url" id="gwp_claude_base" name="<?php echo esc_attr( $n ); ?>[claude_base_url]" value="<?php echo esc_attr( $o['claude_base_url'] ?? '' ); ?>" class="regular-text" placeholder="https://api.anthropic.com (kosong = resmi)">
							<p class="description">Kosongkan untuk API resmi Anthropic. Isi bila memakai router yang mendukung format Anthropic Messages (<code>/v1/messages</code>), mis. <code>https://router.classai.id</code>. Nama model mengikuti router (mis. <code>claude-opus-5.5</code>); pencarian web &amp; baca URL Claude mungkin tidak tersedia, plugin memakai Gemini sebagai cadangan. Sesuaikan harga per token di bawah agar laporan biaya akurat.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_claude_model">Model</label></th>
						<td>
							<input type="text" id="gwp_claude_model" name="<?php echo esc_attr( $n ); ?>[claude_model]" value="<?php echo esc_attr( $o['claude_model'] ); ?>" class="regular-text" list="gwp_claude_model_list">
							<datalist id="gwp_claude_model_list"></datalist>
							<button type="button" class="button gwp-list-models" data-provider="claude" data-target="#gwp_claude_model" data-list="#gwp_claude_model_list" data-out="#gwp_claude_models_out">Cek model tersedia</button>
							<p class="description">Default: <code>claude-sonnet-5-5</code> (kualitas tulisan bagus, cepat).</p>
							<div id="gwp_claude_models_out"></div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_claude_fb">Model cadangan</label></th>
						<td>
							<input type="text" id="gwp_claude_fb" name="<?php echo esc_attr( $n ); ?>[claude_fallback_model]" value="<?php echo esc_attr( $o['claude_fallback_model'] ); ?>" class="regular-text" list="gwp_claude_model_list">
							<p class="description">Dipakai bila model utama sibuk (error 529 "overloaded"). Saran: <code>claude-haiku-5-5</code>. Kosongkan untuk menonaktifkan.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_router_model">Cadangan non-Claude (router)</label></th>
						<td>
							<input type="text" id="gwp_router_model" name="<?php echo esc_attr( $n ); ?>[router_model]" value="<?php echo esc_attr( $o['router_model'] ?? '' ); ?>" class="regular-text" list="gwp_claude_model_list" placeholder="mis. deepseek-v4.1-flash">
							<p class="description">Hanya bila <strong>Base URL</strong> diisi router (mis. Classai). Bila Claude gagal, tugas teks (parafrase, terjemahan judul, SEO, ide) dicoba dulu dengan model ini lewat <code>/v1/chat/completions</code> memakai API key yang sama, <em>sebelum</em> Gemini. Tidak bisa untuk video YouTube, pencarian web, atau file PDF/DOCX. Kosongkan untuk menonaktifkan.</p>
							<p>Harga (USD): input <input type="number" step="0.001" min="0" name="<?php echo esc_attr( $n ); ?>[price_router_in]" value="<?php echo esc_attr( $o['price_router_in'] ?? 0.11 ); ?>" class="small-text"> / 1 jt token, output <input type="number" step="0.001" min="0" name="<?php echo esc_attr( $n ); ?>[price_router_out]" value="<?php echo esc_attr( $o['price_router_out'] ?? 0.39 ); ?>" class="small-text"> / 1 jt token</p>
						</td>
					</tr>
				</table>

				<h2>Gemini API</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gwp_api_key">API key</label></th>
						<td>
							<input type="password" id="gwp_api_key" name="<?php echo esc_attr( $n ); ?>[api_key]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $o['api_key'] ? esc_attr( 'Tersimpan (…' . substr( $o['api_key'], -4 ) . '). Kosongkan untuk tetap memakai key ini' ) : 'AIza...'; ?>">
							<?php if ( $o['api_key'] ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Buat key di <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener">Google AI Studio</a>. Key disimpan di database WordPress dan hanya dipakai di server, tidak pernah dikirim ke browser.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_model">Model</label></th>
						<td>
							<input type="text" id="gwp_model" name="<?php echo esc_attr( $n ); ?>[model]" value="<?php echo esc_attr( $o['model'] ); ?>" class="regular-text" list="gwp_model_list">
							<datalist id="gwp_model_list"></datalist>
							<button type="button" class="button gwp-list-models" data-provider="gemini" data-target="#gwp_model" data-list="#gwp_model_list" data-out="#gwp_models_out">Cek model tersedia</button>
							<p class="description">Default: <code>gemini-3.8-flash</code>. Klik "Cek model tersedia" untuk melihat model yang bisa dipakai dengan key Anda (simpan key dulu).</p>
							<div id="gwp_models_out"></div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_fallback">Model cadangan</label></th>
						<td>
							<input type="text" id="gwp_fallback" name="<?php echo esc_attr( $n ); ?>[fallback_model]" value="<?php echo esc_attr( $o['fallback_model'] ); ?>" class="regular-text" list="gwp_model_list">
							<p class="description">Dipakai otomatis jika model utama sedang sibuk (error 503 "high demand") setelah 3 kali percobaan. Kosongkan untuk menonaktifkan. Saran: <code>gemini-3.5-flash-lite</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_temp">Kreativitas (temperature)</label></th>
						<td><input type="number" id="gwp_temp" min="0" max="2" step="0.1" name="<?php echo esc_attr( $n ); ?>[temperature]" value="<?php echo esc_attr( $o['temperature'] ); ?>" class="small-text"> <span class="description">Khusus Gemini. 0 = kaku, 1 = bebas. 0.6–0.8 cocok untuk parafrase.</span></td>
					</tr>
				</table>

				<h2>Model hemat untuk langkah pembantu</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Aktifkan</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[helper_on]" value="1" <?php checked( ! empty( $o['helper_on'] ) ); ?>> Pakai model murah untuk <strong>catatan dokumen panjang</strong>, <strong>perbaikan SEO</strong>, dan <strong>terjemahan judul Kotak Masuk</strong></label>
							<p class="description">Penulisan artikel tetap memakai model utama di atas. Bila model hemat gagal atau tidak tersedia, otomatis diulang dengan model utama.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_claude_helper">Model hemat Claude</label></th>
						<td><input type="text" id="gwp_claude_helper" name="<?php echo esc_attr( $n ); ?>[claude_helper_model]" value="<?php echo esc_attr( $o['claude_helper_model'] ); ?>" class="regular-text" list="gwp_claude_model_list">
							<p class="description">Saran: <code>claude-haiku-5-5</code>. Kosong = pakai model utama.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_gemini_helper">Model hemat Gemini</label></th>
						<td><input type="text" id="gwp_gemini_helper" name="<?php echo esc_attr( $n ); ?>[gemini_helper_model]" value="<?php echo esc_attr( $o['gemini_helper_model'] ); ?>" class="regular-text" list="gwp_model_list">
							<p class="description">Saran: model Flash-Lite, mis. <code>gemini-3.5-flash-lite</code>. Kosong = pakai model utama.</p></td>
					</tr>
				</table>

				<h2 id="gwp-usage">Pemakaian &amp; perkiraan biaya</h2>
				<p class="description">Dihitung dari jumlah token yang dilaporkan Gemini/Claude untuk setiap panggilan di situs ini, dikali harga di bawah. Ini <strong>perkiraan</strong>: tagihan resmi tetap di Google AI Studio / Claude Console (harga bisa berubah, diskon/gratis tidak dihitung). Pencatatan dimulai sejak versi 1.52.0.</p>
				<?php GWP_Usage::render(); ?>
				<p style="margin-top:8px"><button type="button" class="button-link" id="gwp_usage_reset" style="color:#b32d2e">Hapus log pemakaian</button></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gwp_daily_limit">Batas biaya harian</label></th>
						<td>Rp <input type="number" id="gwp_daily_limit" min="0" step="1000" name="<?php echo esc_attr( $n ); ?>[daily_limit_idr]" value="<?php echo esc_attr( (int) $o['daily_limit_idr'] ); ?>" style="width:9em"> per hari <span class="description">(0 = tanpa batas)</span>
							<p class="description">Dihitung dari perkiraan biaya di atas, reset tiap tengah malam (zona waktu situs). Saat batas tercapai: tugas otomatis (draft YouTube, terjemahan judul RSS, tugas terjadwal) berhenti sampai besok; tugas manual (parafrase, Ide Artikel, Peluang SEO) berhenti dengan tombol <strong>Lanjutkan hari ini</strong> di bilah pemakaian. Panggilan yang sedang berjalan tetap diselesaikan, jadi bisa sedikit melewati batas.</p></td>
					</tr>
					<tr>
						<th scope="row">Harga Gemini (USD)</th>
						<td>Input <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_gemini_in]" value="<?php echo esc_attr( $o['price_gemini_in'] ); ?>" class="small-text"> / 1 jt token,
							output <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_gemini_out]" value="<?php echo esc_attr( $o['price_gemini_out'] ); ?>" class="small-text"> / 1 jt token,
							pencarian Google <input type="number" step="0.5" min="0" name="<?php echo esc_attr( $n ); ?>[price_gemini_search]" value="<?php echo esc_attr( $o['price_gemini_search'] ); ?>" class="small-text"> / 1.000 permintaan
							<p class="description">Sesuaikan dengan model Anda di ai.google.dev/pricing. Token "berpikir" dihitung sebagai output; token video dihitung sebagai input.</p></td>
					</tr>
					<tr>
						<th scope="row">Harga Claude (USD)</th>
						<td>Input <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_claude_in]" value="<?php echo esc_attr( $o['price_claude_in'] ); ?>" class="small-text"> / 1 jt token,
							output <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_claude_out]" value="<?php echo esc_attr( $o['price_claude_out'] ); ?>" class="small-text"> / 1 jt token,
							pencarian web <input type="number" step="0.5" min="0" name="<?php echo esc_attr( $n ); ?>[price_claude_search]" value="<?php echo esc_attr( $o['price_claude_search'] ); ?>" class="small-text"> / 1.000 pencarian</td>
					</tr>
					<tr>
						<th scope="row">Harga model hemat (USD)</th>
						<td>Claude: input <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_claude_helper_in]" value="<?php echo esc_attr( $o['price_claude_helper_in'] ); ?>" class="small-text">, output <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_claude_helper_out]" value="<?php echo esc_attr( $o['price_claude_helper_out'] ); ?>" class="small-text"> / 1 jt token<br>
							Gemini: input <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_gemini_helper_in]" value="<?php echo esc_attr( $o['price_gemini_helper_in'] ); ?>" class="small-text">, output <input type="number" step="0.01" min="0" name="<?php echo esc_attr( $n ); ?>[price_gemini_helper_out]" value="<?php echo esc_attr( $o['price_gemini_helper_out'] ); ?>" class="small-text"> / 1 jt token
							<p class="description">Dipakai untuk menghitung biaya panggilan yang memakai model hemat. Sesuaikan dengan harga resmi model yang Anda pilih.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_usd_idr">Kurs</label></th>
						<td>1 USD = Rp <input type="number" id="gwp_usd_idr" min="1" name="<?php echo esc_attr( $n ); ?>[usd_idr]" value="<?php echo esc_attr( $o['usd_idr'] ); ?>" style="width:7em"></td>
					</tr>
				</table>

				</div>
				<div class="gwp-tab" data-tab="tulisan">
				<h2>Gaya tulisan default</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Bahasa / Gaya / Panjang</th>
						<td>
							<?php self::select( "{$n}[language]", $o['language'], array( 'id' => 'Indonesia', 'en' => 'English' ) ); ?>
							<?php self::select( "{$n}[tone]", $o['tone'], array( 'santai' => 'Santai', 'netral' => 'Netral', 'formal' => 'Formal' ) ); ?>
							<?php self::select( "{$n}[length]", $o['length'], array( 'pendek' => 'Pendek (±400 kata)', 'sedang' => 'Sedang (±700 kata)', 'panjang' => 'Panjang (±1200 kata)' ) ); ?>
							<p class="description">Bisa diubah per artikel di kotak editor.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_brand">Nama media</label></th>
						<td><input type="text" id="gwp_brand" name="<?php echo esc_attr( $n ); ?>[brand_name]" value="<?php echo esc_attr( array_key_exists( 'brand_name', (array) get_option( self::OPTION, array() ) ) ? $o['brand_name'] : self::brand() ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
							<p class="description">Dipakai di semua instruksi AI, judul bagian opini, draft YouTube, dan nama menu plugin. Kosong = judul situs (<?php echo esc_html( get_bloginfo( 'name' ) ); ?>). Saat ini: <strong><?php echo esc_html( self::brand() ); ?></strong>.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_niche">Topik / niche situs</label></th>
						<td><input type="text" id="gwp_niche" name="<?php echo esc_attr( $n ); ?>[site_niche]" value="<?php echo esc_attr( $o['site_niche'] ); ?>" class="large-text" placeholder="<?php echo esc_attr( self::niche() ); ?>">
							<p class="description">Dipakai AI untuk memilih ide artikel, menyaring topik viral Google Trends, dan riset. Contoh: <em>travel Jepang, kuliner Jepang, tips &amp; trik liburan ke Jepang</em> · <em>K-pop, drama Korea, dan budaya pop Korea</em>. Kosong = slogan situs. Saat ini: <strong><?php echo esc_html( self::niche() ); ?></strong>.<br>Prompt gaya tulisan bisa memakai <code>{niche}</code> dan <code>{media}</code>.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_trends_geo">Google Trends default</label></th>
						<td><?php self::select( "{$n}[trends_geo]", $o['trends_geo'], GWP_Trends::geo_options() ); ?>
							<p class="description">Negara topik viral yang dipakai di Ide Artikel (bisa diganti saat mencari ide).</p></td>
					</tr>
					<tr>
						<th scope="row">Judul bagian opini</th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[opinion_heading_mode]" value="auto" <?php checked( 'fixed' !== $o['opinion_heading_mode'] ); ?>> Dibuat AI dari isi paragrafnya <span class="description">(disarankan, mis. "Harga Resmi Jadi Penentu")</span></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[opinion_heading_mode]" value="fixed" <?php checked( 'fixed', $o['opinion_heading_mode'] ); ?>> Judul tetap:</label>
							<input type="text" id="gwp_opinion_heading" name="<?php echo esc_attr( $n ); ?>[opinion_heading]" value="<?php echo esc_attr( $o['opinion_heading'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( 'Pendapat ' . self::brand() ); ?>">
							<p class="description">Subjudul bagian analisis penutup yang ditulis AI. Judul tetap kosong = "Pendapat <?php echo esc_html( self::brand() ); ?>"; boleh memakai {media}.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_style">Prompt gaya tulisan</label></th>
						<td><textarea id="gwp_style" name="<?php echo esc_attr( $n ); ?>[style_prompt]" rows="9" class="large-text code"><?php echo esc_textarea( $o['style_prompt'] ); ?></textarea></td>
					</tr>
				</table>

				<h2 id="gwp-promo">Soft selling (Ide Artikel)</h2>
				<p class="description">Isi profil satu layanan yang ingin dipromosikan secara halus. Di halaman <a href="<?php echo esc_url( admin_url( 'admin.php?page=gwp-ideas' ) ); ?>">Ide Artikel</a> akan muncul pilihan 💼 <strong>Soft selling</strong>: AI mencari ide yang dicari calon pelanggan layanan ini, menulis artikel edukatif, menyebut layanan 1–2 kali di bagian yang relevan, lalu satu paragraf ajakan lembut di akhir. Nama layanan tidak dimasukkan ke judul/meta. Kosongkan nama layanan untuk mematikan fitur ini.</p>
				<?php $gwp_kailo = GWP_Promo::kailo_preset(); ?>
				<p><button type="button" class="button" id="gwp_promo_kailo" data-preset="<?php echo esc_attr( wp_json_encode( $gwp_kailo ) ); ?>">Isi data Kailo Warehouse</button> <span class="description">lalu periksa &amp; sesuaikan, kemudian Simpan.</span></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gwp_promo_name">Nama layanan</label></th>
						<td><input type="text" id="gwp_promo_name" name="<?php echo esc_attr( $n ); ?>[promo_name]" value="<?php echo esc_attr( $o['promo_name'] ); ?>" class="regular-text" placeholder="mis. Kailo Warehouse"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_promo_desc">Tentang layanan</label></th>
						<td><textarea id="gwp_promo_desc" name="<?php echo esc_attr( $n ); ?>[promo_desc]" rows="7" class="large-text"><?php echo esc_textarea( $o['promo_desc'] ); ?></textarea>
							<p class="description">Fakta layanan dalam poin-poin. AI <strong>hanya</strong> boleh memakai klaim yang tertulis di sini (tidak mengarang harga, testimoni, atau jaminan).</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_promo_audience">Calon pelanggan</label></th>
						<td><textarea id="gwp_promo_audience" name="<?php echo esc_attr( $n ); ?>[promo_audience]" rows="2" class="large-text"><?php echo esc_textarea( $o['promo_audience'] ); ?></textarea>
							<p class="description">Siapa yang ingin dijangkau. Dipakai AI untuk mencari topik yang mereka cari di Google.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_promo_url">Link situs</label></th>
						<td><input type="url" id="gwp_promo_url" name="<?php echo esc_attr( $n ); ?>[promo_url]" value="<?php echo esc_attr( $o['promo_url'] ); ?>" class="regular-text" placeholder="https://…"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_promo_wa">WhatsApp</label></th>
						<td><input type="text" id="gwp_promo_wa" name="<?php echo esc_attr( $n ); ?>[promo_wa]" value="<?php echo esc_attr( $o['promo_wa'] ); ?>" class="regular-text" placeholder="0812…">
							<p class="description">Dipakai untuk link wa.me di paragraf ajakan. Boleh dikosongkan.</p></td>
					</tr>
					<tr>
						<th scope="row">Default</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[promo_default]" value="1" <?php checked( ! empty( $o['promo_default'] ) ); ?>> Centang 💼 Soft selling otomatis saat membuka Ide Artikel</label></td>
					</tr>
				</table>
				<script>
				document.getElementById('gwp_promo_kailo').addEventListener('click', function () {
					var p = JSON.parse(this.getAttribute('data-preset'));
					var filled = Object.keys(p).some(function (k) { var el = document.getElementById('gwp_' + k); return el && el.value; });
					if (filled && !window.confirm('Ganti isian soft selling dengan data Kailo Warehouse?')) { return; }
					Object.keys(p).forEach(function (k) {
						var el = document.getElementById('gwp_' + k);
						if (el) { el.value = p[k]; }
					});
				});
				</script>

				</div>
				<div class="gwp-tab" data-tab="gambar">
				<h2>Gambar</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Otomatis</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[image_auto]" value="1" <?php checked( $o['image_auto'] ); ?>> Pasang featured image + minimal 1 gambar di artikel secara otomatis</label>
						<p class="description">Prioritas: gambar di dalam file press release (PDF/DOCX) → hasil pencarian di bawah. Gambar lain bisa dipilih manual di kotak editor.</p></td>
					</tr>
					<tr>
						<th scope="row">Pencarian gambar</th>
						<td>
							<label style="display:block;margin-bottom:6px"><input type="radio" name="<?php echo esc_attr( $n ); ?>[image_search]" value="google" <?php checked( $o['image_search'], 'google' ); ?>> <strong>Google Images</strong> (lewat Serper.dev): hasil sama seperti Google Images. Sumber gambar (nama situs) otomatis masuk ke caption.</label>
							<label style="display:block;margin-bottom:6px"><input type="radio" name="<?php echo esc_attr( $n ); ?>[image_search]" value="openverse" <?php checked( $o['image_search'], 'openverse' ); ?>> <strong>Openverse</strong>: gratis tanpa key, hanya gambar berlisensi Creative Commons yang boleh dipakai komersial (kredit otomatis). Kurang lengkap untuk foto produk baru.</label>
							<label style="display:block;margin-bottom:6px"><input type="radio" name="<?php echo esc_attr( $n ); ?>[image_search]" value="brave" <?php checked( $o['image_search'], 'brave' ); ?>> <strong>Brave Image Search</strong>: hasil paling relevan (seperti Google Images), tapi <em>hak cipta tidak terjamin</em>. Periksa sumbernya sebelum terbit.</label>
							<label style="display:block"><input type="radio" name="<?php echo esc_attr( $n ); ?>[image_search]" value="none" <?php checked( $o['image_search'], 'none' ); ?>> Tidak usah mencari, pakai gambar dari file saja</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Featured image ≥1200 px</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[featured_wide]" value="1" <?php checked( ! empty( $o['featured_wide'] ) ); ?>> Setiap featured image artikel yang lebarnya di bawah 1200 px otomatis diganti kanvas 1200×675 berlatar blur</label>
						<p class="description">Berlaku untuk semua cara memasang featured image (plugin ini, kotak Featured image bawaan WordPress, plugin lain, REST/app). Gambar asli tetap ada di Media Library. Google Discover dan kartu besar media sosial butuh lebar minimal 1200 px.<?php echo GWP_Collage::supported() ? '' : ' <strong>Server tidak mendukung GD, fitur ini tidak aktif.</strong>'; ?></p>
						<p style="margin-top:10px"><button type="button" class="button" id="gwp_fix_featured">Perbaiki featured image lama</button>
							<button type="button" class="button-link" id="gwp_fix_featured_stop" hidden>Berhenti</button>
							<span id="gwp_fix_featured_status" style="margin-left:8px"></span></p>
						<p class="description">Memeriksa semua artikel (terbaru dulu) dan membuatkan kanvas untuk featured image yang kecil. Berjalan bertahap; biarkan halaman ini terbuka sampai selesai. Aman diulang: yang sudah diperbaiki dilewati.</p>
						<ul id="gwp_fix_featured_log" style="max-height:180px;overflow:auto;margin:6px 0 0 18px;list-style:disc"></ul></td>
					</tr>
					<tr>
						<th scope="row">Nama &amp; alt gambar</th>
						<td><p>Gambar yang terlanjur bernama "Auto Draft", "gwigwi-image", atau "gambar" (judul, alt, maupun nama file) diganti judul artikelnya. Gambar baru diperbaiki otomatis saat artikel disimpan.</p>
						<p style="margin-top:8px"><button type="button" class="button" id="gwp_fix_names">Perbaiki nama &amp; alt gambar lama</button>
							<span id="gwp_fix_names_status" style="margin-left:8px"></span></p>
						<p class="description">Nama file ikut diganti (beserta semua ukurannya) dan URL gambar di isi artikel terkait diperbarui. Gambar yang dipakai artikel tanpa judul dilewati. Bila memakai CDN/plugin offload media yang tidak menyimpan file di server, hanya judul dan alt yang diperbaiki.</p></td>
					</tr>
					<?php if ( class_exists( 'GWP_Anime' ) && GWP_Anime::available() ) : ?>
					<tr>
						<th scope="row"><label for="gwp_anime_collage">Featured image listicle anime</label></th>
						<td>
							<select id="gwp_anime_collage" name="<?php echo esc_attr( $n ); ?>[anime_collage]">
								<?php foreach ( GWP_Collage::layouts() as $lk => $lv ) : ?>
									<option value="<?php echo esc_attr( $lk ); ?>" <?php selected( $o['anime_collage'] ?? 'auto', $lk ); ?>><?php echo esc_html( $lv ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">Kolase 1200×675 dari cover anime di artikel (Ide Artikel → Listicle anime), dibuat di server tanpa AI.<?php echo GWP_Collage::supported() ? '' : ' <strong>Server tidak mendukung GD, kolase tidak bisa dibuat.</strong>'; ?></p>
							<p><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[collage_banner]" value="1" <?php checked( ! empty( $o['collage_banner'] ) ); ?>> Banner judul artikel di kolase</label>
								&nbsp; Warna kotak judul <input type="color" name="<?php echo esc_attr( $n ); ?>[collage_color]" value="<?php echo esc_attr( $o['collage_color'] ?? '#e50012' ); ?>"></p>
							<p class="description">Font: <?php echo esc_html( basename( GWP_Collage::font() ) ); ?> (<?php echo class_exists( 'GWSC_Plugin' ) ? 'sama dengan template GwiGwi Social Card' : 'bawaan plugin'; ?>). Versi portrait 1080×1350 tanpa teks juga dibuat dan dipakai GwiGwi Social Card (v1.12+) sebagai foto postingan &amp; story.</p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="gwp_serper_key">API key Serper (Google Images)</label></th>
						<td>
							<input type="password" id="gwp_serper_key" name="<?php echo esc_attr( $n ); ?>[serper_api_key]" class="regular-text" autocomplete="new-password" placeholder="<?php echo ! empty( $o['serper_api_key'] ) ? esc_attr( 'Tersimpan (…' . substr( $o['serper_api_key'], -4 ) . ')' ) : ''; ?>">
							<?php if ( ! empty( $o['serper_api_key'] ) ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[serper_api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Untuk Google Images dan <strong>riset web</strong> (Ide Artikel, Content Planner, riset fakta) bila web search Claude tidak tersedia. Daftar di <a href="https://serper.dev/" target="_blank" rel="noopener">serper.dev</a> (2.500 kueri gratis), lalu salin API key dari dashboard. Satu pencarian = satu kredit.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_brave_key">Brave API key</label></th>
						<td>
							<input type="password" id="gwp_brave_key" name="<?php echo esc_attr( $n ); ?>[brave_api_key]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $o['brave_api_key'] ? esc_attr( 'Tersimpan (…' . substr( $o['brave_api_key'], -4 ) . ')' ) : 'BSA...'; ?>">
							<?php if ( $o['brave_api_key'] ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[brave_api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Untuk gambar Brave dan riset web (dipakai bila API key Serper kosong). Daftar di <a href="https://api-dashboard.search.brave.com/" target="_blank" rel="noopener">api-dashboard.search.brave.com</a> (ada kredit gratis bulanan).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_jina_key">API key Jina Reader <span class="description">(opsional)</span></label></th>
						<td>
							<input type="password" id="gwp_jina_key" name="<?php echo esc_attr( $n ); ?>[jina_api_key]" class="regular-text" autocomplete="new-password" placeholder="<?php echo ! empty( $o['jina_api_key'] ) ? esc_attr( 'Tersimpan (…' . substr( $o['jina_api_key'], -4 ) . ')' ) : 'jina_...'; ?>">
							<?php if ( ! empty( $o['jina_api_key'] ) ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[jina_api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Bila situs rilis (mis. PR TIMES) memblokir server, halaman dibuka lewat <a href="https://jina.ai/reader" target="_blank" rel="noopener">Jina Reader</a> (browser di server Jina), lalu Serper Scrape bila ada API key Serper, baru AI. Tanpa key tetap jalan dengan batas gratis ±20 halaman/menit; key gratis dari jina.ai menaikkan batasnya.</p>
						</td>
					</tr>
				</table>

				</div>
				<div class="gwp-tab" data-tab="gmail">
				<h2 id="gwp-inbox">Kotak Masuk Gmail</h2>
				<?php $gwp_key = GWP_Inbox::key(); $gwp_new = GWP_Inbox::count_new(); ?>
				<p>Press release berlabel tertentu di Gmail dikirim otomatis ke kotak "Kotak Masuk" di editor. Saat ini ada <strong><?php echo (int) $gwp_new; ?></strong> rilis yang belum diproses.</p>
				<p class="description">Batas per lampiran di hosting Anda: <strong><?php echo (int) GWP_Inbox::max_file_mb(); ?> MB</strong> (dari post_max_size <?php echo esc_html( ini_get( 'post_max_size' ) ); ?>). Lampiran lebih besar tetap tercatat di Kotak Masuk agar bisa diunggah manual. <strong>Jika Anda memakai skrip versi lama, salin ulang skrip di bawah.</strong></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gwp_inbox_label">Label Gmail</label></th>
						<td><input type="text" id="gwp_inbox_label" name="<?php echo esc_attr( $n ); ?>[inbox_label]" value="<?php echo esc_attr( $o['inbox_label'] ); ?>" class="large-text" placeholder="Press Release, Undangan Event, Review Unit">
						<p class="description"><strong>Bisa lebih dari satu, pisahkan dengan koma.</strong> Setiap label tampil sebagai badge berwarna di Kotak Masuk.</p>
						<p class="description">Harus sama persis dengan nama label di Gmail. Jika diubah, salin ulang skrip di bawah.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_inbox_days">Rentang waktu</label></th>
						<td><input type="number" min="1" max="30" id="gwp_inbox_days" name="<?php echo esc_attr( $n ); ?>[inbox_days]" value="<?php echo esc_attr( $o['inbox_days'] ); ?>" class="small-text"> hari terakhir
						<p class="description">Hanya email yang diterima di Gmail dalam rentang ini yang dikirim &amp; ditampilkan. Rilis lebih lama otomatis kedaluwarsa dan lampirannya dihapus. Jika diubah, salin ulang skrip.</p></td>
					</tr>
					<tr>
						<th scope="row">Penyimpanan sementara</th>
						<td><?php $gwp_use = GWP_Inbox::storage_usage(); ?>
							<strong><?php echo esc_html( $gwp_use['bytes'] ? size_format( $gwp_use['bytes'], 1 ) : '0 B' ); ?></strong> (<?php echo (int) $gwp_use['files']; ?> file lampiran rilis yang belum diproses)
							<p class="description">Lampiran dihapus otomatis saat rilis diproses (artikel disimpan), diabaikan, atau melewati rentang waktu di atas. Catatan rilis dihapus total setelah 30 hari. Gambar yang Anda pakai di artikel tersimpan permanen di Media Library seperti gambar biasa.</p></td>
					</tr>
					<tr>
						<th scope="row">Alamat penerima</th>
						<td><code><?php echo esc_html( GWP_Inbox::endpoint() ); ?></code></td>
					</tr>
					<tr>
						<th scope="row">Kunci rahasia</th>
						<td><code id="gwp_key_view">••••••••••••<?php echo esc_html( substr( $gwp_key, -6 ) ); ?></code>
							<label style="margin-left:12px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[inbox_key_new]" value="1"> Buat kunci baru (skrip lama berhenti bekerja)</label>
							<p class="description">Kunci sudah tertanam di skrip. Jangan bagikan skrip ini ke orang lain.</p></td>
					</tr>
					<tr>
						<th scope="row">Skrip Google Apps Script</th>
						<td>
							<textarea id="gwp_script" readonly rows="12" class="large-text code" style="font-size:12px"><?php echo esc_textarea( self::apps_script() ); ?></textarea>
							<p><button type="button" class="button button-primary" id="gwp_copy_script">Salin skrip</button> <span id="gwp_copy_ok" class="description"></span></p>
							<details>
								<summary><strong>Cara memasang (±5 menit)</strong></summary>
								<ol>
									<li>Di Gmail, buat label <strong><?php echo esc_html( $o['inbox_label'] ); ?></strong> dan filter yang memberi label itu ke email terkait (Setelan → Filter dan Alamat yang Diblokir → Buat filter baru → Terapkan label).</li>
									<li>Buka <a href="https://script.google.com/home/projects/create" target="_blank" rel="noopener">script.google.com</a> dengan akun Gmail yang sama → proyek baru → hapus isi editor → tempel skrip ini → simpan (ikon disket), beri nama misalnya "<?php echo esc_html( self::brand() ); ?> PR".</li>
									<li>Pilih fungsi <code>tesKoneksi</code> di toolbar → <strong>Run</strong> → izinkan akses (Advanced → Go to <em>nama proyek Anda</em> → Allow). Izin Google Drive diperlukan untuk mengonversi lampiran .doc lama menjadi .docx (file sementara langsung dihapus). Log harus menampilkan <code>200 … berhasil</code>.</li>
									<li>Pilih fungsi <code>pasangJadwal</code> → <strong>Run</strong>. Selesai: skrip berjalan otomatis tiap 15 menit.</li>
								</ol>
							</details>
						</td>
					</tr>
				</table>

				</div>
				<div class="gwp-tab" data-tab="youtube">
				<h2 id="gwp-youtube">Sumber YouTube</h2>
				<p>Video baru di channel YouTube dibuatkan <strong>draft artikel otomatis</strong>: <?php echo 'gemini' === GWP_YouTube::read_mode() ? 'Gemini "menonton" videonya' : 'caption (subtitle) video dibaca dan disusun jadi catatan oleh AI utama'; ?>, lalu penulis AI (<?php echo esc_html( 'claude' === $o['provider'] ? 'Claude' : 'Gemini' ); ?>) menulis artikel lengkap dengan embed video, kategori, tag, focus keyword Yoast, dan thumbnail sebagai featured image. Draft tidak pernah terbit otomatis.</p>
				<?php if ( ! $o['api_key'] && 'caption' !== GWP_YouTube::read_mode() ) : ?>
					<div class="notice notice-warning inline"><p>Cara membaca video yang dipilih memakai <strong>Gemini</strong>, tetapi API key Gemini belum diisi. Pilih <em>Caption YouTube</em> atau isi API key Gemini.</p></div>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Aktifkan</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[yt_enabled]" value="1" <?php checked( $o['yt_enabled'] ); ?>> Cek video baru otomatis setiap jam</label></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_yt_channel">Link channel</label></th>
						<td><input type="text" id="gwp_yt_channel" name="<?php echo esc_attr( $n ); ?>[yt_channel]" value="<?php echo esc_attr( $o['yt_channel'] ); ?>" class="regular-text" placeholder="https://www.youtube.com/gwigwicom">
							<?php if ( $o['yt_channel_id'] ) : ?>
								<p class="description">✓ Channel ID: <code><?php echo esc_html( $o['yt_channel_id'] ); ?></code> · <a href="<?php echo esc_url( GWP_YouTube::feed_url() ); ?>" target="_blank" rel="noopener">RSS</a></p>
							<?php elseif ( $o['yt_channel'] ) : ?>
								<p class="description" style="color:#b32d2e">Channel ID belum ditemukan. Tempel channel ID (diawali <code>UC</code>) dari YouTube Studio → Setelan → Channel → Setelan lanjutan.</p>
							<?php else : ?>
								<p class="description">Link channel, @handle, atau channel ID (diawali <code>UC</code>).</p>
							<?php endif; ?></td>
					</tr>
					<tr>
						<th scope="row">Cara membaca video</th>
						<td>
							<?php self::select( $n . '[yt_read]', GWP_YouTube::read_mode(), array( 'caption' => 'Caption YouTube — disarankan', 'caption_gemini' => 'Caption YouTube; bila tidak ada, Gemini menonton video', 'gemini' => 'Gemini menonton video (cara lama)' ) ); ?>
							<p class="description"><strong>Caption YouTube:</strong> plugin mengambil caption video (buatan sendiri atau otomatis YouTube, bahasa situs diutamakan), lalu AI utama (<?php echo esc_html( 'claude' === $o['provider'] ? 'Claude' : 'Gemini' ); ?>) menyusunnya jadi catatan dan membetulkan salah eja nama produk dengan bantuan judul &amp; deskripsi. Murah dan tidak butuh Gemini. Teks yang hanya tampil di layar (tanpa diucapkan) tidak terbaca, jadi tulis spesifikasi/harga penting di deskripsi video. Caption otomatis video baru belum ada beberapa saat setelah unggah: plugin mengecek lagi tiap jam (maks. 6 kali).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_supadata_key">API key Supadata <span class="description">(opsional)</span></label></th>
						<td><input type="password" id="gwp_supadata_key" name="<?php echo esc_attr( $n ); ?>[supadata_api_key]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $o['supadata_api_key'] ? esc_attr( '••••••••' . substr( $o['supadata_api_key'], -4 ) ) : 'Kosong = hanya dari YouTube langsung'; ?>">
							<?php if ( $o['supadata_api_key'] ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[supadata_api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Cadangan bila YouTube menolak server (IP VPS kadang diminta "login / bukan bot"). Caption diambil lewat <a href="https://supadata.ai" target="_blank" rel="noopener">Supadata</a> (ada kuota gratis); hanya caption yang sudah ada, tanpa transkrip AI berbayar. Ikut tersinkron antar situs.</p></td>
					</tr>
					<tr>
						<th scope="row">Opsi</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[yt_shorts]" value="1" <?php checked( $o['yt_shorts'] ); ?>> Video <strong>Shorts</strong> juga dibuatkan artikel (versi ringkas)</label><br>
							<label>Mode hemat video <?php self::select( $n . '[yt_fps]', (string) (float) $o['yt_fps'], array( '1' => 'Standar (1 frame/detik)', '0.5' => 'Hemat (1 frame/2 detik) — disarankan', '0.25' => 'Sangat hemat (1 frame/4 detik)' ) ); ?></label>
							<span class="description">Hanya bila Gemini dipakai. Suara tetap didengar utuh; hanya gambar yang dicuplik lebih jarang. Hemat ±35%, sangat hemat ±50% token video.</span><br>
							<label>Panjang artikel video biasa <?php self::select( $n . '[yt_length]', $o['yt_length'], array( 'pendek' => 'Pendek (350–450 kata)', 'sedang' => 'Sedang (600–800 kata)', 'panjang' => 'Panjang (1000–1300 kata)' ) ); ?></label><br>
							<label>Penulis draft <?php wp_dropdown_users( array( 'name' => $n . '[yt_author]', 'selected' => (int) $o['yt_author'] ? (int) $o['yt_author'] : get_current_user_id(), 'capability' => array( 'edit_posts' ) ) ); ?></label>
							<p class="description">Bahasa, gaya tulisan, dan baris sumber mengikuti tab Tulisan &amp; Perilaku.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Format post</th>
						<td>
							<?php $gwp_detect = GWP_YouTube::embed_key( true ); ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[yt_format_video]" value="1" <?php checked( $o['yt_format_video'] ); ?>> Jadikan format <strong>Video</strong> dan isi kolom <strong>Video/Audio Embed</strong> tema dengan kode embed YouTube</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[yt_body_embed]" value="1" <?php checked( $o['yt_body_embed'] ); ?>> Sematkan video juga di awal isi artikel (biasanya tidak perlu, agar video tidak tampil dua kali)</label>
							<p style="margin-top:8px"><label>Nama custom field kolom embed <input type="text" name="<?php echo esc_attr( $n ); ?>[yt_embed_key]" value="<?php echo esc_attr( $o['yt_embed_key'] ); ?>" class="regular-text code" placeholder="<?php echo esc_attr( $gwp_detect ? $gwp_detect : 'mvp_video_embed' ); ?>"></label></p>
							<p class="description">Kosongkan = otomatis. <?php
							echo $gwp_detect
								? 'Terdeteksi dari artikel video yang sudah ada: <code>' . esc_html( $gwp_detect ) . '</code>.'
								: 'Belum terdeteksi dari artikel lama; dipakai <code>mvp_video_embed</code> (tema MVP/Zox News).';
							?> Jika video tidak muncul di kolom Video/Audio Embed, buka artikel video lama → Screen Options → centang <em>Custom Fields</em> untuk melihat nama field-nya.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_yt_backlog">Video lama</label></th>
						<td><input type="number" min="1" max="30" id="gwp_yt_backlog" name="<?php echo esc_attr( $n ); ?>[yt_backlog]" value="<?php echo esc_attr( $o['yt_backlog'] ); ?>" class="small-text"> video di kotak masuk
							<p class="description">Video lama yang belum punya artikel ditampilkan di kotak masuk (Dashboard &amp; tab ini) untuk Anda proses dengan <strong>Buat draft</strong> atau <strong>Abaikan</strong>. Setiap ada yang keluar, plugin mengisi lagi dengan video lebih lama berikutnya. Video baru tetap dibuatkan draft otomatis.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_yt_api_key">API key YouTube Data</label></th>
						<td><input type="password" id="gwp_yt_api_key" name="<?php echo esc_attr( $n ); ?>[yt_api_key]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $o['yt_api_key'] ? esc_attr( '••••••••' . substr( $o['yt_api_key'], -4 ) ) : 'Kosong = coba pakai API key Gemini'; ?>">
							<?php if ( $o['yt_api_key'] ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[yt_api_key_clear]" value="1"> Hapus key</label>
							<?php endif; ?>
							<p class="description">Dibutuhkan untuk mengecek video <strong>lebih lama dari 15 video terakhir</strong> (RSS hanya memuat 15). Gratis: buka <a href="https://console.cloud.google.com/apis/library/youtube.googleapis.com" target="_blank" rel="noopener">YouTube Data API v3</a> di project Google yang sama dengan API key Gemini → <strong>Enable</strong>. Setelah itu key Gemini biasanya langsung bisa dipakai (kosongkan kolom ini). Jika key Gemini Anda dibatasi, buat key baru di APIs &amp; Services → Credentials dan tempel di sini.</p></td>
					</tr>
					<?php if ( $o['yt_channel_id'] ) : ?>
					<tr>
						<th scope="row">Kotak masuk video</th>
						<td>
							<?php $gwp_last = get_option( 'gwp_yt_last_check' ); ?>
							<p><button type="button" class="button" id="gwp_yt_check">↻ Cek sekarang</button>
								<span id="gwp_yt_msg" class="description"><?php
								if ( $gwp_last ) {
									echo esc_html( 'Terakhir dicek ' . wp_date( 'j M H:i', $gwp_last['time'] ) . ( $gwp_last['error'] ? ' — ' . $gwp_last['error'] : '' ) );
								}
								?></span></p>
							<div id="gwp_yt_list" data-rows="<?php echo esc_attr( wp_json_encode( GWP_YouTube::ui_rows() ) ); ?>"></div>
							<p class="description">Satu video butuh ±1–3 menit. Video harus <strong>Publik</strong>.<br>
							Situs di balik cache (Cloudflare) dengan sedikit pengunjung sebaiknya memakai cron server agar pengecekan tepat waktu, misalnya di CyberPanel → Cron Jobs tiap 15 menit: <code>wget -q -O /dev/null "<?php echo esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?>"</code></p>
						</td>
					</tr>
					<?php endif; ?>
				</table>

				</div>
				<div class="gwp-tab" data-tab="rss">
				<h2>Sumber RSS</h2>
				<p>Plugin memeriksa feed RSS <strong>setiap jam</strong>. Item yang cocok dengan kata kunci/kategori masuk ke <strong>Kotak Masuk</strong> (editor &amp; Dashboard) dengan badge sesuai label feed. Saat diproses, halaman aslinya diambil utuh (teks, gambar, video). Hanya item <?php echo (int) GWP_Inbox::days(); ?> hari terakhir yang diambil.</p>
				<input type="hidden" name="<?php echo esc_attr( $n ); ?>[rss_present]" value="1">
				<p><strong>Terjemahan judul asing</strong> (Jepang/Korea/Mandarin → Inggris, memakai AI):
					<select name="<?php echo esc_attr( $n ); ?>[rss_tr_mode]">
						<option value="open" <?php selected( $o['rss_tr_mode'], 'open' ); ?>>Saat halaman Kotak Masuk plugin dibuka (disarankan)</option>
						<option value="manual" <?php selected( $o['rss_tr_mode'], 'manual' ); ?>>Manual — klik "Terjemahkan" bila perlu</option>
						<option value="auto" <?php selected( $o['rss_tr_mode'], 'auto' ); ?>>Otomatis di latar belakang setelah RSS ditarik</option>
					</select>
					<br><span class="description">Menarik RSS tidak memakai AI. Biaya AI hanya untuk terjemahan judul: "Saat dibuka" hanya menerjemahkan bila halaman Kotak Masuk plugin dibuka (widget di Dashboard WordPress tidak ikut menerjemahkan, ada tombol Terjemahkan); "Manual" hanya bila Anda klik.</span></p>
				<table class="widefat gwp-rss-table" id="gwp_rss_table">
					<thead><tr><th style="width:24px">Aktif</th><th>Feed</th><th>Saringan</th><th style="width:90px"></th></tr></thead>
					<tbody>
					<?php
					$gwp_feeds = is_array( $o['rss_feeds'] ) ? $o['rss_feeds'] : array();
					foreach ( $gwp_feeds as $gwp_i => $gwp_f ) {
						self::rss_row( $n, $gwp_i, $gwp_f, GWP_Rss::status_text( GWP_Rss::status( $gwp_f['id'] ) ) );
					}
					?>
					</tbody>
				</table>
				<template id="gwp_rss_tpl"><?php self::rss_row( $n, '__I__', array(), 'Belum dicek. Simpan pengaturan, atau klik Cek untuk mencoba.' ); ?></template>
				<p style="margin-top:10px">
					<button type="button" class="button" id="gwp_rss_add">＋ Tambah feed</button>
					<span class="gwp-rss-presets">Contoh siap pakai:
						<button type="button" class="button-link gwp-rss-preset" data-name="PR TIMES Entertainment" data-label="PR TIMES" data-url="https://prtimes.jp/entertainment/" data-include="アニメ, 漫画, マンガ, コミック, 劇場版, 声優, 原作, ライトノベル" data-exclude="求人, 採用">PR TIMES Entertainment (Jepang)</button> ·
						<button type="button" class="button-link gwp-rss-preset" data-name="PR TIMES Gourmet" data-label="PR TIMES" data-url="https://prtimes.jp/gourmet/" data-include="期間限定, 季節限定, 新発売, 新メニュー, コラボ, オープン" data-exclude="求人, 採用">PR TIMES Gourmet (kuliner Jepang)</button> ·
						<button type="button" class="button-link gwp-rss-preset" data-name="PR TIMES Lifestyle" data-label="PR TIMES" data-url="https://prtimes.jp/lifestyle/" data-include="ホテル, 旅館, 観光, 旅行, 開業, 桜, 紅葉, イルミネーション, 花火, 祭り, インバウンド" data-exclude="求人, 採用">PR TIMES Lifestyle (travel &amp; event Jepang)</button> ·
						<button type="button" class="button-link gwp-rss-preset" data-name="ANN Press Release" data-label="ANN PR" data-url="https://www.animenewsnetwork.com/press-release/rss.xml?ann-edition=us" data-include="" data-exclude="">ANN Press Release</button> ·
						<button type="button" class="button-link gwp-rss-preset" data-name="Anime News Network" data-label="ANN" data-url="https://www.animenewsnetwork.com/all/rss.xml?ann-edition=us" data-include="anime, manga, film" data-exclude="">ANN semua berita</button>
					</span>
				</p>
				<details class="gwp-rss-bulk" id="gwp_rss_bulk">
					<summary><strong>Impor / ekspor massal</strong> — tambahkan banyak feed sekaligus, atau salin daftar feed ke website lain</summary>
					<p><strong>Paket siap pakai:</strong>
						<?php foreach ( GWP_Rss::packs() as $gwp_pk => $gwp_pack ) : ?>
							<button type="button" class="button gwp-rss-pack" data-pack="<?php echo esc_attr( $gwp_pk ); ?>"><?php echo esc_html( $gwp_pack['title'] . ' (' . count( $gwp_pack['feeds'] ) . ' feed)' ); ?></button>
						<?php endforeach; ?>
					</p>
					<p class="description">Atau tempel daftar sendiri — satu feed per baris: <code>Nama | URL | Label | kata kunci | kecualikan | kategori</code> (hanya URL juga boleh; baris diawali <code>#</code> diabaikan), atau JSON hasil <em>Ekspor</em> dari website lain.</p>
					<textarea id="gwp_rss_bulk_text" rows="7" class="large-text code" placeholder="Newswire Korea – Musik | https://api.newswire.co.kr/rss/industry/1205 | Newswire | 컴백, 앨범, 콘서트 | 채용&#10;https://www.soompi.com/feed"></textarea>
					<p>
						<button type="button" class="button button-primary" id="gwp_rss_import">Impor &amp; simpan</button>
						<label style="margin:0 10px"><input type="checkbox" id="gwp_rss_replace"> Ganti semua feed yang ada</label>
						<label class="button" style="cursor:pointer">Muat file (.json/.txt)<input type="file" id="gwp_rss_file" accept=".json,.txt,.csv,text/plain,application/json" style="display:none"></label>
						<button type="button" class="button" id="gwp_rss_export">Ekspor daftar sekarang</button>
						<button type="button" class="button" id="gwp_rss_download">Unduh .json</button>
						<span id="gwp_rss_bulk_status" style="margin-left:6px"></span>
					</p>
				</details>
				<p class="description">
					<strong>URL feed:</strong> alamat RSS/Atom; boleh juga alamat halaman biasa, plugin mencari feed-nya otomatis. Bila halaman tidak punya RSS (mis. kategori PR TIMES seperti <code>https://prtimes.jp/entertainment/</code>), daftar rilis dibaca langsung dari halamannya; saringan kata kunci lalu hanya memeriksa judul.<br>
					<strong>Kata kunci:</strong> pisahkan dengan koma; item masuk bila judul/isi/kategori memuat <em>salah satu</em> kata (bahasa Jepang juga bisa). Kosong = semua item.<br>
					<strong>Kategori:</strong> hanya item dengan kategori feed yang memuat salah satu kata ini. <strong>Kecualikan:</strong> item yang memuat kata ini dibuang.<br>
					Klik <strong>Cek</strong> untuk mencoba feed sekarang (item yang cocok langsung masuk Kotak Masuk). Jangan lupa <strong>Simpan pengaturan</strong>.
				</p>
				<p class="description">Judul berbahasa Jepang/Korea/Mandarin diterjemahkan otomatis ke bahasa Inggris di Kotak Masuk; artikel tetap ditulis dalam bahasa pilihan Anda.
				<?php
				$gwp_tr = get_option( 'gwp_rss_tr_status' );
				if ( $gwp_tr ) {
					echo '<br>Terjemahan terakhir: ' . esc_html( wp_date( 'j M H:i', $gwp_tr['time'] ) . ' — ' . $gwp_tr['done'] . ' dari ' . $gwp_tr['todo'] . ' judul' ) . ( $gwp_tr['error'] ? ' <span style="color:#b32d2e">(' . esc_html( $gwp_tr['error'] ) . ')</span>' : '' );
				}
				$gwp_rf = get_option( 'gwp_rss_refilter' );
				if ( $gwp_rf && time() - $gwp_rf['time'] < HOUR_IN_SECONDS ) {
					echo '<br>' . esc_html( $gwp_rf['removed'] . ' item yang tidak cocok dengan saringan baru dihapus dari Kotak Masuk.' );
				}
				?></p>
				</div>
				<div class="gwp-tab" data-tab="tulisan">
				<h2>Perilaku</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Opsi</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[opinion_ai]" value="1" <?php checked( $o['opinion_ai'] ); ?>> AI menulis bagian <strong><?php echo esc_html( self::opinion_auto() ? 'analisis penutup' : '"' . self::opinion_heading() . '"' ); ?></strong> (analisis redaksi, tanpa klaim pernah mencoba) bila kolom opini dikosongkan</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[credit_source]" value="1" <?php checked( $o['credit_source'] ); ?>> Tambahkan baris sumber di akhir artikel</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[opinion_slots]" value="1" <?php checked( $o['opinion_slots'] ); ?>> Sisipkan penanda <code>[TAMBAHKAN: …]</code> untuk hands-on/foto yang harus diisi penulis</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[auto_draft]" value="1" <?php checked( $o['auto_draft'] ); ?>> Otomatis klik "Simpan Draft" setelah hasil masuk ke editor</label>
						</td>
					</tr>
					<tr>
						<th scope="row">SEO &amp; AI Search</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[key_facts]" value="1" <?php checked( $o['key_facts'] ); ?>> Tulis bagian <strong>Info Penting</strong> (butir tanggal, harga, platform, dll.) bila sumber punya minimal 3 fakta keras</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[video_schema]" value="1" <?php checked( $o['video_schema'] ); ?>> Tambahkan schema <strong>VideoObject</strong> untuk video YouTube di artikel (dilewati bila Rank Math/Yoast sudah membuatnya)</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[author_box]" value="1" <?php checked( $o['author_box'] ); ?>> Tampilkan <strong>kotak penulis</strong> di akhir artikel (nama, foto, bio dari Profil pengguna)</label>
							<p class="description">Paragraf pembuka answer-first dan subjudul yang bisa dikutip terpisah selalu aktif. Kotak penulis hanya muncul bila Biographical Info di Profil penulis terisi; matikan bila tema Anda sudah punya kotak penulis.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Parafrase otomatis</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[inbox_auto_paraphrase]" value="1" <?php checked( ! empty( $o['inbox_auto_paraphrase'] ) ); ?>> Saat rilis dibuka dari Kotak Masuk (tombol ✎ / Proses rilis), langsung parafrase begitu sumber selesai dibaca</label>
						<p class="description">Tidak perlu klik "Parafrase &amp; isi editor". Bila halaman sumber gagal dibuka (hanya ringkasan feed), parafrase ditunda agar Anda bisa klik Coba lagi dulu.</p></td>
					</tr>
					<tr>
						<th scope="row">Masukkan Antrian</th>
						<td>
							Terbit acak antara <input type="number" min="1" name="<?php echo esc_attr( $n ); ?>[queue_min]" value="<?php echo esc_attr( $o['queue_min'] ); ?>" class="small-text"> menit
							sampai <input type="number" min="5" name="<?php echo esc_attr( $n ); ?>[queue_max]" value="<?php echo esc_attr( $o['queue_max'] ); ?>" class="small-text"> menit ke depan,
							jarak minimal <input type="number" min="0" name="<?php echo esc_attr( $n ); ?>[queue_gap]" value="<?php echo esc_attr( $o['queue_gap'] ); ?>" class="small-text"> menit antarartikel terjadwal.
							<p style="margin-top:6px">Jam tenang (tidak terbit) <input type="text" name="<?php echo esc_attr( $n ); ?>[queue_quiet]" value="<?php echo esc_attr( $o['queue_quiet'] ); ?>" placeholder="mis. 00-06" style="width:7em"> <span class="description">zona waktu situs; kosong = 24 jam.</span></p>
							<p class="description">Tombol <strong>Masukkan Antrian</strong> ada di kotak Publish editor, dan sebagai bulk action di daftar Posts (untuk banyak draft sekaligus). Waktu acak selalu <strong>di hari yang sama</strong> (paling lambat 23:59, zona waktu situs); bila hari ini padat, dipilih menit yang paling jauh dari artikel terjadwal lain. Bila sisa waktu hari ini sudah habis, artikel tidak dijadwalkan dan Anda diberi tahu. Embargo rilis selalu dihormati. 240 menit = 4 jam.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_chunk">Batas chunking</label></th>
						<td><input type="number" id="gwp_chunk" name="<?php echo esc_attr( $n ); ?>[chunk_threshold]" value="<?php echo esc_attr( $o['chunk_threshold'] ); ?>" class="small-text" style="width:7em"> karakter. <span class="description">Dokumen lebih panjang dari ini diringkas per bagian dulu, baru ditulis ulang.</span></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_max">Ukuran file maks.</label></th>
						<td><input type="number" id="gwp_max" name="<?php echo esc_attr( $n ); ?>[max_file_mb]" value="<?php echo esc_attr( $o['max_file_mb'] ); ?>" class="small-text"> MB</td>
					</tr>
				</table>

				<h2 id="gwp-tgl-diperbarui">Tanggal diperbarui</h2>
				<p class="description">Label kecil di atas isi artikel panduan/event yang isinya diperbarui setelah terbit, mis. <code><?php echo esc_html( ( $o['updated_text'] ?? 'Diperbarui:' ) . ' ' . wp_date( 'j F Y' ) ); ?></code>. Hanya di halaman artikel (single post), bila tanggal modifikasi minimal 24 jam setelah tanggal terbit. Tidak tampil di feed RSS, AMP, atau excerpt. Schema <code>dateModified</code> tetap diurus Yoast/Rank Math. Bulan mengikuti bahasa situs.</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Aktifkan</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[updated_label]" value="1" <?php checked( ! empty( $o['updated_label'] ) ); ?>> Tampilkan tanggal diperbarui</label></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_upd_text">Teks label</label></th>
						<td><input type="text" id="gwp_upd_text" name="<?php echo esc_attr( $n ); ?>[updated_text]" value="<?php echo esc_attr( $o['updated_text'] ?? 'Diperbarui:' ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_upd_tags">Slug tag</label></th>
						<td><textarea id="gwp_upd_tags" name="<?php echo esc_attr( $n ); ?>[updated_tags]" rows="4" class="regular-text code"><?php echo esc_textarea( $o['updated_tags'] ?? '' ); ?></textarea>
						<p class="description">Satu slug per baris.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_upd_cats">Slug kategori</label></th>
						<td><textarea id="gwp_upd_cats" name="<?php echo esc_attr( $n ); ?>[updated_cats]" rows="3" class="regular-text code"><?php echo esc_textarea( $o['updated_cats'] ?? '' ); ?></textarea>
						<p class="description">Satu slug per baris. Kosong = tidak memakai kategori.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="gwp_upd_kw">Kata kunci judul</label></th>
						<td><textarea id="gwp_upd_kw" name="<?php echo esc_attr( $n ); ?>[updated_keywords]" rows="4" class="regular-text"><?php echo esc_textarea( $o['updated_keywords'] ?? '' ); ?></textarea>
						<p class="description">Satu kata kunci per baris; cocok bila judul memuatnya sebagai kata utuh (huruf besar/kecil diabaikan). Artikel dianggap panduan/event bila cocok dengan tag, kategori, <em>atau</em> kata kunci judul.</p></td>
					</tr>
				</table>
				</div>
				<div class="gwp-submit"><?php submit_button( 'Simpan pengaturan' ); ?></div>
			</form>

			<div class="gwp-tab" data-tab="pembaruan"><?php GWP_Updater::render_tab(); ?></div>

			<div class="gwp-tab" data-tab="riwayat">
				<h2>Riwayat file</h2>
				<?php self::render_history(); ?>
			</div>
		</div>
		<style>
			.gwp-tabs { margin-bottom:0; }
			.gwp-tab { display:none; padding-top:6px; }
			.gwp-tab.is-active { display:block; }
			.gwp-tab > h2:first-child { margin-top:18px; }
			.gwp-tab-count { display:inline-block; background:#d63638; color:#fff; border-radius:9px; font-size:11px; line-height:17px; padding:0 6px; margin-left:3px; vertical-align:1px; }
			.gwp-tab-dot { display:inline-block; width:8px; height:8px; border-radius:50%; background:#00a32a; margin-left:4px; vertical-align:1px; }
			.gwp-submit.is-hidden { display:none; }
			.gwp-rss-table td { vertical-align:top; }
			.gwp-rss-table td label { display:block; margin-bottom:4px; }
			.gwp-rss-table input, .gwp-rss-table textarea { margin-bottom:4px; }
			.gwp-rss-presets { margin-left:10px; }
			.gwp-rss-bulk { margin:12px 0; padding:8px 12px; background:#f6f7f7; border:1px solid #dcdcde; border-radius:4px; }
			.gwp-rss-bulk summary { cursor:pointer; }
			.gwp-rss-pack { margin:0 4px 4px 0 !important; }
		</style>
		<?php
	}

	private static function select( $name, $current, $choices ) {
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( $choices as $v => $label ) {
			echo '<option value="' . esc_attr( $v ) . '" ' . selected( $current, $v, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
	}

	/** Skrip Google Apps Script yang sudah terisi URL situs, kunci, dan label. */
	/** Satu baris tabel feed RSS. */
	private static function rss_row( $n, $i, $f, $status ) {
		$f = array_merge( array( 'id' => '', 'name' => '', 'url' => '', 'label' => '', 'include' => '', 'exclude' => '', 'cats' => '', 'enabled' => 1 ), (array) $f );
		$b = $n . '[rss][' . $i . ']';
		?>
		<tr class="gwp-rss-row">
			<td><input type="hidden" name="<?php echo esc_attr( $b ); ?>[id]" value="<?php echo esc_attr( $f['id'] ); ?>" class="gwp-rss-id">
				<input type="checkbox" name="<?php echo esc_attr( $b ); ?>[enabled]" value="1" <?php checked( $f['enabled'] ); ?> class="gwp-rss-enabled"></td>
			<td>
				<input type="text" name="<?php echo esc_attr( $b ); ?>[name]" value="<?php echo esc_attr( $f['name'] ); ?>" placeholder="Nama sumber (mis. PR TIMES)" class="regular-text gwp-rss-name"><br>
				<input type="url" name="<?php echo esc_attr( $b ); ?>[url]" value="<?php echo esc_attr( $f['url'] ); ?>" placeholder="https://… URL feed RSS/Atom" class="large-text code gwp-rss-url"><br>
				<input type="text" name="<?php echo esc_attr( $b ); ?>[label]" value="<?php echo esc_attr( $f['label'] ); ?>" placeholder="Label badge di Kotak Masuk (kosong = nama)" class="regular-text gwp-rss-label">
				<p class="description gwp-rss-status"><?php echo esc_html( $status ); ?></p>
			</td>
			<td>
				<label>Kata kunci<br><textarea name="<?php echo esc_attr( $b ); ?>[include]" rows="2" class="large-text gwp-rss-include" placeholder="mis. anime, manga, アニメ"><?php echo esc_textarea( $f['include'] ); ?></textarea></label>
				<label>Kategori<br><input type="text" name="<?php echo esc_attr( $b ); ?>[cats]" value="<?php echo esc_attr( $f['cats'] ); ?>" class="large-text gwp-rss-cats" placeholder="opsional"></label>
				<label>Kecualikan<br><input type="text" name="<?php echo esc_attr( $b ); ?>[exclude]" value="<?php echo esc_attr( $f['exclude'] ); ?>" class="large-text gwp-rss-exclude" placeholder="opsional"></label>
			</td>
			<td><button type="button" class="button button-small gwp-rss-check">Cek</button><br><button type="button" class="button-link gwp-rss-del" style="color:#b32d2e;margin-top:6px">Hapus</button></td>
		</tr>
		<?php
	}

	public static function apps_script() {
		$url   = GWP_Inbox::endpoint();
		$key   = GWP_Inbox::key();
		$label = self::get( 'inbox_label' );
		$js    = <<<'JS'
/**
 * __NAME__ — kirim press release dari Gmail ke Kotak Masuk WordPress.
 * Jalankan "tesKoneksi", lalu "pasangJadwal" (sekali saja). Setelah itu otomatis tiap 15 menit.
 * Versi skrip: 5
 */
const CONFIG = {
  URL: '__URL__',
  KEY: '__KEY__',
  LABELS: __LABELS__,          // label Gmail yang dipantau (bisa lebih dari satu)
  HARI: __DAYS__,               // hanya email N hari terakhir
  LABEL_OK: 'PR-Terkirim',      // diberikan setelah berhasil dikirim
  LABEL_GAGAL: 'PR-Gagal',      // diberikan bila gagal (lihat menu Executions)
  MAX_FILE_MB: __MAXMB__,       // batas per lampiran (mengikuti batas upload hosting Anda)
  MIN_IMAGE_KB: 40,             // gambar lebih kecil dari ini (logo/ikon) dilewati
};

const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

function kirimPressRelease() {
  const ok = labelOf_(CONFIG.LABEL_OK), gagal = labelOf_(CONFIG.LABEL_GAGAL);
  const q = '(' + CONFIG.LABELS.map(function (l) { return 'label:"' + l + '"'; }).join(' OR ') + ') -label:"' + CONFIG.LABEL_OK + '" -label:"' + CONFIG.LABEL_GAGAL + '" newer_than:' + CONFIG.HARI + 'd';
  const threads = GmailApp.search(q, 0, 10);
  threads.forEach(function (t) {
    let sukses = true;
    // Label (filter) Gmail yang dimiliki percakapan ini, untuk badge di Kotak Masuk.
    const lbl = t.getLabels().map(function (x) { return x.getName(); }).filter(function (n) {
      return CONFIG.LABELS.some(function (l) { return l.toLowerCase() === n.toLowerCase(); });
    });
    t.getMessages().forEach(function (m) {
      if (m.isInTrash()) return;
      try { if (!kirimSatu_(m, lbl)) sukses = false; } catch (e) { sukses = false; console.error(m.getSubject() + ': ' + e); }
    });
    t.addLabel(sukses ? ok : gagal);
  });
  console.log(threads.length + ' percakapan diperiksa.');
}

function kirimSatu_(m, labels) {
  const id = m.getId();
  // 1) Metadata + isi email (teks & HTML, untuk mendeteksi link cloud, password, YouTube, gambar).
  const r = post_({
    message_id: id, subject: m.getSubject(), from: m.getFrom(), date: m.getDate().toISOString(),
    reply_to: m.getReplyTo(), rfc_message_id: m.getHeader('Message-ID'), labels: labels || [],
    body: m.getPlainBody().slice(0, 150000), body_html: m.getBody().slice(0, 500000),
  });
  if (r.code !== 200) { console.error('Gagal (' + r.code + ') "' + m.getSubject() + '": ' + r.text.slice(0, 300)); return false; }
  if (r.json && r.json.duplicate) return true;

  // 2) Lampiran satu per satu (termasuk gambar inline di badan email).
  const skipped = [];
  const atts = m.getAttachments({ includeInlineImages: true, includeAttachments: true });
  atts.forEach(function (a) {
    let name = a.getName() || 'lampiran';
    const ext = name.split('.').pop().toLowerCase();
    let blob = a.copyBlob();
    const isImg = /^(jpe?g|png|webp)$/.test(ext) || /^image\/(jpeg|png|webp)$/.test(a.getContentType());
    if (isImg && a.getSize() < CONFIG.MIN_IMAGE_KB * 1024) return; // logo/ikon tanda tangan
    if (ext === 'doc') {
      try { blob = docKeDocx_(blob, name); name = blob.getName(); }
      catch (e) { skipped.push({ name: name, reason: 'gagal konversi .doc: ' + e }); return; }
    } else if (!isImg && ext !== 'pdf' && ext !== 'docx') {
      if (!/\.(ics|vcf|p7s|asc|sig)$/i.test(name)) skipped.push({ name: name, reason: 'format ' + ext + ' tidak didukung' });
      return;
    }
    if (isImg && !/\.(jpe?g|png|webp)$/i.test(name)) name += '.' + a.getContentType().split('/')[1].replace('jpeg', 'jpg');
    if (blob.getBytes().length > CONFIG.MAX_FILE_MB * 1024 * 1024) {
      skipped.push({ name: name, reason: 'lebih dari ' + CONFIG.MAX_FILE_MB + ' MB (batas hosting)' }); return;
    }
    const ra = post_({ message_id: id, attachment: { name: name, data: Utilities.base64Encode(blob.getBytes()) } });
    if (ra.code !== 200) skipped.push({ name: name, reason: 'HTTP ' + ra.code });
  });
  if (skipped.length) post_({ message_id: id, skipped: skipped });
  return true;
}

/** Konversi .doc (Word lama) → .docx lewat Google Drive Anda; file sementara langsung dihapus. */
function docKeDocx_(blob, name) {
  const tmp = DriveApp.createFile(blob.setName(name));
  const auth = { Authorization: 'Bearer ' + ScriptApp.getOAuthToken() };
  try {
    const copy = JSON.parse(UrlFetchApp.fetch('https://www.googleapis.com/drive/v3/files/' + tmp.getId() + '/copy', {
      method: 'post', contentType: 'application/json', headers: auth,
      payload: JSON.stringify({ name: 'gwp-tmp', mimeType: 'application/vnd.google-apps.document' }),
    }).getContentText());
    try {
      return UrlFetchApp.fetch('https://www.googleapis.com/drive/v3/files/' + copy.id + '/export?mimeType=' + encodeURIComponent(DOCX), { headers: auth })
        .getBlob().setName(name.replace(/\.doc$/i, '') + '.docx');
    } finally { DriveApp.getFileById(copy.id).setTrashed(true); }
  } finally { tmp.setTrashed(true); }
}

function post_(obj) {
  const res = UrlFetchApp.fetch(CONFIG.URL, {
    method: 'post', contentType: 'application/json',
    headers: { 'X-GWP-Key': CONFIG.KEY }, payload: JSON.stringify(obj), muteHttpExceptions: true,
  });
  const text = res.getContentText();
  let json = null; try { json = JSON.parse(text); } catch (e) {}
  return { code: res.getResponseCode(), text: text, json: json };
}

function labelOf_(n) { return GmailApp.getUserLabelByName(n) || GmailApp.createLabel(n); }

/** Jalankan sekali untuk mengecek koneksi ke WordPress. */
function tesKoneksi() {
  const r = post_({ ping: true });
  console.log(r.code + ' ' + r.text);
}

/** Jalankan sekali untuk memasang jadwal otomatis tiap 15 menit. */
function pasangJadwal() {
  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (t.getHandlerFunction() === 'kirimPressRelease') ScriptApp.deleteTrigger(t);
  });
  ScriptApp.newTrigger('kirimPressRelease').timeBased().everyMinutes(15).create();
  kirimPressRelease();
  console.log('Jadwal terpasang: tiap 15 menit.');
}
JS;
		$labels_js = wp_json_encode( GWP_Inbox::labels(), JSON_UNESCAPED_UNICODE );
		return str_replace( array( '__URL__', '__KEY__', '__LABELS__', '__MAXMB__', '__DAYS__', '__NAME__' ), array( esc_url_raw( $url ), $key, $labels_js, (string) GWP_Inbox::max_file_mb(), (string) GWP_Inbox::days(), str_replace( '*/', '', self::menu_title() ) ), $js );
	}

	private static function render_history() {
		$hist = array_reverse( (array) get_option( 'gwp_history', array() ) );
		if ( ! $hist ) {
			echo '<p>Belum ada file yang diproses.</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Tanggal</th><th>File</th><th>Artikel</th></tr></thead><tbody>';
		foreach ( array_slice( $hist, 0, 50 ) as $h ) {
			$title = get_the_title( $h['post_id'] );
			$link  = get_edit_post_link( $h['post_id'] );
			echo '<tr><td>' . esc_html( wp_date( 'd M Y H:i', $h['time'] ) ) . '</td><td>' . esc_html( $h['file'] ) . '</td><td>';
			echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ? $title : '(tanpa judul)' ) . '</a> (' . esc_html( get_post_status( $h['post_id'] ) ) . ')' : '<em>dihapus</em>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
