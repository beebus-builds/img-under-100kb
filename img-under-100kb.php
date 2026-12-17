<?php
/**
 * Plugin Name:       Under 100KB
 * Plugin URI:        https://github.com/beebus-builds/img-under-100kb
 * Description:       Finds images over a size limit (default 100 KB) in the media library and compresses them in place with Imagick, GD or the TinyPNG API. Backs up originals before overwriting.
 * Version:           1.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            beebus-builds
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       img-under-100kb
 *
 * @package img-under-100kb
 */

defined( 'ABSPATH' ) || exit;

define( 'IUB_VERSION', '1.1.0' );
define( 'IUB_DIR', plugin_dir_path( __FILE__ ) );
define( 'IUB_URL', plugin_dir_url( __FILE__ ) );

require_once IUB_DIR . 'includes/class-iub-settings.php';
require_once IUB_DIR . 'includes/class-iub-scanner.php';
require_once IUB_DIR . 'includes/class-iub-engine.php';

/* --------------------------------------------------------------------------
 * Settings form handling
 * ----------------------------------------------------------------------- */

add_action( 'admin_init', function () {
	if ( ! isset( $_POST['iub_save_settings'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do that.', 'img-under-100kb' ) );
	}
	check_admin_referer( 'iub_settings' );

	update_option( IUB_Settings::OPTION, IUB_Settings::sanitize( wp_unslash( $_POST['iub'] ?? [] ) ) );

	wp_safe_redirect( add_query_arg( 'iub_saved', '1', admin_url( 'admin.php?page=img-under-100kb' ) ) );
	exit;
} );

/* --------------------------------------------------------------------------
 * Admin page
 * ----------------------------------------------------------------------- */

add_action( 'admin_menu', function () {
	add_menu_page(
		__( 'Under 100KB', 'img-under-100kb' ),
		__( 'Under 100KB', 'img-under-100kb' ),
		'manage_options',
		'img-under-100kb',
		'iub_render_admin_page',
		'dashicon-image-refresh',
		66
	);
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'toplevel_page_img-under-100kb' !== $hook ) {
		return;
	}
	wp_enqueue_style( 'iub-admin', IUB_URL . 'assets/admin.css', [], IUB_VERSION );
	wp_enqueue_script( 'iub-admin', IUB_URL . 'assets/admin.js', [], IUB_VERSION, true );
	wp_localize_script( 'iub-admin', 'iubAdmin', [
		'ajaxUrl' => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( 'iub_admin' ),
		'i18n'    => [
			'scanning' => __( 'Scanning…', 'img-under-100kb' ),
			'confirm'  => __( 'Compression overwrites the original files (a backup is kept when enabled). Continue?', 'img-under-100kb' ),
		],
	] );
} );

/**
 * Renders the Under 100KB admin page.
 */
function iub_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'img-under-100kb' ) );
	}

	$s     = IUB_Settings::all();
	$avail = IUB_Engine::engines_available();
	$saved = isset( $_GET['iub_saved'] );
	?>
	<div class="wrap iub-wrap">
		<h1><?php esc_html_e( 'Under 100KB — image compressor', 'img-under-100kb' ); ?></h1>

		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'img-under-100kb' ); ?></p></div>
		<?php endif; ?>

		<p>
			<?php
			$badges = [
				'Imagick' => $avail['imagick'],
				'GD'      => $avail['gd'],
				'TinyPNG' => $avail['tinypng'],
			];
			foreach ( $badges as $name => $on ) {
				printf(
					'<span class="iub-badge %s">%s %s</span> ',
					$on ? 'on' : 'off',
					$on ? '✓' : '✕',
					esc_html( $name )
				);
			}
			?>
			<span class="description"><?php esc_html_e( 'Compression engines available on this server.', 'img-under-100kb' ); ?></span>
		</p>

		<div id="iub-app">
			<div class="iub-toolbar">
				<button type="button" class="button button-primary" id="iub-scan"><?php esc_html_e( 'Scan media library', 'img-under-100kb' ); ?></button>
				<button type="button" class="button" id="iub-compress" disabled><?php esc_html_e( 'Compress selected', 'img-under-100kb' ); ?></button>
			</div>

			<div class="iub-progress" hidden><div class="iub-progress-bar"></div></div>
			<p class="iub-summary" id="iub-summary" role="status"></p>

			<table class="widefat striped" id="iub-table" hidden>
				<thead>
					<tr>
						<th class="check-column"><input type="checkbox" id="iub-check-all" checked></th>
						<th class="iub-col-thumb"><span class="screen-reader-text"><?php esc_html_e( 'Preview', 'img-under-100kb' ); ?></span></th>
						<th><?php esc_html_e( 'Title', 'img-under-100kb' ); ?></th>
						<th><?php esc_html_e( 'Dimensions', 'img-under-100kb' ); ?></th>
						<th><?php esc_html_e( 'Type', 'img-under-100kb' ); ?></th>
						<th><?php esc_html_e( 'Size', 'img-under-100kb' ); ?></th>
						<th><?php esc_html_e( 'Status', 'img-under-100kb' ); ?></th>
					</tr>
				</thead>
				<tbody></tbody>
			</table>
			<p id="iub-empty" class="description"><?php esc_html_e( 'Run a scan to list images over the limit. Only JPEG, PNG and WebP attachments are processed.', 'img-under-100kb' ); ?></p>
		</div>

		<hr>

		<h2 id="iub-settings"><?php esc_html_e( 'Settings', 'img-under-100kb' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'iub_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="iub-limit"><?php esc_html_e( 'Size limit (KB)', 'img-under-100kb' ); ?></label></th>
					<td>
						<input type="number" name="iub[limit_kb]" id="iub-limit" value="<?php echo esc_attr( $s['limit_kb'] ); ?>" min="10" max="5120" step="1" class="small-text">
						<p class="description"><?php esc_html_e( 'Images bigger than this get compressed. Default: 100 KB.', 'img-under-100kb' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="iub-engine"><?php esc_html_e( 'Compression engine', 'img-under-100kb' ); ?></label></th>
					<td>
						<select name="iub[engine]" id="iub-engine">
							<option value="auto" <?php selected( $s['engine'], 'auto' ); ?>><?php esc_html_e( 'Auto (Imagick → GD → TinyPNG)', 'img-under-100kb' ); ?></option>
							<option value="imagick" <?php selected( $s['engine'], 'imagick' ); ?>><?php echo esc_html( 'Imagick' . ( $avail['imagick'] ? '' : ' (not installed)' ) ); ?></option>
							<option value="gd" <?php selected( $s['engine'], 'gd' ); ?>><?php echo esc_html( 'GD' . ( $avail['gd'] ? '' : ' (not installed)' ) ); ?></option>
							<option value="tinypng" <?php selected( $s['engine'], 'tinypng' ); ?>><?php echo esc_html( 'TinyPNG API' . ( $avail['tinypng'] ? '' : ' (no key / no cURL)' ) ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'If the selected engine is unavailable, the plugin falls back to whatever is installed.', 'img-under-100kb' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="iub-key"><?php esc_html_e( 'TinyPNG API key', 'img-under-100kb' ); ?></label></th>
					<td>
						<input type="text" name="iub[tinypng_key]" id="iub-key" value="<?php echo esc_attr( $s['tinypng_key'] ); ?>" class="regular-text" autocomplete="off" spellcheck="false">
						<p class="description">
							<?php esc_html_e( 'Optional. Free key at', 'img-under-100kb' ); ?>
							<a href="https://tinypng.com/developers" target="_blank" rel="noopener">tinypng.com/developers</a>.
							<?php esc_html_e( 'Best results for PNG files.', 'img-under-100kb' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Backup originals', 'img-under-100kb' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="iub[backup]" value="1" <?php checked( $s['backup'], 1 ); ?>>
							<?php esc_html_e( 'Keep a copy of every original in uploads/iub-backups/ before overwriting it.', 'img-under-100kb' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Compress thumbnails too', 'img-under-100kb' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="iub[compress_subsizes]" value="1" <?php checked( $s['compress_subsizes'], 1 ); ?>>
							<?php esc_html_e( 'Also compress the generated sub-sizes (thumbnails, medium, large) of each processed image, so every served size is under the limit.', 'img-under-100kb' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="iub-maxdim"><?php esc_html_e( 'Max dimension (px)', 'img-under-100kb' ); ?></label></th>
					<td>
						<input type="number" name="iub[max_dimension]" id="iub-maxdim" value="<?php echo esc_attr( $s['max_dimension'] ); ?>" min="0" max="8192" step="1" class="small-text">
						<p class="description"><?php esc_html_e( 'Optional hard cap on width/height. 0 = no cap (images are only downscaled when needed to reach the limit).', 'img-under-100kb' ); ?></p>
					</td>
				</tr>
			</table>
			<button type="submit" name="iub_save_settings" class="button button-primary"><?php esc_html_e( 'Save settings', 'img-under-100kb' ); ?></button>
		</form>
	</div>
	<?php
}

/* --------------------------------------------------------------------------
 * AJAX endpoints
 * ----------------------------------------------------------------------- */

add_action( 'wp_ajax_iub_scan', function () {
	check_ajax_referer( 'iub_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Not allowed.', 'img-under-100kb' ) ], 403 );
	}

	$limit = IUB_Settings::limit_bytes();
	$items = IUB_Scanner::find_oversized( $limit );

	$excess = 0;
	foreach ( $items as $item ) {
		$excess += max( 0, $item['size'] - $limit );
	}

	wp_send_json_success( [
		'items' => $items,
		'limit' => $limit,
		'excess' => $excess,
	] );
} );

add_action( 'wp_ajax_iub_compress', function () {
	check_ajax_referer( 'iub_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Not allowed.', 'img-under-100kb' ) ], 403 );
	}

	$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( ! $id ) {
		wp_send_json_error( [ 'message' => __( 'Missing attachment ID.', 'img-under-100kb' ) ] );
	}

	$result = IUB_Engine::compress( $id );
	if ( $result['success'] ) {
		wp_send_json_success( $result );
	} else {
		wp_send_json_error( $result );
	}
} );

add_action( 'wp_ajax_iub_restore', function () {
	check_ajax_referer( 'iub_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Not allowed.', 'img-under-100kb' ) ], 403 );
	}

	$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	if ( ! $id ) {
		wp_send_json_error( [ 'message' => __( 'Missing attachment ID.', 'img-under-100kb' ) ] );
	}

	$result = IUB_Engine::restore( $id );
	if ( $result['success'] ) {
		wp_send_json_success( $result );
	} else {
		wp_send_json_error( $result );
	}
} );

/* --------------------------------------------------------------------------
 * WP-CLI: wp iub scan | wp iub compress [--limit=KB]
 * ----------------------------------------------------------------------- */

if ( defined( 'WP_CLI' ) && WP_CLI ) {

	class IUB_CLI_Command {

		/**
		 * List images over the size limit.
		 *
		 * [--limit=<kb>]
		 * : Size limit in kilobytes. Defaults to the plugin setting.
		 */
		public function scan( $args, $assoc ) {
			$limit_kb = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : (int) IUB_Settings::get( 'limit_kb' );
			$items    = IUB_Scanner::find_oversized( $limit_kb * 1024 );

			if ( ! $items ) {
				WP_CLI::success( sprintf( 'No images over %d KB.', $limit_kb ) );
				return;
			}

			WP_CLI::log( sprintf( '%d image(s) over %d KB:', count( $items ), $limit_kb ) );
			foreach ( $items as $item ) {
				WP_CLI::line( sprintf(
					'  #%-6d %8s  %-11s %s',
					$item['id'],
					size_format( $item['size'] ),
					$item['width'] . 'x' . $item['height'],
					$item['title']
				) );
			}
		}

		/**
		 * Compress images over the size limit.
		 *
		 * [--limit=<kb>]
		 * : Size limit in kilobytes. Defaults to the plugin setting.
		 */
		public function compress( $args, $assoc ) {
			$limit_kb = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : (int) IUB_Settings::get( 'limit_kb' );
			$items    = IUB_Scanner::find_oversized( $limit_kb * 1024 );

			if ( ! $items ) {
				WP_CLI::success( 'Nothing to do.' );
				return;
			}

			$done = 0;
			$failed = 0;
			$saved = 0;

			foreach ( $items as $item ) {
				$res = IUB_Engine::compress( $item['id'] );
				if ( ! empty( $res['success'] ) ) {
					$done++;
					$saved += $res['before'] - $res['after'];
					WP_CLI::log( sprintf(
						'  ✓ #%-6d %8s → %-8s %s',
						$item['id'],
						size_format( $res['before'] ),
						size_format( $res['after'] ),
						empty( $res['still_over'] ) ? '' : '(still over limit)'
					) );
				} else {
					$failed++;
					WP_CLI::warning( sprintf( '  ✗ #%-6d %s', $item['id'], $res['message'] ) );
				}
			}

			WP_CLI::success( sprintf( 'Compressed %d, failed %d, saved %s.', $done, $failed, size_format( $saved ) ) );
		}
	}

	WP_CLI::add_command( 'iub', 'IUB_CLI_Command' );
}