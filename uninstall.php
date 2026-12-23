<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wp1275_s3_media_jobs" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.

delete_option( 'wp1275_s3_media_settings' );
delete_option( 'wp1275_s3_media_gen_seq' );
