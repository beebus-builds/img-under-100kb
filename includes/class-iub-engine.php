<?php
/**
 * Compression engines: Imagick, GD and TinyPNG API.
 *
 * Strategy (no AI/transformers involved — this is how real image
 * compression works):
 *   1. Re-encode with a descending JPEG/WebP quality ladder (82 → 22).
 *   2. If the file is still over the limit, downscale progressively
 *      (85%, 70%, 55%, 40% of the original dimensions) and retry.
 *   3. PNGs are lossless in GD/Imagick, so only compression level and
 *      downscaling apply — the TinyPNG API is the escape hatch there.
 *
 * @package img-under-100kb
 */

defined( 'ABSPATH' ) || exit;

class IUB_Engine {

	const META_BACKUP = '_iub_backup';
	const META_BEFORE = '_iub_before';
	const META_AFTER  = '_iub_after';
	const META_AT     = '_iub_compressed_at';

	/**
	 * Which engines can run on this server.
	 *
	 * @return array<string,bool>
	 */
	public static function engines_available() {
		return [
			'imagick' => class_exists( 'Imagick' ),
			'gd'      => function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagecreatefromjpeg' ),
			'tinypng' => '' !== (string) IUB_Settings::get( 'tinypng_key' ) && function_exists( 'curl_init' ),
		];
	}

	/**
	 * Pick an engine. Honors the configured preference, falls back to
	 * whatever is available (Imagick → GD → TinyPNG).
	 *
	 * @return string|null
	 */
	private static function resolve() {
		$pref  = (string) IUB_Settings::get( 'engine', 'auto' );
		$avail = self::engines_available();

		if ( 'auto' !== $pref && ! empty( $avail[ $pref ] ) ) {
			return $pref;
		}
		foreach ( [ 'imagick', 'gd', 'tinypng' ] as $engine ) {
			if ( ! empty( $avail[ $engine ] ) ) {
				return $engine;
			}
		}
		return null;
	}

	/**
	 * Run the best available engine against a source file.
	 *
	 * @param string $src         Absolute path to the image.
	 * @param int    $limit       Target size in bytes.
	 * @param string $engine_used Populated with the engine that ran.
	 * @param string $error       Populated on failure.
	 * @return string|false Temp file with the compressed image, or false.
	 */
	private static function run_engine( $src, $limit, &$engine_used, &$error ) {
		$engine_used = self::resolve();

		if ( ! $engine_used ) {
			$error = __( 'No compression engine available. Install Imagick or GD, or add a TinyPNG API key.', 'img-under-100kb' );
			return false;
		}

		switch ( $engine_used ) {
			case 'imagick':
				return self::with_imagick( $src, $limit, $error );
			case 'gd':
				return self::with_gd( $src, $limit, $error );
			case 'tinypng':
				return self::with_tinypng( $src, $limit, $error );
		}

		return false;
	}

	/**
	 * Compress one attachment in place.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array{success:bool,message:string,...}
	 */
	public static function compress( $attachment_id ) {
		$id   = absint( $attachment_id );
		$file = $id ? get_attached_file( $id ) : '';

		if ( ! $file || ! is_file( $file ) ) {
			return [ 'success' => false, 'message' => __( 'File not found.', 'img-under-100kb' ) ];
		}

		$limit  = IUB_Settings::limit_bytes();
		$before = (int) filesize( $file );
		$engine = '';
		$error  = '';

		$tmp = self::run_engine( $file, $limit, $engine, $error );

		if ( ! $tmp ) {
			return [
				'success' => false,
				'engine'  => $engine,
				'message' => $error ? $error : __( 'Compression failed.', 'img-under-100kb' ),
			];
		}

		$after = (int) filesize( $tmp );

		if ( $after >= $before ) {
			@unlink( $tmp );
			return [
				'success' => false,
				'engine'  => $engine,
				'message' => __( 'Already optimal — could not get smaller than the original.', 'img-under-100kb' ),
			];
		}

		self::replace( $id, $file, $tmp, $before, $after );

		// Honest-caveat fix: bring WordPress sub-sizes (thumbnails) under the
		// limit too, instead of leaving them untouched.
		$subsizes = self::process_subsizes( $id, $file, $limit );

		return [
			'success'    => true,
			'engine'     => $engine,
			'before'     => $before,
			'after'      => $after,
			'still_over' => $after > $limit,
			'subsizes'   => $subsizes,
			'message'    => $after > $limit
				? __( 'Compressed, but still over the limit.', 'img-under-100kb' )
				: __( 'Compressed.', 'img-under-100kb' ),
		];
	}

	/**
	 * Restore the original file from backup for one attachment.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array{success:bool,message:string,...}
	 */
	public static function restore( $attachment_id ) {
		$id     = absint( $attachment_id );
		$file   = $id ? get_attached_file( $id ) : '';
		$backup = $id ? (string) get_post_meta( $id, self::META_BACKUP, true ) : '';

		if ( ! $file || ! $backup || ! is_file( $backup ) ) {
			return [ 'success' => false, 'message' => __( 'No backup available for this image.', 'img-under-100kb' ) ];
		}
		if ( ! @copy( $backup, $file ) ) {
			return [ 'success' => false, 'message' => __( 'Could not restore the original file.', 'img-under-100kb' ) ];
		}

		clearstatcache( true, $file );

		delete_post_meta( $id, self::META_BACKUP );
		delete_post_meta( $id, self::META_BEFORE );
		delete_post_meta( $id, self::META_AFTER );
		delete_post_meta( $id, self::META_AT );

		return [
			'success' => true,
			'message' => __( 'Original restored.', 'img-under-100kb' ),
			'size'    => (int) filesize( $file ),
		];
	}

	/* ------------------------------------------------------------------
	 * File replacement + backups
	 * ---------------------------------------------------------------- */

	private static function replace( $id, $file, $tmp, $before, $after ) {
		if ( IUB_Settings::get( 'backup', 1 ) ) {
			$backup = self::backup_path( $file );
			if ( $backup ) {
				wp_mkdir_p( dirname( $backup ) );
				if ( @copy( $file, $backup ) ) {
					update_post_meta( $id, self::META_BACKUP, $backup );
				}
			}
		}

		@copy( $tmp, $file );
		@chmod( $file, 0644 );
		@unlink( $tmp );
		clearstatcache( true, $file );

		update_post_meta( $id, self::META_BEFORE, $before );
		update_post_meta( $id, self::META_AFTER, $after );
		update_post_meta( $id, self::META_AT, current_time( 'mysql' ) );
	}

	/**
	 * Backup location mirrors the uploads directory structure.
	 *
	 * @param string $file Absolute path of the attachment file.
	 * @return string|null Null when the file lives outside uploads.
	 */
	private static function backup_path( $file ) {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || 0 !== strpos( $file, $uploads['basedir'] ) ) {
			return null;
		}
		$rel = substr( $file, strlen( $uploads['basedir'] ) + 1 );
		return trailingslashit( $uploads['basedir'] ) . 'iub-backups/' . $rel;
	}

	/**
	 * Bring every registered sub-size (thumbnail) of an attachment under the
	 * limit too, so "all images under the limit" is an honest claim.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $file  Absolute path to the (already compressed) full-size file.
	 * @param int    $limit Target size in bytes.
	 * @return int Number of sub-sizes compressed.
	 */
	private static function process_subsizes( $id, $file, $limit ) {
		if ( ! IUB_Settings::get( 'compress_subsizes', 1 ) ) {
			return 0;
		}

		$meta = wp_get_attachment_metadata( $id );
		if ( empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			return 0;
		}

		$dir   = dirname( $file );
		$count = 0;

		foreach ( $meta['sizes'] as $data ) {
			if ( empty( $data['file'] ) ) {
				continue;
			}
			$subfile = $dir . '/' . $data['file'];
			if ( ! is_file( $subfile ) ) {
				continue;
			}
			clearstatcache( true, $subfile );
			if ( (int) filesize( $subfile ) <= $limit ) {
				continue;
			}
			if ( self::compress_subfile( $subfile, $limit ) ) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Compress a single sub-size file in place. No backup is taken: the
	 * full-size original is already backed up and sub-sizes are derivative.
	 *
	 * @param string $subfile Absolute path to the sub-size file.
	 * @param int    $limit   Target size in bytes.
	 * @return bool
	 */
	private static function compress_subfile( $subfile, $limit ) {
		$engine = '';
		$error  = '';
		$before = (int) filesize( $subfile );

		$tmp = self::run_engine( $subfile, $limit, $engine, $error );
		if ( ! $tmp ) {
			return false;
		}

		$after = (int) filesize( $tmp );
		if ( $after >= $before ) {
			@unlink( $tmp );
			return false;
		}

		@copy( $tmp, $subfile );
		@chmod( $subfile, 0644 );
		@unlink( $tmp );
		clearstatcache( true, $subfile );

		return true;
	}

	/* ------------------------------------------------------------------
	 * GD engine
	 * ---------------------------------------------------------------- */

	private static function with_gd( $src, $limit, &$error ) {
		if ( ! function_exists( 'imagecreatefromjpeg' ) ) {
			$error = __( 'GD is not available on this server.', 'img-under-100kb' );
			return false;
		}

		$info = @getimagesize( $src );
		if ( ! $info ) {
			$error = __( 'Could not read the image.', 'img-under-100kb' );
			return false;
		}

		$type = (int) $info[2];
		switch ( $type ) {
			case IMAGETYPE_JPEG:
				$img = @imagecreatefromjpeg( $src );
				break;
			case IMAGETYPE_PNG:
				$img = @imagecreatefrompng( $src );
				break;
			case IMAGETYPE_WEBP:
				$img = function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $src ) : false;
				break;
			default:
				$img = false;
		}

		if ( ! $img ) {
			$error = __( 'Could not load the image with GD.', 'img-under-100kb' );
			return false;
		}

		if ( in_array( $type, [ IMAGETYPE_PNG, IMAGETYPE_WEBP ], true ) ) {
			imagealphablending( $img, false );
			imagesavealpha( $img, true );
		}

		$tmp = tempnam( get_temp_dir(), 'iub' );

		// GD's PNG output is lossless: quality ladder does not apply.
		$ladder = ( IMAGETYPE_PNG === $type ) ? [ 0 ] : [ 82, 75, 68, 60, 52, 45, 38, 30, 22 ];

		$ok = self::gd_ladder( $img, $tmp, $type, $limit, $ladder );

		if ( ! $ok ) {
			$ok = self::gd_scale_loop( $img, $tmp, $type, $limit, $info );
		}

		imagedestroy( $img );

		if ( ! $ok ) {
			@unlink( $tmp );
			$error = __( 'GD could not compress this image below the limit (try Imagick or TinyPNG).', 'img-under-100kb' );
			return false;
		}

		return $tmp;
	}

	private static function gd_ladder( $img, $tmp, $type, $limit, $qualities ) {
		foreach ( $qualities as $q ) {
			if ( ! self::gd_save( $img, $tmp, $type, $q ) ) {
				continue;
			}
			if ( filesize( $tmp ) <= $limit ) {
				return true;
			}
		}
		return false;
	}

	private static function gd_scale_loop( $img, $tmp, $type, $limit, $info ) {
		$w   = (int) $info[0];
		$h   = (int) $info[1];
		$cap = (int) IUB_Settings::get( 'max_dimension', 0 );

		if ( $cap > 0 && ( $w > $cap || $h > $cap ) ) {
			if ( self::gd_try_scaled( $img, $tmp, $type, $limit, $w, $h, min( $cap / $w, $cap / $h ) ) ) {
				return true;
			}
		}

		foreach ( [ 0.85, 0.7, 0.55, 0.4 ] as $scale ) {
			if ( self::gd_try_scaled( $img, $tmp, $type, $limit, $w, $h, $scale ) ) {
				return true;
			}
		}
		return false;
	}

	private static function gd_try_scaled( $img, $tmp, $type, $limit, $w, $h, $scale ) {
		$nw = max( 1, (int) round( $w * $scale ) );
		$nh = max( 1, (int) round( $h * $scale ) );

		if ( $nw >= $w && $nh >= $h ) {
			return false;
		}

		$resize = imagecreatetruecolor( $nw, $nh );
		if ( ! $resize ) {
			return false;
		}

		if ( in_array( $type, [ IMAGETYPE_PNG, IMAGETYPE_WEBP ], true ) ) {
			imagealphablending( $resize, false );
			imagesavealpha( $resize, true );
			$transparent = imagecolorallocatealpha( $resize, 127, 127, 127, 127 );
			imagefill( $resize, 0, 0, $transparent );
		}

		imagecopyresampled( $resize, $img, 0, 0, 0, 0, $nw, $nh, $w, $h );

		$ladder = ( IMAGETYPE_PNG === $type ) ? [ 0 ] : [ 78, 70, 62, 54, 46, 38, 30 ];
		$ok     = self::gd_ladder( $resize, $tmp, $type, $limit, $ladder );

		imagedestroy( $resize );
		return $ok;
	}

	private static function gd_save( $img, $tmp, $type, $quality ) {
		switch ( $type ) {
			case IMAGETYPE_JPEG:
				return @imagejpeg( $img, $tmp, $quality );
			case IMAGETYPE_WEBP:
				return function_exists( 'imagewebp' ) ? @imagewebp( $img, $tmp, $quality ) : false;
			case IMAGETYPE_PNG:
				// Lossless: only the compression level matters.
				return @imagepng( $img, $tmp, 9 );
			default:
				return false;
		}
	}

	/* ------------------------------------------------------------------
	 * Imagick engine
	 * ---------------------------------------------------------------- */

	private static function with_imagick( $src, $limit, &$error ) {
		if ( ! class_exists( 'Imagick' ) ) {
			$error = __( 'Imagick is not available on this server.', 'img-under-100kb' );
			return false;
		}

		try {
			$im = new Imagick( $src );
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
			return false;
		}

		$im->stripImage(); // Drop EXIF/ICC metadata — free savings.

		$format = strtolower( $im->getImageFormat() ); // jpeg | png | webp
		if ( ! in_array( $format, [ 'jpeg', 'png', 'webp' ], true ) ) {
			$im->destroy();
			$error = __( 'Unsupported image format.', 'img-under-100kb' );
			return false;
		}

		// JPEG cannot store transparency: flatten onto white.
		if ( 'jpeg' === $format && method_exists( $im, 'flattenImages' ) ) {
			try {
				$im->setImageBackgroundColor( new ImagickPixel( 'white' ) );
				$flat = $im->flattenImages();
				if ( $flat instanceof Imagick ) {
					$im->clear();
					$im = $flat;
				}
			} catch ( Throwable $e ) {
				// Keep the image as-is if flattening fails.
			}
		}

		$tmp = tempnam( get_temp_dir(), 'iub' );
		$ok  = self::imagick_ladder( $im, $tmp, $format, $limit );

		if ( ! $ok ) {
			$ok = self::imagick_scale_loop( $im, $tmp, $format, $limit );
		}

		$im->destroy();

		if ( ! $ok ) {
			@unlink( $tmp );
			$error = __( 'Imagick could not compress this image below the limit (try TinyPNG).', 'img-under-100kb' );
			return false;
		}

		return $tmp;
	}

	private static function imagick_ladder( $im, $tmp, $format, $limit ) {
		$qualities = ( 'png' === $format ) ? [ 0 ] : [ 85, 78, 70, 62, 54, 46, 38, 30, 22 ];

		foreach ( $qualities as $q ) {
			try {
				$im->setFormat( $format );
				if ( 'png' === $format ) {
					$im->setImageCompression( Imagick::COMPRESSION_ZIP );
				} else {
					$im->setImageCompressionQuality( $q );
				}
				$im->writeImage( $tmp );
				if ( filesize( $tmp ) <= $limit ) {
					return true;
				}
			} catch ( Throwable $e ) {
				continue;
			}
		}
		return false;
	}

	private static function imagick_scale_loop( $im, $tmp, $format, $limit ) {
		$w   = $im->getImageWidth();
		$h   = $im->getImageHeight();
		$cap = (int) IUB_Settings::get( 'max_dimension', 0 );

		$scales = [];
		if ( $cap > 0 && ( $w > $cap || $h > $cap ) ) {
			$scales[] = min( $cap / $w, $cap / $h );
		}
		$scales = array_merge( $scales, [ 0.85, 0.7, 0.55, 0.4 ] );

		foreach ( $scales as $scale ) {
			$nw = max( 1, (int) round( $w * $scale ) );
			$nh = max( 1, (int) round( $h * $scale ) );
			if ( $nw >= $w && $nh >= $h ) {
				continue;
			}
			try {
				$copy = clone $im;
				$copy->resizeImage( $nw, $nh, Imagick::FILTER_LANCZOS, 1 );
				$ok = self::imagick_ladder( $copy, $tmp, $format, $limit );
				$copy->destroy();
				if ( $ok ) {
					return true;
				}
			} catch ( Throwable $e ) {
				continue;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * TinyPNG API engine
	 * ---------------------------------------------------------------- */

	private static function with_tinypng( $src, $limit, &$error ) {
		$key = (string) IUB_Settings::get( 'tinypng_key' );
		if ( '' === $key ) {
			$error = __( 'TinyPNG API key is not set.', 'img-under-100kb' );
			return false;
		}
		if ( ! function_exists( 'curl_init' ) ) {
			$error = __( 'cURL is required for the TinyPNG engine.', 'img-under-100kb' );
			return false;
		}

		$ch = curl_init( 'https://api.tinify.com/shrink' );
		curl_setopt_array( $ch, [
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => [ 'file' => new CURLFile( $src ) ],
			CURLOPT_USERPWD        => $key . ':',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 120,
			CURLOPT_HTTPHEADER     => [ 'Expect:' ],
		] );
		$body = curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );

		if ( $code < 200 || $code >= 300 ) {
			$error = 'TinyPNG API error ' . $code . ( $body ? ': ' . substr( (string) $body, 0, 160 ) : '' );
			return false;
		}

		$json = json_decode( (string) $body, true );
		$url  = is_array( $json ) && ! empty( $json['output']['url'] ) ? $json['output']['url'] : '';
		if ( ! $url ) {
			$error = __( 'TinyPNG returned no output URL.', 'img-under-100kb' );
			return false;
		}

		$tmp = tempnam( get_temp_dir(), 'iub' );
		$fh  = fopen( $tmp, 'wb' );
		$ch2 = curl_init( $url );
		curl_setopt_array( $ch2, [
			CURLOPT_FILE           => $fh,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT        => 120,
		] );
		$ok = curl_exec( $ch2 );
		curl_close( $ch2 );
		fclose( $fh );

		if ( ! $ok || ! filesize( $tmp ) ) {
			@unlink( $tmp );
			$error = __( 'Could not download the compressed file from TinyPNG.', 'img-under-100kb' );
			return false;
		}

		return $tmp;
	}
}