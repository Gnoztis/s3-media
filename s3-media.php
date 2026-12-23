<?php
/**
 * Plugin Name:       S3 Media
 * Description:       Хранит новые медиафайлы WordPress в S3 REG.RU и даёт публичный storage API для других плагинов.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Gnostis
 * License:           GPL-2.0-or-later
 * Text Domain:       s3-media
 * Update URI:        https://github.com/Gnoztis/s3-media
 *
 * @package Wp1275\S3Media
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'WP1275_S3_MEDIA_VERSION', '0.1.0' );
define( 'WP1275_S3_MEDIA_FILE', __FILE__ );
define( 'WP1275_S3_MEDIA_DIR', plugin_dir_path( __FILE__ ) );
define( 'WP1275_S3_MEDIA_URL', plugin_dir_url( __FILE__ ) );

require_once WP1275_S3_MEDIA_DIR . 'includes/class-config.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-signer.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-s3-client.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-queue.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-storage.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-urls.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-admin.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-cli.php';
require_once WP1275_S3_MEDIA_DIR . 'includes/class-plugin.php';

// Shared GitHub updater, generated from tools/shared/updater - do not edit by hand.
require_once WP1275_S3_MEDIA_DIR . 'includes/class-wssm-github-updater.php';

if ( class_exists( 'WSSM_GitHub_Updater' ) ) {
	( new WSSM_GitHub_Updater() )->register_hooks();
}

/**
 * The storage service the other plugins talk to.
 *
 * Available after plugins_loaded. Returns null before that.
 *
 * @return \Wp1275\S3Media\Storage|null
 */
function wp1275_s3_media() {
	return \Wp1275\S3Media\Plugin::instance()->storage();
}

add_action( 'plugins_loaded', array( '\Wp1275\S3Media\Plugin', 'boot' ) );

register_activation_hook( __FILE__, array( '\Wp1275\S3Media\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\Wp1275\S3Media\Plugin', 'deactivate' ) );
