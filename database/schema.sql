-- =============================================================================
-- PHARMASTOCK — Schéma de Base de Données MySQL / MariaDB
-- Conformité réglementaire : DPML / MINSANTE Cameroun (Lois 90/035 & 97/019)
-- Encodage : utf8mb4
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- 1. Table des paramètres de l'officine (RG-06, RG-11)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS parametres;
CREATE TABLE parametres (
    cle VARCHAR(80) PRIMARY KEY,
    valeur TEXT NOT NULL,
    description VARCHAR(255) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. Table des utilisateurs et rôles (EF-24, EF-25, ENF-03, ENF-04, RG-11)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS utilisateurs;
CREATE TABLE utilisateurs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identifiant VARCHAR(60) NOT NULL UNIQUE,
    nom_complet VARCHAR(120) NOT NULL,
    email VARCHAR(120) NULL,
    telephone VARCHAR(40) NULL,
    mot_de_passe_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'vendeur', 'magasinier', 'inspecteur') NOT NULL DEFAULT 'vendeur',
    numero_ordre VARCHAR(60) NULL COMMENT 'N° Ordre National des Pharmaciens du Cameroun (ONPC)',
    actif TINYINT(1) NOT NULL DEFAULT 1,
    derniere_connexion DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_users_role (role, actif)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. Catégories thérapeutiques / familles de produits
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS categories;
CREATE TABLE categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nom VARCHAR(100) NOT NULL UNIQUE,
    type_produit ENUM('medicament', 'parapharmacie', 'consommable') NOT NULL DEFAULT 'medicament',
    description VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. Catalogue des produits (EF-01 à EF-05, EF-16, EF-20, ENF-01, RG-01)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS produits;
CREATE TABLE produits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code_barre VARCHAR(50) NULL UNIQUE COMMENT 'EAN-13 / CIP / Code interne',
    nom_commercial VARCHAR(160) NOT NULL,
    dci VARCHAR(180) NULL COMMENT 'Dénomination Commune Internationale (LNME)',
    forme VARCHAR(80) NOT NULL COMMENT 'Comprimé, Sirop, Injectable, Gélule, Pommade...',
    dosage VARCHAR(80) NULL COMMENT 'Ex: 500 mg, 250 mg/5 ml',
    conditionnement VARCHAR(80) NULL COMMENT 'Ex: Boîte de 16, Flacon 100 ml',
    categorie_id INT UNSIGNED NULL,
    type_produit ENUM('medicament', 'parapharmacie', 'consommable') NOT NULL DEFAULT 'medicament',
    numero_amm VARCHAR(80) NULL COMMENT 'N° Homologation AMM DPML/MINSANTE',
    statut_amm ENUM('homologue', 'en_attente', 'non_homologue', 'retire', 'non_applicable') NOT NULL DEFAULT 'homologue',
    date_expiration_amm DATE NULL,
    tableau_reglementaire ENUM('aucun', 'liste_1', 'liste_2', 'tableau_1', 'tableau_2', 'tableau_3', 'tableau_4') NOT NULL DEFAULT 'aucun'
        COMMENT 'Loi 97/019 : Tableaux I (Stupéfiants), II (Psychotropes), III, IV (Précurseurs), Listes I & II',
    ordonnance_requise TINYINT(1) NOT NULL DEFAULT 0,
    lnme TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Inscrit sur la Liste Nationale des Médicaments Essentiels',
    prix_achat DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    prix_vente DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    tva_taux DECIMAL(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Exonération TVA médicaments essentiels au Cameroun par défaut',
    seuil_minimal INT UNSIGNED NOT NULL DEFAULT 10,
    seuil_maximal INT UNSIGNED NOT NULL DEFAULT 100,
    emplacement VARCHAR(60) NULL COMMENT 'Rayon / Armoire sécurisée',
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_produits_categorie FOREIGN KEY (categorie_id) REFERENCES categories(id) ON DELETE SET NULL,
    INDEX idx_prod_nom (nom_commercial),
    INDEX idx_prod_dci (dci),
    INDEX idx_prod_code (code_barre),
    INDEX idx_prod_tableau (tableau_reglementaire),
    INDEX idx_prod_actif_amm (actif, statut_amm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Fournisseurs agréés (EF-15, RG-12)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS fournisseurs;
CREATE TABLE fournisseurs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code_fournisseur VARCHAR(30) NOT NULL UNIQUE,
    raison_sociale VARCHAR(150) NOT NULL,
    type_fournisseur ENUM('cename', 'grossiste_repartiteur', 'laboratoire', 'autre_agree') NOT NULL DEFAULT 'grossiste_repartiteur',
    numero_agrement VARCHAR(80) NOT NULL COMMENT 'Agrément DPML / MINSANTE',
    statut_agree TINYINT(1) NOT NULL DEFAULT 1,
    niu VARCHAR(50) NULL COMMENT 'Numéro Identifiant Unique fiscal',
    contact_nom VARCHAR(100) NULL,
    telephone VARCHAR(50) NULL,
    email VARCHAR(120) NULL,
    adresse VARCHAR(255) NULL,
    ville VARCHAR(80) NULL DEFAULT 'Yaoundé',
    delai_livraison_jours INT UNSIGNED NOT NULL DEFAULT 3,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_fourn_agree (statut_agree, actif)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. Commandes fournisseurs (EF-18, EF-19)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS commandes;
CREATE TABLE commandes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero_commande VARCHAR(40) NOT NULL UNIQUE,
    fournisseur_id INT UNSIGNED NOT NULL,
    utilisateur_id INT UNSIGNED NOT NULL,
    date_commande DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_livraison_prevue DATE NULL,
    statut ENUM('brouillon', 'en_cours', 'partiellement_recue', 'recue', 'annulee') NOT NULL DEFAULT 'en_cours',
    montant_total_estime DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_cmd_fournisseur FOREIGN KEY (fournisseur_id) REFERENCES fournisseurs(id),
    CONSTRAINT fk_cmd_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id),
    INDEX idx_cmd_statut (statut, date_commande)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS commande_lignes;
CREATE TABLE commande_lignes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    commande_id INT UNSIGNED NOT NULL,
    produit_id INT UNSIGNED NOT NULL,
    quantite_commandee INT UNSIGNED NOT NULL,
    quantite_recue INT UNSIGNED NOT NULL DEFAULT 0,
    prix_unitaire_estime DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    CONSTRAINT fk_cmdligne_cmd FOREIGN KEY (commande_id) REFERENCES commandes(id) ON DELETE CASCADE,
    CONSTRAINT fk_cmdligne_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    UNIQUE KEY uk_cmd_prod (commande_id, produit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. Livraisons / Réceptions fournisseurs & Litiges (EF-06, EF-36 à EF-39, RG-12)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS livraisons;
CREATE TABLE livraisons (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero_reception VARCHAR(40) NOT NULL UNIQUE,
    numero_bl_fournisseur VARCHAR(80) NOT NULL COMMENT 'Référence Bon de Livraison fournisseur',
    fournisseur_id INT UNSIGNED NOT NULL,
    commande_id INT UNSIGNED NULL,
    utilisateur_id INT UNSIGNED NOT NULL,
    date_reception DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    statut_conformite ENUM('conforme', 'avec_ecarts', 'litige') NOT NULL DEFAULT 'conforme',
    montant_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    observations TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_liv_fournisseur FOREIGN KEY (fournisseur_id) REFERENCES fournisseurs(id),
    CONSTRAINT fk_liv_commande FOREIGN KEY (commande_id) REFERENCES commandes(id) ON DELETE SET NULL,
    CONSTRAINT fk_liv_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id),
    INDEX idx_liv_date (date_reception)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. Lots de produits en stock (EF-08, EF-11 à EF-14, RG-02 à RG-06, RG-12)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS lots;
CREATE TABLE lots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    produit_id INT UNSIGNED NOT NULL,
    numero_lot VARCHAR(80) NOT NULL,
    fournisseur_id INT UNSIGNED NOT NULL,
    livraison_id INT UNSIGNED NULL,
    reference_reception VARCHAR(80) NOT NULL COMMENT 'N° BL ou Réf amorçage initial',
    date_fabrication DATE NULL,
    date_peremption DATE NOT NULL,
    date_entree DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    quantite_initiale INT UNSIGNED NOT NULL,
    quantite_actuelle INT UNSIGNED NOT NULL DEFAULT 0,
    prix_achat_unitaire DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    statut_lot ENUM('disponible', 'quarantaine', 'epuise', 'detruit', 'retourne') NOT NULL DEFAULT 'disponible',
    motif_quarantaine VARCHAR(255) NULL,
    date_quarantaine DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lot_produit FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_lot_fournisseur FOREIGN KEY (fournisseur_id) REFERENCES fournisseurs(id),
    CONSTRAINT fk_lot_livraison FOREIGN KEY (livraison_id) REFERENCES livraisons(id) ON DELETE SET NULL,
    CONSTRAINT chk_lot_quantite_positive CHECK (quantite_actuelle >= 0),
    INDEX idx_lot_fefo (produit_id, statut_lot, date_peremption, quantite_actuelle),
    INDEX idx_lot_peremption (date_peremption, statut_lot),
    INDEX idx_lot_numero (numero_lot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS livraison_lignes;
CREATE TABLE livraison_lignes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    livraison_id INT UNSIGNED NOT NULL,
    produit_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NULL,
    numero_lot VARCHAR(80) NOT NULL,
    date_peremption DATE NOT NULL,
    quantite_attendue INT UNSIGNED NOT NULL DEFAULT 0,
    quantite_recue_conforme INT UNSIGNED NOT NULL DEFAULT 0,
    quantite_refusee INT UNSIGNED NOT NULL DEFAULT 0,
    prix_achat_unitaire DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    ecart_type ENUM('aucun', 'manquant', 'surplus', 'non_commande', 'endommage', 'perime', 'non_conforme') NOT NULL DEFAULT 'aucun',
    motif_ecart VARCHAR(255) NULL,
    CONSTRAINT fk_livligne_liv FOREIGN KEY (livraison_id) REFERENCES livraisons(id) ON DELETE CASCADE,
    CONSTRAINT fk_livligne_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_livligne_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table des litiges et retours fournisseurs (EF-39)
DROP TABLE IF EXISTS litiges_fournisseurs;
CREATE TABLE litiges_fournisseurs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero_litige VARCHAR(40) NOT NULL UNIQUE,
    fournisseur_id INT UNSIGNED NOT NULL,
    livraison_id INT UNSIGNED NULL,
    produit_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NULL,
    numero_lot VARCHAR(80) NOT NULL,
    quantite INT UNSIGNED NOT NULL,
    type_litige ENUM('non_conforme', 'endommage', 'perime_reception', 'manquant', 'erreur_produit', 'rappel_lot') NOT NULL,
    motif_detaille TEXT NOT NULL,
    statut ENUM('ouvert', 'avoir_recu', 'remplace', 'clos') NOT NULL DEFAULT 'ouvert',
    utilisateur_id INT UNSIGNED NOT NULL,
    date_declaration DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_resolution DATETIME NULL,
    CONSTRAINT fk_lit_fourn FOREIGN KEY (fournisseur_id) REFERENCES fournisseurs(id),
    CONSTRAINT fk_lit_liv FOREIGN KEY (livraison_id) REFERENCES livraisons(id) ON DELETE SET NULL,
    CONSTRAINT fk_lit_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_lit_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE SET NULL,
    CONSTRAINT fk_lit_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 9. Clients et Facturation détaillée (EF-31 à EF-35, ENF-10)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS clients;
CREATE TABLE clients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code_client VARCHAR(30) NOT NULL UNIQUE,
    nom_complet VARCHAR(140) NOT NULL,
    date_naissance DATE NULL,
    sexe ENUM('M', 'F', 'Autre') NULL,
    numero_piece_identite VARCHAR(60) NULL COMMENT 'CNI / Passeport / Récépissé (requis stupéfiants)',
    telephone VARCHAR(40) NULL,
    adresse VARCHAR(255) NULL,
    notes_medicales TEXT NULL COMMENT 'Allergies connues / informations confidentielles',
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_client_nom (nom_complet),
    INDEX idx_client_tel (telephone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ventes;
CREATE TABLE ventes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero_facture VARCHAR(40) NOT NULL UNIQUE,
    client_id INT UNSIGNED NULL,
    utilisateur_id INT UNSIGNED NOT NULL,
    date_vente DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sous_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    remise_globale DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    montant_tva DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    montant_total_ttc DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    montant_recu DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    monnaie_rendue DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    mode_paiement ENUM('especes', 'mobile_money', 'carte', 'cheque', 'virement') NOT NULL DEFAULT 'especes',
    reference_paiement VARCHAR(80) NULL,
    numero_ordonnance VARCHAR(80) NULL,
    nom_prescripteur VARCHAR(140) NULL,
    ordre_prescripteur VARCHAR(80) NULL,
    etablissement_prescripteur VARCHAR(140) NULL,
    statut ENUM('validee', 'avoir_partiel', 'annulee_par_retour') NOT NULL DEFAULT 'validee',
    notes TEXT NULL,
    CONSTRAINT fk_vente_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL,
    CONSTRAINT fk_vente_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id),
    INDEX idx_vente_date (date_vente),
    INDEX idx_vente_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS vente_lignes;
CREATE TABLE vente_lignes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vente_id INT UNSIGNED NOT NULL,
    produit_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL COMMENT 'Rattachement obligatoire au lot (EF-34, FEFO)',
    quantite INT UNSIGNED NOT NULL,
    quantite_retournee INT UNSIGNED NOT NULL DEFAULT 0,
    prix_unitaire DECIMAL(12,2) NOT NULL,
    prix_achat_unitaire DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    remise_ligne DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    taux_tva DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    total_ligne DECIMAL(14,2) NOT NULL,
    CONSTRAINT fk_vl_vente FOREIGN KEY (vente_id) REFERENCES ventes(id) ON DELETE CASCADE,
    CONSTRAINT fk_vl_produit FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_vl_lot FOREIGN KEY (lot_id) REFERENCES lots(id),
    INDEX idx_vl_produit (produit_id),
    INDEX idx_vl_lot (lot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 10. Inventaires physiques (EF-10)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS inventaires;
CREATE TABLE inventaires (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code_inventaire VARCHAR(40) NOT NULL UNIQUE,
    libelle VARCHAR(160) NOT NULL,
    utilisateur_creation_id INT UNSIGNED NOT NULL,
    utilisateur_validation_id INT UNSIGNED NULL,
    date_debut DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_validation DATETIME NULL,
    statut ENUM('en_cours', 'valide', 'annule') NOT NULL DEFAULT 'en_cours',
    notes TEXT NULL,
    CONSTRAINT fk_inv_createur FOREIGN KEY (utilisateur_creation_id) REFERENCES utilisateurs(id),
    CONSTRAINT fk_inv_valideur FOREIGN KEY (utilisateur_validation_id) REFERENCES utilisateurs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS inventaire_lignes;
CREATE TABLE inventaire_lignes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inventaire_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL,
    produit_id INT UNSIGNED NOT NULL,
    quantite_theorique INT UNSIGNED NOT NULL,
    quantite_comptee INT UNSIGNED NULL,
    ecart INT GENERATED ALWAYS AS (CAST(quantite_comptee AS SIGNED) - CAST(quantite_theorique AS SIGNED)) STORED,
    motif_ecart VARCHAR(255) NULL,
    CONSTRAINT fk_invl_inv FOREIGN KEY (inventaire_id) REFERENCES inventaires(id) ON DELETE CASCADE,
    CONSTRAINT fk_invl_lot FOREIGN KEY (lot_id) REFERENCES lots(id),
    CONSTRAINT fk_invl_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    UNIQUE KEY uk_inv_lot (inventaire_id, lot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 11. Journal infalsifiable des mouvements de stock (EF-06 à EF-09, ENF-05, RG-09, RG-10)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS mouvements_stock;
CREATE TABLE mouvements_stock (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reference_mouvement VARCHAR(50) NOT NULL UNIQUE,
    date_mouvement DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    type_mouvement ENUM(
        'entree_livraison',
        'entree_initiale',
        'sortie_vente',
        'retour_client',
        'retour_fournisseur',
        'ajustement_positif',
        'ajustement_negatif',
        'mise_quarantaine',
        'sortie_quarantaine',
        'destruction',
        'ecriture_complementaire'
    ) NOT NULL,
    sens ENUM('+', '-', '0') NOT NULL COMMENT '+ entrée, - sortie, 0 changement statut interne',
    produit_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL,
    quantite INT UNSIGNED NOT NULL,
    stock_lot_avant INT UNSIGNED NOT NULL,
    stock_lot_apres INT UNSIGNED NOT NULL,
    prix_unitaire DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    utilisateur_id INT UNSIGNED NOT NULL,
    vente_id INT UNSIGNED NULL,
    livraison_id INT UNSIGNED NULL,
    inventaire_id INT UNSIGNED NULL,
    mouvement_parent_id BIGINT UNSIGNED NULL COMMENT 'Pour écriture complémentaire (RG-09)',
    motif VARCHAR(255) NOT NULL,
    hash_integrite CHAR(64) NOT NULL COMMENT 'Empreinte SHA-256 chaînée anti-altération',
    CONSTRAINT fk_mvt_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_mvt_lot FOREIGN KEY (lot_id) REFERENCES lots(id),
    CONSTRAINT fk_mvt_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id),
    INDEX idx_mvt_date (date_mouvement),
    INDEX idx_mvt_prod_date (produit_id, date_mouvement),
    INDEX idx_mvt_type (type_mouvement)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 12. Ordonnancier électronique des substances réglementées (EF-20 à EF-23, ENF-05, RG-08 à RG-10)
-- Conservation minimale : 10 ans (Loi n° 97/019 du 7 août 1997)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS ordonnancier;
CREATE TABLE ordonnancier (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero_ordre_registre VARCHAR(40) NOT NULL UNIQUE,
    date_delivrance DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    vente_id INT UNSIGNED NULL,
    produit_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL,
    tableau_reglementaire ENUM('liste_1', 'liste_2', 'tableau_1', 'tableau_2', 'tableau_3', 'tableau_4') NOT NULL,
    quantite_delivree INT UNSIGNED NOT NULL,
    numero_ordonnance VARCHAR(80) NOT NULL,
    date_ordonnance DATE NOT NULL,
    nom_prescripteur VARCHAR(140) NOT NULL,
    qualite_prescripteur VARCHAR(100) NOT NULL DEFAULT 'Médecin',
    numero_ordre_prescripteur VARCHAR(80) NOT NULL COMMENT 'N° ONMC / Ordre professionnel',
    etablissement_prescripteur VARCHAR(150) NULL,
    nom_patient VARCHAR(140) NOT NULL,
    piece_identite_patient VARCHAR(80) NOT NULL,
    adresse_patient VARCHAR(255) NOT NULL,
    age_patient INT UNSIGNED NULL,
    nom_porteur VARCHAR(140) NULL COMMENT 'Si différent du patient',
    piece_identite_porteur VARCHAR(80) NULL,
    utilisateur_id INT UNSIGNED NOT NULL COMMENT 'Pharmacien / préposé ayant délivré',
    type_ecriture ENUM('delivrance', 'rectification_complementaire') NOT NULL DEFAULT 'delivrance',
    ecriture_parent_id BIGINT UNSIGNED NULL COMMENT 'Référence si écriture complémentaire (RG-09)',
    justification_rectification VARCHAR(255) NULL,
    date_fin_conservation DATE NOT NULL COMMENT 'Date délivrance + 10 ans minimum (RG-10)',
    hash_integrite CHAR(64) NOT NULL,
    CONSTRAINT fk_ord_vente FOREIGN KEY (vente_id) REFERENCES ventes(id),
    CONSTRAINT fk_ord_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_ord_lot FOREIGN KEY (lot_id) REFERENCES lots(id),
    CONSTRAINT fk_ord_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id),
    INDEX idx_ord_date (date_delivrance),
    INDEX idx_ord_tableau (tableau_reglementaire, date_delivrance)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 13. Journal d'audit des opérations sensibles (EF-26, ENF-04, ENF-05)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS journal_audit;
CREATE TABLE journal_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    date_action DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    utilisateur_id INT UNSIGNED NULL,
    identifiant_saisi VARCHAR(80) NULL,
    role_utilisateur VARCHAR(30) NULL,
    action_code VARCHAR(80) NOT NULL,
    module VARCHAR(50) NOT NULL,
    entite_type VARCHAR(50) NULL,
    entite_id VARCHAR(50) NULL,
    description TEXT NOT NULL,
    donnees_json LONGTEXT NULL,
    adresse_ip VARCHAR(45) NULL,
    CONSTRAINT fk_audit_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id),
    INDEX idx_audit_date (date_action),
    INDEX idx_audit_module (module, action_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- PROTECTION D'INTÉGRITÉ ET D'INFALSIFIABILITÉ (ENF-05, RG-03, RG-09)
-- Assurée par :
-- 1. Chaînage cryptographique SHA-256 (`hash_integrite`) sur `ordonnancier` et `mouvements_stock`
-- 2. Verrouillage au niveau du connecteur PDO (`PharmaStockPDO`) interdisant tout UPDATE/DELETE/TRUNCATE
--    sur `ordonnancier`, `mouvements_stock` et `journal_audit` (compatible avec toutes installations XAMPP).
-- =============================================================================

SET FOREIGN_KEY_CHECKS = 1;
