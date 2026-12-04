<?php
/**
 * Plugin Name: SA YouTube Post Helper (mu-plugin)
 * Description: Bouton « Publier sur YouTube » dans /wp-admin : prepare le texte (titre, resume, lien), la photo a la une et ouvre l'onglet Posts de la chaine YouTube. YouTube n'offre aucune API pour publier un post : le rédacteur colle le texte et la photo lui-meme.
 * Version: 1.0.0
 * Author: Souss Actualites
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const SA_YTP_CHANNEL_POSTS = 'https://www.youtube.com/@soussactualites/posts';

function sa_ytp_page_url( $post_id ) {
    return admin_url( 'admin.php?page=sa-youtube-post&post=' . absint( $post_id ) );
}

function sa_ytp_text( $post ) {
    $title   = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
    $excerpt = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;
    $excerpt = html_entity_decode( wp_strip_all_tags( strip_shortcodes( $excerpt ) ), ENT_QUOTES, 'UTF-8' );
    $excerpt = preg_replace( '#https?://\S+#u', ' ', $excerpt );
    $excerpt = trim( preg_replace( '/\s+/u', ' ', $excerpt ) );
    if ( mb_strlen( $excerpt ) > 260 ) {
        $cut     = mb_substr( $excerpt, 0, 260 );
        $space   = mb_strrpos( $cut, ' ' );
        $excerpt = ( $space ? mb_substr( $cut, 0, $space ) : $cut ) . '…';
    }
    $is_arabic = (bool) preg_match( '/\p{Arabic}/u', $title );
    $more      = $is_arabic ? '👉 اقرأ المزيد : ' : '👉 Lire la suite : ';
    $link      = home_url( '/?p=' . $post->ID );
    return '📰 ' . $title . "\n\n" . $excerpt . "\n\n" . $more . $link;
}

add_filter( 'post_row_actions', function ( $actions, $post ) {
    if ( 'post' === $post->post_type && 'publish' === $post->post_status && current_user_can( 'edit_post', $post->ID ) ) {
        $actions['sa_youtube_post'] = '<a href="' . esc_url( sa_ytp_page_url( $post->ID ) ) . '">📺 Publier sur YouTube</a>';
    }
    return $actions;
}, 10, 2 );

add_action( 'add_meta_boxes_post', function ( $post ) {
    if ( 'publish' !== $post->post_status ) { return; }
    add_meta_box( 'sa-youtube-post', 'YouTube', function ( $post ) {
        echo '<p><a class="button button-primary" href="' . esc_url( sa_ytp_page_url( $post->ID ) ) . '" target="_blank" rel="noopener">📺 Publier sur YouTube</a></p>';
    }, 'post', 'side', 'high' );
} );

add_action( 'admin_menu', function () {
    add_submenu_page( 'options.php', 'Publier sur YouTube', 'Publier sur YouTube', 'edit_posts', 'sa-youtube-post', 'sa_ytp_render' );
} );

function sa_ytp_render() {
    $post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
    $post    = $post_id ? get_post( $post_id ) : null;
    if ( ! $post || 'post' !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
        echo '<div class="wrap"><p>Article introuvable.</p></div>';
        return;
    }
    $text  = sa_ytp_text( $post );
    $thumb = get_post_thumbnail_id( $post_id );
    $img   = $thumb ? wp_get_attachment_image_url( $thumb, 'full' ) : '';
    ?>
    <div class="wrap" style="max-width:760px">
        <h1>📺 Publier sur YouTube</h1>
        <p style="font-size:15px"><strong><?php echo esc_html( get_the_title( $post ) ); ?></strong></p>

        <h2>1. Copier le texte</h2>
        <textarea id="sa-ytp-text" dir="auto" rows="9" style="width:100%;font-size:14px" readonly><?php echo esc_textarea( $text ); ?></textarea>
        <p><button type="button" class="button button-primary" id="sa-ytp-copy">Copier le texte</button> <span id="sa-ytp-ok" style="color:#008a20;display:none">✔ Texte copié</span></p>

        <h2>2. Télécharger la photo</h2>
        <?php if ( $img ) : ?>
            <p><img src="<?php echo esc_url( $img ); ?>" alt="" style="max-width:100%;max-height:320px;border:1px solid #ccd0d4"></p>
            <p><a class="button" href="<?php echo esc_url( $img ); ?>" download>Télécharger la photo</a></p>
        <?php else : ?>
            <p>Cet article n'a pas de photo à la une.</p>
        <?php endif; ?>

        <h2>3. Publier sur YouTube</h2>
        <p><a class="button button-primary button-hero" href="<?php echo esc_url( SA_YTP_CHANNEL_POSTS ); ?>" target="_blank" rel="noopener">Ouvrir mes posts YouTube</a></p>
        <p>Dans YouTube : collez le texte (Ctrl+V), cliquez sur « Image » pour ajouter la photo téléchargée, puis « Publier ».</p>
    </div>
    <script>
    (function () {
        var btn = document.getElementById('sa-ytp-copy');
        var ta  = document.getElementById('sa-ytp-text');
        var ok  = document.getElementById('sa-ytp-ok');
        btn.addEventListener('click', function () {
            var done = function () { ok.style.display = 'inline'; };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(ta.value).then(done, function () { ta.select(); document.execCommand('copy'); done(); });
            } else {
                ta.select(); document.execCommand('copy'); done();
            }
        });
    })();
    </script>
    <?php
}
