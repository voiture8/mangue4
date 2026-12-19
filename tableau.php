<?php



require_once __DIR__ . '/auth_guard.php';

$utilisateurId = (int) ($_SESSION['utilisateur_id'] ?? 0); 

$anneeCourante = anneeComptableParDefaut();
$anneeDemandee = $_GET['annee'] ?? (string) $anneeCourante;
$anneeValide = is_string($anneeDemandee)
    && preg_match('/^\d{4}$/', $anneeDemandee) === 1
    && (int) $anneeDemandee >= 2000
    && (int) $anneeDemandee <= 2100;
$annee = $anneeValide ? (int) $anneeDemandee : $anneeCourante;
$dateDebut = sprintf('%04d-01-01', $annee);
$dateFin = sprintf('%04d-01-01', $annee + 1);
$erreur = isset($_GET['annee']) && !$anneeValide
    ? 'Année invalide. Choisissez une année entre 2000 et 2100.'
    : '';
$kpi = [
    'ecritures' => 0,
    'pieces' => 0,
    'comptes' => 0,
    'budget' => 0.0,
    'immobilisations' => 0,
    'regularisations' => 0,
    'extournes_attente' => 0,
];
$debitAnnuel = 0.0;
$creditAnnuel = 0.0;
$mois = array_fill(1, 12, ['debit' => 0.0, 'credit' => 0.0]);
$dernieresEcritures = [];

function echapperTableau($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantTableau($valeur): string
{
    return montantFormate($valeur);
}

function tableExiste(PDO $pdo, string $table): bool
{
    $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table');
    $requete->execute([':table' => $table]);
    return (int) $requete->fetchColumn() > 0;
}

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $resume = $pdo->prepare("SELECT
        COUNT(*) AS ecritures,
        COUNT(DISTINCT CASE WHEN piece IS NOT NULL AND piece <> 0 THEN piece END) AS pieces,
        COUNT(DISTINCT NULLIF(TRIM(CAST(compte AS CHAR)), '')) AS comptes,
        COALESCE(SUM(debit), 0) AS debit,
        COALESCE(SUM(credit), 0) AS credit
        FROM comptes_syscohada8
        WHERE date >= :date_debut AND date < :date_fin
          AND date IS NOT NULL
          AND compte IS NOT NULL AND TRIM(CAST(compte AS CHAR)) <> ''
          AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)");
    $resume->execute([':date_debut' => $dateDebut, ':date_fin' => $dateFin]);
    $donnees = $resume->fetch() ?: [];
    $kpi['ecritures'] = (int) ($donnees['ecritures'] ?? 0);
    $kpi['pieces'] = (int) ($donnees['pieces'] ?? 0);
    $kpi['comptes'] = (int) ($donnees['comptes'] ?? 0);
    $debitAnnuel = (float) ($donnees['debit'] ?? 0);
    $creditAnnuel = (float) ($donnees['credit'] ?? 0);

    $mensuel = $pdo->prepare("SELECT MONTH(date) AS mois, COALESCE(SUM(debit), 0) AS debit,
        COALESCE(SUM(credit), 0) AS credit
        FROM comptes_syscohada8
        WHERE date >= :date_debut AND date < :date_fin
          AND date IS NOT NULL
        GROUP BY MONTH(date)");
    $mensuel->execute([':date_debut' => $dateDebut, ':date_fin' => $dateFin]);
    foreach ($mensuel->fetchAll() as $ligne) {
        $indexMois = (int) $ligne['mois'];
        if ($indexMois >= 1 && $indexMois <= 12) {
            $mois[$indexMois] = ['debit' => (float) $ligne['debit'], 'credit' => (float) $ligne['credit']];
        }
    }

    $requeteRecent = $pdo->prepare("SELECT date, type_journal, code_journal, piece, compte,
        intitule_compte, libelle_piece, COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
        FROM comptes_syscohada8
        WHERE date >= :date_debut AND date < :date_fin
          AND date IS NOT NULL
          AND compte IS NOT NULL AND TRIM(CAST(compte AS CHAR)) <> ''
          AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0 OR (piece IS NOT NULL AND piece <> 0))
        ORDER BY date DESC, piece DESC, CASE WHEN COALESCE(debit, 0) <> 0 THEN 0 ELSE 1 END ASC, id ASC LIMIT 8");
    $requeteRecent->execute([':date_debut' => $dateDebut, ':date_fin' => $dateFin]);
    $dernieresEcritures = $requeteRecent->fetchAll();

    if (tableExiste($pdo, 'budget_compte')) {
        $requeteBudget = $pdo->prepare('SELECT COALESCE(SUM(montant), 0) FROM budget_compte WHERE annee = :annee');
        $requeteBudget->execute([':annee' => $annee]);
        $kpi['budget'] = (float) $requeteBudget->fetchColumn();
    }
    if (tableExiste($pdo, 'immobilisations')) {
        $kpi['immobilisations'] = (int) $pdo->query('SELECT COUNT(*) FROM immobilisations')->fetchColumn();
    }
    if (tableExiste($pdo, 'regularisation_documents')) {
        $requeteRegularisations = $pdo->prepare("SELECT
            COUNT(*) AS nombre,
            SUM(CASE WHEN extournable = 1 AND statut = 'comptabilisee' THEN 1 ELSE 0 END) AS en_attente
            FROM regularisation_documents WHERE date_ecriture >= :date_debut AND date_ecriture < :date_fin");
        $requeteRegularisations->execute([':date_debut' => $dateDebut, ':date_fin' => $dateFin]);
        $regularisations = $requeteRegularisations->fetch() ?: [];
        $kpi['regularisations'] = (int) ($regularisations['nombre'] ?? 0);
        $kpi['extournes_attente'] = (int) ($regularisations['en_attente'] ?? 0);
    }
} catch (Throwable $exception) {
    $erreur = 'Les données du tableau de bord ne sont pas disponibles. Vérifiez la connexion à la base mangue4 et la table comptes_syscohada8.';
}

$moisLibelles = [1 => 'Jan', 2 => 'Fév', 3 => 'Mar', 4 => 'Avr', 5 => 'Mai', 6 => 'Juin', 7 => 'Juil', 8 => 'Aoû', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Déc'];
$maximumGraphique = 1.0;
foreach ($mois as $totauxMois) {
    $maximumGraphique = max($maximumGraphique, $totauxMois['debit'], $totauxMois['credit']);
}
$csrf = $_SESSION['csrf_auth'] ?? '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#686868">
    <title>Tableau de bord | Gestion comptable</title>
    <style>
        :root { color-scheme: light; --fond:#ececec; --carte:#fff; --bord:#dedede; --gris:#c9c9c9; --fonce:#686868; --texte:#252525; --secondaire:#747474; }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--fond); color:var(--texte); font-family:Arial,Helvetica,sans-serif; }
        a { color:inherit; }
        .topbar { min-height:66px; display:flex; align-items:center; justify-content:space-between; gap:18px; padding:12px clamp(16px,3vw,38px); background:#fff; border-bottom:1px solid var(--bord); }
        .brand { display:flex; align-items:center; gap:12px; font-weight:700; text-decoration:none; }
        .brand-icon { width:38px; height:38px; display:grid; place-items:center; border-radius:9px; background:var(--fonce); color:#fff; font-size:19px; }
        .top-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; align-items:center; gap:10px 14px; }
        .user-name { color:#555; font-size:14px; }
        .logout { min-height:36px; padding:7px 12px; border:1px solid #c8c8c8; border-radius:6px; background:#fff; color:#333; font:inherit; cursor:pointer; }
        .logout:hover { background:#eee; }
        .logout-danger { display:inline-flex; align-items:center; border-color:#d9a7a7; color:#8a1f1f; text-decoration:none; }
        .logout-danger:hover { background:#f7eaea; }
        .layout { width:min(1440px,100%); margin:auto; padding:25px clamp(14px,3vw,38px) 42px; }
        .welcome { display:flex; align-items:flex-end; justify-content:space-between; gap:20px; margin-bottom:21px; }
        .welcome h1 { margin:0 0 6px; font-size:clamp(25px,3vw,34px); letter-spacing:-.5px; }
        .welcome p { margin:0; color:var(--secondaire); }
        .period { flex:0 0 auto; padding:8px 12px; border:1px solid #ccc; border-radius:20px; background:#f7f7f7; color:#555; font-size:13px; }
        .year-filter { display:flex; flex-wrap:wrap; align-items:flex-end; gap:9px; margin-top:15px; }
        .year-filter label { display:grid; gap:5px; color:#555; font-size:12px; font-weight:600; }
        .year-filter input { width:125px; min-height:38px; padding:8px 10px; border:1px solid #c8c8c8; border-radius:6px; background:#fff; color:#333; font:inherit; }
        .year-filter button { min-height:38px; padding:8px 15px; border:1px solid #555; border-radius:6px; background:var(--fonce); color:#fff; font:inherit; font-weight:600; cursor:pointer; }
        .year-filter button:hover { background:#505050; }
        .year-filter input:focus-visible, .year-filter button:focus-visible { outline:3px solid #999; outline-offset:2px; }
        .alert { margin:0 0 17px; padding:12px 14px; border:1px solid #d4b8b8; border-radius:7px; background:#f8eded; color:#742d2d; }
        .kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:14px; margin-bottom:18px; }
        .kpi { min-height:128px; padding:17px 18px; border:1px solid var(--bord); border-radius:9px; background:var(--carte); box-shadow:0 2px 7px #00000008; }
        .kpi-head { display:flex; align-items:center; justify-content:space-between; gap:10px; color:#686868; font-size:13px; font-weight:600; }
        .kpi-symbol { width:31px; height:31px; display:grid; place-items:center; border-radius:8px; background:#ededed; color:#555; font-size:15px; }
        .kpi strong { display:block; margin-top:12px; font-size:28px; letter-spacing:-.5px; }
        .kpi small { display:block; margin-top:3px; color:#888; }
        .main-grid { display:grid; grid-template-columns:minmax(0,1.55fr) minmax(280px,.85fr); gap:17px; align-items:start; }
        .card { border:1px solid var(--bord); border-radius:9px; background:var(--carte); box-shadow:0 2px 7px #00000008; }
        .card-header { display:flex; align-items:center; justify-content:space-between; gap:14px; padding:17px 19px; border-bottom:1px solid #ededed; }
        .card-header h2 { margin:0; font-size:16px; }
        .card-header a { color:#555; font-size:13px; text-decoration:none; }
        .card-header a:hover { text-decoration:underline; }
        .chart { padding:18px 18px 14px; }
        .chart-legend { display:flex; gap:18px; margin-bottom:15px; color:#666; font-size:12px; }
        .legend-item { display:flex; align-items:center; gap:7px; }
        .swatch { width:9px; height:9px; border-radius:3px; background:#777; }
        .swatch.credit { background:#c9c9c9; border:1px solid #aaa; }
        .chart-bars { height:190px; display:grid; grid-template-columns:repeat(12,minmax(18px,1fr)); gap:clamp(4px,1vw,12px); align-items:end; border-bottom:1px solid #ddd; }
        .month { height:100%; min-width:0; display:flex; flex-direction:column; justify-content:flex-end; align-items:center; gap:7px; }
        .bar-pair { width:100%; max-width:32px; height:calc(100% - 24px); display:flex; align-items:flex-end; justify-content:center; gap:3px; }
        .bar { width:40%; min-height:2px; border-radius:4px 4px 0 0; background:#777; }
        .bar.credit { background:#c9c9c9; }
        .month-label { color:#777; font-size:10px; }
        .chart-note { margin:12px 0 0; color:#888; font-size:12px; }
        .shortcuts { padding-bottom:8px; }
        .shortcut { display:flex; align-items:center; gap:12px; padding:12px 16px; border-bottom:1px solid #efefef; text-decoration:none; transition:background .15s ease; }
        .shortcut:last-child { border-bottom:0; }
        .shortcut:hover { background:#f6f6f6; }
        .shortcut-icon { flex:0 0 34px; width:34px; height:34px; display:grid; place-items:center; border-radius:8px; background:#eee; color:#555; font-size:14px; font-weight:700; }
        .shortcut-text { min-width:0; flex:1; }
        .shortcut-text strong { display:block; font-size:13px; }
        .shortcut-text small { display:block; margin-top:3px; color:#888; font-size:11px; }
        .arrow { color:#999; font-size:19px; }
        .lower-grid { display:grid; grid-template-columns:minmax(0,1.55fr) minmax(280px,.85fr); gap:17px; margin-top:17px; align-items:start; }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:12px; }
        th,td { padding:10px 12px; border-bottom:1px solid #eee; text-align:left; white-space:nowrap; }
        th { background:#f7f7f7; color:#666; font-size:10px; letter-spacing:.045em; text-transform:uppercase; }
        tbody tr:last-child td { border-bottom:0; }
        .libelle { max-width:190px; overflow:hidden; text-overflow:ellipsis; }
        .amount { text-align:right; font-variant-numeric:tabular-nums; }
        .empty { padding:24px 18px; color:#777; font-size:13px; text-align:center; }
        .summary-list { padding:5px 17px 13px; }
        .summary-row { display:flex; justify-content:space-between; gap:15px; padding:11px 0; border-bottom:1px solid #eee; color:#666; font-size:13px; }
        .summary-row:last-child { border-bottom:0; }
        .summary-row strong { color:#333; font-variant-numeric:tabular-nums; }
        .status-pill { display:inline-flex; align-items:center; gap:6px; padding:5px 8px; border-radius:12px; background:#efefef; color:#555; font-size:11px; }
        .status-dot { width:6px; height:6px; border-radius:50%; background:#777; }
        .footer { margin-top:23px; color:#999; font-size:11px; text-align:center; }
        .app-nav { position:relative; z-index:20; background:#c9c9c9; border-bottom:1px solid #959494; font-family:Arial,sans-serif; }
        .app-nav ul { margin:0; padding:0; list-style:none; }
        .app-nav > ul { display:flex; flex-wrap:wrap; }
        .app-nav li { position:relative; }
        .app-nav a { display:block; padding:8px 20px; color:#222; text-decoration:none; }
        .app-nav a:hover, .app-nav a:focus-visible { background:#999696; color:#fff; outline:none; }
        .app-nav li ul { display:none; position:absolute; top:100%; left:0; min-width:210px; background:#e1e1e1; box-shadow:0 4px 9px #0002; z-index:25; }
        .app-nav li:hover > ul, .app-nav li:focus-within > ul { display:block; }
        .app-nav li ul a { padding:9px 14px; white-space:nowrap; }
        @media (max-width:1000px) { .kpis { grid-template-columns:repeat(2,minmax(0,1fr)); } .main-grid,.lower-grid { grid-template-columns:1fr; } }
        @media (max-width:560px) { .topbar { align-items:flex-start; } .user-name { display:none; } .welcome { align-items:flex-start; flex-direction:column; } .period { align-self:flex-start; } .kpis { gap:9px; } .kpi { min-height:116px; padding:13px; } .kpi strong { font-size:24px; } .chart { padding:13px 9px; } .chart-bars { gap:3px; height:155px; } .month-label { font-size:9px; } .card-header { padding:14px; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<?php require __DIR__ . '/menu_principal.php'; ?>
<header class="topbar">
    <a class="brand" href="tableau.php"><span class="brand-icon" aria-hidden="true">G</span><span>Gestion comptable</span></a>
    <div class="top-actions">
        <span class="user-name">Connecté : <?php echo echapperTableau($_SESSION['utilisateur_nom'] ?? 'Utilisateur'); ?></span>
        <form action="deconnexion.php" method="post">
            <input type="hidden" name="csrf_token" value="<?php echo echapperTableau($csrf); ?>">
            <button class="logout" type="submit">Se déconnecter</button>
        </form>
        <a class="logout logout-danger" href="supprimer_compte.php">Supprimer mon compte</a>
    </div>
</header>
<main class="layout">
    <section class="welcome">
        <div>
            <h1>Bonjour, <?php echo echapperTableau($_SESSION['utilisateur_nom'] ?? ''); ?></h1>
            <p>Voici un aperçu de votre activité comptable.</p>
            <form class="year-filter" action="tableau.php" method="get">
                <label for="annee">Afficher l’exercice
                    <input id="annee" name="annee" type="number" min="2000" max="2100" step="1" value="<?php echo $annee; ?>" required>
                </label>
                <button type="submit">Actualiser</button>
            </form>
        </div>
        <span class="period">Exercice <?php echo $annee; ?></span>
    </section>

    <?php if ($erreur !== ''): ?><div class="alert" role="alert"><?php echo echapperTableau($erreur); ?></div><?php endif; ?>

    <section class="kpis" aria-label="Indicateurs comptables de l'exercice">
        <article class="kpi"><div class="kpi-head"><span>Écritures comptabilisées</span><span class="kpi-symbol" aria-hidden="true">≡</span></div><strong><?php echo number_format($kpi['ecritures'], 0, ',', ' '); ?></strong><small>sur l’exercice en cours</small></article>
        <article class="kpi"><div class="kpi-head"><span>Pièces enregistrées</span><span class="kpi-symbol" aria-hidden="true">#</span></div><strong><?php echo number_format($kpi['pieces'], 0, ',', ' '); ?></strong><small>numéros de pièce distincts</small></article>
        <article class="kpi"><div class="kpi-head"><span>Total des débits</span><span class="kpi-symbol" aria-hidden="true">↓</span></div><strong><?php echo montantTableau($debitAnnuel); ?></strong><small>monnaie de tenue comptable</small></article>
        <article class="kpi"><div class="kpi-head"><span>Total des crédits</span><span class="kpi-symbol" aria-hidden="true">↑</span></div><strong><?php echo montantTableau($creditAnnuel); ?></strong><small>monnaie de tenue comptable</small></article>
    </section>

    <section class="main-grid">
        <article class="card">
            <div class="card-header"><h2>Mouvements comptables</h2><span class="status-pill"><span class="status-dot"></span>Débit / Crédit</span></div>
            <div class="chart">
                <div class="chart-legend"><span class="legend-item"><span class="swatch"></span>Débit</span><span class="legend-item"><span class="swatch credit"></span>Crédit</span></div>
                <div class="chart-bars" role="img" aria-label="Totaux mensuels de débit et crédit pour <?php echo $annee; ?>">
                    <?php foreach ($mois as $numero => $totauxMois):
                        $hauteurDebit = $totauxMois['debit'] > 0 ? max(3, (int) round($totauxMois['debit'] / $maximumGraphique * 100)) : 2;
                        $hauteurCredit = $totauxMois['credit'] > 0 ? max(3, (int) round($totauxMois['credit'] / $maximumGraphique * 100)) : 2;
                    ?>
                        <div class="month" title="<?php echo echapperTableau($moisLibelles[$numero]); ?> : débit <?php echo montantTableau($totauxMois['debit']); ?> / crédit <?php echo montantTableau($totauxMois['credit']); ?>">
                            <div class="bar-pair"><span class="bar" style="height:<?php echo $hauteurDebit; ?>%"></span><span class="bar credit" style="height:<?php echo $hauteurCredit; ?>%"></span></div>
                            <span class="month-label"><?php echo echapperTableau($moisLibelles[$numero]); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="chart-note">Comparaison des mouvements par mois, basée sur le journal général.</p>
            </div>
        </article>

        <article class="card">
            <?php if (function_exists('dossierSysteme') && dossierSysteme() === 'smt'): ?>
            <div class="card-header"><h2>Accès rapides</h2><a href="recettes_depenses.php">Saisir une recette ou une dépense →</a></div>
            <div class="shortcuts">
                <a class="shortcut" href="recettes_depenses.php"><span class="shortcut-icon">⇄</span><span class="shortcut-text"><strong>Recettes et dépenses</strong><small>Encaissements et décaissements</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="etats_smt.php"><span class="shortcut-icon">S</span><span class="shortcut-text"><strong>Système minimal de trésorerie</strong><small>Livre de trésorerie, résultat et bilan</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="etats_financiers_smt.php"><span class="shortcut-icon">É</span><span class="shortcut-text"><strong>États financiers SMT</strong><small>Bilan, compte de résultat et notes à imprimer</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="gestion_tresorerie.php"><span class="shortcut-icon">T</span><span class="shortcut-text"><strong>Gestion de la trésorerie</strong><small>Soldes de caisse et de banque</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="gestion_tva.php"><span class="shortcut-icon">%</span><span class="shortcut-text"><strong>Gestion de la TVA</strong><small>TVA facturée et récupérable</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="archives_exercices.php"><span class="shortcut-icon">A</span><span class="shortcut-text"><strong>Archives des exercices</strong><small>Exercices clôturés</small></span><span class="arrow">›</span></a>
            </div>
            <?php else: ?>
            <div class="card-header"><h2>Accès rapides</h2><a href="java2.php">Saisie comptable →</a></div>
            <div class="shortcuts">
                <a class="shortcut" href="tri_journal.php"><span class="shortcut-icon">J</span><span class="shortcut-text"><strong>Journaux</strong><small>Consulter les écritures</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="goyave4.php"><span class="shortcut-icon">B</span><span class="shortcut-text"><strong>Balance des comptes</strong><small>Débits, crédits et soldes</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="roche1.php"><span class="shortcut-icon">Σ</span><span class="shortcut-text"><strong>Bilan comptable</strong><small>Actif et passif</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="resultat.php"><span class="shortcut-icon">R</span><span class="shortcut-text"><strong>Compte de résultat</strong><small>Charges et produits</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="gestion_budgetaire.php"><span class="shortcut-icon">€</span><span class="shortcut-text"><strong>Gestion budgétaire</strong><small>Prévisions et réalisations</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="gestion_analityque.php"><span class="shortcut-icon">A</span><span class="shortcut-text"><strong>Comptabilité analytique</strong><small>Centres de coûts et imputations</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="amortissements.php"><span class="shortcut-icon">M</span><span class="shortcut-text"><strong>Immobilisations</strong><small>Plan et dotations aux amortissements</small></span><span class="arrow">›</span></a>
                <a class="shortcut" href="regularisation.php"><span class="shortcut-icon">↻</span><span class="shortcut-text"><strong>Régularisations</strong><small><?php echo number_format($kpi['extournes_attente'], 0, ',', ' '); ?> extourne(s) en attente</small></span><span class="arrow">›</span></a>
            </div>
            <?php endif; ?>
        </article>
    </section>

    <section class="lower-grid">
        <article class="card">
            <div class="card-header"><h2>Dernières écritures</h2><a href="journal_general.php">Voir le journal →</a></div>
            <?php if (!$dernieresEcritures): ?>
                <div class="empty">Aucune écriture comptable n’a été trouvée pour <?php echo $annee; ?>.</div>
            <?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Date</th><th>Journal</th><th>Pièce</th><th>Compte</th><th>Libellé</th><th class="amount">Débit</th><th class="amount">Crédit</th></tr></thead>
                    <tbody><?php foreach ($dernieresEcritures as $ecriture): ?>
                        <tr>
                            <td><?php echo echapperTableau(date('d/m/Y', strtotime((string) $ecriture['date']))); ?></td>
                            <td><?php echo echapperTableau($ecriture['type_journal'] ?: $ecriture['code_journal']); ?></td>
                            <td><?php echo echapperTableau($ecriture['piece']); ?></td>
                            <td><?php echo echapperTableau($ecriture['compte']); ?></td>
                            <td class="libelle" title="<?php echo echapperTableau($ecriture['libelle_piece']); ?>"><?php echo echapperTableau($ecriture['libelle_piece']); ?></td>
                            <td class="amount"><?php echo montantDebitCreditAffichage($ecriture['debit']); ?></td>
                            <td class="amount"><?php echo montantDebitCreditAffichage($ecriture['credit']); ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </article>
        <article class="card">
            <div class="card-header"><h2>Vue d’ensemble</h2></div>
            <div class="summary-list">
                <div class="summary-row"><span>Comptes mouvementés</span><strong><?php echo number_format($kpi['comptes'], 0, ',', ' '); ?></strong></div>
                <div class="summary-row"><span>Budget annuel saisi</span><strong><?php echo montantTableau($kpi['budget']); ?></strong></div>
                <div class="summary-row"><span>Immobilisations suivies</span><strong><?php echo number_format($kpi['immobilisations'], 0, ',', ' '); ?></strong></div>
                <div class="summary-row"><span>Régularisations de l’exercice</span><strong><?php echo number_format($kpi['regularisations'], 0, ',', ' '); ?></strong></div>
                <div class="summary-row"><span>Équilibre des mouvements</span><strong><?php echo montantTableau($debitAnnuel - $creditAnnuel); ?></strong></div>
            </div>
        </article>
    </section>
    <footer class="footer">Données extraites de la base mangue4 · exercice <?php echo $annee; ?></footer>
</main>

 
 <?php 
$utilisateurId = (int) ($_SESSION['utilisateur_id'] ?? 0); ?>

</body>
</html>
