<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/archives_lib.php';
exigerCsrfPost();

// Archives des exercices clôturés : création, téléchargement et contrôle d'intégrité (conservation 10 ans).

function echapperArchive($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

$erreur = '';
$succes = (string) ($_SESSION['flash_archives'] ?? '');
unset($_SESSION['flash_archives']);
if (!empty($_SESSION['flash_archives_erreur'])) {
    $erreur = (string) $_SESSION['flash_archives_erreur'];
    unset($_SESSION['flash_archives_erreur']);
}
$clotures = [];
$archives = [];
$controle = null;

try {
    $pdo = auditConnexionBase();
    archivesInstaller($pdo);

    // Téléchargement d'une archive.
    if (isset($_GET['telecharger'])) {
        $stmt = $pdo->prepare('SELECT exercice, nom_fichier, contenu FROM archives_exercices WHERE id = :id');
        $stmt->execute([':id' => (int) $_GET['telecharger']]);
        $archive = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($archive) {
            auditerEvenement($pdo, 'ARCHIVE_TELECHARGEE', 'Téléchargement de l’archive de l’exercice ' . $archive['exercice'],
                ['exercice' => (int) $archive['exercice']]);
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . basename((string) $archive['nom_fichier']) . '"');
            header('Content-Length: ' . strlen((string) $archive['contenu']));
            echo $archive['contenu'];
            exit;
        }
        $erreur = 'Archive introuvable.';
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'creer') {
        try {
            $_SESSION['flash_archives'] = archiveCreer($pdo, (int) ($_POST['exercice'] ?? 0));
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            $_SESSION['flash_archives_erreur'] = $e->getMessage();
        }
        header('Location: archives_exercices.php', true, 303);
        exit;
    }

    try {
        $clotures = $pdo->query('SELECT exercice, date_cloture, created_at FROM exercices_comptables ORDER BY exercice DESC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $clotures = []; // aucune clôture encore faite
    }
    foreach ($pdo->query('SELECT id, exercice, date_debut, date_fin, nom_fichier, taille, empreinte_archive, nb_lignes,
            total_debit, total_credit, utilisateur_nom, created_at FROM archives_exercices') as $ligne) {
        $archives[(int) $ligne['exercice']] = $ligne;
    }

    // Contrôle d'intégrité demandé.
    if (isset($_GET['verifier'])) {
        $stmt = $pdo->prepare('SELECT * FROM archives_exercices WHERE id = :id');
        $stmt->execute([':id' => (int) $_GET['verifier']]);
        $archive = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($archive) {
            $controle = ['exercice' => (int) $archive['exercice']] + archiveVerifier($pdo, $archive);
        }
    }
} catch (Throwable $e) {
    error_log('Archives : ' . $e->getMessage());
    $erreur = 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}
$csrf = $_SESSION['csrf_auth'] ?? '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Archives des exercices</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .arch-wrap { width: min(1100px, calc(100% - 32px)); margin: 28px auto 60px; }
  .arch-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .arch-card h1, .arch-card h2 { margin: 0 0 10px; color: #333; }
  .arch-card p { color: #555; line-height: 1.55; }
  .notice { margin: 14px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .notice.warn { background: #fdf0e3; color: #7a4100; }
  .arch-table { width: 100%; border-collapse: collapse; background: #fff; }
  .arch-table th, .arch-table td { padding: 10px 12px; border: 1px solid #d2d2d2; text-align: left; vertical-align: middle; }
  .arch-table th { background: #686868; color: #fff; }
  .arch-table td.num { text-align: right; white-space: nowrap; }
  .empreinte { font-family: Consolas, monospace; font-size: 12px; color: #555; word-break: break-all; }
  .actions { display: flex; flex-wrap: wrap; gap: 6px; }
  .bouton, .lien-bouton { display: inline-block; min-height: 34px; padding: 7px 14px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
  .lien-bouton.secondaire { border-color: #aaa; background: #fff; color: #333; }
  .bouton:hover { background: #d9690b; }
  .table-scroll { overflow-x: auto; }
  .vide { padding: 20px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">Archives des exercices</div>
<main class="arch-wrap">
  <section class="arch-card">
    <h1>Archives des exercices</h1>
    <p>À la clôture d’un exercice, ses écritures et sa balance sont figées dans une archive (fichier ZIP) avec une empreinte
      numérique SHA-256. L’archive ne peut plus être modifiée ni supprimée. L’OHADA impose de conserver les livres comptables
      et les pièces justificatives <strong>10 ans</strong> : téléchargez chaque archive et gardez-en une copie hors du serveur.</p>
    <p>Le bouton <strong>Vérifier</strong> contrôle que l’archive est intacte et que les écritures enregistrées en base
      n’ont pas été modifiées depuis l’archivage.</p>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo echapperArchive($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo echapperArchive($erreur); ?></div><?php endif; ?>
    <?php if ($controle !== null): ?>
      <?php if ($controle['fichier'] && $controle['ecritures']): ?>
        <div class="notice" role="status">Exercice <?php echo $controle['exercice']; ?> : archive intacte, et les écritures en base sont identiques à l’archive.</div>
      <?php else: ?>
        <div class="notice error" role="alert">Exercice <?php echo $controle['exercice']; ?> :
          <?php echo $controle['fichier'] ? 'l’archive est intacte' : 'l’archive a été altérée (empreinte différente)'; ?>,
          <?php echo $controle['ecritures'] ? 'les écritures en base sont identiques.' : 'mais les écritures en base ont été modifiées depuis l’archivage. L’archive fait foi.'; ?></div>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="arch-card">
    <h2>Exercices clôturés</h2>
    <?php if (!$clotures): ?>
      <div class="vide">Aucun exercice clôturé. L’archive est créée automatiquement lors de la clôture (menu Traitement → Fin d’exercice).</div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="arch-table">
          <thead><tr><th>Exercice</th><th>Clôturé au</th><th>Archive</th><th>Lignes</th><th>Total débit</th><th>Total crédit</th><th>Empreinte SHA-256</th><th>Actions</th></tr></thead>
          <tbody>
          <?php foreach ($clotures as $cloture): ?>
            <?php $archive = $archives[(int) $cloture['exercice']] ?? null; ?>
            <tr>
              <td><strong><?php echo (int) $cloture['exercice']; ?></strong></td>
              <td><?php echo echapperArchive(date('d/m/Y', strtotime((string) $cloture['date_cloture']))); ?></td>
              <?php if ($archive): ?>
                <td>Créée le <?php echo echapperArchive(date('d/m/Y H:i', strtotime((string) $archive['created_at']))); ?>
                  <?php echo $archive['utilisateur_nom'] !== '' ? 'par ' . echapperArchive($archive['utilisateur_nom']) : ''; ?></td>
                <td class="num"><?php echo (int) $archive['nb_lignes']; ?></td>
                <td class="num"><?php echo montantFormate($archive['total_debit']); ?></td>
                <td class="num"><?php echo montantFormate($archive['total_credit']); ?></td>
                <td class="empreinte"><?php echo echapperArchive($archive['empreinte_archive']); ?></td>
                <td><div class="actions">
                  <a class="lien-bouton" href="archives_exercices.php?telecharger=<?php echo (int) $archive['id']; ?>">Télécharger</a>
                  <a class="lien-bouton secondaire" href="archives_exercices.php?verifier=<?php echo (int) $archive['id']; ?>">Vérifier</a>
                </div></td>
              <?php else: ?>
                <td colspan="5"><em>Pas encore archivé</em></td>
                <td>
                  <form method="post" action="archives_exercices.php" onsubmit="return confirm('Créer l’archive définitive de l’exercice <?php echo (int) $cloture['exercice']; ?> ?');">
                    <input type="hidden" name="csrf_token" value="<?php echo echapperArchive($csrf); ?>">
                    <input type="hidden" name="action" value="creer">
                    <input type="hidden" name="exercice" value="<?php echo (int) $cloture['exercice']; ?>">
                    <button class="bouton" type="submit">Créer l’archive</button>
                  </form>
                </td>
              <?php endif; ?>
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
