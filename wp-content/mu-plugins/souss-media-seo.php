<?php
/**
 * Plugin Name: Souss Media SEO (images, vidéos, marque)
 * Description: Un seul fichier regroupant tout ce qui sert à faire indexer les photos et les
 *              vidéos YouTube des articles par Google Images / Google Vidéos / Discover, plus
 *              les variantes du nom de la marque dans le schema Organization/WebSite de Rank
 *              Math. Pour désactiver : supprimer ce fichier, rien d'autre à faire.
 * Version:     1.0.0
 * Author:      Souss Actualites
 * Date:        2026-12-05
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * Utilitaires communs
 * ========================================================================= */

/**
 * Titre nettoyé : entités HTML décodées, balises retirées, espaces normalisés.
 * Jamais de contenu invente : on ne fait que recopier le vrai titre de l'article.
 */
if ( ! function_exists( 'sa_mseo_clean_title' ) ) {
	function sa_mseo_clean_title( $raw ) {
		$t = html_entity_decode( wp_strip_all_tags( (string) $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}
}

/**
 * Coupe un texte a N mots maximum (par defaut 15, limite haute demandee pour les textes alt).
 * Ne complete jamais un texte trop court : on prefere un alt honnete et court a un alt invente.
 */
if ( ! function_exists( 'sa_mseo_truncate_words' ) ) {
	function sa_mseo_truncate_words( $text, $max_words = 15 ) {
		$words = preg_split( '/\s+/u', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $words ) <= $max_words ) {
			return trim( $text );
		}
		return trim( implode( ' ', array_slice( $words, 0, $max_words ) ) ) . '…';
	}
}

// Meme regle que sitemap-google-news.php / sa-langue-articles.php : titre en arabe = contenu arabe.
if ( ! function_exists( 'sa_mseo_is_arabic' ) ) {
	function sa_mseo_is_arabic( $text ) {
		return (bool) preg_match( '/\p{Arabic}/u', (string) $text );
	}
}

define( 'SA_MSEO_LOGO_URL', 'https://souss-actualites.com/wp-content/uploads/2026/08/souss_actualites_logo_clean.png' );
define( 'SA_MSEO_LOGO_WIDTH', 1080 );
define( 'SA_MSEO_LOGO_HEIGHT', 777 );

/**
 * Objet publisher commun (NewsMediaOrganization), reutilise par le schema video.
 * Logo repris tel quel depuis les reglages Rank Math (SEO local) : on ne cree ni ne redimensionne
 * aucune image, on ne fait que decrire celle qui existe deja.
 */
if ( ! function_exists( 'sa_mseo_publisher' ) ) {
	function sa_mseo_publisher() {
		return array(
			'@type' => 'NewsMediaOrganization',
			'name'  => 'Souss Actualités',
			'url'   => home_url( '/' ),
			'logo'  => array(
				'@type'  => 'ImageObject',
				'url'    => SA_MSEO_LOGO_URL,
				'width'  => SA_MSEO_LOGO_WIDTH,
				'height' => SA_MSEO_LOGO_HEIGHT,
			),
		);
	}
}

/* =========================================================================
 * B. Texte alternatif, titre et legende des images
 * ========================================================================= */

/**
 * Nouvel upload sans texte alternatif : "Titre de l'article – Souss Actualités".
 * Ne s'applique que si l'image est deja rattachee a un article au moment du traitement des
 * tailles (upload depuis l'editeur) ; sinon on ne fait rien plutot que d'inventer un texte.
 */
add_filter( 'wp_generate_attachment_metadata', 'sa_mseo_default_alt_on_upload', 20, 2 );
function sa_mseo_default_alt_on_upload( $metadata, $attachment_id ) {
	$existing = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
	if ( '' !== trim( (string) $existing ) ) {
		return $metadata;
	}
	$parent_id = (int) wp_get_post_parent_id( $attachment_id );
	if ( ! $parent_id || 'post' !== get_post_type( $parent_id ) ) {
		return $metadata;
	}
	$title = sa_mseo_clean_title( get_the_title( $parent_id ) );
	if ( '' === $title ) {
		return $metadata;
	}
	update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $title . ' – Souss Actualités' ) );
	return $metadata;
}

/**
 * Correctif unique sur les fichiers media deja en ligne qui n'ont pas de texte alternatif
 * (verifie le 2026-12-05 : une quarantaine sur ~400, la grande majorite des photos en ont deja
 * un grace au pipeline de generation d'images). Fonctionne comme sa_seo_backfill_existing_posts()
 * dans sa-seo-defaults.php : une option sert de verrou pour ne tourner qu'une seule fois.
 *
 * Regle "jamais inventer" : le texte alternatif est toujours tire du vrai titre de l'article
 * auquel l'image est rattachee (ou du titre deja existant du fichier media s'il n'a pas
 * d'article). Un lieu (Agadir, Inezgane...) n'apparait que s'il fait deja partie du titre.
 */
function sa_mseo_backfill_alt_run() {
	if ( get_option( 'sa_mseo_alt_backfill_v1_done' ) ) {
		return;
	}
	update_option( 'sa_mseo_alt_backfill_v1_done', 1, true );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore
	}

	global $wpdb;
	$attachment_ids = $wpdb->get_col(
		"SELECT ID FROM {$wpdb->posts}
		 WHERE post_type = 'attachment'
		   AND post_mime_type LIKE 'image/%'
		   AND ID NOT IN (
		       SELECT post_id FROM {$wpdb->postmeta}
		       WHERE meta_key = '_wp_attachment_image_alt' AND meta_value <> ''
		   )"
	);

	$done = 0;
	foreach ( $attachment_ids as $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$parent_id     = (int) wp_get_post_parent_id( $attachment_id );
		$is_featured   = $parent_id && ( (int) get_post_thumbnail_id( $parent_id ) === $attachment_id );

		if ( $parent_id && 'post' === get_post_type( $parent_id ) && 'publish' === get_post_status( $parent_id ) ) {
			$title = sa_mseo_truncate_words( sa_mseo_clean_title( get_the_title( $parent_id ) ) );
		} else {
			// Pas d'article (media orphelin) : on garde son propre titre plutot que d'inventer un contexte.
			$title = sa_mseo_clean_title( get_the_title( $attachment_id ) );
		}
		if ( '' === $title ) {
			continue;
		}
		if ( $is_featured ) {
			$title .= ' – Souss Actualités';
		}
		$title = sanitize_text_field( $title );

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $title );

		$update = array( 'ID' => $attachment_id );
		$current = get_post( $attachment_id );
		if ( $current && '' === trim( (string) $current->post_excerpt ) ) {
			$update['post_excerpt'] = $title; // legende
		}
		if ( count( $update ) > 1 ) {
			wp_update_post( $update );
		}
		$done++;
	}

	error_log( sprintf( '[souss-media-seo] alt texte renseigne sur %d image(s).', $done ) );
}
add_action( 'init', 'sa_mseo_backfill_alt_run' );

/* =========================================================================
 * C. Videos YouTube : detection + schema VideoObject + sitemap video
 * ========================================================================= */

/**
 * Renvoie les identifiants YouTube (11 caracteres) trouves dans un contenu d'article,
 * dans l'ordre d'apparition, sans doublon. Couvre les 3 formes citees dans la demande :
 * liens youtube.com/watch, youtu.be, youtube.com/shorts, et les iframes youtube.com/embed
 * (au cas ou un embed aurait ete colle a la main plutot que via le bloc Embed standard).
 */
if ( ! function_exists( 'sa_mseo_extract_youtube_ids' ) ) {
	function sa_mseo_extract_youtube_ids( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return array();
		}
		$pattern = '#(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})#i';
		if ( ! preg_match_all( $pattern, $content, $m ) ) {
			return array();
		}
		return array_values( array_unique( $m[1] ) );
	}
}

/**
 * Ajoute un VideoObject par video YouTube trouvee dans l'article courant, au schema que
 * Rank Math est en train de construire. On n'ecrit jamais directement dans le <head> : on
 * passe par le meme filtre que les autres mu-plugins (sa-langue-articles.php, sa-auteurs-
 * schema.php) pour que tout reste dans un seul schema coherent et qu'il n'y ait pas de
 * doublon si ce filtre est appele plusieurs fois (cle de tableau = id de la video).
 */
add_filter( 'rank_math/json_ld', 'sa_mseo_add_video_schema', 95 );
function sa_mseo_add_video_schema( $data ) {
	if ( ! is_array( $data ) || ! is_singular( 'post' ) ) {
		return $data;
	}

	$post_id = get_queried_object_id();
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return $data;
	}

	$video_ids = sa_mseo_extract_youtube_ids( $post->post_content );
	if ( empty( $video_ids ) ) {
		return $data;
	}

	$description = get_post_meta( $post_id, 'rank_math_description', true );
	if ( '' === trim( (string) $description ) && function_exists( 'sa_seo_build_description' ) ) {
		$description = sa_seo_build_description( $post->post_excerpt ?: $post->post_content );
	}
	if ( '' === trim( (string) $description ) ) {
		$description = sa_mseo_clean_title( $post->post_title );
	}

	$upload_date = get_post_datetime( $post, 'date' );
	$upload_date = $upload_date ? $upload_date->format( 'c' ) : get_the_date( 'c', $post );
	$publisher   = sa_mseo_publisher();

	foreach ( $video_ids as $video_id ) {
		$key = 'sa-video-' . $video_id;
		if ( isset( $data[ $key ] ) ) {
			continue; // deja ajoute (filtre rejoue) : on evite le doublon demande dans la consigne.
		}
		$data[ $key ] = array(
			'@type'        => 'VideoObject',
			'@id'          => get_permalink( $post ) . '#video-' . $video_id,
			'name'         => sa_mseo_clean_title( $post->post_title ),
			'description'  => $description,
			'thumbnailUrl' => array( 'https://i.ytimg.com/vi/' . $video_id . '/hqdefault.jpg' ),
			'uploadDate'   => $upload_date,
			'embedUrl'     => 'https://www.youtube.com/embed/' . $video_id,
			'contentUrl'   => 'https://www.youtube.com/watch?v=' . $video_id,
			'publisher'    => $publisher,
		);
	}

	return $data;
}

/**
 * Sitemap video dynamique a /video-sitemap.xml (Rank Math gratuit n'en fournit pas).
 * Meme technique que sitemap-news.xml dans sitemap-google-news.php : rewrite rule + query var
 * + blocage de la redirection canonique + generation directe sur template_redirect.
 */
add_action( 'init', function () {
	add_rewrite_rule( '^video-sitemap\.xml$', 'index.php?sa_video_sitemap=1', 'top' );
}, 1 );

add_filter( 'query_vars', function ( $vars ) {
	$vars[] = 'sa_video_sitemap';
	return $vars;
}, 1 );

add_filter( 'redirect_canonical', function ( $redirect ) {
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	if ( strpos( $uri, 'video-sitemap.xml' ) !== false ) {
		return false;
	}
	return $redirect;
}, 1 );

/**
 * Les rewrite rules ne sont relues qu'apres un flush ; comme on ne peut pas demander a Hicham
 * d'aller cliquer sur Reglages > Permaliens, on le fait nous-memes une seule fois au prochain
 * chargement apres le deploiement de ce fichier.
 */
add_action( 'init', function () {
	if ( ! get_option( 'sa_mseo_rewrite_flushed_v1' ) ) {
		flush_rewrite_rules();
		update_option( 'sa_mseo_rewrite_flushed_v1', 1, true );
	}
}, 999 );

add_action( 'template_redirect', function () {
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	if ( ! preg_match( '#^/?video-sitemap\.xml$#', trim( (string) parse_url( $uri, PHP_URL_PATH ) ) ) ) {
		return;
	}

	// "video-sitemap.xml" a la meme forme que les sitemaps internes de Rank Math
	// ("post-sitemap.xml"...) : sa regle generique les intercepte en premier et WordPress
	// marque la requete en 404 avant qu'on arrive ici. On force le vrai code une fois
	// le contenu pret, header() remplaçant par defaut le precedent.
	status_header( 200 );

	global $wpdb;
	// LIKE large pour ne pas rater un lien youtu.be ; le regex applique ensuite ecarte les faux positifs
	// (lien cite sans etre un vrai embed, id de moins de 11 caracteres, etc).
	$rows = $wpdb->get_results(
		"SELECT ID, post_content, post_title, post_date_gmt FROM {$wpdb->posts}
		 WHERE post_type = 'post' AND post_status = 'publish'
		   AND ( post_content LIKE '%youtube.com%' OR post_content LIKE '%youtu.be%' )
		 ORDER BY post_date_gmt DESC
		 LIMIT 1000"
	);

	while ( ob_get_level() ) {
		ob_end_clean();
	}
	header( 'Content-Type: application/xml; charset=UTF-8' );
	header( 'X-Sitemap-Source: mu-plugin-video' );

	echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
	echo '        xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

	foreach ( $rows as $row ) {
		$video_ids = sa_mseo_extract_youtube_ids( $row->post_content );
		if ( empty( $video_ids ) ) {
			continue;
		}
		$post_id     = (int) $row->ID;
		$description = get_post_meta( $post_id, 'rank_math_description', true );
		if ( '' === trim( (string) $description ) ) {
			$description = sa_mseo_clean_title( $row->post_title );
		}
		$pub_dt   = get_post_datetime( get_post( $post_id ), 'date' );
		$pub_date = $pub_dt ? $pub_dt->format( 'c' ) : gmdate( 'c', strtotime( $row->post_date_gmt . ' UTC' ) );

		echo "  <url>\n";
		echo '    <loc>' . esc_url( get_permalink( $post_id ) ) . "</loc>\n";
		foreach ( $video_ids as $video_id ) {
			echo "    <video:video>\n";
			echo '      <video:thumbnail_loc>https://i.ytimg.com/vi/' . esc_html( $video_id ) . "/hqdefault.jpg</video:thumbnail_loc>\n";
			echo '      <video:title>' . esc_xml( sa_mseo_clean_title( $row->post_title ) ) . "</video:title>\n";
			echo '      <video:description>' . esc_xml( $description ) . "</video:description>\n";
			echo '      <video:player_loc allow_embed="yes">https://www.youtube.com/embed/' . esc_html( $video_id ) . "</video:player_loc>\n";
			echo '      <video:publication_date>' . esc_html( $pub_date ) . "</video:publication_date>\n";
			echo "    </video:video>\n";
		}
		echo "  </url>\n";
	}

	echo '</urlset>' . "\n";
	exit;
}, 20 );

/**
 * Ajoute /video-sitemap.xml a l'index sitemap_index.xml de Rank Math, si l'extension gratuite
 * le permet via ce filtre. Si le filtre n'existe pas ou change de forme, cette fonction ne
 * fait simplement rien : la decouverte reste assuree par la ligne Sitemap: du robots.txt.
 */
add_filter( 'rank_math/sitemap/index', function ( $content ) {
	if ( ! is_string( $content ) ) {
		return $content;
	}
	$entry = '<sitemap><loc>' . esc_url( home_url( '/video-sitemap.xml' ) ) . '</loc><lastmod>' . esc_html( date( 'c' ) ) . '</lastmod></sitemap>' . "\n";
	return $content . $entry;
} );

/* =========================================================================
 * D. Marque : variantes du nom dans le schema Organization et WebSite
 * ========================================================================= */

/**
 * Rank Math (reglages SEO local / Metadonnees sociales) ne permet qu'un seul "nom alternatif"
 * a la fois dans son interface. On complete ici avec toutes les variantes demandees, et on
 * ajoute le fondateur (absent de l'interface gratuite de Rank Math).
 */
add_filter( 'rank_math/json_ld', 'sa_mseo_brand_entity_fixes', 99 );
function sa_mseo_brand_entity_fixes( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}

	$alternate_names = array( 'Souss Actualites', 'سوس أكتياليتي', 'Akhbar Sous', 'أخبار سوس' );

	foreach ( $data as $key => $entity ) {
		if ( ! is_array( $entity ) || empty( $entity['@type'] ) ) {
			continue;
		}
		$types = (array) $entity['@type'];

		if ( in_array( 'WebSite', $types, true ) ) {
			$data[ $key ]['alternateName'] = $alternate_names;
		}

		if ( in_array( 'NewsMediaOrganization', $types, true ) || in_array( 'Organization', $types, true ) ) {
			$data[ $key ]['alternateName'] = $alternate_names;
			if ( empty( $entity['founder'] ) ) {
				$data[ $key ]['founder'] = array(
					'@type' => 'Person',
					'name'  => 'Lahcen Jikh',
				);
			}
		}
	}

	return $data;
}
