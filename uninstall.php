<?php
/**
 * Uninstall handler: removes plugin options and attachment meta.
 * Backup files in uploads/iub-backups/ are intentionally kept.
 *
 * @package img-under-100kb
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'iub_settings' );

global $wpdb;
$wpdb->query(
	"DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (
		'_iub_backup',
		'_iub_before',
		'_iub_after',
		'_iub_compressed_at'
	)"
);