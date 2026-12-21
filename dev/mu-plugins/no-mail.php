<?php
/**
 * Plugin Name: Dev shop: send no mail
 * Description: The development shop has nobody to write to.
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'pre_wp_mail', '__return_true' );
