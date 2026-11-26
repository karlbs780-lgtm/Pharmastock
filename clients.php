<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'vendeur']); // ENF-10 : Confidentialité des données patients réservée au personnel habilité

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if (in_array($action, ['creer', 'modifier'], true)) {
        $id            = (int)($_POST['id'] ?? 0);
        $nom           = trim((string)($_POST['nom_complet'] ?? ''));
        $dateNaissance = !empty($_POST['date_naissance']) ? $_POST['date_naissance'] : null;
        $sexe          = !empty($_POST['sexe']) ? $_POST['sexe'] : null;
        $cni           = trim((string)($_POST['numero_piece_identite'] ?? '')) ?: null;
        $tel           = trim((string)($_POST['telephone'] ?? '')) ?: null;
        $adr           = trim((string)($_POST['adresse'] ?? '')) ?: null;
        $notes         = trim((string)($_POST['notes_medicales'] ?? '')) ?: null;

        if ($nom === '') {
            setFlash('danger', 'Le nom complet du client est obligatoire.');
            header('Location: clients.php');
            exit;
        }

        if ($action === 'creer') {
            $code = genererReference('CLI', 'clients', 'code_client');
            $stmt = $pdo->prepare(
                'INSERT INTO clients (code_client, nom_complet, date_naissance, sexe, numero_piece_identite, telephone, adresse, notes_medicales)
                 VALUES (:code, :nom, :dn, :sexe, :cni, :tel, :adr, :notes)'
            );
            $stmt->execute([
                ':code' => $code, ':nom' => $nom, ':dn' => $dateNaissance, ':sexe' => $sexe,
                ':cni' => $cni, ':tel' => $tel, ':adr' => $adr, ':notes' => $notes,
            ]);
            auditLog('CREATION_CLIENT', 'clients', 'Création fiche client ' . $nom, 'client', $pdo->lastInsertId());
            setFlash('success', 'Fiche client "' . $nom . '" créée (' . $code . ').');
        } else {
            $stmt = $pdo->prepare(
                'UPDATE clients SET nom_complet = :nom, date_naissance = :dn, sexe = :sexe,
                 numero_piece_identite = :cni, telephone = :tel, adresse = :adr, notes_medicales = :notes
                 WHERE id = :id'
            );
            $stmt->execute([
                ':nom' => $nom, ':dn' => $dateNaissance, ':sexe' => $sexe,
                ':cni' => $cni, ':tel' => $tel, ':adr' => $adr, ':notes' => $notes, ':id' => $id,
            ]);
            auditLog('MODIFICATION_CLIENT', 'clients', 'Mise à jour fiche client ' . $nom, 'client', $id);
            setFlash('success', 'Fiche client mise à jour.');
        }
        header('Location: clients.php');
        exit;
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$viewId = (int)($_GET['id'] ?? 0);

$where = '';
$params = [];
if ($q !== '') {
    $where = 'WHERE c.nom_complet LIKE :q1 OR c.telephone LIKE :q2 OR c.code_client LIKE :q3';
    $like = '%' . $q . '%';
    $params = [':q1' => $like, ':q2' => $like, ':q3' => $like];
}

$stmt = $pdo->prepare(
    "SELECT c.*,
            COUNT(v.id) AS nb_achats,
            COALESCE(SUM(CASE WHEN v.statut != 'annulee_par_retour' THEN v.montant_total_ttc ELSE 0 END), 0) AS total_depense,
            MAX(v.date_vente) AS dernier_achat
     FROM clients c
     LEFT JOIN ventes v ON v.client_id = c.id
     {$where}
     GROUP BY c.id
     ORDER BY c.nom_complet ASC"
);
$stmt->execute($params);
$clients = $stmt->fetchAll();

$clientDetail = null;
$historiqueAchats = [];
if ($viewId > 0) {
    $st = $pdo->prepare('SELECT * FROM clients WHERE id = :id');
    $st->execute([':id' => $viewId]);
    $clientDetail = $st->fetch();

    if ($clientDetail) {
        $stH = $pdo->prepare(
            'SELECT v.*, u.nom_complet AS vendeur_nom
             FROM ventes v
             JOIN utilisateurs u ON u.id = v.utilisateur_id
             WHERE v.client_id = :cid
             ORDER BY v.date_vente DESC'
        );
        $stH->execute([':cid' => $viewId]);
        $historiqueAchats = $stH->fetchAll();
    }
}

$pageTitle = 'Fiches Clients & Historique des Délivrances';
$pageSubtitle = 'Suivi personnalisé des patients et historique de leurs factures — accès protégé (EF-33 / ENF-10)';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($clientDetail): ?>
    <div class="card">
        <div class="card-header">
            <div>
                <h2 class="card-title"><?= e($clientDetail['nom_complet']) ?> (<?= e($clientDetail['code_client']) ?>)</h2>
                <div class="text-muted">
                    Tél : <?= e($clientDetail['telephone'] ?: '—') ?> • CNI : <?= e($clientDetail['numero_piece_identite'] ?: '—') ?> • Adresse : <?= e($clientDetail['adresse'] ?: '—') ?>
                </div>
            </div>
            <a href="clients.php" class="btn btn-outline btn-sm">← Retour à la liste</a>
        </div>
        <?php if ($clientDetail['notes_medicales']): ?>
        <div class="card-body" style="background:var(--surface-subtle);border-bottom:1px solid var(--line-200);">
            <strong>Notes pharmaceutiques confidentielles (ENF-10) :</strong> <?= e($clientDetail['notes_medicales']) ?>
        </div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>N° Facture</th>
                        <th>Date d'achat</th>
                        <th>Ordonnance</th>
                        <th>Servi par</th>
                        <th class="text-right">Montant TTC</th>
                        <th class="text-right">Facture</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$historiqueAchats): ?>
                        <tr><td colspan="6" class="text-center text-muted">Aucun achat enregistré pour ce client.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historiqueAchats as $ha): ?>
                            <tr>
                                <td class="font-mono"><strong><?= e($ha['numero_facture']) ?></strong></td>
                                <td><?= formatDate($ha['date_vente'], true) ?></td>
                                <td><?= e($ha['numero_ordonnance'] ?: 'Vente libre') ?></td>
                                <td><?= e($ha['vendeur_nom']) ?></td>
                                <td class="text-right"><strong><?= formatFCFA($ha['montant_total_ttc']) ?></strong></td>
                                <td class="text-right"><a href="facture.php?id=<?= (int)$ha['id'] ?>" class="btn btn-outline btn-sm">Voir reçu</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php else: ?>
    <div class="card">
        <div class="card-body">
            <form method="get" class="filter-bar">
                <div class="form-group" style="flex:1;min-width:240px;">
                    <label>Rechercher un client / patient (Nom, Téléphone, Code)</label>
                    <input type="text" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Ex: Mbarga, +237 6...">
                </div>
                <button type="submit" class="btn btn-primary">Rechercher</button>
                <a href="clients.php" class="btn btn-outline">Tous</a>
                <button type="button" class="btn btn-secondary" style="margin-left:auto;" onclick="openModal('modalClient')">+ Nouveau client</button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Code & Nom complet</th>
                        <th>Téléphone & Adresse</th>
                        <th>Pièce d'identité</th>
                        <th class="text-right">Achats</th>
                        <th class="text-right">Cumul TTC</th>
                        <th>Dernier passage</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($clients as $cl): ?>
                        <tr>
                            <td>
                                <strong><?= e($cl['nom_complet']) ?></strong>
                                <div class="text-muted font-mono"><?= e($cl['code_client']) ?></div>
                            </td>
                            <td>
                                <div><?= e($cl['telephone'] ?: '—') ?></div>
                                <div class="text-muted"><?= e($cl['adresse'] ?: '') ?></div>
                            </td>
                            <td class="font-mono"><?= e($cl['numero_piece_identite'] ?: '—') ?></td>
                            <td class="text-right"><?= (int)$cl['nb_achats'] ?></td>
                            <td class="text-right"><strong><?= formatFCFA($cl['total_depense']) ?></strong></td>
                            <td><?= formatDate($cl['dernier_achat']) ?></td>
                            <td class="text-right">
                                <a href="clients.php?id=<?= (int)$cl['id'] ?>" class="btn btn-outline btn-sm">Historique achats</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal-backdrop" id="modalClient">
        <div class="modal-dialog">
            <div class="modal-header">
                <h3 class="card-title">Nouvelle fiche client / patient</h3>
                <button type="button" class="alert-close" onclick="closeModal('modalClient')">×</button>
            </div>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="creer">
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Nom complet *</label>
                            <input type="text" name="nom_complet" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Téléphone</label>
                            <input type="text" name="telephone" class="form-control" placeholder="+237 6...">
                        </div>
                        <div class="form-group">
                            <label>N° CNI / Passeport</label>
                            <input type="text" name="numero_piece_identite" class="form-control font-mono">
                        </div>
                        <div class="form-group">
                            <label>Date de naissance</label>
                            <input type="date" name="date_naissance" class="form-control">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Adresse</label>
                        <input type="text" name="adresse" class="form-control" placeholder="Quartier, Ville">
                    </div>
                    <div class="form-group">
                        <label>Notes médicales confidentielles (allergies connues, suivi chronique — ENF-10)</label>
                        <textarea name="notes_medicales" class="form-control" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('modalClient')">Annuler</button>
                    <button type="submit" class="btn btn-primary">Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
