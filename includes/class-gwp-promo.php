<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Soft selling di Ide Artikel: artikel edukatif yang menyebut satu layanan secara halus
 * (mis. Kailo Warehouse, gudang & fulfillment di Jayapura) plus satu ajakan lembut di akhir.
 * Profil layanan diisi di Pengaturan → Tulisan & Perilaku → Soft selling.
 */
class GWP_Promo {

	/** Contoh isian untuk tombol "Isi data Kailo Warehouse" di Pengaturan. */
	public static function kailo_preset() {
		return array(
			'promo_name'     => 'Kailo Warehouse',
			'promo_url'      => 'https://kailojayapura.com',
			'promo_wa'       => '6281212125248',
			'promo_audience' => 'Pemilik brand dan seller online di luar Papua yang ingin jualan ke Papua lebih cepat dan efisien, serta UMKM dan pebisnis di Jayapura yang butuh tempat menyimpan stok dan mengurus pengiriman pesanan.',
			'promo_desc'     => "Kailo Warehouse adalah jasa gudang dan fulfillment di Jayapura, Papua.\n- Menyimpan stok barang brand/seller di Jayapura, jadi pembeli di Papua tidak perlu menunggu kiriman dari Jawa.\n- Mengurus pesanan: terima order, ambil barang, kemas, dan kirim ke pembeli (pick, pack, ship).\n- Jam operasional Senin–Sabtu 09.00–17.00 WIT; batas pesanan masuk (cut-off) pukul 14.00 WIT.\n- Kerja sama resmi dengan perjanjian kerja sama (PKS).\n- Kontak: WhatsApp 0812-1212-5248, email thommy@kailojayapura.com.",
		);
	}

	public static function name() {
		return trim( (string) GWP_Settings::get( 'promo_name' ) );
	}

	/** Profil layanan sudah diisi (nama + deskripsi). */
	public static function available() {
		return '' !== self::name() && '' !== trim( (string) GWP_Settings::get( 'promo_desc' ) );
	}

	public static function default_on() {
		return self::available() && ! empty( GWP_Settings::get( 'promo_default' ) );
	}

	/** Nomor WhatsApp → format 62xxxx (kosong bila tidak diisi). */
	public static function wa_number( $raw = null ) {
		$d = preg_replace( '/\D+/', '', (string) ( null === $raw ? GWP_Settings::get( 'promo_wa' ) : $raw ) );
		if ( '' === $d ) {
			return '';
		}
		if ( 0 === strpos( $d, '0' ) ) {
			$d = '62' . substr( $d, 1 );
		} elseif ( 0 === strpos( $d, '8' ) ) {
			$d = '62' . $d;
		}
		return strlen( $d ) >= 9 ? $d : '';
	}

	public static function wa_url() {
		$n = self::wa_number();
		return $n ? 'https://wa.me/' . $n : '';
	}

	/** Link promosi yang boleh lolos dari pembersih link (anchor wajib memuat nama layanan). */
	public static function links() {
		$out = array();
		$url = esc_url_raw( (string) GWP_Settings::get( 'promo_url' ) );
		if ( $url ) {
			$out[] = array( 'title' => self::name(), 'url' => $url );
		}
		if ( self::wa_url() ) {
			$out[] = array( 'title' => self::name() . ' WhatsApp', 'url' => self::wa_url() );
		}
		return $out;
	}

	/** Profil layanan untuk brief AI. */
	public static function profile_text() {
		$o     = GWP_Settings::get();
		$lines = array( 'Nama layanan: ' . self::name() );
		if ( '' !== trim( (string) $o['promo_audience'] ) ) {
			$lines[] = 'Calon pelanggan: ' . trim( $o['promo_audience'] );
		}
		$lines[] = "Tentang layanan (HANYA klaim ini yang boleh dipakai):\n" . trim( (string) $o['promo_desc'] );
		foreach ( self::links() as $l ) {
			$lines[] = ( false !== strpos( $l['url'], 'wa.me' ) ? 'Link WhatsApp: ' : 'Link situs: ' ) . $l['url'];
		}
		return implode( "\n", $lines );
	}

	/** Aturan tambahan saat mencari ide. */
	public static function idea_rule() {
		return 'SOFT SELLING ' . self::name() . ': semua ide harus topik yang benar-benar dicari CALON PELANGGAN layanan di PROFIL LAYANAN (masalah, pertanyaan, panduan, perbandingan yang mereka ketik di Google) sehingga layanan bisa disebut secara alami sebagai salah satu solusi. '
			. 'Cari irisan antara niche situs dan kebutuhan calon pelanggan itu. Artikel tetap edukatif dan berguna walau pembaca tidak memakai layanan — BUKAN iklan: judul informatif tanpa nama layanan, tanpa kata "terbaik/termurah" untuk layanan. '
			. 'promo_hook: 1 kalimat tentang di bagian mana dan dengan alasan apa layanan disebut secara natural (mis. "saat membahas lamanya kiriman dari Jawa ke Jayapura, sebut opsi menyimpan stok di gudang Jayapura").';
	}

	/** Aturan tambahan saat menyusun outline. */
	public static function outline_rule( $hook = '' ) {
		return 'SOFT SELLING ' . self::name() . ': outline tetap edukatif dan netral (minimal 85% isi). Tambahkan TEPAT 1–2 poin yang diawali "[SOFT SELLING]" di section yang paling relevan dengan masalah yang diselesaikan layanan' . ( $hook ? ' (arah: ' . $hook . ')' : '' ) . ', dan satu poin "[SOFT SELLING] Ajakan lembut: …" di section terakhir/penutup. Gunakan hanya klaim dari PROFIL LAYANAN.';
	}

	/** Aturan tambahan saat menulis draft. */
	public static function draft_rules() {
		$links = self::links();
		$link  = $links
			? 'Di paragraf ajakan, tautkan layanan memakai URL persis dari PROFIL LAYANAN (' . implode( ' atau ', wp_list_pluck( $links, 'url' ) ) . ') dengan teks jangkar yang memuat "' . self::name() . '" (mis. <a href="URL">hubungi ' . self::name() . ' lewat WhatsApp</a>). Link ini satu-satunya link luar yang boleh ditulis, maksimal 2 link.'
			: 'Tidak ada link layanan: cukup sebut nama dan kontak yang ada di PROFIL LAYANAN.';
		return array(
			'SOFT SELLING ' . self::name() . ': artikel ini artikel edukatif dengan promosi halus. Minimal 85% isi adalah informasi netral yang berguna bagi pembaca walau mereka tidak memakai layanan. Ikuti poin [SOFT SELLING] di outline, tapi JANGAN menulis label "[SOFT SELLING]" di artikel.',
			'Sebut ' . self::name() . ' maksimal 3 kali di seluruh artikel: 1–2 kali di tengah, hanya di bagian yang membahas masalah yang memang diselesaikan layanan (sebagai salah satu opsi, kalimatnya mengalir dengan isi), lalu 1 paragraf ajakan lembut (2–3 kalimat) menjelang akhir sebelum FAQ/penutup — nada mengundang dan membantu, bukan memaksa; tanpa huruf kapital semua, tanpa tanda seru berlebihan, tanpa "promo terbatas".',
			'Hanya pakai klaim yang tertulis di PROFIL LAYANAN. DILARANG mengarang harga, diskon, testimoni, jumlah pelanggan, waktu kirim, jaminan, atau fitur lain. Jangan menjelekkan pesaing atau opsi lain; bandingkan dengan adil.',
			'Nama layanan tidak muncul di judul, excerpt, meta_description, maupun focus_keyword (artikel harus ranking karena isinya, bukan karena nama layanan). Tag tidak memuat nama layanan.',
			$link,
		);
	}

	/** Teks pengingat di brief draft. */
	public static function brief() {
		return "\nPROFIL LAYANAN (untuk soft selling):\n" . self::profile_text() . "\n";
	}
}
