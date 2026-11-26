# PHARMASTOCK v1.0 — Dossier de Livraison & Guide de Déploiement

## 1. Contenu du Livrable (`Livrable/`)

| Fichier / Dossier | Rôle |
| :--- | :--- |
| **`Setup_PharmaStock_v1.0.exe`** | **Installateur graphique Windows 10/11 autonome** : déploie le logiciel, configure automatiquement la liaison PHP/MySQL, crée l'icône sur le Bureau et dans le Menu Démarrer, puis lance PharmaStock. |
| **`PharmaStock_v1.0_Portable.zip`** | **Archive portable complète** : peut être décompressée directement sur n'importe quel poste Windows disposant de XAMPP et lancée via **`PharmaStock.exe`**. |
| **`PharmaStock.exe`** (à la racine) | **Application de bureau Windows** avec console de contrôle, icône dans la zone de notification (System Tray), sauvegarde quotidienne automatique et ouverture en **fenêtre dédiée sans barre d'adresse navigateur**. |

---

## 2. Prérequis sur le poste de l'officine (Windows 10 ou Windows 11)

1. **Système d'exploitation** : Windows 10 ou Windows 11 (64 bits) — aucune connexion Internet n'est requise (`ENF-07`).
2. **Moteur local de base de données** : **XAMPP** (PHP 8.x + MariaDB/MySQL) installé dans `C:\xampp` (ou tout autre emplacement sélectionnable dans l'installateur).
   - *Astuce : il n'est même pas nécessaire d'ouvrir le panneau XAMPP : `PharmaStock.exe` démarre MySQL et le moteur applicatif automatiquement en arrière-plan sans fenêtre noire !*
3. **Matériel optionnel pris en charge nativement** :
   - Lecteur de code-barres USB (émulation clavier directe dans la caisse POS) ;
   - Imprimante A4 standard (factures, bons de commande, états DPML) ou imprimante thermique 80 mm (tickets de caisse).

---

## 3. Procédure d'installation sur un nouveau poste (en 2 minutes)

1. Installez XAMPP (si absent du poste) sans avoir besoin de le configurer.
2. Double-cliquez sur **`Setup_PharmaStock_v1.0.exe`**.
3. Vérifiez le dossier d'installation proposé et laissez cochée l'option *« Créer une icône PharmaStock sur le Bureau Windows »*, puis cliquez sur **Installer PharmaStock sur ce poste**.
4. Au premier démarrage, l'**Assistant de mise en service** s'affiche :
   - Choisissez **Mise en production réelle** pour saisir les coordonnées officielles de votre pharmacie, le nom et N° ONPC du Pharmacien Titulaire, et créer votre identifiant/mot de passe Administrateur ;
   - Ou choisissez **Mode démonstration / évaluation** pour explorer immédiatement le logiciel avec un catalogue pré-rempli, des lots FEFO, des alertes et un ordonnancier de démonstration.

---

## 4. Sauvegarde et Restauration des Données (`ENF-06`)

- **Automatique** : chaque jour à l'ouverture et à la fermeture de `PharmaStock.exe`, une archive `.sql` horodatée est enregistrée dans le dossier `backups/`.
- **Manuelle / Clé USB** : depuis la console `PharmaStock.exe` (*Sauvegarder la base*) ou depuis le menu `Paramètres et sauvegardes` (réservé au Pharmacien Titulaire), vous pouvez télécharger vos sauvegardes sur clé USB, tester leur intégrité ou restaurer l'officine en un clic.
