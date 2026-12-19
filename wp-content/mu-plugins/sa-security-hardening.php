<?php
/**
 * Plugin Name: Souss Actualites - Durcissement securite
 * Description: 1) Desactive XML-RPC (vecteur classique de brute-force/
 *              amplification, aucun usage legitime sur ce site : le bot et
 *              les automatisations passent par sa-events/v1, sa-flash/v1,
 *              souss-bot/v1, pas par xmlrpc.php). 2) Bloque l'enumeration
 *              anonyme des comptes via /wp-json/wp/v2/users (revele les
 *              identifiants de connexion des comptes contributeurs/agences,
 *              utile a un attaquant pour cibler un brute-force). Les pages
 *              auteur publiques (/author/...) ne dependent pas de cette route
 *              REST et restent inchangees.
 * Version:     1.0.0
 * Author:      Souss Actualites
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 1) XML-RPC.
add_filter( 'xmlrpc_enabled', '__return_false' );

// 2) Enumeration REST des utilisateurs : seul un compte deja capable de
// lister les utilisateurs (role editeur/administrateur) peut interroger
// /wp/v2/users ou /wp/v2/users/<id> ; une requete anonyme ou d'un
// contributeur/auteur recoit une erreur claire au lieu de la liste complete.
add_filter( 'rest_endpoints', function ( $endpoints ) {
	foreach ( array( '/wp/v2/users', '/wp/v2/users/(?P<id>[\d]+)' ) as $route ) {
		if ( empty( $endpoints[ $route ] ) ) {
			continue;
		}
		foreach ( $endpoints[ $route ] as $key => $handler ) {
			if ( isset( $handler['methods']['GET'] ) ) {
				$endpoints[ $route ][ $key ]['permission_callback'] = function () {
					return current_user_can( 'list_users' )
						? true
						: new WP_Error( 'rest_forbidden', 'Non autorise.', array( 'status' => 401 ) );
				};
			}
		}
	}
	return $endpoints;
} );
