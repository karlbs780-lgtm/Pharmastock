<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

/**
 * RG-05 & EF-14 : Tout lot dont la date de péremption est dépassée est automatiquement
 * bloqué à la vente et basculé en quarantaine avec traçabilité complète.
 */
function synchroniserQuarantaineLotsPerimes(?int $userId = null): int
{
    $pdo = db();
    $stmt = $pdo->query(
        "SELECT id, produit_id, numero_lot, quantite_actuelle, prix_achat_unitaire
         FROM lots
         WHERE statut_lot = 'disponible' AND date_peremption < CURDATE()"
    );
    $perimes = $stmt->fetchAll();
    if (!$perimes) {
        return 0;
    }

    if ($userId === null) {
        $userId = (int)($pdo->query("SELECT id FROM utilisateurs ORDER BY FIELD(role, 'admin', 'magasinier', 'vendeur') LIMIT 1")->fetchColumn() ?: 1);
    }

    $count = 0;
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $upd = $pdo->prepare(
            "UPDATE lots
             SET statut_lot = 'quarantaine',
                 motif_quarantaine = 'Péremption dépassée — bascule automatique en quarantaine (RG-05)',
                 date_quarantaine = NOW()
             WHERE id = :id"
        );

        foreach ($perimes as $lot) {
            $upd->execute([':id' => $lot['id']]);
            enregistrerMouvement([
                'type_mouvement'  => 'mise_quarantaine',
                'sens'            => '0',
                'produit_id'      => (int)$lot['produit_id'],
                'lot_id'          => (int)$lot['id'],
                'quantite'        => (int)$lot['quantite_actuelle'],
                'stock_lot_avant' => (int)$lot['quantite_actuelle'],
                'stock_lot_apres' => (int)$lot['quantite_actuelle'],
                'prix_unitaire'   => (float)$lot['prix_achat_unitaire'],
                'utilisateur_id'  => $userId,
                'motif'           => 'Bascule automatique en quarantaine — Lot ' . $lot['numero_lot'] . ' périmé (RG-05)',
            ]);
            $count++;
        }

        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    return $count;
}

/**
 * EF-12 & RG-04 : Récupère les lots vendables triés selon la règle FEFO
 * (First Expired, First Out — le lot à péremption la plus proche sort en premier)
 */
function getLotsFefoDisponibles(int $produitId, bool $lockForUpdate = false): array
{
    $sql = "SELECT l.*, f.raison_sociale AS fournisseur_nom
            FROM lots l
            JOIN fournisseurs f ON f.id = l.fournisseur_id
            WHERE l.produit_id = :pid
              AND l.statut_lot = 'disponible'
              AND l.quantite_actuelle > 0
              AND l.date_peremption >= CURDATE()
            ORDER BY l.date_peremption ASC, l.id ASC"
            . ($lockForUpdate ? ' FOR UPDATE' : '');

    $stmt = db()->prepare($sql);
    $stmt->execute([':pid' => $produitId]);
    return $stmt->fetchAll();
}

/**
 * Calcule l'allocation exacte des lots en FEFO pour une quantité demandée.
 * Vérifie RG-01 (produit actif et AMM valide) et RG-03 (stock jamais négatif).
 *
 * @return array<int, array{lot: array, quantite_allouee: int}>
 */
function allouerQuantiteFefo(int $produitId, int $quantiteDemandee, bool $lockForUpdate = false): array
{
    if ($quantiteDemandee <= 0) {
        throw new InvalidArgumentException('La quantité demandée doit être supérieure à zéro.');
    }

    $stmtProd = db()->prepare('SELECT * FROM produits WHERE id = :id');
    $stmtProd->execute([':id' => $produitId]);
    $produit = $stmtProd->fetch();

    if (!$produit) {
        throw new RuntimeException('Produit introuvable.');
    }
    if ((int)$produit['actif'] !== 1) {
        throw new RuntimeException('RG-01 : Le produit "' . $produit['nom_commercial'] . '" est désactivé et ne peut être vendu.');
    }
    if (!in_array($produit['statut_amm'], ['homologue', 'non_applicable'], true)) {
        throw new RuntimeException(
            'RG-01 : Vente bloquée pour "' . $produit['nom_commercial'] . '" — Statut AMM non valide (' . labelStatutAmm($produit['statut_amm']) . ').'
        );
    }

    $lots = getLotsFefoDisponibles($produitId, $lockForUpdate);
    $stockDispo = array_sum(array_map(static fn(array $l): int => (int)$l['quantite_actuelle'], $lots));

    if ($stockDispo < $quantiteDemandee) {
        throw new RuntimeException(
            sprintf(
                'RG-03 : Stock disponible non périmé insuffisant pour "%s" (demandé : %d, disponible vendable : %d).',
                $produit['nom_commercial'],
                $quantiteDemandee,
                $stockDispo
            )
        );
    }

    $reste = $quantiteDemandee;
    $allocations = [];

    foreach ($lots as $lot) {
        if ($reste <= 0) {
            break;
        }
        $qteLot = (int)$lot['quantite_actuelle'];
        $prise = min($reste, $qteLot);
        $allocations[] = [
            'lot'              => $lot,
            'quantite_allouee' => $prise,
        ];
        $reste -= $prise;
    }

    return $allocations;
}

/**
 * Indicateurs globaux en temps réel pour le bandeau d'alertes et le tableau de bord
 */
function getIndicateursGlobaux(): array
{
    $pdo = db();
    $seuilJoursPeremption = max(1, (int)getParametre('seuil_alerte_peremption_jours', '90'));

    // Produits actifs sous le seuil minimal (RG-07)
    $sqlRupture = "
        SELECT COUNT(*) FROM (
            SELECT p.id, p.seuil_minimal,
                   COALESCE(SUM(CASE WHEN l.statut_lot = 'disponible' AND l.date_peremption >= CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_dispo
            FROM produits p
            LEFT JOIN lots l ON l.produit_id = p.id
            WHERE p.actif = 1
            GROUP BY p.id, p.seuil_minimal
            HAVING stock_dispo <= p.seuil_minimal
        ) AS sous_seuil";
    $nbSousSeuil = (int)$pdo->query($sqlRupture)->fetchColumn();

    // Lots proches de la péremption (RG-06)
    $stmtProche = $pdo->prepare(
        "SELECT COUNT(*) FROM lots
         WHERE statut_lot = 'disponible'
           AND quantite_actuelle > 0
           AND date_peremption >= CURDATE()
           AND date_peremption <= DATE_ADD(CURDATE(), INTERVAL :jours DAY)"
    );
    $stmtProche->execute([':jours' => $seuilJoursPeremption]);
    $nbProchesPeremption = (int)$stmtProche->fetchColumn();

    // Lots en quarantaine ou périmés avec stock > 0 (RG-05)
    $nbQuarantaine = (int)$pdo->query(
        "SELECT COUNT(*) FROM lots
         WHERE quantite_actuelle > 0
           AND (statut_lot = 'quarantaine' OR date_peremption < CURDATE())"
    )->fetchColumn();

    // Chiffre d'affaires du jour
    $caJour = (float)$pdo->query(
        "SELECT COALESCE(SUM(montant_total_ttc), 0) FROM ventes
         WHERE DATE(date_vente) = CURDATE() AND statut != 'annulee_par_retour'"
    )->fetchColumn();

    // Valorisation totale du stock disponible (prix achat)
    $valeurStockAchat = (float)$pdo->query(
        "SELECT COALESCE(SUM(quantite_actuelle * prix_achat_unitaire), 0)
         FROM lots
         WHERE statut_lot = 'disponible' AND date_peremption >= CURDATE()"
    )->fetchColumn();

    // Commandes en attente de livraison
    $nbCommandesEnCours = (int)$pdo->query(
        "SELECT COUNT(*) FROM commandes WHERE statut IN ('en_cours', 'partiellement_recue')"
    )->fetchColumn();

    return [
        'seuil_jours_peremption' => $seuilJoursPeremption,
        'nb_sous_seuil'          => $nbSousSeuil,
        'nb_proches_peremption'  => $nbProchesPeremption,
        'nb_quarantaine'         => $nbQuarantaine,
        'ca_jour'                => $caJour,
        'valeur_stock_achat'     => $valeurStockAchat,
        'nb_commandes_en_cours'  => $nbCommandesEnCours,
    ];
}
