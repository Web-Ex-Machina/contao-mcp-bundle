<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

$GLOBALS['TL_LANG']['MCP'] = [
    'menu' => 'MCP (IA)',
    'proposals' => 'Propositions de l’IA',
    'proposals_title' => 'Relire les modifications proposées par les IA',
    'tokens' => 'Mes jetons MCP',
    'tokens_title' => 'Jetons permettant à une IA de se connecter avec vos droits',
    'filter' => 'Filtrer',
    'all' => 'Tous',
    'site' => 'ID du site',
    'status' => 'Statut',
    'type' => 'Type',
    'target' => 'Élément',
    'field' => 'Champ',
    'language' => 'Langue',
    'old' => 'Valeur lors de la proposition',
    'live' => 'Valeur actuelle en base',
    'new' => 'Valeur proposée',
    'reason' => 'Raison',
    'by' => 'Proposé par',
    'date' => 'Date',
    'actions' => 'Actions',
    'approve' => 'Valider',
    'reject' => 'Refuser',
    'force' => 'Appliquer quand même',
    'approve_selected' => 'Valider la sélection',
    'reject_selected' => 'Refuser la sélection',
    'edit' => 'Modifier',
    'empty' => 'Aucune proposition.',
    'applied' => 'Proposition %d appliquée.',
    'rejected' => 'Proposition %d refusée.',
    'conflict' => 'Proposition %d : la valeur a changé depuis la proposition. Vérifiez-la, puis utilisez « Appliquer quand même ».',
    'failed' => 'Proposition %d : %s',
    'status_pending' => 'En attente',
    'status_approved' => 'Validée',
    'status_rejected' => 'Refusée',
    'status_conflict' => 'Conflit',
    'status_withdrawn' => 'Retirée',
    'new_token' => 'Nouveau jeton',
    'name' => 'Nom',
    'name_placeholder' => 'ex. Claude Desktop sur mon portable',
    'scopes' => 'Accès',
    'scope_read' => 'Lire le site',
    'scope_propose' => 'Faire des propositions',
    'expires' => 'Expire le',
    'never' => 'Jamais',
    'create' => 'Créer le jeton',
    'token_once' => 'Votre nouveau jeton. Copiez-le maintenant : il ne sera plus affiché.',
    'token' => 'Jeton',
    'user' => 'Utilisateur',
    'last_used' => 'Dernière utilisation',
    'revoke' => 'Révoquer',
    'revoke_confirm' => 'Révoquer ce jeton ? L’IA qui l’utilise perdra l’accès.',
    'no_tokens' => 'Aucun jeton pour l’instant.',
    'token_not_found' => 'Jeton introuvable.',
    'token_revoked' => 'Jeton révoqué.',
    'connect_help' => 'IA locale : lancez « vendor/bin/contao-console contao:mcp:server » avec la variable d’environnement CONTAO_MCP_TOKEN. IA distante : une fois le HTTP activé par un administrateur dans les réglages, connectez-vous à /mcp avec l’en-tête « Authorization: Bearer <jeton> ».',
];
