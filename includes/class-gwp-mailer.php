<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kirim email ke kontak saat artikel dipublish.
 *  - Daftar kontak (nama, perusahaan, email) di Settings → GwiGwi Kontak Email.
 *  - Pilih satu/lebih kontak per artikel; pengirim press release dari Kotak Masuk otomatis terpilih
 *    (atau ditawarkan untuk ditambahkan bila belum ada di kontak).
 *  - Email dikirim bergiliran dengan jeda (default 1 menit) lewat WP-Cron agar tidak dianggap spam.
 *  - Email ke pengirim rilis bisa dikirim sebagai balasan di thread email aslinya.
 */
class GWP_Mailer {

	const OPT      = 'gwp_contacts';
	const OPT_SET  = 'gwp_mail_settings';
	const CAP      = 'manage_options';
	const HOOK     = 'gwp_mail_send';
	const PAGE     = 'gwigwi-contacts';

	public static function init() {
		add_action( 'admin_post_gwp_contacts_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_gwp_contacts_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_gwp_mail_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_gwp_contacts_legacy', array( __CLASS__, 'handle_legacy' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ), 6, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_insert_post', array( __CLASS__, 'save_post' ), 1000, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'send_one' ), 10, 2 );
	}

	/* ================= Data ================= */

	public static function settings() {
		$d = array(
			'subject'      => 'Artikel tayang: {judul}',
			'body'         => "Halo {nama},\n\nTerima kasih atas informasinya. Artikel berikut sudah tayang di {situs}:\n\n{judul}\n{link}\n\nSalam,\nRedaksi {situs}",
			'from_name'    => get_bloginfo( 'name' ),
			'from_email'   => '',
			'reply_to'     => '',
			'gap'          => 1,
			'thread_reply' => 1,
			'auto_sender'  => 1,
			'auto_add'     => 1,
			'bcc'          => '',
			'body_type'    => 'text',
		);
		return wp_parse_args( (array) get_option( self::OPT_SET, array() ), $d );
	}

	public static function contacts() {
		$c = get_option( self::OPT, array() );
		return is_array( $c ) ? array_values( array_filter( $c, function ( $x ) {
			return is_array( $x ) && ! empty( $x['email'] );
		} ) ) : array();
	}

	public static function contact_id( $email ) {
		return substr( md5( strtolower( trim( $email ) ) ), 0, 12 );
	}

	private static function save_contacts( $list ) {
		$out  = array();
		$seen = array();
		foreach ( $list as $c ) {
			$email = sanitize_email( $c['email'] ?? '' );
			if ( ! is_email( $email ) || isset( $seen[ strtolower( $email ) ] ) ) {
				continue;
			}
			$seen[ strtolower( $email ) ] = true;
			$row = array(
				'id'      => self::contact_id( $email ),
				'name'    => sanitize_text_field( $c['name'] ?? '' ),
				'company' => sanitize_text_field( $c['company'] ?? '' ),
				'email'   => $email,
			);
			if ( ! empty( $c['auto'] ) ) {
				$row['auto'] = 1; // ditambahkan otomatis dari Kotak Masuk, belum diperiksa.
			}
			$out[] = $row;
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['company'] . $a['name'], $b['company'] . $b['name'] );
		} );
		update_option( self::OPT, $out, false );
		return $out;
	}

	/**
	 * Tambahkan pengirim press release ke kontak bila belum ada (dipanggil saat email masuk Kotak Masuk).
	 * Nama dari tampilan email (atau bagian depan alamat), perusahaan ditebak dari domain;
	 * nanti diperbaiki AI dari isi rilis. Ditandai "otomatis" agar mudah diperiksa.
	 */
	public static function auto_add_sender( $raw_address ) {
		if ( ! self::settings()['auto_add'] ) {
			return false;
		}
		list( $name, $email ) = self::parse_address( $raw_address );
		if ( ! is_email( $email ) || preg_match( '/^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|notifications?)@/i', $email ) ) {
			return false;
		}
		$list = self::contacts();
		foreach ( $list as $c ) {
			if ( strtolower( $c['email'] ) === strtolower( $email ) ) {
				return false;
			}
		}
		if ( '' === $name ) {
			$local = strstr( $email, '@', true );
			$name  = ucwords( str_replace( array( '.', '_', '-' ), ' ', $local ) );
		}
		$list[] = array( 'name' => $name, 'company' => self::guess_company( $email ), 'email' => $email, 'auto' => 1 );
		self::save_contacts( $list );
		return true;
	}

	/** Perbarui perusahaan kontak otomatis dengan nama resmi hasil bacaan AI (kontak yang sudah Anda periksa tidak diubah). */
	public static function update_auto_company( $raw_address, $company ) {
		list( , $email ) = self::parse_address( $raw_address );
		$company = trim( (string) $company );
		if ( ! $email || '' === $company ) {
			return;
		}
		$list    = self::contacts();
		$changed = false;
		foreach ( $list as &$c ) {
			if ( strtolower( $c['email'] ) === strtolower( $email ) && ! empty( $c['auto'] ) && $c['company'] !== $company ) {
				$c['company'] = $company;
				$changed      = true;
			}
		}
		unset( $c );
		if ( $changed ) {
			self::save_contacts( $list );
		}
	}

	/* ---------- Impor dari plugin kirim email lama ---------- */

	/** Cari option WordPress yang berisi daftar kontak (dari plugin lain). [option_name => [kontak, ...]] */
	public static function find_legacy_contacts() {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_value LIKE 'a:%' AND option_value LIKE '%@%' AND option_name NOT LIKE '\_%' AND option_name NOT IN ('gwp_contacts','gwp_mail_settings','gwp_settings','admin_email','new_admin_email') AND option_name NOT LIKE 'gwp\_%' LIMIT 300" ); // phpcs:ignore
		$found = array();
		foreach ( (array) $rows as $r ) {
			$val = maybe_unserialize( $r->option_value );
			$list = self::extract_contacts( $val );
			if ( count( $list ) >= 1 ) {
				$found[ $r->option_name ] = $list;
			}
		}
		return $found;
	}

	/** Ambil kontak dari struktur array apa pun yang berisi email (+ nama/perusahaan). */
	private static function extract_contacts( $val, $depth = 0 ) {
		if ( ! is_array( $val ) || $depth > 3 ) {
			return array();
		}
		$out = array();
		foreach ( $val as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$email = '';
			$name  = '';
			$co    = '';
			foreach ( $item as $k => $v ) {
				if ( ! is_scalar( $v ) ) {
					continue;
				}
				$k = strtolower( (string) $k );
				$v = trim( (string) $v );
				if ( ! $email && is_email( $v ) ) {
					$email = $v;
				} elseif ( preg_match( '/^(name|nama|full_?name|contact_?name)$/', $k ) ) {
					$name = $v;
				} elseif ( preg_match( '/^(company|perusahaan|company_?name|organi[sz]ation|org|instansi|media)$/', $k ) ) {
					$co = $v;
				}
			}
			if ( $email ) {
				$out[] = array( 'name' => $name, 'company' => $co, 'email' => $email );
			} else {
				$out = array_merge( $out, self::extract_contacts( $item, $depth + 1 ) ); // bersarang (mis. ['contacts' => [...]]).
			}
		}
		return $out;
	}

	public static function handle_legacy() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		check_admin_referer( 'gwp_contacts_legacy' );
		$opt   = sanitize_key( wp_unslash( $_POST['option'] ?? '' ) ); // phpcs:ignore
		$found = self::find_legacy_contacts();
		$n     = 0;
		if ( isset( $found[ $opt ] ) ) {
			$list = self::contacts();
			$idx  = array();
			foreach ( $list as $i => $c ) {
				$idx[ strtolower( $c['email'] ) ] = $i;
			}
			foreach ( $found[ $opt ] as $c ) {
				$k = strtolower( $c['email'] );
				if ( isset( $idx[ $k ] ) ) {
					$list[ $idx[ $k ] ] = $c; // data plugin lama dianggap sudah benar.
				} else {
					$idx[ $k ] = count( $list );
					$list[]    = $c;
				}
				$n++;
			}
			self::save_contacts( $list );
			$done         = (array) get_option( 'gwp_legacy_imported', array() );
			$done[ $opt ] = time();
			update_option( 'gwp_legacy_imported', $done, false );
		}
		$msg = $n ? $n . ' kontak diimpor dari plugin lama. Jangan lupa nonaktifkan plugin lama agar email tidak terkirim dua kali.' : 'Tidak ada kontak yang diimpor.';
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'gwp_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function find_contact( $id ) {
		foreach ( self::contacts() as $c ) {
			if ( $c['id'] === $id ) {
				return $c;
			}
		}
		return null;
	}

	/** Pecah "Nama <email@x>" → [nama, email]. */
	public static function parse_address( $raw ) {
		$raw = trim( (string) $raw );
		if ( preg_match( '/^\s*"?([^"<]*?)"?\s*<([^>]+)>/', $raw, $m ) ) {
			return array( trim( $m[1] ), sanitize_email( $m[2] ) );
		}
		return array( '', sanitize_email( $raw ) );
	}

	/** Tebak nama perusahaan dari domain email (pr@samsung.co.id → Samsung). Abaikan domain email umum. */
	public static function guess_company( $email ) {
		$domain = strtolower( substr( strrchr( (string) $email, '@' ), 1 ) );
		if ( ! $domain || preg_match( '/^(gmail|googlemail|yahoo|ymail|hotmail|outlook|live|icloud|me|aol|proton(mail)?|gmx|zoho|mail)\./', $domain ) ) {
			return '';
		}
		$parts = explode( '.', $domain );
		// Buang TLD dan sub-TLD (co.id, com.sg, ...), ambil label terakhir yang tersisa.
		while ( count( $parts ) > 1 && ( strlen( end( $parts ) ) <= 3 || in_array( end( $parts ), array( 'info', 'asia' ), true ) ) ) {
			array_pop( $parts );
		}
		$name = end( $parts );
		return $name ? ucwords( str_replace( array( '-', '_' ), ' ', $name ) ) : '';
	}

	/* ================= Halaman Kontak ================= */


	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s    = self::settings();
		$list = self::contacts();
		$msg  = isset( $_GET['gwp_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['gwp_msg'] ) ) : ''; // phpcs:ignore
		?>
		<div class="wrap gwp-contacts">
			<h1><?php echo esc_html( GWP_Settings::brand() ); ?> Kontak Email</h1>
			<p>Kontak yang bisa dipilih di editor untuk dikirimi email saat artikel dipublish. Pengirim press release dari Kotak Masuk otomatis terpilih.</p>
			<?php if ( $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<?php
			$legacy = array_diff_key( self::find_legacy_contacts(), (array) get_option( 'gwp_legacy_imported', array() ) );
			if ( $legacy ) :
				?>
				<div class="notice notice-info" style="padding:10px 12px">
					<p><strong>Ditemukan daftar kontak dari plugin lain</strong> (kemungkinan plugin kirim email yang lama):</p>
					<?php foreach ( $legacy as $opt => $items ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:6px 0">
							<input type="hidden" name="action" value="gwp_contacts_legacy">
							<input type="hidden" name="option" value="<?php echo esc_attr( $opt ); ?>">
							<?php wp_nonce_field( 'gwp_contacts_legacy' ); ?>
							<code><?php echo esc_html( $opt ); ?></code>: <?php echo count( $items ); ?> kontak
							(<?php echo esc_html( implode( ', ', array_slice( array_map( function ( $c ) { return $c['name'] ? $c['name'] : $c['email']; }, $items ), 0, 4 ) ) ); ?><?php echo count( $items ) > 4 ? ', …' : ''; ?>)
							<?php submit_button( 'Impor kontak', 'primary small', 'gwp_legacy_go', false ); ?>
						</form>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php
			$auto_n = count( array_filter( $list, function ( $c ) {
				return ! empty( $c['auto'] );
			} ) );
			if ( $auto_n ) :
				?>
				<div class="notice notice-warning"><p><strong><?php echo (int) $auto_n; ?> kontak ditambahkan otomatis</strong> dari Kotak Masuk (ditandai kuning). Periksa nama &amp; perusahaannya, lalu klik Simpan: tanda otomatis akan hilang.</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="gwp_contacts_save">
				<?php wp_nonce_field( 'gwp_contacts_save' ); ?>

				<h2>Daftar kontak <span class="count">(<?php echo count( $list ); ?>)</span></h2>
				<p><input type="search" id="gwp_c_filter" placeholder="Cari nama, perusahaan, atau email…" class="regular-text"></p>
				<table class="widefat striped gwp-c-table">
					<thead><tr><th style="width:28%">Nama</th><th style="width:26%">Perusahaan</th><th>Email</th><th style="width:60px">Hapus</th></tr></thead>
					<tbody id="gwp_c_rows">
						<?php
						// Kontak otomatis (perlu diperiksa) tampil paling atas.
						usort( $list, function ( $a, $b ) {
							return (int) ! empty( $b['auto'] ) - (int) ! empty( $a['auto'] );
						} );
						foreach ( $list as $i => $c ) :
							?>
							<tr class="<?php echo ! empty( $c['auto'] ) ? 'gwp-c-auto' : ''; ?>" <?php echo ! empty( $c['auto'] ) ? 'title="Ditambahkan otomatis dari Kotak Masuk: periksa lalu Simpan"' : ''; ?>>
								<td><input type="text" name="contacts[<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $c['name'] ); ?>" class="widefat"></td>
								<td><input type="text" name="contacts[<?php echo (int) $i; ?>][company]" value="<?php echo esc_attr( $c['company'] ); ?>" class="widefat"></td>
								<td><input type="email" name="contacts[<?php echo (int) $i; ?>][email]" value="<?php echo esc_attr( $c['email'] ); ?>" class="widefat"></td>
								<td style="text-align:center"><input type="checkbox" name="contacts[<?php echo (int) $i; ?>][delete]" value="1" aria-label="Hapus"></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p>
					<button type="button" class="button" id="gwp_c_add">+ Tambah kontak</button>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=gwp_contacts_export' ), 'gwp_contacts_export' ) ); ?>">Ekspor CSV</a>
					<label class="button" style="position:relative;overflow:hidden">Impor CSV…
						<input type="file" name="csv" accept=".csv,text/csv" style="position:absolute;inset:0;opacity:0;cursor:pointer" onchange="document.getElementById('gwp_csv_name').textContent=this.files[0]?this.files[0].name+' (akan diimpor saat disimpan)':''">
					</label>
					<span id="gwp_csv_name" class="description"></span>
				</p>
				<p class="description">Format CSV: <code>nama,perusahaan,email</code> (baris judul boleh ada). Email yang sudah ada akan diperbarui, bukan diduplikasi.</p>

				<h2>Email yang dikirim</h2>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="gwp_m_subject">Subjek</label></th>
						<td><input type="text" id="gwp_m_subject" name="mail[subject]" value="<?php echo esc_attr( $s['subject'] ); ?>" class="large-text"></td></tr>
					<?php $gwp_unknown = array_unique( array_merge( self::unknown_tags( $s['body'] ), self::unknown_tags( $s['subject'] ) ) ); ?>
					<?php if ( $gwp_unknown ) : ?>
						<tr><th></th><td><div class="notice notice-error inline"><p><strong>Penanda tidak dikenal:</strong> <?php echo implode( ' ', array_map( function ( $t ) { return '<code>' . esc_html( $t ) . '</code>'; }, $gwp_unknown ) ); // phpcs:ignore ?>. Penanda ini akan terkirim apa adanya (misalnya gambar rusak). Ganti dengan penanda yang tersedia di bawah.</p></div></td></tr>
					<?php endif; ?>
					<tr><th scope="row">Jenis konten</th>
						<td><label style="margin-right:16px"><input type="radio" name="mail[body_type]" value="html" <?php checked( $s['body_type'], 'html' ); ?>> HTML</label>
							<label><input type="radio" name="mail[body_type]" value="text" <?php checked( $s['body_type'], 'text' ); ?>> Teks biasa</label>
							<p class="description">HTML: isi email dikirim apa adanya (tag, tabel, gaya inline, gambar). Teks biasa: baris baru & link diubah otomatis.</p></td></tr>
					<tr><th scope="row"><label for="gwp_m_body">Isi email</label></th>
						<td><textarea id="gwp_m_body" name="mail[body]" rows="14" class="large-text code" style="font-size:12px"><?php echo esc_textarea( $s['body'] ); ?></textarea>
						<p class="description">Penanda: <code>{nama}</code> <code>{perusahaan}</code> <code>{judul}</code> <code>{link}</code> <code>{ringkasan}</code> <code>{situs}</code> <code>{subjek_rilis}</code> <code>{gambar_url}</code> (URL featured image artikel). Di HTML, pakai mis. <code>&lt;a href="{link}"&gt;{judul}&lt;/a&gt;</code>.</p>
						<p><button type="button" class="button" id="gwp_m_preview_btn">Pratinjau</button></p>
						<iframe id="gwp_m_preview" sandbox="" style="display:none;width:100%;max-width:760px;height:420px;border:1px solid #c3c4c7;background:#fff;border-radius:4px"></iframe></td></tr>
					<tr><th scope="row">Pengirim</th>
						<td><input type="text" name="mail[from_name]" value="<?php echo esc_attr( $s['from_name'] ); ?>" placeholder="Nama pengirim" class="regular-text">
							<input type="email" name="mail[from_email]" value="<?php echo esc_attr( $s['from_email'] ); ?>" placeholder="redaksi@gwigwi.com (kosong = bawaan server/SMTP)" class="regular-text">
							<p class="description">Pakai alamat di domain situs Anda (mis. redaksi@gwigwi.com) agar tidak masuk spam. Sangat disarankan memakai plugin SMTP (mis. WP Mail SMTP) dengan SPF/DKIM aktif.</p></td></tr>
					<tr><th scope="row"><label for="gwp_m_reply">Balasan ke (Reply-To)</label></th>
						<td><input type="email" id="gwp_m_reply" name="mail[reply_to]" value="<?php echo esc_attr( $s['reply_to'] ); ?>" placeholder="opsional, mis. email redaksi yang Anda baca" class="regular-text"></td></tr>
					<tr><th scope="row"><label for="gwp_m_bcc">BCC</label></th>
						<td><input type="text" id="gwp_m_bcc" name="mail[bcc]" value="<?php echo esc_attr( $s['bcc'] ); ?>" placeholder="opsional, pisahkan dengan koma" class="regular-text">
						<p class="description">Salinan tersembunyi untuk setiap email yang dikirim (mis. arsip redaksi).</p></td></tr>
					<tr><th scope="row"><label for="gwp_m_gap">Jeda antar-email</label></th>
						<td><input type="number" min="1" max="30" id="gwp_m_gap" name="mail[gap]" value="<?php echo esc_attr( $s['gap'] ); ?>" class="small-text"> menit</td></tr>
					<tr><th scope="row">Opsi</th>
						<td><label><input type="checkbox" name="mail[auto_add]" value="1" <?php checked( $s['auto_add'] ); ?>> Otomatis <strong>tambahkan pengirim press release baru ke kontak</strong> saat email masuk Kotak Masuk (nama &amp; perusahaan diisi otomatis, bisa diedit di sini)</label><br>
							<label><input type="checkbox" name="mail[auto_sender]" value="1" <?php checked( $s['auto_sender'] ); ?>> Otomatis pilih pengirim press release (dari Kotak Masuk) sebagai penerima</label><br>
							<label><input type="checkbox" name="mail[thread_reply]" value="1" <?php checked( $s['thread_reply'] ); ?>> Email ke pengirim rilis dikirim sebagai <strong>balasan di thread email aslinya</strong> (subjek "Re: …")</label></td></tr>
				</table>
				<?php submit_button( 'Simpan kontak & pengaturan' ); ?>
			</form>

			<h2>Tes kirim</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gwp_mail_test">
				<?php wp_nonce_field( 'gwp_mail_test' ); ?>
				<input type="email" name="to" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" class="regular-text">
				<?php submit_button( 'Kirim email tes', 'secondary', 'gwp_test_go', false ); ?>
				<p class="description">Mengirim contoh email (memakai artikel terbaru) untuk memastikan server bisa mengirim email.</p>
			</form>
		</div>
		<style>.gwp-c-auto td { background: #fcf9e8 !important; } .gwp-c-auto td:first-child { box-shadow: inset 3px 0 0 #dba617; }</style>
		<script>
		(function () {
			var rows = document.getElementById('gwp_c_rows'), n = rows.children.length + 1000;
			document.getElementById('gwp_c_add').addEventListener('click', function () {
				var tr = document.createElement('tr'), i = n++;
				tr.innerHTML = '<td><input type="text" name="contacts[' + i + '][name]" class="widefat" placeholder="Nama"></td>' +
					'<td><input type="text" name="contacts[' + i + '][company]" class="widefat" placeholder="Perusahaan"></td>' +
					'<td><input type="email" name="contacts[' + i + '][email]" class="widefat" placeholder="email@perusahaan.com"></td><td></td>';
				rows.insertBefore(tr, rows.firstChild);
				tr.querySelector('input').focus();
			});
			document.getElementById('gwp_m_preview_btn').addEventListener('click', function () {
				var body = document.getElementById('gwp_m_body').value;
				var html = (document.querySelector('input[name="mail[body_type]"]:checked') || {}).value === 'html';
				var sample = { '{nama}': 'Mina Nagaoka', '{perusahaan}': 'SEGA', '{judul}': <?php echo wp_json_encode( 'Contoh Judul Artikel ' . GWP_Settings::brand() ); ?>, '{link}': <?php echo wp_json_encode( home_url( '/contoh-artikel/' ) ); ?>, '{ringkasan}': 'Ringkasan singkat artikel.', '{situs}': <?php echo wp_json_encode( get_bloginfo( 'name' ) ); ?>, '{subjek_rilis}': 'PRESS RELEASE: Contoh', '{gambar_url}': <?php $gwp_last = get_posts( array( 'numberposts' => 1, 'post_status' => 'publish' ) ); echo wp_json_encode( self::image_url( $gwp_last ? $gwp_last[0] : null ) ); ?> };
				Object.keys(sample).forEach(function (k) { body = body.split(k).join(sample[k]); });
				if (!html) {
					var d = document.createElement('div'); d.textContent = body;
					body = '<div style="font-family:sans-serif;white-space:pre-wrap">' + d.innerHTML.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1">$1</a>') + '</div>';
				}
				var f = document.getElementById('gwp_m_preview');
				f.style.display = 'block';
				f.srcdoc = body; // sandbox tanpa skrip: aman untuk pratinjau
			});
			document.getElementById('gwp_c_filter').addEventListener('input', function () {
				var q = this.value.toLowerCase();
				Array.prototype.forEach.call(rows.children, function (tr) {
					var t = Array.prototype.map.call(tr.querySelectorAll('input[type=text],input[type=email]'), function (i) { return i.value; }).join(' ').toLowerCase();
					tr.style.display = !q || t.indexOf(q) >= 0 ? '' : 'none';
				});
			});
		})();
		</script>
		<?php
	}

	public static function handle_save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		check_admin_referer( 'gwp_contacts_save' );
		$list   = array();
		$posted = array();
		foreach ( (array) ( $_POST['contacts'] ?? array() ) as $c ) { // phpcs:ignore
			$posted[ strtolower( trim( wp_unslash( $c['email'] ?? '' ) ) ) ] = true;
			if ( ! empty( $c['delete'] ) ) {
				continue;
			}
			$list[] = array(
				'name'    => wp_unslash( $c['name'] ?? '' ),
				'company' => wp_unslash( $c['company'] ?? '' ),
				'email'   => wp_unslash( $c['email'] ?? '' ),
			);
		}
		// Kontak yang masuk otomatis saat halaman ini sedang terbuka jangan sampai hilang.
		foreach ( self::contacts() as $c ) {
			if ( ! isset( $posted[ strtolower( $c['email'] ) ] ) ) {
				$list[] = $c;
			}
		}
		$imported = 0;
		if ( ! empty( $_FILES['csv']['tmp_name'] ) && is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) { // phpcs:ignore
			$by_email = array();
			foreach ( $list as $i => $c ) {
				$by_email[ strtolower( trim( $c['email'] ) ) ] = $i;
			}
			$fh = fopen( $_FILES['csv']['tmp_name'], 'r' ); // phpcs:ignore
			while ( $fh && ( $row = fgetcsv( $fh, 0, self::csv_delim( $_FILES['csv']['tmp_name'] ) ) ) !== false ) { // phpcs:ignore
				$row   = array_map( 'trim', $row );
				$email = '';
				foreach ( $row as $k => $v ) {
					if ( is_email( $v ) ) {
						$email = $v;
						unset( $row[ $k ] );
						break;
					}
				}
				if ( ! $email ) {
					continue; // baris judul / tidak valid.
				}
				$row = array_values( $row );
				$c   = array( 'name' => $row[0] ?? '', 'company' => $row[1] ?? '', 'email' => $email );
				$key = strtolower( $email );
				if ( isset( $by_email[ $key ] ) ) {
					$list[ $by_email[ $key ] ] = $c;
				} else {
					$by_email[ $key ] = count( $list );
					$list[]           = $c;
				}
				$imported++;
			}
			if ( $fh ) {
				fclose( $fh ); // phpcs:ignore
			}
		}
		$saved = self::save_contacts( $list );

		$m   = (array) ( $_POST['mail'] ?? array() ); // phpcs:ignore
		$set = array(
			'subject'      => sanitize_text_field( wp_unslash( $m['subject'] ?? '' ) ),
			'body'         => self::clean_body( wp_unslash( $m['body'] ?? '' ), ( $m['body_type'] ?? '' ) === 'html' ),
			'body_type'    => ( $m['body_type'] ?? '' ) === 'html' ? 'html' : 'text',
			'from_name'    => sanitize_text_field( wp_unslash( $m['from_name'] ?? '' ) ),
			'from_email'   => sanitize_email( wp_unslash( $m['from_email'] ?? '' ) ),
			'reply_to'     => sanitize_email( wp_unslash( $m['reply_to'] ?? '' ) ),
			'gap'          => max( 1, min( 30, (int) ( $m['gap'] ?? 1 ) ) ),
			'thread_reply' => empty( $m['thread_reply'] ) ? 0 : 1,
			'auto_sender'  => empty( $m['auto_sender'] ) ? 0 : 1,
			'auto_add'     => empty( $m['auto_add'] ) ? 0 : 1,
			'bcc'          => implode( ', ', array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', wp_unslash( $m['bcc'] ?? '' ) ) ) ), 'is_email' ) ),
		);
		update_option( self::OPT_SET, $set, false );

		$msg = 'Tersimpan: ' . count( $saved ) . ' kontak.' . ( $imported ? ' ' . $imported . ' baris diimpor dari CSV.' : '' );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'gwp_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function csv_delim( $path ) {
		$line = (string) fgets( fopen( $path, 'r' ) ); // phpcs:ignore
		return substr_count( $line, ';' ) > substr_count( $line, ',' ) ? ';' : ',';
	}

	private static function clean_body( $body, $is_html ) {
		if ( ! $is_html ) {
			return sanitize_textarea_field( $body );
		}
		// Template email HTML lengkap (<html>, <style>, tabel) hanya untuk yang berhak unfiltered_html.
		return current_user_can( 'unfiltered_html' ) ? trim( (string) $body ) : wp_kses_post( $body );
	}

	public static function handle_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		check_admin_referer( 'gwp_contacts_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gwigwi-kontak-' . gmdate( 'Ymd' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore
		fputcsv( $out, array( 'nama', 'perusahaan', 'email' ) );
		foreach ( self::contacts() as $c ) {
			fputcsv( $out, array( $c['name'], $c['company'], $c['email'] ) );
		}
		exit;
	}

	public static function handle_test() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Hanya administrator.' );
		}
		check_admin_referer( 'gwp_mail_test' );
		$to    = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) ); // phpcs:ignore
		$posts = get_posts( array( 'numberposts' => 1, 'post_status' => 'publish' ) );
		$err   = '';
		add_action( 'wp_mail_failed', function ( $e ) use ( &$err ) {
			$err = $e->get_error_message();
		} );
		$ok  = is_email( $to ) && self::deliver( $to, array( 'name' => 'Tes', 'company' => GWP_Settings::brand(), 'email' => $to ), $posts ? $posts[0] : null, false );
		$msg = $ok ? 'Email tes terkirim ke ' . $to . '. Cek kotak masuk (dan folder spam).' : 'Email tes GAGAL dikirim' . ( $err ? ': ' . $err : '' ) . '. Pasang plugin SMTP lalu coba lagi.';
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'gwp_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ================= Kotak di editor ================= */

	public static function add_box( $post_type, $post ) {
		if ( ! current_user_can( self::CAP ) || ! in_array( $post_type, GWP_Metabox::post_types(), true ) ) {
			return;
		}
		add_meta_box( 'gwp_mail_box', 'Kirim Email saat Publish', array( __CLASS__, 'render_box' ), $post_type, 'side', 'high' );
	}

	public static function assets( $hook ) {
		if ( ! current_user_can( self::CAP ) || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, GWP_Metabox::post_types(), true ) ) {
			return;
		}
		wp_enqueue_style( 'gwp-editor', GWP_URL . 'assets/css/editor.css', array(), GWP_VERSION );
		wp_enqueue_script( 'gwp-mailer', GWP_URL . 'assets/js/mailer.js', array( 'jquery' ), GWP_VERSION, true );
		wp_localize_script( 'gwp-mailer', 'GWP_MAIL', array(
			'autoSender' => (bool) self::settings()['auto_sender'],
			'contacts'   => self::contacts(),
		) );
	}

	public static function render_box( $post ) {
		$selected = (array) get_post_meta( $post->ID, '_gwp_mail_to', true );
		$log      = self::get_log( $post->ID );
		$src_from = (string) get_post_meta( $post->ID, '_gwp_src_reply', true );
		$src_from = $src_from ? $src_from : (string) get_post_meta( $post->ID, '_gwp_src_from', true );
		list( $sname, $semail ) = self::parse_address( $src_from );
		$s     = self::settings();
		$list  = self::contacts();
		$known = array();
		foreach ( $list as $c ) {
			$known[ strtolower( $c['email'] ) ] = $c['id'];
		}
		// Pengirim rilis yang sudah tersimpan di post dan sudah ada di kontak → terpilih (bila belum pernah diatur).
		if ( $s['auto_sender'] && $semail && isset( $known[ strtolower( $semail ) ] ) && '' === get_post_meta( $post->ID, '_gwp_mail_to', true ) ) {
			$selected[] = $known[ strtolower( $semail ) ];
		}
		wp_nonce_field( 'gwp_mail_save', 'gwp_mail_nonce' );
		$published = in_array( $post->post_status, array( 'publish', 'future' ), true );
		?>
		<div class="gwp-mail">
			<div id="gwp_mail_sender" class="gwp-mail-sender" <?php echo ( $semail && ! isset( $known[ strtolower( $semail ) ] ) ) ? '' : 'hidden'; ?>>
				<p><strong>Pengirim press release</strong> belum ada di kontak:</p>
				<label class="gwp-check"><input type="checkbox" name="gwp_mail_new[add]" id="gwp_mail_new_add" value="1" <?php checked( $semail && ! isset( $known[ strtolower( $semail ) ] ) && $s['auto_sender'] ); ?>> Tambahkan ke kontak &amp; kirimi email</label>
				<input type="text" name="gwp_mail_new[name]" id="gwp_mail_new_name" value="<?php echo esc_attr( $sname ); ?>" placeholder="Nama" class="widefat">
				<input type="text" name="gwp_mail_new[company]" id="gwp_mail_new_company" value="<?php echo esc_attr( self::guess_company( $semail ) ); ?>" placeholder="Perusahaan" class="widefat">
				<input type="email" name="gwp_mail_new[email]" id="gwp_mail_new_email" value="<?php echo esc_attr( $semail ); ?>" placeholder="email" class="widefat">
			</div>

			<?php if ( $list ) : ?>
				<input type="search" id="gwp_mail_filter" class="widefat" placeholder="Cari kontak…">
				<ul class="gwp-mail-list" id="gwp_mail_list">
					<?php
					// Yang terpilih di atas.
					usort( $list, function ( $a, $b ) use ( $selected ) {
						return (int) in_array( $b['id'], $selected, true ) - (int) in_array( $a['id'], $selected, true );
					} );
					foreach ( $list as $c ) :
						$l    = $log[ strtolower( $c['email'] ) ] ?? null;
						$sent = $l && 'sent' === $l['status'];
						$tag  = '';
						if ( $l ) {
							$tag = 'sent' === $l['status'] ? '✓ terkirim ' . wp_date( 'd M H:i', $l['time'] ) : ( 'queued' === $l['status'] ? '⏳ antre ' . wp_date( 'H:i', $l['time'] ) : '✕ gagal' );
						}
						?>
						<li data-email="<?php echo esc_attr( strtolower( $c['email'] ) ); ?>" class="<?php echo $l ? 'is-' . esc_attr( $l['status'] ) : ''; ?>">
							<label>
								<input type="checkbox" name="gwp_mail_to[]" value="<?php echo esc_attr( $c['id'] ); ?>" <?php checked( in_array( $c['id'], $selected, true ) ); ?>>
								<span class="gwp-mail-name"><?php echo esc_html( $c['name'] ? $c['name'] : $c['email'] ); ?></span>
								<span class="gwp-mail-co"><?php echo esc_html( trim( $c['company'] . ' · ' . $c['email'], ' ·' ) ); ?></span>
								<?php if ( $tag ) : ?>
									<span class="gwp-mail-tag" title="<?php echo esc_attr( $l['error'] ?? '' ); ?>"><?php echo esc_html( $tag ); ?></span>
								<?php endif; ?>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="gwp-hint">Belum ada kontak. <a href="<?php echo esc_url( GWP_Admin_Menu::contacts_url() ); ?>">Tambah kontak</a></p>
			<?php endif; ?>

			<?php if ( $log ) : ?>
				<label class="gwp-check"><input type="checkbox" name="gwp_mail_resend" value="1"> Kirim ulang ke kontak terpilih yang sudah dikirimi</label>
			<?php endif; ?>
			<p class="gwp-hint" id="gwp_mail_note">
				<?php echo $published ? 'Kontak terpilih yang belum dikirimi akan dikirimi saat Anda klik Update.' : 'Email dikirim otomatis saat artikel dipublish (termasuk publish terjadwal), jeda ' . (int) $s['gap'] . ' menit antar-email.'; ?>
				<a href="<?php echo esc_url( GWP_Admin_Menu::contacts_url() ); ?>">Kelola kontak</a>
			</p>
		</div>
		<?php
	}

	/* ================= Simpan pilihan & antrekan pengiriman ================= */

	public static function save_post( $post_id, $post ) {
		if ( empty( $_POST['gwp_mail_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['gwp_mail_nonce'] ), 'gwp_mail_save' ) ) { // phpcs:ignore
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$ids = array_map( 'sanitize_key', (array) ( $_POST['gwp_mail_to'] ?? array() ) ); // phpcs:ignore

		// Pengirim rilis baru → tambahkan ke kontak & pilih.
		$new = (array) ( $_POST['gwp_mail_new'] ?? array() ); // phpcs:ignore
		if ( ! empty( $new['add'] ) && is_email( wp_unslash( $new['email'] ?? '' ) ) ) {
			$email = sanitize_email( wp_unslash( $new['email'] ) );
			$list  = self::contacts();
			$found = false;
			foreach ( $list as $c ) {
				if ( strtolower( $c['email'] ) === strtolower( $email ) ) {
					$found = true;
				}
			}
			if ( ! $found ) {
				$list[] = array(
					'name'    => wp_unslash( $new['name'] ?? '' ),
					'company' => wp_unslash( $new['company'] ?? '' ),
					'email'   => $email,
				);
				self::save_contacts( $list );
			}
			array_unshift( $ids, self::contact_id( $email ) );
		}
		// Pengirim rilis (dari Kotak Masuk) selalu dikirimi paling awal.
		$src = (string) get_post_meta( $post_id, '_gwp_src_reply', true );
		$src = $src ? $src : (string) get_post_meta( $post_id, '_gwp_src_from', true );
		list( , $src_email ) = self::parse_address( $src );
		if ( $src_email && in_array( self::contact_id( $src_email ), $ids, true ) ) {
			$sid = self::contact_id( $src_email );
			$ids = array_merge( array( $sid ), array_diff( $ids, array( $sid ) ) );
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		update_post_meta( $post_id, '_gwp_mail_to', $ids );

		if ( 'publish' === $post->post_status ) {
			self::queue( $post_id, ! empty( $_POST['gwp_mail_resend'] ) ); // phpcs:ignore
		}
	}

	/** Publish terjadwal (future → publish) tidak lewat form: ambil pilihan yang tersimpan. */
	public static function on_transition( $new, $old, $post ) {
		if ( 'publish' === $new && 'future' === $old && in_array( $post->post_type, GWP_Metabox::post_types(), true ) ) {
			self::queue( $post->ID, false );
		}
	}

	public static function get_log( $post_id ) {
		$l = get_post_meta( $post_id, '_gwp_mail_log', true );
		return is_array( $l ) ? $l : array();
	}

	/** Antrekan email untuk kontak terpilih yang belum dikirimi, dengan jeda N menit. */
	public static function queue( $post_id, $resend = false ) {
		$ids = (array) get_post_meta( $post_id, '_gwp_mail_to', true );
		if ( ! $ids ) {
			return 0;
		}
		$log  = self::get_log( $post_id );
		$gap  = (int) self::settings()['gap'] * MINUTE_IN_SECONDS;
		$last = time() - $gap; // email pertama langsung.
		foreach ( $log as $l ) {
			if ( 'queued' === $l['status'] ) {
				$last = max( $last, (int) $l['time'] );
			}
		}
		// Jaga jeda juga terhadap antrean artikel lain.
		$last = max( $last, (int) get_option( 'gwp_mail_last_slot', 0 ) );
		$n    = 0;
		foreach ( $ids as $id ) {
			$c = self::find_contact( $id );
			if ( ! $c ) {
				continue;
			}
			$key = strtolower( $c['email'] );
			if ( isset( $log[ $key ] ) && ( 'queued' === $log[ $key ]['status'] || ( 'sent' === $log[ $key ]['status'] && ! $resend ) ) ) {
				continue;
			}
			$when  = max( time(), $last + $gap );
			$last  = $when;
			wp_schedule_single_event( $when, self::HOOK, array( (int) $post_id, $c['email'] ) );
			$log[ $key ] = array( 'name' => $c['name'], 'status' => 'queued', 'time' => $when, 'error' => '' );
			$n++;
		}
		update_post_meta( $post_id, '_gwp_mail_log', $log );
		update_option( 'gwp_mail_last_slot', $last, false );
		if ( $n && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		return $n;
	}

	/* ================= Kirim ================= */

	public static function send_one( $post_id, $email ) {
		$post = get_post( $post_id );
		$log  = self::get_log( $post_id );
		$key  = strtolower( $email );
		if ( ! $post || 'publish' !== $post->post_status || ( isset( $log[ $key ] ) && 'sent' === $log[ $key ]['status'] ) ) {
			return;
		}
		$c = null;
		foreach ( self::contacts() as $x ) {
			if ( strtolower( $x['email'] ) === $key ) {
				$c = $x;
			}
		}
		$c   = $c ? $c : array( 'name' => $log[ $key ]['name'] ?? '', 'company' => '', 'email' => $email );
		$err = '';
		$cb  = function ( $e ) use ( &$err ) {
			$err = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $cb );
		$ok = self::deliver( $email, $c, $post, true );
		remove_action( 'wp_mail_failed', $cb );

		$log          = self::get_log( $post_id ); // baca ulang (bisa berubah selama kirim).
		$log[ $key ] = array( 'name' => $c['name'], 'status' => $ok ? 'sent' : 'failed', 'time' => time(), 'error' => $ok ? '' : ( $err ? $err : 'wp_mail() gagal' ) );
		update_post_meta( $post_id, '_gwp_mail_log', $log );
	}

	/** URL gambar artikel untuk {gambar_url}: featured image (ukuran large) → gambar pertama di konten → ikon situs. */
	public static function image_url( $post ) {
		if ( $post ) {
			$id = get_post_thumbnail_id( $post );
			if ( $id ) {
				$src = wp_get_attachment_image_src( $id, 'large' );
				if ( $src ) {
					return $src[0];
				}
			}
			if ( preg_match( '~<img[^>]+src=["\']([^"\']+)["\']~i', (string) $post->post_content, $m ) ) {
				return $m[1];
			}
		}
		return (string) get_site_icon_url( 512 );
	}

	/**
	 * Encode karakter non-ASCII/spasi di atribut src, href, background
	 * (mis. "—Pngtree—…png"). Banyak aplikasi email & proxy gambar Gmail gagal memuat URL seperti itu.
	 */
	public static function encode_urls( $html ) {
		return preg_replace_callback( '~\b(src|href|background)\s*=\s*(["\'])(.*?)\2~is', function ( $m ) {
			$url = preg_replace_callback( '~[^\x21-\x7E]~u', function ( $c ) {
				return rawurlencode( $c[0] );
			}, $m[3] );
			return $m[1] . '=' . $m[2] . $url . $m[2];
		}, $html );
	}

	/** Penanda {xxx} di template yang tidak dikenal plugin ini. */
	public static function unknown_tags( $text ) {
		$known = array( '{nama}', '{perusahaan}', '{judul}', '{link}', '{ringkasan}', '{situs}', '{subjek_rilis}', '{gambar_url}' );
		preg_match_all( '~\{[a-z_]{2,30}\}~i', (string) $text, $m );
		return array_values( array_diff( array_unique( $m[0] ), $known ) );
	}

	/** Susun & kirim satu email. */
	public static function deliver( $to, $c, $post, $as_thread ) {
		$s     = self::settings();
		$title = $post ? get_the_title( $post ) : 'Contoh judul artikel';
		$link  = $post ? get_permalink( $post ) : home_url( '/' );
		$exc   = $post ? wp_strip_all_tags( get_the_excerpt( $post ) ) : '';
		$src_s = $post ? (string) get_post_meta( $post->ID, '_gwp_src_subject', true ) : '';
		$img   = self::image_url( $post );
		$map   = array(
			'{nama}'         => $c['name'] ? $c['name'] : 'Bapak/Ibu',
			'{perusahaan}'   => $c['company'],
			'{judul}'        => $title,
			'{link}'         => $link,
			'{ringkasan}'    => $exc,
			'{situs}'        => get_bloginfo( 'name' ),
			'{subjek_rilis}' => $src_s,
			'{gambar_url}'   => $img,
		);
		$subject = strtr( $s['subject'], $map );
		if ( 'html' === $s['body_type'] ) {
			$safe = array();
			foreach ( $map as $k => $v ) {
				$safe[ $k ] = in_array( $k, array( '{link}', '{gambar_url}' ), true ) ? esc_url( $v ) : esc_html( $v ); // nilai aman di dalam HTML
			}
			$html = self::encode_urls( strtr( $s['body'], $safe ) );
			if ( false === stripos( $html, '<html' ) ) {
				$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
			}
		} else {
			$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . wpautop( make_clickable( esc_html( strtr( $s['body'], $map ) ) ) ) . '</body></html>';
		}
		// Versi teks (AltBody) agar lebih ramah filter spam & aplikasi email lama.
		$alt = trim( preg_replace( "/\n{3,}/", "\n\n", wp_strip_all_tags( preg_replace( array( '~<br\s*/?>~i', '~</(p|div|tr|h[1-6]|li)>~i', '~<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>~is' ), array( "\n", "\n\n", '$2 ($1)' ), preg_replace( '~<(style|head|script)[^>]*>.*?</\1>~is', '', $html ) ) ) ) );
		$alt    = preg_replace( "/\n{3,}/", "\n\n", implode( "\n", array_map( 'trim', explode( "\n", $alt ) ) ) );
		$alt_cb = function ( $phpmailer ) use ( $alt ) {
			$phpmailer->AltBody = html_entity_decode( $alt, ENT_QUOTES, 'UTF-8' );
		};
		add_action( 'phpmailer_init', $alt_cb );

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( $s['from_email'] ) {
			$headers[] = 'From: ' . ( $s['from_name'] ? '"' . str_replace( '"', '', $s['from_name'] ) . '" ' : '' ) . '<' . $s['from_email'] . '>';
		} elseif ( $s['from_name'] ) {
			$from_name = $s['from_name'];
			add_filter( 'wp_mail_from_name', $fn = function () use ( $from_name ) {
				return $from_name;
			} );
		}
		if ( $s['reply_to'] ) {
			$headers[] = 'Reply-To: ' . $s['reply_to'];
		}
		if ( $s['bcc'] ) {
			foreach ( array_map( 'trim', explode( ',', $s['bcc'] ) ) as $b ) {
				if ( is_email( $b ) && strtolower( $b ) !== strtolower( $to ) ) {
					$headers[] = 'Bcc: ' . $b;
				}
			}
		}

		// Balasan di thread email press release aslinya (hanya untuk pengirim rilis).
		if ( $as_thread && $post && $s['thread_reply'] ) {
			$rfc   = (string) get_post_meta( $post->ID, '_gwp_src_rfcid', true );
			$addrs = array( (string) get_post_meta( $post->ID, '_gwp_src_from', true ), (string) get_post_meta( $post->ID, '_gwp_src_reply', true ) );
			$is_sender = false;
			foreach ( $addrs as $a ) {
				list( , $e ) = self::parse_address( $a );
				if ( $e && strtolower( $e ) === strtolower( $to ) ) {
					$is_sender = true;
				}
			}
			if ( $is_sender && $src_s ) {
				$subject = preg_match( '/^\s*re:/i', $src_s ) ? $src_s : 'Re: ' . $src_s;
				if ( $rfc && preg_match( '/^<[^<>\s]+>$/', $rfc ) ) {
					$headers[] = 'In-Reply-To: ' . $rfc;
					$headers[] = 'References: ' . $rfc;
				}
			}
		}

		$ok = wp_mail( $to, $subject, $html, $headers );
		remove_action( 'phpmailer_init', $alt_cb );
		if ( isset( $fn ) ) {
			remove_filter( 'wp_mail_from_name', $fn );
		}
		return $ok;
	}
}
