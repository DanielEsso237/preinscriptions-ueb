<?php
/**
 * Endpoints AJAX du dashboard admin (page-administration.php).
 * Séparés de inc/ajax-functions.php (endpoints du formulaire public) car
 * ils exigent une capacité utilisateur ('voir_preinscriptions') en plus
 * du nonce, et utilisent un nonce dédié 'ueb_admin_dashboard'.
 *
 * @package Preinscriptions_UEB
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Vérifie l'accès (connecté + capacité) puis le nonce. Stoppe l'exécution
 * avec une réponse JSON d'erreur sinon. À appeler en tout premier dans
 * chaque handler AJAX de ce fichier.
 */
function ueb_admin_ajax_check_access() {
    $action = sanitize_key( $_REQUEST['action'] ?? '' );
    if ( in_array( $action, array( 'ueb_admin_get_filieres', 'ueb_admin_get_specialites', 'ueb_admin_get_departements', 'ueb_admin_get_communes' ), true ) ) {
        if ( ! is_user_logged_in() || ( ! ueb_access_has( 'ueb_view_stats' ) && ! ueb_access_has( 'ueb_view_students' ) && ! ueb_access_has( 'ueb_export_students' ) ) ) wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
        check_ajax_referer( 'ueb_admin_dashboard', 'nonce' );
        $id = absint( $_REQUEST['faculte_id'] ?? 0 );
        if ( $id && ! ueb_access_contains( 'ueb_view_stats', $id ) && ! ueb_access_contains( 'ueb_view_students', $id ) && ! ueb_access_contains( 'ueb_export_students', $id ) ) wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
        nocache_headers();
        return;
    }
    ueb_access_require( ueb_access_endpoint_caps(), 'ueb_admin_dashboard' );
    $id = absint( $_REQUEST['faculte'] ?? $_REQUEST['faculte_id'] ?? 0 );
    if ( $id && ! ueb_access_contains( ueb_access_endpoint_caps(), $id ) ) wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
}

/**
 * Normalise le tableau de filtres reçu en POST (tous optionnels, une
 * valeur vide = "pas de filtre sur ce champ"). Mêmes clés que celles
 * utilisées par ueb_admin_build_where() dans inc/admin-functions.php.
 */
function ueb_admin_ajax_extract_filters() {
    $keys = array(
        'faculte', 'diplome_admission', 'specialite_diplome', 'niveau_lmd', 'mention',
        'statut_etudiant', 'nationalite', 'premiere_langue', 'situation_matrimoniale',
        'statut_socio_professionnel', 'region_origine', 'departement_origine', 'commune_origine',
        'sport_prefere', 'art_pratique', 'filiere', 'type_formation', 'sexe', 'handicap', 'statut',
        'duplicates', 'duplicate_status', 'date_from', 'date_to',
    );

    // $_REQUEST et non $_POST : l'export CSV historique s'appelle en GET
    // (navigation directe), les exports PDF/Excel/Word et le reste du
    // dashboard en POST. Les valeurs sont sanitizées dans les deux cas.
    $filters = array();
    foreach ( $keys as $key ) {
        $filters[ $key ] = isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
    }

    // Sans le privilège de filtrer, seuls l'établissement, le statut et les
    // doublons restent pris en compte : le reste est ignoré, même envoyé à la main.
    if ( ! ueb_access_peut_filtrer() ) {
        foreach ( array_diff( $keys, array( 'faculte', 'statut', 'duplicates', 'duplicate_status' ) ) as $key ) {
            $filters[ $key ] = '';
        }
    }

    // Une FK de filtre forgée ne doit pas révéler un libellé hors portée
    // dans l'en-tête d'un export, même lorsque le résultat est vide.
    global $wpdb;
    foreach ( array( 'filiere' => 'ueb_filieres', 'specialite_diplome' => 'ueb_specialites_diplome', 'diplome_admission' => 'ueb_diplomes_admission' ) as $key => $table ) {
        if ( empty( $filters[ $key ] ) ) continue;
        $scope = ueb_access_sql( 'faculte_id', ueb_access_endpoint_caps() );
        if ( 'diplome_admission' === $key ) $scope = '(' . $scope . ' OR faculte_id IS NULL)';
        if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d AND {$scope}", absint( $filters[ $key ] ) ) ) ) wp_send_json_error( array( 'message' => 'Filtre non autorisé.' ), 403 );
    }

    return $filters;
}

/* ------------------------------------------------------------------ */
/* Onglet "Liste des préinscrits"                                     */
/* ------------------------------------------------------------------ */

function ueb_admin_ajax_get_dossiers() {
    ueb_admin_ajax_check_access();

    $filters   = ueb_admin_ajax_extract_filters();
    $recherche = isset( $_POST['recherche'] ) ? sanitize_text_field( wp_unslash( $_POST['recherche'] ) ) : '';
    $page      = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
    $orderby   = isset( $_POST['orderby'] ) ? sanitize_key( wp_unslash( $_POST['orderby'] ) ) : 'date_creation';
    $order     = isset( $_POST['order'] ) ? sanitize_key( wp_unslash( $_POST['order'] ) ) : 'desc';

    $result = ueb_admin_get_dossiers_filtres( $filters, $recherche, $page, 25, $orderby, $order );

    if ( is_wp_error( $result ) ) wp_send_json_error( array( 'message' => $result->get_error_message() ), 403 );
    // Une seule lecture du contexte doublons pour toute la page, avant la
    // boucle : ueb_duplicates_row_meta() se contente ensuite du cache.
    ueb_duplicates_preload( wp_list_pluck( $result['rows'], 'id' ) );

    $rows = array();
    foreach ( $result['rows'] as $row ) {
        $rows[] = array(
            'id' => (int) $row->id,
            'duplicate' => ueb_duplicates_row_meta( $row ),
            'numero_dossier' => $row->numero_dossier,
            'nom'            => $row->nom,
            'prenom'         => $row->prenom,
            'sexe'           => $row->sexe,
            'faculte'        => $row->faculte_nom,
            'filiere'        => $row->filiere1_libelle,
            'date_creation'  => $row->date_creation,
            'statut'         => $row->statut,
        );
    }

    wp_send_json_success( array(
        'duplicates' => $result['duplicates'] ?? null,
        'hidden_disabled' => ueb_duplicates_hidden_count( $filters, $recherche ),
        'rows'     => $rows,
        'total'    => $result['total'],
        'page'     => $result['page'],
        'nb_pages' => $result['nb_pages'],
        'orderby'  => $orderby,
        'order'    => $order,
    ) );
}
add_action( 'wp_ajax_ueb_admin_get_dossiers', 'ueb_admin_ajax_get_dossiers' );

/**
 * Export CSV des dossiers correspondant aux filtres et à la recherche
 * actifs. Déclenché par une navigation GET (et non fetch) pour laisser le
 * navigateur gérer le téléchargement.
 *
 * Pas de pagination ici : l'export porte sur l'intégralité du résultat
 * filtré, ce qui est tout l'intérêt du bouton.
 */
function ueb_admin_ajax_export_csv() {
    ueb_admin_ajax_check_access();

    $filters   = ueb_admin_ajax_extract_filters();
    $recherche = isset( $_REQUEST['recherche'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['recherche'] ) ) : '';
    $orderby   = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : 'date_creation';
    $order     = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( $_REQUEST['order'] ) ) : 'desc';

    // 1 page de très grande taille = tout le résultat filtré.
    $result = ueb_admin_get_dossiers_filtres( $filters, $recherche, 1, 100000, $orderby, $order );

    if ( is_wp_error( $result ) ) wp_send_json_error( array( 'message' => $result->get_error_message() ), 403 );
    $nom_fichier = 'preinscriptions-ueb-' . date_i18n( 'Y-m-d-Hi' ) . '.csv';

    nocache_headers();
    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="' . $nom_fichier . '"' );

    $sortie = fopen( 'php://output', 'w' );

    // BOM UTF-8 : sans lui, Excel sous Windows affiche « Ã© » au lieu de « é ».
    fwrite( $sortie, "\xEF\xBB\xBF" );

    // Séparateur point-virgule : convention des Excel configurés en français.
    fputcsv( $sortie, array( 'N° dossier', 'Nom', 'Prénom', 'Sexe', 'Faculté', 'Filière (1er choix)', 'Date de création' ), ';' );

    foreach ( $result['rows'] as $row ) {
        fputcsv( $sortie, array_map( 'ueb_export_csv_cell', array(
            $row->numero_dossier,
            $row->nom,
            $row->prenom,
            $row->sexe,
            $row->faculte_nom,
            $row->filiere1_libelle,
            $row->date_creation,
        ) ), ';' );
    }

    fclose( $sortie );
    exit;
}
add_action( 'wp_ajax_ueb_admin_export_csv', 'ueb_admin_ajax_export_csv' );

function ueb_admin_ajax_get_dossier_detail() {
    ueb_admin_ajax_check_access();

    $numero = isset( $_POST['numero_dossier'] ) ? sanitize_text_field( wp_unslash( $_POST['numero_dossier'] ) ) : '';
    if ( ! $numero ) {
        wp_send_json_error( array( 'message' => 'Numéro de dossier manquant.' ) );
    }

    $detail = ueb_admin_get_dossier_detail( $numero );
    if ( ! $detail ) {
        wp_send_json_error( array( 'message' => 'Dossier introuvable.' ) );
    }

    $d = $detail['dossier'];
    $telephones = array();
    foreach ( $detail['telephones'] as $tel ) {
        $telephones[] = $tel->numero . ' (' . $tel->type . ')';
    }

    wp_send_json_success( array(
        'numero_dossier' => $d->numero_dossier,
        'nom'            => $d->nom,
        'prenom'         => $d->prenom,
        'statut'         => $d->statut,
        'faculte'        => $d->faculte_nom,
        'diplome'        => $d->diplome_libelle,
        'serie'          => $d->serie_libelle,
        'filiere1'       => $d->filiere1_libelle,
        'filiere2'       => $d->filiere2_libelle,
        // Montant porté sur le quitus du candidat ; absent des dossiers
        // déposés avant l'ajout du champ.
        'droits'         => null !== $d->montant_droits ? ueb_guide_montant( $d->montant_droits, false ) : '',
        'sexe'           => $d->sexe === 'M' ? 'Masculin' : ( $d->sexe === 'F' ? 'Féminin' : '' ),
        'nationalite'    => $d->nationalite_nom,
        'email'          => $d->email,
        'origine'        => trim( $d->region_nom . ' / ' . $d->departement_nom . ' / ' . $d->commune_nom, ' /' ),
        'telephones'     => $telephones,
        'nouveau_code'   => ueb_admin_peut_remplacer_code( $d ),
        'dernier_code'   => ueb_admin_dernier_code_texte( $d->numero_dossier ),
    ) );
}
add_action( 'wp_ajax_ueb_admin_get_dossier_detail', 'ueb_admin_ajax_get_dossier_detail' );

/**
 * Le compte peut-il donner un nouveau code de reprise pour ce dossier ?
 * Droit dédié, portée de l'établissement du dossier, dossier envoyé (les
 * brouillons jamais envoyés n'apparaissent pas dans la liste).
 */
function ueb_admin_peut_remplacer_code( $dossier ) {
    $caps = array( 'ueb_view_students', 'ueb_reset_code_reprise' );
    return 'soumis' === $dossier->statut && ueb_access_has( $caps ) && ueb_access_contains( $caps, $dossier->faculte_id );
}

/** « Dernier code généré le 3 décembre 2026 à 14 h 05 par Daniel », ou ''. */
function ueb_admin_dernier_code_texte( $numero_dossier ) {
    $entree = ueb_dernier_code_reprise_genere( $numero_dossier );
    return $entree ? 'Dernier code généré le ' . ueb_campagne_date( $entree['t'] ) . ' par ' . ueb_campagne_auteur( $entree['par'] ) . '.' : '';
}

/**
 * Nouveau code de reprise pour un candidat qui a perdu le sien. Le code est
 * renvoyé une seule fois, pour que le gestionnaire le lui transmette ;
 * l'ancien cesse de fonctionner.
 */
function ueb_admin_ajax_nouveau_code_reprise() {
    ueb_admin_ajax_check_access();

    $numero = isset( $_POST['numero_dossier'] ) ? sanitize_text_field( wp_unslash( $_POST['numero_dossier'] ) ) : '';
    $detail = $numero ? ueb_admin_get_dossier_detail( $numero ) : null;
    if ( ! $detail ) {
        wp_send_json_error( array( 'message' => 'Dossier introuvable.' ), 404 );
    }
    if ( ! ueb_admin_peut_remplacer_code( $detail['dossier'] ) ) {
        wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
    }

    $code = ueb_remplacer_code_reprise( $detail['dossier']->numero_dossier );
    if ( is_wp_error( $code ) ) {
        wp_send_json_error( array( 'message' => $code->get_error_message() ), 409 );
    }

    wp_send_json_success( array(
        'numero_dossier' => $detail['dossier']->numero_dossier,
        'code'           => $code,
        'dernier_code'   => ueb_admin_dernier_code_texte( $detail['dossier']->numero_dossier ),
    ) );
}
add_action( 'wp_ajax_ueb_admin_nouveau_code_reprise', 'ueb_admin_ajax_nouveau_code_reprise' );

/**
 * Fiche de préinscription d'un dossier envoyé (le PDF que le candidat a
 * reçu : fiche, fiche médicale, examen médical, quitus), régénérée depuis
 * la base. Même droit et même portée que le détail du dossier : un compte
 * limité à un établissement n'obtient que les fiches de ses candidats.
 * Les brouillons n'ont pas de fiche, comme côté candidat.
 */
function ueb_admin_ajax_fiche_pdf() {
    ueb_admin_ajax_check_access();

    $numero = isset( $_REQUEST['numero_dossier'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['numero_dossier'] ) ) : '';
    $detail = $numero ? ueb_admin_get_dossier_detail( $numero ) : null;
    if ( ! $detail ) {
        wp_send_json_error( array( 'message' => 'Dossier introuvable.' ), 404 );
    }
    if ( 'soumis' !== $detail['dossier']->statut ) {
        wp_send_json_error( array( 'message' => 'Ce dossier est un brouillon : sa fiche n’existe qu’une fois le dossier envoyé.' ), 409 );
    }

    $d   = ueb_pdf_donnees( ueb_pdf_champs_depuis_dossier( $detail['dossier'], $detail['telephones'] ) );
    $pdf = ueb_pdf_build_document( $d );

    nocache_headers();
    $pdf->Output( ueb_pdf_nom_fichier( $d ), 'D' );
    exit;
}
add_action( 'wp_ajax_ueb_admin_fiche_pdf', 'ueb_admin_ajax_fiche_pdf' );

/* ------------------------------------------------------------------ */
/* Onglet "Statistiques"                                               */
/* ------------------------------------------------------------------ */

function ueb_admin_ajax_get_stats() {
    ueb_admin_ajax_check_access();

    $filters = ueb_admin_ajax_extract_filters();

    wp_send_json_success( array(
        'kpis'        => ueb_admin_kpis( $filters ),
        'chiffres'    => ueb_admin_chiffres_cles( $filters ),
        'tauxFaculte' => ueb_admin_taux_par_faculte( $filters ),
        'parFaculte'  => ueb_admin_stats_par_faculte( $filters ),
        'parFiliere'  => ueb_admin_stats_par_filiere( $filters ),
        'parRegion'   => ueb_admin_stats_par_region( $filters ),
        'parSexe'     => ueb_admin_stats_par_sexe( $filters ),
        'evolution'   => ueb_access_has( 'ueb_view_trends' ) ? ueb_admin_stats_evolution( $filters ) : array(),
        'faculteSexe' => ueb_admin_stats_faculte_sexe( $filters ),
    ) );
}
add_action( 'wp_ajax_ueb_admin_get_stats', 'ueb_admin_ajax_get_stats' );

/* ------------------------------------------------------------------ */
/* Onglet "Effectifs" — un palier de l'organigramme par appel          */
/* ------------------------------------------------------------------ */

/**
 * Effectifs du palier demandé (université, établissement ou filière), lus
 * directement en base à chaque appel : aucun cache, aucune
 * valeur figée côté page. Une préinscription enregistrée pendant qu'un
 * gestionnaire consulte l'écran apparaît donc au rafraîchissement suivant.
 *
 * Volontairement insensible aux filtres du dashboard, contrairement à
 * ueb_admin_ajax_get_stats() : cet écran répond « combien sont-ils ? »,
 * et cette réponse ne doit pas dépendre d'un filtre resté actif dans un
 * autre onglet.
 */
function ueb_admin_ajax_get_effectifs() {
    ueb_admin_ajax_check_access();

    $niveaux = array( 'universite', 'etablissement', 'filiere' );
    $niveau  = isset( $_POST['niveau'] ) ? sanitize_key( wp_unslash( $_POST['niveau'] ) ) : 'universite';
    $id      = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

    if ( ! in_array( $niveau, $niveaux, true ) ) {
        $niveau = 'universite';
    }

    $vue = ueb_effectifs_vue( $niveau, $id );

    if ( null === $vue ) {
        wp_send_json_error( array( 'message' => "Cet élément n'existe plus." ), 404 );
    }

    wp_send_json_success( $vue );
}
add_action( 'wp_ajax_ueb_admin_get_effectifs', 'ueb_admin_ajax_get_effectifs' );

/* ------------------------------------------------------------------ */
/* Cascades des filtres (filière selon faculté, série selon faculté +   */
/* diplôme, département selon région, commune selon département)       */
/* ------------------------------------------------------------------ */

function ueb_admin_ajax_get_filieres() {
    ueb_admin_ajax_check_access();
    global $wpdb;

    $faculte_id = isset( $_POST['faculte_id'] ) ? absint( $_POST['faculte_id'] ) : 0;
    if ( ! $faculte_id ) {
        wp_send_json_error( array( 'message' => 'Faculté manquante.' ) );
    }

    // Toutes les filières de la faculté (classique + pro confondues) :
    // c'est un filtre, pas une saisie de dossier, donc pas besoin de
    // distinguer par type_formation ici.
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, libelle FROM ueb_filieres WHERE faculte_id = %d ORDER BY libelle ASC",
        $faculte_id
    ) );

    wp_send_json_success( $rows );
}
add_action( 'wp_ajax_ueb_admin_get_filieres', 'ueb_admin_ajax_get_filieres' );

function ueb_admin_ajax_get_specialites() {
    ueb_admin_ajax_check_access();
    global $wpdb;

    $faculte_id = isset( $_POST['faculte_id'] ) ? absint( $_POST['faculte_id'] ) : 0;
    $diplome_id = isset( $_POST['diplome_id'] ) ? absint( $_POST['diplome_id'] ) : 0;

    if ( ! $faculte_id || ! $diplome_id ) {
        wp_send_json_error( array( 'message' => 'Paramètres manquants.' ) );
    }

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, libelle FROM ueb_specialites_diplome WHERE faculte_id = %d AND diplome_id = %d ORDER BY libelle ASC",
        $faculte_id,
        $diplome_id
    ) );

    wp_send_json_success( $rows );
}
add_action( 'wp_ajax_ueb_admin_get_specialites', 'ueb_admin_ajax_get_specialites' );

function ueb_admin_ajax_get_departements() {
    ueb_admin_ajax_check_access();
    global $wpdb;

    $region_id = isset( $_POST['region_id'] ) ? absint( $_POST['region_id'] ) : 0;
    if ( ! $region_id ) {
        wp_send_json_error( array( 'message' => 'Région manquante.' ) );
    }

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, nom AS libelle FROM ueb_departements WHERE region_id = %d ORDER BY nom ASC",
        $region_id
    ) );

    wp_send_json_success( $rows );
}
add_action( 'wp_ajax_ueb_admin_get_departements', 'ueb_admin_ajax_get_departements' );

function ueb_admin_ajax_get_communes() {
    ueb_admin_ajax_check_access();
    global $wpdb;

    $departement_id = isset( $_POST['departement_id'] ) ? absint( $_POST['departement_id'] ) : 0;
    if ( ! $departement_id ) {
        wp_send_json_error( array( 'message' => 'Département manquant.' ) );
    }

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, nom AS libelle FROM ueb_communes WHERE departement_id = %d ORDER BY nom ASC",
        $departement_id
    ) );

    wp_send_json_success( $rows );
}
add_action( 'wp_ajax_ueb_admin_get_communes', 'ueb_admin_ajax_get_communes' );
