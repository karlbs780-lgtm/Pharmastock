# PharmaStock — Application Complète de Gestion de Stock de Pharmacie (PHP 8 & MySQL)

Application web locale (monoposte ou réseau local d'officine, **100 % autonome sans connexion internet**) développée en **PHP 8 (PDO)** et **MySQL / MariaDB**, couvrant l'intégralité des exigences fonctionnelles (`EF-01` à `EF-39`), non fonctionnelles (`ENF-01` à `ENF-12`) et règles de gestion (`RG-01` à `RG-12`) du cahier des charges **PharmaStock — Référentiel DPML / MINSANTE Cameroun**.

## Démarrage rapide (Windows / XAMPP)

### Option 1 — En 1 clic (recommandé)
Double-cliquez sur **`lancer_pharmastock.bat`** :
1. Démarre automatiquement MySQL (`C:\xampp\mysql\bin\mysqld.exe`) s'il n'est pas déjà lancé ;
2. Crée et initialise automatiquement la base `pharmastock_php` via `install.php` ;
3. Démarre le serveur PHP local sur **http://127.0.0.1:8080** et ouvre le navigateur.

### Option 2 — Via Apache XAMPP (`htdocs`)
Copiez ou créez un lien symbolique du dossier `Pharmastock` dans `C:\xampp\htdocs\Pharmastock`, démarrez **Apache** et **MySQL** dans *XAMPP Control Panel*, puis ouvrez `http://localhost/Pharmastock/install.php`.

## Comptes de démonstration préconfigurés

| Rôle dans l'officine | Identifiant | Mot de passe | Périmètre d'accès (EF-25 / RG-11) |
| :--- | :--- | :--- | :--- |
| **Pharmacien Titulaire (Admin)** | `admin` | `Admin@2026` | Accès complet, catalogue AMM/tableaux, paramètres, sauvegardes SQL, écritures complémentaires |
| **Pharmacien / Vendeur** | `vendeur` | `Vendeur@2026` | Caisse POS FEFO, facturation, retours clients, fiches patients, ordonnancier |
| **Gestionnaire de stock / Magasinier** | `magasinier` | `Stock@2026` | Lots, péremptions, quarantaine, inventaires physiques, commandes BC, réceptions BL & litiges |
| **Autorité de contrôle (DPML)** | `inspecteur` | `Dpml@2026` | Lecture et export CSV/impression de l'ordonnancier, des états réglementaires et de l'audit |

## Couverture du Cahier des Charges & Conformité DPML

- **Catalogue & Homologation AMM (`EF-01` à `EF-05`, `RG-01`)** : DCI, forme, dosage, code-barres, LNME, ordonnance requise, statut AMM (blocage automatique à la vente des produits non homologués ou désactivés).
- **Gestion par Lot, Règle FEFO & Quarantaine (`EF-06` à `EF-14`, `RG-02` à `RG-06`)** : Sortie automatique du lot à péremption la plus proche (*First Expired, First Out*), bascule automatique en quarantaine des lots périmés, alertes paramétrables (90 jours par défaut), inventaires physiques contradictoires avec régularisation d'écarts (`EF-10`).
- **Approvisionnement, Commandes & Livraisons (`EF-15` à `EF-19`, `EF-36` à `EF-39`, `RG-07`, `RG-12`)** : Fournisseurs agréés (dont la **CENAME**), proposition automatique de réapprovisionnement sous le seuil minimal, rapprochement BL/BC, gestion des livraisons partielles/reliquats et suivi des retours/litiges fournisseurs.
- **Ordonnancier Électronique 10 ans (`EF-20` à `EF-23`, `RG-08` à `RG-10`, `ENF-05`)** : Conforme à la **Loi n° 97/019 du 7 août 1997** (Tableaux I à IV), protégé contre toute modification ou suppression par **Triggers MySQL** + **chaînage cryptographique SHA-256**, avec rectification uniquement par écriture complémentaire.
- **Facturation Client & Rapports (`EF-27` à `EF-35`, `ENF-06`)** : Caisse rapide compatible lecteur code-barres, factures A4 et tickets 80 mm rattachés aux lots, état du stock valorisé reconstitué à n'importe quelle date passée, sauvegarde et test de restauration SQL intégrés.
