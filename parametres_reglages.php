<?php
// Code commun des pages Paramètres → Monnaie (parametres_monnaie.php), Paramètres → Longueur des comptes
// (parametres_comptes.php), Paramètres → Taux de TVA (parametres_tva.php) et Paramètres → Système comptable
// (parametres_systeme.php), exercice par exercice. Les mêmes réglages se choisissent aussi à la création d'un exercice.
if (!defined('PARAMETRES_MODE')) {
    header('Location: parametres_monnaie.php');
    exit;
}
require_once __DIR__ . '/auth_guard.php';
exigerCsrfPost();

$modeMonnaie = PARAMETRES_MODE === 'monnaie';
$modeTva = PARAMETRES_MODE === 'tva';
$modeSysteme = PARAMETRES_MODE === 'systeme';
$pageParametres = $modeMonnaie ? 'parametres_monnaie.php' : ($modeTva ? 'parametres_tva.php' : ($modeSysteme ? 'parametres_systeme.php' : 'parametres_comptes.php'));
$titreParametres = $modeMonnaie ? 'Monnaie' : ($modeTva ? 'Taux de TVA' : ($modeSysteme ? 'Système comptable' : 'Longueur des comptes'));

function echapperParam($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

$erreur = '';
$succes = (string) ($_SESSION['flash_parametres'] ?? '');
unset($_SESSION['flash_parametres']);
$exercices = [];
$clotures = [];

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    monnaieInstallerColonnes($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reglages') {
        try {
            if ($modeSysteme) {
                $_SESSION['flash_parametres'] = systemeModifier($pdo, (int) ($_POST['id'] ?? 0), (string) ($_POST['systeme'] ?? ''));
                header('Location: ' . $pageParametres, true, 303);
                exit;
            }
            if ($modeTva) {
                $_SESSION['flash_parametres'] = tvaModifierTaux($pdo, (int) ($_POST['id'] ?? 0), $_POST['taux_tva'] ?? '');
                header('Location: ' . $pageParametres, true, 303);
                exit;
            }
            // Chaque page ne change que son réglage : l'autre garde la valeur actuelle de l'exercice.
            $stmt = $pdo->prepare('SELECT devise, longueur_comptes FROM exercices_periodes WHERE id = :id');
            $stmt->execute([':id' => (int) ($_POST['id'] ?? 0)]);
            $actuel = $stmt->fetch() ?: ['devise' => '', 'longueur_comptes' => 0];
            $_SESSION['flash_parametres'] = monnaieModifierReglages($pdo, (int) ($_POST['id'] ?? 0),
                $modeMonnaie ? (string) ($_POST['devise'] ?? '') : (string) $actuel['devise'],
                $modeMonnaie ? (int) $actuel['longueur_comptes'] : (int) ($_POST['longueur_comptes'] ?? 0));
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            $_SESSION['flash_parametres_erreur'] = $e->getMessage();
        }
        header('Location: ' . $pageParametres, true, 303);
        exit;
    }

    try {
        $exercices = $pdo->query('SELECT * FROM exercices_periodes ORDER BY date_debut DESC')->fetchAll();
    } catch (PDOException $e) {
        $exercices = []; // aucun exercice créé
    }
    try {
        $clotures = array_map('intval', $pdo->query('SELECT exercice FROM exercices_comptables')->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        $clotures = [];
    }
} catch (Throwable $e) {
    error_log('Paramètres : ' . $e->getMessage());
    $erreur = 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}
if (!empty($_SESSION['flash_parametres_erreur'])) {
    $erreur = (string) $_SESSION['flash_parametres_erreur'];
    unset($_SESSION['flash_parametres_erreur']);
}

$enVigueur = dossierParametres();
$monnaies = monnaieListe();
$aujourdhui = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $titreParametres; ?></title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .param-wrap { width: min(1000px, calc(100% - 32px)); margin: 28px auto 60px; }
  .param-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .param-card h1, .param-card h2 { margin: 0 0 10px; color: #333; }
  .param-card p { color: #555; line-height: 1.55; }
  .param-resume { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 14px; }
  .param-resume div { flex: 1 1 200px; padding: 14px 16px; border: 1px solid #d4d4d4; border-left: 6px solid #f28c1b; border-radius: 6px; background: #fff; }
  .param-resume span { display: block; color: #666; font-size: 13px; }
  .param-resume strong { display: block; margin-top: 4px; font-size: 18px; }
  .notice { margin: 14px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .param-table { width: 100%; border-collapse: collapse; background: #fff; }
  .param-table th, .param-table td { padding: 10px 12px; border: 1px solid #d2d2d2; text-align: left; vertical-align: middle; }
  .param-table th { background: #686868; color: #fff; }
  .param-table tr.encours td { background: #fdf0e3; }
  .param-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0; }
  .param-form input[type="number"] { width: 110px; min-height: 36px; padding: 6px 8px; border: 1px solid #aaa; border-radius: 4px; font: inherit; }
  .param-form select { min-height: 36px; padding: 6px 8px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .bouton { min-height: 36px; padding: 7px 16px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton:hover { background: #d9690b; }
  .table-scroll { overflow-x: auto; }
  .vide { padding: 20px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6"><?php echo $titreParametres; ?></div>
<main class="param-wrap">
  <section class="param-card">
    <h1><?php echo $titreParametres; ?></h1>
    <?php if ($modeSysteme): ?>
    <p>Chaque exercice est tenu soit dans le <strong>système normal</strong> (journaux, grand livre, balance, bilan et compte de résultat),
      soit dans le <strong>système minimal de trésorerie (SMT)</strong>, réservé par l’Acte uniforme OHADA aux très petites entités dont le
      chiffre d’affaires annuel ne dépasse pas 60 millions de francs CFA (négoce), 40 millions (artisanat) ou 30 millions (services).
      En SMT, on saisit seulement les recettes et les dépenses, et le menu n’affiche que les pages utiles au SMT.
      Un exercice clôturé ne peut plus être modifié.</p>
    <?php elseif ($modeTva): ?>
    <p>Chaque exercice a son taux de TVA (18 % par défaut en Guinée). Il est utilisé par l’option « TVA comprise » des
      recettes et dépenses, et proposé par défaut sur les lignes de factures. Un exercice clôturé ne peut plus être modifié.</p>
    <?php elseif ($modeMonnaie): ?>
    <p>Chaque exercice a sa monnaie de tenue des comptes. Les montants s’affichent avec les décimales de la monnaie
      (aucune pour les francs CFA, guinéen et comorien, 2 pour le franc congolais). Seules les monnaies des pays de l’OHADA sont proposées.</p>
    <?php else: ?>
    <p>Chaque exercice a la longueur de ses comptes : 6 ou 8 chiffres. Les sous-comptes et les comptes de tiers
      sont créés à cette longueur (ex. 6011 + 1 → 601101 ou 60110001).</p>
    <?php endif; ?>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo echapperParam($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo echapperParam($erreur); ?></div><?php endif; ?>
    <div class="param-resume">
      <?php if ($modeSysteme): ?>
      <div><span>Système en vigueur</span><strong><?php echo echapperParam(systemesComptables()[$enVigueur['systeme']] ?? 'Système normal'); ?></strong></div>
      <?php elseif ($modeTva): ?>
      <div><span>Taux de TVA en vigueur</span><strong><?php echo tauxTvaFormate((float) $enVigueur['tva']); ?> %</strong></div>
      <?php elseif ($modeMonnaie): ?>
      <div><span>Monnaie en vigueur</span><strong><?php echo echapperParam($enVigueur['devise'] . ' — ' . $enVigueur['libelle']); ?></strong></div>
      <div><span>Décimales</span><strong><?php echo $enVigueur['decimales'] === 0 ? 'Aucune' : (int) $enVigueur['decimales']; ?></strong></div>
      <?php else: ?>
      <div><span>Longueur des comptes en vigueur</span><strong><?php echo (int) $enVigueur['longueur']; ?> chiffres</strong></div>
      <?php endif; ?>
    </div>
  </section>

  <section class="param-card">
    <h2>Réglages par exercice</h2>
    <?php if (!$exercices): ?>
      <div class="vide">Aucun exercice défini : créez d’abord un exercice (menu Traitement → Créer un exercice), en choisissant sa monnaie et la longueur des comptes.</div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="param-table">
          <thead><tr><th>Exercice</th><th>Période</th><th><?php echo $modeMonnaie ? 'Monnaie' : ($modeTva ? 'Taux de TVA' : ($modeSysteme ? 'Système comptable' : 'Longueur des comptes')); ?></th></tr></thead>
          <tbody>
          <?php foreach ($exercices as $exercice): ?>
            <?php
            $clos = in_array((int) $exercice['exercice'], $clotures, true);
            $enCours = $aujourdhui >= $exercice['date_debut'] && $aujourdhui <= $exercice['date_fin'];
            $code = (string) $exercice['devise'];
            $longueur = (int) $exercice['longueur_comptes'];
            $taux = (float) ($exercice['taux_tva'] ?? 18);
            $systeme = ($exercice['systeme'] ?? 'normal') === 'smt' ? 'smt' : 'normal';
            ?>
            <tr class="<?php echo $enCours ? 'encours' : ''; ?>">
              <td><strong><?php echo echapperParam($exercice['libelle']); ?></strong><?php echo $enCours ? ' (en cours)' : ''; ?><?php echo $clos ? ' — clôturé' : ''; ?></td>
              <td><?php echo echapperParam(date('d/m/Y', strtotime($exercice['date_debut'])) . ' au ' . date('d/m/Y', strtotime($exercice['date_fin']))); ?></td>
              <td>
                <?php if ($clos): ?>
                  <?php echo $modeMonnaie ? echapperParam($code . ' — ' . ($monnaies[$code][0] ?? $code)) : ($modeTva ? tauxTvaFormate($taux) . ' %' : ($modeSysteme ? echapperParam(systemesComptables()[$systeme]) : $longueur . ' chiffres')); ?>
                <?php else: ?>
                  <form method="post" class="param-form">
                    <input type="hidden" name="csrf_token" value="<?php echo echapperParam($_SESSION['csrf_auth'] ?? ''); ?>">
                    <input type="hidden" name="action" value="reglages">
                    <input type="hidden" name="id" value="<?php echo (int) $exercice['id']; ?>">
                    <?php if ($modeSysteme): ?>
                    <select name="systeme" aria-label="Système comptable">
                      <?php foreach (systemesComptables() as $codeSysteme => $nomSysteme): ?>
                        <option value="<?php echo $codeSysteme; ?>" <?php echo $systeme === $codeSysteme ? 'selected' : ''; ?>><?php echo echapperParam($nomSysteme); ?></option>
                      <?php endforeach; ?>
                    </select>
                    <?php elseif ($modeTva): ?>
                    <input type="number" name="taux_tva" aria-label="Taux de TVA" min="0" max="100" step="0.01" required
                      value="<?php echo echapperParam(rtrim(rtrim(number_format($taux, 2, '.', ''), '0'), '.')); ?>"> %
                    <?php elseif ($modeMonnaie): ?>
                    <select name="devise" aria-label="Monnaie">
                      <?php if (!isset($monnaies[$code])): ?><option value="" selected disabled><?php echo echapperParam($code); ?> (hors SYSCOHADA) — choisissez</option><?php endif; ?>
                      <?php foreach ($monnaies as $codeMonnaie => [$nomMonnaie, $decimalesMonnaie]): ?>
                        <option value="<?php echo echapperParam($codeMonnaie); ?>" <?php echo $code === $codeMonnaie ? 'selected' : ''; ?>>
                          <?php echo echapperParam($codeMonnaie . ' — ' . $nomMonnaie . ($decimalesMonnaie === 0 ? ' (sans décimales)' : ' (' . $decimalesMonnaie . ' décimales)')); ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <?php else: ?>
                    <select name="longueur_comptes" aria-label="Longueur des comptes">
                      <?php foreach (monnaieLongueursComptes() as $longueurPossible): ?>
                        <option value="<?php echo $longueurPossible; ?>" <?php echo $longueur === $longueurPossible ? 'selected' : ''; ?>><?php echo $longueurPossible; ?> chiffres</option>
                      <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <button class="bouton" type="submit">Enregistrer</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>
</div>
</body>
</html>
