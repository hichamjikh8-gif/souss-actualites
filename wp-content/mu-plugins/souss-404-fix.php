<?php
/**
 * Plugin Name: Souss 404 Fix
 * Description: Corrige les ~1200 URLs en 404 signalees par Search Console (validation du
 *              12/12/2026) : anciens articles en double supprimes (slug avec suffixe -N,
 *              francais et arabe) et paginations qui ne correspondent plus au nombre reel de
 *              pages. Ne s'execute que sur une 404 reelle, jamais sur une page qui fonctionne.
 *              301 vers la bonne URL quand on la trouve avec certitude, sinon 410 (jamais vers
 *              la page d'accueil au hasard). Aucune dependance a un plugin externe.
 *              Pour desactiver : supprimer ce fichier.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SA404_CACHE_TTL', 12 * HOUR_IN_SECONDS );

add_action( 'template_redirect', 'sa404_handle', 5 );
function sa404_handle() {
	if ( ! is_404() ) {
		return;
	}

	$uri  = $_SERVER['REQUEST_URI'] ?? '';
	$path = parse_url( $uri, PHP_URL_PATH );
	if ( ! is_string( $path ) || '' === $path ) {
		return;
	}
	// Minuscule uniquement : on NE decode PAS ici. WordPress stocke deja les slugs non-latins
	// (arabe...) percent-encodes en minuscules dans post_name (verifie en base : ex.
	// "%d8%a7%d9%84%d8%ad..."), donc comparer tel quel (juste en minuscules) reproduit
	// exactement ce format sans risque de corrompre l'UTF-8 par un aller-retour decode/encode.
	$path = strtolower( trim( $path, '/' ) );
	if ( '' === $path ) {
		return;
	}

	$cache_key = 'sa404_' . md5( $path );
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		sa404_apply( $cached, $uri );
		return;
	}

	$result = null;

	if ( preg_match( '#^(?:(.+)/)?page/(\d+)$#', $path, $m ) ) {
		$result = sa404_resolve_pagination( $m[1] ?? '', (int) $m[2] );
	} elseif ( preg_match( '#^(\d{4})/(\d{2})/(\d{2})/([^/]+)$#', $path, $m ) ) {
		$result = sa404_resolve_post( $m[1], $m[2], $m[3], $m[4] );
	}

	if ( null === $result ) {
		return; // 404 sans rapport avec un article ou une pagination : on n'y touche pas.
	}

	set_transient( $cache_key, $result, SA404_CACHE_TTL );
	sa404_apply( $result, $uri );
}

/**
 * Applique la decision (redirection ou 410), avec garde anti-boucle : si la cible calculee est
 * la page courante elle-meme, on part sur 410 plutot que de rediriger une URL vers elle-meme.
 */
function sa404_apply( $result, $current_uri ) {
	if ( 'redirect' === ( $result['type'] ?? '' ) && ! empty( $result['url'] ) ) {
		$current_path = (string) parse_url( (string) $current_uri, PHP_URL_PATH );
		$target_path  = (string) parse_url( $result['url'], PHP_URL_PATH );
		if ( untrailingslashit( $target_path ) !== untrailingslashit( $current_path ) ) {
			wp_safe_redirect( $result['url'], 301 );
			exit;
		}
	}
	status_header( 410 );
	nocache_headers();
	exit;
}

/**
 * post_name non-latin de WordPress = rawurlencode() des octets UTF-8, hex en minuscules
 * (voir WP core utf8_uri_encode()). On reproduit ce format pour comparer un texte decode
 * a ce qui est reellement stocke en base.
 */
function sa404_slug_encode( $text ) {
	return strtolower( rawurlencode( $text ) );
}

/**
 * 404 sur /AAAA/MM/JJ/slug/ : slug avec suffixe -N (duplicata supprime) ou slug introuvable.
 * a) suffixe -N retire -> correspondance exacte.
 * b) sinon, recherche par prefixe de slug (slugs arabes tronques) + meme date.
 * c) sinon, meme prefixe sans contrainte de date.
 * Ne redirige que s'il y a EXACTEMENT un resultat ; sinon 410.
 */
function sa404_resolve_post( $y, $mo, $d, $raw_slug ) {
	global $wpdb;

	$decoded      = rawurldecode( $raw_slug );
	$decoded_base = preg_replace( '#-\d+$#', '', $decoded );

	// a) Suffixe numerique de duplicata retire : correspondance exacte du slug restant.
	if ( $decoded_base !== $decoded ) {
		$candidate = sa404_slug_encode( $decoded_base );
		$id        = $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_name = %s LIMIT 1",
			$candidate
		) );
		if ( $id ) {
			return array(
				'type' => 'redirect',
				'url'  => get_permalink( (int) $id ),
			);
		}
	}

	// b)/c) Recherche par prefixe. mb_substr sur le texte DECODE : un caractere arabe pese
	// ~6 caracteres une fois percent-encode, donc tronquer sur la forme encodee donnerait un
	// prefixe de 3-4 lettres arabes (bien trop frequent). 20 caracteres reels reste assez
	// specifique pour un titre d'actualite tout en tolerant une troncature WordPress.
	$prefix_text = mb_substr( $decoded_base, 0, 20, 'UTF-8' );
	if ( '' === trim( $prefix_text, '-' ) ) {
		return array( 'type' => '410' );
	}
	$like = $wpdb->esc_like( sa404_slug_encode( $prefix_text ) ) . '%';

	$date_start = "$y-$mo-$d 00:00:00";
	$date_end   = "$y-$mo-$d 23:59:59";
	$ids        = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts}
		 WHERE post_type = 'post' AND post_status = 'publish'
		   AND post_name LIKE %s AND post_date BETWEEN %s AND %s
		 LIMIT 2",
		$like, $date_start, $date_end
	) );
	if ( 1 === count( $ids ) ) {
		return array(
			'type' => 'redirect',
			'url'  => get_permalink( (int) $ids[0] ),
		);
	}

	// Meme prefixe, sans la contrainte de date (au cas ou le duplicata aurait ete publie
	// un autre jour que l'original) : toujours strictement 1 seul resultat exige.
	$ids2 = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts}
		 WHERE post_type = 'post' AND post_status = 'publish' AND post_name LIKE %s
		 LIMIT 2",
		$like
	) );
	if ( 1 === count( $ids2 ) ) {
		return array(
			'type' => 'redirect',
			'url'  => get_permalink( (int) $ids2[0] ),
		);
	}

	return array( 'type' => '410' );
}

/**
 * 404 sur .../page/N/ au-dela du nombre reel de pages (purge des duplicata = moins de
 * pages qu'avant). Calcule le vrai nombre de pages pour l'archive concernee (accueil,
 * categorie, etiquette, auteur, archive de date) et redirige vers la derniere page existante.
 * Base non reconnue, ou N en realite valide (pas un vrai depassement) : on ne risque pas
 * de redirection fausse -> null (accueil) ou 410 (base reconnue mais incoherente).
 */
function sa404_resolve_pagination( $base, $requested_page ) {
	global $wpdb;

	$base     = trim( $base, '/' );
	$per_page = (int) get_option( 'posts_per_page' );
	if ( $per_page < 1 ) {
		$per_page = 10;
	}

	$count    = null;
	$base_url = null;

	if ( '' === $base ) {
		$count    = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish'"
		);
		$base_url = home_url( '/' );
	} elseif ( preg_match( '#^category/(.+)$#', $base, $m ) ) {
		$segments = explode( '/', $m[1] );
		$term     = get_term_by( 'slug', end( $segments ), 'category' );
		if ( ! $term || is_wp_error( $term ) ) {
			return array( 'type' => '410' );
		}
		$count    = (int) $term->count;
		$base_url = get_term_link( $term );
	} elseif ( preg_match( '#^tag/(.+)$#', $base, $m ) ) {
		$term = get_term_by( 'slug', $m[1], 'post_tag' );
		if ( ! $term || is_wp_error( $term ) ) {
			return array( 'type' => '410' );
		}
		$count    = (int) $term->count;
		$base_url = get_term_link( $term );
	} elseif ( preg_match( '#^author/([^/]+)$#', $base, $m ) ) {
		$user = get_user_by( 'slug', $m[1] );
		if ( ! $user ) {
			return array( 'type' => '410' );
		}
		$count    = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_author = %d",
			$user->ID
		) );
		$base_url = get_author_posts_url( $user->ID );
	} elseif ( preg_match( '#^(\d{4})(?:/(\d{2})(?:/(\d{2}))?)?$#', $base, $m ) ) {
		$where = 'YEAR(post_date) = %d';
		$args  = array( (int) $m[1] );
		if ( ! empty( $m[2] ) ) {
			$where  .= ' AND MONTH(post_date) = %d';
			$args[] = (int) $m[2];
		}
		if ( ! empty( $m[3] ) ) {
			$where  .= ' AND DAYOFMONTH(post_date) = %d';
			$args[] = (int) $m[3];
		}
		$count    = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND $where",
			$args
		) );
		$base_url = home_url( '/' . $base . '/' );
	} else {
		return array( 'type' => '410' );
	}

	if ( is_wp_error( $base_url ) || ! $base_url ) {
		return array( 'type' => '410' );
	}

	$max_pages = max( 1, (int) ceil( $count / $per_page ) );
	if ( $requested_page <= $max_pages ) {
		// Pas un vrai depassement de pagination : on ne sait pas pourquoi c'est en 404,
		// on ne risque pas de redirection ni de 410 incorrect.
		return null;
	}

	$target = $max_pages > 1
		? trailingslashit( $base_url ) . 'page/' . $max_pages . '/'
		: $base_url;

	return array(
		'type' => 'redirect',
		'url'  => $target,
	);
}
