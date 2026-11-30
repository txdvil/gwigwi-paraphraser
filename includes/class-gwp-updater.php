<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Update otomatis dari GitHub Releases.
 *   - Mengecek rilis terbaru (tag "v1.2.3") di repo GitHub, lalu menampilkan notifikasi update biasa di Plugins.
 *   - Paket: aset rilis "gwigwi-paraphraser*.zip" (dibuat GitHub Actions), cadangan: zipball tag.
 *   - Repo privat: token GitHub (fine-grained, Contents: Read-only) disimpan per situs.
 *   - Repo & token bisa juga diatur lewat wp-config.php: GWP_GITHUB_REPO, GWP_GITHUB_TOKEN.
 */
class GWP_Updater {

	const DEFAULT_REPO = 'txdvil/gwigwi-paraphraser';
	const OPT          = 'gwp_updater';
	const CACHE        = 'gwp_gh_release';
	const SLUG         = 'gwigwi-paraphraser';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), 10, 4 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_upgrade' ), 10, 2 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'wp_ajax_gwp_upd_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_gwp_upd_check', array( __CLASS__, 'ajax_check' ) );
		// Tombol bawaan WordPress "Check again" (Dashboard → Updates) juga memaksa cek GitHub.
		add_action( 'load-update-core.php', array( __CLASS__, 'on_force_check' ) );
		// Link "Cek update sekarang" di baris plugin (halaman Plugins).
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_gwp_check_update', array( __CLASS__, 'check_now' ) );
		add_action( 'admin_notices', array( __CLASS__, 'check_notice' ) );
	}

	public static function row_meta( $links, $file ) {
		if ( self::basename() === $file && current_user_can( 'update_plugins' ) ) {
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=gwp_check_update' ), 'gwp_check_update' ) ) . '">Cek update sekarang</a>';
		}
		return $links;
	}

	public static function check_now() {
		check_admin_referer( 'gwp_check_update' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		$rel = self::latest( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		if ( is_wp_error( $rel ) ) {
			$msg = 'err|' . $rel->get_error_message();
		} elseif ( version_compare( $rel['version'], GWP_VERSION, '>' ) ) {
			$msg = 'new|' . $rel['version'];
		} else {
			$msg = 'ok|' . GWP_VERSION;
		}
		set_transient( 'gwp_check_msg_' . get_current_user_id(), $msg, 120 );
		wp_safe_redirect( admin_url( 'plugins.php?plugin_status=all' ) );
		exit;
	}

	public static function check_notice() {
		$key = 'gwp_check_msg_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! $msg ) {
			return;
		}
		delete_transient( $key );
		list( $type, $val ) = array_pad( explode( '|', (string) $msg, 2 ), 2, '' );
		$name = esc_html( GWP_Settings::brand() . ' Paraphraser' );
		if ( 'new' === $type ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>' . $name . '</strong>: versi ' . esc_html( $val ) . ' tersedia. Klik "update now" di baris plugin.</p></div>';
		} elseif ( 'ok' === $type ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>' . $name . '</strong>: sudah versi terbaru (' . esc_html( $val ) . ').</p></div>';
		} else {
			echo '<div class="notice notice-error is-dismissible"><p><strong>' . $name . '</strong>: cek update gagal. ' . esc_html( $val ) . '</p></div>';
		}
	}

	public static function on_force_check() {
		if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) { // phpcs:ignore
			delete_site_transient( self::CACHE );
		}
	}

	public static function basename() {
		return plugin_basename( GWP_FILE );
	}

	/* ---------- Pengaturan ---------- */

	public static function opts() {
		return wp_parse_args( (array) get_option( self::OPT, array() ), array( 'repo' => '', 'token' => '', 'auto' => 0 ) );
	}

	public static function repo() {
		if ( defined( 'GWP_GITHUB_REPO' ) && GWP_GITHUB_REPO ) {
			return GWP_GITHUB_REPO;
		}
		$r = trim( (string) self::opts()['repo'] );
		return '' !== $r ? $r : self::DEFAULT_REPO;
	}

	public static function token() {
		if ( defined( 'GWP_GITHUB_TOKEN' ) && GWP_GITHUB_TOKEN ) {
			return GWP_GITHUB_TOKEN;
		}
		return trim( (string) self::opts()['token'] );
	}

	private static function headers( $accept = 'application/vnd.github+json' ) {
		$h = array(
			'Accept'               => $accept,
			'User-Agent'           => 'GwiGwi-Paraphraser/' . GWP_VERSION . '; ' . home_url(),
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		if ( self::token() ) {
			$h['Authorization'] = 'Bearer ' . self::token();
		}
		return $h;
	}

	/* ---------- Rilis terbaru ---------- */

	/**
	 * @return array|WP_Error { version, tag, notes, date, url, package, private }
	 */
	public static function latest( $force = false ) {
		if ( ! $force ) {
			$c = get_site_transient( self::CACHE );
			if ( is_array( $c ) ) {
				return $c;
			}
			if ( is_string( $c ) && 'error' === $c ) {
				return new WP_Error( 'gwp_upd', 'Pengecekan sebelumnya gagal; dicoba lagi nanti.' );
			}
		}
		$repo = self::repo();
		if ( ! preg_match( '#^[\w.-]+/[\w.-]+$#', $repo ) ) {
			return new WP_Error( 'gwp_upd', 'Nama repo GitHub tidak valid: ' . $repo );
		}
		$res = wp_remote_get( 'https://api.github.com/repos/' . $repo . '/releases/latest', array(
			'timeout' => 15,
			'headers' => self::headers(),
		) );
		if ( is_wp_error( $res ) ) {
			set_site_transient( self::CACHE, 'error', 15 * MINUTE_IN_SECONDS );
			return new WP_Error( 'gwp_upd', 'Gagal menghubungi GitHub: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$d    = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			set_site_transient( self::CACHE, 'error', 15 * MINUTE_IN_SECONDS );
			if ( 404 === $code ) {
				$msg = self::token()
					? 'Repo ' . $repo . ' tidak ditemukan, belum punya rilis, atau token tidak punya akses ke repo ini.'
					: 'Repo ' . $repo . ' tidak ditemukan atau belum punya rilis. Bila repo privat, isi token GitHub.';
			} elseif ( 401 === $code ) {
				$msg = 'Token GitHub ditolak (salah atau kedaluwarsa).';
			} elseif ( 403 === $code ) {
				$msg = 'GitHub menolak permintaan (batas permintaan tercapai atau token tanpa izin). ' . ( $d['message'] ?? '' );
			} else {
				$msg = 'GitHub HTTP ' . $code . ': ' . ( $d['message'] ?? '' );
			}
			return new WP_Error( 'gwp_upd', $msg );
		}
		$tag     = (string) ( $d['tag_name'] ?? '' );
		$version = ltrim( $tag, 'vV' );
		if ( ! preg_match( '/^\d+(\.\d+){1,3}([.-][\w.]+)?$/', $version ) ) {
			return new WP_Error( 'gwp_upd', 'Tag rilis terbaru bukan nomor versi: ' . $tag );
		}
		$private = (bool) self::token();
		$package = '';
		foreach ( (array) ( $d['assets'] ?? array() ) as $a ) {
			if ( preg_match( '/^gwigwi-paraphraser.*\.zip$/i', (string) ( $a['name'] ?? '' ) ) ) {
				// Repo privat: unduh lewat API (perlu token); publik: tautan unduhan biasa.
				$package = $private ? (string) $a['url'] : (string) $a['browser_download_url'];
				break;
			}
		}
		if ( ! $package ) {
			$package = (string) ( $d['zipball_url'] ?? '' );
		}
		$out = array(
			'version' => $version,
			'tag'     => $tag,
			'notes'   => (string) ( $d['body'] ?? '' ),
			'date'    => (string) ( $d['published_at'] ?? '' ),
			'url'     => (string) ( $d['html_url'] ?? 'https://github.com/' . $repo ),
			'package' => $package,
			'private' => $private,
		);
		set_site_transient( self::CACHE, $out, HOUR_IN_SECONDS ); // 1 jam: rilis baru cepat terlihat (batas GitHub 60 permintaan/jam per IP tetap aman)
		return $out;
	}

	/* ---------- Integrasi dengan sistem update WordPress ---------- */

	public static function inject( $transient ) {
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		$rel = self::latest();
		if ( is_wp_error( $rel ) ) {
			return $transient;
		}
		$base = self::basename();
		$item = (object) array(
			'id'            => 'github.com/' . self::repo(),
			'slug'          => self::SLUG,
			'plugin'        => $base,
			'new_version'   => $rel['version'],
			'url'           => 'https://github.com/' . self::repo(),
			'package'       => $rel['package'],
			'requires_php'  => '7.4',
			'icons'         => array(),
			'banners'       => array(),
			'tested'        => get_bloginfo( 'version' ),
			'compatibility' => new stdClass(),
		);
		if ( version_compare( $rel['version'], GWP_VERSION, '>' ) ) {
			$transient->response[ $base ] = $item;
			unset( $transient->no_update[ $base ] );
		} else {
			$transient->no_update[ $base ] = $item; // agar tombol "Aktifkan pembaruan otomatis" tetap muncul
			unset( $transient->response[ $base ] );
		}
		return $transient;
	}

	/** Jendela "Lihat detail versi" di halaman Plugins. */
	public static function info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $res;
		}
		$rel = self::latest();
		if ( is_wp_error( $rel ) ) {
			return $res;
		}
		return (object) array(
			'name'          => GWP_Settings::menu_title(),
			'slug'          => self::SLUG,
			'version'       => $rel['version'],
			'author'        => 'GwiGwi',
			'homepage'      => 'https://github.com/' . self::repo(),
			'requires'      => '5.8',
			'requires_php'  => '7.4',
			'tested'        => get_bloginfo( 'version' ),
			'last_updated'  => $rel['date'],
			'download_link' => $rel['package'],
			'sections'      => array(
				'changelog' => self::notes_html( $rel['notes'] ) . '<p><a href="' . esc_url( $rel['url'] ) . '" target="_blank">Lihat rilis di GitHub</a></p>',
			),
		);
	}

	/** Markdown sederhana catatan rilis → HTML. */
	public static function notes_html( $md ) {
		$md = trim( (string) $md );
		if ( '' === $md ) {
			return '<p>Tidak ada catatan rilis.</p>';
		}
		$html = '';
		$list = false;
		foreach ( preg_split( '/\r?\n/', $md ) as $line ) {
			$t = trim( $line );
			if ( preg_match( '/^[-*]\s+(.*)$/', $t, $m ) ) {
				if ( ! $list ) {
					$html .= '<ul>';
					$list  = true;
				}
				$html .= '<li>' . esc_html( $m[1] ) . '</li>';
				continue;
			}
			if ( $list ) {
				$html .= '</ul>';
				$list  = false;
			}
			if ( preg_match( '/^#{1,6}\s+(.*)$/', $t, $m ) ) {
				$html .= '<h4>' . esc_html( $m[1] ) . '</h4>';
			} elseif ( '' !== $t ) {
				$html .= '<p>' . esc_html( $t ) . '</p>';
			}
		}
		return $html . ( $list ? '</ul>' : '' );
	}

	/**
	 * Unduh paket dari repo privat: minta ke API dengan token, ikuti redirect ke tautan unduhan sementara
	 * (tanpa token, karena server tujuan menolak header Authorization ganda).
	 */
	public static function download( $reply, $package, $upgrader, $hook_extra = array() ) {
		$prefix = 'https://api.github.com/repos/' . self::repo() . '/';
		if ( false !== $reply || 0 !== strpos( (string) $package, $prefix ) ) {
			return $reply;
		}
		$is_asset = false !== strpos( $package, '/releases/assets/' );
		$res      = wp_remote_get( $package, array(
			'timeout'     => 60,
			'redirection' => 0,
			'headers'     => self::headers( $is_asset ? 'application/octet-stream' : 'application/vnd.github+json' ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'gwp_upd', 'Gagal mengunduh pembaruan dari GitHub: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			$loc = (string) wp_remote_retrieve_header( $res, 'location' );
			if ( ! $loc ) {
				return new WP_Error( 'gwp_upd', 'GitHub tidak memberi tautan unduhan.' );
			}
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			return download_url( $loc, 300 );
		}
		if ( 200 === $code ) {
			if ( ! function_exists( 'wp_tempnam' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$tmp = wp_tempnam( self::SLUG . '.zip' );
			file_put_contents( $tmp, wp_remote_retrieve_body( $res ) ); // phpcs:ignore
			return $tmp;
		}
		return new WP_Error( 'gwp_upd', 'GitHub menolak unduhan (HTTP ' . $code . '). Periksa token di Pengaturan → Pembaruan.' );
	}

	/** Pastikan folder hasil ekstrak bernama "gwigwi-paraphraser" (zipball GitHub memakai nama lain). */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		$want = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $want ) ) {
			return $source;
		}
		// Isi paket harus berisi file utama plugin.
		if ( ! $wp_filesystem || ! $wp_filesystem->exists( trailingslashit( $source ) . 'gwigwi-paraphraser.php' ) ) {
			return new WP_Error( 'gwp_upd', 'Paket pembaruan tidak berisi gwigwi-paraphraser.php.' );
		}
		if ( $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $want ), true ) ) {
			return $want;
		}
		return new WP_Error( 'gwp_upd', 'Gagal mengganti nama folder pembaruan.' );
	}

	public static function after_upgrade( $upgrader, $extra ) {
		if ( ( $extra['type'] ?? '' ) === 'plugin' && in_array( self::basename(), (array) ( $extra['plugins'] ?? array() ), true ) ) {
			delete_site_transient( self::CACHE );
		}
	}

	/** Opsi "update otomatis" di Pengaturan → Pembaruan. */
	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin && self::opts()['auto'] ) {
			return true;
		}
		return $update;
	}

	/* ---------- Tab Pengaturan → Pembaruan ---------- */

	public static function render_tab() {
		$o       = self::opts();
		$const_r = defined( 'GWP_GITHUB_REPO' ) && GWP_GITHUB_REPO;
		$const_t = defined( 'GWP_GITHUB_TOKEN' ) && GWP_GITHUB_TOKEN;
		$tok     = self::token();
		?>
		<h2>Pembaruan otomatis dari GitHub</h2>
		<p class="description">Versi terpasang: <strong><?php echo esc_html( GWP_VERSION ); ?></strong>. Plugin mengecek rilis terbaru di GitHub sekitar setiap 12 jam (jadwal WordPress); bila ada versi baru, notifikasi update muncul di halaman <a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>">Plugins</a>.</p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gwp_upd_repo">Repo GitHub</label></th>
				<td><input type="text" id="gwp_upd_repo" class="regular-text" value="<?php echo esc_attr( $o['repo'] ); ?>" placeholder="<?php echo esc_attr( self::DEFAULT_REPO ); ?>" <?php disabled( $const_r ); ?>>
					<p class="description">Format <code>pemilik/nama-repo</code>. Kosong = <code><?php echo esc_html( self::DEFAULT_REPO ); ?></code>.<?php echo $const_r ? ' Diatur di wp-config.php (GWP_GITHUB_REPO).' : ''; ?></p></td>
			</tr>
			<tr>
				<th scope="row"><label for="gwp_upd_token">Token GitHub</label></th>
				<td><input type="password" id="gwp_upd_token" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $tok ? 'Tersimpan (…' . substr( $tok, -4 ) . ') — isi untuk mengganti' : 'Kosongkan bila repo publik' ); ?>" <?php disabled( $const_t ); ?>>
					<?php if ( $tok && ! $const_t ) : ?><label style="margin-left:8px"><input type="checkbox" id="gwp_upd_token_clear"> Hapus token</label><?php endif; ?>
					<p class="description">Hanya untuk repo <strong>privat</strong>. Buat di <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">GitHub → Settings → Developer settings → Fine-grained tokens</a>: <em>Repository access</em> = hanya repo plugin ini, <em>Permissions → Contents</em> = <strong>Read-only</strong>. Satu token per website disarankan (mudah dicabut).<?php echo $const_t ? ' Diatur di wp-config.php (GWP_GITHUB_TOKEN).' : ''; ?></p></td>
			</tr>
			<tr>
				<th scope="row">Otomatis</th>
				<td><label><input type="checkbox" id="gwp_upd_auto" <?php checked( $o['auto'] ); ?>> Pasang pembaruan otomatis (tanpa klik) saat WordPress menjalankan update latar belakang</label></td>
			</tr>
		</table>
		<p>
			<button type="button" class="button button-primary" id="gwp_upd_save">Simpan</button>
			<button type="button" class="button" id="gwp_upd_check">Cek pembaruan sekarang</button>
			<span id="gwp_upd_status" style="margin-left:8px"></span>
		</p>
		<div id="gwp_upd_result"></div>
		<script>
		(function ($) {
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'gwp_updater' ) ); ?>;
			function st(t, c) { $('#gwp_upd_status').css('color', c === 'error' ? '#b32d2e' : (c === 'ok' ? '#007017' : '')).text(t); }
			function show(d) {
				var h = '<p>Rilis terbaru di GitHub: <strong>' + $('<i>').text(d.latest).html() + '</strong>' + (d.date ? ' (' + $('<i>').text(d.date).html() + ')' : '') + ' · <a href="' + d.url + '" target="_blank">lihat di GitHub</a></p>';
				h += d.update ? '<p><strong style="color:#b26200">Ada versi baru.</strong> <a class="button button-primary" href="' + d.plugins_url + '">Buka halaman Plugins untuk update</a></p>' : '<p style="color:#007017">✓ Plugin sudah versi terbaru.</p>';
				if (d.notes) { h += '<div class="gwp-upd-notes" style="background:#f6f7f7;padding:8px 12px;border-radius:4px;max-width:760px">' + d.notes + '</div>'; }
				$('#gwp_upd_result').html(h);
			}
			$('#gwp_upd_save').on('click', function () {
				st('Menyimpan…');
				$.post(ajaxurl, { action: 'gwp_upd_save', nonce: nonce, repo: $('#gwp_upd_repo').val(), token: $('#gwp_upd_token').val(), clear: $('#gwp_upd_token_clear').is(':checked') ? 1 : 0, auto: $('#gwp_upd_auto').is(':checked') ? 1 : 0 })
					.done(function (r) { if (r.success) { st('✓ Tersimpan. Mengecek GitHub…', 'ok'); $('#gwp_upd_token').val('').attr('placeholder', r.data.token_hint || 'Kosongkan bila repo publik'); $('#gwp_upd_check').trigger('click'); } else { st(r.data.message, 'error'); } })
					.fail(function () { st('Gagal menyimpan.', 'error'); });
			});
			$('#gwp_upd_check').on('click', function () {
				st('Mengecek GitHub…'); $('#gwp_upd_result').empty();
				$.post(ajaxurl, { action: 'gwp_upd_check', nonce: nonce })
					.done(function (r) { if (r.success) { st(''); show(r.data); } else { st(r.data.message, 'error'); } })
					.fail(function () { st('Gagal menghubungi server.', 'error'); });
			});
		})(jQuery);
		</script>
		<?php
	}

	private static function guard() {
		check_ajax_referer( 'gwp_updater', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( array( 'message' => 'Hanya administrator.' ), 403 );
		}
	}

	public static function ajax_save() {
		self::guard();
		$o    = self::opts();
		$repo = trim( sanitize_text_field( wp_unslash( $_POST['repo'] ?? '' ) ) ); // phpcs:ignore
		$repo = preg_replace( '#^https?://github\.com/#i', '', rtrim( $repo, '/' ) );
		$repo = preg_replace( '#\.git$#', '', $repo );
		if ( '' !== $repo && ! preg_match( '#^[\w.-]+/[\w.-]+$#', $repo ) ) {
			wp_send_json_error( array( 'message' => 'Format repo harus pemilik/nama-repo, mis. ' . self::DEFAULT_REPO ) );
		}
		$o['repo'] = $repo;
		$token     = trim( (string) wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore
		if ( ! empty( $_POST['clear'] ) ) { // phpcs:ignore
			$o['token'] = '';
		} elseif ( '' !== $token ) {
			if ( ! preg_match( '/^[A-Za-z0-9_]{20,255}$/', $token ) ) {
				wp_send_json_error( array( 'message' => 'Token tidak valid. Token GitHub diawali github_pat_ atau ghp_.' ) );
			}
			$o['token'] = $token;
		}
		$o['auto'] = empty( $_POST['auto'] ) ? 0 : 1; // phpcs:ignore
		update_option( self::OPT, $o, false );
		delete_site_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
		wp_send_json_success( array( 'token_hint' => $o['token'] ? 'Tersimpan (…' . substr( $o['token'], -4 ) . ') — isi untuk mengganti' : 'Kosongkan bila repo publik' ) );
	}

	public static function ajax_check() {
		self::guard();
		$rel = self::latest( true );
		if ( is_wp_error( $rel ) ) {
			wp_send_json_error( array( 'message' => $rel->get_error_message() ) );
		}
		// Segarkan data update WordPress agar notifikasi langsung muncul di Plugins.
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_send_json_success( array(
			'latest'      => $rel['version'],
			'date'        => $rel['date'] ? wp_date( 'j M Y H:i', strtotime( $rel['date'] ) ) : '',
			'url'         => esc_url( $rel['url'] ),
			'update'      => version_compare( $rel['version'], GWP_VERSION, '>' ),
			'notes'       => self::notes_html( $rel['notes'] ),
			'plugins_url' => admin_url( 'plugins.php' ),
		) );
	}
}
