<?php
/**
 * Plugin Name: R.MANA - Chèques Cadeaux Personnalisés
 * Description: Génère automatiquement une image de chèque cadeau brunch personnalisée (numéro, date de validité, offreur, destinataire, message) pour les produits téléchargeables WooCommerce, et sécurise leur distribution au client.
 * Version: 1.1
 * Author: NUBET
 */

// Sécurité : empêche l'accès direct au fichier
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'RMANA_CHEQUES_DIR', plugin_dir_path( __FILE__ ) );
define( 'RMANA_CHEQUES_URL', plugin_dir_url( __FILE__ ) );

/**
 * Chemin absolu du dossier privé stockant les images de chèques cadeaux.
 * Centralisé ici pour éviter les répétitions et garder un seul point de vérité.
 */
function rmana_dossier_cheques() {
    $upload_dir = wp_upload_dir();
    return trailingslashit( $upload_dir['basedir'] ) . 'cheques-cadeau-prives/';
}

/**
 * Ajoute (si absents) les fichiers qui interdisent l'accès web direct au
 * dossier des chèques cadeaux. Ces images ne sont JAMAIS servies directement
 * par l'URL : elles sont lues côté serveur (readfile, pièce jointe email,
 * téléchargement natif WooCommerce), donc bloquer l'accès direct n'a aucun
 * impact sur le fonctionnement — cela empêche seulement qu'un tiers récupère
 * un fichier en devinant/récupérant son URL.
 *
 * Fonction idempotente : n'écrit que les fichiers manquants.
 */
function rmana_securiser_dossier( $dossier ) {

    if ( ! is_dir( $dossier ) ) {
        return;
    }

    // Empêche le listing du dossier.
    if ( ! file_exists( $dossier . 'index.php' ) ) {
        file_put_contents( $dossier . 'index.php', '<?php // silence' );
    }

    // Apache : refuse tout accès direct (compatible 2.2 et 2.4).
    if ( ! file_exists( $dossier . '.htaccess' ) ) {
        $htaccess  = "# Interdit l'accès direct aux chèques cadeaux (généré automatiquement)\n";
        $htaccess .= "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n";
        $htaccess .= "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
        file_put_contents( $dossier . '.htaccess', $htaccess );
    }

    // IIS : refuse tout accès direct.
    if ( ! file_exists( $dossier . 'web.config' ) ) {
        $web_config  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $web_config .= "<configuration>\n  <system.webServer>\n    <authorization>\n";
        $web_config .= "      <deny users=\"*\" />\n";
        $web_config .= "    </authorization>\n  </system.webServer>\n</configuration>\n";
        file_put_contents( $dossier . 'web.config', $web_config );
    }
}

/**
 * 1. Génération de l'image du chèque cadeau avec GD
 *
 * Place les templates et la police DANS ce plugin :
 * /assets/img/Cheques-cadeaux-brunch.jpg
 * /assets/img/Cheques-cadeaux-gourmand.jpg
 * /assets/img/Cheques-cadeaux-liberte.jpg
 * /assets/fonts/Poppins-Regular.ttf
 */
function rmana_generer_cheque_cadeau( $args ) {

    $defaults = array(
        'numero'          => '',
        'date_expiration' => '',
        'de_la_part_de'   => '',
        'pour'            => '',
        'message'         => '',
        'order_id'        => 0,
        'item_id'         => 0,
        'template'        => 'Cheques-cadeaux-brunch.jpg', // nom du fichier image dans assets/img/
    );
    $args = wp_parse_args( $args, $defaults );

    // Sécurité (défense en profondeur) : neutralise toute tentative de
    // parcours de répertoire (« ../ ») sur le nom de template. basename()
    // ne modifie pas les noms légitimes de la liste blanche (qui ne
    // contiennent pas de « / »), donc aucun impact sur le fonctionnement.
    $args['template'] = basename( (string) $args['template'] );

    $template_path = RMANA_CHEQUES_DIR . 'assets/img/' . $args['template'];
    $police        = RMANA_CHEQUES_DIR . 'assets/fonts/Poppins-Regular.ttf';

    if ( ! file_exists( $template_path ) ) {
        error_log( 'RMANA Cheques : template introuvable à ' . $template_path );
        return false;
    }
    if ( ! file_exists( $police ) ) {
        error_log( 'RMANA Cheques : police introuvable à ' . $police );
        return false;
    }

    $image = imagecreatefromjpeg( $template_path );
    if ( ! $image ) {
        error_log( 'RMANA Cheques : échec de chargement du template ' . $args['template'] );
        return false;
    }

    $couleur_texte = imagecolorallocate( $image, 40, 40, 40 );

    // --- N° --- (aligné sur la même ligne que le symbole "N•")
    if ( $args['numero'] ) {
        imagettftext( $image, 24, 0, 200, 515, $couleur_texte, $police, $args['numero'] );
    }

    // --- Date de validité --- (alignée verticalement avec son label)
    if ( $args['date_expiration'] ) {
        imagettftext( $image, 20, 0, 300, 566, $couleur_texte, $police, $args['date_expiration'] );
    }

    // --- De la part de : --- (nom du client — rapproché nettement du label)
    if ( $args['de_la_part_de'] ) {
        imagettftext( $image, 22, 0, 470, 638, $couleur_texte, $police, $args['de_la_part_de'] );
    }

    // --- Pour : --- (bénéficiaire — même espacement après le label que "De la part de :", aligné verticalement)
    if ( $args['pour'] ) {
        imagettftext( $image, 22, 0, 1181, 636, $couleur_texte, $police, $args['pour'] );
    }

    // --- Votre message : (multi-lignes, placé sous le label) ---
    if ( $args['message'] ) {
        rmana_dessiner_texte_multiligne( $image, $args['message'], $police, 18, $couleur_texte, 180, 770, 850, 34 );
    }

    // Sauvegarde sécurisée (dossier non listable ET non accessible en direct,
    // nom de fichier avec token)
    $dossier_cartes = rmana_dossier_cheques();

    if ( ! file_exists( $dossier_cartes ) ) {
        wp_mkdir_p( $dossier_cartes );
    }
    // Garantit la présence des fichiers de protection, y compris sur les
    // installations existantes créées avant ce correctif (idempotent).
    rmana_securiser_dossier( $dossier_cartes );

    $token        = wp_generate_password( 20, false );
    $nom_fichier  = 'cheque-' . $args['order_id'] . '-' . $args['item_id'] . '-' . $token . '.jpg';
    $chemin_final = $dossier_cartes . $nom_fichier;

    imagejpeg( $image, $chemin_final, 92 );
    imagedestroy( $image );

    return array(
        'path'     => $chemin_final,
        'filename' => $nom_fichier,
    );
}

/**
 * Gère le retour à la ligne automatique du champ "Votre message :"
 */
function rmana_dessiner_texte_multiligne( $image, $texte, $police, $taille, $couleur, $x, $y, $largeur_max, $interligne ) {

    $mots    = explode( ' ', $texte );
    $ligne   = '';
    $ligne_y = $y;

    foreach ( $mots as $mot ) {
        $essai         = trim( $ligne . ' ' . $mot );
        $bbox          = imagettfbbox( $taille, 0, $police, $essai );
        $largeur_essai = abs( $bbox[4] - $bbox[0] );

        if ( $largeur_essai > $largeur_max && $ligne !== '' ) {
            imagettftext( $image, $taille, 0, $x, $ligne_y, $couleur, $police, $ligne );
            $ligne    = $mot;
            $ligne_y += $interligne;
        } else {
            $ligne = $essai;
        }
    }

    if ( $ligne !== '' ) {
        imagettftext( $image, $taille, 0, $x, $ligne_y, $couleur, $police, $ligne );
    }
}

/**
 * Table de correspondance : slug de catégorie produit → fichier
 * template + préfixe utilisé dans le numéro du chèque.
 * Pour ajouter un nouveau type de chèque cadeau plus tard, il suffit
 * d'ajouter une ligne ici (et de déposer le template correspondant
 * dans /assets/img/).
 */
function rmana_get_types_cheques_cadeaux() {
    return array(
        'cheque-cadeau-brunch-2'   => array(
            'template' => 'Cheques-cadeaux-brunch.jpg',
            'prefixe'  => 'BR',
        ),
        'cheque-cadeau-gourmand-2' => array(
            'template' => 'Cheques-cadeaux-gourmand.jpg',
            'prefixe'  => 'GO',
        ),
        'cheque-cadeau-libre'      => array(
            'template' => 'Cheques-cadeaux-liberte.jpg',
            'prefixe'  => 'LI',
        ),
    );
}

/**
 * Détermine à quel type de chèque cadeau appartient un produit,
 * en fonction du SLUG DU PRODUIT lui-même (pas une catégorie).
 * Retourne le tableau (template + préfixe) ou false si le produit
 * n'est pas un chèque cadeau reconnu.
 */
function rmana_get_type_cheque_pour_produit( $product_id ) {

    $produit = wc_get_product( $product_id );
    if ( ! $produit ) {
        return false;
    }

    $slug_produit = $produit->get_slug();

    $types = rmana_get_types_cheques_cadeaux();

    return isset( $types[ $slug_produit ] ) ? $types[ $slug_produit ] : false;
}

/**
 * Récupère le nom du bénéficiaire enregistré sur l'article de commande.
 *
 * Le champ custom "Bénéficiaire" a été ajouté par du code maison (hors de
 * ce plugin). On teste plusieurs clés possibles car la clé exacte utilisée
 * à l'enregistrement (avec ou sans accent, avec ou sans underscore) peut
 * varier selon comment le champ a été codé. Si aucune ne correspond,
 * ajoute la vraie clé trouvée dans tes commandes à ce tableau.
 */
function rmana_recuperer_beneficiaire( $item ) {

    $cles_possibles = array(
        'Bénéficiaire',
        '_beneficiaire',
        'beneficiaire',
        'destinataire',
        'pour',
    );

    foreach ( $cles_possibles as $cle ) {
        $valeur = $item->get_meta( $cle );
        if ( $valeur ) {
            return $valeur;
        }
    }

    return '';
}

/**
 * 2. Déclenchement automatique à la validation de la commande
 *
 * Gère les 3 types de chèques cadeaux (voir rmana_get_types_cheques_cadeaux),
 * chacun avec son propre template d'image.
 */
add_action( 'woocommerce_order_status_completed', 'rmana_declencher_generation_cheque', 10, 1 );
function rmana_declencher_generation_cheque( $order_id ) {

    $order = wc_get_order( $order_id );
    if ( ! $order ) {
        return;
    }

    foreach ( $order->get_items() as $item_id => $item ) {

        $product = $item->get_product();
        if ( ! $product || ! $product->is_downloadable() ) {
            continue;
        }

        $type_cheque = rmana_get_type_cheque_pour_produit( $product->get_id() );
        if ( ! $type_cheque ) {
            continue; // pas un produit chèque cadeau reconnu
        }

        if ( $item->get_meta( '_cheque_cadeau_fichier' ) ) {
            continue; // déjà généré, évite les doublons
        }

        $resultat = rmana_generer_cheque_cadeau( array(
            'numero'          => $type_cheque['prefixe'] . '-' . $order_id . '-' . $item_id,
            'date_expiration' => date( 'd/m/Y', strtotime( '+6 months' ) ),
            'de_la_part_de'   => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            'pour'            => rmana_recuperer_beneficiaire( $item ),
            // mb_substr en filet de sécurité : le maxlength="200" du champ HTML
            // est côté client et peut être contourné en soumettant directement
            // en POST — on retronque donc aussi côté serveur.
            'message'         => mb_substr( $item->get_meta( '_message' ) ?: '', 0, 200 ),
            'order_id'        => $order_id,
            'item_id'         => $item_id,
            'template'        => $type_cheque['template'],
        ) );

        if ( $resultat ) {
            $item->add_meta_data( '_cheque_cadeau_fichier', $resultat['filename'], true );
            $item->save();
        }
    }
}

/**
 * 2bis. Déclenchement anticipé : dès le paiement confirmé (avant "Terminée")
 * et en filet de sécurité sur la page "Merci" elle-même, pour garantir
 * que l'image existe au moment où le client arrive sur cette page.
 */
add_action( 'woocommerce_payment_complete', 'rmana_declencher_generation_cheque', 10, 1 );
add_action( 'woocommerce_thankyou', 'rmana_declencher_generation_cheque', 10, 1 );

/**
 * 6. Masque le sélecteur de quantité sur les produits "chèque cadeau"
 * pour forcer un ajout au panier séparé par bénéficiaire — indispensable
 * puisque chaque ligne de commande ne porte qu'un seul nom de bénéficiaire.
 */

// Sur la fiche produit
add_filter( 'woocommerce_quantity_input_args', 'rmana_masquer_quantite_cheque_cadeau', 10, 2 );
function rmana_masquer_quantite_cheque_cadeau( $args, $product ) {

    if ( rmana_get_type_cheque_pour_produit( $product->get_id() ) ) {
        $args['min_value'] = 1;
        $args['max_value'] = 1;
        $args['input_value'] = 1;
    }

    return $args;
}

// CSS de secours : masque visuellement le champ quantité sur ces produits
add_action( 'wp_head', 'rmana_css_masquer_quantite' );
function rmana_css_masquer_quantite() {

    if ( ! is_product() ) {
        return;
    }

    global $product;
    if ( ! $product || ! rmana_get_type_cheque_pour_produit( $product->get_id() ) ) {
        return;
    }

    echo '<style>
        .single_add_to_cart_button ~ .quantity,
        form.cart .quantity { display: none !important; }
    </style>';
}

// Dans le panier : verrouille la quantité à 1 (empêche aussi la modification manuelle de l'URL/API)
add_filter( 'woocommerce_cart_item_quantity', 'rmana_verrouiller_quantite_panier', 10, 3 );
function rmana_verrouiller_quantite_panier( $product_quantity, $cart_item_key, $cart_item ) {

    if ( rmana_get_type_cheque_pour_produit( $cart_item['product_id'] ) ) {
        return $cart_item['quantity']; // affiche juste le chiffre, sans champ modifiable
    }

    return $product_quantity;
}

// Sécurité serveur : force la quantité à 1 même si quelqu'un contourne l'affichage
add_filter( 'woocommerce_add_to_cart_quantity', 'rmana_forcer_quantite_1', 10, 2 );
function rmana_forcer_quantite_1( $quantity, $product_id ) {

    if ( rmana_get_type_cheque_pour_produit( $product_id ) ) {
        return 1;
    }

    return $quantity;
}

/**
 * 3. Route sécurisée de téléchargement
 * Usage : ?telecharger_carte_cadeau=1&order=123&item=45&key=xxx
 */
add_action( 'init', 'rmana_route_telechargement_cheque' );
function rmana_route_telechargement_cheque() {

    if ( empty( $_GET['telecharger_carte_cadeau'] ) ) {
        return;
    }

    $order_id  = absint( $_GET['order'] ?? 0 );
    $item_id   = absint( $_GET['item'] ?? 0 );
    $order_key = sanitize_text_field( $_GET['key'] ?? '' );

    $order = wc_get_order( $order_id );

    if ( ! $order || ! $order->key_is_valid( $order_key ) ) {
        wp_die( 'Lien de téléchargement invalide.' );
    }

    $item = $order->get_item( $item_id );
    if ( ! $item ) {
        wp_die( 'Fichier introuvable.' );
    }

    $nom_fichier = $item->get_meta( '_cheque_cadeau_fichier' );
    if ( ! $nom_fichier ) {
        wp_die( 'Fichier introuvable.' );
    }

    // Défense en profondeur : le nom vient d'une meta interne (non
    // modifiable par l'utilisateur), mais on neutralise malgré tout tout
    // parcours de répertoire avant de construire le chemin.
    $nom_fichier = basename( $nom_fichier );
    $chemin      = rmana_dossier_cheques() . $nom_fichier;

    if ( ! file_exists( $chemin ) ) {
        wp_die( 'Fichier introuvable.' );
    }

    header( 'Content-Type: image/jpeg' );
    header( 'X-Content-Type-Options: nosniff' );
    header( 'Content-Disposition: attachment; filename="cheque-cadeau-rmana.jpg"' );
    header( 'Content-Length: ' . filesize( $chemin ) );
    readfile( $chemin );
    exit;
}

/**
 * 3bis. Fait pointer le téléchargement NATIF WooCommerce (le bouton
 * généré automatiquement par le thème/Elementor sur la page Merci)
 * vers l'image personnalisée générée, au lieu du fichier générique
 * attaché au produit.
 *
 * ⚠️ Limite connue : si une même commande contient 2 fois EXACTEMENT
 * le même produit chèque cadeau (2 bénéficiaires différents), WooCommerce
 * ne différencie pas nativement les 2 lignes pour le téléchargement — la
 * première trouvée sera servie. Le lien sécurisé (section 4, bouton
 * "Télécharger mon chèque cadeau personnalisé") reste fiable dans ce cas
 * précis puisqu'il est lié à la ligne de commande exacte.
 */
add_filter( 'woocommerce_product_file_download_path', 'rmana_remplacer_fichier_telechargement', 10, 3 );
function rmana_remplacer_fichier_telechargement( $file_path, $product, $download_id ) {

    if ( empty( $_GET['order'] ) ) {
        return $file_path;
    }

    // Le paramètre 'order' de l'URL de téléchargement WooCommerce est la
    // CLÉ de commande (order_key, ex: wc_order_xxxxx), pas l'ID numérique.
    $order_key = sanitize_text_field( wp_unslash( $_GET['order'] ) );
    $order_id  = wc_get_order_id_by_order_key( $order_key );

    if ( ! $order_id ) {
        return $file_path;
    }

    $order = wc_get_order( $order_id );
    if ( ! $order ) {
        return $file_path;
    }

    // Vérification défensive supplémentaire : confirme que la clé
    // correspond bien à CETTE commande précise. WooCommerce valide
    // déjà cela en amont avant d'appeler ce filtre, mais on le
    // revérifie ici pour ne pas dépendre uniquement de ce contexte
    // d'appel, au cas où un autre code déclencherait ce filtre autrement.
    if ( ! $order->key_is_valid( $order_key ) ) {
        return $file_path;
    }

    foreach ( $order->get_items() as $item ) {

        $item_product_id = $item->get_variation_id() ?: $item->get_product_id();
        if ( (int) $item_product_id !== (int) $product->get_id() ) {
            continue;
        }

        $nom_fichier = $item->get_meta( '_cheque_cadeau_fichier' );
        if ( ! $nom_fichier ) {
            continue;
        }

        $chemin = rmana_dossier_cheques() . basename( $nom_fichier );

        if ( file_exists( $chemin ) ) {
            return $chemin;
        }
    }

    return $file_path;
}

/**
 * 4. Affichage du lien de téléchargement sur la page "Merci" et "Mes commandes"
 */
add_action( 'woocommerce_order_item_meta_end', 'rmana_afficher_lien_cheque', 10, 3 );
function rmana_afficher_lien_cheque( $item_id, $item, $order ) {

    $nom_fichier = $item->get_meta( '_cheque_cadeau_fichier' );
    if ( ! $nom_fichier ) {
        return;
    }

    $lien = add_query_arg( array(
        'telecharger_carte_cadeau' => 1,
        'order'                    => $order->get_id(),
        'item'                     => $item_id,
        'key'                      => $order->get_order_key(),
    ), home_url( '/' ) );

    echo '<p class="rmana-lien-telechargement"><a href="' . esc_url( $lien ) . '" class="button">Télécharger le chèque cadeau</a></p>';
}

/**
 * 5. Pièce jointe automatique dans l'email de confirmation de commande
 */
add_filter( 'woocommerce_email_attachments', 'rmana_joindre_cheque_email', 10, 3 );
function rmana_joindre_cheque_email( $attachments, $email_id, $order ) {

    if ( ! is_a( $order, 'WC_Order' ) ) {
        return $attachments;
    }

    if ( ! in_array( $email_id, array( 'customer_completed_order', 'customer_processing_order' ), true ) ) {
        return $attachments;
    }

    foreach ( $order->get_items() as $item ) {
        $nom_fichier = $item->get_meta( '_cheque_cadeau_fichier' );
        if ( $nom_fichier ) {
            $chemin = rmana_dossier_cheques() . basename( $nom_fichier );
            if ( file_exists( $chemin ) ) {
                $attachments[] = $chemin;
            }
        }
    }

    return $attachments;
}

/**
 * 7. Nettoyage automatique des vieilles images de chèques cadeaux.
 *
 * Les fichiers sont conservés 12 mois par défaut — soit largement au-delà
 * de la durée de validité de 6 mois du chèque —, donc aucun chèque encore
 * valide n'est jamais supprimé. La durée peut être ajustée via le filtre
 * 'rmana_retention_jours'. Sans purge, le dossier grossit indéfiniment.
 */
add_action( 'rmana_purge_cheques_quotidienne', 'rmana_purger_vieux_cheques' );
function rmana_purger_vieux_cheques() {

    $dossier = rmana_dossier_cheques();
    if ( ! is_dir( $dossier ) ) {
        return;
    }

    $retention_jours = (int) apply_filters( 'rmana_retention_jours', 365 );
    if ( $retention_jours < 1 ) {
        return; // 0 ou négatif = purge désactivée
    }

    $limite   = time() - ( $retention_jours * DAY_IN_SECONDS );
    $proteges = array( 'index.php', '.htaccess', 'web.config' );

    foreach ( (array) glob( $dossier . 'cheque-*.jpg' ) as $fichier ) {
        if ( in_array( basename( $fichier ), $proteges, true ) ) {
            continue;
        }
        if ( is_file( $fichier ) && filemtime( $fichier ) < $limite ) {
            @unlink( $fichier );
        }
    }
}

/**
 * Programme la tâche de purge quotidienne si elle ne l'est pas encore.
 * Placé sur 'init' pour couvrir aussi les mises à jour du plugin faites
 * sans réactivation.
 */
add_action( 'init', 'rmana_planifier_purge' );
function rmana_planifier_purge() {
    if ( ! wp_next_scheduled( 'rmana_purge_cheques_quotidienne' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'rmana_purge_cheques_quotidienne' );
    }
}

/**
 * À l'activation : sécurise le dossier (s'il existe déjà) et programme la purge.
 */
register_activation_hook( __FILE__, 'rmana_activer_plugin' );
function rmana_activer_plugin() {
    $dossier = rmana_dossier_cheques();
    if ( ! file_exists( $dossier ) ) {
        wp_mkdir_p( $dossier );
    }
    rmana_securiser_dossier( $dossier );
    rmana_planifier_purge();
}

/**
 * À la désactivation : retire la tâche planifiée (les images sont conservées).
 */
register_deactivation_hook( __FILE__, 'rmana_desactiver_plugin' );
function rmana_desactiver_plugin() {
    $timestamp = wp_next_scheduled( 'rmana_purge_cheques_quotidienne' );
    if ( $timestamp ) {
        wp_unschedule_event( $timestamp, 'rmana_purge_cheques_quotidienne' );
    }
}
