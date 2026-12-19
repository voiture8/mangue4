<?php
require_once __DIR__ . '/auth_guard.php';
exigerCsrfPost();

require_once __DIR__ . '/smt_lib.php';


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

    $exercices = smtExercices($pdo);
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
    ['journal' => $journal, 'recettes' => $recettes, 'depenses' => $depenses, 'horsActivite' => $horsActivite,
        'comptesTresorerie' => $comptesTresorerie, 'bilan' => $bilan, 'cr' => $cr, 'chiffreAffaires' => $chiffreAffaires] = smtCalculer($pdo, $periode);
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
