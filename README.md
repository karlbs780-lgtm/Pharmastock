# PharmaStock v1.0 — Gestion de Stock & Conformité DPML pour Officine de Pharmacie

Application web locale (monoposte ou réseau local d'officine, **100 % autonome sans connexion Internet**) développée en **PHP 8 (PDO)** et **MySQL / MariaDB**, livrée avec un **lanceur de bureau Windows** (`PharmaStock.exe`) et un **installateur graphique** (`Setup_PharmaStock_v1.0.exe`).

Elle couvre les exigences fonctionnelles (`EF-01` à `EF-39`), non fonctionnelles (`ENF-01` à `ENF-12`) et les règles de gestion (`RG-01` à `RG-12`) du cahier des charges **PharmaStock — Référentiel DPML / MINSANTE Cameroun**.

---

## Sommaire

1. [Installation rapide (utilisateur final)](#1-installation-rapide-utilisateur-final)
2. [Démarrage pour les développeurs](#2-démarrage-pour-les-développeurs)
3. [Assistant de mise en service](#3-assistant-de-mise-en-service)
4. [Comptes de démonstration](#4-comptes-de-démonstration)
5. [Fonctionnalités & conformité](#5-fonctionnalités--conformité)
6. [Structure du projet](#6-structure-du-projet)
7. [Configuration](#7-configuration)
8. [Sauvegardes & restauration](#8-sauvegardes--restauration)
9. [Sécurité](#9-sécurité)
10. [Recompiler le livrable Windows](#10-recompiler-le-livrable-windows)

---

## 1. Installation rapide (utilisateur final)

**Prérequis :** Windows 10/11 64 bits et **XAMPP** (PHP 8.x + MariaDB/MySQL) installé, par défaut dans `C:\xampp`. Aucune configuration de XAMPP n'est nécessaire : PharmaStock démarre MySQL et le serveur applicatif en arrière-plan.

| Fichier | Usage |
| :--- | :--- |
| [`Livrable/Setup_PharmaStock_v1.0.exe`](Livrable/Setup_PharmaStock_v1.0.exe) | Installateur graphique : déploie le logiciel, configure la liaison PHP/MySQL, crée les raccourcis Bureau / Menu Démarrer puis lance PharmaStock. |
| [`Livrable/PharmaStock_v1.0_Portable.zip`](Livrable/PharmaStock_v1.0_Portable.zip) | Version portable : à décompresser sur un poste disposant de XAMPP, puis lancer `PharmaStock.exe`. |
| `PharmaStock.exe` | Application de bureau : console de contrôle, icône dans la zone de notification, sauvegarde quotidienne automatique, ouverture dans une fenêtre dédiée. |

Procédure détaillée : [`GUIDE_LIVRAISON_ET_INSTALLATION.md`](GUIDE_LIVRAISON_ET_INSTALLATION.md).

## 2. Démarrage pour les développeurs

```powershell
git clone https://github.com/karlbs780-lgtm/Pharmastock.git
cd Pharmastock
```

### Option A — En 1 clic
Double-cliquez sur **`lancer_pharmastock.bat`** : il lance `PharmaStock.exe` s'il est présent, sinon il démarre MySQL (XAMPP) puis le serveur PHP embarqué sur **http://127.0.0.1:8080** avec le routeur de sécurité `router.php`.

### Option B — Serveur PHP manuel
```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8080 router.php
```
Puis ouvrez `http://127.0.0.1:8080/install.php` au premier lancement.

### Option C — Apache XAMPP (`htdocs`)
Copiez le dossier dans `C:\xampp\htdocs\Pharmastock`, démarrez **Apache** et **MySQL** depuis le *XAMPP Control Panel*, puis ouvrez `http://localhost/Pharmastock/install.php`. Le fichier `.htaccess` protège les dossiers internes.

## 3. Assistant de mise en service

Au premier démarrage, `install.php` crée la base `pharmastock_php` à partir de [`database/schema.sql`](database/schema.sql) et propose deux modes :

- **Mise en production réelle** : saisie des coordonnées officielles de la pharmacie, du Pharmacien Titulaire (N° ONPC) et création du compte Administrateur ;
- **Mode démonstration / évaluation** : catalogue pré-rempli, lots FEFO, alertes de péremption et ordonnancier d'exemple.

## 4. Comptes de démonstration

Disponibles uniquement en **mode démonstration** — à ne jamais utiliser en production.

| Rôle | Identifiant | Mot de passe | Périmètre (EF-25 / RG-11) |
| :--- | :--- | :--- | :--- |
| **Pharmacien Titulaire (Admin)** | `admin` | `Admin@2026` | Accès complet : catalogue AMM, paramètres, utilisateurs, sauvegardes, écritures complémentaires |
| **Pharmacien / Vendeur** | `vendeur` | `Vendeur@2026` | Caisse POS FEFO, facturation, retours clients, fiches patients, ordonnancier |
| **Gestionnaire de stock / Magasinier** | `magasinier` | `Stock@2026` | Lots, péremptions, quarantaine, inventaires, commandes BC, réceptions BL & litiges |
| **Autorité de contrôle (DPML)** | `inspecteur` | `Dpml@2026` | Lecture et export de l'ordonnancier, des états réglementaires et du journal d'audit |

## 5. Fonctionnalités & conformité

| Module | Pages | Exigences |
| :--- | :--- | :--- |
| **Catalogue & homologation AMM** — DCI, forme, dosage, code-barres, LNME, ordonnance requise, blocage à la vente des produits non homologués | `produits.php` | EF-01 → EF-05, RG-01 |
| **Lots, FEFO & quarantaine** — sortie automatique du lot à péremption la plus proche, quarantaine automatique des périmés, alertes paramétrables (90 j par défaut) | `lots.php`, `mouvements.php`, `includes/fefo.php` | EF-06 → EF-14, RG-02 → RG-06 |
| **Inventaires physiques** — comptage contradictoire et régularisation des écarts | `inventaires.php` | EF-10 |
| **Approvisionnement** — fournisseurs agréés (dont la CENAME), proposition automatique de réapprovisionnement, bons de commande | `fournisseurs.php`, `commandes.php` | EF-15 → EF-19, RG-07 |
| **Livraisons** — rapprochement BL/BC, livraisons partielles, reliquats, retours et litiges fournisseurs | `livraisons.php` | EF-36 → EF-39, RG-12 |
| **Ordonnancier électronique (10 ans)** — Loi n° 97/019 du 7 août 1997 (Tableaux I à IV), immuable via triggers MySQL + chaînage SHA-256, rectification par écriture complémentaire | `ordonnancier.php` | EF-20 → EF-23, RG-08 → RG-10, ENF-05 |
| **Utilisateurs & rôles** — authentification, droits par profil, journal d'audit | `utilisateurs.php`, `login.php`, `includes/auth.php` | EF-24 → EF-26, ENF-03, ENF-04, RG-11 |
| **Caisse & facturation** — vente rapide compatible lecteur code-barres, factures A4 et tickets 80 mm rattachés aux lots, fiches clients | `ventes.php`, `facture.php`, `clients.php` | EF-31 → EF-34 |
| **Rapports** — tableau de bord, stock valorisé reconstitué à une date passée, états DPML, exports CSV | `index.php`, `rapports.php` | EF-27 → EF-30, EF-35 |
| **Paramètres & sauvegardes** — paramètres de l'officine, sauvegarde / test / restauration SQL | `parametres.php`, `cli_backup.php` | ENF-06 |
| **Aide en ligne** | `aide.php` | — |

## 6. Structure du projet

```
Pharmastock/
├── *.php                     Pages de l'application (un module par fichier)
├── install.php               Assistant de mise en service (création de la base)
├── router.php                Routeur de sécurité du serveur PHP embarqué
├── cli_backup.php            Sauvegarde automatique en ligne de commande
├── assets/                   CSS, JavaScript et icône
├── config/
│   ├── config.php            Constantes de l'application (lit pharmastock.ini)
│   ├── database.php          Connexion PDO + garde d'immuabilité des registres
│   └── pharmastock.ini       Configuration locale du poste
├── database/schema.sql       Schéma MySQL complet (tables, triggers, vues)
├── includes/                 Authentification, FEFO, sauvegardes, helpers, gabarits
├── launcher/                 Sources C# du lanceur et de l'installateur + script de compilation
├── Livrable/                 Installateur Windows et archive portable
├── backups/                  Sauvegardes SQL générées (non versionnées)
├── PharmaStock.exe           Lanceur de bureau compilé
├── lancer_pharmastock.bat    Lancement en 1 clic
└── .htaccess                 Protection Apache des dossiers internes
```

## 7. Configuration

Les paramètres du poste se modifient dans [`config/pharmastock.ini`](config/pharmastock.ini) (Bloc-notes), sans toucher au code :

```ini
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=pharmastock_php
DB_USER=root
DB_PASS=
APP_PORT=8080
SESSION_TIMEOUT=7200
CURRENCY=FCFA
```

Les variables d'environnement `PHARMASTOCK_DB_HOST`, `PHARMASTOCK_DB_PORT`, `PHARMASTOCK_DB_NAME`, `PHARMASTOCK_DB_USER` et `PHARMASTOCK_DB_PASS` sont utilisées si une clé est absente du fichier `.ini`. Fuseau horaire : `Africa/Douala`.

## 8. Sauvegardes & restauration

- **Automatique** : à l'ouverture et à la fermeture de `PharmaStock.exe`, une sauvegarde `.sql` horodatée est créée dans `backups/` (une par jour au minimum, via `cli_backup.php`).
- **Manuelle** : `php cli_backup.php --force`, la console `PharmaStock.exe` (*Sauvegarder la base*) ou le menu **Paramètres et sauvegardes** (Pharmacien Titulaire) — téléchargement sur clé USB, test d'intégrité et restauration en un clic.

Les fichiers de `backups/` contiennent les données de l'officine et sont exclus du dépôt Git.

## 9. Sécurité

- Registres réglementaires (`ordonnancier`, `mouvements_stock`, `journal_audit`) **en ajout seul** : triggers MySQL côté base et refus des `UPDATE` / `DELETE` / `TRUNCATE` dans la couche PDO (`config/database.php`).
- Chaînage cryptographique **SHA-256** des écritures de l'ordonnancier.
- Accès HTTP interdit aux dossiers `config/`, `database/`, `backups/`, `includes/`, `launcher/`, `Livrable/` et aux fichiers `.sql`, `.ini`, `.bat`, `.cs`, `.md`, `.log` (`router.php` et `.htaccess`).
- Expiration de session après 2 h d'inactivité (configurable).
- En production : définissez un mot de passe MySQL dans `pharmastock.ini` et remplacez les comptes de démonstration.

## 10. Recompiler le livrable Windows

Le lanceur et l'installateur sont écrits en C# (.NET Framework 4, WinForms) et compilés avec le `csc.exe` fourni par Windows :

```powershell
powershell -ExecutionPolicy Bypass -File launcher\compiler_livrable.ps1
```

Le script régénère `PharmaStock.exe`, `Livrable/PharmaStock_v1.0_Portable.zip` et `Livrable/Setup_PharmaStock_v1.0.exe`.

---

**Pile technique :** PHP 8 · PDO · MySQL / MariaDB · HTML/CSS/JS · C# WinForms (.NET Framework 4) · Windows 10/11
