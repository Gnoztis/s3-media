<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}s3m_jobs" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb->prefix.

delete_option( 's3m_settings' );
delete_option( 's3m_gen_seq' );
