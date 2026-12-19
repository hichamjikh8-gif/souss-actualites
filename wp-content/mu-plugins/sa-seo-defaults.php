<?php
/**
 * Titre et meta description SEO (Rank Math) appliqués explicitement en PHP,
 * sans dépendre du gabarit global Rank Math (constaté peu fiable sur les
 * articles existants : suffixe absent, description tronquée en plein mot).
 * Couvre les 3 points de création d'article (event engine, brouillon manuel,
 * syndication) et corrige une fois les articles déjà publiés.
 */

/**
 * Espaces multiples et espaces insecables (copier-coller depuis un traitement de texte,
 * certains flux RSS, frappe) reduits a un seul espace normal. Ne touche a rien d'autre :
 * jamais de ponctuation retiree ou de mot modifie.
 */
if ( ! function_exists( 'sa_seo_clean_whitespace' ) ) {
	function sa_seo_clean_whitespace( $text ) {
		return trim( preg_replace( '/[ \t\x{00A0}]+/u', ' ', (string) $text ) );
	}
}

if ( ! function_exists( 'sa_seo_build_title' ) ) {
	function sa_seo_build_title( $raw_title ) {
		$raw_title = sa_seo_clean_whitespace( wp_strip_all_tags( $raw_title ) );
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
	/**
	 * $more_text : suite reelle de l'article (post_content), utilisee uniquement pour
	 * completer un $text (l'extrait, en general) trop court pour atteindre $min_length.
	 * Jamais de contenu invente : on ne fait que puiser plus loin dans le vrai texte.
	 */
	function sa_seo_build_description( $text, $max_length = 155, $min_length = 40, $more_text = '' ) {
		$normalize = function ( $raw ) {
			$raw = wp_strip_all_tags( (string) $raw );
			// wp_strip_all_tags() ne decode pas les entites : "&nbsp;" entre deux blocs
			// Gutenberg resterait sinon visible tel quel dans la description.
			$raw = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$raw = preg_replace( '#https?://\S+#i', '', $raw ); // liens video/sources collent en texte brut
			return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $raw ) );
		};

		$text      = $normalize( $text );
		$more_text = $normalize( $more_text );

		if ( '' !== $more_text && mb_strlen( $text ) < $min_length ) {
			$text = '' === $text ? $more_text : $text . ' ' . $more_text;
		}

		if ( $text === '' ) {
			return '';
		}
		if ( mb_strlen( $text ) <= $max_length && mb_strlen( $text ) >= $min_length && sa_seo_ends_properly( $text ) ) {
			return $text;
		}

		// Texte (extrait + suite de l'article) toujours plus court que la cible : rien de
		// plus a puiser sans inventer, on garde le texte reel tel quel.
		if ( mb_strlen( $text ) < $min_length ) {
			return sa_seo_ends_properly( $text ) ? $text : rtrim( $text, " ,;:–-" ) . '.';
		}

		$truncated = mb_substr( $text, 0, $max_length );
		$last_stop = false;
		foreach ( array( '.', '!', '?' ) as $punct ) {
			$pos = mb_strrpos( $truncated, $punct );
			if ( $pos !== false && ( $last_stop === false || $pos > $last_stop ) ) {
				$last_stop = $pos;
			}
		}

		// Phrase complète trouvée dans la limite (au moins $min_length caractères, pour
		// éviter de couper juste après un "M." ou un chiffre décimal au début).
		if ( $last_stop !== false && $last_stop + 1 >= $min_length ) {
			return mb_substr( $truncated, 0, $last_stop + 1 );
		}

		// Aucune phrase complète ne tient dans la limite : on recule au dernier
		// mot entier plutôt que de couper en plein mot, et on ferme proprement.
		$last_space = mb_strrpos( $truncated, ' ' );
		$safe       = $last_space !== false ? mb_substr( $truncated, 0, $last_space ) : $truncated;
		return rtrim( $safe, " ,;:–-" ) . '…';
	}
}

if ( ! function_exists( 'sa_seo_apply_to_post' ) ) {
	function sa_seo_apply_to_post( $post_id, $title_source, $description_source, $description_more = '' ) {
		update_post_meta( $post_id, 'rank_math_title', sa_seo_build_title( $title_source ) );
		// Cible 150-160 caracteres (consigne SEO du site, voir docs/newsroom/seo-guidelines.md) :
		// on complete avec la suite de l'article si l'extrait seul est trop court.
		update_post_meta( $post_id, 'rank_math_description', sa_seo_build_description( $description_source, 160, 150, $description_more ) );
	}
}

/**
 * Resynchronise le titre/la description SEO a chaque publication ou mise a
 * jour depuis /wp-admin (et pas seulement a la creation via l'API du bot) :
 * si le redacteur change le titre de l'article, le titre SEO suit. Normalise
 * aussi les espaces multiples/insecables du titre lui-meme a la source (frappe,
 * copier-coller, flux RSS...), quel que soit le chemin de creation de l'article
 * (event engine, syndication, redaction manuelle).
 */
if ( ! function_exists( 'sa_seo_sync_on_save' ) ) {
	function sa_seo_sync_on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) {
			return;
		}

		$clean_title = sa_seo_clean_whitespace( $post->post_title );
		if ( '' !== $clean_title && $clean_title !== $post->post_title ) {
			remove_action( 'save_post_post', 'sa_seo_sync_on_save', 20 );
			wp_update_post( array( 'ID' => $post_id, 'post_title' => $clean_title ) );
			add_action( 'save_post_post', 'sa_seo_sync_on_save', 20, 2 );
			$post->post_title = $clean_title;
		}

		$excerpt_text = trim( wp_strip_all_tags( $post->post_excerpt ) );
		if ( '' !== $excerpt_text ) {
			$description_source = $post->post_excerpt;
			$description_more   = $post->post_content; // complete si l'extrait seul est trop court
		} else {
			$description_source = $post->post_content;
			$description_more   = '';
		}
		sa_seo_apply_to_post( $post_id, $post->post_title, $description_source, $description_more );
	}
}
add_action( 'save_post_post', 'sa_seo_sync_on_save', 20, 2 );

/**
 * Correctif unique sur les articles déjà publiés avant la mise en place de
 * sa_seo_apply_to_post() : complète le titre SEO existant (ou celui du post)
 * avec le suffixe du site, et regénère la description si elle est tronquée,
 * absente, ou hors de la cible 150-160 caractères (v3 : la v2 ne corrigeait
 * que les descriptions trop longues, pas les trop courtes ; v4 : les entites
 * HTML type "&nbsp;" entre deux blocs Gutenberg n'etaient pas decodees et
 * pouvaient apparaitre telles quelles). Ne touche jamais le titre/contenu de
 * l'article lui-même.
 */
function sa_seo_backfill_existing_posts() {
	if ( get_option( 'sa_seo_backfill_v4_done' ) ) {
		return;
	}
	update_option( 'sa_seo_backfill_v4_done', 1, true );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore
	}

	$post_ids = get_posts( array(
		'post_type'      => 'post',
		'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'numberposts'    => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	) );

	$fixed = 0;
	foreach ( $post_ids as $post_id ) {
		$title_meta  = get_post_meta( $post_id, 'rank_math_title', true );
		$base_title  = $title_meta !== '' ? $title_meta : get_the_title( $post_id );
		$fixed_title = sa_seo_build_title( $base_title );
		if ( $fixed_title !== $title_meta ) {
			update_post_meta( $post_id, 'rank_math_title', $fixed_title );
		}

		$desc = (string) get_post_meta( $post_id, 'rank_math_description', true );
		$len  = mb_strlen( $desc );
		if ( '' === $desc || $len < 150 || $len > 160 || ! sa_seo_ends_properly( $desc ) || stripos( $desc, 'http' ) !== false || preg_match( '/&[a-zA-Z#0-9]+;/', $desc ) ) {
			$excerpt = get_post_field( 'post_excerpt', $post_id );
			$content = get_post_field( 'post_content', $post_id );
			if ( trim( wp_strip_all_tags( $excerpt ) ) !== '' ) {
				$source    = $excerpt;
				$more_text = $content;
			} else {
				$source    = $content;
				$more_text = '';
			}
			update_post_meta( $post_id, 'rank_math_description', sa_seo_build_description( $source, 160, 150, $more_text ) );
			$fixed++;
		}
	}

	error_log( sprintf( '[sa-seo-defaults] backfill v4 termine : %d description(s) ajustee(s) sur %d article(s).', $fixed, count( $post_ids ) ) );
}
add_action( 'init', 'sa_seo_backfill_existing_posts' );

/**
 * Correctif unique des titres deja publies avec un double espace ou un espace insecable
 * (frappe, copier-coller depuis un traitement de texte, anciens flux RSS...). Seuls les
 * espaces sont normalises : jamais de mot ni de ponctuation touches. wp_update_post()
 * declenche sa_seo_sync_on_save() au passage, qui resynchronise aussi le titre SEO et la
 * meta description a partir du titre nettoye.
 */
function sa_seo_backfill_title_whitespace() {
	if ( get_option( 'sa_seo_title_whitespace_backfill_v1_done' ) ) {
		return;
	}
	update_option( 'sa_seo_title_whitespace_backfill_v1_done', 1, true );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore
	}

	$post_ids = get_posts( array(
		'post_type'      => 'post',
		'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
		'numberposts'    => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	) );

	$fixed = 0;
	foreach ( $post_ids as $post_id ) {
		$title = get_post_field( 'post_title', $post_id, 'raw' );
		$clean = sa_seo_clean_whitespace( $title );
		if ( '' !== $clean && $clean !== $title ) {
			wp_update_post( array( 'ID' => $post_id, 'post_title' => $clean ) );
			$fixed++;
		}
	}

	error_log( sprintf( '[sa-seo-defaults] titres normalises (espaces) sur %d article(s) sur %d.', $fixed, count( $post_ids ) ) );
}
add_action( 'init', 'sa_seo_backfill_title_whitespace' );
