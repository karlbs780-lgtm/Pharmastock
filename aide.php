<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$pageTitle = 'Manuel d\'utilisation';
$pageSubtitle = 'Procédures opérationnelles de l\'officine — Prise en main rapide (ENF-08)';
require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Procédures d'utilisation quotidienne — PharmaStock v<?= e(APP_VERSION) ?></h2>
        <button type="button" class="btn btn-outline btn-sm no-print" onclick="window.print()">Imprimer le manuel</button>
    </div>
    <div class="card-body">
        <div class="grid-2">
            <div class="section-note" style="margin-bottom:0;">
                <h3 style="margin:0 0 8px;font-size:14px;color:var(--ink-900);">1. Délivrance et facturation au comptoir (FEFO)</h3>
                <ol style="padding-left:18px;margin:0;">
                    <li>Accédez à <strong>Caisse et facturation</strong> depuis le menu latéral.</li>
                    <li>Scannez le <strong>code-barres</strong> avec le lecteur optique ou recherchez le produit par son nom commercial ou sa <strong>DCI</strong>.</li>
                    <li>Le système attribue automatiquement le <strong>lot vendable dont la date d'expiration est la plus proche (règle FEFO)</strong>.</li>
                    <li>En présence d'une substance réglementée (<strong>Tableaux I à IV</strong>), la section <em>Ordonnancier réglementaire (Loi n° 97/019)</em> devient obligatoire : renseignez la référence d'ordonnance, le prescripteur (N° ONMC) et l'identité CNI du patient.</li>
                    <li>Saisissez le règlement, validez la vente puis éditez la facture A4 ou le reçu 80 mm.</li>
                </ol>
            </div>

            <div class="section-note" style="margin-bottom:0;">
                <h3 style="margin:0 0 8px;font-size:14px;color:var(--ink-900);">2. Réception d'une livraison fournisseur (BL)</h3>
                <ol style="padding-left:18px;margin:0;">
                    <li>Ouvrez <strong>Livraisons et litiges</strong> puis cliquez sur <em>Nouvelle réception (BL)</em>.</li>
                    <li>Sélectionnez le <strong>Bon de Commande en attente</strong> afin de pré-remplir les quantités attendues.</li>
                    <li>Pour chaque ligne reçue, renseignez obligatoirement le <strong>numéro de lot</strong> et la <strong>date de péremption</strong> figurant sur le conditionnement.</li>
                    <li>En cas de manquant ou d'avarie, ajustez les quantités conformes et refusées : le système met à jour le <strong>reliquat restant à livrer</strong> et ouvre le suivi de litige correspondant.</li>
                </ol>
            </div>

            <div class="section-note" style="margin-bottom:0;">
                <h3 style="margin:0 0 8px;font-size:14px;color:var(--ink-900);">3. Surveillance des seuils et des péremptions</h3>
                <ul style="padding-left:18px;margin:0;">
                    <li><strong>Indicateurs permanents</strong> : la barre supérieure affiche en temps réel le nombre de références sous seuil minimal, de lots en pré-péremption (&le; 90 jours) et de lots placés en quarantaine.</li>
                    <li><strong>Blocage automatique des périmés</strong> : tout lot dont l'échéance est dépassée est immédiatement exclu des ventes et basculé en statut <strong>Quarantaine</strong>.</li>
                    <li><strong>Commandes de réapprovisionnement</strong> : depuis <em>Bons de commande → Proposition de réapprovisionnement</em>, générez vos commandes à destination de la <strong>CENAME</strong> ou des grossistes répartiteurs agréés.</li>
                </ul>
            </div>

            <div class="section-note" style="margin-bottom:0;">
                <h3 style="margin:0 0 8px;font-size:14px;color:var(--ink-900);">4. Contrôles réglementaires DPML, inventaires et sauvegardes</h3>
                <ul style="padding-left:18px;margin:0;">
                    <li><strong>Inspection DPML</strong> : depuis <em>Ordonnancier réglementaire</em> et <em>Rapports et états</em>, exportez les registres au format CSV ou imprimez les états officiels. Toute écriture validée est définitive ; les rectifications s'effectuent uniquement par écriture complémentaire.</li>
                    <li><strong>Inventaires physiques</strong> : créez une session dans <em>Inventaires physiques</em>, saisissez le comptage contradictoire par lot et validez la régularisation des écarts.</li>
                    <li><strong>Sauvegarde des données</strong> : archivage SQL quotidien dans le répertoire <code>backups/</code>, complété par l'outil de restauration dans <em>Paramètres et sauvegardes</em>.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
