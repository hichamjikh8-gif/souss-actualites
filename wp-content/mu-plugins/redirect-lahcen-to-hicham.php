<?php
/**
 * 301 redirect: the old author archive slug /author/lahcen/ (and its paginated
 * pages /author/lahcen/page/N/) to the new one /author/hicham-jikh-cheddad/,
 * after renaming user #1's user_nicename from "lahcen" to "hicham-jikh-cheddad".
 * Avoids losing SEO signals pointing to the old URL.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'template_redirect', function () {
	$path = trim( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );

	if ( ! preg_match( '#^author/lahcen(?:/page/(\d+))?/?$#i', $path, $m ) ) {
		return;
	}

	$target = home_url( '/author/hicham-jikh-cheddad/' );
	if ( ! empty( $m[1] ) ) {
		$target .= 'page/' . (int) $m[1] . '/';
	}

	wp_redirect( $target, 301 );
	exit;
} );
