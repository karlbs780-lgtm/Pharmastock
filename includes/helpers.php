<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

/**
 * Échappement HTML sécurisé contre les failles XSS
 */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Formatage monétaire FCFA (XAF)
 */
function formatFCFA(float|int|string|null $amount): string
{
    $num = (float)($amount ?? 0);
    return number_format($num, 0, ',', ' ') . ' ' . CURRENCY_LABEL;
}

/**
 * Formatage de date française
 */
function formatDate(?string $dateStr, bool $withTime = false): string
{
    if (!$dateStr) {
        return '—';
    }
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return e($dateStr);
    }
    return date($withTime ? 'd/m/Y à H:i' : 'd/m/Y', $ts);
}

/**
 * Messages flash de session
 */
function setFlash(string $type, string $message): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

function getFlashes(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $flashes = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return $flashes;
}

/**
 * Lecture et écriture des paramètres globaux de l'officine
 */
function getParametre(string $cle, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        try {
            $stmt = db()->query('SELECT cle, valeur FROM parametres');
            $cache = [];
            foreach ($stmt->fetchAll() as $row) {
                $cache[$row['cle']] = (string)$row['valeur'];
            }
        } catch (Throwable) {
            return $default;
        }
    }
    return $cache[$cle] ?? $default;
}

function setParametre(string $cle, string $valeur, ?string $description = null): void
{
    $sql = 'INSERT INTO parametres (cle, valeur, description) VALUES (:cle, :valeur, :desc)
            ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)';
    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':cle'    => $cle,
        ':valeur' => $valeur,
        ':desc'   => $description,
    ]);
}

/**
 * Génération de références séquentielles uniques
 */
function genererReference(string $prefixe, string $table, string $colonne): string
{
    $datePart = date('Ymd');
    $pattern = $prefixe . '-' . $datePart . '-%';
    $stmt = db()->prepare("SELECT COUNT(*) FROM {$table} WHERE {$colonne} LIKE :pat");
    $stmt->execute([':pat' => $pattern]);
    $seq = ((int)$stmt->fetchColumn()) + 1;

    do {
        $ref = sprintf('%s-%s-%04d', $prefixe, $datePart, $seq);
        $chk = db()->prepare("SELECT 1 FROM {$table} WHERE {$colonne} = :ref LIMIT 1");
        $chk->execute([':ref' => $ref]);
        $exists = (bool)$chk->fetchColumn();
        $seq++;
    } while ($exists);

    return $ref;
}

/**
 * Journalisation d'audit infalsifiable (EF-26, ENF-04, ENF-05)
 */
function auditLog(
    string $actionCode,
    string $module,
    string $description,
    ?string $entiteType = null,
    string|int|null $entiteId = null,
    ?array $donnees = null,
    ?int $forceUserId = null,
    ?string $identifiantSaisi = null
): void {
    try {
        $user = $_SESSION['user'] ?? null;
        $userId = $forceUserId ?? ($user['id'] ?? null);
        $identifiant = $identifiantSaisi ?? ($user['identifiant'] ?? 'systeme');
        $role = $user['role'] ?? null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $stmt = db()->prepare(
            'INSERT INTO journal_audit
             (utilisateur_id, identifiant_saisi, role_utilisateur, action_code, module, entite_type, entite_id, description, donnees_json, adresse_ip)
             VALUES (:uid, :ident, :role, :code, :module, :etype, :eid, :desc, :json, :ip)'
        );
        $stmt->execute([
            ':uid'    => $userId,
            ':ident'  => $identifiant,
            ':role'   => $role,
            ':code'   => $actionCode,
            ':module' => $module,
            ':etype'  => $entiteType,
            ':eid'    => $entiteId !== null ? (string)$entiteId : null,
            ':desc'   => $description,
            ':json'   => $donnees !== null ? json_encode($donnees, JSON_UNESCAPED_UNICODE) : null,
            ':ip'     => $ip,
        ]);
    } catch (Throwable) {
        // Ne pas interrompre une transaction critique si la table n'est pas encore créée à l'installation
    }
}

/**
 * Enregistrement atomique d'un mouvement de stock avec empreinte SHA-256 chaînée (RG-09, ENF-05)
 */
function enregistrerMouvement(array $params): int
{
    $pdo = db();
    $ref = $params['reference_mouvement'] ?? genererReference('MVT', 'mouvements_stock', 'reference_mouvement');
    $prevHash = (string)($pdo->query('SELECT hash_integrite FROM mouvements_stock ORDER BY id DESC LIMIT 1')->fetchColumn() ?: str_repeat('0', 64));

    $payload = implode('|', [
        $prevHash,
        $ref,
        $params['type_mouvement'],
        $params['sens'],
        (int)$params['produit_id'],
        (int)$params['lot_id'],
        (int)$params['quantite'],
        (int)$params['stock_lot_avant'],
        (int)$params['stock_lot_apres'],
        (int)$params['utilisateur_id'],
        $params['motif'],
    ]);
    $hash = hash('sha256', $payload);

    $stmt = $pdo->prepare(
        'INSERT INTO mouvements_stock
         (reference_mouvement, type_mouvement, sens, produit_id, lot_id, quantite, stock_lot_avant, stock_lot_apres,
          prix_unitaire, utilisateur_id, vente_id, livraison_id, inventaire_id, mouvement_parent_id, motif, hash_integrite)
         VALUES
         (:ref, :type, :sens, :prod, :lot, :qte, :avant, :apres, :pu, :uid, :vente, :liv, :inv, :parent, :motif, :hash)'
    );
    $stmt->execute([
        ':ref'    => $ref,
        ':type'   => $params['type_mouvement'],
        ':sens'   => $params['sens'],
        ':prod'   => (int)$params['produit_id'],
        ':lot'    => (int)$params['lot_id'],
        ':qte'    => (int)$params['quantite'],
        ':avant'  => (int)$params['stock_lot_avant'],
        ':apres'  => (int)$params['stock_lot_apres'],
        ':pu'     => (float)($params['prix_unitaire'] ?? 0),
        ':uid'    => (int)$params['utilisateur_id'],
        ':vente'  => $params['vente_id'] ?? null,
        ':liv'    => $params['livraison_id'] ?? null,
        ':inv'    => $params['inventaire_id'] ?? null,
        ':parent' => $params['mouvement_parent_id'] ?? null,
        ':motif'  => $params['motif'],
        ':hash'   => $hash,
    ]);

    return (int)$pdo->lastInsertId();
}

/**
 * Enregistrement d'une entrée dans l'Ordonnancier électronique (Loi 97/019 — conservation 10 ans, RG-08 à RG-10)
 */
function enregistrerOrdonnancier(array $params): int
{
    $pdo = db();
    $numRegistre = $params['numero_ordre_registre'] ?? genererReference('ORD', 'ordonnancier', 'numero_ordre_registre');
    $prevHash = (string)($pdo->query('SELECT hash_integrite FROM ordonnancier ORDER BY id DESC LIMIT 1')->fetchColumn() ?: str_repeat('0', 64));
    $dateFinConservation = date('Y-m-d', strtotime('+10 years'));

    $payload = implode('|', [
        $prevHash,
        $numRegistre,
        (int)$params['produit_id'],
        (int)$params['lot_id'],
        (int)$params['quantite_delivree'],
        $params['numero_ordonnance'],
        $params['nom_prescripteur'],
        $params['nom_patient'],
        (int)$params['utilisateur_id'],
    ]);
    $hash = hash('sha256', $payload);

    $stmt = $pdo->prepare(
        'INSERT INTO ordonnancier
         (numero_ordre_registre, vente_id, produit_id, lot_id, tableau_reglementaire, quantite_delivree,
          numero_ordonnance, date_ordonnance, nom_prescripteur, qualite_prescripteur, numero_ordre_prescripteur,
          etablissement_prescripteur, nom_patient, piece_identite_patient, adresse_patient, age_patient,
          nom_porteur, piece_identite_porteur, utilisateur_id, type_ecriture, ecriture_parent_id,
          justification_rectification, date_fin_conservation, hash_integrite)
         VALUES
         (:num, :vente, :prod, :lot, :tab, :qte, :num_ord, :date_ord, :presc, :qualite, :ordre_presc,
          :etab, :patient, :cni_pat, :adr_pat, :age_pat, :porteur, :cni_port, :uid, :type_ecr, :parent_id,
          :justif, :fin_cons, :hash)'
    );
    $stmt->execute([
        ':num'         => $numRegistre,
        ':vente'       => $params['vente_id'] ?? null,
        ':prod'        => (int)$params['produit_id'],
        ':lot'         => (int)$params['lot_id'],
        ':tab'         => $params['tableau_reglementaire'],
        ':qte'         => (int)$params['quantite_delivree'],
        ':num_ord'     => trim((string)$params['numero_ordonnance']),
        ':date_ord'    => $params['date_ordonnance'],
        ':presc'       => trim((string)$params['nom_prescripteur']),
        ':qualite'     => trim((string)($params['qualite_prescripteur'] ?? 'Médecin')),
        ':ordre_presc' => trim((string)$params['numero_ordre_prescripteur']),
        ':etab'        => $params['etablissement_prescripteur'] ?? null,
        ':patient'     => trim((string)$params['nom_patient']),
        ':cni_pat'     => trim((string)$params['piece_identite_patient']),
        ':adr_pat'     => trim((string)$params['adresse_patient']),
        ':age_pat'     => !empty($params['age_patient']) ? (int)$params['age_patient'] : null,
        ':porteur'     => $params['nom_porteur'] ?? null,
        ':cni_port'    => $params['piece_identite_porteur'] ?? null,
        ':uid'         => (int)$params['utilisateur_id'],
        ':type_ecr'    => $params['type_ecriture'] ?? 'delivrance',
        ':parent_id'   => $params['ecriture_parent_id'] ?? null,
        ':justif'      => $params['justification_rectification'] ?? null,
        ':fin_cons'    => $dateFinConservation,
        ':hash'        => $hash,
    ]);

    return (int)$pdo->lastInsertId();
}

/**
 * Libellés réglementaires lisibles
 */
function labelTableau(string $code): string
{
    return match ($code) {
        'tableau_1' => 'Tableau I — Stupéfiants',
        'tableau_2' => 'Tableau II — Psychotropes',
        'tableau_3' => 'Tableau III — Substances contrôlées',
        'tableau_4' => 'Tableau IV — Précurseurs',
        'liste_1'   => 'Liste I — Toxiques (Ordonnance)',
        'liste_2'   => 'Liste II — Dangereux (Ordonnance)',
        default     => 'Vente libre / Non classé',
    };
}

function estSubstanceOrdonnancier(string $tableau): bool
{
    return in_array($tableau, ['tableau_1', 'tableau_2', 'tableau_3', 'tableau_4'], true);
}

function labelRole(string $role): string
{
    return match ($role) {
        'admin'      => 'Pharmacien Titulaire (Admin)',
        'vendeur'    => 'Pharmacien Assistant / Vendeur',
        'magasinier' => 'Gestionnaire de Stock / Magasinier',
        'inspecteur' => 'Autorité de Contrôle (DPML)',
        default      => ucfirst($role),
    };
}

function labelStatutAmm(string $statut): string
{
    return match ($statut) {
        'homologue'      => 'Homologué (AMM valide)',
        'en_attente'     => 'AMM en cours d\'instruction',
        'non_homologue'  => 'Non homologué (Vente bloquée)',
        'retire'         => 'AMM retirée / suspendue',
        'non_applicable' => 'Non soumis AMM (Parapharmacie)',
        default          => $statut,
    };
}
