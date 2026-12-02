<?php
/**
 * Plugin Name: SA Instagram Image (mu-plugin)
 * Description: Sert la photo a la une d'un article en JPEG compatible Instagram (ratio 4:5 a 1.91:1, photo entiere sans recadrage). Utilise par le worker engine/rss-watcher.js : /?sa_ig_image=<lien de l'article>
 * Version: 1.0.0
 * Author: Souss Actualites
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'template_redirect', function () {
    if ( empty( $_GET['sa_ig_image'] ) ) { return; }
    $link    = esc_url_raw( wp_unslash( $_GET['sa_ig_image'] ) );
    $post_id = url_to_postid( $link );
    if ( ! $post_id || 'publish' !== get_post_status( $post_id ) ) { status_header( 404 ); exit; }
    $att = get_post_thumbnail_id( $post_id );
    $jpg = $att ? souss_ig_build( $att ) : false;
    if ( ! $jpg ) { status_header( 404 ); exit; }
    nocache_headers();
    header( 'Content-Type: image/jpeg' );
    header( 'Content-Length: ' . filesize( $jpg ) );
    readfile( $jpg );
    exit;
}, 0 );

function souss_ig_build( $attachment_id ) {
    $file = get_attached_file( $attachment_id );
    if ( ! $file || ! file_exists( $file ) || ! function_exists( 'imagecreatetruecolor' ) ) { return false; }
    $up   = wp_upload_dir();
    $dir  = trailingslashit( $up['basedir'] ) . 'ig-1080';
    $path = $dir . '/' . $attachment_id . '-' . filemtime( $file ) . '.jpg';
    if ( file_exists( $path ) ) { return $path; }
    if ( ! wp_mkdir_p( $dir ) ) { return false; }

    $data = @file_get_contents( $file );
    $src  = $data ? @imagecreatefromstring( $data ) : false;
    if ( ! $src ) { return false; }
    $sw = imagesx( $src ); $sh = imagesy( $src );

    // Instagram accepte un ratio entre 4:5 (0.8) et 1.91:1 ; on ajoute des bandes blanches si besoin.
    $W  = 1080;
    $ar = max( 0.8, min( 1.91, $sw / $sh ) );
    $H  = (int) round( $W / $ar );
    $dst = imagecreatetruecolor( $W, $H );
    imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) );
    $fit = min( $W / $sw, $H / $sh );
    $fw = (int) round( $sw * $fit ); $fh = (int) round( $sh * $fit );
    imagecopyresampled( $dst, $src, (int) ( ( $W - $fw ) / 2 ), (int) ( ( $H - $fh ) / 2 ), 0, 0, $fw, $fh, $sw, $sh );
    imagedestroy( $src );
    $ok = imagejpeg( $dst, $path, 90 );
    imagedestroy( $dst );
    return $ok ? $path : false;
}
