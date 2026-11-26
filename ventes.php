<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'vendeur']);

$pdo = db();
$userId = (int)currentUser()['id'];

// Validation et enregistrement atomique d'une vente (EF-07, EF-21, EF-31, EF-34, ENF-02, RG-01 à RG-08)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'valider_vente') {
    verifyCsrf();

    $panierJson    = (string)($_POST['panier_json'] ?? '[]');
    $items         = json_decode($panierJson, true);
    $clientId      = !empty($_POST['client_id']) ? (int)$_POST['client_id'] : null;
    $remiseGlobale = max(0, (float)($_POST['remise_globale'] ?? 0));
    $modePaiement  = $_POST['mode_paiement'] ?? 'especes';
    $refPaiement   = trim((string)($_POST['reference_paiement'] ?? '')) ?: null;
    $montantRecu   = max(0, (float)($_POST['montant_recu'] ?? 0));
    $notes         = trim((string)($_POST['notes'] ?? '')) ?: null;

    // Champs ordonnance / ordonnancier (RG-08)
    $numOrdonnance   = trim((string)($_POST['numero_ordonnance'] ?? ''));
    $dateOrdonnance  = !empty($_POST['date_ordonnance']) ? $_POST['date_ordonnance'] : date('Y-m-d');
    $nomPrescripteur = trim((string)($_POST['nom_prescripteur'] ?? ''));
    $ordrePresc      = trim((string)($_POST['numero_ordre_prescripteur'] ?? ''));
    $qualitePresc    = trim((string)($_POST['qualite_prescripteur'] ?? 'Médecin'));
    $etabPresc       = trim((string)($_POST['etablissement_prescripteur'] ?? '')) ?: null;
    $nomPatient      = trim((string)($_POST['nom_patient'] ?? ''));
    $cniPatient      = trim((string)($_POST['piece_identite_patient'] ?? ''));
    $adrPatient      = trim((string)($_POST['adresse_patient'] ?? ''));
    $agePatient      = !empty($_POST['age_patient']) ? (int)$_POST['age_patient'] : null;

    if (!is_array($items) || count($items) === 0) {
        setFlash('danger', 'Le panier de vente est vide.');
        header('Location: ventes.php');
        exit;
    }

    // Regrouper les quantités par produit_id
    $demandesParProduit = [];
    foreach ($items as $it) {
        $pid = (int)($it['produit_id'] ?? 0);
        $qte = (int)($it['quantite'] ?? 0);
        $remise = max(0, (float)($it['remise_ligne'] ?? 0));
        if ($pid > 0 && $qte > 0) {
            if (!isset($demandesParProduit[$pid])) {
                $demandesParProduit[$pid] = ['qte' => 0, 'remise' => 0.0];
            }
            $demandesParProduit[$pid]['qte'] += $qte;
            $demandesParProduit[$pid]['remise'] += $remise;
        }
    }

    if (!$demandesParProduit) {
        setFlash('danger', 'Aucune ligne valide dans le panier.');
        header('Location: ventes.php');
        exit;
    }

    $pdo->beginTransaction();
    try {
        // Assurer que les lots périmés sont bien bloqués avant d'allouer (RG-05)
        synchroniserQuarantaineLotsPerimes($userId);

        $lignesPretes = [];
        $sousTotal = 0.0;
        $montantTva = 0.0;
        $contientSubstanceReglementee = false;
        $contientOrdonnanceSimple = false;

        $stProd = $pdo->prepare('SELECT * FROM produits WHERE id = :id');

        foreach ($demandesParProduit as $pid => $info) {
            $stProd->execute([':id' => $pid]);
            $prod = $stProd->fetch();
            if (!$prod) {
                throw new RuntimeException('Produit ID #' . $pid . ' introuvable.');
            }

            if (estSubstanceOrdonnancier($prod['tableau_reglementaire'])) {
                $contientSubstanceReglementee = true;
            }
            if ((int)$prod['ordonnance_requise'] === 1) {
                $contientOrdonnanceSimple = true;
            }

            // Allocation FEFO avec verrouillage pessimiste FOR UPDATE (RG-01, RG-03, RG-04)
            $allocations = allouerQuantiteFefo($pid, $info['qte'], true);
            $remiseRestante = $info['remise'];

            foreach ($allocations as $idx => $alloc) {
                $lot = $alloc['lot'];
                $qteLot = $alloc['quantite_allouee'];
                $pu = (float)$prod['prix_vente'];
                $tvaTaux = (float)$prod['tva_taux'];
                $remiseLot = ($idx === 0) ? min($remiseRestante, $pu * $qteLot) : 0.0;
                $totalLigne = max(0, ($pu * $qteLot) - $remiseLot);

                $sousTotal += $totalLigne;
                if ($tvaTaux > 0) {
                    $montantTva += $totalLigne * ($tvaTaux / (100 + $tvaTaux));
                }

                $lignesPretes[] = [
                    'produit'      => $prod,
                    'lot'          => $lot,
                    'quantite'     => $qteLot,
                    'pu'           => $pu,
                    'pa'           => (float)$lot['prix_achat_unitaire'],
                    'remise_ligne' => $remiseLot,
                    'tva_taux'     => $tvaTaux,
                    'total_ligne'  => $totalLigne,
                ];
            }
        }

        // Contrôle strict RG-08 / Loi 97-019 pour les stupéfiants et psychotropes
        if ($contientSubstanceReglementee) {
            if ($numOrdonnance === '' || $nomPrescripteur === '' || $ordrePresc === '' || $nomPatient === '' || $cniPatient === '' || $adrPatient === '') {
                throw new RuntimeException(
                    'RG-08 / Loi n° 97/019 : Délivrance refusée — La vente contient une substance réglementée (Tableau I à IV). '
                    . 'Veuillez renseigner obligatoirement le N° d\'ordonnance, le prescripteur (nom + N° ONMC) et le patient (nom, CNI, adresse) pour l\'Ordonnancier.'
                );
            }
        } elseif ($contientOrdonnanceSimple && ($numOrdonnance === '' || $nomPrescripteur === '')) {
            throw new RuntimeException('EF-05 : Ce panier contient un médicament soumis à ordonnance. Veuillez saisir la référence d\'ordonnance et le nom du prescripteur.');
        }

        $totalTtc = max(0, $sousTotal - $remiseGlobale);
        if ($montantRecu < $totalTtc) {
            $montantRecu = $totalTtc;
        }
        $monnaie = max(0, $montantRecu - $totalTtc);

        $numFacture = genererReference('FAC', 'ventes', 'numero_facture');
        $insVente = $pdo->prepare(
            'INSERT INTO ventes
             (numero_facture, client_id, utilisateur_id, sous_total, remise_globale, montant_tva, montant_total_ttc,
              montant_recu, monnaie_rendue, mode_paiement, reference_paiement, numero_ordonnance,
              nom_prescripteur, ordre_prescripteur, etablissement_prescripteur, notes)
             VALUES
             (:num, :cid, :uid, :st, :rem, :tva, :ttc, :recu, :monnaie, :mode, :refp, :num_ord, :presc, :ordre, :etab, :notes)'
        );
        $insVente->execute([
            ':num'     => $numFacture,
            ':cid'     => $clientId,
            ':uid'     => $userId,
            ':st'      => $sousTotal,
            ':rem'     => $remiseGlobale,
            ':tva'     => $montantTva,
            ':ttc'     => $totalTtc,
            ':recu'    => $montantRecu,
            ':monnaie' => $monnaie,
            ':mode'    => $modePaiement,
            ':refp'    => $refPaiement,
            ':num_ord' => $numOrdonnance ?: null,
            ':presc'   => $nomPrescripteur ?: null,
            ':ordre'   => $ordrePresc ?: null,
            ':etab'    => $etabPresc,
            ':notes'   => $notes,
        ]);
        $venteId = (int)$pdo->lastInsertId();

        $insLigne = $pdo->prepare(
            'INSERT INTO vente_lignes
             (vente_id, produit_id, lot_id, quantite, prix_unitaire, prix_achat_unitaire, remise_ligne, taux_tva, total_ligne)
             VALUES (:vid, :pid, :lid, :qte, :pu, :pa, :rem, :tva, :tot)'
        );
        $updLot = $pdo->prepare('UPDATE lots SET quantite_actuelle = :q, statut_lot = :st WHERE id = :id');

        foreach ($lignesPretes as $lp) {
            $lotId = (int)$lp['lot']['id'];
            $avant = (int)$lp['lot']['quantite_actuelle'];
            $apres = $avant - $lp['quantite'];
            if ($apres < 0) {
                throw new RuntimeException('RG-03 : Conflit concurrentiel sur le lot ' . $lp['lot']['numero_lot']);
            }
            $statutLot = ($apres === 0) ? 'epuise' : 'disponible';

            $updLot->execute([':q' => $apres, ':st' => $statutLot, ':id' => $lotId]);

            $insLigne->execute([
                ':vid' => $venteId,
                ':pid' => (int)$lp['produit']['id'],
                ':lid' => $lotId,
                ':qte' => $lp['quantite'],
                ':pu'  => $lp['pu'],
                ':pa'  => $lp['pa'],
                ':rem' => $lp['remise_ligne'],
                ':tva' => $lp['tva_taux'],
                ':tot' => $lp['total_ligne'],
            ]);

            enregistrerMouvement([
                'type_mouvement'  => 'sortie_vente',
                'sens'            => '-',
                'produit_id'      => (int)$lp['produit']['id'],
                'lot_id'          => $lotId,
                'quantite'        => $lp['quantite'],
                'stock_lot_avant' => $avant,
                'stock_lot_apres' => $apres,
                'prix_unitaire'   => $lp['pu'],
                'utilisateur_id'  => $userId,
                'vente_id'        => $venteId,
                'motif'           => 'Vente Facture ' . $numFacture . ' (FEFO Lot ' . $lp['lot']['numero_lot'] . ')',
            ]);

            // Consignation automatique dans l'Ordonnancier électronique (EF-21, RG-08, RG-10)
            if (estSubstanceOrdonnancier($lp['produit']['tableau_reglementaire'])) {
                enregistrerOrdonnancier([
                    'vente_id'                   => $venteId,
                    'produit_id'                 => (int)$lp['produit']['id'],
                    'lot_id'                     => $lotId,
                    'tableau_reglementaire'      => $lp['produit']['tableau_reglementaire'],
                    'quantite_delivree'          => $lp['quantite'],
                    'numero_ordonnance'          => $numOrdonnance,
                    'date_ordonnance'            => $dateOrdonnance,
                    'nom_prescripteur'           => $nomPrescripteur,
                    'qualite_prescripteur'       => $qualitePresc,
                    'numero_ordre_prescripteur'  => $ordrePresc,
                    'etablissement_prescripteur' => $etabPresc,
                    'nom_patient'                => $nomPatient,
                    'piece_identite_patient'     => $cniPatient,
                    'adresse_patient'            => $adrPatient,
                    'age_patient'                => $agePatient,
                    'utilisateur_id'             => $userId,
                ]);
            }
        }

        auditLog('VALIDATION_VENTE', 'facturation', 'Facture ' . $numFacture . ' validée (' . formatFCFA($totalTtc) . ')', 'vente', $venteId);
        $pdo->commit();
        setFlash('success', 'Vente ' . $numFacture . ' validée avec succès ! Les lots ont été décrémentés selon la règle FEFO.');
        header('Location: facture.php?id=' . $venteId);
        exit;
    } catch (Throwable $e) {
        $pdo->rollBack();
        setFlash('danger', $e->getMessage());
        header('Location: ventes.php');
        exit;
    }
}

// Charger le catalogue complet avec stock vendable et 1er lot FEFO pour recherche instantanée (< 50 ms côté client — ENF-01 / ENF-08)
$cataloguePos = $pdo->query(
    "SELECT p.id, p.code_barre, p.nom_commercial, p.dci, p.forme, p.dosage, p.prix_vente,
            p.statut_amm, p.tableau_reglementaire, p.ordonnance_requise, p.actif,
            COALESCE(SUM(CASE WHEN l.statut_lot = 'disponible' AND l.date_peremption >= CURDATE() THEN l.quantite_actuelle ELSE 0 END), 0) AS stock_dispo,
            (SELECT CONCAT(l2.numero_lot, ' (Exp ', DATE_FORMAT(l2.date_peremption, '%d/%m/%Y'), ')')
             FROM lots l2
             WHERE l2.produit_id = p.id AND l2.statut_lot = 'disponible' AND l2.quantite_actuelle > 0 AND l2.date_peremption >= CURDATE()
             ORDER BY l2.date_peremption ASC, l2.id ASC LIMIT 1) AS lot_fefo_info
     FROM produits p
     LEFT JOIN lots l ON l.produit_id = p.id
     WHERE p.actif = 1
     GROUP BY p.id
     ORDER BY p.nom_commercial ASC"
)->fetchAll();

$clients = $pdo->query('SELECT id, code_client, nom_complet, telephone, numero_piece_identite, adresse FROM clients WHERE actif = 1 ORDER BY nom_complet ASC')->fetchAll();

$pageTitle = 'Caisse & Délivrance Pharmaceutique (FEFO)';
$pageSubtitle = 'Scan code-barres ou recherche DCI • Allocation automatique FEFO • Ordonnancier intégré (EF-31 / EF-34 / RG-04 / RG-08)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="grid-pos">
    <!-- Colonne gauche : Recherche catalogue & sélection rapide -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Recherche produit / lecture code-barres</h2>
            <span class="badge badge-neutral">Allocation FEFO active</span>
        </div>
        <div class="card-body">
            <div class="form-group">
                <input type="text" id="posSearch" class="form-control" autofocus
                    placeholder="Scannez un code-barres ou saisissez un nom commercial / une DCI..."
                    oninput="filtrerCataloguePos()" onkeydown="gererScanCodeBarre(event)">
            </div>

            <div class="table-responsive" style="max-height:540px;overflow-y:auto;">
                <table class="table" id="posTableProduits">
                    <thead>
                        <tr>
                            <th>Produit & DCI</th>
                            <th>1er Lot FEFO</th>
                            <th class="text-right">Dispo</th>
                            <th class="text-right">Prix TTC</th>
                            <th class="text-right">Ajout</th>
                        </tr>
                    </thead>
                    <tbody id="posCatalogueBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Colonne droite : Panier, Ordonnancier & Encaissement -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Panier de délivrance et facturation</h2>
            <button type="button" class="btn btn-outline btn-sm" onclick="viderPanier()">Vider</button>
        </div>
        <form method="post" id="formVente" onsubmit="return preparerSoumissionVente()">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="valider_vente">
            <input type="hidden" name="panier_json" id="panier_json" value="[]">

            <div class="card-body">
                <div class="table-responsive" style="margin-bottom:14px;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Désignation (FEFO)</th>
                                <th style="width:78px;" class="text-right">Qté</th>
                                <th style="width:95px;" class="text-right">Remise</th>
                                <th class="text-right">Total</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="panierBody">
                            <tr><td colspan="5" class="text-center text-muted">Sélectionnez ou scannez un produit pour commencer.</td></tr>
                        </tbody>
                    </table>
                </div>

                <!-- Section Ordonnance / Ordonnancier réglementaire sobre -->
                <div id="blocOrdonnance" class="section-note" style="display:none;border-left:3px solid var(--ink-700);">
                    <div style="font-weight:600;color:var(--ink-900);margin-bottom:8px;" id="titreBlocOrdonnance">
                        Justification d'ordonnance médicale requise (EF-05)
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>N° Ordonnance *</label>
                            <input type="text" name="numero_ordonnance" id="inp_num_ordo" class="form-control" placeholder="Ex: ORD-2026-441">
                        </div>
                        <div class="form-group">
                            <label>Date de prescription *</label>
                            <input type="date" name="date_ordonnance" class="form-control" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="form-group">
                            <label>Nom du Médecin prescripteur *</label>
                            <input type="text" name="nom_prescripteur" id="inp_prescripteur" class="form-control" placeholder="Dr. ...">
                        </div>
                    </div>

                    <!-- Champs supplémentaires obligatoires Loi 97/019 (Tableaux I à IV) -->
                    <div id="blocStupefiants" style="display:none;margin-top:8px;padding-top:10px;border-top:1px solid var(--line-300);">
                        <div style="font-weight:600;color:var(--status-danger);font-size:12px;margin-bottom:8px;">
                            Inscription obligatoire à l'Ordonnancier (Loi n° 97/019 — Conservation 10 ans, RG-08)
                        </div>
                        <div class="form-grid">
                            <div class="form-group">
                                <label>N° Ordre du Prescripteur (ONMC) *</label>
                                <input type="text" name="numero_ordre_prescripteur" id="inp_ordre_presc" class="form-control" placeholder="Ex: ONMC-4821">
                            </div>
                            <div class="form-group">
                                <label>Formation sanitaire / Hôpital</label>
                                <input type="text" name="etablissement_prescripteur" class="form-control" placeholder="Ex: Hôpital Central Yaoundé">
                            </div>
                            <div class="form-group">
                                <label>Nom complet du Patient *</label>
                                <input type="text" name="nom_patient" id="inp_nom_patient" class="form-control">
                            </div>
                            <div class="form-group">
                                <label>N° CNI / Pièce d'identité Patient *</label>
                                <input type="text" name="piece_identite_patient" id="inp_cni_patient" class="form-control" placeholder="CNI N°...">
                            </div>
                            <div class="form-group">
                                <label>Adresse & Téléphone du Patient *</label>
                                <input type="text" name="adresse_patient" id="inp_adr_patient" class="form-control" placeholder="Quartier, Ville, Tél">
                            </div>
                            <div class="form-group">
                                <label>Âge du Patient</label>
                                <input type="number" min="0" max="130" name="age_patient" class="form-control">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Sélection client & Paiement -->
                <div class="form-grid">
                    <div class="form-group">
                        <label>Client rattaché (EF-33)</label>
                        <select name="client_id" id="selectClient" class="form-control" onchange="preremplirPatientDepuisClient()">
                            <option value="">— Client comptoir (anonyme) —</option>
                            <?php foreach ($clients as $cl): ?>
                                <option value="<?= (int)$cl['id'] ?>"
                                    data-nom="<?= e($cl['nom_complet']) ?>"
                                    data-cni="<?= e($cl['numero_piece_identite'] ?? '') ?>"
                                    data-adr="<?= e(($cl['adresse'] ?? '') . ($cl['telephone'] ? ' / ' . $cl['telephone'] : '')) ?>">
                                    <?= e($cl['nom_complet']) ?> <?= $cl['telephone'] ? '(' . e($cl['telephone']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Mode de règlement</label>
                        <select name="mode_paiement" class="form-control">
                            <option value="especes">Espèces (FCFA)</option>
                            <option value="mobile_money">Mobile Money (MTN / Orange)</option>
                            <option value="carte">Carte bancaire</option>
                            <option value="virement">Virement / Chèque</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Remise globale (FCFA)</label>
                        <input type="number" min="0" step="50" name="remise_globale" id="inp_remise_globale" value="0" class="form-control text-right" oninput="rafraichirPanier()">
                    </div>
                    <div class="form-group">
                        <label>Montant reçu du client (FCFA)</label>
                        <input type="number" min="0" step="50" name="montant_recu" id="inp_montant_recu" value="0" class="form-control text-right" oninput="calculerMonnaie()">
                    </div>
                </div>

                <div class="invoice-summary-box">
                    <div style="display:flex;justify-content:space-between;font-size:12.5px;color:var(--ink-600);">
                        <span>Sous-total articles :</span>
                        <span id="aff_sous_total">0 FCFA</span>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:baseline;margin-top:6px;padding-top:6px;border-top:1px solid var(--line-200);">
                        <span style="font-weight:600;font-size:14px;color:var(--ink-900);">NET À PAYER TTC :</span>
                        <span id="aff_net_payer" style="font-size:19px;font-weight:700;color:var(--ink-900);">0 FCFA</span>
                    </div>
                    <div style="display:flex;justify-content:space-between;font-size:12px;margin-top:4px;color:var(--ink-600);">
                        <span>Monnaie à rendre :</span>
                        <strong id="aff_monnaie" style="color:var(--ink-900);">0 FCFA</strong>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg btn-block" id="btnValiderVente" disabled>
                    Valider la vente et éditer la facture
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const CATALOGUE_POS = <?= json_encode($cataloguePos, JSON_UNESCAPED_UNICODE) ?>;
let panier = [];

function estTabOrdonnancier(tab) {
    return ['tableau_1', 'tableau_2', 'tableau_3', 'tableau_4'].includes(tab);
}

function filtrerCataloguePos() {
    const q = (document.getElementById('posSearch').value || '').trim().toLowerCase();
    const tbody = document.getElementById('posCatalogueBody');
    let html = '';
    let count = 0;

    for (const p of CATALOGUE_POS) {
        if (q !== '') {
            const hay = ((p.nom_commercial || '') + ' ' + (p.dci || '') + ' ' + (p.code_barre || '')).toLowerCase();
            if (!hay.includes(q)) continue;
        }
        count++;
        if (count > 80) break;

        const ammOk = (p.statut_amm === 'homologue' || p.statut_amm === 'non_applicable');
        const dispo = parseInt(p.stock_dispo, 10) || 0;
        const vendable = ammOk && dispo > 0;

        let badgeReg = '';
        if (estTabOrdonnancier(p.tableau_reglementaire)) {
            badgeReg = '<span class="badge badge-danger">Ordonnancier (' + p.tableau_reglementaire.replace('_', ' ').toUpperCase() + ')</span>';
        } else if (parseInt(p.ordonnance_requise, 10) === 1) {
            badgeReg = '<span class="badge badge-warning">Ordonnance</span>';
        }

        html += `<tr>
            <td>
                <strong>${escapeHtml(p.nom_commercial)}</strong> ${escapeHtml(p.dosage || '')}
                <div class="text-muted">${escapeHtml(p.dci || p.forme)} ${badgeReg}</div>
            </td>
            <td class="font-mono" style="font-size:12px;">
                ${p.lot_fefo_info ? escapeHtml(p.lot_fefo_info) : '<span class="text-muted">—</span>'}
            </td>
            <td class="text-right"><strong>${dispo}</strong></td>
            <td class="text-right"><strong>${formatMontantFCFA(p.prix_vente)}</strong></td>
            <td class="text-right">
                ${vendable
                    ? `<button type="button" class="btn btn-outline btn-sm" onclick="ajouterAuPanier(${p.id})">Ajouter</button>`
                    : (!ammOk
                        ? `<span class="badge badge-danger" title="RG-01 : Produit non homologué AMM">Bloqué AMM</span>`
                        : `<span class="badge badge-neutral">Rupture</span>`)
                }
            </td>
        </tr>`;
    }

    if (html === '') {
        html = '<tr><td colspan="5" class="text-center text-muted">Aucune référence trouvée.</td></tr>';
    }
    tbody.innerHTML = html;
}

function gererScanCodeBarre(e) {
    if (e.key === 'Enter') {
        const code = (document.getElementById('posSearch').value || '').trim();
        if (!code) return;
        const exact = CATALOGUE_POS.find(p => p.code_barre && p.code_barre === code);
        if (exact) {
            e.preventDefault();
            ajouterAuPanier(parseInt(exact.id, 10));
            document.getElementById('posSearch').value = '';
            filtrerCataloguePos();
        }
    }
}

function ajouterAuPanier(produitId) {
    const p = CATALOGUE_POS.find(x => parseInt(x.id, 10) === produitId);
    if (!p) return;
    const maxDispo = parseInt(p.stock_dispo, 10) || 0;
    const exist = panier.find(i => i.produit_id === produitId);

    if (exist) {
        if (exist.quantite + 1 > maxDispo) {
            alert('RG-03 : Quantité maximale vendable atteinte pour "' + p.nom_commercial + '" (' + maxDispo + ' en stock non périmé).');
            return;
        }
        exist.quantite += 1;
    } else {
        if (maxDispo <= 0) return;
        panier.push({
            produit_id: produitId,
            nom: p.nom_commercial + (p.dosage ? ' ' + p.dosage : ''),
            lot_fefo: p.lot_fefo_info || '',
            prix_unitaire: parseFloat(p.prix_vente) || 0,
            max_dispo: maxDispo,
            quantite: 1,
            remise_ligne: 0,
            ordonnance_requise: parseInt(p.ordonnance_requise, 10) === 1,
            stupefiant: estTabOrdonnancier(p.tableau_reglementaire)
        });
    }
    rafraichirPanier();
}

function modifierQtePanier(idx, val) {
    const q = parseInt(val, 10) || 1;
    if (q <= 0) {
        panier.splice(idx, 1);
    } else if (q > panier[idx].max_dispo) {
        alert('Stock disponible insuffisant (maximum : ' + panier[idx].max_dispo + ').');
        panier[idx].quantite = panier[idx].max_dispo;
    } else {
        panier[idx].quantite = q;
    }
    rafraichirPanier();
}

function modifierRemiseLigne(idx, val) {
    panier[idx].remise_ligne = Math.max(0, parseFloat(val) || 0);
    rafraichirPanier();
}

function retirerDuPanier(idx) {
    panier.splice(idx, 1);
    rafraichirPanier();
}

function viderPanier() {
    panier = [];
    rafraichirPanier();
}

function rafraichirPanier() {
    const tbody = document.getElementById('panierBody');
    let sousTotal = 0;
    let besoinOrdo = false;
    let besoinStup = false;

    if (panier.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted">Panier vide.</td></tr>';
    } else {
        let html = '';
        panier.forEach((it, idx) => {
            const tot = Math.max(0, (it.prix_unitaire * it.quantite) - it.remise_ligne);
            sousTotal += tot;
            if (it.ordonnance_requise || it.stupefiant) besoinOrdo = true;
            if (it.stupefiant) besoinStup = true;

            html += `<tr>
                <td>
                    <strong>${escapeHtml(it.nom)}</strong>
                    <div class="text-muted font-mono" style="font-size:11px;">FEFO: ${escapeHtml(it.lot_fefo)}</div>
                </td>
                <td class="text-right">
                    <input type="number" min="1" max="${it.max_dispo}" value="${it.quantite}" class="form-control text-right" style="padding:4px 6px;" onchange="modifierQtePanier(${idx}, this.value)">
                </td>
                <td class="text-right">
                    <input type="number" min="0" step="50" value="${it.remise_ligne}" class="form-control text-right" style="padding:4px 6px;" onchange="modifierRemiseLigne(${idx}, this.value)">
                </td>
                <td class="text-right"><strong>${formatMontantFCFA(tot)}</strong></td>
                <td class="text-right"><button type="button" class="alert-close" onclick="retirerDuPanier(${idx})">×</button></td>
            </tr>`;
        });
        tbody.innerHTML = html;
    }

    const remiseGlobale = Math.max(0, parseFloat(document.getElementById('inp_remise_globale').value) || 0);
    const net = Math.max(0, sousTotal - remiseGlobale);

    document.getElementById('aff_sous_total').textContent = formatMontantFCFA(sousTotal);
    document.getElementById('aff_net_payer').textContent = formatMontantFCFA(net);
    document.getElementById('inp_montant_recu').value = net;
    calculerMonnaie();

    // Affichage dynamique des obligations réglementaires (EF-05 & RG-08)
    document.getElementById('blocOrdonnance').style.display = besoinOrdo ? 'block' : 'none';
    document.getElementById('blocStupefiants').style.display = besoinStup ? 'block' : 'none';
    document.getElementById('inp_num_ordo').required = besoinOrdo;
    document.getElementById('inp_prescripteur').required = besoinOrdo;
    document.getElementById('inp_ordre_presc').required = besoinStup;
    document.getElementById('inp_nom_patient').required = besoinStup;
    document.getElementById('inp_cni_patient').required = besoinStup;
    document.getElementById('inp_adr_patient').required = besoinStup;

    document.getElementById('btnValiderVente').disabled = (panier.length === 0);
}

function calculerMonnaie() {
    const remiseGlobale = Math.max(0, parseFloat(document.getElementById('inp_remise_globale').value) || 0);
    let sousTotal = 0;
    panier.forEach(it => { sousTotal += Math.max(0, (it.prix_unitaire * it.quantite) - it.remise_ligne); });
    const net = Math.max(0, sousTotal - remiseGlobale);
    const recu = parseFloat(document.getElementById('inp_montant_recu').value) || 0;
    const monnaie = Math.max(0, recu - net);
    document.getElementById('aff_monnaie').textContent = formatMontantFCFA(monnaie);
}

function preremplirPatientDepuisClient() {
    const sel = document.getElementById('selectClient');
    const opt = sel.options[sel.selectedIndex];
    if (opt && opt.value) {
        if (opt.dataset.nom) document.getElementById('inp_nom_patient').value = opt.dataset.nom;
        if (opt.dataset.cni) document.getElementById('inp_cni_patient').value = opt.dataset.cni;
        if (opt.dataset.adr) document.getElementById('inp_adr_patient').value = opt.dataset.adr;
    }
}

function preparerSoumissionVente() {
    if (panier.length === 0) return false;
    document.getElementById('panier_json').value = JSON.stringify(panier);
    return true;
}

function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

filtrerCataloguePos();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
