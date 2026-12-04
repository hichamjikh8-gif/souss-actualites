<?php
/**
 * Plugin Name: SA YouTube VideoObject (mu-plugin)
 * Description: Ajoute la fiche VideoObject (schema.org) aux articles qui contiennent une vidéo YouTube, pour que Google puisse les montrer dans Google Vidéos avec le lien de l'article. Invisible pour les lecteurs.
 * Version: 1.0.0
 * Author: Souss Actualites
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'wp_head', function () {
    if ( ! is_singular( 'post' ) ) {
        return;
    }
    $post = get_queried_object();
    if ( ! $post || empty( $post->post_content ) ) {
        return;
    }
    // La fiche Dailymotion (sa-dailymotion-leger.php) suffit : on n'en déclare pas deux.
    if ( false !== strpos( $post->post_content, 'wp-block-embed-dailymotion' ) ) {
        return;
    }
    if ( ! preg_match( '~(?:youtube\.com/(?:shorts/|watch\?v=|embed/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $post->post_content, $m ) ) {
        return;
    }
    $id   = $m[1];
    $name = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
    $desc = has_excerpt( $post ) ? wp_strip_all_tags( $post->post_excerpt ) : wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 40, '…' );
    $desc = trim( preg_replace( '#https?://\S+#u', ' ', html_entity_decode( $desc, ENT_QUOTES, 'UTF-8' ) ) );
    $data = array(
        '@context'     => 'https://schema.org',
        '@type'        => 'VideoObject',
        'name'         => $name,
        'description'  => '' !== $desc ? $desc : $name,
        'thumbnailUrl' => array( 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg' ),
        'uploadDate'   => get_post_time( 'c', true, $post ),
        'embedUrl'     => 'https://www.youtube.com/embed/' . $id,
        'url'          => get_permalink( $post ),
        'publisher'    => array( '@type' => 'NewsMediaOrganization', 'name' => 'Souss Actualités', 'url' => home_url( '/' ) ),
    );
    echo "\n<script type=\"application/ld+json\">" . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
}, 30 );
