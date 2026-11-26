<?php
declare(strict_types=1);

/**
 * Assistant d'Installation & de Première Mise en Service Officine — PharmaStock
 * Supporte 2 modes :
 *  - 'production' : Base vierge prête à l'exploitation réelle (avec les infos de l'officine et l'admin choisi)
 *  - 'demo'       : Base pré-remplie avec un jeu d'essai complet conforme DPML / CENAME Cameroun
 */

require_once __DIR__ . '/config/database.php';

$isCli = (PHP_SAPI === 'cli');

function initialiserSchemaSql(): PDO
{
    $pdoServer = Database::getConnection(false);
    $dbName = DB_NAME;
    $pdoServer->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    $rawPdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $schemaPath = ROOT_PATH . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql';
    $schemaSql = (string)file_get_contents($schemaPath);

    $cleanLines = [];
    foreach (explode("\n", $schemaSql) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $statements = preg_split('/;\s*(\r?\n|$)/', implode("\n", $cleanLines)) ?: [];
    foreach ($statements as $stmt) {
        $s = trim($stmt);
        if ($s !== '') {
            $rawPdo->exec($s);
        }
    }

    return Database::getConnection(true);
}

function insererReferentielsDeBase(PDO $pdo): void
{
    $cats = [
        ['Antipaludiques', 'medicament', 'Traitement du paludisme simple et grave (LNME)'],
        ['Antibiotiques & Anti-infectieux', 'medicament', 'Bêta-lactamines, céphalosporines, macrolides'],
        ['Antalgiques & Antipyrétiques', 'medicament', 'Douleurs légères à modérées et fièvre'],
        ['Stupéfiants & Douleurs sévères', 'medicament', 'Substances du Tableau I (Loi 97/019)'],
        ['Psychotropes & Neurologie', 'medicament', 'Substances du Tableau II (Loi 97/019)'],
        ['Cardiologie & Métabolisme', 'medicament', 'Antihypertenseurs et antidiabétiques'],
        ['Solutés & Injectables d\'urgence', 'medicament', 'Perfusions et soins d\'urgence'],
        ['Parapharmacie & Dispositifs médicaux', 'parapharmacie', 'Hygiène, pansements, matériel médical'],
    ];
    $insCat = $pdo->prepare('INSERT INTO categories (nom, type_produit, description) VALUES (?, ?, ?)');
    foreach ($cats as $c) {
        $insCat->execute($c);
    }

    $fournisseurs = [
        ['FRN-CENAME', 'CENAME (Centrale Nationale d\'Approvisionnement en Médicaments Essentiels)', 'cename', 'DECRET-2024-135-MINSANTE', 1, 'M049600001122C', 'Direction Approvisionnement', '+237 222 23 29 20', 'contact@cename.cm', 'Quartier Messa, B.P. 2170', 'Yaoundé', 2],
        ['FRN-LABOREX', 'LABOREX Cameroun SA', 'grossiste_repartiteur', 'AGR-DPML-2023-004', 1, 'M019800014520B', 'Service Commandes Officines', '+237 233 42 34 11', 'commandes@laborex.cm', 'Zone Industrielle Bassa', 'Douala', 1],
        ['FRN-UBIPHARM', 'UBIPHARM Cameroun SA', 'grossiste_repartiteur', 'AGR-DPML-2023-011', 1, 'M090100028410K', 'Agence Yaoundé', '+237 222 21 50 80', 'yaounde@ubipharm.cm', 'Route de l\'Aéroport Nsimalen', 'Yaoundé', 1],
    ];
    $insFourn = $pdo->prepare(
        'INSERT INTO fournisseurs (code_fournisseur, raison_sociale, type_fournisseur, numero_agrement, statut_agree, niu, contact_nom, telephone, email, adresse, ville, delai_livraison_jours)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($fournisseurs as $f) {
        $insFourn->execute($f);
    }
}

function installerModeProduction(array $cfg): array
{
    $logs = [];
    $pdo = initialiserSchemaSql();
    require_once ROOT_PATH . '/includes/helpers.php';

    $paramsInit = [
        ['nom_officine', $cfg['nom_officine'], 'Nom officiel de l\'officine'],
        ['pharmacien_titulaire', $cfg['pharmacien_titulaire'], 'Pharmacien titulaire responsable'],
        ['adresse_officine', $cfg['adresse_officine'], 'Adresse postale et géographique'],
        ['telephone_officine', $cfg['telephone_officine'], 'Téléphone de contact'],
        ['niu_officine', $cfg['niu_officine'], 'Identifiant fiscal NIU'],
        ['seuil_alerte_peremption_jours', '90', 'Seuil d\'alerte pré-péremption en jours (RG-06)'],
        ['afficher_aide_demo', '0', 'Masquer la bannière démo en production'],
    ];
    $insParam = $pdo->prepare('INSERT INTO parametres (cle, valeur, description) VALUES (?, ?, ?)');
    foreach ($paramsInit as $p) {
        $insParam->execute($p);
    }

    $insUser = $pdo->prepare(
        'INSERT INTO utilisateurs (identifiant, nom_complet, telephone, mot_de_passe_hash, role, numero_ordre)
         VALUES (?, ?, ?, ?, "admin", ?)'
    );
    $insUser->execute([
        $cfg['admin_identifiant'],
        $cfg['pharmacien_titulaire'],
        $cfg['telephone_officine'],
        password_hash($cfg['admin_mdp'], PASSWORD_BCRYPT),
        $cfg['numero_ordre'] ?: null,
    ]);

    if (!empty($cfg['charger_referentiels'])) {
        insererReferentielsDeBase($pdo);
        $logs[] = "Catégories thérapeutiques et fournisseurs agréés (CENAME, Laborex, Ubipharm) pré-chargés.";
    }

    auditLog('MISE_EN_SERVICE_PRODUCTION', 'systeme', 'Initialisation de l\'officine en mode production : ' . $cfg['nom_officine'], null, null, null, 1, $cfg['admin_identifiant']);
    $logs[] = "Officine « {$cfg['nom_officine']} » configurée avec succès en mode Production.";
    $logs[] = "Compte Administrateur « {$cfg['admin_identifiant']} » actif et prêt à l'emploi.";
    return $logs;
}

function installerModeDemo(): array
{
    $logs = [];
    $pdo = initialiserSchemaSql();
    require_once ROOT_PATH . '/includes/helpers.php';
    require_once ROOT_PATH . '/includes/fefo.php';

    $paramsInit = [
        ['nom_officine', 'Pharmacie Émeraude Yaoundé', 'Nom officiel de l\'officine'],
        ['pharmacien_titulaire', 'Dr. Jean-Paul Nkomo (ONPC-1042)', 'Pharmacien titulaire responsable'],
        ['adresse_officine', 'Avenue Kennedy, B.P. 1420 Yaoundé — Cameroun', 'Adresse postale et géographique'],
        ['telephone_officine', '+237 222 23 45 67', 'Téléphone de contact'],
        ['niu_officine', 'M012600045892A', 'Identifiant fiscal NIU'],
        ['seuil_alerte_peremption_jours', '90', 'Seuil d\'alerte pré-péremption en jours (RG-06)'],
        ['afficher_aide_demo', '1', 'Afficher les identifiants de démonstration'],
    ];
    $insParam = $pdo->prepare('INSERT INTO parametres (cle, valeur, description) VALUES (?, ?, ?)');
    foreach ($paramsInit as $p) {
        $insParam->execute($p);
    }

    $users = [
        ['admin', 'Dr. Jean-Paul Nkomo', 'titulaire@pharmastock.cm', '+237 699 10 20 30', password_hash('Admin@2026', PASSWORD_BCRYPT), 'admin', 'ONPC-1042'],
        ['vendeur', 'Dr. Clarisse Tchoumi', 'vendeur@pharmastock.cm', '+237 677 45 60 12', password_hash('Vendeur@2026', PASSWORD_BCRYPT), 'vendeur', 'ONPC-2891'],
        ['magasinier', 'M. Samuel Ekani', 'stock@pharmastock.cm', '+237 694 88 11 05', password_hash('Stock@2026', PASSWORD_BCRYPT), 'magasinier', null],
        ['inspecteur', 'Inspecteur DPML MINSANTE', 'inspection@dpml.cm', '+237 222 22 01 99', password_hash('Dpml@2026', PASSWORD_BCRYPT), 'inspecteur', 'DPML-INSP-07'],
    ];
    $insUser = $pdo->prepare('INSERT INTO utilisateurs (identifiant, nom_complet, email, telephone, mot_de_passe_hash, role, numero_ordre) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($users as $u) {
        $insUser->execute($u);
    }

    insererReferentielsDeBase($pdo);
    // Ajouter un 4e fournisseur non agréé pour démontrer RG-12
    $pdo->exec("INSERT INTO fournisseurs (code_fournisseur, raison_sociale, type_fournisseur, numero_agrement, statut_agree, ville, delai_livraison_jours)
                VALUES ('FRN-SUSPENDU', 'Distributeur Import Non Homologué SARL', 'autre_agree', 'AGR-EXPIRE-2019', 0, 'Douala', 7)");

    $produits = [
        ['3400935955838', 'Coartem 80/480 mg', 'Artéméther + Luméfantrine', 'Comprimé', '80 mg / 480 mg', 'Boîte de 6', 1, 'medicament', 'AMM-CMR-2022-0104', 'homologue', 'aucun', 0, 1, 1400, 2200, 15, 120, 'Rayon A1'],
        ['3400930001011', 'Paracétamol CENAME', 'Paracétamol', 'Comprimé', '500 mg', 'Plaquette de 20', 3, 'medicament', 'AMM-CMR-2021-0012', 'homologue', 'aucun', 0, 1, 200, 400, 30, 300, 'Rayon B1'],
        ['3400934182204', 'EfferalganVitamine C', 'Paracétamol + Acide ascorbique', 'Comprimé effervescent', '500 mg / 200 mg', 'Tube de 16', 3, 'medicament', 'AMM-CMR-2023-0318', 'homologue', 'aucun', 0, 0, 1100, 1750, 15, 80, 'Rayon B2'],
        ['3400936211049', 'Augmentin Adulte', 'Amoxicilline + Acide clavulanique', 'Comprimé pelliculé', '1 g / 125 mg', 'Boîte de 16', 2, 'medicament', 'AMM-CMR-2022-0445', 'homologue', 'liste_1', 1, 1, 3800, 5600, 12, 80, 'Rayon C1'],
        ['3400938800119', 'Ceftriaxone Générique IM/IV', 'Ceftriaxone sodique', 'Poudre injectable', '1 g', 'Flacon + solvant', 2, 'medicament', 'AMM-CMR-2021-0771', 'homologue', 'liste_1', 1, 1, 850, 1500, 20, 150, 'Rayon C3'],
        ['3400939900015', 'Morphine Sulfate Injectable', 'Sulfate de morphine', 'Ampoule injectable', '10 mg / 1 ml', 'Boîte de 10 ampoules', 4, 'medicament', 'AMM-CMR-2023-0901', 'homologue', 'tableau_1', 1, 1, 4500, 6800, 5, 30, 'Coffre Sécurisé Stupéfiants'],
        ['3400939900022', 'Valium / Diazépam', 'Diazépam', 'Comprimé sécable', '10 mg', 'Boîte de 30', 5, 'medicament', 'AMM-CMR-2022-0944', 'homologue', 'tableau_2', 1, 1, 1200, 2000, 8, 50, 'Armoire Clé Psychotropes'],
        ['3400937150085', 'Glucophage / Metformine', 'Chlorhydrate de metformine', 'Comprimé', '850 mg', 'Boîte de 30', 6, 'medicament', 'AMM-CMR-2021-0519', 'homologue', 'liste_2', 1, 1, 1600, 2500, 15, 90, 'Rayon D1'],
        ['3400937190029', 'Amlor / Amlodipine', 'Bésilate d\'amlodipine', 'Gélule', '5 mg', 'Boîte de 30', 6, 'medicament', 'AMM-CMR-2023-0612', 'homologue', 'liste_1', 1, 1, 1900, 2950, 10, 60, 'Rayon D2'],
        ['3400931100552', 'Sérum Salé Isotonique 0,9%', 'Chlorure de sodium', 'Poche perfusion', '500 ml', 'Poche souple', 7, 'medicament', 'AMM-CMR-2020-0211', 'homologue', 'aucun', 0, 1, 550, 950, 25, 150, 'Réserve Solutés'],
        ['3400939999999', 'Sirop Miracle Non Homologué', 'Extrait inconnu', 'Sirop', '200 ml', 'Flacon', 3, 'medicament', null, 'non_homologue', 'aucun', 0, 0, 1000, 2500, 5, 20, 'Zone Litige'],
        ['3401598745120', 'Thermomètre Médical Infrarouge', null, 'Dispositif médical', 'Sans contact', 'Unité', 8, 'parapharmacie', null, 'non_applicable', 'aucun', 0, 0, 8500, 13500, 4, 20, 'Vitrine Parapharmacie'],
    ];
    $insProd = $pdo->prepare(
        'INSERT INTO produits (code_barre, nom_commercial, dci, forme, dosage, conditionnement, categorie_id, type_produit,
          numero_amm, statut_amm, tableau_reglementaire, ordonnance_requise, lnme, prix_achat, prix_vente, seuil_minimal, seuil_maximal, emplacement)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($produits as $pr) {
        $insProd->execute($pr);
    }

    $lotsSeed = [
        [1, 'LOT-COA-26A', 1, 'BL-CENAME-2026-012', date('Y-m-d', strtotime('+140 days')), 45, 1400],
        [1, 'LOT-COA-27B', 2, 'BL-LAB-2026-411', date('Y-m-d', strtotime('+420 days')), 60, 1400],
        [2, 'LOT-PARA-PROCHE', 1, 'BL-CENAME-2026-008', date('Y-m-d', strtotime('+55 days')), 40, 200],
        [2, 'LOT-PARA-LOIN', 1, 'BL-CENAME-2026-089', date('Y-m-d', strtotime('+500 days')), 150, 200],
        [3, 'LOT-EFF-2701', 2, 'BL-LAB-2026-411', date('Y-m-d', strtotime('+320 days')), 35, 1100],
        [4, 'LOT-AUG-2612', 3, 'BL-UBI-2026-209', date('Y-m-d', strtotime('+260 days')), 28, 3800],
        [5, 'LOT-CEF-EXP32', 1, 'BL-CENAME-2026-003', date('Y-m-d', strtotime('+32 days')), 25, 850],
        [5, 'LOT-CEF-PERIME', 2, 'BL-ANCIEN-2024-99', date('Y-m-d', strtotime('-12 days')), 14, 850],
        [6, 'LOT-MORPH-01', 1, 'BL-CENAME-STUP-01', date('Y-m-d', strtotime('+380 days')), 18, 4500],
        [7, 'LOT-DIAZ-09', 3, 'BL-UBI-2026-209', date('Y-m-d', strtotime('+310 days')), 24, 1200],
        [8, 'LOT-MET-FAIBLE', 2, 'BL-LAB-2026-411', date('Y-m-d', strtotime('+290 days')), 8, 1600],
        [9, 'LOT-AML-27', 3, 'BL-UBI-2026-209', date('Y-m-d', strtotime('+400 days')), 22, 1900],
        [12, 'LOT-THERM-01', 2, 'BL-LAB-2026-411', date('Y-m-d', strtotime('+900 days')), 9, 8500],
    ];
    $insLot = $pdo->prepare('INSERT INTO lots (produit_id, numero_lot, fournisseur_id, reference_reception, date_peremption, quantite_initiale, quantite_actuelle, prix_achat_unitaire) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($lotsSeed as $ls) {
        $insLot->execute([$ls[0], $ls[1], $ls[2], $ls[3], $ls[4], $ls[5], $ls[5], $ls[6]]);
        $lotId = (int)$pdo->lastInsertId();
        enregistrerMouvement([
            'type_mouvement' => 'entree_initiale', 'sens' => '+', 'produit_id' => $ls[0], 'lot_id' => $lotId,
            'quantite' => $ls[5], 'stock_lot_avant' => 0, 'stock_lot_apres' => $ls[5], 'prix_unitaire' => $ls[6],
            'utilisateur_id' => 3, 'motif' => 'Stock d\'amorçage initial (' . $ls[3] . ')',
        ]);
    }
    synchroniserQuarantaineLotsPerimes(1);

    $pdo->exec("INSERT INTO clients (code_client, nom_complet, date_naissance, sexe, numero_piece_identite, telephone, adresse, notes_medicales)
                VALUES ('CLI-2026-0001', 'Mme Marie-Claire Atangana', '1984-05-14', 'F', 'CNI-110485920', '+237 699 41 22 10', 'Bastos, Yaoundé', 'Allergie déclarée à la pénicilline.'),
                       ('CLI-2026-0002', 'M. Paulin Mbarga', '1971-11-02', 'M', 'CNI-108923411', '+237 675 18 90 33', 'Mvan, Yaoundé', 'Suivi diabète type 2 (Metformine).')");

    $pdo->exec("INSERT INTO commandes (numero_commande, fournisseur_id, utilisateur_id, date_livraison_prevue, statut, montant_total_estime, notes)
                VALUES ('BC-2026-0001', 1, 3, DATE_ADD(CURDATE(), INTERVAL 2 DAY), 'partiellement_recue', 136500, 'Réapprovisionnement urgent solutés et antidiabétiques')");
    $cmdId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO commande_lignes (commande_id, produit_id, quantite_commandee, quantite_recue, prix_unitaire_estime) VALUES ({$cmdId}, 10, 100, 0, 550), ({$cmdId}, 8, 50, 15, 1600)");

    $pdo->exec("INSERT INTO ventes (numero_facture, client_id, utilisateur_id, sous_total, remise_globale, montant_tva, montant_total_ttc, montant_recu, monnaie_rendue, mode_paiement, numero_ordonnance, nom_prescripteur, ordre_prescripteur, etablissement_prescripteur)
                VALUES ('FAC-DEMO-0001', 2, 2, 9000, 0, 0, 9000, 10000, 1000, 'especes', 'ORD-HCY-2026-778', 'Dr. Alain Fouda', 'ONMC-3109', 'Hôpital Central de Yaoundé')");
    $venteDemoId = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE lots SET quantite_actuelle = quantite_actuelle - 1 WHERE id IN (1, 9)");
    $pdo->exec("INSERT INTO vente_lignes (vente_id, produit_id, lot_id, quantite, prix_unitaire, prix_achat_unitaire, total_ligne) VALUES ({$venteDemoId}, 1, 1, 1, 2200, 1400, 2200), ({$venteDemoId}, 6, 9, 1, 6800, 4500, 6800)");
    enregistrerMouvement(['type_mouvement' => 'sortie_vente', 'sens' => '-', 'produit_id' => 1, 'lot_id' => 1, 'quantite' => 1, 'stock_lot_avant' => 45, 'stock_lot_apres' => 44, 'prix_unitaire' => 2200, 'utilisateur_id' => 2, 'vente_id' => $venteDemoId, 'motif' => 'Vente Facture FAC-DEMO-0001 (FEFO Lot LOT-COA-26A)']);
    enregistrerMouvement(['type_mouvement' => 'sortie_vente', 'sens' => '-', 'produit_id' => 6, 'lot_id' => 9, 'quantite' => 1, 'stock_lot_avant' => 18, 'stock_lot_apres' => 17, 'prix_unitaire' => 6800, 'utilisateur_id' => 2, 'vente_id' => $venteDemoId, 'motif' => 'Vente Facture FAC-DEMO-0001 (FEFO Lot LOT-MORPH-01)']);
    enregistrerOrdonnancier(['vente_id' => $venteDemoId, 'produit_id' => 6, 'lot_id' => 9, 'tableau_reglementaire' => 'tableau_1', 'quantite_delivree' => 1, 'numero_ordonnance' => 'ORD-HCY-2026-778', 'date_ordonnance' => date('Y-m-d'), 'nom_prescripteur' => 'Dr. Alain Fouda', 'qualite_prescripteur' => 'Médecin Anesthésiste-Réanimateur', 'numero_ordre_prescripteur' => 'ONMC-3109', 'etablissement_prescripteur' => 'Hôpital Central de Yaoundé', 'nom_patient' => 'M. Paulin Mbarga', 'piece_identite_patient' => 'CNI-108923411', 'adresse_patient' => 'Mvan, Yaoundé (+237 675 18 90 33)', 'age_patient' => 55, 'utilisateur_id' => 2]);

    auditLog('INSTALLATION_DEMO', 'systeme', 'Initialisation en mode démonstration DPML', null, null, null, 1, 'admin');
    $logs[] = "Base initialisée en mode Démonstration avec 12 produits, 13 lots FEFO, alertes et ordonnancier.";
    return $logs;
}

if ($isCli) {
    $forceReset = in_array('--reset', $argv ?? [], true);
    try {
        $deja = false;
        try {
            $deja = ((int)Database::getConnection(true)->query('SELECT COUNT(*) FROM utilisateurs')->fetchColumn()) > 0;
        } catch (Throwable) {
            $deja = false;
        }
        if ($deja && !$forceReset) {
            echo "[OK] Base PharmaStock prête.\n";
            exit(0);
        }
        foreach (installerModeDemo() as $l) {
            echo " - {$l}\n";
        }
        echo "[SUCCES] Initialisation terminee.\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, "[ERREUR] " . $e->getMessage() . "\n");
        exit(1);
    }
}

// Mode Web : Assistant graphique de première mise en service
session_start();
$dejaPrete = false;
try {
    $dejaPrete = ((int)Database::getConnection(true)->query('SELECT COUNT(*) FROM utilisateurs')->fetchColumn()) > 0;
} catch (Throwable) {
    $dejaPrete = false;
}

// Sécurité : si la base est déjà installée, seul un admin connecté peut rouvrir l'assistant de reconfiguration
$autoriserReconfig = !$dejaPrete || (!empty($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin' && !empty($_GET['reconfig']));

$messageSucces = [];
$messageErreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $autoriserReconfig) {
    $mode = $_POST['mode_installation'] ?? 'production';
    try {
        if ($mode === 'production') {
            $nomOff = trim((string)($_POST['nom_officine'] ?? ''));
            $titul  = trim((string)($_POST['pharmacien_titulaire'] ?? ''));
            $ident  = trim((string)($_POST['admin_identifiant'] ?? ''));
            $mdp    = (string)($_POST['admin_mdp'] ?? '');
            if ($nomOff === '' || $titul === '' || $ident === '' || strlen($mdp) < 6) {
                throw new RuntimeException('Veuillez renseigner le nom de l\'officine, le Pharmacien Titulaire, l\'identifiant et un mot de passe d\'au moins 6 caractères.');
            }
            $messageSucces = installerModeProduction([
                'nom_officine'         => $nomOff,
                'pharmacien_titulaire' => $titul,
                'numero_ordre'         => trim((string)($_POST['numero_ordre'] ?? '')),
                'adresse_officine'     => trim((string)($_POST['adresse_officine'] ?? 'Cameroun')),
                'telephone_officine'   => trim((string)($_POST['telephone_officine'] ?? '')),
                'niu_officine'         => trim((string)($_POST['niu_officine'] ?? '')),
                'admin_identifiant'    => $ident,
                'admin_mdp'            => $mdp,
                'charger_referentiels' => !empty($_POST['charger_referentiels']),
            ]);
        } else {
            $messageSucces = installerModeDemo();
        }
        $_SESSION = [];
        session_destroy();
        $dejaPrete = true;
        $autoriserReconfig = false;
    } catch (Throwable $e) {
        $messageErreur = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Mise en service — PharmaStock</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="auth-page">
    <div class="auth-card" style="max-width:680px;">
        <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid var(--line-200);">
            <div class="brand-logo">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 5v14M5 12h14"/></svg>
            </div>
            <div>
                <h2 style="margin:0;color:var(--ink-900);font-size:17px;font-weight:600;">Assistant de mise en service — PharmaStock v<?= htmlspecialchars(APP_VERSION) ?></h2>
                <div class="text-muted">Configuration initiale du logiciel pour l'officine (Référentiel DPML Cameroun)</div>
            </div>
        </div>

        <?php if ($messageErreur): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($messageErreur) ?></div>
        <?php endif; ?>

        <?php if ($messageSucces): ?>
            <div class="alert alert-success">
                <div>
                    <strong>Logiciel prêt à l'utilisation !</strong>
                    <ul style="margin:6px 0 0;padding-left:18px;">
                        <?php foreach ($messageSucces as $m): ?>
                            <li><?= htmlspecialchars($m) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <a href="login.php" class="btn btn-primary btn-lg btn-block">Se connecter à PharmaStock →</a>

        <?php elseif (!$autoriserReconfig): ?>
            <div class="alert alert-info">PharmaStock est déjà configuré et opérationnel sur ce poste.</div>
            <a href="login.php" class="btn btn-primary btn-lg btn-block">Accéder à l'écran de connexion →</a>

        <?php else: ?>
            <form method="post">
                <div class="form-group">
                    <label>Mode de déploiement souhaité *</label>
                    <select name="mode_installation" id="selMode" class="form-control" onchange="document.getElementById('blocProd').style.display = (this.value === 'production' ? 'block' : 'none');">
                        <option value="production">Mise en production réelle (officine vierge avec vos paramètres)</option>
                        <option value="demo">Mode démonstration / évaluation (catalogue, lots FEFO et ventes d'exemple)</option>
                    </select>
                </div>

                <div id="blocProd" class="section-note">
                    <div style="font-weight:600;margin-bottom:10px;color:var(--ink-900);">Informations légales de l'officine et compte Pharmacien Titulaire</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Nom de la Pharmacie *</label>
                            <input type="text" name="nom_officine" class="form-control" placeholder="Ex: Pharmacie du Soleil">
                        </div>
                        <div class="form-group">
                            <label>Nom du Pharmacien Titulaire *</label>
                            <input type="text" name="pharmacien_titulaire" class="form-control" placeholder="Ex: Dr. Marie Nguema">
                        </div>
                        <div class="form-group">
                            <label>N° Ordre National (ONPC)</label>
                            <input type="text" name="numero_ordre" class="form-control font-mono" placeholder="Ex: ONPC-1520">
                        </div>
                        <div class="form-group">
                            <label>NIU Fiscal</label>
                            <input type="text" name="niu_officine" class="form-control font-mono" placeholder="M...">
                        </div>
                        <div class="form-group">
                            <label>Téléphone Officine</label>
                            <input type="text" name="telephone_officine" class="form-control" placeholder="+237 6...">
                        </div>
                        <div class="form-group">
                            <label>Ville & Adresse</label>
                            <input type="text" name="adresse_officine" class="form-control" placeholder="Quartier, Ville — Cameroun">
                        </div>
                        <div class="form-group">
                            <label>Identifiant Administrateur *</label>
                            <input type="text" name="admin_identifiant" class="form-control font-mono" value="titulaire">
                        </div>
                        <div class="form-group">
                            <label>Mot de passe Administrateur (min. 6 car.) *</label>
                            <input type="password" name="admin_mdp" class="form-control" placeholder="Choisissez un mot de passe fort">
                        </div>
                    </div>
                    <label style="display:flex;align-items:center;gap:6px;margin-top:6px;">
                        <input type="checkbox" name="charger_referentiels" value="1" checked>
                        <span>Pré-charger les familles thérapeutiques et les grossistes agréés (CENAME, Laborex, Ubipharm)</span>
                    </label>
                </div>

                <button type="submit" class="btn btn-primary btn-lg btn-block" onclick="return confirm('Confirmer l\'initialisation de la base de données PharmaStock ?');">
                    Installer et mettre en service PharmaStock
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
