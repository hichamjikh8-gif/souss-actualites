<?php
/**
 * Plugin Name: Souss Actualites - Lecteur YouTube léger
 * Description: Dans les articles, les vidéos YouTube s'affichent d'abord sous
 *              forme d'image avec un bouton lecture ; le vrai lecteur YouTube
 *              n'est charge qu'au clic (le JS/les cookies YouTube n'arrivent
 *              qu'a ce moment-la). La page s'ouvre plus vite. Meme principe
 *              que sa-dailymotion-leger.php, pour les blocs Embed YouTube
 *              uniquement (Dailymotion deja gere par cet autre fichier).
 * Version:     1.0.0
 * Author:      Souss Actualites
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sa_ytl_video_id( $url ) {
	if ( preg_match( '~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', (string) $url, $m ) ) {
		return $m[1];
	}
	return '';
}

$GLOBALS['sa_ytl_ids'] = array();

function sa_ytl_player_html( $id, $vertical ) {
	$GLOBALS['sa_ytl_ids'][] = $id;
	// pas get_the_title() : d'autres modules y ajoutent du texte (meme choix que sa-dml-player-html).
	$title = esc_attr( wp_strip_all_tags( (string) get_post_field( 'post_title', get_the_ID() ) ) );
	$thumb = 'https://i.ytimg.com/vi/' . rawurlencode( $id ) . '/hqdefault.jpg';
	return '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube sa-ytl">'
		. '<div class="wp-block-embed__wrapper">'
		. '<button type="button" class="sa-ytl-btn' . ( $vertical ? ' sa-ytl-v' : '' ) . '" data-yt="' . esc_attr( $id ) . '" aria-label="Lire la vidéo : ' . $title . '">'
		. '<img src="' . esc_url( $thumb ) . '" alt="' . $title . '" loading="lazy" decoding="async">'
		. '<span class="sa-ytl-play" aria-hidden="true"></span>'
		. '</button>'
		. '</div></figure>';
}

// N'intervient que sur le bloc Embed YouTube : Dailymotion (sa-dailymotion-leger.php)
// et tout le reste du rendu de la page restent inchanges.
add_filter( 'render_block', function ( $html, $block ) {
	if ( is_admin() || is_feed() ) {
		return $html;
	}
	$name  = isset( $block['blockName'] ) ? $block['blockName'] : '';
	$attrs = isset( $block['attrs'] ) ? $block['attrs'] : array();
	if ( 'core/embed' !== $name || ! isset( $attrs['providerNameSlug'] ) || 'youtube' !== $attrs['providerNameSlug'] ) {
		return $html;
	}
	$url = isset( $attrs['url'] ) ? (string) $attrs['url'] : '';
	$id  = sa_ytl_video_id( $url );
	if ( ! $id ) {
		return $html;
	}
	$class    = isset( $attrs['className'] ) ? (string) $attrs['className'] : '';
	$vertical = ( false !== strpos( $url, '/shorts/' ) ) || ( false !== strpos( $class, 'aspect-9-16' ) );
	return sa_ytl_player_html( $id, $vertical );
}, 20, 2 );

add_action( 'wp_footer', function () {
	if ( empty( $GLOBALS['sa_ytl_ids'] ) ) {
		return;
	}
	?>
	<style>
	.sa-ytl .wp-block-embed__wrapper{position:relative}
	.sa-ytl-btn{position:relative;display:block;width:100%;aspect-ratio:16/9;padding:0;border:0;border-radius:6px;background:#000;cursor:pointer;overflow:hidden}
	.sa-ytl-btn.sa-ytl-v{aspect-ratio:9/16;width:min(340px,100%,calc(70vh * 9 / 16));margin:0 auto}
	.sa-ytl .sa-ytl-btn img{position:absolute!important;inset:0!important;width:100%!important;height:100%!important;max-width:none!important;max-height:none!important;object-fit:cover;display:block;margin:0!important}
	.sa-ytl{margin-bottom:1.25em}
	.sa-ytl-play{position:absolute;left:50%;top:50%;width:72px;height:72px;margin:-36px 0 0 -36px;border-radius:50%;background:rgba(0,0,0,.65)}
	.sa-ytl-play::after{content:"";position:absolute;left:29px;top:22px;border-style:solid;border-width:14px 0 14px 22px;border-color:transparent transparent transparent #fff}
	.sa-ytl-btn:hover .sa-ytl-play{background:#ff0000}
	.sa-ytl iframe{position:absolute!important;inset:0!important;width:100%!important;height:100%!important;max-height:none!important;border:0}
	</style>
	<script>
	document.addEventListener('click',function(e){
		var b=e.target.closest&&e.target.closest('button.sa-ytl-btn');if(!b)return;
		var f=document.createElement('iframe');
		f.src='https://www.youtube.com/embed/'+encodeURIComponent(b.getAttribute('data-yt'))+'?autoplay=1';
		f.referrerPolicy='strict-origin-when-cross-origin';
		f.allow='accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';f.allowFullscreen=true;f.title=b.getAttribute('aria-label')||'Vidéo';
		var box=document.createElement('div');box.className=b.className;box.style.cursor='default';box.appendChild(f);b.replaceWith(box);
	});
	</script>
	<?php
}, 30 );
