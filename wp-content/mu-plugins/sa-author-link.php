<?php
/**
 * Plugin Name: SA Lien auteur
 * Description: Transforme le nom de l'auteur affiche en fin d'article (bloc "Auteur de
 *              l'article", classe wp-block-post-author__name) en lien vers la page de cet
 *              auteur. Aucun changement visuel : les regles CSS existantes pour
 *              ".wp-block-post-author__name a" reproduisent deja exactement le style du texte
 *              (meme police, couleur, pas de soulignement). Pour desactiver : supprimer ce fichier.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'render_block', function ( $html, $block ) {
	if ( 'core/post-author' !== ( $block['blockName'] ?? '' ) || ! is_single() ) {
		return $html;
	}
	if ( false === strpos( $html, 'wp-block-post-author__name' ) ) {
		return $html;
	}
	// Deja un lien (ne devrait pas arriver) : on ne touche a rien pour rester idempotent.
	if ( preg_match( '/wp-block-post-author__name[^"]*"\s*>\s*<a\b/', $html ) ) {
		return $html;
	}

	$author_id = (int) get_post_field( 'post_author', get_the_ID() );
	if ( ! $author_id ) {
		return $html;
	}
	$url = get_author_posts_url( $author_id );
	if ( ! $url ) {
		return $html;
	}

	return preg_replace_callback(
		'/<p class="([^"]*\bwp-block-post-author__name\b[^"]*)">(.*?)<\/p>/s',
		function ( $m ) use ( $url ) {
			return '<p class="' . $m[1] . '"><a href="' . esc_url( $url ) . '">' . $m[2] . '</a></p>';
		},
		$html,
		1
	);
}, 10, 2 );
