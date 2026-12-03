<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Génération du PDF de préinscription — 4 pages :
 *
 *   Page 1 : fiche de préinscription + coupon récépissé de dépôt
 *            (détachable, ligne de découpe), QR code du numéro de dossier.
 *   Page 2 : fiche médicale (code de préinscription, informations
 *            personnelles, personne à contacter en cas d'urgence).
 *   Page 3 : fiche d'examen médical officielle, reproduite telle quelle
 *            depuis le modèle du prof (image assets/pdf/, à remplir à la
 *            main par le médecin).
 *   Page 4 : quitus de paiement des droits de préinscription, quatre
 *            coupons détachables (étudiant, DAF, scolarité, banque) au
 *            modèle du site d'inscription — cf. inc/quitus-pdf-functions.php.
 *
 * Le rendu est fait en primitives TCPDF natives (SetXY/Cell/MultiCell,
 * RoundedRect, write2DBarcode…) et non en writeHTML : le modèle exige un
 * positionnement au millimètre (coupon, QR, encadrés) que le moteur HTML
 * de TCPDF ne garantit pas.
 *
 * Les QR codes utilisent le support natif de TCPDF (write2DBarcode),
 * aucune librairie externe.
 *
 * Depuis le ticket "champs additionnels" (filière 3, niveau LMD en table
 * de référence, moyenne, mention, statut étudiant, première langue,
 * handicap oui/non, contacts père/mère/tuteur détaillés, informations
 * diverses), chaque section de la fiche affiche, sous le libellé français
 * de chaque champ, sa traduction anglaise en petit texte gris semi-
 * transparent — cf. ueb_pdf_section_fiche().
 *
 * PATCH v2 (style page 1 aligné sur la page 2, dimensions corrigées) :
 * - ueb_pdf_section_icone() ajoutée : associe une icône à chaque titre
 *   de section de la fiche (formation / civil / contact / divers).
 * - ueb_pdf_section_fiche() remplacée : passe d'un rendu "barre de titre
 *   pleine largeur + lignes alternées" à un rendu "pastille de titre +
 *   cadre arrondi à deux colonnes séparées par un filet vertical",
 *   cohérent avec le style des boîtes de la page 2 (ueb_pdf_boite_medicale).
 *   Les dimensions de ligne sont resserrées (h_row 13.0 → 5.5 mm,
 *   pad_top 8.0 → 5.0 mm, pad_bot 4.0 → 2.5 mm) car la v1 prenait environ
 *   deux fois trop de place verticale.
 * - ueb_pdf_page_fiche() remplacée en conséquence (repères Y recalculés
 *   pour la nouvelle hauteur des sections, garde-fou de position pour la
 *   ligne de découpe, bloc "Avis" ajouté sur le coupon récépissé).
 *
 * PATCH v3 — 5 corrections :
 * 1. Coupon : suppression du mot "Avis" (gain d'espace)
 * 2. Ciseaux ✂ alignés sur le Y exact de la ligne de découpe
 * 3. En-tête page 2 (médicale) = même structure que page 1, titre "FICHE CMS"
 * 4. Section "FORMATION CHOISIE" : ordre Faculté, Type, Niveau LMD, 1er, 2e, 3e, Diplôme, Série, Moyenne, Mention, Année, Statut
 * 5. Coupon : numéro de compte récupère le nom réel de la faculté choisie
 *
 * PATCH v4 — 2 corrections :
 * 1. Page 1 : suppression du ciseau décoratif entre le titre et le N° Dossier
 * 2. Page 2 (CMS) : "CODE DE PRÉINSCRIPTION" remplacé par "N° Dossier"
 *    avec le même style que la page 1 (texte noir + numéro en orange)
 *
 * PATCH v4+ : crédit groupe @Nexus en bas de page
 * Texte : "@Nexus: Nous developpons vos solutions"
 */

/**
 * Récupère un libellé (ou toute autre colonne) dans une table de référence
 * ueb_* à partir d'un ID. $table et $column sont toujours des littéraux
 * fournis par notre propre code (jamais issus de $_POST), donc pas de
 * risque d'injection malgré l'absence de placeholder sur les identifiants.
 */
function ueb_pdf_lookup( $table, $id, $column = 'libelle' ) {
    global $wpdb;

    if ( ! $id ) {
        return '';
    }

    $valeur = $wpdb->get_var( $wpdb->prepare(
        "SELECT `{$column}` FROM `{$table}` WHERE id = %d",
        $id
    ) );

    return $valeur ? $valeur : '';
}

/**
 * Calcule l'année académique en cours au format "AAAA-AAAA".
 *
 * La bascule se fait au 13 août : à partir de cette date on est sur l'année
 * N/N+1, avant on reste sur N-1/N. Elle tombe pendant la campagne de
 * préinscription, et non à la rentrée comme l'ancienne règle du 1er octobre :
 * une fiche ou une liste éditée en août doit porter l'année qui va s'ouvrir,
 * pas celle qui s'achève.
 *
 * La date est filtrable — si le calendrier de campagne change, une ligne
 * dans functions.php suffit, sans toucher à cette fonction :
 *
 *     add_filter( 'ueb_bascule_annee_academique', function () {
 *         return array( 'mois' => 7, 'jour' => 1 );   // 1er juillet
 *     } );
 *
 * Règle unique de toute l'application : elle sert au PDF de préinscription
 * du candidat comme aux exports de la liste (inc/export-functions.php), pour
 * que deux documents édités le même jour ne puissent pas se contredire.
 *
 * Retourne du texte brut (le rendu natif TCPDF n'interprète pas le HTML).
 */
function ueb_get_annee_academique() {
    // Heure du site et non du serveur : le jour de bascule doit changer à
    // minuit à Ébolowa, pas à minuit UTC.
    $mois  = (int) current_time( 'n' );
    $jour  = (int) current_time( 'j' );
    $annee = (int) current_time( 'Y' );

    $bascule = apply_filters( 'ueb_bascule_annee_academique', array( 'mois' => 8, 'jour' => 13 ) );

    // Bornage : un filtre mal réglé ne doit pas produire une année
    // fantaisiste sur un document officiel.
    $b_mois = max( 1, min( 12, (int) ( $bascule['mois'] ?? 8 ) ) );
    $b_jour = max( 1, min( 31, (int) ( $bascule['jour'] ?? 13 ) ) );

    $atteinte = ( $mois > $b_mois ) || ( $mois === $b_mois && $jour >= $b_jour );

    if ( $atteinte ) {
        return $annee . '-' . ( $annee + 1 );
    }

    return ( $annee - 1 ) . '-' . $annee;
}

function ueb_translate_type_formation( $code ) {
    // Enum simple (classique/pro), pas une table de référence : reste codé en dur.
    $map = array(
        'classique' => 'Formation Classique (étude de dossier)',
        'pro'       => 'Formation Professionnelle — Licence Pro (LP)',
    );
    return $map[ $code ] ?? $code;
}


/* ============================================================
   GÉNÉRATION DU PDF (point d'entrée, hook template_redirect)
   ============================================================ */

/**
 * Formate une date ISO (AAAA-MM-JJ, telle que soumise par le champ date
 * du formulaire) en JJ/MM/AAAA. Toute autre valeur est renvoyée telle
 * quelle : on ne passe volontairement pas par strtotime() seul, qui lit
 * "04/09/1999" à l'américaine et en ferait un 9 avril.
 */
function ueb_pdf_date_fr( $iso ) {
    $iso = trim( (string) $iso );

    if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m ) ) {
        return $iso;
    }

    if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
        return $iso;
    }

    return $m[3] . '/' . $m[2] . '/' . $m[1];
}

function ueb_handle_pdf_generation() {
    if ( ! isset( $_POST['action'] ) || $_POST['action'] !== 'generate_pdf' ) {
        return;
    }

    if ( ! isset( $_POST['preinscription_nonce'] ) ||
         ! wp_verify_nonce( $_POST['preinscription_nonce'], 'preinscription_submit' ) ) {
        wp_die( 'Erreur de sécurité.' );
    }

    // WordPress ajoute des antislashs devant les apostrophes dans $_POST
    // (émulation historique des "magic quotes"). On les retire AVANT
    // toute sanitisation, sinon des noms comme "Eto'o" deviennent "Eto\'o".
    $d   = ueb_pdf_donnees( wp_unslash( $_POST ) );
    $pdf = ueb_pdf_build_document( $d );

    $pdf->Output( ueb_pdf_nom_fichier( $d ), 'D' );
    exit;
}
add_action( 'template_redirect', 'ueb_handle_pdf_generation' );

/**
 * Nom du fichier téléchargé : « fiche-preinscription-nom-prenom.pdf ».
 */
function ueb_pdf_nom_fichier( array $d ) {
    return 'fiche-preinscription-' . sanitize_title( $d['nom'] . '-' . $d['prenom'] ) . '.pdf';
}

/**
 * Données de la fiche (libellés résolus) à partir des champs du formulaire,
 * tels que les poste le candidat (IDs des tables de référence, telephone[]).
 * Partagée entre l'envoi du formulaire et le téléchargement depuis l'Espace
 * de gestion (ueb_pdf_champs_depuis_dossier()), pour que les deux fiches
 * soient identiques.
 *
 * @param array $posted Champs déjà débarrassés des antislashs.
 * @return array
 */
function ueb_pdf_donnees( array $posted ) {
    $numero_dossier  =sanitize_text_field( $posted['numero_dossier'] ?? '' );
    $nom             = sanitize_text_field( $posted['nom'] ?? '' );
    $prenom          = sanitize_text_field( $posted['prenom'] ?? '' );
    $sexe            = sanitize_text_field( $posted['sexe'] ?? '' );
    $date_naissance  = sanitize_text_field( $posted['date_naissance'] ?? '' );
    $lieu_naissance  = sanitize_text_field( $posted['lieu_naissance'] ?? '' );
    $type_formation  = sanitize_text_field( $posted['type_formation'] ?? 'classique' );
    $annee_obtention = absint( $posted['annee_obtention'] ?? 0 );
    $email           = sanitize_email( $posted['email'] ?? '' );
    $adresse         = sanitize_text_field( $posted['adresse'] ?? '' );

    // Moyenne : champ réel, on garde 2 décimales pour l'affichage. Ignorée
    // pour un diplôme sans mention (GCE A-Level), comme à l'enregistrement.
    if ( function_exists( 'ueb_diplome_sans_moyenne' ) && ueb_diplome_sans_moyenne( absint( $posted['diplome_admission'] ?? 0 ) ) ) {
        unset( $posted['moyenne_diplome'] );
    }
    $moyenne_diplome = isset( $posted['moyenne_diplome'] ) && $posted['moyenne_diplome'] !== ''
        ? number_format( (float) $posted['moyenne_diplome'], 2 )
        : '';

    // Handicap : radio oui/non, "non" par défaut si absent/invalide.
    $handicap = in_array( $posted['handicap'] ?? '', array( 'oui', 'non' ), true ) ? $posted['handicap'] : 'non';

    // Filiation — contacts père/mère/tuteur détaillés (remplace l'ancien
    // "tel_tuteur[]" multi-valeurs par des champs simples dédiés).
    $nom_pere         = sanitize_text_field( $posted['nom_pere'] ?? '' );
    $numero_pere      = sanitize_text_field( $posted['numero_pere'] ?? '' );
    $profession_pere  = sanitize_text_field( $posted['profession_pere'] ?? '' );
    $nom_mere         = sanitize_text_field( $posted['nom_mere'] ?? '' );
    $numero_mere      = sanitize_text_field( $posted['numero_mere'] ?? '' );
    $profession_mere  = sanitize_text_field( $posted['profession_mere'] ?? '' );
    $nom_tuteur       = sanitize_text_field( $posted['nom_tuteur'] ?? '' );
    $numero_tuteur    = sanitize_text_field( $posted['numero_tuteur'] ?? '' );
    $nom_urgence      = sanitize_text_field($posted['nom_urgence'] ?? '');
    $adresse_urgence  = sanitize_text_field( $posted['adresse_urgence'] ?? '' );
    $numero_urgence   = sanitize_text_field( $posted['numero_urgence'] ?? '' );


    // Informations diverses.
    $numero_certificat_medical = sanitize_text_field( $posted['numero_certificat_medical'] ?? '' );
    $lieu_obtention_certificat = sanitize_text_field( $posted['lieu_obtention_certificat'] ?? '' );

    // Champs stockés en ID de FK : on récupère les libellés via les tables ueb_*.
    $faculte_id         = absint( $posted['faculte'] ?? 0 );
    $diplome_id         = absint( $posted['diplome_admission'] ?? 0 );
    $serie_id           = absint( $posted['serie_diplome'] ?? 0 );
    $filiere_1_id       = absint( $posted['filiere_1'] ?? 0 );
    $filiere_2_id       = absint( $posted['filiere_2'] ?? 0 );
    $filiere_3_id       = absint( $posted['filiere_3'] ?? 0 );
    $niveau_lmd_id      = absint( $posted['niveau_lmd'] ?? 0 );

    // La mention se déduit de la moyenne (ueb_mentions_bareme()), comme à
    // l'enregistrement : la reprendre du POST ferait diverger la fiche PDF
    // de ce qui est réellement stocké si la requête a été manipulée.
    $mention_id         = function_exists( 'ueb_mention_id_pour_moyenne' )
        ? (int) ueb_mention_id_pour_moyenne( ueb_valider_moyenne_diplome( $posted['moyenne_diplome'] ?? null ) )
        : absint( $posted['mention'] ?? 0 );
    $statut_etudiant_id = absint( $posted['statut_etudiant'] ?? 0 );
    $nationalite_id     = absint( $posted['nationalite'] ?? 0 );
    $premiere_langue_id = absint( $posted['premiere_langue'] ?? 0 );
    $situation_id       = absint( $posted['situation_matrimoniale'] ?? 0 );
    $statut_socio_id    = absint( $posted['statut_socio_professionnel'] ?? 0 );
    $region_id          = absint( $posted['region_origine'] ?? 0 );
    $departement_id     = absint( $posted['departement_origine'] ?? 0 );
    $commune_id         = absint( $posted['commune_origine'] ?? 0 );
    $sport_id           = absint( $posted['sport_prefere'] ?? 0 );
    $art_id             = absint( $posted['art_pratique'] ?? 0 );

    global $wpdb;
    $faculte_row = $faculte_id ? $wpdb->get_row( $wpdb->prepare(
        "SELECT code, nom_fr, nom_en, logo FROM ueb_facultes WHERE id = %d", $faculte_id
    ) ) : null;

    // Téléphone(s) du candidat uniquement — les numéros du père, de la
    // mère et du tuteur sont désormais des champs simples (numero_pere,
    // numero_mere, numero_tuteur), lus juste au-dessus.
    $telephones = isset( $posted['telephone'] ) ? (array) $posted['telephone'] : array();
    $telephones = array_map( 'sanitize_text_field', $telephones );

    $d = array(
        'numero_dossier'         => $numero_dossier,
        'annee_academique'       => ueb_get_annee_academique(),
        'faculte'                => $faculte_row ? $faculte_row->nom_fr : '',
        'faculte_en'             => $faculte_row ? $faculte_row->nom_en : '',
        'faculte_code'           => $faculte_row ? $faculte_row->code : '',
        'diplome_admission'      => ueb_pdf_lookup( 'ueb_diplomes_admission', $diplome_id, 'libelle' ),
        'serie_diplome'          => ueb_pdf_lookup( 'ueb_specialites_diplome', $serie_id, 'libelle' ),
        'annee_obtention'        => $annee_obtention ? (string) $annee_obtention : '',
        'moyenne_diplome'        => $moyenne_diplome,
        'niveau_lmd'             => ueb_pdf_lookup( 'ueb_niveaux_lmd', $niveau_lmd_id, 'libelle' ),
        'montant_droits'         => ueb_montant_droits_saisi( $posted['montant_droits'] ?? '', $faculte_id, $niveau_lmd_id ),
        'compte_cca'             => ueb_compte_cca_etablissement( $faculte_id, $niveau_lmd_id ),
        'frais_medicaux'         => ueb_frais_medicaux_dossier( $faculte_id, $niveau_lmd_id ),
        'mention'                => ueb_pdf_lookup( 'ueb_mentions', $mention_id, 'libelle' ),
        'statut_etudiant'        => ueb_pdf_lookup( 'ueb_statuts_etudiants', $statut_etudiant_id, 'libelle' ),
        'type_formation'         => ueb_translate_type_formation( $type_formation ),
        'filiere_1'              => ueb_pdf_lookup( 'ueb_filieres', $filiere_1_id, 'libelle' ),
        // Faculté de rattachement de l'UFD (École doctorale), '' sinon.
        'ufd_faculte'            => $filiere_1_id ? (string) $wpdb->get_var( $wpdb->prepare(
            'SELECT r.nom_fr FROM ueb_filieres f JOIN ueb_facultes r ON r.id = f.faculte_rattachement_id WHERE f.id = %d',
            $filiere_1_id
        ) ) : '',
        'filiere_2'              => ueb_pdf_lookup( 'ueb_filieres', $filiere_2_id, 'libelle' ),
        'filiere_3'              => ueb_pdf_lookup( 'ueb_filieres', $filiere_3_id, 'libelle' ),
        'nom'                    => $nom,
        'prenom'                 => $prenom,
        'sexe'                   => $sexe,
        'date_naissance'         => $date_naissance,
        'lieu_naissance'         => $lieu_naissance,
        'nationalite'            => ueb_pdf_lookup( 'ueb_nationalites', $nationalite_id, 'nom' ),
        'premiere_langue'        => ueb_pdf_lookup( 'ueb_langues', $premiere_langue_id, 'libelle' ),
        'situation_matrimoniale' => ueb_pdf_lookup( 'ueb_situations_matrimoniales', $situation_id, 'libelle' ),
        'statut_socio'           => ueb_pdf_lookup( 'ueb_statuts_socio_professionnels', $statut_socio_id, 'libelle' ),
        'handicap'               => $handicap === 'oui' ? 'Oui' : 'Non',
        'region'                 => ueb_pdf_lookup( 'ueb_regions', $region_id, 'nom' ),
        'departement'            => ueb_pdf_lookup( 'ueb_departements', $departement_id, 'nom' ),
        'commune'                => ueb_pdf_lookup( 'ueb_communes', $commune_id, 'nom' ),
        'email'                  => $email,
        'adresse'                => $adresse,
        'telephone'              => implode( ' / ', array_filter( $telephones ) ),
        'nom_pere'               => $nom_pere,
        'numero_pere'            => $numero_pere,
        'profession_pere'        => $profession_pere,
        'nom_mere'               => $nom_mere,
        'numero_mere'            => $numero_mere,
        'profession_mere'        => $profession_mere,
        'nom_tuteur'             => $nom_tuteur,
        'numero_tuteur'          => $numero_tuteur,
        'nom_urgence'            => $nom_urgence,
        'adresse_urgence'        => $adresse_urgence,
        'numero_urgence'         => $numero_urgence,
        'sport_prefere'          => ueb_pdf_lookup( 'ueb_sports', $sport_id, 'libelle' ),
        'art_pratique'           => ueb_pdf_lookup( 'ueb_arts', $art_id, 'libelle' ),
        'numero_certificat_medical' => $numero_certificat_medical,
        'lieu_obtention_certificat' => $lieu_obtention_certificat,
    );

    return $d;
}

/**
 * Champs d'un dossier enregistré, remis sous la forme du formulaire pour
 * ueb_pdf_donnees() : la fiche téléchargée depuis l'Espace de gestion est
 * celle que le candidat a reçue à l'envoi.
 *
 * @param object $p          Ligne de ueb_preinscriptions.
 * @param array  $telephones Lignes de ueb_preinscriptions_telephones.
 * @return array
 */
function ueb_pdf_champs_depuis_dossier( $p, array $telephones ) {
    $candidat = array();
    foreach ( $telephones as $tel ) {
        if ( 'candidat' === $tel->type ) $candidat[] = $tel->numero;
    }
    return array(
        'numero_dossier'             => $p->numero_dossier,
        'nom'                        => $p->nom,
        'prenom'                     => $p->prenom,
        'sexe'                       => $p->sexe,
        'date_naissance'             => $p->date_naissance,
        'lieu_naissance'             => $p->lieu_naissance,
        'type_formation'             => $p->type_formation,
        'annee_obtention'            => $p->annee_obtention,
        'email'                      => $p->email,
        'adresse'                    => $p->adresse,
        'moyenne_diplome'            => null !== $p->moyenne_diplome ? $p->moyenne_diplome : '',
        'handicap'                   => $p->handicap,
        'nom_pere'                   => $p->nom_pere,
        'numero_pere'                => $p->numero_pere,
        'profession_pere'            => $p->profession_pere,
        'nom_mere'                   => $p->nom_mere,
        'numero_mere'                => $p->numero_mere,
        'profession_mere'            => $p->profession_mere,
        'nom_tuteur'                 => $p->nom_tuteur,
        'numero_tuteur'              => $p->numero_tuteur,
        'nom_urgence'                => $p->nom_urgence,
        'adresse_urgence'            => $p->adresse_urgence,
        'numero_urgence'             => $p->numero_urgence,
        'numero_certificat_medical'  => $p->numero_certificat_medical,
        'lieu_obtention_certificat'  => $p->lieu_obtention_certificat,
        'faculte'                    => $p->faculte_id,
        'diplome_admission'          => $p->diplome_admission_id,
        'serie_diplome'              => $p->specialite_diplome_id,
        'filiere_1'                  => $p->filiere_1_id,
        'filiere_2'                  => $p->filiere_2_id,
        'filiere_3'                  => $p->filiere_3_id,
        'niveau_lmd'                 => $p->niveau_lmd_id,
        'statut_etudiant'            => $p->statut_etudiant_id,
        'nationalite'                => $p->nationalite_id,
        'premiere_langue'            => $p->premiere_langue_id,
        'situation_matrimoniale'     => $p->situation_matrimoniale_id,
        'statut_socio_professionnel' => $p->statut_socio_professionnel_id,
        'region_origine'             => $p->region_origine_id,
        'departement_origine'        => $p->departement_origine_id,
        'commune_origine'            => $p->commune_origine_id,
        'sport_prefere'              => $p->sport_prefere_id,
        'art_pratique'               => $p->art_pratique_id,
        // Montant enregistré à l'envoi ; vide pour les dossiers antérieurs
        // au champ, auquel cas le tarif de l'établissement s'applique.
        'montant_droits'             => null !== $p->montant_droits ? (string) $p->montant_droits : '',
        'telephone'                  => $candidat,
    );
}


/**
 * Construit le document 4 pages à partir des données déjà résolues
 * (libellés, pas d'IDs). Séparé du handler pour être testable en CLI
 * sans WordPress ni base de données.
 */
function ueb_pdf_build_document( array $d ) {
    if ( ! class_exists( 'TCPDF' ) ) require_once dirname( __DIR__ ) . '/lib/tcpdf/tcpdf.php';
    $pdf = new TCPDF( 'P', 'mm', 'A4', true, 'UTF-8', false );
    $pdf->SetCreator( 'UEB Préinscriptions' );
    $pdf->SetAuthor( "Université d'Ebolowa" );
    $pdf->SetTitle( 'Fiche de Préinscription — ' . strtoupper( $d['nom'] ) . ' ' . $d['prenom'] );
    $pdf->setPrintHeader( false );
    $pdf->setPrintFooter( false );
    $pdf->SetMargins( 0, 0, 0 );
    $pdf->SetAutoPageBreak( false, 0 ); // mise en page absolue, page par page

    ueb_pdf_page_fiche( $pdf, $d );
    ueb_pdf_page_medicale( $pdf, $d );
    ueb_pdf_page_examen( $pdf );
    ueb_pdf_page_quitus( $pdf, $d ); // inc/quitus-pdf-functions.php
    if ( $d['frais_medicaux'] > 0 ) {
        ueb_pdf_page_quitus( $pdf, $d, 'medicaux' );
    }

    return $pdf;
}


/* ============================================================
   PALETTE & PETITS HELPERS DE RENDU
   ============================================================ */

function ueb_pdf_couleurs() {
    return array(
        'vert'       => array( 22, 82, 49 ),   // barres de section, bandeaux
        'vert_titre' => array( 22, 106, 58 ),  // grands titres
        'orange'     => array( 232, 126, 24 ), // numéro de dossier
        'or'         => array( 240, 190, 60 ), // code sur bandeau vert (page 2)
        'noir'       => array( 33, 37, 41 ),
        'gris'       => array( 107, 114, 128 ),
        'ligne'      => array( 225, 229, 226 ),
        'fond'       => array( 243, 247, 244 ), // lignes alternées
        'vert_pale'  => array( 238, 245, 239 ), // fond bloc notes page 2
    );
}

/**
 * Translittère les accents en ASCII pour le contenu des QR codes
 * (compatibilité maximale des lecteurs + moins d'octets, donc un QR
 * moins dense et plus facile à scanner).
 */
function ueb_pdf_sans_accents( $txt ) {
    $map = array(
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'œ' => 'oe',
        'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'Ç' => 'C', 'Œ' => 'OE',
        '—' => '-', '–' => '-', '’' => "'",
    );
    $s     = strtr( (string) $txt, $map );
    $ascii = iconv( 'UTF-8', 'ASCII//IGNORE', $s );
    return $ascii !== false ? $ascii : $s;
}

/**
 * Dessine un QR code stylisé « design » : points ronds vert UEB pour les
 * données, coins de repérage aux angles arrondis. Même contenu et même
 * fiabilité qu'un QR classique (les lecteurs se basent sur la position
 * des modules, pas sur leur forme, tant que chaque point couvre ~95 %
 * de sa case et que le contraste est fort — le vert foncé l'assure).
 */
function ueb_pdf_qr_stylise( $pdf, $texte, $x, $y, $taille ) {
    if ( ! class_exists( 'TCPDF2DBarcode' ) ) {
        require_once get_template_directory() . '/lib/tcpdf/tcpdf_barcodes_2d.php';
    }

    $encre = array( 0, 0, 0 ); // noir : contraste maximal au scan
    $blanc = array( 255, 255, 255 );

    $barcode = new TCPDF2DBarcode( $texte, 'QRCODE,L' );
    $matrice = $barcode->getBarcodeArray();
    if ( empty( $matrice['bcode'] ) ) {
        return;
    }

    $n = $matrice['num_cols'];
    $m = $taille / $n; // taille d'un module en mm

    // Conteneur : carré de contour en trait fin autour du QR.
    $marge = 1.2;
    $pdf->SetLineStyle( array( 'width' => 0.2, 'dash' => 0, 'color' => $encre ) );
    $pdf->Rect( $x - $marge, $y - $marge, $taille + 2 * $marge, $taille + 2 * $marge );

    // Les 3 motifs de repérage (7×7) sont redessinés à part, en arrondi.
    $dans_repere = static function ( $r, $c ) use ( $n ) {
        return ( $r < 7 && $c < 7 ) || ( $r < 7 && $c >= $n - 7 ) || ( $r >= $n - 7 && $c < 7 );
    };

    // Modules de données : points ronds (diamètre ~95 % du module).
    foreach ( $matrice['bcode'] as $r => $ligne ) {
        foreach ( $ligne as $c => $plein ) {
            if ( ! $plein || $dans_repere( $r, $c ) ) {
                continue;
            }
            $pdf->Circle( $x + ( $c + 0.5 ) * $m, $y + ( $r + 0.5 ) * $m, $m * 0.475, 0, 360, 'F', array(), $encre );
        }
    }

    // Motifs de repérage : anneau arrondi + cœur plein arrondi.
    foreach ( array( array( 0, 0 ), array( 0, $n - 7 ), array( $n - 7, 0 ) ) as $coin ) {
        list( $r0, $c0 ) = $coin;
        $fx = $x + $c0 * $m;
        $fy = $y + $r0 * $m;
        $pdf->RoundedRect( $fx, $fy, 7 * $m, 7 * $m, 2 * $m, '1111', 'F', array(), $encre );
        $pdf->RoundedRect( $fx + $m, $fy + $m, 5 * $m, 5 * $m, 1.3 * $m, '1111', 'F', array(), $blanc );
        $pdf->RoundedRect( $fx + 2 * $m, $fy + 2 * $m, 3 * $m, 3 * $m, $m, '1111', 'F', array(), $encre );
    }
}

/** Écrit un texte à une position absolue. $w > 0 => cellule alignée. */
function ueb_pdf_txt( $pdf, $x, $y, $txt, $size, $style = '', $color = null, $align = 'L', $w = 0 ) {
    $c = $color ?: ueb_pdf_couleurs()['noir'];
    $pdf->SetFont( 'dejavusans', $style, $size );
    $pdf->SetTextColor( $c[0], $c[1], $c[2] );
    $pdf->SetXY( $x, $y );
    if ( $w > 0 ) {
        $pdf->Cell( $w, 5, $txt, 0, 0, $align );
    } else {
        $pdf->Cell( $pdf->GetStringWidth( $txt ) + 1, 5, $txt, 0, 0, 'L' );
    }
}

/**
 * Comme ueb_pdf_txt(), mais sans jamais dépasser $w mm : la police réduit
 * jusqu'à $min points, puis le texte se resserre horizontalement. Sert aux
 * intitulés longs (Unités de Formation Doctorale) qui chevaucheraient la
 * colonne voisine.
 */
function ueb_pdf_txt_borne( $pdf, $x, $y, $txt, $size, $style, $color, $w, $min = 6.5 ) {
    $c = $color ?: ueb_pdf_couleurs()['noir'];
    $pdf->SetFont( 'dejavusans', $style, $size );
    while ( $size > $min && $pdf->GetStringWidth( $txt ) > $w ) {
        $size -= 0.25;
        $pdf->SetFont( 'dejavusans', $style, $size );
    }
    $pdf->SetTextColor( $c[0], $c[1], $c[2] );
    $pdf->SetXY( $x, $y );
    $pdf->Cell( $w, 5, $txt, 0, 0, 'L', false, '', 1 );
}

/**
 * Écrit un libellé français puis, juste en dessous, sa traduction
 * anglaise en petit texte gris semi-transparent (SetAlpha). Utilisé pour
 * tous les libellés de champ de la fiche — cf. maquette Excel du prof.
 */
function ueb_pdf_txt_trad( $pdf, $x, $y, $label_fr, $label_en, $size, $style, $color ) {
    ueb_pdf_txt( $pdf, $x, $y, $label_fr, $size, $style, $color );

    if ( $label_en !== '' ) {
        $pdf->setAlpha( 0.45 );
        ueb_pdf_txt( $pdf, $x, $y + 2.3, $label_en, max( 4.6, $size - 1.3 ), 'I', $color );
        $pdf->setAlpha( 1 );
    }
}

/** Ligne continue fine. */
function ueb_pdf_ligne( $pdf, $x1, $y1, $x2, $y2, $color, $width = 0.2, $dash = 0 ) {
    $pdf->SetLineStyle( array(
        'width' => $width,
        'dash'  => $dash,
        'color' => $color,
    ) );
    $pdf->Line( $x1, $y1, $x2, $y2 );
}

/**
 * En-tête administratif bilingue commun aux pages 1 et 2
 * (République / logo UEB centré / Republic). Retourne le y bas.
 */
function ueb_pdf_entete_bilingue( $pdf, $y ) {
    $c    = ueb_pdf_couleurs();
    $logo = get_template_directory() . '/assets/images/logo-ueb.png';

    // Colonne française (gauche)
    ueb_pdf_txt( $pdf, 8,  $y,        'RÉPUBLIQUE DU CAMEROUN', 9, 'B', $c['noir'], 'C', 66 );
    ueb_pdf_txt( $pdf, 8,  $y + 5,    'Paix – Travail – Patrie', 8, 'I', $c['noir'], 'C', 66 );
    ueb_pdf_txt( $pdf, 8,  $y + 10,   'MINISTÈRE DE L\'ENSEIGNEMENT SUPÉRIEUR', 7, '', $c['noir'], 'C', 66 );
    ueb_pdf_txt( $pdf, 8,  $y + 15,   'UNIVERSITÉ D\'ÉBOLOWA', 8.5, 'B', $c['vert_titre'], 'C', 66 );

    // Logo central
    if ( file_exists( $logo ) ) {
        $pdf->Image( $logo, 94, $y - 1, 22, 0, 'PNG' );
    }

    // Colonne anglaise (droite)
    ueb_pdf_txt( $pdf, 136, $y,      'REPUBLIC OF CAMEROON', 9, 'B', $c['noir'], 'C', 66 );
    ueb_pdf_txt( $pdf, 136, $y + 5,  'Peace – Work – Fatherland', 8, 'I', $c['noir'], 'C', 66 );
    ueb_pdf_txt( $pdf, 136, $y + 10, 'MINISTRY OF HIGHER EDUCATION', 7, '', $c['noir'], 'C', 66 );
    ueb_pdf_txt( $pdf, 136, $y + 15, 'THE UNIVERSITY OF EBOLOWA', 8.5, 'B', $c['vert_titre'], 'C', 66 );

    return $y + 22;
}


/* ============================================================
   PAGE 1 — FICHE DE PRÉINSCRIPTION + COUPON RÉCÉPISSÉ
   ============================================================ */

/**
 * Associe une icône (cf. ueb_pdf_icone()) au titre d'une section de la
 * fiche, par correspondance de sous-chaîne sur un mot-clé du titre.
 * Retombe sur 'info' si aucun mot-clé ne correspond.
 *
 * @param string $titre Titre de la section (ex. 'FORMATION CHOISIE').
 * @return string Nom d'icône reconnu par ueb_pdf_icone().
 */
function ueb_pdf_section_icone( $titre ) {
    $map = array(
        'FORMATION' => 'calendrier',
        'CIVIL'     => 'personne',
        'CONTACT'   => 'lieu',
        'DIVERSES'  => 'info',
    );

    foreach ( $map as $key => $icone ) {
        if ( strpos( $titre, $key ) !== false ) {
            return $icone;
        }
    }

    return 'info';
}

/**
 * Section de la fiche : pastille de titre verte (icône + texte blanc)
 * chevauchant un cadre arrondi à deux colonnes séparées par un filet
 * vertical pointillé — même famille visuelle que ueb_pdf_boite_medicale()
 * (page 2), pour une fiche cohérente de bout en bout.
 *
 * $lignes : tableau de array( labelG_fr, labelG_en, valG, labelD_fr, labelD_en, valD ).
 * Un libellé vide ('') n'affiche ni label ni traduction ni valeur —
 * utile pour les lignes où une seule colonne est renseignée.
 *
 * Dimensions (v2, resserrées par rapport à la v1) :
 *   - h_row   : 5.5 mm par ligne (label FR + EN + valeur sur la même
 *               hauteur, sans saut de ligne supplémentaire)
 *   - pad_top : 5.0 mm entre le bas de la pastille et la 1re ligne
 *   - pad_bot : 2.5 mm sous la dernière ligne
 *
 * Retourne le y bas du cadre.
 */
/**
 * Pose la police des valeurs de la fiche (6,5 pt), réduite au besoin pour
 * que le texte tienne sur les deux lignes d'une rangée : au-delà, il
 * chevaucherait la rangée suivante (intitulés longs des UFD).
 */
function ueb_pdf_police_deux_lignes( $pdf, $txt, $largeur ) {
    $taille = 6.5;
    $pdf->SetFont( 'dejavusans', '', $taille );
    while ( $taille > 5 && $pdf->getNumLines( $txt, $largeur ) > 2 ) {
        $taille -= 0.25;
        $pdf->SetFont( 'dejavusans', '', $taille );
    }
}

function ueb_pdf_section_fiche( $pdf, $titre, $lignes, $y ) {
    $c = ueb_pdf_couleurs();

    // ── Dimensions ──
    $h_row   = 5.5; // hauteur d'une ligne
    $pad_top = 5.0; // espace entre bas-pastille et 1re ligne
    $pad_bot = 2.5; // espace sous dernière ligne

    $nb      = count( $lignes );
    $cadre_y = $y + 4.5; // le cadre commence 4.5 mm sous le haut de la pastille
    $h_box   = $pad_top + $nb * $h_row + $pad_bot;

    // ── Cadre arrondi ──
    $pdf->RoundedRect( 8, $cadre_y, 194, $h_box, 1.8, '1111', 'D',
        array( 'width' => 0.28, 'dash' => 0, 'color' => $c['gris'] ) );

    // ── Pastille titre ──
    $pdf->SetFont( 'dejavusans', 'B', 9 );
    $larg = $pdf->GetStringWidth( $titre ) + 20;
    $pdf->RoundedRect( 8, $y, $larg, 9, 1.8, '1111', 'F', array(), $c['vert'] );
    ueb_pdf_icone( $pdf, ueb_pdf_section_icone( $titre ), 12, $y + 2, 5, array( 255, 255, 255 ) );
    ueb_pdf_txt( $pdf, 20, $y + 2.2, $titre, 9, 'B', array( 255, 255, 255 ) );

    // ── Séparateur vertical central ──
    $vx = 105; // milieu
    $pdf->SetLineStyle( array( 'width' => 0.12, 'dash' => '0.4,1.1', 'color' => $c['ligne'] ) );
    $pdf->Line( $vx, $cadre_y + 2, $vx, $cadre_y + $h_box - 1.5 );

    // ── Lignes de champs ──
    $ry = $cadre_y + $pad_top;
    foreach ( $lignes as $idx => $ligne ) {
        list( $lFR, $lEN, $vG, $rFR, $rEN, $vD ) = $ligne;

        // -- Colonne gauche --
        if ( $lFR !== '' ) {
            // Label FR
            $pdf->SetFont( 'dejavusans', 'B', 5.8 );
            $pdf->SetTextColor( $c['noir'][0], $c['noir'][1], $c['noir'][2] );
            $pdf->SetXY( 11, $ry + 0.3 );
            $pdf->Cell( 38, 3, $lFR, 0, 0, 'L' );

            // Label EN (italique, semi-transparent)
            if ( $lEN !== '' ) {
                $pdf->setAlpha( 0.4 );
                $pdf->SetFont( 'dejavusans', 'I', 4.5 );
                $pdf->SetXY( 11, $ry + 2.6 );
                $pdf->Cell( 38, 2.5, $lEN, 0, 0, 'L' );
                $pdf->setAlpha( 1 );
            }

            // Valeur
            if ( $vG !== '' ) {
                ueb_pdf_police_deux_lignes( $pdf, $vG, 53 );
                $pdf->SetTextColor( $c['noir'][0], $c['noir'][1], $c['noir'][2] );
                $pdf->SetXY( 50, $ry + 0.5 );
                $pdf->MultiCell( 53, 2.5, $vG, 0, 'L' );
            }
        }

        // -- Colonne droite --
        if ( $rFR !== '' ) {
            $pdf->SetFont( 'dejavusans', 'B', 5.8 );
            $pdf->SetTextColor( $c['noir'][0], $c['noir'][1], $c['noir'][2] );
            $pdf->SetXY( 108, $ry + 0.3 );
            $pdf->Cell( 38, 3, $rFR, 0, 0, 'L' );

            if ( $rEN !== '' ) {
                $pdf->setAlpha( 0.4 );
                $pdf->SetFont( 'dejavusans', 'I', 4.5 );
                $pdf->SetXY( 108, $ry + 2.6 );
                $pdf->Cell( 38, 2.5, $rEN, 0, 0, 'L' );
                $pdf->setAlpha( 1 );
            }

            if ( $vD !== '' ) {
                ueb_pdf_police_deux_lignes( $pdf, $vD, 51 );
                $pdf->SetTextColor( $c['noir'][0], $c['noir'][1], $c['noir'][2] );
                $pdf->SetXY( 150, $ry + 0.5 );
                $pdf->MultiCell( 51, 2.5, $vD, 0, 'L' );
            }
        }

        // -- Séparateur H (sauf après la dernière ligne) --
        if ( $idx < $nb - 1 ) {
            ueb_pdf_ligne( $pdf, 10, $ry + $h_row, 200, $ry + $h_row, $c['ligne'], 0.15, '0.4,1.1' );
        }

        $ry += $h_row;
    }

    return $cadre_y + $h_box;
}

function ueb_pdf_page_fiche( $pdf, $d ) {
    $c = ueb_pdf_couleurs();
    $nr = '(non renseigné)';
    // École doctorale : une seule Unité de Formation Doctorale (UFD) à la
    // place des trois choix de filière.
    $doctorale = ueb_est_ecole_doctorale( $d['faculte_code'] );
    $pdf->AddPage();
    ueb_pdf_entete_bilingue( $pdf, 6 );
    /* --- Cadre PHOTO --- */
    $pdf->SetLineStyle( array( 'width' => 0.25, 'dash' => '1.6,1.4', 'color' => $c['gris'] ) );
    $pdf->Rect( 8, 28, 22, 24 );
    ueb_pdf_txt( $pdf, 8, 38.5, 'PHOTO', 6.5, '', $c['gris'], 'C', 22 );
    /* --- Titre --- */
    ueb_pdf_txt( $pdf, 37, 30, 'FICHE DE PRÉINSCRIPTION', 15.5, 'B', $c['vert_titre'], 'C', 130 );
    /* --- N° Dossier --- */
    $pdf->SetFont( 'dejavusans', 'B', 10.5 );
    $w1 = $pdf->GetStringWidth( 'N° Dossier : ' );
    $pdf->SetFont( 'dejavusans', 'B', 11 );
    $w2 = $pdf->GetStringWidth( $d['numero_dossier'] );
    $x0 = 37 + ( 130 - $w1 - $w2 ) / 2;
    ueb_pdf_txt( $pdf, $x0, 41, 'N° Dossier : ', 10.5, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, $x0 + $w1, 40.9, $d['numero_dossier'], 11, 'B', $c['orange'] );
    /* --- QR + année académique --- */
    $etab = $d['faculte_code'] !== '' ? $d['faculte_code'] : ueb_pdf_sans_accents( $d['faculte'] );
    $qr_fiche = 'Dossier : ' . $d['numero_dossier'] . "\n"
        . 'Nom : ' . ueb_pdf_sans_accents( strtoupper( $d['nom'] ) . ' ' . $d['prenom'] ) . "\n"
        . 'Ne(e) : ' . ueb_pdf_date_fr( $d['date_naissance'] ) . "\n"
        . 'Sexe : ' . $d['sexe'] . "\n"
        . 'Etab : ' . $etab . "\n"
        . 'Niveau : ' . ueb_pdf_sans_accents( $d['niveau_lmd'] ) . "\n"
        . ( $doctorale
            ? 'UFD : ' . ueb_pdf_sans_accents( $d['filiere_1'] ) . "\n"
            : 'Choix 1 : ' . ueb_pdf_sans_accents( $d['filiere_1'] ) . "\n"
              . 'Choix 2 : ' . ueb_pdf_sans_accents( $d['filiere_2'] ) . "\n" )
        . 'Email : ' . $d['email'] . "\n"
        . 'Tel : ' . str_replace( ' ', '', $d['telephone'] );
    ueb_pdf_qr_stylise( $pdf, $qr_fiche, 178, 27, 20 );
    ueb_pdf_txt( $pdf, 168, 48.3, 'Année académique', 7, 'B', $c['noir'], 'C', 40 );
    ueb_pdf_txt( $pdf, 168, 52, $d['annee_academique'], 7, 'B', $c['noir'], 'C', 40 );
    /* ── SECTIONS ── */
    $y = 57;
    $y = ueb_pdf_section_fiche( $pdf, 'FORMATION CHOISIE', array(
        array( 'Faculté / École', 'Faculty / School', $d['faculte'],
               "Diplôme d'admission", 'Admission diploma', $d['diplome_admission'] ),
        array( 'Type de formation', 'Training type', $d['type_formation'],
               'Série / Spécialité', 'Series / Specialty', $d['serie_diplome'] ),
        array( 'Niveau LMD', 'LMD level', $d['niveau_lmd'],
               'Moyenne obtenue', 'Average obtained', $d['moyenne_diplome'] ),
        $doctorale
            ? array( 'Unité de formation doctorale', 'Doctoral training unit', $d['filiere_1'],
                     'Mention', 'Mention / Honors', $d['mention'] )
            : array( '1er choix de filière', '1st choice of program', $d['filiere_1'],
                     'Mention', 'Mention / Honors', $d['mention'] ),
        $doctorale
            ? array( 'Faculté de rattachement', 'Parent faculty', $d['ufd_faculte'] ?? '',
                     "Année d'obtention", 'Year obtained', $d['annee_obtention'] )
            : array( '2e choix de filière', '2nd choice of program', $d['filiere_2'],
                     "Année d'obtention", 'Year obtained', $d['annee_obtention'] ),
        $doctorale
            ? array( '', '', '', 'Statut', 'Student status', $d['statut_etudiant'] )
            : array( '3e choix de filière', '3rd choice of program', $d['filiere_3'],
                     'Statut', 'Student status', $d['statut_etudiant'] ),
    ), $y );
    $y += 2;
    $date_lieu = trim( ueb_pdf_date_fr( $d['date_naissance'] ) . ( $d['lieu_naissance'] !== '' ? ' à ' . $d['lieu_naissance'] : '' ) );
    $y = ueb_pdf_section_fiche( $pdf, 'ÉTAT CIVIL', array(
        array( 'Nom', 'Surname', strtoupper( $d['nom'] ),
               'Nationalité', 'Nationality', $d['nationalite'] ),
        array( 'Prénom(s)', 'First name(s)', $d['prenom'],
               'Première langue', 'First language', $d['premiere_langue'] ),
        array( 'Date et lieu de naissance', 'Date & place of birth', $date_lieu,
               'Statut matrimonial', 'Marital status', $d['situation_matrimoniale'] ),
        array( 'Sexe', 'Gender', $d['sexe'] === 'M' ? 'Masculin' : ( $d['sexe'] === 'F' ? 'Féminin' : '' ),
               'Statut socio-professionnel', 'Occupation status', $d['statut_socio'] ),
        array( 'Situation de handicap', 'Disability status', $d['handicap'],
               '', '', '' ),
    ), $y );
    $y += 2;
    $y = ueb_pdf_section_fiche( $pdf, 'CONTACT ET ORIGINE', array(
        array( 'Téléphone', 'Phone', $d['telephone'],
               'Nom du père', "Father's name", $d['nom_pere'] ?: $nr ),
        array( 'E-mail', 'Email', $d['email'],
               'Numéro du père', "Father's phone", $d['numero_pere'] ?: $nr ),
        array( 'Adresse actuelle', 'Current address', $d['adresse'],
               'Profession du père', "Father's job", $d['profession_pere'] ?: $nr ),
        array( 'Département', 'Department', $d['departement'],
               'Nom de la mère', "Mother's name", $d['nom_mere'] ?: $nr ),
        array( 'Commune', 'Municipality', $d['commune'],
               'Numéro de la mère', "Mother's phone", $d['numero_mere'] ?: $nr ),
        array( "Région d'origine", 'Region of origin', $d['region'],
               'Profession de la mère', "Mother's job", $d['profession_mere'] ?: $nr ),
        array( '', '', '',
               'Nom du tuteur', "Guardian's name", $d['nom_tuteur'] ?: $nr ),
        array( '', '', '',
               'Numéro du tuteur', "Guardian's phone", $d['numero_tuteur'] ?: $nr ),
    ), $y );
    $y += 2;
    $y = ueb_pdf_section_fiche( $pdf, 'INFORMATIONS DIVERSES', array(
        array( 'Sport préféré', 'Favorite sport', $d['sport_prefere'] ?: $nr,
               'N° certificat médical', 'Medical cert. no.', $d['numero_certificat_medical'] ?: $nr ),
        array( 'Art pratiqué', 'Art practiced', $d['art_pratique'] ?: $nr,
               "Lieu d'obtention du certificat", 'Cert. obtained at', $d['lieu_obtention_certificat'] ?: $nr ),
    ), $y );
    /* --- Déclaration + signatures --- */
    ueb_pdf_txt( $pdf, 8, $y + 2, "Je déclare sur l'honneur que les informations saisies sont exactes.", 6.8, '', $c['noir'] );
    $y_sig = $y + 5.5;
    ueb_pdf_txt( $pdf, 12, $y_sig, "Signature de l'Administration", 7, 'B', $c['noir'], 'C', 51 );
    ueb_pdf_txt( $pdf, 139, $y_sig, 'Signature du Candidat', 7, 'B', $c['noir'], 'C', 51 );
    $pdf->SetLineStyle( array( 'width' => 0.2, 'dash' => '1.6,1.4', 'color' => $c['gris'] ) );
    $pdf->Rect( 12, $y_sig + 3.5, 51, 7 );
    $pdf->Rect( 139, $y_sig + 3.5, 51, 7 );
    $y_bas_fiche = $y_sig + 3.5 + 7;
    /* --- Ligne de découpe + ciseau aligné --- */
    $y_decoupe = $y_bas_fiche + 3;
    if ( $y_decoupe > 296 - 39 - 5 ) {
        $y_decoupe = 296 - 39 - 5;
    }
    $pdf->SetFont( 'dejavusans', '', 9 );
    $pdf->SetTextColor( $c['noir'][0], $c['noir'][1], $c['noir'][2] );
    $pdf->SetXY( 3.5, $y_decoupe - 1.6 );
    $pdf->Cell( 7, 3.2, '✂', 0, 0, 'C' );
    ueb_pdf_ligne( $pdf, 11, $y_decoupe, 206, $y_decoupe, $c['noir'], 0.3, '2.2,1.6' );
    /* ── COUPON RÉCÉPISSÉ ── */
    $ct = $y_decoupe + 2.5;
    $coupon_h = 39;
    if ( $ct + $coupon_h > 296 ) {
        $ct = 296 - $coupon_h;
    }
    $pdf->RoundedRect( 4, $ct, 202, $coupon_h, 1.5, '1111', 'D',
        array( 'width' => 0.5, 'dash' => 0, 'color' => $c['vert'] ) );
    ueb_pdf_txt( $pdf, 55, $ct + 3, 'RÉCÉPISSÉ DE DÉPÔT', 11.5, 'B', $c['vert_titre'], 'C', 100 );
    ueb_pdf_txt( $pdf, 10, $ct + 7, 'Code :', 8, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 21.5, $ct + 7, $d['numero_dossier'], 8, 'B', $c['orange'] );
    ueb_pdf_txt( $pdf, 10, $ct + 11.5, 'Nom(s) et Prénom(s) :', 8, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 46.5, $ct + 11.5, strtoupper( $d['nom'] ) . ' ' . $d['prenom'], 8, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 10, $ct + 16, $doctorale ? 'UFD :' : 'Filière :', 8, 'B', $c['noir'] );
    // Jusqu'au cadre de signature (x = 138).
    ueb_pdf_txt_borne( $pdf, 23, $ct + 16, $d['filiere_1'] !== '' ? $d['filiere_1'] . ( $doctorale ? '' : ' (1er choix)' ) : '—', 8, 'B', $c['noir'], 113 );
    ueb_pdf_txt( $pdf, 10, $ct + 20.5, 'Établissement :', 8, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 36.5, $ct + 20.5, $d['faculte'] !== '' ? $d['faculte'] : '—', 8, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 126, $ct + 7, 'Niveau :', 8, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 140, $ct + 7, $d['niveau_lmd'], 8, 'B', $c['vert_titre'] );
    ueb_pdf_txt( $pdf, 138, $ct + 11, "Signature de l'Administration", 8, 'B', $c['noir'], 'C', 44 );
    $pdf->SetLineStyle( array( 'width' => 0.25, 'dash' => '1.6,1.4', 'color' => $c['gris'] ) );
    $pdf->Rect( 138, $ct + 14.5, 44, 9 );
    $qr_coupon = 'Code : ' . $d['numero_dossier'] . "\n"
        . 'Nom : ' . ueb_pdf_sans_accents( strtoupper( $d['nom'] ) . ' ' . $d['prenom'] ) . "\n"
        . ( $doctorale ? 'UFD : ' : 'Fil : ' ) . ueb_pdf_sans_accents( $d['filiere_1'] ) . "\n"
        . 'Etab : ' . $etab . "\n"
        . 'Niveau : ' . ueb_pdf_sans_accents( $d['niveau_lmd'] ) . "\n"
        . "Bq : CCABANK\n"
        . 'Compte : ' . $d['compte_cca'];
    ueb_pdf_qr_stylise( $pdf, $qr_coupon, 187, $ct + 5, 14 );
    $pdf->RoundedRect( 9, $ct + 25, 192, 10, 1, '1111', 'D',
        array( 'width' => 0.3, 'dash' => 0, 'color' => $c['noir'] ) );
    ueb_pdf_ligne( $pdf, 68, $ct + 26, 68, $ct + 34, $c['ligne'], 0.25 );
    ueb_pdf_ligne( $pdf, 114, $ct + 26, 114, $ct + 34, $c['ligne'], 0.25 );
    ueb_pdf_icone( $pdf, 'banque', 12, $ct + 27.3, 6 );
    ueb_pdf_txt( $pdf, 21, $ct + 27, '*Agence de paiement :', 6.6, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 21, $ct + 30.8, 'CCABANK', 6.6, '', $c['noir'] );
    ueb_pdf_icone( $pdf, 'recu', 69.5, $ct + 27.8, 5.5 );
    ueb_pdf_txt( $pdf, 77, $ct + 27, '*Numéro de transaction :', 6.2, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, 77, $ct + 30.8, '.....................', 6.4, '', $c['noir'] );
    ueb_pdf_icone( $pdf, 'banque', 117, $ct + 27.3, 6 );
    ueb_pdf_txt( $pdf, 126, $ct + 26.3, 'N° de compte bancaire :', 6.6, 'B', $c['noir'] );
    $pdf->SetFont( 'dejavusans', '', 6 );
    $pdf->SetTextColor( $c['noir'][0], $c['noir'][1], $c['noir'][2] );
    $pdf->SetXY( 126, $ct + 29.6 );
    $pdf->MultiCell( 74, 2.9, $d['compte_cca'], 0, 'L' );

    /* --- Crédit groupe en bas de page --- */
    ueb_pdf_txt( $pdf, 0, 292, '@NexusCore: Nous developpons vos solutions informatiques (693899150/673414381)', 6.5, 'I', $c['gris'], 'C', 210 );
}


/* ============================================================
   PAGE 2 — FICHE CMS
   ============================================================ */

/**
 * Boîte de section de la fiche médicale : pastille de titre verte
 * (icône + texte blanc) chevauchant un cadre arrondi contenant des
 * lignes "icône  label  :  valeur". Retourne le y bas du cadre.
 */
function ueb_pdf_boite_medicale( $pdf, $titre, $icone_titre, $largeur_pastille, $lignes, $y ) {
    $c     = ueb_pdf_couleurs();
    $h_row = 13.4;
    $h_box = count( $lignes ) * $h_row + 7.5;

    // Cadre
    $pdf->RoundedRect( 10, $y + 4.5, 190, $h_box, 2, '1111', 'D',
        array( 'width' => 0.3, 'dash' => 0, 'color' => $c['gris'] ) );

    // Pastille de titre
    $pdf->RoundedRect( 10, $y, $largeur_pastille, 9, 2, '1111', 'F', array(), $c['vert'] );
    ueb_pdf_icone( $pdf, $icone_titre, 14.5, $y + 2, 5, array( 255, 255, 255 ) );
    ueb_pdf_txt( $pdf, 23, $y + 2, $titre, 9.5, 'B', array( 255, 255, 255 ) );

    // Lignes
    $ry = $y + 9 + 1.5;
    foreach ( $lignes as $idx => $ligne ) {
        list( $icone, $label, $valeur ) = $ligne;
        $ty = $ry + ( $h_row - 5 ) / 2;

        ueb_pdf_icone( $pdf, $icone, 18, $ty - 0.2, 5 );
        ueb_pdf_txt( $pdf, 28, $ty, $label, 10, 'B', $c['noir'] );
        ueb_pdf_txt( $pdf, 79, $ty, ':', 10, 'B', $c['noir'] );
        ueb_pdf_txt( $pdf, 86, $ty, $valeur !== '' ? $valeur : '—', 10.5, 'BI', $c['noir'] );

        if ( $idx < count( $lignes ) - 1 ) {
            ueb_pdf_ligne( $pdf, 14, $ry + $h_row, 196, $ry + $h_row, $c['ligne'], 0.2, '0.6,1.2' );
        }
        $ry += $h_row;
    }

    return $y + 4.5 + $h_box;
}

function ueb_pdf_page_medicale( $pdf, $d ) {
    $c = ueb_pdf_couleurs();
    $pdf->AddPage();
    /* ── En-tête bilingue identique page 1 ── */
    ueb_pdf_entete_bilingue( $pdf, 6 );
    /* ── Titre "FICHE CMS" — même style que page 1 ── */
    ueb_pdf_txt( $pdf, 37, 30, 'FICHE CMS', 15.5, 'B', $c['vert_titre'], 'C', 130 );
    /* ── N° Dossier — même style que page 1 (noir + orange) */
    $pdf->SetFont( 'dejavusans', 'B', 10.5 );
    $w1 = $pdf->GetStringWidth( 'N° Dossier : ' );
    $pdf->SetFont( 'dejavusans', 'B', 11 );
    $w2 = $pdf->GetStringWidth( $d['numero_dossier'] );
    $x0 = 37 + ( 130 - $w1 - $w2 ) / 2;
    ueb_pdf_txt( $pdf, $x0, 41, 'N° Dossier : ', 10.5, 'B', $c['noir'] );
    ueb_pdf_txt( $pdf, $x0 + $w1, 40.9, $d['numero_dossier'], 11, 'B', $c['orange'] );
    ueb_pdf_txt( $pdf, 0, 55,
        '(Imprimez ces deux fiches et apportez-les au Centre médico-social lors de la visite médicale)',
        9, 'I', $c['gris'], 'C', 210 );
    /* --- Informations personnelles --- */
    $date_fr = ueb_pdf_date_fr( $d['date_naissance'] );
    $sexe_label = $d['sexe'] === 'M' ? 'MASCULIN' : ( $d['sexe'] === 'F' ? 'FÉMININ' : '' );
    $y = 62;
    $y = ueb_pdf_boite_medicale( $pdf, 'INFORMATIONS PERSONNELLES', 'personne', 76, array(
        array( 'personne', 'Nom(s)', strtoupper( $d['nom'] ) ),
        array( 'personne', 'Prénom(s)', strtoupper( $d['prenom'] ) ),
        array( 'calendrier', 'Date de Naissance', $date_fr ),
        array( 'mail', 'Email', $d['email'] ),
        array( 'telephone', 'Téléphone', $d['telephone'] ),
        array( 'genre', 'Sexe', $sexe_label ),
        array( 'lieu', 'Adresse', strtoupper( $d['adresse'] ) ),
    ), $y );
    /* --- Personne à contacter --- */
    $y += 7.5;
    $y = ueb_pdf_boite_medicale( $pdf, "PERSONNE À CONTACTER EN CAS D'URGENCE", 'tel_urgence', 104, array(
        array( 'personne', 'Nom et Prénom', $d['nom_urgence'] ),
        array( 'telephone', 'Téléphone (urgence)', $d['numero_urgence'] ),
        array( 'lieu',       'Adresse (urgence)',    $d['adresse_urgence'] ),
    ), $y );
    /* --- Notes importantes --- */
    $y += 7.5;
    $pdf->RoundedRect( 10, $y, 190, 27, 2, '1111', 'DF',
        array( 'width' => 0.3, 'dash' => 0, 'color' => array( 200, 215, 202 ) ), $c['vert_pale'] );
    ueb_pdf_icone( $pdf, 'info', 16, $y + 4, 5.5 );
    ueb_pdf_txt( $pdf, 25, $y + 4, 'NOTES IMPORTANTES', 10.5, 'B', $c['noir'] );
    ueb_pdf_icone( $pdf, 'coche', 17, $y + 12.5, 4.5 );
    ueb_pdf_txt( $pdf, 25, $y + 12.2, 'Imprimez ces deux fiches.', 9.5, '', $c['noir'] );
    ueb_pdf_icone( $pdf, 'coche', 17, $y + 19.5, 4.5 );
    ueb_pdf_txt( $pdf, 25, $y + 19.2, 'Apportez-les au Centre médico-social lors de votre visite médicale.', 9.5, '', $c['noir'] );
    /* --- Pied de page --- */
    $yf = 272;
    ueb_pdf_ligne( $pdf, 30, $yf, 99, $yf, $c['gris'], 0.25 );
    ueb_pdf_ligne( $pdf, 111, $yf, 180, $yf, $c['gris'], 0.25 );
    ueb_pdf_icone( $pdf, 'coeur', 101.5, $yf - 3.5, 7 );
    ueb_pdf_txt( $pdf, 0, $yf + 6, 'Merci de votre collaboration.', 10.5, 'B', $c['noir'], 'C', 210 );
    ueb_pdf_txt( $pdf, 0, $yf + 12, 'Thank you for your cooperation.', 9.5, 'I', $c['gris'], 'C', 210 );

    /* --- Crédit groupe en bas de page --- */
    ueb_pdf_txt( $pdf, 0, 292, '@NexusCore: Nous developpons vos solutions informatiques (693899150/673414381)', 6.5, 'I', $c['gris'], 'C', 210 );
}


/* ============================================================
   PAGE 3 — FICHE D'EXAMEN MÉDICAL (modèle officiel, image)
   ============================================================ */

function ueb_pdf_page_examen( $pdf ) {
    $pdf->AddPage();

    $img = get_template_directory() . '/assets/pdf/fiche-visite-medicale-p3.png';
    if ( file_exists( $img ) ) {
        // Image 300 dpi au ratio de la page source (205×297 mm), centrée.
        $pdf->Image( $img, 2.4, 0, 205.2, 297, 'PNG' );
    } else {
        $c = ueb_pdf_couleurs();
        ueb_pdf_txt( $pdf, 0, 140,
            "Fiche d'examen médical indisponible (assets/pdf/fiche-visite-medicale-p3.png manquant).",
            10, 'B', $c['gris'], 'C', 210 );
    }
}


/* ============================================================
   ICÔNES VECTORIELLES (primitives TCPDF, style filaire vert)
   ============================================================ */

/**
 * Dessine une petite icône filaire dans un carré de $s mm de côté
 * dont le coin haut-gauche est en ($x,$y).
 */
function ueb_pdf_icone( $pdf, $type, $x, $y, $s, $color = null ) {
    $c  = $color ?: ueb_pdf_couleurs()['vert'];
    $lw = max( 0.35, $s * 0.09 );
    $pdf->SetLineStyle( array( 'width' => $lw, 'dash' => 0, 'color' => $c ) );
    $cx = $x + $s / 2;

    switch ( $type ) {
        case 'personne': // tête + épaules
            $pdf->Circle( $cx, $y + $s * 0.3, $s * 0.19 );
            $pdf->Ellipse( $cx, $y + $s * 1.02, $s * 0.32, $s * 0.42, 0, 55, 125 );
            break;

        case 'calendrier':
            $pdf->RoundedRect( $x + $s * 0.08, $y + $s * 0.16, $s * 0.84, $s * 0.74, $s * 0.08, '1111', 'D', array(), array() );
            $pdf->Line( $x + $s * 0.08, $y + $s * 0.4, $x + $s * 0.92, $y + $s * 0.4 );
            $pdf->Line( $x + $s * 0.3, $y + $s * 0.05, $x + $s * 0.3, $y + $s * 0.26 );
            $pdf->Line( $x + $s * 0.7, $y + $s * 0.05, $x + $s * 0.7, $y + $s * 0.26 );
            break;

        case 'mail':
            $pdf->RoundedRect( $x + $s * 0.05, $y + $s * 0.2, $s * 0.9, $s * 0.6, $s * 0.05, '1111', 'D', array(), array() );
            $pdf->Line( $x + $s * 0.09, $y + $s * 0.25, $cx, $y + $s * 0.55 );
            $pdf->Line( $cx, $y + $s * 0.55, $x + $s * 0.91, $y + $s * 0.25 );
            break;

        case 'telephone': // combiné (arc épais + écouteurs)
            $pdf->SetLineStyle( array( 'width' => $lw * 1.5, 'dash' => 0, 'color' => $c ) );
            $pdf->Ellipse( $cx, $y + $s * 0.62, $s * 0.34, $s * 0.34, 0, 30, 150 );
            $pdf->Circle( $cx - $s * 0.3, $y + $s * 0.48, $s * 0.09, 0, 360, 'F', array(), $c );
            $pdf->Circle( $cx + $s * 0.3, $y + $s * 0.48, $s * 0.09, 0, 360, 'F', array(), $c );
            break;

        case 'tel_urgence': // combiné + ondes
            ueb_pdf_icone( $pdf, 'telephone', $x, $y + $s * 0.12, $s * 0.85, $c );
            $pdf->SetLineStyle( array( 'width' => $lw * 0.8, 'dash' => 0, 'color' => $c ) );
            $pdf->Ellipse( $x + $s * 0.78, $y + $s * 0.3, $s * 0.14, $s * 0.14, 0, 300, 60 );
            $pdf->Ellipse( $x + $s * 0.78, $y + $s * 0.3, $s * 0.26, $s * 0.26, 0, 300, 60 );
            break;

        case 'genre': // symbole masculin
            $pdf->Circle( $cx - $s * 0.1, $y + $s * 0.6, $s * 0.24 );
            $pdf->Line( $cx + $s * 0.07, $y + $s * 0.43, $x + $s * 0.88, $y + $s * 0.12 );
            $pdf->Line( $x + $s * 0.88, $y + $s * 0.12, $x + $s * 0.62, $y + $s * 0.1 );
            $pdf->Line( $x + $s * 0.88, $y + $s * 0.12, $x + $s * 0.9, $y + $s * 0.38 );
            break;

        case 'lieu': // épingle de localisation
            $pdf->Circle( $cx, $y + $s * 0.34, $s * 0.24 );
            $pdf->Circle( $cx, $y + $s * 0.34, $s * 0.07, 0, 360, 'F', array(), $c );
            $pdf->Line( $cx - $s * 0.17, $y + $s * 0.51, $cx, $y + $s * 0.92 );
            $pdf->Line( $cx, $y + $s * 0.92, $cx + $s * 0.17, $y + $s * 0.51 );
            break;

        case 'info': // cercle plein + i
            $pdf->Circle( $cx, $y + $s / 2, $s / 2, 0, 360, 'F', array(), $c );
            ueb_pdf_txt( $pdf, $x, $y + $s * 0.14, 'i', $s * 2.2, 'BI', array( 255, 255, 255 ), 'C', $s );
            break;

        case 'coche': // cercle plein + check
            $pdf->Circle( $cx, $y + $s / 2, $s / 2, 0, 360, 'F', array(), $c );
            ueb_pdf_txt( $pdf, $x, $y + $s * 0.08, '✓', $s * 1.9, 'B', array( 255, 255, 255 ), 'C', $s );
            break;

        case 'coeur': // cœur médical (contour + croix)
            $pdf->Circle( $cx - $s * 0.18, $y + $s * 0.3, $s * 0.22 );
            $pdf->Circle( $cx + $s * 0.18, $y + $s * 0.3, $s * 0.22 );
            $pdf->Line( $cx - $s * 0.38, $y + $s * 0.42, $cx, $y + $s * 0.92 );
            $pdf->Line( $cx, $y + $s * 0.92, $cx + $s * 0.38, $y + $s * 0.42 );
            $pdf->Line( $cx, $y + $s * 0.3, $cx, $y + $s * 0.62 );
            $pdf->Line( $cx - $s * 0.16, $y + $s * 0.46, $cx + $s * 0.16, $y + $s * 0.46 );
            break;

        case 'banque': // fronton + colonnes
            $pdf->Line( $x + $s * 0.05, $y + $s * 0.32, $cx, $y + $s * 0.02 );
            $pdf->Line( $cx, $y + $s * 0.02, $x + $s * 0.95, $y + $s * 0.32 );
            $pdf->Line( $x + $s * 0.05, $y + $s * 0.32, $x + $s * 0.95, $y + $s * 0.32 );
            foreach ( array( 0.2, 0.5, 0.8 ) as $fx ) {
                $pdf->Line( $x + $s * $fx, $y + $s * 0.4, $x + $s * $fx, $y + $s * 0.78 );
            }
            $pdf->Line( $x, $y + $s * 0.88, $x + $s, $y + $s * 0.88 );
            break;

        case 'recu': // reçu de transaction
            $pdf->RoundedRect( $x + $s * 0.14, $y + $s * 0.04, $s * 0.72, $s * 0.84, $s * 0.06, '1111', 'D', array(), array() );
            $pdf->Line( $x + $s * 0.28, $y + $s * 0.24, $x + $s * 0.72, $y + $s * 0.24 );
            $pdf->Line( $x + $s * 0.28, $y + $s * 0.4, $x + $s * 0.72, $y + $s * 0.4 );
            $pdf->Circle( $cx, $y + $s * 0.64, $s * 0.13 );
            break;
    }
}