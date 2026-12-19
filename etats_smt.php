<?php
require_once __DIR__ . '/auth_guard.php';
exigerCsrfPost();

// Système minimal de trésorerie (SMT) du SYSCOHADA révisé, pour les très petites entités.
// Les états sont tirés des écritures déjà saisies :
//  - livre de trésorerie : recettes et dépenses des comptes de trésorerie (51 à 57), classées d'après la contrepartie ;
//  - compte de résultat SMT : recettes − dépenses d'activité, corrigées en fin d'exercice des variations de stocks,
//    de créances et de dettes, et des dotations ;
//  - bilan SMT : soldes cumulés à la fin de l'exercice (pièces d'à-nouveau des clôtures exclues, comme dans les
//    états financiers du système normal).

function smtEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function smtCommence(string $code, array $prefixes): bool
{
    foreach ($prefixes as $prefixe) {
        if (strncmp($code, (string) $prefixe, strlen((string) $prefixe)) === 0) {
            return true;
        }
    }
    return false;
}

// Comptes de trésorerie : 51 à 57 (hors 50 titres de placement, 58 virements internes, 59 dépréciations).
function smtTresorerie(string $code): bool
{
    return smtCommence($code, ['51', '52', '53', '54', '55', '56', '57']);
}

const SMT_RECETTES = ['ventes' => 'Recettes sur ventes ou prestations', 'autres_recettes' => 'Autres recettes d’activité'];
const SMT_DEPENSES = [
    'achats' => 'Dépenses sur achats',
    'loyers' => 'Dépenses sur loyers',
    'salaires' => 'Dépenses sur salaires et charges sociales',
    'impots' => 'Dépenses sur impôts et taxes',
    'interets' => 'Charges d’intérêts',
    'autres_depenses' => 'Autres dépenses d’activité',
];
const SMT_HORS_ACTIVITE = [
    'apports' => 'Apports et retraits de l’exploitant',
    'emprunts' => 'Emprunts reçus ou remboursés',
    'investissements' => 'Acquisitions et cessions d’immobilisations',
];

// Catégorie de la contrepartie d'un encaissement ou d'un décaissement. $entree : l'opération fait entrer de l'argent.
function smtCategorie(string $code, bool $entree): string
{
    if (smtCommence($code, ['10', '11', '12', '13', '14', '15', '46'])) {
        return 'apports';
    }
    if (smtCommence($code, ['16', '17', '18', '19'])) {
        return 'emprunts';
    }
    if (smtCommence($code, ['2', '48'])) {
        return 'investissements';
    }
    if (smtCommence($code, ['70', '41'])) {
        return 'ventes';
    }
    if (smtCommence($code, ['60', '40'])) {
        return 'achats';
    }
    if (smtCommence($code, ['622'])) {
        return 'loyers';
    }
    if (smtCommence($code, ['66', '42', '43'])) {
        return 'salaires';
    }
    if (smtCommence($code, ['64', '44'])) {
        return 'impots';
    }
    if (smtCommence($code, ['67'])) {
        return 'interets';
    }
    if (smtCommence($code, ['6', '81', '83', '85', '87', '89'])) {
        return 'autres_depenses';
    }
    if (smtCommence($code, ['7', '82', '84', '86', '88'])) {
        return 'autres_recettes';
    }
    return $entree ? 'autres_recettes' : 'autres_depenses';
}

// Soldes (débit − crédit) des comptes 1 à 5 cumulés jusqu'à une date, et résultat (crédit − débit des comptes 6 à 8)
// avant une date : celui des exercices antérieurs.
function smtSoldes(PDO $pdo, string $date, string $exclusion): array
{
    $stmt = $pdo->prepare("SELECT CAST(compte AS CHAR) AS code, SUM(COALESCE(debit, 0) - COALESCE(credit, 0)) AS solde
        FROM comptes_syscohada8
        WHERE date IS NOT NULL AND date <= :date AND compte > 0 AND LEFT(CAST(compte AS CHAR), 1) IN ('1', '2', '3', '4', '5') $exclusion
        GROUP BY compte");
    $stmt->execute([':date' => $date]);
    $soldes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $solde = montantArrondi((float) $ligne['solde']);
        if ($solde != 0) {
            $soldes[(string) $ligne['code']] = $solde;
        }
    }
    return $soldes;
}

// Postes du bilan SMT à partir des soldes.
function smtBilan(array $soldes): array
{
    $postes = ['immobilisations' => 0.0, 'stocks' => 0.0, 'clients' => 0.0, 'autres_creances' => 0.0, 'tresorerie_actif' => 0.0,
        'capitaux' => 0.0, 'emprunts' => 0.0, 'fournisseurs' => 0.0, 'autres_dettes' => 0.0, 'tresorerie_passif' => 0.0];
    foreach ($soldes as $code => $solde) {
        $code = (string) $code;
        if ($code[0] === '1') {
            $postes[smtCommence($code, ['16', '17', '18', '19']) ? 'emprunts' : 'capitaux'] -= $solde;
        } elseif ($code[0] === '2') {
            $postes['immobilisations'] += $solde; // 28 et 29 (créditeurs) viennent en déduction
        } elseif ($code[0] === '3') {
            $postes['stocks'] += $solde;
        } elseif ($code[0] === '4') {
            if ($solde > 0) {
                $postes[smtCommence($code, ['41']) ? 'clients' : 'autres_creances'] += $solde;
            } else {
                $postes[smtCommence($code, ['40']) ? 'fournisseurs' : 'autres_dettes'] -= $solde;
            }
        } elseif (smtCommence($code, ['50', '58', '59'])) {
            $postes['tresorerie_actif'] += $solde; // titres, virements internes, dépréciations : en net à l'actif
        } elseif ($solde > 0) {
            $postes['tresorerie_actif'] += $solde;
        } else {
            $postes['tresorerie_passif'] -= $solde;
        }
    }
    return $postes;
}

// Créances et dettes d'activité (classe 4 hors associés 46 et fournisseurs d'investissements 48), stocks nets.
function smtCreancesDettes(array $soldes): array
{
    $resultat = ['stocks' => 0.0, 'creances' => 0.0, 'dettes' => 0.0];
    foreach ($soldes as $code => $solde) {
        $code = (string) $code;
        if ($code[0] === '3') {
            $resultat['stocks'] += $solde;
        } elseif ($code[0] === '4' && !smtCommence($code, ['46', '48'])) {
            if ($solde > 0) {
                $resultat['creances'] += $solde;
            } else {
                $resultat['dettes'] -= $solde;
            }
        }
    }
    return $resultat;
}

$erreur = '';
$exercices = [];
$exerciceChoisi = 0;
$periode = ['debut' => '', 'fin' => ''];
$identite = ['denomination' => '', 'identifiant_fiscal' => '', 'rccm' => '', 'adresse' => ''];
$journal = [];
$recettes = array_fill_keys(array_keys(SMT_RECETTES), 0.0);
$depenses = array_fill_keys(array_keys(SMT_DEPENSES), 0.0);
$horsActivite = array_fill_keys(array_keys(SMT_HORS_ACTIVITE), 0.0);
$comptesTresorerie = [];
$bilan = [];
$cr = [];
$chiffreAffaires = 0.0;
$devise = monnaieDevise();

try {
    $pdo = auditConnexionBase();
    $tableExiste = static fn(string $table) => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($table))->fetchColumn() > 0;

    if ($tableExiste('entite_identification')) {
        $ligne = $pdo->query('SELECT denomination, identifiant_fiscal, rccm, adresse FROM entite_identification WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($ligne) {
            $identite = $ligne + $identite;
        }
    }

    // Exercices : ceux définis (« Créer un exercice »), puis les années civiles avec écritures qui ne les chevauchent pas.
    if ($tableExiste('exercices_periodes')) {
        foreach ($pdo->query('SELECT exercice, date_debut, date_fin FROM exercices_periodes') as $ligne) {
            $exercices[(int) $ligne['exercice']] = ['debut' => (string) $ligne['date_debut'], 'fin' => (string) $ligne['date_fin']];
        }
    }
    $definis = $exercices;
    foreach ($pdo->query('SELECT DISTINCT YEAR(date) AS annee FROM comptes_syscohada8 WHERE date IS NOT NULL
            AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)') as $ligne) {
        $annee = (int) $ligne['annee'];
        if ($annee < 2000 || $annee > 2100 || isset($exercices[$annee])) {
            continue;
        }
        $chevauche = false;
        foreach ($definis as $definition) {
            if ($definition['debut'] <= $annee . '-12-31' && $definition['fin'] >= $annee . '-01-01') {
                $chevauche = true;
            }
        }
        if (!$chevauche) {
            $exercices[$annee] = ['debut' => $annee . '-01-01', 'fin' => $annee . '-12-31'];
        }
    }
    if (!$exercices) {
        $exercices[(int) date('Y')] = ['debut' => date('Y') . '-01-01', 'fin' => date('Y') . '-12-31'];
    }
    krsort($exercices);
    $parDefaut = array_key_first($exercices);
    $aujourdhui = date('Y-m-d');
    foreach ($exercices as $numero => $definition) {
        if ($aujourdhui >= $definition['debut'] && $aujourdhui <= $definition['fin']) {
            $parDefaut = $numero;
        }
    }
    $exerciceChoisi = (int) ($_GET['exercice'] ?? $parDefaut);
    if (!isset($exercices[$exerciceChoisi])) {
        $exerciceChoisi = $parDefaut;
    }
    $periode = $exercices[$exerciceChoisi];
    if ($tableExiste('exercices_periodes')) {
        $stmt = $pdo->prepare('SELECT devise FROM exercices_periodes WHERE exercice = :exercice');
        $stmt->execute([':exercice' => $exerciceChoisi]);
        $devise = (string) ($stmt->fetchColumn() ?: $devise);
    }

    // Pièces d'à-nouveau générées par les clôtures : exclues (elles reprennent des soldes déjà comptés).
    $piecesExclues = [];
    if ($tableExiste('exercices_comptables')) {
        foreach ($pdo->query('SELECT piece_cloture, piece_ouverture FROM exercices_comptables') as $ligne) {
            foreach ([$ligne['piece_cloture'], $ligne['piece_ouverture']] as $piece) {
                if (!empty($piece)) {
                    $piecesExclues[] = (int) $piece;
                }
            }
        }
    }
    $exclusion = $piecesExclues ? ' AND piece NOT IN (' . implode(',', $piecesExclues) . ')' : '';

    // 1. Livre de trésorerie.
    $stmt = $pdo->prepare("SELECT date, piece, CAST(compte AS CHAR) AS code, intitule_compte, libelle_piece, debit, credit
        FROM comptes_syscohada8
        WHERE date BETWEEN :debut AND :fin AND compte > 0 AND piece <> 0 AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0) $exclusion
        ORDER BY date, piece, id");
    $stmt->execute([':debut' => $periode['debut'], ':fin' => $periode['fin']]);
    $pieces = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $pieces[(int) $ligne['piece']][] = $ligne;
    }
    foreach ($pieces as $numeroPiece => $lignes) {
        $tresorerie = array_values(array_filter($lignes, static fn($l) => smtTresorerie((string) $l['code'])));
        $autres = array_values(array_filter($lignes, static fn($l) => !smtTresorerie((string) $l['code']) && !smtCommence((string) $l['code'], ['58'])));
        if (!$tresorerie || !$autres) {
            continue; // pas de mouvement de trésorerie, ou simple virement entre comptes de trésorerie
        }
        $net = 0.0;
        foreach ($tresorerie as $ligne) {
            $net += (float) $ligne['debit'] - (float) $ligne['credit'];
            $comptesTresorerie[(string) $ligne['code']]['intitule'] = (string) $ligne['intitule_compte'];
        }
        $net = montantArrondi($net);
        if ($net == 0) {
            continue;
        }
        $entree = $net > 0;
        // TVA facturée ou récupérable : rattachée à l'opération principale de la pièce (achat ou vente TTC).
        $principale = null;
        foreach ($autres as $ligne) {
            if (!smtCommence((string) $ligne['code'], ['443', '445'])
                && ($principale === null || abs((float) $ligne['debit'] - (float) $ligne['credit']) > abs((float) $principale['debit'] - (float) $principale['credit']))) {
                $principale = $ligne;
            }
        }
        $repartition = [];
        foreach ($autres as $ligne) {
            $code = (string) $ligne['code'];
            $base = smtCommence($code, ['443', '445']) && $principale !== null ? (string) $principale['code'] : $code;
            $categorie = smtCategorie($base, $entree);
            $repartition[$categorie] = ($repartition[$categorie] ?? 0) + (float) $ligne['credit'] - (float) $ligne['debit'];
        }
        foreach ($repartition as $categorie => $montant) {
            if (isset($recettes[$categorie])) {
                $recettes[$categorie] += $montant;
            } elseif (isset($depenses[$categorie])) {
                $depenses[$categorie] -= $montant;
            } else {
                $horsActivite[$categorie] += $montant;
            }
        }
        arsort($repartition);
        $categoriePrincipale = $entree ? array_key_first($repartition) : array_key_last($repartition);
        $journal[] = [
            'date' => (string) $tresorerie[0]['date'],
            'piece' => $numeroPiece,
            'libelle' => (string) ($tresorerie[0]['libelle_piece'] !== '' ? $tresorerie[0]['libelle_piece'] : $autres[0]['intitule_compte']),
            'compte' => implode(', ', array_unique(array_map(static fn($l) => (string) $l['code'], $tresorerie))),
            'categorie' => SMT_RECETTES[$categoriePrincipale] ?? SMT_DEPENSES[$categoriePrincipale] ?? SMT_HORS_ACTIVITE[$categoriePrincipale] ?? '',
            'recette' => $entree ? $net : 0.0,
            'depense' => $entree ? 0.0 : -$net,
        ];
    }

    // 2. Soldes de début et de fin.
    $veille = (new DateTimeImmutable($periode['debut']))->modify('-1 day')->format('Y-m-d');
    $soldesDebut = smtSoldes($pdo, $veille, $exclusion);
    $soldesFin = smtSoldes($pdo, $periode['fin'], $exclusion);
    foreach ($comptesTresorerie as $code => $infos) {
        $comptesTresorerie[$code]['debut'] = $soldesDebut[$code] ?? 0.0;
        $comptesTresorerie[$code]['fin'] = $soldesFin[$code] ?? 0.0;
    }
    foreach ($soldesFin + $soldesDebut as $code => $solde) {
        if (smtTresorerie((string) $code) && !isset($comptesTresorerie[$code])) {
            $comptesTresorerie[$code] = ['intitule' => '', 'debut' => $soldesDebut[$code] ?? 0.0, 'fin' => $soldesFin[$code] ?? 0.0];
        }
    }
    ksort($comptesTresorerie, SORT_STRING);

    // Résultat comptable de l'exercice et des exercices antérieurs (comptes 6 à 8), dotations et chiffre d'affaires.
    $stmt = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN date BETWEEN :debut1 AND :fin1 THEN COALESCE(credit, 0) - COALESCE(debit, 0) END), 0) AS resultat,
            COALESCE(SUM(CASE WHEN date < :debut2 THEN COALESCE(credit, 0) - COALESCE(debit, 0) END), 0) AS anterieur,
            COALESCE(SUM(CASE WHEN date BETWEEN :debut3 AND :fin3 AND (LEFT(CAST(compte AS CHAR), 2) IN ('68', '69', '85')
                OR LEFT(CAST(compte AS CHAR), 2) IN ('79', '86')) THEN COALESCE(debit, 0) - COALESCE(credit, 0) END), 0) AS dotations,
            COALESCE(SUM(CASE WHEN date BETWEEN :debut4 AND :fin4 AND LEFT(CAST(compte AS CHAR), 2) = '70'
                THEN COALESCE(credit, 0) - COALESCE(debit, 0) END), 0) AS chiffre_affaires
        FROM comptes_syscohada8
        WHERE date IS NOT NULL AND compte > 0 AND LEFT(CAST(compte AS CHAR), 1) IN ('6', '7', '8') $exclusion");
    $stmt->execute([':debut1' => $periode['debut'], ':fin1' => $periode['fin'], ':debut2' => $periode['debut'],
        ':debut3' => $periode['debut'], ':fin3' => $periode['fin'], ':debut4' => $periode['debut'], ':fin4' => $periode['fin']]);
    $totaux = $stmt->fetch(PDO::FETCH_ASSOC);
    $resultatComptable = montantArrondi((float) $totaux['resultat']);
    $chiffreAffaires = montantArrondi((float) $totaux['chiffre_affaires']);

    // 3. Compte de résultat SMT.
    $totalRecettes = array_sum($recettes);
    $totalDepenses = array_sum($depenses);
    $debut = smtCreancesDettes($soldesDebut);
    $fin = smtCreancesDettes($soldesFin);
    $cr = [
        'total_recettes' => $totalRecettes,
        'total_depenses' => $totalDepenses,
        'solde' => $totalRecettes - $totalDepenses,
        'var_stocks' => $fin['stocks'] - $debut['stocks'],
        'var_creances' => $fin['creances'] - $debut['creances'],
        'var_dettes' => $fin['dettes'] - $debut['dettes'],
        'dotations' => montantArrondi((float) $totaux['dotations']),
    ];
    $cr['resultat'] = montantArrondi($cr['solde'] + $cr['var_stocks'] + $cr['var_creances'] - $cr['var_dettes'] - $cr['dotations']);
    $cr['resultat_comptable'] = $resultatComptable;

    // 4. Bilan SMT.
    $bilan = smtBilan($soldesFin);
    $bilan['capitaux'] += montantArrondi((float) $totaux['anterieur']); // résultats antérieurs non encore affectés
    $bilan['resultat'] = $resultatComptable;
    $bilan['total_actif'] = $bilan['immobilisations'] + $bilan['stocks'] + $bilan['clients'] + $bilan['autres_creances'] + $bilan['tresorerie_actif'];
    $bilan['total_passif'] = $bilan['capitaux'] + $bilan['resultat'] + $bilan['emprunts'] + $bilan['fournisseurs'] + $bilan['autres_dettes'] + $bilan['tresorerie_passif'];
} catch (Throwable $exception) {
    error_log('SMT : ' . $exception->getMessage());
    $erreur = 'Les états du système minimal de trésorerie n’ont pas pu être calculés. Vérifiez la connexion à la base et réessayez.';
}

$m = static fn($valeur): string => montantFormate(montantArrondi((float) $valeur));
$dateFr = static fn(string $date): string => $date !== '' ? date('d/m/Y', strtotime($date)) : '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Système minimal de trésorerie</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .smt-wrap { width: min(1100px, calc(100% - 32px)); margin: 24px auto 60px; }
  .smt-card { margin-bottom: 22px; padding: 22px 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .smt-card h1, .smt-card h2 { margin: 0 0 10px; color: #333; }
  .smt-card p { color: #555; line-height: 1.55; }
  .smt-filtre { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
  .smt-filtre select { min-height: 36px; padding: 6px 8px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .bouton { min-height: 36px; padding: 7px 16px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton.secondaire { border-color: #aaa; background: #fff; color: #333; }
  .notice { margin: 14px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .notice.warn { background: #fdf0e3; color: #7a4100; }
  .entete { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 6px 18px; color: #444; }
  .smt-table { width: 100%; border-collapse: collapse; background: #fff; }
  .smt-table th, .smt-table td { padding: 8px 12px; border: 1px solid #d2d2d2; text-align: left; vertical-align: middle; }
  .smt-table th { background: #686868; color: #fff; }
  .smt-table td.num, .smt-table th.num { text-align: right; white-space: nowrap; }
  .smt-table tr.total td { background: #f1f1f1; font-weight: 700; }
  .smt-table tr.resultat td { background: #fdf0e3; font-weight: 700; }
  .smt-table tr.titre td { background: #ececec; font-weight: 700; color: #444; }
  .bilan-grille { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
  .table-scroll { overflow-x: auto; }
  .vide { padding: 18px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
  @media (max-width: 760px) { .bilan-grille { grid-template-columns: 1fr; } }
  @media print {
    .menu-principal, .barre-laterale, .oiseau6, .smt-filtre, .pas-imprimer { display: none !important; }
    body, .java1 { background: #fff; padding: 0 !important; }
    .smt-card { box-shadow: none; border: 0; page-break-inside: avoid; }
  }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">Système minimal de trésorerie</div>
<main class="smt-wrap">
  <section class="smt-card">
    <h1>Système minimal de trésorerie (SMT)</h1>
    <p class="pas-imprimer">Comptabilité simplifiée du SYSCOHADA révisé, réservée aux très petites entités dont le chiffre d’affaires annuel
      ne dépasse pas les seuils de l’Acte uniforme (60 millions FCFA pour le négoce, 40 millions pour l’artisanat, 30 millions pour
      les services ; contre-valeur en francs guinéens à vérifier). Les états ci-dessous sont établis à partir des écritures saisies.</p>
    <form class="smt-filtre" method="get" action="etats_smt.php">
      <label for="exercice"><strong>Exercice</strong></label>
      <select id="exercice" name="exercice">
        <?php foreach ($exercices as $numero => $definition): ?>
          <option value="<?php echo (int) $numero; ?>" <?php echo $numero === $exerciceChoisi ? 'selected' : ''; ?>>
            <?php echo (int) $numero . ' (du ' . $dateFr($definition['debut']) . ' au ' . $dateFr($definition['fin']) . ')'; ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button class="bouton" type="submit">Afficher</button>
      <button class="bouton secondaire" type="button" onclick="window.print()">Imprimer</button>
    </form>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo smtEchapper($erreur); ?></div><?php endif; ?>
  </section>

  <?php if ($erreur === ''): ?>
  <section class="smt-card">
    <div class="entete">
      <div><strong>Entité :</strong> <?php echo smtEchapper($identite['denomination'] ?: '—'); ?></div>
      <div><strong>NIF :</strong> <?php echo smtEchapper($identite['identifiant_fiscal'] ?: '—'); ?></div>
      <div><strong>RCCM :</strong> <?php echo smtEchapper($identite['rccm'] ?: '—'); ?></div>
      <div><strong>Exercice :</strong> du <?php echo $dateFr($periode['debut']); ?> au <?php echo $dateFr($periode['fin']); ?></div>
      <div><strong>Montants en :</strong> <?php echo smtEchapper($devise); ?></div>
      <div><strong>Chiffre d’affaires :</strong> <?php echo $m($chiffreAffaires); ?></div>
    </div>
  </section>

  <section class="smt-card">
    <h2>Bilan SMT au <?php echo $dateFr($periode['fin']); ?></h2>
    <div class="bilan-grille">
      <div class="table-scroll"><table class="smt-table">
        <thead><tr><th>Actif</th><th class="num">Montant</th></tr></thead>
        <tbody>
          <tr><td>Immobilisations (nettes)</td><td class="num"><?php echo $m($bilan['immobilisations']); ?></td></tr>
          <tr><td>Stocks</td><td class="num"><?php echo $m($bilan['stocks']); ?></td></tr>
          <tr><td>Clients</td><td class="num"><?php echo $m($bilan['clients']); ?></td></tr>
          <tr><td>Autres créances</td><td class="num"><?php echo $m($bilan['autres_creances']); ?></td></tr>
          <tr><td>Trésorerie-Actif (caisse, banque)</td><td class="num"><?php echo $m($bilan['tresorerie_actif']); ?></td></tr>
          <tr class="total"><td>Total actif</td><td class="num"><?php echo $m($bilan['total_actif']); ?></td></tr>
        </tbody>
      </table></div>
      <div class="table-scroll"><table class="smt-table">
        <thead><tr><th>Passif</th><th class="num">Montant</th></tr></thead>
        <tbody>
          <tr><td>Compte de l’exploitant (capital et réserves)</td><td class="num"><?php echo $m($bilan['capitaux']); ?></td></tr>
          <tr><td>Résultat de l’exercice</td><td class="num"><?php echo $m($bilan['resultat']); ?></td></tr>
          <tr><td>Emprunts et dettes financières</td><td class="num"><?php echo $m($bilan['emprunts']); ?></td></tr>
          <tr><td>Fournisseurs</td><td class="num"><?php echo $m($bilan['fournisseurs']); ?></td></tr>
          <tr><td>Autres dettes</td><td class="num"><?php echo $m($bilan['autres_dettes']); ?></td></tr>
          <tr><td>Trésorerie-Passif (découverts)</td><td class="num"><?php echo $m($bilan['tresorerie_passif']); ?></td></tr>
          <tr class="total"><td>Total passif</td><td class="num"><?php echo $m($bilan['total_passif']); ?></td></tr>
        </tbody>
      </table></div>
    </div>
    <?php if (abs($bilan['total_actif'] - $bilan['total_passif']) > 0.005): ?>
      <div class="notice warn">Le bilan n’est pas équilibré (écart de <?php echo $m($bilan['total_actif'] - $bilan['total_passif']); ?>) :
        vérifiez que toutes les pièces sont équilibrées.</div>
    <?php endif; ?>
  </section>

  <section class="smt-card">
    <h2>Compte de résultat SMT</h2>
    <div class="table-scroll"><table class="smt-table">
      <thead><tr><th>Rubrique</th><th class="num">Montant</th></tr></thead>
      <tbody>
        <?php foreach (SMT_RECETTES as $cle => $libelle): ?>
          <tr><td><?php echo smtEchapper($libelle); ?></td><td class="num"><?php echo $m($recettes[$cle]); ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Total des recettes</td><td class="num"><?php echo $m($cr['total_recettes']); ?></td></tr>
        <?php foreach (SMT_DEPENSES as $cle => $libelle): ?>
          <tr><td><?php echo smtEchapper($libelle); ?></td><td class="num"><?php echo $m($depenses[$cle]); ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Total des dépenses</td><td class="num"><?php echo $m($cr['total_depenses']); ?></td></tr>
        <tr class="total"><td>Solde de trésorerie d’activité (recettes − dépenses)</td><td class="num"><?php echo $m($cr['solde']); ?></td></tr>
        <tr class="titre"><td colspan="2">Corrections de fin d’exercice</td></tr>
        <tr><td>+ Variation des stocks</td><td class="num"><?php echo $m($cr['var_stocks']); ?></td></tr>
        <tr><td>+ Variation des créances d’activité (clients et autres)</td><td class="num"><?php echo $m($cr['var_creances']); ?></td></tr>
        <tr><td>− Variation des dettes d’activité (fournisseurs, État, personnel…)</td><td class="num"><?php echo $m($cr['var_dettes']); ?></td></tr>
        <tr><td>− Dotations aux amortissements et provisions (nettes des reprises)</td><td class="num"><?php echo $m($cr['dotations']); ?></td></tr>
        <tr class="resultat"><td>Résultat de l’exercice</td><td class="num"><?php echo $m($cr['resultat']); ?></td></tr>
      </tbody>
    </table></div>
    <?php if (abs($cr['resultat'] - $cr['resultat_comptable']) > 0.005): ?>
      <div class="notice warn">Contrôle : le résultat comptable (comptes 6 à 8) est de <?php echo $m($cr['resultat_comptable']); ?>.
        L’écart de <?php echo $m($cr['resultat'] - $cr['resultat_comptable']); ?> vient d’opérations sans mouvement de trésorerie
        hors créances et dettes (ex. immobilisation produite, cession, écriture d’inventaire) : vérifiez-les.</div>
    <?php endif; ?>
  </section>

  <section class="smt-card">
    <h2>Trésorerie de l’exercice</h2>
    <div class="table-scroll"><table class="smt-table">
      <thead><tr><th>Compte de trésorerie</th><th class="num">Solde au début</th><th class="num">Solde à la fin</th></tr></thead>
      <tbody>
        <?php if (!$comptesTresorerie): ?>
          <tr><td colspan="3">Aucun compte de trésorerie mouvementé.</td></tr>
        <?php endif; ?>
        <?php foreach ($comptesTresorerie as $code => $compte): ?>
          <tr><td><?php echo smtEchapper($code . ($compte['intitule'] !== '' ? ' — ' . $compte['intitule'] : '')); ?></td>
            <td class="num"><?php echo $m($compte['debut']); ?></td><td class="num"><?php echo $m($compte['fin']); ?></td></tr>
        <?php endforeach; ?>
        <?php foreach (SMT_HORS_ACTIVITE as $cle => $libelle): ?>
          <?php if (abs($horsActivite[$cle]) > 0.005): ?>
            <tr><td>Hors activité : <?php echo smtEchapper($libelle); ?> (net encaissé)</td><td class="num" colspan="2"><?php echo $m($horsActivite[$cle]); ?></td></tr>
          <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <section class="smt-card">
    <h2>Livre de trésorerie (recettes et dépenses)</h2>
    <?php if (!$journal): ?>
      <div class="vide">Aucune recette ni dépense de trésorerie sur cet exercice.</div>
    <?php else: ?>
      <?php $totalR = array_sum(array_column($journal, 'recette')); $totalD = array_sum(array_column($journal, 'depense')); ?>
      <div class="table-scroll"><table class="smt-table">
        <thead><tr><th>Date</th><th>Pièce</th><th>Libellé</th><th>Trésorerie</th><th>Nature</th><th class="num">Recette</th><th class="num">Dépense</th></tr></thead>
        <tbody>
          <?php foreach ($journal as $ligne): ?>
            <tr>
              <td><?php echo $dateFr($ligne['date']); ?></td>
              <td><?php echo (int) $ligne['piece']; ?></td>
              <td><?php echo smtEchapper($ligne['libelle']); ?></td>
              <td><?php echo smtEchapper($ligne['compte']); ?></td>
              <td><?php echo smtEchapper($ligne['categorie']); ?></td>
              <td class="num"><?php echo $ligne['recette'] != 0 ? $m($ligne['recette']) : ''; ?></td>
              <td class="num"><?php echo $ligne['depense'] != 0 ? $m($ligne['depense']) : ''; ?></td>
            </tr>
          <?php endforeach; ?>
          <tr class="total"><td colspan="5">Totaux</td><td class="num"><?php echo $m($totalR); ?></td><td class="num"><?php echo $m($totalD); ?></td></tr>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</main>
</div>
</body>
</html>
