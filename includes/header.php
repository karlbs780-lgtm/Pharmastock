<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = currentUser();
$currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$kpis = isLoggedIn() ? getIndicateursGlobaux() : null;
$nomOfficine = getParametre('nom_officine', 'Pharmacie Centrale Cameroun');
$flashes = getFlashes();

function navActive(string|array $pages, string $current): string
{
    $list = is_array($pages) ? $pages : [$pages];
    return in_array($current, $list, true) ? 'active' : '';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($pageTitle) ? e($pageTitle) . ' — ' : '' ?><?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/x-icon" href="assets/PharmaStock.ico">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar no-print" id="sidebar">
        <div class="sidebar-brand">
            <div class="brand-logo" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
            </div>
            <div>
                <div class="brand-title">PHARMASTOCK</div>
                <div class="brand-subtitle"><?= e($nomOfficine) ?></div>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-section">Exploitation & Vente</div>
            <a href="index.php" class="nav-link <?= navActive('index.php', $currentPage) ?>">
                <span>Tableau de bord</span>
            </a>
            <?php if (hasRole(['admin', 'vendeur'])): ?>
            <a href="ventes.php" class="nav-link <?= navActive(['ventes.php', 'facture.php'], $currentPage) ?>">
                <span>Caisse et facturation</span>
            </a>
            <a href="clients.php" class="nav-link <?= navActive('clients.php', $currentPage) ?>">
                <span>Fiches clients</span>
            </a>
            <?php endif; ?>

            <div class="nav-section">Catalogue & Stocks</div>
            <a href="produits.php" class="nav-link <?= navActive('produits.php', $currentPage) ?>">
                <span>Catalogue produits</span>
                <?php if ($kpis && $kpis['nb_sous_seuil'] > 0): ?>
                    <span class="nav-count" title="Produits sous le seuil minimal"><?= (int)$kpis['nb_sous_seuil'] ?></span>
                <?php endif; ?>
            </a>
            <a href="lots.php" class="nav-link <?= navActive('lots.php', $currentPage) ?>">
                <span>Lots et péremptions</span>
                <?php if ($kpis && ($kpis['nb_proches_peremption'] + $kpis['nb_quarantaine']) > 0): ?>
                    <span class="nav-count"><?= (int)($kpis['nb_proches_peremption'] + $kpis['nb_quarantaine']) ?></span>
                <?php endif; ?>
            </a>
            <?php if (hasRole(['admin', 'magasinier'])): ?>
            <a href="inventaires.php" class="nav-link <?= navActive('inventaires.php', $currentPage) ?>">
                <span>Inventaires physiques</span>
            </a>
            <?php endif; ?>
            <a href="mouvements.php" class="nav-link <?= navActive('mouvements.php', $currentPage) ?>">
                <span>Journal des mouvements</span>
            </a>

            <?php if (hasRole(['admin', 'magasinier', 'inspecteur'])): ?>
            <div class="nav-section">Approvisionnement</div>
            <a href="fournisseurs.php" class="nav-link <?= navActive('fournisseurs.php', $currentPage) ?>">
                <span>Fournisseurs agréés</span>
            </a>
            <a href="commandes.php" class="nav-link <?= navActive('commandes.php', $currentPage) ?>">
                <span>Bons de commande</span>
                <?php if ($kpis && $kpis['nb_commandes_en_cours'] > 0): ?>
                    <span class="nav-count"><?= (int)$kpis['nb_commandes_en_cours'] ?></span>
                <?php endif; ?>
            </a>
            <a href="livraisons.php" class="nav-link <?= navActive('livraisons.php', $currentPage) ?>">
                <span>Livraisons et litiges</span>
            </a>
            <?php endif; ?>

            <div class="nav-section">Conformité DPML & États</div>
            <a href="ordonnancier.php" class="nav-link <?= navActive('ordonnancier.php', $currentPage) ?>">
                <span>Ordonnancier réglementaire</span>
            </a>
            <a href="rapports.php" class="nav-link <?= navActive('rapports.php', $currentPage) ?>">
                <span>Rapports et états</span>
            </a>

            <div class="nav-section">Administration & Aide</div>
            <?php if (hasRole(['admin', 'inspecteur'])): ?>
            <a href="utilisateurs.php" class="nav-link <?= navActive('utilisateurs.php', $currentPage) ?>">
                <span>Utilisateurs et audit</span>
            </a>
            <?php endif; ?>
            <?php if (hasRole('admin')): ?>
            <a href="parametres.php" class="nav-link <?= navActive('parametres.php', $currentPage) ?>">
                <span>Paramètres et sauvegardes</span>
            </a>
            <?php endif; ?>
            <a href="aide.php" class="nav-link <?= navActive('aide.php', $currentPage) ?>">
                <span>Manuel d'utilisation</span>
            </a>
        </nav>

        <?php if ($user): ?>
        <div class="sidebar-footer">
            <div class="user-card">
                <div class="user-avatar"><?= e(mb_strtoupper(mb_substr($user['nom_complet'], 0, 1))) ?></div>
                <div class="user-meta">
                    <div class="user-name"><?= e($user['nom_complet']) ?></div>
                    <div class="user-role"><?= e(labelRole($user['role'])) ?></div>
                </div>
            </div>
            <a href="logout.php" class="btn btn-outline btn-sm btn-block">Déconnexion</a>
        </div>
        <?php endif; ?>
    </aside>

    <div class="main-wrapper">
        <header class="topbar no-print">
            <div class="topbar-left">
                <button type="button" class="mobile-toggle" onclick="document.getElementById('sidebar').classList.toggle('open')">Menu</button>
                <div>
                    <h1 class="page-heading"><?= e($pageTitle ?? APP_NAME) ?></h1>
                    <?php if (!empty($pageSubtitle)): ?>
                        <p class="page-subheading"><?= e($pageSubtitle) ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($kpis): ?>
            <div class="topbar-alerts">
                <a href="produits.php?filtre=rupture" class="alert-pill <?= $kpis['nb_sous_seuil'] > 0 ? 'has-issue' : '' ?>" title="Alerte réapprovisionnement (RG-07)">
                    <span>Seuil minimal :</span>
                    <strong><?= (int)$kpis['nb_sous_seuil'] ?></strong>
                </a>
                <a href="lots.php?filtre=proche_peremption" class="alert-pill <?= $kpis['nb_proches_peremption'] > 0 ? 'has-issue' : '' ?>" title="Lots à moins de <?= (int)$kpis['seuil_jours_peremption'] ?> jours (RG-06)">
                    <span>Pré-péremption (&le; <?= (int)$kpis['seuil_jours_peremption'] ?> j) :</span>
                    <strong><?= (int)$kpis['nb_proches_peremption'] ?></strong>
                </a>
                <a href="lots.php?filtre=quarantaine" class="alert-pill <?= $kpis['nb_quarantaine'] > 0 ? 'has-issue' : '' ?>" title="Lots périmés ou en quarantaine bloqués (RG-05)">
                    <span>Quarantaine :</span>
                    <strong><?= (int)$kpis['nb_quarantaine'] ?></strong>
                </a>
            </div>
            <?php endif; ?>
        </header>

        <main class="content-area">
            <?php foreach ($flashes as $f): ?>
                <div class="alert alert-<?= e($f['type']) ?> no-print">
                    <span><?= e($f['message']) ?></span>
                    <button type="button" class="alert-close" onclick="this.parentElement.remove()">×</button>
                </div>
            <?php endforeach; ?>
