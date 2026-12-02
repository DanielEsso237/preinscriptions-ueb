<?php
/**
 * Ouverture et fermeture des préinscriptions.
 *
 * Deux façons d'agir, depuis l'onglet « Ouverture/fermeture » de l'Espace de
 * gestion (templates/access-portal.php, vue « ouverture ») :
 *
 * - manuelle : un interrupteur ouvre ou ferme le dépôt des dossiers
 *   sur-le-champ, sans date ;
 * - programmée : une date et une heure d'ouverture, une date et une heure de
 *   fermeture, ou les deux. Avant l'ouverture, le public voit le compte à
 *   rebours ; à la fermeture, le formulaire se ferme seul.
 *
 * Tant que personne n'a rien touché (option absente), l'état découle du
 * calendrier du thème, comme avant : PREINSCRIPTIONS_DATE_OUVERTURE et
 * PREINSCRIPTIONS_DATE_CLOTURE (inc/landing-page-functions.php). Dès la
 * première action, l'option `ueb_campagne` prend le relais et ces deux
 * constantes ne décident plus de l'ouverture. Pour une nouvelle campagne,
 * on programme donc ses dates depuis l'onglet, pas dans le code (ou l'on
 * supprime l'option pour revenir au calendrier).
 *
 * Les échéances n'attendent aucune tâche planifiée : l'état est recalculé à
 * chaque lecture, à la seconde près. Rien n'est écrit en base pendant une
 * visite publique ; une ouverture ou une fermeture automatique n'est
 * inscrite au journal qu'à la prochaine écriture d'un gestionnaire, à
 * l'heure où elle a eu lieu.
 *
 * Droit requis : `ueb_manage_campagne`, avec une portée sur tous les
 * établissements (ouvrir ou fermer le site touche tout le monde).
 *
 * @package Preinscriptions_UEB
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Nombre d'entrées conservées dans le journal. */
const UEB_CAMPAGNE_JOURNAL_MAX = 20;

/**
 * Réglage enregistré, ou null tant que le calendrier du thème s'applique.
 *
 * Champs : etat ('ouvert' | 'ferme'), ouverture et fermeture (horodatages
 * programmés, 0 si aucun), depuis et par (dernier changement d'état), cause
 * ('manuelle' | 'programmee'), revision, journal.
 *
 * @return array|null
 */
function ueb_campagne_reglage() {
    $brut = get_option( 'ueb_campagne', null );
    if ( ! is_array( $brut ) || ! in_array( $brut['etat'] ?? '', array( 'ouvert', 'ferme' ), true ) ) {
        return null;
    }
    return array(
        'etat'      => $brut['etat'],
        'ouverture' => max( 0, (int) ( $brut['ouverture'] ?? 0 ) ),
        'fermeture' => max( 0, (int) ( $brut['fermeture'] ?? 0 ) ),
        'depuis'    => max( 0, (int) ( $brut['depuis'] ?? 0 ) ),
        'par'       => max( 0, (int) ( $brut['par'] ?? 0 ) ),
        'cause'     => in_array( $brut['cause'] ?? '', array( 'manuelle', 'programmee' ), true ) ? $brut['cause'] : 'manuelle',
        'revision'  => max( 0, (int) ( $brut['revision'] ?? 0 ) ),
        'journal'   => array_values( array_filter( (array) ( $brut['journal'] ?? array() ), 'is_array' ) ),
    );
}

/**
 * État effectif du dépôt des dossiers, à l'instant donné.
 *
 * @param int|null $maintenant Horodatage Unix (tests) ; maintenant par défaut.
 * @return array {
 *     @type string  $etat       'ouvert', 'ferme' ou 'a_venir' (ouverture à venir : compte à rebours).
 *     @type string  $mode       'calendrier' (constantes du thème) ou 'manuel'.
 *     @type string  $cause      'calendrier', 'manuelle' ou 'programmee'.
 *     @type int     $depuis     Début de l'état courant (0 si inconnu).
 *     @type int     $par        Auteur du changement (0 : automatique).
 *     @type int     $ouverture  Ouverture à venir (état 'a_venir' seulement), sinon 0.
 *     @type int     $fermeture  Fermeture à venir, sinon 0.
 *     @type int     $revision   Compteur d'écritures, contre les modifications croisées.
 *     @type array[] $evenements Échéances passées pas encore journalisées, la plus récente d'abord.
 * }
 */
function ueb_campagne_etat( $maintenant = null ) {
    $maintenant = null === $maintenant ? time() : (int) $maintenant;
    $reglage    = ueb_campagne_reglage();

    if ( null === $reglage ) {
        // Les constantes sont des heures du site : « 23:59:59 » s'entend à
        // l'heure locale, comme les dates saisies dans l'onglet. Elles étaient
        // lues en UTC (fuseau de PHP sous WordPress), donc décalées du
        // fuseau réglé dans WordPress.
        $ouverture = ( new DateTimeImmutable( PREINSCRIPTIONS_DATE_OUVERTURE, wp_timezone() ) )->getTimestamp();
        $cloture   = ( new DateTimeImmutable( PREINSCRIPTIONS_DATE_CLOTURE, wp_timezone() ) )->getTimestamp();
        $etat      = $maintenant < $ouverture ? 'a_venir' : ( $maintenant >= $cloture ? 'ferme' : 'ouvert' );
        return array(
            'etat'       => $etat,
            'mode'       => 'calendrier',
            'cause'      => 'calendrier',
            'depuis'     => 'ferme' === $etat ? $cloture : ( 'ouvert' === $etat ? $ouverture : 0 ),
            'par'        => 0,
            'ouverture'  => 'a_venir' === $etat ? $ouverture : 0,
            'fermeture'  => 'ferme' === $etat ? 0 : $cloture,
            'revision'   => 0,
            'evenements' => array(),
        );
    }

    $etat = array(
        'etat'       => $reglage['etat'],
        'mode'       => 'manuel',
        'cause'      => $reglage['cause'],
        'depuis'     => $reglage['depuis'],
        'par'        => $reglage['par'],
        'ouverture'  => 'ferme' === $reglage['etat'] ? $reglage['ouverture'] : 0,
        'fermeture'  => $reglage['fermeture'],
        'revision'   => $reglage['revision'],
        'evenements' => array(),
    );

    // Ouverture programmée : compte à rebours avant, ouvert à l'heure dite.
    if ( 'ferme' === $etat['etat'] && $etat['ouverture'] ) {
        if ( $maintenant < $etat['ouverture'] ) {
            $etat['etat'] = 'a_venir';
        } else {
            $etat['etat']   = 'ouvert';
            $etat['cause']  = 'programmee';
            $etat['depuis'] = $etat['ouverture'];
            $etat['par']    = 0;
            array_unshift( $etat['evenements'], array( 't' => $etat['ouverture'], 'action' => 'ouverture_programmee', 'par' => 0 ) );
            $etat['ouverture'] = 0;
        }
    }

    // Fermeture programmée atteinte : fermé depuis l'heure prévue.
    if ( 'ouvert' === $etat['etat'] && $etat['fermeture'] && $maintenant >= $etat['fermeture'] ) {
        $etat['etat']   = 'ferme';
        $etat['cause']  = 'programmee';
        $etat['depuis'] = $etat['fermeture'];
        $etat['par']    = 0;
        array_unshift( $etat['evenements'], array( 't' => $etat['fermeture'], 'action' => 'fermeture_programmee', 'par' => 0 ) );
    }

    // Fermé sans ouverture prévue : une date de fermeture n'a plus d'objet.
    if ( 'ferme' === $etat['etat'] ) {
        $etat['fermeture'] = 0;
    }

    return $etat;
}

/**
 * Prochaine échéance (ouverture ou fermeture), 0 s'il n'y en a pas.
 *
 * @param array $etat Retour de ueb_campagne_etat().
 * @return int
 */
function ueb_campagne_prochaine_echeance( $etat ) {
    return $etat['ouverture'] ?: $etat['fermeture'];
}

/**
 * Le dépôt d'un dossier est-il possible pour ce visiteur ? Ouvert pour tous,
 * ou ouverture à venir pour l'équipe connectée (preinscriptions_acces_anticipe()),
 * qui teste le formulaire avant le public.
 *
 * @return bool
 */
function preinscriptions_depot_ouvert() {
    $etat = ueb_campagne_etat()['etat'];
    return 'ouvert' === $etat || ( 'a_venir' === $etat && preinscriptions_acces_anticipe() );
}

/**
 * Le compte connecté peut-il ouvrir et fermer les préinscriptions ?
 * Le droit seul ne suffit pas : il faut aussi une portée sur tous les
 * établissements, car la décision vaut pour l'université entière.
 *
 * @return bool
 */
function ueb_campagne_peut_gerer() {
    return ueb_access_has( 'ueb_manage_campagne' ) && null === ueb_access_scope( 'ueb_manage_campagne' );
}

/**
 * « 15 décembre 2026 à 23 h 59 », dans le fuseau du site.
 *
 * @param int  $horodatage Horodatage Unix.
 * @param bool $heure      Ajouter l'heure.
 * @return string
 */
function ueb_campagne_date( $horodatage, $heure = true ) {
    $mois = array( 1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre' );
    $d    = ( new DateTimeImmutable( '@' . (int) $horodatage ) )->setTimezone( wp_timezone() );
    $jour = (int) $d->format( 'j' );
    $txt  = ( 1 === $jour ? '1er' : $jour ) . ' ' . $mois[ (int) $d->format( 'n' ) ] . ' ' . $d->format( 'Y' );
    return $heure ? $txt . ' à ' . $d->format( 'G' ) . "\u{00A0}h\u{00A0}" . $d->format( 'i' ) : $txt;
}

/**
 * Délai lisible jusqu'à une échéance : « dans 13 jours », « dans 5 heures ».
 *
 * @param int      $horodatage Échéance.
 * @param int|null $maintenant Référence (tests).
 * @return string
 */
function ueb_campagne_delai( $horodatage, $maintenant = null ) {
    $reste = (int) $horodatage - ( null === $maintenant ? time() : (int) $maintenant );
    if ( $reste <= 0 ) {
        return 'maintenant';
    }
    if ( $reste < HOUR_IN_SECONDS ) {
        $n = max( 1, (int) ceil( $reste / MINUTE_IN_SECONDS ) );
        return 'dans ' . $n . ( 1 === $n ? ' minute' : ' minutes' );
    }
    if ( $reste < DAY_IN_SECONDS ) {
        $n = (int) floor( $reste / HOUR_IN_SECONDS );
        return 'dans ' . $n . ( 1 === $n ? ' heure' : ' heures' );
    }
    $n = (int) floor( $reste / DAY_IN_SECONDS );
    return 'dans ' . $n . ( 1 === $n ? ' jour' : ' jours' );
}

/**
 * Décalage du fuseau du site, pour l'aide sous les champs heure : « UTC+1 ».
 *
 * @return string
 */
function ueb_campagne_fuseau() {
    $secondes = wp_timezone()->getOffset( new DateTimeImmutable( 'now' ) );
    $heures   = intdiv( abs( $secondes ), HOUR_IN_SECONDS );
    $minutes  = intdiv( abs( $secondes ) % HOUR_IN_SECONDS, MINUTE_IN_SECONDS );
    return 'UTC' . ( $secondes < 0 ? '−' : '+' ) . $heures . ( $minutes ? ':' . str_pad( (string) $minutes, 2, '0', STR_PAD_LEFT ) : '' );
}

/**
 * Nom affiché de l'auteur d'un changement.
 *
 * @param int $user_id 0 pour un changement automatique.
 * @return string
 */
function ueb_campagne_auteur( $user_id ) {
    if ( ! $user_id ) {
        return 'Automatique';
    }
    $user = get_userdata( (int) $user_id );
    return $user ? $user->display_name : 'Compte supprimé';
}

/**
 * Journal à afficher, le plus récent d'abord. Les échéances passées mais pas
 * encore inscrites y apparaissent déjà, à leur heure.
 *
 * @param int|null $maintenant Référence (tests).
 * @return array[] { t, action, par, ouverture, fermeture, ouvre }
 */
function ueb_campagne_journal( $maintenant = null ) {
    $reglage = ueb_campagne_reglage();
    if ( null === $reglage ) {
        return array();
    }
    return array_merge( ueb_campagne_etat( $maintenant )['evenements'], $reglage['journal'] );
}

/**
 * Phrase du journal pour une entrée.
 *
 * @param array $entree Entrée du journal.
 * @return string
 */
function ueb_campagne_libelle_action( $entree ) {
    $ouverture = (int) ( $entree['ouverture'] ?? 0 );
    $fermeture = (int) ( $entree['fermeture'] ?? 0 );
    switch ( $entree['action'] ?? '' ) {
        case 'ouverture':
            return 'Ouverture manuelle';
        case 'fermeture':
            return 'Fermeture manuelle';
        case 'programmation':
            if ( $ouverture && $fermeture ) {
                return 'Ouverture programmée pour le ' . ueb_campagne_date( $ouverture ) . ', fermeture pour le ' . ueb_campagne_date( $fermeture );
            }
            if ( $ouverture ) {
                return 'Ouverture programmée pour le ' . ueb_campagne_date( $ouverture );
            }
            return ! empty( $entree['ouvre'] )
                ? 'Ouverture, fermeture programmée pour le ' . ueb_campagne_date( $fermeture )
                : 'Fermeture programmée pour le ' . ueb_campagne_date( $fermeture );
        case 'annulation':
            return 'Programmation retirée';
        case 'ouverture_programmee':
            return 'Ouverture automatique à la date prévue';
        case 'fermeture_programmee':
            return 'Fermeture automatique à la date prévue';
    }
    return '';
}

/**
 * Lit un couple date + heure saisi dans l'onglet (heure du site).
 *
 * @param string $date  AAAA-MM-JJ, vide si non programmé.
 * @param string $heure HH:MM.
 * @return int|null|WP_Error Horodatage, null si la date est vide, erreur si invalide.
 */
function ueb_campagne_lire_echeance( $date, $heure ) {
    $date  = sanitize_text_field( (string) $date );
    $heure = sanitize_text_field( (string) $heure );
    if ( '' === $date ) {
        return null;
    }
    $echeance = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . $heure, wp_timezone() );
    $erreurs  = DateTimeImmutable::getLastErrors();
    if ( ! $echeance || ( $erreurs && ( $erreurs['warning_count'] || $erreurs['error_count'] ) ) || $echeance->format( 'Y-m-d H:i' ) !== $date . ' ' . $heure ) {
        return new WP_Error( 'date', 'Indiquez une date et une heure valides.' );
    }
    return $echeance->getTimestamp();
}

/**
 * Applique une action d'un gestionnaire et l'enregistre.
 *
 * Opérations :
 * - basculer   : etat = 'ouvert' | 'ferme'. Ouvre ou ferme sur-le-champ, sans
 *                date ; toute programmation en cours est retirée ;
 * - programmer : ouverture_date / ouverture_heure et fermeture_date /
 *                fermeture_heure, heure du site. L'une, l'autre ou les deux.
 *                Sans date d'ouverture, un site fermé s'ouvre aussitôt ; un
 *                site ouvert ne programme que sa fermeture ;
 * - annuler    : retire la programmation, l'état du moment ne change pas.
 *
 * @param array    $input      Données reçues (déjà sans antislashs).
 * @param int      $user_id    Auteur.
 * @param int|null $maintenant Référence (tests).
 * @return array|WP_Error { message }
 */
function ueb_campagne_appliquer( $input, $user_id, $maintenant = null ) {
    $maintenant = null === $maintenant ? time() : (int) $maintenant;
    $user_id    = (int) $user_id;
    $operation  = sanitize_key( $input['operation'] ?? '' );
    $actuel     = ueb_campagne_etat( $maintenant );

    // Un autre gestionnaire a agi depuis l'affichage de la page : on ne
    // décide pas à sa place sur un état que l'on n'a pas vu.
    if ( (int) ( $input['revision'] ?? -1 ) !== (int) $actuel['revision'] ) {
        return new WP_Error( 'conflict', 'L’état des préinscriptions a changé depuis l’ouverture de cette page. Rechargez-la avant d’agir.' );
    }

    $reglage = ueb_campagne_reglage();
    $journal = array_merge( $actuel['evenements'], $reglage ? $reglage['journal'] : array() );

    // Point de départ : l'état effectif, tel que la page l'a montré. Une
    // ouverture à venir s'enregistre comme « fermé, avec date d'ouverture ».
    $nouveau = array(
        'etat'      => 'ouvert' === $actuel['etat'] ? 'ouvert' : 'ferme',
        'ouverture' => $actuel['ouverture'],
        'fermeture' => $actuel['fermeture'],
        'depuis'    => $actuel['depuis'] ?: $maintenant,
        'par'       => $actuel['par'],
        'cause'     => 'programmee' === $actuel['cause'] ? 'programmee' : 'manuelle',
    );

    if ( 'basculer' === $operation ) {
        $cible = sanitize_key( $input['etat'] ?? '' );
        if ( ! in_array( $cible, array( 'ouvert', 'ferme' ), true ) ) {
            return new WP_Error( 'invalid', 'Action inconnue.' );
        }
        if ( ( 'ouvert' === $cible ) === ( 'ouvert' === $actuel['etat'] ) ) {
            return new WP_Error( 'same', 'ouvert' === $cible ? 'Les préinscriptions sont déjà ouvertes.' : 'Les préinscriptions sont déjà fermées.' );
        }
        $nouveau = array( 'etat' => $cible, 'ouverture' => 0, 'fermeture' => 0, 'depuis' => $maintenant, 'par' => $user_id, 'cause' => 'manuelle' );
        $entree  = array( 't' => $maintenant, 'action' => 'ouvert' === $cible ? 'ouverture' : 'fermeture', 'par' => $user_id );
        $message = 'ouvert' === $cible ? 'Les préinscriptions sont ouvertes.' : 'Les préinscriptions sont fermées.';
    } elseif ( 'programmer' === $operation ) {
        $ouverture = ueb_campagne_lire_echeance( $input['ouverture_date'] ?? '', $input['ouverture_heure'] ?? '' );
        $fermeture = ueb_campagne_lire_echeance( $input['fermeture_date'] ?? '', $input['fermeture_heure'] ?? '' );
        foreach ( array( 'd’ouverture' => $ouverture, 'de fermeture' => $fermeture ) as $quoi => $echeance ) {
            if ( is_wp_error( $echeance ) ) {
                return new WP_Error( 'date', 'Indiquez une date et une heure ' . $quoi . ' valides.' );
            }
            if ( null !== $echeance && $echeance <= $maintenant + MINUTE_IN_SECONDS ) {
                return new WP_Error( 'past', 'La date ' . $quoi . ' doit être à venir.' );
            }
            if ( null !== $echeance && $echeance > $maintenant + YEAR_IN_SECONDS ) {
                return new WP_Error( 'far', 'La date ' . $quoi . ' ne peut pas dépasser un an.' );
            }
        }
        if ( null === $ouverture && null === $fermeture ) {
            return new WP_Error( 'empty', 'Indiquez au moins une date d’ouverture ou de fermeture.' );
        }
        if ( null !== $ouverture && 'ouvert' === $actuel['etat'] ) {
            return new WP_Error( 'open', 'Les préinscriptions sont déjà ouvertes : seule leur fermeture peut être programmée.' );
        }
        if ( null !== $ouverture && null !== $fermeture && $fermeture <= $ouverture ) {
            return new WP_Error( 'order', 'La fermeture doit venir après l’ouverture.' );
        }

        $ouvre = null === $ouverture && 'ouvert' !== $actuel['etat'];
        if ( null !== $ouverture ) {
            // Fermé jusqu'à l'ouverture prévue ; l'état présent ne change pas.
            $nouveau['etat']      = 'ferme';
            $nouveau['ouverture'] = $ouverture;
        } elseif ( $ouvre ) {
            $nouveau = array_merge( $nouveau, array( 'etat' => 'ouvert', 'ouverture' => 0, 'depuis' => $maintenant, 'par' => $user_id, 'cause' => 'manuelle' ) );
        }
        $nouveau['fermeture'] = (int) $fermeture;

        $entree  = array( 't' => $maintenant, 'action' => 'programmation', 'par' => $user_id, 'ouverture' => (int) $ouverture, 'fermeture' => (int) $fermeture, 'ouvre' => $ouvre );
        $phrases = array();
        if ( $ouvre ) {
            $phrases[] = 'Les préinscriptions sont ouvertes.';
        }
        if ( null !== $ouverture ) {
            $phrases[] = 'Ouverture automatique le ' . ueb_campagne_date( $ouverture ) . '.';
        }
        $phrases[] = null !== $fermeture
            ? 'Fermeture automatique le ' . ueb_campagne_date( $fermeture ) . '.'
            : 'Pas de fermeture automatique.';
        $message = implode( ' ', $phrases );
    } elseif ( 'annuler' === $operation ) {
        if ( ! $actuel['ouverture'] && ! $actuel['fermeture'] ) {
            return new WP_Error( 'none', 'Aucune ouverture ni fermeture n’est programmée.' );
        }
        $nouveau['ouverture'] = 0;
        $nouveau['fermeture'] = 0;
        $entree  = array( 't' => $maintenant, 'action' => 'annulation', 'par' => $user_id );
        $message = 'ouvert' === $actuel['etat']
            ? 'Programmation retirée. Les préinscriptions restent ouvertes jusqu’à une fermeture manuelle.'
            : 'Programmation retirée. Les préinscriptions restent fermées jusqu’à une ouverture manuelle.';
    } else {
        return new WP_Error( 'invalid', 'Action inconnue.' );
    }

    array_unshift( $journal, $entree );
    $nouveau['journal']  = array_slice( $journal, 0, UEB_CAMPAGNE_JOURNAL_MAX );
    $nouveau['revision'] = (int) $actuel['revision'] + 1;

    // Chargée à chaque page publique (bouton « Préinscription ») : autoload.
    update_option( 'ueb_campagne', $nouveau, true );

    return array( 'message' => $message );
}

/** Écriture depuis l'onglet « Ouverture/fermeture » du portail. */
add_action( 'wp_ajax_ueb_campagne_save', function() {
    ueb_access_require( 'ueb_manage_campagne' );
    if ( ! ueb_campagne_peut_gerer() ) {
        wp_send_json_error( array( 'message' => 'Accès refusé : cette action demande une portée sur tous les établissements.' ), 403 );
    }

    // Deux gestionnaires qui cliquent en même temps : un seul passe, l'autre
    // reçoit le conflit de révision.
    global $wpdb;
    $verrou = 'ueb_campagne_' . get_current_blog_id();
    if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $verrou ) ) ) {
        wp_send_json_error( array( 'message' => 'Une modification est en cours. Réessayez.' ), 409 );
    }
    try {
        $resultat = ueb_campagne_appliquer( wp_unslash( $_POST ), get_current_user_id() );
    } finally {
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $verrou ) );
    }

    if ( is_wp_error( $resultat ) ) {
        wp_send_json_error( array( 'message' => $resultat->get_error_message() ), 'conflict' === $resultat->get_error_code() ? 409 : 400 );
    }
    wp_send_json_success( $resultat );
} );

/**
 * Envoi final d'un dossier (action generate_pdf) alors que le dépôt n'est pas
 * ouvert : refusé avant tout enregistrement. Sans ce contrôle, un candidat qui
 * avait ouvert le formulaire avant la fermeture pouvait encore l'envoyer.
 * Priorité 4 : avant ueb_handle_db_save (5) et la génération du PDF (10).
 * La sauvegarde de la progression, elle, continue : rien n'est perdu.
 */
add_action( 'template_redirect', function() {
    if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || 'generate_pdf' !== ( $_POST['action'] ?? '' ) ) {
        return;
    }
    if ( preinscriptions_depot_ouvert() ) {
        return;
    }
    wp_die(
        '<p>Les préinscriptions ne sont pas ouvertes : ton dossier n’a pas été envoyé.</p><p>Les informations déjà saisies restent enregistrées sous ton numéro de dossier.</p><p><a href="' . esc_url( home_url( '/' ) ) . '">Retour à l’accueil</a></p>',
        'Préinscriptions fermées',
        array( 'response' => 403 )
    );
}, 4 );
