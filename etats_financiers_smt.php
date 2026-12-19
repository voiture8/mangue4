<?php
require_once __DIR__ . '/auth_guard.php';
exigerCsrfPost();
require_once __DIR__ . '/smt_lib.php';

// États financiers annuels du système minimal de trésorerie (SYSCOHADA révisé) prêts à imprimer :
// page de garde, bilan, compte de résultat (exercice N et N-1) et notes annexes, à partir des écritures saisies
// (mêmes calculs que la page États → Système minimal de trésorerie).

$erreur = '';
$flash = $_SESSION['flash_ef_smt'] ?? null;
unset($_SESSION['flash_ef_smt']);
$exercices = [];
$exerciceChoisi = 0;
$periode = ['debut' => '', 'fin' => ''];
$identite = ['denomination' => '', 'sigle' => '', 'adresse' => '', 'identifiant_fiscal' => '', 'rccm' => '', 'activite' => ''];
$n = null;
$n1 = null;
$exerciceClos = false;
$devise = monnaieDevise();

try {
    $pdo = auditConnexionBase();
    $pdo->exec("CREATE TABLE IF NOT EXISTS entite_identification (
        id TINYINT UNSIGNED NOT NULL,
        denomination VARCHAR(150) NOT NULL DEFAULT '',
        sigle VARCHAR(50) NOT NULL DEFAULT '',
        adresse VARCHAR(255) NOT NULL DEFAULT '',
        identifiant_fiscal VARCHAR(60) NOT NULL DEFAULT '',
        rccm VARCHAR(60) NOT NULL DEFAULT '',
        activite VARCHAR(150) NOT NULL DEFAULT '',
        devise VARCHAR(10) NOT NULL DEFAULT 'GNF',
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'identite') {
        $valeurs = [];
        $limites = ['denomination' => 150, 'sigle' => 50, 'adresse' => 255, 'identifiant_fiscal' => 60, 'rccm' => 60, 'activite' => 150];
        foreach ($limites as $champ => $max) {
            $valeurs[$champ] = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST[$champ] ?? ''))), 0, $max);
        }
        if ($valeurs['denomination'] === '') {
            $_SESSION['flash_ef_smt'] = ['erreur', 'La dénomination de l’entité est obligatoire.'];
        } else {
            $valeurs['devise'] = monnaieDevise();
            $pdo->prepare('INSERT INTO entite_identification (id, denomination, sigle, adresse, identifiant_fiscal, rccm, activite, devise)
                VALUES (1, :denomination, :sigle, :adresse, :identifiant_fiscal, :rccm, :activite, :devise)
                ON DUPLICATE KEY UPDATE denomination = VALUES(denomination), sigle = VALUES(sigle), adresse = VALUES(adresse),
                    identifiant_fiscal = VALUES(identifiant_fiscal), rccm = VALUES(rccm), activite = VALUES(activite), devise = VALUES(devise)')
                ->execute(array_combine(array_map(static fn($c) => ':' . $c, array_keys($valeurs)), array_values($valeurs)));
            $_SESSION['flash_ef_smt'] = ['succes', 'Identification de l’entité enregistrée.'];
        }
        $retour = (int) ($_POST['exercice'] ?? 0);
        header('Location: etats_financiers_smt.php' . ($retour > 0 ? '?exercice=' . $retour : ''), true, 303);
        exit;
    }

    $ligne = $pdo->query('SELECT * FROM entite_identification WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if ($ligne) {
        $identite = array_intersect_key($ligne, $identite) + $identite;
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
    $stmt = $pdo->prepare('SELECT devise FROM exercices_periodes WHERE exercice = :exercice');
    try {
        $stmt->execute([':exercice' => $exerciceChoisi]);
        $devise = (string) ($stmt->fetchColumn() ?: $devise);
    } catch (PDOException $e) {
        // pas encore d'exercice défini
    }
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM exercices_comptables WHERE exercice = :exercice');
        $stmt->execute([':exercice' => $exerciceChoisi]);
        $exerciceClos = (int) $stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        $exerciceClos = false;
    }

    $n = smtCalculer($pdo, $periode);
    // Exercice précédent : celui qui se termine la veille du début de l'exercice choisi.
    $veille = (new DateTimeImmutable($periode['debut']))->modify('-1 day')->format('Y-m-d');
    foreach ($exercices as $numero => $definition) {
        if ($definition['fin'] === $veille) {
            $n1 = smtCalculer($pdo, $definition) + ['numero' => $numero, 'periode' => $definition];
        }
    }
} catch (Throwable $exception) {
    error_log('États financiers SMT : ' . $exception->getMessage());
    $erreur = 'Les états financiers n’ont pas pu être préparés. Vérifiez la connexion à la base et réessayez.';
    $n = null;
}

$jeton = $_SESSION['csrf_auth'] ?? '';
$m = static fn($valeur): string => montantFormate(montantArrondi((float) $valeur));
$mN1 = static fn(?array $etats, callable $lire): string => $etats === null ? '' : montantFormate(montantArrondi((float) $lire($etats)));
$dateFr = static fn(string $date): string => $date !== '' ? date('d/m/Y', strtotime($date)) : '';
$nomEntite = $identite['denomination'] !== '' ? $identite['denomination'] : 'Entité non identifiée';

// Notes annexes : immobilisations (brut, amortissements), recettes et dépenses par mois.
$immobilisations = ['brut' => 0.0, 'amortissements' => 0.0];
$mois = [];
if ($n !== null) {
    foreach ($n['soldesFin'] as $code => $solde) {
        $code = (string) $code;
        if ($code[0] === '2') {
            if (smtCommence($code, ['28', '29'])) {
                $immobilisations['amortissements'] -= $solde;
            } else {
                $immobilisations['brut'] += $solde;
            }
        }
    }
    foreach ($n['journal'] as $ligne) {
        $cle = substr($ligne['date'], 0, 7);
        $mois[$cle]['recettes'] = ($mois[$cle]['recettes'] ?? 0) + $ligne['recette'];
        $mois[$cle]['depenses'] = ($mois[$cle]['depenses'] ?? 0) + $ligne['depense'];
    }
    ksort($mois);
}
$nomsMois = ['01' => 'Janvier', '02' => 'Février', '03' => 'Mars', '04' => 'Avril', '05' => 'Mai', '06' => 'Juin', '07' => 'Juillet',
    '08' => 'Août', '09' => 'Septembre', '10' => 'Octobre', '11' => 'Novembre', '12' => 'Décembre'];

$lignesActif = [
    ['Immobilisations (nettes)', 'immobilisations'],
    ['Stocks', 'stocks'],
    ['Clients', 'clients'],
    ['Autres créances', 'autres_creances'],
    ['Trésorerie-Actif (caisse, banque)', 'tresorerie_actif'],
];
$lignesPassif = [
    ['Compte de l’exploitant (capital et réserves)', 'capitaux'],
    ['Résultat de l’exercice', 'resultat'],
    ['Emprunts et dettes financières', 'emprunts'],
    ['Fournisseurs', 'fournisseurs'],
    ['Autres dettes', 'autres_dettes'],
    ['Trésorerie-Passif (découverts)', 'tresorerie_passif'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>États financiers SMT</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .ef-wrap { width: min(1000px, calc(100% - 32px)); margin: 28px auto 60px; }
  .ef-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .ef-card h1 { margin: 0 0 10px; color: #333; }
  .ef-card p { margin: 0 0 6px; color: #555; line-height: 1.55; }
  .ef-barre { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin-top: 14px; }
  .ef-barre label, .ef-identite label { display: grid; gap: 6px; font-weight: 600; color: #444; }
  .ef-barre select, .ef-identite input { box-sizing: border-box; min-height: 40px; padding: 8px 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .ef-identite { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px 16px; margin-top: 14px; }
  .ef-identite .large { grid-column: span 2; }
  .ef-identite .actions { grid-column: 1 / -1; }
  .bouton { min-height: 40px; padding: 9px 18px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton:hover { background: #d9690b; }
  .bouton-outline { min-height: 40px; padding: 9px 16px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font: inherit; font-weight: 600; cursor: pointer; }
  details summary { cursor: pointer; font-weight: 700; color: #c25a00; }
  .notice { margin: 12px 0 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .controles { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 12px; }
  .controle { padding: 8px 12px; border-radius: 4px; font-size: 14px; font-weight: 600; }
  .controle.ok { background: #e5eee5; color: #284d28; }
  .controle.ko { background: #f6e5e5; color: #832d2d; }
  .controle.info { background: #fdf5e4; color: #6b4b07; }

  /* Feuilles imprimables (A4) */
  .feuille { box-sizing: border-box; margin: 0 auto 26px; padding: 28px 30px; background: #fff; border: 1px solid #c9c9c9; box-shadow: 0 3px 10px #00000018; }
  .entete { display: grid; grid-template-columns: 1fr auto; gap: 10px; padding-bottom: 10px; margin-bottom: 14px; border-bottom: 3px solid #f28c1b; font-size: 12px; color: #444; }
  .entete strong { font-size: 14px; color: #222; }
  .entete .droite { text-align: right; }
  .titre-etat { margin: 0 0 4px; font-size: 19px; text-align: center; letter-spacing: .5px; text-transform: uppercase; }
  .sous-titre { margin: 0 0 14px; text-align: center; color: #555; font-size: 13px; }
  .titre-note { margin: 18px 0 6px; font-size: 14.5px; color: #7a3d00; }
  .etat { width: 100%; border-collapse: collapse; font-size: 12.5px; margin-bottom: 14px; }
  .etat th, .etat td { padding: 5px 7px; border: 1px solid #cfcfcf; }
  .etat th { background: #686868; color: #fff; font-weight: 700; text-align: center; }
  .etat td.ref { width: 34px; text-align: center; font-weight: 700; color: #7a3d00; }
  .etat td.num { text-align: right; white-space: nowrap; width: 120px; font-variant-numeric: tabular-nums; }
  .etat tr.total td { background: #fdf0e3; font-weight: 700; }
  .etat tr.general td { background: #f28c1b; color: #fff; font-weight: 700; font-size: 13.5px; }
  .etat tr.general td.ref { color: #fff; }
  .etat tr.titre-groupe td { background: #efefef; font-weight: 700; color: #444; text-transform: uppercase; font-size: 11.5px; letter-spacing: .3px; }
  .texte-note { font-size: 12.5px; color: #333; line-height: 1.55; margin: 0 0 8px; }
  .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; margin-top: 30px; font-size: 13px; }
  .signatures div { min-height: 90px; border-top: 1px solid #999; padding-top: 6px; }
  .pied { margin-top: 10px; font-size: 11px; color: #777; display: flex; justify-content: space-between; }
  .garde { min-height: 720px; display: flex; flex-direction: column; justify-content: center; text-align: center; }
  .garde h1 { margin: 0 0 6px; font-size: 30px; color: #222; }
  .garde .sigle { color: #c25a00; font-weight: 700; font-size: 18px; }
  .garde .bandeau { margin: 34px auto; padding: 18px 26px; border: 3px solid #f28c1b; border-radius: 6px; display: inline-block; }
  .garde .bandeau h2 { margin: 0 0 6px; font-size: 24px; text-transform: uppercase; letter-spacing: 1px; }
  .garde dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 14px; width: min(520px, 100%); margin: 10px auto 0; text-align: left; font-size: 14px; }
  .garde dt { color: #666; }
  .garde dd { margin: 0; font-weight: 600; }
  .garde .sommaire { margin-top: 30px; color: #555; font-size: 14px; }
  @media (max-width: 800px) { .ef-identite { grid-template-columns: 1fr; } .ef-identite .large { grid-column: auto; } .feuille { padding: 18px 12px; } .signatures { grid-template-columns: 1fr; } }
  @media print {
    @page { size: A4; margin: 12mm; }
    body, .java1 { background: #fff !important; }
    .menu-principal, .barre-laterale, .oiseau6, .ecran { display: none !important; }
    body.avec-barre-laterale { padding-left: 0 !important; }
    .ef-wrap { width: 100%; margin: 0; }
    .feuille { border: none; box-shadow: none; margin: 0; padding: 0; page-break-after: always; break-after: page; }
    .feuille:last-child { page-break-after: auto; break-after: auto; }
    .etat th, .etat tr.general td, .etat tr.total td, .etat tr.titre-groupe td { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">États financiers SMT</div>
<main class="ef-wrap">
  <section class="ef-card ecran">
    <h1>États financiers — Système minimal de trésorerie</h1>
    <p>États financiers annuels des très petites entités (SYSCOHADA révisé) : bilan, compte de résultat et notes annexes,
      préparés à partir des recettes et dépenses saisies. Vérifiez l’identification de l’entité, puis imprimez ou enregistrez en PDF.</p>
    <?php if ($flash): ?><div class="notice <?php echo $flash[0] === 'erreur' ? 'error' : ''; ?>" role="status"><?php echo smtEchapper($flash[1]); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo smtEchapper($erreur); ?></div><?php endif; ?>
    <form class="ef-barre" method="get" action="etats_financiers_smt.php">
      <label>Exercice
        <select name="exercice" onchange="this.form.submit()">
          <?php foreach ($exercices as $numero => $definition): ?>
            <option value="<?php echo (int) $numero; ?>" <?php echo $numero === $exerciceChoisi ? 'selected' : ''; ?>>
              <?php echo (int) $numero . ' (du ' . $dateFr($definition['debut']) . ' au ' . $dateFr($definition['fin']) . ')'; ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button class="bouton-outline" type="submit">Afficher</button></noscript>
      <button class="bouton" type="button" onclick="window.print()">Imprimer / enregistrer en PDF</button>
    </form>
    <?php if ($n !== null): ?>
      <?php $ecart = montantArrondi($n['bilan']['total_actif'] - $n['bilan']['total_passif']); $concorde = abs($n['cr']['resultat'] - $n['cr']['resultat_comptable']) < 0.005; ?>
      <div class="controles">
        <span class="controle <?php echo $ecart == 0 ? 'ok' : 'ko'; ?>"><?php echo $ecart == 0 ? '✓ Bilan équilibré (actif = passif)' : '✗ Écart actif / passif : ' . $m($ecart); ?></span>
        <span class="controle <?php echo $concorde ? 'ok' : 'ko'; ?>"><?php echo $concorde
            ? '✓ Résultat SMT = résultat comptable (' . $m($n['cr']['resultat']) . ')'
            : '✗ Résultat SMT (' . $m($n['cr']['resultat']) . ') différent du résultat comptable (' . $m($n['cr']['resultat_comptable']) . ')'; ?></span>
        <span class="controle <?php echo $exerciceClos ? 'ok' : 'info'; ?>"><?php echo $exerciceClos ? 'Exercice clôturé : états définitifs' : 'Exercice non clôturé : états provisoires'; ?></span>
      </div>
    <?php endif; ?>
    <details style="margin-top:16px" <?php echo $identite['denomination'] === '' ? 'open' : ''; ?>>
      <summary>Identification de l’entité (page de garde et en-têtes)</summary>
      <form method="post" class="ef-identite">
        <input type="hidden" name="csrf_token" value="<?php echo smtEchapper($jeton); ?>">
        <input type="hidden" name="action" value="identite">
        <input type="hidden" name="exercice" value="<?php echo (int) $exerciceChoisi; ?>">
        <label class="large">Dénomination ou nom de l’exploitant<input type="text" name="denomination" maxlength="150" value="<?php echo smtEchapper($identite['denomination']); ?>" required></label>
        <label>Sigle ou enseigne<input type="text" name="sigle" maxlength="50" value="<?php echo smtEchapper($identite['sigle']); ?>"></label>
        <label class="large">Adresse<input type="text" name="adresse" maxlength="255" value="<?php echo smtEchapper($identite['adresse']); ?>"></label>
        <label>Activité principale<input type="text" name="activite" maxlength="150" value="<?php echo smtEchapper($identite['activite']); ?>"></label>
        <label>N° d’identification fiscale<input type="text" name="identifiant_fiscal" maxlength="60" value="<?php echo smtEchapper($identite['identifiant_fiscal']); ?>"></label>
        <label>N° RCCM<input type="text" name="rccm" maxlength="60" value="<?php echo smtEchapper($identite['rccm']); ?>"></label>
        <div class="actions"><button class="bouton" type="submit">Enregistrer l’identification</button></div>
      </form>
    </details>
  </section>

  <?php if ($n !== null): ?>
  <?php
    $bilan = $n['bilan'];
    $cr = $n['cr'];
    $colN1 = $n1 !== null ? 'Exercice ' . (int) $n1['numero'] : 'Exercice ' . ($exerciceChoisi - 1);
    $entete = '<div class="entete"><div><strong>' . smtEchapper($nomEntite) . '</strong>' . ($identite['sigle'] !== '' ? ' (' . smtEchapper($identite['sigle']) . ')' : '')
      . ($identite['adresse'] !== '' ? '<br>' . smtEchapper($identite['adresse']) : '')
      . ($identite['identifiant_fiscal'] !== '' ? '<br>N° IF : ' . smtEchapper($identite['identifiant_fiscal']) : '') . '</div>'
      . '<div class="droite">Exercice clos le <strong>' . $dateFr($periode['fin']) . '</strong><br>Durée : du ' . $dateFr($periode['debut']) . ' au ' . $dateFr($periode['fin'])
      . '<br>Montants en ' . smtEchapper($devise) . '</div></div>';
    $pied = '<div class="pied"><span>SYSCOHADA révisé — système minimal de trésorerie</span><span>Édité le ' . date('d/m/Y') . ($exerciceClos ? '' : ' — états provisoires') . '</span></div>';
  ?>

  <!-- Page de garde -->
  <section class="feuille garde">
    <div>
      <h1><?php echo smtEchapper($nomEntite); ?></h1>
      <?php if ($identite['sigle'] !== ''): ?><div class="sigle"><?php echo smtEchapper($identite['sigle']); ?></div><?php endif; ?>
      <div class="bandeau">
        <h2>États financiers annuels</h2>
        <div>Exercice <?php echo (int) $exerciceChoisi; ?> — du <?php echo $dateFr($periode['debut']); ?> au <?php echo $dateFr($periode['fin']); ?></div>
        <div style="color:#777;margin-top:4px">SYSCOHADA révisé — système minimal de trésorerie<?php echo $exerciceClos ? '' : ' — états provisoires'; ?></div>
      </div>
      <dl>
        <dt>Dénomination</dt><dd><?php echo smtEchapper($nomEntite); ?></dd>
        <?php if ($identite['adresse'] !== ''): ?><dt>Adresse</dt><dd><?php echo smtEchapper($identite['adresse']); ?></dd><?php endif; ?>
        <?php if ($identite['activite'] !== ''): ?><dt>Activité principale</dt><dd><?php echo smtEchapper($identite['activite']); ?></dd><?php endif; ?>
        <?php if ($identite['identifiant_fiscal'] !== ''): ?><dt>N° d’identification fiscale</dt><dd><?php echo smtEchapper($identite['identifiant_fiscal']); ?></dd><?php endif; ?>
        <?php if ($identite['rccm'] !== ''): ?><dt>N° RCCM</dt><dd><?php echo smtEchapper($identite['rccm']); ?></dd><?php endif; ?>
        <dt>Monnaie</dt><dd><?php echo smtEchapper($devise); ?></dd>
        <dt>Chiffre d’affaires</dt><dd><?php echo $m($n['chiffreAffaires']); ?></dd>
      </dl>
      <div class="sommaire">Sommaire : 1. Bilan &nbsp;·&nbsp; 2. Compte de résultat &nbsp;·&nbsp; 3. Notes annexes</div>
    </div>
  </section>

  <!-- Bilan -->
  <section class="feuille">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Bilan</h2>
    <p class="sous-titre">au <?php echo $dateFr($periode['fin']); ?></p>
    <table class="etat">
      <thead><tr><th>Actif</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th><?php echo smtEchapper($colN1); ?></th></tr></thead>
      <tbody>
        <?php foreach ($lignesActif as [$libelle, $cle]): ?>
          <tr><td><?php echo smtEchapper($libelle); ?></td><td class="num"><?php echo $m($bilan[$cle]); ?></td>
            <td class="num"><?php echo $mN1($n1, static fn($e) => $e['bilan'][$cle]); ?></td></tr>
        <?php endforeach; ?>
        <tr class="general"><td>Total actif</td><td class="num"><?php echo $m($bilan['total_actif']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['bilan']['total_actif']); ?></td></tr>
      </tbody>
    </table>
    <table class="etat">
      <thead><tr><th>Passif</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th><?php echo smtEchapper($colN1); ?></th></tr></thead>
      <tbody>
        <?php foreach ($lignesPassif as [$libelle, $cle]): ?>
          <tr><td><?php echo smtEchapper($libelle); ?></td><td class="num"><?php echo $m($bilan[$cle]); ?></td>
            <td class="num"><?php echo $mN1($n1, static fn($e) => $e['bilan'][$cle]); ?></td></tr>
        <?php endforeach; ?>
        <tr class="general"><td>Total passif</td><td class="num"><?php echo $m($bilan['total_passif']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['bilan']['total_passif']); ?></td></tr>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <!-- Compte de résultat -->
  <section class="feuille">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Compte de résultat</h2>
    <p class="sous-titre">du <?php echo $dateFr($periode['debut']); ?> au <?php echo $dateFr($periode['fin']); ?></p>
    <table class="etat">
      <thead><tr><th>Rubrique</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th><?php echo smtEchapper($colN1); ?></th></tr></thead>
      <tbody>
        <tr class="titre-groupe"><td colspan="3">Recettes</td></tr>
        <?php foreach (SMT_RECETTES as $cle => $libelle): ?>
          <tr><td><?php echo smtEchapper($libelle); ?></td><td class="num"><?php echo $m($n['recettes'][$cle]); ?></td>
            <td class="num"><?php echo $mN1($n1, static fn($e) => $e['recettes'][$cle]); ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Total des recettes (A)</td><td class="num"><?php echo $m($cr['total_recettes']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['total_recettes']); ?></td></tr>
        <tr class="titre-groupe"><td colspan="3">Dépenses</td></tr>
        <?php foreach (SMT_DEPENSES as $cle => $libelle): ?>
          <tr><td><?php echo smtEchapper($libelle); ?></td><td class="num"><?php echo $m($n['depenses'][$cle]); ?></td>
            <td class="num"><?php echo $mN1($n1, static fn($e) => $e['depenses'][$cle]); ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Total des dépenses (B)</td><td class="num"><?php echo $m($cr['total_depenses']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['total_depenses']); ?></td></tr>
        <tr class="total"><td>Solde de trésorerie d’activité (C = A − B)</td><td class="num"><?php echo $m($cr['solde']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['solde']); ?></td></tr>
        <tr class="titre-groupe"><td colspan="3">Corrections de fin d’exercice</td></tr>
        <tr><td>+ Variation des stocks</td><td class="num"><?php echo $m($cr['var_stocks']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['var_stocks']); ?></td></tr>
        <tr><td>+ Variation des créances d’activité</td><td class="num"><?php echo $m($cr['var_creances']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['var_creances']); ?></td></tr>
        <tr><td>− Variation des dettes d’activité</td><td class="num"><?php echo $m($cr['var_dettes']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['var_dettes']); ?></td></tr>
        <tr><td>− Dotations aux amortissements et provisions (nettes des reprises)</td><td class="num"><?php echo $m($cr['dotations']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['dotations']); ?></td></tr>
        <tr class="general"><td>Résultat de l’exercice</td><td class="num"><?php echo $m($cr['resultat']); ?></td>
          <td class="num"><?php echo $mN1($n1, static fn($e) => $e['cr']['resultat']); ?></td></tr>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <!-- Notes annexes -->
  <section class="feuille">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Notes annexes</h2>
    <p class="sous-titre">Exercice <?php echo (int) $exerciceChoisi; ?></p>

    <h3 class="titre-note">Note 1 — Règles et méthodes comptables</h3>
    <p class="texte-note">Les états financiers sont établis selon le système minimal de trésorerie (SMT) du SYSCOHADA révisé, réservé aux
      très petites entités dont le chiffre d’affaires annuel ne dépasse pas les seuils de l’Acte uniforme (60 millions de francs CFA
      pour le négoce, 40 millions pour l’artisanat, 30 millions pour les services). Les recettes et les dépenses sont enregistrées
      à la date de leur encaissement ou de leur décaissement. En fin d’exercice, le résultat est corrigé des variations des stocks,
      des créances et des dettes, et des dotations aux amortissements. Montants exprimés en <?php echo smtEchapper($devise); ?>.</p>

    <h3 class="titre-note">Note 2 — Immobilisations</h3>
    <table class="etat">
      <thead><tr><th>Rubrique</th><th>Montant au <?php echo $dateFr($periode['fin']); ?></th></tr></thead>
      <tbody>
        <tr><td>Valeur brute des immobilisations</td><td class="num"><?php echo $m($immobilisations['brut']); ?></td></tr>
        <tr><td>Amortissements et dépréciations cumulés</td><td class="num"><?php echo $m($immobilisations['amortissements']); ?></td></tr>
        <tr class="total"><td>Valeur nette</td><td class="num"><?php echo $m($immobilisations['brut'] - $immobilisations['amortissements']); ?></td></tr>
        <tr><td>Dotations de l’exercice</td><td class="num"><?php echo $m($cr['dotations']); ?></td></tr>
      </tbody>
    </table>

    <h3 class="titre-note">Note 3 — Créances et dettes à la clôture</h3>
    <table class="etat">
      <thead><tr><th>Rubrique</th><th>Montant</th></tr></thead>
      <tbody>
        <tr><td>Clients</td><td class="num"><?php echo $m($bilan['clients']); ?></td></tr>
        <tr><td>Autres créances</td><td class="num"><?php echo $m($bilan['autres_creances']); ?></td></tr>
        <tr><td>Fournisseurs</td><td class="num"><?php echo $m($bilan['fournisseurs']); ?></td></tr>
        <tr><td>Emprunts et dettes financières</td><td class="num"><?php echo $m($bilan['emprunts']); ?></td></tr>
        <tr><td>Autres dettes (État, personnel, organismes sociaux…)</td><td class="num"><?php echo $m($bilan['autres_dettes']); ?></td></tr>
      </tbody>
    </table>

    <h3 class="titre-note">Note 4 — Trésorerie</h3>
    <table class="etat">
      <thead><tr><th>Compte de trésorerie</th><th>Solde au début</th><th>Solde à la fin</th></tr></thead>
      <tbody>
        <?php if (!$n['comptesTresorerie']): ?><tr><td colspan="3">Aucun compte de trésorerie mouvementé.</td></tr><?php endif; ?>
        <?php $totalDebut = 0.0; $totalFin = 0.0; ?>
        <?php foreach ($n['comptesTresorerie'] as $code => $compte): $totalDebut += $compte['debut']; $totalFin += $compte['fin']; ?>
          <tr><td><?php echo smtEchapper($code . ($compte['intitule'] !== '' ? ' — ' . $compte['intitule'] : '')); ?></td>
            <td class="num"><?php echo $m($compte['debut']); ?></td><td class="num"><?php echo $m($compte['fin']); ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Total</td><td class="num"><?php echo $m($totalDebut); ?></td><td class="num"><?php echo $m($totalFin); ?></td></tr>
        <?php foreach (SMT_HORS_ACTIVITE as $cle => $libelle): ?>
          <?php if (abs($n['horsActivite'][$cle]) > 0.005): ?>
            <tr><td>Hors activité : <?php echo smtEchapper($libelle); ?> (net encaissé)</td><td class="num" colspan="2"><?php echo $m($n['horsActivite'][$cle]); ?></td></tr>
          <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>

    <h3 class="titre-note">Note 5 — Recettes et dépenses par mois</h3>
    <table class="etat">
      <thead><tr><th>Mois</th><th>Recettes</th><th>Dépenses</th><th>Solde</th></tr></thead>
      <tbody>
        <?php if (!$mois): ?><tr><td colspan="4">Aucune recette ni dépense sur l’exercice.</td></tr><?php endif; ?>
        <?php $totalR = 0.0; $totalD = 0.0; ?>
        <?php foreach ($mois as $cle => $valeurs): $totalR += $valeurs['recettes']; $totalD += $valeurs['depenses']; ?>
          <tr><td><?php echo smtEchapper(($nomsMois[substr($cle, 5, 2)] ?? '') . ' ' . substr($cle, 0, 4)); ?></td>
            <td class="num"><?php echo $m($valeurs['recettes']); ?></td><td class="num"><?php echo $m($valeurs['depenses']); ?></td>
            <td class="num"><?php echo $m($valeurs['recettes'] - $valeurs['depenses']); ?></td></tr>
        <?php endforeach; ?>
        <tr class="total"><td>Total</td><td class="num"><?php echo $m($totalR); ?></td><td class="num"><?php echo $m($totalD); ?></td><td class="num"><?php echo $m($totalR - $totalD); ?></td></tr>
      </tbody>
    </table>

    <div class="signatures">
      <div>Fait à ………………………………, le ………………………</div>
      <div>L’exploitant ou le dirigeant (nom et signature)</div>
    </div>
    <?php echo $pied; ?>
  </section>
  <?php endif; ?>
</main>
</div>
</body>
</html>
