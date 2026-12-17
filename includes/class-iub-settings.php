<?php
/**
 * Plugin settings storage.
 *
 * @package img-under-100kb
 */

defined( 'ABSPATH' ) || exit;

class IUB_Settings {

	const OPTION = 'iub_settings';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return [
			'limit_kb'      => 100, // Size limit in kilobytes.
			'engine'        => 'auto', // auto | imagick | gd | tinypng.
			'tinypng_key'   => '', // Optional TinyPNG API key.
			'backup'            => 1, // Keep backups of originals before overwriting.
			'compress_subsizes' => 1, // Also compress generated thumbnails/sub-sizes.
			'max_dimension'     => 0, // 0 = no hard cap; otherwise max width/height in px.
		];
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		return wp_parse_args( (array) get_option( self::OPTION, [] ), self::defaults() );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Size limit in bytes.
	 *
	 * @return int
	 */
	public static function limit_bytes() {
		return max( 10, (int) self::get( 'limit_kb' ) ) * 1024;
	}

	/**
	 * Sanitize raw input from the settings form.
	 *
	 * @param array $input Raw POST data.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = (array) $input;
		$out   = self::defaults();

		$out['limit_kb'] = max( 10, min( 5120, absint( $input['limit_kb'] ?? 100 ) ) );

		$engine = $input['engine'] ?? 'auto';
		$out['engine'] = in_array( $engine, [ 'auto', 'imagick', 'gd', 'tinypng' ], true ) ? $engine : 'auto';

		$out['tinypng_key'] = sanitize_text_field( $input['tinypng_key'] ?? '' );
		$out['backup']            = empty( $input['backup'] ) ? 0 : 1;
		$out['compress_subsizes'] = empty( $input['compress_subsizes'] ) ? 0 : 1;
		$out['max_dimension']     = max( 0, min( 8192, absint( $input['max_dimension'] ?? 0 ) ) );

		return $out;
	}
}