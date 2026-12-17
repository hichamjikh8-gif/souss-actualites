<?php
/**
 * Plugin Name: Souss Categories de ville
 * Description: A la publication/mise a jour d'un article (post_type "post"), ajoute
 *              automatiquement la categorie de ville si le titre ou l'extrait mentionnent
 *              cette ville (francais ou arabe, insensible a la casse et aux accents).
 *              N'enleve jamais une categorie existante : ajout seulement (append).
 *              Pour desactiver : supprimer ce fichier.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'save_post', 'sa_city_categories_assign', 10, 2 );
function sa_city_categories_assign( $post_id, $post ) {
	if ( ! ( $post instanceof WP_Post ) || 'post' !== $post->post_type ) {
		return;
	}
	if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) {
		return;
	}

	// ID de categorie => formes a rechercher (FR + AR). "Tata" est volontairement un mot
	// court : il est recherche en mot entier (voir sa_city_cat_contains) pour ne pas
	// matcher a l'interieur d'un autre mot.
	$city_categories = array(
		102 => array( 'Agadir', 'أكادير', 'اكادير' ),
		103 => array( 'Inezgane', 'إنزكان', 'انزكان' ),
		104 => array( 'Ait Melloul', 'آيت ملول', 'ايت ملول' ),
		105 => array( 'Taroudant', 'تارودانت' ),
		106 => array( 'Tiznit', 'تيزنيت' ),
		107 => array( 'Chtouka', 'Ait Baha', 'اشتوكة', 'شتوكة' ),
		108 => array( 'Tata', 'طاطا' ),
	);

	// remove_accents() (fonction WordPress Core) neutralise les accents latins (Aït -> Ait)
	// sans toucher a l'arabe, qui n'a pas d'accents de ce type.
	$haystack = remove_accents( $post->post_title . ' ' . $post->post_excerpt );

	$existing_cats = wp_get_post_categories( $post_id );
	$to_add        = array();

	foreach ( $city_categories as $cat_id => $needles ) {
		if ( in_array( $cat_id, $existing_cats, true ) ) {
			continue; // deja assignee, rien a faire.
		}
		foreach ( $needles as $needle ) {
			if ( sa_city_cat_contains( $haystack, $needle ) ) {
				$to_add[] = $cat_id;
				break;
			}
		}
	}

	if ( ! empty( $to_add ) ) {
		wp_set_post_categories( $post_id, $to_add, true ); // true = append, ne retire rien.
	}
}

/**
 * Recherche $needle dans $haystack en mot entier, insensible a la casse, compatible
 * Unicode (arabe inclus). \p{L}/\p{N} remplace \b, qui ne reconnait pas les lettres
 * arabes comme "lettres" en PCRE.
 */
function sa_city_cat_contains( $haystack, $needle ) {
	$needle = remove_accents( $needle );
	$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $needle, '/' ) . '(?![\p{L}\p{N}])/iu';
	return (bool) preg_match( $pattern, $haystack );
}
