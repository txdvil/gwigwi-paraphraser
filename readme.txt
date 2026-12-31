=== GwiGwi Paraphraser ===
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.71.1
License: GPLv2 or later

Upload PDF/DOCX di Classic Editor, parafrase dengan Google Gemini, lalu judul, konten, excerpt, tag, dan meta SEO terisi otomatis.

== Instalasi ==
1. Plugins → Add New → Upload Plugin → pilih gwigwi-paraphraser.zip → Activate.
2. Settings → GwiGwi Paraphraser → pilih penyedia (Gemini atau Claude) → isi API key-nya → Simpan.
   Gemini: https://aistudio.google.com/apikey  |  Claude: https://platform.claude.com/settings/keys (perlu saldo kredit API, terpisah dari langganan Claude)
3. Klik "Cek model tersedia" untuk memastikan nama model benar (default: gemini-3.8-flash).
4. Buka Posts → Add New. Kotak "GwiGwi Paraphraser" ada di sidebar kanan.

== Cara pakai ==
1. Pilih/seret file PDF atau DOCX.
2. Atur bahasa, gaya, panjang. Isi "Sumber" dan (sangat disarankan) "Opini / kesan saya".
3. Klik "Parafrase & isi editor".
4. Periksa hasil, isi semua penanda [TAMBAHKAN: …], cek fakta, lalu terbitkan.

== Kotak Masuk Gmail ==
Ikuti panduan di Settings → GwiGwi Paraphraser → Kotak Masuk Gmail. Lampiran disimpan di wp-content/uploads/gwp-inbox/ (folder acak, akses langsung diblokir lewat .htaccess). Jika server memakai Nginx, tambahkan:
  location ^~ /wp-content/uploads/gwp-inbox/ { deny all; }

== Catatan ==
* Hanya untuk Classic Editor. Post type default: post. Tambah post type lain lewat filter:
  add_filter( 'gwp_post_types', fn( $t ) => array_merge( $t, array( 'review' ) ) );
* File .doc (Word lama) tidak didukung; simpan ulang sebagai .docx.
* PDF hasil scan (tanpa teks) dikirim utuh ke Gemini. Ukurannya dibatasi oleh post_max_size server.
* Meta description & focus keyword disimpan ke Yoast SEO atau Rank Math bila salah satunya aktif.
* Ekstraksi teks berjalan di browser (pdf.js, mammoth.js). Yang dikirim ke server dan Gemini hanya teksnya.

== Lisensi pihak ketiga ==
* pdf.js 3.11.174 (Apache-2.0), lihat assets/vendor/LICENSE-pdfjs.txt
* mammoth.js (BSD-2-Clause), lihat assets/vendor/LICENSE-mammoth.txt

== Changelog ==

= 1.71.1 =
* GwiGwi Console di tablet landscape: halaman Review draft kini dua kolom dan memakai seluruh lebar layar. Kolom kiri berisi judul dan isi artikel (cuplikan lebih panjang, per paragraf), kolom kanan berisi pilihan featured image dan SEO. Di HP, featured image kini tampil setelah artikel.

= 1.71.0 =
* GwiGwi Console mendukung layar tablet (iPad dan sejenisnya). Mulai lebar 768px, menu bawah pindah ke samping kiri, konten melebar, kartu (Inbox, Ideas, Planner, Posts, Drafts ready) tampil 2–3 kolom, dan ringkasan angka tampil sebaris. Di tablet landscape, Home dibagi dua kolom: ringkasan di kiri, proses berjalan dan draft siap di kanan. Halaman Review dan form dibuat selebar 760px agar nyaman dibaca, dengan tombol Save draft, Masukkan Antrian, dan Publish dalam satu baris. Pilihan (sheet) tampil sebagai jendela di tengah layar. Tampilan di HP tidak berubah.

= 1.70.0 =
* Artikel dari RSS kini memakai SEMUA gambar dari artikel sumber (maks. 12, gambar ganda dibuang). Gambar pertama jadi featured image, sisanya disisipkan di dalam artikel. AI menerima daftar gambar beserta alt, keterangan, dan teks di sekitarnya di halaman sumber, lalu menaruh tiap gambar tepat setelah paragraf yang membahasnya. Gambar yang tidak ditandai AI disebar mengikuti urutan sumber (tidak di bawah subjudul, tidak di paling atas atau paling bawah). Berlaku di editor dan GwiGwi Console.
* Ide Artikel: draft tidak lagi berisi penanda [TAMBAHKAN: …]. AI diminta menulis artikel siap terbit, dan penanda yang masih muncul dibuang otomatis.

= 1.69.0 =
* GwiGwi Console: tombol "Masukkan Antrian" di halaman Review draft (sebelumnya hanya ikon jam kecil). Sebelum disimpan, Console menampilkan waktu terbit acak yang akan dipakai (hari yang sama, mengikuti pengaturan antrian dan embargo), dan artikel dijadwalkan tepat di waktu yang disetujui itu. Ada juga peringatan bila masih ada penanda [CEK]/[TAMBAHKAN].

= 1.68.2 =
* Perbaikan error "Proses tidak ditemukan atau sudah kedaluwarsa" yang sering muncul di situs dengan cache objek (Redis/Memcached/LiteSpeed). Status proses parafrase di latar kini disimpan di database, bukan di cache, sehingga tidak hilang saat plugin cache membersihkan cache (misalnya ketika draft disimpan). Berlaku juga untuk proses di GwiGwi Console. Status lama otomatis dibersihkan setelah 1 jam.

= 1.68.1 =
* Draft siap: deteksi duplikat lebih pintar. Draft cadangan hasil parafrase rilis kini dikenali sebagai duplikat walau judul artikel yang sudah terbit sudah diedit. Syaratnya, judulnya sangat mirip dengan nama/angka khas yang sama dan terbit tak lama setelah draft dibuat. Draft baru juga langsung ditautkan ke rilis Kotak Masuk-nya.
* Draft siap: setiap kartu punya tombol "Buang draft" (pindah ke Trash) dan "Sembunyikan dari daftar" (draft tetap ada di Posts).

= 1.68.0 =
* Sinkron antar situs: situs pengikut kini memakai API key **Claude/Classai Router** dan **Serper** sendiri; keduanya tidak lagi disalin dari situs sumber (default). Dengan begitu pemakaian Classai terlihat terpisah per situs, dan kuota gratis Serper dihitung per akun. Base URL, model, harga, dan key lain (Gemini, Brave, Jina, Supadata) tetap mengikuti situs sumber. Masing-masing bisa dimatikan lewat centang di bagian Sinkron.
= 1.67.2 =
* GwiGwi Console: layar tidak lagi melompat ke atas saat menggulir Inbox ketika ada parafrase berjalan. Pembaruan progres tiap 4 detik kini mempertahankan posisi gulir. Pindah halaman atau ganti filter tetap kembali ke atas.

= 1.67.1 =
* GwiGwi Console: setelah Publish atau Schedule di halaman Review draft, aplikasi langsung kembali ke Home.
* GwiGwi Console: daftar "Running" tidak lagi menampilkan proses yang draftnya sudah terbit/terjadwal/dibuang. "Drafts ready" tidak lagi memuat draft yang rilis sumbernya sudah terbit sebagai artikel lain.
* Draft siap: status artikel dibaca langsung dari database, sehingga artikel yang baru terbit tidak tertahan oleh cache.

= 1.67.0 =
* Baru: Soft selling di Ide Artikel. Isi profil layanan di Pengaturan → Tulisan & Perilaku → Soft selling (ada tombol "Isi data Kailo Warehouse"), lalu centang 💼 Soft selling saat mencari ide.
* Ide diambil dari kebutuhan calon pelanggan layanan (boleh tanpa topik); tiap ide punya arah soft selling (promo_hook).
* Outline menandai 1–2 poin [SOFT SELLING] + ajakan lembut di penutup; draft tetap edukatif (≥85% isi netral), menyebut layanan maks. 3 kali, hanya memakai klaim dari profil, tanpa nama layanan di judul/meta/tag, dengan link situs/WhatsApp layanan di paragraf ajakan.
* Soft selling bisa dinyalakan/dimatikan per ide dari kartu ide; draft mencatat meta _gwp_promo.

= 1.66.0 =
* SEO & AI search (Google AI Overviews, ChatGPT Search, Claude, Perplexity):
  * Paragraf pembuka answer-first: 2–3 kalimat yang langsung menjawab inti berita dan tetap jelas bila dikutip terpisah (parafrase rilis & artikel dari video YouTube).
  * Subjudul deskriptif, dan kalimat pertama tiap bagian menjawab subjudulnya (juga untuk Ide Artikel / Content Planner).
  * Bagian "Info Penting" (tanggal, harga, platform, lokasi dalam butir) bila sumber punya minimal 3 fakta keras. Bisa dimatikan di Pengaturan > Tulisan.
* Schema VideoObject otomatis untuk video YouTube di artikel (judul, deskripsi, thumbnail, tanggal upload, durasi dari YouTube Data API, diambil di latar belakang). Dilewati bila Rank Math/Yoast Video sudah membuatnya.
* Transkrip video channel sendiri ditampilkan di bawah artikel (bisa dibuka/tutup) dan dimasukkan ke schema.
* Kotak penulis opsional di akhir artikel (nama, foto, bio dari Profil pengguna). Default mati.

= 1.65.1 =
* Rilis ulang 1.65.0 (rilis sebelumnya gagal diterbitkan karena gangguan server GitHub). Isi sama: Content Planner otomatis harian.

= 1.65.0 =
* Content Planner otomatis: centang "Kerjakan otomatis setiap hari" dan pilih jam mulai. Setiap hari, rencana untuk tanggal itu dikirim ke Ide Artikel, lalu diriset, dibuatkan outline, dan ditulis sampai jadi draft di latar belakang, bergiliran lewat antrian Ide Artikel.
  * Rencana yang sudah dikirim manual ikut diantrekan.
  * Rencana jenis "perbarui artikel" dilewati.
  * Draft muncul di Ide Artikel → Draft siap dan tidak pernah terbit otomatis.
  * Bila jam mulai sudah lewat saat diaktifkan, rencana hari ini langsung dikerjakan.

= 1.64.1 =
* Tab "Draft siap" (Ide Artikel) kini menandai asal draft: "📨 Dari Kotak Masuk (parafrase rilis)" atau "💡 Dari Ide Artikel". Draft hasil parafrase rilis memang ikut dicatat di sini sebagai pengaman bila editor ditutup sebelum disimpan.
* Draft yang sudah dijadwalkan (mis. lewat Masukkan Antrian) keluar dari daftar, sama seperti yang sudah terbit.
* Draft yang rilis sumbernya sudah terbit/terjadwal sebagai artikel lain ditandai "Kemungkinan duplikat", dengan link ke artikel tersebut dan tombol "Buang draft duplikat" (dipindah ke Trash).

= 1.64.0 =
* Ide Artikel: tombol "Riset → draft otomatis". Ide masuk antrian; server melakukan riset web, menyusun outline, lalu langsung menulis draft di latar belakang, satu per satu. Halaman boleh ditutup; draft yang selesai muncul di "Draft siap". Ide yang outline-nya sudah ada bisa diantrekan dengan "Antrekan draft". Ada label urutan antrian dan tombol "Batal antri". Antrian dilanjutkan otomatis lewat WP-Cron bila proses terhenti.
* Perbaikan: menjalankan dua ide atau lebih bersamaan kini aman. Sebelumnya proses yang selesai belakangan menimpa daftar ide dengan salinan lamanya, sehingga hasil proses lain hilang. Akibatnya hanya satu yang berhasil, atau kartu tetap "Menulis draft…" padahal draft sudah jadi. Penyimpanan ide kini memakai kunci dan selalu membaca data terbaru. Kartu "hantu" yang drafnya sudah ada dibersihkan otomatis.

= 1.63.0 =
* Sumber YouTube kini **membaca caption (subtitle) video**, tidak lagi wajib Gemini "menonton" video. Caption diambil langsung dari YouTube (caption buatan sendiri atau otomatis; bahasa situs diutamakan), dirapikan jadi transkrip bertanda waktu, lalu AI utama (Claude lewat router) menyusunnya jadi catatan sambil membetulkan salah eja nama produk/merek dengan bantuan judul & deskripsi video. Setelah itu artikel ditulis seperti biasa.
* Pengaturan baru **Cara membaca video** (tab YouTube): *Caption YouTube* (bawaan), *Caption; bila tidak ada, Gemini menonton video*, atau *Gemini menonton video* (cara lama).
* Video baru yang caption otomatisnya belum jadi tidak langsung gagal: dicek lagi tiap jam, maks. 6 kali.
* Opsional: **API key Supadata** sebagai cadangan bila YouTube menolak server (IP VPS diminta "login / bukan bot"). Hanya mengambil caption yang sudah ada. Key ikut sinkron antar situs.
* Status video menampilkan "Membaca caption…" dan sumber catatan pada "Draft siap" (mis. caption YouTube (id, otomatis), ±1.800 kata).
* Catatan: teks yang hanya tampil di layar tanpa diucapkan tidak ikut terbaca dari caption; tulis spesifikasi/harga penting di deskripsi video.

= 1.62.4 =
* Console Inbox: judul RSS berbahasa Jepang/Korea/Mandarin kini diterjemahkan (ke Inggris) seperti di Kotak Masuk desktop, mengikuti setelan mode terjemahan RSS: mode "saat Kotak Masuk dibuka" menerjemahkan otomatis saat Inbox di Console dibuka; mode manual menampilkan tombol "Translate all" dan "Translate title" per item; judul yang gagal bisa diulang. Judul asli ditampilkan kecil di bawah judul terjemahan.

= 1.62.3 =
* Console Inbox: tombol **Paraphrase** langsung memproses di latar (tanpa pindah halaman) memakai setelan bawaan; tombolnya berubah jadi ikon proses. Saat draft jadi, muncul pemberitahuan "Draft ready" dengan tombol Review, dan notifikasi HP bila aplikasi sedang di latar. Proses tetap dipantau walau aplikasi ditutup lalu dibuka lagi.
* Console Inbox: tombol opsi (ikon pengaturan) di samping Paraphrase untuk memilih gaya, panjang, dan instruksi sebelum memproses.
* Console Inbox: filter per feed RSS (pilih chip RSS, lalu nama feed).
* Bila parafrase gagal, rilis dikembalikan ke Inbox supaya bisa diulang.

= 1.62.2 =
* Console: pilihan tampilan **Auto / Light / Dark** (di menu nama situs dan di halaman Sites). Auto mengikuti mode gelap HP; pilihan disimpan di HP itu.

= 1.62.1 =
* Console: daftar situs ikut terbawa saat pindah ke Console situs lain (dan tetap terbawa melewati halaman login), jadi bisa kembali ke situs awal tanpa mengisi daftar lagi di tiap situs.
* Console: logo aplikasi dan logo di daftar situs memakai Site Icon (favicon) masing-masing website. Bila Site Icon belum diatur, memakai ikon bawaan Console.

= 1.62.0 =
* Baru: **GwiGwi Console** — aplikasi HP (PWA) di https://situs-anda/gwp-console/ untuk mengurus situs tanpa dashboard WordPress. Buka di Chrome Android lalu menu ⋮ → *Tambahkan ke layar utama*.
* Inbox: rilis Gmail, RSS, dan video YouTube sendiri dalam bentuk kartu (Skip / Paraphrase). Parafrase berjalan penuh di server: lampiran & link cloud diunduh, DOCX dibaca di server, PDF dibaca dengan pdftotext bila ada di server (bila tidak, PDF dikirim utuh ke AI), dokumen panjang diringkas per bagian, artikel ditulis, gambar dipasang (lampiran email → gambar halaman sumber → pencarian gambar), lalu disimpan sebagai draft. Aplikasi boleh ditutup di tengah jalan.
* Review & Publish: pilih judul (judul alternatif AI), featured image, ubah tag, cek SEO, peringatan [CEK]/[TAMBAHKAN] dan EMBARGO, lalu Simpan draft / Jadwalkan (antrian terbit) / Terbitkan.
* Ide Artikel & Content Planner di HP: cari ide (Search Console, Trends, riset web, database anime), riset & outline, edit outline, tulis draft; buat rencana 7 hari, kirim ke Ide Artikel, pantau progres per hari.
* Menu Bagikan Android: link dari Chrome/Gmail/YouTube bisa langsung dibagikan ke Console untuk diparafrase. Daftar situs lain (ryokotomo, todaykpop, …) untuk berpindah situs.
* Catatan: PDF hasil scan atau PDF kedua dalam satu rilis, dan gambar di dalam PDF/DOCX, masih perlu diproses dari editor di komputer.

= 1.61.1 =
* Baru: hasil parafrase **langsung disimpan sebagai draft oleh server** begitu selesai (judul, isi + video, ringkasan, slug, tag, kategori, focus keyword & meta description), jadi tetap jadi walau internet putus atau tab ditutup. Muncul di tab **Draft siap** (Ide Artikel) dengan pemberitahuan di halaman admin bila browser tidak sempat menerima hasilnya. Hanya untuk post baru/draft kosong — tidak menimpa tulisan yang sudah ada. Pilihan judul alternatif ikut tersimpan.
* Perbaikan "Proses tidak ditemukan atau sudah kedaluwarsa": hasil parafrase tidak lagi dihapus saat pertama kali diambil, jadi bila jawaban gagal sampai ke browser (jaringan putus, laptop tidur, tab di latar) polling berikutnya tetap mendapat hasilnya.
* Bila proses di server terhenti (fatal error / batas waktu PHP), editor langsung menampilkan penyebabnya, tidak menunggu lalu "tidak ditemukan". Batas waktu proses dinaikkan ke 15 menit.

= 1.61.0 =
* Judul lebih menggigit: aturan judul baru (dua bagian fakta + kait, detail paling unik sebagai umpan, pertanyaan/angka/kutipan, kata kerja aktif, 55–90 karakter) tetap jujur — kait wajib dijawab di awal artikel. Dipakai di parafrase, draft YouTube, Ide Artikel, dan Content Planner.
* Focus keyword tidak lagi dipaksa di awal judul (cukup di ±60 karakter pertama); perbaikan SEO otomatis mempertahankan kait judul.
* Baru: **Pilihan judul** di editor — 3 judul alternatif dengan pola kait berbeda, klik untuk memakai.
* Baris gaya bawaan "Jangan clickbait" diganti otomatis dengan "judul memancing rasa penasaran, isi menepatinya".

= 1.60.0 =
* Baru: tab **Draft siap** di Ide Artikel: draft dari Ide Artikel / Content Planner yang selesai ditulis di latar belakang (dengan jumlah penanda [CEK]/[TAMBAHKAN], gambar unggulan, tombol Buka draft & Pratinjau). Draft keluar dari daftar setelah diterbitkan.
* Baru: pemberitahuan saat draft siap di halaman admin mana pun (pop-up kanan bawah lewat WordPress Heartbeat), notifikasi browser (opsional, tombol "Aktifkan notifikasi browser"), dan angka di menu Ide Artikel.
* Keterangan bahwa outline & draft berjalan di server dan halaman boleh ditutup.
* Draft lebih sedikit penanda [CEK] dan tanpa kalimat "perlu diverifikasi/belum tersedia": detail yang tidak ada di sumber dilewati, [CEK] maks. 3 klaim penting; AI dilarang menyebut proses riset di teks atau judul.
* Draft tentang anime kini memakai data CPT Anime (Autonime) sebagai fakta terverifikasi: judul Inggris, mulai tayang, episode, skor, genre/studio, sinopsis.
* Listicle anime tidak lagi mewajibkan studio/episode/platform untuk tiap item bila datanya tidak ada.

= 1.59.1 =
* Perbaikan: isi halaman tidak terbaca pada situs yang memberi class seperti "sidebar-mode" pada <html>/<body> (mis. Anime News Network): penyaring bagian non-isi tidak lagi membuang pembungkus halaman atau elemen yang memuat sebagian besar teks.

= 1.59.0 =
* Baru: bila halaman rilis menolak server (anti-bot, mis. PR TIMES) atau isinya tidak terbaca, plugin membukanya lewat **Jina Reader** (browser di server Jina; isi + gambar terbaca seperti biasa), lalu **Serper Scrape** bila ada API key Serper, baru AI. Tanpa API key Jina tetap jalan (batas gratis ±20 halaman/menit); key opsional di tab Gambar.
* HTTP 202 (halaman tantangan anti-bot) kini dikenali sebagai diblokir.

= 1.58.2 =
* Perbaikan: parafrase otomatis dari Kotak Masuk RSS kini benar-benar ditunda bila halaman rilis gagal dibuka atau hanya terbaca sedikit. Sebelumnya tanda gagal terhapus saat pesan status ditampilkan, sehingga artikel tetap ditulis dari ringkasan feed yang pendek.
* Perbaikan: sumber tipis (di bawah ±250 kata) tidak lagi dipaksa menjadi artikel 700–900 kata. Panjangnya mengikuti isi sumber, dan editor menampilkan peringatan agar isi lengkap ditambahkan lewat Tempel teks.
* Prompt: AI tidak boleh lagi menulis kalimat seperti "sumber tidak menjelaskan…" atau menyuruh pembaca mengecek rilis asli. Detail yang tidak ada di dokumen dilewati saja, dan artikel tidak diisi paragraf pengisi.

= 1.58.1 =
* Perbaikan: Ide Artikel / outline / draft tidak lagi tampak "memproses" selamanya bila proses di server terhenti (fatal error atau batas waktu PHP): kartu menampilkan pesan error dan bisa diulang. Batas waktu proses latar dinaikkan ke 15 menit.

= 1.58.0 =
* Baru: riset web lewat **Serper (hasil Google) atau Brave Search + AI**. Plugin mencari dengan API key Serper/Brave (tab Gambar), membaca 3 halaman teratas, lalu penyedia AI utama merangkum dengan nomor sumber. Dipakai untuk Ide Artikel, Content Planner, Peluang SEO, dan riset fakta draft.
* Urutan riset web: Claude web search (hanya API resmi) → Serper/Brave + AI → Gemini Google Search. Bila Base URL diisi router (mis. Classai), web search Claude dilewati.
* Sinkron pengaturan API kini juga menyalin API key Serper dan Brave.

= 1.57.0 =
* Baru: **Sinkron pengaturan API antar situs** (tab AI). Jadikan satu situs Sumber dan situs lain Ikuti: penyedia, API key Claude/Gemini, Base URL, model, model hemat/cadangan, harga, dan kurs disalin otomatis dari situs sumber (tiap jam, saat Pengaturan dibuka, atau tombol Sinkronkan sekarang). Batas biaya harian tetap per situs.

= 1.56.0 =
* Baru: **Cadangan non-Claude (router)** di pengaturan Claude API. Bila Base URL diisi router (mis. Classai) dan Claude gagal, tugas teks (parafrase, terjemahan judul, SEO, ide) dicoba dulu dengan model lain di router yang sama (mis. deepseek-v4.1-flash) lewat /v1/chat/completions, sebelum Gemini. Biaya tercatat dengan harga tersendiri.

= 1.55.7 =
* Terjemahan judul di Kotak Masuk lebih cepat: hingga 3 batch (20 judul per batch) dikirim bersamaan, tidak lagi satu per satu.
* Perbaikan untuk Base URL router (mis. Classai): permintaan JSON (terjemahan judul, SEO, dll.) kini juga meminta format JSON lewat instruksi, dan JSON tetap terbaca walau ada teks di sekitarnya. Sebelumnya muncul "Format jawaban Claude tidak valid".

= 1.55.6 =
* Pengaturan baru **Base URL** di Claude API: bisa diarahkan ke router yang kompatibel format Anthropic Messages (mis. https://router.classai.id). Kosong = API resmi Anthropic.

= 1.55.5 =
* Kotak Masuk dibatasi total 100 rilis (email + RSS). Email tidak pernah dibuang: bila lebih dari 100, sisanya mengantre. Saat penuh, rilis RSS terlama yang disingkirkan. Angka notifikasi menu kini sama dengan isi daftar (kecuali ada email yang mengantre).

= 1.55.4 =
* Perbaikan: halaman Kotak Masuk kini menampilkan semua rilis yang belum diproses (sebelumnya dipotong 100), sehingga angka chip "Semua" dan per label cocok dengan angka notifikasi di menu.

= 1.55.3 =
* Info Content Planner di bilah atas kini selalu tampil: progres hari ini, atau "tidak ada rencana hari ini · N rencana besok / mulai <hari, tanggal>", "Rencana sudah lewat · buat rencana baru", atau "Planner belum dibuat".

= 1.55.2 =
* Bilah atas halaman plugin kini juga menampilkan progres **Content Planner hari ini**: "Planner hari ini: X/Y selesai" (terbit, terjadwal, atau artikel lama yang sudah diperbarui) plus jumlah yang masih draft, dengan link ke Content Planner. Hanya tampil bila ada rencana untuk hari ini.

= 1.55.1 =
* Mode terjemahan "Saat Kotak Masuk dibuka" kini hanya berlaku di halaman Kotak Masuk plugin. Widget Kotak Masuk di Dashboard WordPress tidak lagi memicu terjemahan otomatis; judul asing tampil apa adanya dengan tombol "🌐 Terjemahkan judul" dan "Terjemahkan semua".

= 1.55.0 =
* Pilihan **mode terjemahan judul asing** di Pengaturan → RSS:
  * **Saat Kotak Masuk dibuka** (bawaan baru): judul diterjemahkan hanya ketika Kotak Masuk/widget Dashboard dibuka, tidak lagi di latar belakang setelah RSS ditarik.
  * **Manual**: judul tetap dalam bahasa aslinya; klik **🌐 Terjemahkan judul** di tiap rilis, atau **Terjemahkan semua** di atas daftar.
  * **Otomatis di latar belakang** (perilaku lama).
* Menarik RSS tetap otomatis tiap jam dan tidak memakai AI.

= 1.54.5 =
* Kotak Masuk: rilis yang dibuka dengan tombol Proses (✎) atau judulnya langsung hilang dari daftar dan tidak muncul lagi, tanpa menunggu artikel disimpan. Rilis tetap bisa diproses di editor yang terbuka.
* Daftar kecil **"Dibuka, belum diproses"** di bawah Kotak Masuk (14 hari terakhir): tiap rilis bisa **Buka lagi** di editor, **↩ Kembalikan** ke Kotak Masuk, atau diabaikan.

= 1.54.4 =
* Terjemahan judul Kotak Masuk kini memakai **model hemat** (Gemini Flash-Lite / Claude Haiku) bila "Model hemat untuk langkah pembantu" aktif; bila gagal, otomatis diulang dengan model utama.
* Jawaban terjemahan dengan penomoran berbeda (mis. mulai dari 0) tetap dipakai sesuai urutan.

= 1.54.3 =
* Bilah atas halaman plugin kini juga menampilkan jumlah artikel yang terbit hari ini (link ke daftar post hari ini), artikel yang masih terjadwal hari ini, dan perkiraan biaya AI rata-rata per artikel.

= 1.54.2 =
* Pilihan gambar di editor: thumbnail kini mengikuti rasio asli gambar (portrait, landscape, persegi terlihat jelas) dan menampilkan ukuran asli (mis. 1920×1080; kuning bila lebar di bawah 1200 px, yang akan diberi latar blur sebagai featured image).
* Pesan lebih jelas bila gambar berformat AVIF tidak bisa diambil karena server belum mendukung AVIF.

= 1.54.1 =
* Kotak Masuk: judul (termasuk terjemahan Inggris) tidak lagi terpotong di satu baris; kini tampil sampai 2 baris sebelum dipotong.

= 1.54.0 =
* **Batas biaya AI harian** (Pengaturan → AI & API Key → Pemakaian → Batas biaya harian, dalam Rupiah; 0 = tanpa batas). Reset tiap tengah malam zona waktu situs.
* **Bilah pemakaian AI** di atas semua halaman plugin dan editor post: progress bar biaya hari ini dibanding batas (hijau, kuning mulai 80%, merah saat tercapai), dengan link ke rincian.
* Saat batas tercapai: tugas otomatis (draft YouTube, terjemahan judul RSS, tugas terjadwal) berhenti sampai besok. Tugas manual (parafrase, Ide Artikel, Peluang SEO, dll.) berhenti dengan pesan jelas; tombol **Lanjutkan hari ini** di bilah mengizinkan AI manual lagi untuk sisa hari itu (tugas otomatis tetap berhenti).

= 1.53.0 =
* Log pemakaian AI kini dirinci per langkah (baris ↳ di bawah tiap fitur, dengan model, rata-rata token per panggilan, dan persentase biaya). Parafrase dipecah menjadi: Tulis artikel, Parafrase ulang (artikel yang sama), Catatan dokumen panjang (per bagian), Perbaikan SEO, dan Tulis dari PDF hasil scan.
* Baris "Lainnya" kini menampilkan aksi atau tugas terjadwal apa yang memanggil AI, supaya sumber pemakaiannya terlihat.
* **Model hemat untuk langkah pembantu** (aktif secara bawaan): catatan dokumen panjang dan perbaikan SEO memakai model murah (Claude: `claude-haiku-5-5`, Gemini: `gemini-3.5-flash-lite`). Penulisan artikel tetap memakai model utama. Bila model hemat gagal atau tidak tersedia, otomatis diulang dengan model utama. Diatur di Pengaturan → AI & API Key → Model hemat untuk langkah pembantu.
* Log pemakaian menghitung biaya panggilan model hemat dengan harganya sendiri (harga bisa diubah di Pengaturan), termasuk saat model cadangan Haiku dipakai.

= 1.52.0 =
* Pemakaian & perkiraan biaya AI (Pengaturan → AI). Plugin mencatat token input/output, token "berpikir", dan pencarian web dari setiap panggilan Gemini/Claude, per fitur. Fiturnya: Parafrase, Baca halaman, Kotak Masuk, Terjemahan judul, YouTube, Ide Artikel, Content Planner, Peluang SEO, Laporan SEO, dan Gambar.
* Perkiraan biaya ditampilkan dalam Rupiah untuk hari ini, 7 hari, dan 30 hari. Harga per model dan kurs bisa diatur.
* Mode hemat draft YouTube: frame video dicuplik 1 per 2 detik (default) atau 1 per 4 detik; suara tetap utuh. Bila model tidak mendukung pengaturan ini, otomatis kembali ke standar.

= 1.51.0 =
* Terjemahan judul RSS berbahasa Jepang/Korea/Mandarin di Kotak Masuk kini dijalankan langsung dari halaman Kotak Masuk (20 judul per permintaan, berulang sampai habis). Sebelumnya terjemahan hanya mengandalkan WP-Cron, yang di sebagian server tidak berjalan sehingga judul tetap berbahasa Jepang. Item lama yang belum diterjemahkan ikut diproses.
* Judul yang gagal diterjemahkan 3 kali ditampilkan beserta penyebabnya, dengan tombol "Terjemahkan ulang".

= 1.50.0 =
* Fitur baru "Tanggal diperbarui": label kecil "Diperbarui: 8 Desember 2026" (<time datetime>) di atas isi artikel panduan/event yang diperbarui minimal 24 jam setelah terbit (waktu GMT). Bulan mengikuti bahasa situs.
* Hanya tampil di single post (main query, in the loop). Tidak tampil di feed RSS, AMP, atau excerpt. Schema dateModified tidak diubah (tetap diurus Yoast/Rank Math).
* Artikel dianggap panduan/event bila memiliki tag atau kategori dari daftar slug, atau judulnya memuat kata kunci (kata utuh, tanpa membedakan huruf besar/kecil).
* Pengaturan di Tulisan & Perilaku → Tanggal diperbarui: aktif/nonaktif (default nonaktif), teks label, slug tag (default: panduan, event, festival, konser), slug kategori, dan kata kunci judul (default: panduan, jadwal, cara, lineup, tiket).

= 1.49.1 =
* Perbaikan: dropdown "Jumlah ide" di Ide Artikel kosong dan tidak bisa dipilih (ID-nya bentrok dengan penghitung filter, sehingga pilihannya terhapus saat daftar dimuat dan ide hanya dibuat 3). Bila jumlah kosong, kini dipakai 10.

= 1.49.0 =
* Content Planner: link "Saran di Peluang SEO" pada rencana "Perbarui artikel lama" kini membuka Peluang SEO dengan tab **📌 Dari Content Planner** berisi artikel itu (alasan, kata kunci, data klik bila ada). Saran AI bisa langsung dibuat di sana (cek fakta web aktif). Sebelumnya link hanya membuka halaman tanpa artikelnya.
* Peluang SEO: tiap kartu punya tombol **✓ Selesai** (sembunyikan 30 hari dan catat di Laporan SEO sebagai "Ditandai selesai") dan **✕** untuk menghapus saran (sembunyikan 90 hari). Yang disembunyikan bisa dikembalikan dari daftar "Selesai / dihapus" di bawah tiap tab, dan muncul lagi setelah masa sembunyi habis bila masih menjadi peluang.
* Peluang SEO: tombol baru **💡 Ide artikel baru** di kartu artikel. AI mengusulkan ±5 artikel BARU yang melengkapi artikel itu (dari kata kunci yang belum terjawab tuntas, sub-topik, versi terbaru), lalu menyimpannya ke Ide Artikel dan langsung membuka halaman Ide Artikel yang hanya menampilkan ide-ide tersebut ("Tampilkan semua ide" untuk kembali). Kartu menampilkan link "Lihat N ide dari artikel ini". Saat draft ditulis, artikel lama otomatis ditautkan.
* Kata kunci Search Console yang bersifat seksual eksplisit, atau yang menggabungkan unsur seksual dengan anak/remaja/sekolah, tidak lagi dikirim ke AI sebagai bahan ide atau saran.
* Nama kategori dengan "&" tidak lagi tampil sebagai "&amp;" (Content Planner, prompt AI).

= 1.48.0 =
* Daftar Kotak Masuk dihapus dari kotak plugin di editor, jadi hanya ada di halaman Kotak Masuk. Editor tidak lagi memuat daftar rilis sehingga lebih ringan. Diganti satu baris link ke halaman Kotak Masuk.
* Tombol ✎ di halaman Kotak Masuk (dan widget Dashboard) tetap membuka editor dan langsung memproses rilis itu. Editor hanya menampilkan rilis yang sedang diproses beserta lampiran, sandi, dan tambahan file.

= 1.47.0 =
* Bagian opini penutup yang ditulis AI tidak lagi memakai judul paksa "Pendapat <media>". Subjudulnya kini dibuat AI dari inti isi paragraf itu sendiri (mis. "Harga Resmi Jadi Penentu di Indonesia"), dan bagiannya ditulis menyambung dari isi artikel. Judul tetap masih bisa dipilih di Pengaturan → Tulisan & Perilaku → Judul bagian opini.
* Ide Artikel: bagian FAQ jadi opsional. Ada checkbox **Sertakan FAQ** saat menulis draft (default tidak dicentang). Outline hanya mencantumkan kandidat "FAQ (opsional)". Bila FAQ tidak dipilih, bagian FAQ yang terlanjur ditulis AI dihapus otomatis.

= 1.46.0 =
* Menu baru **Laporan SEO** (tab Mingguan & Bulanan) yang menunjukkan hasil kerja plugin dari Google Search Console:
  * Ringkasan situs: klik, impresi, CTR, posisi, dan artikel terbit dibanding periode sebelumnya, plus grafik klik per hari.
  * Hasil Peluang SEO: tiap artikel yang judul SEO, meta description, atau isinya diubah (90 hari terakhir), dengan rata-rata per hari 28 hari sebelum vs sesudah perubahan dan label Naik / Stabil / Turun / Belum cukup data.
  * Hasil Content Planner: rencana di periode itu sudah terbit, terjadwal, masih draft, belum dikirim, atau dihapus, beserta kliknya.
  * Hasil Ide Artikel: artikel original per format dan per sumber ide (Search Console, Trends, riset web, dll.), rata-rata klik per artikel, dan klik sejak terbit.
  * Terbaik & perlu perhatian: artikel plugin dengan klik terbanyak, perubahan SEO yang malah turun, dan artikel yang hampir tidak muncul di Google setelah 3 minggu.
  * Ringkasan AI opsional (tombol, berbayar kecil).
* Email laporan bulanan otomatis (±tanggal 3–4 tiap bulan, setelah data Search Console lengkap) berisi ringkasan dan link ke laporan lengkap. Penerima, ringkasan AI, dan on/off diatur di halaman Laporan SEO; ada tombol kirim sekarang.
* Pelacakan baru untuk laporan: isi artikel yang diubah setelah membuat saran AI Peluang SEO, artikel "Perbarui artikel lama" dari Content Planner, sumber & tanggal rencana pada draft dari Ide Artikel, dan arsip rencana planner lama (sebelumnya hilang saat rencana diganti). Data perubahan sebelum versi ini yang tercatat hanya judul/meta yang diterapkan lewat tombol Peluang SEO.

= 1.45.0 =
* Content Planner: status rencana kini mengikuti artikelnya — "✓ Sudah terbit" (dengan tanggal, link lihat & edit), "🕒 Terjadwal" (termasuk dari Masukkan Antrian), "✓ Sudah jadi draft" (link buka draft), atau "✕ Draft dihapus" bila draft dibuang ke Trash.
* Ringkasan progres di atas rencana: jumlah artikel terbit, terjadwal, dan masih draft.

= 1.44.0 =
* Paket RSS baru "Berita Papua & sekitarnya + berita umum nasional" (11 feed). Isinya:
  * ANTARA Papua, ANTARA Papua Tengah, ANTARA Maluku.
  * Mongabay Indonesia (disaring kata kunci Papua).
  * Asia Pacific Report – West Papua.
  * Media lokal: Jubi, Suara Papua, Seputar Papua, Cenderawasih Pos.
  * Berita umum: ANTARA Terkini dan detikNews.
  
  Feed yang tidak khusus Papua disaring dengan daftar nama wilayah Tanah Papua (kabupaten/kota di enam provinsi).
* Tanggal feed berbahasa Indonesia (mis. "05 Des 2026") kini terbaca.

= 1.43.0 =
* Parafrase otomatis: rilis yang dibuka dari Kotak Masuk (tombol ✎ / Proses rilis) langsung diparafrase begitu sumbernya (halaman RSS/web, email, lampiran) selesai dibaca, tanpa klik "Parafrase & isi editor". Bila halaman sumber gagal dibuka, parafrase ditunda; setelah ↻ Coba lagi berhasil, parafrase berjalan otomatis. Bisa dimatikan di Pengaturan → Tulisan & Perilaku.

= 1.42.1 =
* Perbaikan error "count(): Argument #1 ($value) must be of type Countable|array, false given" saat membaca halaman (mis. Anime!Anime!). Halaman dengan byte UTF-8 rusak membuat fungsi regex PHP gagal dan menghentikan proses. Teks kini dibersihkan dulu, dan kesalahan tak terduga ditampilkan beserta lokasinya, bukan HTTP 500.

= 1.42.0 =
* Mengambil halaman sumber (item RSS dan tab URL) kini berjalan sebagai job latar belakang. Sebelumnya, unduh halaman ditambah membaca lewat AI bisa lebih dari 60 detik dan terputus oleh batas waktu server, sehingga muncul "Permintaan gagal (500)" (mis. RSS Anime!Anime!).
* Gangguan sementara dari situs sumber (timeout, HTTP 5xx/429) dicoba ulang otomatis sampai 3 kali dengan jeda dan user-agent berbeda. Bila job tetap gagal karena gangguan, browser mencoba sekali lagi.
* Tombol "↻ Coba lagi" pada peringatan "Halaman rilis tidak bisa dibuka": ambil ulang halaman, dan bila berhasil ringkasan feed diganti isi artikel lengkap.

= 1.41.0 =
* Masukkan Antrian: waktu acak kini selalu di hari yang sama (paling lambat 23:59, zona waktu situs), tidak lagi meluber ke besok. Bila hari ini padat, dipilih menit yang paling jauh dari artikel terjadwal lain. Bila sisa waktu hari ini habis, artikel tidak dijadwalkan dan muncul pemberitahuan. Artikel ber-embargo dijadwalkan di hari embargo berakhir.

= 1.40.0 =
* Gambar tidak lagi diberi nama, judul, atau alt "Auto Draft". Ini terjadi bila gambar dipasang sebelum artikel berjudul. Label generik diganti judul artikel; bila artikel belum berjudul, label dibiarkan kosong lalu diisi otomatis saat artikel disimpan.
* Saat artikel disimpan dengan judul, gambar di artikel itu (termasuk featured image) yang judul, alt, atau nama filenya generik ("Auto Draft", "Auto_Draft_…", "gwigwi-image", "gambar") diperbaiki. File diganti nama beserta semua ukurannya, URL dan alt="Auto Draft" di isi artikel ikut diperbarui.
* Tombol "Perbaiki nama & alt gambar lama" di Pengaturan → Gambar untuk membereskan gambar lama secara bertahap.

= 1.39.0 =
* Video yang tidak terbaca dari halaman sumber kini dicari otomatis. Ini terjadi misalnya di Crunchyroll News, yang halamannya dimuat dengan JavaScript dan RSS-nya membuang embed YouTube. Bila teks memuat judul bagian seperti "… Trailer", "PV", "Teaser", atau "MV" tapi tidak ada video, plugin mencarinya di YouTube (Serper Google Videos, atau YouTube Data API bila Serper tidak diisi).
* Video hanya dipakai bila judulnya cocok minimal 75% dengan judul bagian di artikel. Judul dan channel video yang ditemukan ditampilkan di status agar bisa diperiksa sebelum terbit.
* Hasil pencarian di-cache 1 hari. Untuk item RSS, pencarian hanya dilakukan sekali saat item dibuka.
* URL YouTube di dalam data JSON halaman (youtube.com\/embed\/…) kini ikut terbaca.

= 1.38.0 =
* Tombol "Masukkan Antrian" di kotak Publish: sekali klik, artikel langsung dijadwalkan pada waktu acak beberapa menit sampai beberapa jam ke depan (default 10 menit–4 jam).
* Jarak minimal antarartikel terjadwal (default 30 menit), sehingga artikel tidak terbit bersamaan. Bila rentang penuh, artikel ditaruh setelah antrian terakhir. Embargo rilis selalu dihormati; jam tenang opsional (mis. 00-06).
* Bulk action "Masukkan Antrian" di daftar Posts untuk banyak draft sekaligus.
* Pengaturan di tab Tulisan & Perilaku.

= 1.37.0 =
* Hook featured image: setiap featured image artikel yang dipasang dengan cara apa pun (kotak Featured image WordPress, plugin lain, REST/app, maupun plugin ini) otomatis dicek; bila lebarnya di bawah 1200 px diganti kanvas 1200×675 berlatar blur. Bisa dimatikan di Pengaturan → Gambar. CPT anime tidak terpengaruh (filter `gwp_wide_post_types`).
* Tombol "Perbaiki featured image lama" di Pengaturan → Gambar: memeriksa semua artikel secara bertahap (terbaru dulu), dengan progres, daftar artikel yang diperbaiki, dan tombol berhenti. Aman diulang.

= 1.36.0 =
* Featured image minimal lebar 1200 px agar layak untuk Google Discover dan kartu besar media sosial. Berlaku di semua jalur: Parafrase (★ dan otomatis), Ide Artikel, YouTube, dan gambar cadangan listicle anime.
* Pencarian featured image mencoba kandidat ≥1200 px lebih dulu dan tidak lagi memakai thumbnail sebagai cadangan.
* Bila tidak ada kandidat yang mencapai 1200 px (sering terjadi pada gambar press release), gambar terbesar diletakkan utuh di tengah kanvas 1200×675 berlatar versi blur dari gambar itu sendiri. Gambar asli tetap dipakai di isi artikel.
* Gambar di isi artikel (Ide Artikel) minimal lebar 600 px. Hasil unduhan yang ternyata lebih kecil langsung dihapus.

= 1.35.0 =
* Link internal (Parafrase & Ide Artikel) jauh lebih akurat. Kandidat artikel kini dicari berdasarkan NAMA penting (tokoh, grup, judul, produk), bukan kata umum seperti "Panduan", "2026", "jadwal", atau "foto". Nama huruf kecil seperti "aespa" dikenali lewat tag situs.
* Urutan kandidat mempertimbangkan nama di judul, tag yang sama, dan kategori yang sama. Artikel hanya masuk daftar bila judulnya memuat nama itu.
* Setiap link yang ditulis AI dicek: teks jangkar harus memuat nama yang ada di judul artikel tujuan. Contoh: "BLACKPINK" tidak boleh menaut ke artikel foto aespa. Link yang tidak nyambung dihapus dan teksnya tetap dipertahankan.
* "Baca juga" otomatis memakai isi artikel hasil, tag, dan kategorinya.

= 1.34.0 =
* Kolase listicle anime kini memakai banner judul artikel: gradasi gelap di bawah dan kotak warna merek (default merah GwiGwi #e50012) berisi judul, maksimal 3 baris dan ukuran huruf menyesuaikan. Font: font template GwiGwi Social Card bila terpasang, selain itu Open Sauce Sans (bawaan plugin, lisensi OFL). Banner dan warna bisa diatur di Pengaturan → Gambar.
* Versi portrait 1080×1350 (tanpa teks) ikut dibuat dan disimpan untuk GwiGwi Social Card v1.12+ sebagai foto kartu feed, story, dan sampul carousel.

= 1.33.0 =
* Listicle anime: featured image otomatis berupa kolase 1200×675 dari cover anime di artikel (3–6 anime), dibuat di server dengan GD — tanpa AI. Cover dipotong rapi (tidak gepeng, wajah di bagian atas dipertahankan) dengan garis pemisah tipis. Caption kolase berisi judul-judul animenya.
* Pilihan tata letak di Pengaturan → Gambar: Otomatis (1 besar + 4 kecil bila ≥5 anime, 3 kolom bila 3–4), 1 besar + 4 kecil, Grid 2×3, Grid 3 kolom, atau Mati.

= 1.32.0 =
* Draft dari Ide Artikel kini langsung bergambar: featured image + 2–3 gambar di isi artikel, dipasang setelah paragraf pertama di bawah subjudul yang paling visual. Format listicle: satu gambar tepat di bawah subjudul SETIAP item. AI menentukan kata kunci pencarian gambar tiap bagian; gambar diunggah ke Media Library dengan judul artikel, alt text dari subjudul, dan caption sumber. Memakai penyedia gambar di Pengaturan → Gambar (Google Images/Brave/Openverse); dilewati bila pencarian gambar dimatikan.

= 1.31.2 =
* Pencarian gambar: hasil yang berupa file gambar langsung (.jpg/.png/.webp) ditaruh paling atas; SVG, ikon kecil, dan tautan media sosial yang butuh login (Instagram, Facebook, TikTok, X) tidak ditampilkan.
* Unduhan yang ternyata halaman HTML (anti-hotlink/login) kini ditolak dan otomatis diganti thumbnail Google, sehingga error "File yang diunduh bukan gambar" jauh berkurang. Gambar diunduh dengan Referer halaman asalnya.
* AVIF diterima bila server mendukungnya.

= 1.31.1 =
* Paket RSS "K-pop & budaya pop Korea" ditambah 9 sumber: PR Newswire APAC Music (halaman daftar), PR TIMES kata kunci 韓流 dan 韓国, Korea.net Food/Travel, serta sumber ide Yonhap English, K-VIBE, Korea Times K-pop, Seoulbeats, dan K Crush — lengkap dengan kata kunci. Impor ulang paket hanya menambahkan feed yang belum ada.

= 1.31.0 =
* Database anime (CPT Anime dari Autonime) kini dipakai sebagai bahan ide: di Ide Artikel dan Content Planner ada pilihan "🎬 Database anime". AI menerima daftar anime yang terbit di situs (judul, judul Inggris, tayang, episode, skor, genre, musim, tahun, studio) dan mengutamakan ide yang memanfaatkannya — listicle per genre/musim/studio, panduan/urutan nonton, explainer, perbandingan, rekomendasi "mirip X". Ide di luar database tetap boleh.
* Kartu ide dan rencana menampilkan anime di database yang terkait (🎬). Draft non-listicle tentang anime di database otomatis dipasangi kartu Autonime.
* Peluang SEO: kata kunci dan artikel yang menyebut anime di database ditandai beserta tautan halaman anime; "Jadikan ide" ikut membawa anime itu, dan saran perbaikan artikel bisa menyarankan menautkan atau memasang kartu anime.

= 1.30.0 =
* Ide Artikel: saring daftar ide berdasarkan data Search Console — impresi minimum, rentang posisi, dan "hanya yang punya data" — serta urutkan menurut impresi terbanyak, posisi terbaik, atau paling dekat halaman 1. Ada tombol cepat "Hampir halaman 1" (posisi 8–20) dan "Impresi ≥ 100". Pilihan saringan tersimpan di browser.

= 1.29.2 =
* Ide Artikel: bila pencarian web gagal (kuota Gemini habis, Free Tier, atau web search Claude belum aktif), "Riset & buat outline" tetap jalan tanpa pencarian web. Semua angka, tanggal, dan harga ditandai [CEK] dan penyebabnya ditampilkan.
* Pesan error Gemini "exceeded your current quota … plan and billing" kini dijelaskan dengan benar (kuota/billing, bukan batas per menit) dan tidak diulang percuma.

= 1.29.1 =
* Panel Gambar di kotak editor kini selalu tampil, juga saat menulis post baru secara manual tanpa parafrase. Kotak pencarian yang dikosongkan memakai judul artikel sebagai kata kunci.

= 1.29.0 =
* Menu baru Content Planner: AI menyusun rencana artikel 7 hari (1–5 artikel per hari) dari Google Trends, data SEO situs (Search Console: kata kunci tanpa artikel, sedang naik, artikel yang perlu diperbarui), riset web opsional untuk rilis/event minggu itu, dan keragaman format serta kategori (kategori yang jarang diisi 30 hari terakhir ikut dipertimbangkan).
* Komposisi tiap minggu: ±50–60% evergreen/SEO, 25–35% tren/timely, 10–20% pembaruan artikel lama. Tiap rencana punya alasan dan bukti data (impresi/posisi, topik Trends).
* Rencana dikirim ke Ide Artikel (satu per satu atau semua) untuk riset, outline, dan draft. Rencana pembaruan menautkan ke artikel lama dan Peluang SEO.

= 1.28.0 =
* Ide Artikel: format baru "Listicle anime (kartu Autonime)", muncul bila plugin Autonime aktif. Tiap anime ditulis sebagai: subjudul H3 bernomor → shortcode [anime_card id="…"] → gambar ber-caption → deskripsi.
* Anime yang belum ada di CPT Anime otomatis diimpor dari AniList lewat Autonime sebagai draft (kartu baru tampil setelah anime diterbitkan; editor memberi catatan).
* Gambar tiap anime: cover dari CPT Anime, atau Google Images bila tidak ada. Featured image draft memakai gambar anime pertama.

= 1.27.0 =
* Kotak Masuk (halaman Kotak Masuk dan widget Dashboard): kotak centang di tiap rilis, "Pilih semua" (mengikuti filter label yang aktif), dan tombol "Abaikan terpilih" untuk menghapus banyak rilis sekaligus dari daftar.

= 1.26.3 =
* Link "Cek update sekarang" di baris plugin pada halaman Plugins: langsung cek GitHub dan menampilkan hasilnya (versi baru tersedia / sudah terbaru / gagal).

= 1.26.2 =
* Update lebih cepat terlihat: hasil cek GitHub disimpan 1 jam (sebelumnya 6 jam). Tombol bawaan WordPress "Check again" di Dashboard → Updates kini juga memaksa cek GitHub.

= 1.26.1 =
* Gambar dari halaman sumber (RSS/URL) yang dilindungi anti-hotlink, seperti Koreaboo, kini tetap masuk ke panel gambar, featured image, dan artikel. Gambar yang gagal dimuat browser tidak lagi dibuang; server mengunduhnya dengan Referer halaman asli.
* Thumbnail di panel gambar dimuat tanpa Referer.
* srcset dengan URL yang berisi koma (CDN seperti "?imop=Resize,width=640") kini terbaca benar.
* Bila halaman dibaca lewat AI (situs memblokir server), AI juga menyalin URL gambar utama dan gambar di artikel.

= 1.26.0 =
* Pencarian gambar Google Images (lewat Serper.dev). Pilih di Pengaturan → tab Gambar dan isi API key Serper. Hasil diberi badge "G"; gambar yang dipilih diunggah ke Media Library dan caption-nya otomatis "Sumber: <nama situs>". Judul gambar tetap mengikuti judul artikel.
* Saat memasang gambar manual sebelum parafrase, alt text dan nama file memakai judul artikel.

= 1.25.0 =
* Sumber: awalan "Press release" kini hanya untuk rilis resmi (email, newsroom perusahaan, PR TIMES, dsb.). Artikel berita dari RSS/URL memakai nama medianya saja, mis. "Sumber: Anime News Network".
* Link internal otomatis: saat parafrase, plugin mencari artikel situs yang mirip (nama produk, judul, franchise) dan AI menyebut serta menautkannya di kalimat yang alami. Bila AI tidak menautkan apa pun, ditambahkan satu "Baca juga". Link ke situs sendiri yang tidak ada di daftar dibuang.
* SEO Rank Math/Yoast: focus keyword dipilih dulu lalu ditulis persis sama di judul (sebaiknya di awal), meta description, kalimat pertama, subjudul, alt gambar, dan URL. Slug post otomatis berisi focus keyword. Bila judul/meta/paragraf pertama masih belum memuatnya, plugin memperbaikinya dengan satu panggilan AI kecil.
* Panjang "Sedang" kini 700–900 kata (minimal 600, batas Rank Math). Editor memberi catatan bila keyword atau panjang artikel masih kurang.

= 1.24.1 =
* Kotak Masuk (editor & widget Dashboard): tombol "Proses rilis" dan "Abaikan" kini berupa tombol ikon — biru (pensil) untuk Proses rilis, merah (tempat sampah) untuk Abaikan. Keterangan muncul saat kursor diarahkan.

= 1.24.0 =
* Baru: bila halaman sumber (URL atau item RSS) diblokir anti-bot atau hanya terbaca sedikit, AI otomatis membuka dan menyalin isi artikelnya (Claude web fetch / Gemini URL context), termasuk video YouTube yang disematkan. Status memberi tahu bila halaman dibaca lewat AI.
* Bila halaman tetap tidak bisa dibuka, editor kini memberi peringatan kuning bahwa yang dipakai hanya ringkasan feed RSS (sebelumnya diam-diam).
* Kotak Masuk: rilis RSS dibatasi 100 terbaru; rilis RSS yang lebih lama otomatis disingkirkan saat ada yang baru. Rilis dari email tidak ikut dibatasi.

= 1.23.2 =
* Perbaikan: "Proses rilis" dari Kotak Masuk tidak memuat apa pun di editor bila item berada di luar 50 rilis terbaru (sering terjadi pada feed RSS yang ramai seperti PR TIMES). Item yang diklik kini selalu dimuat, dan editor memuat hingga 100 rilis.
* Pesan lebih jelas bila rilis yang dibuka ternyata sudah diproses atau diabaikan.

= 1.23.1 =
* Ide Artikel: ide yang sudah dibuatkan draft otomatis dihapus dari daftar ide (link "Buka draft" tetap tampil di pesan status). Ide berstatus draft dari versi sebelumnya ikut dibersihkan.
* Kata kunci ide yang sudah jadi draft dicatat agar tidak diusulkan lagi oleh AI, dan ditandai "Sudah dibuatkan draft artikel" di Peluang SEO.

= 1.23.0 =
* Baru: Impor / ekspor massal feed RSS (Pengaturan → RSS). Tempel daftar feed (satu per baris atau JSON), muat dari file, lalu Impor & simpan sekali klik. Ekspor/unduh .json untuk menyalin daftar feed ke website lain.
* Paket feed siap pakai: K-pop & budaya pop Korea (Newswire Korea, MCST, PR TIMES K-POP, Soompi, Koreaboo, Korea.net), Anime & pop culture Jepang, Travel & kuliner Jepang.
* Batas feed RSS dinaikkan dari 30 menjadi 60.

= 1.22.0 =
* Baru: update otomatis dari GitHub (repo txdvil/gwigwi-paraphraser). Notifikasi update muncul di halaman Plugins seperti plugin biasa; bisa update satu klik atau otomatis.
* Tab baru Pengaturan → Pembaruan: repo, token GitHub (untuk repo privat), opsi update otomatis, dan tombol "Cek pembaruan sekarang".
* GitHub Actions: setiap tag versi (mis. v1.22.0) otomatis menjadi rilis lengkap dengan file zip plugin.

= 1.21.1 =
* Ide Artikel: kata kunci Search Console terkait topik kini juga mencakup kata kunci yang memuat sebagian kata topik (minimal separuh), diurutkan dari yang paling cocok.
* Pesan "Riset web gagal" kini menampilkan penyebabnya (mis. kuota harian Gemini habis).

= 1.21.0 =
* Siap dipakai di banyak situs: pengaturan baru "Topik / niche situs" (kosong = slogan situs) dipakai semua instruksi AI (Ide Artikel, Google Trends, riset, saran SEO). Prompt gaya tulisan bisa memakai {niche}.
* Pengaturan negara default Google Trends; pilihan negara baru: Korea Selatan dan Amerika Serikat.
* Aturan terjemahan sumber kini umum untuk Jepang, Korea, dan Mandarin (nama resmi/romanisasi yang tepat).
* Preset RSS baru: PR TIMES Gourmet dan PR TIMES Lifestyle.

= 1.20.0 =
* Ide Artikel kini memakai data Google Search Console: kata kunci terkait topik (90 hari) dan kata kunci yang sedang naik; topik boleh dikosongkan untuk ide dari kata kunci yang belum punya artikel.
* Sumber baru: Google Trends "Trending now" (Indonesia/Jepang) lewat RSS publik; AI hanya memilih topik yang relevan dengan niche situs.
* Setiap ide menampilkan bukti: total impresi & posisi dari Search Console, atau topik Google Trends beserta perkiraan pencarian.
* Outline & draft otomatis diarahkan menjawab semua kata kunci Search Console yang terkait ide.
* Peluang SEO: tab baru "Sedang naik" (7 hari terakhir vs 7 hari sebelumnya, termasuk data terbaru).
* Perbaikan: kecocokan kata kunci kini memperhatikan angka (season 3 ≠ season 2).

= 1.19.0 =
* Baru: menu Peluang SEO dari Google Search Console (service account, akses baca saja).
* Mendeteksi artikel yang hampir masuk halaman 1 (posisi 8–20), CTR rendah di posisi atas, kata kunci tanpa artikel khusus, traffic turun (28 hari vs 28 hari sebelumnya), dan kanibalisasi.
* Saran AI untuk artikel lama: 3 opsi judul SEO, meta description, bagian baru siap tempel, FAQ, dan fakta yang mungkin usang (opsional cek fakta di web). Judul SEO/meta bisa diterapkan dengan satu klik (Yoast/Rank Math).
* Kata kunci tanpa artikel bisa langsung dijadikan ide di menu Ide Artikel.

= 1.18.0 =
* Baru: menu Ide Artikel untuk artikel original (listicle, tips & trik, panduan evergreen, perbandingan, explainer).
* Alur manual: cari ide judul (opsional cek tren di web) → riset fakta dengan pencarian web + outline yang bisa diedit → draft lengkap.
* Pencarian web memakai Claude web search atau Gemini Google Search, dengan penyedia lain sebagai cadangan.
* Draft otomatis berisi kategori, tag, focus keyword & meta description (Yoast/Rank Math), link internal ke artikel situs, penanda [CEK] dan [TAMBAHKAN], serta daftar Referensi dengan rel="nofollow".
* Peringatan bila ide mirip artikel yang sudah ada.

= 1.17.6 =
* Baris "Sumber:" kini berisi hyperlink (rel="nofollow") ke halaman asli untuk sumber URL dan item RSS.

= 1.17.5 =
* Halaman web berbasis JavaScript (mis. Crunchyroll News): isi artikel kini juga dicari di data JSON halaman (JSON-LD articleBody, __NEXT_DATA__, rich text CMS seperti Storyblok/Contentful), termasuk video YouTube di dalamnya.
* Bila halaman tetap hanya terbaca sedikit: untuk item RSS, isi dari feed ditambahkan otomatis bila lebih lengkap; muncul peringatan jumlah kata yang terbaca beserta solusinya.
* Baru: "Tempel teks" di bawah kolom URL untuk menambahkan isi rilis/artikel secara manual sebagai sumber (bisa digabung dengan file/URL/Kotak Masuk).

= 1.17.4 =
* Rank Math: kolom Focus Keyword kini terisi dan terlihat langsung di kotak Rank Math (diisi lewat kolom Tagify-nya, sehingga tampilan, data, dan skor SEO ikut diperbarui). Meta description juga masuk ke pratinjau snippet. Keyword yang Anda ketik sendiri tidak ditimpa.
* Draft dari YouTube menyimpan focus keyword & meta description ke Rank Math (sebelumnya hanya Yoast).

= 1.17.3 =
* Penyedia cadangan: bila penyedia AI utama gagal (kuota harian habis, sibuk, timeout), artikel & terjemahan judul otomatis memakai penyedia lain yang API key-nya terisi (Gemini ↔ Claude). Catatan tampil di editor. Bisa dimatikan di tab AI & API Key.
* Kuota harian Gemini Free Tier dikenali: tidak diulang percuma, langsung model cadangan, pesan menampilkan jam kuota pulih dalam zona waktu situs.

= 1.17.2 =
* Parafrase dengan Gemini: model Gemini 3/4 memakai mode berpikir "low" untuk menulis (jauh lebih cepat; otomatis dimatikan bila model tidak mendukung), batas waktu 4 menit, dan bila model utama timeout langsung dicoba model cadangan. Pesan timeout lebih jelas.
* Teks halaman web/RSS yang sangat panjang dibatasi 30.000 karakter.
* Batas waktu proses latar belakang dinaikkan ke 10 menit.

= 1.17.1 =
* YouTube: perbaikan "cURL error 28 / Operation timed out" pada video panjang. Video kini diproses Gemini dengan resolusi rendah (jauh lebih cepat, suara & teks layar tetap terbaca), batas waktu 7 menit, dan video lebih dari 20 menit dipecah per bagian 15 menit (durasi dari YouTube Data API) lalu catatannya digabung. Bila durasi tidak diketahui dan proses utuh kehabisan waktu, otomatis beralih ke mode per bagian.
* Status menampilkan progres, mis. "Menonton video… (bagian 2 dari 4)".
* Timeout tidak lagi diulang ke model cadangan (menghindari menunggu dua kali).

= 1.17.0 =
* Plugin kini punya menu utama sendiri di sidebar admin (dekat Posts/Pages) dengan badge jumlah rilis baru, dan submenu: Kotak Masuk, Tulis dari Rilis, YouTube, RSS, Kontak Email, Pengaturan. Menu di bawah Settings dihapus; link lama otomatis dialihkan.
* Halaman Kotak Masuk penuh (hingga 100 rilis) dengan filter label, muat ulang, dan draft YouTube.
* Submenu YouTube/RSS langsung membuka tab yang sesuai; parameter ?tab= didukung.

= 1.16.0 =
* RSS: mode "halaman daftar" untuk situs/kategori tanpa RSS. Bila URL tidak punya feed, daftar artikel dibaca langsung dari halaman HTML (menu, header, footer, sidebar diabaikan). PR TIMES dikenali khusus (link rilis /main/html/rd/p/…, tanggal JST dikonversi ke zona situs), contoh: https://prtimes.jp/entertainment/.
* Contoh siap pakai PR TIMES diganti ke kategori Entertainment.

= 1.15.2 =
* Terjemahan judul RSS kini juga berjalan untuk item yang masuk sebelum update: begitu Kotak Masuk/Dashboard dibuka, terjemahan dijalankan di latar belakang dan widget memperbarui diri. Pemetaan hasil terjemahan lebih andal (berdasarkan nomor baris).
* Mengubah saringan feed (kata kunci/kategori/pengecualian) atau menghapus feed langsung membersihkan Kotak Masuk dari item yang tidak cocok lagi.
* Status terjemahan terakhir & jumlah item yang dibersihkan tampil di tab RSS.

= 1.15.1 =
* RSS: judul rilis berbahasa Jepang/Korea/Mandarin otomatis diterjemahkan ke bahasa Inggris di Kotak Masuk & widget Dashboard (judul asli tampil kecil di bawahnya). Memakai penyedia AI yang aktif, satu permintaan per batch hingga 25 judul.
* Aturan penulisan: sumber berbahasa apa pun ditulis seluruhnya dalam bahasa artikel pilihan; judul anime/manga/game memakai judul resmi internasional atau romaji, nama orang dalam romaji, tag dalam huruf Latin.

= 1.15.0 =
* Baru: pengaturan "Nama media" dan "Judul bagian opini" (tab Tulisan & Perilaku) agar plugin bisa dipakai di situs lain tanpa mengubah kode. Semua instruksi AI, judul bagian opini, draft YouTube, baris sumber, nama menu, kotak editor, dan halaman Kontak Email mengikuti isian ini. Kosong = judul situs. Situs lama otomatis tetap "GwiGwi".
* Prompt gaya tulisan mendukung penanda {media}.

= 1.14.1 =
* RSS: link halaman Crunchyroll News (crunchyroll.com/news) otomatis diarahkan ke feed resminya (cr-news-api-service). Halaman lain tanpa link RSS dicoba juga /feed, /rss, /rss.xml, /feed.xml, /atom.xml, /index.rdf.
* Pesan error feed lebih jelas (tidak ada feed, diblokir anti-bot, situs tidak bisa dihubungi).

= 1.14.0 =
* Baru: Sumber RSS (tab RSS di Pengaturan). Pantau banyak feed (RSS 1.0/2.0/Atom, atau URL halaman biasa dengan auto-discovery) setiap jam; saring dengan kata kunci (termasuk bahasa Jepang), kategori feed, dan kata pengecualian. Item yang cocok masuk Kotak Masuk & widget Dashboard dengan badge label feed dan kata kunci yang cocok.
* Saat diproses, halaman rilis aslinya diambil utuh (teks, gambar, video); ringkasan feed dipakai bila halaman tidak bisa dibuka. Nama perusahaan di kolom Sumber ditentukan AI dari isi rilis.
* Contoh siap pakai: PR TIMES (anime & manga), Anime News Network. Tombol Cek per feed untuk mencoba langsung.
* Jumlah teks berbahasa Jepang/Korea/Mandarin ditampilkan dalam karakter.

= 1.13.2 =
* Jadwal cepat di kotak Publish: +1 jam, +3 jam, Besok 08:00, atau pilih jam (36 jam ke depan). Mengikuti zona waktu situs, dibulatkan ke 5 menit, dan memperingatkan bila lebih awal dari embargo.

= 1.13.1 =
* Notifikasi saat parafrase selesai atau gagal: notifikasi desktop (saat tab/aplikasi lain sedang dibuka), bunyi, dan judul tab berkedip. Bisa dimatikan lewat centang "Beri tahu saat selesai".

= 1.13.0 =
* Baru: sumber dari URL. Tempel link press release di website resmi: plugin mengambil judul, isi utama (menu, sidebar, footer, tombol share dibuang), tanggal, gambar (og:image + gambar artikel resolusi terbesar), dan video YouTube (embed, link langsung, bit.ly/redirect). Kolom Sumber otomatis "Press release <nama situs>".
* Link langsung ke file PDF/DOCX diunduh dan dibaca seperti upload file.
* Beberapa URL bisa digabung (mis. rilis + halaman produk), juga dengan file atau rilis Kotak Masuk.
* Halaman yang diblokir anti-bot atau dimuat lewat JavaScript diberi pesan jelas beserta solusinya (simpan sebagai PDF lalu upload).

= 1.12.1 =
* Gambar yang diunggah plugin (featured, isi artikel, thumbnail YouTube) diberi judul sesuai judul artikel, bukan "Auto Draft". Gambar lama berjudul "Auto Draft" diperbaiki otomatis sekali jalan, dan judul generik ikut diperbarui saat artikel disimpan.
* Hyperlink tersembunyi di PDF/DOCX (mis. "Watch the launch trailer here") diikuti di server; bila menuju video YouTube (langsung, lewat redirect, atau halaman yang menyematkan video) otomatis disematkan. Link press kit/unduhan tidak dibuka.

= 1.12.0 =
* Embargo: tanggal & jam embargo di body email/lampiran dibaca lengkap dengan zona waktunya (WIB/WITA/WIT/GMT/SGT/JST/…), dikonversi ke zona waktu situs, lalu tanggal terbit otomatis diatur menjadi Jadwalkan.
* Peringatan merah di kotak plugin; hijau bila embargo sudah lewat. Konfirmasi bila mencoba terbit lebih awal dari embargo.
* Zona waktu yang tidak disebut di rilis dianggap WIB dan diberi tanda untuk diperiksa.

= 1.11.3 =
* Deteksi video YouTube di body email diperluas: link pelacak/pemendek (Mailchimp, SendGrid, HubSpot, bit.ly, s.id, dll.) diikuti sampai tujuan akhirnya, link ter-encode (google.com/url?q=…), thumbnail video (i.ytimg.com) yang ditautkan, m.youtube.com, /live/, /shorts/. Link berhenti langganan tidak pernah dibuka.
* Rilis lama di Kotak Masuk dipindai ulang saat diproses.
* Hingga 10 video per artikel.

= 1.11.2 =
* Kolom "Video/Audio Embed" tema kini dikenali langsung dari editor: nama field-nya dipelajari otomatis saat membuka post, draft YouTube yang terlanjur tersimpan di field yang salah diperbaiki, dan kolom yang kosong diisi kode embed.

= 1.11.1 =
* Artikel dari press release kini otomatis memilih 1–2 kategori yang sesuai (hanya dari kategori yang sudah ada di situs) dan mencentangnya di kotak Kategori; "Uncategorized" dilepas.
* Tag dari press release mengutamakan tag yang sudah ada di situs.

= 1.11.0 =
* Draft dari YouTube dibuat sebagai post format Video, dan kode embed YouTube diisi ke kolom "Video/Audio Embed" tema (nama custom field dideteksi otomatis dari artikel video lama; cadangan mvp_video_embed).
* Video tidak lagi disematkan dua kali di isi artikel (bisa diaktifkan kembali).
* Artikel video lama yang videonya hanya ada di kolom embed tema ikut dikenali sebagai "sudah ada artikel".

= 1.10.1 =
* Perbaikan "Gagal menghubungi server" saat Cek sekarang: pengecekan berjalan di latar belakang dan memakai indeks video (ribuan artikel diperiksa dalam hitungan detik), tidak lagi satu kueri per video.
* Deteksi Shorts untuk video lama dipindah ke saat diproses.
* Pesan error kini menampilkan kode HTTP dan isinya.

= 1.10.0 =
* Halaman Pengaturan memakai tab (AI & API Key, Tulisan & Perilaku, Gambar, Kotak Masuk Gmail, YouTube, Riwayat); setelah disimpan kembali ke tab yang sama.
* YouTube: kotak masuk video lama (default 10) berisi video yang belum punya artikel, dengan tombol Buat draft / Abaikan di Dashboard dan tab YouTube. Setiap ada yang keluar, otomatis diisi video lebih lama berikutnya (lewat YouTube Data API; tanpa key hanya 15 video terbaru).
* Klaim [CEK: …] disorot kuning di editor. Sorotan hilang otomatis setelah teks [CEK] dihapus/diganti dan disimpan.
* Peringatan sebelum Terbitkan bila masih ada [CEK: …] atau [TAMBAHKAN: …].

= 1.9.0 =
* Baru: Sumber YouTube. Video baru di channel (lewat RSS, dicek tiap jam) otomatis dibuatkan draft artikel: Gemini menonton video publik, lalu penulis AI (Claude/Gemini) menulis artikel dengan embed video di atas, kategori dari kategori yang sudah ada di situs, tag (mengutamakan tag yang sudah ada), focus keyword & meta description Yoast, dan thumbnail resolusi tertinggi sebagai featured image.
* Shorts terdeteksi otomatis dan dibuatkan artikel versi ringkas (bisa dimatikan).
* Saat pertama terhubung, video lama tidak diproses otomatis; tombol "Buat draft" per video di Pengaturan.
* Tidak membuat draft ganda bila video sudah punya artikel (dibuat otomatis atau manual).
* Gagal (misalnya video belum publik, API sibuk) dicoba ulang otomatis hingga 3 kali; tombol "Coba lagi" di Dashboard.
* Widget Dashboard menampilkan bagian "Draft dari video GwiGwi" dengan badge YouTube/Shorts.
= 1.8.0 =
* Pantau beberapa label/filter Gmail sekaligus (pisahkan dengan koma di Settings → GwiGwi Paraphraser → Label Gmail).
* Setiap rilis menampilkan badge berwarna sesuai label Gmail-nya, di Kotak Masuk editor dan widget Dashboard; tombol filter per label.
* Skrip Apps Script v5 (WAJIB salin ulang).

= 1.7.2 =
* Penanda {gambar_url} (dari plugin kirim email lama): URL featured image artikel; cadangan gambar pertama di artikel, lalu ikon situs.
* URL gambar/link berkarakter non-ASCII (mis. "—" di nama file) otomatis di-encode agar gambar tetap tampil di Gmail & aplikasi email lain.
* Peringatan di halaman kontak bila template memakai penanda yang tidak dikenal.

= 1.7.1 =
* Isi email mendukung HTML (pilih "Jenis konten: HTML"): template lengkap dengan <html>, <style>, tabel, gambar, tombol. Nilai penanda di-escape otomatis agar template tidak rusak. Tombol Pratinjau di halaman kontak.
* Setiap email juga membawa versi teks otomatis (AltBody) agar lebih ramah filter spam.

= 1.7.0 =
* Pengirim press release baru otomatis ditambahkan ke kontak saat email masuk Kotak Masuk (nama dari email, perusahaan ditebak dari domain lalu diperbaiki AI dari isi rilis). Kontak otomatis ditandai kuning di halaman kontak sampai Anda periksa & simpan. Alamat noreply diabaikan.
* Impor kontak dari plugin kirim email lama (dideteksi otomatis dari database).
* BCC untuk setiap email yang dikirim.
* Perbaikan: menyimpan halaman kontak tidak lagi menghapus kontak yang masuk otomatis saat halaman sedang terbuka.

= 1.6.1 =
* Kolom Sumber diisi nama perusahaan pengirim (bukan nama orang): dari kolom Perusahaan di daftar kontak; bila pengirim belum ada di kontak, AI menentukan nama resmi perusahaan/brand dari isi press release (tebakan domain hanya sementara). Isian manual tidak ditimpa.
* Nama perusahaan dari AI juga mengisi kolom Perusahaan untuk kontak baru di kotak "Kirim Email saat Publish".

= 1.6.0 =
* Kirim Email saat Publish (fitur plugin pengirim email digabung ke plugin ini): daftar kontak (nama, perusahaan, email) di Settings → GwiGwi Kontak Email, impor/ekspor CSV, pilih kontak per artikel, jeda antar-email (default 1 menit), terkirim otomatis saat publish termasuk publish terjadwal, status terkirim/gagal per kontak.
* Pengirim press release dari Kotak Masuk otomatis terpilih (memakai alamat Reply-To bila ada); pengirim baru ditawarkan untuk ditambahkan ke kontak. Pengirim rilis dikirimi paling awal.
* Email ke pengirim rilis dikirim sebagai balasan di thread email aslinya (Re: subjek + In-Reply-To).
* Perbaikan: alamat email pengirim ("Nama <email>") kini tersimpan utuh di Kotak Masuk.
* Skrip Apps Script v4 (mengirim Reply-To & Message-ID asli). WAJIB salin ulang skrip.

= 1.5.1 =
* Rilis terbaru (menurut tanggal email di Gmail) selalu di paling atas, di editor maupun Dashboard; diurutkan ulang di PHP agar tidak terpengaruh plugin pengurut post. Tanggal item dari versi lama dibetulkan otomatis.
* Tombol "Muat ulang" di widget Dashboard (tanpa reload halaman) + muat ulang otomatis tiap 5 menit; rilis yang baru masuk disorot.

= 1.5.0 =
* Tanggal di Kotak Masuk & widget Dashboard = waktu email diterima di Gmail (bukan waktu masuk ke plugin).
* Hanya rilis dari N hari terakhir (default 7, bisa diatur) yang dikirim, disimpan, dan ditampilkan.
* Tanda "Mungkin sudah tayang": rilis yang judulnya mirip artikel yang sudah terbit/terjadwal dalam 14 hari terakhir.
* Pembersihan otomatis harian: rilis kedaluwarsa dihapus lampirannya; catatan rilis > 30 hari dihapus total. Info pemakaian penyimpanan di halaman pengaturan.
* Skrip Apps Script v3 (mengikuti rentang hari). Disarankan salin ulang skrip.

= 1.4.1 =
* Widget "Kotak Masuk Press Release" di Dashboard (khusus Administrator): daftar rilis belum diproses, tombol "Proses rilis" (membuka post baru dan langsung memuat rilis) dan "Abaikan".

= 1.4.0 =
* Kotak Masuk memahami 4 jenis email press release: konten di body (teks + gambar inline/ber-link), pemberitahuan + lampiran, ringkasan + lampiran, dan link cloud (+password).
* Satu tombol "Proses rilis" menggabungkan isi email + semua lampiran + file dari link cloud; AI diberi tahu bahwa isi email bisa hanya ringkasan.
* Link cloud: Dropbox (file & folder .zip), Google Drive (file publik), Google Docs diunduh otomatis. Link berpassword/lainnya (Box, OneDrive, WeTransfer, MEGA, dll.) ditampilkan dengan password + tombol salin; file hasil unduhan cukup diseret ke kolom upload dan otomatis digabung.
* Video YouTube dari body email, teks, dan hyperlink di PDF/DOCX disematkan di artikel (AI menaruhnya di tempat yang relevan).
* Deteksi embargo: peringatan merah bila press release menyebut waktu embargo.
* Skrip Apps Script v2: gambar inline ikut terkirim, lampiran .doc dikonversi ke .docx lewat Google Drive, lampiran dikirim satu per satu mengikuti batas upload hosting, lampiran yang dilewati tercatat. WAJIB salin ulang skrip dari halaman pengaturan.

= 1.3.0 =
* Kotak Masuk Press Release: email berlabel tertentu di Gmail dikirim otomatis (Google Apps Script) dan tampil di atas kolom upload. Rilis hilang dari daftar setelah artikelnya disimpan atau diabaikan; lampirannya ikut dihapus dari server.
* Skrip Apps Script siap salin (URL & kunci sudah terisi) di Settings → GwiGwi Paraphraser → Kotak Masuk Gmail.
* Seluruh fitur plugin kini khusus Administrator (kotak editor, semua proses AJAX, pengaturan).

= 1.2.0 =
* Gambar otomatis: featured image + minimal 1 gambar di artikel. Sumber: gambar di dalam PDF/DOCX press release, lalu pencarian (Openverse gratis berlisensi CC, atau Brave Image Search).
* Panel gambar di editor: ★ jadikan featured, ＋ sisipkan ke artikel, dan cari gambar lain.
* Opini AI: bila kolom opini kosong, AI menulis bagian "Pendapat GwiGwi" (analisis redaksi, tanpa klaim pernah mencoba; fakta di luar sumber ditandai [CEK: …]).
* Perbaikan Yoast/Rank Math: focus keyword & meta description langsung tampil di kotak Yoast, dan disimpan lewat Yoast sendiri (tidak menimpa isian manual).

= 1.1.0 =
* Pilihan penyedia AI: Google Gemini atau Anthropic Claude (default claude-sonnet-5-5, cadangan claude-haiku-5-5).
* Proses AI berjalan di latar belakang dan browser mengecek hasilnya tiap 3 detik, supaya tidak kena timeout Cloudflare (error 524) atau timeout hosting.

= 1.0.1 =
* Coba ulang otomatis (3x, jeda 2 dan 5 detik) saat Gemini sibuk (503/500/504) atau rate limit (429).
* Model cadangan otomatis (default gemini-3.5-flash-lite) bila model utama tetap sibuk.
