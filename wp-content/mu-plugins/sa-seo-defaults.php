<?php
/**
 * Titre et meta description SEO (Rank Math) appliqués explicitement en PHP,
 * sans dépendre du gabarit global Rank Math (constaté peu fiable sur les
 * articles existants : suffixe absent, description tronquée en plein mot).
 * Couvre les 3 points de création d'article (event engine, brouillon manuel,
 * syndication) et corrige une fois les articles déjà publiés.
 */

if ( ! function_exists( 'sa_seo_build_title' ) ) {
	function sa_seo_build_title( $raw_title ) {
		$raw_title = trim( wp_strip_all_tags( $raw_title ) );
		$suffix    = ' | Souss Actualités';
		if ( substr( $raw_title, -strlen( $suffix ) ) === $suffix ) {
			return $raw_title; // déjà présent, idempotent
		}
		return $raw_title . $suffix;
	}
}

if ( ! function_exists( 'sa_seo_ends_properly' ) ) {
	function sa_seo_ends_properly( $text ) {
		$text = rtrim( $text );
		if ( $text === '' ) {
			return false;
		}
		$last = mb_substr( $text, -1 );
		return in_array( $last, array( '.', '!', '?', '…' ), true );
	}
}

if ( ! function_exists( 'sa_seo_build_description' ) ) {
	function sa_seo_build_description( $text, $max_length = 155 ) {
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '#https?://\S+#i', '', $text ); // liens video/sources collent en texte brut
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );
		if ( $text === '' ) {
			return '';
		}
		if ( mb_strlen( $text ) <= $max_length && sa_seo_ends_properly( $text ) ) {
			return $text;
		}

		$truncated = mb_substr( $text, 0, $max_length );
		$last_stop = false;
		foreach ( array( '.', '!', '?' ) as $punct ) {
			$pos = mb_strrpos( $truncated, $punct );
			if ( $pos !== false && ( $last_stop === false || $pos > $last_stop ) ) {
				$last_stop = $pos;
			}
		}

		// Phrase complète trouvée dans la limite (au moins 40 caractères, pour
		// éviter de couper juste après un "M." ou un chiffre décimal au début).
		if ( $last_stop !== false && $last_stop >= 40 ) {
			return mb_substr( $truncated, 0, $last_stop + 1 );
		}

		// Aucune phrase complète ne tient dans la limite : on recule au dernier
		// mot entier plutôt que de couper en plein mot, et on ferme proprement.
		$last_space = mb_strrpos( $truncated, ' ' );
		$safe       = $last_space !== false ? mb_substr( $truncated, 0, $last_space ) : $truncated;
		return rtrim( $safe, " ,;:" ) . '…';
	}
}

if ( ! function_exists( 'sa_seo_apply_to_post' ) ) {
	function sa_seo_apply_to_post( $post_id, $title_source, $description_source ) {
		update_post_meta( $post_id, 'rank_math_title', sa_seo_build_title( $title_source ) );
		update_post_meta( $post_id, 'rank_math_description', sa_seo_build_description( $description_source ) );
	}
}

/**
 * Resynchronise le titre/la description SEO a chaque publication ou mise a
 * jour depuis /wp-admin (et pas seulement a la creation via l'API du bot) :
 * si le redacteur change le titre de l'article, le titre SEO suit.
 */
if ( ! function_exists( 'sa_seo_sync_on_save' ) ) {
	function sa_seo_sync_on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) {
			return;
		}

		$description_source = $post->post_excerpt;
		if ( trim( wp_strip_all_tags( $description_source ) ) === '' ) {
			$description_source = $post->post_content;
		}
		sa_seo_apply_to_post( $post_id, $post->post_title, $description_source );
	}
}
add_action( 'save_post_post', 'sa_seo_sync_on_save', 20, 2 );

/**
 * Correctif unique sur les articles déjà publiés avant la mise en place de
 * sa_seo_apply_to_post() : complète le titre SEO existant (ou celui du post)
 * avec le suffixe du site, et regénère la description si elle est tronquée
 * ou absente. Ne touche jamais le titre/contenu de l'article lui-même.
 */
function sa_seo_backfill_existing_posts() {
	if ( get_option( 'sa_seo_backfill_v2_done' ) ) {
		return;
	}
	update_option( 'sa_seo_backfill_v2_done', 1, true );

	$post_ids = get_posts( array(
		'post_type'      => 'post',
		'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'numberposts'    => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	) );

	foreach ( $post_ids as $post_id ) {
		$title_meta = get_post_meta( $post_id, 'rank_math_title', true );
		$base_title = $title_meta !== '' ? $title_meta : get_the_title( $post_id );
		$fixed_title = sa_seo_build_title( $base_title );
		if ( $fixed_title !== $title_meta ) {
			update_post_meta( $post_id, 'rank_math_title', $fixed_title );
		}

		$desc = get_post_meta( $post_id, 'rank_math_description', true );
		if ( $desc === '' || mb_strlen( $desc ) > 155 || ! sa_seo_ends_properly( $desc ) || stripos( $desc, 'http' ) !== false ) {
			$source = get_post_field( 'post_excerpt', $post_id );
			if ( trim( wp_strip_all_tags( $source ) ) === '' ) {
				$source = get_post_field( 'post_content', $post_id );
			}
			update_post_meta( $post_id, 'rank_math_description', sa_seo_build_description( $source ) );
		}
	}

	error_log( sprintf( '[sa-seo-defaults] backfill termine sur %d articles', count( $post_ids ) ) );
}
add_action( 'init', 'sa_seo_backfill_existing_posts' );
