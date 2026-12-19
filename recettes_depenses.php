<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/cloture_journaux_commun.php';
require_once __DIR__ . '/journaux.php';
exigerCsrfPost();

// Comptabilité simplifiée (système minimal de trésorerie) : recettes et dépenses saisies directement, sans facture.
// Chaque saisie devient une pièce de deux lignes (caisse ou banque contre le compte de la nature choisie), dans le
// journal Caisse ou Banque : elle apparaît dans tous les états, dont « Système minimal de trésorerie ».

function rdEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

// Nature => [libellé, compte, recette (true) ou dépense (false), compte de TVA (null : pas de TVA, ex. salaires, impôts)].
const RD_NATURES = [
    'vente_marchandises' => ['Ventes de marchandises', '7011', true, '4431'],
    'vente_produits' => ['Ventes de produits fabriqués', '7021', true, '4431'],
    'prestations' => ['Prestations de services', '7061', true, '4432'],
    'autres_recettes' => ['Autres recettes', '7588', true, '4431'],
    'apport' => ['Apport de l’exploitant', '1041', true, null],
    'emprunt_recu' => ['Emprunt reçu', '162', true, null],
    'achat_marchandises' => ['Achats de marchandises', '6011', false, '4452'],
    'achat_matieres' => ['Achats de matières premières', '6021', false, '4452'],
    'fournitures' => ['Matières et fournitures consommables', '6041', false, '4452'],
    'carburant' => ['Carburant et combustibles', '6042', false, '4452'],
    'eau' => ['Eau', '6051', false, '4452'],
    'electricite' => ['Électricité', '6052', false, '4452'],
    'bureau' => ['Fournitures de bureau', '6055', false, '4452'],
    'petit_materiel' => ['Petit matériel et outillage', '6056', false, '4452'],
    'transport' => ['Transports et déplacements', '6181', false, '4453'],
    'loyer' => ['Loyer', '6222', false, '4454'],
    'entretien' => ['Entretien et réparations', '6242', false, '4454'],
    'assurance' => ['Assurances', '6258', false, null],
    'publicite' => ['Publicité', '6278', false, '4454'],
    'telephone' => ['Téléphone et internet', '6281', false, '4454'],
    'frais_bancaires' => ['Frais bancaires', '6318', false, '4454'],
    'honoraires' => ['Honoraires (comptable, avocat…)', '6324', false, '4454'],
    'patente' => ['Patente et licences', '6412', false, null],
    'impots' => ['Autres impôts et taxes', '6418', false, null],
    'salaires' => ['Salaires', '6611', false, null],
    'charges_sociales' => ['Charges sociales', '6641', false, null],
    'interets' => ['Intérêts d’emprunt', '6712', false, null],
    'autres_depenses' => ['Autres dépenses', '6588', false, '4454'],
    'retrait' => ['Retrait de l’exploitant', '1048', false, null],
    'remboursement' => ['Remboursement d’emprunt', '162', false, null],
];

// Pièce supprimable ici : une recette ou une dépense de cette page (deux lignes : caisse ou banque contre le compte
// d'une nature, journal Caisse ou Banque). Les autres pièces se corrigent dans la saisie du journal ou la facturation.
function rdSupprimable(array $lignes, array $natures): bool
{
    if (count($lignes) !== 2 && count($lignes) !== 3) {
        return false;
    }
    $comptesNatures = array_column($natures, 1);
    $tresorerie = 0;
    $nature = 0;
    $tva = 0;
    foreach ($lignes as $ligne) {
        if (!in_array($ligne['type_journal'] ?? '', ['Caisse', 'Banque'], true)) {
            return false;
        }
        if (preg_match('/^5[27]/', (string) $ligne['compte'])) {
            $tresorerie++;
        } elseif (in_array((string) $ligne['compte'], $comptesNatures, true)) {
            $nature++;
        } elseif (preg_match('/^44[35]/', (string) $ligne['compte'])) {
            $tva++;
        }
    }
    return $tresorerie === 1 && $nature === 1 && $tva === count($lignes) - 2;
}

// Nature affichée dans la liste : le compte de charge ou de produit, avec la mention de la TVA s'il y en a.
function rdNature(array $autres): string
{
    $tva = array_filter($autres, static fn($l) => preg_match('/^44[35]/', (string) $l['compte']));
    $hors = array_values(array_filter($autres, static fn($l) => !preg_match('/^44[35]/', (string) $l['compte'])));
    if (count($hors) !== 1) {
        return 'Plusieurs comptes';
    }
    $montantTva = 0.0;
    foreach ($tva as $ligne) {
        $montantTva += (float) $ligne['debit'] + (float) $ligne['credit'];
    }
    return $hors[0]['compte'] . ' — ' . $hors[0]['intitule_compte'] . ($montantTva > 0 ? ' (dont TVA ' . montantFormate($montantTva) . ')' : '');
}

$erreur = '';
$succes = (string) ($_SESSION['flash_rd'] ?? '');
unset($_SESSION['flash_rd']);
if (!empty($_SESSION['flash_rd_erreur'])) {
    $erreur = (string) $_SESSION['flash_rd_erreur'];
    unset($_SESSION['flash_rd_erreur']);
}
$natures = [];
$tauxTva = 18.0;
$tresoreries = [];
$mouvements = [];
$soldes = [];
$mois = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['mois'] ?? '')) ? (string) $_GET['mois'] : date('Y-m');
$saisie = $_SESSION['rd_saisie'] ?? [];
unset($_SESSION['rd_saisie']);

try {
    $pdo = auditConnexionBase();

    // Comptes imputables du plan (natures disponibles, caisses et banques).
    $plan = [];
    foreach ($pdo->query("SELECT TRIM(code) AS code, MAX(TRIM(libelle)) AS libelle FROM comptes_syscohada8
            WHERE piece = 0 AND compte_mouvement = 1 AND TRIM(code) <> '' GROUP BY TRIM(code)") as $ligne) {
        $plan[(string) $ligne['code']] = (string) $ligne['libelle'];
    }
    foreach (RD_NATURES as $cle => [$libelle, $compte, $recette, $compteTva]) {
        if (isset($plan[$compte])) {
            $natures[$cle] = [$libelle, $compte, $recette, $compteTva !== null && isset($plan[$compteTva]) ? $compteTva : null];
        }
    }
    // Taux de TVA : celui des paramètres de la facturation (18 % par défaut).
    try {
        $taux = $pdo->query('SELECT taux_tva FROM facturation_parametres WHERE id = 1')->fetchColumn();
        if ($taux !== false && (float) $taux > 0) {
            $tauxTva = (float) $taux;
        }
    } catch (PDOException $e) {
        // facturation pas encore paramétrée
    }
    foreach ($plan as $code => $libelle) {
        if (preg_match('/^5[27][0-9]{2,}$/', (string) $code)) {
            $tresoreries[(string) $code] = $libelle;
        }
    }
    ksort($tresoreries, SORT_STRING);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'enregistrer') {
                $_SESSION['rd_saisie'] = array_intersect_key($_POST, array_flip(['sens', 'date', 'nature', 'libelle', 'montant', 'tresorerie', 'tva']));
                $date = (string) ($_POST['date'] ?? '');
                if (!DateTimeImmutable::createFromFormat('!Y-m-d', $date)) {
                    throw new RuntimeException('La date est invalide.');
                }
                $erreurDate = controlerDateSaisie($pdo, $date);
                if ($erreurDate !== null) {
                    throw new RuntimeException($erreurDate);
                }
                $cle = (string) ($_POST['nature'] ?? '');
                if (!isset($natures[$cle])) {
                    throw new RuntimeException('Choisissez la nature de la recette ou de la dépense.');
                }
                [$libelleNature, $compteNature, $estRecette, $compteTva] = $natures[$cle];
                if (($_POST['sens'] ?? '') !== ($estRecette ? 'recette' : 'depense')) {
                    throw new RuntimeException('La nature choisie ne correspond pas au type (recette ou dépense).');
                }
                $compteTresorerie = (string) ($_POST['tresorerie'] ?? '');
                if (!isset($tresoreries[$compteTresorerie])) {
                    throw new RuntimeException('Choisissez la caisse ou la banque.');
                }
                $montant = montantArrondi(montantSaisi($_POST['montant'] ?? '') ?? 0);
                if ($montant <= 0) {
                    throw new RuntimeException('Le montant doit être supérieur à zéro.');
                }
                // TVA comprise : le montant payé (TTC) est réparti entre hors taxe et TVA (443… ou 445…).
                $montantHt = $montant;
                $montantTva = 0.0;
                if (!empty($_POST['tva']) && $compteTva !== null) {
                    $montantHt = montantArrondi($montant * 100 / (100 + $tauxTva));
                    $montantTva = montantArrondi($montant - $montantHt);
                }
                $journal = str_starts_with($compteTresorerie, '57') ? 'Caisse' : 'Banque';
                $codeJournal = journauxSaisie($pdo)[$journal] ?? ($journal === 'Caisse' ? 'CA' : 'BQ');
                $refus = refusAjoutJournal($pdo, $journal, $date);
                if ($refus !== '') {
                    throw new RuntimeException($refus);
                }
                $libelle = trim((string) ($_POST['libelle'] ?? ''));
                $libelle = mb_substr($libelle !== '' ? $libelle : $libelleNature, 0, 255);

                assurerCompteurPieces($pdo);
                $insertion = $pdo->prepare('INSERT INTO comptes_syscohada8
                    (date, compte, intitule_compte, libelle_piece, piece, debit, credit, type_journal, code_journal, annee, mois)
                    VALUES (:date, :compte, :intitule, :libelle, :piece, :debit, :credit, :journal, :code, :annee, :mois)');
                $pdo->beginTransaction();
                try {
                    $piece = prochainNumeroPiece($pdo);
                    // Recette : caisse/banque au débit, nature au crédit. Dépense : l'inverse. Ligne de débit en premier.
                    $ligneTva = $montantTva > 0 ? [[$compteTva, $plan[$compteTva], $estRecette ? 0 : $montantTva, $estRecette ? $montantTva : 0]] : [];
                    $lignes = $estRecette
                        ? array_merge([[$compteTresorerie, $tresoreries[$compteTresorerie], $montant, 0], [$compteNature, $plan[$compteNature], 0, $montantHt]], $ligneTva)
                        : array_merge([[$compteNature, $plan[$compteNature], $montantHt, 0]], $ligneTva, [[$compteTresorerie, $tresoreries[$compteTresorerie], 0, $montant]]);
                    foreach ($lignes as [$compte, $intitule, $debit, $credit]) {
                        $insertion->execute([':date' => $date, ':compte' => (int) $compte, ':intitule' => mb_substr($intitule, 0, 255),
                            ':libelle' => $libelle, ':piece' => $piece, ':debit' => $debit, ':credit' => $credit, ':journal' => $journal,
                            ':code' => $codeJournal, ':annee' => (int) substr($date, 0, 4), ':mois' => (int) substr($date, 5, 2)]);
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
                unset($_SESSION['rd_saisie']);
                $_SESSION['flash_rd'] = ($estRecette ? 'Recette' : 'Dépense') . ' de ' . montantFormate($montant) . ' enregistrée (pièce '
                    . $piece . ', journal ' . $journal . ')'
                    . ($montantTva > 0 ? ' : ' . montantFormate($montantHt) . ' hors taxe + ' . montantFormate($montantTva) . ' de TVA ('
                        . $compteTva . '), reprise dans la gestion de la TVA.' : '.');
                header('Location: recettes_depenses.php?mois=' . substr($date, 0, 7), true, 303);
                exit;
            }

            if ($action === 'supprimer') {
                $piece = (int) ($_POST['piece'] ?? 0);
                $stmt = $pdo->prepare('SELECT CAST(compte AS CHAR) AS compte, TRIM(type_journal) AS type_journal, date FROM comptes_syscohada8 WHERE piece = :piece');
                $stmt->execute([':piece' => $piece]);
                $lignes = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if ($piece <= 0 || !rdSupprimable($lignes, $natures)) {
                    throw new RuntimeException('Seule une recette ou une dépense saisie ici peut être supprimée (corrigez les autres pièces dans la saisie du journal).');
                }
                try {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM documents_reglements WHERE piece = :piece');
                    $stmt->execute([':piece' => $piece]);
                    if ((int) $stmt->fetchColumn() > 0) {
                        throw new RuntimeException('Cette pièce est le règlement d’une facture : supprimez-la depuis la facturation.');
                    }
                } catch (PDOException $e) {
                    // pas encore de règlements de factures
                }
                $refus = refusModificationPiece($pdo, $piece);
                if ($refus !== '') {
                    throw new RuntimeException($refus);
                }
                if (controlerDateSaisie($pdo, (string) $lignes[0]['date']) !== null) {
                    throw new RuntimeException('Cette pièce n’appartient pas à l’exercice en cours : elle ne peut plus être supprimée.');
                }
                $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE piece = :piece')->execute([':piece' => $piece]);
                $_SESSION['flash_rd'] = 'Pièce ' . $piece . ' supprimée.';
                header('Location: recettes_depenses.php?mois=' . substr((string) $lignes[0]['date'], 0, 7), true, 303);
                exit;
            }
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            $_SESSION['flash_rd_erreur'] = $e->getMessage();
            header('Location: recettes_depenses.php?mois=' . $mois, true, 303);
            exit;
        }
    }

    // Recettes et dépenses du mois : toutes les pièces qui font entrer ou sortir de l'argent (caisse ou banque).
    $debutMois = $mois . '-01';
    $finMois = date('Y-m-t', strtotime($debutMois));
    $stmt = $pdo->prepare("SELECT date, piece, CAST(compte AS CHAR) AS compte, intitule_compte, libelle_piece, debit, credit,
            TRIM(type_journal) AS type_journal
        FROM comptes_syscohada8
        WHERE date BETWEEN :debut AND :fin AND piece <> 0 AND compte > 0 AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)
        ORDER BY date DESC, piece DESC, debit DESC, id");
    $stmt->execute([':debut' => $debutMois, ':fin' => $finMois]);
    $pieces = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $pieces[(int) $ligne['piece']][] = $ligne;
    }
    foreach ($pieces as $piece => $lignes) {
        $tresorerie = array_values(array_filter($lignes, static fn($l) => preg_match('/^5[27]/', (string) $l['compte'])));
        $autres = array_values(array_filter($lignes, static fn($l) => !preg_match('/^5[27]/', (string) $l['compte'])));
        if (!$tresorerie || !$autres) {
            continue;
        }
        $net = 0.0;
        foreach ($tresorerie as $ligne) {
            $net += (float) $ligne['debit'] - (float) $ligne['credit'];
        }
        if (abs($net) < 0.005) {
            continue;
        }
        $mouvements[] = [
            'date' => (string) $lignes[0]['date'],
            'piece' => $piece,
            'libelle' => (string) $lignes[0]['libelle_piece'],
            'nature' => rdNature($autres),
            'tresorerie' => implode(', ', array_unique(array_column($tresorerie, 'intitule_compte'))),
            'recette' => $net > 0 ? $net : 0.0,
            'depense' => $net < 0 ? -$net : 0.0,
            'supprimable' => rdSupprimable($lignes, $natures),
        ];
    }

    // Soldes actuels des caisses et banques.
    foreach ($pdo->query("SELECT CAST(compte AS CHAR) AS compte, SUM(COALESCE(debit, 0) - COALESCE(credit, 0)) AS solde
            FROM comptes_syscohada8 WHERE piece <> 0 AND date IS NOT NULL AND date <= CURDATE()
              AND (CAST(compte AS CHAR) LIKE '52%' OR CAST(compte AS CHAR) LIKE '57%')
              AND piece NOT IN (SELECT piece_ouverture FROM exercices_comptables UNION SELECT COALESCE(piece_cloture, 0) FROM exercices_comptables)
            GROUP BY compte ORDER BY compte") as $ligne) {
        $soldes[(string) $ligne['compte']] = (float) $ligne['solde'];
    }
} catch (Throwable $e) {
    error_log('Recettes et dépenses : ' . $e->getMessage());
    $erreur = $erreur !== '' ? $erreur : 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}

$csrf = $_SESSION['csrf_auth'] ?? '';
$sens = ($saisie['sens'] ?? 'depense') === 'recette' ? 'recette' : 'depense';
$totalRecettes = array_sum(array_column($mouvements, 'recette'));
$totalDepenses = array_sum(array_column($mouvements, 'depense'));
$nomsMois = ['01' => 'janvier', '02' => 'février', '03' => 'mars', '04' => 'avril', '05' => 'mai', '06' => 'juin', '07' => 'juillet',
    '08' => 'août', '09' => 'septembre', '10' => 'octobre', '11' => 'novembre', '12' => 'décembre'];
$libelleMois = $nomsMois[substr($mois, 5, 2)] . ' ' . substr($mois, 0, 4);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Recettes et dépenses</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .rd-wrap { width: min(1100px, calc(100% - 32px)); margin: 24px auto 60px; }
  .rd-card { margin-bottom: 22px; padding: 22px 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .rd-card h1, .rd-card h2 { margin: 0 0 10px; color: #333; }
  .rd-card p { color: #555; line-height: 1.5; }
  .notice { margin: 12px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .sens { display: inline-flex; margin-bottom: 14px; border: 1px solid #aaa; border-radius: 6px; overflow: hidden; }
  .sens label { padding: 9px 22px; background: #fff; cursor: pointer; font-weight: 700; color: #555; }
  .sens input { position: absolute; opacity: 0; pointer-events: none; }
  .sens input:checked + span { color: #fff; }
  .sens label:has(input:checked) { background: #686868; color: #fff; }
  .sens label.recette:has(input:checked) { background: #2f7d32; }
  .sens label.depense:has(input:checked) { background: #b3261e; }
  .rd-form { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
  .rd-form .c-date { flex: 0 0 160px; }
  .rd-form .c-nature { flex: 1 1 220px; }
  .rd-form .large { flex: 2 1 240px; }
  .rd-form .c-montant { flex: 0 0 150px; }
  .rd-form .c-tresorerie { flex: 1 1 230px; }
  .rd-form .c-tva { flex: 0 0 auto; }
  .rd-form .c-tva .case { display: flex; align-items: center; gap: 6px; min-height: 38px; padding: 0 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font-weight: 400; white-space: nowrap; }
  .rd-form .c-tva input { width: auto; min-height: 0; }
  .rd-form .c-tva.inactive .case { background: #eee; color: #999; cursor: not-allowed; }
  .rd-form input, .rd-form select { width: 100%; box-sizing: border-box; }
  .rd-form label.champ { display: grid; gap: 5px; font-size: 13px; font-weight: 700; color: #444; }
  .rd-form input, .rd-form select { min-height: 38px; padding: 6px 9px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; font-weight: 400; }
  .bouton { min-height: 38px; padding: 7px 18px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton:hover { background: #d9690b; }
  .lien-supprimer { padding: 4px 10px; border: 1px solid #c9a0a0; border-radius: 4px; background: #fff; color: #8a1f1f; font: inherit; font-size: 13px; cursor: pointer; }
  .soldes { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 6px; }
  .soldes div { flex: 1 1 200px; padding: 12px 14px; border: 1px solid #d4d4d4; border-left: 6px solid #f28c1b; border-radius: 6px; background: #fff; }
  .soldes span { display: block; color: #666; font-size: 13px; }
  .soldes strong { font-size: 18px; }
  .filtre { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 12px; }
  .filtre input { min-height: 36px; padding: 5px 8px; border: 1px solid #aaa; border-radius: 4px; font: inherit; }
  .rd-table { width: 100%; border-collapse: collapse; background: #fff; }
  .rd-table th, .rd-table td { padding: 8px 10px; border: 1px solid #d2d2d2; text-align: left; vertical-align: middle; }
  .rd-table th { background: #686868; color: #fff; }
  .rd-table td.num { text-align: right; white-space: nowrap; }
  .rd-table td.recette { color: #2f7d32; font-weight: 700; }
  .rd-table td.depense { color: #b3261e; font-weight: 700; }
  .rd-table tr.total td { background: #f1f1f1; font-weight: 700; }
  .table-scroll { overflow-x: auto; }
  .vide { padding: 18px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
  @media (max-width: 600px) { .rd-form > * { flex: 1 1 100% !important; } }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">Recettes et dépenses</div>
<main class="rd-wrap">
  <section class="rd-card">
    <h1>Recettes et dépenses</h1>
    <p>Comptabilité simplifiée : notez l’argent qui entre et qui sort de la caisse ou de la banque, sans facture.
      L’écriture comptable est passée automatiquement et apparaît dans tous les états, dont le
      <a href="etats_smt.php">système minimal de trésorerie</a>. Saisissez le montant payé (TTC). Si votre entreprise est assujettie
      à la TVA, cochez « TVA comprise » : la TVA est alors séparée et reprise dans la <a href="gestion_tva.php">gestion de la TVA</a>.</p>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo rdEchapper($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo rdEchapper($erreur); ?></div><?php endif; ?>

    <?php if (!$tresoreries): ?>
      <div class="vide">Aucun compte de caisse ou de banque (57… ou 52…) dans le plan comptable.</div>
    <?php else: ?>
    <form method="post" action="recettes_depenses.php?mois=<?php echo rdEchapper($mois); ?>" id="form-rd">
      <input type="hidden" name="csrf_token" value="<?php echo rdEchapper($csrf); ?>">
      <input type="hidden" name="action" value="enregistrer">
      <div class="sens" role="radiogroup" aria-label="Type d’opération">
        <label class="recette"><input type="radio" name="sens" value="recette" <?php echo $sens === 'recette' ? 'checked' : ''; ?>><span>+ Recette</span></label>
        <label class="depense"><input type="radio" name="sens" value="depense" <?php echo $sens === 'depense' ? 'checked' : ''; ?>><span>− Dépense</span></label>
      </div>
      <div class="rd-form">
        <label class="champ c-date">Date
          <input type="date" name="date" value="<?php echo rdEchapper($saisie['date'] ?? date('Y-m-d')); ?>" max="<?php echo date('Y-m-d'); ?>" required>
        </label>
        <label class="champ c-nature">Nature
          <select name="nature" id="rd-nature" required>
            <option value="">— Choisir —</option>
            <?php foreach ($natures as $cle => [$libelle, $compte, $recette, $compteTva]): ?>
              <option value="<?php echo rdEchapper($cle); ?>" data-sens="<?php echo $recette ? 'recette' : 'depense'; ?>" data-tva="<?php echo $compteTva !== null ? '1' : '0'; ?>"
                <?php echo ($saisie['nature'] ?? '') === $cle ? 'selected' : ''; ?>><?php echo rdEchapper($libelle); ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="champ large">Libellé (facultatif)
          <input type="text" name="libelle" maxlength="255" placeholder="ex. Loyer de décembre, vente au marché…" value="<?php echo rdEchapper($saisie['libelle'] ?? ''); ?>">
        </label>
        <label class="champ c-montant">Montant (<?php echo rdEchapper(monnaieDevise()); ?>)
          <input type="number" name="montant" min="0" step="<?php echo montantPas(); ?>" required value="<?php echo rdEchapper($saisie['montant'] ?? ''); ?>">
        </label>
        <label class="champ c-tva" id="rd-tva">TVA
          <span class="case"><input type="checkbox" name="tva" value="1" <?php echo !empty($saisie['tva']) ? 'checked' : ''; ?>>
            <?php echo rdEchapper(rtrim(rtrim(number_format($tauxTva, 2, ',', ''), '0'), ',')); ?> % comprise</span>
        </label>
        <label class="champ c-tresorerie">Caisse ou banque
          <select name="tresorerie" required>
            <?php foreach ($tresoreries as $code => $libelle): ?>
              <option value="<?php echo rdEchapper($code); ?>" <?php echo (string) ($saisie['tresorerie'] ?? '5711') === (string) $code ? 'selected' : ''; ?>><?php echo rdEchapper($code . ' — ' . $libelle); ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="bouton" type="submit">Enregistrer</button>
      </div>
    </form>
    <?php endif; ?>
  </section>

  <section class="rd-card">
    <h2>Soldes actuels</h2>
    <div class="soldes">
      <?php if (!$soldes): ?><div><span>Caisse et banque</span><strong>0</strong></div><?php endif; ?>
      <?php foreach ($soldes as $code => $solde): ?>
        <div><span><?php echo rdEchapper($code . ' — ' . ($tresoreries[$code] ?? '')); ?></span><strong><?php echo montantFormate($solde); ?></strong></div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="rd-card">
    <h2>Mouvements de <?php echo rdEchapper($libelleMois); ?></h2>
    <form class="filtre" method="get" action="recettes_depenses.php">
      <label for="mois"><strong>Mois</strong></label>
      <input type="month" id="mois" name="mois" value="<?php echo rdEchapper($mois); ?>">
      <button class="bouton" type="submit">Afficher</button>
    </form>
    <?php if (!$mouvements): ?>
      <div class="vide">Aucune recette ni dépense ce mois-ci.</div>
    <?php else: ?>
      <div class="table-scroll"><table class="rd-table">
        <thead><tr><th>Date</th><th>Pièce</th><th>Libellé</th><th>Nature</th><th>Caisse / banque</th><th class="num">Recette</th><th class="num">Dépense</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($mouvements as $ligne): ?>
            <tr>
              <td><?php echo rdEchapper(date('d/m/Y', strtotime($ligne['date']))); ?></td>
              <td><?php echo (int) $ligne['piece']; ?></td>
              <td><?php echo rdEchapper($ligne['libelle']); ?></td>
              <td><?php echo rdEchapper($ligne['nature']); ?></td>
              <td><?php echo rdEchapper($ligne['tresorerie']); ?></td>
              <td class="num recette"><?php echo $ligne['recette'] > 0 ? montantFormate($ligne['recette']) : ''; ?></td>
              <td class="num depense"><?php echo $ligne['depense'] > 0 ? montantFormate($ligne['depense']) : ''; ?></td>
              <td>
                <?php if ($ligne['supprimable']): ?>
                  <form method="post" action="recettes_depenses.php?mois=<?php echo rdEchapper($mois); ?>" onsubmit="return confirm('Supprimer la pièce <?php echo (int) $ligne['piece']; ?> ?');">
                    <input type="hidden" name="csrf_token" value="<?php echo rdEchapper($csrf); ?>">
                    <input type="hidden" name="action" value="supprimer">
                    <input type="hidden" name="piece" value="<?php echo (int) $ligne['piece']; ?>">
                    <button class="lien-supprimer" type="submit">Supprimer</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr class="total"><td colspan="5">Total du mois</td><td class="num"><?php echo montantFormate($totalRecettes); ?></td><td class="num"><?php echo montantFormate($totalDepenses); ?></td><td></td></tr>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
</main>
</div>
<script>
(function () {
    // N'affiche que les natures du type choisi (recette ou dépense).
    var form = document.getElementById('form-rd');
    if (!form) { return; }
    var nature = document.getElementById('rd-nature');
    function filtrer() {
        var sens = form.querySelector('input[name="sens"]:checked').value;
        Array.prototype.forEach.call(nature.options, function (option) {
            var visible = !option.value || option.getAttribute('data-sens') === sens;
            option.hidden = !visible;
            option.disabled = !visible;
        });
        if (nature.selectedOptions[0] && nature.selectedOptions[0].disabled) { nature.value = ''; }
        afficherTva();
    }
    var caseTva = document.getElementById('rd-tva');
    function afficherTva() {
        var option = nature.selectedOptions[0];
        var possible = option && option.getAttribute('data-tva') === '1';
        var coche = caseTva.querySelector('input');
        coche.disabled = !possible;
        if (!possible) { coche.checked = false; }
        caseTva.classList.toggle('inactive', !possible);
        caseTva.title = possible ? '' : (option && option.value ? 'Pas de TVA sur cette nature' : 'Choisissez d’abord la nature');
    }
    nature.addEventListener('change', afficherTva);
    form.querySelectorAll('input[name="sens"]').forEach(function (radio) { radio.addEventListener('change', filtrer); });
    filtrer();
})();
</script>
</body>
</html>
