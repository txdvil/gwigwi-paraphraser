<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GWP_Metabox {

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ), 5, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'quick_schedule' ) );
		// 1) Sebelum post disimpan: titipkan keyword/meta ke field form milik Yoast & Rank Math,
		//    supaya plugin SEO itu sendiri yang menyimpan + mengindeks (indexable Yoast ikut ter-update).
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'inject_seo_fields' ), 1, 2 );
		// 2) Cadangan: setelah plugin SEO menyimpan, isi meta yang masih kosong.
		//    (999 tetap lebih awal dari watcher indexable Yoast yang berjalan di PHP_INT_MAX.)
		add_action( 'wp_insert_post', array( __CLASS__, 'save' ), 999, 2 );
		// Sorotan kuning untuk klaim [CEK: …] di editor.
		add_filter( 'the_editor_content', array( __CLASS__, 'editor_marks' ), 5, 2 ); // sebelum format_for_editor (10).
		add_filter( 'tiny_mce_before_init', array( __CLASS__, 'mce_style' ) );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'clean_marks' ), 5 );
	}

	/** Tombol jadwal cepat di kotak Publish (artikel yang belum terbit). */
	public static function quick_schedule( $post ) {
		if ( ! current_user_can( 'manage_options' ) || ! in_array( $post->post_type, self::post_types(), true ) || in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			return;
		}
		?>
		<div class="misc-pub-section gwp-qs" id="gwp_qs">
			<span class="gwp-qs-label">⏱ Jadwal cepat:</span>
			<span class="gwp-qs-btns">
				<button type="button" class="button button-small" data-add="60">+1 jam</button>
				<button type="button" class="button button-small" data-add="180">+3 jam</button>
				<button type="button" class="button button-small" data-at="tomorrow-08">Besok 08:00</button>
			</span>
			<select id="gwp_qs_pick" aria-label="Pilih jam terbit"><option value="">Pilih jam…</option></select>
			<button type="button" class="button-link gwp-qs-reset" hidden>Batal (terbit sekarang)</button>
			<div class="gwp-queue-row">
				<button type="button" class="button button-primary gwp-queue-btn" title="Jadwalkan otomatis pada waktu acak <?php echo esc_attr( (int) GWP_Settings::get( 'queue_min' ) . ' menit – ' . round( GWP_Settings::get( 'queue_max' ) / 60, 1 ) . ' jam' ); ?> ke depan">⇢ Masukkan Antrian</button>
				<span class="gwp-queue-info"></span>
			</div>
		</div>
		<?php
	}

	const CEK_STYLE = 'mark.gwp-cek{background:#ffe94d;color:#1d2327;padding:0 2px;border-radius:2px;box-shadow:0 0 0 1px #f0c000;}';

	/** Bungkus [CEK: …] yang belum disorot dengan <mark class="gwp-cek">. */
	public static function mark_cek( $html ) {
		return preg_replace( '/(?<!<mark class="gwp-cek">)\[CEK:[^\]<]*\]/u', '<mark class="gwp-cek">$0</mark>', (string) $html );
	}

	public static function editor_marks( $content, $editor = 'tinymce' ) {
		if ( ! current_user_can( 'manage_options' ) || false === strpos( (string) $content, '[CEK:' ) ) {
			return $content;
		}
		return self::mark_cek( $content ); // masih HTML mentah; di-escape oleh format_for_editor sesudahnya.
	}

	public static function mce_style( $init ) {
		$init['content_style'] = ( isset( $init['content_style'] ) ? $init['content_style'] . ' ' : '' ) . self::CEK_STYLE;
		return $init;
	}

	/** Saat disimpan: buang sorotan dari klaim yang sudah diperiksa (teks [CEK: …] sudah dihapus/diubah). */
	public static function clean_marks( $data ) {
		if ( empty( $data['post_content'] ) || false === strpos( $data['post_content'], 'gwp-cek' ) ) {
			return $data;
		}
		$c = wp_unslash( $data['post_content'] );
		$c = preg_replace_callback( '#<mark class="gwp-cek">(.*?)</mark>#su', function ( $m ) {
			return false !== strpos( $m[1], '[CEK:' ) ? $m[0] : $m[1];
		}, $c );
		$data['post_content'] = wp_slash( $c );
		return $data;
	}

	public static function post_types() {
		return apply_filters( 'gwp_post_types', array( 'post' ) );
	}

	public static function add( $post_type, $post ) {
		if ( ! in_array( $post_type, self::post_types(), true ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return; // Plugin ini khusus administrator.
		}
		if ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
			return; // Plugin ini untuk Classic Editor.
		}
		add_meta_box( 'gwp_box', GWP_Settings::menu_title(), array( __CLASS__, 'render' ), $post_type, 'side', 'high' );
	}

	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, self::post_types(), true ) || $screen->is_block_editor() ) {
			return;
		}
		if ( ! empty( $_GET['gwp_inbox'] ) ) { // phpcs:ignore
			GWP_Inbox::mark_opened( (int) $_GET['gwp_inbox'] ); // phpcs:ignore — dibuka dari Kotak Masuk: hilang dari daftar
		}
		wp_enqueue_style( 'gwp-editor', GWP_URL . 'assets/css/editor.css', array(), GWP_VERSION );
		wp_enqueue_script( 'gwp-pdfjs', GWP_URL . 'assets/vendor/pdf.min.js', array(), '3.11.174', true );
		wp_enqueue_script( 'gwp-mammoth', GWP_URL . 'assets/vendor/mammoth.browser.min.js', array(), '1.x', true );
		wp_enqueue_script( 'gwp-editor', GWP_URL . 'assets/js/editor.js', array( 'jquery', 'gwp-pdfjs', 'gwp-mammoth' ), GWP_VERSION, true );
		wp_localize_script( 'gwp-editor', 'GWP', array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'gwp_nonce' ),
			'worker'    => GWP_URL . 'assets/vendor/pdf.worker.min.js',
			'maxMb'     => (int) GWP_Settings::get( 'max_file_mb' ),
			'chunk'     => (int) GWP_Settings::get( 'chunk_threshold' ),
			'hasKey'    => GWP_AI::has_key(),
			'provider'  => 'claude' === GWP_Settings::get( 'provider' ) ? 'Claude' : 'Gemini',
			'settings'  => GWP_Admin_Menu::settings_url(),
			'inboxDays'     => GWP_Inbox::days(),
			'autoInbox'     => isset( $_GET['gwp_inbox'] ) ? (int) $_GET['gwp_inbox'] : 0, // phpcs:ignore
			'autoParaphrase' => (int) GWP_Settings::get( 'inbox_auto_paraphrase' ),
			'inboxSettings' => GWP_Admin_Menu::settings_url( 'gmail' ),
			'inboxPage'     => admin_url( 'admin.php?page=' . GWP_Admin_Menu::TOP ),
			'imageAuto'   => (bool) GWP_Settings::get( 'image_auto' ),
			'imageSearch' => GWP_Settings::get( 'image_search' ),
			'defaultCat' => (int) get_option( 'default_category' ),
			'opinionHeading' => GWP_Settings::opinion_auto() ? '' : GWP_Settings::opinion_heading(),
			'brand'          => GWP_Settings::brand(),
			'titleAlts'      => ( isset( $GLOBALS['post'] ) && $GLOBALS['post'] instanceof WP_Post && get_post_meta( $GLOBALS['post']->ID, '_gwp_server_saved', true ) ) ? array_values( (array) get_post_meta( $GLOBALS['post']->ID, '_gwp_title_alts', true ) ) : array(),
			'icon'       => get_site_icon_url( 192 ),
			'tzOffset'   => (int) wp_timezone()->getOffset( new DateTime( 'now' ) ),
			'embedKey'   => GWP_YouTube::embed_key(),
			'ytEmbed'    => ( function () {
				global $post;
				$vid = $post ? (string) get_post_meta( $post->ID, '_gwp_yt_id', true ) : '';
				return $vid ? GWP_YouTube::embed_code( $vid, (string) get_post_meta( $post->ID, '_gwp_yt_title', true ) ) : '';
			} )(),
			'postMaxMb' => round( wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) ) / 1048576, 1 ),
		) );
	}

	public static function render( $post ) {
		$o = GWP_Settings::get();
		wp_nonce_field( 'gwp_save', 'gwp_save_nonce' );
		?>
		<div class="gwp">
			<?php if ( ! GWP_AI::has_key() ) : ?>
				<p class="gwp-warn">API key <?php echo 'claude' === $o['provider'] ? 'Claude' : 'Gemini'; ?> belum diisi. <a href="<?php echo esc_url( GWP_Admin_Menu::settings_url() ); ?>">Atur di sini</a>.</p>
			<?php endif; ?>

			<?php // Daftar Kotak Masuk hanya di halaman plugin; di editor tampil rilis yang sedang diproses saja. ?>
			<div class="gwp-inbox" id="gwp_inbox" hidden>
				<p class="gwp-inbox-head"><strong>Rilis dari Kotak Masuk</strong></p>
				<ul id="gwp_inbox_list" class="gwp-inbox-list"></ul>
			</div>
			<p class="gwp-or" id="gwp_inbox_or" hidden><span>atau upload file</span></p>
			<p class="gwp-hint gwp-inbox-link" id="gwp_inbox_link">Rilis dari Gmail, RSS &amp; YouTube ada di <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . GWP_Admin_Menu::TOP ) ); ?>">Kotak Masuk</a>.</p>

			<label class="gwp-drop" for="gwp_file">
				<input type="file" id="gwp_file" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document">
				<span class="gwp-drop-text">Pilih atau seret file <strong>PDF / DOCX</strong></span>
			</label>

			<p class="gwp-or"><span>atau dari URL</span></p>
			<div class="gwp-url-row">
				<input type="url" id="gwp_url" placeholder="https://… (halaman press release / link PDF)" aria-label="URL press release">
				<button type="button" class="button" id="gwp_url_go">Ambil</button>
			</div>
			<details id="gwp_paste_box" class="gwp-paste">
				<summary>atau tempel teks</summary>
				<textarea id="gwp_paste" rows="6" placeholder="Tempel isi rilis/artikel di sini (mis. dari halaman yang tidak bisa dibaca otomatis)"></textarea>
				<button type="button" class="button button-small" id="gwp_paste_go">Tambahkan sebagai sumber</button>
			</details>
			<ul id="gwp_url_list" class="gwp-url-list" hidden></ul>

			<div class="gwp-row">
				<select id="gwp_language" aria-label="Bahasa">
					<option value="id" <?php selected( $o['language'], 'id' ); ?>>ID</option>
					<option value="en" <?php selected( $o['language'], 'en' ); ?>>EN</option>
				</select>
				<select id="gwp_tone" aria-label="Gaya">
					<option value="santai" <?php selected( $o['tone'], 'santai' ); ?>>Santai</option>
					<option value="netral" <?php selected( $o['tone'], 'netral' ); ?>>Netral</option>
					<option value="formal" <?php selected( $o['tone'], 'formal' ); ?>>Formal</option>
				</select>
				<select id="gwp_length" aria-label="Panjang">
					<option value="pendek" <?php selected( $o['length'], 'pendek' ); ?>>Pendek</option>
					<option value="sedang" <?php selected( $o['length'], 'sedang' ); ?>>Sedang</option>
					<option value="panjang" <?php selected( $o['length'], 'panjang' ); ?>>Panjang</option>
				</select>
			</div>

			<p><label for="gwp_source">Sumber (nama/URL)</label>
				<input type="text" id="gwp_source" class="widefat" placeholder="mis. Press release Nintendo Indonesia"></p>

			<p><label for="gwp_opinion">Opini / kesan saya <span class="gwp-hint">(opsional)</span></label>
				<textarea id="gwp_opinion" class="widefat" rows="3" placeholder="mis. Menurut saya ini layak dicoba karena…, tapi kurangnya…"></textarea>
				<?php if ( $o['opinion_ai'] ) : ?>
					<label class="gwp-check"><input type="checkbox" id="gwp_ai_opinion" checked> Jika kosong, AI menulis <?php echo esc_html( GWP_Settings::opinion_auto() ? 'bagian analisis penutup' : '"' . GWP_Settings::opinion_heading() . '"' ); ?></label>
				<?php endif; ?>
			</p>

			<details>
				<summary>Opsi lanjutan</summary>
				<p><label for="gwp_instructions">Instruksi tambahan</label>
					<textarea id="gwp_instructions" class="widefat" rows="2" placeholder="mis. Fokus ke harga & tanggal rilis Indonesia"></textarea></p>
				<p><label for="gwp_mode">Jika editor sudah berisi</label>
					<select id="gwp_mode" class="widefat">
						<option value="replace">Ganti isi lama</option>
						<option value="append">Tambahkan di bawah</option>
					</select></p>
			</details>

			<button type="button" class="button button-primary button-large gwp-go" id="gwp_go" disabled>Parafrase &amp; isi editor</button>
			<label class="gwp-notify-opt"><input type="checkbox" id="gwp_notify" checked> 🔔 Beri tahu saat selesai (notifikasi &amp; bunyi)</label>
			<div id="gwp_status" class="gwp-status" aria-live="polite"></div>
			<div id="gwp_dupe" class="gwp-dupe" hidden></div>

			<div id="gwp_result" class="gwp-result" hidden>
				<p><label for="gwp_focus_kw">Focus keyword</label>
					<input type="text" id="gwp_focus_kw" name="gwp_focus_kw" class="widefat"></p>
				<p><label for="gwp_meta_desc">Meta description <span id="gwp_meta_count" class="gwp-hint"></span></label>
					<textarea id="gwp_meta_desc" name="gwp_meta_desc" class="widefat" rows="3"></textarea></p>
				<p class="gwp-hint" id="gwp_seo_note">Disimpan ke Yoast / Rank Math (jika aktif) saat post disimpan.</p>
				<p id="gwp_todo" class="gwp-warn" hidden></p>
			</div>

			<?php
			// Panel gambar selalu tampil (juga saat menulis manual tanpa parafrase), kecuali pencarian gambar dimatikan.
			$img_names = array( 'google' => 'Google Images', 'brave' => 'Brave', 'openverse' => 'Openverse' );
			$img_prov  = $img_names[ $o['image_search'] ] ?? '';
			?>
			<div id="gwp_images" class="gwp-images"<?php echo $img_prov ? '' : ' hidden'; ?>>
				<p class="gwp-images-head"><strong>Gambar</strong> <span id="gwp_img_status" class="gwp-hint"></span></p>
				<div id="gwp_img_grid" class="gwp-img-grid"></div>
				<div class="gwp-row gwp-img-search">
					<input type="text" id="gwp_img_q" placeholder="<?php echo esc_attr( 'Cari gambar' . ( $img_prov ? ' di ' . $img_prov : '' ) . '… (kosong = pakai judul)' ); ?>" aria-label="Kata kunci gambar">
					<button type="button" class="button" id="gwp_img_find"<?php disabled( 'none', $o['image_search'] ); ?>>Cari</button>
				</div>
				<p class="gwp-hint">★ = jadikan featured image, ＋ = sisipkan ke artikel (di posisi kursor, atau setelah paragraf pertama).</p>
			</div>

			<input type="hidden" name="gwp_inbox_id" id="gwp_inbox_id" value="">
			<input type="hidden" name="gwp_source_hash" id="gwp_source_hash" value="">
			<input type="hidden" name="gwp_embargo_ts" id="gwp_embargo_ts" value="<?php echo esc_attr( (string) get_post_meta( $post->ID, '_gwp_embargo_ts', true ) ); ?>">
			<input type="hidden" name="gwp_source_file" id="gwp_source_file" value="">
		</div>
		<?php
	}

	private static function our_seo_values() {
		if ( empty( $_POST['gwp_save_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['gwp_save_nonce'] ), 'gwp_save' ) ) { // phpcs:ignore
			return null;
		}
		return array(
			'desc' => isset( $_POST['gwp_meta_desc'] ) ? sanitize_text_field( wp_unslash( $_POST['gwp_meta_desc'] ) ) : '',
			'kw'   => isset( $_POST['gwp_focus_kw'] ) ? sanitize_text_field( wp_unslash( $_POST['gwp_focus_kw'] ) ) : '',
		);
	}

	/** Isi field form Yoast/Rank Math yang kosong dengan hasil plugin ini (hanya jika penulis tidak mengisinya sendiri). */
	public static function inject_seo_fields( $data, $postarr ) {
		$v = self::our_seo_values();
		if ( ! $v || ( ! $v['kw'] && ! $v['desc'] ) ) {
			return $data;
		}
		$map = array(
			'yoast_wpseo_focuskw'     => $v['kw'],   // Yoast (prefix form: yoast_wpseo_)
			'yoast_wpseo_metadesc'    => $v['desc'],
			'rank_math_focus_keyword' => $v['kw'],   // Rank Math
			'rank_math_description'   => $v['desc'],
		);
		foreach ( $map as $field => $value ) {
			if ( '' !== $value && isset( $_POST[ $field ] ) && '' === trim( (string) wp_unslash( $_POST[ $field ] ) ) ) { // phpcs:ignore
				$_POST[ $field ] = wp_slash( $value ); // phpcs:ignore
			}
		}
		return $data;
	}

	public static function save( $post_id, $post ) {
		if ( empty( $_POST['gwp_save_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['gwp_save_nonce'] ), 'gwp_save' ) ) { // phpcs:ignore
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Rilis dari Kotak Masuk yang dipakai untuk artikel ini: tandai selesai (hilang dari daftar).
		$inbox_id = isset( $_POST['gwp_inbox_id'] ) ? (int) $_POST['gwp_inbox_id'] : 0; // phpcs:ignore
		if ( $inbox_id ) {
			GWP_Inbox::mark( $inbox_id, 'done', $post_id );
		}

		$desc = isset( $_POST['gwp_meta_desc'] ) ? sanitize_text_field( wp_unslash( $_POST['gwp_meta_desc'] ) ) : '';
		$kw   = isset( $_POST['gwp_focus_kw'] ) ? sanitize_text_field( wp_unslash( $_POST['gwp_focus_kw'] ) ) : '';

		if ( $desc || $kw ) {
			// Cadangan: hanya isi jika masih kosong, supaya tidak menimpa isian manual penulis di kotak Yoast/Rank Math.
			$fill = function ( $key, $value ) use ( $post_id ) {
				if ( '' !== $value && '' === (string) get_post_meta( $post_id, $key, true ) ) {
					update_post_meta( $post_id, $key, $value );
				}
			};
			if ( defined( 'WPSEO_VERSION' ) ) {
				$fill( '_yoast_wpseo_metadesc', $desc );
				$fill( '_yoast_wpseo_focuskw', $kw );
			}
			if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
				$fill( 'rank_math_description', $desc );
				$fill( 'rank_math_focus_keyword', $kw );
			}
			// Selalu simpan salinan sendiri juga.
			update_post_meta( $post_id, '_gwp_meta_description', $desc );
			update_post_meta( $post_id, '_gwp_focus_keyword', $kw );
		}

		if ( isset( $_POST['gwp_embargo_ts'] ) ) { // phpcs:ignore
			$emb = (int) $_POST['gwp_embargo_ts']; // phpcs:ignore
			if ( $emb ) {
				update_post_meta( $post_id, '_gwp_embargo_ts', $emb );
			}
		}
		$hash = isset( $_POST['gwp_source_hash'] ) ? preg_replace( '/[^a-f0-9]/', '', wp_unslash( $_POST['gwp_source_hash'] ) ) : ''; // phpcs:ignore
		$file = isset( $_POST['gwp_source_file'] ) ? sanitize_file_name( wp_unslash( $_POST['gwp_source_file'] ) ) : '';
		if ( 32 === strlen( $hash ) ) {
			update_post_meta( $post_id, '_gwp_source_hash', $hash );
			update_post_meta( $post_id, '_gwp_source_file', $file );

			$hist = (array) get_option( 'gwp_history', array() );
			$hist = array_values( array_filter( $hist, function ( $h ) use ( $hash, $post_id ) {
				return ! ( $h['hash'] === $hash && (int) $h['post_id'] === (int) $post_id );
			} ) );
			$hist[] = array( 'hash' => $hash, 'file' => $file, 'post_id' => (int) $post_id, 'time' => time() );
			update_option( 'gwp_history', array_slice( $hist, -300 ), false );
		}
	}
}
