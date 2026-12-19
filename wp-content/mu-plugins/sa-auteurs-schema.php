<?php
/**
 * Plugin Name: SA Auteurs et schema
 * Description: 1) Affiche la biographie (et la vraie photo si disponible) de l'auteur sur sa
 *              page auteur. 2) Ajoute la biographie (et le jobTitle + sameAs croise des deux
 *              comptes + photo de Hicham Jikh Cheddad) dans le schema Rank Math (Person).
 *              3) Retire les doublons NewsArticle / Open Graph (Rank Math reste la seule
 *              source). 4) Remplace le Gravatar (silhouette generique quand aucune photo n'est
 *              configuree sur gravatar.com) par la vraie photo deja en ligne sur le site,
 *              partout ou WordPress affiche un avatar pour cet auteur. 5) Corrige le headline
 *              NewsArticle du schema Rank Math, qui reprend le titre SEO (titre + " | Souss
 *              Actualites") tronque a l'aveugle vers 110 caracteres : sur les titres longs ca
 *              laisse un fragment du nom de la marque ("... | Souss"). Le headline redevient le
 *              titre editorial seul, espaces normalises, tronque proprement si besoin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vraie photo (hebergee sur souss-actualites.com) a utiliser a la place du Gravatar pour un
 * auteur donne, si on en a une. Centralisee ici pour servir a la fois l'affichage et le schema.
 * Hicham Jikh Cheddad (#1) a une vraie photo deja en ligne (deja utilisee sur /la-redaction/,
 * dans le sitemap) mais son adresse n'a pas de photo configuree sur gravatar.com : sans ca,
 * Google (et tout visiteur sans gravatar) ne voit qu'une silhouette generique "mystery man".
 */
function sa_author_photo( $user_id ) {
	$photos = array(
		1 => array(
			'url'    => 'https://souss-actualites.com/wp-content/uploads/2026/11/hicham-jikh-cheddad-directeur-souss-actualites-hd.jpg',
			'width'  => 800,
			'height' => 800,
			'alt'    => 'Hicham Jikh Cheddad, directeur de Souss Actualités',
		),
	);
	return $photos[ $user_id ] ?? null;
}

// 1) Photo (si disponible) + biographie sous le titre de la page auteur.
add_filter( 'render_block', function ( $html, $block ) {
	if ( ! is_author() || 'core/query-title' !== ( $block['blockName'] ?? '' ) ) {
		return $html;
	}
	$uid   = (int) get_queried_object_id();
	$photo = sa_author_photo( $uid );
	if ( $photo ) {
		$html .= '<img src="' . esc_url( $photo['url'] ) . '" width="' . (int) $photo['width'] . '" height="' . (int) $photo['height'] . '" alt="' . esc_attr( $photo['alt'] ) . '" style="width:120px;height:120px;border-radius:50%;object-fit:cover;margin:12px 0;display:block;" />';
	}
	$bio = get_the_author_meta( 'description', $uid );
	if ( $bio ) {
		$html .= '<p class="sa-author-bio" style="max-width:720px;margin:12px 0 24px;font-size:1.05em;line-height:1.6;">' . esc_html( $bio ) . '</p>';
	}
	return $html;
}, 10, 2 );

// 4) Remplace le Gravatar par la vraie photo pour les auteurs qui en ont une (voir
// sa_author_photo ci-dessus). N'affecte que les auteurs listes ; les autres gardent Gravatar.
add_filter( 'get_avatar_url', function ( $url, $id_or_email ) {
	$user = false;
	if ( $id_or_email instanceof WP_User ) {
		$user = $id_or_email;
	} elseif ( is_numeric( $id_or_email ) ) {
		$user = get_user_by( 'id', $id_or_email );
	} elseif ( is_object( $id_or_email ) && isset( $id_or_email->user_id ) ) {
		$user = get_user_by( 'id', (int) $id_or_email->user_id );
	} elseif ( is_string( $id_or_email ) ) {
		$user = get_user_by( 'email', $id_or_email );
	}
	if ( ! $user ) {
		return $url;
	}
	$photo = sa_author_photo( $user->ID );
	return $photo ? $photo['url'] : $url;
}, 10, 2 );

// 2) Biographie dans le schema Person de Rank Math.
add_filter( 'rank_math/json_ld', function ( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}
	if ( is_author() ) {
		$uid = (int) get_queried_object_id();
	} elseif ( is_singular( 'post' ) ) {
		$uid = (int) get_post_field( 'post_author', get_queried_object_id() );
	} else {
		return $data;
	}
	$bio = $uid ? get_the_author_meta( 'description', $uid ) : '';

	// Hicham Jikh Cheddad ecrit sous deux comptes WordPress distincts : #1 "hicham-jikh-cheddad"
	// (articles francais, anciennement "lahcen") et #3 "hicham-ar" (articles arabes). jobTitle
	// n'existe pas dans l'interface gratuite de Rank Math ; sameAs doit faire le lien entre les
	// deux pages d'auteur en plus de rexfoot.com. Ne concerne aucun autre auteur.
	$sa_hicham_job_title   = 'Directeur de la publication de Souss Actualités';
	$sa_hicham_extra_links = array(
		1 => array( 'https://souss-actualites.com/author/hicham-ar/', 'https://rexfoot.com' ),
		3 => array( 'https://souss-actualites.com/author/hicham-jikh-cheddad/', 'https://rexfoot.com' ),
	);

	foreach ( $data as $key => $entity ) {
		if ( ! is_array( $entity ) || empty( $entity['@type'] ) ) {
			continue;
		}
		$types = (array) $entity['@type'];
		if ( ! in_array( 'Person', $types, true ) ) {
			continue;
		}
		if ( $bio ) {
			$data[ $key ]['description'] = $bio;
		}

		$photo = sa_author_photo( $uid );
		if ( $photo ) {
			$data[ $key ]['image'] = array(
				'@type'   => 'ImageObject',
				'@id'     => $photo['url'],
				'url'     => $photo['url'],
				'width'   => $photo['width'],
				'height'  => $photo['height'],
				'caption' => $photo['alt'],
			);
		}

		if ( isset( $sa_hicham_extra_links[ $uid ] ) ) {
			$data[ $key ]['jobTitle'] = $sa_hicham_job_title;

			$same_as = isset( $entity['sameAs'] ) && is_array( $entity['sameAs'] ) ? $entity['sameAs'] : array();
			foreach ( $sa_hicham_extra_links[ $uid ] as $link ) {
				if ( ! in_array( $link, $same_as, true ) ) {
					$same_as[] = $link;
				}
			}
			$data[ $key ]['sameAs'] = $same_as;
		}
	}
	return $data;
}, 99 );

// 3) Retire les deux anciens blocs NewsArticle + og: en double
//    (mu-plugin schema-news-article.php et functions.php du theme enfant).
add_action( 'wp_head', function () {
	global $wp_filter;
	if ( empty( $wp_filter['wp_head'] ) || ! is_object( $wp_filter['wp_head'] ) ) {
		return;
	}
	foreach ( $wp_filter['wp_head']->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $cb ) {
			if ( ! ( $cb['function'] instanceof Closure ) ) {
				continue;
			}
			try {
				$file = wp_normalize_path( ( new ReflectionFunction( $cb['function'] ) )->getFileName() );
			} catch ( Throwable $e ) {
				continue;
			}
			if ( substr( $file, -strlen( 'mu-plugins/schema-news-article.php' ) ) === 'mu-plugins/schema-news-article.php'
				|| substr( $file, -strlen( 'themes/extendable-child/functions.php' ) ) === 'themes/extendable-child/functions.php' ) {
				remove_action( 'wp_head', $cb['function'], $priority );
			}
		}
	}
}, -1000 );

// 5) Le headline NewsArticle de Rank Math reprend le titre SEO (titre + " | Souss Actualites"),
// tronque a l'aveugle vers 110 caracteres sur un mot entier : sur les titres longs, ca laisse un
// fragment du nom de marque en fin de headline ("... | Souss"). Google veut le titre editorial
// de l'article dans "headline", pas le titre SEO avec son suffixe de marque : on le reconstruit
// ici a partir du vrai titre du post, espaces/insecables multiples reduits a un seul.
add_filter( 'rank_math/json_ld', function ( $data ) {
	if ( ! is_array( $data ) || ! is_singular( 'post' ) ) {
		return $data;
	}

	$title = html_entity_decode( wp_strip_all_tags( get_the_title( get_queried_object_id() ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$title = trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $title ) );
	if ( '' === $title ) {
		return $data;
	}

	if ( mb_strlen( $title ) > 110 ) {
		$cut        = mb_substr( $title, 0, 110 );
		$last_space = mb_strrpos( $cut, ' ' );
		if ( false !== $last_space ) {
			$cut = mb_substr( $cut, 0, $last_space );
		}
		$title = rtrim( $cut, " ,;:–-" ) . '…';
	}

	foreach ( $data as $key => $entity ) {
		if ( is_array( $entity ) && ! empty( $entity['@type'] ) && in_array( 'NewsArticle', (array) $entity['@type'], true ) ) {
			$data[ $key ]['headline'] = $title;
		}
	}
	return $data;
}, 99 );
