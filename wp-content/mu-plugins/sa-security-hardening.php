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
// (rest_authentication_errors, pas rest_endpoints : plus fiable, verifie au
// moment de la requete plutot que de modifier la table des routes.)
add_filter( 'rest_authentication_errors', function ( $result ) {
	if ( ! empty( $result ) ) {
		return $result; // deja une erreur, ou deja authentifie : ne pas ecraser.
	}
	if ( current_user_can( 'list_users' ) ) {
		return $result;
	}
	$path       = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
	$rest_route = isset( $_GET['rest_route'] ) ? (string) $_GET['rest_route'] : ''; // permaliens simples (?rest_route=/wp/v2/users)
	if ( preg_match( '#/wp-json/wp/v2/users(/\d+)?/?$#', $path ) || preg_match( '#^/wp/v2/users(/\d+)?/?$#', $rest_route ) ) {
		return new WP_Error( 'rest_forbidden', 'Non autorise.', array( 'status' => 401 ) );
	}
	return $result;
} );
